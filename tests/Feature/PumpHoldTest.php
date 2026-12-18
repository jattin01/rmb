<?php

namespace Tests\Feature;

use App\Helpers\ScheduleClock;
use App\Models\Driver;
use App\Models\DriverTransitMixer;
use App\Models\LiveOrder;
use App\Models\LiveOrderPumpSchedule;
use App\Models\LiveOrderSchedule;
use App\Models\LiveTripStageEvent;
use App\Models\TransitMixer;
use App\Models\User;
use App\Services\Stages\OrderStages;
use App\Services\Stages\TripStages;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * A truck cannot start pouring before the pump of its order is installed. A truck finishing its site inspection starts
 * pouring, so that is the step that waits: the driver app, the QC technician, Dispatch and the GPS all stop there, and the
 * trip stays at the site inspection, where a truck waiting for its pump is. It is not about the scheduling engine: only the
 * stages recorded on a trip.
 * Runs on the local copy of the database inside a transaction that is rolled back:
 *   php artisan test tests/Feature/PumpHoldTest.php
 */
class PumpHoldTest extends TestCase
{
    use DatabaseTransactions;

    private Driver $driver;
    private User $user;
    private LiveOrderSchedule $trip;
    private LiveOrderPumpSchedule $job;
    private array $auth;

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
        $truck = TransitMixer::find(DriverTransitMixer::where('driver_id', $this->driver->id)->where('status', 'Active')
            ->whereIn('transit_mixer_id', TransitMixer::where('status', 'Active')->pluck('id'))->value('transit_mixer_id'));

        // The truck trip is at its site inspection (loading, QC and travel done), on the driver's truck.
        $at = ScheduleClock::now()->startOfMinute()->subHours(1);
        $cols = ['driver_id' => $this->driver->id, 'transit_mixer_id' => $truck->id, 'schedule_date' => ScheduleClock::now()->toDateString(), 'driver_response' => 'accepted',
            'cleaning_place' => 'site', 'actual_deviation' => null, 'pump_id' => null, 'pump_trip' => null];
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

        // The order has exactly one pump job, not installed. The others of the copy are out of the way.
        LiveOrderPumpSchedule::where('order_id', $trip->order_id)->update(['status' => 'Inactive']);
        $this->job = $this->makeJob(1, (int) $job->pump_id);

