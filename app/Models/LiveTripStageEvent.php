<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One stage start / end of a live trip and where it came from: gps, admin, auto (planned time passed) or driver. */
class LiveTripStageEvent extends Model
{
    public const GPS = 'gps';
    public const ADMIN = 'admin';
    public const AUTO = 'auto';
    public const DRIVER = 'driver';

    protected $table = 'live_trip_stage_events';

    protected $guarded = ['id'];

    protected $casts = ['at' => 'datetime', 'applied' => 'boolean'];
}
