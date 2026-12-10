<?php

namespace Tests\Unit;

use App\Helpers\DurationText;
use PHPUnit\Framework\TestCase;

class DurationTextTest extends TestCase
{
    public function test_minutes_are_given_as_days_hours_and_minutes(): void
    {
        $this->assertSame('0 min', DurationText::short(0));
        $this->assertSame('45 min', DurationText::short(45));
        $this->assertSame('1 h', DurationText::short(60));
        $this->assertSame('3 h 20 min', DurationText::short(200));
        $this->assertSame('1 d', DurationText::short(1440));
        $this->assertSame('1 d 17 h 22 min', DurationText::short(2482));
        $this->assertSame('1 d 17 h 22 min', DurationText::short(-2482), 'the sign is the caller\'s: early or late');
    }
}
