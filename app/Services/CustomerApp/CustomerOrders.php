<?php

namespace App\Services\CustomerApp;

use App\Helpers\ConstantHelper;
use App\Helpers\ScheduleClock;
use App\Models\Customer;
use App\Models\Driver;
use App\Models\LiveOrder;
use App\Models\LiveOrderPumpSchedule;
use App\Models\LiveOrderSchedule;
use App\Models\LiveTripQcReading;
use App\Services\Stages\TripForecast;
use App\Services\Stages\TripStages;
use App\Services\Wialon\OrderTracking;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * The orders of a customer as the customer app shows them. The JSON follows the AntFast Cash customer app (orders, order
 * details, live tracking, operations, quality check), built from what the Optimizer knows about the published order: its
 * trips (live_order_schedules), pump jobs, stages, forecast and the truck positions.
 *
 * What the customer never gets: the driver (name, phone), another customer's order, a truck's position outside its trip,
 * prices (the Optimizer has none).
 */
class CustomerOrders
{
    public const SCHEDULED = 'scheduled';
    public const DELIVERING = 'delivering';
    public const COMPLETED = 'completed';
    public const CANCELLED = 'cancelled';

    public function __construct(private OrderTracking $tracking, private TripForecast $forecast) {}

    // ---------------------------------------------------------------- which orders

    public function query(Customer $customer)
    {
        return LiveOrder::query()->where('customer_id', $customer->id)->whereNull('deleted_at');
    }

    public function find(Customer $customer, int $id): ?LiveOrder
    {
        return $this->query($customer)->whereKey($id)->first();
    }

    /** The operating day of the customer's company. */
    public static function today(Customer $customer): string
    {
        return $customer->group_company_id ? ScheduleClock::operatingDate((int) $customer->group_company_id) : ScheduleClock::now()->toDateString();
    }

    /**
     * The orders for a tab: today | upcoming | active | completed | cancelled | all. Returns [orders, cards] for the page.
     *
     * @return array{items: array<int, array>, total: int}
     */
    public function list(Customer $customer, string $tab, ?string $search, int $page, int $pageSize): array
    {
        $today = self::today($customer);
        $query = $this->query($customer)->orderByDesc('delivery_date')->orderByDesc('id');
        if ($search) {
            $query->where(fn ($q) => $q->where('order_no', 'like', '%' . $search . '%')->orWhere('site', 'like', '%' . $search . '%')->orWhere('project', 'like', '%' . $search . '%'));
        }
        match ($tab) {
            'today'    => $query->whereDate('delivery_date', $today),
            'upcoming' => $query->whereDate('delivery_date', '>', $today)->whereDate('delivery_date', '<=', Carbon::parse($today)->addDays((int) config('customer_app.upcoming_days', 30))->toDateString()),
            default    => null,
        };
        // A bounded set: the tabs that need the trips to tell the state are filtered here, not in SQL.
        $orders = $query->limit(400)->get();
        $trips = $this->tripsOf($orders);

        $rows = $orders->map(fn (LiveOrder $o) => [$o, $this->state($o, $trips->get($o->id, collect()))])
            ->filter(fn ($row) => match ($tab) {
                'active'    => $this->isActive($row[0], $row[1], $today),
                'completed' => $row[1] === self::COMPLETED,
                'cancelled' => $row[1] === self::CANCELLED,
                default     => true,
            })->values();

        $slice = $rows->slice(($page - 1) * $pageSize, $pageSize);

        return ['total' => $rows->count(), 'items' => $slice->map(fn ($row) => $this->card($row[0], $row[1], $trips->get($row[0]->id, collect())))->values()->all()];
    }

    /** The orders on the home screen: delivering now, then today's. */
    public function active(Customer $customer): array
    {
        $today = self::today($customer);
        // From yesterday (a delivery that started last night is still on its way) to a week ahead.
        $orders = $this->query($customer)->whereDate('delivery_date', '>=', Carbon::parse($today)->subDay()->toDateString())
            ->whereDate('delivery_date', '<=', Carbon::parse($today)->addDays(7)->toDateString())->orderBy('delivery_date')->limit(50)->get();
        $trips = $this->tripsOf($orders);

        return $orders->map(fn (LiveOrder $o) => [$o, $this->state($o, $trips->get($o->id, collect()))])
            ->filter(fn ($row) => $this->isActive($row[0], $row[1], $today))
            ->sortBy(fn ($row) => $row[1] === self::DELIVERING ? 0 : 1)->values()
            ->map(fn ($row) => $this->card($row[0], $row[1], $trips->get($row[0]->id, collect())))->all();
    }

