<?php

namespace App\Services\Stages;

use App\Helpers\ScheduleClock;
use App\Models\CompanyLocation;
use App\Models\CustomerProjectSite;
use App\Models\LiveOrderSchedule;
use App\Models\LiveTripStageEvent;
use App\Models\LiveVehiclePosition;
use App\Models\WialonSetting;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Closes the stages of a live truck trip from the truck's Wialon positions and the saved places.
 *
 *   loading / Plant QC, now outside the plant (and was inside)  -> left the plant: Plant QC ends, On the way starts
 *   on the way, now inside the site                               -> arrived at site: Site QC (inspection) starts
 *   cleaning, now away from the site (and was inside)            -> left the site: Return starts
 *   return, now inside the plant                                  -> back at the plant: the trip is finished
 *
 * "Now" = the last `points` positions all agree. "Left" also needs an earlier position inside the place, so a
 * trip that starts away from the plant is not closed at once. Inspection and pouring are never closed by GPS.
 *
 * The plant is the live order's company location and the site is its project site; each has its own radius
 * (radius_m) or, when empty, the company's default (Settings > GPS (Wialon)) or the config default.
 * Dispatch can still record any stage by hand: the first update of a stage stays (TripStages).
 */
class StageDetector
{
    public function __construct(private TripStages $stages) {}

    /** @return string[] the stages this call finished */
    public function check(LiveOrderSchedule $trip, Model $vehicle, WialonSetting $settings): array
    {
        try {
            return $this->run($trip, $vehicle, $settings);
        } catch (\Throwable $e) {
            Log::warning('[STAGES] check failed', ['trip' => $trip->id, 'error' => $e->getMessage()]);

            return [];
        }
    }

    private function run(LiveOrderSchedule $trip, Model $vehicle, WialonSetting $settings): array
    {
        $stage = TripStages::current($trip);
        if (! $stage || in_array($stage, ['insp', 'pouring'], true)) {
            return [];
        }
        $need = max(1, (int) config('wialon.stages.points', 2));
        $since = Carbon::parse($trip->planned_loading_start)->subMinutes((int) config('wialon.follow_lead_minutes', 120));
        $positions = $this->positions($vehicle, $since);
        $last = $positions->take($need)->reverse()->values();
        if ($last->count() < $need) {
            return [];
        }

        $order = $trip->order;
        $plant = $this->place($order?->company_location, $settings->plant_radius_m ?: config('wialon.stages.plant_radius_m'));
        $site = $this->place($order?->customer_site, $settings->site_radius_m ?: config('wialon.stages.site_radius_m'));

        $inside = fn ($p, ?array $place, float $factor = 1.0) => $place && self::metres((float) $p->latitude, (float) $p->longitude, $place['lat'], $place['lng']) <= $place['radius'] * $factor;
        $all = fn (callable $test) => $last->every($test);
        $wasInside = fn (?array $place) => $positions->contains(fn ($p) => $inside($p, $place));
        $at = Carbon::parse($last->first()->recorded_at);
        $lp = $last->last();
        [$lat, $lng] = [(float) $lp->latitude, (float) $lp->longitude];
        $closed = [];

        if (in_array($stage, ['loading', 'qc'], true)) {
            if ($plant && $all(fn ($p) => ! $inside($p, $plant)) && $wasInside($plant)) {
                // Left the plant while still loading: loading and Plant QC both end at the moment it left (no minute in between).
                foreach ($stage === 'loading' ? ['loading', 'qc'] : ['qc'] as $s) {
                    if ($this->stages->finish($trip, $s, $at, LiveTripStageEvent::GPS, $lat, $lng, 'Left the plant', $s === 'loading' && $stage === 'loading' ? 0 : 1)) {
                        $closed[] = $s;
                    }
                }
            }
        } elseif ($stage === 'travel') {
            if ($site && $all(fn ($p) => $inside($p, $site))) {
                if ($this->stages->finish($trip, 'travel', $at, LiveTripStageEvent::GPS, $lat, $lng, 'Arrived at site')) {
                    $closed[] = 'travel';
                }
            }
        } elseif ($stage === 'cleaning' && TripStages::cleaningPlace($trip) === 'site') {
            if ($site && $all(fn ($p) => ! $inside($p, $site, 1.5)) && $wasInside($site)) {
                if ($this->stages->finish($trip, 'cleaning', $at, LiveTripStageEvent::GPS, $lat, $lng, 'Left the site')) {
                    $closed[] = 'cleaning';
                }
            }
        } elseif ($stage === 'return') {
            if ($plant && $all(fn ($p) => $inside($p, $plant))) {
                if ($this->stages->finish($trip, 'return', $at, LiveTripStageEvent::GPS, $lat, $lng, 'Back at the plant')) {
                    $closed[] = 'return';
                }
            }
        }

        return $closed;
    }

    /** Newest first. */
    private function positions(Model $vehicle, Carbon $since): Collection
    {
        return LiveVehiclePosition::where('vehicle_type', 'mixer')->where('vehicle_id', $vehicle->getKey())->where('recorded_at', '>=', $since)
            ->orderByDesc('recorded_at')->limit(500)->get(['latitude', 'longitude', 'recorded_at']);
    }

    /** @return array{lat: float, lng: float, radius: float}|null */
    private function place(?Model $place, $defaultRadius): ?array
    {
        if (! $place || $place->latitude === null || $place->latitude === '' || $place->longitude === null || $place->longitude === '') {
            return null;
        }

        return ['lat' => (float) $place->latitude, 'lng' => (float) $place->longitude, 'radius' => (float) ($place->radius_m ?: $defaultRadius)];
    }

    /** Distance in metres between two points. */
    public static function metres(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $r = 6371000;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return 2 * $r * asin(min(1, sqrt($a)));
    }
}
