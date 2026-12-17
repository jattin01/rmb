<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A record the ERP gave (erp_records) and the customer, project or product here it is linked to. */
class ErpRecord extends Model
{
    protected $table = 'erp_records';

    protected $guarded = ['id'];

    protected $casts = [
        'data'          => 'array',
        'first_seen_at' => 'datetime',
        'last_seen_at'  => 'datetime',
        'removed_at'    => 'datetime',
    ];

    /** For each resource: the kind of local record, its model, and the column that holds its name. */
    public const LOCAL = [
        'customers'    => ['customer', Customer::class, 'name'],
        'projects'     => ['project', CustomerProject::class, 'name'],
        'mixes'        => ['product', Product::class, 'name'],
        'truck-mixers' => ['mixer', TransitMixer::class, 'truck_name'],
        'pumps'        => ['pump', Pump::class, 'pump_name'],
    ];

    /** Trucks and pumps: the ERP gives no company for them, only station codes. */
    public const FLEET = ['truck-mixers', 'pumps'];

    public function scopeLive($query)
    {
        return $query->whereNull('removed_at');
    }

    public function scopeUnlinked($query)
    {
        return $query->whereNull('local_id');
    }

    public function isLinked(): bool
    {
        return $this->local_id !== null;
    }
}
