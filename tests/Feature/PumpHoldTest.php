<?php

namespace Tests\Feature;

use App\Helpers\ScheduleClock;
use App\Models\Driver;
use App\Models\DriverDevice;
use App\Models\DriverNotification;
use App\Models\DriverTransitMixer;
use App\Models\LiveOrder;
use App\Models\LiveOrderPumpSchedule;
use App\Models\LiveOrderSchedule;
use App\Models\LiveTripStageEvent;
use App\Models\TransitMixer;
use App\Models\User;
use App\Services\CustomerApp\CustomerOrders;
use App\Services\DriverApp\DriverPush;
use App\Services\Stages\OrderStages;
use App\Services\Stages\TripForecast;
use App\Services\Stages\TripStages;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * A truck cannot start pouring before the pump of its order is installed. The site inspection can end, then the truck waits
 * for the pump, and pouring starts when the pump install ends. The pumps of an order then pour when its trucks pour: a pump
 * starts pouring with the first truck and finishes with the last. Only the stages recorded on a trip: the scheduling engine is
 * not involved.
 * Runs on the local copy of the database inside a transaction that is rolled back:
 *   php artisan test tests/Feature/PumpHoldTest.php
 */
class PumpHoldTest extends TestCase
{
    use DatabaseTransactions;

    private Driver $driver;
    private User $user;
    private TransitMixer $truck;
    private LiveOrderSchedule $trip;
    private LiveOrderPumpSchedule $job;
    private array $auth;
    private Carbon $now;

    protected function setUp(): void
    {
        parent::setUp();
        $withTruck = DriverTransitMixer::where('status', 'Active')->whereIn('transit_mixer_id', TransitMixer::where('status', 'Active')->pluck('id'))->pluck('driver_id');
        $this->driver = Driver::where('status', 'Active')->whereNotNull('user_id')->whereNotNull('phone')->whereIn('id', $withTruck)
            ->whereIn('user_id', User::where('status', 'Active')->pluck('id'))->first() ?? new Driver();
        $this->user = $this->driver->exists ? (User::find($this->driver->user_id) ?? new User()) : new User();
        $trip = LiveOrderSchedule::where('status', 'Active')->whereHas('order')->latest('id')->first();
        $job = LiveOrderPumpSchedule::where('status', 'Active')->latest('id')->first();
        if (! $this->driver->exists || ! $this->user->exists || ! $trip || ! $job) {
            $this->markTestSkipped('Needs an active driver with a login and a truck, a live truck trip and a live pump job in the local database copy.');
        }
        $this->truck = TransitMixer::find(DriverTransitMixer::where('driver_id', $this->driver->id)->where('status', 'Active')
            ->whereIn('transit_mixer_id', TransitMixer::where('status', 'Active')->pluck('id'))->value('transit_mixer_id'));
        $this->now = ScheduleClock::now()->startOfMinute();

        // The truck trip is at its site inspection (loading, QC and travel done), on the driver's truck.
        $at = $this->now->copy()->subHours(1);
        $cols = ['driver_id' => $this->driver->id, 'transit_mixer_id' => $this->truck->id, 'schedule_date' => $this->now->toDateString(), 'driver_response' => 'accepted',
            'cleaning_place' => 'site', 'actual_deviation' => null, 'pump_id' => null, 'pump_trip' => null, 'actual_delivery_start' => null];
        foreach (TripStages::STAGES as $s) {
            $cols["actual_{$s}_start"] = $cols["actual_{$s}_end"] = $cols["actual_{$s}_time"] = null;
            $cols["planned_{$s}_start"] = $at->copy();
            $cols["planned_{$s}_end"] = $at->copy()->addMinutes(10);
        }
        foreach (['loading', 'qc', 'travel'] as $s) {
            $cols["actual_{$s}_start"] = $at->copy();
            $cols["actual_{$s}_end"] = $at->copy()->addMinutes(5);
            $cols["actual_{$s}_time"] = 5;
            $at->addMinutes(5);
        }
        $cols['actual_insp_start'] = $at->copy();
        $trip->forceFill($cols)->save();
        $this->trip = $trip->fresh();

        // The order has this one truck trip and one pump job, at its installation: the other trips and jobs of the copy are out of the way.
        LiveOrderSchedule::where('order_id', $trip->order_id)->where('id', '!=', $trip->id)->update(['status' => 'Inactive']);
        LiveOrderPumpSchedule::where('order_id', $trip->order_id)->update(['status' => 'Inactive']);
        $this->job = $this->makeJob(1, 900001);

        $this->driver->forceFill(['active_vehicle_type' => null, 'active_vehicle_id' => null])->save();
        $this->user->tokens()->delete();
        $this->auth = ['Authorization' => 'Bearer ' . $this->user->createToken('driver-app', ['driver-app'])->plainTextToken];
    }

