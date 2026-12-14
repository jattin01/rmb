<?php

namespace Tests\Feature;

use App\Models\Driver;
use App\Models\DriverTransitMixer;
use App\Models\LiveOrderSchedule;
use App\Models\TransitMixer;
use App\Models\User;
use App\Services\DriverApp\DriverTrips;
use App\Services\Stages\TripStages;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * The driver app API (/api/driver/v1): home, the trip lists and the trip detail with its big button. The answers must have
 * the same fields as the answers of the AntFast Cash order app (tests/fixtures/driver-api).
 * Runs on the local copy of the database inside a transaction that is rolled back.
 *   php artisan test tests/Feature/DriverApiTripsTest.php
 */
class DriverApiTripsTest extends TestCase
{
    use DatabaseTransactions;

    private Driver $driver;
    private User $user;
    private TransitMixer $truck;
    /** @var LiveOrderSchedule[] */
    private array $trips = [];
    private array $auth;

    protected function setUp(): void
    {
        parent::setUp();
        $withTruck = DriverTransitMixer::where('status', 'Active')
            ->whereIn('transit_mixer_id', TransitMixer::where('status', 'Active')->pluck('id'))->pluck('driver_id');
        $this->driver = Driver::where('status', 'Active')->whereNotNull('user_id')->whereNotNull('phone')->whereIn('id', $withTruck)
            ->whereIn('user_id', User::where('status', 'Active')->pluck('id'))->first() ?? new Driver();
        $this->user = $this->driver->exists ? (User::find($this->driver->user_id) ?? new User()) : new User();
        $source = LiveOrderSchedule::where('status', 'Active')->whereHas('order')->latest('id')->limit(3)->get();
        if (! $this->driver->exists || ! $this->user->exists || $source->count() < 3) {
            $this->markTestSkipped('Needs an active driver with a login and a truck, and three live trips, in the local database copy.');
        }
        $this->truck = TransitMixer::find(DriverTransitMixer::where('driver_id', $this->driver->id)->where('status', 'Active')
            ->whereIn('transit_mixer_id', TransitMixer::where('status', 'Active')->pluck('id'))->value('transit_mixer_id'));

        $today = DriverTrips::today($this->driver);
        $base = Carbon::parse($today . ' 08:00:00');
        // 0: not started, 1: completed, 2: running (in the travel stage).
        foreach ($source as $i => $t) {
            $cols = ['driver_id' => $this->driver->id, 'transit_mixer_id' => $this->truck->id, 'schedule_date' => $today, 'driver_response' => null,
                'driver_responded_at' => null, 'driver_decline_reason' => null, 'trip' => $i + 1, 'cleaning_place' => 'site'];
            $at = $base->copy()->addHours($i * 2);
            foreach (TripStages::STAGES as $s) {
                $cols["planned_{$s}_start"] = $at->copy();
                $cols["planned_{$s}_end"] = $at->copy()->addMinutes(10);
                $cols["planned_{$s}_time"] = 10;
                $cols["actual_{$s}_start"] = $cols["actual_{$s}_end"] = $cols["actual_{$s}_time"] = null;
                $at->addMinutes(10);
            }
            if ($i === 1) {
                foreach (TripStages::STAGES as $s) {
                    $cols["actual_{$s}_start"] = $base->copy()->subHours(2);
                    $cols["actual_{$s}_end"] = $base->copy()->subHours(2)->addMinutes(5);
                }
            }
            if ($i === 2) {
                foreach (['loading', 'qc'] as $s) {
                    $cols["actual_{$s}_start"] = $base->copy()->subMinutes(30);
                    $cols["actual_{$s}_end"] = $base->copy()->subMinutes(20);
                }
                $cols['actual_travel_start'] = $base->copy()->subMinutes(20);
            }
            $t->forceFill($cols)->save();
            $this->trips[$i] = $t->fresh();
        }
        $this->driver->forceFill(['active_vehicle_type' => null, 'active_vehicle_id' => null])->save();
        $this->user->tokens()->delete();
        $this->auth = ['Authorization' => 'Bearer ' . $this->user->createToken('driver-app', ['driver-app'])->plainTextToken];
    }

