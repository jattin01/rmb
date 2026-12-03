<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One Wialon account per company: the token and which unit-name codes are mixers / pumps.
        if (! Schema::hasTable('wialon_settings')) {
            Schema::create('wialon_settings', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('group_company_id')->unique();
                $table->string('host')->nullable();
                $table->text('token')->nullable();
                $table->boolean('enabled')->default(false);
                $table->unsignedSmallInteger('silent_minutes')->default(5);
                $table->json('codes')->nullable();
                $table->timestamp('last_sync_at')->nullable();
                $table->boolean('last_sync_ok')->nullable();
                $table->string('last_sync_message', 500)->nullable();
                $table->timestamps();
            });
        }

        // The company's Wialon vehicles, linked to a mixer / pump by unit name.
        if (! Schema::hasTable('wialon_units')) {
            Schema::create('wialon_units', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('group_company_id');
                $table->unsignedBigInteger('wialon_id');
                $table->string('name');
                $table->string('name_key', 60)->nullable();
                $table->string('code', 20)->nullable();
                $table->string('plate', 60)->nullable();
                $table->string('vehicle_class', 60)->nullable();
                $table->string('brand')->nullable();
                $table->string('model')->nullable();
                $table->string('vehicle_type', 10)->nullable();        // mixer | pump
                $table->unsignedBigInteger('vehicle_id')->nullable();
                $table->string('link_source', 10)->nullable();         // auto | manual | unlinked
                $table->string('issue', 30)->nullable();               // duplicate_unit | duplicate_vehicle | no_match
                $table->decimal('last_lat', 10, 7)->nullable();
                $table->decimal('last_lng', 10, 7)->nullable();
                $table->unsignedSmallInteger('last_speed')->nullable();
                $table->unsignedSmallInteger('last_course')->nullable();
                $table->dateTime('last_position_at')->nullable();      // the position's own time (company clock)
                $table->timestamp('last_message_at')->nullable();
                $table->timestamp('synced_at')->nullable();
                $table->timestamp('removed_at')->nullable();
                $table->timestamps();
                $table->unique(['group_company_id', 'wialon_id']);
                $table->index(['group_company_id', 'vehicle_type', 'vehicle_id']);
            });
        }

        // Every new position stored for a vehicle on a live trip: history, stage evidence and no repeats.
        if (! Schema::hasTable('live_vehicle_positions')) {
            Schema::create('live_vehicle_positions', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('group_company_id');
                $table->string('vehicle_type', 10);                    // mixer | pump
                $table->unsignedBigInteger('vehicle_id');
                $table->unsignedBigInteger('wialon_id');
                $table->decimal('latitude', 10, 7);
                $table->decimal('longitude', 10, 7);
                $table->float('speed_kmh')->nullable();
                $table->unsignedSmallInteger('course')->nullable();
                $table->dateTime('recorded_at');                       // the position's own time (company clock)
                $table->timestamp('received_at')->nullable();
                $table->timestamps();
                $table->index(['vehicle_type', 'vehicle_id', 'recorded_at'], 'live_pos_vehicle_time');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('live_vehicle_positions');
        Schema::dropIfExists('wialon_units');
        Schema::dropIfExists('wialon_settings');
    }
};
