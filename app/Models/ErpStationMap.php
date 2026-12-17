<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** An ERP station code and the company (and plant) here it belongs to (erp_station_maps). */
class ErpStationMap extends Model
{
    protected $table = 'erp_station_maps';

    protected $guarded = ['id'];

    /** station code => group company id (only the stations that are mapped to a company). */
    public static function companyIds(): array
    {
        return static::query()->whereNotNull('group_company_id')->pluck('group_company_id', 'station_code')->map(fn ($id) => (int) $id)->all();
    }
}
