<?php

namespace App\Services\Stages;

use App\Helpers\ConstantHelper;
use App\Helpers\ScheduleClock;
use App\Models\LiveForecastDecision;
use App\Models\LiveOrder;
use App\Models\LiveTripStageEvent;
use App\Models\WialonSetting;
use App\Models\LiveOrderPumpSchedule;
use App\Models\LiveOrderSchedule;
use App\Services\Wialon\VehicleSync;
use Carbon\Carbon;

/**
 * Forecast of a live order against its plan, from the actual stage times (read only).
 *
 * For every truck trip: the stages already done keep their actual times, the stage in progress lasts at
 * least as long as it has already taken, and the stages still to come take their planned time. That gives
 * the trip's forecast finish and delay, and the stage where time was lost (its actual time minus its planned time).
 * The order's original finish is the last planned pouring end, the forecast finish the last forecast pouring end.
 *
 * It only reads. A planned time, the schedule and the scheduling are never changed; the proposed action is
 * advice for Dispatch, and the Production Manager's decision on it is recorded (LiveForecastDecision).
 */
class TripForecast
{
    /** @return array<string, mixed> */
    public function forOrder(LiveOrder $order): array
    {
        $now = ScheduleClock::now();
        $tolerance = max(0, (int) config('wialon.forecast.tolerance_minutes', 10));
        $trips = LiveOrderSchedule::where('order_id', $order->id)->where('status', ConstantHelper::ACTIVE)->orderBy('planned_pouring_start')->orderBy('trip')->get();
        // With a pump the trucks pour one after the other: a truck cannot start pouring before the one before it has finished.
        $sequential = LiveOrderPumpSchedule::where('order_id', $order->id)->where('status', ConstantHelper::ACTIVE)->exists();
        $pourFree = null;
        // A stage that moved on by itself: by default the forecast keeps its planned time until the real update arrives.
        $keepPlan = (WialonSetting::forCompany((int) $order->group_company_id)?->forecast_auto ?: 'plan') === 'plan';

        $rows = [];
        $lost = [];
        $originalFinish = null;
        $forecastFinish = null;
        $started = false;
        foreach ($trips as $trip) {
            $f = $this->trip($trip, $now, $sequential ? $pourFree : null, $keepPlan);
            $pourFree = $f['forecastPouringEnd']->copy()->addMinute();
            $started = $started || $f['started'];
            foreach ($f['overruns'] as $stage => $minutes) {
                $lost[$stage] = ($lost[$stage] ?? 0) + $minutes;
            }
            $originalFinish = $originalFinish && $originalFinish->gt($f['plannedPouringEnd']) ? $originalFinish : $f['plannedPouringEnd'];
            $forecastFinish = $forecastFinish && $forecastFinish->gt($f['forecastPouringEnd']) ? $forecastFinish : $f['forecastPouringEnd'];
            $rows[] = ['trip' => $f['trip'], 'tripId' => (int) $trip->id, 'truck' => (string) $trip->transit_mixer, 'state' => $f['state'], 'delayMinutes' => $f['delay'],
                'forecastFinish' => $f['forecastFinish']->format('Y-m-d H:i'), 'plannedFinish' => $f['plannedFinish']->format('Y-m-d H:i'), '_model' => $trip, '_forecast' => $f];
        }
        $delay = $originalFinish && $forecastFinish ? $originalFinish->diffInMinutes($forecastFinish, false) : 0;

        arsort($lost);
        $whereLost = [];
        foreach ($lost as $stage => $minutes) {
            if ($minutes > 0) {
                $whereLost[] = ['stage' => $stage, 'label' => OrderStages::LABELS[$stage], 'minutes' => (int) $minutes];
            }
        }

        // The trip furthest behind its plan that is not finished: the proposed action is about it.
        $worst = collect($rows)->filter(fn ($r) => $r['state'] !== 'done')->sortByDesc('delayMinutes')->first();
        $worstDelay = $worst ? (int) $worst['delayMinutes'] : 0;
        $impacts = $this->impacts($rows, $tolerance);
        $action = $this->action($worst, $impacts, $tolerance);
        $decision = $action ? LiveForecastDecision::where('order_id', $order->id)->where('action_key', $action['key'])->first() : null;
        if ($action && $decision) {
            $action['decision'] = ['status' => $decision->status, 'by' => $decision->decider?->name, 'at' => $decision->decided_at?->format('Y-m-d H:i'), 'note' => $decision->note];
        }
        $comparison = $this->comparison($rows, $now, $tolerance, $forecastFinish);
        $rows = array_map(fn ($r) => array_diff_key($r, ['_model' => 1, '_forecast' => 1]), $rows);

        return [
            'order' => ['id' => (int) $order->id, 'orderNo' => $order->order_no],
            'serverTime' => $now->format('Y-m-d H:i:s'),
            'toleranceMinutes' => $tolerance,
            'started' => $started,
            'originalFinish' => $originalFinish?->format('Y-m-d H:i'),
            'forecastFinish' => $forecastFinish?->format('Y-m-d H:i'),
            'delayMinutes' => (int) $delay,
            'worstTrip' => $worst ? ['trip' => $worst['trip'], 'truck' => $worst['truck'], 'delayMinutes' => $worstDelay] : null,
            'status' => ! $started ? 'not_started' : (max((int) $delay, $worstDelay) > $tolerance ? 'delayed' : 'on_time'),
            'whereLost' => $whereLost,
            'action' => $action,
            'impacts' => $impacts,
            'trips' => $rows,
            'comparison' => $comparison,
            'history' => $this->history($order),
        ];
    }

