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

    /** The local model of each resource. */
    public const LOCAL = ['customers' => ['customer', Customer::class], 'projects' => ['project', CustomerProject::class], 'mixes' => ['product', Product::class]];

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
