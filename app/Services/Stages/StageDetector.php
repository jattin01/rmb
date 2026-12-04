<?php

namespace App\Services\Stages;

use App\Helpers\ConstantHelper;
use App\Models\LiveOrder;
use App\Models\LiveOrderPumpSchedule;
use App\Models\LiveOrderSchedule;
use App\Models\LiveTripStageEvent;
use App\Models\LiveVehiclePosition;
use App\Models\Pump;
use App\Models\WialonSetting;
use App\Models\WialonUnit;
use App\Services\Wialon\VehicleSync;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Changes the stages of a live trip from the vehicle's Wialon positions and the saved places.
 *
 * Truck:
 *   not started, inside the plant, not before its planned start (minus a margin)   -> loading starts
 *   loading / Plant QC, now outside the plant (and was inside)                     -> left the plant: Plant QC ends, On the way starts
 *   on the way, now inside the site                                                 -> arrived at site: Site QC (inspection) starts
 *   Site QC, at its pump (within 15 m, standing, for a minute; the pump has a GPS unit) -> pouring starts
 *   pouring, away from its pump (and was at it)                                     -> pouring ends, cleaning starts
 *   cleaning at the site, now away from the site (and was inside)                   -> left the site: Return starts
 *   return, now inside the plant                                                    -> back at the plant
 * Pump (its own GPS unit): on the way and now inside the site -> arrived; cleaning and now away from the site -> left.
 *
 * "Now" = the last `points` positions all agree. "Left" also needs an earlier position inside the place, so a
 * trip that starts away from the plant is not closed at once. A pump without a GPS unit, or a delivery without a
 * pump, is never changed by GPS: Dispatch records it.
 *
 * The plant is the live order's company location and the site is its project site; each has its own radius
 * (radius_m) or, when empty, the company's default (Settings > GPS (Wialon)) or the config default.
 * Dispatch can still record any stage by hand: the first update of a stage stays (TripStages).
 * Only actual times are written; a planned time is never touched.
 */
class StageDetector
{
    public function __construct(private TripStages $stages) {}

    /** @return string[] the stages this call finished or started */
    public function check(Model $trip, Model $vehicle, WialonSetting $settings): array
    {
        try {
            return $trip instanceof LiveOrderPumpSchedule ? $this->pumpJob($trip, $vehicle, $settings) : $this->truck($trip, $vehicle, $settings);
        } catch (\Throwable $e) {
            Log::warning('[STAGES] check failed', ['trip' => $trip->id, 'error' => $e->getMessage()]);

            return [];
        }
    }

    // ------------------------------------------------------------------ truck

