<?php

namespace App\Services\DriverApp;

use App\Helpers\ScheduleClock;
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

        return $written + $this->cancelled($today);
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
