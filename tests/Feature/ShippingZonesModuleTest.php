<?php

namespace Tests\Feature;

use App\Models\ShippingMethod;
use App\Models\ShippingZone;
use App\Services\Shipping\ShippingZoneMatcher;
use Database\Seeders\ShippingSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Shipping zones (BigCommerce-style): zone types, matching priority
 * ZIP → State → Country → Rest of World, overlapping/disabled/blocking
 * zones, tenant isolation, dashboard CRUD and checkout rate selection.
 *
 * sqlite in-memory tenant database mirroring the tenant schema columns of
 * shipping_zones / shipping_methods / fedex_configurations /
 * store_shipping_address / carts / products. No external calls.
 */
class ShippingZonesModuleTest extends TestCase
{
    private const STORE_ID = 10;
    private const OTHER_STORE_ID = 11;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.connections.central' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.connections.tenant'  => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        ]);
        DB::purge('central');
        DB::purge('tenant');

        $schema = Schema::connection('tenant');

        $schema->create('shipping_zones', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id')->nullable()->index();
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
            $table->unsignedBigInteger('shipping_zone_id')->index();
            $table->unsignedBigInteger('store_id')->nullable()->index();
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
            $table->string('rate_display_type')->nullable()->default('fixed');
            $table->json('ranges')->nullable();
            $table->decimal('free_shipping_min_order', 10, 2)->nullable();
            $table->text('custom_description')->nullable();
            $table->timestamps();
        });

        $schema->create('fedex_configurations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('shipping_method_id');
            $table->string('client_id');
            $table->text('client_secret');
            $table->string('account_number');
            $table->string('api_base_url')->default('https://apis-sandbox.fedex.com');
            $table->string('display_name')->default('FedEx');
            $table->string('dropoff_type')->default('DROPOFF_AT_FEDEX_LOCATION');
            $table->string('packaging_type')->default('YOUR_PACKAGING');
            $table->string('packing_method')->default('ALL_IN_ONE');
            $table->string('rate_type')->default('LIST');
            $table->boolean('include_package_value')->default(true);
            $table->string('destination_type')->default('COMMERCIAL');
            $table->boolean('is_connected')->default(true);
            $table->longText('enabled_services')->nullable();
            $table->timestamps();
        });

        $schema->create('store_shipping_address', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id')->nullable();
            $table->string('address_line_1')->nullable();
            $table->string('address_line_2')->nullable();
            $table->string('city')->nullable();
            $table->string('postal_code')->nullable();
            $table->string('country')->nullable();
            $table->string('country_code')->nullable();
            $table->string('state')->nullable();
            $table->string('state_code')->nullable();
            $table->string('phone_number')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        $schema->create('products', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->string('name');
            $table->decimal('price', 10, 2)->default(0);
            $table->decimal('sale_price', 10, 2)->nullable();
            $table->decimal('weight', 10, 2)->nullable();
            $table->longText('dimensions')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        $schema->create('carts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('session_id')->nullable();
            $table->unsignedBigInteger('product_id');
            $table->integer('quantity')->default(1);
            $table->boolean('isdraftcart')->default(false);
            $table->text('quote_token')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        // Current cart context (normal cart vs. active draft), as in the tenant schema.
        $schema->create('user_cart_contexts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('session_id')->nullable();
            $table->text('quote_token')->nullable();
            $table->timestamps();
        });

        // Prices are configured and requested in USD: no conversion call.
        Http::preventStrayRequests();
    }

    // ---------------------------------------------------------------- helpers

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

    private function headers(int $storeId = self::STORE_ID): array
    {
        return ['storeId' => (string) $storeId];
    }

    private function zone(array $attrs, int $storeId = self::STORE_ID): ShippingZone
    {
        return ShippingZone::create(array_merge(['store_id' => $storeId, 'is_active' => true, 'sort_order' => 0], $attrs));
    }

    private function flat(ShippingZone $zone, string $name, float $amount, array $attrs = []): ShippingMethod
    {
        return ShippingMethod::create(array_merge([
            'store_id' => $zone->store_id, 'shipping_zone_id' => $zone->id,
            'method_type' => 'flat_rate', 'display_name' => $name,
            'flat_rate_amount' => $amount, 'flat_rate_type' => 'per_order', 'is_active' => true,
        ], $attrs));
    }

    /** Typical store: ROW, US country, US-CA state, 902* ZIP zone. */
    private function standardZones(): array
    {
        $row = $this->zone(['name' => 'Rest of World', 'zone_type' => 'rest_of_world', 'countries' => ['*']]);
        $us  = $this->zone(['name' => 'United States', 'zone_type' => 'country', 'countries' => ['US', 'PR']]);
        $ca  = $this->zone(['name' => 'California', 'zone_type' => 'state', 'countries' => ['US'], 'states' => ['CA']]);
        $la  = $this->zone(['name' => 'LA', 'zone_type' => 'zip_range', 'countries' => ['US'], 'zip_ranges' => ['902*']]);

        $this->flat($row, 'International', 40);
        $this->flat($us, 'US Standard', 10);
        $this->flat($ca, 'California Standard', 7);
        $this->flat($la, 'LA Courier', 3);

        return compact('row', 'us', 'ca', 'la');
    }

    private function matcher(): ShippingZoneMatcher
    {
        return app(ShippingZoneMatcher::class);
    }

    private function rates(array $destination, int $storeId = self::STORE_ID, array $package = [])
    {
        return $this->dashboard()->postJson('/api/dashboard/checkout/get-shipping-rates', [
            'destination' => $destination,
            'currency'    => 'USD',
            'package'     => array_merge(['totalWeight' => 2, 'itemCount' => 1, 'orderTotal' => 50], $package),
        ], $this->headers($storeId));
    }

    // ---------------------------------------------------------- matching

    public function test_priority_zip_then_state_then_country_then_rest_of_world(): void
    {
        $z = $this->standardZones();
        $m = $this->matcher();

        $this->assertSame($z['la']->id, $m->match(self::STORE_ID, 'US', 'CA', '90210')->id);
        $this->assertSame($z['ca']->id, $m->match(self::STORE_ID, 'US', 'CA', '94105')->id);
        $this->assertSame($z['us']->id, $m->match(self::STORE_ID, 'US', 'NY', '10001')->id);
        $this->assertSame($z['us']->id, $m->match(self::STORE_ID, 'pr', null, null)->id);
        $this->assertSame($z['row']->id, $m->match(self::STORE_ID, 'GB', null, 'SW1A 1AA')->id);
        // ZIP zone matches the 902* postcode even without a state.
        $this->assertSame($z['la']->id, $m->match(self::STORE_ID, 'US', null, '90210-1234')->id);
        // State given as ISO 3166-2 "US-CA".
        $this->assertSame($z['ca']->id, $m->match(self::STORE_ID, 'US', 'US-CA', '94105')->id);
    }

    public function test_zip_zone_supports_exact_wildcard_range_and_multiple_codes(): void
    {
        $exact = $this->zone(['name' => 'Exact', 'zone_type' => 'zip_range', 'countries' => ['US'], 'zip_ranges' => ['10001', '10002']]);
        $range = $this->zone(['name' => 'Range', 'zone_type' => 'zip_range', 'countries' => ['US'], 'zip_ranges' => [['from' => '20000', 'to' => '20599']]]);
        $wild  = $this->zone(['name' => 'Wild', 'zone_type' => 'zip_range', 'countries' => ['US'], 'zip_ranges' => ['1000?', '2*']]);
        $uk    = $this->zone(['name' => 'London', 'zone_type' => 'zip_range', 'countries' => ['GB'], 'zip_ranges' => ['SW1A*']]);
        $m = $this->matcher();

        // Overlaps: exact beats wildcard; range beats wildcard; wildcard otherwise.
        $this->assertSame($exact->id, $m->match(self::STORE_ID, 'US', null, '10002')->id);
        $this->assertSame($wild->id, $m->match(self::STORE_ID, 'US', null, '10007')->id);
        $this->assertSame($range->id, $m->match(self::STORE_ID, 'US', null, '20450')->id);
        $this->assertSame($wild->id, $m->match(self::STORE_ID, 'US', null, '20600')->id);
        $this->assertSame($uk->id, $m->match(self::STORE_ID, 'GB', null, 'sw1a 1aa')->id);
        $this->assertNull($m->match(self::STORE_ID, 'GB', null, 'E1 6AN'));
        // ZIP zone is country-bound.
        $this->assertNull($m->match(self::STORE_ID, 'CA', null, '10001'));
    }

    public function test_overlapping_zones_at_same_level_resolve_by_specificity_then_sort_order(): void
    {
        $broad  = $this->zone(['name' => 'Broad', 'zone_type' => 'zip_range', 'countries' => ['US'], 'zip_ranges' => ['9*'], 'sort_order' => 0]);
        $narrow = $this->zone(['name' => 'Narrow', 'zone_type' => 'zip_range', 'countries' => ['US'], 'zip_ranges' => ['902*'], 'sort_order' => 5]);
        $this->assertSame($narrow->id, $this->matcher()->match(self::STORE_ID, 'US', null, '90210')->id);
        $this->assertSame($broad->id, $this->matcher()->match(self::STORE_ID, 'US', null, '95000')->id);

        // Legacy duplicate country zones (created before conflict checks): lowest sort_order wins.
        $first  = $this->zone(['name' => 'A', 'zone_type' => 'country', 'countries' => ['DE'], 'sort_order' => 1]);
        $this->zone(['name' => 'B', 'zone_type' => 'country', 'countries' => ['DE'], 'sort_order' => 2]);
        $this->assertSame($first->id, $this->matcher()->match(self::STORE_ID, 'DE')->id);
    }

    public function test_disabled_zones_are_ignored(): void
    {
        $z = $this->standardZones();
        $z['la']->update(['is_active' => false]);
        $z['row']->update(['is_active' => false]);

        $this->assertSame($z['ca']->id, $this->matcher()->match(self::STORE_ID, 'US', 'CA', '90210')->id);
        $this->assertNull($this->matcher()->match(self::STORE_ID, 'FR'));
    }

    public function test_legacy_rows_keep_working(): void
    {
        // Seeder-style rows: ROW stored as country '*'; a 'country' row with states acts as a state zone.
        $row   = $this->zone(['name' => 'ROW', 'zone_type' => 'country', 'countries' => ['*']]);
        $state = $this->zone(['name' => 'TX', 'zone_type' => 'country', 'countries' => ['US'], 'states' => ['TX']]);

        $this->assertSame('rest_of_world', $row->matchType());
        $this->assertSame('state', $state->fresh()->matchType());
        $this->assertSame($state->id, $this->matcher()->match(self::STORE_ID, 'US', 'TX')->id);
        $this->assertSame($row->id, $this->matcher()->match(self::STORE_ID, 'US', 'NY')->id);
    }

    // ---------------------------------------------------------- checkout

    public function test_checkout_returns_only_the_most_specific_zone_methods(): void
    {
        $this->standardZones();

        $response = $this->rates(['countryCode' => 'US', 'state' => 'CA', 'postalCode' => '90210'])->assertOk();
        $response->assertJsonPath('status', true)
            ->assertJsonPath('data.rates.success', true)
            ->assertJsonPath('data.rates.zone.name', 'LA')
            ->assertJsonPath('data.rates.zone.type', 'zip');
        $names = collect($response->json('data.rates.rates'))->pluck('display_name')->all();
        $this->assertSame(['LA Courier'], $names, 'Methods must not be inherited from broader zones.');
        $this->assertEquals(3, $response->json('data.rates.rates.0.total_charge'));

        $this->rates(['countryCode' => 'US', 'state' => 'CA', 'postalCode' => '94105'])->assertOk()
            ->assertJsonPath('data.rates.zone.type', 'state')
            ->assertJsonPath('data.rates.rates.0.display_name', 'California Standard');
        $this->rates(['countryCode' => 'US', 'state' => 'NY', 'postalCode' => '10001'])->assertOk()
            ->assertJsonPath('data.rates.zone.type', 'country')
            ->assertJsonPath('data.rates.rates.0.display_name', 'US Standard');
        $this->rates(['countryCode' => 'JP', 'postalCode' => '100-0001'])->assertOk()
            ->assertJsonPath('data.rates.zone.type', 'rest_of_world')
            ->assertJsonPath('data.rates.rates.0.display_name', 'International');
    }

    public function test_zone_without_active_methods_blocks_shipping(): void
    {
        $z = $this->standardZones();
        // Hawaii blocked: enabled state zone, no methods.
        $this->zone(['name' => 'Hawaii (blocked)', 'zone_type' => 'state', 'countries' => ['US'], 'states' => ['HI']]);
        // California's only method disabled → blocked too (no fallback to the US zone).
        ShippingMethod::where('shipping_zone_id', $z['ca']->id)->update(['is_active' => false]);

        $this->rates(['countryCode' => 'US', 'state' => 'HI', 'postalCode' => '96813'])
            ->assertStatus(422)
            ->assertJsonPath('status', false)
            ->assertJsonPath('errorCode', 'SHIPPING_NOT_AVAILABLE')
            ->assertJsonPath('data.rates.zone.name', 'Hawaii (blocked)')
            ->assertJsonPath('data.rates.rates', []);

        $this->rates(['countryCode' => 'US', 'state' => 'CA', 'postalCode' => '94105'])
            ->assertStatus(422)->assertJsonPath('errorCode', 'SHIPPING_NOT_AVAILABLE');
    }

    public function test_no_zone_and_no_eligible_rate_return_clear_errors(): void
    {
        $us = $this->zone(['name' => 'US', 'zone_type' => 'country', 'countries' => ['US']]);
        ShippingMethod::create([
            'store_id' => self::STORE_ID, 'shipping_zone_id' => $us->id, 'method_type' => 'free_shipping',
            'display_name' => 'Free over 100', 'free_shipping_min_order' => 100, 'is_active' => true,
        ]);

        $this->rates(['countryCode' => 'FR', 'postalCode' => '75001'])
            ->assertStatus(422)
            ->assertJsonPath('errorCode', 'NO_SHIPPING_ZONE')
            ->assertJsonPath('message', 'No shipping zone configured for this destination.');

        $this->rates(['countryCode' => 'US', 'state' => 'NY', 'postalCode' => '10001'], self::STORE_ID, ['orderTotal' => 20])
            ->assertStatus(422)->assertJsonPath('errorCode', 'NO_ELIGIBLE_RATES');

        $this->rates(['countryCode' => 'US', 'state' => 'NY', 'postalCode' => '10001'], self::STORE_ID, ['orderTotal' => 150])
            ->assertOk()->assertJsonPath('data.rates.rates.0.total_charge', 0);
    }

    public function test_storefront_cart_checkout_uses_zone_rates(): void
    {
        $this->standardZones();
        $productId = DB::connection('tenant')->table('products')->insertGetId([
            'store_id' => self::STORE_ID, 'name' => 'Mug', 'price' => 12, 'weight' => 1.5,
        ]);
        DB::connection('tenant')->table('carts')->insert([
            'store_id' => self::STORE_ID, 'session_id' => 'guest-1', 'product_id' => $productId, 'quantity' => 2,
        ]);

        $this->dashboard()->postJson('/api/web/checkout/get-shipping-rates', [
            'destination' => ['countryCode' => 'US', 'state' => 'CA', 'postalCode' => '94105'],
            'currency'    => 'USD',
        ], $this->headers() + ['X-Session-ID' => 'guest-1'])
            ->assertOk()
            ->assertJsonPath('data.rates.zone.name', 'California')
            ->assertJsonPath('data.rates.rates.0.display_name', 'California Standard')
            ->assertJsonPath('data.package.item_count', 2);
    }

    public function test_shipping_rate_service_used_by_order_creation_matches_zone(): void
    {
        $this->standardZones();
        $result = app(\App\Services\FedEx\ShippingRateService::class)->getCheckoutShippingRates(
            ['country_code' => 'US', 'state' => 'CA', 'postal_code' => '90210'],
            ['total_weight' => 1, 'item_count' => 1, 'order_total' => 10],
            self::STORE_ID, null, 'USD'
        );

        $this->assertTrue($result['success']);
        $this->assertSame('LA', $result['zone']['name']);
        $this->assertCount(1, $result['rates']);
        $this->assertSame('LA Courier', $result['rates'][0]['display_name']);
    }

    public function test_static_shipping_currency_conversion_failure_returns_no_usable_rates(): void
    {
        $zone = $this->zone(['name' => 'United Kingdom', 'zone_type' => 'country', 'countries' => ['GB']]);
        $this->flat($zone, 'UK Standard', 12.50);

        $conversion = \Mockery::mock(\App\Services\CurrencyConversionService::class);
        $conversion->shouldReceive('convert')->once()->andThrow(new \RuntimeException('unavailable'));
        $this->app->instance(\App\Services\CurrencyConversionService::class, $conversion);

        $result = app(\App\Services\FedEx\ShippingRateService::class)->getCheckoutShippingRates(
            ['country_code' => 'GB', 'postal_code' => 'SW1A 1AA'],
            ['total_weight' => 1, 'item_count' => 1, 'order_total' => 10],
            self::STORE_ID, null, 'GBP'
        );

        $this->assertFalse($result['success']);
        $this->assertSame('SHIPPING_CURRENCY_CONVERSION_FAILED', $result['code']);
        $this->assertSame([], $result['rates']);
        $this->assertStringNotContainsString('unavailable', $result['error']);
    }

    // ---------------------------------------------------- tenant isolation

    public function test_zones_are_isolated_per_store(): void
    {
        $this->standardZones();
        $foreign = $this->zone(['name' => 'Other store FR', 'zone_type' => 'country', 'countries' => ['FR']], self::OTHER_STORE_ID);
        $this->flat($foreign, 'Other store method', 1);

        // Store 10 never matches store 11's zone (falls to its own ROW).
        $this->assertSame('Rest of World', $this->matcher()->match(self::STORE_ID, 'FR')->name);
        $this->rates(['countryCode' => 'FR', 'postalCode' => '75001'])->assertOk()
            ->assertJsonPath('data.rates.rates.0.display_name', 'International');
        // Store 11 only sees its own zone.
        $this->rates(['countryCode' => 'US', 'state' => 'CA', 'postalCode' => '90210'], self::OTHER_STORE_ID)
            ->assertStatus(422)->assertJsonPath('errorCode', 'NO_SHIPPING_ZONE');
        $this->assertNull($this->matcher()->match(null, 'FR'));

        // Dashboard CRUD cannot reach another store's zone.
        $this->dashboard()->getJson("/api/dashboard/shipping-zones/get-zone/{$foreign->id}", $this->headers())->assertNotFound();
        $this->dashboard()->putJson("/api/dashboard/shipping-zones/update-zone/{$foreign->id}", ['name' => 'x'], $this->headers())->assertNotFound();
        $this->dashboard()->patchJson("/api/dashboard/shipping-zones/toggle-zone/{$foreign->id}", [], $this->headers())->assertNotFound();
        $this->dashboard()->deleteJson("/api/dashboard/shipping-zones/delete-zone/{$foreign->id}", [], $this->headers())->assertNotFound();
        $list = $this->dashboard()->getJson('/api/dashboard/shipping-zones/get-zones', $this->headers())->assertOk()->json('data');
        $this->assertNotContains('Other store FR', array_column($list, 'name'));

        // Conflict checks are per store: store 11 may also have a US zone.
        $this->dashboard()->postJson('/api/dashboard/shipping-zones/add-zone', [
            'name' => 'US', 'zoneType' => 'country', 'countries' => ['US'],
        ], $this->headers(self::OTHER_STORE_ID))->assertCreated();
    }

    // ---------------------------------------------------------- dashboard CRUD

    public function test_create_each_zone_type_via_api(): void
    {
        $api = '/api/dashboard/shipping-zones/add-zone';

        $country = $this->dashboard()->postJson($api, ['name' => 'Europe', 'zoneType' => 'country', 'countries' => ['de', 'FR', 'FR']], $this->headers())
            ->assertCreated()->assertJsonPath('data.matchType', 'country')->assertJsonPath('data.countries', ['DE', 'FR']);
        $this->assertCount(2, $country->json('data.locations'));

        $this->dashboard()->postJson($api, ['name' => 'West', 'zoneType' => 'state', 'countries' => ['US'], 'states' => ['ca', 'US-OR', 'WA']], $this->headers())
            ->assertCreated()->assertJsonPath('data.zoneType', 'state')->assertJsonPath('data.states', ['CA', 'OR', 'WA'])
            ->assertJsonPath('data.locations.1', ['countryCode' => 'US', 'stateCode' => 'OR', 'zip' => null, 'zipFrom' => null, 'zipTo' => null]);

        $this->dashboard()->postJson($api, [
            'name' => 'NYC', 'zoneType' => 'zip', 'countries' => ['US'],
            'zipCodes' => ['10001', '100*', ['from' => '11200', 'to' => '11299']],
        ], $this->headers())
            ->assertCreated()->assertJsonPath('data.zoneType', 'zip_range')->assertJsonPath('data.matchType', 'zip')
            ->assertJsonPath('data.zipCodes', ['10001', '100*', ['from' => '11200', 'to' => '11299']]);

        $this->dashboard()->postJson($api, ['name' => 'Everywhere else', 'zoneType' => 'rest_of_world', 'isActive' => false], $this->headers())
            ->assertCreated()->assertJsonPath('data.countries', ['*'])->assertJsonPath('data.isRestOfWorld', true)
            ->assertJsonPath('data.isActive', false)->assertJsonPath('data.blocksShipping', false);

        // Legacy snake_case payload still accepted (type inferred from data).
        $this->dashboard()->postJson($api, ['name' => 'Canada', 'countries' => ['CA'], 'is_active' => true, 'sort_order' => 3], $this->headers())
            ->assertCreated()->assertJsonPath('data.zoneType', 'country')->assertJsonPath('data.sortOrder', 3);

        $list = $this->dashboard()->getJson('/api/dashboard/shipping-zones/get-zones', $this->headers())->assertOk()->json('data');
        $this->assertCount(5, $list);
        $this->assertCount(1, $this->dashboard()->getJson('/api/dashboard/shipping-zones/get-zones?type=zip', $this->headers())->json('data'));
        $this->assertCount(1, $this->dashboard()->getJson('/api/dashboard/shipping-zones/get-zones?status=disabled', $this->headers())->json('data'));
    }

    public function test_validation_rejects_invalid_locations(): void
    {
        $api = '/api/dashboard/shipping-zones/add-zone';

        $this->dashboard()->postJson($api, ['zoneType' => 'country', 'countries' => ['US']], $this->headers())
            ->assertStatus(422)->assertJsonValidationErrors('name');
        $this->dashboard()->postJson($api, ['name' => 'X', 'zoneType' => 'country', 'countries' => ['XX']], $this->headers())
            ->assertStatus(422)->assertJsonValidationErrors('countries.0');
        $this->dashboard()->postJson($api, ['name' => 'X', 'zoneType' => 'country', 'countries' => []], $this->headers())
            ->assertStatus(422)->assertJsonValidationErrors('countries');
        $this->dashboard()->postJson($api, ['name' => 'X', 'zoneType' => 'planet'], $this->headers())
            ->assertStatus(422)->assertJsonValidationErrors('zoneType');
        $this->dashboard()->postJson($api, ['name' => 'X', 'zoneType' => 'state', 'countries' => ['US', 'CA'], 'states' => ['NY']], $this->headers())
            ->assertStatus(422)->assertJsonValidationErrors('countries');
        $this->dashboard()->postJson($api, ['name' => 'X', 'zoneType' => 'state', 'countries' => ['US'], 'states' => []], $this->headers())
            ->assertStatus(422)->assertJsonValidationErrors('states');
        $this->dashboard()->postJson($api, ['name' => 'X', 'zoneType' => 'state', 'countries' => ['US'], 'states' => ['CA-ON']], $this->headers())
            ->assertStatus(422)->assertJsonValidationErrors('states.0');
        $this->dashboard()->postJson($api, ['name' => 'X', 'zoneType' => 'state', 'countries' => ['US'], 'states' => ['CALIFORNIA']], $this->headers())
            ->assertStatus(422)->assertJsonValidationErrors('states.0');
        $this->dashboard()->postJson($api, ['name' => 'X', 'zoneType' => 'zip', 'countries' => ['US'], 'zipCodes' => ['90#10']], $this->headers())
            ->assertStatus(422)->assertJsonValidationErrors('zipCodes.0');
        $this->dashboard()->postJson($api, ['name' => 'X', 'zoneType' => 'zip', 'countries' => ['US'], 'zipCodes' => [['from' => '20999', 'to' => '20000']]], $this->headers())
            ->assertStatus(422)->assertJsonValidationErrors('zipCodes.0');
        $this->dashboard()->postJson($api, ['name' => 'X', 'zoneType' => 'zip', 'countries' => ['US']], $this->headers())
            ->assertStatus(422)->assertJsonValidationErrors('zipCodes');
        $this->dashboard()->postJson($api, ['name' => 'X', 'zoneType' => 'country', 'countries' => ['*']], $this->headers())
            ->assertStatus(422)->assertJsonValidationErrors('countries');

        $this->assertSame(0, ShippingZone::count());
    }

    public function test_conflicting_zones_are_rejected(): void
    {
        $api = '/api/dashboard/shipping-zones/add-zone';
        $this->standardZones();
        // Disabled zones still count, so enabling them later cannot create ambiguity.
        ShippingZone::where('name', 'California')->update(['is_active' => false]);

        $this->dashboard()->postJson($api, ['name' => 'ROW 2', 'zoneType' => 'rest_of_world'], $this->headers())
            ->assertStatus(422)->assertJsonValidationErrors('zoneType');
        $this->dashboard()->postJson($api, ['name' => 'NA', 'zoneType' => 'country', 'countries' => ['CA', 'US']], $this->headers())
            ->assertStatus(422)->assertJsonValidationErrors('countries');
        $this->dashboard()->postJson($api, ['name' => 'CA again', 'zoneType' => 'state', 'countries' => ['US'], 'states' => ['US-CA']], $this->headers())
            ->assertStatus(422)->assertJsonValidationErrors('states');
        $this->dashboard()->postJson($api, ['name' => 'LA again', 'zoneType' => 'zip', 'countries' => ['US'], 'zipCodes' => ['902*']], $this->headers())
            ->assertStatus(422)->assertJsonValidationErrors('zipCodes');

        // Overlapping-but-different patterns and other levels are allowed.
        $this->dashboard()->postJson($api, ['name' => 'Beverly Hills', 'zoneType' => 'zip', 'countries' => ['US'], 'zipCodes' => ['90210']], $this->headers())->assertCreated();
        $this->dashboard()->postJson($api, ['name' => 'Canada', 'zoneType' => 'country', 'countries' => ['CA']], $this->headers())->assertCreated();
        $this->dashboard()->postJson($api, ['name' => 'Ontario', 'zoneType' => 'state', 'countries' => ['CA'], 'states' => ['ON']], $this->headers())->assertCreated();
    }

    public function test_update_partial_type_change_and_rename_without_revalidating_locations(): void
    {
        $z = $this->standardZones();
        $base = '/api/dashboard/shipping-zones/update-zone/';

        // Rename only: location data untouched.
        $this->dashboard()->putJson($base . $z['ca']->id, ['name' => 'Golden State', 'sortOrder' => 4], $this->headers())
            ->assertOk()->assertJsonPath('data.name', 'Golden State')->assertJsonPath('data.states', ['CA'])->assertJsonPath('data.sortOrder', 4);

        // Add states to the state zone.
        $this->dashboard()->putJson($base . $z['ca']->id, ['states' => ['CA', 'NV']], $this->headers())
            ->assertOk()->assertJsonPath('data.states', ['CA', 'NV']);

        // Change ZIP zone into a country zone: states/zips cleared; conflict with US zone detected.
        $this->dashboard()->putJson($base . $z['la']->id, ['zoneType' => 'country'], $this->headers())
            ->assertStatus(422)->assertJsonValidationErrors('countries');
        $this->dashboard()->putJson($base . $z['la']->id, ['zoneType' => 'country', 'countries' => ['MX']], $this->headers())
            ->assertOk()->assertJsonPath('data.zoneType', 'country')->assertJsonPath('data.zipCodes', null)
            ->assertJsonPath('data.countries', ['MX']);

        // Updating a zone with its own unchanged locations is not a conflict.
        $this->dashboard()->putJson($base . $z['us']->id, ['countries' => ['US', 'PR']], $this->headers())->assertOk();

        $this->dashboard()->putJson($base . '999', ['name' => 'x'], $this->headers())->assertNotFound();
    }

    public function test_toggle_show_and_match_endpoints(): void
    {
        $z = $this->standardZones();

        $this->dashboard()->patchJson("/api/dashboard/shipping-zones/toggle-zone/{$z['la']->id}", [], $this->headers())
            ->assertOk()->assertJsonPath('data.isActive', false)->assertJsonMissingPath('data.is_active');
        $this->dashboard()->getJson('/api/dashboard/shipping-zones/match-zone?countryCode=US&stateCode=CA&postalCode=90210', $this->headers())
            ->assertOk()->assertJsonPath('data.zone.name', 'California')->assertJsonPath('data.shippingAvailable', true)
            ->assertJsonPath('data.methods.0.displayName', 'California Standard');

        $this->dashboard()->patchJson("/api/dashboard/shipping-zones/toggle-zone/{$z['la']->id}", ['isActive' => true], $this->headers())
            ->assertOk()->assertJsonPath('data.isActive', true);
        $this->dashboard()->patchJson("/api/dashboard/shipping-zones/toggle-zone/{$z['la']->id}", ['isActive' => true], $this->headers())
            ->assertOk()->assertJsonPath('data.isActive', true);

        $this->dashboard()->getJson("/api/dashboard/shipping-zones/get-zone/{$z['la']->id}", $this->headers())
            ->assertOk()->assertJsonPath('data.matchType', 'zip')->assertJsonPath('data.methodsCount', 1)
            ->assertJsonPath('data.activeMethodsCount', 1)->assertJsonPath('data.shippingMethods.0.displayName', 'LA Courier');

        $blocked = $this->zone(['name' => 'Alaska', 'zone_type' => 'state', 'countries' => ['US'], 'states' => ['AK']]);
        $this->dashboard()->getJson('/api/dashboard/shipping-zones/match-zone?countryCode=US&stateCode=AK', $this->headers())
            ->assertOk()->assertJsonPath('data.zone.id', $blocked->id)->assertJsonPath('data.shippingAvailable', false)
            ->assertJsonPath('data.zone.blocksShipping', true);

        $z['row']->delete();
        $this->dashboard()->getJson('/api/dashboard/shipping-zones/match-zone?countryCode=JP', $this->headers())
            ->assertOk()->assertJsonPath('data.zone', null);
        $this->dashboard()->getJson('/api/dashboard/shipping-zones/match-zone', $this->headers())
            ->assertStatus(422)->assertJsonValidationErrors('countryCode');
    }

    public function test_delete_removes_zone_methods_and_fedex_config(): void
    {
        $z = $this->standardZones();
        $fedex = $this->flat($z['us'], 'FedEx', 0, ['method_type' => 'fedex_realtime']);
        DB::connection('tenant')->table('fedex_configurations')->insert([
            'shipping_method_id' => $fedex->id, 'client_id' => 'x', 'client_secret' => 'y', 'account_number' => '1',
        ]);

        $this->dashboard()->deleteJson("/api/dashboard/shipping-zones/delete-zone/{$z['us']->id}", [], $this->headers())->assertOk();

        $this->assertNull(ShippingZone::find($z['us']->id));
        $this->assertSame(0, ShippingMethod::where('shipping_zone_id', $z['us']->id)->count());
        $this->assertSame(0, DB::connection('tenant')->table('fedex_configurations')->count());
        // Other zones' methods untouched.
        $this->assertSame(3, ShippingMethod::count());
        // US addresses now fall back to Rest of World.
        $this->assertSame($z['row']->id, $this->matcher()->match(self::STORE_ID, 'US', 'NY')->id);
    }

    public function test_methods_are_associated_with_their_zone(): void
    {
        $z = $this->standardZones();

        $this->dashboard()->postJson("/api/dashboard/shipping-methods/add-method/{$z['ca']->id}", [
            'methodType' => 'flat_rate', 'displayName' => 'CA Express', 'flatRateAmount' => 15, 'flatRateType' => 'per_order',
        ], $this->headers())->assertCreated()->assertJsonPath('data.shippingZoneId', $z['ca']->id);

        $this->rates(['countryCode' => 'US', 'state' => 'CA', 'postalCode' => '94105'])->assertOk()
            ->assertJsonCount(2, 'data.rates.rates');
        $this->rates(['countryCode' => 'US', 'state' => 'NY', 'postalCode' => '10001'])->assertOk()
            ->assertJsonCount(1, 'data.rates.rates');
    }

    // ---------------------------------------------------------- default seeder

    public function test_shipping_seeder_creates_store_scoped_defaults_that_checkout_uses(): void
    {
        config(['services.fedex' => ['client_id' => null, 'client_secret' => null, 'account_number' => null]]);

        $result = app(ShippingSeeder::class)->run(self::STORE_ID);

        $this->assertArrayNotHasKey('address', $result);
        $this->assertTrue($result['zones']);
        $this->assertFalse($result['fedex']);
        $this->assertSame(2, ShippingZone::where('store_id', self::STORE_ID)->count());
        $this->assertSame(0, ShippingZone::whereNull('store_id')->count());
        $this->assertSame(0, ShippingMethod::whereNull('store_id')->count());
        // The origin address is left for the merchant to add.
        $this->assertSame(0, DB::connection('tenant')->table('store_shipping_address')->count());

        // No FedEx credentials: method exists but is off and unconnected.
        $fedex = ShippingMethod::where('method_type', 'fedex_realtime')->firstOrFail();
        $this->assertFalse($fedex->is_active);
        $this->assertSame(0, DB::connection('tenant')->table('fedex_configurations')->count());

        // The seeded zones are visible to the dashboard and matched at checkout.
        $this->dashboard()->getJson('/api/dashboard/shipping-zones/get-zones', $this->headers())->assertOk()
            ->assertJsonCount(2, 'data');
        $this->assertSame('rest_of_world', $this->matcher()->match(self::STORE_ID, 'JP')->matchType());
        $this->rates(['countryCode' => 'US', 'state' => 'NY', 'postalCode' => '10001'])->assertOk()
            ->assertJsonPath('data.rates.zone.name', 'United States')
            ->assertJsonPath('data.rates.zone.type', 'country');
        $this->rates(['countryCode' => 'JP', 'postalCode' => '100-0001'])->assertOk()
            ->assertJsonPath('data.rates.zone.name', 'Rest of the World')
            ->assertJsonPath('data.rates.zone.type', 'rest_of_world');

        // Other stores in the same database are not affected.
        $this->assertNull($this->matcher()->match(self::OTHER_STORE_ID, 'US'));
    }

    public function test_shipping_seeder_is_idempotent_and_keeps_existing_store_configuration(): void
    {
        $seeder = app(ShippingSeeder::class);
        $seeder->run(self::STORE_ID);
        $zones = ShippingZone::count();
        $methods = ShippingMethod::count();

        $again = $seeder->run(self::STORE_ID);
        $this->assertFalse($again['zones']);
        $this->assertSame($zones, ShippingZone::count());
        $this->assertSame($methods, ShippingMethod::count());

        // A store with its own zones (e.g. imported legacy data) is left alone.
        $own = $this->zone(['name' => 'Own', 'zone_type' => 'country', 'countries' => ['CA']], self::OTHER_STORE_ID);
        $result = $seeder->run(self::OTHER_STORE_ID);
        $this->assertFalse($result['zones']);
        $this->assertSame(['Own'], ShippingZone::where('store_id', self::OTHER_STORE_ID)->pluck('name')->all());
        $this->assertSame($own->id, ShippingZone::where('store_id', self::OTHER_STORE_ID)->value('id'));
    }

    public function test_shipping_seeder_uses_fedex_credentials_from_config_and_requires_store_id(): void
    {
        config(['services.fedex' => [
            'client_id' => 'cfg-client', 'client_secret' => 'cfg-secret',
            'account_number' => '123456789', 'api_base_url' => 'https://apis-sandbox.fedex.com',
        ]]);

        $result = app(ShippingSeeder::class)->run(self::STORE_ID);
        $this->assertTrue($result['fedex']);

        $fedex = ShippingMethod::where('method_type', 'fedex_realtime')->firstOrFail();
        $this->assertTrue($fedex->is_active);
        $config = DB::connection('tenant')->table('fedex_configurations')->where('shipping_method_id', $fedex->id)->first();
        $this->assertSame('cfg-client', $config->client_id);
        $this->assertSame('123456789', $config->account_number);

        $this->expectException(\RuntimeException::class);
        app(ShippingSeeder::class)->run(null);
    }

    // ------------------------------------------------- camelCase API contract

    /** Fails when any key at any depth is lowercase snake_case. */
    private function assertNoSnakeKeys($data, string $path = 'response'): void
    {
        if (!is_array($data)) {
            return;
        }
        foreach ($data as $key => $value) {
            if (is_string($key)) {
                $this->assertDoesNotMatchRegularExpression('/^[a-z][a-z0-9]*(?:_[a-z0-9]+)+$/', $key, "snake_case key at {$path}.{$key}");
            }
            $this->assertNoSnakeKeys($value, "{$path}.{$key}");
        }
    }

    public function test_zone_responses_use_only_camel_case_keys(): void
    {
        $z = $this->standardZones();

        $zone = $this->dashboard()->getJson("/api/dashboard/shipping-zones/get-zone/{$z['la']->id}", $this->headers())->assertOk()
            ->assertJsonPath('data.zoneType', 'zip_range')
            ->assertJsonPath('data.zipCodes', ['902*'])
            ->assertJsonPath('data.storeId', self::STORE_ID)
            ->assertJsonPath('data.shippingMethods.0.shippingZoneId', $z['la']->id)
            ->assertJsonPath('data.shippingMethods.0.methodType', 'flat_rate')
            ->json();
        $this->assertArrayHasKey('createdAt', $zone['data']);
        $this->assertNoSnakeKeys($zone);

        $this->assertNoSnakeKeys($this->dashboard()->getJson('/api/dashboard/shipping-zones/get-zones', $this->headers())->assertOk()->json());
        $this->assertNoSnakeKeys($this->dashboard()->getJson('/api/dashboard/shipping-zones/match-zone?countryCode=US&stateCode=CA', $this->headers())->assertOk()->json());
        $this->assertNoSnakeKeys($this->dashboard()->patchJson("/api/dashboard/shipping-zones/toggle-zone/{$z['la']->id}", [], $this->headers())->assertOk()->json());
    }

    public function test_methods_api_accepts_camel_case_and_maps_to_existing_columns(): void
    {
        $z = $this->standardZones();
        $add = "/api/dashboard/shipping-methods/add-method/{$z['us']->id}";

        $created = $this->dashboard()->postJson($add, [
            'methodType' => 'flat_rate_weight', 'displayName' => 'By weight', 'chargeShippingBy' => 'by_weight',
            'ranges' => [['from' => 0, 'upTo' => 5, 'cost' => 4], ['from' => 5.01, 'upTo' => 20, 'cost' => 9]],
            'sortOrder' => 2, 'isActive' => true,
        ], $this->headers())->assertCreated()
            ->assertJsonPath('data.methodType', 'flat_rate_weight')
            ->assertJsonPath('data.displayName', 'By weight')
            ->assertJsonPath('data.ranges.0.upTo', 5)
            ->assertJsonPath('data.shippingZoneId', $z['us']->id)
            ->json();
        $this->assertNoSnakeKeys($created);

        // Stored in the existing snake_case columns and JSON shape.
        $row = DB::connection('tenant')->table('shipping_methods')->where('id', $created['data']['id'])->first();
        $this->assertSame('flat_rate_weight', $row->method_type);
        $this->assertSame('by_weight', $row->charge_shipping_by);
        $this->assertSame(2, (int) $row->sort_order);
        $this->assertSame([['from' => 0, 'up_to' => 5, 'cost' => 4], ['from' => 5.01, 'up_to' => 20, 'cost' => 9]], json_decode($row->ranges, true));
        // The stored ranges still drive the rate calculation.
        $this->assertSame(4.0, ShippingMethod::find($row->id)->calculateStaticRate(10, 3));

        // Update with camelCase.
        $this->dashboard()->putJson("/api/dashboard/shipping-methods/update-method/{$row->id}", ['displayName' => 'Weight based', 'isActive' => false], $this->headers())
            ->assertOk()->assertJsonPath('data.displayName', 'Weight based')->assertJsonPath('data.isActive', false);
        $this->assertSame('Weight based', ShippingMethod::find($row->id)->display_name);

        // Legacy snake_case request keys are still accepted.
        $this->dashboard()->postJson($add, [
            'method_type' => 'flat_rate', 'display_name' => 'Legacy', 'flat_rate_amount' => 6, 'flat_rate_type' => 'per_item',
            'ranges' => [['from' => 0, 'up_to' => 1, 'cost' => 1]],
        ], $this->headers())->assertCreated()->assertJsonPath('data.flatRateType', 'per_item')->assertJsonPath('data.ranges.0.upTo', 1);

        // Validation errors are keyed by the camelCase field.
        $this->dashboard()->postJson($add, ['methodType' => 'flat_rate'], $this->headers())
            ->assertStatus(422)->assertJsonValidationErrors('displayName');
        $this->dashboard()->postJson($add, ['methodType' => 'flat_rate', 'displayName' => 'X', 'ranges' => [['from' => 0, 'cost' => 1]]], $this->headers())
            ->assertStatus(422)->assertJsonValidationErrors('ranges.0.upTo');

        // List, show and toggle.
        $this->assertNoSnakeKeys($this->dashboard()->getJson("/api/dashboard/shipping-methods/get-methods/{$z['us']->id}", $this->headers())->assertOk()->json());
        $this->assertNoSnakeKeys($this->dashboard()->getJson("/api/dashboard/shipping-methods/get-method/{$row->id}", $this->headers())->assertOk()->json());
        $this->dashboard()->patchJson("/api/dashboard/shipping-methods/toggle-method/{$row->id}", [], $this->headers())
            ->assertOk()->assertJsonPath('data.isActive', true)->assertJsonMissingPath('data.is_active');
    }

    public function test_checkout_rates_use_camel_case_and_accept_legacy_keys(): void
    {
        $this->standardZones();

        $ok = $this->rates(['countryCode' => 'US', 'state' => 'CA', 'postalCode' => '90210'])->assertOk()
            ->assertJsonPath('data.rates.rates.0.methodType', 'flat_rate')
            ->assertJsonPath('data.rates.rates.0.serviceType', 'flat_rate')
            ->assertJsonPath('data.rates.rates.0.isFedex', false)
            ->assertJsonPath('data.package.totalWeight', 2)
            ->assertJsonPath('data.package.weightUnit', 'LB')
            ->json();
        $this->assertIsInt($ok['data']['rates']['rates'][0]['methodId']);
        $this->assertArrayHasKey('postalCode', $ok['data']['rates']['origin']);
        $this->assertNoSnakeKeys($ok);

        $this->assertNoSnakeKeys($this->rates(['countryCode' => 'FR', 'postalCode' => '75001'], self::OTHER_STORE_ID)->assertStatus(422)->json());

        // Legacy snake_case request (destination and package) gives the same result.
        $this->dashboard()->postJson('/api/dashboard/checkout/get-shipping-rates', [
            'destination' => ['country_code' => 'US', 'state' => 'CA', 'postal_code' => '90210'],
            'currency'    => 'USD',
            'package'     => ['total_weight' => 2, 'item_count' => 1, 'order_total' => 50],
        ], $this->headers())->assertOk()
            ->assertJsonPath('data.rates.zone.name', 'LA')
            ->assertJsonPath('data.rates.rates.0.totalCharge', $ok['data']['rates']['rates'][0]['totalCharge']);

        $this->dashboard()->postJson('/api/dashboard/checkout/get-shipping-rates', ['destination' => ['state' => 'CA']], $this->headers())
            ->assertStatus(422)->assertJsonValidationErrors('destination.countryCode');
    }

    public function test_origin_address_api_uses_camel_case_and_existing_columns(): void
    {
        $save = '/api/dashboard/store-shipping-address/save-address';

        $saved = $this->dashboard()->postJson($save, [
            'addressLine1' => '1 Main St', 'addressLine2' => 'Suite 2', 'city' => 'Covina', 'postalCode' => '91723',
            'country' => 'United States', 'state' => 'California', 'phoneNumber' => '555-0100',
        ], $this->headers())->assertOk()
            ->assertJsonPath('data.addressLine1', '1 Main St')
            ->assertJsonPath('data.countryCode', 'US')
            ->assertJsonPath('data.stateCode', 'CA')
            ->assertJsonPath('data.isActive', true)
            ->json();
        $this->assertNoSnakeKeys($saved);

        $row = DB::connection('tenant')->table('store_shipping_address')->first();
        $this->assertSame('1 Main St', $row->address_line_1);
        $this->assertSame('91723', $row->postal_code);
        $this->assertSame('US', $row->country_code);
        $this->assertSame(self::STORE_ID, (int) $row->store_id);

        // Legacy snake_case still updates the same single row.
        $this->dashboard()->postJson($save, ['address_line_1' => '2 Side St', 'city' => 'Covina', 'postal_code' => '91724'], $this->headers())
            ->assertOk()->assertJsonPath('data.addressLine1', '2 Side St')->assertJsonPath('data.postalCode', '91724');
        $this->assertSame(1, DB::connection('tenant')->table('store_shipping_address')->count());

        $this->dashboard()->postJson($save, ['city' => 'Covina'], $this->headers())
            ->assertStatus(422)->assertJsonValidationErrors(['addressLine1', 'postalCode']);

        $this->assertNoSnakeKeys($this->dashboard()->getJson('/api/dashboard/store-shipping-address/get-address', $this->headers())->assertOk()->json());
    }

    public function test_fedex_config_api_uses_camel_case_and_keeps_service_codes(): void
    {
        $z = $this->standardZones();
        $fedex = $this->flat($z['us'], 'FedEx', 0, ['method_type' => 'fedex_realtime']);

        $saved = $this->dashboard()->postJson("/api/dashboard/fedex-config/save-config/{$fedex->id}", [
            'clientId' => 'cid', 'clientSecret' => 'secret', 'accountNumber' => '123',
            'rateType' => 'ACCOUNT', 'enabledServices' => ['FEDEX_GROUND'],
        ], $this->headers())->assertOk()
            ->assertJsonPath('data.clientId', 'cid')
            ->assertJsonPath('data.shippingMethodId', $fedex->id)
            ->assertJsonPath('data.enabledServices', ['FEDEX_GROUND'])
            ->json();
        $this->assertNoSnakeKeys($saved);

        $row = DB::connection('tenant')->table('fedex_configurations')->where('shipping_method_id', $fedex->id)->first();
        $this->assertSame('cid', $row->client_id);
        $this->assertSame('ACCOUNT', $row->rate_type);
        $this->assertNotSame('secret', $row->client_secret, 'The secret is still stored encrypted.');

        // Legacy snake_case key still accepted.
        $this->dashboard()->postJson("/api/dashboard/fedex-config/save-config/{$fedex->id}", ['account_number' => '456'], $this->headers())
            ->assertOk()->assertJsonPath('data.accountNumber', '456');

        $show = $this->dashboard()->getJson("/api/dashboard/fedex-config/get-config/{$fedex->id}", $this->headers())->assertOk()
            ->assertJsonPath('enabledServices.FEDEX_GROUND', 'FedEx Ground')
            ->assertJsonPath('allServices.FEDEX_GROUND', 'FedEx Ground')
            ->assertJsonPath('pickupTypes.USE_SCHEDULED_PICKUP', 'Use Scheduled Pickup')
            ->json();
        $this->assertNoSnakeKeys($show);

        $this->dashboard()->getJson('/api/dashboard/fedex-config/get-services', $this->headers())->assertOk()
            ->assertJsonPath('pickupTypes.DROPOFF_AT_FEDEX_LOCATION', 'Dropoff at FedEx Location');
    }
}
