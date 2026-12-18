<?php

namespace App\Services\DriverApp;

use App\Helpers\ScheduleClock;
use App\Models\Driver;
use App\Models\DriverNotification;
use App\Models\LiveOrderPumpSchedule;
use App\Models\LiveOrderSchedule;
use App\Models\Pump;
use App\Models\TransitMixer;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

/**
 * Tells the drivers and pump operators, in the notification list of the app, about their trips:
 *
 *   trip_assigned   a trip that has not started was given to the driver
 *   trip_changed    its time, truck or driver changed
 *   trip_cancelled  it is no longer on the schedule
 *   qc_assigned     (QC technician) Dispatch gave him an order, or took it off him (data.assigned)
 *   qc_needed       (QC technician) a trip of an order assigned to him is at plant QC or at the site inspection
 *
 * It only reads the schedule and writes notifications, and pushes them to the phones (driver:notify, every minute): the scheduling engine and the places that
 * give trips to drivers are not touched. A trip is told again only when what the driver needs to know about it changes.
 */
class DriverNotifier
{
    public function __construct(private DriverPush $push) {}

    /** How far back a notification about a removed trip is looked for. */
    private const CANCEL_DAYS = 3;

    /** @return int how many notifications were written */
    public function run(): int
    {
        $written = 0;
        $today = ScheduleClock::now()->toDateString();

        $truckTrips = LiveOrderSchedule::where('status', 'Active')->whereNotNull('driver_id')->whereNotNull('transit_mixer_id')->whereNull('actual_loading_start')
            ->whereDate('schedule_date', '>=', $today)
            ->where(fn ($q) => $q->whereNull('driver_response')->orWhere('driver_response', '!=', 'declined'))->get();
        foreach ($truckTrips as $trip) {
            $written += $this->tell((int) $trip->driver_id, DriverTrips::TRUCK, $trip, $this->truckSignature($trip));
        }

        $operators = Pump::whereNotNull('operator_id')->whereNull('deleted_at')->pluck('operator_id', 'id');
        if ($operators->isNotEmpty()) {
            $jobs = LiveOrderPumpSchedule::where('status', 'Active')->whereIn('pump_id', $operators->keys())->whereNull('actual_qc_start')
                ->whereDate('schedule_date', '>=', $today)
                ->where(fn ($q) => $q->whereNull('driver_response')->orWhere('driver_response', '!=', 'declined'))->get();
            foreach ($jobs as $job) {
                $written += $this->tell((int) $operators[$job->pump_id], DriverTrips::PUMP, $job, $this->pumpSignature($job));
            }
        }

        return $written + $this->cancelled($today) + $this->qcNeeded();
    }

    /** The driver of a truck that was waiting for the pump is told that the pump is installed and pouring has started. */
    public function pumpReady(\App\Models\LiveOrderSchedule $trip): void
    {
        if (! $trip->driver_id) {
            return;
        }
        $this->write((int) $trip->driver_id, DriverTrips::TRUCK, (int) $trip->getKey(), 'pump_ready', 'Pump installed',
            'Order ' . $trip->order_no . ' · ' . strtolower(DriverTrips::tripName($trip)) . ': the pump is installed. Pouring has started.', ['orderId' => (int) $trip->order_id]);
    }

    /** The technician is told that an order was given to him, or taken off him. */
    public function qcAssignment(int $driverId, \App\Models\LiveOrder $order, bool $assigned): void
    {
        $what = 'Order ' . $order->order_no . ($order->site ? ' · ' . $order->site : '') . ($order->customer ? ' · ' . $order->customer : '');
        $this->write($driverId, 'order', (int) $order->id, 'qc_assigned', $assigned ? 'New order assigned' : 'Order taken off you',
            $assigned ? $what : $what . ' is no longer yours.', ['assigned' => $assigned, 'orderId' => (int) $order->id]);
    }