    /** Delivering: any day. Scheduled: today or later (an order of a past day that never started is not "active"). */
    private function isActive(LiveOrder $order, string $state, string $today): bool
    {
        return $state === self::DELIVERING
            || ($state === self::SCHEDULED && (! $order->delivery_date || Carbon::parse($order->delivery_date)->toDateString() >= $today));
    }

    /** @return Collection<int, Collection<int, LiveOrderSchedule>> the active truck trips by order id */
    private function tripsOf(Collection $orders): Collection
    {
        return $orders->isEmpty() ? collect() : LiveOrderSchedule::whereIn('order_id', $orders->pluck('id'))->where('status', ConstantHelper::ACTIVE)
            ->orderBy('trip')->get()->groupBy('order_id');
    }

    // ---------------------------------------------------------------- state of an order

    /** scheduled | delivering | completed | cancelled */
    public function state(LiveOrder $order, Collection $trips): string
    {
        if ($order->status !== ConstantHelper::ACTIVE) {
            return self::CANCELLED;
        }
        if ($trips->isEmpty()) {
            return self::SCHEDULED;
        }
        if ($trips->every(fn ($t) => $t->actual_pouring_end !== null)) {
            return self::COMPLETED;
        }

        return $trips->contains(fn ($t) => $t->actual_loading_start !== null) ? self::DELIVERING : self::SCHEDULED;
    }

    public function stateLabel(string $state): string
    {
        return (string) config('customer_app.order_status.' . $state, ucfirst($state));
    }

    // ---------------------------------------------------------------- cards

    /** One order in a list: the fields of the Cash customer app's order card. */
    public function card(LiveOrder $order, string $state, Collection $trips): array
    {
        $delivered = (float) $trips->sum(fn ($t) => $t->actual_pouring_end ? (float) $t->batching_qty : 0);

        return [
            'orderId'       => (string) $order->id,
            'orderNo'       => $order->order_no,
            'status'        => $state,
            'statusLabel'   => $this->stateLabel($state),
            'grade'         => $order->mix_code,
            'location'      => $order->site,
            'projectName'   => $order->project,
            'timeSlot'      => $this->slot($order),
            'volume'        => $this->volume((float) $order->quantity),
            'date'          => $order->delivery_date ? Carbon::parse($order->delivery_date)->format('Y-m-d') : null,
            'amount'        => null,
            'delivered'     => max($delivered, (float) $order->delivered_quantity),
            'total'         => (float) $order->quantity,
            'imageUrl'      => null,
            'paymentStatus' => 'not_required',
            'isDraft'       => false,
            'trucks'        => $trips->count(),
            'pump'          => (bool) $order->pump,
        ];
    }

    private function slot(LiveOrder $order): ?string
    {
        if (! $order->planned_start_time) {
            return $order->delivery_date ? Carbon::parse($order->delivery_date)->format('g:i A') : null;
        }
        $start = Carbon::parse($order->planned_start_time)->format('g:i A');

        return $order->planned_end_time ? $start . ' - ' . Carbon::parse($order->planned_end_time)->format('g:i A') : $start;
    }

    private function volume(float $m3): string
    {
        return rtrim(rtrim(number_format($m3, 2, '.', ''), '0'), '.') . ' m³';
    }

    // ---------------------------------------------------------------- detail

