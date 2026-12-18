<?php

namespace Tests\Feature;

use App\Http\Controllers\Erp\ErpMockController;
use App\Models\ErpRecord;
use App\Models\ErpSetting;
use App\Services\Erp\ErpAcceptance;
use App\Services\Erp\ErpClient;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The 20 acceptance checks of section 15 of RMB's integration document (php artisan erp:check), run against the mock ERP.
 *   php artisan test tests/Feature/ErpAcceptanceTest.php
 */
class ErpAcceptanceTest extends TestCase
{
    use DatabaseTransactions;

    private const KEY = 'erp-key-7731';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['erp.base_url' => 'https://erp.test', 'erp.api_key' => self::KEY, 'erp.mock.key' => self::KEY, 'erp.requests_per_minute' => 100]);
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(function (ClientRequest $request) {
            $parts = parse_url($request->url());
            parse_str($parts['query'] ?? '', $query);
            $resource = basename($parts['path']);
            $inner = Request::create('/x', 'GET', $query, [], [], ['HTTP_X_API_KEY' => $request->header('X-API-Key')[0] ?? '']);
            $response = app(ErpMockController::class)->index($inner, $resource);

            return Http::response($response->getContent(), $response->getStatusCode(), ['Retry-After' => $response->headers->get('Retry-After') ?? '']);
        });
    }

    private function run20(bool $rate = false): array
    {
        $rows = (new ErpAcceptance(new ErpClient(fn () => null, null, 'https://erp.test', self::KEY), 'https://erp.test'))->run(false, $rate);

        return collect($rows)->keyBy('no')->all();
    }

    public function test_the_twenty_checks_are_there_in_the_documents_order(): void
    {
        $rows = $this->run20();

        $this->assertSame(range(1, 20), array_keys($rows));
        $this->assertSame('Valid API key', $rows[4]['test']);
        $this->assertSame('HTTP 401', $rows[5]['expected']);
        $this->assertSame('Pump movements endpoint', $rows[13]['test']);
        $this->assertSame('Numeric handling', $rows[20]['test']);
    }

    public function test_the_mock_passes_every_check_that_can_run_without_a_network_or_the_rate_limit(): void
    {
        $rows = $this->run20();

        foreach ($rows as $no => $row) {
            if (in_array($no, [1, 2, 3, 18], true)) {
                $this->assertSame('SKIP', $row['status'], "check {$no} is skipped here");
            } else {
                $this->assertSame('PASS', $row['status'], "check {$no} {$row['test']}: {$row['detail']}");
            }
        }
    }

    public function test_a_wrong_key_fails_check_4_and_the_other_endpoint_checks(): void
    {
        $rows = (new ErpAcceptance(new ErpClient(fn () => null, null, 'https://erp.test', 'wrong-key'), 'https://erp.test'))->run(false, false);
        $by = collect($rows)->keyBy('no');

        $this->assertSame('FAIL', $by[4]['status']);
        $this->assertSame('HTTP 401', $by[4]['detail']);
        $this->assertSame('PASS', $by[5]['status'], 'an invalid key is still refused with 401');
        $this->assertSame('FAIL', $by[6]['status']);
    }

    public function test_the_rate_limit_check_sees_a_429_when_asked_to(): void
    {
        $rows = $this->run20(true);

        $this->assertSame('PASS', $rows[18]['status'], $rows[18]['detail']);
    }

    public function test_the_command_prints_the_table_and_fails_only_when_a_check_fails(): void
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('erp_settings')) {
            $this->markTestSkipped('Needs the ERP migrations.');
        }
        DB::table('erp_settings')->delete();
        ErpSetting::create(['api_key' => self::KEY, 'base_url' => 'https://erp.test', 'enabled' => false]);

        $code = Artisan::call('erp:check', ['--no-network' => true]);
        $out = Artisan::output();

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Valid API key', $out);
        $this->assertStringContainsString('passed', $out);
        $this->assertStringNotContainsString(self::KEY, $out);

        ErpSetting::current()->forceFill(['api_key' => 'wrong-key'])->save();
        Cache::flush();
        $this->assertSame(1, Artisan::call('erp:check', ['--no-network' => true]));
    }

    public function test_the_command_says_so_when_there_is_no_key(): void
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('erp_settings')) {
            $this->markTestSkipped('Needs the ERP migrations.');
        }
        DB::table('erp_settings')->delete();
        config(['erp.api_key' => null]);

        $this->assertSame(1, Artisan::call('erp:check', ['--no-network' => true]));
        $this->assertStringContainsString('key is not saved', Artisan::output());
    }

    public function test_the_mock_sync_command_fills_the_records_for_a_local_look_and_refuses_a_real_key(): void
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('erp_records')) {
            $this->markTestSkipped('Needs the ERP migrations.');
        }
        DB::table('erp_records')->delete();
        DB::table('erp_settings')->delete();

        $this->assertSame(0, Artisan::call('erp:mock-sync'));
        $this->assertSame(620, ErpRecord::where('resource', 'customers')->count());
        $this->assertSame(24, ErpRecord::where('resource', 'truck-mixers')->count());
        $this->assertSame(8, ErpRecord::where('resource', 'pumps')->count());
        $this->assertSame(0, DB::table('erp_settings')->count(), 'nothing is saved in the settings');

        ErpSetting::create(['api_key' => 'a-real-key']);
        $this->assertSame(1, Artisan::call('erp:mock-sync'));
        $this->assertStringContainsString('real ERP key', Artisan::output());
        $this->assertSame(1, Artisan::call('erp:mock-sync', ['--clear' => true]), 'records are not removed while a real key is saved');
        $this->assertGreaterThan(0, ErpRecord::count());

        ErpSetting::query()->delete();
        $this->assertSame(0, Artisan::call('erp:mock-sync', ['--clear' => true]));
        $this->assertSame(0, ErpRecord::count());
    }

    public function test_explore_shows_what_the_erp_gives_without_writing_anything(): void
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('erp_settings')) {
            $this->markTestSkipped('Needs the ERP migrations.');
        }
        DB::table('erp_settings')->delete();
        ErpSetting::create(['api_key' => self::KEY, 'base_url' => 'https://erp.test', 'enabled' => false]);
        $before = ErpRecord::count();
        $sections = (new \App\Services\Erp\ErpExplore(new ErpClient(fn () => null, null, 'https://erp.test', self::KEY)))->run();

        $text = collect($sections)->map(fn ($lines, $title) => $title . "
" . implode("
", $lines))->implode("
");
        $this->assertStringContainsString('customers', $text);
        $this->assertStringContainsString('RMBG 310, RMBR 310', $text);
        $this->assertStringContainsString('SALES_CUS_CUSTOMER_STATUS ACTIVE 620', $text);
        $this->assertStringContainsString('current station', $text);
        $this->assertStringContainsString('transferred (current station is not the registered one): 1', $text, 'the first mock truck was transferred');
        $this->assertStringContainsString('SALES_PM_MOBNO_1 filled 40', $text);
        $this->assertStringContainsString('product codes in more than one company context', $text);
        $this->assertStringContainsString('No created or updated date field in the truck-mixers records', $text, 'the mock trucks have no updated-date field, and it says so');
        $this->assertSame($before, ErpRecord::count(), 'nothing is written');

        Cache::flush();
        $this->assertSame(0, Artisan::call('erp:explore'));
        $this->assertStringContainsString('How many ERP records match one of ours', Artisan::output());
        $this->assertStringNotContainsString(self::KEY, Artisan::output());
    }

    public function test_the_mock_option_runs_the_checks_and_the_look_without_a_key(): void
    {
        DB::table('erp_settings')->delete();
        config(['erp.api_key' => null]);

        $this->assertSame(0, Artisan::call('erp:check', ['--mock' => true]));
        $this->assertStringContainsString('16 passed, 0 failed, 4 skipped', Artisan::output());
        $this->assertSame(0, Artisan::call('erp:explore', ['--mock' => true]));
        $this->assertStringContainsString('customers', Artisan::output());
    }
}
