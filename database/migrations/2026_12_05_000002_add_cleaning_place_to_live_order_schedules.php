<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where a live truck trip is cleaned: site (pouring, cleaning, return) or plant (pouring, return, cleaning).
 * Dispatch chooses it on the trip; empty / site is how every trip ran until now.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('live_order_schedules', function (Blueprint $table) {
            $table->string('cleaning_place', 10)->default('site');
        });
    }

    public function down(): void
    {
        Schema::table('live_order_schedules', fn (Blueprint $table) => $table->dropColumn('cleaning_place'));
    }
};
