<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The notifications of the live forecast (a trip is late: the Production Manager is told; a decision was made: Dispatch is told)
 * and the log of every decision (the table live_forecast_decisions keeps only the latest one per action).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('live_forecast_notifications', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('group_company_id');
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('user_id');          // who is told
            $table->string('type', 12);                     // late | decision
            $table->string('action_key', 120);
            $table->string('title');
            $table->text('body');
            $table->string('url')->nullable();
            $table->dateTime('read_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'read_at'], 'lfn_user_read');
            // A late trip tells a person once per proposed action; a decision is told every time it is made.
            $table->index(['user_id', 'order_id', 'type', 'action_key'], 'lfn_lookup');
        });

        Schema::create('live_forecast_decision_log', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('group_company_id');
            $table->unsignedBigInteger('order_id');
            $table->string('action_key', 120);
            $table->text('action_text');
            $table->string('status', 10);                   // approved | rejected
            $table->unsignedBigInteger('decided_by');
            $table->dateTime('decided_at');
            $table->string('note')->nullable();
            $table->timestamps();
            $table->index(['order_id', 'decided_at'], 'lfdl_order_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('live_forecast_notifications');
        Schema::dropIfExists('live_forecast_decision_log');
    }
};
