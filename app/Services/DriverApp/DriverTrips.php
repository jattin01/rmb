<?php

namespace App\Services\DriverApp;

use App\Helpers\ScheduleClock;
use App\Models\BatchingPlant;
use App\Models\CompanyLocation;
use App\Models\CustomerProjectSite;
use App\Models\Driver;
use App\Models\LiveOrderPumpSchedule;
use App\Models\LiveOrderSchedule;
use App\Models\LiveTripStageEvent;
use App\Services\Stages\ForecastNotifier;
use App\Models\Pump;
use App\Models\StructuralReference;
use App\Models\TransitMixer;
use App\Services\Stages\TripStages;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The trips of a driver as the driver app shows them: the same JSON as the AntFast Cash order app, built from the trips
 * the Optimizer scheduled (live_order_schedules for a truck, live_order_pump_schedules for a pump).
 *
 * The app is told by the server what its big button does (`nextAction`), so the order of the stages is never in the app.
 * The Optimizer has no cash on delivery, signature or plant confirmation: those parts of the JSON are there, switched off.
 */
class DriverTrips
{
    public function __construct(private TripStages $stages) {}

    public const TRUCK = 'truck';
    public const PUMP = 'pump';

    public const ROLE_QC = 'qc_technician';

    public const NOT_STARTED = 'not_started';
    public const COMPLETED = 'completed';
    /** A truck that ended its site inspection while the pump of its order is not installed: pouring has not started. */
    public const WAITING_FOR_PUMP = 'waiting_for_pump';

    public static function modelFor(string $type): string
    {
        return $type === self::PUMP ? LiveOrderPumpSchedule::class : LiveOrderSchedule::class;
    }

    public static function typeOf(Model $trip): string
    {
        return $trip instanceof LiveOrderPumpSchedule ? self::PUMP : self::TRUCK;
    }

    /** The stages of a trip, in the order the Optimizer runs them (cleaning at the plant comes after the return). */
    public static function stagesOf(Model $trip): array
    {
        return TripStages::stagesOf($trip);
    }

    /** The first stage of a vehicle type: a truck starts with loading, a pump with its preparation (qc). */
    public static function firstStage(string $type): string
    {
        return $type === self::PUMP ? TripStages::PUMP_STAGES[0] : TripStages::STAGES[0];
    }

    // ---------------------------------------------------------------- which trips

    /**
     * Truck: the trips given to the driver, and the trips of the selected truck that have no driver yet.
     * Pump:  the jobs of the selected pump and of every pump the operator operates.
     */
    public function query(Driver $driver): Builder
    {
        $type = self::typeFor($driver);
        $query = self::modelFor($type)::query()->where('status', 'Active');

        if ($type === self::PUMP) {
            $ids = self::operatedPumpIds($driver);
            if ($driver->active_vehicle_id && $driver->active_vehicle_type === self::PUMP) {
                $ids[] = (int) $driver->active_vehicle_id;
            }

            return $query->whereIn('pump_id', array_values(array_unique($ids)) ?: [0]);
        }

        return $query->where(function ($q) use ($driver) {
            $q->where('driver_id', $driver->id)
                ->orWhere(fn ($q2) => $q2->whereNull('driver_id')->where('transit_mixer_id', $driver->active_vehicle_id ?: 0));
        });
    }

    public function find(Driver $driver, int $id): ?Model
    {
        return $this->query($driver)->whereKey($id)->first();
    }

    // ---------------------------------------------------------------- roles

    /** driver | operator | qc_technician */
    public static function role(Driver $driver): string
    {
        return $driver->user_role ?: \App\Helpers\ConstantHelper::DRIVER_SUB_TYPE_TRUCK;
    }

    public static function isQc(Driver $driver): bool
    {
        return self::role($driver) === self::ROLE_QC;
    }

    /** The stages the login may record, or null for all (truck driver, pump operator). */
    public static function ownedStages(Driver $driver): ?array
    {
        return config('driver_app.role_stages.' . self::role($driver));
    }

    /**
     * Whether the login records this stage. Pass the trip to apply the QC technician of its order: a truck driver does not close
     * plant QC or the site inspection of an order that has a technician (driver_app.qc.driver_waits_stages).
     */
    public static function owns(Driver $driver, string $stage, ?Model $trip = null): bool
    {
        $owned = self::ownedStages($driver);
        if ($owned !== null) {
            return in_array($stage, $owned, true);
        }
        if ($trip && self::typeOf($trip) === self::TRUCK && in_array($stage, (array) config('driver_app.qc.driver_waits_stages', []), true)
            && $trip->order?->qc_technician_id) {
            return false;
        }

        return true;
    }

