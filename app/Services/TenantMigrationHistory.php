<?php

namespace App\Services;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/** Keeps tenant migration history separate while preserving legacy records. */
class TenantMigrationHistory
{
    public const TABLE = 'tenant_migrations';

    public function prepare(Connection $tenant): void
    {
        if ($tenant->getName() !== 'tenant' || !$tenant->getDatabaseName()) {
            throw new RuntimeException('A resolved tenant database connection is required.');
        }

        $central = DB::connection('central');
        if ($tenant->getDriverName() === 'mysql'
            && $central->getDriverName() === 'mysql'
            && strcasecmp($tenant->getDatabaseName(), $central->getDatabaseName()) === 0
            && strcasecmp((string) $tenant->getConfig('host'), (string) $central->getConfig('host')) === 0
            && (int) $tenant->getConfig('port') === (int) $central->getConfig('port')) {
            throw new RuntimeException('Tenant migration target resolves to the central database.');
        }

        $schema = Schema::connection('tenant');
        if (!$schema->hasTable(self::TABLE)) {
            $schema->create(self::TABLE, function ($table) {
                $table->bigIncrements('id');
                $table->string('migration');
                $table->unsignedInteger('batch');
            });
        }

        // Older provisioning wrote `.php` into one migration history value,
        // although Laravel's repository uses the filename without it. Repair
        // that compatibility row in place so it is not executed again.
        foreach ($tenant->table(self::TABLE)->where('migration', 'like', '%.php')->get(['id', 'migration']) as $row) {
            $normalized = preg_replace('/\.php$/i', '', (string) $row->migration);
            if ($tenant->table(self::TABLE)->where('migration', $normalized)->exists()) {
                // Both values identify the same migration; retain one record.
                $tenant->table(self::TABLE)->where('id', $row->id)->delete();
                continue;
            }
            $tenant->table(self::TABLE)->where('id', $row->id)->update(['migration' => $normalized]);
        }

        // Existing installations may have tenant history in Laravel's default
        // `migrations` table. Copy only missing rows; retain the source table.
        if ($schema->hasTable('migrations')) {
            $source = $tenant->table('migrations');
            if ($schema->hasColumn('migrations', 'migration') && $schema->hasColumn('migrations', 'batch')) {
                $source->orderBy('id')->chunk(500, function ($rows) use ($tenant) {
                    foreach ($rows as $row) {
                        // Some legacy runners stored the filename extension
                        // in the history value. Laravel's migration repository
                        // stores the basename without `.php`; normalize while
                        // preserving the old source table and batch.
                        $migrationName = preg_replace('/\.php$/i', '', (string) $row->migration);
                        $exists = $tenant->table(self::TABLE)
                            ->where('migration', $migrationName)
                            ->exists();
                        if (!$exists) {
                            $tenant->table(self::TABLE)->insert([
                                'migration' => $migrationName,
                                'batch' => $row->batch,
                            ]);
                        }
                    }
                });
            }
        }
    }
}
