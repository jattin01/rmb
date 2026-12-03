<?php

namespace Tests\Unit;

use App\Helpers\ScheduleClock;
use Carbon\Carbon;
use Tests\TestCase;

/** The company clock is Dubai (UTC+4), not the old India shift (+5:30). */
class ScheduleClockTest extends TestCase
{
    public function test_now_is_the_dubai_wall_clock_labelled_as_utc(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-03 06:15:00', 'UTC'));
        $this->assertSame('2026-12-03 10:15:00', ScheduleClock::now()->format('Y-m-d H:i:s'));
        $this->assertSame('UTC', ScheduleClock::now()->getTimezone()->getName());

        // Crossing midnight: 21:00 UTC is 01:00 the next day in Dubai.
        Carbon::setTestNow(Carbon::parse('2026-12-03 21:00:00', 'UTC'));
        $this->assertSame('2026-12-04 01:00:00', ScheduleClock::now()->format('Y-m-d H:i:s'));
    }

    public function test_timezone_can_be_set_in_config(): void
    {
        config(['app.schedule_timezone' => 'Asia/Kolkata']);
        Carbon::setTestNow(Carbon::parse('2026-12-03 06:00:00', 'UTC'));
        $this->assertSame('2026-12-03 11:30:00', ScheduleClock::now()->format('Y-m-d H:i:s'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }
}