    /** Order details: the card, the project, the forecast and where the delivery is. */
    public function detail(LiveOrder $order): array
    {
        $trips = LiveOrderSchedule::where('order_id', $order->id)->where('status', ConstantHelper::ACTIVE)->orderBy('trip')->get();
        $jobs = LiveOrderPumpSchedule::where('order_id', $order->id)->where('status', ConstantHelper::ACTIVE)->orderBy('trip')->get();
        $state = $this->state($order, $trips);
        $forecast = $state === self::CANCELLED ? null : $this->forecastOf($order);

        return $this->card($order, $state, $trips) + [
            'project'          => ['id' => (string) $order->project_id, 'name' => $order->project],
            'siteAccess'       => null,
            'invoice'          => null,
            'invoiceStatus'    => 'notPriced',
            'technicianRequired' => (bool) $order->is_technician_required,
            'nextScreen'       => 'orderDetail',
            'forecast'         => $forecast,
            // Every pump job of the order first (the pump is installed before the trucks pour), then every truck trip.
            // `type` is `pump` or `truck`; the pump has its own seven stages.
            'stages'           => $jobs->concat($trips)->map(fn ($t) => $this->tripSummary($t))->values()->all(),
        ];
    }

    /** The forecast the customer sees: when it should finish, when it will, and whether it is late. */
    private function forecastOf(LiveOrder $order): array
    {
        $f = $this->forecast->forOrder($order);

        return [
            'status'         => $f['status'],                       // not_started | on_time | delayed
            'delayMinutes'   => max(0, (int) $f['delayMinutes']),
            'originalFinish' => $this->iso($f['originalFinish']),
            'forecastFinish' => $this->iso($f['forecastFinish']),
            'message'        => match ($f['status']) {
                'delayed'     => 'The delivery is running about ' . max(0, (int) $f['delayMinutes']) . ' minutes late.',
                'on_time'     => 'The delivery is on time.',
                default       => 'The delivery has not started yet.',
            },
        ];
    }

    // ---------------------------------------------------------------- stages of a trip

    /** The stage a trip is in, for the customer: code, words and how far along (0-100). */
    public function stageOf(Model $trip): array
    {
        $type = TripStages::typeOf($trip);
        $stages = TripStages::stagesOf($trip);
        $first = $stages[0];
        $last = end($stages);

        if ($trip->{"actual_{$last}_end"}) {
            return ['code' => 'completed', 'label' => $type === 'pump' ? 'Pump job complete' : 'Trip complete', 'progress' => 100];
        }
        if (TripStages::waitingForPump($trip)) {
            $done = collect($stages)->filter(fn ($s) => $trip->{"actual_{$s}_end"})->count();

            return ['code' => 'waiting_pump', 'label' => 'Waiting for the pump', 'progress' => (int) round($done / count($stages) * 100)];
        }
        $current = TripStages::current($trip);
        if (! $current) {
            return ['code' => $trip->{"actual_{$first}_start"} ? 'waiting' : 'not_started', 'label' => $trip->{"actual_{$first}_start"} ? 'Next step starting' : 'Not started yet', 'progress' => 0];
        }
        $done = collect($stages)->filter(fn ($s) => $trip->{"actual_{$s}_end"})->count();
        $label = config("customer_app.stages.{$type}.{$current}", $current);
        if ($type === 'truck' && $current === 'cleaning' && TripStages::cleaningPlace($trip) === 'plant') {
            $label = 'Truck cleaning at the plant';
        }

        return ['code' => $type === 'pump' ? 'pump_' . $current : $current, 'label' => $label, 'progress' => (int) round($done / count($stages) * 100)];
    }

    /** A trip with its seven stages and times: done, current or pending. */
    public function tripSummary(Model $trip): array
    {
        $type = TripStages::typeOf($trip);
        $rows = [];
        foreach (TripStages::stagesOf($trip) as $key) {
            $start = $trip->{"actual_{$key}_start"};
            $end = $trip->{"actual_{$key}_end"};
            $rows[] = [
                'key' => $key, 'label' => config("customer_app.stages.{$type}.{$key}", $key),
                'state' => $end ? 'done' : ($start ? 'current' : 'pending'),
                'plannedStart' => $this->iso($trip->{"planned_{$key}_start"}), 'plannedEnd' => $this->iso($trip->{"planned_{$key}_end"}),
                'actualStart' => $this->iso($start), 'actualEnd' => $this->iso($end),
            ];
        }

        return [
            'type' => $type, 'tripNo' => (int) $trip->trip, 'vehicle' => ['number' => (string) ($type === 'pump' ? $trip->pump : $trip->transit_mixer)],
            'quantityM3' => $type === 'truck' ? (float) $trip->batching_qty : null, 'stage' => $this->stageOf($trip), 'stages' => $rows,
        ];
    }

