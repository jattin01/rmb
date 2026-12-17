<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** The one ERP connection (erp_settings). The key is stored encrypted and is never sent to a page. */
class ErpSetting extends Model
{
    protected $table = 'erp_settings';

    protected $guarded = ['id'];

    protected $hidden = ['api_key'];

    protected $casts = [
        'api_key'          => 'encrypted',
        'enabled'          => 'boolean',
        'last_test_ok'     => 'boolean',
        'last_test_at'     => 'datetime',
        'last_test_counts' => 'array',
        'last_sync_ok'     => 'boolean',
        'last_sync_at'     => 'datetime',
    ];

    /** The saved row, or a new unsaved one. */
    public static function current(): self
    {
        return static::query()->first() ?? new static(['enabled' => false]);
    }

    public function baseUrl(): string
    {
        return rtrim((string) ($this->base_url ?: config('erp.base_url')), '/');
    }

    /** The key saved here, else the one in .env. */
    public function key(): string
    {
        return (string) (filled($this->api_key) ? $this->api_key : config('erp.api_key'));
    }

    public function hasKey(): bool
    {
        return $this->key() !== '';
    }
}
