<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A raw GPS point sent by the driver app. */
class DriverLocationPing extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'driver_id', 'vehicle_type', 'vehicle_id', 'trip_id',
        'latitude', 'longitude', 'speed', 'heading', 'accuracy', 'recorded_at',
    ];

    protected $casts = ['recorded_at' => 'datetime'];
}
