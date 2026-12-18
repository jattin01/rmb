<?php

namespace App\Services\Stages;

use App\Helpers\ConstantHelper;
use App\Helpers\ScheduleClock;
use App\Models\LiveOrder;
use App\Models\LiveOrderPumpSchedule;
use App\Models\LiveOrderSchedule;
use App\Models\LiveTripStageEvent;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

/**
 * The stages of every truck trip and pump job of a live order, for the Dispatch admin screen,
 * and the updates Dispatch makes there (start, finish, correct). Only actual times are written;
 * a planned time and the scheduling are never touched.
 */
class OrderStages
{
    /** Names Dispatch uses (the engine's own names stay as they are). */
    public const LABELS = [
        'loading' => 'Loading', 'qc' => 'Plant QC', 'travel' => 'Outbound travel', 'insp' => 'Site QC (inspection)',
        'install' => 'Pump installation', 'pouring' => 'Pouring', 'cleaning' => 'Cleaning', 'return' => 'Return',
        'waiting_pump' => 'Waiting for the pump',
    ];

    public function __construct(private TripStages $stages) {}

    /** @return array{order: array, serverTime: string, jobs: array<int, array>} */
    public function forOrder(LiveOrder $order): array
    {
        $jobs = [];
        foreach ($this->models($order) as $job) {
            $jobs[] = $this->describe($job);
        }

        $technicians = \App\Services\DriverApp\QcAssignment::technicians($order);
        $assigned = collect($technicians)->firstWhere('id', (int) $order->qc_technician_id);

        return ['order' => ['id' => (int) $order->id, 'orderNo' => $order->order_no],
            // The QC technician of the order: who it is, whether the customer asked for one, and who can be chosen.
            'qc' => ['required' => (bool) $order->is_technician_required, 'technicianId' => $order->qc_technician_id ? (int) $order->qc_technician_id : null,
                'technicianName' => $assigned['name'] ?? ($order->qc_technician_id ? \App\Models\Driver::whereKey($order->qc_technician_id)->value('name') : null), 'technicians' => $technicians,
                // Every truck trip is complete: the technician can no longer be changed.
                'locked' => \App\Services\DriverApp\QcAssignment::finished($order)],
            'serverTime' => ScheduleClock::now()->format('Y-m-d H:i:s'), 'jobs' => $jobs];
    }

    /**
     * @param array{type: string, id: int, action: string, stage?: ?string, at?: ?string, start?: ?string, end?: ?string} $in
     * @return string|null null when done, else why it was refused
     */
    public function update(LiveOrder $order, array $in): ?string
    {
        $job = $this->find($order, (string) $in['type'], (int) $in['id']);
        if (! $job) {
            return 'Trip not found on this order.';
        }
        $at = ! empty($in['at']) ? $this->time($in['at']) : ScheduleClock::now();
        if ($at === null) {
            return 'The time is not valid.';
        }
        $source = LiveTripStageEvent::ADMIN;
        switch ($in['action']) {
            case 'cleaning_place':
                return $this->setCleaningPlace($job, (string) ($in['place'] ?? ''));
            case 'start':
                return $this->stages->start($job, $at, $source) ? null : 'This trip has already started.';
            case 'finish':
                $stage = (string) ($in['stage'] ?? '');

                return $this->stages->finish($job, $stage, $at, $source) ? null : 'That stage is not the current one, or it is already recorded.';
            case 'correct':
                $start = ! empty($in['start']) ? $this->time($in['start']) : null;
                $end = ! empty($in['end']) ? $this->time($in['end']) : null;
                if ((! empty($in['start']) && ! $start) || (! empty($in['end']) && ! $end)) {
                    return 'The time is not valid.';
                }

                return $this->stages->correct($job, (string) ($in['stage'] ?? ''), $start, $end, $source);
        }

        return 'Unknown action.';
    }

