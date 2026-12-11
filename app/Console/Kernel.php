<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class Kernel extends ConsoleKernel
{
    public function handle($input, $output = null)
    {
        if ($input instanceof InputInterface
            && in_array($input->getFirstArgument(), [
                'migrate:fresh',
                'migrate:refresh',
                'migrate:reset',
                'migrate:rollback',
                'migrate:install',
                'db:wipe',
            ], true)) {
            if ($output instanceof OutputInterface) {
                $output->writeln('<error>Destructive migration commands are disabled. Use the reviewed central or tenant migration workflow.</error>');
            }

            return 1;
        }

        return parent::handle($input, $output);
    }

    /**
     * Define the application's command schedule.
     */
    protected function schedule(Schedule $schedule): void
    {
        $schedule->command('cart:send-abandoned-reminders')->everyFiveMinutes()->withoutOverlapping();
        // Settings > Miscellaneous > Product Review Emails.
        $schedule->command('reviews:send-review-requests')->hourly()->withoutOverlapping();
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
