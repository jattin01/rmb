<?php

namespace Tests\Feature;

use App\Helpers\CommonHelper;
use App\Helpers\LiveOrderHelper;
use App\Helpers\ScheduleClock;
use App\Services\Stages\TripStages;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Live Schedule: the actual bar and the status of a trip and of an order, from the actual stage times (read only).
 *   php artisan test tests/Feature/LiveScheduleActualTest.php
 */
class LiveScheduleActualTest extends TestCase
{
    use DatabaseTransactions;

    private Carbon $day;

    protected function setUp(): void
    {
        parent::setUp();
        $this->day = ScheduleClock::now()->startOfDay();
    }

    /** A trip planned at 13:00 with stages of 5 min each (the last, return, 10): every actual stage is $startShift minutes from its plan, the actual end of the last one $endShift minutes from its plan. */
    private function trip(?int $startShift = null, int $endShift = 0, int $doneStages = 7, bool $inProgress = false): array
    {
        $v = ['cleaning_place' => 'site', 'planned_loading_start' => $this->day->copy()->setTime(13, 0)->toDateTimeString()];
        $t = $this->day->copy()->setTime(13, 0);
        foreach (TripStages::STAGES as $i => $s) {
            $len = $s === 'return' ? 10 : 5;
            $v["planned_{$s}_start"] = $t->toDateTimeString();
            $v["planned_{$s}_end"] = $t->copy()->addMinutes($len)->toDateTimeString();
            if ($startShift !== null && $i < $doneStages) {
                $isLast = $s === 'return';
                $v["actual_{$s}_start"] = $t->copy()->addMinutes($startShift)->toDateTimeString();
                $v["actual_{$s}_end"] = $t->copy()->addMinutes($len + ($isLast ? $endShift : $startShift))->toDateTimeString();
            }
            if ($inProgress && $startShift !== null && $i === $doneStages) {
                $v["actual_{$s}_start"] = $t->copy()->addMinutes($startShift)->toDateTimeString();
            }
            $t->addMinutes($len);
        }

        return $v;
    }

    private function slots(): array
    {
        return CommonHelper::divideTimeEqually($this->day->copy()->setTime(0, 0)->format('H:i'), '23:59', $this->day->toDateString());
    }

    public function test_a_trip_not_started_and_not_due_has_no_bar(): void
    {
        $r = LiveOrderHelper::actualRow($this->trip(null), $this->slots());   // planned 13:00 today, the test may run before or after it

        $this->assertSame('not_started', $r['state']);
        $this->assertSame([], $r['segments']);
        $this->assertNull($r['layer']);
    }

    public function test_a_trip_that_finished_early_is_completed_and_early_with_a_green_bar(): void
    {
        $r = LiveOrderHelper::actualRow($this->trip(-60, -60), $this->slots());

        $this->assertSame('completed', $r['state']);
        $this->assertSame('early', $r['result']);
        $this->assertSame(-60, $r['startDiff']);
        $this->assertSame(-60, $r['endDiff']);
        $this->assertStringContainsString('▼ 60 min early', $r['text']);
        $this->assertCount(7, $r['segments']);
        $this->assertSame('#3BCAFF', $r['segments'][0]['color']);
        $this->assertNotNull($r['layer'], 'the bar sits in the chart');
    }

    public function test_a_trip_that_finished_late_shows_how_late(): void
    {
        $r = LiveOrderHelper::actualRow($this->trip(0, 25), $this->slots());

        $this->assertSame('completed', $r['state']);
        $this->assertSame('late', $r['result']);
        $this->assertSame(25, $r['endDiff']);
        $this->assertStringContainsString('▲ 25 min late', $r['text']);
    }

    public function test_a_trip_within_the_tolerance_is_on_time(): void
    {
        $r = LiveOrderHelper::actualRow($this->trip(3, 4), $this->slots());

        $this->assertSame('on_time', $r['result']);
        $this->assertStringContainsString('on time', $r['text']);
    }

