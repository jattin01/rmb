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
    /** @var array<int, LiveOrderSchedule> trucks whose driver is told, after the update is saved, that the pump is installed */
    private array $notices = [];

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
     * pouring (finishing it starts pouring): it can end, but pouring does not start while this answers a message. The truck
     * is then waiting for the pump, and pouring starts when the pump install ends (releaseWaiting).
     *
     * Which pump: the one this trip is booked on when the trip says so (pump_id and pump_trip), else any active pump job of the
     * order: trucks are not tied to a pump on the site, a truck pours into whichever pump of its order is ready. So with
     * several pumps, one installed pump is enough. An order with no pump job has nothing to wait for.
     *
     * @return string|null why pouring cannot start after this stage yet, null when it can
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

    public const PUMP_HOLD_MESSAGE = 'The pump is not installed yet. Pouring starts when the pump install is complete.';

    /** @return bool true when the stage was finished by this call */
    public function finish(Model $trip, string $stage, Carbon $at, string $source, ?float $lat = null, ?float $lng = null, ?string $note = null, int $gapMinutes = 1): bool
    {
        $stages = self::stagesOf($trip);
        if (! in_array($stage, $stages, true)) {
            throw new \InvalidArgumentException("Unknown stage {$stage}");
        }

        $done = DB::transaction(function () use ($trip, $stage, $at, $source, $lat, $lng, $note, $stages, $gapMinutes) {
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
            // A truck that ends its site inspection while the pump of its order is not installed does not start pouring: it waits.
            $hold = self::pumpHold($fresh, $stage);
            $fresh->{"actual_{$stage}_end"} = $end;
            $fresh->{"actual_{$stage}_time"} = $start->diffInMinutes($end);
            $this->log($fresh, $stage, 'end', $end, $source, true, $note ?: ($hold !== null ? 'The pump is not installed yet: pouring starts when it is.' : null), $lat, $lng);

            $next = $stages[array_search($stage, $stages, true) + 1] ?? null;
            $pourStarted = null;
            if ($next && $hold === null) {
                $nextStart = $end->copy()->addMinutes($gapMinutes);   // a minute, as the driver app does; none when a truck closes two stages at once
                $fresh->{"actual_{$next}_start"} = $nextStart;
                if ($next === 'pouring') {
                    $fresh->actual_delivery_start = $nextStart;
                    if ($fresh instanceof LiveOrderSchedule) {
                        $fresh->actual_deviation = $nextStart->diffInMinutes(Carbon::parse($fresh->planned_pouring_start));
                        $pourStarted = $nextStart;
                    }
                }
                $this->log($fresh, $next, 'start', $nextStart, $source, true, null, $lat, $lng);
            }
            $fresh->save();
            $trip->setRawAttributes($fresh->getAttributes(), true);

            // What this update means for the other jobs of the order.
            if ($fresh instanceof LiveOrderPumpSchedule && $stage === 'install') {
                $this->releaseWaiting($fresh, $end, $source);
            } elseif ($fresh instanceof LiveOrderSchedule && $pourStarted) {
                $this->pumpFollowsTruck($fresh, 'start', $pourStarted);
            } elseif ($fresh instanceof LiveOrderSchedule && $stage === 'pouring') {
                $this->pumpFollowsTruck($fresh, 'end', $end);
            }

            return true;
        });
        $this->sendNotices();

        return $done;
    }

    public const TRUCK_HOLD_MESSAGE = 'The trucks of this order have not finished pouring. The pump pouring ends with the last truck.';

    /** A pump that is pouring while a truck of its order has not finished pouring (not started or still pouring): the pump driver cannot end it yet. */
    public static function pumpAwaitsTruck(Model $trip): bool
    {
        if (! $trip instanceof LiveOrderPumpSchedule || self::current($trip) !== 'pouring') {
            return false;
        }

        return LiveOrderSchedule::where('order_id', $trip->order_id)->where('status', 'Active')->whereNull('actual_pouring_end')->exists();
    }

    /** A truck that has ended its site inspection and has not started pouring: it waits for the pump install. */
    public static function waitingForPump(Model $trip): bool
    {
        return $trip instanceof LiveOrderSchedule && $trip->actual_insp_end !== null && $trip->actual_pouring_start === null;
    }

    /**
     * The pump install of an order has ended: the trucks of the order that are waiting for it start pouring now, at the end of
     * the install (a minute after, as every stage starts after the one before) or the end of their own site inspection if that
     * was later. A truck booked on another pump of the order (pump_id and pump_trip) keeps waiting for its own.
     *
     * @return int how many trucks started pouring
     */
    public function releaseWaiting(LiveOrderPumpSchedule $job, Carbon $installEnd, string $source): int
    {
        $released = 0;
        $waiting = LiveOrderSchedule::where('order_id', $job->order_id)->where('status', 'Active')->whereNotNull('actual_insp_end')->whereNull('actual_pouring_start')->orderBy('trip')->get();
        foreach ($waiting as $candidate) {
            if (self::pumpHold($candidate, 'insp') !== null) {
                continue;
            }
            $started = DB::transaction(function () use ($candidate, $installEnd, $source) {
                $fresh = LiveOrderSchedule::lockForUpdate()->find($candidate->id);
                if (! $fresh || $fresh->actual_pouring_start !== null || $fresh->actual_insp_end === null) {
                    return null;
                }
                $inspEnd = Carbon::parse($fresh->actual_insp_end);
                $start = $inspEnd->copy()->addMinute()->max($installEnd->copy()->addMinute())->min(ScheduleClock::now())->max($inspEnd);
                $fresh->actual_pouring_start = $start;
                $fresh->actual_delivery_start = $start;
                $fresh->actual_deviation = $start->diffInMinutes(Carbon::parse($fresh->planned_pouring_start));
                $this->log($fresh, 'pouring', 'start', $start, $source, true, 'The pump is installed.', null, null);
                $fresh->save();

                return $fresh;
            });
            if ($started) {
                $released++;
                $this->pumpFollowsTruck($started, 'start', Carbon::parse($started->actual_pouring_start));
                $this->notices[] = $started;
            }
        }

        return $released;
    }

    /**
     * The pumps of an order pour when its trucks pour, so nobody has to tap it on the pump:
     *   start: with the first truck that pours, a pump that is already pouring (it began when its install ended) gets that start;
     *   end:   when the last truck of the order has finished pouring, the pumps that are pouring finish pouring.
     * A pump pouring stage someone has already recorded is left as it is (the first update stays). With several pumps all of
     * them follow the order's trucks, because the trucks are not tied to one pump.
     */
    private function pumpFollowsTruck(LiveOrderSchedule $truck, string $kind, Carbon $at): void
    {
        $jobs = LiveOrderPumpSchedule::where('order_id', $truck->order_id)->where('status', 'Active')->get();
        if ($jobs->isEmpty()) {
            return;
        }

        if ($kind === 'start') {
            $earlier = LiveOrderSchedule::where('order_id', $truck->order_id)->where('status', 'Active')->where('id', '!=', $truck->id)
                ->whereNotNull('actual_pouring_start')->where('actual_pouring_start', '<', $at)->exists();
            if ($earlier) {
                return;
            }
            foreach ($jobs as $job) {
                if (self::current($job) !== 'pouring' || Carbon::parse($job->actual_pouring_start)->gte($at)) {
                    continue;
                }
                $job->actual_pouring_start = $at;
                $job->actual_delivery_start = $at;
                $job->save();
                $this->log($job, 'pouring', 'start', $at, LiveTripStageEvent::AUTO, true, 'Pouring started with the first truck.', null, null);
            }

            return;
        }

        $open = LiveOrderSchedule::where('order_id', $truck->order_id)->where('status', 'Active')->whereNull('actual_pouring_end')->exists();
        if ($open) {
            return;
        }
        $last = Carbon::parse(LiveOrderSchedule::where('order_id', $truck->order_id)->where('status', 'Active')->max('actual_pouring_end'));
        foreach ($jobs as $job) {
            if (self::current($job) === 'pouring') {
                $this->finish($job, 'pouring', $last, LiveTripStageEvent::AUTO, null, null, 'Pouring ended with the last truck.');
            }
        }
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

        $result = DB::transaction(function () use ($trip, $stage, $start, $end, $source, $note) {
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
            if ($fresh instanceof LiveOrderPumpSchedule && $stage === 'install' && $newEnd) {
                $this->releaseWaiting($fresh, $newEnd, $source);
            }

            return null;
        });
        $this->sendNotices();

        return $result;
    }

    /** The drivers of the trucks that were released are told once the update is saved (a push is a network call: not while rows are locked). */
    private function sendNotices(): void
    {
        $trucks = $this->notices;
        $this->notices = [];
        foreach ($trucks as $truck) {
            try {
                app(\App\Services\DriverApp\DriverNotifier::class)->pumpReady($truck);
            } catch (\Throwable $e) {
                report($e);   // the stage is saved; a notification that failed must not undo it
            }
        }
    }

    private function log(Model $trip, string $stage, string $kind, Carbon $at, string $source, bool $applied, ?string $note, ?float $lat, ?float $lng): void
    {
        LiveTripStageEvent::create([
            'group_company_id' => $trip->group_company_id, 'trip_type' => self::typeOf($trip), 'trip_id' => $trip->id, 'stage' => $stage, 'kind' => $kind,
            'at' => $at, 'source' => $source, 'applied' => $applied, 'note' => $note ? mb_substr($note, 0, 250) : null, 'latitude' => $lat, 'longitude' => $lng,
        ]);
    }
}
