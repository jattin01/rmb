<?php

namespace Tests\Feature;

use App\Helpers\ScheduleClock;
use App\Models\LiveOrderSchedule;
use App\Models\LiveVehiclePosition;
use App\Models\TransitMixer;
use App\Models\WialonSetting;
use App\Models\WialonUnit;
use App\Services\Wialon\LocationSink;
use App\Services\Wialon\PositionPoller;
use App\Services\Wialon\VehicleSync;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Wialon units are linked to mixers by NAME only, and a position is stored once.
 * Runs on the local copy of the database inside a transaction that is rolled back:
 *   php artisan test tests/Feature/WialonLinkTest.php
 */
class WialonLinkTest extends TestCase
{
    use DatabaseTransactions;

    private int $company = 1;

    protected function setUp(): void
    {
        parent::setUp();
        // The local copy holds the real Wialon settings and units; each test starts from an empty set (rolled back).
        \App\Models\WialonUnit::query()->delete();
        \App\Models\WialonSetting::query()->delete();
        \App\Models\LiveVehiclePosition::query()->delete();
    }

    /** @return array<int, TransitMixer> the company's mixers whose name is used once, by name key */
    private function uniqueMixers(int $n): array
    {
        $groups = TransitMixer::withoutGlobalScopes()->where('group_company_id', $this->company)->whereNull('deleted_at')->get()
            ->groupBy(fn ($m) => VehicleSync::nameKey($m->truck_name));
        $unique = $groups->filter(fn ($g, $key) => $key !== '' && $g->count() === 1 && preg_match('/^TM-\d+$/', $key))->map(fn ($g) => $g->first());
        if ($unique->count() < $n) {
            $this->markTestSkipped("Needs $n mixers named TM-<number> in the local database copy.");
        }

        return $unique->values()->take($n)->all();
    }

    private function settings(): WialonSetting
    {
        return WialonSetting::create(['group_company_id' => $this->company, 'token' => 'test-token', 'enabled' => true]);
    }

    public function test_name_keys_match_the_way_the_gps_names_vehicles(): void
    {
        foreach (['tm 188', 'TM-188', 'TM-0188', 'Tm_188'] as $name) {
            $this->assertSame('TM-188', VehicleSync::nameKey($name), $name);
        }
        $this->assertSame('TM-142-MAS', VehicleSync::nameKey('tm-142-mas'));
        $this->assertNotSame(VehicleSync::nameKey('TM-142'), VehicleSync::nameKey('TM-142-N'));
        $this->assertSame('TM', VehicleSync::code('TM 188'));
    }

    public function test_units_are_linked_by_name_and_problems_are_flagged_not_guessed(): void
    {
        [$a, $b, $c] = $this->uniqueMixers(3);
        $settings = $this->settings();

        $units = [
            ['id' => 9001, 'nm' => str_replace('-', ' ', $a->truck_name)],   // "TM 101" -> the mixer TM-101
            ['id' => 9002, 'nm' => $b->truck_name],
            ['id' => 9003, 'nm' => 'TM-987654'],                              // no such mixer
            ['id' => 9004, 'nm' => $c->truck_name],                           // two units with this name
            ['id' => 9005, 'nm' => strtolower($c->truck_name)],
            ['id' => 9006, 'nm' => 'XX-1'],                                   // not a mixer / pump code: ignored
        ];
        $summary = (new VehicleSync())->run($settings, $units);

        $unit = fn (int $id) => WialonUnit::forCompany($this->company)->where('wialon_id', $id)->first();
        $this->assertSame([$a->id, 'mixer', 'auto'], [$unit(9001)->vehicle_id, $unit(9001)->vehicle_type, $unit(9001)->link_source]);
        $this->assertSame($b->id, $unit(9002)->vehicle_id);
        $this->assertNull($unit(9003)->vehicle_id);
        $this->assertSame('no_match', $unit(9003)->issue);
        $this->assertNull($unit(9004)->vehicle_id);
        $this->assertNull($unit(9005)->vehicle_id);
        $this->assertSame('duplicate_unit', $unit(9004)->issue);
        $this->assertSame('duplicate_unit', $unit(9005)->issue);
        $this->assertNull($unit(9006)->issue);
        $this->assertSame(2, $summary['linked']);
        $this->assertSame(3, $summary['flagged']);

        // The unit is renamed in Wialon: the link stays by the unit id and the changed name is flagged.
        (new VehicleSync())->run($settings, [['id' => 9001, 'nm' => 'TM-777777']]);
        $this->assertSame($a->id, $unit(9001)->vehicle_id);
        $this->assertSame('name_changed', $unit(9001)->issue);
        // A unit that left Wialon frees its vehicle.
        $this->assertNotNull($unit(9002)->removed_at);
        $this->assertNull($unit(9002)->vehicle_id);
    }

