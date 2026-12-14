<?php

namespace App\Services\Wialon;

use App\Helpers\ConstantHelper;
use App\Helpers\ScheduleClock;
use App\Models\CompanyLocation;
use App\Models\LiveOrder;
use App\Models\LiveOrderPumpSchedule;
use App\Models\LiveOrderSchedule;
use App\Models\Pump;
use App\Models\TransitMixer;
use App\Models\WialonSetting;
use App\Models\WialonUnit;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Every mixer and pump of a company that has a Wialon unit, on one map: where it is now, whether it is on a trip
 * (and which order and stage), assigned later today, or free. Straight from the database; read only.
 *
 * on_trip : a trip is running, or about to run (the window the position poller follows)
 * later   : a trip is planned later today
 * free    : no trip today
 * A vehicle with no new position for the company's "silent" minutes is not live.
 */
class LiveTrucks
{
    /** @return array<string, mixed> */
    public function forCompany(int $companyId): array
    {
        $now = ScheduleClock::now();
        $silent = max(1, (int) (WialonSetting::forCompany($companyId)?->silent_minutes ?: 5));
        $lead = (int) config('wialon.follow_lead_minutes', 120);
        // "Later today" runs to the end of the company's operating day (06:00 to 06:00 when its working hours are set so), not to midnight.
        $endOfDay = ScheduleClock::operatingDayEnd($companyId, $now);

        $units = WialonUnit::forCompany($companyId)->whereNull('removed_at')->whereNotNull('vehicle_id')->whereIn('vehicle_type', ['mixer', 'pump'])->get();
        $trips = $this->trips($companyId, $now, $lead, $endOfDay);
        // The driver app's phones: the position of a vehicle with no GPS unit, or with a silent one (GPS first, the phone when there is none).
        $phone = PhonePositions::latest($companyId);
        $phoneAge = fn ($p) => max(0, $now->diffInSeconds($p->recorded_at, false) * -1);

        $vehicles = [];
        $phoneUsed = [];
        foreach ($units as $u) {
            $key = $u->vehicle_type . ':' . $u->vehicle_id;
            $hasUnitPosition = $u->last_lat !== null && $u->last_lng !== null && (float) $u->last_lat != 0.0;
            $age = $u->last_position_at ? max(0, $now->diffInSeconds($u->last_position_at, false) * -1) : null;
            $p = $phone->get($key);
            // The unit is silent (or has no position) and the phone is newer: the phone.
            $usePhone = $p && (! $hasUnitPosition || $age === null || $age > $silent * 60) && (! $hasUnitPosition || $age === null || $phoneAge($p) < $age);
            if (! $hasUnitPosition && ! $usePhone) {
                continue;
            }
            $trip = $trips[$key] ?? null;
            if ($usePhone) {
                $phoneUsed[$key] = true;
                $age = $phoneAge($p);
            }
            $vehicles[] = [
                'type' => $u->vehicle_type, 'name' => (string) $u->name, 'lat' => $usePhone ? (float) $p->latitude : (float) $u->last_lat, 'lng' => $usePhone ? (float) $p->longitude : (float) $u->last_lng,
                'source' => $usePhone ? 'phone' : 'wialon',
                'speedKmh' => $usePhone ? ($p->speed_kmh !== null ? (int) round($p->speed_kmh) : null) : ($u->last_speed !== null ? (int) $u->last_speed : null),
                'recordedAt' => $usePhone ? $p->recorded_at->format('Y-m-d H:i:s') : $u->last_position_at?->format('Y-m-d H:i:s'), 'ageSeconds' => $age,
                'live' => $age !== null && $age <= $silent * 60,
                'status' => $trip['status'] ?? 'free',
                'orderNo' => $trip['orderNo'] ?? null, 'orderId' => $trip['orderId'] ?? null, 'trip' => $trip['trip'] ?? null,
                'stage' => $trip['stage'] ?? null, 'plannedStart' => $trip['plannedStart'] ?? null,
            ];
        }
        // Mixers and pumps that are not on the map: no Wialon unit linked, or linked but no position yet.
        $onMap = [];
        foreach ($units as $u) {
            if (($u->last_lat !== null && $u->last_lng !== null && (float) $u->last_lat != 0.0) || isset($phoneUsed[$u->vehicle_type . ':' . $u->vehicle_id])) {
                $onMap[$u->vehicle_type . ':' . $u->vehicle_id] = true;
            }
        }
        $linkedIds = $units->map(fn ($u) => $u->vehicle_type . ':' . $u->vehicle_id)->flip();
        $others = [];
        foreach ([['mixer', TransitMixer::withoutGlobalScopes()->where('group_company_id', $companyId)->whereNull('deleted_at')->get(['id', 'truck_name'])->map(fn ($m) => [(int) $m->id, (string) $m->truck_name])],
                  ['pump', Pump::withoutGlobalScopes()->where('group_company_id', $companyId)->whereNull('deleted_at')->get(['id', 'pump_name'])->map(fn ($p) => [(int) $p->id, (string) $p->pump_name])]] as [$type, $list]) {
            foreach ($list as [$id, $name]) {
                $linked = isset($linkedIds[$type . ':' . $id]);
                if (isset($onMap[$type . ':' . $id]) || $name === '') {
                    continue;
                }
                if ($p = $phone->get($type . ':' . $id)) {
                    // No GPS unit, but the driver's phone has sent a position: on the map as "phone".
                    $trip = $trips[$type . ':' . $id] ?? null;
                    $age = $phoneAge($p);
                    $vehicles[] = [
                        'type' => $type, 'name' => $name, 'lat' => (float) $p->latitude, 'lng' => (float) $p->longitude, 'source' => 'phone',
                        'speedKmh' => $p->speed_kmh !== null ? (int) round($p->speed_kmh) : null,
                        'recordedAt' => $p->recorded_at->format('Y-m-d H:i:s'), 'ageSeconds' => $age,
                        'live' => $age <= $silent * 60,
                        'status' => $trip['status'] ?? 'free',
                        'orderNo' => $trip['orderNo'] ?? null, 'orderId' => $trip['orderId'] ?? null, 'trip' => $trip['trip'] ?? null,
                        'stage' => $trip['stage'] ?? null, 'plannedStart' => $trip['plannedStart'] ?? null,
                    ];
                    continue;
                }
                $others[] = ['type' => $type, 'name' => $name, 'linked' => $linked, 'status' => ($trips[$type . ':' . $id]['status'] ?? 'free')];
            }
        }
        usort($others, fn ($a, $b) => [$a['linked'] ? 1 : 0, $a['type'], $a['name']] <=> [$b['linked'] ? 1 : 0, $b['type'], $b['name']]);

        usort($vehicles, fn ($a, $b) => [$a['status'] === 'on_trip' ? 0 : ($a['status'] === 'later' ? 1 : 2), $a['name']] <=> [$b['status'] === 'on_trip' ? 0 : ($b['status'] === 'later' ? 1 : 2), $b['name']]);

        $count = fn (callable $f) => count(array_filter($vehicles, $f));

        return [
            'serverTime' => $now->format('Y-m-d H:i:s'), 'silentMinutes' => $silent,
            'vehicles' => $vehicles, 'others' => $others,
            'places' => $this->places($companyId, $trips),
            'counts' => [
                'all' => count($vehicles), 'live' => $count(fn ($v) => $v['live']), 'on_trip' => $count(fn ($v) => $v['status'] === 'on_trip'),
                'later' => $count(fn ($v) => $v['status'] === 'later'), 'free' => $count(fn ($v) => $v['status'] === 'free'),
                'not_live' => $count(fn ($v) => ! $v['live']),
                'not_linked' => count(array_filter($others, fn ($o) => ! $o['linked'])), 'no_position' => count(array_filter($others, fn ($o) => $o['linked'])),
            ],
        ];
    }

