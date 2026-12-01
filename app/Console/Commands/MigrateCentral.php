<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Throwable;

class MigrateCentral extends Command
{
    use ConfirmableTrait;

    protected $signature = 'app:migrate-central {--force : Run without the production confirmation prompt}';

    protected $description = 'Run only central database migrations from database/migrations/central.';

    public function handle(): int
    {
        if (!$this->option('force') && !$this->confirmToProceed()) {
            return self::FAILURE;
        }

        try {
            $connection = DB::connection('central');
            $connection->getPdo();
            $this->info('Central database: ' . $connection->getDatabaseName());

            $previousFlag = config('migration.safe_central', false);
            $previousHistory = config('database.migrations', 'migrations');
            config([
                'migration.safe_central' => true,
                'database.migrations' => 'migrations',
            ]);

            try {
                $exitCode = Artisan::call('migrate', [
                    '--database' => 'central',
                    '--path' => 'database/migrations/central',
                    '--force' => true,
                ]);
                $this->output->write(Artisan::output());
            } finally {
                config([
                    'migration.safe_central' => $previousFlag,
                    'database.migrations' => $previousHistory,
                ]);
            }

            return $exitCode === self::SUCCESS ? self::SUCCESS : self::FAILURE;
        } catch (Throwable $exception) {
            report($exception);
            $this->error('Central migrations failed. Review the application log for details.');

            return self::FAILURE;
        }
    }
}
