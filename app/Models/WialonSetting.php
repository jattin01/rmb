<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A company's Wialon account (wialon_settings). The token is stored encrypted. */
class WialonSetting extends Model
{
    protected $table = 'wialon_settings';

    protected $guarded = ['id'];

    protected $hidden = ['token'];

    protected $casts = [
        'token'          => 'encrypted',
        'enabled'        => 'boolean',
        'auto_stages'    => 'boolean',
        'stage_forward'  => 'boolean',
        'stage_tolerance' => 'array',
        'codes'          => 'array',
        'last_sync_ok'   => 'boolean',
        'last_sync_at'   => 'datetime',
        'silent_minutes' => 'integer',
    ];

    public static function forCompany(int $companyId): ?self
    {
        return static::where('group_company_id', $companyId)->first();
    }

    public function apiHost(): string
    {
        return rtrim($this->host ?: (string) config('wialon.host'), '/');
    }

    /** Ready to read from Wialon: switched on and a token saved. */
    public function isReady(): bool
    {
        return $this->enabled && filled($this->token);
    }

    /** code => 'mixer' | 'pump' (the company's own choice, else the defaults). */
    public function codeMap(): array
    {
        return array_filter($this->codes ?: (array) config('wialon.default_codes'), fn ($v) => in_array($v, ['mixer', 'pump'], true));
    }
}
