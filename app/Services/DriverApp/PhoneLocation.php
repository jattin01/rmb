<?php

namespace App\Services\DriverApp;

use App\Helpers\ScheduleClock;
use App\Models\Driver;
use App\Models\DriverLocationPing;
use App\Models\LiveVehiclePosition;
use App\Models\WialonSetting;
use App\Models\WialonUnit;
use Illuminate\Database\Eloquent\Model;

/**
 * The GPS points the driver app sends.
 *
 * Every point is kept (driver_location_pings). The tracking rule agreed with the client: the vehicle's GPS unit (Wialon)
 * first; the driver's phone only for a vehicle whose unit gives no position -- no unit linked, or silent longer than the
 * company's "silent minutes". Only then are the phone points also saved as the vehicle's positions (live_vehicle_positions),
 * where the maps and the stage checks read them.
 */
class PhoneLocation
{
    /**
     * @param  array<int, array{latitude: float|string, longitude: float|string, speed?: ?float, heading?: ?float, accuracy?: ?float, recorded_at: string}>  $points
     * @return array{stored: int, asVehiclePosition: bool}
     */
    public function record(Driver $driver, ?Model $activeTrip, array $points): array
    {
        $type = $driver->active_vehicle_type;
        $vehicleId = $driver->active_vehicle_id ? (int) $driver->active_vehicle_id : null;
        // The Wialon side calls a truck a "mixer".
        $kind = $type === 'truck' ? 'mixer' : $type;
        $stored = 0;

        foreach ($points as $p) {
            DriverLocationPing::create([
                'driver_id'    => $driver->id,
                'vehicle_type' => $type,
                'vehicle_id'   => $vehicleId,
                'trip_id'      => $activeTrip?->getKey(),
                'latitude'     => $p['latitude'],
                'longitude'    => $p['longitude'],
                'speed'        => $p['speed'] ?? null,
                'heading'      => $p['heading'] ?? null,
                'accuracy'     => $p['accuracy'] ?? null,
                'recorded_at'  => $p['recorded_at'],
            ]);
            $stored++;
        }

        $asPosition = $kind && $vehicleId && $points && $this->phoneDrives($kind, $vehicleId, (int) $driver->group_company_id);
        if ($asPosition) {
            foreach ($points as $p) {
                $exists = LiveVehiclePosition::where('vehicle_type', $kind)->where('vehicle_id', $vehicleId)->where('recorded_at', $p['recorded_at'])->exists();
                if ($exists) {
                    continue;
                }
                LiveVehiclePosition::create([
                    'group_company_id' => $driver->group_company_id,
                    'vehicle_type'     => $kind,
                    'vehicle_id'       => $vehicleId,
                    'wialon_id'        => 0,   // not a Wialon unit: the phone
                    'latitude'         => $p['latitude'],
                    'longitude'        => $p['longitude'],
                    // the app sends m/s, the positions are in km/h
                    'speed_kmh'        => isset($p['speed']) ? round((float) $p['speed'] * 3.6, 1) : null,
                    'course'           => isset($p['heading']) ? (int) round((float) $p['heading']) : null,
                    'recorded_at'      => $p['recorded_at'],
                    'received_at'      => ScheduleClock::now(),
                ]);
            }
        }

        return ['stored' => $stored, 'asVehiclePosition' => $asPosition];
    }

    /** The phone is the vehicle's position when it has no GPS unit, or its unit has been silent longer than the company's silent minutes. */
    public function phoneDrives(string $vehicleType, /* mixer | pump */ int $vehicleId, int $companyId): bool
    {
        $unit = WialonUnit::where('vehicle_type', $vehicleType)->where('vehicle_id', $vehicleId)->whereNull('removed_at')->first();
        if (! $unit) {
            return true;
        }
        if (! $unit->last_position_at) {
            return true;
        }
        $silent = max(1, (int) (($companyId ? WialonSetting::forCompany($companyId)?->silent_minutes : null) ?: 5));

        return $unit->last_position_at->lt(ScheduleClock::now()->subMinutes($silent));
    }
}
