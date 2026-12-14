<?php

namespace App\Services\Wialon;

use App\Helpers\ConstantHelper;
use App\Helpers\ScheduleClock;
use App\Models\LiveOrder;
use App\Models\LiveOrderSchedule;
use App\Models\LiveTripStageEvent;
use App\Services\Stages\TripStages;
use App\Models\TransitMixer;
use App\Models\WialonSetting;
use App\Models\WialonUnit;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Order-wise tracking for the admin screens, straight from the database (no Firebase needed):
 * for every truck on a live order, its current trip, stage, and the Wialon position of its unit.
 *
 * A truck is found by its trip's mixer id or, as live trips often hold only the name, by the
 * company's mixer with the same name; its unit is the one linked to that mixer (by name).
 * state: live | not_live | no_position | no_unit | no_truck | scheduled | done | past
 *
 * A truck's GPS position is shown only for a trip that is running or about to run (the same window the position
 * poller follows: from `follow_lead_minutes` before its planned loading until it is back). A trip of another day
 * is "scheduled" (with its planned start), a trip that is back is "done", one whose time has passed without
 * starting is "past": the truck's position today says nothing about this order.
 */
class OrderTracking
{
    /** @return array{order: array, serverTime: string, silentMinutes: int, trucks: array<int, array>} */
    public function forOrder(LiveOrder $order): array
    {
        $companyId = (int) $order->group_company_id;
        $now = ScheduleClock::now();
        $silent = max(1, (int) (WialonSetting::forCompany($companyId)?->silent_minutes ?: 5));

        $trips = LiveOrderSchedule::with('driver_details')->where('order_id', $order->id)->where('status', ConstantHelper::ACTIVE)->orderBy('trip')->get();
        $mixers = VehicleSync::uniqueByNameKey(TransitMixer::withoutGlobalScopes()->where('group_company_id', $companyId)->whereNull('deleted_at')->get(), 'truck_name');
        $units = WialonUnit::forCompany($companyId)->whereNull('removed_at')->where('vehicle_type', 'mixer')->whereNotNull('vehicle_id')->get()->keyBy('vehicle_id');
        // The driver app's phones: the position of a truck with no GPS unit, or with a silent one (GPS first, the phone when there is none).
        $phone = PhonePositions::latest($companyId);

        $rows = [];
        // One row per truck: the trip it is on now, else its next one, else the last one.
        foreach ($trips->groupBy(fn ($t) => VehicleSync::nameKey((string) $t->transit_mixer) ?: 'trip' . $t->id) as $truckTrips) {
            $trip = $this->currentTrip($truckTrips);
            $vehicle = $trip->transit_mixer_id
                ? TransitMixer::withoutGlobalScopes()->find($trip->transit_mixer_id)
                : $mixers->get(VehicleSync::nameKey((string) $trip->transit_mixer));
            $unit = $vehicle ? $units->get($vehicle->id) : null;
            $window = $this->window($trip, $now);
            $p = $vehicle ? $phone->get('mixer:' . $vehicle->id) : null;
            $unitAge = $unit && $unit->last_position_at ? max(0, $now->diffInSeconds($unit->last_position_at, false) * -1) : null;
            $pAge = $p ? max(0, $now->diffInSeconds($p->recorded_at, false) * -1) : null;
            $usePhone = $p && ($unitAge === null || ($unitAge > $silent * 60 && $pAge < $unitAge));

            $row = [
                'tripId' => (int) $trip->id, 'trip' => (int) $trip->trip, 'trips' => $truckTrips->count(),
                'truck' => (string) $trip->transit_mixer, 'driver' => $trip->driver_details?->name,
                'stage' => FirestoreLocationSink::activity($trip), 'stageSource' => $this->stageSource($trip),
                'state' => 'no_truck', 'lat' => null, 'lng' => null, 'speedKmh' => null, 'recordedAt' => null, 'ageSeconds' => null, 'source' => null,
                'plannedStart' => $trip->planned_loading_start ? Carbon::parse($trip->planned_loading_start)->format('Y-m-d H:i') : null,
            ];
            if ($window !== 'now') {
                $row['state'] = $window;   // scheduled | done | past: no position for this order
            } elseif ($usePhone) {
                $row = array_merge($row, [
                    'state' => $pAge <= $silent * 60 ? 'live' : 'not_live', 'lat' => (float) $p->latitude, 'lng' => (float) $p->longitude, 'source' => 'phone',
                    'speedKmh' => $p->speed_kmh !== null ? (int) round($p->speed_kmh) : null, 'recordedAt' => $p->recorded_at->format('Y-m-d H:i:s'), 'ageSeconds' => (int) $pAge,
                ]);
            } elseif ($vehicle && ! $unit) {
                $row['state'] = 'no_unit';
            } elseif ($vehicle && $unit && ! $unit->last_position_at) {
                $row['state'] = 'no_position';
            } elseif ($vehicle && $unit) {
                $age = max(0, $now->diffInSeconds($unit->last_position_at, false) * -1);
                $row = array_merge($row, [
                    'state' => $age <= $silent * 60 ? 'live' : 'not_live', 'lat' => (float) $unit->last_lat, 'lng' => (float) $unit->last_lng,
                    'speedKmh' => $unit->last_speed !== null ? (int) $unit->last_speed : null, 'recordedAt' => $unit->last_position_at->format('Y-m-d H:i:s'),
                    'ageSeconds' => (int) $age, 'source' => 'wialon',
                ]);
            }
            $rows[] = $row;
        }

        return [
            'order' => ['id' => (int) $order->id, 'orderNo' => $order->order_no],
            'serverTime' => $now->format('Y-m-d H:i:s'), 'silentMinutes' => $silent, 'trucks' => $rows,
            'geofences' => $this->geofences($order),
        ];
    }

