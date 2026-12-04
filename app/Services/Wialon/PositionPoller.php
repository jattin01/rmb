<?php

namespace App\Services\Wialon;

use App\Helpers\ConstantHelper;
use App\Helpers\ScheduleClock;
use App\Models\LiveOrderPumpSchedule;
use App\Models\LiveOrderSchedule;
use App\Models\LiveVehiclePosition;
use App\Models\Pump;
use App\Models\TransitMixer;
use App\Models\WialonSetting;
use App\Models\WialonUnit;
use App\Services\Stages\StageDetector;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Wialon positions for the vehicles on the live trips of a company (every 30 s, wialon:positions).
 *
 * One Wialon request gives every unit's last position. The position of each unit is kept on the unit
 * (wialon_units); for every mixer / pump on a live trip that is not finished, a position newer than
 * the last stored one is saved (live_vehicle_positions) and handed to the LocationSink for the live
 * screens. A position is never stored twice: an old or repeated reading is not a new GPS reading.
 *
 * A live trip is followed from `follow_lead_minutes` before its planned loading (pump: planned start)
 * until it is back (actual_return_end). The vehicle is the trip's mixer / pump id, or, as live trips
 * often hold only the name, the company's mixer / pump with the same name.
 */
class PositionPoller
{
    public function __construct(private LocationSink $sink, private ?StageDetector $detector = null) {}

    /** @return array{units:int, trips:int, points:int, stages:int} */
    public function run(WialonSetting $settings, ?array $positions = null): array
    {
        $companyId = (int) $settings->group_company_id;
        $positions ??= WialonClient::for($settings)->positions();
        $now = ScheduleClock::now();
        $limit = $now->copy()->addMinutes((int) config('wialon.future_tolerance_minutes', 5));
        $out = ['units' => $this->keepUnitPositions($companyId, $positions, $limit), 'trips' => 0, 'points' => 0, 'stages' => 0];
        $units = WialonUnit::forCompany($companyId)->whereNull('removed_at')->whereNotNull('vehicle_id')->get(['wialon_id', 'vehicle_type', 'vehicle_id']);
        $unitOf = fn (string $kind, int $vehicleId) => $units->first(fn ($u) => $u->vehicle_type === $kind && (int) $u->vehicle_id === $vehicleId);

        $fresh = [];
        $seenVehicle = [];
        foreach ($this->followedTrips($companyId, $now) as $f) {
            $out['trips']++;
            $unit = $unitOf($f['kind'], $f['vehicle']->id);
            $pos = $unit ? ($positions[(int) $unit->wialon_id] ?? null) : null;
            if (! $pos) {
                continue;
            }
            $at = self::companyTime((int) $pos['t']);
            if ($at->gt($limit)) {
                continue; // device clock ahead
            }
            // One stored point per vehicle and reading, however many trips use the vehicle.
            $vehicleKey = $f['kind'] . ':' . $f['vehicle']->id;
            if (! isset($seenVehicle[$vehicleKey])) {
                $last = LiveVehiclePosition::where('vehicle_type', $f['kind'])->where('vehicle_id', $f['vehicle']->id)->max('recorded_at');
                $seenVehicle[$vehicleKey] = ! ($last && $at->lte(Carbon::parse($last)));
                if ($seenVehicle[$vehicleKey]) {
                    LiveVehiclePosition::create([
                        'group_company_id' => $companyId, 'vehicle_type' => $f['kind'], 'vehicle_id' => $f['vehicle']->id, 'wialon_id' => $unit->wialon_id,
                        'latitude' => $pos['lat'], 'longitude' => $pos['lng'], 'speed_kmh' => $pos['speed'], 'course' => isset($pos['course']) ? (int) round($pos['course']) : null,
                        'recorded_at' => $at, 'received_at' => now(),
                    ]);
                    $out['points']++;
                }
            }
            if ($seenVehicle[$vehicleKey]) {
                $fresh[] = ['kind' => $f['kind'], 'trip' => $f['trip'], 'vehicle' => $f['vehicle'], 'lat' => $pos['lat'], 'lng' => $pos['lng'],
                    'speed' => $pos['speed'], 'course' => $pos['course'] ?? null, 'at' => $at, 'ts' => (int) $pos['t']];
            }
        }
        // Stages that change by themselves from the new positions, before the live screens are told the stage.
        if ($settings->auto_stages) {
            $detector = $this->detector ??= app(StageDetector::class);
            foreach ($fresh as $f) {
                if ($f['kind'] === 'mixer') {
                    $out['stages'] += count($detector->check($f['trip'], $f['vehicle'], $settings));
                }
            }
        }
        if ($fresh) {
            $this->sink->publish($fresh);
        }

        // Trucks that came back in the last hours leave the live screens.
        $back = LiveOrderSchedule::where('group_company_id', $companyId)->where('status', ConstantHelper::ACTIVE)
            ->whereNotNull('actual_return_end')->where('actual_return_end', '>=', $now->copy()->subHours(6))->get()->all();
        if ($back) {
            $this->sink->finished($back);
        }

        return $out;
    }