    /** A pump job of the trip's order: qc, travel and inspection done, installing. */
    private function makeJob(int $tripNo, int $pumpId): LiveOrderPumpSchedule
    {
        $source = LiveOrderPumpSchedule::where('status', 'Active')->latest('id')->first() ?? LiveOrderPumpSchedule::latest('id')->first();
        $job = $source->replicate();
        $clear = [];
        foreach (TripStages::PUMP_STAGES as $s) {
            $clear += ["actual_{$s}_start" => null, "actual_{$s}_end" => null, "actual_{$s}_time" => null];
        }
        $at = $this->now->copy()->subMinutes(50);
        foreach (['qc', 'travel', 'insp'] as $s) {
            $clear["actual_{$s}_start"] = $at->copy();
            $clear["actual_{$s}_end"] = $at->copy()->addMinutes(5);
            $clear["actual_{$s}_time"] = 5;
            $at->addMinutes(6);
        }
        $clear['actual_install_start'] = $at->copy();
        $job->forceFill($clear + ['order_id' => $this->trip->order_id, 'status' => 'Active', 'trip' => $tripNo, 'pump_id' => $pumpId, 'driver_response' => 'accepted', 'actual_delivery_start' => null])->save();

        return $job->fresh();
    }

    /** The pump install ends now: through the same path the operator's tap, the GPS and Dispatch use. */
    private function installEnds(?LiveOrderPumpSchedule $job = null, ?Carbon $at = null): void
    {
        $job = $job ?? $this->job;
        $this->stages()->finish($job, 'install', $at ?? $this->now->copy()->subMinutes(1), LiveTripStageEvent::DRIVER);
    }

    /** Another active truck trip of the order. */
    private function otherTruck(bool $poured): LiveOrderSchedule
    {
        $t = $this->trip->replicate();
        $cols = ['trip' => 2, 'pump_id' => null, 'pump_trip' => null];
        foreach (TripStages::STAGES as $s) {
            $cols["actual_{$s}_start"] = $cols["actual_{$s}_end"] = $cols["actual_{$s}_time"] = null;
        }
        if ($poured) {
            $at = $this->now->copy()->subMinutes(30);
            foreach (['loading', 'qc', 'travel', 'insp', 'pouring'] as $s) {
                $cols["actual_{$s}_start"] = $at->copy();
                $cols["actual_{$s}_end"] = $at->copy()->addMinutes(4);
                $at->addMinutes(5);
            }
        }
        $t->forceFill($cols)->save();

        return $t->fresh();
    }

    private function stages(): TripStages
    {
        return app(TripStages::class);
    }

    private function trip(): LiveOrderSchedule
    {
        return $this->trip = $this->trip->fresh();
    }

    private function job(?LiveOrderPumpSchedule $job = null): LiveOrderPumpSchedule
    {
        return ($job ?? $this->job)->fresh();
    }

    private function events(\Illuminate\Database\Eloquent\Model $trip, string $stage, string $kind)
    {
        return LiveTripStageEvent::where('trip_type', TripStages::typeOf($trip))->where('trip_id', $trip->id)->where('stage', $stage)->where('kind', $kind)->get();
    }

    // ------------------------------------------------------------------ the truck waits, the install releases it

