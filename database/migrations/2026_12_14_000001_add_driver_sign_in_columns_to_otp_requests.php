<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The driver app sign-in (/api/driver/v1/auth) keeps one row per code: a token to find it, resend and wrong-code counters. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('otp_requests', function (Blueprint $table) {
            if (! Schema::hasColumn('otp_requests', 'verification_token')) {
                $table->string('verification_token', 64)->nullable()->index('otp_verification_token');
            }
            if (! Schema::hasColumn('otp_requests', 'channel')) {
                $table->string('channel', 10)->nullable();
            }
            if (! Schema::hasColumn('otp_requests', 'resend_count')) {
                $table->unsignedInteger('resend_count')->default(0);
            }
            if (! Schema::hasColumn('otp_requests', 'attempt_count')) {
                $table->unsignedInteger('attempt_count')->default(0);
            }
            if (! Schema::hasColumn('otp_requests', 'locked_at')) {
                $table->dateTime('locked_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('otp_requests', function (Blueprint $table) {
            foreach (['verification_token', 'channel', 'resend_count', 'attempt_count', 'locked_at'] as $c) {
                if (Schema::hasColumn('otp_requests', $c)) {
                    $table->dropColumn($c);
                }
            }
        });
    }
};
