<?php

namespace App\Services\Wialon;

use App\Models\WialonSetting;
use Illuminate\Support\Facades\Http;

/**
 * Read-only calls to the Wialon Remote API (wialon/ajax.html).
 *
 * Each read logs in with the company's token, reads, and logs out again, so
 * no Wialon session is left open between scheduler runs.
 */
class WialonClient
{
    // core/search_items flags: 1 base (name), 8 custom fields, 1024 last
    // message and position, 8388608 profile fields (plate, vehicle class).
    private const UNIT_FLAGS = 1 | 8 | 1024 | 8388608;

    public function __construct(private string $host, private string $token) {}

    public static function for(WialonSetting $settings): self
    {
        return new self($settings->apiHost(), (string) $settings->token);
    }

    /** Logs in and out to test the token; throws a WialonException with the reason. */
    public function check(): array
    {
        return $this->session(fn (string $sid, array $login) => [
            'user' => $login['user']['nm'] ?? null,
        ]);
    }

    /** Every unit (vehicle) the token can see, as Wialon returns it. */
    public function units(): array
    {
        return $this->session(function (string $sid) {
            $res = $this->call('core/search_items', [
                'spec'  => ['itemsType' => 'avl_unit', 'propName' => 'sys_name', 'propValueMask' => '*', 'sortType' => 'sys_name'],
                'force' => 1, 'flags' => self::UNIT_FLAGS, 'from' => 0, 'to' => 0,
            ], $sid);

            return $res['items'] ?? [];
        });
    }

    /**
     * Last known position of every unit, one request:
     * wialon unit id => {lat, lng, speed (km/h), course, t (unix)}. Units that never reported are left out.
     */
    public function positions(): array
    {
        return $this->session(function (string $sid) {
            $res = $this->call('core/search_items', [
                'spec'  => ['itemsType' => 'avl_unit', 'propName' => 'sys_name', 'propValueMask' => '*', 'sortType' => 'sys_name'],
                'force' => 1, 'flags' => 1 | 1024, 'from' => 0, 'to' => 0,
            ], $sid);

            $out = [];
            foreach ($res['items'] ?? [] as $u) {
                $pos = $u['pos'] ?? null;
                if (! empty($u['id']) && $pos && isset($pos['y'], $pos['x'], $pos['t'])) {
                    $out[(int) $u['id']] = ['lat' => (float) $pos['y'], 'lng' => (float) $pos['x'],
                        'speed' => isset($pos['s']) ? (float) $pos['s'] : null, 'course' => isset($pos['c']) ? (float) $pos['c'] : null, 't' => (int) $pos['t']];
                }
            }

            return $out;
        });
    }

    private function session(callable $fn): mixed
    {
        if ($this->token === '') {
            throw new WialonException('No Wialon token saved.');
        }
        $login = $this->call('token/login', ['token' => $this->token, 'fl' => 1]);
        $sid = $login['eid'] ?? null;
        if (! $sid) {
            throw new WialonException('Wialon login gave no session.');
        }

        try {
            return $fn($sid, $login);
        } finally {
            try {
                $this->call('core/logout', [], $sid);
            } catch (\Throwable) {
                // The session expires on its own.
            }
        }
    }

    private function call(string $svc, array $params, ?string $sid = null): array
    {
        $form = ['svc' => $svc, 'params' => json_encode($params, JSON_UNESCAPED_SLASHES)];
        if ($sid) {
            $form['sid'] = $sid;
        }

        try {
            $response = Http::asForm()->timeout(config('wialon.timeout', 60))->post($this->host . '/wialon/ajax.html', $form);
        } catch (\Throwable $e) {
            throw new WialonException('Wialon could not be reached: ' . $e->getMessage());
        }
        if (! $response->successful()) {
            throw new WialonException('Wialon answered HTTP ' . $response->status() . '.');
        }

        $data = $response->json();
        if (! is_array($data)) {
            throw new WialonException('Wialon sent an answer that is not JSON.');
        }
        if (isset($data['error']) && (int) $data['error'] !== 0) {
            throw new WialonException(self::errorText((int) $data['error'], $data['reason'] ?? null), (int) $data['error']);
        }

        return $data;
    }

    private static function errorText(int $code, ?string $reason): string
    {
        $text = match ($code) {
            1       => 'Wialon session expired.',
            4, 8    => 'Wialon did not accept the token (wrong or expired).',
            5       => 'Wialon request failed.',
            6       => 'Wialon reports an unknown error.',
            7       => 'The Wialon account has no access to this.',
            1003    => 'Wialon: only one request at a time is allowed for this account.',
            default => "Wialon error {$code}.",
        };

        return $reason ? "{$text} ({$reason})" : $text;
    }
}
