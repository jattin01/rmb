<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** The refresh half of the customer app sign-in (Sanctum issues the access token). The token is kept as a sha256 hash. */
class CustomerRefreshToken extends Model
{
    protected $fillable = ['customer_id', 'token', 'expires_at', 'revoked_at'];

    protected $casts = ['expires_at' => 'datetime', 'revoked_at' => 'datetime'];

    public function isValid(): bool
    {
        return is_null($this->revoked_at) && $this->expires_at && $this->expires_at->isFuture();
    }
}
