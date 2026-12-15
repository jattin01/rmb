<?php

namespace App\Http\Controllers\DriverApi;

use App\Http\Controllers\Controller;
use App\Models\DriverNotification;
use App\Services\DriverApp\DriverAccount;
use App\Services\DriverApp\DriverTrips;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/**
 *   GET  home                          header, active trip, next trip, today's counts
 *   GET  trips?filter=today|upcoming|active|completed|done|all&date=YYYY-MM-DD
 *   GET  trips/history?filter=&from=&to=&page=   (no filter = completed)
 *   GET  trips/{id}                    full detail incl. stages and next action
 *   POST trips/{id}/accept
 *   POST trips/{id}/decline            {reason}
 *   POST trips/{id}/start              {at?, latitude?, longitude?}
 *   POST trips/{id}/stage              {stage, at?, latitude?, longitude?}
 *
 * Which table a trip id refers to follows the selected vehicle: truck -> live_order_schedules, pump -> live_order_pump_schedules.
 */
class TripController extends Controller
{
    use Concerns;

    /** Tab names the app may send; "done"/"history" = completed, "all" = every trip. */
    private const FILTERS = ['today', 'upcoming', 'active', 'completed', 'done', 'history', 'all'];

    public function __construct(
        private DriverTrips $trips,
        private DriverAccount $account,
    ) {}

    public function home(Request $request)
    {
        $driver = $this->driver($request);
        // With no vehicle yet the trips are still found by the driver (or the pumps he operates), so he sees what was
        // assigned; nextStep says what to do.
        $type = DriverTrips::typeFor($driver);
        $today = DriverTrips::today($driver);
        $first = DriverTrips::firstStage($type);
        $vehicles = $this->account->vehicles($driver);

        $todayTrips = $this->trips->query($driver)->whereDate('schedule_date', $today)->get();
        $active = $this->trips->activeTrip($driver);

        $next = DriverTrips::whereNotStarted($this->trips->query($driver), $type)
            ->where(fn ($q) => $q->whereNull('driver_response')->orWhere('driver_response', '!=', 'declined'))
            ->whereDate('schedule_date', '>=', $today)
            ->orderBy('schedule_date')->orderBy('planned_' . $first . '_start')->first();

        $completed = $todayTrips->filter(fn ($t) => $t->actual_return_end !== null);

        return response()->json([
            'driver'     => $this->account->profile($driver),
            'vehicle'    => collect($vehicles)->first(fn ($v) => $v['isSelected']),
            'nextStep'   => DriverTrips::isQc($driver) ? 'qc_home' : ($driver->active_vehicle_id ? 'home' : ($vehicles ? 'select_vehicle' : 'no_vehicle')),
            'activeTrip' => $active && $driver->active_vehicle_id ? $this->trips->detail($active, $driver) : null,
            'nextTrip'   => $next ? $this->trips->summary($next) : null,
            'today'      => [
                'date'          => $today,
                'totalTrips'    => $todayTrips->count(),
                'completed'     => $completed->count(),
                'remaining'     => $todayTrips->count() - $completed->count(),
                'deliveredM3'   => (float) $completed->sum('batching_qty'),
                'awaitingReply' => $todayTrips->filter(fn ($t) => $t->driver_response === null && DriverTrips::currentStage($t) === DriverTrips::NOT_STARTED)->count(),
            ],
            'unreadNotifications' => DriverNotification::where('driver_id', $driver->id)->whereNull('read_at')->count(),
            'openIssues'          => 0,
            // The app keeps its GPS on while this is true.
            'tracking' => [
                'active'          => (bool) $active,
                'intervalSeconds' => config('driver_app.location_interval_seconds'),
            ],
        ]);
    }

    private static function normaliseFilter(?string $filter, string $default): string
    {
        $filter = strtolower(trim((string) $filter));

        return match ($filter) {
            '' => $default,
            'done', 'history', 'past' => 'completed',
            default => $filter,
        };
    }

