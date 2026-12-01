<?php

namespace App\Services;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

class TenantMigrationRunner
{
    public function __construct(private TenantMigrationHistory $history) {}

    public function migrateCurrentTenant(): int
    {
        $tenant = DB::connection('tenant');
        $tenant->getPdo();
        if (!$tenant->getDatabaseName()) {
            throw new \RuntimeException('Tenant connection has no selected database.');
        }

        $previousHistory = config('database.migrations', 'migrations');
        $previousFlag = config('migration.safe_tenant', false);
        $this->history->prepare($tenant);
        config([
            'database.migrations' => TenantMigrationHistory::TABLE,
            'migration.safe_tenant' => true,
        ]);

        try {
            $exitCode = Artisan::call('migrate', [
                '--database' => 'tenant',
                '--path' => 'database/migrations/tenant',
                '--force' => true,
            ]);

            return $exitCode;
        } finally {
            config([
                'database.migrations' => $previousHistory,
                'migration.safe_tenant' => $previousFlag,
            ]);
        }
    }
}
