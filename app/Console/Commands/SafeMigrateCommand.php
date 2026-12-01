<?php

namespace App\Console\Commands;

use Illuminate\Database\Console\Migrations\MigrateCommand as LaravelMigrateCommand;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Migrations\DatabaseMigrationRepository;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Str;

/** Restricts Laravel's generic migration command to the dedicated runners. */
class SafeMigrateCommand extends LaravelMigrateCommand
{
    public function __construct()
    {
        parent::__construct(app('migrator'), app(Dispatcher::class));
    }

    public function handle()
    {
        $database = $this->option('database');
        $paths = $this->option('path') ?: [];
        $paths = is_array($paths) ? $paths : [$paths];

        if (!$database || !$paths || $this->option('schema-path') || $this->option('seed')) {
            $this->components->error('Use app:migrate-central or app:migrate-all-tenants; the mixed root migration path is disabled.');

            return self::FAILURE;
        }

        if (!in_array($database, ['central', 'tenant'], true)) {
            $this->components->error('Migrations may target only the central or tenant connection.');

            return self::FAILURE;
        }

        if ($database === 'central' && !config('migration.safe_central', false)) {
            $this->components->error('Central migrations must be run through app:migrate-central.');

            return self::FAILURE;
        }

        if ($database === 'tenant' && !config('migration.safe_tenant', false)) {
            $this->components->error('Tenant migrations must be run through the tenant migration runner.');

            return self::FAILURE;
        }

        $allowedRoot = realpath(database_path('migrations/' . $database));
        if (!$allowedRoot) {
            $this->components->error('The selected migration directory does not exist.');

            return self::FAILURE;
        }

        foreach ($paths as $path) {
            $resolved = realpath(Str::startsWith($path, [DIRECTORY_SEPARATOR, '\\\\']) ? $path : base_path($path));
            if (!$resolved || ($resolved !== $allowedRoot && !Str::startsWith($resolved, $allowedRoot . DIRECTORY_SEPARATOR))) {
                $this->components->error('Migration paths must remain inside database/migrations/' . $database . '.');

                return self::FAILURE;
            }
        }

        // Laravel normally binds one migration repository for the process.
        // Rebuild it for each guarded invocation so a central run cannot leave
        // a tenant invocation pointing at the central migration table (or vice versa).
        $migrationConfig = config('database.migrations', 'migrations');
        $migrationTable = is_array($migrationConfig)
            ? ($migrationConfig['table'] ?? 'migrations')
            : $migrationConfig;
        $resolver = app(ConnectionResolverInterface::class);
        $repository = new DatabaseMigrationRepository($resolver, $migrationTable);
        $this->migrator = new Migrator($repository, $resolver, app('files'), app(Dispatcher::class));

        return parent::handle();
    }
}
