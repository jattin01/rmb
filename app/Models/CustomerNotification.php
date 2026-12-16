<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One row in the customer app's notification list. */
class CustomerNotification extends Model
{
    protected $fillable = ['customer_id', 'category', 'title', 'body', 'order_id', 'data', 'read_at'];

    protected $casts = ['data' => 'array', 'read_at' => 'datetime'];
}
