<?php

namespace App\Helpers;

use Carbon\Carbon;

/**
 * The company's wall-clock time (Asia/Dubai), which is how every planned and actual time is stored.
 * The app timezone stays UTC, so the result is the Dubai clock reading labelled as UTC: it compares
 * correctly with times read back from the database. It replaces the old India shift
 * (Carbon::now()->addHours(5)->addMinutes(30)).
 */
class ScheduleClock
{
    public static function timezone(): string
    {
        return (string) config('app.schedule_timezone', 'Asia/Dubai');
    }

    public static function now(): Carbon
    {
        return Carbon::parse(Carbon::now(self::timezone())->format('Y-m-d H:i:s'), config('app.timezone', 'UTC'));
    }
}
