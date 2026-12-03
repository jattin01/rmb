<?php

namespace Tests\Unit;

use App\Services\Wialon\WialonClient;
use App\Services\Wialon\WialonException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** The Wialon Remote API calls, with the HTTP answers faked. */
class WialonClientTest extends TestCase
{
    public function test_positions_logs_in_reads_every_unit_and_logs_out(): void
    {
        Http::fake(function ($request) {
            return match ($request['svc']) {
                'token/login'       => Http::response(['eid' => 'sid1', 'user' => ['nm' => 'rmb']]),
                'core/search_items' => Http::response(['items' => [
                    ['id' => 11, 'pos' => ['y' => 25.2, 'x' => 55.3, 's' => 12, 'c' => 90, 't' => 1796200000]],
                    ['id' => 12],                                                    // never reported: left out
                ]]),
                'core/logout'       => Http::response(['error' => 0]),
            };
        });

        $positions = (new WialonClient('https://wialon.test', 'secret'))->positions();

        $this->assertSame([11], array_keys($positions));
        $this->assertSame(['lat' => 25.2, 'lng' => 55.3, 'speed' => 12.0, 'course' => 90.0, 't' => 1796200000], $positions[11]);
        Http::assertSent(fn ($r) => $r['svc'] === 'core/logout' && $r['sid'] === 'sid1');
        Http::assertSent(fn ($r) => $r->url() === 'https://wialon.test/wialon/ajax.html');
    }

    public function test_a_wrong_token_and_a_missing_token_are_reported(): void
    {
        Http::fake(['*' => Http::response(['error' => 8])]);
        $this->expectException(WialonException::class);
        $this->expectExceptionMessage('did not accept the token');
        (new WialonClient('https://wialon.test', 'bad'))->check();
    }

    public function test_no_token_is_refused_before_any_request(): void
    {
        Http::fake();
        try {
            (new WialonClient('https://wialon.test', ''))->units();
            $this->fail('expected an exception');
        } catch (WialonException $e) {
            $this->assertSame('No Wialon token saved.', $e->getMessage());
        }
        Http::assertNothingSent();
    }
}