    private function fixture(string $name): array
    {
        return json_decode(file_get_contents(base_path("tests/fixtures/driver-api/{$name}.json")), true);
    }

    /** The same fields as the sample (objects recursively; a list is compared by its first row; null / empty are open). */
    private function assertSameShape(array $sample, array $actual, string $path = ''): void
    {
        foreach ($sample as $key => $value) {
            $this->assertArrayHasKey($key, $actual, "missing {$path}{$key}");
            if (is_array($value) && $value !== [] && is_array($actual[$key]) && $actual[$key] !== []) {
                if (array_is_list($value)) {
                    $this->assertTrue(array_is_list($actual[$key]), "{$path}{$key} is not a list");
                    if (is_array($value[0])) {
                        $this->assertSameShape($value[0], $actual[$key][0], "{$path}{$key}.");
                    }
                } else {
                    $this->assertSameShape($value, $actual[$key], "{$path}{$key}.");
                }
            }
        }
    }

    public function test_home_has_the_fields_of_the_cash_app_the_running_trip_the_next_trip_and_the_day(): void
    {
        $json = $this->getJson('/api/driver/v1/home', $this->auth)->assertOk()->json();

        $this->assertSameShape($this->fixture('home-active'), $json);
        $this->assertSame('home', $json['nextStep'], 'the truck of the running trip is chosen by itself');
        $this->assertSame($this->trips[2]->id, $json['activeTrip']['id']);
        $this->assertSame('travel', $json['activeTrip']['currentStage']['key']);
        $this->assertSame($this->trips[0]->id, $json['nextTrip']['id']);
        $this->assertEquals(['date' => DriverTrips::today($this->driver), 'totalTrips' => 3, 'completed' => 1, 'remaining' => 2, 'deliveredM3' => (float) $this->trips[1]->batching_qty, 'awaitingReply' => 1],
            $json['today']);
        $this->assertTrue($json['tracking']['active']);
        $this->assertSame(20, $json['tracking']['intervalSeconds']);
    }

    public function test_the_lists_have_the_tabs_and_the_badge_numbers(): void
    {
        $today = $this->getJson('/api/driver/v1/trips?filter=today', $this->auth)->assertOk()->json();
        $this->assertSameShape($this->fixture('trips-today'), $today);
        $this->assertSame(['today' => 3, 'upcoming' => 1, 'active' => 1, 'completed' => 1], $today['counts']);
        $this->assertCount(3, $today['trips']);
        $this->assertSame([1, 2, 3], array_column($today['trips'], 'tripNo'), 'in the order of the planned start');

        $this->assertCount(1, $this->getJson('/api/driver/v1/trips?filter=upcoming', $this->auth)->json('trips'));
        $this->assertSame([$this->trips[2]->id], array_column($this->getJson('/api/driver/v1/trips?filter=active', $this->auth)->json('trips'), 'id'));
        $this->assertSame([$this->trips[1]->id], array_column($this->getJson('/api/driver/v1/trips?filter=done', $this->auth)->json('trips'), 'id'));
        $this->assertCount(3, $this->getJson('/api/driver/v1/trips?date=' . DriverTrips::today($this->driver), $this->auth)->json('trips'));
        $this->getJson('/api/driver/v1/trips?filter=nonsense', $this->auth)->assertStatus(422)->assertJson(['code' => 'VALIDATION_ERROR']);
    }

    public function test_the_history_lists_the_completed_trips_with_their_totals_and_pages(): void
    {
        $json = $this->getJson('/api/driver/v1/trips/history', $this->auth)->assertOk()->json();

        $this->assertSameShape($this->fixture('trips-history'), $json);
        $this->assertSame('completed', $json['filter']);
        $this->assertSame([$this->trips[1]->id], array_column($json['trips'], 'id'));
        $this->assertSame(1, $json['totals']['trips']);
        $this->assertEquals((float) $this->trips[1]->batching_qty, $json['totals']['deliveredM3']);
        $this->assertNotNull($json['trips'][0]['completedAt']);
        $this->assertSame(['current' => 1, 'last' => 1, 'total' => 1, 'perPage' => 20], $json['page']);
    }

