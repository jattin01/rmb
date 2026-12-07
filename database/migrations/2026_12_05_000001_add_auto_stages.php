<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stages that change by themselves from the GPS position.
 *  - wialon_settings: the switch per company and the default radius of a plant / project site.
 *  - company_locations (plants) and customer_project_sites: the radius of that place, empty = the default.
 *  - live_trip_stage_events: every stage start / end of a live trip, with where it came from (gps, admin, auto, driver).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wialon_settings', function (Blueprint $table) {
            $table->boolean('auto_stages')->default(false);
            $table->unsignedInteger('plant_radius_m')->nullable();
            $table->unsignedInteger('site_radius_m')->nullable();
        });
        Schema::table('company_locations', function (Blueprint $table) {
            $table->unsignedInteger('radius_m')->nullable();
        });
        Schema::table('customer_project_sites', function (Blueprint $table) {
            $table->unsignedInteger('radius_m')->nullable();
        });
        Schema::create('live_trip_stage_events', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('group_company_id');
            $table->string('trip_type', 10)->default('truck');   // truck | pump
            $table->unsignedBigInteger('trip_id');
            $table->string('stage', 20);                         // loading, qc, travel, insp, pouring, cleaning, return
            $table->string('kind', 10);                          // start | end
            $table->dateTime('at');
            $table->string('source', 10);                        // gps | admin | auto | driver
            $table->boolean('applied')->default(true);           // false: it came too late, the stage was already recorded
            $table->string('note')->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->timestamps();
            $table->index(['trip_type', 'trip_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('live_trip_stage_events');
        Schema::table('customer_project_sites', fn (Blueprint $t) => $t->dropColumn('radius_m'));
        Schema::table('company_locations', fn (Blueprint $t) => $t->dropColumn('radius_m'));
        Schema::table('wialon_settings', fn (Blueprint $t) => $t->dropColumn(['auto_stages', 'plant_radius_m', 'site_radius_m']));
    }
};