    public function test_a_new_position_is_stored_once_and_old_or_future_ones_are_ignored(): void
    {
        [$mixer] = $this->uniqueMixers(1);
        $settings = $this->settings();
        (new VehicleSync())->run($settings, [['id' => 9101, 'nm' => $mixer->truck_name]]);
        $this->assertSame($mixer->id, WialonUnit::forCompany($this->company)->where('wialon_id', 9101)->value('vehicle_id'));

        // A live trip on this mixer that holds only the mixer's name (as the live trips do).
        $now = ScheduleClock::now();
        $trip = LiveOrderSchedule::orderBy('id')->first();
        $this->assertNotNull($trip, 'the database copy has a live trip');
        $trip->forceFill(['group_company_id' => $this->company, 'status' => 'Active', 'transit_mixer_id' => null, 'transit_mixer' => $mixer->truck_name,
            'planned_loading_start' => $now->copy()->subMinutes(10), 'planned_return_end' => $now->copy()->addHours(2), 'actual_return_end' => null])->save();

        $sink = new class implements LocationSink {
            public array $published = [];
            public array $finished = [];

            public function publish(array $fresh): void
            {
                $this->published[] = $fresh;
            }

            public function finished(array $trips): void
            {
                $this->finished[] = $trips;
            }
        };
        $poller = new PositionPoller($sink);
        $t = Carbon::now()->timestamp;
        $pos = fn (int $unix, float $lat = 25.2) => [9101 => ['lat' => $lat, 'lng' => 55.3, 'speed' => 0.0, 'course' => 90.0, 't' => $unix]];
        $stored = fn () => LiveVehiclePosition::where('vehicle_type', 'mixer')->where('vehicle_id', $mixer->id)->count();

        $r = $poller->run($settings, $pos($t));
        $this->assertSame(1, $r['points']);
        $this->assertSame(1, $stored());
        $this->assertCount(1, $sink->published);
        $this->assertSame($trip->id, $sink->published[0][0]['trip']->id);
        $this->assertSame($t, $sink->published[0][0]['ts'], 'the screens get the Wialon time of the position to tell how old it is');
        $this->assertEquals(25.2, $sink->published[0][0]['lat']);

        // The same reading again, and an older one, are not new GPS readings.
        $this->assertSame(0, $poller->run($settings, $pos($t))['points']);
        $this->assertSame(0, $poller->run($settings, $pos($t - 120, 25.3))['points']);
        $this->assertSame(1, $stored());
        $this->assertCount(1, $sink->published);

        // A newer reading is stored and shown.
        $this->assertSame(1, $poller->run($settings, $pos($t + 60, 25.21))['points']);
        $this->assertSame(2, $stored());
        $this->assertCount(2, $sink->published);

        // A device clock an hour ahead is ignored.
        $this->assertSame(0, $poller->run($settings, $pos($t + 3600, 25.5))['points']);
        $this->assertSame(2, $stored());

        // The unit keeps its newest position for "last seen".
        $unit = WialonUnit::forCompany($this->company)->where('wialon_id', 9101)->first();
        $this->assertEquals(25.21, (float) $unit->last_lat);
    }

    public function test_a_trip_that_is_back_or_not_yet_due_is_not_followed(): void
    {
        [$mixer] = $this->uniqueMixers(1);
        $settings = $this->settings();
        (new VehicleSync())->run($settings, [['id' => 9201, 'nm' => $mixer->truck_name]]);
        $now = ScheduleClock::now();
        $trip = LiveOrderSchedule::orderBy('id')->first();
        $base = ['group_company_id' => $this->company, 'status' => 'Active', 'transit_mixer_id' => null, 'transit_mixer' => $mixer->truck_name];
        $poller = new PositionPoller(new \App\Services\Wialon\NullLocationSink());
        $pos = [9201 => ['lat' => 25.2, 'lng' => 55.3, 'speed' => 0.0, 'course' => 0.0, 't' => Carbon::now()->timestamp]];

        // Already back at the plant.
        $trip->forceFill($base + ['planned_loading_start' => $now->copy()->subHour(), 'planned_return_end' => $now->copy()->addHour(), 'actual_return_end' => $now->copy()->subMinutes(5)])->save();
        $this->assertSame(0, $poller->run($settings, $pos)['trips']);

        // Loading is 5 hours away (more than the follow lead of 2 hours).
        $trip->forceFill($base + ['planned_loading_start' => $now->copy()->addHours(5), 'planned_return_end' => $now->copy()->addHours(8), 'actual_return_end' => null])->save();
        $this->assertSame(0, $poller->run($settings, $pos)['trips']);

        // Loading in 1 hour: followed.
        $trip->forceFill($base + ['planned_loading_start' => $now->copy()->addHour(), 'planned_return_end' => $now->copy()->addHours(4), 'actual_return_end' => null])->save();
        $this->assertSame(1, $poller->run($settings, $pos)['trips']);
    }

    public function test_a_trip_that_came_back_is_taken_off_the_live_screens(): void
    {
        [$mixer] = $this->uniqueMixers(1);
        $settings = $this->settings();
        $now = ScheduleClock::now();
        $trip = LiveOrderSchedule::orderBy('id')->first();
        $trip->forceFill(['group_company_id' => $this->company, 'status' => 'Active', 'transit_mixer' => $mixer->truck_name,
            'planned_loading_start' => $now->copy()->subHours(2), 'planned_return_end' => $now->copy()->subMinutes(20), 'actual_return_end' => $now->copy()->subMinutes(10)])->save();

        $sink = new class implements LocationSink {
            public array $finished = [];

            public function publish(array $fresh): void
            {
            }

            public function finished(array $trips): void
            {
                $this->finished[] = array_map(fn ($t) => $t->id, $trips);
            }
        };
        (new PositionPoller($sink))->run($settings, []);

        $this->assertNotEmpty($sink->finished);
        $this->assertContains($trip->id, $sink->finished[0]);
    }
}
