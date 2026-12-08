<?php

namespace Tests\Feature;

use App\Http\Controllers\api\Admin\StoreSettingController;
use App\Http\Controllers\api\Admin\UrlSettingController;
use App\Services\TenantDatabaseManager;
use App\Services\TenantMigrationRunner;
use Database\Seeders\DefaultUrlSettingsSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

class DefaultUrlSettingsTest extends TestCase
{
    /** @var string[] */
    private array $files = [];

    /** @var string[] */
    private array $opened = [];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.connections.central' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.connections.tenant' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.default' => 'tenant',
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
        DB::purge('central');
        foreach ($this->files as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    private function tenantDatabase(bool $withUrlSettings = true): string
    {
        $file = tempnam(sys_get_temp_dir(), 'nts_url_tenant_');
        $this->files[] = $file;

        if ($withUrlSettings) {
            config(['database.connections.tenant.database' => $file]);
            DB::purge('tenant');
            Schema::connection('tenant')->create('url_settings', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('store_id');
                $table->string('entity_type');
                $table->string('format_type')->nullable();
                $table->text('custom_format')->nullable();
                $table->timestamps();
                $table->unique(['store_id', 'entity_type']);
            });
            DB::purge('tenant');
            config(['database.connections.tenant.database' => ':memory:']);
        }

        return $file;
    }

    private function store(int $registryId, int $legacyId, string $database, string $status = 'active'): void
    {
        DB::connection('central')->table('stores')->insert([
            'id' => $registryId,
            'name' => "Store {$registryId}",
            'store_hash' => "store-hash{$registryId}",
            'legacy_store_id' => $legacyId,
            'tenant_database' => $database,
            'provisioning_status' => $status,
        ]);
    }

    /** @return array<int, array<string, mixed>> */
    private function rows(string $file): array
    {
        $pdo = new \PDO('sqlite:' . $file);

        return $pdo->query('SELECT * FROM url_settings ORDER BY entity_type')->fetchAll(\PDO::FETCH_ASSOC);
    }

    public function test_empty_tenant_gets_three_defaults_for_its_legacy_store_id(): void
    {
        $database = $this->tenantDatabase();
        $this->store(1, 501, $database);

        $this->artisan('url-settings:ensure-defaults')->assertExitCode(0);

        $rows = $this->rows($database);
        $this->assertSame([
            ['category', 'seo_optimized_short', '/%categoryname%/'],
            ['product', 'seo_optimized_short', '/%sku%/'],
            ['webpage', 'seo_optimized_short', '/%pagename%'],
        ], array_map(fn ($row) => [$row['entity_type'], $row['format_type'], $row['custom_format']], $rows));
        $this->assertSame([501, 501, 501], array_map(fn ($row) => (int) $row['store_id'], $rows));
        $this->assertFalse(Schema::connection('central')->hasTable('url_settings'));
    }

    public function test_customized_records_are_preserved_and_only_missing_entity_rows_are_added(): void
    {
        $database = $this->tenantDatabase();
        $this->store(1, 602, $database);
        $pdo = new \PDO('sqlite:' . $database);
        $insert = $pdo->prepare('INSERT INTO url_settings (store_id, entity_type, format_type, custom_format) VALUES (602, ?, ?, ?)');
        foreach ([
            ['product', 'custom', '/legacy/%sku%/'],
            ['category', 'custom', '/categories/%parent%/%categoryname%/'],
            ['webpage', 'custom', '/pages/%parent%/%pagename%'],
        ] as $row) {
            $insert->execute($row);
        }

        $this->artisan('url-settings:ensure-defaults')->assertExitCode(0);

        $rows = $this->rows($database);
        $this->assertSame([
            ['category', 'custom', '/categories/%parent%/%categoryname%/'],
            ['product', 'custom', '/legacy/%sku%/'],
            ['webpage', 'custom', '/pages/%parent%/%pagename%'],
        ], array_map(fn ($row) => [$row['entity_type'], $row['format_type'], $row['custom_format']], $rows));
    }

