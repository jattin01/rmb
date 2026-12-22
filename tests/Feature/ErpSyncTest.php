<?php

namespace Tests\Feature;

use App\Http\Controllers\Erp\ErpMockController;
use App\Models\ErpCompanyMap;
use App\Models\ErpRecord;
use App\Models\ErpSetting;
use App\Models\User;
use App\Services\Erp\ErpClient;
use App\Services\Erp\ErpSync;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The ERP sync of customers, projects and mixes (against the mock ERP) and the screen that lists what it read:
 * what is stored, what is linked by itself and what is left for a person, what happens when records go away or the
 * ERP fails, and that nothing in our own customers, projects and products is changed.
 * Runs on the local copy of the database inside a transaction that is rolled back:
 *   php artisan test tests/Feature/ErpSyncTest.php
 */
class ErpSyncTest extends TestCase
{
    use DatabaseTransactions;

    private const KEY = 'erp-key-7731';

    private User $admin;
    private int $rmbg;
    private int $rmbr;
    /** @var int|null the mock gives only this many customers (the rest "left the ERP") */
    private ?int $customerLimit = null;
    /** @var bool the second page of customers fails with a server error */
    private bool $breakPageTwo = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::find(1);
        if (! $this->admin || ! \Illuminate\Support\Facades\Schema::hasTable('erp_records') || DB::table('group_companies')->count() < 2) {
            $this->markTestSkipped('Needs user 1, two companies and the ERP migrations in the local database copy.');
        }
        [$this->rmbg, $this->rmbr] = DB::table('group_companies')->orderBy('id')->limit(2)->pluck('id')->all();
        foreach (['erp_records', 'erp_settings', 'erp_company_maps'] as $table) {
            DB::table($table)->delete();
        }
        Cache::flush();
        config(['erp.base_url' => 'https://erp.test', 'erp.api_key' => self::KEY, 'erp.mock.key' => self::KEY, 'erp.retries' => 1]);
        ErpCompanyMap::create(['erp_company_code' => 'RMBG', 'group_company_id' => $this->rmbg]);
        ErpCompanyMap::create(['erp_company_code' => 'RMBR', 'group_company_id' => $this->rmbr]);
        $this->customerLimit = null;
        $this->breakPageTwo = false;
        $this->fakeErp();
    }

    private function fakeErp(): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(function (ClientRequest $request) {
            $parts = parse_url($request->url());
            parse_str($parts['query'] ?? '', $query);
            $resource = basename($parts['path']);
            if ($this->breakPageTwo && $resource === 'customers' && (int) ($query['offset'] ?? 0) > 0) {
                return Http::response('{}', 500);
            }
            $inner = Request::create('/x', 'GET', $query, [], [], ['HTTP_X_API_KEY' => $request->header('X-API-Key')[0] ?? '']);
            $response = app(ErpMockController::class)->index($inner, $resource);
            $body = $response->getContent();
            if ($this->customerLimit !== null && $resource === 'customers' && $response->getStatusCode() === 200) {
                $json = json_decode($body, true);
                $before = count($json['data']);
                $json['data'] = array_values(array_filter($json['data'], fn ($r) => (int) substr($r['SALES_CUS_CUSTOMER_NAME'], 14) <= $this->customerLimit));
                // the total of the whole list (all pages), less the rows this page lost
                $json['total'] -= $before - count($json['data']);
                $body = json_encode($json);
            }

            return Http::response($body, $response->getStatusCode());
        });
    }

    private function sync(?array $only = null): array
    {
        return (new ErpSync(ErpClient::forSettings(ErpSetting::current())))->run($this->settings(), $only);
    }

    private function settings(): ErpSetting
    {
        return ErpSetting::current()->exists ? ErpSetting::current() : tap(new ErpSetting(['enabled' => true]), fn ($s) => $s->save());
    }

    private function customer(string $name, string $code, array $companies): int
    {
        $id = DB::table('customers')->insertGetId(['code' => $code, 'name' => $name, 'type' => 'Credit', 'contact_person' => 'x', 'email_id' => 'x@x.com', 'mobile_no' => '500000000', 'status' => 'Active', 'created_at' => now(), 'updated_at' => now()]);
        foreach ($companies as $company) {
            DB::table('customer_group_companies')->insert(['customer_id' => $id, 'group_id' => 1, 'group_company_id' => $company, 'status' => 'Active', 'created_at' => now(), 'updated_at' => now()]);
        }

        return $id;
    }

    private function project(string $name, string $code): int
    {
        return DB::table('customer_projects')->insertGetId(['customer_id' => DB::table('customers')->value('id'), 'code' => $code, 'name' => $name, 'type' => 'Commercial', 'status' => 'Active', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function product(string $name, string $code, int $company): int
    {
        return DB::table('products')->insertGetId(['group_company_id' => $company, 'code' => $code, 'name' => $name, 'status' => 'Active', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function linkOf(string $resource, string $company, string $code): ?ErpRecord
    {
        return ErpRecord::where(['resource' => $resource, 'erp_company_code' => $company, 'erp_code' => $code])->first();
    }

    public function test_it_stores_every_customer_project_and_mix_the_erp_gave(): void
    {
        $r = $this->sync();

        $this->assertTrue($r['ok'], $r['message']);
        $this->assertSame(620, ErpRecord::where('resource', 'customers')->count());
        $this->assertSame(40, ErpRecord::where('resource', 'projects')->count());
        $this->assertSame(7, ErpRecord::where('resource', 'mixes')->count());
        $this->assertSame(620, $r['resources']['customers']['read']);
        $this->assertSame(620, $r['resources']['customers']['new']);
        $first = $this->linkOf('customers', 'RMBG', 'C00001');
        $this->assertSame('Mock Customer 1', $first->name);
        $this->assertSame('RMBG', $first->data['AD_BR_CODE']);
        $this->assertSame('ACTIVE', $first->erp_status, 'the status is kept as the ERP gives it (ACTIVE, INACTIVE or BLOCKED)');
        $this->assertNotNull($this->linkOf('customers', 'RMBR', 'C00001'), 'the same code in the other company is another customer');
    }

    public function test_it_changes_nothing_in_our_customers_projects_and_products(): void
    {
        $this->customer('Mock Customer 1', 'RMB1', [$this->rmbg]);
        $before = [DB::table('customers')->count(), DB::table('customer_projects')->count(), DB::table('products')->count(), md5(json_encode(DB::table('customers')->orderBy('id')->get()))];

        $this->sync();

        $this->assertSame($before, [DB::table('customers')->count(), DB::table('customer_projects')->count(), DB::table('products')->count(), md5(json_encode(DB::table('customers')->orderBy('id')->get()))]);
    }

    public function test_a_customer_is_linked_by_name_in_its_own_company_only(): void
    {
        $rmbgOne = $this->customer('MOCK  customer 1.', 'RMB-A', [$this->rmbg]);   // same name, other spelling
        $rmbrTwo = $this->customer('Mock Customer 2', 'RMB-B', [$this->rmbr]);
        $wrongCompany = $this->customer('Mock Customer 3', 'RMB-C', [$this->rmbr]);   // ERP customer 3 is RMBG's

        $r = $this->sync(['customers']);

        $one = $this->linkOf('customers', 'RMBG', 'C00001');
        $this->assertSame($rmbgOne, $one->local_id);
        $this->assertSame('customer', $one->local_type);
        $this->assertSame('auto', $one->link_source);
        $this->assertSame($rmbrTwo, $this->linkOf('customers', 'RMBR', 'C00001')->local_id);
        $this->assertNull($this->linkOf('customers', 'RMBG', 'C00002')->local_id);
        $this->assertSame(2, $r['resources']['customers']['linked']);
        $this->assertNotContains($wrongCompany, ErpRecord::where('resource', 'customers')->pluck('local_id')->all());
    }

    public function test_a_customer_with_no_company_at_all_can_be_either_companys(): void
    {
        $id = $this->customer('Mock Customer 5', 'RMB-X', []);

        $this->sync(['customers']);

        $this->assertSame($id, $this->linkOf('customers', 'RMBG', 'C00003')->local_id);
    }

    public function test_a_customer_with_no_company_is_not_linked_by_name_when_the_other_company_has_the_same_name(): void
    {
        $this->sync(['customers']);
        // The other company has a customer with the same name (RMB keeps separate customer records per company).
        ErpRecord::where(['resource' => 'customers', 'erp_company_code' => 'RMBR', 'erp_code' => 'C00001'])->update(['name' => 'Mock Customer 5']);
        $this->customer('Mock Customer 5', 'RMB-X', []);

        $this->sync(['customers']);

        $record = $this->linkOf('customers', 'RMBG', 'C00003');   // Mock Customer 5
        $this->assertNull($record->local_id);
        $this->assertSame('ambiguous', $record->issue);
    }

    public function test_the_records_screen_shows_the_erp_status_and_the_deleted_flag(): void
    {
        $this->sync(['customers']);
        $record = $this->linkOf('customers', 'RMBG', 'C00001');
        $data = $record->data;
        $data['SALES_CUS_DELETESTATUS'] = 1;
        $record->forceFill(['erp_status' => 'BLOCKED', 'data' => $data])->save();

        $page = $this->actingAs($this->admin)->get(route('settings.erp.records', ['q' => 'C00001', 'show' => 'all']));

        $page->assertOk()->assertSee('ERP status')->assertSee('BLOCKED')->assertSee('Deleted in the ERP')->assertSee('ACTIVE');
    }

    public function test_two_customers_with_the_same_name_are_not_linked_by_guessing(): void
    {
        $this->customer('Mock Customer 1', 'RMB-A', [$this->rmbg]);
        $this->customer('Mock Customer 1', 'RMB-B', [$this->rmbg]);

        $this->sync(['customers']);

        $record = $this->linkOf('customers', 'RMBG', 'C00001');
        $this->assertNull($record->local_id);
        $this->assertSame('ambiguous', $record->issue);
    }

    public function test_a_code_that_matches_with_another_name_is_left_for_a_person(): void
    {
        $this->project('A completely different project', 'P00001');
        $byName = $this->project('Mock Project 2', 'OLD-2');

        $this->sync(['projects']);

        $same = $this->linkOf('projects', 'RMBG', 'P00001');
        $this->assertNull($same->local_id);
        $this->assertSame('code_name_differ', $same->issue);
        $this->assertSame($byName, $this->linkOf('projects', 'RMBR', 'P00002')->local_id);
    }

    public function test_a_mix_is_linked_by_its_code_in_its_own_company(): void
    {
        $mine = $this->product('Our name for C30', 'MXC30', $this->rmbg);
        $this->product('Other company C40', 'MXC40', $this->rmbr);

        $this->sync(['mixes']);

        // A mix is identified by its product company, product code and contract company (RMB, 17 Dec 2026).
        $this->assertSame($mine, $this->linkOf('mixes', 'RMBG', 'RMBG|MXC30|RMBG')->local_id);
        $this->assertSame('product', $this->linkOf('mixes', 'RMBG', 'RMBG|MXC30|RMBG')->local_type);
        $this->assertNull($this->linkOf('mixes', 'RMBG', 'RMBG|MXC40|RMBG')->local_id, 'MXC40 here belongs to the other company');
        $this->assertNull($this->linkOf('mixes', 'RMBR', 'RMBR|MXC30|RMBR')->local_id);
        $this->assertNotNull($this->linkOf('mixes', 'RMBR', 'RMBR|MXC40|RMBR')->local_id);
    }

    public function test_the_same_product_code_for_another_contract_company_is_another_mix(): void
    {
        $mine = $this->product('Our C30', 'MXC30', $this->rmbg);

        $this->sync(['mixes']);

        $one = $this->linkOf('mixes', 'RMBG', 'RMBG|MXC30|RMBG');
        $two = $this->linkOf('mixes', 'RMBG', 'RMBG|MXC30|RMBR');
        $this->assertNotNull($two, 'a second record, not the first one overwritten');
        $this->assertSame('RMBR', $two->data['CONTRACT_COMPANY']);
        $this->assertSame('RMBG', $one->data['CONTRACT_COMPANY']);
        $this->assertSame(2, ErpRecord::where(['resource' => 'mixes', 'erp_company_code' => 'RMBG'])->where('name', 'like', 'Mock mix C30%')->count());
        // Both could be our one product: only one is linked by itself, the other is left for a person.
        $linked = collect([$one, $two])->filter(fn ($r) => $r->local_id === $mine);
        $this->assertCount(1, $linked);
        $this->assertSame('ambiguous', collect([$one, $two])->first(fn ($r) => $r->local_id === null)->issue);
    }

    public function test_a_company_code_that_is_not_chosen_keeps_its_records_and_matches_none(): void
    {
        $this->customer('Mock Customer 2', 'RMB-B', [$this->rmbr]);
        ErpCompanyMap::where('erp_company_code', 'RMBR')->update(['group_company_id' => null]);

        $r = $this->sync(['customers']);

        $this->assertSame(310, ErpRecord::where('resource', 'customers')->where('erp_company_code', 'RMBR')->count());
        $this->assertSame(0, ErpRecord::where('erp_company_code', 'RMBR')->whereNotNull('local_id')->count());
        $this->assertSame(310, ErpRecord::where('erp_company_code', 'RMBR')->where('issue', 'company_not_chosen')->count());
        $this->assertSame(310, $r['resources']['customers']['not_chosen']);

        ErpCompanyMap::where('erp_company_code', 'RMBR')->update(['group_company_id' => $this->rmbr]);
        $this->sync(['customers']);
        $this->assertNotNull($this->linkOf('customers', 'RMBR', 'C00001')->local_id, 'choosing the company links them on the next read');
        $this->assertNull($this->linkOf('customers', 'RMBR', 'C00001')->issue);
    }

    public function test_a_second_read_changes_nothing_and_keeps_links_made_by_hand(): void
    {
        $this->sync();
        $mine = $this->customer('Not the same name at all', 'RMB-H', [$this->rmbg]);
        $this->linkOf('customers', 'RMBG', 'C00001')->forceFill(['local_type' => 'customer', 'local_id' => $mine, 'link_source' => 'manual'])->save();

        $r = $this->sync();

        $this->assertSame(0, $r['resources']['customers']['new']);
        $this->assertSame(0, $r['resources']['customers']['changed']);
        $this->assertSame(0, $r['resources']['customers']['removed']);
        $this->assertSame(620, ErpRecord::where('resource', 'customers')->count());
        $this->assertSame([$mine, 'manual'], [$this->linkOf('customers', 'RMBG', 'C00001')->local_id, $this->linkOf('customers', 'RMBG', 'C00001')->link_source]);
    }

    public function test_a_record_that_leaves_the_erp_is_marked_gone_and_comes_back_when_it_returns(): void
    {
        $this->sync(['customers']);
        $this->customerLimit = 600;

        $r = $this->sync(['customers']);

        $this->assertSame(20, $r['resources']['customers']['removed']);
        $this->assertSame(20, ErpRecord::where('resource', 'customers')->whereNotNull('removed_at')->count());
        $this->assertSame(620, ErpRecord::where('resource', 'customers')->count(), 'never deleted');

        $this->customerLimit = null;
        $r = $this->sync(['customers']);

        $this->assertSame(20, $r['resources']['customers']['changed']);
        $this->assertSame(0, ErpRecord::where('resource', 'customers')->whereNotNull('removed_at')->count());
    }

    public function test_a_changed_record_is_updated(): void
    {
        $this->sync(['customers']);
        ErpRecord::where(['resource' => 'customers', 'erp_company_code' => 'RMBG', 'erp_code' => 'C00001'])->update(['data_hash' => 'old', 'name' => 'Old name']);

        $r = $this->sync(['customers']);

        $this->assertSame(1, $r['resources']['customers']['changed']);
        $this->assertSame('Mock Customer 1', $this->linkOf('customers', 'RMBG', 'C00001')->name);
    }

    public function test_a_read_that_fails_half_way_removes_nothing(): void
    {
        config(['erp.page_size' => 100]);   // 310 customers a company: four pages, and the second fails
        $this->sync(['customers']);
        $this->breakPageTwo = true;

        $r = $this->sync(['customers']);

        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('500', $r['message']);
        $this->assertSame(0, ErpRecord::where('resource', 'customers')->whereNotNull('removed_at')->count());
        $setting = ErpSetting::current();
        $this->assertFalse($setting->last_sync_ok);
        $this->assertStringNotContainsString(self::KEY, $setting->last_sync_message);
    }

    public function test_a_refused_key_stops_with_a_plain_message_and_records_it(): void
    {
        config(['erp.mock.key' => 'another']);

        $r = $this->sync();

        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('401', $r['message']);
        $this->assertSame(0, ErpRecord::count());
        $this->assertFalse(ErpSetting::current()->last_sync_ok);
    }

    public function test_the_result_is_kept_as_the_last_sync(): void
    {
        $this->sync();

        $s = ErpSetting::current();
        $this->assertTrue($s->last_sync_ok);
        $this->assertNotNull($s->last_sync_at);
        $this->assertStringContainsString('customers: 620 read', $s->last_sync_message);
    }

    public function test_the_command_reads_only_when_it_is_switched_on_or_forced(): void
    {
        ErpSetting::create(['api_key' => self::KEY, 'enabled' => false]);

        Artisan::call('erp:sync');
        $this->assertSame(0, ErpRecord::count());
        $this->assertStringContainsString('switched off', Artisan::output());

        $this->assertSame(0, Artisan::call('erp:sync', ['resource' => ['mixes'], '--force' => true]));
        $this->assertSame(7, ErpRecord::where('resource', 'mixes')->count());
        $this->assertSame(0, ErpRecord::where('resource', 'customers')->count());

        ErpSetting::current()->forceFill(['enabled' => true])->save();
        Artisan::call('erp:sync');
        $this->assertSame(620, ErpRecord::where('resource', 'customers')->count());
        $this->assertSame(1, Artisan::call('erp:sync', ['resource' => ['users']]));
    }

    public function test_sync_now_reads_and_goes_back_to_the_settings(): void
    {
        ErpSetting::create(['api_key' => self::KEY, 'enabled' => true]);

        $this->actingAs($this->admin)->post(route('settings.erp.sync'))->assertRedirect(route('settings.erp'));

        $this->assertSame(620, ErpRecord::where('resource', 'customers')->count());
        $this->actingAs($this->admin)->get(route('settings.erp'))->assertOk()->assertSee('Read from the ERP now')->assertSee('0 / 620')->assertSee('Last sync');
    }

    public function test_sync_now_without_a_key_calls_nothing(): void
    {
        config(['erp.api_key' => null]);

        $this->actingAs($this->admin)->post(route('settings.erp.sync'))->assertRedirect(route('settings.erp'));

        Http::assertNothingSent();
    }

    public function test_the_records_screen_lists_the_unlinked_first_and_can_search(): void
    {
        $this->customer('Mock Customer 1', 'RMB-A', [$this->rmbg]);
        $this->sync(['customers']);

        $this->actingAs($this->admin)->get(route('settings.erp.records'))->assertOk()
            ->assertSee('1 of 620 are linked')->assertSee('Mock Customer 101')->assertDontSee('Unlink');
        $this->actingAs($this->admin)->get(route('settings.erp.records', ['show' => 'linked']))->assertOk()->assertSee('Mock Customer 1')->assertSee('Unlink');
        $this->actingAs($this->admin)->get(route('settings.erp.records', ['show' => 'all', 'q' => 'C00007']))->assertOk()->assertSee('Mock Customer 13')->assertDontSee('Mock Customer 2<');
    }

    public function test_a_person_links_and_unlinks_by_hand(): void
    {
        $mine = $this->customer('Another name', 'RMB-A', [$this->rmbg]);
        $this->sync(['customers']);
        $record = $this->linkOf('customers', 'RMBG', 'C00001');

        $this->actingAs($this->admin)->post(route('settings.erp.link', $record->id), ['local' => "Another name [RMB-A] #{$mine}"])->assertRedirect();
        $record->refresh();
        $this->assertSame([$mine, 'manual', null], [$record->local_id, $record->link_source, $record->issue]);

        $this->actingAs($this->admin)->delete(route('settings.erp.unlink', $record->id))->assertRedirect();
        $this->assertNull($record->refresh()->local_id);
    }

    public function test_a_link_to_something_that_is_not_ours_is_refused(): void
    {
        $this->sync(['customers']);
        $record = $this->linkOf('customers', 'RMBG', 'C00001');

        foreach (['', 'no number here', 'Ghost #99999999'] as $value) {
            $this->actingAs($this->admin)->post(route('settings.erp.link', $record->id), ['local' => $value]);
            $this->assertNull($record->refresh()->local_id, "'{$value}' must not link");
        }
    }

    public function test_the_records_screen_needs_a_signed_in_user(): void
    {
        $this->get(route('settings.erp.records'))->assertRedirect();
        $this->post(route('settings.erp.sync'))->assertRedirect();
    }
}
