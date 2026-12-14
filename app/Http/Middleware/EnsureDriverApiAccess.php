<?php

namespace App\Http\Middleware;

use App\Helpers\ConstantHelper;
use App\Models\Driver;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Driver app (/api/driver/v1) access:
 *
 *   - the bearer token must be a driver app token of a Driver user created by admin;
 *   - the driver must be Active;
 *   - the Driver row is put on the request as the `driver` attribute.
 *
 * `driver.api:vehicle` is for the routes that act on trips: a truck or pump must be selected first.
 */
class EnsureDriverApiAccess
{
    public function handle(Request $request, Closure $next, string $requireVehicle = ''): Response
    {
        $user = $request->user();

        if (! $user || ucfirst(strtolower((string) $user->user_type)) !== ConstantHelper::USER_TYPE_DRIVER
            || ! $user->tokenCan('driver-app')) {
            return response()->json(['code' => 'UNAUTHORIZED', 'message' => 'Sign in to continue.'], 401);
        }

        $driver = Driver::where('user_id', $user->id)->first();

        if (! $driver) {
            return response()->json([
                'code'    => 'NOT_A_DRIVER',
                'message' => 'This login is not set up as a driver. Contact RMB admin.',
            ], 403);
        }

        if ($driver->status !== ConstantHelper::ACTIVE || $user->status !== ConstantHelper::ACTIVE) {
            return response()->json([
                'code'    => 'ACCOUNT_INACTIVE',
                'message' => 'Your driver account is inactive. Contact RMB admin.',
            ], 403);
        }

        // The vehicle follows the trips the Optimizer gave the driver (running trip, else next trip, else the only vehicle).
        if (! $request->routeIs('driver.vehicles.select')) {
            try {
                app(\App\Services\DriverApp\DriverAccount::class)->autoSelect($driver);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        if ($requireVehicle === 'vehicle' && ! $driver->active_vehicle_id) {
            return response()->json([
                'code'     => 'VEHICLE_NOT_SELECTED',
                'message'  => 'Select your truck or pump to continue.',
                'nextStep' => 'select_vehicle',
            ], 409);
        }

        // "Last seen" for admin, at most once a minute.
        if (! $driver->last_seen_at || now()->diffInSeconds($driver->last_seen_at, true) > 60) {
            Driver::whereKey($driver->id)->update(['last_seen_at' => now()]);
        }

        $request->attributes->set('driver', $driver);

        return $next($request);
    }
}
