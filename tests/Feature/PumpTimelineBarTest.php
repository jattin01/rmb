<?php

namespace Tests\Feature;

use App\Helpers\LiveOrderHelper;
use Tests\TestCase;

/**
 * The pump bar of the Live Schedule graph. The pump is installed between the site inspection and the pouring (up to an hour),
 * so the install part must be in the bar: without it the pouring part sat that many minutes too early (pouring at 12:00 showed
 * at about 11:00).
 *   php artisan test tests/Feature/PumpTimelineBarTest.php
 */
class PumpTimelineBarTest extends TestCase
{
    /** Pump job 60 of order 114347 (29 Dec 2026): QC 10:24, install 10:59 to 11:59, pouring 12:00 to 15:00, back at 15:35. */
    private function job(): array
    {
        return [
            'id' => 60, 'pump' => 'CP-22',
            'planned_qc_start' => '2026-12-29 10:24:00', 'planned_qc_end' => '2026-12-29 10:29:00', 'planned_qc_time' => 5,
            'planned_travel_start' => '2026-12-29 10:30:00', 'planned_travel_end' => '2026-12-29 10:52:00', 'planned_travel_time' => 22,
            'planned_insp_start' => '2026-12-29 10:53:00', 'planned_insp_end' => '2026-12-29 10:58:00', 'planned_insp_time' => 5,
            'planned_install_start' => '2026-12-29 10:59:00', 'planned_install_end' => '2026-12-29 11:59:00', 'planned_install_time' => 60,
            'planned_pouring_start' => '2026-12-29 12:00:00', 'planned_pouring_end' => '2026-12-29 15:00:00', 'planned_pouring_time' => 180,
            'planned_cleaning_start' => '2026-12-29 15:01:00', 'planned_cleaning_end' => '2026-12-29 15:06:00', 'planned_cleaning_time' => 5,
            'planned_return_start' => '2026-12-29 15:07:00', 'planned_return_end' => '2026-12-29 15:35:00', 'planned_return_time' => 28,
            'actual_qc_start' => null, 'expected_qc_start' => null,
        ];
    }

    public function test_the_install_part_is_in_the_bar_so_the_pouring_part_sits_at_its_planned_time(): void
    {
        $d = LiveOrderHelper::pumpScheduleData($this->job());

        $this->assertSame(90.0, (float) $d['planned_install_pixels'], '60 minutes at 1.5 px');

        $beforePouring = ($d['planned_qc_pixels'] + $d['planned_travel_pixels'] + $d['planned_insp_pixels'] + $d['planned_install_pixels']) / 1.5;
        $plannedOffset = 96;   // 10:24 to 12:00
        $this->assertEqualsWithDelta($plannedOffset, $beforePouring, 5, 'the bar reaches the pouring part within the few minutes of gaps between stages');
        $this->assertGreaterThan(60, $beforePouring, 'without the install the pouring part was drawn about an hour early');
    }

    public function test_the_wait_between_the_install_and_the_pouring_is_empty_space_in_the_bar(): void
    {
        // Pump job 61 of the test order: a 10 minute install, then the pump waits 52 minutes for the first truck (pouring at 12:08).
        $job = [
            'id' => 61, 'pump' => 'TEST-PUMP-1',
            'planned_qc_start' => '2026-12-29 10:50:33', 'planned_qc_end' => '2026-12-29 10:55:33', 'planned_qc_time' => 5,
            'planned_travel_start' => '2026-12-29 10:56:33', 'planned_travel_end' => '2026-12-29 11:00:33', 'planned_travel_time' => 4,
            'planned_insp_start' => '2026-12-29 11:01:33', 'planned_insp_end' => '2026-12-29 11:06:33', 'planned_insp_time' => 5,
            'planned_install_start' => '2026-12-29 11:06:33', 'planned_install_end' => '2026-12-29 11:16:33', 'planned_install_time' => 10,
            'planned_pouring_start' => '2026-12-29 12:08:33', 'planned_pouring_end' => '2026-12-29 14:13:33', 'planned_pouring_time' => 125,
            'planned_cleaning_start' => '2026-12-29 14:14:33', 'planned_cleaning_end' => '2026-12-29 14:19:33', 'planned_cleaning_time' => 5,
            'planned_return_start' => '2026-12-29 14:20:33', 'planned_return_end' => '2026-12-29 14:24:33', 'planned_return_time' => 4,
            'actual_qc_start' => null, 'expected_qc_start' => null,
        ];

        $d = LiveOrderHelper::pumpScheduleData($job);

        $this->assertEqualsWithDelta(52 * 1.5, $d['planned_pouring_gap_pixels'], 0.5, 'the 52 minutes of waiting are empty space (1.5 px a minute)');
        $drawn = $d['planned_qc_pixels'] + $d['planned_travel_pixels'] + $d['planned_insp_pixels'] + $d['planned_install_pixels']
            + $d['planned_travel_gap_pixels'] + $d['planned_insp_gap_pixels'] + $d['planned_install_gap_pixels'] + $d['planned_pouring_gap_pixels'];
        $this->assertEqualsWithDelta(78 * 1.5, $drawn, 1.5, 'the pouring part starts 78 minutes after the QC start, as planned (12:08 against 10:50)');
    }