    public function test_the_site_inspection_can_end_and_the_truck_waits_for_the_pump(): void
    {
        $this->assertNotNull(TripStages::pumpHold($this->trip, 'insp'));

        $this->assertTrue($this->stages()->finish($this->trip, 'insp', $this->now->copy()->subMinutes(10), LiveTripStageEvent::DRIVER));

        $trip = $this->trip();
        $this->assertNotNull($trip->actual_insp_end, 'the inspection ended');
        $this->assertNull($trip->actual_pouring_start, 'pouring did not start');
        $this->assertTrue(TripStages::waitingForPump($trip));
        $this->assertNull(TripStages::current($trip));
        $end = $this->events($trip, 'insp', 'end')->first();
        $this->assertTrue((bool) $end->applied);
        $this->assertStringContainsString('pump', $end->note);
        $this->assertCount(0, $this->events($trip, 'pouring', 'start'));
    }

    public function test_pouring_starts_when_the_pump_install_ends(): void
    {
        $this->stages()->finish($this->trip, 'insp', $this->now->copy()->subMinutes(10), LiveTripStageEvent::DRIVER);
        $this->assertTrue(TripStages::waitingForPump($this->trip()));

        $this->installEnds(null, $this->now->copy()->subMinutes(2));

        $trip = $this->trip();
        $this->assertFalse(TripStages::waitingForPump($trip));
        $this->assertSame('pouring', TripStages::current($trip));
        $this->assertEquals($this->now->copy()->subMinute(), Carbon::parse($trip->actual_pouring_start), 'a minute after the install ended');
        $this->assertEquals($trip->actual_pouring_start, $trip->actual_delivery_start);
        $started = $this->events($trip, 'pouring', 'start')->first();
        $this->assertTrue((bool) $started->applied);
        $this->assertSame('The pump is installed.', $started->note);
    }

    public function test_when_the_pump_install_ended_before_the_inspection_pouring_starts_at_once_as_before(): void
    {
        $this->installEnds(null, $this->now->copy()->subMinutes(5));
        $this->assertNull(TripStages::pumpHold($this->trip, 'insp'));

        $this->stages()->finish($this->trip, 'insp', $this->now->copy()->subMinutes(1), LiveTripStageEvent::DRIVER);

        $this->assertSame('pouring', TripStages::current($this->trip()));
        $this->assertFalse(TripStages::waitingForPump($this->trip));
    }

    public function test_an_install_that_has_started_but_not_ended_still_holds(): void
    {
        $this->assertNotNull(TripStages::pumpHold($this->trip, 'insp'));
        $this->assertNull($this->job->actual_install_end);
    }

    public function test_only_the_step_before_pouring_waits_and_only_a_truck(): void
    {
        foreach (['loading', 'qc', 'travel', 'pouring', 'cleaning', 'return'] as $stage) {
            $this->assertNull(TripStages::pumpHold($this->trip, $stage), $stage);
        }
        foreach (TripStages::PUMP_STAGES as $stage) {
            $this->assertNull(TripStages::pumpHold($this->job, $stage), 'pump ' . $stage);
        }
    }

    public function test_an_order_without_an_active_pump_job_has_nothing_to_wait_for(): void
    {
        LiveOrderPumpSchedule::where('order_id', $this->trip->order_id)->update(['status' => 'Inactive']);

        $this->assertNull(TripStages::pumpHold($this->trip, 'insp'));
        $this->stages()->finish($this->trip, 'insp', $this->now->copy()->subMinutes(1), LiveTripStageEvent::DRIVER);
        $this->assertSame('pouring', TripStages::current($this->trip()));
    }

    // ------------------------------------------------------------------ several pumps

    public function test_with_two_pumps_the_first_install_that_ends_releases_the_truck(): void
    {
        $second = $this->makeJob(2, 900002);
        $this->stages()->finish($this->trip, 'insp', $this->now->copy()->subMinutes(10), LiveTripStageEvent::DRIVER);
        $this->assertTrue(TripStages::waitingForPump($this->trip()));

        $this->installEnds($second, $this->now->copy()->subMinutes(2));

        $this->assertSame('pouring', TripStages::current($this->trip()), 'one installed pump is enough: a truck pours into whichever pump is ready');
        $this->assertNull($this->job()->actual_install_end, 'the other pump is still installing');
    }

    public function test_a_truck_booked_on_a_pump_waits_for_that_pump(): void
    {
        $second = $this->makeJob(2, 900002);
        $this->trip->forceFill(['pump_id' => 900001, 'pump_trip' => 1])->save();
        $this->stages()->finish($this->trip(), 'insp', $this->now->copy()->subMinutes(10), LiveTripStageEvent::DRIVER);

        $this->installEnds($second, $this->now->copy()->subMinutes(3));
        $this->assertTrue(TripStages::waitingForPump($this->trip()), 'the other pump is installed, its own is not');

        $this->installEnds(null, $this->now->copy()->subMinutes(2));
        $this->assertSame('pouring', TripStages::current($this->trip()));
    }