    public function test_only_missing_entity_types_are_inserted(): void
    {
        $database = $this->tenantDatabase();
        $this->store(1, 650, $database);
        (new \PDO('sqlite:' . $database))->exec("INSERT INTO url_settings (store_id, entity_type, format_type, custom_format) VALUES (650, 'category', 'custom', '/existing/%categoryname%/')");

        $this->artisan('url-settings:ensure-defaults')->assertExitCode(0);

        $rows = $this->rows($database);
        $this->assertCount(3, $rows);
        $category = array_values(array_filter($rows, fn ($row) => $row['entity_type'] === 'category'))[0];
        $this->assertSame(['custom', '/existing/%categoryname%/'], [$category['format_type'], $category['custom_format']]);
    }

    public function test_existing_entity_rows_receive_defaults_only_for_null_url_columns(): void
    {
        $database = $this->tenantDatabase();
        $this->store(1, 675, $database);
        $pdo = new \PDO('sqlite:' . $database);
        $insert = $pdo->prepare('INSERT INTO url_settings (store_id, entity_type, format_type, custom_format) VALUES (675, ?, ?, ?)');
        $insert->execute(['product', null, null]);
        $insert->execute(['category', 'custom', null]);
        $insert->execute(['webpage', '', '/merchant/%pagename%']);

        config(['database.connections.tenant.database' => $database]);
        DB::purge('tenant');
        $result = app(DefaultUrlSettingsSeeder::class)->run(675);
        $rows = $this->rows($database);
        $byEntity = collect($rows)->keyBy('entity_type');

        $this->assertSame(['product', 'category'], $result['updated']);
        $this->assertSame(['webpage'], $result['existing']);
        $this->assertSame('seo_optimized_short', $byEntity['product']['format_type']);
        $this->assertSame('/%sku%/', $byEntity['product']['custom_format']);
        $this->assertSame('custom', $byEntity['category']['format_type']);
        $this->assertSame('/%categoryname%/', $byEntity['category']['custom_format']);
        $this->assertSame('', $byEntity['webpage']['format_type']);
        $this->assertSame('/merchant/%pagename%', $byEntity['webpage']['custom_format']);
    }

    public function test_empty_url_values_are_preserved_while_null_columns_are_initialized(): void
    {
        $database = $this->tenantDatabase();
        $this->store(1, 676, $database);
        (new \PDO('sqlite:' . $database))->exec("INSERT INTO url_settings (store_id, entity_type, format_type, custom_format) VALUES (676, 'product', 'custom', '')");

        config(['database.connections.tenant.database' => $database]);
        DB::purge('tenant');
        $result = app(DefaultUrlSettingsSeeder::class)->run(676);
        $rows = collect($this->rows($database))->keyBy('entity_type');

        $this->assertSame(['category', 'webpage'], $result['inserted']);
        $this->assertSame(['product'], $result['existing']);
        $this->assertSame('custom', $rows['product']['format_type']);
        $this->assertSame('', $rows['product']['custom_format']);
    }

    public function test_repeated_runs_do_not_duplicate_and_do_not_modify_any_existing_entity(): void
    {
        $database = $this->tenantDatabase();
        $this->store(1, 701, $database);

        $this->artisan('url-settings:ensure-defaults')->assertExitCode(0);
        $before = $this->rows($database);
        $this->artisan('url-settings:ensure-defaults')->assertExitCode(0);

        $this->assertSame($before, $this->rows($database));
        $this->assertCount(3, $before);
    }

    public function test_defaults_are_independent_between_tenant_databases(): void
    {
        $first = $this->tenantDatabase();
        $second = $this->tenantDatabase();
        $this->store(1, 801, $first);
        $this->store(2, 802, $second);
        (new \PDO('sqlite:' . $first))->exec("INSERT INTO url_settings (store_id, entity_type, format_type, custom_format) VALUES (801, 'product', 'custom', '/first-only/%sku%/')");

        $this->artisan('url-settings:ensure-defaults')->assertExitCode(0);

        $firstRows = $this->rows($first);
        $secondRows = $this->rows($second);
        $this->assertSame('/first-only/%sku%/', $firstRows[1]['custom_format']);
        $this->assertCount(3, $firstRows);
        $this->assertCount(3, $secondRows);
        $this->assertSame([801, 801, 801], array_map(fn ($row) => (int) $row['store_id'], $firstRows));
        $this->assertSame([802, 802, 802], array_map(fn ($row) => (int) $row['store_id'], $secondRows));
    }