    // ---------------------------------------------------------------- tracking

    /** The live tracking screen: the same fields as the Cash customer app, one row per truck and per pump. */
    public function tracking(LiveOrder $order): array
    {
        $trips = LiveOrderSchedule::where('order_id', $order->id)->where('status', ConstantHelper::ACTIVE)->orderBy('trip')->get();
        $jobs = LiveOrderPumpSchedule::where('order_id', $order->id)->where('status', ConstantHelper::ACTIVE)->orderBy('trip')->get();
        $state = $this->state($order, $trips);
        $site = $order->customer_site;
        $destination = $site && is_numeric($site->latitude) && (float) $site->latitude != 0.0 ? ['latitude' => (float) $site->latitude, 'longitude' => (float) $site->longitude] : null;

        $forecast = $state === self::CANCELLED ? null : $this->forecast->forOrder($order);
        $delays = $forecast ? collect($forecast['trips'])->keyBy('tripId') : collect();
        $positions = $state === self::CANCELLED ? collect() : collect($this->tracking->forOrder($order)['trucks'])->keyBy('tripId');
        $nearKm = (float) config('customer_app.near_site_km', 1.0);

        $trucks = [];
        foreach ($trips as $trip) {
            $p = $positions->get($trip->id);
            $stage = $this->stageOf($trip);
            $visible = $p && in_array($p['state'], ['live', 'not_live'], true) && $p['lat'] !== null && ! $trip->actual_return_end;
            $distance = $visible && $destination ? round($this->km($p['lat'], $p['lng'], $destination['latitude'], $destination['longitude']), 2) : null;
            $arrived = $trip->actual_travel_end !== null;
            $trucks[] = [
                'tripNo' => (int) $trip->trip, 'vehicle' => ['number' => (string) $trip->transit_mixer], 'quantityM3' => (float) $trip->batching_qty,
                'stage' => $stage, 'truckVisible' => $visible,
                'currentLocation' => $visible ? ['latitude' => $p['lat'], 'longitude' => $p['lng'], 'updatedAt' => $this->iso($p['recordedAt'])] : null,
                'estimatedArrival' => $this->arrival($trip, (int) ($delays->get($trip->id)['delayMinutes'] ?? 0)),
                'distanceToSiteKm' => $distance, 'isEstimated' => ! $arrived, 'delivered' => $trip->actual_pouring_end !== null,
                'speedKmh' => $visible ? $p['speedKmh'] : null, 'lastSeenSeconds' => $visible ? $p['ageSeconds'] : null,
                'source' => $visible ? $p['source'] : null,
            ];
        }

        $pumps = $jobs->map(fn ($j) => ['name' => (string) $j->pump, 'stage' => ($this->stageOf($j)['code'] === 'completed' ? 'completed' : (TripStages::current($j) ?? ($j->actual_qc_start ? 'qc' : 'not_started'))),
            'label' => $this->stageOf($j)['label'], 'startedAt' => $this->iso($j->actual_pouring_start), 'installedAt' => $this->iso($j->actual_install_end)])->values()->all();

        $front = $this->frontTruck($trips, collect($trucks));
        $completed = $trips->filter(fn ($t) => $t->actual_pouring_end !== null)->count();
        $active = $trips->filter(fn ($t) => $t->actual_loading_start && ! $t->actual_return_end)->count();
        $deliveredQty = (float) $trips->sum(fn ($t) => $t->actual_pouring_end ? (float) $t->batching_qty : 0);

        return [
            'orderId'        => (string) $order->id,
            'orderNo'        => $order->order_no,
            'deliveryStatus' => match ($state) { self::DELIVERING => 'In Progress', self::COMPLETED => 'Completed', default => 'Scheduled' },
            // The driver is never shown to the customer: only the truck's number.
            'driver'         => null,
            'vehicle'        => $front ? $front['vehicle'] : null,
            'truckVisible'   => collect($trucks)->contains('truckVisible', true),
            'truckHiddenNote' => collect($trucks)->contains('truckVisible', true) ? null : 'The truck is shown on the map while it is on its trip.',
            'currentLocation' => $front['currentLocation'] ?? null,
            'destination'    => $destination,
            'estimatedArrival' => $front['estimatedArrival'] ?? null,
            'mapImageUrl'    => null,
            'isEstimated'    => $front ? $front['isEstimated'] : true,
            'source'         => $front && $front['source'] ? 'gps' : 'schedule',
            'currentStage'   => $front ? $front['stage'] : ['code' => 'not_started', 'label' => 'Not started yet', 'progress' => 0],
            'pouringUntil'   => $forecast ? $this->iso($forecast['forecastFinish']) : null,
            'deliveredQuantity' => max($deliveredQty, (float) $order->delivered_quantity),
            'totalQuantity'  => (float) $order->quantity,
            'trips'          => ['total' => $trips->count(), 'completed' => $completed, 'active' => $active],
            'firstLoadingAt' => $this->iso($trips->min('actual_loading_start')),
            'completedAt'    => $state === self::COMPLETED ? $this->iso($trips->max('actual_pouring_end')) : null,
            'status'         => $state,
            'lastSeenSeconds' => $front['lastSeenSeconds'] ?? null,
            'distanceToSiteKm' => $front['distanceToSiteKm'] ?? null,
            'speedKmh'       => $front['speedKmh'] ?? null,
            // The app polls this screen every `intervalSeconds` while a truck is on its way.
            'tracking'       => ['active' => $active > 0, 'intervalSeconds' => 15],
            'forecast'       => $forecast ? ['status' => $forecast['status'], 'delayMinutes' => max(0, (int) $forecast['delayMinutes']), 'originalFinish' => $this->iso($forecast['originalFinish']), 'forecastFinish' => $this->iso($forecast['forecastFinish'])] : null,
            'pumps'          => $pumps,
            'trucks'         => $trucks,
            'nearSiteKm'     => $nearKm,
        ];
    }