    /** Where the update that started the trip's latest stage came from (gps, admin, auto, driver); null when none was recorded. */
    private function stageSource(LiveOrderSchedule $trip): ?string
    {
        $stage = collect(array_reverse(TripStages::STAGES))->first(fn ($s) => ! empty($trip->{"actual_{$s}_start"}));

        return $stage ? LiveTripStageEvent::where('trip_type', 'truck')->where('trip_id', $trip->id)->where('stage', $stage)->where('kind', 'start')->where('applied', true)->orderByDesc('id')->value('source') : null;
    }

    /**
     * The circular geofences of the order's plant and project site: the saved location and a radius
     * (the place's own radius, else the company's default, else the config default).
     *
     * @return array<int, array{kind: string, name: string, lat: float, lng: float, radius: int}>
     */
    public function geofences(LiveOrder $order): array
    {
        $settings = WialonSetting::forCompany((int) $order->group_company_id);
        $out = [];
        foreach ([['plant', $order->company_location, $settings?->plant_radius_m ?: config('wialon.stages.plant_radius_m'), fn ($p) => $p->site_name ?: $p->location],
                  ['site', $order->customer_site, $settings?->site_radius_m ?: config('wialon.stages.site_radius_m'), fn ($p) => $p->name]] as [$kind, $place, $default, $label]) {
            if ($place && is_numeric($place->latitude) && is_numeric($place->longitude) && (float) $place->latitude != 0.0) {
                $out[] = ['kind' => $kind, 'name' => (string) $label($place), 'lat' => (float) $place->latitude, 'lng' => (float) $place->longitude, 'radius' => (int) ($place->radius_m ?: $default)];
            }
        }

        return $out;
    }

    /** now | scheduled | done | past: is this trip running or about to run, the way the position poller follows it. */
    private function window(LiveOrderSchedule $trip, Carbon $now): string
    {
        if ($trip->actual_return_end) {
            return 'done';
        }
        if ($trip->actual_loading_start) {
            return 'now';   // started and not back
        }
        $lead = (int) config('wialon.follow_lead_minutes', 120);
        if ($trip->planned_loading_start && Carbon::parse($trip->planned_loading_start)->gt($now->copy()->addMinutes($lead))) {
            return 'scheduled';
        }
        if ($trip->planned_return_end && Carbon::parse($trip->planned_return_end)->lt($now->copy()->subHours(6))) {
            return 'past';
        }

        return 'now';
    }

    /** The trip a truck is on now (started, not back), else its next planned one, else the last. */
    private function currentTrip(Collection $trips): LiveOrderSchedule
    {
        $running = $trips->first(fn ($t) => $t->actual_loading_start && ! $t->actual_return_end);
        if ($running) {
            return $running;
        }

        return $trips->first(fn ($t) => ! $t->actual_return_end) ?? $trips->last();
    }
}
