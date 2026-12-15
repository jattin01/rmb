<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** What the QC technician recorded on a trip stage (qc or insp): slump, temperature, cubes, remarks. */
class LiveTripQcReading extends Model
{
    protected $table = 'live_trip_qc_readings';

    protected $fillable = [
        'group_company_id', 'trip_type', 'trip_id', 'stage', 'driver_id',
        'slump_mm', 'temperature_c', 'cubes', 'remarks', 'recorded_at',
    ];

    protected $casts = ['recorded_at' => 'datetime', 'slump_mm' => 'float', 'temperature_c' => 'float', 'cubes' => 'integer'];
}