    /**
     * The QC technicians of a company are told once for each trip and stage: a trip that reached plant QC or the site inspection,
     * and a pump job about to start (its plant QC is the technician's).
     */
    private function qcNeeded(): int
    {
        $written = 0;
        $technicians = Driver::where('user_role', DriverTrips::ROLE_QC)->where('status', 'Active')->whereNotNull('group_company_id')->get()->groupBy('group_company_id');
        $stages = (array) config('driver_app.role_stages.' . DriverTrips::ROLE_QC);
        foreach ($technicians as $companyId => $group) {
            $today = ScheduleClock::operatingDate((int) $companyId);
            $soon = ScheduleClock::now()->addMinutes((int) config('driver_app.qc.notify_before_minutes', 30));
            foreach ([DriverTrips::TRUCK, DriverTrips::PUMP] as $type) {
                $first = 'actual_' . DriverTrips::firstStage($type) . '_start';
                $trips = DriverTrips::modelFor($type)::where('status', 'Active')->where('group_company_id', $companyId)
                    ->where(fn ($q) => $q->where(fn ($q2) => $q2->whereNotNull($first)->whereNull('actual_return_end'))
                        // A pump job not started: about to start today.
                        ->orWhere(fn ($q2) => $type === DriverTrips::PUMP
                            ? $q2->whereNull($first)->whereDate('schedule_date', $today)->where('planned_qc_start', '<=', $soon)
                                ->where(fn ($q3) => $q3->whereNull('driver_response')->orWhere('driver_response', '!=', 'declined'))
                            : $q2->whereRaw('1 = 0')))->get();
                $owners = \App\Models\LiveOrder::whereIn('id', $trips->pluck('order_id')->unique())->pluck('qc_technician_id', 'id');
                foreach ($trips as $trip) {
                    $stage = DriverTrips::currentStage($trip);
                    $due = $stage === DriverTrips::NOT_STARTED ? DriverTrips::firstStage($type) : $stage;
                    if (! in_array($due, $stages, true)) {
                        continue;
                    }
                    $sig = $type . ':' . $trip->getKey() . ':' . $due;
                    foreach ($group as $technician) {
                        // Only the technician the order was given to is told (all of them when assignment is switched off).
                        if (config('driver_app.qc.only_assigned', true) && (int) ($owners[$trip->order_id] ?? 0) !== (int) $technician->id) {
                            continue;
                        }
                        $told = DriverNotification::where('driver_id', $technician->id)->where('trip_type', $type)->where('trip_id', $trip->getKey())
                            ->where('category', 'qc_needed')->get()->contains(fn ($n) => ($n->data['sig'] ?? null) === $sig);
                        if ($told) {
                            continue;
                        }
                        $vehicle = $type === DriverTrips::PUMP ? Pump::find($trip->pump_id)?->pump_name : TransitMixer::find($trip->transit_mixer_id)?->truck_name;
                        $this->write((int) $technician->id, $type, (int) $trip->getKey(), 'qc_needed',
                            $due === 'qc' ? 'Plant QC needed' : 'Site inspection needed',
                            'Order ' . $trip->order_no . ' · ' . strtolower(DriverTrips::tripName($trip)) . ($vehicle ? ' · ' . $vehicle : '') . ($trip->order?->site ? ' · ' . $trip->order->site : ''),
                            ['sig' => $sig, 'stage' => $due]);
                        $written++;
                    }
                }
            }
        }

        return $written;
    }

