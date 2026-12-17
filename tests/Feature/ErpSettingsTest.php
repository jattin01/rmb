<?php

namespace Tests\Feature;

use App\Http\Controllers\Erp\ErpMockController;
use App\Models\ErpCompanyMap;
use App\Models\ErpSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Settings > ERP: the one connection (address, key stored encrypted and never shown), the company each ERP company code
 * belongs to, and the test read against the (mock) ERP.
 * Runs on the local copy of the database inside a transaction that is rolled back:
 *   php artisan test tests/Feature/ErpSettingsTest.php
 */
class ErpSettingsTest extends TestCase
{
    use DatabaseTransactions;

    private const KEY = 'erp-key-7731';

    private User $admin;
    private int $companyId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::find(1);
        $this->companyId = (int) ($this->admin?->access_rights->pluck('group_company_id')->first() ?? 0);
        if (! $this->admin || ! $this->companyId) {
            $this->markTestSkipped('Needs user 1 with a company in the local database copy.');
        }
        if (! \Illuminate\Support\Facades\Schema::hasTable('erp_settings')) {
            $this->markTestSkipped('Run the ERP settings migration first.');
        }
        DB::table('erp_settings')->delete();
        DB::table('erp_company_maps')->delete();
        Cache::flush();
        config(['erp.base_url' => 'https://erp.test', 'erp.api_key' => null, 'erp.mock.key' => self::KEY]);
        $this->fakeErp();
    }

    /** Every ERP request goes to the mock controller. */
    private function fakeErp(): void
    {
        Http::fake(function (ClientRequest $request) {
            $parts = parse_url($request->url());
            parse_str($parts['query'] ?? '', $query);
            $resource = basename($parts['path']);
            $inner = Request::create('/x', 'GET', $query, [], [], ['HTTP_X_API_KEY' => $request->header('X-API-Key')[0] ?? '']);
            $response = app(ErpMockController::class)->index($inner, $resource);

            return Http::response($response->getContent(), $response->getStatusCode());
        });
    }

    private function save(array $fields = []): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->admin)->put(route('settings.erp.update'), $fields);
    }

    public function test_the_page_shows_the_connection_and_the_two_company_codes(): void
    {
        $this->actingAs($this->admin)->get(route('settings.erp'))->assertOk()
            ->assertSee('ERP key')->assertSee('RMBG')->assertSee('RMBR')->assertSee('Test connection');
    }

    public function test_the_settings_home_links_to_it(): void
    {
        $this->actingAs($this->admin)->get(route('settings.home'))->assertOk()->assertSee(route('settings.erp'), false);
    }

    public function test_the_key_is_stored_encrypted_and_never_shown(): void
    {
        $this->save(['api_key' => self::KEY, 'base_url' => 'https://erp.test/', 'enabled' => 1])->assertRedirect(route('settings.erp'));

        $raw = DB::table('erp_settings')->value('api_key');
        $this->assertNotSame(self::KEY, $raw);
        $this->assertStringNotContainsString(self::KEY, (string) $raw);
        $this->assertSame(self::KEY, ErpSetting::current()->api_key);
        $this->assertSame('https://erp.test', ErpSetting::current()->base_url, 'the trailing slash is dropped');
        $this->assertTrue(ErpSetting::current()->enabled);

        $this->actingAs($this->admin)->get(route('settings.erp'))->assertOk()->assertDontSee(self::KEY)->assertSee('Saved. Leave empty to keep it.');
    }

    public function test_an_empty_key_field_keeps_the_saved_key(): void
    {
        $this->save(['api_key' => self::KEY]);
        $this->save(['api_key' => '', 'enabled' => 1]);

        $this->assertSame(self::KEY, ErpSetting::current()->api_key);
    }

    public function test_the_key_in_the_env_is_used_when_none_is_saved(): void
    {
        config(['erp.api_key' => 'env-key-1']);

        $this->assertSame('env-key-1', ErpSetting::current()->key());
        $this->save(['api_key' => self::KEY]);
        $this->assertSame(self::KEY, ErpSetting::current()->key());
    }

    public function test_each_erp_company_code_is_mapped_to_a_company_of_the_user(): void
    {
        $this->save(['companies' => ['RMBG' => $this->companyId, 'RMBR' => '']])->assertSessionHasNoErrors();

        $this->assertSame([$this->companyId], array_values(ErpCompanyMap::companyIds()));
        $this->assertSame($this->companyId, ErpCompanyMap::companyIds()['RMBG']);
        $this->assertArrayNotHasKey('RMBR', ErpCompanyMap::companyIds());

        $this->save(['companies' => ['RMBG' => '', 'RMBR' => $this->companyId]]);
        $this->assertSame(['RMBR'], array_keys(ErpCompanyMap::companyIds()), 'a mapping can be changed and cleared');
    }

    public function test_a_company_the_user_does_not_manage_is_refused(): void
    {
        $this->save(['companies' => ['RMBG' => 999999]])->assertSessionHasErrors('companies.RMBG');

        $this->assertSame([], ErpCompanyMap::companyIds());
    }

    public function test_only_the_two_rmb_company_codes_can_be_mapped(): void
    {
        $this->save(['companies' => ['XYZ' => $this->companyId]]);

        $this->assertSame([], DB::table('erp_company_maps')->where('erp_company_code', 'XYZ')->pluck('id')->all());
    }

    public function test_the_test_reads_one_record_of_each_resource_and_keeps_the_counts(): void
    {
        $this->save(['api_key' => self::KEY]);

        $this->actingAs($this->admin)->post(route('settings.erp.test'))->assertRedirect(route('settings.erp'));

        $s = ErpSetting::current();
        $this->assertTrue($s->last_test_ok);
        $this->assertSame(620, $s->last_test_counts['customers']);
        $this->assertSame(40, $s->last_test_counts['projects']);
        $this->assertSame(6, $s->last_test_counts['mixes']);
        $this->assertSame(24, $s->last_test_counts['truck-mixers']);
        $this->assertSame(8, $s->last_test_counts['pumps']);
        Http::assertSentCount(5);
        $this->actingAs($this->admin)->get(route('settings.erp'))->assertSee('620')->assertSee('Last test');
    }

    public function test_a_refused_key_is_reported_without_the_key(): void
    {
        $this->save(['api_key' => 'wrong-key-5512']);

        $this->actingAs($this->admin)->post(route('settings.erp.test'))->assertRedirect(route('settings.erp'));

        $s = ErpSetting::current();
        $this->assertFalse($s->last_test_ok);
        $this->assertStringContainsString('401', $s->last_test_message);
        $this->assertStringNotContainsString('wrong-key-5512', $s->last_test_message);
        $this->assertNull($s->last_test_counts);
        $this->actingAs($this->admin)->get(route('settings.erp'))->assertDontSee('wrong-key-5512');
    }

    public function test_the_test_without_a_key_says_so_and_calls_nothing(): void
    {
        $this->actingAs($this->admin)->post(route('settings.erp.test'))->assertRedirect(route('settings.erp'));

        Http::assertNothingSent();
        $this->assertNull(ErpSetting::current()->last_test_at, 'nothing was tested, so nothing is recorded');
    }

    public function test_the_screen_needs_a_signed_in_user(): void
    {
        $this->get(route('settings.erp'))->assertRedirect();
        $this->put(route('settings.erp.update'), ['api_key' => 'x'])->assertRedirect();
        $this->post(route('settings.erp.test'))->assertRedirect();

        $this->assertSame(0, DB::table('erp_settings')->count());
    }
}
