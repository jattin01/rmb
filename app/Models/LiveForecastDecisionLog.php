<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Every approve or reject of the Production Manager on an action the forecast proposed (the history). */
class LiveForecastDecisionLog extends Model
{
    protected $table = 'live_forecast_decision_log';

    protected $guarded = ['id'];

    protected $casts = ['decided_at' => 'datetime'];

    public function decider()
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