    public function test_every_waiting_truck_of_the_order_starts_when_the_pump_is_installed(): void
    {
        $other = $this->otherTruck(false);
        $other->forceFill(['actual_loading_start' => $this->now->copy()->subMinutes(80), 'actual_loading_end' => $this->now->copy()->subMinutes(70), 'actual_qc_start' => $this->now->copy()->subMinutes(70),
            'actual_qc_end' => $this->now->copy()->subMinutes(60), 'actual_travel_start' => $this->now->copy()->subMinutes(60), 'actual_travel_end' => $this->now->copy()->subMinutes(30),
            'actual_insp_start' => $this->now->copy()->subMinutes(30)])->save();
        $this->stages()->finish($this->trip, 'insp', $this->now->copy()->subMinutes(10), LiveTripStageEvent::DRIVER);
        $this->stages()->finish($other->fresh(), 'insp', $this->now->copy()->subMinutes(8), LiveTripStageEvent::DRIVER);

        $this->installEnds(null, $this->now->copy()->subMinutes(2));

        $this->assertSame('pouring', TripStages::current($this->trip()));
        $this->assertSame('pouring', TripStages::current($other->fresh()));
    }

    // ------------------------------------------------------------------ the pumps pour when the trucks pour

    public function test_the_pump_starts_pouring_with_the_first_truck(): void
    {
        $this->installEnds(null, $this->now->copy()->subMinutes(30));
        $pumpStart = Carbon::parse($this->job()->actual_pouring_start);   // it began when its install ended
        $this->assertEquals($this->now->copy()->subMinutes(29), $pumpStart);

        $this->stages()->finish($this->trip, 'insp', $this->now->copy()->subMinutes(4), LiveTripStageEvent::DRIVER);

        $truckStart = Carbon::parse($this->trip()->actual_pouring_start);
        $job = $this->job();
        $this->assertEquals($truckStart, Carbon::parse($job->actual_pouring_start), 'the pump pours when the truck pours');
        $this->assertSame('pouring', TripStages::current($job));
        $event = $this->events($job, 'pouring', 'start')->last();
        $this->assertSame('auto', $event->source);
        $this->assertSame('Pouring started with the first truck.', $event->note);
    }

    public function test_the_pump_driver_cannot_end_pouring_before_a_truck_has_poured(): void
    {
        $this->installEnds(null, $this->now->copy()->subMinutes(30));
        $job = $this->job();
        $this->assertSame('pouring', TripStages::current($job));
        $this->assertTrue(TripStages::pumpAwaitsTruck($job), 'the pump pours and no truck has started pouring');

        $other = $this->otherTruck(false);                       // trip 2, not started
        $this->stages()->finish($this->trip, 'insp', $this->now->copy()->subMinutes(4), LiveTripStageEvent::DRIVER);
        $this->assertTrue(TripStages::pumpAwaitsTruck($this->job()), 'trip 1 pours, trip 2 has not started: the pump stays');

        $other->forceFill(['status' => 'Inactive'])->save();
        $this->assertTrue(TripStages::pumpAwaitsTruck($this->job()), 'trip 1 still pours');
        $this->stages()->finish($this->trip(), 'pouring', $this->now->copy()->subMinutes(1), LiveTripStageEvent::DRIVER);
        $this->assertFalse(TripStages::pumpAwaitsTruck($this->job()), 'the last truck is done');
    }

    public function test_a_pump_that_is_not_pouring_or_an_order_without_trucks_has_nothing_to_wait_for(): void
    {
        $this->assertFalse(TripStages::pumpAwaitsTruck($this->job()), 'still installing');
        $this->assertFalse(TripStages::pumpAwaitsTruck($this->trip()), 'a truck is never held by this');
        $this->installEnds(null, $this->now->copy()->subMinutes(30));
        $this->trip()->forceFill(['status' => 'Inactive'])->save();

        $this->assertFalse(TripStages::pumpAwaitsTruck($this->job()));
    }

