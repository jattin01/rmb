<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** The refresh half of the app sign-in (Sanctum issues the access token). */
class RefreshToken extends Model
{
    protected $fillable = ['user_id', 'token', 'expires_at', 'revoked_at'];
    protected $casts = ['expires_at' => 'datetime', 'revoked_at' => 'datetime'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function isValid(): bool
    {
        return is_null($this->revoked_at) && $this->expires_at && $this->expires_at->isFuture();
    }
}
