<?php

namespace Tests\Feature;

use App\Helpers\ConstantHelper;
use App\Helpers\LiveOrderHelper;
use Carbon\Carbon;
use Tests\TestCase;

/**
 * The black "now" line of the Live Schedule runs on the company's clock (Dubai), like every planned and actual time.
 *   php artisan test tests/Feature/LiveMarkerTest.php
 */
class LiveMarkerTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function margin(int $minutesSinceStart): float
    {
        return ConstantHelper::LIVE_MARKER_DEFAULT_MARGIN + $minutesSinceStart * ConstantHelper::PER_MIN_MARKER_MARGIN;
    }

    public function test_the_line_is_at_the_dubai_time_not_the_india_time(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-18 11:52:00', 'Asia/Dubai'));   // 07:52 UTC, 13:22 in India

        $this->assertSame($this->margin(11 * 60 + 52), LiveOrderHelper::getLiveOrderMarker(Carbon::parse('2026-12-18 00:00:00')));
    }

    public function test_it_follows_the_dubai_day_when_utc_is_still_on_the_day_before(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-18 21:00:00', 'UTC'));   // 01:00 on 19 December in Dubai

        $this->assertSame($this->margin(60), LiveOrderHelper::getLiveOrderMarker(Carbon::parse('2026-12-19 00:00:00')));
    }

    public function test_the_default_chart_starts_at_midnight_of_the_dubai_day(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-18 09:30:00', 'Asia/Dubai'));

        $this->assertSame($this->margin(9 * 60 + 30), LiveOrderHelper::getLiveOrderMarker());
    }

    public function test_a_chart_that_starts_later_counts_from_its_own_start(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-18 09:30:00', 'Asia/Dubai'));

        $this->assertSame($this->margin(3 * 60 + 30), LiveOrderHelper::getLiveOrderMarker(Carbon::parse('2026-12-18 06:00:00')), 'a shift that starts at 06:00');
    }

    public function test_a_day_that_has_not_started_has_no_line(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-18 09:30:00', 'Asia/Dubai'));

        $this->assertSame(0.0, (float) LiveOrderHelper::getLiveOrderMarker(Carbon::parse('2026-12-19 00:00:00')));
    }
}