    public function test_a_later_truck_does_not_move_the_pump_start(): void
    {
        $this->installEnds(null, $this->now->copy()->subMinutes(30));
        $this->stages()->finish($this->trip, 'insp', $this->now->copy()->subMinutes(10), LiveTripStageEvent::DRIVER);
        $pumpStart = $this->job()->actual_pouring_start;
        $other = $this->otherTruck(false);
        $other->forceFill(['actual_loading_start' => $this->now->copy()->subMinutes(50), 'actual_loading_end' => $this->now->copy()->subMinutes(45), 'actual_qc_start' => $this->now->copy()->subMinutes(45),
            'actual_qc_end' => $this->now->copy()->subMinutes(40), 'actual_travel_start' => $this->now->copy()->subMinutes(40), 'actual_travel_end' => $this->now->copy()->subMinutes(20),
            'actual_insp_start' => $this->now->copy()->subMinutes(20)])->save();

        $this->stages()->finish($other->fresh(), 'insp', $this->now->copy()->subMinutes(3), LiveTripStageEvent::DRIVER);

        $this->assertEquals($pumpStart, $this->job()->actual_pouring_start);
    }

    public function test_the_pump_finishes_pouring_with_the_last_truck(): void
    {
        $this->installEnds(null, $this->now->copy()->subMinutes(30));
        $other = $this->otherTruck(false);                       // a trip of the order that has not run yet
        $this->stages()->finish($this->trip, 'insp', $this->now->copy()->subMinutes(10), LiveTripStageEvent::DRIVER);
        $this->stages()->finish($this->trip(), 'pouring', $this->now->copy()->subMinutes(2), LiveTripStageEvent::DRIVER);

        $this->assertSame('pouring', TripStages::current($this->job()), 'a truck of the order has not poured yet');

        $other->forceFill(['status' => 'Inactive'])->save();    // it is not going to run
        $this->stages()->finish($this->trip(), 'pouring', $this->now->copy()->subMinutes(1), LiveTripStageEvent::DRIVER);   // already ended: changes nothing
        $this->assertSame('pouring', TripStages::current($this->job()), 'only the end of a truck asks the pump to follow');
    }

    public function test_the_pump_ends_when_the_last_truck_ends(): void
    {
        $this->installEnds(null, $this->now->copy()->subMinutes(30));
        $poured = $this->otherTruck(true);                       // the other truck of the order has finished pouring
        $this->stages()->finish($this->trip, 'insp', $this->now->copy()->subMinutes(10), LiveTripStageEvent::DRIVER);
        $this->assertSame('pouring', TripStages::current($this->job()));

        $this->stages()->finish($this->trip(), 'pouring', $this->now->copy()->subMinutes(1), LiveTripStageEvent::DRIVER);

        $job = $this->job();
        $this->assertNotNull($job->actual_pouring_end);
        $this->assertSame('cleaning', TripStages::current($job), 'the pump goes on to cleaning like when the operator taps');
        $end = $this->events($job, 'pouring', 'end')->last();
        $this->assertSame('auto', $end->source);
        $this->assertSame('Pouring ended with the last truck.', $end->note);
        $this->assertNotNull($poured->fresh());
    }

    public function test_with_two_pumps_both_end_with_the_last_truck(): void
    {
        $second = $this->makeJob(2, 900002);
        $this->installEnds(null, $this->now->copy()->subMinutes(30));
        $this->installEnds($second, $this->now->copy()->subMinutes(28));
        $this->stages()->finish($this->trip, 'insp', $this->now->copy()->subMinutes(10), LiveTripStageEvent::DRIVER);
        $this->assertEquals(Carbon::parse($this->trip()->actual_pouring_start), Carbon::parse($this->job()->actual_pouring_start));
        $this->assertEquals(Carbon::parse($this->trip->actual_pouring_start), Carbon::parse($this->job($second)->actual_pouring_start));

        $this->stages()->finish($this->trip(), 'pouring', $this->now->copy()->subMinutes(1), LiveTripStageEvent::DRIVER);

        $this->assertNotNull($this->job()->actual_pouring_end);
        $this->assertNotNull($this->job($second)->actual_pouring_end);
    }