    public function test_a_trip_with_a_stage_in_progress_is_running_in_that_stage(): void
    {
        $r = LiveOrderHelper::actualRow($this->trip(-300, 0, 3, true), $this->slots());   // loading, plant QC and travel are done, the site QC has started and not ended

        $this->assertSame('running', $r['state']);
        $this->assertSame('Running · Site QC (inspection)', $r['text']);
        $this->assertCount(4, $r['segments']);
        $this->assertTrue($r['segments'][3]['running']);
    }

    public function test_the_order_status_comes_from_its_trips(): void
    {
        $done = LiveOrderHelper::actualRow($this->trip(0, 0), $this->slots());
        $late = LiveOrderHelper::actualRow($this->trip(0, 30), $this->slots());
        $none = LiveOrderHelper::actualRow($this->trip(null), $this->slots());

        $this->assertSame('completed', LiveOrderHelper::orderActualStatus([$done, $done])['state']);
        $this->assertSame('late', LiveOrderHelper::orderActualStatus([$done, $late])['result']);
        $this->assertSame('running', LiveOrderHelper::orderActualStatus([$done, $none])['state']);
        $this->assertSame('not_started', LiveOrderHelper::orderActualStatus([$none, $none])['state']);
        $this->assertSame('not_started', LiveOrderHelper::orderActualStatus([])['state']);
    }

    public function test_the_actual_bar_sits_in_the_row_of_the_planned_bar_counted_from_its_cell(): void
    {
        $early = LiveOrderHelper::actualRow($this->trip(-60, -60), $this->slots());   // starts at 12:00, the planned bar starts at 13:00
        $late = LiveOrderHelper::actualRow($this->trip(28, 28), $this->slots());      // starts at 13:28

        $this->assertSame(-90.0, (float) $early['layer']['left'], 'one hour to the left: 90 px');
        $this->assertSame(42.0, (float) $late['layer']['left'], '28 minutes: 42 px');
        $this->assertGreaterThan(0, $late['layer']['width']);
    }

    public function test_the_order_has_its_own_actual_bar_from_the_first_start_to_the_last_end(): void
    {
        $a = $this->trip(-60, -60);
        $b = $this->trip(-30, -30);
        $order = ['planned_start_time' => $this->day->copy()->setTime(13, 0)->toDateTimeString(), 'planned_end_time' => $this->day->copy()->setTime(13, 40)->toDateTimeString()];
        $rows = [LiveOrderHelper::actualRow($a, $this->slots()), LiveOrderHelper::actualRow($b, $this->slots())];
        $status = LiveOrderHelper::orderActualStatus($rows);

        $bar = LiveOrderHelper::orderActualBar([$a, $b], $status, $this->slots(), $order);

        $this->assertNotNull($bar);
        $this->assertStringContainsString('12:00 PM - ', $bar['range'], 'the first actual start is 12:00');
        $this->assertSame('#198754', $bar['color'], 'early is green');
        $this->assertFalse($bar['running']);
        $this->assertStringContainsString('(planned 01:00 PM to 01:40 PM)', $bar['title']);
        $this->assertSame(-90.0, (float) $bar['layer']['left'], 'the order bar starts one hour before the planned order bar');
    }

    public function test_the_order_has_no_actual_bar_while_no_trip_has_started(): void
    {
        $t = $this->trip(null);

        $this->assertNull(LiveOrderHelper::orderActualBar([$t], ['state' => 'not_started', 'result' => null], $this->slots(), []));
    }

    public function test_an_order_that_ran_on_another_day_than_planned_shows_the_date(): void
    {
        $t = $this->trip(1500, 1500);   // planned 13:00 today, it all happened 25 hours later
        $order = ['planned_start_time' => $this->day->copy()->setTime(13, 0)->toDateTimeString(), 'planned_end_time' => $this->day->copy()->setTime(14, 28)->toDateTimeString()];
        $status = LiveOrderHelper::orderActualStatus([LiveOrderHelper::actualRow($t, $this->slots())]);

        $bar = LiveOrderHelper::orderActualBar([$t], $status, $this->slots(), $order);

        $this->assertStringStartsWith($this->day->copy()->addDay()->format('d M') . ' 02:00 PM', $bar['range']);
    }
}
