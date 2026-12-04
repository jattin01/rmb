<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What happens to a stage nobody updates (Settings > GPS (Wialon)):
 *  - stage_forward: off = the stage waits for GPS or Dispatch (as before); on = it moves on by itself after its planned time plus a tolerance.
 *  - stage_tolerance: minutes per stage; a stage without a number never moves on by itself.
 *  - forecast_auto: how the forecast counts a stage that moved on by itself: "plan" keeps its planned time, "count" counts it as the real time.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wialon_settings', function (Blueprint $table) {
            $table->boolean('stage_forward')->default(false);
            $table->json('stage_tolerance')->nullable();
            $table->string('forecast_auto', 10)->default('plan');
        });
    }

    public function down(): void
    {
        Schema::table('wialon_settings', fn (Blueprint $table) => $table->dropColumn(['stage_forward', 'stage_tolerance', 'forecast_auto']));
    }
};