    /** The decisions of the Production Manager on this order, the latest first (every approve and reject). */
    private function history(LiveOrder $order): array
    {
        return \App\Models\LiveForecastDecisionLog::where('order_id', $order->id)->with('decider:id,name')->orderByDesc('decided_at')->orderByDesc('id')->limit(10)->get()
            ->map(fn ($d) => ['status' => $d->status, 'by' => $d->decider?->name, 'at' => $d->decided_at?->format('Y-m-d H:i'), 'text' => $d->action_text, 'note' => $d->note])->all();
    }

    /**
     * Expected (planned) start to end against the actual start to end, for every trip and for the whole order.
     * A trip runs from the start of loading to the end of its last stage. A difference is in minutes: negative = early, positive = late.
     * An end that has not happened yet is the forecast end (flagged "expected"); a trip that has not started although its planned start has
     * passed is late by the time since. Within the tolerance a trip is "on time".
     *
     * @param array<int, array> $rows
     * @return array{order: array<string, mixed>, trips: array<int, array<string, mixed>>}
     */
    private function comparison(array $rows, Carbon $now, int $tolerance, ?Carbon $orderForecastFinish): array
    {
        $label = fn (?int $m) => $m === null ? null : ($m > $tolerance ? 'late' : ($m < -$tolerance ? 'early' : 'on_time'));
        $fmt = fn (?Carbon $c) => $c?->format('Y-m-d H:i');
        $trips = [];
        foreach ($rows as $r) {
            /** @var LiveOrderSchedule $trip */
            $trip = $r['_model'];
            $f = $r['_forecast'];
            $stages = TripStages::stagesOf($trip);
            $last = end($stages);
            $plannedStart = Carbon::parse($trip->planned_loading_start);
            $plannedEnd = $f['plannedFinish'];
            $actualStart = $trip->actual_loading_start ? Carbon::parse($trip->actual_loading_start) : null;
            $actualEnd = $trip->{"actual_{$last}_end"} ? Carbon::parse($trip->{"actual_{$last}_end"}) : null;
            $startDiff = $actualStart ? (int) $plannedStart->diffInMinutes($actualStart, false) : ($now->gt($plannedStart) ? (int) $plannedStart->diffInMinutes($now, false) : null);
            $endExpected = $actualEnd === null;
            $endDiff = $actualStart ? (int) $plannedEnd->diffInMinutes($actualEnd ?? $f['forecastFinish'], false) : ($startDiff !== null ? (int) $f['delay'] : null);
            $plannedMinutes = (int) $plannedStart->diffInMinutes($plannedEnd);
            $actualMinutes = $actualStart && $actualEnd ? (int) $actualStart->diffInMinutes($actualEnd) : null;
            $trips[] = [
                'trip' => (int) $trip->trip, 'tripId' => (int) $trip->id, 'truck' => (string) $trip->transit_mixer, 'state' => $r['state'],
                'plannedStart' => $fmt($plannedStart), 'plannedEnd' => $fmt($plannedEnd),
                'actualStart' => $fmt($actualStart), 'actualEnd' => $fmt($actualEnd), 'expectedEnd' => $endExpected && $actualStart ? $fmt($f['forecastFinish']) : null,
                'startDiffMinutes' => $startDiff, 'startResult' => $label($startDiff),
                'endDiffMinutes' => $endDiff, 'endResult' => $label($endDiff), 'endIsExpected' => $endExpected && $endDiff !== null,
                'plannedMinutes' => $plannedMinutes, 'actualMinutes' => $actualMinutes,
                'durationDiffMinutes' => $actualMinutes !== null ? $actualMinutes - $plannedMinutes : null,
                'result' => $label($endDiff),
            ];
        }
        $c = collect($trips);
        $plannedStart = $c->pluck('plannedStart')->filter()->min();
        $plannedEnd = $c->pluck('plannedEnd')->filter()->max();
        $actualStart = $c->pluck('actualStart')->filter()->min();
        $allDone = $c->isNotEmpty() && $c->every(fn ($t) => $t['actualEnd'] !== null);
        $actualEnd = $allDone ? $c->pluck('actualEnd')->max() : null;
        $startDiff = $actualStart ? (int) Carbon::parse($plannedStart)->diffInMinutes(Carbon::parse($actualStart), false) : ($plannedStart && $now->gt(Carbon::parse($plannedStart)) ? (int) Carbon::parse($plannedStart)->diffInMinutes($now, false) : null);
        $expectedEnd = $actualEnd ?? ($actualStart ? $fmt($orderForecastFinish) : null);
        $endDiff = $plannedEnd && $expectedEnd ? (int) Carbon::parse($plannedEnd)->diffInMinutes(Carbon::parse($expectedEnd), false) : null;

        return ['order' => [
            'plannedStart' => $plannedStart, 'plannedEnd' => $plannedEnd, 'actualStart' => $actualStart, 'actualEnd' => $actualEnd,
            'expectedEnd' => $actualEnd === null ? $expectedEnd : null,
            'startDiffMinutes' => $startDiff, 'startResult' => $label($startDiff), 'endDiffMinutes' => $endDiff, 'endResult' => $label($endDiff), 'endIsExpected' => $actualEnd === null && $endDiff !== null,
            'done' => $allDone,
        ], 'trips' => $trips];
    }

