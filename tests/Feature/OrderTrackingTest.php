<?php

namespace Tests\Feature;

use App\Helpers\ScheduleClock;
use App\Models\LiveOrder;
use App\Models\LiveOrderSchedule;
use App\Models\TransitMixer;
use App\Models\User;
use App\Models\WialonSetting;
use App\Models\WialonUnit;
use App\Services\Wialon\VehicleSync;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Order-wise tracking for the admin popup (GET live-order/tracking/{id}): each truck of a live order,
 * its current trip and stage, and the Wialon position of its unit from the database.
 * Runs on the local copy of the database inside a transaction that is rolled back:
 *   php artisan test tests/Feature/OrderTrackingTest.php
 */
class OrderTrackingTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;
    private LiveOrder $order;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::find(1);
        $this->order = LiveOrder::where('group_company_id', 1)->whereHas('schedule', fn ($q) => $q->where('status', 'Active'), '>=', 5)->first() ?? new LiveOrder();
        if (! $this->admin || ! $this->order->exists || ! $this->admin->access_rights->contains('group_company_id', 1)) {
            $this->markTestSkipped('Needs user 1 and a live order of company 1 with 5 trips in the local database copy.');
        }
        // The local copy holds the real Wialon settings and units; each test starts from an empty set (rolled back).
        \App\Models\WialonUnit::query()->delete();
        \App\Models\WialonSetting::query()->delete();
        \App\Models\LiveVehiclePosition::query()->delete();
    }

    private function mixers(int $n): array
    {
        $groups = TransitMixer::withoutGlobalScopes()->where('group_company_id', 1)->whereNull('deleted_at')->get()->groupBy(fn ($m) => VehicleSync::nameKey($m->truck_name));
        $u = $groups->filter(fn ($g, $k) => $k !== '' && $g->count() === 1 && preg_match('/^TM-\d+$/', $k))->map->first()->values();
        if ($u->count() < $n) {
            $this->markTestSkipped("Needs $n mixers named TM-<number>.");
        }

        return $u->take($n)->all();
    }

    private function unit(int $wialonId, TransitMixer $mixer, $positionAt, int $speed = 20): void
    {
        WialonUnit::create(['group_company_id' => 1, 'wialon_id' => $wialonId, 'name' => $mixer->truck_name, 'name_key' => VehicleSync::nameKey($mixer->truck_name), 'code' => 'TM',
            'vehicle_type' => 'mixer', 'vehicle_id' => $mixer->id, 'link_source' => 'auto', 'last_lat' => 25.2, 'last_lng' => 55.3, 'last_speed' => $speed, 'last_position_at' => $positionAt]);
    }

    public function test_each_truck_shows_its_gps_state_and_a_truck_with_two_trips_is_one_row(): void
    {
        [$live, $old, $noUnit] = $this->mixers(3);
        WialonSetting::create(['group_company_id' => 1, 'token' => 't', 'enabled' => true, 'silent_minutes' => 5]);
        $now = ScheduleClock::now();
        $this->unit(9301, $live, $now->copy()->subSeconds(20), 31);
        $this->unit(9302, $old, $now->copy()->subMinutes(40), 0);

        $trips = LiveOrderSchedule::where('order_id', $this->order->id)->where('status', 'Active')->orderBy('trip')->take(5)->get();
        $names = [$live->truck_name, $old->truck_name, $noUnit->truck_name, 'TM-987654', $live->truck_name];   // the 5th trip is a second trip of the first truck
        foreach ($trips as $i => $trip) {
            $trip->forceFill(['transit_mixer' => $names[$i], 'transit_mixer_id' => null, 'actual_loading_start' => null, 'actual_travel_start' => null, 'actual_return_end' => null,
                'planned_loading_start' => $now->copy()->subMinutes(10), 'planned_return_end' => $now->copy()->addMinutes(100)])->save();   // running now: its position is shown
        }
        // The first truck's second trip is the one on the road now.
        $trips[4]->forceFill(['actual_loading_start' => $now->copy()->subMinutes(30), 'actual_travel_start' => $now->copy()->subMinutes(10)])->save();

        $json = $this->actingAs($this->admin)->getJson(route('web.liveOrder.tracking', $this->order->id))->assertOk()->json();
        $byTruck = collect($json['trucks'])->keyBy('truck');

        $this->assertSame(5, $json['silentMinutes']);
        $this->assertSame('live', $byTruck[$live->truck_name]['state']);
        $this->assertSame(31, $byTruck[$live->truck_name]['speedKmh']);
        $this->assertLessThan(60, $byTruck[$live->truck_name]['ageSeconds']);
        $this->assertSame(2, $byTruck[$live->truck_name]['trips'], 'two trips of one truck are one row');
        $this->assertSame(1, collect($json['trucks'])->where('truck', $live->truck_name)->count());
        $this->assertSame($trips[4]->id, $byTruck[$live->truck_name]['tripId'], 'the trip on the road is the current one');
        $this->assertSame('On Site Travel', $byTruck[$live->truck_name]['stage']);
        $this->assertSame('not_live', $byTruck[$old->truck_name]['state']);
        $this->assertEqualsWithDelta(2400, $byTruck[$old->truck_name]['ageSeconds'], 5);
        $this->assertSame('no_unit', $byTruck[$noUnit->truck_name]['state']);
        $this->assertNull($byTruck[$noUnit->truck_name]['lat']);
        $this->assertSame('no_truck', $byTruck['TM-987654']['state']);
        $this->assertNull($byTruck['TM-987654']['stage']);
    }

    public function test_a_truck_position_is_shown_only_for_a_trip_that_is_running_or_about_to_run(): void
    {
        [$a, $b, $c, $d] = $this->mixers(4);
        WialonSetting::create(['group_company_id' => 1, 'token' => 't', 'enabled' => true, 'silent_minutes' => 5]);
        $now = ScheduleClock::now();
        foreach ([$a, $b, $c, $d] as $i => $m) {
            $this->unit(9400 + $i, $m, $now->copy()->subSeconds(20));   // all four are reporting right now
        }
        $trips = LiveOrderSchedule::where('order_id', $this->order->id)->where('status', 'Active')->orderBy('trip')->take(4)->get();
        $plan = [
            [$a, ['planned_loading_start' => $now->copy()->addDays(300), 'planned_return_end' => $now->copy()->addDays(300)->addHours(2)], 'scheduled'],   // another day
            [$b, ['planned_loading_start' => $now->copy()->subHours(30), 'planned_return_end' => $now->copy()->subHours(28)], 'past'],                       // its time has passed
            [$c, ['planned_loading_start' => $now->copy()->subHours(5), 'planned_return_end' => $now->copy()->subHours(3), 'actual_return_end' => $now->copy()->subHours(3)], 'done'],
            [$d, ['planned_loading_start' => $now->copy()->addMinutes(60), 'planned_return_end' => $now->copy()->addMinutes(180)], 'live'],                   // about to run
        ];
        foreach ($trips as $i => $trip) {
            $trip->forceFill(array_merge(['transit_mixer' => $plan[$i][0]->truck_name, 'transit_mixer_id' => null, 'actual_loading_start' => null, 'actual_return_end' => null], $plan[$i][1]))->save();
        }

        $by = collect($this->actingAs($this->admin)->getJson(route('web.liveOrder.tracking', $this->order->id))->assertOk()->json('trucks'))->keyBy('truck');
        foreach ($plan as [$mixer, , $state]) {
            $this->assertSame($state, $by[$mixer->truck_name]['state'], $mixer->truck_name);
            if ($state === 'live') {
                $this->assertNotNull($by[$mixer->truck_name]['lat']);
            } else {
                $this->assertNull($by[$mixer->truck_name]['lat'], 'no position for ' . $state);
            }
        }
        $this->assertNotNull($by[$a->truck_name]['plannedStart'], 'a scheduled trip shows when it is planned');
    }

    public function test_the_answer_has_the_geofence_of_the_plant_and_the_site_with_their_radius(): void
    {
        if (! $this->order->company_location_id || ! $this->order->site_id) {
            $this->markTestSkipped('Needs a live order with a plant location and a project site.');
        }
        \App\Models\CompanyLocation::withoutGlobalScopes()->where('id', $this->order->company_location_id)->update(['latitude' => 25.2, 'longitude' => 55.3, 'radius_m' => 250]);
        \App\Models\CustomerProjectSite::withoutGlobalScopes()->where('id', $this->order->site_id)->update(['latitude' => 25.3, 'longitude' => 55.4, 'radius_m' => null]);

        // No default of the company: the config default for the site (200 m); the plant has its own 250 m.
        $json = $this->actingAs($this->admin)->getJson(route('web.liveOrder.tracking', $this->order->id))->assertOk()->json();
        $by = collect($json['geofences'])->keyBy('kind');
        $this->assertSame(250, $by['plant']['radius']);
        $this->assertSame(200, $by['site']['radius']);
        $this->assertEqualsWithDelta(25.3, $by['site']['lat'], 0.0001);

        // The company's own default for sites.
        WialonSetting::create(['group_company_id' => 1, 'token' => 't', 'enabled' => true, 'site_radius_m' => 120]);
        $json = $this->actingAs($this->admin)->getJson(route('web.liveOrder.tracking', $this->order->id))->json();
        $this->assertSame(120, collect($json['geofences'])->firstWhere('kind', 'site')['radius']);

        // A place without a location has no geofence.
        \App\Models\CustomerProjectSite::withoutGlobalScopes()->where('id', $this->order->site_id)->update(['latitude' => null, 'longitude' => null]);
        $json = $this->actingAs($this->admin)->getJson(route('web.liveOrder.tracking', $this->order->id))->json();
        $this->assertSame(['plant'], array_column($json['geofences'], 'kind'));
    }

    public function test_the_popup_shows_only_buttons_that_work(): void
    {
        // Read from the file: rendering the popup in a test leaves state behind that breaks the tests after it.
        $html = (string) file_get_contents(resource_path('views/components/orders/partials/live_order_tracking_details.blade.php'));
        $this->assertStringContainsString('edit-btn', $html);
        $this->assertStringNotContainsString('cancel-btn', $html, 'Cancel had no action behind it');
        $this->assertStringNotContainsString('>Re-schedule<', $html, 'Re-schedule had no action behind it');
    }

    public function test_a_user_without_access_to_the_orders_company_is_refused(): void
    {
        $other = DB::table('group_companies')->where('id', '!=', 1)->value('id');
        if (! $other || $this->admin->access_rights->contains('group_company_id', $other)) {
            $this->markTestSkipped('Needs a company user 1 has no access to.');
        }
        $this->order->forceFill(['group_company_id' => $other])->save();

        $this->actingAs($this->admin)->getJson(route('web.liveOrder.tracking', $this->order->id))->assertForbidden();
    }
}