    /** Who records a stage, for "Waiting for ...": the first other login that owns it, else Dispatch. */
    public static function whoOwns(string $stage, Driver $not): string
    {
        foreach ((array) config('driver_app.role_stages') as $role => $stages) {
            if ($role !== self::role($not) && in_array($stage, $stages, true)) {
                return $role;
            }
        }

        return 'dispatch';
    }

    /** The selected vehicle's type; with none selected: pump for an operator (role "operator" or no mixer), else truck. */
    public static function typeFor(Driver $driver): string
    {
        if ($driver->active_vehicle_type) {
            return $driver->active_vehicle_type;
        }
        if ($driver->user_role === \App\Helpers\ConstantHelper::DRIVER_SUB_TYPE_PUMP) {
            return self::PUMP;
        }

        return self::operatedPumpIds($driver) && ! app(DriverAccount::class)->hasTruck($driver) ? self::PUMP : self::TRUCK;
    }

    /** @return int[] */
    public static function operatedPumpIds(Driver $driver): array
    {
        return Pump::where('operator_id', $driver->id)->whereNull('deleted_at')->pluck('id')->map(fn ($v) => (int) $v)->all();
    }

    /** The operating day of the driver's company (a night shift still belongs to the day it started). */
    public static function today(Driver $driver): string
    {
        return $driver->group_company_id ? ScheduleClock::operatingDate((int) $driver->group_company_id) : ScheduleClock::now()->toDateString();
    }

    // ---------------------------------------------------------------- stage state

    /** The stage the trip is in: its key, NOT_STARTED or COMPLETED. */
    public static function currentStage(Model $trip): string
    {
        $stages = self::stagesOf($trip);
        if (! $trip->{'actual_' . $stages[0] . '_start'}) {
            return self::NOT_STARTED;
        }
        if (TripStages::waitingForPump($trip)) {
            return self::WAITING_FOR_PUMP;
        }
        foreach ($stages as $stage) {
            if ($trip->{'actual_' . $stage . '_end'} === null) {
                return $stage;
            }
        }

        return self::COMPLETED;
    }

    /** not_started | in_progress | completed | declined */
    public static function status(Model $trip): string
    {
        $stage = self::currentStage($trip);
        if ($stage === self::COMPLETED) {
            return 'completed';
        }
        if ($stage === self::NOT_STARTED) {
            return $trip->driver_response === 'declined' ? 'declined' : 'not_started';
        }

        return 'in_progress';
    }

    /** A trip of the driver that is running (started, not back yet). */
    public function activeTrip(Driver $driver, ?int $exceptId = null): ?Model
    {
        $type = self::typeFor($driver);
        $first = 'actual_' . self::firstStage($type) . '_start';

        return $this->query($driver)->whereNotNull($first)->whereNull('actual_return_end')
            ->when($exceptId, fn ($q) => $q->whereKeyNot($exceptId))->orderBy('id')->first();
    }

    /** Trips not started yet. */
    public static function whereNotStarted($query, string $type)
    {
        return $query->whereNull('actual_' . self::firstStage($type) . '_start');
    }

    public static function whereStarted($query, string $type)
    {
        return $query->whereNotNull('actual_' . self::firstStage($type) . '_start');
    }

    // ---------------------------------------------------------------- JSON

