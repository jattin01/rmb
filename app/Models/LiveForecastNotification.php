<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A notification of the live forecast for one user (shown in the bell of the header). */
class LiveForecastNotification extends Model
{
    public const LATE = 'late';
    public const DECISION = 'decision';
    public const DECLINED = 'declined';
    public const ISSUE = 'issue';
    public const REJECTION = 'rejection';

    protected $table = 'live_forecast_notifications';

    protected $guarded = ['id'];

    protected $casts = ['read_at' => 'datetime'];
}
