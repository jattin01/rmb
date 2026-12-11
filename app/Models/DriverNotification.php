<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One row in the driver app's notification list. */
class DriverNotification extends Model
{
    protected $fillable = ['driver_id', 'category', 'title', 'body', 'trip_type', 'trip_id', 'data', 'read_at'];

    protected $casts = ['data' => 'array', 'read_at' => 'datetime'];
}
