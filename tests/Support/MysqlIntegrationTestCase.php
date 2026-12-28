<?php

namespace Tests\Support;

use App\Services\TenantMigrationRunner;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PDO;
use Tests\TestCase;

/**
 * Integration tests against a real MySQL/MariaDB server with the real
 * central and tenant migrations (the tenant schema is MySQL-only SQL).
 *
 * Opt-in: skipped unless NTS_MYSQL_TEST_PORT is set. Only databases named
 * nts_test_* on 127.0.0.1 are ever touched; they are dropped and rebuilt
 * once per test process. Never point this at a shared or production server.
 *
 *   NTS_MYSQL_TEST_PORT=33307 [NTS_MYSQL_TEST_USER=root NTS_MYSQL_TEST_PASSWORD=] php artisan test --group=mysql
 */
abstract class MysqlIntegrationTestCase extends TestCase
{
    protected const CENTRAL_DB = 'nts_test_central';
    protected const TENANT_DB = 'nts_test_tenant';
    // Pre-tenancy single database; some central migrations copy from it.
    protected const LEGACY_DB = 'nts_test_legacy';

    private static bool $migrated = false;

    protected function setUp(): void
    {
        parent::setUp();

        $port = getenv('NTS_MYSQL_TEST_PORT');
        if (!$port) {
            $this->markTestSkipped('Set NTS_MYSQL_TEST_PORT to run MySQL integration tests.');
        }

        $connection = [
            'driver' => 'mysql',
            'host' => '127.0.0.1',
            'port' => $port,
            'username' => getenv('NTS_MYSQL_TEST_USER') ?: 'root',
            'password' => getenv('NTS_MYSQL_TEST_PASSWORD') ?: '',
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
            'strict' => true,
            'engine' => null,
        ];

        config([
            'database.connections.central' => $connection + ['database' => self::CENTRAL_DB],
            'database.connections.tenant' => $connection + ['database' => self::TENANT_DB],
            'database.connections.mysql' => $connection + ['database' => self::LEGACY_DB],
            'database.default' => 'tenant',
        ]);
        foreach (['central', 'tenant', 'mysql'] as $name) {
            DB::purge($name);
        }
        DB::setDefaultConnection('tenant');

        if (!self::$migrated) {
            $this->rebuildDatabases($connection);
            self::$migrated = true;
        }

        $this->truncateTenantData();
    }

    private function rebuildDatabases(array $connection): void
    {
        foreach ([self::CENTRAL_DB, self::TENANT_DB, self::LEGACY_DB] as $database) {
            if (!str_starts_with($database, 'nts_test_')) {
                throw new \LogicException('Refusing to rebuild a non-test database.');
            }
        }

        $pdo = new PDO(
            "mysql:host={$connection['host']};port={$connection['port']}",
            $connection['username'],
            $connection['password']
        );
        foreach ([self::CENTRAL_DB, self::TENANT_DB, self::LEGACY_DB] as $database) {
            $pdo->exec("DROP DATABASE IF EXISTS `{$database}`");
            $pdo->exec("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        }
        foreach (['central', 'tenant', 'mysql'] as $name) {
            DB::purge($name);
        }

        // Two central migrations copy roles, permissions and memberships from
        // the pre-tenancy database. The historical root migrations cannot be
        // replayed from scratch, so create the empty source tables they read.
        $legacy = \Illuminate\Support\Facades\Schema::connection('mysql');
        $legacy->create('roles', fn ($t) => $t->id());
        $legacy->create('permissions', function ($t) { $t->id(); $t->string('slug')->nullable(); });
        $legacy->create('users', function ($t) { $t->id(); $t->string('email')->nullable(); $t->integer('userRole')->nullable(); });
        $legacy->create('stores', function ($t) { $t->id(); $t->unsignedBigInteger('user_id')->nullable(); });
        $legacy->create('user_permissions', function ($t) { $t->id(); $t->unsignedBigInteger('store_id')->nullable(); $t->unsignedBigInteger('user_id')->nullable(); });
        $legacy->create('role_user', function ($t) { $t->id(); $t->unsignedBigInteger('role_id')->nullable(); $t->unsignedBigInteger('user_id')->nullable(); });

        // Same settings as app:migrate-central.
        config(['migration.safe_central' => true, 'database.migrations' => 'migrations']);
        $exit = Artisan::call('migrate', [
            '--database' => 'central',
            '--path' => 'database/migrations/central',
            '--force' => true,
        ]);
        config(['migration.safe_central' => false]);
        if ($exit !== 0) {
            throw new \RuntimeException('Central migrations failed: ' . Artisan::output());
        }

        // The application's own tenant migration runner installs the complete
        // tenant schema, including the consolidated schema migration, exactly
        // as tenant provisioning does. No statement retries or test-only keys.
        $exit = app(TenantMigrationRunner::class)->migrateCurrentTenant();
        if ($exit !== 0) {
            throw new \RuntimeException('Tenant migrations failed: ' . Artisan::output());
        }
    }

    /** Each test starts from an empty tenant and central data set. */
    private function truncateTenantData(): void
    {
        foreach (['tenant' => self::TENANT_DB, 'central' => self::CENTRAL_DB] as $name => $database) {
            $db = DB::connection($name);
            $db->statement('SET FOREIGN_KEY_CHECKS=0');
            // A table without rows whose ids still start at 1 is already empty.
            foreach ($db->select('SELECT table_name AS t, auto_increment AS next_id FROM information_schema.tables WHERE table_schema = ? AND table_type = ?', [$database, 'BASE TABLE']) as $row) {
                if (in_array($row->t, ['migrations', \App\Services\TenantMigrationHistory::TABLE], true)) {
                    continue;
                }
                if ((int) $row->next_id <= 1 && $db->select("SELECT 1 FROM `{$row->t}` LIMIT 1") === []) {
                    continue;
                }
                $db->statement("TRUNCATE TABLE `{$row->t}`");
            }
            $db->statement('SET FOREIGN_KEY_CHECKS=1');
        }
    }
}
