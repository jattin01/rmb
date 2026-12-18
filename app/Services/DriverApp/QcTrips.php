<?php

namespace App\Services\DriverApp;

use App\Models\Driver;
use App\Models\LiveOrderPumpSchedule;
use App\Models\LiveOrderSchedule;
use App\Models\LiveTripQcReading;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The trips as the QC technician sees them.
 *
 * The technician is a separate login (drivers.user_role = qc_technician), not a driver and not a pump operator. He has no truck or pump:
 * he works on the trips of the orders Dispatch assigned to him (QcAssignment), truck and pump jobs together, and records only what config('driver_app.role_stages')
 * gives him (plant QC and site inspection). At the inspection he records the slump (mm), the concrete temperature (C), the
 * cubes taken (optional) and remarks (optional); they are kept per trip and stage and shown on the trip.
 *
 * The stage times themselves are saved like every other update (TripStages), so the Live Schedule and the forecast see them.
 */
class QcTrips
{
    public function __construct(private DriverTrips $trips) {}

    /** The active trips of the technician's company of one kind. */
    public function query(Driver $driver, string $type): Builder
    {
        return DriverTrips::modelFor($type)::query()->where('status', 'Active')
            ->when($driver->group_company_id, fn ($q) => $q->where('group_company_id', $driver->group_company_id))
            // Dispatch gives an order to a technician: he sees that order only.
            ->when(config('driver_app.qc.only_assigned', true), fn ($q) => $q->whereIn('order_id', \App\Models\LiveOrder::where('qc_technician_id', $driver->id)->select('id')));
    }

    public function find(Driver $driver, string $type, int $id): ?Model
    {
        return in_array($type, [DriverTrips::TRUCK, DriverTrips::PUMP], true) ? $this->query($driver, $type)->whereKey($id)->first() : null;
    }

    /**
     * Today's trips of the company (and a trip still running from last night), the ones waiting for the technician first.
     * filter: today | needs_me | upcoming | done
     *
     * @return array{filter:string, counts:array, trips:array}
     */
    public function list(Driver $driver, string $filter): array
    {
        $today = DriverTrips::today($driver);
        $rows = collect();
        foreach ([DriverTrips::TRUCK, DriverTrips::PUMP] as $type) {
            $first = DriverTrips::firstStage($type);
            $rows = $rows->merge($this->query($driver, $type)
                ->where(fn ($q) => $q->whereDate('schedule_date', $today)
                    ->orWhere(fn ($q2) => $q2->whereNotNull('actual_' . $first . '_start')->whereNull('actual_return_end')))
                ->orderBy('schedule_date')->orderBy('planned_' . $first . '_start')->limit(200)->get());
        }

        $mine = fn (Model $t) => $this->waitingForMe($driver, $t);
        $done = fn (Model $t) => $this->allMineDone($driver, $t);
        $counts = [
            'today'    => $rows->count(),
            'needs_me' => $rows->filter($mine)->count(),
            'upcoming' => $rows->filter(fn ($t) => ! $mine($t) && ! $done($t))->count(),
            'done'     => $rows->filter($done)->count(),
        ];

        $rows = match ($filter) {
            'needs_me' => $rows->filter($mine),
            'upcoming' => $rows->filter(fn ($t) => ! $mine($t) && ! $done($t)),
            'done'     => $rows->filter($done),
            default    => $rows,
        };

        $list = $rows->sortBy([
            fn ($a, $b) => (int) $mine($b) <=> (int) $mine($a),
            fn ($a, $b) => strcmp((string) $this->plannedStart($a), (string) $this->plannedStart($b)),
        ])->values();

        return [
            'filter' => $filter,
            'counts' => $counts,
            'trips'  => $list->map(fn (Model $t) => $this->trips->summary($t, true) + ['needsMe' => $mine($t), 'mine' => $done($t) ? 'done' : ($mine($t) ? 'now' : 'later')])->all(),
        ];
    }

    private function plannedStart(Model $trip): ?string
    {
        $first = DriverTrips::firstStage(DriverTrips::typeOf($trip));

        return (string) $trip->{'planned_' . $first . '_start'};
    }

    /** The trip is at a stage the technician records (or a pump job not started whose first stage is his). */
    public function waitingForMe(Driver $driver, Model $trip): bool
    {
        $stage = DriverTrips::currentStage($trip);
        if ($stage === DriverTrips::COMPLETED || $trip->driver_response === 'declined' && $stage === DriverTrips::NOT_STARTED) {
            return false;
        }
        if ($stage === DriverTrips::NOT_STARTED) {
            return DriverTrips::typeOf($trip) === DriverTrips::PUMP && DriverTrips::owns($driver, DriverTrips::firstStage(DriverTrips::PUMP));
        }

        return DriverTrips::owns($driver, $stage);
    }

    /** Every stage of the technician on this trip is finished. */
    private function allMineDone(Driver $driver, Model $trip): bool
    {
        foreach ((array) DriverTrips::ownedStages($driver) as $stage) {
            if (in_array($stage, DriverTrips::stagesOf($trip), true) && $trip->{'actual_' . $stage . '_end'} === null) {
                return false;
            }
        }

        return true;
    }