    /** One definition of every tab, shared by the lists and the badge counts, so a badge never promises trips its list does not show. */
    private function applyFilter($query, string $filter, string $type, string $today)
    {
        return match ($filter) {
            // Today's trips (any state), and one still running from last night.
            'today' => $query->where(fn ($q) => $q->whereDate('schedule_date', $today)
                ->orWhere(fn ($q2) => DriverTrips::whereStarted($q2, $type)->whereNull('actual_return_end'))),
            // Not started yet, today or the next days.
            'upcoming' => DriverTrips::whereNotStarted($query, $type)
                ->whereDate('schedule_date', '>=', $today)
                ->whereDate('schedule_date', '<=', Carbon::parse($today)->addDays((int) config('driver_app.upcoming_days', 14))->toDateString()),
            'active' => DriverTrips::whereStarted($query, $type)->whereNull('actual_return_end'),
            'completed' => $query->whereNotNull('actual_return_end'),
            default => $query, // all
        };
    }

    /** The numbers on the tabs. */
    private function tabCounts($driver, string $type, string $today): array
    {
        $out = [];
        foreach (['today', 'upcoming', 'active', 'completed'] as $tab) {
            $out[$tab] = $this->applyFilter($this->trips->query($driver), $tab, $type, $today)->count();
        }

        return $out;
    }

    public function index(Request $request)
    {
        return $this->guard(function () use ($request) {
            $data = $this->check($request, [
                'filter' => ['nullable', 'string', 'in:' . implode(',', self::FILTERS)],
                'date'   => ['nullable', 'date_format:Y-m-d'],
            ]);
            $driver = $this->driver($request);
            $type = DriverTrips::typeFor($driver);
            $first = DriverTrips::firstStage($type);
            $today = DriverTrips::today($driver);
            $filter = self::normaliseFilter($data['filter'] ?? null, 'today');
            $query = $this->trips->query($driver);

            if (! empty($data['date'])) {
                $query->whereDate('schedule_date', $data['date']);
            } else {
                $this->applyFilter($query, $filter, $type, $today);
            }

            $list = $filter === 'completed' && empty($data['date'])
                ? $query->orderByDesc('actual_return_end')->limit(100)->get()
                : $query->orderBy('schedule_date')->orderBy('planned_' . $first . '_start')->limit(100)->get();

            return response()->json([
                'filter' => $filter,
                'counts' => $this->tabCounts($driver, $type, $today),
                'trips'  => $list->map(fn ($t) => $this->trips->summary($t))->values(),
            ]);
        });
    }

    /**
     * Trip history. Without a filter: the completed trips. With filter=today|upcoming|active|completed|done|all it pages
     * that tab, so a tabbed history screen can use this one endpoint.
     */
    public function history(Request $request)
    {
        return $this->guard(function () use ($request) {
            $data = $this->check($request, [
                'filter'  => ['nullable', 'string', 'in:' . implode(',', self::FILTERS)],
                'from'    => ['nullable', 'date_format:Y-m-d'],
                'to'      => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
                'page'    => ['nullable', 'integer', 'min:1'],
                'perPage' => ['nullable', 'integer', 'min:1', 'max:50'],
            ]);
            $driver = $this->driver($request);
            $type = DriverTrips::typeFor($driver);
            $first = DriverTrips::firstStage($type);
            $today = DriverTrips::today($driver);
            $filter = self::normaliseFilter($data['filter'] ?? null, 'completed');

            $query = $this->applyFilter($this->trips->query($driver), $filter, $type, $today)
                ->when($data['from'] ?? null, fn ($q, $v) => $q->whereDate('schedule_date', '>=', $v))
                ->when($data['to'] ?? null, fn ($q, $v) => $q->whereDate('schedule_date', '<=', $v));

            $totals = (clone $query)->reorder()->selectRaw('COUNT(*) AS trips, COALESCE(SUM(CASE WHEN actual_return_end IS NOT NULL THEN batching_qty ELSE 0 END), 0) AS m3')->first();
            if ($filter === 'completed') {
                $query->orderByDesc('actual_return_end');
            } elseif ($filter === 'all') {
                $query->orderByDesc('schedule_date')->orderByDesc('planned_' . $first . '_start');
            } else {
                $query->orderBy('schedule_date')->orderBy('planned_' . $first . '_start');
            }
            $page = $query->paginate($data['perPage'] ?? 20, ['*'], 'page', $data['page'] ?? 1);

            return response()->json([
                'filter' => $filter,
                'counts' => $this->tabCounts($driver, $type, $today),
                'totals' => ['trips' => (int) $totals->trips, 'deliveredM3' => (float) $totals->m3],
                'trips'  => collect($page->items())->map(fn ($t) => $this->trips->summary($t) + [
                    'completedAt' => $t->actual_return_end ? Carbon::parse($t->actual_return_end)->format('Y-m-d\TH:i:s') : null,
                ])->values(),
                'page'   => ['current' => $page->currentPage(), 'last' => $page->lastPage(), 'total' => $page->total(), 'perPage' => $page->perPage()],
            ]);
        });
    }