    /** Wialon gives a real unix time; every stored time is the company's wall clock. */
    public static function companyTime(int $unix): Carbon
    {
        return Carbon::parse(Carbon::createFromTimestamp($unix, ScheduleClock::timezone())->format('Y-m-d H:i:s'), config('app.timezone', 'UTC'));
    }

    /** Remember each unit's newest position (Live trucks, "last seen"); never an older one or one from a device clock ahead. */
    private function keepUnitPositions(int $companyId, array $positions, Carbon $limit): int
    {
        $n = 0;
        foreach (WialonUnit::forCompany($companyId)->whereNull('removed_at')->get() as $unit) {
            $pos = $positions[(int) $unit->wialon_id] ?? null;
            if (! $pos) {
                continue;
            }
            $at = self::companyTime((int) $pos['t']);
            if ($at->gt($limit) || ($unit->last_position_at && $at->lte($unit->last_position_at))) {
                continue;
            }
            $unit->forceFill([
                'last_lat' => $pos['lat'], 'last_lng' => $pos['lng'], 'last_speed' => $pos['speed'] !== null ? max(0, (int) round($pos['speed'])) : null,
                'last_course' => isset($pos['course']) ? (int) round($pos['course']) : null, 'last_position_at' => $at,
            ])->save();
            $n++;
        }

        return $n;
    }

    /** @return array<int, array{kind:string, trip:\Illuminate\Database\Eloquent\Model, vehicle:\Illuminate\Database\Eloquent\Model}> */
    private function followedTrips(int $companyId, Carbon $now): array
    {
        $lead = (int) config('wialon.follow_lead_minutes', 120);
        $from = $now->copy()->subHours(6);

        $trucks = LiveOrderSchedule::where('group_company_id', $companyId)->where('status', ConstantHelper::ACTIVE)->whereNull('actual_return_end')
            ->where('planned_loading_start', '<=', $now->copy()->addMinutes($lead))->where('planned_return_end', '>=', $from)->get();
        $pumps = LiveOrderPumpSchedule::where('group_company_id', $companyId)->where('status', ConstantHelper::ACTIVE)->whereNull('actual_return_end')
            ->where('planned_qc_start', '<=', $now->copy()->addMinutes($lead))->where('planned_return_end', '>=', $from)->get();

        $mixers = VehicleSync::uniqueByNameKey(TransitMixer::withoutGlobalScopes()->where('group_company_id', $companyId)->whereNull('deleted_at')->get(), 'truck_name')->all();
        $pumpList = VehicleSync::uniqueByNameKey(Pump::withoutGlobalScopes()->where('group_company_id', $companyId)->whereNull('deleted_at')->get(), 'pump_name')->all();

        $out = [];
        foreach ($trucks as $trip) {
            $vehicle = $trip->transit_mixer_id ? TransitMixer::withoutGlobalScopes()->find($trip->transit_mixer_id) : ($mixers[VehicleSync::nameKey($trip->transit_mixer)] ?? null);
            if ($vehicle) {
                $out[] = ['kind' => 'mixer', 'trip' => $trip, 'vehicle' => $vehicle];
            }
        }
        foreach ($pumps as $trip) {
            $vehicle = $trip->pump_id ? Pump::withoutGlobalScopes()->find($trip->pump_id) : ($pumpList[VehicleSync::nameKey($trip->pump)] ?? null);
            if ($vehicle) {
                $out[] = ['kind' => 'pump', 'trip' => $trip, 'vehicle' => $vehicle];
            }
        }

        return $out;
    }
}