    private function truck(LiveOrderSchedule $trip, Model $vehicle, WialonSetting $settings): array
    {
        $stage = TripStages::current($trip);
        if ($stage === null && ! $trip->actual_loading_start) {
            return $this->startLoading($trip, $vehicle, $settings);
        }
        if (! $stage) {
            return [];
        }

        $need = $this->points();
        $positions = $this->positions('mixer', $vehicle, Carbon::parse($trip->planned_loading_start)->subMinutes((int) config('wialon.follow_lead_minutes', 120)));
        $last = $positions->take($need)->reverse()->values();
        if ($last->count() < $need) {
            return [];
        }

        $order = LiveOrder::find($trip->order_id);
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
        } elseif ($stage === 'insp') {
            $closed = $this->pourStart($trip, $positions, $site, $settings);
        } elseif ($stage === 'pouring') {
            $closed = $this->pourEnd($trip, $positions);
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

    /** A truck that has not started: it is at its plant (not long before its planned start) and no earlier trip of the truck is still open. */
    private function startLoading(LiveOrderSchedule $trip, Model $vehicle, WialonSetting $settings): array
    {
        $early = max(0, (int) config('wialon.stages.loading_early_minutes', 15));
        $earliest = Carbon::parse($trip->planned_loading_start)->subMinutes($early);
        $need = $this->points();
        $positions = $this->positions('mixer', $vehicle, $earliest->copy()->subMinutes(30));
        $last = $positions->take($need)->reverse()->values();
        if ($last->count() < $need) {
            return [];
        }
        $order = LiveOrder::find($trip->order_id);
        $plant = $this->place($order?->company_location, $settings->plant_radius_m ?: config('wialon.stages.plant_radius_m'));
        if (! $plant || ! $last->every(fn ($p) => self::metres((float) $p->latitude, (float) $p->longitude, $plant['lat'], $plant['lng']) <= $plant['radius'])) {
            return [];
        }
        $at = Carbon::parse($last->first()->recorded_at)->max($earliest);
        if ($at->gt(Carbon::parse($last->last()->recorded_at))) {
            return [];   // too early: the truck is waiting at the plant before its time
        }
        if ($this->hasOpenTrip($trip)) {
            return [];
        }

        return $this->stages->start($trip, $at, LiveTripStageEvent::GPS, 'Arrived at the plant') ? ['loading:start'] : [];
    }

    /** Another trip of the same truck that has started and is not finished (cleaning at the plant counts as not finished). */
    private function hasOpenTrip(LiveOrderSchedule $trip): bool
    {
        $key = VehicleSync::nameKey((string) $trip->transit_mixer);
        if ($key === '') {
            return false;
        }

        return LiveOrderSchedule::where('group_company_id', $trip->group_company_id)->where('status', ConstantHelper::ACTIVE)->where('id', '!=', $trip->id)
            ->whereNotNull('actual_loading_start')->where('actual_loading_start', '>=', Carbon::parse($trip->planned_loading_start)->subHours(12))
            ->where(function ($q) {
                $q->whereNull('actual_return_end')->orWhere(fn ($p) => $p->where('cleaning_place', 'plant')->whereNull('actual_cleaning_end'));
            })->get()->contains(fn ($o) => VehicleSync::nameKey((string) $o->transit_mixer) === $key);
    }

    // --------------------------------------------------------------- pouring

    /** Site QC ends and pouring starts: the truck stands at its pump (15 m, 0 km/h) for a continuous minute. */
    private function pourStart(LiveOrderSchedule $trip, Collection $positions, ?array $site, WialonSetting $settings): array
    {
        $pump = $this->pumpPosition($trip);
        if (! $pump || ! $site) {
            return [];
        }
        $radius = (float) config('wialon.stages.pump_radius_m', 15);
        $hold = (int) config('wialon.stages.pump_hold_seconds', 60);
        $run = [];
        foreach ($positions as $p) {   // newest first: the positions that are still at the pump and standing
            $near = self::metres((float) $p->latitude, (float) $p->longitude, $pump['lat'], $pump['lng']) <= $radius
                && self::metres((float) $p->latitude, (float) $p->longitude, $site['lat'], $site['lng']) <= $site['radius']
                && (float) $p->speed_kmh < 1;
            if (! $near) {
                break;
            }
            $run[] = $p;
        }
        if (count($run) < 2) {
            return [];
        }
        $since = Carbon::parse(end($run)->recorded_at);
        if (Carbon::parse($run[0]->recorded_at)->diffInSeconds($since) < $hold) {
            return [];
        }

        return $this->stages->finish($trip, 'insp', $since, LiveTripStageEvent::GPS, (float) $run[0]->latitude, (float) $run[0]->longitude, 'At the pump') ? ['insp'] : [];
    }

    /** Pouring ends: the truck is away from its pump (it was at it since pouring started). */
    private function pourEnd(LiveOrderSchedule $trip, Collection $positions): array
    {
        $pump = $this->pumpPosition($trip);
        if (! $pump) {
            return [];
        }
        $radius = (float) config('wialon.stages.pump_radius_m', 15);
        $exit = (float) config('wialon.stages.pump_exit_m', 30);
        $need = $this->points();
        $last = $positions->take($need)->reverse()->values();
        if ($last->count() < $need) {
            return [];
        }
        $d = fn ($p) => self::metres((float) $p->latitude, (float) $p->longitude, $pump['lat'], $pump['lng']);
        $since = Carbon::parse($trip->actual_pouring_start);
        $wasAtPump = $positions->contains(fn ($p) => Carbon::parse($p->recorded_at)->gte($since->copy()->subMinutes(2)) && $d($p) <= $radius);
        if (! $wasAtPump || ! $last->every(fn ($p) => $d($p) > $exit)) {
            return [];
        }
        $lp = $last->last();

        return $this->stages->finish($trip, 'pouring', Carbon::parse($last->first()->recorded_at), LiveTripStageEvent::GPS, (float) $lp->latitude, (float) $lp->longitude, 'Left the pump') ? ['pouring'] : [];
    }

    /** The latest position of the pump this trip pours with: the order's pump job, linked to a Wialon unit. Null: Dispatch records it. */
    private function pumpPosition(LiveOrderSchedule $trip): ?array
    {
        $job = LiveOrderPumpSchedule::where('order_id', $trip->order_id)->where('status', ConstantHelper::ACTIVE)->orderBy('trip')->first();
        if (! $job) {
            return null;
        }
        $pump = $job->pump_id ? Pump::withoutGlobalScopes()->find($job->pump_id)
            : VehicleSync::uniqueByNameKey(Pump::withoutGlobalScopes()->where('group_company_id', $trip->group_company_id)->whereNull('deleted_at')->get(), 'pump_name')->get(VehicleSync::nameKey((string) $job->pump));
        if (! $pump || ! WialonUnit::forCompany((int) $trip->group_company_id)->whereNull('removed_at')->where('vehicle_type', 'pump')->where('vehicle_id', $pump->id)->exists()) {
            return null;
        }
        $p = LiveVehiclePosition::where('vehicle_type', 'pump')->where('vehicle_id', $pump->id)->where('recorded_at', '>=', Carbon::parse($trip->planned_loading_start)->subHours(12))
            ->orderByDesc('recorded_at')->first();

        return $p ? ['lat' => (float) $p->latitude, 'lng' => (float) $p->longitude] : null;
    }

    // ------------------------------------------------------------------ pump

    /** A pump job with its own GPS unit: it arrived at the site; it left the site. */
    private function pumpJob(LiveOrderPumpSchedule $job, Model $vehicle, WialonSetting $settings): array
    {
        $stage = TripStages::current($job);
        if (! in_array($stage, ['travel', 'cleaning'], true)) {
            return [];
        }
        $need = $this->points();
        $positions = $this->positions('pump', $vehicle, Carbon::parse($job->planned_qc_start)->subMinutes((int) config('wialon.follow_lead_minutes', 120)));
        $last = $positions->take($need)->reverse()->values();
        if ($last->count() < $need) {
            return [];
        }
        $order = LiveOrder::find($job->order_id);
        $site = $this->place($order?->customer_site, $settings->site_radius_m ?: config('wialon.stages.site_radius_m'));
        if (! $site) {
            return [];
        }
        $inside = fn ($p, float $factor = 1.0) => self::metres((float) $p->latitude, (float) $p->longitude, $site['lat'], $site['lng']) <= $site['radius'] * $factor;
        $at = Carbon::parse($last->first()->recorded_at);
        $lp = $last->last();

        if ($stage === 'travel' && $last->every(fn ($p) => $inside($p))) {
            return $this->stages->finish($job, 'travel', $at, LiveTripStageEvent::GPS, (float) $lp->latitude, (float) $lp->longitude, 'Pump arrived at site') ? ['travel'] : [];
        }
        if ($stage === 'cleaning' && $last->every(fn ($p) => ! $inside($p, 1.5)) && $positions->contains(fn ($p) => $inside($p))) {
            return $this->stages->finish($job, 'cleaning', $at, LiveTripStageEvent::GPS, (float) $lp->latitude, (float) $lp->longitude, 'Pump left the site') ? ['cleaning'] : [];
        }

        return [];
    }

    // --------------------------------------------------------------- helpers

    private function points(): int
    {
        return max(1, (int) config('wialon.stages.points', 2));
    }

    /** Newest first. */
    private function positions(string $kind, Model $vehicle, Carbon $since): Collection
    {
        return LiveVehiclePosition::where('vehicle_type', $kind)->where('vehicle_id', $vehicle->getKey())->where('recorded_at', '>=', $since)
            ->orderByDesc('recorded_at')->limit(500)->get(['latitude', 'longitude', 'speed_kmh', 'recorded_at']);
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
