<?php

namespace App\Http\Controllers\CustomerApi;

use App\Http\Controllers\Controller;
use App\Models\CustomerDevice;
use Illuminate\Http\Request;

/**
 *   POST   devices   {token, platform?, name?, appVersion?}   register this phone for push
 *   DELETE devices   {token}                                   stop notifying this phone
 */
class DeviceController extends Controller
{
    use Concerns;

    public function store(Request $request)
    {
        return $this->guard(function () use ($request) {
            $data = $this->check($request, ['token' => ['required', 'string', 'max:512'], 'platform' => ['nullable', 'in:android,ios'],
                'name' => ['nullable', 'string', 'max:120'], 'appVersion' => ['nullable', 'string', 'max:40']]);

            $device = CustomerDevice::updateOrCreate(['token' => $data['token']], [
                'customer_id' => $this->customer($request)->id, 'platform' => $data['platform'] ?? null, 'device_name' => $data['name'] ?? null,
                'app_version' => $data['appVersion'] ?? null, 'status' => 'Active', 'last_used_at' => now(), 'invalidated_at' => null,
            ]);

            return response()->json(['id' => (string) $device->id, 'platform' => $device->platform, 'registered' => true]);
        });
    }

    public function destroy(Request $request)
    {
        return $this->guard(function () use ($request) {
            $data = $this->check($request, ['token' => ['required', 'string', 'max:512']]);
            CustomerDevice::where('token', $data['token'])->where('customer_id', $this->customer($request)->id)->delete();

            return response()->json(['success' => true]);
        });
    }
}