    /** A trip the driver was told about that is no longer an active, not started trip of his. */
    private function cancelled(string $today): int
    {
        $written = 0;
        $since = ScheduleClock::now()->subDays(self::CANCEL_DAYS);
        $told = DriverNotification::whereIn('category', ['trip_assigned', 'trip_changed'])->where('created_at', '>=', $since->copy()->subHours(4))
            ->whereNotNull('trip_id')->orderBy('id')->get()->groupBy(fn ($n) => $n->driver_id . ':' . $n->trip_type . ':' . $n->trip_id);

        foreach ($told as $notifications) {
            $last = $notifications->last();
            $trip = DriverTrips::modelFor($last->trip_type)::find($last->trip_id);
            $stillMine = $trip && $trip->status === 'Active' && $this->belongsTo($trip, (int) $last->driver_id);
            if ($stillMine) {
                continue;
            }
            $already = DriverNotification::where('driver_id', $last->driver_id)->where('trip_type', $last->trip_type)->where('trip_id', $last->trip_id)
                ->where('category', 'trip_cancelled')->where('id', '>', $last->id)->exists();
            if ($already) {
                continue;
            }
            $started = $trip && $trip->{'actual_' . DriverTrips::firstStage($last->trip_type) . '_start'};
            if ($started) {
                continue;   // it ran: not a cancellation
            }
            $this->write((int) $last->driver_id, $last->trip_type, (int) $last->trip_id, 'trip_cancelled', 'Trip cancelled',
                ($last->data['label'] ?? 'A trip') . ' is no longer on your list.', ['sig' => null]);
            $written++;
        }

        return $written;
    }

    private function belongsTo(Model $trip, int $driverId): bool
    {
        if ($trip instanceof LiveOrderPumpSchedule) {
            return (int) Pump::whereKey($trip->pump_id)->value('operator_id') === $driverId;
        }

        return (int) $trip->driver_id === $driverId;
    }

    private function tell(int $driverId, string $type, Model $trip, string $signature): int
    {
        $last = DriverNotification::where('driver_id', $driverId)->where('trip_type', $type)->where('trip_id', $trip->getKey())
            ->whereIn('category', ['trip_assigned', 'trip_changed', 'trip_cancelled'])->orderByDesc('id')->first();
        $label = DriverTrips::tripName($trip) . ' of order ' . $trip->order_no;

        if (! $last || $last->category === 'trip_cancelled') {
            $this->write($driverId, $type, (int) $trip->getKey(), 'trip_assigned', 'New ' . strtolower(DriverTrips::tripName($trip)) . ' assigned',
                $this->line($trip, $type), ['sig' => $signature, 'label' => $label]);

            return 1;
        }
        if (($last->data['sig'] ?? null) !== $signature) {
            $this->write($driverId, $type, (int) $trip->getKey(), 'trip_changed', DriverTrips::tripName($trip) . ' changed',
                $label . ' changed: ' . $this->line($trip, $type), ['sig' => $signature, 'label' => $label]);

            return 1;
        }

        return 0;
    }

    private function line(Model $trip, string $type): string
    {
        $first = DriverTrips::firstStage($type);
        $start = $trip->{'planned_' . $first . '_start'};
        $vehicle = $type === DriverTrips::PUMP ? Pump::find($trip->pump_id)?->pump_name : TransitMixer::find($trip->transit_mixer_id)?->truck_name;

        return 'Order ' . $trip->order_no . ' · ' . strtolower(DriverTrips::tripName($trip)) . ' · ' . (float) $trip->batching_qty . ' m³'
            . ($start ? ' · ' . Carbon::parse($start)->format('D j M, g:i A') : '') . ($vehicle ? ' · ' . $vehicle : '');
    }

    /** What the driver needs to know about a truck trip: when, on which truck, and that it is his. */
    private function truckSignature(Model $trip): string
    {
        return md5(implode('|', [$trip->planned_loading_start, $trip->transit_mixer_id, $trip->driver_id]));
    }

    private function pumpSignature(Model $trip): string
    {
        return md5(implode('|', [$trip->planned_qc_start, $trip->pump_id]));
    }

    private function write(int $driverId, string $type, int $tripId, string $category, string $title, string $body, array $data): void
    {
        DriverNotification::create([
            'driver_id' => $driverId, 'category' => $category, 'title' => $title, 'body' => mb_substr($body, 0, 1000),
            'trip_type' => $type, 'trip_id' => $tripId, 'data' => $data,
        ]);
        // The phone is told too (nothing happens while no Firebase key is set).
        $this->push->send($driverId, $title, $body, ['category' => $category, 'tripType' => $type, 'tripId' => $tripId]);
    }
}
