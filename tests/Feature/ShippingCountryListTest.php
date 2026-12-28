<?php

namespace Tests\Feature;

use App\Models\CentralUser;
use App\Models\ShippingMethod;
use App\Models\ShippingSetting;
use App\Models\ShippingZone;
use App\Services\StoreUserStatus;
use App\Services\TenantCredentialResolver;
use App\Services\TenantDatabaseManager;
use App\Services\TenantMigrationHistory;
use Database\Seeders\ShippingSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

/**
 * Country list strategy (tenant shipping_settings.country_list_strategy),
 * its dashboard API, and the storefront country and state dropdowns, which
 * read the npm package country-state-city through Node. The package is really
 * run; expected values come from its own public entry point.
 */
class ShippingCountryListTest extends TestCase
{
    private const STORE_ID = 10;
    private const OTHER_STORE_ID = 11;
    private const STORES = [self::STORE_ID => 'store-aaaaaaaaaaaa', self::OTHER_STORE_ID => 'store-bbbbbbbbbbbb'];

    private const ALL = 'DISPLAY_ALL_COUNTRIES';
    private const SHIPPABLE = 'DISPLAY_ONLY_SHIPPABLE_COUNTRIES';
    private const GET_URL = '/api/dashboard/shipping-settings/country-list';
    private const POST_URL = '/api/dashboard/shipping-settings/country-list';

    private const MIGRATION = '2026_12_15_000001_add_country_list_strategy_to_shipping_settings_table';

    /** @var array<string, array> package data, read once per run */
    private static array $package = [];

    /** @var string[] tenant sqlite files */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cache.default' => 'array',
            'services.fedex' => [],
            'database.connections.central' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.connections.tenant' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        ]);
        DB::purge('central');
        DB::purge('tenant');

