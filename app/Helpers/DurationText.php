<?php

namespace App\Helpers;

/** A number of minutes as text people read: "45 min", "3 h 20 min", "1 d 17 h 22 min". */
class DurationText
{
    public static function short(int $minutes): string
    {
        $m = abs($minutes);
        if ($m < 60) {
            return $m . ' min';
        }
        $days = intdiv($m, 1440);
        $hours = intdiv($m % 1440, 60);
        $mins = $m % 60;
        $parts = [];
        if ($days) {
            $parts[] = $days . ' d';
        }
        if ($hours) {
            $parts[] = $hours . ' h';
        }
        if ($mins) {
            $parts[] = $mins . ' min';
        }

        return implode(' ', $parts);
    }
}
