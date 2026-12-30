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
        \App\Console\Commands\SendPortalCredentials::class,
    ];

    /**
     * Define the application's command schedule.
     */
    protected function schedule(Schedule $schedule)
    {
        $schedule->command('disable:expired-students')->dailyAt('00:00');

        // Promote Class: the old class closes on the start date
        $schedule->command('classes:apply-promotions')->hourly();

        $schedule->command('backup:database')
            ->dailyAt('20:00')
            ->timezone('Asia/Colombo');

        // Student photos / uploads -> Cloudflare R2 (only new and changed
        // files). Does nothing until BACKUP_R2_* is set.
        $schedule->command('backup:files')
            ->dailyAt('02:45')
            ->timezone('Asia/Colombo')
            ->withoutOverlapping(120)
            ->when(fn () => \App\Services\Backup\FileBackupService::configured());

        // Offline payments: the copy of the payment screen the computers
        // download (payments in between come with the "changes" call)
        $schedule->command('offline:payment-pack')
            ->everyTenMinutes()
            ->withoutOverlapping(30)
            ->runInBackground();
    }

    /**
     * Register the commands for the application.
     */
    protected function commands()
    {
        $this->load(__DIR__ . '/Commands');

        require base_path('routes/console.php');
    }
}