    public function test_a_pump_stage_the_operator_already_recorded_is_left_alone(): void
    {
        $this->installEnds(null, $this->now->copy()->subMinutes(30));
        $this->stages()->finish($this->job(), 'pouring', $this->now->copy()->subMinutes(5), LiveTripStageEvent::DRIVER);
        $ended = $this->job()->actual_pouring_end;
        $this->stages()->finish($this->trip, 'insp', $this->now->copy()->subMinutes(4), LiveTripStageEvent::DRIVER);
        $this->stages()->finish($this->trip(), 'pouring', $this->now->copy()->subMinutes(1), LiveTripStageEvent::DRIVER);

        $this->assertEquals($ended, $this->job()->actual_pouring_end, 'the first update stays');
    }

    // ------------------------------------------------------------------ Dispatch, the apps, the forecast

    public function test_dispatch_sees_the_waiting_truck_and_the_install_releases_it(): void
    {
        $order = LiveOrder::find($this->trip->order_id);
        $service = app(OrderStages::class);
        $this->assertNull($service->update($order, ['type' => 'truck', 'id' => $this->trip->id, 'action' => 'finish', 'stage' => 'insp']));

        $truck = collect($service->forOrder($order)['jobs'])->firstWhere('id', $this->trip->id);
        $this->assertTrue($truck['waiting']);
        $this->assertFalse($truck['done'], 'a truck waiting for its pump is not finished');
        $this->assertNull($truck['current']);

        $this->assertNull($service->update($order, ['type' => 'pump', 'id' => $this->job->id, 'action' => 'finish', 'stage' => 'install']));
        $truck = collect($service->forOrder($order)['jobs'])->firstWhere('id', $this->trip->id);
        $this->assertFalse($truck['waiting']);
        $this->assertSame('pouring', $truck['current']);
    }

    public function test_dispatch_can_still_correct_the_times_of_a_stage(): void
    {
        $order = LiveOrder::find($this->trip->order_id);
        $start = $this->now->copy()->subMinutes(30)->format('Y-m-d H:i:s');

        $this->assertNull(app(OrderStages::class)->update($order, ['type' => 'truck', 'id' => $this->trip->id, 'action' => 'correct', 'stage' => 'insp', 'start' => $start]));
    }

    public function test_the_driver_app_shows_waiting_and_answers_409_to_pouring(): void
    {
        $this->postJson('/api/driver/v1/trips/' . $this->trip->id . '/stage', ['stage' => 'insp'], $this->auth)->assertOk();

        $detail = $this->getJson('/api/driver/v1/trips/' . $this->trip->id, $this->auth)->assertOk()->json('trip');
        $this->assertSame('waiting_for_pump', $detail['currentStage']['key']);
        $this->assertSame('Waiting for the pump', $detail['currentStage']['label']);
        $this->assertSame('in_progress', $detail['status']);
        $this->assertSame('none', $detail['nextAction']['kind']);
        $this->assertFalse($detail['nextAction']['enabled']);
        $this->assertSame('pump', $detail['nextAction']['waitingFor']);
        $this->assertSame('Waiting for the pump to be installed', $detail['nextAction']['label']);

        $this->postJson('/api/driver/v1/trips/' . $this->trip->id . '/stage', ['stage' => 'pouring'], $this->auth)->assertStatus(409)->assertJsonPath('code', 'WAITING_FOR_PUMP');
        $again = $this->postJson('/api/driver/v1/trips/' . $this->trip->id . '/stage', ['stage' => 'insp'], $this->auth)->assertOk()->json();
        $this->assertTrue($again['alreadyDone'], 'a repeat of the inspection tap is answered as already done');
        $this->assertNull($this->trip()->actual_pouring_start);

        $this->installEnds(null, $this->now->copy()->subMinutes(1));
        $detail = $this->getJson('/api/driver/v1/trips/' . $this->trip->id, $this->auth)->assertOk()->json('trip');
        $this->assertSame('pouring', $detail['currentStage']['key']);
        $this->assertSame('finish_stage', $detail['nextAction']['kind']);
        $this->assertNull($detail['nextAction']['waitingFor']);
    }