        $this->driver->forceFill(['active_vehicle_type' => null, 'active_vehicle_id' => null])->save();
        LiveTripStageEvent::where('trip_type', 'truck')->where('trip_id', $this->trip->id)->delete();
        $this->user->tokens()->delete();
        $this->auth = ['Authorization' => 'Bearer ' . $this->user->createToken('driver-app', ['driver-app'])->plainTextToken];
    }

    /** A pump job of the trip's order that has not started. */
    private function makeJob(int $tripNo, ?int $pumpId = null): LiveOrderPumpSchedule
    {
        $source = LiveOrderPumpSchedule::where('status', 'Active')->latest('id')->first() ?? LiveOrderPumpSchedule::latest('id')->first();
        $job = $source->replicate();
        $clear = [];
        foreach (TripStages::PUMP_STAGES as $s) {
            $clear += ["actual_{$s}_start" => null, "actual_{$s}_end" => null, "actual_{$s}_time" => null];
        }
        $job->forceFill($clear + ['order_id' => $this->trip->order_id, 'status' => 'Active', 'trip' => $tripNo, 'pump_id' => $pumpId ?? $source->pump_id, 'driver_response' => null])->save();

        return $job->fresh();
    }

    private function install(?LiveOrderPumpSchedule $job = null): void
    {
        ($job ?? $this->job)->forceFill(['actual_install_start' => ScheduleClock::now()->subMinutes(10), 'actual_install_end' => ScheduleClock::now()->subMinutes(2)])->save();
    }

    private function stages(): TripStages
    {
        return app(TripStages::class);
    }

    private function refresh(): LiveOrderSchedule
    {
        return $this->trip = $this->trip->fresh();
    }

    public function test_the_site_inspection_cannot_end_before_the_pump_is_installed(): void
    {
        $this->assertSame(TripStages::PUMP_HOLD_MESSAGE, TripStages::pumpHold($this->trip, 'insp'));

        $this->assertFalse($this->stages()->finish($this->trip, 'insp', ScheduleClock::now(), LiveTripStageEvent::DRIVER));

        $trip = $this->refresh();
        $this->assertSame('insp', TripStages::current($trip), 'the truck stays at the site inspection');
        $this->assertNull($trip->actual_insp_end);
        $this->assertNull($trip->actual_pouring_start, 'pouring did not start');
        $event = LiveTripStageEvent::where('trip_type', 'truck')->where('trip_id', $trip->id)->where('stage', 'insp')->where('kind', 'end')->first();
        $this->assertFalse((bool) $event->applied, 'the refusal is in the log');
        $this->assertStringContainsString('pump', $event->note);
    }

    public function test_it_ends_and_pouring_starts_once_the_pump_install_is_complete(): void
    {
        $this->stages()->finish($this->trip, 'insp', ScheduleClock::now(), LiveTripStageEvent::DRIVER);
        $this->assertNull($this->refresh()->actual_pouring_start);

        $this->install();

        $this->assertNull(TripStages::pumpHold($this->trip, 'insp'));
        $this->assertTrue($this->stages()->finish($this->trip, 'insp', ScheduleClock::now(), LiveTripStageEvent::DRIVER));
        $this->assertSame('pouring', TripStages::current($this->refresh()));
    }

    public function test_an_install_that_has_started_but_not_ended_still_holds(): void
    {
        $this->job->forceFill(['actual_install_start' => ScheduleClock::now()->subMinutes(3)])->save();

        $this->assertNotNull(TripStages::pumpHold($this->trip, 'insp'));
    }

    public function test_only_the_step_before_pouring_waits_and_only_a_truck(): void
    {
        foreach (['loading', 'qc', 'travel', 'pouring', 'cleaning', 'return'] as $stage) {
            $this->assertNull(TripStages::pumpHold($this->trip, $stage), $stage);
        }
        // A pump job's own stages are never held by this rule.
        foreach (TripStages::PUMP_STAGES as $stage) {
            $this->assertNull(TripStages::pumpHold($this->job, $stage), 'pump ' . $stage);
        }
    }

    public function test_an_order_without_a_pump_job_has_nothing_to_wait_for(): void
    {
        LiveOrderPumpSchedule::where('order_id', $this->trip->order_id)->update(['status' => 'Inactive']);

        $this->assertNull(TripStages::pumpHold($this->trip, 'insp'));
        $this->assertTrue($this->stages()->finish($this->trip, 'insp', ScheduleClock::now(), LiveTripStageEvent::DRIVER));
        $this->assertSame('pouring', TripStages::current($this->refresh()));
    }

    public function test_a_pump_job_that_is_not_active_does_not_hold(): void
    {
        $this->job->forceFill(['status' => 'Inactive'])->save();

        $this->assertNull(TripStages::pumpHold($this->trip, 'insp'));
    }

    public function test_an_order_with_two_pumps_pours_once_one_is_installed(): void
    {
        $second = $this->makeJob(2);
        $this->assertNotNull(TripStages::pumpHold($this->trip, 'insp'));

        $this->install($second);

        $this->assertNull(TripStages::pumpHold($this->trip, 'insp'), 'the trips are not tied to a pump job one by one, so any installed pump of the order is enough');
    }

    public function test_a_trip_booked_on_a_pump_waits_for_that_pump(): void
    {
        $this->job->forceFill(['pump_id' => 900001])->save();   // the pump ids of the copy may be empty
        $second = $this->makeJob(2, 900002);
        $this->install($second);
        $this->trip->forceFill(['pump_id' => $second->pump_id, 'pump_trip' => 2])->save();
        $this->assertNull(TripStages::pumpHold($this->refresh(), 'insp'), 'its own pump is installed');

        $this->trip->forceFill(['pump_id' => $this->job->pump_id, 'pump_trip' => 1])->save();
        $this->assertNotNull(TripStages::pumpHold($this->refresh(), 'insp'), 'its own pump is not installed, the other one does not help');
    }

    public function test_the_gps_check_is_refused_without_filling_the_log(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->assertFalse($this->stages()->finish($this->trip, 'insp', ScheduleClock::now(), LiveTripStageEvent::GPS, 25.1, 55.2, 'At the pump'));
        }

        $this->assertSame(0, LiveTripStageEvent::where('trip_type', 'truck')->where('trip_id', $this->trip->id)->count());
        $this->assertSame('insp', TripStages::current($this->refresh()));
    }

    public function test_dispatch_is_told_why_and_can_record_it_after_the_pump_install(): void
    {
        $order = LiveOrder::find($this->trip->order_id);
        $in = ['type' => 'truck', 'id' => $this->trip->id, 'action' => 'finish', 'stage' => 'insp'];

        $answer = app(OrderStages::class)->update($order, $in);

        $this->assertStringContainsString('pump', (string) $answer);
        $this->assertStringContainsString('Record the pump install first', (string) $answer);
        $this->assertSame('insp', TripStages::current($this->refresh()));

        $this->install();
        $this->assertNull(app(OrderStages::class)->update($order, $in));
        $this->assertSame('pouring', TripStages::current($this->refresh()));
    }

    public function test_dispatch_can_still_correct_the_times_of_a_stage(): void
    {
        $order = LiveOrder::find($this->trip->order_id);
        $start = ScheduleClock::now()->subMinutes(30)->format('Y-m-d H:i:s');

        $answer = app(OrderStages::class)->update($order, ['type' => 'truck', 'id' => $this->trip->id, 'action' => 'correct', 'stage' => 'insp', 'start' => $start]);

        $this->assertNull($answer, 'correcting a recorded time is not held by the pump');
    }

    public function test_the_driver_app_answers_409_and_shows_what_the_truck_waits_for(): void
    {
        $detail = $this->getJson('/api/driver/v1/trips/' . $this->trip->id, $this->auth)->assertOk()->json('trip');
        $this->assertSame('none', $detail['nextAction']['kind']);
        $this->assertFalse($detail['nextAction']['enabled']);
        $this->assertSame('pump', $detail['nextAction']['waitingFor']);
        $this->assertSame('insp', $detail['nextAction']['stage']);
        $this->assertSame('Waiting for the pump to be installed', $detail['nextAction']['label']);

        $this->postJson('/api/driver/v1/trips/' . $this->trip->id . '/stage', ['stage' => 'insp'], $this->auth)
            ->assertStatus(409)->assertJsonPath('code', 'WAITING_FOR_PUMP');
        $this->assertNull($this->refresh()->actual_insp_end);
        $this->assertNull($this->trip->actual_pouring_start);
    }

    public function test_the_driver_app_lets_the_truck_pour_after_the_pump_install(): void
    {
        $this->install();

        $detail = $this->getJson('/api/driver/v1/trips/' . $this->trip->id, $this->auth)->assertOk()->json('trip');
        $this->assertSame('finish_stage', $detail['nextAction']['kind']);
        $this->assertTrue($detail['nextAction']['enabled']);
        $this->assertNull($detail['nextAction']['waitingFor']);

        $this->postJson('/api/driver/v1/trips/' . $this->trip->id . '/stage', ['stage' => 'insp'], $this->auth)->assertOk();
        $this->assertSame('pouring', TripStages::current($this->refresh()));
    }
}
