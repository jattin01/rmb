<?php

namespace App\Services\Erp;

/**
 * The 20 checks of "Integration testing and acceptance criteria" (section 15 of RMB Integration API v2.0), run from here against
 * the ERP the settings point at (the real API, or the mock). Read-only: every call is a GET.
 *
 *   php artisan erp:check [--no-network] [--rate]
 *
 * --no-network skips the DNS, TCP and TLS checks (the mock has no real host). The rate limit check sends over 60 requests in a
 * minute, so it only runs with --rate.
 */
class ErpAcceptance
{
    private const ENDPOINTS = [6 => 'customers', 7 => 'projects', 8 => 'mixes', 9 => 'sales-orders', 10 => 'delivery-notes', 11 => 'truck-mixers', 12 => 'pumps', 13 => 'pump-movements'];

    public function __construct(private ErpClient $client, private string $baseUrl) {}

    /** @return array<int, array{no: int, test: string, expected: string, status: string, detail: string}> PASS | FAIL | SKIP */
    public function run(bool $network = true, bool $rate = false): array
    {
        $r = [];
        $add = function (int $no, string $test, string $expected, string $status, string $detail = '') use (&$r) {
            $r[$no] = ['no' => $no, 'test' => $test, 'expected' => $expected, 'status' => $status, 'detail' => $detail];
        };
        $host = (string) parse_url($this->baseUrl, PHP_URL_HOST);

        // 1 to 3: the host, TCP 443 and the certificate.
        if ($network && $host !== '') {
            $ip = gethostbyname($host);
            $add(1, 'DNS hostname resolution', 'Resolves to the configured RMB API gateway', $ip !== $host ? 'PASS' : 'FAIL', $ip !== $host ? "{$host} -> {$ip}" : "{$host} does not resolve");
            $socket = @fsockopen($host, 443, $errno, $error, 8);
            $add(2, 'HTTPS connectivity', 'Successful connection over TCP 443', $socket ? 'PASS' : 'FAIL', $socket ? 'connected' : "{$errno} {$error}");
            if ($socket) {
                fclose($socket);
            }
            $tls = @stream_socket_client("ssl://{$host}:443", $errno, $error, 8, STREAM_CLIENT_CONNECT, stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $host]]));
            $add(3, 'TLS validation', 'Certificate and hostname validate successfully', $tls ? 'PASS' : 'FAIL', $tls ? 'valid certificate' : "{$errno} {$error}");
            if ($tls) {
                fclose($tls);
            }
        } else {
            foreach ([1 => 'DNS hostname resolution', 2 => 'HTTPS connectivity', 3 => 'TLS validation'] as $no => $test) {
                $add($no, $test, '', 'SKIP', 'network checks skipped');
            }
        }

        // 4 and 5: the key.
        $valid = $this->client->probe('customers', ['limit' => 1]);
        $add(4, 'Valid API key', 'HTTP 200 for a valid request', $valid['status'] === 200 ? 'PASS' : 'FAIL', 'HTTP ' . $valid['status']);
        $bad = $this->client->probe('customers', ['limit' => 1], 'not-a-valid-key-' . substr(sha1((string) microtime(true)), 0, 6));
        $add(5, 'Invalid API key', 'HTTP 401', $bad['status'] === 401 ? 'PASS' : 'FAIL', 'HTTP ' . $bad['status']);

        // 6 to 13: every endpoint answers valid JSON in the standard envelope.
        $first = [];
        foreach (self::ENDPOINTS as $no => $resource) {
            $p = $this->client->probe($resource, ['limit' => 1]);
            $b = $p['body'];
            $ok = $p['status'] === 200 && is_array($b) && is_array($b['data'] ?? null) && isset($b['total'], $b['limit'], $b['offset']);
            $first[$resource] = $ok ? ($b['data'][0] ?? null) : null;
            $add($no, ucfirst(str_replace('-', ' ', $resource)) . ' endpoint', 'Valid JSON response', $ok ? 'PASS' : 'FAIL',
                'HTTP ' . $p['status'] . ($ok ? ", total {$b['total']}" : ($b === null ? ', not JSON' : ', envelope incomplete')));
        }

        // 14: pagination.
        $a = $this->client->probe('customers', ['limit' => 2, 'offset' => 0])['body'];
        $c = $this->client->probe('customers', ['limit' => 2, 'offset' => 2])['body'];
        if (! is_array($a) || ! is_array($c) || ($a['total'] ?? 0) < 3) {
            $add(14, 'Pagination', 'Distinct pages with correct metadata', 'SKIP', 'fewer than 3 customers to page through');
        } else {
            $codes = fn ($page) => array_map(fn ($x) => ($x['AD_BR_CODE'] ?? '') . '|' . ($x['SALES_CUS_CUSTOMER_CODE'] ?? ''), $page['data']);
            $ok = $a['limit'] === 2 && $c['limit'] === 2 && $a['offset'] === 0 && $c['offset'] === 2 && ! array_intersect($codes($a), $codes($c)) && count($a['data']) === 2;
            $add(14, 'Pagination', 'Distinct pages with correct metadata', $ok ? 'PASS' : 'FAIL', $ok ? 'two pages, different records, limit and offset echoed' : 'pages overlap or the metadata is wrong');
        }

        // 15: filtering.
        $company = $first['customers']['AD_BR_CODE'] ?? null;
        if ($company === null) {
            $add(15, 'Filtering', 'Correct results for valid field filters', 'SKIP', 'no customer to take a company code from');
        } else {
            $f = $this->client->probe('customers', ['AD_BR_CODE' => $company, 'limit' => 50])['body'];
            $ok = is_array($f) && ! empty($f['data']) && collect($f['data'])->every(fn ($x) => ($x['AD_BR_CODE'] ?? null) === $company);
            $add(15, 'Filtering', 'Correct results for valid field filters', $ok ? 'PASS' : 'FAIL', $ok ? "AD_BR_CODE={$company}: only that company" : 'the filter did not limit the records');
        }

        // 16 and 17: refused requests.
        $p = $this->client->probe('customers', ['NOT_AN_EXPOSED_FIELD' => 'x']);
        $add(16, 'Invalid filter', 'HTTP 400', $p['status'] === 400 ? 'PASS' : 'FAIL', 'HTTP ' . $p['status']);
        $zero = $this->client->probe('customers', ['limit' => 0])['status'];
        $big = $this->client->probe('customers', ['limit' => 501])['status'];
        $add(17, 'Invalid pagination', 'HTTP 422', ($zero === 422 && $big === 422) ? 'PASS' : 'FAIL', "limit=0 HTTP {$zero}, limit=501 HTTP {$big}");

        // 18: the rate limit (60 a minute): only on request.
        if ($rate) {
            $got429 = false;
            for ($i = 0; $i < 65 && ! $got429; $i++) {
                $got429 = $this->client->probe('mixes', ['limit' => 1], null, false)['status'] === 429;
            }
            $add(18, 'Rate limiting', 'HTTP 429 handled correctly', $got429 ? 'PASS' : 'FAIL', $got429 ? 'a 429 came and was read as such (the client waits and tries again)' : 'no 429 in 65 requests');
        } else {
            $add(18, 'Rate limiting', 'HTTP 429 handled correctly', 'SKIP', 'run with --rate (sends 65 requests in a minute)');
        }

        // 19 and 20: nulls and decimals, on the customers (they have both).
        $raw = $this->client->probe('customers', ['limit' => 50]);
        $page = $raw['body'];
        $hasNull = is_array($page) && collect($page['data'] ?? [])->contains(fn ($x) => collect($x)->contains(null));
        $add(19, 'Null handling', 'Null values handled without errors', is_array($page) ? ($hasNull ? 'PASS' : 'SKIP') : 'FAIL',
            is_array($page) ? ($hasNull ? 'null stays null (not an empty string)' : 'no null value in the first 50 customers') : 'the answer is not JSON');
        $decimals = [];
        if (preg_match_all('/"[A-Z_]+"\s*:\s*(-?\d+\.\d*[1-9]\d*)/', $raw['raw'], $m)) {
            $decimals = $m[1];
        }
        if (! $decimals) {
            $add(20, 'Numeric handling', 'Decimal values preserved correctly', 'SKIP', 'no decimal value in the first 50 customers');
        } else {
            $kept = collect($decimals)->every(fn ($d) => (float) $d === (float) json_decode(json_encode((float) $d)) && strlen(str_replace(['-', '.'], '', rtrim($d, '0'))) <= 15);
            $add(20, 'Numeric handling', 'Decimal values preserved correctly', $kept ? 'PASS' : 'FAIL', count($decimals) . ' decimal value(s) checked, e.g. ' . $decimals[0]);
        }

        ksort($r);

        return array_values($r);
    }
}