    public function summary(Model $trip, bool $full = false): array
    {
        $type = self::typeOf($trip);
        $order = $trip->order;
        $stage = self::currentStage($trip);
        $revealed = $full || $this->siteRevealed($trip);
        $site = $order && $revealed ? CustomerProjectSite::find($order->site_id) : null;
        $showMix = $full || (bool) config('driver_app.show_mix_and_customer');
        $first = self::firstStage($type);

        return [
            'id'           => $trip->getKey(),
            'type'         => $type,
            'tripNo'       => (int) $trip->trip,
            'orderNo'      => $trip->order_no,
            'scheduleDate' => $trip->schedule_date ? substr((string) $trip->schedule_date, 0, 10) : null,
            'status'       => self::status($trip),
            'response'     => $trip->driver_response,
            'currentStage' => $this->stagePayload($type, $stage, $trip),
            'quantityM3'   => (float) $trip->batching_qty,
            // The site, the customer and the mix come once loading is done (a pump job: at once).
            'mixCode'      => $revealed && $showMix ? $trip->mix_code : null,
            'customerName' => $revealed && $showMix ? $order?->customer : null,
            'siteName'     => $revealed ? ($site?->name ?? $order?->site) : null,
            'pickupName'   => $type === self::TRUCK ? $this->plantName($trip) : null,
            'plannedStart'         => $this->time($trip->{'planned_' . $first . '_start'}),
            'plannedArrivalAtSite' => $this->time($trip->planned_travel_end),
            'plannedPourStart'     => $this->time($trip->planned_pouring_start),
            // The Optimizer has no cash on delivery: nothing to collect.
            'cashToCollect'        => null,
        ];
    }

    /** Everything the trip detail / active trip screen needs. */
    public function detail(Model $trip, Driver $driver, bool $full = false): array
    {
        $type = self::typeOf($trip);
        $order = $trip->order;
        // The QC technician sees the site, mix and customer from the start: the inspection is his job.
        $revealed = $full || $this->siteRevealed($trip);
        $site = $order && $revealed ? CustomerProjectSite::find($order->site_id) : null;
        $stage = self::currentStage($trip);
        $sources = $this->stageSources($trip);
        $showMix = $full || (bool) config('driver_app.show_mix_and_customer');
        $returnTo = $stage === self::COMPLETED ? null : $this->returnTo($trip);

        $readings = \App\Models\LiveTripQcReading::where('trip_type', $type)->where('trip_id', $trip->getKey())->orderBy('id')->get()->keyBy('stage');
        $stages = [];
        foreach (self::stagesOf($trip) as $key) {
            [$label, $action] = $this->stageTexts($type, $key, $trip, $returnTo);
            $actualStart = $trip->{'actual_' . $key . '_start'};
            $actualEnd = $trip->{'actual_' . $key . '_end'};
            $stages[] = [
                'key'            => $key,
                'label'          => $label,
                'actionLabel'    => $action,
                'state'          => $actualEnd ? 'done' : ($actualStart ? 'current' : 'pending'),
                'plannedStart'   => $this->time($trip->{'planned_' . $key . '_start'}),
                'plannedEnd'     => $this->time($trip->{'planned_' . $key . '_end'}),
                'plannedMinutes' => $trip->{'planned_' . $key . '_time'} !== null ? (int) $trip->{'planned_' . $key . '_time'} : null,
                'actualStart'    => $this->time($actualStart),
                'actualEnd'      => $this->time($actualEnd),
                'confirmedBy'    => $actualEnd ? ($sources[$key] ?? 'driver') : null,
                'ownedByMe'      => self::owns($driver, $key, $trip),
                'readings'       => isset($readings[$key]) ? self::readingPayload($readings[$key]) : null,
            ];
        }

        $toPlant = $type === self::TRUCK && $stage === self::NOT_STARTED && $trip->driver_response !== 'declined';

        return $this->summary($trip, $full) + [
            'vehicle'      => $this->vehiclePayload($trip),
            'pickup'       => $type === self::TRUCK ? $this->plantPayload($trip) : null,
            'returnTo'     => $returnTo,
            // The Optimizer's truck trip starts with loading at the plant: there is no "driving to the plant" stage.
            'goingToPlant' => false,
            'startedAt'    => null,
            'siteRevealed' => $revealed,
            'site'         => $revealed ? [
                'name'         => $site?->name ?? $order?->site,
                'address'      => $site?->address,
                'latitude'     => $site?->latitude !== null ? (float) $site->latitude : null,
                'longitude'    => $site?->longitude !== null ? (float) $site->longitude : null,
                'contactName'  => null,
                'contactPhone' => null,
            ] : null,
            'customer'     => $revealed && $showMix ? ['name' => $order?->customer, 'project' => $order?->project] : null,
            'concrete'     => [
                'mixCode'             => $revealed && $showMix ? $trip->mix_code : null,
                'quantityThisTripM3'  => (float) $trip->batching_qty,
                'orderQuantityM3'     => $order ? (float) $order->quantity : null,
                'deliveredSoFarM3'    => $order ? (float) $order->delivered_quantity : null,
                'temperature'         => null,
                'structuralReference' => $revealed && $order?->structural_reference_id ? StructuralReference::whereKey($order->structural_reference_id)->value('name') : null,
                'pump'                => $trip->pump ?: null,
            ],
            'instructions' => null,
            'stages'       => $stages,
            'nextAction'   => $this->nextAction($type, $stage, $trip, $driver),
            // Plant confirmation, cash on delivery and delivery signature do not exist in the Optimizer.
            'plant'        => $type === self::TRUCK ? ['loaded' => null, 'qc' => null, 'failedQc' => []] : null,
            'payment'      => $type === self::TRUCK ? [
                'method' => 'prepaid', 'status' => 'not_required', 'currency' => 'AED',
                'label' => 'Nothing to collect', 'allowedNow' => false,
            ] : null,
            'decline'      => $trip->driver_response === 'declined'
                ? ['reason' => $trip->driver_decline_reason, 'at' => $this->time($trip->driver_responded_at)] : null,
            'handedOver'   => null,
            'pod'          => $type === self::TRUCK ? [
                'required' => false, 'allowedNow' => false, 'submitted' => false,
                'deliveryNoteNo' => null, 'receiverName' => null, 'deliveredQtyM3' => null, 'signedAt' => null,
            ] : null,
            'isOnMyVehicle' => $this->isOnVehicle($driver, $trip),
            // The map: to the plant before loading, to the site on the way, back to the plant on the return.
            'showMap'      => $toPlant || in_array($stage, ['travel', 'return'], true),
            'mapTarget'    => $toPlant ? 'pickup' : ($stage === 'travel' ? 'site' : ($stage === 'return' ? 'returnTo' : null)),
        ];
    }

