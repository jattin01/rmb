<?php

namespace App\Services\Erp;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Reads the RMB ERP API (config/erp.php). Read-only: there is no method that sends anything but GET.
 *
 *   - every call stays under the requests-a-minute limit (it waits when it would pass it);
 *   - 429, server errors and connection problems are tried again after a growing wait (the answer's Retry-After when
 *     it has one);
 *   - all() returns every record of a resource, page after page, because the API has no date filter;
 *   - the key goes in the X-API-Key header only, never into an exception or a log line.
 */
class ErpClient
{
    /** @var callable(int): void waits this many seconds (replaced in tests) */
    private $sleeper;
    /** @var callable(): float the clock in seconds (replaced in tests) */
    private $clock;

    /** @var string|null the address and key to use instead of config/erp.php (the ones saved in Settings > ERP) */
    private ?string $baseUrl;
    private ?string $apiKey;

    public function __construct(?callable $sleeper = null, ?callable $clock = null, ?string $baseUrl = null, ?string $apiKey = null)
    {
        $this->sleeper = $sleeper ?? fn (int $seconds) => sleep($seconds);
        $this->clock = $clock ?? fn () => microtime(true);
        $this->baseUrl = $baseUrl;
        $this->apiKey = $apiKey;
    }

    /** The client for the connection saved in Settings > ERP (its key, else the one in .env). */
    public static function forSettings(\App\Models\ErpSetting $settings): self
    {
        return new self(null, null, $settings->baseUrl(), $settings->key());
    }

    /**
     * One page: ['data' => [...], 'total' => n, 'limit' => n, 'offset' => n].
     *
     * @param  array<string,scalar>  $filters  equality filters on the API's own field names (AD_BR_CODE => 'RMBG')
     */
    public function page(string $resource, array $filters = [], int $limit = 100, int $offset = 0): array
    {
        $this->assertResource($resource);
        if ($limit < 1 || $limit > 500 || $offset < 0) {
            throw new ErpException('Page size must be 1 to 500 and the offset 0 or more.');
        }
        $body = $this->get('/api/v1/' . $resource, $filters + ['limit' => $limit, 'offset' => $offset]);
        if (! is_array($body['data'] ?? null)) {
            throw new ErpException("The ERP answer for {$resource} has no data list.");
        }

        return $body;
    }

    /**
     * Every record of a resource, one page after another. Records can change while the pages are read: reconcile on
     * the next sync, do not treat the result as a snapshot.
     *
     * @return \Generator<int, array>
     */
    public function all(string $resource, array $filters = []): \Generator
    {
        $limit = max(1, min(500, (int) config('erp.page_size', 500)));
        $offset = 0;
        do {
            $body = $this->page($resource, $filters, $limit, $offset);
            foreach ($body['data'] as $record) {
                yield $record;
            }
            $offset += $limit;
        } while (count($body['data']) === $limit && $offset < (int) ($body['total'] ?? 0));
    }

    /**
     * One GET with the answer whatever it is, for the acceptance checks (a wrong key, a filter that does not exist, a page size
     * that is not allowed): no retry, never an exception for an HTTP status. $key replaces the one in use (the invalid key test).
     *
     * @return array{status: int, body: ?array, raw: string}
     */
    public function probe(string $resource, array $query = [], ?string $key = null, bool $throttle = true): array
    {
        $this->assertResource($resource);
        $key = $key ?? (string) ($this->apiKey ?? config('erp.api_key'));
        if ($throttle) {
            $this->throttle();
        }
        try {
            $response = Http::connectTimeout((int) config('erp.connect_timeout', 10))->timeout((int) config('erp.timeout', 30))->acceptJson()
                ->withHeaders(['X-API-Key' => $key])->get(rtrim((string) ($this->baseUrl ?? config('erp.base_url')), '/') . '/api/v1/' . $resource, $query);
        } catch (ConnectionException $e) {
            return ['status' => 0, 'body' => null, 'raw' => ''];
        }
        $body = $response->json();

        return ['status' => $response->status(), 'body' => is_array($body) ? $body : null, 'raw' => (string) $response->body()];
    }

    private function assertResource(string $resource): void
    {
        if (! in_array($resource, (array) config('erp.resources'), true)) {
            throw new ErpException("{$resource} is not an ERP resource this app reads.");
        }
    }

    private function get(string $path, array $query): array
    {
        $key = (string) ($this->apiKey ?? config('erp.api_key'));
        if ($key === '') {
            throw new ErpException('The ERP API key is not set (ERP_API_KEY).');
        }
        $tries = max(1, (int) config('erp.retries', 4));
        $wait = max(1, (int) config('erp.retry_seconds', 2));

        for ($try = 1; ; $try++) {
            $this->throttle();
            try {
                $response = Http::connectTimeout((int) config('erp.connect_timeout', 10))->timeout((int) config('erp.timeout', 30))
                    ->acceptJson()->withHeaders(['X-API-Key' => $key])
                    ->get(rtrim((string) ($this->baseUrl ?? config('erp.base_url')), '/') . $path, $query);
            } catch (ConnectionException $e) {
                if ($try >= $tries) {
                    throw new ErpException('The ERP could not be reached: ' . str_replace($key, '***', $e->getMessage()));
                }
                ($this->sleeper)($wait * (2 ** ($try - 1)));
                continue;
            }

            if ($response->status() === 429 || $response->serverError()) {
                if ($try >= $tries) {
                    throw new ErpException($this->describe($response), $response->status());
                }
                $after = (int) $response->header('Retry-After');
                ($this->sleeper)($after > 0 ? min($after, 120) : $wait * (2 ** ($try - 1)));
                continue;
            }
            if (! $response->successful()) {
                throw new ErpException($this->describe($response), $response->status());
            }
            $body = $response->json();
            if (! is_array($body)) {
                throw new ErpException('The ERP answer is not JSON.', $response->status());
            }

            return $body;
        }
    }

    /** Waits when the last minute already holds as many calls as the limit allows. */
    private function throttle(): void
    {
        $limit = max(1, (int) config('erp.requests_per_minute', 55));
        for (;;) {
            $now = ($this->clock)();
            $calls = array_values(array_filter((array) Cache::get('erp:calls', []), fn ($t) => $t > $now - 60));
            if (count($calls) < $limit) {
                $calls[] = $now;
                Cache::put('erp:calls', $calls, 120);

                return;
            }
            ($this->sleeper)(max(1, (int) ceil($calls[0] + 60 - $now)));
        }
    }

    /** Only the status and a plain reason: the answer's body and the request are left out. */
    private function describe(Response $response): string
    {
        $reason = match ($response->status()) {
            400 => 'unsupported filter',
            401, 403 => 'the key was refused',
            422 => 'invalid page size or offset',
            429 => 'rate limit reached',
            default => 'error',
        };

        return "The ERP answered {$response->status()}: {$reason}.";
    }
}
