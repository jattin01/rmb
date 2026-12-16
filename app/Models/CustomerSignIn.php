<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** The code sent to a customer's mobile number for the customer app sign-in. */
class CustomerSignIn extends Model
{
    protected $fillable = ['customer_id', 'mobile_no', 'otp', 'verification_token', 'resend_count', 'attempt_count', 'expires_at', 'locked_at', 'used_at'];

    protected $casts = ['expires_at' => 'datetime', 'locked_at' => 'datetime', 'used_at' => 'datetime'];
}
