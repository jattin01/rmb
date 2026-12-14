<?php

namespace App\Services\DriverApp;

use Illuminate\Support\Facades\Storage;

/** Public URLs for the files the driver app uploads (profile photos). */
class DriverFiles
{
    public static function url(?string $path): ?string
    {
        if (! $path) {
            return null;
        }

        $disk = config('driver_app.disk');
        if (config("filesystems.disks.{$disk}.driver") !== 'local' || ! str_starts_with($path, 'driver-app/')) {
            return Storage::disk($disk)->url($path);
        }

        return url('storage/' . $path);
    }
}