    public function test_the_trip_detail_not_started_says_start_and_hides_the_site_until_it_is_loaded(): void
    {
        $json = $this->getJson('/api/driver/v1/trips/' . $this->trips[0]->id, $this->auth)->assertOk()->json('trip');

        $this->assertSameShape($this->fixture('trip-detail-not-started')['trip'], $json);
        $this->assertSame('not_started', $json['status']);
        $this->assertSame('start', $json['nextAction']['kind']);
        $this->assertTrue($json['nextAction']['enabled']);
        $this->assertNull($json['site'], 'a truck shows the site only after loading');
        $this->assertFalse($json['siteRevealed']);
        $this->assertNotNull($json['pickup']);
        $this->assertSame(TripStages::STAGES, array_column($json['stages'], 'key'));
        $this->assertSame(array_fill(0, 7, 'pending'), array_column($json['stages'], 'state'));
        $this->assertTrue($json['showMap']);
        $this->assertSame('pickup', $json['mapTarget']);
        $this->assertTrue($json['isOnMyVehicle']);
        $this->assertFalse($json['pod']['required']);
        $this->assertNull($json['cashToCollect']);
    }

    public function test_the_running_trip_says_which_stage_to_finish_and_shows_the_site(): void
    {
        $json = $this->getJson('/api/driver/v1/trips/' . $this->trips[2]->id, $this->auth)->assertOk()->json('trip');

        $this->assertSame('in_progress', $json['status']);
        $this->assertSame(['finish_stage', 'travel', 'Arrived at site'], [$json['nextAction']['kind'], $json['nextAction']['stage'], $json['nextAction']['label']]);
        $this->assertSame(['done', 'done', 'current', 'pending', 'pending', 'pending', 'pending'], array_column($json['stages'], 'state'));
        $this->assertTrue($json['siteRevealed']);
        $this->assertNotNull($json['site']);
        $this->assertSame('site', $json['mapTarget']);
    }

    public function test_a_completed_trip_has_no_next_action_and_a_trip_of_another_driver_is_not_found(): void
    {
        $done = $this->getJson('/api/driver/v1/trips/' . $this->trips[1]->id, $this->auth)->assertOk()->json('trip');
        $this->assertSame('completed', $done['status']);
        $this->assertSame('none', $done['nextAction']['kind']);
        $this->assertFalse($done['nextAction']['enabled']);

        $other = LiveOrderSchedule::where('status', 'Active')->where(fn ($q) => $q->whereNull('driver_id')->orWhere('driver_id', '!=', $this->driver->id))
            ->where('transit_mixer_id', '!=', $this->truck->id)->latest('id')->first();
        if ($other) {
            $this->getJson('/api/driver/v1/trips/' . $other->id, $this->auth)->assertStatus(404)->assertJson(['code' => 'TRIP_NOT_FOUND']);
        }
    }

    public function test_a_trip_cleaned_at_the_plant_lists_the_return_before_the_cleaning(): void
    {
        $this->trips[0]->forceFill(['cleaning_place' => 'plant'])->save();

        $json = $this->getJson('/api/driver/v1/trips/' . $this->trips[0]->id, $this->auth)->assertOk()->json('trip');

        $this->assertSame(TripStages::PLANT_CLEANING_STAGES, array_column($json['stages'], 'key'));
        $this->assertSame('Cleaning at plant', collect($json['stages'])->firstWhere('key', 'cleaning')['label']);
    }

    public function test_a_declined_trip_says_so_and_is_not_the_next_trip(): void
    {
        $this->trips[0]->forceFill(['driver_response' => 'declined', 'driver_decline_reason' => 'Truck broke', 'driver_responded_at' => now()])->save();

        $json = $this->getJson('/api/driver/v1/trips/' . $this->trips[0]->id, $this->auth)->assertOk()->json('trip');
        $this->assertSame('declined', $json['status']);
        $this->assertSame('none', $json['nextAction']['kind']);
        $this->assertSame('Truck broke', $json['decline']['reason']);

        $home = $this->getJson('/api/driver/v1/home', $this->auth)->json();
        $this->assertNull($home['nextTrip']);
    }
}
