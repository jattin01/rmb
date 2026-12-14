<?php

namespace App\Http\Controllers\DriverApi;

use App\Helpers\ScheduleClock;
use App\Http\Controllers\Controller;
use App\Models\DriverDevice;
use App\Services\DriverApp\DriverAccount;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 *   GET  app/config            public: versions, GPS interval, stages and their button texts
 *   GET  me                    the driver and the selected vehicle
 *   POST me/photo              profile photo (multipart `photo`)
 *   GET  vehicles              trucks / pumps the admin mapped to the driver
 *   POST vehicles/select       {type: truck|pump, id}
 *   POST devices               {token, platform, name?, appVersion?}  FCM
 *   POST devices/remove        {token}
 */
class ProfileController extends Controller
{
    use Concerns;

    public function __construct(private DriverAccount $account) {}

    public function appConfig(Request $request)
    {
        $platform = $request->query('platform');
        $current = $request->query('version');
        $versions = config('driver_app.versions');

        $update = null;
        if ($platform && $current && isset($versions[$platform])) {
            $v = $versions[$platform];
            $update = [
                'forceUpdate'     => version_compare($current, $v['min'], '<'),
                'updateAvailable' => version_compare($current, $v['latest'], '<'),
                'storeUrl'        => $v['store_url'],
            ];
        }

        return response()->json([
            'versions'                => $versions,
            'update'                  => $update,
            'locationIntervalSeconds' => config('driver_app.location_interval_seconds'),
            'locationBatchMax'        => config('driver_app.location_batch_max'),
            'podRequired'             => (bool) config('driver_app.pod_required'),
            'supportPhone'            => config('driver_app.support_phone'),
            'plantConfirms'           => (bool) config('driver_app.plant_confirms'),
            'geofence'                => [
                'enabled'      => (bool) config('driver_app.geofence.enabled'),
                'plantRadiusM' => (int) config('driver_app.geofence.plant_radius_m'),
                'siteRadiusM'  => (int) config('driver_app.geofence.site_radius_m'),
            ],
            'stages'                  => [
                DriverAccount::TRUCK => $this->stageList(DriverAccount::TRUCK),
                DriverAccount::PUMP  => $this->stageList(DriverAccount::PUMP),
            ],
            'serverTime'              => ScheduleClock::now()->format('Y-m-d\TH:i:s'),
        ]);
    }

    private function stageList(string $type): array
    {
        $out = [];
        foreach (config("driver_app.stages.{$type}") as $key => [$label, $action]) {
            $out[] = ['key' => $key, 'label' => $label, 'actionLabel' => $action];
        }

        return $out;
    }

    public function me(Request $request)
    {
        return response()->json(['driver' => $this->account->profile($this->driver($request))]);
    }

    public function photo(Request $request)
    {
        return $this->guard(function () use ($request) {
            $this->check($request, ['photo' => ['required', 'image', 'max:5120']],
                ['photo.required' => 'Choose a photo.', 'photo.max' => 'The photo must be under 5 MB.']);

            $driver = $this->driver($request);
            $old = $driver->profile_photo_path;
            $driver->forceFill(['profile_photo_path' => $this->storeImage($request->file('photo'), 'profile')])->save();

            if ($old) {
                Storage::disk(config('driver_app.disk'))->delete($old);
            }

            return response()->json(['driver' => $this->account->profile($driver)]);
        });
    }

    public function vehicles(Request $request)
    {
        $driver = $this->driver($request);

        return response()->json([
            'vehicles' => $this->account->vehicles($driver),
            'selected' => $driver->active_vehicle_id ? ['type' => $driver->active_vehicle_type, 'id' => (int) $driver->active_vehicle_id] : null,
        ]);
    }

    public function selectVehicle(Request $request)
    {
        return $this->guard(function () use ($request) {
            $data = $this->check($request, [
                'type' => ['required', 'in:truck,pump'],
                'id'   => ['required', 'integer'],
            ]);

            $driver = $this->account->selectVehicle($this->driver($request), $data['type'], (int) $data['id']);

            return response()->json([
                'driver'   => $this->account->profile($driver),
                'vehicles' => $this->account->vehicles($driver),
            ]);
        });
    }

    public function registerDevice(Request $request)
    {
        return $this->guard(function () use ($request) {
            $data = $this->check($request, [
                'token'      => ['required', 'string', 'max:512'],
                'platform'   => ['nullable', 'in:android,ios'],
                'name'       => ['nullable', 'string', 'max:120'],
                'appVersion' => ['nullable', 'string', 'max:40'],
            ]);
            $driver = $this->driver($request);

            // A token moves to whoever signed in on that phone last.
            DriverDevice::updateOrCreate(['token' => $data['token']], [
                'driver_id'      => $driver->id,
                'user_id'        => $request->user()->id,
                'platform'       => $data['platform'] ?? null,
                'device_name'    => $data['name'] ?? null,
                'app_version'    => $data['appVersion'] ?? null,
                'status'         => 'Active',
                'last_used_at'   => now(),
                'invalidated_at' => null,
            ]);

            return response()->json(['success' => true]);
        });
    }

    public function removeDevice(Request $request)
    {
        return $this->guard(function () use ($request) {
            $data = $this->check($request, ['token' => ['required', 'string']]);
            DriverDevice::where('token', $data['token'])->where('driver_id', $this->driver($request)->id)->delete();

            return response()->json(['success' => true]);
        });
    }
}