    /**
     * The trip of each vehicle: key "mixer:<id>" / "pump:<id>" => [status, orderNo, trip, stage, plannedStart].
     * A running or about-to-run trip wins over one planned later today.
     *
     * @return array<string, array>
     */
    private function trips(int $companyId, Carbon $now, int $lead, Carbon $endOfDay): array
    {
        $mixers = VehicleSync::uniqueByNameKey(TransitMixer::withoutGlobalScopes()->where('group_company_id', $companyId)->whereNull('deleted_at')->get(), 'truck_name');
        $pumps = VehicleSync::uniqueByNameKey(Pump::withoutGlobalScopes()->where('group_company_id', $companyId)->whereNull('deleted_at')->get(), 'pump_name');
        $orders = [];
        $orderNo = function ($id) use (&$orders) {
            return $orders[$id] ??= LiveOrder::where('id', $id)->first(['id', 'order_no']);
        };

        $out = [];
        $put = function (string $key, array $row) use (&$out) {
            if (! isset($out[$key]) || ($out[$key]['status'] !== 'on_trip' && $row['status'] === 'on_trip')) {
                $out[$key] = $row;
            }
        };
        $classify = function ($trip, ?Carbon $planned, bool $started) use ($now, $lead, $endOfDay) {
            if ($trip->actual_return_end) {
                return null;
            }
            if ($started) {
                return 'on_trip';
            }
            if (! $planned) {
                return null;
            }
            if ($planned->lte($now->copy()->addMinutes($lead))) {
                return Carbon::parse($trip->planned_return_end)->gte($now->copy()->subHours(6)) ? 'on_trip' : null;
            }

            return $planned->lte($endOfDay) ? 'later' : null;
        };

        $truckTrips = LiveOrderSchedule::where('group_company_id', $companyId)->where('status', ConstantHelper::ACTIVE)->whereNull('actual_return_end')
            ->where('planned_loading_start', '<=', $endOfDay)->where('planned_return_end', '>=', $now->copy()->subHours(6))->get();
        foreach ($truckTrips as $t) {
            $planned = $t->planned_loading_start ? Carbon::parse($t->planned_loading_start) : null;
            $status = $classify($t, $planned, (bool) $t->actual_loading_start);
            $vehicle = $t->transit_mixer_id ? (object) ['id' => $t->transit_mixer_id] : $mixers->get(VehicleSync::nameKey((string) $t->transit_mixer));
            if ($status && $vehicle) {
                $put('mixer:' . $vehicle->id, ['status' => $status, 'orderNo' => $orderNo($t->order_id)?->order_no, 'orderId' => (int) $t->order_id, 'trip' => (int) $t->trip,
                    'stage' => FirestoreLocationSink::activity($t), 'plannedStart' => $planned?->format('Y-m-d H:i')]);
            }
        }
        $pumpJobs = LiveOrderPumpSchedule::where('group_company_id', $companyId)->where('status', ConstantHelper::ACTIVE)->whereNull('actual_return_end')
            ->where('planned_qc_start', '<=', $endOfDay)->where('planned_return_end', '>=', $now->copy()->subHours(6))->get();
        foreach ($pumpJobs as $j) {
            $planned = $j->planned_qc_start ? Carbon::parse($j->planned_qc_start) : null;
            $status = $classify($j, $planned, (bool) $j->actual_qc_start);
            $vehicle = $j->pump_id ? (object) ['id' => $j->pump_id] : $pumps->get(VehicleSync::nameKey((string) $j->pump));
            if ($status && $vehicle) {
                $put('pump:' . $vehicle->id, ['status' => $status, 'orderNo' => $orderNo($j->order_id)?->order_no, 'orderId' => (int) $j->order_id, 'trip' => (int) $j->trip,
                    'stage' => FirestoreLocationSink::activity($j), 'plannedStart' => $planned?->format('Y-m-d H:i')]);
            }
        }

        return $out;
    }

