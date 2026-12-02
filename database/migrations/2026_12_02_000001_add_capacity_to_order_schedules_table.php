<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Publish copies every column of selected_order_schedules into order_schedules.
 * selected_order_schedules got a `capacity` column (2026_03_05 migration) but
 * order_schedules did not, so publishing failed with
 * "Unknown column 'capacity' in 'field list'".
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('order_schedules', 'capacity')) {
            Schema::table('order_schedules', function (Blueprint $table) {
                $table->integer('capacity')->nullable()->after('batching_qty');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('order_schedules', 'capacity')) {
            Schema::table('order_schedules', function (Blueprint $table) {
                $table->dropColumn('capacity');
            });
        }
    }
};
