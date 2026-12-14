<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A problem reported by a driver in the driver app. */
class DriverTripIssue extends Model
{
    public const TYPES = ['breakdown', 'delay', 'site_not_ready', 'accident', 'other'];

    protected $fillable = [
        'driver_id', 'trip_type', 'trip_id', 'type', 'reason_id', 'remarks', 'delay_minutes',
        'photo_paths', 'latitude', 'longitude', 'status', 'resolved_at',
    ];

    protected $casts = ['photo_paths' => 'array', 'resolved_at' => 'datetime'];
}
