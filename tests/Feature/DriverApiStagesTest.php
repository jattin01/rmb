<?php

namespace Tests\Feature;

use App\Helpers\ScheduleClock;
use App\Models\Driver;
use App\Models\DriverLocationPing;
use App\Models\DriverTransitMixer;
use App\Models\LiveForecastNotification;
use App\Models\LiveOrderPumpSchedule;
use App\Models\LiveOrderSchedule;
use App\Models\LiveTripStageEvent;
use App\Models\LiveVehiclePosition;
use App\Models\TransitMixer;
use App\Models\User;
use App\Models\WialonUnit;
use App\Services\Stages\TripStages;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * The driver app API (/api/driver/v1): accept, decline, start, the stage taps and the GPS points. What the driver taps is
 * saved on the trip like every other stage update, so the Live Schedule and the forecast see it.
 * Runs on the local copy of the database inside a transaction that is rolled back.
 *   php artisan test tests/Feature/DriverApiStagesTest.php
 */
class DriverApiStagesTest extends TestCase
{
    use DatabaseTransactions;

    private Driver $driver;
    private User $user;
    private TransitMixer $truck;
    /** @var LiveOrderSchedule[] 0: not started, 1: not started, 2: running in the travel stage */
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

        $base = ScheduleClock::now()->startOfMinute()->subHours(1);
        foreach ($source as $i => $t) {
            $cols = ['driver_id' => $this->driver->id, 'transit_mixer_id' => $this->truck->id, 'schedule_date' => ScheduleClock::now()->toDateString(), 'driver_response' => null,
                'driver_responded_at' => null, 'driver_decline_reason' => null, 'trip' => $i + 1, 'cleaning_place' => 'site', 'actual_deviation' => null];
            $at = $base->copy()->addHours($i);
            foreach (TripStages::STAGES as $s) {
                $cols["planned_{$s}_start"] = $at->copy();
                $cols["planned_{$s}_end"] = $at->copy()->addMinutes(10);
                $cols["planned_{$s}_time"] = 10;
                $cols["actual_{$s}_start"] = $cols["actual_{$s}_end"] = $cols["actual_{$s}_time"] = null;
                $at->addMinutes(10);
            }
            if ($i === 2) {
                foreach (['loading', 'qc'] as $s) {
                    $cols["actual_{$s}_start"] = $base->copy()->subMinutes(40);
                    $cols["actual_{$s}_end"] = $base->copy()->subMinutes(30);
                }
                $cols['actual_travel_start'] = $base->copy()->subMinutes(30);
            }
            $t->forceFill($cols)->save();
            $this->trips[$i] = $t->fresh();
        }
        // The pump of these orders is installed: these tests are about the taps, not the pump (see PumpHoldTest).
        LiveOrderPumpSchedule::whereIn('order_id', collect($this->trips)->pluck('order_id'))->update(['actual_install_end' => ScheduleClock::now()->subMinutes(5)]);
        LiveTripStageEvent::where('trip_type', 'truck')->whereIn('trip_id', collect($this->trips)->pluck('id'))->delete();
        WialonUnit::where('vehicle_type', 'mixer')->where('vehicle_id', $this->truck->id)->delete();
        $this->driver->forceFill(['active_vehicle_type' => null, 'active_vehicle_id' => null])->save();
        $this->user->tokens()->delete();
        $this->auth = ['Authorization' => 'Bearer ' . $this->user->createToken('driver-app', ['driver-app'])->plainTextToken];
    }

    private function url(int $i, string $action): string
    {
        return '/api/driver/v1/trips/' . $this->trips[$i]->id . '/' . $action;
    }

    private function approvers(): int
    {
        $order = $this->trips[0]->order;

        return User::whereHas('role', fn ($q) => $q->whereIn('name', config('wialon.forecast.dispatch_roles')))
            ->whereHas('access_rights', fn ($q) => $q->where('group_company_id', $order->group_company_id))->count();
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
                    if (is_array($value[0])) {
                        $this->assertSameShape($value[0], $actual[$key][0], "{$path}{$key}.");
                    }
                } else {
                    $this->assertSameShape($value, $actual[$key], "{$path}{$key}.");
                }
            }
        }
    }

    public function test_the_answers_have_the_fields_of_the_cash_app(): void
    {
        $this->assertSameShape($this->fixture('trip-accept'), $this->postJson($this->url(0, 'accept'), [], $this->auth)->assertOk()->json());
        $this->assertSameShape($this->fixture('trip-decline'), $this->postJson($this->url(1, 'decline'), ['reason' => 'x'], $this->auth)->assertOk()->json());
        $this->assertSameShape($this->fixture('trip-stage'), $this->postJson($this->url(2, 'stage'), ['stage' => 'travel'], $this->auth)->assertOk()->json());
        $this->assertSameShape($this->fixture('trip-stage-already-done'), $this->postJson($this->url(2, 'stage'), ['stage' => 'travel'], $this->auth)->assertOk()->json());
        $this->assertSameShape($this->fixture('error-stage-mismatch'), $this->postJson($this->url(2, 'stage'), ['stage' => 'cleaning'], $this->auth)->assertStatus(409)->json());
        $this->assertSameShape($this->fixture('location'), $this->postJson('/api/driver/v1/location', ['points' => [
            ['latitude' => 25.2, 'longitude' => 55.3, 'recordedAt' => ScheduleClock::now()->format('Y-m-d\TH:i:s')],
        ]], $this->auth)->assertOk()->json());
    }

    public function test_the_start_answer_has_the_fields_of_the_cash_app(): void
    {
        foreach (['travel', 'insp', 'pouring', 'cleaning', 'return'] as $stage) {
            $this->postJson($this->url(2, 'stage'), ['stage' => $stage], $this->auth)->assertOk();
        }

        $this->assertSameShape($this->fixture('trip-start'), $this->postJson($this->url(0, 'start'), [], $this->auth)->assertOk()->json());
    }

    public function test_accept_is_saved_and_a_started_trip_cannot_be_answered(): void
    {
        $json = $this->postJson($this->url(0, 'accept'), [], $this->auth)->assertOk()->json('trip');
        $this->assertSame('accepted', $json['response']);
        $this->assertSame('accepted', $this->trips[0]->fresh()->driver_response);
        $this->assertNotNull($this->trips[0]->fresh()->driver_responded_at);

        $this->postJson($this->url(2, 'accept'), [], $this->auth)->assertStatus(409)->assertJson(['code' => 'TRIP_ALREADY_STARTED']);
    }

    public function test_decline_needs_a_reason_tells_dispatch_and_keeps_the_schedule(): void
    {
        $this->postJson($this->url(0, 'decline'), [], $this->auth)->assertStatus(422)->assertJson(['code' => 'VALIDATION_ERROR']);
        LiveForecastNotification::query()->delete();
        $planned = $this->trips[0]->planned_loading_start;

        $json = $this->postJson($this->url(0, 'decline'), ['reason' => 'Truck is broken'], $this->auth)->assertOk()->json('trip');

        $this->assertSame('declined', $json['status']);
        $this->assertSame('Truck is broken', $json['decline']['reason']);
        $this->assertSame('none', $json['nextAction']['kind']);
        $this->assertEquals($planned, $this->trips[0]->fresh()->planned_loading_start, 'the schedule is not changed');
        $told = LiveForecastNotification::where('type', 'declined')->where('order_id', $this->trips[0]->order_id)->get();
        $this->assertSame($this->approvers(), $told->count());
        if ($told->isNotEmpty()) {
            $this->assertStringContainsString('declined', $told->first()->title);
            $this->assertStringContainsString('Truck is broken', $told->first()->body);
        }

        $this->postJson($this->url(0, 'start'), [], $this->auth)->assertStatus(409)->assertJson(['code' => 'TRIP_DECLINED']);
    }

    public function test_start_is_refused_while_another_trip_runs_then_loading_starts_and_the_start_is_logged_as_the_driver(): void
    {
        $this->postJson($this->url(0, 'start'), [], $this->auth)->assertStatus(409)->assertJson(['code' => 'ANOTHER_TRIP_ACTIVE', 'activeTripId' => $this->trips[2]->id]);

        // The running trip is finished: travel, insp, pouring, cleaning, return.
        foreach (['travel', 'insp', 'pouring', 'cleaning', 'return'] as $stage) {
            $this->postJson($this->url(2, 'stage'), ['stage' => $stage], $this->auth)->assertOk();
        }
        $this->assertNotNull($this->trips[2]->fresh()->actual_return_end);

        $json = $this->postJson($this->url(0, 'start'), ['latitude' => 25.1, 'longitude' => 55.2], $this->auth)->assertOk()->json();

        $this->assertSame('in_progress', $json['trip']['status']);
        $this->assertSame('loading', $json['trip']['currentStage']['key']);
        $this->assertSame('accepted', $json['trip']['response'], 'starting is accepting');
        $this->assertTrue($json['tracking']['active']);
        $this->assertNotNull($this->trips[0]->fresh()->actual_loading_start);
        $event = LiveTripStageEvent::where('trip_id', $this->trips[0]->id)->where('trip_type', 'truck')->where('kind', 'start')->first();
        $this->assertSame('driver', $event->source);
        $this->assertTrue((bool) $event->applied);
        $this->assertEquals(25.1, (float) $event->latitude);

        // Starting again changes nothing.
        $again = $this->postJson($this->url(0, 'start'), [], $this->auth)->assertOk()->json('trip');
        $this->assertSame('loading', $again['currentStage']['key']);
    }

    public function test_the_stage_taps_go_one_by_one_are_saved_on_the_trip_and_logged_as_the_driver(): void
    {
        $json = $this->postJson($this->url(2, 'stage'), ['stage' => 'travel'], $this->auth)->assertOk()->json();

        $this->assertFalse($json['alreadyDone']);
        $this->assertSame('insp', $json['trip']['currentStage']['key']);
        $this->assertSame(['finish_stage', 'insp', 'Start pouring'], [$json['trip']['nextAction']['kind'], $json['trip']['nextAction']['stage'], $json['trip']['nextAction']['label']]);
        $this->assertTrue($json['tracking']['active']);
        $trip = $this->trips[2]->fresh();
        $this->assertNotNull($trip->actual_travel_end);
        $this->assertNotNull($trip->actual_insp_start, 'the next stage starts');
        $this->assertSame('driver', LiveTripStageEvent::where('trip_id', $trip->id)->where('stage', 'travel')->where('kind', 'end')->value('source'));
        $this->assertSame('driver', collect($json['trip']['stages'])->firstWhere('key', 'travel')['confirmedBy']);

        // The same stage again is not an error.
        $again = $this->postJson($this->url(2, 'stage'), ['stage' => 'travel'], $this->auth)->assertOk()->json();
        $this->assertTrue($again['alreadyDone']);
        $this->assertSame(1, LiveTripStageEvent::where('trip_id', $trip->id)->where('stage', 'travel')->where('kind', 'end')->where('applied', true)->count());
    }

    public function test_a_wrong_stage_an_unknown_stage_and_a_trip_not_started_are_refused(): void
    {
        $mismatch = $this->postJson($this->url(2, 'stage'), ['stage' => 'pouring'], $this->auth)->assertStatus(409)->json();
        $this->assertSame('STAGE_MISMATCH', $mismatch['code']);
        $this->assertSame('travel', $mismatch['currentStage']);
        $this->assertStringContainsString('On the way to site', $mismatch['message']);

        $unknown = $this->postJson($this->url(2, 'stage'), ['stage' => 'bogus'], $this->auth)->assertStatus(422)->json();
        $this->assertSame('VALIDATION_ERROR', $unknown['code']);
        $this->assertStringContainsString('loading', $unknown['fields']['stage']);

        $this->postJson($this->url(0, 'stage'), ['stage' => 'loading'], $this->auth)->assertStatus(409)->assertJson(['code' => 'TRIP_NOT_STARTED']);
        $this->postJson($this->url(2, 'stage'), [], $this->auth)->assertStatus(422)->assertJson(['code' => 'VALIDATION_ERROR']);
    }

    public function test_a_tap_made_offline_keeps_its_time_and_a_time_in_the_future_is_the_server_time(): void
    {
        $now = ScheduleClock::now();
        $tenMinutesAgo = $now->copy()->subMinutes(10)->format('Y-m-d\TH:i:s');
        $this->postJson($this->url(2, 'stage'), ['stage' => 'travel', 'at' => $tenMinutesAgo], $this->auth)->assertOk();
        $this->assertEquals(substr($tenMinutesAgo, 0, 16), Carbon::parse($this->trips[2]->fresh()->actual_travel_end)->format('Y-m-d\TH:i'));

        $this->postJson($this->url(2, 'stage'), ['stage' => 'insp', 'at' => $now->copy()->addHours(3)->format('Y-m-d\TH:i:s')], $this->auth)->assertOk();
        $this->assertTrue(Carbon::parse($this->trips[2]->fresh()->actual_insp_end)->lte(ScheduleClock::now()->addMinute()), 'never later than now');
    }

    public function test_a_trip_of_another_truck_needs_that_truck_to_be_selected(): void
    {
        $other = TransitMixer::where('status', 'Active')->where('id', '!=', $this->truck->id)->first();
        $this->trips[0]->forceFill(['transit_mixer_id' => $other->id])->save();
        // The driver is working on the running trip's truck.
        $this->getJson('/api/driver/v1/home', $this->auth)->assertOk();

        $this->postJson($this->url(0, 'accept'), [], $this->auth)->assertStatus(409)->assertJson(['code' => 'VEHICLE_MISMATCH']);
    }

    public function test_the_gps_points_are_kept_and_the_phone_is_the_position_only_when_wialon_gives_none(): void
    {
        $this->getJson('/api/driver/v1/home', $this->auth)->assertOk();   // the truck of the running trip is chosen
        $point = fn (string $at) => ['latitude' => 25.2, 'longitude' => 55.3, 'speed' => 10, 'heading' => 90, 'accuracy' => 5, 'recordedAt' => $at];
        $now = ScheduleClock::now();

        // No GPS unit: the phone is the position.
        $json = $this->postJson('/api/driver/v1/location', ['points' => [
            $point($now->copy()->subMinute()->format('Y-m-d\TH:i:s')),
            $point($now->copy()->subDays(3)->format('Y-m-d\TH:i:s')),       // the phone's clock is far off: dropped
        ]], $this->auth)->assertOk()->json();

        $this->assertSame(1, $json['accepted']);
        $this->assertSame(1, $json['rejected']);
        $this->assertSame('travel', $json['currentStage']);
        $this->assertTrue($json['tracking']['active']);
        $this->assertSame(1, DriverLocationPing::where('driver_id', $this->driver->id)->count());
        $this->assertSame($this->trips[2]->id, DriverLocationPing::where('driver_id', $this->driver->id)->value('trip_id'));
        $position = LiveVehiclePosition::where('vehicle_type', 'mixer')->where('vehicle_id', $this->truck->id)->first();
        $this->assertNotNull($position);
        $this->assertEquals(36.0, (float) $position->speed_kmh, 'm/s to km/h');

        // A GPS unit that gives a fresh position: the phone point is kept but is not the position.
        WialonUnit::create(['group_company_id' => $this->truck->group_company_id, 'wialon_id' => 987654, 'name' => 'T', 'name_key' => 't', 'vehicle_type' => 'mixer', 'vehicle_id' => $this->truck->id,
            'last_lat' => 25.0, 'last_lng' => 55.0, 'last_position_at' => ScheduleClock::now()]);
        $this->postJson('/api/driver/v1/location', ['points' => [$point($now->format('Y-m-d\TH:i:s'))]], $this->auth)->assertOk();

        $this->assertSame(2, DriverLocationPing::where('driver_id', $this->driver->id)->count());
        $this->assertSame(1, LiveVehiclePosition::where('vehicle_type', 'mixer')->where('vehicle_id', $this->truck->id)->count());

        $this->postJson('/api/driver/v1/location', ['points' => []], $this->auth)->assertStatus(422)->assertJson(['code' => 'VALIDATION_ERROR']);
    }

    public function test_the_actions_need_a_vehicle(): void
    {
        $this->trips[2]->forceFill(['driver_id' => null, 'transit_mixer_id' => null])->save();
        $this->trips[0]->forceFill(['driver_id' => null, 'transit_mixer_id' => null])->save();
        $this->trips[1]->forceFill(['driver_id' => null, 'transit_mixer_id' => null])->save();
        DriverTransitMixer::where('driver_id', $this->driver->id)->update(['status' => 'Inactive']);
        TransitMixer::where('driver_id', $this->driver->id)->update(['driver_id' => null]);

        $this->postJson('/api/driver/v1/location', ['points' => [['latitude' => 1, 'longitude' => 1, 'recordedAt' => now()->toIso8601String()]]], $this->auth)
            ->assertStatus(409)->assertJson(['code' => 'VEHICLE_NOT_SELECTED']);
    }
}
