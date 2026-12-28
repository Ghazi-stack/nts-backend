<?php

namespace Tests\Feature;

use App\Services\TenantDatabaseManager;
use App\Services\TenantMigrationRunner;
use Database\Seeders\DefaultCurrencySeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

/**
 * Default USD currency for existing stores (currencies:ensure-default-usd,
 * and the app:migrate-all-tenants deployment step). Central registry is an
 * in-memory sqlite database; each tenant is its own sqlite file, opened
 * through a mocked TenantDatabaseManager exactly like a real tenant switch.
 */
class DefaultUsdCurrencyTest extends TestCase
{
    /** @var string[] tenant sqlite files */
    private array $files = [];

    /** @var string[] tenant databases the command connected to */
    private array $opened = [];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.connections.central' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.connections.tenant' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        ]);
        DB::purge('central');
        DB::purge('tenant');

        Schema::connection('central')->create('stores', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->string('store_hash')->nullable();
            $table->unsignedBigInteger('legacy_store_id')->nullable();
            $table->string('tenant_database')->nullable();
            $table->string('provisioning_status', 30)->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
        });
        // The command also fills the store's miscellaneous defaults (owner email).
        Schema::connection('central')->create('users', function (Blueprint $table) {
            $table->id();
            $table->string('email')->nullable();
        });

        $manager = Mockery::mock(TenantDatabaseManager::class);
        $manager->shouldReceive('connectForStore')->andReturnUsing(function (object $store) {
            $this->opened[] = $store->tenant_database;
            if (!is_file((string) $store->tenant_database)) {
                throw new \RuntimeException('Tenant database is unavailable.');
            }
            config(['database.connections.tenant.database' => $store->tenant_database]);
            DB::purge('tenant');
        });
        $manager->shouldReceive('disconnect')->andReturnUsing(function () {
            DB::purge('tenant');
            config(['database.connections.tenant.database' => ':memory:']);
        });
        $this->app->instance(TenantDatabaseManager::class, $manager);
    }

    protected function tearDown(): void
    {
        DB::purge('tenant');
        foreach ($this->files as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    // ------------------------------------------------------------ fixtures

    /** A tenant database file, with a currencies table unless $withTable is false. */
    private function tenantDatabase(bool $withTable = true): string
    {
        $file = tempnam(sys_get_temp_dir(), 'nts_tenant_');
        $this->files[] = $file;

        if ($withTable) {
            config(['database.connections.tenant.database' => $file]);
            DB::purge('tenant');
            Schema::connection('tenant')->create('currencies', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('store_id')->index();
                $table->string('code', 3);
                $table->string('name');
                $table->string('symbol', 10)->nullable();
                $table->string('symbol_location')->default('left');
                $table->string('decimal_token', 1)->default('.');
                $table->string('thousands_token', 1)->default(',');
                $table->unsignedTinyInteger('decimal_places')->default(2);
                $table->decimal('exchange_rate', 15, 6)->default(1);
                $table->string('rate_source', 30)->nullable();
                $table->timestamp('rate_updated_at')->nullable();
                $table->timestamp('rate_last_attempt_at')->nullable();
                $table->string('rate_last_error', 500)->nullable();
                $table->boolean('is_default')->default(false);
                $table->boolean('is_transactional')->default(false);
                $table->boolean('auto_update')->default(false);
                $table->json('default_for_countries')->nullable();
                $table->boolean('enabled')->default(true);
                $table->timestamps();
                $table->unique(['store_id', 'code']);
            });
            Schema::connection('tenant')->create('store_settings', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('store_id')->index();
                $table->json('miscellaneous')->nullable();
                $table->timestamps();
            });
            DB::purge('tenant');
            config(['database.connections.tenant.database' => ':memory:']);
        }

        return $file;
    }

    private function store(int $registryId, ?int $legacyStoreId, ?string $database, string $status = 'active'): void
    {
        DB::connection('central')->table('stores')->insert([
            'id' => $registryId, 'name' => "Store {$registryId}", 'store_hash' => "store-hash{$registryId}",
            'legacy_store_id' => $legacyStoreId, 'tenant_database' => $database, 'provisioning_status' => $status,
        ]);
    }

    /** @return array<int, object> currencies rows of a tenant file */
    private function currencies(string $file): array
    {
        $pdo = new \PDO('sqlite:' . $file);

        return array_map(fn ($row) => (object) $row, $pdo->query('SELECT * FROM currencies ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC));
    }

    // ------------------------------------------------------------ tests

    public function test_an_empty_tenant_gets_usd_with_its_legacy_store_id(): void
    {
        $db = $this->tenantDatabase();
        $this->store(3, 500, $db);

        $this->artisan('currencies:ensure-default-usd')->assertExitCode(0);

        $rows = $this->currencies($db);
        $this->assertCount(1, $rows);
        $usd = $rows[0];
        // stores.legacy_store_id, never stores.id (3) or a fixed id.
        $this->assertSame(500, (int) $usd->store_id);
        $this->assertSame('USD', $usd->code);
        $this->assertSame('US Dollars', $usd->name);
        $this->assertSame('$', $usd->symbol);
        $this->assertSame('left', $usd->symbol_location);
        $this->assertSame('.', $usd->decimal_token);
        $this->assertSame(',', $usd->thousands_token);
        $this->assertSame(2, (int) $usd->decimal_places);
        $this->assertEquals(1.0, (float) $usd->exchange_rate);
        $this->assertSame('manual', $usd->rate_source);
        $this->assertNotNull($usd->rate_updated_at);
        $this->assertNull($usd->rate_last_attempt_at);
        $this->assertNull($usd->rate_last_error);
        $this->assertSame(1, (int) $usd->is_default);
        $this->assertSame(1, (int) $usd->is_transactional);
        $this->assertSame(0, (int) $usd->auto_update);
        $this->assertSame(['US'], json_decode($usd->default_for_countries, true));
        $this->assertSame(1, (int) $usd->enabled);

        // Written to the tenant database only, never to central.
        $this->assertFalse(Schema::connection('central')->hasTable('currencies'));
    }

    public function test_stores_with_currencies_are_not_modified(): void
    {
        $db = $this->tenantDatabase();
        $this->store(1, 77, $db);
        $pdo = new \PDO('sqlite:' . $db);
        $pdo->exec("INSERT INTO currencies (store_id, code, name, symbol, decimal_places, exchange_rate, is_default, is_transactional, enabled)
                    VALUES (77, 'EUR', 'Euro', '€', 3, 1, 1, 1, 0)");
        $before = $this->currencies($db);

        $this->artisan('currencies:ensure-default-usd')->assertExitCode(0);

        $this->assertEquals($before, $this->currencies($db), 'Existing currency settings are untouched and no USD is added.');
    }

    public function test_running_the_command_repeatedly_never_duplicates_usd(): void
    {
        $db = $this->tenantDatabase();
        $this->store(1, 42, $db);

        $this->artisan('currencies:ensure-default-usd')->assertExitCode(0);
        $this->artisan('currencies:ensure-default-usd')->assertExitCode(0);
        $this->artisan('currencies:ensure-default-usd', ['--tenant' => 1])->assertExitCode(0);

        $this->assertCount(1, $this->currencies($db));
    }

    public function test_seeder_is_idempotent_even_without_the_existence_check(): void
    {
        $db = $this->tenantDatabase();
        config(['database.connections.tenant.database' => $db]);
        DB::purge('tenant');
        $seeder = app(DefaultCurrencySeeder::class);

        $this->assertSame(DefaultCurrencySeeder::CREATED, $seeder->run(9));
        $this->assertSame(DefaultCurrencySeeder::EXISTS, $seeder->run(9));
        // A racing insert is stopped by unique(store_id, code).
        $this->assertSame(0, DB::connection('tenant')->table('currencies')->insertOrIgnore(['store_id' => 9, 'code' => 'USD', 'name' => 'x']));
        $this->assertSame(1, DB::connection('tenant')->table('currencies')->count());
    }

    public function test_one_failing_tenant_does_not_stop_the_others(): void
    {
        $first = $this->tenantDatabase();
        $last = $this->tenantDatabase();
        $this->store(1, 11, $first);
        $this->store(2, 12, '/missing/tenant.sqlite'); // unavailable
        $this->store(3, 13, $last);

        $this->artisan('currencies:ensure-default-usd')->assertExitCode(1);

        $this->assertSame(11, (int) $this->currencies($first)[0]->store_id);
        $this->assertSame(13, (int) $this->currencies($last)[0]->store_id);
    }

    public function test_inactive_unprovisioned_and_unmigrated_stores_are_skipped(): void
    {
        $noTable = $this->tenantDatabase(false);
        $this->store(1, 21, null, 'pending');
        $this->store(2, 22, 'tenant_failed', 'provisioning_failed');
        $this->store(3, null, $this->tenantDatabase(), 'active'); // no legacy store id
        $this->store(4, 24, $noTable);

        $this->artisan('currencies:ensure-default-usd')->assertExitCode(0);

        // Only the active store with a store ID was opened.
        $this->assertSame([$noTable], $this->opened);
        $this->assertFalse(Schema::connection('central')->hasTable('currencies'));
    }

    public function test_tenant_migrations_also_ensure_the_default_currency(): void
    {
        $db = $this->tenantDatabase();
        $withCurrency = $this->tenantDatabase();
        $this->store(1, 31, $db);
        $this->store(2, 32, $withCurrency);
        (new \PDO('sqlite:' . $withCurrency))->exec("INSERT INTO currencies (store_id, code, name, is_default) VALUES (32, 'GBP', 'Pound', 1)");

        $runner = Mockery::mock(TenantMigrationRunner::class);
        $runner->shouldReceive('migrateCurrentTenant')->andReturn(0);
        $this->app->instance(TenantMigrationRunner::class, $runner);

        $this->artisan('app:migrate-all-tenants')->assertExitCode(0);
        $this->artisan('app:migrate-all-tenants')->assertExitCode(0);

        $this->assertSame(['USD'], array_column($this->currencies($db), 'code'));
        $this->assertSame(['GBP'], array_column($this->currencies($withCurrency), 'code'));
    }
}
