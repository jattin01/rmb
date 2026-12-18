<?php

namespace Tests\Feature;

use App\Http\Controllers\Erp\ErpMockController;
use App\Models\ErpCompanyMap;
use App\Models\ErpRecord;
use App\Models\ErpSetting;
use App\Models\ErpStationMap;
use App\Models\User;
use App\Services\Erp\ErpClient;
use App\Services\Erp\ErpSync;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The ERP's trucks and pumps (against the mock ERP): they are kept with their station codes, the company comes from the
 * station chosen in Settings > ERP, and one of ours is linked by the fleet number in the ERP field chosen there.
 * Runs on the local copy of the database inside a transaction that is rolled back:
 *   php artisan test tests/Feature/ErpFleetTest.php
 */
class ErpFleetTest extends TestCase
{
    use DatabaseTransactions;

    private const KEY = 'erp-key-7731';

    private User $admin;
    private int $rmbg;
    private int $rmbr;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::find(1);
        if (! $this->admin || ! \Illuminate\Support\Facades\Schema::hasTable('erp_station_maps') || DB::table('group_companies')->count() < 2) {
            $this->markTestSkipped('Needs user 1, two companies and the ERP migrations in the local database copy.');
        }
        [$this->rmbg, $this->rmbr] = DB::table('group_companies')->orderBy('id')->limit(2)->pluck('id')->all();
        foreach (['erp_records', 'erp_settings', 'erp_company_maps', 'erp_station_maps'] as $table) {
            DB::table($table)->delete();
        }
        Cache::flush();
        config(['erp.base_url' => 'https://erp.test', 'erp.api_key' => self::KEY, 'erp.mock.key' => self::KEY, 'erp.retries' => 1]);
        ErpCompanyMap::create(['erp_company_code' => 'RMBG', 'group_company_id' => $this->rmbg]);
        ErpCompanyMap::create(['erp_company_code' => 'RMBR', 'group_company_id' => $this->rmbr]);
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(function (ClientRequest $request) {
            $parts = parse_url($request->url());
            parse_str($parts['query'] ?? '', $query);
            $resource = basename($parts['path']);
            $inner = Request::create('/x', 'GET', $query, [], [], ['HTTP_X_API_KEY' => $request->header('X-API-Key')[0] ?? '']);
            $response = app(ErpMockController::class)->index($inner, $resource);

            return Http::response($response->getContent(), $response->getStatusCode());
        });
    }

    private function settings(?string $field = 'FA_FAM_REF_CODE'): ErpSetting
    {
        $s = ErpSetting::current();
        $s->forceFill(['enabled' => true, 'fleet_number_field' => $field])->save();

        return $s;
    }

    private function sync(?string $field = 'FA_FAM_REF_CODE', array $only = ['truck-mixers', 'pumps']): array
    {
        $s = $this->settings($field);

        return (new ErpSync(ErpClient::forSettings($s)))->run($s, $only);
    }

    private function truck(string $name, int $company): int
    {
        return DB::table('transit_mixers')->insertGetId(['group_company_id' => $company, 'truck_name' => $name, 'registration_no' => 'REG-' . $name . '-' . uniqid(), 'truck_capacity' => 8, 'loading_time' => 10, 'status' => 'Active', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function pump(string $name, int $company): int
    {
        return DB::table('pumps')->insertGetId(['group_company_id' => $company, 'pump_name' => $name, 'pump_capacity' => 30, 'status' => 'Active', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function map(string $station, ?int $company, ?int $plant = null): void
    {
        ErpStationMap::updateOrCreate(['station_code' => $station], ['group_company_id' => $company, 'company_location_id' => $plant]);
    }

    private function record(string $resource, string $code): ?ErpRecord
    {
        return ErpRecord::where(['resource' => $resource, 'erp_company_code' => 'FLEET', 'erp_code' => $code])->first();
    }

    public function test_it_keeps_every_truck_and_pump_with_its_stations_and_no_company(): void
    {
        $r = $this->sync();

        $this->assertTrue($r['ok'], $r['message']);
        $this->assertSame(24, ErpRecord::where('resource', 'truck-mixers')->count());
        $this->assertSame(8, ErpRecord::where('resource', 'pumps')->count());
        $truck = $this->record('truck-mixers', 'TM0001');
        $this->assertSame('Mock MIXER 1', $truck->name);
        $this->assertSame('MOCKTM-101', $truck->data['FA_FAM_REF_CODE']);
        $this->assertArrayHasKey('SALES_STN_STATION_CODE', $truck->data);
        $this->assertArrayHasKey('SALES_STN_STATION_CODE_CURRENT', $truck->data);
        $this->assertArrayNotHasKey('AD_BR_CODE', $truck->data);
    }

    public function test_nothing_is_linked_until_the_stations_have_a_company(): void
    {
        $this->truck('MOCKTM-101', $this->rmbg);

        $this->sync(null);

        $this->assertSame(0, ErpRecord::whereNotNull('local_id')->count());
        $this->assertSame('station_not_mapped', $this->record('truck-mixers', 'TM0001')->issue);
    }

    public function test_the_tm_code_and_the_tm_reference_are_both_compared_by_default(): void
    {
        $byReference = $this->truck('mocktm 101', $this->rmbg);   // the TM Reference MOCKTM-101
        $byCode = $this->truck('tm0002', $this->rmbg);             // the TM Code TM0002
        $this->sync(null);
        foreach (['S1', 'S2', 'S3'] as $station) {
            $this->map($station, $this->rmbg);
        }

        $this->sync(null);   // no field chosen: both

        $this->assertSame($byReference, $this->record('truck-mixers', 'TM0001')->local_id);
        $this->assertSame($byCode, $this->record('truck-mixers', 'TM0002')->local_id);
    }

    public function test_the_company_is_the_one_of_the_current_station_not_the_registered_one(): void
    {
        $mine = $this->truck('MOCKTM-101', $this->rmbg);
        $this->sync(null);
        $unit = $this->record('truck-mixers', 'TM0001');
        $this->assertSame('S1', $unit->data['SALES_STN_STATION_CODE'], 'registered in S1');
        $this->assertSame('S2', $unit->data[\App\Services\Erp\ErpSync::STATION_FIELD], 'transferred to S2');

        $this->map('S1', $this->rmbr);   // where it was registered: the other company
        $this->map('S2', $this->rmbg);   // where it is now
        $this->sync(null);

        $this->assertSame($mine, $this->record('truck-mixers', 'TM0001')->local_id);
    }

    public function test_a_linked_unit_that_is_transferred_to_another_company_is_flagged_and_keeps_its_link(): void
    {
        $mine = $this->truck('MOCKTM-101', $this->rmbg);
        $this->sync(null);
        $this->map('S2', $this->rmbg);
        $this->sync(null);
        $this->assertSame($mine, $this->record('truck-mixers', 'TM0001')->local_id);
        $this->assertNull($this->record('truck-mixers', 'TM0001')->issue);

        $this->map('S2', $this->rmbr);   // the unit's current station now belongs to the other company
        $this->sync(null);

        $unit = $this->record('truck-mixers', 'TM0001');
        $this->assertSame($mine, $unit->local_id, 'the link stays, a person decides');
        $this->assertSame('moved_company', $unit->issue);
        $this->actingAs($this->admin)->get(route('settings.erp.records', ['resource' => 'truck-mixers', 'show' => 'linked']))->assertOk()->assertSee('was transferred');

        $this->map('S2', $this->rmbg);   // moved back
        $this->sync(null);
        $this->assertNull($this->record('truck-mixers', 'TM0001')->issue);
    }

    public function test_a_truck_is_linked_by_its_fleet_number_in_the_company_of_its_station(): void
    {
        $mine = $this->truck('mocktm 101', $this->rmbg);              // another spelling of MOCKTM-101
        $this->sync();                                               // reads, so the stations are known: nothing is linked yet
        $this->assertNull($this->record('truck-mixers', 'TM0001')->local_id);
        $this->map($this->record('truck-mixers', 'TM0001')->data[\App\Services\Erp\ErpSync::STATION_FIELD], $this->rmbg);

        $r = $this->sync();

        $linked = $this->record('truck-mixers', 'TM0001');
        $this->assertSame($mine, $linked->local_id);
        $this->assertSame('mixer', $linked->local_type);
        $this->assertSame('auto', $linked->link_source);
        $this->assertNull($linked->issue);
        $this->assertSame(1, $r['resources']['truck-mixers']['linked']);
    }

    public function test_a_unit_whose_name_is_in_another_company_is_not_linked(): void
    {
        $this->truck('MOCKTM-101', $this->rmbr);                     // ours is the other company's
        $this->sync();
        $station = $this->record('truck-mixers', 'TM0001')->data[\App\Services\Erp\ErpSync::STATION_FIELD];
        $this->map($station, $this->rmbg);

        $this->sync();

        $this->assertNull($this->record('truck-mixers', 'TM0001')->local_id);
        $this->assertNull($this->record('truck-mixers', 'TM0001')->issue, 'no match is not an issue: a person links it');
    }

    public function test_two_of_ours_with_the_same_fleet_number_are_not_linked_by_guessing(): void
    {
        $this->truck('MOCKTM-101', $this->rmbg);
        $this->truck('MOCKTM 101', $this->rmbg);
        $this->sync();
        $this->map($this->record('truck-mixers', 'TM0001')->data[\App\Services\Erp\ErpSync::STATION_FIELD], $this->rmbg);

        $this->sync();

        $this->assertNull($this->record('truck-mixers', 'TM0001')->local_id);
        $this->assertSame('ambiguous', $this->record('truck-mixers', 'TM0001')->issue);
    }

    public function test_a_pump_is_linked_the_same_way(): void
    {
        $mine = $this->pump('MOCKMP-101', $this->rmbg);
        $this->sync();
        $this->map($this->record('pumps', 'PM0001')->data[\App\Services\Erp\ErpSync::STATION_FIELD], $this->rmbg);

        $this->sync();

        $this->assertSame($mine, $this->record('pumps', 'PM0001')->local_id);
        $this->assertSame('pump', $this->record('pumps', 'PM0001')->local_type);
    }

    public function test_the_fleet_number_field_decides_what_is_compared(): void
    {
        $this->truck('MOCK 101', $this->rmbg);                        // matches the plate, not the reference code
        $this->sync();
        $this->map($this->record('truck-mixers', 'TM0001')->data[\App\Services\Erp\ErpSync::STATION_FIELD], $this->rmbg);

        $this->sync('FA_FAM_REF_CODE');
        $this->assertNull($this->record('truck-mixers', 'TM0001')->local_id);

        $this->sync('FA_FAM_PLATENO');
        $this->assertNotNull($this->record('truck-mixers', 'TM0001')->local_id);
    }

    public function test_it_changes_nothing_in_our_trucks_and_pumps(): void
    {
        $this->truck('MOCKTM-101', $this->rmbg);
        $before = [DB::table('transit_mixers')->count(), DB::table('pumps')->count(), md5(json_encode(DB::table('transit_mixers')->orderBy('id')->get())), md5(json_encode(DB::table('pumps')->orderBy('id')->get()))];
        $this->sync();
        $this->map($this->record('truck-mixers', 'TM0001')->data[\App\Services\Erp\ErpSync::STATION_FIELD], $this->rmbg);
        $this->sync();

        $this->assertSame($before, [DB::table('transit_mixers')->count(), DB::table('pumps')->count(), md5(json_encode(DB::table('transit_mixers')->orderBy('id')->get())), md5(json_encode(DB::table('pumps')->orderBy('id')->get()))]);
    }

    public function test_a_unit_that_leaves_the_erp_is_marked_gone_and_a_second_read_changes_nothing(): void
    {
        $this->sync();
        $r = $this->sync();

        $this->assertSame(0, $r['resources']['truck-mixers']['new']);
        $this->assertSame(0, $r['resources']['truck-mixers']['changed']);
        $this->assertSame(0, $r['resources']['truck-mixers']['removed']);
        ErpRecord::where('resource', 'pumps')->where('erp_code', 'PM0001')->update(['data_hash' => 'x']);
        $this->assertSame(1, $this->sync()['resources']['pumps']['changed']);
    }

    public function test_the_settings_page_lists_the_stations_with_their_counts_and_the_field_values(): void
    {
        $this->sync();

        $this->actingAs($this->admin)->get(route('settings.erp'))->assertOk()
            ->assertSee('Trucks and pumps')->assertSee('stations[S1][company]', false)->assertSee('stations[S3][plant]', false)
            ->assertSee('FA_FAM_REF_CODE')->assertSee('MOCKTM-101');
    }

    public function test_the_stations_and_the_field_are_saved_from_the_settings_page(): void
    {
        $this->sync();
        $plant = DB::table('company_locations')->where('group_company_id', $this->rmbg)->value('id');
        if (! $plant) {
            $this->markTestSkipped('Needs a plant in the first company.');
        }

        $this->actingAs($this->admin)->put(route('settings.erp.update'), [
            'fleet_number_field' => 'FA_FAM_REF_CODE',
            'stations' => ['S1' => ['company' => $this->rmbg, 'plant' => $plant], 'S2' => ['company' => $this->rmbg, 'plant' => ''], 'S3' => ['company' => '', 'plant' => '']],
        ])->assertSessionHasNoErrors();

        $this->assertSame('FA_FAM_REF_CODE', ErpSetting::current()->fleet_number_field);
        $s1 = ErpStationMap::where('station_code', 'S1')->first();
        $this->assertSame([$this->rmbg, $plant], [$s1->group_company_id, $s1->company_location_id]);
        $this->assertSame($this->rmbg, ErpStationMap::where('station_code', 'S2')->value('group_company_id'));
        $this->assertNull(ErpStationMap::where('station_code', 'S3')->value('group_company_id'));
        $this->assertSame(['S1' => $this->rmbg, 'S2' => $this->rmbg], ErpStationMap::companyIds());
    }

    public function test_a_plant_of_another_company_is_dropped_and_a_field_that_is_not_an_erp_field_is_refused(): void
    {
        $other = DB::table('company_locations')->where('group_company_id', $this->rmbr)->value('id');
        if (! $other) {
            $this->markTestSkipped('Needs a plant in the second company.');
        }

        $this->actingAs($this->admin)->put(route('settings.erp.update'), ['stations' => ['S1' => ['company' => $this->rmbg, 'plant' => $other]]])->assertSessionHasNoErrors();
        $this->assertNull(ErpStationMap::where('station_code', 'S1')->value('company_location_id'), 'the plant is not of the company chosen for the station');

        $this->actingAs($this->admin)->put(route('settings.erp.update'), ['fleet_number_field' => 'DROP_TABLE'])->assertSessionHasErrors('fleet_number_field');
    }

    public function test_a_company_the_user_does_not_manage_cannot_be_given_to_a_station(): void
    {
        $this->actingAs($this->admin)->put(route('settings.erp.update'), ['stations' => ['S1' => ['company' => 999999]]])->assertSessionHasErrors('stations.S1.company');

        $this->assertSame(0, ErpStationMap::count());
    }

    public function test_the_records_screen_has_trucks_and_pumps_and_links_by_hand(): void
    {
        $mine = $this->truck('Our truck 9', $this->rmbg);
        $this->sync();
        $record = $this->record('truck-mixers', 'TM0003');

        $this->actingAs($this->admin)->get(route('settings.erp.records', ['resource' => 'truck-mixers']))->assertOk()
            ->assertSee('Trucks from the ERP')->assertSee('Mock MIXER 3')->assertSee('Our truck 9');
        $this->actingAs($this->admin)->get(route('settings.erp.records', ['resource' => 'pumps']))->assertOk()->assertSee('Pumps from the ERP');

        $this->actingAs($this->admin)->post(route('settings.erp.link', $record->id), ['local' => "Our truck 9 #{$mine}"])->assertRedirect();
        $record->refresh();
        $this->assertSame([$mine, 'mixer', 'manual'], [$record->local_id, $record->local_type, $record->link_source]);
        $this->actingAs($this->admin)->get(route('settings.erp.records', ['resource' => 'truck-mixers', 'show' => 'linked']))->assertSee('Our truck 9');
    }
}