    public function test_the_planned_bars_do_not_carry_the_early_and_delay_parts_of_the_actual_times(): void
    {
        $blade = file_get_contents(resource_path('views/components/orders/live_schedule.blade.php'));

        $this->assertSame(0, preg_match("/_(?:delay|early)_pixels'\]\)/", $blade), 'the actual bar under the planned bar shows early and late; the planned bar shows the plan only');
    }

    public function test_the_cell_covers_the_return_part_that_the_bar_draws(): void
    {
        $d = LiveOrderHelper::pumpScheduleData($this->job());

        $this->assertSame(311, $d['total_minutes'], '10:24 to the end of the return at 15:35');
    }

    /** The hour columns of the chart, 10 AM to 4 PM of that day. */
    private function slots(): array
    {
        $out = [];
        for ($h = 10; $h <= 16; $h++) {
            $out[] = ['end_time_date' => date('Y-m-d h A', strtotime(sprintf('2026-12-29 %02d:00:00', $h)))];
        }

        return $out;
    }

    public function test_the_pump_job_has_an_actual_bar_from_its_actual_stage_times(): void
    {
        $job = $this->job() + [];
        // What the server really had: QC 10:19:42, travel to 10:26:16, inspection to 10:35:06, a short install, pouring running.
        $job += [
            'actual_qc_end' => '2026-12-29 10:19:53', 'actual_travel_start' => '2026-12-29 10:20:53', 'actual_travel_end' => '2026-12-29 10:26:16',
            'actual_insp_start' => '2026-12-29 10:27:16', 'actual_insp_end' => '2026-12-29 10:35:06',
            'actual_install_start' => '2026-12-29 10:36:06', 'actual_install_end' => '2026-12-29 10:36:06',
            'actual_pouring_start' => '2026-12-29 10:38:54', 'actual_pouring_end' => null,
        ];
        $job['actual_qc_start'] = '2026-12-29 10:19:42';

        $row = LiveOrderHelper::actualRow($job, $this->slots(), 'pump');

        $this->assertSame(['qc', 'travel', 'insp', 'install', 'pouring'], array_column($row['segments'], 'stage'), 'a pump job has no loading');
        $this->assertTrue((bool) end($row['segments'])['running']);
        $this->assertSame('running', $row['state']);
        $this->assertNotNull($row['layer'], 'the bar is drawn in the pump row');
        $this->assertEqualsWithDelta(28.5, $row['layer']['left'], 0.1, 'it starts 19 minutes into the 10 AM column, like the planned bar starts at 10:24');
    }

    public function test_the_actual_and_the_planned_bars_use_the_same_colour_for_every_stage(): void
    {
        $actual = (new \ReflectionClass(LiveOrderHelper::class))->getConstant('STAGE_COLORS');
        $css = file_get_contents(public_path('assets/css/style.css'));
        // the class each stage has on the planned bars of the chart
        $planned = ['loading' => 'skyblue', 'qc' => 'pink', 'travel' => 'purple', 'insp' => 'dark-green', 'install' => 'yellow',
            'pouring' => 'dark-blue', 'cleaning' => 'nevy-blue', 'return' => 'light-green'];

        foreach ($planned as $stage => $class) {
            $this->assertSame(1, preg_match('/\.constructions-chart \.' . preg_quote($class, '/') . '\s*\{\s*background:\s*(#[0-9A-Fa-f]{6})/', $css, $m), "no colour found for {$class}");
            $this->assertSame(strtolower($m[1]), strtolower($actual[$stage]), "the {$stage} colour of the actual bar is the planned one");
        }
    }

    public function test_a_truck_trip_still_starts_with_loading(): void
    {
        $trip = [
            'planned_loading_start' => '2026-12-29 11:19:00', 'planned_return_end' => '2026-12-29 12:55:00',
            'actual_loading_start' => '2026-12-29 10:22:09', 'actual_loading_end' => '2026-12-29 10:22:59',
            'actual_qc_start' => '2026-12-29 10:23:59', 'actual_qc_end' => null,
        ];

        $row = LiveOrderHelper::actualRow($trip, $this->slots());

        $this->assertSame(['loading', 'qc'], array_column($row['segments'], 'stage'));
        $this->assertSame('#3BCAFF', $row['segments'][0]['color']);
        $this->assertTrue($row['segments'][1]['running']);
        $this->assertNotNull($row['layer']);
    }

    public function test_a_pump_job_without_an_install_time_still_draws(): void
    {
        $job = $this->job();
        unset($job['planned_install_time'], $job['planned_install_start'], $job['planned_install_end']);

        $d = LiveOrderHelper::pumpScheduleData($job);

        $this->assertSame(0.0, (float) $d['planned_install_pixels']);
    }
}
