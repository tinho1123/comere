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
        $schedule->command('favored:remind-due-dates')->dailyAt('08:00');
        $schedule->command('fiscal:transmit-pending')->everyFiveMinutes()->withoutOverlapping();
        $schedule->command('fiscal:fetch-incoming')->everyFiveMinutes()->withoutOverlapping();
        $schedule->command('fiscal:alert')->everyFifteenMinutes()->withoutOverlapping();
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