    /** The truck the screen follows: one on its way to the site, else the one furthest along, else the next to load. */
    private function frontTruck(Collection $trips, Collection $trucks): ?array
    {
        $rows = $trucks->values();
        $running = $rows->filter(fn ($r, $i) => $trips[$i]->actual_loading_start && ! $trips[$i]->actual_return_end);
        if ($running->isNotEmpty()) {
            $travelling = $running->first(fn ($r, $i) => TripStages::current($trips[$i]) === 'travel');

            return $travelling ?? $running->sortByDesc(fn ($r) => $r['stage']['progress'])->first();
        }

        return $rows->first(fn ($r) => ! $r['delivered']) ?? $rows->first();
    }

    /** When the truck is at the site: the time it was, else the plan moved by the delay. */
    private function arrival(Model $trip, int $delayMinutes): ?string
    {
        if ($trip->actual_travel_end) {
            return $this->iso($trip->actual_travel_end);
        }
        if (! $trip->planned_travel_end) {
            return null;
        }

        return Carbon::parse($trip->planned_travel_end)->addMinutes(max(0, $delayMinutes))->format('Y-m-d\TH:i:s');
    }

    private function km(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $r = 6371.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return $r * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }

    // ---------------------------------------------------------------- operations

    /** Assigned resources and how far the work on the site is. */
    public function operations(LiveOrder $order): array
    {
        $trips = LiveOrderSchedule::where('order_id', $order->id)->where('status', ConstantHelper::ACTIVE)->orderBy('trip')->get();
        $jobs = LiveOrderPumpSchedule::where('order_id', $order->id)->where('status', ConstantHelper::ACTIVE)->orderBy('trip')->get();
        $state = $this->state($order, $trips);

        $resources = [];
        foreach ($trips as $t) {
            $resources[] = ['id' => 'truck-' . $t->id, 'type' => 'truck', 'label' => 'Truck ' . $t->transit_mixer . ' · trip ' . $t->trip, 'status' => $this->stageOf($t)['label'],
                'sequence' => (int) $t->trip, 'eta' => $this->arrival($t, 0)];
        }
        foreach ($jobs as $j) {
            $resources[] = ['id' => 'pump-' . $j->id, 'type' => 'pump', 'label' => 'Pump ' . $j->pump, 'status' => $this->stageOf($j)['label'],
                'sequence' => (int) $j->trip, 'eta' => $this->iso($j->planned_travel_end)];
        }
        if ($order->qc_technician_id) {
            $inspecting = $trips->contains(fn ($t) => in_array(TripStages::current($t), ['qc', 'insp'], true));
            $resources[] = ['id' => 'technician-' . $order->id, 'type' => 'technician', 'label' => 'QC technician', 'status' => $inspecting ? 'Inspecting' : 'Assigned', 'sequence' => 0, 'eta' => null];
        }

        $arrived = $trips->min('actual_travel_end');
        $poured = $trips->contains(fn ($t) => $t->actual_pouring_start !== null);
        $checkpoint = $state === self::COMPLETED ? 'Delivery complete' : ($poured ? 'Pouring' : ($trips->contains(fn ($t) => $t->actual_insp_start !== null) ? 'Site inspection' : ($arrived ? 'Truck at site' : 'Not at site yet')));

        return [
            'orderId' => (string) $order->id,
            'deliveryStatus' => match ($state) { self::DELIVERING => 'In Progress', self::COMPLETED => 'Completed', default => 'Scheduled' },
            'siteProgress' => ['checkpoint' => $checkpoint, 'startedAt' => $this->iso($arrived), 'completedAt' => $state === self::COMPLETED ? $this->iso($trips->max('actual_pouring_end')) : null],
            'resources' => $resources, 'imageUrl' => null, 'isEstimated' => $state !== self::COMPLETED, 'source' => 'schedule', 'status' => $state,
        ];
    }

