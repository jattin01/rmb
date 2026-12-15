<?php

namespace Tests\Feature;

use App\Helpers\ScheduleClock;
use App\Models\LiveOrder;
use App\Models\LiveOrderPumpSchedule;
use App\Models\LiveOrderSchedule;
use App\Models\User;
use App\Services\Stages\TripStages;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The Dispatch screen: start a trip, finish its current stage, correct the times of a stage.
 * Only actual times change; a planned time never does.
 * Runs on the local copy of the database inside a transaction that is rolled back:
 *   php artisan test tests/Feature/OrderStagesTest.php
 */
class OrderStagesTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;
    private LiveOrder $order;
    private LiveOrderSchedule $trip;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::find(1);
        $this->order = LiveOrder::where('group_company_id', 1)->whereHas('schedule', fn ($q) => $q->where('status', 'Active'), '>=', 2)->first() ?? new LiveOrder();
        if (! $this->admin || ! $this->order->exists || ! $this->admin->access_rights->contains('group_company_id', 1)) {
            $this->markTestSkipped('Needs user 1 and a live order of company 1 with 2 trips in the local database copy.');
        }
        $this->trip = LiveOrderSchedule::where('order_id', $this->order->id)->where('status', 'Active')->orderBy('trip')->first();
        $clear = [];
        foreach (TripStages::STAGES as $s) {
            $clear += ["actual_{$s}_start" => null, "actual_{$s}_end" => null, "actual_{$s}_time" => null];
        }
        $this->trip->forceFill($clear)->save();
    }

    private function send(array $data)
    {
        return $this->actingAs($this->admin)->postJson(route('web.liveOrder.stages.update', $this->order->id), $data + ['type' => 'truck', 'id' => $this->trip->id]);
    }

    private function job(array $json, int $id = null): array
    {
        return collect($json['jobs'])->firstWhere('id', $id ?? $this->trip->id);
    }

    public function test_the_screen_lists_the_stages_with_the_names_dispatch_uses(): void
    {
        $json = $this->actingAs($this->admin)->getJson(route('web.liveOrder.stages', $this->order->id))->assertOk()->json();
        $job = $this->job($json);
        $this->assertSame(['Loading', 'Plant QC', 'Outbound travel', 'Site QC (inspection)', 'Pouring', 'Cleaning', 'Return'], array_column($job['stages'], 'label'));
        $this->assertTrue($job['canStart']);
        $this->assertNull($job['current']);
        $this->assertNotNull($job['stages'][0]['plannedStart']);
    }

    public function test_dispatch_starts_a_trip_finishes_stages_and_corrects_a_time_without_touching_the_plan(): void
    {
        $planned = LiveOrderSchedule::find($this->trip->id)->only(['planned_loading_start', 'planned_loading_end', 'planned_qc_start', 'planned_return_end']);
        $now = ScheduleClock::now();

        $json = $this->send(['action' => 'start', 'at' => $now->copy()->subMinutes(50)->format('Y-m-d H:i')])->assertOk()->json();
        $this->assertSame('loading', $this->job($json)['current']);
        $this->assertSame('admin', $this->job($json)['stages'][0]['source']);
        $this->send(['action' => 'start'])->assertStatus(422);   // already started: the first update stays

        $json = $this->send(['action' => 'finish', 'stage' => 'loading', 'at' => $now->copy()->subMinutes(35)->format('Y-m-d H:i')])->assertOk()->json();
        $this->assertSame('qc', $this->job($json)['current']);
        $this->send(['action' => 'finish', 'stage' => 'travel'])->assertStatus(422);   // not the current stage

        // Correct the loading finish by hand; a finish in the future or before the start is refused.
        $json = $this->send(['action' => 'correct', 'stage' => 'loading', 'end' => $now->copy()->subMinutes(30)->format('Y-m-d H:i')])->assertOk()->json();
        $this->assertSame($now->copy()->subMinutes(30)->format('Y-m-d H:i'), $this->job($json)['stages'][0]['actualEnd']);
        $this->assertSame(20, $this->job($json)['stages'][0]['minutes']);
        $this->send(['action' => 'correct', 'stage' => 'loading', 'end' => $now->copy()->addHours(2)->format('Y-m-d H:i')])->assertStatus(422);
        $this->send(['action' => 'correct', 'stage' => 'loading', 'end' => $now->copy()->subMinutes(55)->format('Y-m-d H:i')])->assertStatus(422);
        $this->send(['action' => 'correct', 'stage' => 'return', 'end' => $now->format('Y-m-d H:i')])->assertStatus(422);   // not started

        $after = LiveOrderSchedule::find($this->trip->id);
        $this->assertSame($planned, $after->only(array_keys($planned)), 'a planned time is never changed');
    }

    public function test_cleaning_at_the_plant_comes_after_the_return_and_can_be_chosen_while_cleaning_has_just_started(): void
    {
        $now = ScheduleClock::now();
        $t = fn (int $minutesAgo) => $now->copy()->subMinutes($minutesAgo)->format('Y-m-d H:i');
        $this->send(['action' => 'start', 'at' => $t(100)])->assertOk();
        foreach (['loading' => 90, 'qc' => 80, 'travel' => 60, 'insp' => 50] as $stage => $ago) {
            $this->send(['action' => 'finish', 'stage' => $stage, 'at' => $t($ago)])->assertOk();
        }

        // Cleaning at the plant, chosen before pouring ends: pouring, return, cleaning.
        $json = $this->send(['action' => 'cleaning_place', 'place' => 'plant'])->assertOk()->json();
        $this->assertSame('plant', $this->job($json)['cleaningPlace']);
        $this->assertSame(['Loading', 'Plant QC', 'Outbound travel', 'Site QC (inspection)', 'Pouring', 'Return', 'Cleaning'], array_column($this->job($json)['stages'], 'label'));
        $json = $this->send(['action' => 'finish', 'stage' => 'pouring', 'at' => $t(30)])->assertOk()->json();
        $this->assertSame('return', $this->job($json)['current']);
        $json = $this->send(['action' => 'finish', 'stage' => 'return', 'at' => $t(15)])->assertOk()->json();
        $this->assertSame('cleaning', $this->job($json)['current']);
        $this->assertFalse($this->job($json)['done'], 'the truck is not finished while cleaning is outstanding');
        $json = $this->send(['action' => 'finish', 'stage' => 'cleaning', 'at' => $t(5)])->assertOk()->json();
        $this->assertNull($this->job($json)['current']);
        $this->assertTrue($this->job($json)['done']);
    }

    public function test_cleaning_place_can_change_after_pouring_ended_but_not_once_the_truck_is_on_its_way_back(): void
    {
        $now = ScheduleClock::now();
        $t = fn (int $minutesAgo) => $now->copy()->subMinutes($minutesAgo)->format('Y-m-d H:i');
        $this->send(['action' => 'start', 'at' => $t(100)])->assertOk();
        foreach (['loading' => 90, 'qc' => 80, 'travel' => 60, 'insp' => 50, 'pouring' => 30] as $stage => $ago) {
            $this->send(['action' => 'finish', 'stage' => $stage, 'at' => $t($ago)])->assertOk();
        }
        // Site cleaning has just started; the driver says the truck is cleaned at the plant: it becomes the return.
        $json = $this->send(['action' => 'cleaning_place', 'place' => 'plant'])->assertOk()->json();
        $this->assertSame('return', $this->job($json)['current']);
        $row = collect($this->job($json)['stages'])->keyBy('key');
        $this->assertNull($row['cleaning']['actualStart']);
        $this->assertNotNull($row['return']['actualStart']);

        // ... and back again while cleaning has not started.
        $json = $this->send(['action' => 'cleaning_place', 'place' => 'site'])->assertOk()->json();
        $this->assertSame('cleaning', $this->job($json)['current']);

        // Once the truck is on its way back (site cleaning done) the place cannot change.
        $this->send(['action' => 'finish', 'stage' => 'cleaning', 'at' => $t(20)])->assertOk();
        $this->send(['action' => 'cleaning_place', 'place' => 'plant'])->assertStatus(422);
        $this->send(['action' => 'cleaning_place', 'place' => 'garage'])->assertStatus(422);
    }

    public function test_a_pump_job_has_seven_stages_with_the_installation_and_is_updated_the_same_way(): void
    {
        $pump = LiveOrderPumpSchedule::where('group_company_id', 1)->where('status', 'Active')->first();
        $order = $pump ? LiveOrder::find($pump->order_id) : null;
        if (! $order) {
            $this->markTestSkipped('The local copy has no live pump job.');
        }
        $pump->forceFill(array_merge(...array_map(fn ($s) => ["actual_{$s}_start" => null, "actual_{$s}_end" => null, "actual_{$s}_time" => null], TripStages::PUMP_STAGES)))->save();
        $send = fn (array $d) => $this->actingAs($this->admin)->postJson(route('web.liveOrder.stages.update', $order->id), $d + ['type' => 'pump', 'id' => $pump->id]);
        $job = fn (array $json) => collect($json['jobs'])->first(fn ($j) => $j['type'] === 'pump' && $j['id'] === $pump->id);

        $json = $send(['action' => 'start', 'at' => ScheduleClock::now()->subMinutes(20)->format('Y-m-d H:i')])->assertOk()->json();
        $this->assertSame(['Plant QC', 'Outbound travel', 'Site QC (inspection)', 'Pump installation', 'Pouring', 'Cleaning', 'Return'], array_column($job($json)['stages'], 'label'));
        $this->assertSame('qc', $job($json)['current']);
        $json = $send(['action' => 'finish', 'stage' => 'qc'])->assertOk()->json();
        $this->assertSame('travel', $job($json)['current']);
        $send(['action' => 'finish', 'stage' => 'travel'])->assertOk();
        $json = $send(['action' => 'finish', 'stage' => 'insp'])->assertOk()->json();
        $this->assertSame('install', $job($json)['current'], 'the pump is installed after the site inspection');
        $json = $send(['action' => 'finish', 'stage' => 'install'])->assertOk()->json();
        $this->assertSame('pouring', $job($json)['current']);
    }

    public function test_a_user_without_access_to_the_orders_company_is_refused(): void
    {
        $other = DB::table('group_companies')->where('id', '!=', 1)->value('id');
        if (! $other || $this->admin->access_rights->contains('group_company_id', $other)) {
            $this->markTestSkipped('Needs a company user 1 has no access to.');
        }
        $this->order->forceFill(['group_company_id' => $other])->save();

        $this->actingAs($this->admin)->getJson(route('web.liveOrder.stages', $this->order->id))->assertForbidden();
        $this->send(['action' => 'start'])->assertForbidden();
    }
}
