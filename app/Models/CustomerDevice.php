<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** An FCM token for a customer's phone. */
class CustomerDevice extends Model
{
    protected $fillable = ['customer_id', 'token', 'platform', 'device_name', 'app_version', 'status', 'last_used_at', 'invalidated_at'];

    protected $casts = ['last_used_at' => 'datetime', 'invalidated_at' => 'datetime'];
}