    public function detail(Model $trip, Driver $driver): array
    {
        $type = DriverTrips::typeOf($trip);
        $detail = $this->trips->detail($trip, $driver, true);
        $stage = DriverTrips::currentStage($trip);
        $required = $this->requiredReadings($type, $stage);

        return $detail + ['qc' => [
            // A truck waiting for its pump cannot be passed yet: the technician is expected there, but has nothing to record.
            'canAct'           => $this->waitingForMe($driver, $trip) && ($stage === DriverTrips::NOT_STARTED || \App\Services\Stages\TripStages::pumpHold($trip, $stage) === null),
            'myStages'         => DriverTrips::ownedStages($driver),
            'currentStage'     => $stage,
            'requiredReadings' => $required,
            'readingFields'    => ['slumpMm', 'temperatureC', 'cubes', 'remarks'],
            'truckNo'          => $detail['vehicle']['name'] ?? null,
            // The Optimizer has no delivery note number yet: it comes with the ERP link.
            'dnNumber'         => null,
            'grade'            => $detail['concrete']['mixCode'] ?? null,
            'mixCode'          => $detail['concrete']['mixCode'] ?? null,
            'quantityM3'       => (float) $trip->batching_qty,
        ]];
    }

    /** Slump and temperature are asked at the site inspection of a truck trip. */
    public function requiredReadings(string $type, ?string $stage): array
    {
        return $type === DriverTrips::TRUCK && $stage === config('driver_app.qc.required_at', 'insp') ? ['slumpMm', 'temperatureC'] : [];
    }

    /** The technician starts the first stage of a pump job (plant QC of the pump). @throws DriverAppException */
    public function start(Driver $driver, Model $trip, Carbon $at, ?float $lat, ?float $lng): Model
    {
        return $this->trips->start($driver, $trip, $at, $lat, $lng);
    }

    /**
     * Finish a stage and keep the readings. Readings are checked first, so a refused tap leaves the trip as it was.
     *
     * @param array{slumpMm?:mixed,temperatureC?:mixed,cubes?:mixed,remarks?:mixed} $readings
     * @return array{trip: Model, alreadyDone: bool}
     * @throws DriverAppException
     */
    public function finish(Driver $driver, Model $trip, string $stage, Carbon $at, array $readings, ?float $lat, ?float $lng): array
    {
        $type = DriverTrips::typeOf($trip);
        $this->trips->assertOwns($driver, $stage);
        $clean = $this->checkReadings($type, $stage, $readings);

        $result = $this->trips->finishStage($driver, $trip, $stage, $at, $lat, $lng);

        // Kept once per stage: a repeat of a finished stage (a retry after a lost answer) does not add a second reading.
        if (! $result['alreadyDone'] && $clean) {
            LiveTripQcReading::create($clean + [
                'group_company_id' => $trip->group_company_id, 'trip_type' => $type, 'trip_id' => $trip->getKey(),
                'stage' => $stage, 'driver_id' => $driver->id, 'recorded_at' => $at,
            ]);
        }

        return $result;
    }

    /** @return array<string, mixed>|null the readings to keep, null when none were given @throws DriverAppException */
    private function checkReadings(string $type, string $stage, array $in): ?array
    {
        $errors = [];
        $slump = $this->number($in['slumpMm'] ?? null);
        $temp = $this->number($in['temperatureC'] ?? null);
        $cubes = $in['cubes'] ?? null;
        $remarks = isset($in['remarks']) ? trim((string) $in['remarks']) : '';

        foreach ($this->requiredReadings($type, $stage) as $field) {
            if (($field === 'slumpMm' ? $slump : $temp) === null) {
                $errors[$field] = $field === 'slumpMm' ? 'Enter the slump in mm.' : 'Enter the concrete temperature in °C.';
            }
        }
        if ($slump !== null && ($slump < 0 || $slump > (float) config('driver_app.qc.slump_max_mm', 300))) {
            $errors['slumpMm'] = 'The slump must be between 0 and ' . (int) config('driver_app.qc.slump_max_mm', 300) . ' mm.';
        }
        if ($temp !== null && ($temp < (float) config('driver_app.qc.temperature_min_c', 0) || $temp > (float) config('driver_app.qc.temperature_max_c', 60))) {
            $errors['temperatureC'] = 'The temperature must be between ' . (int) config('driver_app.qc.temperature_min_c', 0) . ' and ' . (int) config('driver_app.qc.temperature_max_c', 60) . ' °C.';
        }
        if ($cubes !== null && $cubes !== '' && (! is_numeric($cubes) || (int) $cubes < 0 || (int) $cubes > 100 || (int) $cubes != $cubes)) {
            $errors['cubes'] = 'The number of cubes must be a whole number from 0 to 100.';
        }
        if (mb_strlen($remarks) > 500) {
            $errors['remarks'] = 'Remarks can be at most 500 characters.';
        }
        if ($errors) {
            throw new DriverAppException('VALIDATION_ERROR', reset($errors), 422, $errors);
        }

        if ($slump === null && $temp === null && ($cubes === null || $cubes === '') && $remarks === '') {
            return null;
        }

        return [
            'slump_mm' => $slump, 'temperature_c' => $temp,
            'cubes' => ($cubes === null || $cubes === '') ? null : (int) $cubes,
            'remarks' => $remarks !== '' ? $remarks : null,
        ];
    }

    private function number(mixed $v): ?float
    {
        return $v === null || $v === '' || ! is_numeric($v) ? ($v === null || $v === '' ? null : -1.0e9) : (float) $v;
    }
}
