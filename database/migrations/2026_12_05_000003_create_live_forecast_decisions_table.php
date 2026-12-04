<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The Production Manager's decision (approved / rejected) on the action the forecast proposes for a live order. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('live_forecast_decisions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('group_company_id');
            $table->unsignedBigInteger('order_id');
            $table->string('action_key', 120);
            $table->text('action_text');
            $table->string('status', 10);                 // approved | rejected
            $table->unsignedBigInteger('decided_by');
            $table->dateTime('decided_at');
            $table->string('note')->nullable();
            $table->timestamps();
            $table->unique(['order_id', 'action_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('live_forecast_decisions');
    }
};
