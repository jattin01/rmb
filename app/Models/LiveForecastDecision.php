<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** The Production Manager's decision on a proposed action of the forecast. Recorded only: the schedule is not changed by it. */
class LiveForecastDecision extends Model
{
    public const APPROVED = 'approved';
    public const REJECTED = 'rejected';

    protected $table = 'live_forecast_decisions';

    protected $guarded = ['id'];

    protected $casts = ['decided_at' => 'datetime'];

    public function decider()
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
