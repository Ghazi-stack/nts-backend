<?php

namespace Tests\Feature;

use App\Models\LocalizationSetting;
use App\Services\TenantDatabaseManager;
use App\Services\TenantMigrationRunner;
use Database\Seeders\DefaultLocalizationSettingsSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

/**
 * Default localization settings (country, physical dimensions,
 * date/timezone): created for a store that lacks them, by provisioning,
 * the per-tenant migration run and the localization-settings:ensure-defaults
 * backfill; never overwriting what a store already has.
 */
class DefaultLocalizationSettingsTest extends TestCase
{
    private const COUNTRY = ['country_code' => 'US', 'default_country' => 'United States'];
    /** Existing stores (backfill, read fallback): the values they were always served. */
    private const PHYSICAL = [
        'length_unit' => 'cm', 'weight_unit' => 'lbs', 'decimal_token' => '.',
        'decimal_places' => 2, 'thousands_token' => ',', 'factoring_dimension' => 'product_depth',
    ];
    private const DATE = [
        'timezone' => 'America/New_York', 'date_format' => 'n/j/y',
        'dst_enabled' => true, 'extended_date_time_format' => 'n/j/y \\ @ g:i A',
    ];
    /** Newly provisioned stores: the United States standard. */
    private const NEW_PHYSICAL = [
        'length_unit' => 'in', 'weight_unit' => 'oz', 'decimal_token' => '.',
        'decimal_places' => 2, 'thousands_token' => ',', 'factoring_dimension' => 'product_depth',
    ];
    private const NEW_DATE = [
        'timezone' => 'America/New_York', 'date_format' => 'M jS Y',
        'dst_enabled' => true, 'extended_date_time_format' => 'M jS Y @ g:i A',
    ];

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

    /** A tenant database file with the localization_settings table (unique store_id, as migrated). */
    private function tenantDatabase(bool $withTable = true): string
    {
        $file = tempnam(sys_get_temp_dir(), 'nts_loc_tenant_');
        $this->files[] = $file;

        if ($withTable) {
            $this->useTenant($file);
            Schema::connection('tenant')->create('localization_settings', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('store_id')->unique();
                $table->json('country')->nullable();
                $table->json('physical_dimensions')->nullable();
                $table->json('date_timezone')->nullable();
                $table->timestamps();
            });
            $this->useTenant(':memory:');
        }