    public function show(Request $request, int $id)
    {
        return $this->withTrip($request, $id, fn (Model $trip) => response()->json([
            'trip' => $this->trips->detail($trip, $this->driver($request)),
        ]));
    }

    public function accept(Request $request, int $id)
    {
        return $this->withTrip($request, $id, function (Model $trip) use ($request) {
            $driver = $this->driver($request);
            $this->trips->assertOnVehicle($driver, $trip);
            $trip = $this->trips->respond($driver, $trip, true, null, $this->actionTime($request));

            return response()->json(['trip' => $this->trips->detail($trip, $driver)]);
        });
    }

    public function decline(Request $request, int $id)
    {
        return $this->withTrip($request, $id, function (Model $trip) use ($request) {
            $data = $this->check($request, ['reason' => ['required', 'string', 'max:500']],
                ['reason.required' => 'Tell dispatch why you cannot take this trip.']);
            $driver = $this->driver($request);
            $this->trips->assertOnVehicle($driver, $trip);
            $trip = $this->trips->respond($driver, $trip, false, $data['reason'], $this->actionTime($request));

            return response()->json([
                'trip'     => $this->trips->detail($trip, $driver),
                // The Optimizer does not hand the trip over by itself: Dispatch is told and gives it to another truck.
                'handover' => ['kind' => 'unassigned', 'driverName' => null, 'truckName' => null,
                    'message' => 'Dispatch has been told and will give this trip to another truck.'],
            ]);
        });
    }

    public function start(Request $request, int $id)
    {
        return $this->withTrip($request, $id, function (Model $trip) use ($request) {
            $data = $this->check($request, $this->gpsRules());
            $driver = $this->driver($request);
            // A trip on another of the driver's vehicles and nothing running: switch to it instead of refusing.
            $type = DriverTrips::typeOf($trip);
            $column = $type === DriverTrips::PUMP ? 'pump_id' : 'transit_mixer_id';
            if ((int) $trip->{$column} !== (int) $driver->active_vehicle_id || $driver->active_vehicle_type !== $type) {
                try {
                    $driver = $this->account->selectVehicle($driver, $type, (int) $trip->{$column});
                } catch (\App\Services\DriverApp\DriverAppException) {
                    // assertOnVehicle in start() explains what to do
                }
            }
            $trip = $this->trips->start($driver, $trip, $this->actionTime($request), isset($data['latitude']) ? (float) $data['latitude'] : null, isset($data['longitude']) ? (float) $data['longitude'] : null);

            return response()->json([
                'trip'     => $this->trips->detail($trip, $driver),
                'tracking' => ['active' => true, 'intervalSeconds' => config('driver_app.location_interval_seconds')],
            ]);
        });
    }

    public function stage(Request $request, int $id)
    {
        return $this->withTrip($request, $id, function (Model $trip) use ($request) {
            $data = $this->check($request, ['stage' => ['required', 'string']] + $this->gpsRules());
            $driver = $this->driver($request);

            $result = $this->trips->finishStage($driver, $trip, $data['stage'], $this->actionTime($request),
                isset($data['latitude']) ? (float) $data['latitude'] : null, isset($data['longitude']) ? (float) $data['longitude'] : null);
            $trip = $result['trip'];
            $completed = DriverTrips::currentStage($trip) === DriverTrips::COMPLETED;

            return response()->json([
                'alreadyDone' => $result['alreadyDone'],
                'trip'        => $this->trips->detail($trip, $driver),
                'tracking'    => ['active' => ! $completed, 'intervalSeconds' => config('driver_app.location_interval_seconds')],
            ]);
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

    /** The trip of the driver (by the selected vehicle's table), or TRIP_NOT_FOUND. */
    private function withTrip(Request $request, int $id, callable $fn)
    {
        return $this->guard(function () use ($request, $id, $fn) {
            $trip = $this->trips->find($this->driver($request), $id);
            if (! $trip) {
                return $this->error('TRIP_NOT_FOUND', 'This trip is not on your list.', 404);
            }

            return $fn($trip);
        });
    }
}
