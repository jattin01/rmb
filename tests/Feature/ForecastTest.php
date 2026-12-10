<?php

namespace Tests\Feature;

use App\Helpers\ScheduleClock;
use App\Models\LiveOrder;
use App\Models\LiveOrderSchedule;
use App\Models\User;
use App\Services\Stages\TripForecast;
use App\Services\Stages\TripStages;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Forecast of a live order against its plan, and the Production Manager's decision on the proposed action.
 * The forecast only reads: no planned time is changed. Runs on the local copy of the database inside a
 * transaction that is rolled back (the order's planned times are moved to today inside it):
 *   php artisan test tests/Feature/ForecastTest.php
 */
class ForecastTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;
    private LiveOrder $order;
    private LiveOrderSchedule $trip;
    private LiveOrderSchedule $next;
    private Carbon $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::find(1);
        $this->order = LiveOrder::where('group_company_id', 1)->whereHas('schedule', fn ($q) => $q->where('status', 'Active'), '>=', 2)->first() ?? new LiveOrder();
        if (! $this->admin || ! $this->order->exists || ! $this->admin->access_rights->contains('group_company_id', 1)) {
            $this->markTestSkipped('Needs user 1 and a live order of company 1 with 2 trips in the local database copy.');
        }
        $this->now = ScheduleClock::now()->startOfMinute();
        $trips = LiveOrderSchedule::where('order_id', $this->order->id)->where('status', 'Active')->orderBy('trip')->get();
        [$this->trip, $this->next] = [$trips[0], $trips[1]];

        // Move the order's planned times to today, so that the first trip is planned to start 72 minutes ago (inside the transaction).
        $shift = Carbon::parse($this->trip->planned_loading_start)->diffInSeconds($this->now->copy()->subMinutes(72), false);
        foreach ($trips as $t) {
            $cols = [];
            foreach (TripStages::STAGES as $s) {
                foreach (['start', 'end'] as $k) {
                    $cols["planned_{$s}_{$k}"] = Carbon::parse($t->{"planned_{$s}_{$k}"})->addSeconds($shift);
                }
                $cols += ["actual_{$s}_start" => null, "actual_{$s}_end" => null, "actual_{$s}_time" => null];
            }
            $t->forceFill($cols)->save();
        }
        $this->trip = $this->trip->fresh();
        $this->next = $this->next->fresh();
    }

    private function forecast(): array
    {
        return app(TripForecast::class)->forOrder($this->order->fresh());
    }

    private function row(array $f, int $tripId): array
    {
        return collect($f['trips'])->firstWhere('tripId', $tripId);
    }

    /** The first trip started on plan; its outbound travel started on time but is taking much longer. */
    private function slowTravel(): void
    {
        $t = $this->trip;
        $p = fn ($c) => Carbon::parse($t->$c);
        $t->forceFill([
            'actual_loading_start' => $p('planned_loading_start'), 'actual_loading_end' => $p('planned_loading_end'), 'actual_loading_time' => $this->planned($t, 'loading'),
            'actual_qc_start' => $p('planned_qc_start'), 'actual_qc_end' => $p('planned_qc_end'), 'actual_qc_time' => $this->planned($t, 'qc'),
            'actual_travel_start' => $p('planned_travel_start'),   // still travelling, 72 - 12 = 60 minutes later
        ])->save();
    }

    private function planned(LiveOrderSchedule $t, string $stage): int
    {
        return (int) $t->{"planned_{$stage}_time"};
    }

    /** Moves the order's planned times by $minutes (inside the transaction). */
    private function movePlan(int $minutes): void
    {
        foreach (LiveOrderSchedule::where('order_id', $this->order->id)->get() as $t) {
            $cols = [];
            foreach (TripStages::STAGES as $s) {
                foreach (['start', 'end'] as $k) {
                    $cols["planned_{$s}_{$k}"] = Carbon::parse($t->{"planned_{$s}_{$k}"})->addMinutes($minutes);
                }
            }
            $t->forceFill($cols)->save();
        }
        $this->trip = $this->trip->fresh();
        $this->next = $this->next->fresh();
    }

    public function test_trips_that_are_not_due_yet_have_no_delay_and_no_action(): void
    {
        $this->movePlan(3 * 60);   // the first trip is planned to start in 108 minutes
        $f = $this->forecast();
        $this->assertSame('not_started', $f['status']);
        $this->assertSame(0, $f['delayMinutes']);
        $this->assertNull($f['action']);
        $this->assertSame([], $f['whereLost']);
        $this->assertSame('not_started', $this->row($f, $this->trip->id)['state']);
    }

    public function test_a_trip_that_has_not_started_after_its_planned_start_is_late_by_the_time_since(): void
    {
        $f = $this->forecast();   // planned to start 72 minutes ago, not started
        $row = $this->row($f, $this->trip->id);
        $this->assertSame('late_to_start', $row['state']);
        $this->assertSame(72, $row['delayMinutes']);
        $this->assertNotNull($f['action']);
    }

    public function test_a_slow_stage_shows_the_delay_and_where_the_time_was_lost_without_changing_the_plan(): void
    {
        $this->slowTravel();
        $plannedBefore = LiveOrderSchedule::find($this->trip->id)->only(['planned_loading_start', 'planned_travel_end', 'planned_return_end']);

        $f = $this->forecast();
        $row = $this->row($f, $this->trip->id);
        $travelPlanned = $this->planned($this->trip, 'travel');
        $elapsed = Carbon::parse($this->trip->actual_travel_start)->diffInMinutes($this->now);

        $this->assertSame('running', $row['state']);
        $this->assertSame($elapsed - $travelPlanned, $row['delayMinutes'], 'the delay is the time the travel has already taken over its plan');
        $this->assertSame('delayed', $f['status']);
        $this->assertSame('travel', $f['whereLost'][0]['stage']);
        $this->assertSame('Outbound travel', $f['whereLost'][0]['label']);
        $this->assertSame($elapsed - $travelPlanned, $f['whereLost'][0]['minutes']);
        $this->assertNotNull($f['action']);
        $this->assertStringContainsString('tell the customer', $f['action']['text']);
        $this->assertSame($plannedBefore, LiveOrderSchedule::find($this->trip->id)->only(array_keys($plannedBefore)), 'a planned time is never changed');
    }

    public function test_the_same_truck_late_for_its_next_trip_is_the_impact_and_the_proposed_action(): void
    {
        $this->slowTravel();
        // The next trip is the same truck and is planned to start before this one is back.
        $this->next->forceFill(['transit_mixer' => $this->trip->transit_mixer, 'planned_loading_start' => Carbon::parse($this->trip->planned_return_end)->subMinutes(5)])->save();

        $f = $this->forecast();
        $this->assertCount(1, $f['impacts']);
        $this->assertSame($this->next->trip, $f['impacts'][0]['trip']);
        $this->assertGreaterThan(0, $f['impacts'][0]['lateMinutes']);
        $this->assertStringContainsString('give that trip to another truck', $f['action']['text']);
    }

    public function test_with_a_pump_a_late_truck_delays_the_trucks_pouring_after_it(): void
    {
        $pumpOrderId = \App\Models\LiveOrderPumpSchedule::where('group_company_id', 1)->where('status', 'Active')->value('order_id');
        $order = $pumpOrderId ? LiveOrder::find($pumpOrderId) : null;
        $trips = $order ? LiveOrderSchedule::where('order_id', $order->id)->where('status', 'Active')->orderBy('planned_pouring_start')->orderBy('trip')->get() : collect();
        if ($trips->count() < 2) {
            $this->markTestSkipped('Needs a live order with a pump job and two truck trips.');
        }
        $this->order = $order;
        $shift = Carbon::parse($trips[0]->planned_loading_start)->diffInSeconds($this->now->copy()->subMinutes(72), false);
        foreach ($trips as $t) {
            $cols = [];
            foreach (TripStages::STAGES as $s) {
                foreach (['start', 'end'] as $k) {
                    $cols["planned_{$s}_{$k}"] = Carbon::parse($t->{"planned_{$s}_{$k}"})->addSeconds($shift);
                }
                $cols += ["actual_{$s}_start" => null, "actual_{$s}_end" => null, "actual_{$s}_time" => null];
            }
            $t->forceFill($cols)->save();
        }
        $first = $trips[0]->fresh();
        $second = $trips[1]->fresh();
        $p = fn ($t, $c) => Carbon::parse($t->$c);
        $first->forceFill([
            'actual_loading_start' => $p($first, 'planned_loading_start'), 'actual_loading_end' => $p($first, 'planned_loading_end'), 'actual_loading_time' => $first->planned_loading_time,
            'actual_qc_start' => $p($first, 'planned_qc_start'), 'actual_qc_end' => $p($first, 'planned_qc_end'), 'actual_qc_time' => $first->planned_qc_time,
            'actual_travel_start' => $p($first, 'planned_travel_start'),
        ])->save();

        $f = app(TripForecast::class)->forOrder($order->fresh());
        $secondRow = collect($f['trips'])->firstWhere('tripId', $second->id);
        $this->assertGreaterThan(0, $secondRow['delayMinutes'], 'the second truck waits at the pump for the late one');
        $this->assertSame('travel', $f['whereLost'][0]['stage'], 'the time was lost in the first truck travel');
    }

    public function test_only_the_production_manager_decides_and_the_decision_is_recorded_not_applied(): void
    {
        $this->slowTravel();
        $key = $this->forecast()['action']['key'];
        $planned = LiveOrderSchedule::where('order_id', $this->order->id)->get()->map->only(['id', 'planned_loading_start', 'planned_return_end'])->all();

        // Group Admin is an approver role.
        $json = $this->actingAs($this->admin)->postJson(route('web.liveOrder.forecast.decide', $this->order->id), ['action_key' => $key, 'decision' => 'approved'])->assertOk()->json();
        $this->assertSame('approved', $json['action']['decision']['status']);
        $this->assertSame($this->admin->name, $json['action']['decision']['by']);
        $this->assertSame(ScheduleClock::now()->format('Y-m-d H:i'), $json['action']['decision']['at'], 'the time of the decision is the company clock, like every other time on the screen');
        $this->assertTrue($json['canApprove']);
        $this->assertSame($planned, LiveOrderSchedule::where('order_id', $this->order->id)->get()->map->only(['id', 'planned_loading_start', 'planned_return_end'])->all(), 'approving changes no planned time');

        // The decision can be changed; a key that is no longer proposed is refused.
        $json = $this->actingAs($this->admin)->postJson(route('web.liveOrder.forecast.decide', $this->order->id), ['action_key' => $key, 'decision' => 'rejected'])->assertOk()->json();
        $this->assertSame('rejected', $json['action']['decision']['status']);
        $this->actingAs($this->admin)->postJson(route('web.liveOrder.forecast.decide', $this->order->id), ['action_key' => 'other', 'decision' => 'approved'])->assertStatus(422);

        // A role that is not an approver cannot decide, but can read the forecast.
        config(['wialon.forecast.approver_roles' => ['Head']]);
        $this->actingAs($this->admin)->postJson(route('web.liveOrder.forecast.decide', $this->order->id), ['action_key' => $key, 'decision' => 'approved'])->assertForbidden();
        $json = $this->actingAs($this->admin)->getJson(route('web.liveOrder.forecast', $this->order->id))->assertOk()->json();
        $this->assertFalse($json['canApprove']);
    }

    public function test_the_forecast_endpoint_answers_with_the_forecast(): void
    {
        $this->actingAs($this->admin)->getJson(route('web.liveOrder.forecast', $this->order->id))->assertOk()->assertJsonStructure(['originalFinish', 'forecastFinish', 'delayMinutes', 'status', 'whereLost', 'trips']);
    }

    /** Finishes the first trip: every stage starts and ends $startShift minutes after its plan (negative = early); the last stage ends $endShift minutes after its plan. */
    private function finishTrip(int $startShift, int $endShift): void
    {
        $t = $this->trip;
        $cols = [];
        $stages = TripStages::STAGES;
        foreach ($stages as $s) {
            $isLast = $s === end($stages);
            $cols["actual_{$s}_start"] = Carbon::parse($t->{"planned_{$s}_start"})->addMinutes($startShift);
            $cols["actual_{$s}_end"] = Carbon::parse($t->{"planned_{$s}_end"})->addMinutes($isLast ? $endShift : $startShift);
            $cols["actual_{$s}_time"] = $this->planned($t, $s);
        }
        $t->forceFill($cols)->save();
        $this->trip = $t->fresh();
    }

    private function compare(): array
    {
        return collect($this->forecast()['comparison']['trips'])->firstWhere('tripId', $this->trip->id);
    }

    public function test_a_trip_that_went_early_shows_planned_against_actual_and_how_early(): void
    {
        $this->movePlan(3 * 60);        // planned 108 minutes from now
        $this->finishTrip(-60, -60);    // it all happened an hour early
        $c = $this->compare();

        $this->assertSame(-60, $c['startDiffMinutes']);
        $this->assertSame('early', $c['startResult']);
        $this->assertSame(-60, $c['endDiffMinutes']);
        $this->assertSame('early', $c['result']);
        $this->assertFalse($c['endIsExpected']);
        $this->assertNotNull($c['actualEnd']);
        $this->assertSame($c['plannedMinutes'], $c['actualMinutes']);
        $this->assertSame(0, $c['durationDiffMinutes']);
    }

    public function test_a_trip_that_went_late_shows_how_late_and_the_longer_duration(): void
    {
        $this->finishTrip(0, 25);       // started on plan, the last stage ended 25 minutes late
        $c = $this->compare();

        $this->assertSame(0, $c['startDiffMinutes']);
        $this->assertSame('on_time', $c['startResult']);
        $this->assertSame(25, $c['endDiffMinutes']);
        $this->assertSame('late', $c['endResult']);
        $this->assertSame(25, $c['durationDiffMinutes']);
        $order = $this->forecast()['comparison']['order'];
        $this->assertFalse($order['done'], 'the other trip has not started');
    }

    public function test_a_trip_not_started_after_its_planned_start_is_late_so_far_and_has_no_actual_times(): void
    {
        $c = $this->compare();   // planned to start 72 minutes ago, not started

        $this->assertNull($c['actualStart']);
        $this->assertSame(72, $c['startDiffMinutes']);
        $this->assertSame('late', $c['startResult']);
        $this->assertSame('late', $c['result']);
        $this->assertTrue($c['endIsExpected']);
        $this->assertNull($c['actualMinutes']);
    }

    public function test_a_trip_not_due_yet_has_no_difference(): void
    {
        $this->movePlan(3 * 60);
        $c = $this->compare();

        $this->assertNull($c['startDiffMinutes']);
        $this->assertNull($c['result']);
        $this->assertNull($c['actualStart']);
    }
}
