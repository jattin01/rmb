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

    public function test_the_cell_covers_the_return_part_that_the_bar_draws(): void
    {
        $d = LiveOrderHelper::pumpScheduleData($this->job());

        $this->assertSame(311, $d['total_minutes'], '10:24 to the end of the return at 15:35');
    }

    public function test_a_pump_job_without_an_install_time_still_draws(): void
    {
        $job = $this->job();
        unset($job['planned_install_time'], $job['planned_install_start'], $job['planned_install_end']);

        $d = LiveOrderHelper::pumpScheduleData($job);

        $this->assertSame(0.0, (float) $d['planned_install_pixels']);
    }
}