    /** Site or plant; a truck trip only. */
    private function setCleaningPlace(Model $job, string $place): ?string
    {
        if (! $job instanceof LiveOrderSchedule) {
            return 'Only a truck trip has a cleaning place.';
        }
        if (! in_array($place, ['site', 'plant'], true)) {
            return 'The cleaning place is site or plant.';
        }
        if (TripStages::cleaningPlace($job) === $place) {
            return null;
        }
        // The stage that has just started moves to its place in the other order; nothing recorded is lost.
        if ($place === 'plant') {
            // site -> plant: possible until the truck is on its way back. Cleaning that has just started becomes the return.
            if ($job->actual_return_start || $job->actual_cleaning_end) {
                return 'The truck is already on its way back.';
            }
            if ($job->actual_cleaning_start) {
                $job->actual_return_start = $job->actual_cleaning_start;
                $job->actual_cleaning_start = null;
                $job->actual_cleaning_time = null;
            }
        } else {
            // plant -> site: possible until cleaning has started. A return that has just started becomes the cleaning.
            if ($job->actual_cleaning_start || $job->actual_return_end) {
                return 'The truck is already back at the plant.';
            }
            if ($job->actual_return_start) {
                $job->actual_cleaning_start = $job->actual_return_start;
                $job->actual_return_start = null;
                $job->actual_return_time = null;
            }
        }
        $job->forceFill(['cleaning_place' => $place])->save();

        return null;
    }

    /** Dispatch types the company's wall clock (the same clock every stored time is in). */
    private function time(string $value): ?Carbon
    {
        try {
            return Carbon::parse($value, config('app.timezone', 'UTC'));
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return Model[] */
    private function models(LiveOrder $order): array
    {
        $trucks = LiveOrderSchedule::where('order_id', $order->id)->where('status', ConstantHelper::ACTIVE)->orderBy('trip')->get()->all();
        $pumps = LiveOrderPumpSchedule::where('order_id', $order->id)->where('status', ConstantHelper::ACTIVE)->orderBy('trip')->get()->all();

        return array_merge($trucks, $pumps);
    }

    private function find(LiveOrder $order, string $type, int $id): ?Model
    {
        $class = $type === 'pump' ? LiveOrderPumpSchedule::class : LiveOrderSchedule::class;

        return $class::where('order_id', $order->id)->where('status', ConstantHelper::ACTIVE)->find($id);
    }

    private function describe(Model $job): array
    {
        $type = TripStages::typeOf($job);
        $current = TripStages::current($job);
        $waiting = TripStages::waitingForPump($job);
        $keys = TripStages::stagesOf($job);
        $sources = LiveTripStageEvent::where('trip_type', $type)->where('trip_id', $job->id)->where('applied', true)->orderBy('id')->get()
            ->groupBy('stage')->map(fn ($events) => ['start' => $events->where('kind', 'start')->last()?->source, 'end' => $events->where('kind', 'end')->last()?->source]);

        $readings = \App\Models\LiveTripQcReading::where('trip_type', $type)->where('trip_id', $job->id)->orderBy('id')->get()->keyBy('stage');
        $stages = [];
        $started = false;
        foreach ($keys as $k) {
            $start = $job->{"actual_{$k}_start"};
            $end = $job->{"actual_{$k}_end"};
            $started = $started || (bool) $start;
            $stages[] = [
                'key' => $k, 'label' => self::LABELS[$k],
                'plannedStart' => $this->fmt($job->{"planned_{$k}_start"}), 'plannedEnd' => $this->fmt($job->{"planned_{$k}_end"}),
                'actualStart' => $this->fmt($start), 'actualEnd' => $this->fmt($end),
                'minutes' => $job->{"actual_{$k}_time"} !== null ? (int) $job->{"actual_{$k}_time"} : null,
                'source' => $end ? ($sources[$k]['end'] ?? null) : ($sources[$k]['start'] ?? null),
                'state' => $end ? 'done' : ($start ? 'current' : 'pending'),
                // What the QC technician recorded (slump, temperature, cubes, remarks); null when nothing was.
                'readings' => isset($readings[$k]) ? \App\Services\DriverApp\DriverTrips::readingPayload($readings[$k]) : null,
            ];
        }

        return [
            'type' => $type, 'id' => (int) $job->id, 'trip' => (int) $job->trip,
            'name' => $type === 'pump' ? (string) $job->pump : (string) $job->transit_mixer,
            'cleaningPlace' => TripStages::cleaningPlace($job), 'current' => $current, 'canStart' => ! $started,
            // A truck that ended its site inspection and waits for the pump install: not done, pouring has not started.
            'waiting' => $waiting,
            'done' => ! $current && $started && ! $waiting,
            'stages' => $stages,
        ];
    }

    private function fmt($value): ?string
    {
        return $value ? Carbon::parse($value)->format('Y-m-d H:i') : null;
    }
}