    // ---------------------------------------------------------------- quality check

    /** What the QC technician recorded on this order: slump, temperature, cubes, remarks at plant QC and the site inspection. */
    public function qualityCheck(LiveOrder $order): array
    {
        $trips = LiveOrderSchedule::where('order_id', $order->id)->where('status', ConstantHelper::ACTIVE)->get()->keyBy('id');
        $jobs = LiveOrderPumpSchedule::where('order_id', $order->id)->where('status', ConstantHelper::ACTIVE)->get()->keyBy('id');

        $readings = LiveTripQcReading::where(fn ($q) => $q->where(fn ($q2) => $q2->where('trip_type', 'truck')->whereIn('trip_id', $trips->keys()))
            ->orWhere(fn ($q2) => $q2->where('trip_type', 'pump')->whereIn('trip_id', $jobs->keys())))->orderBy('recorded_at')->orderBy('id')->get();

        $checkpoints = $readings->map(function (LiveTripQcReading $r) use ($trips, $jobs) {
            $trip = $r->trip_type === 'pump' ? $jobs->get($r->trip_id) : $trips->get($r->trip_id);
            $parts = array_filter([
                $r->slump_mm !== null ? 'Slump ' . rtrim(rtrim(number_format($r->slump_mm, 1, '.', ''), '0'), '.') . ' mm' : null,
                $r->temperature_c !== null ? rtrim(rtrim(number_format($r->temperature_c, 1, '.', ''), '0'), '.') . ' °C' : null,
                $r->cubes !== null ? $r->cubes . ' cube' . ($r->cubes == 1 ? '' : 's') . ' taken' : null,
                $r->remarks,
            ]);

            return [
                'name' => ($r->stage === 'qc' ? 'Plant quality check' : 'Site inspection') . ($trip ? ' · ' . ($r->trip_type === 'pump' ? 'pump job ' : 'trip ') . $trip->trip : ''),
                'status' => 'verified', 'checkedAt' => $this->iso($r->recorded_at), 'note' => implode(' · ', $parts) ?: null,
            ];
        })->values()->all();

        $by = $readings->pluck('driver_id')->filter()->unique()->map(fn ($id) => trim((string) Driver::whereKey($id)->value('name')))->filter()->implode(', ');

        return ['orderId' => (string) $order->id, 'status' => $checkpoints ? 'verified' : 'pending', 'checkpoints' => $checkpoints, 'checkedBy' => $by ?: null];
    }

    // ---------------------------------------------------------------- helpers

    public function iso($value): ?string
    {
        return $value ? Carbon::parse($value)->format('Y-m-d\TH:i:s') : null;
    }
}
