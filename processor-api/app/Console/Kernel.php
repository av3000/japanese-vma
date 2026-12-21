<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * The Artisan commands provided by your application.
     *
     * @var array
     */
    protected $commands = [
        //
    ];

    /**
     * Define the application's command schedule.
     *
     * @return void
     */
    protected function schedule(Schedule $schedule)
    {
        // Terminal-state guarantee for article processing (issue #245): a job killed by a
        // timeout, OOM or worker restart cannot update its processing_states row itself.
        $schedule->command('article-processing:sweep-stale')
            ->everyFiveMinutes()
            ->withoutOverlapping();

        // Revoked and expired tokens, refresh tokens and authorization codes are deleted after seven
        // days of retention. Every renewal of a connected assistant leaves a revoked pair behind.
        $schedule->command('passport:purge')
            ->dailyAt('03:30')
            ->withoutOverlapping();
    }

    /**
     * Register the commands for the application.
     *
     * @return void
     */
    protected function commands()
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