    /**
     * The big button, plus when it can be tapped. The Optimizer lets the driver tap at any time (the times are the
     * dispatcher's to check, and a late or early truck must still be able to report), so it is always enabled while there is
     * something to do.
     *
     *   kind  start | finish_stage | none
     */
    private function nextAction(string $type, string $stage, Model $trip, ?Driver $driver = null): array
    {
        if ($stage === self::COMPLETED) {
            $a = ['kind' => 'none', 'label' => 'Trip completed'];
        } elseif ($stage === self::NOT_STARTED) {
            if ($trip->driver_response === 'declined') {
                $a = ['kind' => 'none', 'label' => 'Declined'];
            } else {
                $a = ['kind' => 'start', 'label' => 'Start trip', 'stage' => self::firstStage($type)];
                if ($type === self::TRUCK) {
                    $p = $this->plantPayload($trip);
                    $reachBy = $trip->planned_loading_start ? Carbon::parse($trip->planned_loading_start) : null;
                    $a += [
                        'hint'        => 'Reach ' . ($p['name'] ?? 'the plant') . ($reachBy ? ' by ' . $reachBy->format('g:i A') : '') . ' for loading',
                        'reachBy'     => $reachBy?->format('Y-m-d\TH:i:s'),
                        'destination' => ['name' => $p['name'], 'latitude' => $p['latitude'], 'longitude' => $p['longitude']],
                    ];
                }
            }
        } elseif ($stage === self::WAITING_FOR_PUMP) {
            $a = ['kind' => 'none', 'label' => 'Waiting for the pump to be installed', 'stage' => $stage];
        } elseif ($stage === 'pouring' && TripStages::pumpAwaitsTruck($trip)) {
            $a = ['kind' => 'none', 'label' => 'Waiting for the trucks to finish pouring', 'stage' => $stage];
        } else {
            $label = $this->stageTexts($type, $stage, $trip, null)[1];
            $a = ['kind' => 'finish_stage', 'label' => $label, 'stage' => $stage];
        }

        $now = ScheduleClock::now();
        $enabled = $a['kind'] !== 'none';

        // A stage another login records (the QC technician): no button, the app shows who it waits for.
        $waitingFor = $stage === self::WAITING_FOR_PUMP ? 'pump' : null;
        if ($stage === 'pouring' && ! $enabled && $a['kind'] === 'none' && TripStages::pumpAwaitsTruck($trip)) {
            $waitingFor = 'truck';
        }
        if ($driver && $enabled) {
            $due = $a['stage'] ?? $stage;
            if (! self::owns($driver, $due, $trip)) {
                $waitingFor = self::whoOwns($due, $driver);
                $a = ['kind' => 'none', 'label' => 'Waiting for ' . (config('driver_app.role_labels.' . $waitingFor) ?? 'Dispatch'), 'stage' => $due];
                $enabled = false;
            }
        }

        return $a + [
            'enabledAt'           => null,
            'enabled'             => $enabled,
            'secondsUntilEnabled' => $enabled ? 0 : null,
            'enabledInLabel'      => null,
            'waitingFor'          => $waitingFor,
            'serverNow'           => $now->format('Y-m-d\TH:i:s'),
        ];
    }


