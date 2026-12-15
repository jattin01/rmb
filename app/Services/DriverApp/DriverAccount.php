<?php

namespace App\Services\DriverApp;

use App\Helpers\ConstantHelper;
use App\Helpers\ScheduleClock;
use App\Models\Driver;
use App\Models\DriverTransitMixer;
use App\Models\GroupCompany;
use App\Models\LiveOrderPumpSchedule;
use App\Models\LiveOrderSchedule;
use App\Models\Pump;
use App\Models\RefreshToken;
use App\Models\TransitMixer;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Driver identity, vehicles and tokens -- shared by sign-in and profile.
 *
 * The vehicles come from what the admin mapped:
 *   trucks  driver_transit_mixers (Active), transit_mixers.driver_id, or a trip the Optimizer gave this driver
 *   pumps   pumps.operator_id = the driver
 */
class DriverAccount
{
    public const TRUCK = 'truck';
    public const PUMP = 'pump';

    /** @return array<int, array> */
    public function vehicles(Driver $driver): array
    {
        $assigned = DriverTransitMixer::where('driver_id', $driver->id)->where('status', ConstantHelper::ACTIVE)->pluck('transit_mixer_id')
            ->merge(TransitMixer::where('driver_id', $driver->id)->pluck('id'))->map(fn ($v) => (int) $v);
        $onTrips = LiveOrderSchedule::where('driver_id', $driver->id)->where('status', 'Active')->whereNull('actual_return_end')
            ->whereNotNull('transit_mixer_id')->pluck('transit_mixer_id');
        $next = $this->nextTrip($driver);

        $list = [];
        $ids = $assigned->merge($onTrips)->map(fn ($v) => (int) $v)->unique();
        foreach (TransitMixer::whereIn('id', $ids)->where('status', ConstantHelper::ACTIVE)->orderBy('truck_name')->get() as $tm) {
            $list[] = $this->vehiclePayload($driver, self::TRUCK, (int) $tm->id, $tm->truck_name, [
                'registrationNo' => $tm->registration_no,
                'capacity'       => $tm->truck_capacity !== null ? (float) $tm->truck_capacity : null,
                'imageUrl'       => $tm->image_url ?? null,
                'source'         => $assigned->contains((int) $tm->id) ? 'assigned' : 'trip',
                'hasNextTrip'    => (bool) ($next && $next['type'] === self::TRUCK && $next['id'] === (int) $tm->id),
            ]);
        }

        foreach ($this->pumps($driver)->get() as $pump) {
            $list[] = $this->vehiclePayload($driver, self::PUMP, (int) $pump->id, $pump->pump_name, [
                'pumpType'    => $pump->type,
                'capacity'    => $pump->pump_capacity !== null ? (float) $pump->pump_capacity : null,
                'source'      => 'assigned',
                'hasNextTrip' => (bool) ($next && $next['type'] === self::PUMP && $next['id'] === (int) $pump->id),
            ]);
        }

        return $list;
    }

    /** Whether a truck is mapped to the driver (a mixer driver, as against a pump operator). */
    public function hasTruck(Driver $driver): bool
    {
        return DriverTransitMixer::where('driver_id', $driver->id)->where('status', ConstantHelper::ACTIVE)->exists()
            || TransitMixer::where('driver_id', $driver->id)->exists();
    }

    /** The pumps of an operator (the Pump model has no soft delete scope, so deleted ones are left out here). */
    private function pumps(Driver $driver)
    {
        return Pump::where('operator_id', $driver->id)->whereNull('deleted_at')->where('status', ConstantHelper::ACTIVE);
    }

    /**
     * The vehicle of the driver's running trip, else of the next trip the Optimizer gave the driver.
     *
     * @return array{type:string, id:int, running:bool}|null
     */
    public function nextTrip(Driver $driver): ?array
    {
        $running = $this->activeTrip($driver);
        if ($running) {
            return ['type' => self::TRUCK, 'id' => (int) $running->transit_mixer_id, 'running' => true];
        }
        $today = ScheduleClock::now()->toDateString();
        $truckTrip = LiveOrderSchedule::where('driver_id', $driver->id)->where('status', 'Active')->whereNull('actual_loading_start')
            ->whereNotNull('transit_mixer_id')
            ->where(fn ($q) => $q->whereNull('driver_response')->orWhere('driver_response', '!=', 'declined'))
            ->whereDate('schedule_date', '>=', $today)->orderBy('planned_loading_start')->first();

        $pumpIds = $this->pumps($driver)->pluck('id');
        $pumpTrip = $pumpIds->isEmpty() ? null : LiveOrderPumpSchedule::whereIn('pump_id', $pumpIds)->where('status', 'Active')
            ->whereNull('actual_return_end')->whereDate('schedule_date', '>=', $today)->orderBy('planned_qc_start')->first();
        if ($pumpTrip && $pumpTrip->actual_qc_start) {
            return ['type' => self::PUMP, 'id' => (int) $pumpTrip->pump_id, 'running' => true];
        }

        if ($truckTrip && (! $pumpTrip || $truckTrip->planned_loading_start <= $pumpTrip->planned_qc_start)) {
            return ['type' => self::TRUCK, 'id' => (int) $truckTrip->transit_mixer_id, 'running' => false];
        }

        return $pumpTrip ? ['type' => self::PUMP, 'id' => (int) $pumpTrip->pump_id, 'running' => false] : null;
    }

    /** The truck trip the driver is on now: loading started, not back yet. */
    public function activeTrip(Driver $driver): ?LiveOrderSchedule
    {
        return LiveOrderSchedule::where('driver_id', $driver->id)->where('status', 'Active')
            ->whereNotNull('actual_loading_start')->whereNull('actual_return_end')->orderBy('id')->first();
    }

