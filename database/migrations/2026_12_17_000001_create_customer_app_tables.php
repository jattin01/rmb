<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The customer app (/api/customer/v1) of the Optimizer: a customer signs in with the mobile number saved on his customer
 * record (no password, no sign-up, and no `users` row: the customers come from the ERP without a login).
 *
 *   customer_sign_ins        the code sent to the number (sign-in)
 *   customer_refresh_tokens  long lived token to get a new access token
 *   customer_devices         the phones signed in (Firebase push token)
 *   customer_notifications   the notification list of the app
 */
return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('customer_sign_ins')) {
            Schema::create('customer_sign_ins', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('customer_id')->index();
                $table->string('mobile_no', 30);
                $table->string('otp', 12);
                $table->string('verification_token', 80)->unique();
                $table->unsignedSmallInteger('resend_count')->default(0);
                $table->unsignedSmallInteger('attempt_count')->default(0);
                $table->dateTime('expires_at');
                $table->dateTime('locked_at')->nullable();
                $table->dateTime('used_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('customer_refresh_tokens')) {
            Schema::create('customer_refresh_tokens', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('customer_id')->index();
                $table->string('token', 64)->unique();      // sha256 of the token
                $table->dateTime('expires_at');
                $table->dateTime('revoked_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('customer_devices')) {
            Schema::create('customer_devices', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('customer_id')->index();
                $table->string('token', 512)->unique();
                $table->string('platform', 10)->nullable();
                $table->string('device_name', 120)->nullable();
                $table->string('app_version', 40)->nullable();
                $table->string('status', 10)->default('Active');
                $table->dateTime('last_used_at')->nullable();
                $table->dateTime('invalidated_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('customer_notifications')) {
            Schema::create('customer_notifications', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('customer_id')->index();
                $table->string('category', 40);
                $table->string('title', 160);
                $table->string('body', 1000);
                $table->unsignedBigInteger('order_id')->nullable()->index();
                $table->json('data')->nullable();
                $table->dateTime('read_at')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        foreach (['customer_notifications', 'customer_devices', 'customer_refresh_tokens', 'customer_sign_ins'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