    public function test_missing_table_is_skipped_and_one_tenant_failure_does_not_stop_later_tenants(): void
    {
        $first = $this->tenantDatabase();
        $noTable = $this->tenantDatabase(false);
        $last = $this->tenantDatabase();
        $this->store(1, 901, $first);
        $this->store(2, 902, $noTable);
        $this->store(3, 903, 'missing-tenant-file.sqlite');
        $this->store(4, 904, $last);

        $this->artisan('url-settings:ensure-defaults')->assertExitCode(1);

        $this->assertCount(3, $this->rows($first));
        $this->assertCount(3, $this->rows($last));
        $this->assertSame([
            $first,
            $noTable,
            'missing-tenant-file.sqlite',
            $last,
        ], $this->opened);
    }

    public function test_migrate_all_tenants_also_ensures_url_defaults(): void
    {
        $database = $this->tenantDatabase();
        $this->store(1, 1001, $database);

        $runner = Mockery::mock(TenantMigrationRunner::class);
        $runner->shouldReceive('migrateCurrentTenant')->once()->andReturn(0);
        $this->app->instance(TenantMigrationRunner::class, $runner);

        $this->artisan('app:migrate-all-tenants')->assertExitCode(0);

        $this->assertCount(3, $this->rows($database));
    }

    public function test_get_store_setting_response_still_returns_saved_url_structure_unchanged(): void
    {
        $database = $this->tenantDatabase(false);
        config(['database.connections.tenant.database' => $database]);
        DB::purge('tenant');
        Schema::connection('tenant')->create('store_settings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->json('urlStructure')->nullable();
            $table->timestamps();
        });
        $structure = [
            'productUrlFormat' => 'custom', 'productCustomUrl' => '/%sku%/',
            'categoryUrlFormat' => 'custom', 'categoryCustomUrl' => '/tellme/%parent%/%categoryname%/helloworld',
            'webPageUrlFormat' => 'seo-optimized-short', 'webPageCustomUrl' => '/hello/%parent%',
        ];
        DB::connection('tenant')->table('store_settings')->insert([
            'store_id' => 77, 'urlStructure' => json_encode($structure), 'created_at' => now(), 'updated_at' => now(),
        ]);
        request()->attributes->set('resolved_store', (object) ['id' => 4, 'legacy_store_id' => 77]);

        $response = app(StoreSettingController::class)->index()->getData(true);

        $this->assertSame(['status', 'data'], array_keys($response));
        $this->assertSame($structure, $response['data'][0]['urlStructure']);
        $this->assertSame([
            'productUrlFormat', 'productCustomUrl', 'categoryUrlFormat',
            'categoryCustomUrl', 'webPageUrlFormat', 'webPageCustomUrl',
        ], array_keys($response['data'][0]['urlStructure']));
    }

    public function test_existing_url_settings_read_route_returns_the_seeded_defaults(): void
    {
        $database = $this->tenantDatabase();
        config(['database.connections.tenant.database' => $database]);
        DB::purge('tenant');
        request()->attributes->set('resolved_store', (object) ['id' => 14, 'legacy_store_id' => 1114]);
        app(DefaultUrlSettingsSeeder::class)->run(1114);

        $product = app(UrlSettingController::class)->show('product')->getData(true);
        $category = app(UrlSettingController::class)->show('category')->getData(true);
        $webpage = app(UrlSettingController::class)->show('webpage')->getData(true);

        $this->assertSame(['format_type' => 'seo_optimized_short', 'custom_format' => '/%sku%/'], [
            'format_type' => $product['data']['format_type'],
            'custom_format' => $product['data']['custom_format'],
        ]);
        $this->assertSame('/%categoryname%/', $category['data']['custom_format']);
        $this->assertSame('/%pagename%', $webpage['data']['custom_format']);
    }
}