    private function vehiclePayload(Driver $driver, string $type, int $id, ?string $name, array $extra): array
    {
        // Another driver working on this vehicle right now.
        $other = Driver::where('active_vehicle_type', $type)->where('active_vehicle_id', $id)->where('id', '!=', $driver->id)->first(['id', 'name']);

        return [
            'type'       => $type,
            'id'         => $id,
            'name'       => $name,
            'isSelected' => $driver->active_vehicle_type === $type && (int) $driver->active_vehicle_id === $id,
            'inUseBy'    => $other ? trim((string) $other->name) : null,
        ] + $extra;
    }

    /** @throws DriverAppException */
    public function selectVehicle(Driver $driver, string $type, int $id): Driver
    {
        $allowed = collect($this->vehicles($driver))->first(fn ($v) => $v['type'] === $type && (int) $v['id'] === (int) $id);
        if (! $allowed) {
            throw new DriverAppException('VEHICLE_NOT_ASSIGNED', 'This ' . $type . ' is not assigned to you. Contact RMB admin.', 403);
        }

        $isSame = $driver->active_vehicle_type === $type && (int) $driver->active_vehicle_id === $id;
        if (! $isSame && $driver->active_vehicle_id && ($running = $this->activeTrip($driver))) {
            throw new DriverAppException('ANOTHER_TRIP_ACTIVE',
                'Finish trip ' . $running->trip . ' of order ' . $running->order_no . ' before switching.', 409,
                ['activeTripId' => $running->getKey()]);
        }

        if (! $isSame) {
            $driver->forceFill(['active_vehicle_type' => $type, 'active_vehicle_id' => $id, 'active_vehicle_since' => now()])->save();
        }

        return $driver;
    }

    /**
     * Keep the selected vehicle right without asking the driver: a running trip's vehicle wins, else the vehicle of the
     * next trip, else the only vehicle; a selection that is no longer allowed is dropped.
     */
    public function autoSelect(Driver $driver): Driver
    {
        $vehicles = $this->vehicles($driver);
        $selectedStillValid = collect($vehicles)->contains(fn ($v) => $v['isSelected']);

        if ($driver->active_vehicle_id && ! $selectedStillValid) {
            $driver->forceFill(['active_vehicle_type' => null, 'active_vehicle_id' => null, 'active_vehicle_since' => null])->save();
        }

        $next = $this->nextTrip($driver);
        $currentRunning = $driver->active_vehicle_id ? $this->activeTrip($driver) : null;

        $target = null;
        if (! $currentRunning && $next) {
            $target = $next;
        } elseif (! $driver->active_vehicle_id && count($vehicles) === 1) {
            $target = ['type' => $vehicles[0]['type'], 'id' => $vehicles[0]['id']];
        }

        if ($target && ($driver->active_vehicle_type !== $target['type'] || (int) $driver->active_vehicle_id !== (int) $target['id'])) {
            $driver->forceFill(['active_vehicle_type' => $target['type'], 'active_vehicle_id' => $target['id'], 'active_vehicle_since' => now()])->save();
        }

        return $driver;
    }

    /** Frees the truck for the next shift unless a trip is still running. */
    public function releaseVehicle(Driver $driver): void
    {
        if ($driver->active_vehicle_id && ! $this->activeTrip($driver)) {
            $driver->forceFill(['active_vehicle_type' => null, 'active_vehicle_id' => null, 'active_vehicle_since' => null])->save();
        }
    }

    public function profile(Driver $driver): array
    {
        $company = $driver->group_company_id ? GroupCompany::find($driver->group_company_id) : null;
        $vehicle = collect($this->vehicles($driver))->first(fn ($v) => $v['isSelected']);

        return [
            'id'            => $driver->id,
            'code'          => $driver->code,
            'employeeCode'  => $driver->employee_code,
            'name'          => trim((string) $driver->name),
            'phone'         => $driver->phone,
            'email'         => $driver->email_id,
            // driver | operator | qc_technician; stages = what this login may record (null = every stage)
            'role'          => $driver->user_role ?: 'driver',
            'stages'        => DriverTrips::ownedStages($driver),
            'licenseNo'     => $driver->license_no,
            'licenseExpiry' => $driver->license_expiry,
            'company'       => $company?->comp_name,
            'photoUrl'      => DriverFiles::url($driver->profile_photo_path),
            'activeVehicle' => $vehicle,
        ];
    }

    /** Sign-in / refresh response. */
    public function authPayload(User $user, Driver $driver): array
    {
        $this->autoSelect($driver);
        $vehicles = $this->vehicles($driver);

        return [
            'accessToken'  => $user->createToken('driver-app', ['driver-app'])->plainTextToken,
            'refreshToken' => $this->issueRefreshToken($user),
            'tokenType'    => 'Bearer',
            'driver'       => $this->profile($driver),
            'vehicles'     => $vehicles,
            'nextStep'     => DriverTrips::isQc($driver) ? 'qc_home' : ($driver->active_vehicle_id ? 'home' : ($vehicles ? 'select_vehicle' : 'no_vehicle')),
        ];
    }

    private function issueRefreshToken(User $user): string
    {
        RefreshToken::where('user_id', $user->id)->whereNull('revoked_at')->update(['revoked_at' => now()]);

        $token = Str::random(80);
        RefreshToken::create([
            'user_id'    => $user->id,
            'token'      => hash('sha256', $token),
            'expires_at' => now()->addDays(30),
        ]);

        return $token;
    }
}
