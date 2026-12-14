<?php

namespace App\Http\Controllers\DriverApi;

use App\Helpers\ScheduleClock;
use App\Http\Controllers\Controller;
use App\Services\DriverApp\DriverTrips;
use App\Services\DriverApp\PhoneLocation;
use Carbon\Carbon;
use Illuminate\Http\Request;

/**
 *   POST location   {points: [{latitude, longitude, speed?, heading?, accuracy?, recordedAt}]}
 *
 * The app sends GPS every driver_app.location_interval_seconds while a trip is active, queueing points while offline and
 * sending them in one batch (at most driver_app.location_batch_max). Every point is kept; a vehicle without a working GPS
 * unit (Wialon) is also shown at the phone's position (App\Services\DriverApp\PhoneLocation).
 */
class LocationController extends Controller
{
    use Concerns;

    public function __construct(private DriverTrips $trips, private PhoneLocation $phone) {}

    public function store(Request $request)
    {
        return $this->guard(function () use ($request) {
            $max = (int) config('driver_app.location_batch_max', 100);
            $data = $this->check($request, [
                'points'              => ['required', 'array', 'min:1', 'max:' . $max],
                'points.*.latitude'   => ['required', 'numeric', 'between:-90,90'],
                'points.*.longitude'  => ['required', 'numeric', 'between:-180,180'],
                'points.*.speed'      => ['nullable', 'numeric', 'min:0', 'max:100'],
                'points.*.heading'    => ['nullable', 'numeric', 'min:0', 'max:360'],
                'points.*.accuracy'   => ['nullable', 'numeric', 'min:0'],
                'points.*.recordedAt' => ['required', 'date'],
            ]);
            $driver = $this->driver($request);
            $active = $this->trips->activeTrip($driver);

            $now = ScheduleClock::now();
            $points = [];
            foreach ($data['points'] as $p) {
                // The company clock, like every stage time.
                $at = Carbon::parse(Carbon::parse($p['recordedAt'], ScheduleClock::timezone())->setTimezone(ScheduleClock::timezone())->format('Y-m-d H:i:s'));
                if ($at->gt($now->copy()->addMinutes(5)) || $at->lt($now->copy()->subDay())) {
                    continue; // the phone's clock is far off: drop the point
                }
                $points[] = [
                    'latitude'    => $p['latitude'],
                    'longitude'   => $p['longitude'],
                    'speed'       => $p['speed'] ?? null,
                    'heading'     => $p['heading'] ?? null,
                    'accuracy'    => $p['accuracy'] ?? null,
                    'recorded_at' => $at->format('Y-m-d H:i:s'),
                ];
            }

            $this->phone->record($driver, $active, $points);

            return response()->json([
                'accepted'           => count($points),
                'rejected'           => count($data['points']) - count($points),
                // The Optimizer's stages are tapped by the driver (or Dispatch); nothing is closed from the phone's points.
                'autoFinishedStages' => [],
                'currentStage'       => $active ? DriverTrips::currentStage($active) : null,
                'tracking'           => ['active' => (bool) $active, 'intervalSeconds' => config('driver_app.location_interval_seconds')],
            ]);
        });
    }
}
