<?php

namespace App\Http\Controllers\DriverApi;

use App\Http\Controllers\Controller;
use App\Services\DriverApp\DriverAppException;
use App\Services\DriverApp\DriverTrips;
use App\Services\DriverApp\QcTrips;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/**
 * QC technician of the driver app: a separate login from the driver and the pump operator.
 *
 *   GET  qc/trips?filter=today|needs_me|upcoming|done   today's trips of the company, truck and pump jobs, the ones waiting for him first
 *   GET  qc/trips/{type}/{id}                           trip detail: order, truck, DN number, grade, mix code, quantity, stages, readings
 *   POST qc/trips/{type}/{id}/start                     start the plant QC of a pump job
 *   POST qc/trips/{type}/{id}/stage                     {stage: qc|insp, slumpMm?, temperatureC?, cubes?, remarks?, at?, latitude?, longitude?}
 *
 * {type} is truck or pump (the two kinds of trip have their own ids).
 */
class QcController extends Controller
{
    use Concerns;

    private const FILTERS = ['today', 'needs_me', 'upcoming', 'done'];

    public function __construct(private QcTrips $qc, private DriverTrips $trips) {}

    public function index(Request $request)
    {
        return $this->guard(function () use ($request) {
            $this->assertTechnician($request);
            $data = $this->check($request, ['filter' => ['nullable', 'string', 'in:' . implode(',', self::FILTERS)]]);

            return response()->json($this->qc->list($this->driver($request), $data['filter'] ?? 'needs_me'));
        });
    }

    public function show(Request $request, string $type, int $id)
    {
        return $this->withTrip($request, $type, $id, fn (Model $trip) => response()->json([
            'trip' => $this->qc->detail($trip, $this->driver($request)),
        ]));
    }

    public function start(Request $request, string $type, int $id)
    {
        return $this->withTrip($request, $type, $id, function (Model $trip) use ($request) {
            $data = $this->check($request, $this->gpsRules());
            $driver = $this->driver($request);
            $trip = $this->qc->start($driver, $trip, $this->actionTime($request), $this->num($data, 'latitude'), $this->num($data, 'longitude'));

            return response()->json(['trip' => $this->qc->detail($trip, $driver)]);
        });
    }

    public function stage(Request $request, string $type, int $id)
    {
        return $this->withTrip($request, $type, $id, function (Model $trip) use ($request) {
            $data = $this->check($request, ['stage' => ['required', 'string'], 'slumpMm' => ['nullable'], 'temperatureC' => ['nullable'],
                'cubes' => ['nullable'], 'remarks' => ['nullable', 'string']] + $this->gpsRules());
            $driver = $this->driver($request);

            $result = $this->qc->finish($driver, $trip, $data['stage'], $this->actionTime($request),
                array_intersect_key($data, array_flip(['slumpMm', 'temperatureC', 'cubes', 'remarks'])),
                $this->num($data, 'latitude'), $this->num($data, 'longitude'));

            return response()->json(['alreadyDone' => $result['alreadyDone'], 'trip' => $this->qc->detail($result['trip'], $driver)]);
        });
    }

    private function gpsRules(): array
    {
        return [
            'at'        => ['nullable', 'date'],
            'latitude'  => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
        ];
    }

    private function num(array $data, string $key): ?float
    {
        return isset($data[$key]) ? (float) $data[$key] : null;
    }

    /** @throws DriverAppException */
    private function assertTechnician(Request $request): void
    {
        if (! DriverTrips::isQc($this->driver($request))) {
            throw new DriverAppException('NOT_QC_TECHNICIAN', 'This login is not a QC technician. Contact RMB admin.', 403);
        }
    }

    private function withTrip(Request $request, string $type, int $id, callable $fn)
    {
        return $this->guard(function () use ($request, $type, $id, $fn) {
            $this->assertTechnician($request);
            $trip = $this->qc->find($this->driver($request), $type, $id);
            if (! $trip) {
                return $this->error('TRIP_NOT_FOUND', 'This trip is not on your list.', 404);
            }

            return $fn($trip);
        });
    }
}
