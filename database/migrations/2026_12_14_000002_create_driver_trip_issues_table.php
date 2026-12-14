<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The problems a driver reports in the driver app (breakdown, running late, site not ready, accident, other). */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('driver_trip_issues')) {
            return;
        }
        Schema::create('driver_trip_issues', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('driver_id')->index();
            $table->string('trip_type', 10)->nullable()->comment('truck | pump');
            $table->unsignedBigInteger('trip_id')->nullable();
            $table->string('type', 20)->comment('breakdown | delay | site_not_ready | accident | other');
            $table->unsignedBigInteger('reason_id')->nullable();
            $table->string('remarks', 1000)->nullable();
            $table->unsignedSmallInteger('delay_minutes')->nullable();
            $table->json('photo_paths')->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->string('status', 10)->default('open')->comment('open | resolved');
            $table->dateTime('resolved_at')->nullable();
            $table->timestamps();
            $table->index(['driver_id', 'status'], 'dti_driver_status');
            $table->index(['trip_type', 'trip_id'], 'dti_trip');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('driver_trip_issues');
    }
};
