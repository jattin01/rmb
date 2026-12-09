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

    /**
     * The operating date of the company now: the date its working day started on. With working hours 00:00 to 23:59 that is
     * today. With a working day that runs 06:00 to 06:00 (the hours set on the company), 02:00 on the 9th still belongs to
     * the 8th, so an order poured after midnight stays on the day it started.
     */
    public static function operatingDate(int $companyId, ?Carbon $now = null): string
    {
        $now = $now ?? self::now();
        $start = (string) (\App\Models\GroupCompany::withoutGlobalScopes()->whereKey($companyId)->value('working_hrs_s') ?: '00:00:00');
        [$h, $m] = array_map('intval', array_pad(explode(':', $start), 2, 0));

        return $now->copy()->subHours($h)->subMinutes($m)->toDateString();
    }

    /** The end of the company's operating day now (the end of its working hours of the operating date). */
    public static function operatingDayEnd(int $companyId, ?Carbon $now = null): Carbon
    {
        $now = $now ?? self::now();

        return Carbon::parse(\App\Helpers\GroupCompanyHelper::getShiftTime($companyId, self::operatingDate($companyId, $now))['end_time']);
    }
}