    /** @return array<string, mixed> */
    public function trip(LiveOrderSchedule $trip, Carbon $now, ?Carbon $pourFreeAt = null, bool $keepPlanForAuto = true): array
    {
        $auto = $keepPlanForAuto ? LiveTripStageEvent::where('trip_type', 'truck')->where('trip_id', $trip->id)->where('kind', 'end')->where('applied', true)
            ->where('source', LiveTripStageEvent::AUTO)->pluck('stage')->all() : [];
        $stages = TripStages::stagesOf($trip);
        $current = TripStages::current($trip);
        $waiting = TripStages::waitingForPump($trip);   // site inspection done, the pump is not installed: pouring cannot start before now
        $overruns = [];
        $end = null;       // end of the previous stage on the forecast timeline
        $timeline = [];
        $started = (bool) $trip->actual_loading_start;

        foreach ($stages as $s) {
            $planned = $this->plannedMinutes($trip, $s);
            $aStart = $trip->{"actual_{$s}_start"} ? Carbon::parse($trip->{"actual_{$s}_start"}) : null;
            $aEnd = $trip->{"actual_{$s}_end"} ? Carbon::parse($trip->{"actual_{$s}_end"}) : null;
            if ($aEnd && in_array($s, $auto, true)) {
                // It moved on by itself, nobody confirmed it: keep its planned time.
                $timeline[$s] = [$aStart, $aStart->copy()->addMinutes($planned)];
            } elseif ($aEnd) {
                $timeline[$s] = [$aStart, $aEnd];
                if (($actual = $aStart->diffInMinutes($aEnd)) > $planned) {
                    $overruns[$s] = $actual - $planned;
                }
            } elseif ($s === $current) {
                $elapsed = $aStart->diffInMinutes($now, false);
                $timeline[$s] = [$aStart, $aStart->copy()->addMinutes(max($planned, $elapsed))];
                if ($elapsed > $planned) {
                    $overruns[$s] = $elapsed - $planned;
                }
            } else {
                // Still to come: starts after the previous stage; the first stage of a trip that has not started starts at its planned time, or now when that has passed.
                $start = $end ? $end->copy()->addMinute() : Carbon::parse($trip->{"planned_{$s}_start"})->max($now);
                if ($s === 'pouring' && $waiting) {
                    $start = $start->max($now);
                }
                if ($s === 'pouring' && $pourFreeAt && $start->lt($pourFreeAt)) {
                    $start = $pourFreeAt->copy();   // waits for the truck before it to finish pouring
                }
                $timeline[$s] = [$start, $start->copy()->addMinutes($planned)];
            }
            $end = $timeline[$s][1];
        }

        $last = end($stages);
        $plannedFinish = Carbon::parse($trip->{"planned_{$last}_end"});
        $forecastFinish = $timeline[$last][1];
        $state = ! $started ? ($now->gt(Carbon::parse($trip->planned_loading_start)) ? 'late_to_start' : 'not_started') : ($current || $waiting ? 'running' : 'done');

        return [
            'trip' => (int) $trip->trip, 'started' => $started, 'state' => $state, 'overruns' => $overruns,
            'plannedPouringEnd' => Carbon::parse($trip->planned_pouring_end), 'forecastPouringEnd' => $timeline['pouring'][1],
            'plannedFinish' => $plannedFinish, 'forecastFinish' => $forecastFinish,
            'delay' => (int) $plannedFinish->diffInMinutes($forecastFinish, false),
        ];
    }

