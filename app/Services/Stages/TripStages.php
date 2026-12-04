<?php

namespace App\Services\Stages;

use App\Helpers\ScheduleClock;
use App\Models\LiveOrderSchedule;
use App\Models\LiveTripStageEvent;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Closes the stage a live truck trip is in and starts the next one, the way the driver app does
 * (actual_<stage>_start / _end / _time), and records where the update came from.
 *
 * Only the current stage can be finished. An update for a stage that is already recorded, or that is not
 * the current one, changes nothing: the first update stays, the late one is kept in the log (applied = false).
 */
class TripStages
{
    /** The seven stages of a truck trip, in order. */
    public const STAGES = ['loading', 'qc', 'travel', 'insp', 'pouring', 'cleaning', 'return'];

    /** The stage a trip is in now: started and not finished. Null: not started, or back. */
    public static function current(LiveOrderSchedule $trip): ?string
    {
        foreach (self::STAGES as $stage) {
            if ($trip->{"actual_{$stage}_start"} && ! $trip->{"actual_{$stage}_end"}) {
                return $stage;
            }
        }

        return null;
    }

    /** @return bool true when the stage was finished by this call */
    public function finish(LiveOrderSchedule $trip, string $stage, Carbon $at, string $source, ?float $lat = null, ?float $lng = null, ?string $note = null): bool
    {
        if (! in_array($stage, self::STAGES, true)) {
            throw new \InvalidArgumentException("Unknown stage {$stage}");
        }

        return DB::transaction(function () use ($trip, $stage, $at, $source, $lat, $lng, $note) {
            $fresh = LiveOrderSchedule::lockForUpdate()->find($trip->id);
            if (! $fresh) {
                return false;
            }
            if (self::current($fresh) !== $stage) {
                $this->log($fresh, $stage, 'end', $at, $source, false, $note ?: 'Not the current stage; the first update stays.', $lat, $lng);
                $trip->setRawAttributes($fresh->getAttributes(), true);

                return false;
            }

            $start = Carbon::parse($fresh->{"actual_{$stage}_start"});
            $end = $at->copy()->min(ScheduleClock::now())->max($start);
            $fresh->{"actual_{$stage}_end"} = $end;
            $fresh->{"actual_{$stage}_time"} = $start->diffInMinutes($end);
            $this->log($fresh, $stage, 'end', $end, $source, true, $note, $lat, $lng);

            $next = self::STAGES[array_search($stage, self::STAGES, true) + 1] ?? null;
            if ($next) {
                $nextStart = $end->copy()->addMinute();   // as the driver app does
                $fresh->{"actual_{$next}_start"} = $nextStart;
                if ($next === 'pouring') {
                    $fresh->actual_delivery_start = $nextStart;
                    $fresh->actual_deviation = $nextStart->diffInMinutes(Carbon::parse($fresh->planned_pouring_start));
                }
                $this->log($fresh, $next, 'start', $nextStart, $source, true, null, $lat, $lng);
            }
            $fresh->save();
            $trip->setRawAttributes($fresh->getAttributes(), true);

            return true;
        });
    }

    private function log(LiveOrderSchedule $trip, string $stage, string $kind, Carbon $at, string $source, bool $applied, ?string $note, ?float $lat, ?float $lng): void
    {
        LiveTripStageEvent::create([
            'group_company_id' => $trip->group_company_id, 'trip_type' => 'truck', 'trip_id' => $trip->id, 'stage' => $stage, 'kind' => $kind,
            'at' => $at, 'source' => $source, 'applied' => $applied, 'note' => $note ? mb_substr($note, 0, 250) : null, 'latitude' => $lat, 'longitude' => $lng,
        ]);
    }
}
