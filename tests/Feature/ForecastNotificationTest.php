<?php

namespace Tests\Feature;

use App\Helpers\ScheduleClock;
use App\Models\LiveForecastDecisionLog;
use App\Models\LiveForecastNotification;
use App\Models\LiveOrder;
use App\Models\LiveOrderSchedule;
use App\Models\User;
use App\Services\Stages\ForecastNotifier;
use App\Services\Stages\TripForecast;
use App\Services\Stages\TripStages;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * The notifications of the live forecast (a trip is late: the Production Manager is told; a decision was made: Dispatch is told)
 * and the history of the decisions. Runs on the local copy of the database inside a transaction that is rolled back.
 *   php artisan test tests/Feature/ForecastNotificationTest.php
 */
class ForecastNotificationTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;
    private LiveOrder $order;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::find(1);
        $this->order = LiveOrder::where('group_company_id', 1)->whereHas('schedule', fn ($q) => $q->where('status', 'Active'), '>=', 1)->first() ?? new LiveOrder();
        if (! $this->admin || ! $this->order->exists || ! $this->admin->access_rights->contains('group_company_id', 1)) {
            $this->markTestSkipped('Needs user 1 and a live order of company 1 in the local database copy.');
        }
        // The first trip of the order is planned to start 72 minutes ago and has not started: it is late (inside the transaction).
        $now = ScheduleClock::now()->startOfMinute();
        $trips = LiveOrderSchedule::where('order_id', $this->order->id)->where('status', 'Active')->orderBy('trip')->get();
        $shift = Carbon::parse($trips[0]->planned_loading_start)->diffInSeconds($now->copy()->subMinutes(72), false);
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
        LiveForecastNotification::query()->delete();
        LiveForecastDecisionLog::query()->delete();
    }

    private function approvers(): int
    {
        return User::whereHas('role', fn ($q) => $q->whereIn('name', config('wialon.forecast.approver_roles')))
            ->whereHas('access_rights', fn ($q) => $q->where('group_company_id', $this->order->group_company_id))->count();
    }

    public function test_the_production_manager_is_told_once_when_a_trip_is_late(): void
    {
        $this->assertGreaterThan(0, $this->approvers());

        $first = app(ForecastNotifier::class)->lateOrder($this->order->fresh());
        $second = app(ForecastNotifier::class)->lateOrder($this->order->fresh());

        $this->assertSame($this->approvers(), $first);
        $this->assertSame(0, $second, 'the same proposed action is not told twice');
        $n = LiveForecastNotification::where('user_id', $this->admin->id)->first();
        $this->assertSame('late', $n->type);
        $this->assertStringContainsString($this->order->order_no, $n->title);
        $this->assertNotNull($n->url);
        $this->assertNull($n->read_at);
        $this->assertSame(ScheduleClock::now()->format('Y-m-d H:i'), $n->created_at->format('Y-m-d H:i'), 'the time of a notification is the company clock');
    }

    public function test_nobody_is_told_when_nothing_is_late(): void
    {
        $this->artisan('forecast:notify')->assertExitCode(0);
        $count = LiveForecastNotification::count();
        // Planned a day from now: nothing late.
        foreach (LiveOrderSchedule::where('order_id', $this->order->id)->get() as $t) {
            $cols = [];
            foreach (TripStages::STAGES as $s) {
                foreach (['start', 'end'] as $k) {
                    $cols["planned_{$s}_{$k}"] = Carbon::parse($t->{"planned_{$s}_{$k}"})->addDay();
                }
            }
            $t->forceFill($cols)->save();
        }
        LiveForecastNotification::query()->delete();

        $this->assertSame(0, app(ForecastNotifier::class)->lateOrder($this->order->fresh()));
        $this->assertSame(0, LiveForecastNotification::count());
        $this->assertGreaterThanOrEqual(0, $count);
    }

    public function test_a_decision_tells_dispatch_but_not_the_one_who_decided_and_is_logged(): void
    {
        $key = app(TripForecast::class)->forOrder($this->order->fresh())['action']['key'];

        $this->actingAs($this->admin)->postJson(route('web.liveOrder.forecast.decide', $this->order->id), ['action_key' => $key, 'decision' => 'approved'])->assertOk();

        $told = LiveForecastNotification::where('type', 'decision')->get();
        $this->assertSame($this->approvers() - 1, $told->count());
        $this->assertFalse($told->pluck('user_id')->contains($this->admin->id), 'the decider is not told');
        $this->assertStringContainsString('approved', strtolower($told->first()->title));
        $this->assertSame(1, LiveForecastDecisionLog::where('order_id', $this->order->id)->count());
    }

    public function test_the_history_keeps_every_decision_latest_first(): void
    {
        $key = app(TripForecast::class)->forOrder($this->order->fresh())['action']['key'];
        $url = route('web.liveOrder.forecast.decide', $this->order->id);

        $this->actingAs($this->admin)->postJson($url, ['action_key' => $key, 'decision' => 'approved'])->assertOk();
        $json = $this->actingAs($this->admin)->postJson($url, ['action_key' => $key, 'decision' => 'rejected', 'note' => 'wait for the truck'])->assertOk()->json();

        $this->assertSame(['rejected', 'approved'], array_column($json['history'], 'status'));
        $this->assertSame($this->admin->name, $json['history'][0]['by']);
        $this->assertSame('wait for the truck', $json['history'][0]['note']);
        $this->assertSame(2, LiveForecastDecisionLog::where('order_id', $this->order->id)->count());
        $this->assertSame(1, \App\Models\LiveForecastDecision::where('order_id', $this->order->id)->count(), 'the table of the latest decision is unchanged');
    }

    public function test_the_bell_lists_the_notifications_of_the_user_and_marks_them_read(): void
    {
        app(ForecastNotifier::class)->lateOrder($this->order->fresh());
        $other = LiveForecastNotification::where('user_id', '!=', $this->admin->id)->first();

        $list = $this->actingAs($this->admin)->getJson(route('web.liveOrder.notifications'))->assertOk()->json();
        $this->assertSame(1, $list['unread']);
        $this->assertSame('late', $list['items'][0]['type']);
        $this->assertFalse($list['items'][0]['read']);

        $id = $list['items'][0]['id'];
        if ($other) {
            $this->actingAs($this->admin)->postJson(route('web.liveOrder.notifications.read', $other->id))->assertOk();
            $this->assertNull($other->fresh()->read_at, 'the notification of another user cannot be marked read');
        }
        $after = $this->actingAs($this->admin)->postJson(route('web.liveOrder.notifications.read', $id))->assertOk()->json();
        $this->assertSame(0, $after['unread']);
        $this->assertTrue($after['items'][0]['read']);
    }

    public function test_the_late_check_command_writes_the_notifications(): void
    {
        $this->artisan('forecast:notify')->assertExitCode(0);

        $this->assertGreaterThan(0, LiveForecastNotification::where('order_id', $this->order->id)->where('type', 'late')->count());
    }

    public function test_the_header_has_the_bell_part_of_the_forecast(): void
    {
        $this->actingAs($this->admin)->get(route('web.liveTrucks'))->assertOk()->assertSee('forecastNotificationContainer', false)->assertSee(route('web.liveOrder.notifications'), false);
    }
}