    public function test_the_customer_sees_waiting_for_the_pump(): void
    {
        $this->stages()->finish($this->trip, 'insp', $this->now->copy()->subMinutes(5), LiveTripStageEvent::DRIVER);

        $stage = app(CustomerOrders::class)->stageOf($this->trip());

        $this->assertSame('waiting_pump', $stage['code']);
        $this->assertSame('Waiting for the pump', $stage['label']);
        $this->assertGreaterThan(0, $stage['progress']);
    }

    public function test_the_forecast_keeps_a_waiting_truck_running_and_pours_it_from_now(): void
    {
        $this->stages()->finish($this->trip, 'insp', $this->now->copy()->subMinutes(30), LiveTripStageEvent::DRIVER);
        $now = $this->now->copy();

        $f = app(TripForecast::class)->trip($this->trip(), $now);

        $this->assertSame('running', $f['state']);
        $this->assertTrue($f['forecastPouringEnd']->gte($now), 'it cannot finish pouring before it starts, and it starts after now');
    }

    // ------------------------------------------------------------------ the driver is told

    private function fakeFirebase(array &$seen): \Closure
    {
        return function () use (&$seen) {
            return new class($seen) {
                public function __construct(private array &$seen) {}

                public function sendMulticast($message, $tokens)
                {
                    $this->seen = ['tokens' => $tokens, 'message' => $message->jsonSerialize()];

                    return new class {
                        public function validTokens(): array { return ['good-token']; }
                        public function invalidTokens(): array { return []; }
                        public function unknownTokens(): array { return []; }
                    };
                }
            };
        };
    }

    public function test_the_driver_is_told_by_notification_and_push_when_the_pump_install_ends(): void
    {
        $seen = [];
        $this->app->instance(DriverPush::class, new DriverPush($this->fakeFirebase($seen)));
        DriverDevice::where('driver_id', $this->driver->id)->delete();
        DriverDevice::create(['driver_id' => $this->driver->id, 'token' => 'good-token', 'platform' => 'android', 'status' => 'Active']);
        DriverNotification::where('driver_id', $this->driver->id)->delete();
        $this->stages()->finish($this->trip, 'insp', $this->now->copy()->subMinutes(10), LiveTripStageEvent::DRIVER);
        $this->assertSame(0, DriverNotification::where('driver_id', $this->driver->id)->where('category', 'pump_ready')->count(), 'nothing is said while the truck waits');

        $this->installEnds(null, $this->now->copy()->subMinutes(2));

        $note = DriverNotification::where('driver_id', $this->driver->id)->where('category', 'pump_ready')->first();
        $this->assertNotNull($note);
        $this->assertSame('truck', $note->trip_type);
        $this->assertSame((int) $this->trip->id, (int) $note->trip_id);
        $this->assertSame('Pump installed', $note->title);
        $this->assertStringContainsString($this->trip->order_no, $note->body);
        $this->assertSame('pump_ready', $seen['message']['data']['category']);
        $this->assertSame((string) $this->trip->id, $seen['message']['data']['tripId']);
        $this->assertSame('truck', $seen['message']['data']['tripType']);
        $this->assertSame('Pump installed', $seen['message']['notification']['title']);
    }

    public function test_a_truck_that_was_not_waiting_gets_no_pump_message(): void
    {
        DriverNotification::where('driver_id', $this->driver->id)->delete();
        $this->installEnds(null, $this->now->copy()->subMinutes(5));
        $this->stages()->finish($this->trip, 'insp', $this->now->copy()->subMinutes(1), LiveTripStageEvent::DRIVER);

        $this->assertSame('pouring', TripStages::current($this->trip()));
        $this->assertSame(0, DriverNotification::where('driver_id', $this->driver->id)->where('category', 'pump_ready')->count());
    }

    public function test_the_notification_shows_in_the_driver_app_list(): void
    {
        DriverNotification::where('driver_id', $this->driver->id)->delete();
        $this->stages()->finish($this->trip, 'insp', $this->now->copy()->subMinutes(10), LiveTripStageEvent::DRIVER);
        $this->installEnds(null, $this->now->copy()->subMinutes(2));

        $list = $this->getJson('/api/driver/v1/notifications', $this->auth)->assertOk()->json();

        $this->assertContains('pump_ready', collect($list['notifications'] ?? $list['data'] ?? [])->pluck('category')->all());
    }
}
