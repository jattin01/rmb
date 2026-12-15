<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The QC technician of the driver app.
 *
 *  - live_trip_qc_readings: what the QC technician records on a trip: slump (mm), concrete temperature (C), cubes taken, remarks.
 */
return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('live_trip_qc_readings')) {
            Schema::create('live_trip_qc_readings', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('group_company_id')->nullable()->index();
                $table->string('trip_type', 10);                 // truck | pump
                $table->unsignedBigInteger('trip_id');
                $table->string('stage', 10);                     // qc | insp
                $table->unsignedBigInteger('driver_id')->nullable();   // the technician (drivers.id)
                $table->decimal('slump_mm', 6, 1)->nullable();
                $table->decimal('temperature_c', 4, 1)->nullable();
                $table->unsignedSmallInteger('cubes')->nullable();
                $table->string('remarks', 500)->nullable();
                $table->dateTime('recorded_at');
                $table->timestamps();
                $table->index(['trip_type', 'trip_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('live_trip_qc_readings');
    }
};
