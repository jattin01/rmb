<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One vehicle of the company's Wialon account (wialon_units), linked to a mixer / pump by name. */
class WialonUnit extends Model
{
    protected $table = 'wialon_units';

    protected $guarded = ['id'];

    protected $casts = [
        'last_position_at' => 'datetime',
        'last_message_at'  => 'datetime',
        'synced_at'        => 'datetime',
        'removed_at'       => 'datetime',
    ];

    public function scopeForCompany($query, int $companyId)
    {
        return $query->where('group_company_id', $companyId);
    }
}
