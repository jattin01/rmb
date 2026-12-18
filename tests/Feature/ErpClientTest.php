<?php

namespace Tests\Feature;

use App\Http\Controllers\Erp\ErpMockController;
use App\Services\Erp\ErpClient;
use App\Services\Erp\ErpException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * The ERP client against the mock ERP (which follows RMB Integration API v2.0): paging, filters, throttle, retries and
 * the key staying out of every message. No database and no network: php artisan test tests/Feature/ErpClientTest.php
 */
class ErpClientTest extends TestCase
{
    private const KEY = 'secret-key-9d41';

    /** @var array<int, string> the X-API-Key and the URL of each call the mock answered */
    private array $calls = [];
    /** @var array<int, int> seconds the client waited */
    private array $waits = [];
    private float $now = 1000.0;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config([
            'erp.base_url' => 'https://erp.test', 'erp.api_key' => self::KEY, 'erp.mock.key' => self::KEY,
            'erp.page_size' => 500, 'erp.requests_per_minute' => 55, 'erp.retries' => 4, 'erp.retry_seconds' => 2,
        ]);
        $this->calls = [];
        $this->waits = [];
        $this->now = 1000.0;
        $this->fakeErp();
    }

    /** Every request goes to the mock controller, as it would go to the API. */
    private function fakeErp(?callable $before = null): void
    {
        // A fresh fake each time: an older one would answer first.
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(function (ClientRequest $request) use ($before) {
            $this->calls[] = $request->url();
            if ($before && ($answer = $before($request))) {
                return $answer;
            }
            $parts = parse_url($request->url());
            parse_str($parts['query'] ?? '', $query);
            $resource = basename($parts['path']);
            $inner = Request::create('/mock-erp/api/v1/' . $resource, 'GET', $query, [], [], ['HTTP_X_API_KEY' => $request->header('X-API-Key')[0] ?? '']);
            $response = app(ErpMockController::class)->index($inner, $resource);

            return Http::response($response->getContent(), $response->getStatusCode(), ['Retry-After' => $response->headers->get('Retry-After') ?? '']);
        });
    }

    private function client(): ErpClient
    {
        return new ErpClient(function (int $seconds) { $this->waits[] = $seconds; $this->now += $seconds; }, fn () => $this->now);
    }

    public function test_it_reads_a_page_in_the_api_envelope(): void
    {
        $page = $this->client()->page('customers', [], 100, 0);

        $this->assertSame(620, $page['total']);
        $this->assertSame(100, $page['limit']);
        $this->assertSame(0, $page['offset']);
        $this->assertCount(100, $page['data']);
        $this->assertArrayHasKey('SALES_CUS_CUSTOMER_CODE', $page['data'][0]);
    }

    public function test_all_reads_every_record_page_after_page(): void
    {
        $codes = [];
        foreach ($this->client()->all('customers') as $customer) {
            $codes[] = $customer['AD_BR_CODE'] . $customer['SALES_CUS_CUSTOMER_CODE'];
        }

        $this->assertCount(620, $codes);
        $this->assertCount(620, array_unique($codes), 'company + code identifies a customer, none twice');
        $this->assertCount(2, $this->calls, '620 records are two pages of 500');
        $this->assertStringContainsString('offset=500', $this->calls[1]);
    }

    public function test_the_same_customer_code_exists_in_both_companies(): void
    {
        $rows = iterator_to_array($this->client()->all('customers', ['SALES_CUS_CUSTOMER_CODE' => 'C00001']), false);

        $this->assertSame(['RMBG', 'RMBR'], collect($rows)->pluck('AD_BR_CODE')->sort()->values()->all());
    }

    public function test_a_company_filter_is_an_equality_filter(): void
    {
        $rows = iterator_to_array($this->client()->all('projects', ['AD_BR_CODE' => 'RMBR']), false);

        $this->assertNotEmpty($rows);
        $this->assertSame(['RMBR'], array_values(array_unique(array_column($rows, 'AD_BR_CODE'))));
    }

    public function test_trucks_and_pumps_carry_stations_but_no_company(): void
    {
        foreach (['truck-mixers', 'pumps'] as $resource) {
            $row = $this->client()->page($resource, [], 1)['data'][0];
            $this->assertArrayHasKey('SALES_STN_STATION_CODE', $row);
            $this->assertArrayHasKey('DIVISION_CODE', $row);
            $this->assertArrayNotHasKey('AD_BR_CODE', $row);
        }
    }

    public function test_an_unsupported_filter_is_refused_with_400(): void
    {
        try {
            $this->client()->page('customers', ['NOT_A_FIELD' => 'x']);
            $this->fail('expected ErpException');
        } catch (ErpException $e) {
            $this->assertSame(400, $e->status);
            $this->assertStringContainsString('unsupported filter', $e->getMessage());
        }
    }

    public function test_bad_paging_is_refused_before_a_call_is_made(): void
    {
        foreach ([[0, 0], [501, 0], [10, -1]] as [$limit, $offset]) {
            try {
                $this->client()->page('customers', [], $limit, $offset);
                $this->fail("limit {$limit} offset {$offset} must be refused");
            } catch (ErpException $e) {
                $this->assertNull($e->status);
            }
        }
        $this->assertSame([], $this->calls);
    }

    public function test_the_mock_itself_answers_422_for_bad_paging(): void
    {
        $inner = Request::create('/x', 'GET', ['limit' => 0], [], [], ['HTTP_X_API_KEY' => self::KEY]);

        $this->assertSame(422, app(ErpMockController::class)->index($inner, 'customers')->getStatusCode());
    }

    public function test_only_the_eight_resources_can_be_read(): void
    {
        $this->expectException(ErpException::class);
        $this->client()->page('users');
    }

    public function test_the_key_goes_in_the_header_only(): void
    {
        $this->client()->page('mixes');

        Http::assertSent(fn (ClientRequest $r) => $r->method() === 'GET' && $r->header('X-API-Key') === [self::KEY] && ! str_contains($r->url(), self::KEY));
    }

    public function test_a_refused_key_gives_401_and_the_key_is_in_no_message(): void
    {
        config(['erp.api_key' => 'wrong-key-1234']);

        try {
            $this->client()->page('customers');
            $this->fail('expected ErpException');
        } catch (ErpException $e) {
            $this->assertSame(401, $e->status);
            $this->assertStringNotContainsString('wrong-key-1234', $e->getMessage() . $e->getTraceAsString());
        }
    }

    public function test_a_missing_key_is_said_plainly(): void
    {
        config(['erp.api_key' => null]);

        $this->expectExceptionMessage('ERP_API_KEY');
        $this->client()->page('customers');
        $this->assertSame([], $this->calls);
    }

    public function test_a_429_is_tried_again_after_the_wait_the_answer_gives(): void
    {
        $left = 2;
        $this->fakeErp(function () use (&$left) {
            return $left-- > 0 ? Http::response('{}', 429, ['Retry-After' => '7']) : null;
        });

        $page = $this->client()->page('mixes');

        $this->assertCount(7, $page['data']);
        $this->assertSame([7, 7], $this->waits);
        $this->assertCount(3, $this->calls);
    }

    public function test_it_gives_up_after_the_tries_and_says_rate_limit(): void
    {
        $this->fakeErp(fn () => Http::response('{}', 429));

        try {
            $this->client()->page('mixes');
            $this->fail('expected ErpException');
        } catch (ErpException $e) {
            $this->assertSame(429, $e->status);
            $this->assertSame([2, 4, 8], $this->waits, 'the wait doubles each time');
            $this->assertCount(4, $this->calls);
        }
    }

    public function test_a_connection_problem_is_retried_and_the_key_is_not_in_the_message(): void
    {
        $this->fakeErp(function () { throw new ConnectionException('cURL error for https://erp.test with ' . self::KEY); });

        try {
            $this->client()->page('mixes');
            $this->fail('expected ErpException');
        } catch (ErpException $e) {
            $this->assertStringNotContainsString(self::KEY, $e->getMessage());
            $this->assertCount(4, $this->calls);
        }
    }

    public function test_it_stays_under_the_requests_a_minute_limit(): void
    {
        config(['erp.requests_per_minute' => 5]);
        $client = $this->client();

        for ($i = 0; $i < 6; $i++) {
            $client->page('mixes', [], 1);
        }

        $this->assertCount(6, $this->calls);
        $this->assertCount(1, $this->waits, 'the sixth call waited for the first to leave the minute');
        $this->assertGreaterThanOrEqual(60, $this->waits[0]);
    }

    public function test_the_mock_answers_429_after_60_calls_in_a_minute(): void
    {
        $inner = fn () => Request::create('/x', 'GET', ['limit' => 1], [], [], ['HTTP_X_API_KEY' => self::KEY]);
        $controller = app(ErpMockController::class);
        for ($i = 0; $i < 60; $i++) {
            $this->assertSame(200, $controller->index($inner(), 'mixes')->getStatusCode());
        }

        $r = $controller->index($inner(), 'mixes');

        $this->assertSame(429, $r->getStatusCode());
        $this->assertNotEmpty($r->headers->get('Retry-After'));
    }

    public function test_the_client_has_no_way_to_send_anything_but_get(): void
    {
        $methods = array_map(fn ($m) => $m->getName(), (new \ReflectionClass(ErpClient::class))->getMethods(\ReflectionMethod::IS_PUBLIC));

        $this->assertEqualsCanonicalizing(['__construct', 'forSettings', 'page', 'all', 'probe'], $methods);
        $source = file_get_contents(base_path('app/Services/Erp/ErpClient.php'));
        $this->assertDoesNotMatchRegularExpression('/->(post|put|patch|delete)\(/i', $source);
        Log::spy();
        $this->client()->page('mixes');
        Log::shouldNotHaveReceived('info');
    }
}
