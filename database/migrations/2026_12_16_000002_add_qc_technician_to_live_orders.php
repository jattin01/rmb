<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The QC technician Dispatch assigned to a live order (drivers.id of a driver whose role is qc_technician).
 * The technician sees only the orders assigned to him (driver_app.qc.only_assigned).
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('live_orders') && ! Schema::hasColumn('live_orders', 'qc_technician_id')) {
            Schema::table('live_orders', function (Blueprint $table) {
                $table->unsignedBigInteger('qc_technician_id')->nullable()->after('is_technician_required')->index();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('live_orders', 'qc_technician_id')) {
            Schema::table('live_orders', fn (Blueprint $table) => $table->dropColumn('qc_technician_id'));
        }
    }
};