    /**
     * The geofences to draw: the company's plants, and the sites of the orders that have a vehicle on a trip.
     *
     * @return array<int, array{kind: string, name: string, lat: float, lng: float, radius: int}>
     */
    private function places(int $companyId, array $trips): array
    {
        $settings = WialonSetting::forCompany($companyId);
        $plantR = (int) ($settings?->plant_radius_m ?: config('wialon.stages.plant_radius_m'));
        $siteR = (int) ($settings?->site_radius_m ?: config('wialon.stages.site_radius_m'));
        $out = [];
        foreach (CompanyLocation::withoutGlobalScopes()->where('group_company_id', $companyId)->whereNull('deleted_at')->get() as $l) {
            if (is_numeric($l->latitude) && is_numeric($l->longitude) && (float) $l->latitude != 0.0) {
                $out[] = ['kind' => 'plant', 'name' => (string) ($l->site_name ?: $l->location), 'lat' => (float) $l->latitude, 'lng' => (float) $l->longitude, 'radius' => (int) ($l->radius_m ?: $plantR)];
            }
        }
        $orderIds = collect($trips)->where('status', 'on_trip')->pluck('orderId')->unique()->values();
        foreach (LiveOrder::with('customer_site')->whereIn('id', $orderIds)->get() as $o) {
            $s = $o->customer_site;
            if ($s && is_numeric($s->latitude) && is_numeric($s->longitude) && (float) $s->latitude != 0.0) {
                $out[] = ['kind' => 'site', 'name' => $s->name . ' · order ' . $o->order_no, 'lat' => (float) $s->latitude, 'lng' => (float) $s->longitude, 'radius' => (int) ($s->radius_m ?: $siteR)];
            }
        }

        return $out;
    }
}