    private function plannedMinutes(LiveOrderSchedule $trip, string $stage): int
    {
        $minutes = $trip->{"planned_{$stage}_time"};

        return $minutes !== null ? (int) $minutes : (int) Carbon::parse($trip->{"planned_{$stage}_start"})->diffInMinutes(Carbon::parse($trip->{"planned_{$stage}_end"}));
    }

    /**
     * Later trips of the same truck that the forecast says will start late: [{orderNo, trip, truck, lateMinutes, plannedStart}].
     *
     * @param array<int, array> $rows
     */
    private function impacts(array $rows, int $tolerance): array
    {
        $out = [];
        foreach ($rows as $r) {
            if ($r['delayMinutes'] <= $tolerance || $r['state'] === 'done') {
                continue;
            }
            /** @var LiveOrderSchedule $trip */
            $trip = $r['_model'];
            $finish = $r['_forecast']['forecastFinish'];
            $key = VehicleSync::nameKey((string) $trip->transit_mixer);
            if ($key === '') {
                continue;
            }
            $next = LiveOrderSchedule::where('status', ConstantHelper::ACTIVE)->whereNull('actual_loading_start')->where('id', '!=', $trip->id)
                ->where('group_company_id', $trip->group_company_id)->where('planned_loading_start', '>', $trip->planned_loading_start)
                ->where('planned_loading_start', '<', Carbon::parse($trip->planned_loading_start)->addDay())->with('order:id,order_no')->get()
                ->filter(fn ($n) => VehicleSync::nameKey((string) $n->transit_mixer) === $key)->sortBy('planned_loading_start');
            foreach ($next as $n) {
                $late = Carbon::parse($n->planned_loading_start)->diffInMinutes($finish, false);
                if ($late > 0) {
                    $out[] = ['orderNo' => $n->order?->order_no, 'orderId' => (int) $n->order_id, 'trip' => (int) $n->trip, 'truck' => (string) $trip->transit_mixer,
                        'lateMinutes' => (int) $late, 'plannedStart' => Carbon::parse($n->planned_loading_start)->format('Y-m-d H:i')];
                }
                break;   // only the truck's next trip: the ones after it follow from it
            }
        }

        return $out;
    }

    /** @return array{key: string, text: string}|null */
    private function action(?array $worst, array $impacts, int $tolerance): ?array
    {
        if (! $worst || $worst['delayMinutes'] <= $tolerance) {
            return null;
        }
        if ($impacts) {
            $i = $impacts[0];
            $text = "Truck {$i['truck']} will be " . \App\Helpers\DurationText::short($i['lateMinutes']) . " late for order {$i['orderNo']} trip {$i['trip']}: give that trip to another truck, or start it " . \App\Helpers\DurationText::short($i['lateMinutes']) . " later.";
            $key = 'truck:' . VehicleSync::nameKey($i['truck']) . ':next:' . $i['orderId'] . '-' . $i['trip'];
        } else {
            $finish = Carbon::parse($worst['forecastFinish'])->format('H:i');
            $text = "Trip {$worst['trip']} of {$worst['truck']} will finish about {$finish} (" . \App\Helpers\DurationText::short($worst['delayMinutes']) . " late): tell the customer the delivery is late.";
            $key = 'late:' . $worst['tripId'];
        }

        return ['key' => $key, 'text' => $text];
    }
}
