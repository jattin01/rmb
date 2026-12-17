<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     */
    protected function schedule(Schedule $schedule): void
    {
        // $schedule->command('inspire')->hourly();

        // Wialon GPS: the vehicle list, and the positions of the vehicles on live trips.
        $schedule->command('wialon:sync')->cron('*/' . max(1, (int) config('wialon.sync_minutes', 15)) . ' * * * *')->withoutOverlapping();
        $schedule->command('wialon:positions')->everyThirtySeconds()->withoutOverlapping();
        // The ERP (RMB): customers, projects and mixes, in full, every few hours (only when switched on in Settings > ERP).
        $schedule->command('erp:sync')->everyThreeHours()->withoutOverlapping();
        // The live forecast: the Production Manager is told when a trip is late and an action is proposed.
        $schedule->command('forecast:notify')->everyMinute()->withoutOverlapping();
        // The driver app: new, changed and cancelled trips in the notification list of each driver.
        $schedule->command('driver:notify')->everyMinute()->withoutOverlapping();
        $schedule->command('customer:notify')->everyMinute()->withoutOverlapping();
        // Stages nobody updated move on by themselves, for the companies that chose it (Settings > GPS (Wialon)).
        if (config('wialon.auto_stages_enabled')) {
            $schedule->command('wialon:forward')->everyThirtySeconds()->withoutOverlapping();
        }
    }

    /**
     * Register the commands for the application.
     */
    protected function commands(): void
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
