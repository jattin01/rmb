<?php

namespace App\Services\Wialon;

use App\Helpers\ScheduleClock;
use App\Models\LiveVehiclePosition;
use Illuminate\Support\Collection;

/**
 * The positions the driver app's phones sent (live_vehicle_positions with wialon_id 0: the phone, not a Wialon unit; see
 * App\Services\DriverApp\PhoneLocation). The maps use one when the vehicle has no GPS unit, or its unit is silent and the
 * phone is newer: the GPS unit first, the phone when there is no GPS.
 */
class PhonePositions
{
    /** How far back a phone position still counts as the last known one of a vehicle. */
    public const HOURS = 12;

    /**
     * The newest phone position of every vehicle of the company, keyed "mixer:<id>" / "pump:<id>".
     *
     * @return Collection<string, LiveVehiclePosition>
     */
    public static function latest(int $companyId, int $hours = self::HOURS): Collection
    {
        $since = ScheduleClock::now()->subHours($hours);
        $newest = LiveVehiclePosition::where('group_company_id', $companyId)->where('wialon_id', 0)->where('recorded_at', '>=', $since)
            ->selectRaw('MAX(id)')->groupBy('vehicle_type', 'vehicle_id');

        return LiveVehiclePosition::whereIn('id', $newest)->get()->keyBy(fn ($p) => $p->vehicle_type . ':' . $p->vehicle_id);
    }
}
