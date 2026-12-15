<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pump installation as its own stage of a live pump trip:
 * qc -> travel -> insp -> install -> pouring -> cleaning -> return.
 *
 * The planner already works out the installation (order_pump_schedules.install_time / _start / _end, 2026_01_28), but the live
 * pump table had nowhere to keep it, so publishing dropped it. This adds planned_ / expected_ / actual_ install_time / _start /
 * _end to live_order_pump_schedules; publishing now copies the planned ones (Order::pump_schedule()).
 *
 * Existing live pump trips: one that is already pumping gets its install closed at the pour start (so it does not fall back
 * to "install"); one that has not started gets a planned install of the pump's installation time right after the site inspection, as the planner does.
 */
return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('live_order_pump_schedules')) {
            return;
        }

        Schema::table('live_order_pump_schedules', function (Blueprint $table) {
            foreach (['planned', 'expected', 'actual'] as $p) {
                if (! Schema::hasColumn('live_order_pump_schedules', "{$p}_install_time")) {
                    $table->integer("{$p}_install_time")->nullable()->after("{$p}_insp_end");
                    $table->dateTime("{$p}_install_start")->nullable()->after("{$p}_install_time");
                    $table->dateTime("{$p}_install_end")->nullable()->after("{$p}_install_start");
                }
            }
        });

        DB::table('live_order_pump_schedules')
            ->whereNotNull('actual_pouring_start')->whereNull('actual_install_end')
            ->update([
                'actual_install_start' => DB::raw('actual_pouring_start'),
                'actual_install_end'   => DB::raw('actual_pouring_start'),
                'actual_install_time'  => 0,
            ]);

        if (DB::getDriverName() === 'mysql') {
            // The planner puts the installation right after the site inspection (order_pump_schedules.install_start = insp_end).
            DB::statement('UPDATE live_order_pump_schedules l LEFT JOIN pumps p ON p.id = l.pump_id
                SET l.planned_install_time = COALESCE(p.installation_time, 10),
                    l.planned_install_start = l.planned_insp_end,
                    l.planned_install_end = DATE_ADD(l.planned_insp_end, INTERVAL COALESCE(p.installation_time, 10) MINUTE)
                WHERE l.actual_pouring_start IS NULL AND l.planned_insp_end IS NOT NULL AND l.planned_install_start IS NULL');
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('live_order_pump_schedules')) {
            return;
        }

        Schema::table('live_order_pump_schedules', function (Blueprint $table) {
            foreach (['planned', 'expected', 'actual'] as $p) {
                foreach (['time', 'start', 'end'] as $c) {
                    if (Schema::hasColumn('live_order_pump_schedules', "{$p}_install_{$c}")) {
                        $table->dropColumn("{$p}_install_{$c}");
                    }
                }
            }
        });
    }
};
