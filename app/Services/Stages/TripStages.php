<?php

namespace App\Services\Stages;

use App\Helpers\ScheduleClock;
use App\Models\LiveOrderPumpSchedule;
use App\Models\LiveOrderSchedule;
use App\Models\LiveTripStageEvent;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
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

    /** A pump job has no loading, and the pump is installed at the site before it pumps: seven stages. */
    public const PUMP_STAGES = ['qc', 'travel', 'insp', 'install', 'pouring', 'cleaning', 'return'];

    /** Cleaning at the plant: pouring, return, then cleaning (the truck is not free until it is cleaned). */
    public const PLANT_CLEANING_STAGES = ['loading', 'qc', 'travel', 'insp', 'pouring', 'return', 'cleaning'];

    /** @return string[] the stages of this kind of trip, in order */
    public static function stagesOf(Model $trip): array
    {
        if ($trip instanceof LiveOrderPumpSchedule) {
            return self::PUMP_STAGES;
        }

        return ($trip->cleaning_place ?? 'site') === 'plant' ? self::PLANT_CLEANING_STAGES : self::STAGES;
    }

    /** Where a truck trip is cleaned: site or plant. */
    public static function cleaningPlace(Model $trip): string
    {
        return $trip instanceof LiveOrderPumpSchedule ? 'site' : (($trip->cleaning_place ?? 'site') === 'plant' ? 'plant' : 'site');
    }

    public static function typeOf(Model $trip): string
    {
        return $trip instanceof LiveOrderPumpSchedule ? 'pump' : 'truck';
    }

    /** The stage a trip is in now: started and not finished. Null: not started, or back. */
    public static function current(Model $trip): ?string
    {
        foreach (self::stagesOf($trip) as $stage) {
            if ($trip->{"actual_{$stage}_start"} && ! $trip->{"actual_{$stage}_end"}) {
                return $stage;
            }
        }

        return null;
    }

    /**
     * A truck cannot start pouring before the pump of its order is installed. The site inspection is the stage right before
     * pouring (finishing it starts pouring), so it cannot be finished until then. The trip stays at the inspection, which is
     * where a truck waiting for its pump is.
     *
     * Which pump: the one this trip is booked on when the trip says so (pump_id and pump_trip), else any active pump job of the
     * order (the trips are not tied to a pump job one by one). An order with no pump job has nothing to wait for.
     *
     * @return string|null why the stage cannot be finished yet, null when it can
     */
    public static function pumpHold(Model $trip, string $stage): ?string
    {
        if (! $trip instanceof LiveOrderSchedule) {
            return null;
        }
        $stages = self::stagesOf($trip);
        $at = array_search($stage, $stages, true);
        if ($at === false || ($stages[$at + 1] ?? null) !== 'pouring') {
            return null;
        }

        $jobs = LiveOrderPumpSchedule::where('order_id', $trip->order_id)->where('status', 'Active')->get(['id', 'pump_id', 'trip', 'actual_install_end']);
        if ($trip->pump_id && $trip->pump_trip) {
            $own = $jobs->first(fn ($j) => (int) $j->pump_id === (int) $trip->pump_id && (int) $j->trip === (int) $trip->pump_trip);
            if ($own) {
                $jobs = collect([$own]);
            }
        }
        if ($jobs->isEmpty() || $jobs->contains(fn ($j) => $j->actual_install_end !== null)) {
            return null;
        }

        return self::PUMP_HOLD_MESSAGE;
    }

    public const PUMP_HOLD_MESSAGE = 'The pump is not installed yet. Pouring starts after the pump install is complete.';

    /** @return bool true when the stage was finished by this call */
    public function finish(Model $trip, string $stage, Carbon $at, string $source, ?float $lat = null, ?float $lng = null, ?string $note = null, int $gapMinutes = 1): bool
    {
        $stages = self::stagesOf($trip);
        if (! in_array($stage, $stages, true)) {
            throw new \InvalidArgumentException("Unknown stage {$stage}");
        }
        if (($hold = self::pumpHold($trip, $stage)) !== null) {
            // The GPS check runs every half minute: it asks again, and the log is not filled with the same refusal.
            if ($source !== LiveTripStageEvent::GPS) {
                $this->log($trip, $stage, 'end', $at, $source, false, $hold, $lat, $lng);
            }

            return false;
        }

        return DB::transaction(function () use ($trip, $stage, $at, $source, $lat, $lng, $note, $stages, $gapMinutes) {
            $fresh = $trip::lockForUpdate()->find($trip->id);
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

            $next = $stages[array_search($stage, $stages, true) + 1] ?? null;
            if ($next) {
                $nextStart = $end->copy()->addMinutes($gapMinutes);   // a minute, as the driver app does; none when a truck closes two stages at once
                $fresh->{"actual_{$next}_start"} = $nextStart;
                if ($next === 'pouring') {
                    $fresh->actual_delivery_start = $nextStart;
                    if ($fresh instanceof LiveOrderSchedule) {
                        $fresh->actual_deviation = $nextStart->diffInMinutes(Carbon::parse($fresh->planned_pouring_start));
                    }
                }
                $this->log($fresh, $next, 'start', $nextStart, $source, true, null, $lat, $lng);
            }
            $fresh->save();
            $trip->setRawAttributes($fresh->getAttributes(), true);

            return true;
        });
    }

    /** Starts the first stage of a trip that has not started (truck: loading, pump: qc). @return bool true when it was started by this call */
    public function start(Model $trip, Carbon $at, string $source, ?string $note = null, ?float $lat = null, ?float $lng = null): bool
    {
        $first = self::stagesOf($trip)[0];

        return DB::transaction(function () use ($trip, $at, $source, $note, $first, $lat, $lng) {
            $fresh = $trip::lockForUpdate()->find($trip->id);
            if (! $fresh || $fresh->{"actual_{$first}_start"}) {
                if ($fresh) {
                    $this->log($fresh, $first, 'start', $at, $source, false, $note ?: 'Already started; the first update stays.', null, null);
                }

                return false;
            }
            $start = $at->copy()->min(ScheduleClock::now());
            $fresh->{"actual_{$first}_start"} = $start;
            $this->log($fresh, $first, 'start', $start, $source, true, $note, $lat, $lng);
            $fresh->save();
            $trip->setRawAttributes($fresh->getAttributes(), true);

            return true;
        });
    }

    /**
     * Corrects the recorded times of a stage that has started (Dispatch). Only actual times change, never a planned one.
     * An end time is not before its start and not in the future.
     *
     * @return string|null null when done, else why it was refused
     */
    public function correct(Model $trip, string $stage, ?Carbon $start, ?Carbon $end, string $source, ?string $note = null): ?string
    {
        if (! in_array($stage, self::stagesOf($trip), true)) {
            return 'Unknown stage.';
        }

        return DB::transaction(function () use ($trip, $stage, $start, $end, $source, $note) {
            $fresh = $trip::lockForUpdate()->find($trip->id);
            if (! $fresh || ! $fresh->{"actual_{$stage}_start"}) {
                return 'This stage has not started.';
            }
            $now = ScheduleClock::now();
            $newStart = $start ? $start->copy() : Carbon::parse($fresh->{"actual_{$stage}_start"});
            $newEnd = $end ? $end->copy() : ($fresh->{"actual_{$stage}_end"} ? Carbon::parse($fresh->{"actual_{$stage}_end"}) : null);
            if ($newStart->gt($now)) {
                return 'The start time is in the future.';
            }
            if ($newEnd && ($newEnd->gt($now) || $newEnd->lt($newStart))) {
                return $newEnd->gt($now) ? 'The finish time is in the future.' : 'The finish time is before the start time.';
            }
            $fresh->{"actual_{$stage}_start"} = $newStart;
            $this->log($fresh, $stage, 'start', $newStart, $source, true, $note ?: 'Corrected by Dispatch.', null, null);
            if ($newEnd) {
                $fresh->{"actual_{$stage}_end"} = $newEnd;
                $fresh->{"actual_{$stage}_time"} = $newStart->diffInMinutes($newEnd);
                $this->log($fresh, $stage, 'end', $newEnd, $source, true, $note ?: 'Corrected by Dispatch.', null, null);
            }
            $fresh->save();
            $trip->setRawAttributes($fresh->getAttributes(), true);

            return null;
        });
    }

    private function log(Model $trip, string $stage, string $kind, Carbon $at, string $source, bool $applied, ?string $note, ?float $lat, ?float $lng): void
    {
        LiveTripStageEvent::create([
            'group_company_id' => $trip->group_company_id, 'trip_type' => self::typeOf($trip), 'trip_id' => $trip->id, 'stage' => $stage, 'kind' => $kind,
            'at' => $at, 'source' => $source, 'applied' => $applied, 'note' => $note ? mb_substr($note, 0, 250) : null, 'latitude' => $lat, 'longitude' => $lng,
        ]);
    }
}
