<?php

namespace Tests\Feature;

use App\Helpers\ScheduleClock;
use App\Models\CompanyLocation;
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
 * Live Trucks: every mixer and pump with a Wialon unit on one map: on a trip, later today, free, or not live.
 * Runs on the local copy of the database inside a transaction that is rolled back:
 *   php artisan test tests/Feature/LiveTrucksTest.php
 */
class LiveTrucksTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;
    private LiveOrder $order;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::find(1);
        $this->order = LiveOrder::where('group_company_id', 1)->whereHas('schedule', fn ($q) => $q->where('status', 'Active'), '>=', 3)->first() ?? new LiveOrder();
        if (! $this->admin || ! $this->order->exists || ! $this->admin->access_rights->contains('group_company_id', 1)) {
            $this->markTestSkipped('Needs user 1 and a live order of company 1 with 3 trips in the local database copy.');
        }
        WialonUnit::query()->delete();
        WialonSetting::query()->delete();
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

    private function unit(int $id, TransitMixer $m, $positionAt): void
    {
        WialonUnit::create(['group_company_id' => 1, 'wialon_id' => $id, 'name' => $m->truck_name, 'name_key' => VehicleSync::nameKey($m->truck_name), 'code' => 'TM', 'vehicle_type' => 'mixer',
            'vehicle_id' => $m->id, 'link_source' => 'auto', 'last_lat' => 25.2 + $id / 100000, 'last_lng' => 55.3, 'last_speed' => 12, 'last_position_at' => $positionAt]);
    }

    public function test_vehicles_are_on_a_trip_later_today_free_or_not_live_and_the_places_are_drawn(): void
    {
        [$running, $later, $free, $silent] = $this->mixers(4);
        $now = ScheduleClock::now();
        WialonSetting::create(['group_company_id' => 1, 'token' => 't', 'enabled' => true, 'silent_minutes' => 5]);
        $this->unit(9501, $running, $now->copy()->subSeconds(20));
        $this->unit(9502, $later, $now->copy()->subSeconds(20));
        $this->unit(9503, $free, $now->copy()->subSeconds(20));
        $this->unit(9504, $silent, $now->copy()->subHours(3));

        $trips = LiveOrderSchedule::where('order_id', $this->order->id)->where('status', 'Active')->orderBy('trip')->take(3)->get();
        $laterPossible = ScheduleClock::operatingDayEnd(1, $now)->diffInMinutes($now) > 200;
        $plan = [
            [$running, ['planned_loading_start' => $now->copy()->subMinutes(20), 'planned_return_end' => $now->copy()->addMinutes(90), 'actual_loading_start' => $now->copy()->subMinutes(15)]],
            [$later, ['planned_loading_start' => $laterPossible ? $now->copy()->addHours(3) : $now->copy()->addDays(30), 'planned_return_end' => $laterPossible ? $now->copy()->addHours(5) : $now->copy()->addDays(30)->addHours(2), 'actual_loading_start' => null]],
            [$silent, ['planned_loading_start' => $now->copy()->subDays(30), 'planned_return_end' => $now->copy()->subDays(30)->addHours(2), 'actual_loading_start' => null]],
        ];
        foreach ($trips as $i => $trip) {
            $trip->forceFill(array_merge(['transit_mixer' => $plan[$i][0]->truck_name, 'transit_mixer_id' => null, 'actual_return_end' => null], $plan[$i][1]))->save();
        }

        $json = $this->actingAs($this->admin)->getJson(route('web.liveTrucks.feed', ['group_company_id' => 1]))->assertOk()->json();
        $by = collect($json['vehicles'])->keyBy('name');
        $this->assertSame('on_trip', $by[$running->truck_name]['status']);
        $this->assertTrue($by[$running->truck_name]['live']);
        $this->assertSame($this->order->order_no, $by[$running->truck_name]['orderNo']);
        $this->assertSame('free', $by[$free->truck_name]['status']);
        $this->assertTrue($by[$free->truck_name]['live']);
        $this->assertSame('free', $by[$silent->truck_name]['status'], 'a trip of another day does not make it busy');
        $this->assertFalse($by[$silent->truck_name]['live'], 'no position for 3 hours: not live');
        if ($laterPossible) {
            $this->assertSame('later', $by[$later->truck_name]['status']);
        }
        $this->assertSame(4, $json['counts']['all']);
        $this->assertSame(1, $json['counts']['not_live']);
        $this->assertSame(1, $json['counts']['on_trip']);

        // The vehicles with no GPS unit are in the list too, marked as not linked; the four above are not.
        $others = collect($json['others']);
        $this->assertSame($json['counts']['not_linked'], $others->where('linked', false)->count());
        $this->assertGreaterThan(0, $others->where('linked', false)->count());
        $this->assertNotContains($running->truck_name, $others->pluck('name')->all());

        // The plants are drawn, and the site of the order that has a vehicle on a trip.
        $kinds = collect($json['places'])->pluck('kind')->unique()->values()->all();
        if ($this->order->customer_site && is_numeric($this->order->customer_site->latitude)) {
            $this->assertContains('site', $kinds);
        }
        $this->assertContains('plant', $kinds);
    }

    public function test_the_page_opens_for_a_user_of_the_company(): void
    {
        $this->actingAs($this->admin)->get(route('web.liveTrucks'))->assertOk()->assertSee('Live Trucks')->assertSee('liveTrucksMap');
        $this->actingAs($this->admin)->get(route('web.liveTrucks'))->assertSee('Live Schedule')->assertSee(route('web.order.live.schedule'), false);   // the sidebar reaches the Live Schedule (Dispatch stages are in the order popup)
        CompanyLocation::query()->count();   // the feed answers even with no units at all
        $this->actingAs($this->admin)->getJson(route('web.liveTrucks.feed'))->assertOk()->assertJsonStructure(['vehicles', 'others', 'places', 'counts']);
    }

    public function test_the_operating_day_follows_the_working_hours_of_the_company(): void
    {
        $original = DB::table('group_companies')->where('id', 1)->first(['working_hrs_s', 'working_hrs_e']);
        $at = fn (string $dubai) => \Carbon\Carbon::parse($dubai, config('app.timezone', 'UTC'));

        DB::table('group_companies')->where('id', 1)->update(['working_hrs_s' => '00:00:00', 'working_hrs_e' => '23:59:00']);
        $this->assertSame('2026-12-09', ScheduleClock::operatingDate(1, $at('2026-12-09 02:00:00')), 'a day that starts at midnight: 02:00 is today');
        $this->assertSame('2026-12-09 23:59', ScheduleClock::operatingDayEnd(1, $at('2026-12-09 02:00:00'))->format('Y-m-d H:i'));

        // A working day from 06:00 to 06:00 Dubai time: after midnight it is still the day before.
        DB::table('group_companies')->where('id', 1)->update(['working_hrs_s' => '06:00:00', 'working_hrs_e' => '05:59:00']);
        $this->assertSame('2026-12-08', ScheduleClock::operatingDate(1, $at('2026-12-09 02:00:00')), '02:00 on the 9th belongs to the 8th');
        $this->assertSame('2026-12-09', ScheduleClock::operatingDate(1, $at('2026-12-09 06:30:00')), 'from 06:00 it is the new day');
        $this->assertSame('2026-12-09 05:59', ScheduleClock::operatingDayEnd(1, $at('2026-12-09 02:00:00'))->format('Y-m-d H:i'), 'later today runs until 05:59');
        $this->assertSame('2026-12-10 05:59', ScheduleClock::operatingDayEnd(1, $at('2026-12-09 15:00:00'))->format('Y-m-d H:i'), 'in the afternoon it runs past midnight to 05:59');

        DB::table('group_companies')->where('id', 1)->update((array) $original);
    }

    public function test_a_deleted_vehicle_is_not_listed_as_not_linked(): void
    {
        $gone = new TransitMixer(['group_company_id' => 1, 'truck_name' => 'ZZ-GONE', 'truck_capacity' => 8, 'registration_no' => 'ZZ-GONE', 'loading_time' => 15]);
        $gone->status = 'Active';
        $gone->save();
        $kept = new TransitMixer(['group_company_id' => 1, 'truck_name' => 'ZZ-KEPT', 'truck_capacity' => 8, 'registration_no' => 'ZZ-KEPT', 'loading_time' => 15]);
        $kept->status = 'Active';
        $kept->save();
        $gone->delete();

        $names = collect($this->actingAs($this->admin)->getJson(route('web.liveTrucks.feed'))->assertOk()->json('others'))->pluck('name');

        $this->assertTrue($names->contains('ZZ-KEPT'));
        $this->assertFalse($names->contains('ZZ-GONE'));
    }
}
