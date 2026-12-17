<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** An ERP company code (RMBG, RMBR) and the company here its records belong to (erp_company_maps). */
class ErpCompanyMap extends Model
{
    protected $table = 'erp_company_maps';

    protected $guarded = ['id'];

    /** ERP company code => group company id (only the codes that are mapped). */
    public static function companyIds(): array
    {
        return static::query()->whereNotNull('group_company_id')->pluck('group_company_id', 'erp_company_code')->map(fn ($id) => (int) $id)->all();
    }
}
