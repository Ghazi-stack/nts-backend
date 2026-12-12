<?php

namespace Tests\Feature;

use App\Models\ShippingMethod;
use App\Models\ShippingZone;
use App\Models\FedexConfiguration;
use App\Services\FedEx\FedExRateService;
use App\Services\Shipping\ShippingZoneMatcher;
use Database\Seeders\ShippingSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Mockery;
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
            $table->string('handling_fee_type')->default('none');
            $table->decimal('handling_fee_amount', 10, 2)->nullable();
            $table->string('handling_fee_amount_type')->nullable();
            $table->boolean('show_handling_fee_separately')->default(false);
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

    // ------------------------------------------- method management rules

    private const DEFAULT_TYPES = ['fedex_realtime', 'flat_rate', 'flat_rate_weight', 'free_shipping', 'pickup_in_store'];

    public function test_a_new_zone_gets_its_default_methods_once_and_disabled(): void
    {
        $zone = $this->dashboard()->postJson('/api/dashboard/shipping-zones/add-zone', [
            'name' => 'France', 'zoneType' => 'country', 'countries' => ['FR'],
        ], $this->headers())->assertCreated()
            ->assertJsonPath('data.methodsCount', 5)->assertJsonPath('data.activeMethodsCount', 0)->json('data');

        $methods = ShippingMethod::where('shipping_zone_id', $zone['id'])->get();
        $types = $methods->pluck('method_type')->sort()->values()->all();
        $this->assertSame(self::DEFAULT_TYPES, $types);
        $this->assertTrue($methods->every(fn ($m) => $m->is_active === false && (int) $m->store_id === self::STORE_ID));
        // FedEx is a separate, unconnected real-time option: no credentials are created.
        $this->assertSame(0, DB::connection('tenant')->table('fedex_configurations')->count());
        $this->assertSame(['Free shipping', 'Flat rate', 'Ship by weight or order total', 'Pickup in store', 'FedEx'],
            $methods->sortBy('sort_order')->pluck('display_name')->values()->all());

        // Retrying initialization, listing and showing never duplicate defaults.
        $manager = app(\App\Services\Shipping\ShippingMethodManager::class);
        $this->assertSame(0, $manager->ensureDefaults(ShippingZone::find($zone['id'])));
        $this->dashboard()->getJson("/api/dashboard/shipping-methods/get-methods/{$zone['id']}", $this->headers())->assertOk()->assertJsonCount(5, 'data');
        $this->dashboard()->getJson("/api/dashboard/shipping-zones/get-zone/{$zone['id']}", $this->headers())->assertOk()->assertJsonPath('data.methodsCount', 5);
        $this->assertSame(5, ShippingMethod::where('shipping_zone_id', $zone['id'])->count());

        // Another tenant's zone gets its own records.
        $other = $this->dashboard()->postJson('/api/dashboard/shipping-zones/add-zone', [
            'name' => 'France', 'zoneType' => 'country', 'countries' => ['FR'],
        ], $this->headers(self::OTHER_STORE_ID))->assertCreated()->json('data');
        $this->assertSame(5, ShippingMethod::where('shipping_zone_id', $other['id'])->where('store_id', self::OTHER_STORE_ID)->count());
        $this->assertSame(5, ShippingMethod::where('shipping_zone_id', $zone['id'])->count());
    }

    public function test_missing_defaults_of_an_existing_zone_are_restored_without_duplicates(): void
    {
        $zone = $this->zone(['name' => 'Germany', 'zone_type' => 'country', 'countries' => ['DE']]);
        $this->flat($zone, 'DE Standard', 8);

        $listed = $this->dashboard()->getJson("/api/dashboard/shipping-methods/get-methods/{$zone->id}", $this->headers())
            ->assertOk()->assertJsonCount(5, 'data')->json('data');
        $this->assertSame(1, ShippingMethod::where('shipping_zone_id', $zone->id)->where('method_type', 'flat_rate')->count());
        $this->assertContains('DE Standard', array_column($listed, 'displayName'));
        // Existing active method untouched; added defaults disabled.
        $this->assertSame(1, ShippingMethod::where('shipping_zone_id', $zone->id)->where('is_active', true)->count());
    }

    public function test_free_shipping_is_one_per_zone(): void
    {
        $zone = $this->newZone();
        $this->dashboard()->postJson("/api/dashboard/shipping-methods/add-method/{$zone}", [
            'methodType' => 'free_shipping', 'displayName' => 'Second free',
        ], $this->headers())->assertStatus(422)->assertJsonPath('success', false)
            ->assertJsonPath('message', 'This zone already has a free shipping method. Edit or enable the existing one.');
        $this->assertSame(1, ShippingMethod::where('shipping_zone_id', $zone)->where('method_type', 'free_shipping')->count());

        // Other types can still be added, including pickup in store.
        $this->dashboard()->postJson("/api/dashboard/shipping-methods/add-method/{$zone}", [
            'methodType' => 'pickup_in_store', 'displayName' => 'Warehouse pickup',
        ], $this->headers())->assertCreated()->assertJsonPath('data.methodType', 'pickup_in_store');
    }

    public function test_method_handling_fee_settings_persist_and_pickup_is_fixed_only(): void
    {
        $zone = $this->newZone();
        $flat = $this->methodOf($zone, 'flat_rate');
        $this->dashboard()->putJson("/api/dashboard/shipping-methods/update-method/{$flat->id}", [
            'handlingFeeAmount' => 12,
            'handlingFeeAmountType' => 'percentage',
        ], $this->headers())->assertOk()
            ->assertJsonPath('data.handlingFeeAmount', '12.00')
            ->assertJsonPath('data.handlingFeeAmountType', 'percentage');

        $pickup = $this->methodOf($zone, 'pickup_in_store');
        $this->dashboard()->putJson("/api/dashboard/shipping-methods/update-method/{$pickup->id}", [
            'handlingFeeAmount' => 5,
        ], $this->headers())->assertOk()
            ->assertJsonPath('data.handlingFeeAmount', '5.00')
            ->assertJsonPath('data.handlingFeeAmountType', 'fixed');

        $this->dashboard()->putJson("/api/dashboard/shipping-methods/update-method/{$pickup->id}", [
            'handlingFeeAmountType' => 'percentage',
        ], $this->headers())->assertStatus(422);

        DB::connection('tenant')->table('shipping_zones')->where('id', $zone)->update([
            'handling_fee_type' => 'single', 'handling_fee_amount' => 9, 'handling_fee_amount_type' => 'fixed',
        ]);
        $this->dashboard()->putJson("/api/dashboard/shipping-zones/update-zone/{$zone}", [
            'handlingFeeType' => 'none',
        ], $this->headers())->assertOk();
        $this->assertNull(DB::connection('tenant')->table('shipping_zones')->where('id', $zone)->value('handling_fee_amount'));
        $this->assertSame(12.0, (float) $flat->fresh()->handling_fee_amount, 'Independent method fee stays configured.');
    }

    public function test_free_shipping_settings_save_and_accept_the_exclusion_alias(): void
    {
        $zone = $this->newZone();
        $free = $this->methodOf($zone, 'free_shipping');
        $endpoint = "/api/dashboard/shipping-methods/update-method/{$free->id}";

        $this->dashboard()->putJson($endpoint, [
            'freeShippingMinOrder' => 100,
            'useDiscountedSubtotal' => true,
            'excludeFixedShippingProductsFromFreeShipping' => true,
        ], $this->headers())->assertOk()
            ->assertJsonPath('data.useDiscountedSubtotal', true)
            ->assertJsonPath('data.excludeFixedShippingProducts', true)
            ->assertJsonMissingPath('data.excludeFixedShippingProductsFromFreeShipping');
        $this->assertSame(100.0, (float) $free->fresh()->free_shipping_min_order);

        // The existing key still works and wins over the alias.
        $this->dashboard()->putJson($endpoint, [
            'excludeFixedShippingProducts' => false,
            'excludeFixedShippingProductsFromFreeShipping' => true,
        ], $this->headers())->assertOk()
            ->assertJsonPath('data.excludeFixedShippingProducts', false);
    }

    public function test_fedex_method_handling_fee_settings_save_update_and_retrieve(): void
    {
        $zone = $this->newZone();
        $fedex = $this->methodOf($zone, 'fedex_realtime');
        $endpoint = "/api/dashboard/shipping-methods/update-method/{$fedex->id}";

        $this->dashboard()->putJson($endpoint, [
            'handlingFeeAmount' => 5.25,
            'handlingFeeAmountType' => 'fixed',
        ], $this->headers())->assertOk()
            ->assertJsonPath('data.handlingFeeAmount', '5.25')
            ->assertJsonPath('data.handlingFeeAmountType', 'fixed');
        $this->assertSame(5.25, (float) DB::connection('tenant')->table('shipping_methods')->where('id', $fedex->id)->value('handling_fee_amount'));
        $this->assertSame('fixed', DB::connection('tenant')->table('shipping_methods')->where('id', $fedex->id)->value('handling_fee_amount_type'));

        $this->dashboard()->putJson($endpoint, [
            'handlingFeeAmount' => 12.5,
            'handlingFeeAmountType' => 'percentage',
        ], $this->headers())->assertOk()
            ->assertJsonPath('data.handlingFeeAmount', '12.50')
            ->assertJsonPath('data.handlingFeeAmountType', 'percentage');

        $this->dashboard()->getJson("/api/dashboard/shipping-methods/get-method/{$fedex->id}", $this->headers())
            ->assertOk()
            ->assertJsonPath('data.handlingFeeAmount', '12.50')
            ->assertJsonPath('data.handlingFeeAmountType', 'percentage');
        $this->assertSame(12.5, (float) $fedex->fresh()->handling_fee_amount);
        $this->assertSame('percentage', $fedex->fresh()->handling_fee_amount_type);
    }

    public function test_supported_methods_duplicate_into_independent_copies(): void
    {
        $zone = $this->newZone();
        $flat = $this->methodOf($zone, 'flat_rate');
        $this->dashboard()->putJson("/api/dashboard/shipping-methods/update-method/{$flat->id}", [
            'displayName' => 'Standard', 'flatRateAmount' => 6, 'flatRateType' => 'per_item', 'isActive' => true,
        ], $this->headers())->assertOk();

        $copy = $this->dashboard()->postJson("/api/dashboard/shipping-methods/duplicate-method/{$flat->id}", [], $this->headers())
            ->assertCreated()->assertJsonPath('success', true)->assertJsonPath('message', 'Shipping method duplicated successfully.')
            ->assertJsonPath('data.displayName', 'Copy of Standard')->assertJsonPath('data.methodType', 'flat_rate')
            ->assertJsonPath('data.isActive', true)->assertJsonPath('data.flatRateType', 'per_item')
            ->assertJsonPath('data.shippingZoneId', $zone)->json('data');
        $this->assertNotSame($flat->id, $copy['id']);
        $this->assertEquals(6, $copy['flatRateAmount']);

        // Editing the copy never changes the original.
        $this->dashboard()->putJson("/api/dashboard/shipping-methods/update-method/{$copy['id']}", ['flatRateAmount' => 9, 'isActive' => false], $this->headers())->assertOk();
        $this->assertEquals(6, (float) $flat->fresh()->flat_rate_amount);
        $this->assertTrue($flat->fresh()->is_active);

        // Ship by weight keeps its ranges, independently.
        $weight = $this->methodOf($zone, 'flat_rate_weight');
        $this->dashboard()->putJson("/api/dashboard/shipping-methods/update-method/{$weight->id}", [
            'chargeShippingBy' => 'by_order_total', 'ranges' => [['from' => 0, 'upTo' => 50, 'cost' => 5]],
        ], $this->headers())->assertOk();
        $weightCopy = $this->dashboard()->postJson("/api/dashboard/shipping-methods/duplicate-method/{$weight->id}", [], $this->headers())
            ->assertCreated()->assertJsonPath('data.chargeShippingBy', 'by_order_total')
            ->assertJsonPath('data.ranges', [['from' => 0, 'upTo' => 50, 'cost' => 5]])->json('data');
        $this->dashboard()->putJson("/api/dashboard/shipping-methods/update-method/{$weightCopy['id']}", [
            'ranges' => [['from' => 0, 'upTo' => 10, 'cost' => 1]],
        ], $this->headers())->assertOk();
        $this->assertSame([['from' => 0, 'up_to' => 50, 'cost' => 5]], $weight->fresh()->ranges);

        $this->dashboard()->postJson("/api/dashboard/shipping-methods/duplicate-method/{$this->methodOf($zone, 'pickup_in_store')->id}", [], $this->headers())
            ->assertCreated()->assertJsonPath('data.displayName', 'Copy of Pickup in store')->assertJsonPath('data.isActive', false);
    }

    public function test_free_shipping_and_fedex_cannot_be_duplicated_and_credentials_are_never_copied(): void
    {
        $zone = $this->newZone();
        $this->dashboard()->postJson("/api/dashboard/shipping-methods/duplicate-method/{$this->methodOf($zone, 'free_shipping')->id}", [], $this->headers())
            ->assertStatus(422)->assertJsonPath('success', false)->assertJsonPath('message', 'Free shipping methods cannot be duplicated.');

        $fedex = $this->methodOf($zone, 'fedex_realtime');
        DB::connection('tenant')->table('fedex_configurations')->insert([
            'shipping_method_id' => $fedex->id, 'client_id' => 'cid', 'client_secret' => 'secret', 'account_number' => '123',
            'api_base_url' => 'https://apis-sandbox.fedex.com', 'is_connected' => true,
        ]);
        $this->dashboard()->postJson("/api/dashboard/shipping-methods/duplicate-method/{$fedex->id}", [], $this->headers())
            ->assertStatus(422)->assertJsonPath('message', 'FedEx methods cannot be duplicated.');
        $this->assertSame(1, DB::connection('tenant')->table('fedex_configurations')->count());
        $this->assertSame(5, ShippingMethod::where('shipping_zone_id', $zone)->count());
    }

    public function test_each_required_type_keeps_at_least_one_method_in_its_zone(): void
    {
        $zone = $this->newZone();
        $delete = fn (int $id, int $storeId = self::STORE_ID) => $this->dashboard()
            ->deleteJson("/api/dashboard/shipping-methods/delete-method/{$id}", [], $this->headers($storeId));

        // The last (disabled) method of each required type cannot be deleted.
        foreach (['free_shipping' => 'free shipping', 'flat_rate' => 'flat rate', 'flat_rate_weight' => 'ship by weight or order total', 'pickup_in_store' => 'pickup in store'] as $type => $label) {
            $method = $this->methodOf($zone, $type);
            $this->assertFalse($method->is_active);
            $delete($method->id)->assertStatus(422)->assertJsonPath('success', false)
                ->assertJsonPath('message', "Each shipping zone must keep at least one {$label} method. Disable it instead, or add another {$label} method first.");
            $this->assertNotNull($method->fresh(), $type);
        }

        // With a second method of the type, the original can be deleted ...
        $original = $this->methodOf($zone, 'flat_rate');
        $copy = $this->dashboard()->postJson("/api/dashboard/shipping-methods/duplicate-method/{$original->id}", [], $this->headers())->json('data');
        $delete($original->id)->assertOk()->assertJsonPath('success', true)->assertJsonPath('message', 'Shipping method deleted successfully.');
        // ... and then the remaining copy is the protected last one.
        $delete($copy['id'])->assertStatus(422);

        // Three pickups: deletable down to one.
        $pickup = $this->methodOf($zone, 'pickup_in_store');
        $p2 = $this->dashboard()->postJson("/api/dashboard/shipping-methods/duplicate-method/{$pickup->id}", [], $this->headers())->json('data.id');
        $p3 = $this->dashboard()->postJson("/api/dashboard/shipping-methods/duplicate-method/{$pickup->id}", [], $this->headers())->json('data.id');
        $delete($p2)->assertOk();
        $delete($pickup->id)->assertOk();
        $delete($p3)->assertStatus(422);

        // Another tenant can neither see nor delete this zone's methods.
        $flatTwo = $this->dashboard()->postJson("/api/dashboard/shipping-methods/duplicate-method/{$copy['id']}", [], $this->headers())->json('data.id');
        $delete($flatTwo, self::OTHER_STORE_ID)->assertNotFound();
        $this->assertNotNull(ShippingMethod::find($flatTwo));

        // FedEx is not a required type: it can be removed with its configuration.
        $fedex = $this->methodOf($zone, 'fedex_realtime');
        DB::connection('tenant')->table('fedex_configurations')->insert([
            'shipping_method_id' => $fedex->id, 'client_id' => 'cid', 'client_secret' => 'secret', 'account_number' => '123',
            'api_base_url' => 'https://apis-sandbox.fedex.com', 'is_connected' => true,
        ]);
        $delete($fedex->id)->assertOk();
        $this->assertSame(0, DB::connection('tenant')->table('fedex_configurations')->count());

        // Toggling keeps the record.
        $free = $this->methodOf($zone, 'free_shipping');
        $this->dashboard()->patchJson("/api/dashboard/shipping-methods/toggle-method/{$free->id}", [], $this->headers())
            ->assertOk()->assertJsonPath('data.isActive', true);
        $this->dashboard()->patchJson("/api/dashboard/shipping-methods/toggle-method/{$free->id}", [], $this->headers())
            ->assertOk()->assertJsonPath('data.isActive', false);
        $this->assertNotNull($free->fresh());
    }

    public function test_method_states_drive_checkout_quotes(): void
    {
        $zone = $this->newZone('JP');
        $rates = fn () => collect($this->rates(['countryCode' => 'JP', 'postalCode' => '100-0001'])->json('data.rates.rates') ?? []);

        // Only disabled defaults: shipping is blocked, as for any zone without active methods.
        $this->rates(['countryCode' => 'JP', 'postalCode' => '100-0001'])->assertStatus(422)->assertJsonPath('errorCode', 'SHIPPING_NOT_AVAILABLE');

        // An enabled flat rate without an amount is not offered (never a silent free rate).
        $flat = $this->methodOf($zone, 'flat_rate');
        $this->dashboard()->patchJson("/api/dashboard/shipping-methods/toggle-method/{$flat->id}", [], $this->headers())->assertOk();
        $this->rates(['countryCode' => 'JP', 'postalCode' => '100-0001'])->assertStatus(422)->assertJsonPath('errorCode', 'NO_ELIGIBLE_RATES');

        $this->dashboard()->putJson("/api/dashboard/shipping-methods/update-method/{$flat->id}", ['flatRateAmount' => 5], $this->headers())->assertOk();
        $copy = $this->dashboard()->postJson("/api/dashboard/shipping-methods/duplicate-method/{$flat->id}", [], $this->headers())->json('data.id');
        $this->dashboard()->putJson("/api/dashboard/shipping-methods/update-method/{$copy}", ['flatRateAmount' => 9, 'displayName' => 'Express'], $this->headers())->assertOk();

        // Duplicates calculate independently.
        $this->assertEquals([$flat->id => 5, $copy => 9], $rates()->pluck('total_charge', 'method_id')->all());

        // Disabled methods are not quoted; deleted ones cannot be selected.
        $this->dashboard()->patchJson("/api/dashboard/shipping-methods/toggle-method/{$flat->id}", [], $this->headers())->assertOk();
        $this->assertEquals([$copy => 9], $rates()->pluck('total_charge', 'method_id')->all());
        $this->dashboard()->deleteJson("/api/dashboard/shipping-methods/delete-method/{$flat->id}", [], $this->headers())->assertOk();
        $this->assertNull(\App\Models\ShippingMethod::idForStore($flat->id, self::STORE_ID));

        // Pickup in store is quoted at no shipping cost once enabled.
        $pickup = $this->methodOf($zone, 'pickup_in_store');
        $this->dashboard()->patchJson("/api/dashboard/shipping-methods/toggle-method/{$pickup->id}", [], $this->headers())->assertOk();
        $pickupRate = $rates()->firstWhere('method_id', $pickup->id);
        $this->assertSame('pickup_in_store', $pickupRate['method_type']);
        $this->assertEquals(0, $pickupRate['total_charge']);

        // FedEx without a connection never quotes.
        $fedex = $this->methodOf($zone, 'fedex_realtime');
        $this->dashboard()->patchJson("/api/dashboard/shipping-methods/toggle-method/{$fedex->id}", [], $this->headers())->assertOk();
        $this->assertNull($rates()->firstWhere('method_id', $fedex->id));
    }

    /** Zone created through the dashboard API (with its defaults); returns its id. */
    private function newZone(string $country = 'FR'): int
    {
        return (int) $this->dashboard()->postJson('/api/dashboard/shipping-zones/add-zone', [
            'name' => "Zone {$country}", 'zoneType' => 'country', 'countries' => [$country],
        ], $this->headers())->assertCreated()->json('data.id');
    }

    private function methodOf(int $zoneId, string $type): ShippingMethod
    {
        return ShippingMethod::where('shipping_zone_id', $zoneId)->where('method_type', $type)->orderBy('id')->firstOrFail();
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

    /**
     * Dashboard rates for one product of the store (weight 2), sent as the
     * dashboard sends its order lines: $package['orderTotal'] is the line's
     * staff price (the order total the methods evaluate).
     */
    private function rates(array $destination, int $storeId = self::STORE_ID, array $package = [])
    {
        $package = array_merge(['totalWeight' => 2, 'orderTotal' => 50], $package);

        return $this->dashboard()->postJson('/api/dashboard/checkout/get-shipping-rates', [
            'destination' => $destination,
            'currency'    => 'USD',
            'products'    => [['product_id' => $this->rateProduct($storeId, (float) $package['totalWeight']), 'quantity' => 1, 'price' => $package['orderTotal']]],
        ], $this->headers($storeId));
    }

    /** A product of the store with this weight (catalog price 50), reused. */
    private function rateProduct(int $storeId, float $weight): int
    {
        $existing = DB::connection('tenant')->table('products')->where('store_id', $storeId)->where('name', 'Rate test item')->where('weight', $weight)->value('id');

        return (int) ($existing ?? DB::connection('tenant')->table('products')->insertGetId([
            'store_id' => $storeId, 'name' => 'Rate test item', 'price' => 50, 'weight' => $weight,
            'created_at' => now(), 'updated_at' => now(),
        ]));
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

        // An older zone gets its missing default methods (disabled) when shown:
        // its flat rate exists, so free shipping, ship by weight, pickup and FedEx are added.
        $shown = $this->dashboard()->getJson("/api/dashboard/shipping-zones/get-zone/{$z['la']->id}", $this->headers())
            ->assertOk()->assertJsonPath('data.matchType', 'zip')->assertJsonPath('data.methodsCount', 5)
            ->assertJsonPath('data.activeMethodsCount', 1)->json('data.shippingMethods');
        $this->assertContains('LA Courier', array_column($shown, 'displayName'));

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

    public function test_shipping_seeder_creates_one_disabled_us_zone_with_disabled_default_methods(): void
    {
        config(['services.fedex' => ['client_id' => null, 'client_secret' => null, 'account_number' => null]]);

        $result = app(ShippingSeeder::class)->run(self::STORE_ID);

        $this->assertArrayNotHasKey('address', $result);
        $this->assertTrue($result['zones']);
        $this->assertFalse($result['fedex']);
        $this->assertSame(0, ShippingZone::whereNull('store_id')->count());
        $this->assertSame(0, ShippingMethod::whereNull('store_id')->count());
        // The origin address is left for the merchant to add.
        $this->assertSame(0, DB::connection('tenant')->table('store_shipping_address')->count());

        // Exactly one zone: United States, country ["US"], disabled. No Rest of the World.
        $zones = ShippingZone::where('store_id', self::STORE_ID)->get();
        $this->assertCount(1, $zones);
        $zone = $zones->first();
        $this->assertSame('United States', $zone->name);
        $this->assertSame(ShippingZone::TYPE_COUNTRY, $zone->zone_type);
        $this->assertSame(['US'], $zone->countries);
        $this->assertFalse((bool) $zone->is_active);
        $this->assertSame(0, ShippingZone::where('zone_type', ShippingZone::TYPE_REST_OF_WORLD)->count());

        // Every default method is in the US zone, for this store, and disabled.
        $methods = ShippingMethod::where('store_id', self::STORE_ID)->orderBy('sort_order')->orderBy('id')->get();
        $this->assertTrue($methods->every(fn ($m) => (int) $m->shipping_zone_id === (int) $zone->id));
        $this->assertTrue($methods->every(fn ($m) => (bool) $m->is_active === false));
        $this->assertEqualsCanonicalizing(
            ['free_shipping', 'custom_label', 'flat_rate_weight', 'flat_rate_weight', 'flat_rate', 'fedex_realtime', 'pickup_in_store'],
            $methods->pluck('method_type')->all()
        );

        // Names, descriptions, sort orders and configuration are unchanged.
        $byName = $methods->keyBy('display_name');
        $this->assertSame(1, (int) $byName['Free shipping']->sort_order);
        $this->assertSame('Use free shipping to improve checkout conversion, increase average order value and reduce abandoned carts.', $byName['Free shipping']->custom_description);
        $this->assertSame(2, (int) $byName['Ship on my own/company shipping account (mention shipping account on order comments)']->sort_order);
        $this->assertEquals(10.0, (float) $byName['Flat Rate for under 10 LBS']->weight_threshold);
        $this->assertEquals(10.0, (float) $byName['Flat Rate for under 10 LBS']->weight_rate_amount);
        $this->assertSame('Calculate shipping cost based on order value or the total weight of items.', $byName['Estimated Freight Cost']->custom_description);
        $this->assertSame('per_order', $byName['Flat rate']->flat_rate_type);
        $this->assertSame('Charge a fixed shipping cost per order or per item.', $byName['Flat rate']->custom_description);
        $this->assertSame(6, (int) $byName['FedEx']->sort_order);

        // No FedEx credentials: method exists but is off and unconnected.
        $this->assertSame(0, DB::connection('tenant')->table('fedex_configurations')->count());

        // Visible to the dashboard for configuration; nothing offered at checkout.
        $this->dashboard()->getJson('/api/dashboard/shipping-zones/get-zones', $this->headers())->assertOk()
            ->assertJsonCount(1, 'data');
        $this->assertNull($this->matcher()->match(self::STORE_ID, 'US'));
        $this->assertNull($this->matcher()->match(self::STORE_ID, 'JP'));

        // Other stores in the same database are not affected.
        $this->assertNull($this->matcher()->match(self::OTHER_STORE_ID, 'US'));
        $this->assertSame(0, ShippingZone::where('store_id', self::OTHER_STORE_ID)->count());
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

        // Connected from config, but disabled until the merchant enables it.
        $fedex = ShippingMethod::where('method_type', 'fedex_realtime')->firstOrFail();
        $this->assertFalse($fedex->is_active);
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

    /**
     * The frontend-integrated contract of get-shipping-rates (before the
     * camelCase refactor of 57e6af5): snake_case keys, the service result
     * under data.rates, the package summary under data.package.
     */
    public function test_checkout_rates_keep_the_established_snake_case_response(): void
    {
        $this->standardZones();
        $rateKeys = ['currency', 'delivery_date', 'display_name', 'handlingFee', 'is_fedex', 'method_id', 'method_type', 'service_type', 'shippingCharge', 'showHandlingFeeSeparately', 'total_charge', 'transit_days'];

        foreach ([
            'snake_case request' => ['destination' => ['country_code' => 'US', 'state' => 'CA', 'postal_code' => '90210'],
                'products' => [['product_id' => $this->rateProduct(self::STORE_ID, 2), 'quantity' => 1]]],
            'camelCase request' => ['destination' => ['countryCode' => 'US', 'state' => 'CA', 'postalCode' => '90210'],
                'products' => [['product_id' => $this->rateProduct(self::STORE_ID, 2), 'quantity' => 1, 'price' => 50]]],
        ] as $label => $payload) {
            $json = $this->dashboard()->postJson('/api/dashboard/checkout/get-shipping-rates', $payload + ['currency' => 'USD'], $this->headers())
                ->assertOk()->json();

            $this->assertSame(['status', 'message', 'data'], array_keys($json), $label);
            $this->assertTrue($json['status']);
            $this->assertSame('Shipping rates retrieved successfully.', $json['message']);
            $this->assertSame(['rates', 'package'], array_keys($json['data']), $label);
            // The established keys come first, unchanged; camelCase aliases
            // (same values) are appended after them (additive, CLAUDE.md).
            $this->assertSame(['success', 'zone', 'origin', 'rates'], array_keys($json['data']['rates']), $label);
            $this->assertTrue($json['data']['rates']['success']);
            $this->assertSame(['id', 'name', 'type'], array_keys($json['data']['rates']['zone']));
            $this->assertSame(['postal_code', 'country_code', 'state', 'city'], array_slice(array_keys($json['data']['rates']['origin']), 0, 4));
            $this->assertSame(['postalCode', 'countryCode'], array_slice(array_keys($json['data']['rates']['origin']), 4));
            $this->assertSame(['total_weight' => 2, 'weight_unit' => 'LB', 'item_count' => 1], array_slice($json['data']['package'], 0, 3), $label);
            $this->assertSame(['totalWeight' => 2, 'weightUnit' => 'LB', 'itemCount' => 1], array_slice($json['data']['package'], 3), $label);

            $rate = $json['data']['rates']['rates'][0];
            $keys = array_values(array_filter(array_keys($rate), fn ($key) => !in_array($key, ['deliveryDate', 'displayName', 'isFedex', 'methodId', 'methodType', 'serviceType', 'totalCharge', 'transitDays'], true)));
            sort($keys);
            $this->assertSame($rateKeys, $keys, "{$label}: legacy keys plus explicit camelCase fee display fields");
            foreach (['method_id' => 'methodId', 'method_type' => 'methodType', 'service_type' => 'serviceType', 'display_name' => 'displayName',
                'total_charge' => 'totalCharge', 'transit_days' => 'transitDays', 'delivery_date' => 'deliveryDate', 'is_fedex' => 'isFedex'] as $snake => $camel) {
                $this->assertArrayHasKey($camel, $rate, "{$label}: camelCase alias of {$snake}");
                $this->assertSame($rate[$snake], $rate[$camel], "{$label}: {$camel} equals {$snake}");
            }
            $this->assertIsInt($rate['method_id']);
            $this->assertSame('flat_rate', $rate['method_type']);
            $this->assertSame('flat_rate', $rate['service_type']);
            $this->assertSame('LA Courier', $rate['display_name']);
            $this->assertEquals(3, $rate['total_charge']);
            $this->assertEquals(3, $rate['shippingCharge']);
            $this->assertEquals(0, $rate['handlingFee']);
            $this->assertFalse($rate['showHandlingFeeSeparately']);
            $this->assertSame('USD', $rate['currency']);
            $this->assertNull($rate['transit_days']);
            $this->assertNull($rate['delivery_date']);
            $this->assertFalse($rate['is_fedex']);
        }

        // Failure: same envelope with status false, errorCode and the snake_case data.
        $fail = $this->rates(['countryCode' => 'FR', 'postalCode' => '75001'], self::OTHER_STORE_ID)->assertStatus(422)->json();
        $this->assertSame(['status', 'message', 'errorCode', 'data'], array_keys($fail));
        $this->assertFalse($fail['status']);
        $this->assertSame('NO_SHIPPING_ZONE', $fail['errorCode']);
        $this->assertSame(['success', 'code', 'error', 'rates'], array_keys($fail['data']['rates']));
        $this->assertSame([], $fail['data']['rates']['rates']);
        $this->assertSame(['total_weight', 'weight_unit', 'item_count', 'totalWeight', 'weightUnit', 'itemCount'], array_keys($fail['data']['package']));

        // Validation errors are keyed in snake_case, with the old envelope.
        $invalid = $this->dashboard()->postJson('/api/dashboard/checkout/get-shipping-rates', ['destination' => ['state' => 'CA']], $this->headers())
            ->assertStatus(422)->json();
        $this->assertSame(['status', 'message', 'errors'], array_keys($invalid));
        $this->assertSame('Validation failed.', $invalid['message']);
        $this->assertArrayHasKey('destination.country_code', $invalid['errors']);
    }

    public function test_checkout_rate_api_treats_none_as_authoritative_over_method_fees(): void
    {
        $zone = $this->zone([
            'name' => 'US no handling',
            'zone_type' => 'country',
            'countries' => ['US'],
            'handling_fee_type' => 'none',
            'show_handling_fee_separately' => true,
        ]);
        $fixed = $this->flat($zone, 'Fixed fee configured', 7, [
            'handling_fee_amount' => 4,
            'handling_fee_amount_type' => 'fixed',
        ]);
        $percentage = $this->flat($zone, 'Percentage fee configured', 10, [
            'handling_fee_amount' => 10,
            'handling_fee_amount_type' => 'percentage',
        ]);

        $response = $this->rates(['countryCode' => 'US', 'state' => 'CA', 'postalCode' => '90210'])
            ->assertOk()
            ->assertJsonPath('data.rates.success', true);
        $rates = collect($response->json('data.rates.rates'));

        foreach ([$fixed, $percentage] as $method) {
            $rate = $rates->firstWhere('method_id', $method->id);
            $this->assertNotNull($rate);
            $this->assertEquals(0, $rate['handlingFee']);
            $this->assertFalse($rate['showHandlingFeeSeparately']);
        }
        $this->assertEquals(7, $rates->firstWhere('method_id', $fixed->id)['total_charge']);
        $this->assertEquals(10, $rates->firstWhere('method_id', $percentage->id)['total_charge']);
    }

    public function test_fedex_checkout_rate_api_returns_each_service_with_one_method_fee(): void
    {
        $zone = $this->zone([
            'name' => 'US FedEx',
            'zone_type' => 'country',
            'countries' => ['US'],
            'handling_fee_type' => 'per_method',
            'show_handling_fee_separately' => true,
        ]);
        $method = $this->flat($zone, 'FedEx', 0, [
            'method_type' => 'fedex_realtime',
            'handling_fee_amount' => 5,
            'handling_fee_amount_type' => 'fixed',
        ]);
        FedexConfiguration::unguarded(fn () => FedexConfiguration::create([
            'shipping_method_id' => $method->id,
            'client_id' => 'test-client',
            'client_secret' => 'test-secret',
            'account_number' => 'test-account',
            'is_connected' => true,
        ]));

        $fedexRates = Mockery::mock(FedExRateService::class);
        $fedexRates->shouldReceive('getRates')->once()->andReturn([
            'success' => true,
            'rates' => [
                ['service_type' => 'FEDEX_GROUND', 'display_name' => 'Ground', 'total_charge' => 20.0, 'currency' => 'USD'],
                ['service_type' => 'FEDEX_2_DAY', 'display_name' => '2Day', 'total_charge' => 40.0, 'currency' => 'USD'],
            ],
        ]);
        $this->app->instance(FedExRateService::class, $fedexRates);

        $response = $this->rates(['countryCode' => 'US', 'state' => 'CA', 'postalCode' => '90210'])
            ->assertOk()
            ->assertJsonPath('data.rates.success', true);
        $rates = collect($response->json('data.rates.rates'))
            ->where('method_id', $method->id)
            ->values();

        $this->assertSame(['FEDEX_GROUND', 'FEDEX_2_DAY'], $rates->pluck('service_type')->all());
        $this->assertEquals([25, 45], $rates->pluck('total_charge')->all());
        $this->assertEquals([20, 40], $rates->pluck('shippingCharge')->all());
        $this->assertEquals([5, 5], $rates->pluck('handlingFee')->all());
        $this->assertSame([true, true], $rates->pluck('showHandlingFeeSeparately')->all());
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
            'handlingFeeAmount' => 20, 'handlingFeeAmountType' => 'fixed',
        ], $this->headers())->assertOk()
            ->assertJsonPath('data.clientId', 'cid')
            ->assertJsonPath('data.shippingMethodId', $fedex->id)
            ->assertJsonPath('data.enabledServices', ['FEDEX_GROUND'])
            ->assertJsonPath('data.handlingFeeAmount', '20.00')
            ->assertJsonPath('data.handlingFeeAmountType', 'fixed')
            ->json();
        $this->assertNoSnakeKeys($saved);

        $row = DB::connection('tenant')->table('fedex_configurations')->where('shipping_method_id', $fedex->id)->first();
        $this->assertSame('cid', $row->client_id);
        $this->assertSame('ACCOUNT', $row->rate_type);
        $this->assertNotSame('secret', $row->client_secret, 'The secret is still stored encrypted.');
        $methodRow = DB::connection('tenant')->table('shipping_methods')->where('id', $fedex->id)->first();
        $this->assertSame(20.0, (float) $methodRow->handling_fee_amount);
        $this->assertSame('fixed', $methodRow->handling_fee_amount_type);

        // Legacy snake_case key still accepted.
        $this->dashboard()->postJson("/api/dashboard/fedex-config/save-config/{$fedex->id}", ['account_number' => '456'], $this->headers())
            ->assertOk()->assertJsonPath('data.accountNumber', '456');
        $this->assertSame(20.0, (float) DB::connection('tenant')->table('shipping_methods')->where('id', $fedex->id)->value('handling_fee_amount'), 'Omitted fee fields preserve the method configuration.');

        $show = $this->dashboard()->getJson("/api/dashboard/fedex-config/get-config/{$fedex->id}", $this->headers())->assertOk()
            ->assertJsonPath('enabledServices.FEDEX_GROUND', 'FedEx Ground')
            ->assertJsonPath('data.handlingFeeAmount', '20.00')
            ->assertJsonPath('data.handlingFeeAmountType', 'fixed')
            ->assertJsonPath('allServices.FEDEX_GROUND', 'FedEx Ground')
            ->assertJsonPath('pickupTypes.USE_SCHEDULED_PICKUP', 'Use Scheduled Pickup')
            ->json();
        $this->assertNoSnakeKeys($show);

        $this->dashboard()->getJson('/api/dashboard/fedex-config/get-services', $this->headers())->assertOk()
            ->assertJsonPath('pickupTypes.DROPOFF_AT_FEDEX_LOCATION', 'Dropoff at FedEx Location');
    }

    public function test_fedex_config_api_persists_method_fees_and_shipping_rates_use_them_once(): void
    {
        $zone = $this->zone([
            'name' => 'US FedEx fee zone',
            'zone_type' => 'country',
            'countries' => ['US'],
            'handling_fee_type' => 'per_method',
            'show_handling_fee_separately' => true,
        ]);
        $method = $this->flat($zone, 'FedEx', 0, ['method_type' => 'fedex_realtime']);
        $saveEndpoint = "/api/dashboard/fedex-config/save-config/{$method->id}";
        $baseConfiguration = [
            'displayName' => 'FedEx',
            'dropoffType' => 'DROP_BOX',
            'packagingType' => 'YOUR_PACKAGING',
            'packingMethod' => 'ALL_IN_ONE',
            'rateType' => 'LIST',
            'includePackageValue' => true,
            'destinationType' => 'COMMERCIAL',
            'enabledServices' => ['FEDEX_2_DAY', 'FIRST_OVERNIGHT'],
            'clientId' => 'test-client',
            'clientSecret' => 'test-secret',
            'accountNumber' => 'test-account',
            'apiBaseUrl' => 'https://apis-sandbox.fedex.com',
        ];

        $this->dashboard()->postJson($saveEndpoint, $baseConfiguration + [
            'handlingFeeAmount' => 20,
            'handlingFeeAmountType' => 'fixed',
        ], $this->headers())->assertOk()
            ->assertJsonPath('data.handlingFeeAmount', '20.00')
            ->assertJsonPath('data.handlingFeeAmountType', 'fixed')
            ->assertJsonPath('data.enabledServices', ['FEDEX_2_DAY', 'FIRST_OVERNIGHT']);

        $stored = DB::connection('tenant')->table('shipping_methods')->where('id', $method->id)->first();
        $this->assertSame(20.0, (float) $stored->handling_fee_amount);
        $this->assertSame('fixed', $stored->handling_fee_amount_type);

        $fedexRates = Mockery::mock(FedExRateService::class);
        $fedexRates->shouldReceive('getRates')->times(4)->andReturn([
            'success' => true,
            'rates' => [[
                'service_type' => 'FEDEX_2_DAY',
                'display_name' => 'FedEx 2Day',
                'total_charge' => 100.0,
                'currency' => 'USD',
            ]],
        ]);
        $this->app->instance(FedExRateService::class, $fedexRates);

        $fixedRate = $this->rates(['countryCode' => 'US', 'postalCode' => '90210'])->assertOk()->json('data.rates.rates.0');
        $this->assertEquals(120, $fixedRate['total_charge']);
        $this->assertEquals(100, $fixedRate['shippingCharge']);
        $this->assertEquals(20, $fixedRate['handlingFee']);

        $this->dashboard()->postJson($saveEndpoint, [
            'handlingFeeAmount' => 10,
            'handlingFeeAmountType' => 'percentage',
        ], $this->headers())->assertOk()
            ->assertJsonPath('data.handlingFeeAmount', '10.00')
            ->assertJsonPath('data.handlingFeeAmountType', 'percentage');
        $percentageRate = $this->rates(['countryCode' => 'US', 'postalCode' => '90210'])->assertOk()->json('data.rates.rates.0');
        $this->assertEquals(110, $percentageRate['total_charge']);
        $this->assertEquals(10, $percentageRate['handlingFee']);

        $this->dashboard()->postJson($saveEndpoint, [
            'handlingFeeAmount' => null,
            'handlingFeeAmountType' => null,
        ], $this->headers())->assertOk()
            ->assertJsonPath('data.handlingFeeAmount', null)
            ->assertJsonPath('data.handlingFeeAmountType', null);
        $cleared = DB::connection('tenant')->table('shipping_methods')->where('id', $method->id)->first();
        $this->assertNull($cleared->handling_fee_amount);
        $this->assertNull($cleared->handling_fee_amount_type);

        $this->dashboard()->postJson($saveEndpoint, [
            'handlingFeeAmount' => 0,
            'handlingFeeAmountType' => 'fixed',
        ], $this->headers())->assertOk()
            ->assertJsonPath('data.handlingFeeAmount', '0.00')
            ->assertJsonPath('data.handlingFeeAmountType', 'fixed');
        $zero = $this->rates(['countryCode' => 'US', 'postalCode' => '90210'])->assertOk()->json('data.rates.rates.0');
        $this->assertEquals(100, $zero['total_charge']);
        $this->assertEquals(0, $zero['handlingFee']);

        $this->dashboard()->postJson($saveEndpoint, [
            'handlingFeeAmount' => 20,
            'handlingFeeAmountType' => 'fixed',
        ], $this->headers())->assertOk();
        DB::connection('tenant')->table('shipping_zones')->where('id', $zone->id)->update(['handling_fee_type' => 'none']);
        $noneRate = $this->rates(['countryCode' => 'US', 'postalCode' => '90210'])->assertOk()->json('data.rates.rates.0');
        $this->assertEquals(100, $noneRate['total_charge']);
        $this->assertEquals(0, $noneRate['handlingFee']);

        $retrieved = $this->dashboard()->getJson("/api/dashboard/fedex-config/get-config/{$method->id}", $this->headers())
            ->assertOk()
            ->assertJsonPath('data.handlingFeeAmount', '20.00')
            ->assertJsonPath('data.handlingFeeAmountType', 'fixed');
        $this->assertNoSnakeKeys($retrieved->json());
        $this->assertSame(20.0, (float) DB::connection('tenant')->table('shipping_methods')->where('id', $method->id)->value('handling_fee_amount'));
    }
}
