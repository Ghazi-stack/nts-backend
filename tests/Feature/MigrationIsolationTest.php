<?php

namespace Tests\Feature;

use App\Console\Commands\SafeMigrateCommand;
use App\Models\Store;
use App\Services\TenantDatabaseManager;
use App\Services\TenantMigrationHistory;
use App\Services\TenantMigrationRunner;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

class MigrationIsolationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        foreach (['central', 'tenant', 'mysql'] as $connection) {
            config(["database.connections.{$connection}" => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'foreign_key_constraints' => true,
            ]]);
            DB::purge($connection);
        }
        config(['migration.safe_central' => false, 'migration.safe_tenant' => false]);
    }

    public function test_generic_migrate_refuses_the_mixed_root_path(): void
    {
        $this->assertInstanceOf(SafeMigrateCommand::class, Artisan::all()['migrate']);

        $this->assertSame(1, Artisan::call('migrate'));
        $this->assertStringContainsString('mixed root migration path is disabled', Artisan::output());

        $this->assertSame(1, Artisan::call('migrate', [
            '--database' => 'central',
            '--path' => 'database/migrations',
        ]));
        $this->assertStringContainsString('Central migrations must be run through app:migrate-central', Artisan::output());
    }

    public function test_central_migration_runner_creates_central_schema_and_is_repeatable(): void
    {
        $this->createLegacySourceTables();
        Schema::connection('central')->create('migrations', function (Blueprint $table) {
            $table->id(); $table->string('migration'); $table->unsignedInteger('batch');
        });
        DB::connection('central')->table('migrations')->insert([
            'migration' => 'previous_central_history_marker', 'batch' => 2,
        ]);

        $this->assertSame(0, Artisan::call('app:migrate-central', ['--force' => true]));

        foreach ([
            'failed_jobs', 'migrations', 'password_reset_tokens', 'permissions',
            'personal_access_tokens', 'plans', 'roles', 'store_subscriptions',
            'store_user', 'stores', 'user_permissions', 'users',
        ] as $table) {
            $this->assertTrue(Schema::connection('central')->hasTable($table), "Missing central table {$table}");
        }
        foreach (['jobs', 'staff_logs', 'products', 'orders', 'payments'] as $tenantTable) {
            $this->assertFalse(Schema::connection('central')->hasTable($tenantTable), "Unexpected central table {$tenantTable}");
        }
        $this->assertSame(1, DB::connection('central')->table('migrations')->where('migration', 'previous_central_history_marker')->count());
        $this->assertSame(1, DB::connection('central')->table('migrations')->where('migration', '2026_10_19_000000_ensure_central_store_registry_table')->count());

        $firstRunCount = DB::connection('central')->table('migrations')->count();
        $this->assertSame(0, Artisan::call('app:migrate-central', ['--force' => true]));
        $this->assertSame($firstRunCount, DB::connection('central')->table('migrations')->count());

        $foreignKeys = DB::connection('central')->select("PRAGMA foreign_key_list('stripe_currency_accounts')");
        $this->assertSame('stores', $foreignKeys[0]->table);
    }

    public function test_tenant_history_is_migrated_to_its_own_repository_without_deleting_legacy_records(): void
    {
        Schema::connection('central')->create('stores', function (Blueprint $table) {
            $table->id();
        });
        Schema::connection('tenant')->create('migrations', function (Blueprint $table) {
            $table->id(); $table->string('migration'); $table->unsignedInteger('batch');
        });
        DB::connection('tenant')->table('migrations')->insert([
            'migration' => 'legacy_tenant_migration', 'batch' => 7,
        ]);

        $history = app(TenantMigrationHistory::class);
        $history->prepare(DB::connection('tenant'));
        $history->prepare(DB::connection('tenant'));

        $this->assertTrue(Schema::connection('tenant')->hasTable('migrations'));
        $this->assertTrue(Schema::connection('tenant')->hasTable('tenant_migrations'));
        $this->assertSame(1, DB::connection('tenant')->table('migrations')->where('migration', 'legacy_tenant_migration')->count());
        $this->assertSame(1, DB::connection('tenant')->table('tenant_migrations')->where('migration', 'legacy_tenant_migration')->count());
        $this->assertFalse(Schema::connection('central')->hasTable('tenant_migrations'));
    }

    public function test_existing_compatible_transactional_email_tables_are_reconciled_without_recreation(): void
    {
        $this->createTransactionalEmailTables();
        DB::connection('tenant')->table('transactional_email_templates')->insert([
            'store_id' => 41,
            'key' => 'order_email',
            'name' => 'Existing order template',
            'enabled' => true,
        ]);

        $templateId = DB::connection('tenant')->table('transactional_email_templates')->value('id');
        $this->runTransactionalEmailMigration();

        $this->assertSame($templateId, DB::connection('tenant')->table('transactional_email_templates')->value('id'));
        $this->assertSame('Existing order template', DB::connection('tenant')->table('transactional_email_templates')->value('name'));
        $this->assertSame(1, DB::connection('tenant')->table('tenant_migrations')->where('migration', '2026_10_23_000010_create_transactional_email_templates_table')->count());

        // Laravel now sees the migration in tenant_migrations and a repeat is a no-op.
        $this->runTransactionalEmailMigration();
        $this->assertSame(1, DB::connection('tenant')->table('transactional_email_templates')->count());
        $this->assertSame(1, DB::connection('tenant')->table('tenant_migrations')->where('migration', '2026_10_23_000010_create_transactional_email_templates_table')->count());
    }

    public function test_missing_transactional_email_tables_are_created_by_the_normal_migration(): void
    {
        $this->runTransactionalEmailMigration();

        $this->assertTrue(Schema::connection('tenant')->hasTable('transactional_email_templates'));
        $this->assertTrue(Schema::connection('tenant')->hasTable('transactional_email_phrases'));
        $this->assertSame(1, DB::connection('tenant')->table('tenant_migrations')->where('migration', '2026_10_23_000010_create_transactional_email_templates_table')->count());
    }

    public function test_incompatible_transactional_email_table_is_reported_without_modification(): void
    {
        Schema::connection('tenant')->create('transactional_email_templates', function (Blueprint $table) {
            $table->id();
            $table->string('name');
        });
        DB::connection('tenant')->table('transactional_email_templates')->insert(['name' => 'Preserve me']);

        try {
            $this->runTransactionalEmailMigration();
            $this->fail('An incompatible existing table must prevent migration reconciliation.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Cannot reconcile existing transactional_email_templates', $exception->getMessage());
            $this->assertStringContainsString('missing column store_id', $exception->getMessage());
        }

        $this->assertSame(['id', 'name'], Schema::connection('tenant')->getColumnListing('transactional_email_templates'));
        $this->assertSame('Preserve me', DB::connection('tenant')->table('transactional_email_templates')->value('name'));
        $this->assertFalse(Schema::connection('tenant')->hasTable('transactional_email_phrases'));
        $this->assertSame(0, DB::connection('tenant')->table('tenant_migrations')->where('migration', '2026_10_23_000010_create_transactional_email_templates_table')->count());
    }

    public function test_transactional_email_migration_history_is_independent_per_tenant_database(): void
    {
        $firstPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tenant-migration-a-' . uniqid('', true) . '.sqlite';
        $secondPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tenant-migration-b-' . uniqid('', true) . '.sqlite';

        try {
            foreach ([$firstPath, $secondPath] as $path) {
                touch($path);
                config(['database.connections.tenant.database' => $path]);
                DB::purge('tenant');
                $this->runTransactionalEmailMigration();
                $this->assertSame(1, DB::connection('tenant')->table('tenant_migrations')->where('migration', '2026_10_23_000010_create_transactional_email_templates_table')->count());
            }

            foreach ([$firstPath, $secondPath] as $path) {
                config(['database.connections.tenant.database' => $path]);
                DB::purge('tenant');
                $this->assertSame(1, DB::connection('tenant')->table('tenant_migrations')->where('migration', '2026_10_23_000010_create_transactional_email_templates_table')->count());
            }
        } finally {
            DB::purge('tenant');
            foreach ([$firstPath, $secondPath] as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
        }
    }

    private function runTransactionalEmailMigration(): void
    {
        app(TenantMigrationHistory::class)->prepare(DB::connection('tenant'));
        $previousTable = config('database.migrations');
        $previousFlag = config('migration.safe_tenant');
        config([
            'database.migrations' => TenantMigrationHistory::TABLE,
            'migration.safe_tenant' => true,
        ]);

        try {
            $exitCode = Artisan::call('migrate', [
                '--database' => 'tenant',
                '--path' => 'database/migrations/tenant/2026_10_23_000010_create_transactional_email_templates_table.php',
                '--force' => true,
            ]);
            $this->assertSame(0, $exitCode, Artisan::output());
        } finally {
            config([
                'database.migrations' => $previousTable,
                'migration.safe_tenant' => $previousFlag,
            ]);
        }
    }

    private function createTransactionalEmailTables(): void
    {
        Schema::connection('tenant')->create('transactional_email_templates', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id')->index();
            $table->string('key')->index();
            $table->string('name');
            $table->text('description')->nullable();
            $table->boolean('enabled')->default(true);
            $table->string('from_name')->nullable();
            $table->string('from_email')->nullable();
            $table->string('reply_to')->nullable();
            $table->string('cc')->nullable();
            $table->string('bcc')->nullable();
            $table->string('subject')->nullable();
            $table->longText('body_html')->nullable();
            $table->longText('body_text')->nullable();
            $table->json('variables')->nullable();
            $table->string('locale', 12)->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->unique(['store_id', 'key']);
        });
        Schema::connection('tenant')->create('transactional_email_phrases', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('template_id');
            $table->string('phrase_name');
            $table->text('phrase_value')->nullable();
            $table->boolean('is_system')->default(false);
            $table->timestamps();
            $table->foreign('template_id')->references('id')->on('transactional_email_templates')->cascadeOnDelete();
            $table->unique(['template_id', 'phrase_name']);
        });
    }

    public function test_new_tenant_schema_preserves_tenant_users_and_customer_auth_tables(): void
    {
        $migration = file_get_contents(database_path('migrations/tenant/2026_10_20_000002_create_consolidated_tenant_schema.php'));
        preg_match_all("/base64_decode\\('([^']+)'\\)/", $migration, $matches);

        $createdTables = [];
        foreach ($matches[1] as $encodedSql) {
            $sql = base64_decode($encodedSql, true);
            if (is_string($sql) && preg_match('/CREATE TABLE `([^`]+)`/i', $sql, $tableMatch)) {
                $createdTables[] = $tableMatch[1];
            }
        }

        foreach ([
            'stores', 'store_user', 'permissions', 'user_permissions', 'plans',
            'store_subscriptions', 'failed_jobs', 'migrations',
        ] as $centralOnlyTable) {
            $this->assertNotContains($centralOnlyTable, $createdTables);
        }
        foreach (['users', 'customers', 'roles', 'personal_access_tokens', 'password_reset_tokens'] as $tenantAuthTable) {
            $this->assertContains($tenantAuthTable, $createdTables);
        }
        $this->assertContains('jobs', $createdTables);
        $this->assertContains('staff_logs', $createdTables);

        $decodedStatements = array_map(
            static fn (string $sql) => base64_decode($sql, true),
            $matches[1]
        );
        $this->assertTrue(collect($decodedStatements)->contains(
            fn ($sql) => is_string($sql)
                && str_contains($sql, 'FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)')
        ));
    }

    public function test_stripe_migrations_target_central_and_tenant_separately(): void
    {
        Schema::connection('central')->create('stores', function (Blueprint $table) {
            $table->id();
        });
        Schema::connection('tenant')->create('payments', function (Blueprint $table) {
            $table->id(); $table->decimal('amount', 10, 2)->default(0);
        });
        app(TenantMigrationHistory::class)->prepare(DB::connection('tenant'));

        config(['migration.safe_central' => true]);
        $this->assertSame(0, Artisan::call('migrate', [
            '--database' => 'central',
            '--path' => 'database/migrations/central/2026_11_30_000002_create_central_stripe_currency_accounts_table.php',
            '--force' => true,
        ]));
        config([
            'migration.safe_central' => false,
            'migration.safe_tenant' => true,
            'database.migrations' => TenantMigrationHistory::TABLE,
        ]);
        $this->assertSame(0, Artisan::call('migrate', [
            '--database' => 'tenant',
            '--path' => 'database/migrations/tenant/2026_11_30_000003_create_store_stripe_currency_connections_table.php',
            '--force' => true,
        ]));

        $this->assertTrue(Schema::connection('central')->hasTable('stripe_currency_accounts'));
        $this->assertFalse(Schema::connection('central')->hasTable('store_stripe_currency_connections'));
        $this->assertTrue(Schema::connection('tenant')->hasTable('store_stripe_currency_connections'));
        $this->assertTrue(Schema::connection('tenant')->hasColumn('payments', 'stripe_account_id'));
        $this->assertFalse(Schema::connection('tenant')->hasTable('stripe_currency_accounts'));
        $this->assertTrue(Schema::connection('central')->hasTable('migrations'));
        $this->assertTrue(Schema::connection('tenant')->hasTable('tenant_migrations'));
        $this->assertSame(1, DB::connection('tenant')->table('tenant_migrations')->where('migration', '2026_11_30_000003_create_store_stripe_currency_connections_table')->count());
        $this->assertSame(0, DB::connection('central')->table('migrations')->where('migration', '2026_11_30_000003_create_store_stripe_currency_connections_table')->count());

        $this->assertSame(0, Artisan::call('migrate', [
            '--database' => 'tenant',
            '--path' => 'database/migrations/tenant/2026_11_30_000003_create_store_stripe_currency_connections_table.php',
            '--force' => true,
        ]));
        $this->assertSame(1, DB::connection('tenant')->table('tenant_migrations')->where('migration', '2026_11_30_000003_create_store_stripe_currency_connections_table')->count());
    }

    public function test_migrate_all_tenants_visits_only_active_registry_rows_and_disconnects_each(): void
    {
        Schema::connection('central')->create('stores', function (Blueprint $table) {
            $table->id(); $table->string('name')->nullable(); $table->string('provisioning_status');
        });
        DB::connection('central')->table('stores')->insert([
            ['id' => 11, 'name' => 'Active one', 'provisioning_status' => 'active'],
            ['id' => 12, 'name' => 'Inactive', 'provisioning_status' => 'provisioning_failed'],
            ['id' => 13, 'name' => 'Active two', 'provisioning_status' => 'active'],
        ]);

        $manager = Mockery::mock(TenantDatabaseManager::class);
        $manager->shouldReceive('connectForStore')->twice();
        $manager->shouldReceive('disconnect')->twice();
        $runner = Mockery::mock(TenantMigrationRunner::class);
        $runner->shouldReceive('migrateCurrentTenant')->twice()->andReturn(0);
        $this->app->instance(TenantDatabaseManager::class, $manager);
        $this->app->instance(TenantMigrationRunner::class, $runner);

        $this->assertSame(0, Artisan::call('app:migrate-all-tenants'));
        $this->assertStringContainsString('Successful: 2; Failed: 0', Artisan::output());
    }

    public function test_destructive_migration_commands_are_blocked_at_the_cli_kernel(): void
    {
        $kernel = app(\Illuminate\Contracts\Console\Kernel::class);
        $output = new BufferedOutput();
        $status = $kernel->handle(new ArgvInput(['artisan', 'migrate:fresh', '--database=central', '--force']), $output);

        $this->assertSame(1, $status);
        $this->assertStringContainsString('Destructive migration commands are disabled', $output->fetch());
    }

    private function createLegacySourceTables(): void
    {
        Schema::connection('mysql')->create('users', function (Blueprint $table) {
            $table->id(); $table->string('name')->nullable(); $table->string('email')->nullable();
            $table->string('phone_number')->nullable(); $table->timestamp('email_verified_at')->nullable();
            $table->string('password')->nullable(); $table->string('remember_token')->nullable();
            $table->unsignedTinyInteger('userRole')->default(1); $table->timestamps();
            $table->boolean('two_factor_enabled')->default(false); $table->string('two_factor_type')->nullable();
            $table->text('two_factor_secret')->nullable(); $table->string('two_factor_otp')->nullable();
            $table->timestamp('two_factor_otp_expires_at')->nullable(); $table->boolean('two_factor_confirmed')->default(false);
        });
        Schema::connection('mysql')->create('stores', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('user_id')->nullable(); $table->timestamps();
        });
        Schema::connection('mysql')->create('roles', function (Blueprint $table) {
            $table->id(); $table->string('name'); $table->string('slug');
            $table->unsignedBigInteger('user_role_id'); $table->timestamps();
        });
        Schema::connection('mysql')->create('permissions', function (Blueprint $table) {
            $table->id(); $table->string('group')->nullable(); $table->string('name');
            $table->string('label')->nullable(); $table->string('slug'); $table->integer('sort_order')->default(0); $table->timestamps();
        });
        Schema::connection('mysql')->create('user_permissions', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('user_id'); $table->unsignedBigInteger('permission_id');
            $table->unsignedBigInteger('store_id'); $table->timestamps();
        });
    }
}
