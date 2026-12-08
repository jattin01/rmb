<?php

namespace Tests\Feature;

use App\Helpers\ScheduleClock;
use App\Models\LiveOrder;
use App\Models\LiveOrderSchedule;
use App\Models\LiveTripStageEvent;
use App\Models\User;
use App\Models\WialonSetting;
use App\Services\Stages\StageForwarder;
use App\Services\Stages\TripForecast;
use App\Services\Stages\TripStages;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * A stage nobody updated moves on by itself when the company chose it: after its planned time plus its tolerance.
 * Runs on the local copy of the database inside a transaction that is rolled back:
 *   php artisan test tests/Feature/StageForwardTest.php
 */
class StageForwardTest extends TestCase
{
    use DatabaseTransactions;

    private LiveOrder $order;
    private LiveOrderSchedule $trip;
    private WialonSetting $settings;
    private Carbon $now;

    protected function setUp(): void
    {
        parent::setUp();
        config(['wialon.auto_stages_enabled' => true]);
        $this->order = LiveOrder::where('group_company_id', 1)->whereHas('schedule', fn ($q) => $q->where('status', 'Active'), '>=', 2)->first() ?? new LiveOrder();
        if (! $this->order->exists) {
            $this->markTestSkipped('Needs a live order of company 1 with 2 trips in the local database copy.');
        }
        WialonSetting::query()->delete();
        $this->settings = WialonSetting::create(['group_company_id' => 1, 'token' => 't', 'enabled' => true, 'stage_forward' => true, 'stage_tolerance' => ['qc' => 5, 'travel' => 10]]);
        $this->now = ScheduleClock::now()->startOfMinute();

        $this->trip = LiveOrderSchedule::where('order_id', $this->order->id)->where('status', 'Active')->orderBy('trip')->first();
        $clear = [];
        foreach (TripStages::STAGES as $s) {
            $clear += ["actual_{$s}_start" => null, "actual_{$s}_end" => null, "actual_{$s}_time" => null];
        }
        // Loading was done on time 40 minutes ago; Plant QC (planned 5 minutes) started 30 minutes ago and nobody finished it.
        $this->trip->forceFill($clear)->save();
        $this->trip->forceFill([
            'actual_loading_start' => $this->now->copy()->subMinutes(40), 'actual_loading_end' => $this->now->copy()->subMinutes(31), 'actual_loading_time' => 9,
            'actual_qc_start' => $this->now->copy()->subMinutes(30),
        ])->save();
        $this->trip = $this->trip->fresh();
    }

    private function forward(): int
    {
        $moved = app(StageForwarder::class)->run($this->settings->fresh());
        $this->trip = $this->trip->fresh();

        return $moved;
    }

    public function test_a_stage_that_is_late_by_its_tolerance_moves_on_at_the_due_time_with_the_source_auto(): void
    {
        $planned = (int) $this->trip->planned_qc_time;
        $this->assertSame(1, $this->forward());
        $this->assertSame('travel', TripStages::current($this->trip));
        $due = $this->now->copy()->subMinutes(30)->addMinutes($planned + 5);
        $this->assertEquals($due, Carbon::parse($this->trip->actual_qc_end));
        $event = LiveTripStageEvent::where('trip_id', $this->trip->id)->where('stage', 'qc')->where('kind', 'end')->first();
        $this->assertSame('auto', $event->source);
        $this->assertTrue($event->applied);
    }

    public function test_a_stage_that_is_not_due_yet_a_stage_without_a_tolerance_and_a_company_that_did_not_choose_it_do_not_move(): void
    {
        // Not due: tolerance so large it is still within it.
        $this->settings->forceFill(['stage_tolerance' => ['qc' => 600]])->save();
        $this->assertSame(0, $this->forward());
        $this->assertSame('qc', TripStages::current($this->trip));

        // No tolerance for Plant QC: it never moves on by itself.
        $this->settings->forceFill(['stage_tolerance' => ['travel' => 5]])->save();
        $this->assertSame(0, $this->forward());

        // Switched off.
        $this->settings->forceFill(['stage_forward' => false, 'stage_tolerance' => ['qc' => 0]])->save();
        $this->assertSame(0, $this->forward());
        $this->assertSame('qc', TripStages::current($this->trip));
    }

    public function test_a_stage_recorded_by_dispatch_is_never_changed_by_it(): void
    {
        $recorded = $this->now->copy()->subMinutes(25);
        $this->assertTrue(app(TripStages::class)->finish($this->trip, 'qc', $recorded, LiveTripStageEvent::ADMIN));
        $this->trip = $this->trip->fresh();
        $before = $this->trip->actual_qc_end;

        $this->forward();   // Plant QC is no longer the current stage
        $this->assertEquals($before, $this->trip->actual_qc_end);
        $this->assertSame('admin', LiveTripStageEvent::where('trip_id', $this->trip->id)->where('stage', 'qc')->where('kind', 'end')->first()->source);
    }

    public function test_the_forecast_keeps_the_planned_time_of_a_stage_that_moved_on_by_itself_or_counts_it(): void
    {
        $this->forward();   // Plant QC moved on by itself, 30 minutes after it started, planned 5 + tolerance 5
        $planned = (int) $this->trip->planned_qc_time;
        $overrun = fn (array $f) => collect($f['whereLost'])->firstWhere('stage', 'qc')['minutes'] ?? 0;
        $actual = Carbon::parse($this->trip->actual_qc_start)->diffInMinutes(Carbon::parse($this->trip->actual_qc_end));
        $this->assertGreaterThan($planned, $actual);

        $f = app(TripForecast::class)->forOrder($this->order->fresh());
        $this->assertSame(0, $overrun($f), 'the default keeps its planned time: nobody confirmed the real one');

        $this->settings->forceFill(['forecast_auto' => 'count'])->save();
        $f = app(TripForecast::class)->forOrder($this->order->fresh());
        $this->assertSame($actual - $planned, $overrun($f), 'counted as the real time');
    }

    public function test_the_command_moves_the_stages_on_and_the_settings_page_saves_the_options(): void
    {
        $this->artisan('wialon:forward')->assertSuccessful();
        $this->assertSame('travel', TripStages::current($this->trip->fresh()));

        $admin = User::find(1);
        if (! $admin || ! $admin->access_rights->contains('group_company_id', 1)) {
            $this->markTestSkipped('Needs user 1 with access to company 1.');
        }
        $base = ['group_company_id' => 1, 'token' => 't', 'silent_minutes' => 5];
        $this->actingAs($admin)->put(route('settings.wialon.update'), $base + ['stage_forward' => 1, 'tolerance' => ['loading' => '', 'qc' => 7, 'pouring' => 15], 'forecast_auto' => 'count'])->assertRedirect();
        $s = WialonSetting::forCompany(1);
        $this->assertTrue($s->stage_forward);
        $this->assertSame(['qc' => 7, 'pouring' => 15], $s->stage_tolerance, 'an empty stage is left out: it never moves on by itself');
        $this->assertSame('count', $s->forecast_auto);
        $this->actingAs($admin)->get(route('settings.wialon', ['group_company_id' => 1]))->assertOk()->assertSee('Stages that are not updated');
    }
}
