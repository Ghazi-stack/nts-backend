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

        // The consolidated tenant schema adds some foreign keys before the
        // referenced table's primary key exists (MariaDB 10.4 rejects this
        // with error 1822). Install that one file statement by statement,
        // retrying failed statements once their indexes exist, then let the
        // application's runner apply every later tenant migration.
        $this->installConsolidatedTenantSchema();

        // The application's own tenant migration runner.
        $exit = app(TenantMigrationRunner::class)->migrateCurrentTenant();
        if ($exit !== 0) {
            throw new \RuntimeException('Tenant migrations failed: ' . Artisan::output());
        }
    }

    private function installConsolidatedTenantSchema(): void
    {
        $file = '2026_10_20_000002_create_consolidated_tenant_schema';
        $source = file_get_contents(database_path("migrations/tenant/{$file}.php"));
        preg_match_all("/base64_decode\\('([^']+)'\\)/", $source, $matches);
        $pending = array_map('base64_decode', $matches[1]);
        $tenant = DB::connection('tenant');
        $errors = [];

        for ($pass = 0; $pending && $pass < 5; $pass++) {
            $failed = [];
            $errors = [];
            foreach ($pending as $statement) {
                try {
                    $tenant->unprepared($statement);
                } catch (\Illuminate\Database\QueryException $e) {
                    $message = (string) $e->errorInfo[2];
                    // The dump declares some foreign keys twice; once one
                    // exists, the duplicate (or its FK clauses) is satisfied.
                    if (str_contains($message, 'errno: 121')) {
                        $stripped = $this->withoutForeignKeys($statement);
                        if ($stripped === null) {
                            continue;
                        }
                        try {
                            $tenant->unprepared($stripped);
                            continue;
                        } catch (\Illuminate\Database\QueryException) {
                        }
                    }
                    // KNOWN DEFECT (not fixed here): the dump has no PRIMARY
                    // KEY for carts, checkout_form_data and reviews, so their
                    // AUTO_INCREMENT fails on a fresh database. Test-only
                    // workaround: add the primary key, then retry.
                    if (str_contains($message, 'must be defined as a key')
                        && preg_match('/^\s*ALTER TABLE `([^`]+)`\s+MODIFY\s+`id`/', $statement, $table)) {
                        try {
                            $tenant->unprepared("ALTER TABLE `{$table[1]}` ADD PRIMARY KEY (`id`)");
                            $tenant->unprepared($statement);
                            continue;
                        } catch (\Illuminate\Database\QueryException) {
                        }
                    }
                    $failed[] = $statement;
                    $errors[] = substr(preg_replace('/\s+/', ' ', $statement), 0, 80) . ' => ' . $e->errorInfo[2];
                }
            }
            if (count($failed) === count($pending)) {
                break;
            }
            $pending = $failed;
        }
        if ($pending) {
            throw new \RuntimeException("Consolidated tenant schema statements could not be applied:\n" . implode("\n", $errors));
        }

        app(\App\Services\TenantMigrationHistory::class)->prepare($tenant);
        $tenant->table(\App\Services\TenantMigrationHistory::TABLE)->insert(['migration' => $file, 'batch' => 1]);
    }

    /** ALTER TABLE statement minus its ADD CONSTRAINT ... FOREIGN KEY clauses; null if nothing remains. */
    private function withoutForeignKeys(string $statement): ?string
    {
        if (!preg_match('/^\s*(ALTER TABLE `[^`]+`)\s*(.*?);?\s*$/s', $statement, $parts)) {
            return null;
        }

        $clauses = [];
        $depth = 0;
        $current = '';
        foreach (str_split($parts[2]) as $char) {
            $depth += $char === '(' ? 1 : ($char === ')' ? -1 : 0);
            if ($char === ',' && $depth === 0) {
                $clauses[] = trim($current);
                $current = '';
                continue;
            }
            $current .= $char;
        }
        $clauses[] = trim($current);

        $kept = array_filter($clauses, fn ($clause) => !preg_match('/^ADD CONSTRAINT .* FOREIGN KEY/si', $clause));

        return $kept ? $parts[1] . "\n  " . implode(",\n  ", $kept) . ';' : null;
    }

    /** Each test starts from an empty tenant and central data set. */
    private function truncateTenantData(): void
    {
        foreach (['tenant' => self::TENANT_DB, 'central' => self::CENTRAL_DB] as $name => $database) {
            $db = DB::connection($name);
            $db->statement('SET FOREIGN_KEY_CHECKS=0');
            foreach ($db->select('SELECT table_name AS t FROM information_schema.tables WHERE table_schema = ? AND table_type = ?', [$database, 'BASE TABLE']) as $row) {
                if (in_array($row->t, ['migrations', \App\Services\TenantMigrationHistory::TABLE], true)) {
                    continue;
                }
                $db->statement("TRUNCATE TABLE `{$row->t}`");
            }
            $db->statement('SET FOREIGN_KEY_CHECKS=1');
        }
    }
}