        return $file;
    }

    private function useTenant(string $database): void
    {
        config(['database.connections.tenant.database' => $database]);
        DB::purge('tenant');
    }

    private function store(int $registryId, int $legacyId, string $database, string $status = 'active'): void
    {
        DB::connection('central')->table('stores')->insert([
            'id' => $registryId, 'name' => "Store {$registryId}", 'store_hash' => "hash{$registryId}",
            'legacy_store_id' => $legacyId, 'tenant_database' => $database, 'provisioning_status' => $status,
        ]);
    }

    /** @return array<int, array<string, mixed>> rows with decoded categories */
    private function rows(string $file): array
    {
        $pdo = new \PDO('sqlite:' . $file);

        return array_map(function (array $row) {
            foreach (LocalizationSetting::CATEGORIES as $category) {
                $row[$category] = $row[$category] === null ? null : json_decode($row[$category], true);
            }

            return $row;
        }, $pdo->query('SELECT * FROM localization_settings ORDER BY store_id')->fetchAll(\PDO::FETCH_ASSOC));
    }

    private function insert(string $file, int $storeId, ?array $country, ?array $physical, ?array $date): void
    {
        $pdo = new \PDO('sqlite:' . $file);
        $statement = $pdo->prepare('INSERT INTO localization_settings (store_id, country, physical_dimensions, date_timezone) VALUES (?, ?, ?, ?)');
        $statement->execute([
            $storeId,
            $country === null ? null : json_encode($country),
            $physical === null ? null : json_encode($physical),
            $date === null ? null : json_encode($date),
        ]);
    }

    public function test_the_defaults_are_the_requested_values(): void
    {
        // New stores: ounces, inches, "Jul 24th 2020" / "Jul 24th 2020 @ 3:49 AM".
        $this->assertSame([
            'country' => self::COUNTRY,
            'physical_dimensions' => self::NEW_PHYSICAL,
            'date_timezone' => self::NEW_DATE,
        ], LocalizationSetting::defaultSettings());
        // The same as the United States standard presets.
        foreach (self::NEW_PHYSICAL + self::NEW_DATE as $key => $value) {
            $this->assertSame($value, config('country_defaults.US.physical_dimensions.' . $key) ?? config('country_defaults.US.date_timezone.' . $key), $key);
        }
        // Existing stores keep what they were served.
        $this->assertSame([
            'country' => self::COUNTRY,
            'physical_dimensions' => self::PHYSICAL,
            'date_timezone' => self::DATE,
        ], LocalizationSetting::fallbackSettings());
    }

    public function test_a_newly_provisioned_store_receives_the_united_states_defaults(): void
    {
        $database = $this->tenantDatabase();
        $this->useTenant($database);

        $result = app(DefaultLocalizationSettingsSeeder::class)->run(510, true);

        $this->assertSame(['status' => 'processed', 'created' => LocalizationSetting::CATEGORIES, 'existing' => []], $result);
        $row = $this->rows($database)[0];
        $this->assertSame(self::COUNTRY, $row['country']);
        $this->assertSame(self::NEW_PHYSICAL, $row['physical_dimensions']);
        $this->assertSame(self::NEW_DATE, $row['date_timezone']);

        // Repeated provisioning runs change nothing.
        $this->assertSame(['status' => 'processed', 'created' => [], 'existing' => LocalizationSetting::CATEGORIES], app(DefaultLocalizationSettingsSeeder::class)->run(510, true));
        $this->assertSame([$row], $this->rows($database));
    }

    public function test_existing_stores_are_never_changed_by_the_new_defaults(): void
    {
        $database = $this->tenantDatabase();
        // A store on the previous defaults and a customized store.
        $customPhysical = ['weight_unit' => 'kg', 'length_unit' => 'cm'] + self::PHYSICAL;
        $customDate = ['date_format' => 'd/m/Y', 'timezone' => 'Asia/Karachi'] + self::DATE;
        $this->insert($database, 520, self::COUNTRY, self::PHYSICAL, self::DATE);
        $this->insert($database, 521, ['country_code' => 'PK', 'default_country' => 'Pakistan'], $customPhysical, $customDate);
        // An existing store that never had settings, and one missing a category.
        $this->insert($database, 523, self::COUNTRY, self::PHYSICAL, null);
        $this->useTenant($database);
        $before = collect($this->rows($database))->keyBy('store_id')->all();

        // Backfill / tenant migrations (and even a provisioning re-run) leave saved categories alone.
        foreach ([520, 521] as $storeId) {
            app(DefaultLocalizationSettingsSeeder::class)->run($storeId);
            app(DefaultLocalizationSettingsSeeder::class)->run($storeId, true);
        }
        app(DefaultLocalizationSettingsSeeder::class)->run(522);
        app(DefaultLocalizationSettingsSeeder::class)->run(523);
        $after = collect($this->rows($database))->keyBy('store_id')->all();

        foreach ([520, 521] as $storeId) {
            $this->assertSame($before[$storeId], $after[$storeId], "store {$storeId}");
        }
        // Missing settings of existing stores get the values they were already served.
        $this->assertSame(self::PHYSICAL, $after[522]['physical_dimensions']);
        $this->assertSame(self::DATE, $after[522]['date_timezone']);
        $this->assertSame(self::PHYSICAL, $after[523]['physical_dimensions']);
        $this->assertSame(self::DATE, $after[523]['date_timezone']);

        // Reads of a store without settings: the previous values (product
        // weights stay in pounds, dimensions in centimetres).
        $read = LocalizationSetting::forStore(530);
        $this->assertSame(self::PHYSICAL, $read['physical_dimensions']);
        $this->assertSame(self::DATE, $read['date_timezone']);
        $this->assertSame('LB', \App\Services\Shipping\ShippingPackageBuilder::storeWeightUnit(530));
    }

    public function test_a_new_store_receives_all_three_categories(): void
    {
        $database = $this->tenantDatabase();
        $this->useTenant($database);

        $result = app(DefaultLocalizationSettingsSeeder::class)->run(501);

        $this->assertSame(['status' => 'processed', 'created' => LocalizationSetting::CATEGORIES, 'existing' => []], $result);
        $rows = $this->rows($database);
        $this->assertCount(1, $rows);
        $this->assertSame(501, (int) $rows[0]['store_id']);
        $this->assertSame(self::COUNTRY, $rows[0]['country']);
        $this->assertSame(self::PHYSICAL, $rows[0]['physical_dimensions']);
        $this->assertSame(self::DATE, $rows[0]['date_timezone']);
    }

    public function test_only_the_missing_category_is_created_and_customized_ones_are_kept(): void
    {
        $database = $this->tenantDatabase();
        $customCountry = ['country_code' => 'GB', 'default_country' => 'United Kingdom'];
        $customPhysical = self::PHYSICAL + [];
        $customPhysical['weight_unit'] = 'kg';
        $customPhysical['length_unit'] = 'in';
        $this->insert($database, 502, $customCountry, $customPhysical, null);
        $this->useTenant($database);

        $result = app(DefaultLocalizationSettingsSeeder::class)->run(502);

        $this->assertSame(['date_timezone'], $result['created']);
        $this->assertSame(['country', 'physical_dimensions'], $result['existing']);
        $row = $this->rows($database)[0];
        $this->assertSame($customCountry, $row['country']);
        $this->assertSame($customPhysical, $row['physical_dimensions']);
        $this->assertSame(self::DATE, $row['date_timezone']);
    }

    public function test_an_empty_category_counts_as_missing(): void
    {
        $database = $this->tenantDatabase();
        $this->insert($database, 503, [], self::PHYSICAL, self::DATE);
        $this->useTenant($database);

        $result = app(DefaultLocalizationSettingsSeeder::class)->run(503);

        $this->assertSame(['country'], $result['created']);
        $this->assertSame(self::COUNTRY, $this->rows($database)[0]['country']);
    }

    public function test_repeated_runs_create_no_duplicates_and_change_nothing(): void
    {
        $database = $this->tenantDatabase();
        $this->useTenant($database);
        $seeder = app(DefaultLocalizationSettingsSeeder::class);

        $seeder->run(504);
        $before = $this->rows($database);
        $second = $seeder->run(504);

        $this->assertSame([], $second['created']);
        $this->assertSame(LocalizationSetting::CATEGORIES, $second['existing']);
        $this->assertSame($before, $this->rows($database));
        $this->assertCount(1, $this->rows($database));
    }

    public function test_the_backfill_command_fills_every_active_tenant_in_its_own_database(): void
    {
        $first = $this->tenantDatabase();
        $second = $this->tenantDatabase();
        $noTable = $this->tenantDatabase(false);
        $inactive = $this->tenantDatabase();
        $custom = ['country_code' => 'PK', 'default_country' => 'Pakistan'];
        $this->insert($first, 601, $custom, null, null);
        $this->store(1, 601, $first);
        $this->store(2, 602, $second);
        $this->store(3, 603, $noTable);
        $this->store(4, 604, $inactive, 'provisioning');

        $this->artisan('localization-settings:ensure-defaults')->assertExitCode(0);
        $this->artisan('localization-settings:ensure-defaults')->assertExitCode(0);

        $firstRows = $this->rows($first);
        $this->assertCount(1, $firstRows);
        $this->assertSame(601, (int) $firstRows[0]['store_id']);
        $this->assertSame($custom, $firstRows[0]['country']);
        $this->assertSame(self::PHYSICAL, $firstRows[0]['physical_dimensions']);
        $this->assertSame(self::DATE, $firstRows[0]['date_timezone']);

        $secondRows = $this->rows($second);
        $this->assertCount(1, $secondRows);
        $this->assertSame(602, (int) $secondRows[0]['store_id']);
        $this->assertSame(self::COUNTRY, $secondRows[0]['country']);

        // Inactive tenants are not opened; nothing is written to them.
        $this->assertSame([], $this->rows($inactive));
        $this->assertNotContains($inactive, $this->opened);
    }

    public function test_migrate_all_tenants_also_ensures_localization_defaults(): void
    {
        $database = $this->tenantDatabase();
        $this->store(1, 701, $database);
        $runner = Mockery::mock(TenantMigrationRunner::class);
        $runner->shouldReceive('migrateCurrentTenant')->once()->andReturn(0);
        $this->app->instance(TenantMigrationRunner::class, $runner);

        $this->artisan('app:migrate-all-tenants')->assertExitCode(0);

        $rows = $this->rows($database);
        $this->assertCount(1, $rows);
        $this->assertSame(701, (int) $rows[0]['store_id']);
        $this->assertSame(self::PHYSICAL, $rows[0]['physical_dimensions']);
    }

    public function test_different_stores_read_their_own_settings(): void
    {
        $database = $this->tenantDatabase();
        $metric = array_merge(self::PHYSICAL, ['weight_unit' => 'kg']);
        $imperial = array_merge(self::PHYSICAL, ['weight_unit' => 'oz', 'length_unit' => 'in']);
        $this->insert($database, 801, self::COUNTRY, $metric, self::DATE);
        $this->insert($database, 802, ['country_code' => 'GB', 'default_country' => 'United Kingdom'], $imperial, self::DATE);
        $this->useTenant($database);

        $this->assertSame('kg', LocalizationSetting::forStore(801)['physical_dimensions']['weight_unit']);
        $this->assertSame('oz', LocalizationSetting::forStore(802)['physical_dimensions']['weight_unit']);
        $this->assertSame('GB', LocalizationSetting::forStore(802)['country']['country_code']);
    }

    public function test_reading_a_store_without_settings_gives_defaults_and_writes_nothing(): void
    {
        $database = $this->tenantDatabase();
        $this->useTenant($database);

        $settings = LocalizationSetting::forStore(901);

        $this->assertSame(self::PHYSICAL, $settings['physical_dimensions']);
        $this->assertSame([], $this->rows($database));
    }

    public function test_the_dashboard_read_fills_only_a_missing_category(): void
    {
        $database = $this->tenantDatabase();
        $custom = array_merge(self::PHYSICAL, ['weight_unit' => 'g']);
        $this->insert($database, 902, null, $custom, self::DATE);
        $this->useTenant($database);
        request()->attributes->set('resolved_store', (object) ['legacy_store_id' => 902]);

        $settings = LocalizationSetting::getForCurrentStore();

        $this->assertSame(self::COUNTRY, $settings->country);
        $this->assertSame($custom, $settings->physical_dimensions);
        $this->assertCount(1, $this->rows($database));
        $this->assertSame($custom, $this->rows($database)[0]['physical_dimensions']);
    }
}