        Schema::connection('central')->create('stores', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->string('store_hash')->unique();
            $table->unsignedBigInteger('legacy_store_id')->nullable();
            $table->string('tenant_database')->nullable();
            $table->string('provisioning_status')->default('active');
        });
        foreach (self::STORES as $storeId => $hash) {
            DB::connection('central')->table('stores')->insert(['name' => $hash, 'store_hash' => $hash, 'legacy_store_id' => $storeId]);
        }

        $this->createShippingTables();
        $this->migration('2026_12_12_000003_create_shipping_settings_table')->up();
        $this->migration()->up();

        // Both stores share this one tenant database: only store_id separates them.
        $resolver = Mockery::mock(TenantCredentialResolver::class);
        $resolver->shouldReceive('connectByStoreHash')->andReturnUsing(
            fn (string $hash) => DB::connection('central')->table('stores')->where('store_hash', $hash)->first()
        );
        $resolver->shouldReceive('disconnect')->zeroOrMoreTimes();
        $this->app->instance(TenantCredentialResolver::class, $resolver);

        // No carrier (or any other) HTTP request may be made.
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        DB::purge('tenant');
        foreach ($this->files as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    // ---------------------------------------------------------------- helpers

    private function createShippingTables(): void
    {
        $schema = Schema::connection('tenant');
        $schema->create('shipping_zones', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id')->nullable();
            $table->string('name');
            $table->string('zone_type')->default('country');
            $table->longText('countries')->nullable();
            $table->longText('states')->nullable();
            $table->longText('zip_ranges')->nullable();
            $table->boolean('is_active')->default(true);
            $table->integer('sort_order')->default(0);
            $table->timestamps();
        });
        $schema->create('shipping_methods', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('shipping_zone_id');
            $table->unsignedBigInteger('store_id')->nullable();
            $table->string('method_type');
            $table->string('charge_shipping_by')->nullable();
            $table->string('display_name');
            $table->boolean('is_active')->default(true);
            $table->integer('sort_order')->default(0);
            $table->decimal('flat_rate_amount', 10, 2)->nullable();
            $table->string('flat_rate_type')->nullable();
            $table->decimal('weight_threshold', 10, 2)->nullable();
            $table->decimal('weight_rate_amount', 10, 2)->nullable();
            $table->decimal('default_shipping_cost', 10, 2)->nullable();
            $table->string('rate_display_type')->nullable();
            $table->json('ranges')->nullable();
            $table->decimal('free_shipping_min_order', 10, 2)->nullable();
            $table->boolean('use_discounted_subtotal')->default(false);
            $table->boolean('exclude_fixed_shipping_products')->default(false);
            $table->decimal('handling_fee_amount', 10, 2)->nullable();
            $table->string('handling_fee_amount_type')->nullable();
            $table->text('custom_description')->nullable();
            $table->timestamps();
        });
        $schema->create('fedex_configurations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('shipping_method_id');
            $table->boolean('is_connected')->default(false);
            $table->timestamps();
        });
        $schema->create('fedex_accounts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id')->unique();
            $table->string('api_base_url')->nullable();
            $table->boolean('is_connected')->default(false);
            $table->timestamps();
        });
    }

    private function migration(string $name = self::MIGRATION): object
    {
        return require database_path("migrations/tenant/{$name}.php");
    }

    private function settings(): \Illuminate\Database\Query\Builder
    {
        return DB::connection('tenant')->table('shipping_settings');
    }

    private function saveSettings(int $storeId, ?string $strategy, string $message = 'Custom.'): void
    {
        $this->settings()->updateOrInsert(['store_id' => $storeId], ['out_of_delivery_zone_message' => $message, 'country_list_strategy' => $strategy]);
    }

    private function zone(array $countries, array $attrs = [], int $storeId = self::STORE_ID): ShippingZone
    {
        return ShippingZone::create($attrs + ['store_id' => $storeId, 'name' => implode(',', $countries), 'zone_type' => 'country', 'countries' => $countries, 'is_active' => true]);
    }

    private function method(ShippingZone $zone, bool $active, string $type = 'flat_rate'): ShippingMethod
    {
        return ShippingMethod::create(['store_id' => $zone->store_id, 'shipping_zone_id' => $zone->id, 'method_type' => $type, 'display_name' => $type, 'flat_rate_amount' => 5, 'is_active' => $active]);
    }

    private function dashboard(): self
    {
        return $this->withoutMiddleware([
            \App\Http\Middleware\Authenticate::class,
            \Illuminate\Auth\Middleware\Authenticate::class,
            \App\Http\Middleware\CheckPermission::class,
            \App\Http\Middleware\ResolveStoreByHash::class,
            \App\Http\Middleware\ConnectTenantDatabase::class,
            \App\Http\Middleware\ResolveDashboardTenant::class,
            \App\Http\Middleware\LogStaffSettingsChange::class,
        ]);
    }

    private function countries(int $storeId = self::STORE_ID): array
    {
        return $this->getJson('/api/web/shipping/countries', ['X-Store-Hash' => self::STORES[$storeId]])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Shipping countries retrieved successfully.')
            ->json('data');
    }

    /** Listed codes with the "only shippable" strategy saved. */
    private function shippableCodes(int $storeId = self::STORE_ID): array
    {
        $this->saveSettings($storeId, self::SHIPPABLE);

        return array_column($this->countries($storeId), 'value');
    }

    private function states(string $query): \Illuminate\Testing\TestResponse
    {
        return $this->getJson('/api/web/shipping/states' . $query, ['X-Store-Hash' => self::STORES[self::STORE_ID]]);
    }

    /** Evaluates an expression on the package's own public entry point. */
    private function package(string $expression): array
    {
        return self::$package[$expression] ??= json_decode(Process::path(base_path())->run([
            config('services.node.binary'), '-e', "const {Country, State} = require('country-state-city'); console.log(JSON.stringify({$expression}))",
        ])->throw()->output(), true);
    }

    private function packageCountries(): array
    {
        return $this->package('Country.getAllCountries().map(c => ({label: c.name, value: c.isoCode}))');
    }

    private function packageStates(string $country): array
    {
        return $this->package("State.getStatesOfCountry('{$country}').map(s => ({label: s.name, value: s.isoCode}))");
    }

    // ------------------------------------------------ migration, provisioning

    public function test_migration_fills_only_missing_values_and_is_repeatable(): void
    {
        $this->saveSettings(1, null);
        $this->saveSettings(2, self::SHIPPABLE);
        $this->saveSettings(3, self::ALL);
        $expected = [1 => self::ALL, 2 => self::SHIPPABLE, 3 => self::ALL];

        foreach ([1, 2] as $run) {
            $this->migration()->up();
            $this->assertSame($expected, $this->settings()->orderBy('store_id')->pluck('country_list_strategy', 'store_id')->all());
        }
        $this->assertSame(['Custom.'], $this->settings()->distinct()->pluck('out_of_delivery_zone_message')->all());

        $this->migration()->down();
        $this->assertFalse(Schema::connection('tenant')->hasColumn('shipping_settings', 'country_list_strategy'));
        $this->assertSame(3, $this->settings()->count());
        // Before the migration has run, the default is used.
        $this->assertSame(self::ALL, ShippingSetting::countryListStrategy(2));

        // A tenant whose rows predate the column.
        $this->migration()->up();
        $this->assertSame([self::ALL], $this->settings()->distinct()->pluck('country_list_strategy')->all());
    }

    public function test_migrate_all_tenants_adds_the_default_to_every_existing_tenant_and_keeps_choices(): void
    {
        $storeIds = [self::STORE_ID, self::OTHER_STORE_ID];
        foreach ($storeIds as $storeId) {
            $file = tempnam(sys_get_temp_dir(), 'nts_tenant_');
            $this->files[$storeId] = $file;
            DB::connection('central')->table('stores')->where('legacy_store_id', $storeId)->update(['tenant_database' => $file]);
            $this->useTenant($file);
            Schema::connection('tenant')->create('shipping_settings', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('store_id')->unique();
                $table->text('out_of_delivery_zone_message');
                $table->timestamps();
            });
            $this->settings()->insert(['store_id' => $storeId, 'out_of_delivery_zone_message' => "Message {$storeId}"]);
            // Every other tenant migration already ran on this tenant.
            Schema::connection('tenant')->create(TenantMigrationHistory::TABLE, function (Blueprint $table) {
                $table->id();
                $table->string('migration');
                $table->unsignedInteger('batch');
            });
            foreach (glob(database_path('migrations/tenant/*.php')) as $path) {
                if (basename($path, '.php') !== self::MIGRATION) {
                    DB::connection('tenant')->table(TenantMigrationHistory::TABLE)->insert(['migration' => basename($path, '.php'), 'batch' => 1]);
                }
            }
        }

        $manager = Mockery::mock(TenantDatabaseManager::class);
        $manager->shouldReceive('connectForStore')->andReturnUsing(fn (object $store) => $this->useTenant($store->tenant_database));
        $manager->shouldReceive('disconnect')->andReturnUsing(fn () => DB::purge('tenant'));
        $this->app->instance(TenantDatabaseManager::class, $manager);

        $this->artisan('app:migrate-all-tenants')->assertSuccessful();
        foreach ($storeIds as $storeId) {
            $this->useTenant($this->files[$storeId]);
            $this->assertSame([self::ALL], $this->settings()->pluck('country_list_strategy')->all());
            $this->assertSame(["Message {$storeId}"], $this->settings()->pluck('out_of_delivery_zone_message')->all());
        }

        // A merchant chooses; the next runs keep it, even if the migration itself is repeated.
        $this->settings()->update(['country_list_strategy' => self::SHIPPABLE]);
        $this->artisan('app:migrate-all-tenants')->assertSuccessful();
        $this->useTenant($this->files[self::OTHER_STORE_ID]);
        DB::connection('tenant')->table(TenantMigrationHistory::TABLE)->where('migration', self::MIGRATION)->delete();
        $this->artisan('app:migrate-all-tenants')->assertSuccessful();
        $this->useTenant($this->files[self::OTHER_STORE_ID]);
        $this->assertSame([self::SHIPPABLE], $this->settings()->pluck('country_list_strategy')->all());

        $this->assertFalse(Schema::connection('central')->hasTable('shipping_settings'));
    }

    private function useTenant(string $file): void
    {
        config(['database.connections.tenant.database' => $file]);
        DB::purge('tenant');
    }

    public function test_provisioning_seeds_the_default_once_and_keeps_saved_values(): void
    {
        app(ShippingSeeder::class)->run(self::STORE_ID);
        $row = $this->settings()->where('store_id', self::STORE_ID)->first();
        $this->assertSame(self::ALL, $row->country_list_strategy);
        $this->assertSame(ShippingSetting::DEFAULT_OUT_OF_DELIVERY_ZONE_MESSAGE, $row->out_of_delivery_zone_message);

        $this->saveSettings(self::STORE_ID, self::SHIPPABLE);
        app(ShippingSeeder::class)->run(self::STORE_ID);
        $this->assertSame([self::SHIPPABLE], $this->settings()->pluck('country_list_strategy')->all());
        $this->assertSame(['Custom.'], $this->settings()->pluck('out_of_delivery_zone_message')->all());

        $this->saveSettings(self::STORE_ID, null);
        app(ShippingSeeder::class)->run(self::STORE_ID);
        $this->assertSame([self::ALL], $this->settings()->pluck('country_list_strategy')->all());
    }

    // ---------------------------------------------------------- dashboard API

    public function test_dashboard_get_returns_the_saved_value_or_the_default(): void
    {
        $get = fn () => $this->dashboard()->getJson(self::GET_URL, ['storeId' => (string) self::STORE_ID])->assertOk();

        $get()->assertExactJson(['success' => true, 'data' => ['countryListStrategy' => self::ALL]]);
        $this->saveSettings(self::STORE_ID, null);
        $get()->assertJsonPath('data.countryListStrategy', self::ALL);
        $this->saveSettings(self::STORE_ID, self::SHIPPABLE);
        $get()->assertJsonPath('data.countryListStrategy', self::SHIPPABLE);
    }

    public function test_dashboard_post_saves_only_the_strategy_of_the_current_store(): void
    {
        $this->saveSettings(self::STORE_ID, self::ALL, 'Mine.');
        $this->saveSettings(self::OTHER_STORE_ID, self::ALL, 'Theirs.');

        foreach ([self::SHIPPABLE, self::ALL, self::SHIPPABLE] as $strategy) {
            $this->dashboard()->postJson(self::POST_URL, ['countryListStrategy' => $strategy, 'outOfDeliveryZoneMessage' => 'Ignored.'], ['storeId' => (string) self::STORE_ID])
                ->assertOk()->assertJsonPath('success', true)->assertJsonPath('data', ['countryListStrategy' => $strategy]);
            $this->assertSame($strategy, $this->settings()->where('store_id', self::STORE_ID)->value('country_list_strategy'));
        }

        $this->assertSame([self::STORE_ID => 'Mine.', self::OTHER_STORE_ID => 'Theirs.'], $this->settings()->pluck('out_of_delivery_zone_message', 'store_id')->all());
        $this->dashboard()->getJson(self::GET_URL, ['storeId' => (string) self::OTHER_STORE_ID])->assertJsonPath('data.countryListStrategy', self::ALL);
    }

    public function test_dashboard_post_creates_one_row_for_a_store_without_settings(): void
    {
        $this->dashboard()->postJson(self::POST_URL, ['countryListStrategy' => self::SHIPPABLE], ['storeId' => (string) self::STORE_ID])->assertOk();

        $this->assertSame(1, $this->settings()->count());
        $this->assertSame(self::SHIPPABLE, $this->settings()->value('country_list_strategy'));
        $this->assertSame(ShippingSetting::DEFAULT_OUT_OF_DELIVERY_ZONE_MESSAGE, $this->settings()->value('out_of_delivery_zone_message'));
    }

    public function test_dashboard_post_rejects_invalid_values(): void
    {
        $this->saveSettings(self::STORE_ID, self::SHIPPABLE);

        foreach ([[], ['countryListStrategy' => null], ['countryListStrategy' => ''], ['countryListStrategy' => 'ALL'], ['countryListStrategy' => 'display_all_countries'], ['countryListStrategy' => [self::ALL]]] as $payload) {
            $this->dashboard()->postJson(self::POST_URL, $payload, ['storeId' => (string) self::STORE_ID])
                ->assertStatus(422)->assertJsonValidationErrors(['countryListStrategy']);
        }
        $this->assertSame(self::SHIPPABLE, $this->settings()->value('country_list_strategy'));
    }

    public function test_dashboard_routes_keep_the_shipping_settings_middleware(): void
    {
        $middleware = fn (string $method, string $uri) => Route::getRoutes()->match(request()->create($uri, $method))->gatherMiddleware();
        $existing = $middleware('GET', '/api/dashboard/shipping-settings/get-out-of-delivery-zone-message');

        $this->assertContains('permission:manage_shipping', $existing);
        $this->assertSame($existing, $middleware('GET', self::GET_URL));
        $this->assertSame($existing, $middleware('POST', self::POST_URL));
        $this->postJson(self::POST_URL, ['countryListStrategy' => self::ALL], ['X-Store-Hash' => self::STORES[self::STORE_ID]])->assertUnauthorized();
    }

    public function test_country_list_is_the_only_dashboard_route_of_the_setting(): void
    {
        $routes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => in_array($route->getActionMethod(), ['showCountryListStrategy', 'updateCountryListStrategy'], true))
            ->map(fn ($route) => $route->methods()[0] . ' /' . $route->uri())
            ->sort()->values()->all();
        $this->assertSame(['GET ' . self::GET_URL, 'POST ' . self::POST_URL], $routes);

        // The earlier paths are gone, without aliases.
        $headers = ['X-Store-Hash' => self::STORES[self::STORE_ID]];
        $this->getJson('/api/dashboard/shipping-settings/get-country-list-strategy', $headers)->assertNotFound();
        $this->postJson('/api/dashboard/shipping-settings/update-country-list-strategy', ['countryListStrategy' => self::ALL], $headers)->assertNotFound();
    }

    public function test_dashboard_routes_enforce_the_store_the_token_and_manage_shipping(): void
    {
        $tokens = $this->createStaff();
        $call = function (string $method, ?string $user, ?string $hash = self::STORES[self::STORE_ID]) use ($tokens) {
            $this->app['auth']->forgetGuards();
            $this->flushHeaders();
            DB::setDefaultConnection('central');

            return $this->json($method, self::GET_URL, $method === 'POST' ? ['countryListStrategy' => self::SHIPPABLE] : [], array_filter([
                'X-Store-Hash' => $hash,
                'Authorization' => $user === null ? null : 'Bearer ' . ($tokens[$user] ?? $user),
            ]));
        };

        try {
            foreach (['GET', 'POST'] as $method) {
                $call($method, null)->assertUnauthorized()->assertExactJson(['message' => 'Unauthenticated.']);
                $call($method, 'not-a-token')->assertUnauthorized();
                $call($method, 'owner', null)->assertStatus(400)->assertJsonPath('message', 'The store could not be identified.');
                $call($method, 'owner', 'abc')->assertStatus(400)->assertJsonPath('message', 'The store could not be identified.');
                $call($method, 'owner', 'store-cccccccccccc')->assertNotFound()->assertJsonPath('message', 'Store not found.');
                $call($method, 'noPermission')->assertForbidden()->assertJsonPath('message', 'You do not have permission to access this resource.');
                // "settings" alone, or manage_shipping of another store, is not enough.
                $call($method, 'settingsOnly')->assertForbidden()->assertJsonPath('message', 'You do not have permission to access this resource.');
                $call($method, 'shipping', self::STORES[self::OTHER_STORE_ID])->assertForbidden()->assertJsonPath('message', 'You do not have access to this store.');
                $call($method, 'inactive')->assertForbidden()->assertJsonPath('message', 'Your account is inactive for this store.');
                $call($method, 'customer')->assertForbidden()->assertJsonPath('message', 'Unauthorized dashboard access.');
            }
            $this->assertSame(0, $this->settings()->count(), 'a rejected request saves nothing');

            foreach (['owner', 'shipping'] as $user) {
                $call('POST', $user)->assertOk()->assertJsonPath('data.countryListStrategy', self::SHIPPABLE);
                $call('GET', $user)->assertOk()->assertJsonPath('data.countryListStrategy', self::SHIPPABLE);
            }
        } finally {
            StoreUserStatus::flush();
        }
    }

    /** @return array<string, string> user => Bearer token */
    private function createStaff(): array
    {
        $schema = Schema::connection('central');
        $schema->table('stores', fn (Blueprint $table) => $table->unsignedBigInteger('user_id')->nullable());
        $schema->create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email');
            $table->integer('userRole');
            $table->string('password');
            $table->timestamps();
        });
        $schema->create('store_user', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('store_id');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        $schema->create('permissions', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });
        $schema->create('user_permissions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('permission_id');
            $table->unsignedBigInteger('store_id');
            $table->timestamps();
        });
        foreach (['central', 'tenant'] as $connection) {
            Schema::connection($connection)->create('personal_access_tokens', function (Blueprint $table) {
                $table->id();
                $table->morphs('tokenable');
                $table->string('name');
                $table->string('token', 64)->unique();
                $table->text('abilities')->nullable();
                $table->timestamp('last_used_at')->nullable();
                $table->timestamp('expires_at')->nullable();
                $table->timestamps();
            });
        }
        StoreUserStatus::flush();

        $central = DB::connection('central');
        $central->table('permissions')->insert([['id' => 1, 'name' => 'manage_shipping'], ['id' => 2, 'name' => 'settings']]);
        DB::setDefaultConnection('central');

        $tokens = [];
        foreach (['owner' => null, 'shipping' => 1, 'inactive' => 1, 'settingsOnly' => 2, 'noPermission' => null, 'customer' => null] as $name => $permission) {
            $user = new CentralUser();
            $user->forceFill(['name' => $name, 'email' => "{$name}@example.test", 'userRole' => $name === 'customer' ? 2 : 3, 'password' => 'x'])->save();
            $tokens[$name] = $user->createToken('test')->plainTextToken;
            if ($name === 'owner') {
                $central->table('stores')->where('id', 1)->update(['user_id' => $user->id]);
                continue;
            }
            $central->table('store_user')->insert(['user_id' => $user->id, 'store_id' => 1, 'is_active' => $name !== 'inactive']);
            if ($permission !== null) {
                $central->table('user_permissions')->insert(['user_id' => $user->id, 'permission_id' => $permission, 'store_id' => 1]);
            }
        }

        return $tokens;
    }

    // ------------------------------------------------------ storefront countries

    public function test_all_countries_strategy_returns_the_whole_package_list(): void
    {
        $this->zone(['US']);
        $this->assertSame($this->packageCountries(), $this->countries());
        $this->assertGreaterThan(200, count($this->countries()));
        $this->assertContains(['label' => 'Pakistan', 'value' => 'PK'], $this->countries());
    }

    public function test_only_countries_of_active_zones_with_an_enabled_method_are_listed(): void
    {
        $a = $this->zone(['US', 'GB']);             // one of two enabled
        $this->method($a, false);
        $this->method($a, true, 'free_shipping');
        $this->method($this->zone(['CA', 'AU']), false); // all disabled
        $c = $this->zone(['PK']);                   // two enabled
        $this->method($c, true);
        $this->method($c, true, 'pickup_in_store');
        $this->method($this->zone(['DE'], ['is_active' => false]), true);
        $this->zone(['FR']);                        // no methods

        $this->assertSame(['PK', 'GB', 'US'], $this->shippableCodes());
        // Names, codes and order are the package's.
        $this->assertSame(
            array_values(array_filter($this->packageCountries(), fn ($country) => in_array($country['value'], ['PK', 'GB', 'US'], true))),
            $this->countries()
        );
    }

    public function test_overlapping_zones_list_a_country_once_when_any_zone_can_ship(): void
    {
        $this->method($this->zone(['US', 'CA']), true);
        $this->method($this->zone(['US']), true);
        $this->method($this->zone(['MX'], ['is_active' => false]), true);
        $this->method($this->zone(['MX']), false);
        $this->method($this->zone(['MX']), true);

        $this->assertSame(['CA', 'MX', 'US'], $this->shippableCodes());
    }

    public function test_state_and_zip_zones_make_their_country_available(): void
    {
        $this->method($this->zone(['US'], ['zone_type' => 'state', 'states' => ['US-CA', 'CA-ON']]), true);
        $this->method($this->zone(['GB'], ['zone_type' => 'zip_range', 'zip_ranges' => ['SW1*', ['from' => '100', 'to' => '200']]]), true);

        $this->assertSame(['CA', 'GB', 'US'], $this->shippableCodes());
    }

    public function test_rest_of_world_lists_every_country_only_with_an_enabled_method(): void
    {
        $this->method($this->zone(['US']), true);
        $this->method($this->zone(['CA']), false);
        $row = $this->zone(['*'], ['zone_type' => 'rest_of_world']);
        $this->assertSame(['US'], $this->shippableCodes(), 'no methods');

        $method = $this->method($row, false);
        $this->assertSame(['US'], $this->shippableCodes(), 'all disabled');

        $method->update(['is_active' => true]);
        $row->update(['is_active' => false]);
        $this->assertSame(['US'], $this->shippableCodes(), 'inactive');

        $row->update(['is_active' => true]);
        $this->shippableCodes();
        $this->assertSame($this->packageCountries(), $this->countries());
    }

    public function test_fedex_counts_only_while_the_account_is_connected(): void
    {
        $method = $this->method($this->zone(['US']), true, 'fedex_realtime');
        $this->assertSame([], $this->shippableCodes(), 'not configured');

        DB::connection('tenant')->table('fedex_configurations')->insert(['shipping_method_id' => $method->id]);
        DB::connection('tenant')->table('fedex_accounts')->insert(['store_id' => self::STORE_ID, 'is_connected' => false]);
        $this->app->forgetScopedInstances();
        $this->assertSame([], $this->shippableCodes(), 'disconnected');

        DB::connection('tenant')->table('fedex_accounts')->update(['is_connected' => true]);
        $this->app->forgetScopedInstances();
        $this->assertSame(['US'], $this->shippableCodes());
    }

    public function test_each_store_uses_its_own_strategy_and_zones(): void
    {
        $this->method($this->zone(['US']), true);
        $this->method($this->zone(['PK'], [], self::OTHER_STORE_ID), true);
        $this->method($this->zone(['*'], ['zone_type' => 'rest_of_world'], 99), true);

        $this->assertSame(['US'], $this->shippableCodes());
        $this->assertCount(count($this->packageCountries()), $this->countries(self::OTHER_STORE_ID));
        $this->assertSame(['PK'], $this->shippableCodes(self::OTHER_STORE_ID));
        $this->assertSame(['US'], $this->shippableCodes());

        $this->getJson('/api/web/shipping/countries', ['X-Store-Hash' => ''])->assertStatus(400);
        $this->getJson('/api/web/shipping/countries', ['X-Store-Hash' => 'store-cccccccccccc'])->assertNotFound();
    }

    // --------------------------------------------------------- storefront states

    public function test_states_match_the_package_for_every_kind_of_country(): void
    {
        foreach (['US' => 'California', 'GB' => 'England', 'PK' => 'Punjab', 'CA' => 'Ontario', 'AU' => 'Victoria', 'DE' => 'Bavaria'] as $country => $state) {
            $data = $this->states("?country={$country}")->assertOk()->assertJsonPath('success', true)
                ->assertJsonPath('message', 'States retrieved successfully.')->json('data');
            $this->assertSame($this->packageStates($country), $data, $country);
            $this->assertContains($state, array_column($data, 'label'), $country);
            foreach ($data as $option) {
                $this->assertSame(['label', 'value'], array_keys($option));
                $this->assertNotSame('', $option['value']);
            }
        }
        $this->assertNotContains('Ontario', array_column($this->states('?country=US')->json('data'), 'label'));
        $this->assertSame($this->packageStates('US'), $this->states('?country=us')->assertOk()->json('data'));
    }

    public function test_states_do_not_depend_on_the_country_strategy(): void
    {
        $this->assertSame([], $this->shippableCodes());
        $this->assertSame($this->packageStates('US'), $this->states('?country=US')->assertOk()->json('data'));
    }

    public function test_a_country_without_states_returns_an_empty_list(): void
    {
        $this->states('?country=AQ')->assertOk()->assertExactJson(['success' => true, 'message' => 'States retrieved successfully.', 'data' => [], 'requiresState' => false, 'cartRequiresState' => false, 'hasPostalCodes' => true]);
    }

    public function test_states_tell_which_address_fields_the_country_needs(): void
    {
        // [checkout requires state, cart estimate requires state, has postal codes],
        // as BigCommerce's checkout and cart "Estimate Shipping" form.
        foreach ([
            'US' => [true, true, true], 'ca' => [true, true, true], 'AU' => [true, true, true],
            'DE' => [false, true, true], 'IN' => [false, true, true], 'AE' => [false, true, false],
            'PK' => [false, false, true], 'GB' => [false, false, true], 'HK' => [false, false, false],
        ] as $country => [$requiresState, $cartRequiresState, $hasPostalCodes]) {
            $this->states("?country={$country}")->assertOk()
                ->assertJsonPath('requiresState', $requiresState)
                ->assertJsonPath('cartRequiresState', $cartRequiresState)
                ->assertJsonPath('hasPostalCodes', $hasPostalCodes);
        }
    }

    public function test_invalid_countries_are_rejected(): void
    {
        foreach (['', '?country=', '?country=USA', '?country=U1', '?country=United%20States', '?country=ZZ', '?country[]=US', '?country=--'] as $query) {
            $this->states($query)->assertStatus(422)->assertJsonPath('success', false)->assertJsonStructure(['message', 'errors' => ['country']]);
        }
    }

    // --------------------------------------------------------------- Node bridge

    public function test_node_runs_once_per_list_and_failures_are_not_cached(): void
    {
        $commands = [];
        $results = [
            Process::result(errorOutput: 'boom', exitCode: 1),
            Process::result(json_encode([['label' => 'United States', 'value' => 'US']])),
            Process::result(json_encode([['label' => 'Texas', 'value' => 'TX']])),
        ];
        Process::fake(function ($process) use (&$commands, &$results) {
            $commands[] = array_slice($process->command, 2);

            return array_shift($results);
        });

        $this->getJson('/api/web/shipping/countries', ['X-Store-Hash' => self::STORES[self::STORE_ID]])
            ->assertStatus(500)->assertExactJson(['success' => false, 'message' => 'Shipping countries could not be retrieved.']);

        foreach ([1, 2] as $request) {
            $this->assertSame([['label' => 'United States', 'value' => 'US']], $this->countries());
            $this->assertSame([['label' => 'Texas', 'value' => 'TX']], $this->states('?country=US')->json('data'));
        }

        $this->assertSame([['countries'], ['countries'], ['states', 'US']], $commands);
    }
}
