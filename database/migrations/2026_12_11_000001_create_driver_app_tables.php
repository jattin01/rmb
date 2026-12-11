<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tables and columns of the driver app API (/api/driver/v1), the same app the Cash order app uses.
 *
 *   drivers.active_vehicle_*       the truck or pump the driver works on today (picked in the app after sign-in)
 *   live_order_*schedules.driver_response*   accept / decline of an assigned trip (null = not answered)
 *   driver_devices                 FCM tokens per driver phone
 *   driver_notifications           the notification list of the app
 *   driver_location_pings          raw GPS points sent by the app
 *   refresh_tokens                 the refresh half of the sign-in (Sanctum issues the access token)
 *
 * Every step is guarded, so it can be run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('drivers')) {
            Schema::table('drivers', function (Blueprint $table) {
                if (! Schema::hasColumn('drivers', 'active_vehicle_type')) {
                    $table->string('active_vehicle_type', 10)->nullable()->comment('truck | pump');
                }
                if (! Schema::hasColumn('drivers', 'active_vehicle_id')) {
                    $table->unsignedBigInteger('active_vehicle_id')->nullable();
                }
                if (! Schema::hasColumn('drivers', 'active_vehicle_since')) {
                    $table->dateTime('active_vehicle_since')->nullable();
                }
                if (! Schema::hasColumn('drivers', 'last_seen_at')) {
                    $table->dateTime('last_seen_at')->nullable();
                }
                if (! Schema::hasColumn('drivers', 'profile_photo_path')) {
                    $table->string('profile_photo_path')->nullable();
                }
            });
        }

        foreach (['live_order_schedules', 'live_order_pump_schedules'] as $tripTable) {
            if (! Schema::hasTable($tripTable)) {
                continue;
            }
            Schema::table($tripTable, function (Blueprint $table) use ($tripTable) {
                if (! Schema::hasColumn($tripTable, 'driver_response')) {
                    $table->string('driver_response', 10)->nullable()->comment('accepted | declined');
                }
                if (! Schema::hasColumn($tripTable, 'driver_responded_at')) {
                    $table->dateTime('driver_responded_at')->nullable();
                }
                if (! Schema::hasColumn($tripTable, 'driver_decline_reason')) {
                    $table->string('driver_decline_reason', 500)->nullable();
                }
            });
        }

        if (! Schema::hasTable('refresh_tokens')) {
            Schema::create('refresh_tokens', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('user_id')->index();
                $table->string('token', 100)->unique();
                $table->timestamp('expires_at')->nullable();
                $table->timestamp('revoked_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('driver_devices')) {
            Schema::create('driver_devices', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('driver_id')->index();
                $table->unsignedBigInteger('user_id')->nullable()->index();
                $table->string('token', 512)->unique();
                $table->string('platform', 20)->nullable()->comment('android | ios');
                $table->string('device_name')->nullable();
                $table->string('app_version', 40)->nullable();
                $table->string('status', 20)->default('Active');
                $table->timestamp('last_used_at')->nullable();
                $table->timestamp('invalidated_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('driver_notifications')) {
            Schema::create('driver_notifications', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('driver_id')->index();
                $table->string('category', 40)->default('general');
                $table->string('title');
                $table->string('body', 1000);
                $table->string('trip_type', 10)->nullable();
                $table->unsignedBigInteger('trip_id')->nullable();
                $table->json('data')->nullable();
                $table->timestamp('read_at')->nullable();
                $table->timestamps();
                $table->index(['driver_id', 'read_at'], 'dn_driver_read');
            });
        }

        if (! Schema::hasTable('driver_location_pings')) {
            Schema::create('driver_location_pings', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('driver_id');
                $table->string('vehicle_type', 10)->nullable();
                $table->unsignedBigInteger('vehicle_id')->nullable();
                $table->unsignedBigInteger('trip_id')->nullable()->index();
                $table->decimal('latitude', 10, 7);
                $table->decimal('longitude', 10, 7);
                $table->decimal('speed', 7, 2)->nullable()->comment('m/s');
                $table->decimal('heading', 6, 2)->nullable();
                $table->decimal('accuracy', 8, 2)->nullable()->comment('metres');
                $table->dateTime('recorded_at');
                $table->timestamp('created_at')->nullable();
                $table->index(['driver_id', 'recorded_at'], 'dlp_driver_at');
            });
        }
    }

    public function down(): void
    {
        foreach (['driver_location_pings', 'driver_notifications', 'driver_devices', 'refresh_tokens'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
