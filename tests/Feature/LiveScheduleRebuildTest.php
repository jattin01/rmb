<?php

namespace Tests\Feature;

use App\Helpers\GroupCompanyHelper;
use App\Helpers\OrderScheduleHelper;
use App\Models\LiveOrder;
use App\Models\LiveOrderSchedule;
use App\Models\Order;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * generateLiveSchedule is incremental: a live order that has started keeps its trips and actual
 * times when the live schedule is generated again, orders of other days are not touched, and an
 * order that has not started takes the latest published plan.
 *
 * Runs on the local copy of the database inside a transaction that is rolled back:
 *   php artisan test tests/Feature/LiveScheduleRebuildTest.php
 */
class LiveScheduleRebuildTest extends TestCase
{
    use DatabaseTransactions;

    private int $company = 1;
    private string $date = '2026-01-20';

    private function publishedOrderIds(): array
    {
        $shift = GroupCompanyHelper::getShiftTime($this->company, $this->date);

        return Order::ByCompanyScheduleDate($this->company, $shift['start_time'], $shift['end_time'])
            ->whereNotNull('published_by')->pluck('id')->all();
    }

    protected function setUp(): void
    {
        parent::setUp();
        if (! $this->publishedOrderIds()) {
            $this->markTestSkipped('Needs published orders for company 1 on ' . $this->date . ' in the local database copy.');
        }
    }

    /** @return array<int,bool> live order id => has started (any actual_*_start set on a trip or pump job) */
    private function startedMap(): array
    {
        $map = [];
        foreach (LiveOrder::with('schedule', 'pump_schedule')->whereIn('og_order_id', $this->publishedOrderIds())->get() as $liveOrder) {
            $started = false;
            foreach ([$liveOrder->schedule, $liveOrder->pump_schedule] as $rows) {
                foreach ($rows as $row) {
                    foreach ($row->getAttributes() as $column => $value) {
                        if ($value !== null && preg_match('/^actual_.*_start$/', $column)) {
                            $started = true;
                        }
                    }
                }
            }
            $map[$liveOrder->id] = $started;
        }

        return $map;
    }

    public function test_started_order_keeps_its_actual_times_and_other_days_are_untouched(): void
    {
        // Another day's live order: the old version deleted every live order of the company.
        $shift = GroupCompanyHelper::getShiftTime($this->company, $this->date);
        $otherDay = LiveOrder::where('group_company_id', $this->company)
            ->whereNotBetween('delivery_date', [$shift['start_time'], $shift['end_time']])->pluck('id')->all();

        OrderScheduleHelper::generateLiveSchedule($this->company, $this->date);

        $this->assertNotEmpty($this->startedMap(), 'live orders are built from the published orders');
        foreach ($otherDay as $id) {
            $this->assertNotNull(LiveOrder::find($id), "live order $id of another day was deleted");
        }

        // A truck is at the plant: loading has started (GPS, driver or dispatch).
        $notStarted = array_keys(array_filter($this->startedMap(), fn ($v) => ! $v));
        $this->assertNotEmpty($notStarted, 'the database copy has an order that has not started');
        $trip = LiveOrderSchedule::whereIn('order_id', $notStarted)->orderBy('id')->first();
        $this->assertNotNull($trip);
        $started = '2026-01-20 12:05:00';
        $trip->actual_loading_start = $started;
        $trip->save();
        $tripId = $trip->id;
        $liveId = $trip->order_id;

        OrderScheduleHelper::generateLiveSchedule($this->company, $this->date);

        $same = LiveOrderSchedule::find($tripId);
        $this->assertNotNull($same, 'a running order is not deleted and rebuilt');
        $this->assertSame($started, (string) $same->actual_loading_start);
        $this->assertNotNull(LiveOrder::find($liveId));
    }

    public function test_only_orders_that_have_not_started_are_rebuilt(): void
    {
        OrderScheduleHelper::generateLiveSchedule($this->company, $this->date);
        $map = $this->startedMap();
        $tripsOf = fn (bool $started) => LiveOrderSchedule::whereIn('order_id', array_keys(array_filter($map, fn ($v) => $v === $started)))->pluck('id')->all();
        $runningBefore = $tripsOf(true);
        $idleBefore = $tripsOf(false);
        $this->assertNotEmpty($idleBefore);

        OrderScheduleHelper::generateLiveSchedule($this->company, $this->date);

        $now = LiveOrderSchedule::whereIn('order_id', LiveOrder::whereIn('og_order_id', $this->publishedOrderIds())->pluck('id'))->pluck('id')->all();
        $this->assertEmpty(array_diff($runningBefore, $now), 'running orders keep every trip');
        $this->assertEmpty(array_intersect($idleBefore, $now), 'orders that have not started take the latest plan');
        $this->assertCount(count($runningBefore) + count($idleBefore), $now);
    }

    public function test_the_live_schedule_is_the_published_schedule_copied_without_changing_a_planned_time(): void
    {
        OrderScheduleHelper::generateLiveSchedule($this->company, $this->date);

        $stages = ['loading', 'qc', 'travel', 'insp', 'pouring', 'cleaning', 'return'];
        $columns = [];
        foreach ($stages as $s) {
            array_push($columns, "planned_{$s}_start", "planned_{$s}_end", "planned_{$s}_time");
        }
        $checked = 0;
        foreach (LiveOrder::whereIn('og_order_id', $this->publishedOrderIds())->get() as $live) {
            $published = \Illuminate\Support\Facades\DB::table('order_schedules')->where('order_id', $live->og_order_id)->get()->groupBy('trip');
            foreach (LiveOrderSchedule::where('order_id', $live->id)->get() as $trip) {
                $source = $published[$trip->trip][0] ?? null;
                if (! $source) {
                    continue;
                }
                foreach ($columns as $col) {
                    $published_col = substr($col, strlen('planned_'));   // the published schedule has no planned_ prefix
                    $this->assertEquals($source->$published_col, $trip->$col, "order {$live->order_no} trip {$trip->trip} {$col} differs from the published schedule");
                }
                $checked++;
            }
        }
        $this->assertGreaterThan(0, $checked);
    }

    public function test_publishing_builds_the_live_schedule(): void
    {
        $ids = $this->publishedOrderIds();
        // One published order that is not live (yet): the state right after a publish.
        $live = LiveOrder::with('schedule', 'pump_schedule')->whereIn('og_order_id', $ids)->first();
        $this->assertNotNull($live);
        foreach ($live->schedule as $trip) {
            $trip->reports()->delete();
            $trip->rejections()->delete();
            $trip->delete();
        }
        foreach ($live->pump_schedule as $pump) {
            $pump->delete();
        }
        $live->delete();
        $this->assertNull(LiveOrder::where('og_order_id', $live->og_order_id)->first());

        // The publish calls this (a failure in it is logged, never thrown).
        $controller = app(\App\Http\Controllers\OrderController::class);
        $method = new \ReflectionMethod($controller, 'makeLive');
        $method->setAccessible(true);
        $method->invoke($controller, $this->company, $this->date);

        $built = LiveOrder::where('og_order_id', $live->og_order_id)->first();
        $this->assertNotNull($built, 'the published order is live');
        $this->assertGreaterThan(0, LiveOrderSchedule::where('order_id', $built->id)->count());
    }
}
