<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A stored Wialon position of a mixer / pump on a live trip (live_vehicle_positions). */
class LiveVehiclePosition extends Model
{
    protected $table = 'live_vehicle_positions';

    protected $guarded = ['id'];

    protected $casts = [
        'latitude'    => 'float',
        'longitude'   => 'float',
        'speed_kmh'   => 'float',
        'recorded_at' => 'datetime',
        'received_at' => 'datetime',
    ];
}