    // ---------------------------------------------------------------- what the driver does

    /** The trip must be on the vehicle the driver has selected. @throws DriverAppException */
    public function assertOnVehicle(Driver $driver, Model $trip): void
    {
        // The QC technician works on the trips of the company, not on a vehicle of his own.
        if (self::isQc($driver)) {
            return;
        }
        if (! $this->isOnVehicle($driver, $trip)) {
            throw new DriverAppException('VEHICLE_MISMATCH',
                'This trip is for another ' . self::typeOf($trip) . '. Select it first (vehicles/select).', 409);
        }
    }

    /**
     * Accept or decline a trip that has not started. A decline tells Dispatch (the bell of the header); the Optimizer's
     * schedule is not changed: Dispatch gives the trip to another truck.
     *
     * @throws DriverAppException
     */
    public function respond(Driver $driver, Model $trip, bool $accept, ?string $reason, Carbon $at): Model
    {
        if (self::currentStage($trip) !== self::NOT_STARTED) {
            throw new DriverAppException('TRIP_ALREADY_STARTED', 'This trip has already started.', 409);
        }
        $trip->forceFill([
            'driver_response'       => $accept ? 'accepted' : 'declined',
            'driver_responded_at'   => $at,
            'driver_decline_reason' => $accept ? null : mb_substr((string) $reason, 0, 500),
        ])->save();

        if (! $accept && ($order = $trip->order)) {
            try {
                app(ForecastNotifier::class)->declined($order, self::tripName($trip), trim((string) $driver->name), (string) $reason, (int) $trip->getKey(), self::typeOf($trip));
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $trip->fresh();
    }

    /**
     * Start the trip: a truck starts loading, a pump starts its preparation. Starting is also accepting. The Optimizer lets the
     * driver start at any time (the dispatcher checks the times); a vehicle runs one trip at a time.
     *
     * @throws DriverAppException
     */
    public function start(Driver $driver, Model $trip, Carbon $at, ?float $lat = null, ?float $lng = null): Model
    {
        if ($trip->driver_response === 'declined' && self::currentStage($trip) === self::NOT_STARTED) {
            throw new DriverAppException('TRIP_DECLINED', 'You declined this trip.', 409);
        }
        $this->assertOnVehicle($driver, $trip);
        $this->assertOwns($driver, self::firstStage(self::typeOf($trip)), $trip);
        if ($running = $this->activeTrip($driver, (int) $trip->getKey())) {
            throw new DriverAppException('ANOTHER_TRIP_ACTIVE',
                'Finish ' . strtolower(self::tripName($running)) . ' of order ' . $running->order_no . ' first.', 409, ['activeTripId' => $running->getKey()]);
        }

        if (self::currentStage($trip) === self::NOT_STARTED) {
            $this->stages->start($trip, $at, LiveTripStageEvent::DRIVER, null, $lat, $lng);
            if ($trip->driver_response === null) {
                $trip->forceFill(['driver_response' => 'accepted', 'driver_responded_at' => $at])->save();
            }
        }

        return $trip->fresh();
    }

    /**
     * The driver taps the button of the current stage. Only the current stage can be finished; the same stage again is
     * answered with alreadyDone. The stage is saved on the trip like every other update (Dispatch, GPS): the Live Schedule and
     * the forecast read it from there.
     *
     * @return array{trip: Model, alreadyDone: bool}
     * @throws DriverAppException
     */
    public function finishStage(Driver $driver, Model $trip, string $stage, Carbon $at, ?float $lat = null, ?float $lng = null): array
    {
        $stages = self::stagesOf($trip);
        if (! in_array($stage, $stages, true)) {
            throw new DriverAppException('VALIDATION_ERROR', 'Unknown stage.', 422, ['stage' => 'Unknown stage. Allowed: ' . implode(', ', $stages) . '.']);
        }
        $this->assertOnVehicle($driver, $trip);
        $this->assertOwns($driver, $stage, $trip);

        $current = self::currentStage($trip);
        if ($trip->{'actual_' . $stage . '_end'} !== null) {
            return ['trip' => $trip, 'alreadyDone' => true];
        }
        if ($current === self::NOT_STARTED) {
            throw new DriverAppException($trip->driver_response === 'declined' ? 'TRIP_DECLINED' : 'TRIP_NOT_STARTED',
                $trip->driver_response === 'declined' ? 'You declined this trip.' : 'Start the trip first.', 409);
        }
        if ($current === self::WAITING_FOR_PUMP) {
            throw new DriverAppException('WAITING_FOR_PUMP', TripStages::PUMP_HOLD_MESSAGE, 409, ['stage' => $stage]);
        }
        if ($current === $stage && $stage === 'pouring' && TripStages::pumpAwaitsTruck($trip)) {
            throw new DriverAppException('WAITING_FOR_TRUCK', TripStages::TRUCK_HOLD_MESSAGE, 409, ['stage' => $stage]);
        }
        if ($current !== $stage) {
            $label = $this->stageTexts(self::typeOf($trip), $current, $trip, null)[0];
            throw new DriverAppException('STAGE_MISMATCH', 'This trip is at "' . $label . '". Refresh the trip.', 409, ['currentStage' => $current]);
        }

        $this->stages->finish($trip, $stage, $at, LiveTripStageEvent::DRIVER, $lat, $lng);

        return ['trip' => $trip->fresh(), 'alreadyDone' => false];
    }

    /** What the QC technician recorded at a stage. */
    public static function readingPayload(\App\Models\LiveTripQcReading $r): array
    {
        return [
            'slumpMm'       => $r->slump_mm,
            'temperatureC'  => $r->temperature_c,
            'cubes'         => $r->cubes,
            'remarks'       => $r->remarks,
            'recordedAt'    => $r->recorded_at ? $r->recorded_at->format('Y-m-d\TH:i:s') : null,
            'recordedBy'    => $r->driver_id ? trim((string) Driver::whereKey($r->driver_id)->value('name')) : null,
        ];
    }

    /** @throws DriverAppException */
    public function assertOwns(Driver $driver, string $stage, ?Model $trip = null): void
    {
        if (! self::owns($driver, $stage, $trip)) {
            $who = config('driver_app.role_labels.' . self::whoOwns($stage, $driver)) ?? 'Dispatch';
            throw new DriverAppException('STAGE_NOT_YOURS', 'This step is recorded by ' . $who . '.', 403, ['stage' => $stage]);
        }
    }

    /** "Trip 2" for a truck trip, "Pump job 1" for a pump job (they are numbered separately). */
    public static function tripName(Model $trip): string
    {
        return (self::typeOf($trip) === self::PUMP ? 'Pump job ' : 'Trip ') . (int) $trip->trip;
    }

    // ---------------------------------------------------------------- pieces

    /** [label, action text] of a stage for this vehicle type; a trip cleaned at the plant says so. */
    private function stageTexts(string $type, string $key, Model $trip, ?array $returnTo): array
    {
        if ($key === self::WAITING_FOR_PUMP) {
            return ['Waiting for the pump', 'Waiting'];
        }
        [$label, $action] = config("driver_app.stages.{$type}.{$key}") ?? [$key, $key];

        if ($type === self::TRUCK && TripStages::cleaningPlace($trip) === 'plant') {
            if ($key === 'cleaning') {
                [$label, $action] = ['Cleaning at plant', 'Cleaning done'];
            } elseif ($key === 'return') {
                [$label, $action] = ['Returning to plant', 'Back at plant'];
            }
        }
        if ($key === 'return' && $returnTo && ($returnTo['name'] ?? null)) {
            $label = 'Returning to ' . $returnTo['name'];
        }

        return [$label, $action];
    }

    private function stagePayload(string $type, string $stage, Model $trip): array
    {
        return [
            'key'   => $stage,
            'label' => match ($stage) {
                self::NOT_STARTED => 'Not started',
                self::COMPLETED   => 'Completed',
                self::WAITING_FOR_PUMP => 'Waiting for the pump',
                default           => $this->stageTexts($type, $stage, $trip, null)[0],
            },
        ];
    }

    /** Who closed each stage: driver | gps | admin | auto (the first applied update of the stage). */
    private function stageSources(Model $trip): array
    {
        return LiveTripStageEvent::where('trip_type', self::typeOf($trip))->where('trip_id', $trip->getKey())
            ->where('kind', 'end')->where('applied', true)->orderBy('id')->get(['stage', 'source'])
            ->unique('stage')->mapWithKeys(fn ($e) => [$e->stage => in_array($e->source, ['gps', 'admin', 'auto', 'driver'], true) ? $e->source : 'driver'])->all();
    }

    /** A truck shows the site only once it is loaded, so a driver does not get the destination early; a pump job: at once. */
    public function siteRevealed(Model $trip): bool
    {
        return self::typeOf($trip) === self::PUMP || $trip->actual_loading_end !== null;
    }

    private function isOnVehicle(Driver $driver, Model $trip): bool
    {
        $type = self::typeOf($trip);
        $column = $type === self::PUMP ? 'pump_id' : 'transit_mixer_id';

        return $driver->active_vehicle_type === $type && (int) $trip->{$column} === (int) $driver->active_vehicle_id;
    }

    private function vehiclePayload(Model $trip): ?array
    {
        if (self::typeOf($trip) === self::PUMP) {
            $pump = Pump::whereNull('deleted_at')->find($trip->pump_id);

            return $pump ? ['type' => self::PUMP, 'id' => $pump->id, 'name' => $pump->pump_name, 'capacity' => $pump->pump_capacity] : null;
        }
        $tm = TransitMixer::find($trip->transit_mixer_id);

        return $tm ? ['type' => self::TRUCK, 'id' => $tm->id, 'name' => $tm->truck_name, 'registrationNo' => $tm->registration_no, 'capacity' => $tm->truck_capacity] : null;
    }

    private function plantName(Model $trip): ?string
    {
        return $trip->batching_plant_id
            ? (BatchingPlant::find($trip->batching_plant_id)?->plant_name ?? $trip->batching_plant)
            : $trip->batching_plant;
    }

    /** The plant the truck loads at, with the coordinates of its location for navigation. */
    public function plantPayload(Model $trip): array
    {
        $plant = $trip->batching_plant_id ? BatchingPlant::find($trip->batching_plant_id) : null;
        $locationId = $plant?->company_location_id ?? $trip->order?->company_location_id;
        $location = $locationId ? CompanyLocation::find($locationId) : null;

        return [
            'plantId'   => $plant?->id,
            'name'      => $plant?->plant_name ?? $trip->batching_plant,
            'location'  => $location?->site_name ?: $location?->location,
            'address'   => $location?->address,
            'phone'     => $location?->phone,
            'latitude'  => $location?->latitude !== null ? (float) $location->latitude : null,
            'longitude' => $location?->longitude !== null ? (float) $location->longitude : null,
        ];
    }

    /**
     * Where the vehicle goes after this trip: a truck to the plant of its next trip (else this trip's plant); a pump back to
     * its yard (the Optimizer has no yard, so the pump has no point to navigate to).
     */
    public function returnTo(Model $trip): array
    {
        $type = self::typeOf($trip);
        if ($type === self::PUMP) {
            return ['kind' => 'yard', 'name' => null, 'address' => null, 'latitude' => null, 'longitude' => null, 'nextTripId' => null, 'nextOrderNo' => null];
        }

        $next = $trip->transit_mixer_id ? LiveOrderSchedule::where('transit_mixer_id', $trip->transit_mixer_id)->where('status', 'Active')
            ->whereKeyNot($trip->getKey())->whereNull('actual_loading_start')
            ->where(fn ($q) => $q->whereNull('driver_response')->orWhere('driver_response', '!=', 'declined'))
            ->when($trip->planned_loading_start, fn ($q) => $q->where('planned_loading_start', '>=', $trip->planned_loading_start))
            ->orderBy('planned_loading_start')->first() : null;
        $p = $this->plantPayload($next ?? $trip);

        return ['kind' => 'plant', 'name' => $p['name'], 'address' => $p['address'], 'latitude' => $p['latitude'], 'longitude' => $p['longitude'],
            'nextTripId' => $next ? (int) $next->getKey() : null, 'nextOrderNo' => $next?->order_no];
    }

    private function time($value): ?string
    {
        return $value ? Carbon::parse($value)->format('Y-m-d\TH:i:s') : null;
    }
}
