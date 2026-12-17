<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The ERP's trucks and pumps have no company, only station and division codes: which company (and plant) each
        // station code belongs to is chosen in Settings > ERP.
        if (! Schema::hasTable('erp_station_maps')) {
            Schema::create('erp_station_maps', function (Blueprint $table) {
                $table->id();
                $table->string('station_code', 15)->unique();
                $table->unsignedBigInteger('group_company_id')->nullable();
                $table->unsignedBigInteger('company_location_id')->nullable();   // the plant
                $table->timestamps();
            });
        }

        // Which ERP field holds the fleet number the drivers and planners use (TM-100): chosen once the values are seen.
        if (Schema::hasTable('erp_settings') && ! Schema::hasColumn('erp_settings', 'fleet_number_field')) {
            Schema::table('erp_settings', function (Blueprint $table) {
                $table->string('fleet_number_field', 40)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('erp_settings', 'fleet_number_field')) {
            Schema::table('erp_settings', fn (Blueprint $table) => $table->dropColumn('fleet_number_field'));
        }
        Schema::dropIfExists('erp_station_maps');
    }
};
