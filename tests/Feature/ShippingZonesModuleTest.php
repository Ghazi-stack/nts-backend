<?php

namespace Tests\Feature;

use App\Models\ShippingMethod;
use App\Models\ShippingZone;
use App\Models\FedexConfiguration;
use App\Services\FedEx\FedExRateService;
use App\Services\FedEx\ShippingRateService;
use App\Services\Shipping\ShippingPackageBuilder;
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

    private bool $fedexConnects = true;
    /** @var callable|null */
    private $duringVerification = null;
    private array $quotedConfigs = [];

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
            // Nullable since tenant migration 2026_12_12_000002 (one FedEx
            // account per store; a zone keeps only its settings).
            $table->string('client_id')->nullable();
            $table->text('client_secret')->nullable();
            $table->string('account_number')->nullable();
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

        // Tenant migrations 2026_12_12_000002 / 000003.
        $schema->create('fedex_accounts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id')->unique();
            $table->string('client_id')->nullable();
            $table->text('client_secret')->nullable();
            $table->string('account_number')->nullable();
            $table->string('api_base_url')->nullable(); // nullable since 2026_12_12_000004
            $table->string('ws_key')->nullable();
            $table->text('ws_password')->nullable();
            $table->string('meter_number')->nullable();
            $table->boolean('is_connected')->default(false);
            $table->timestamp('connected_at')->nullable();
            $table->timestamp('disconnected_at')->nullable();
            $table->json('activation_snapshot')->nullable();
            $table->char('snapshot_fingerprint', 64)->nullable();
            $table->timestamps();
        });
        $schema->create('shipping_settings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id')->unique();
            $table->text('out_of_delivery_zone_message');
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
        $rates = fn () => collect($this->rates(['countryCode' => 'JP', 'state' => '13', 'postalCode' => '100-0001'])->json('data.rates.rates') ?? []);

        // Only disabled defaults: shipping is blocked, as for any zone without active methods.
        $this->rates(['countryCode' => 'JP', 'state' => '13', 'postalCode' => '100-0001'])->assertStatus(422)->assertJsonPath('errorCode', 'SHIPPING_NOT_AVAILABLE');

        // An enabled flat rate without an amount is not offered (never a silent free rate).
        $flat = $this->methodOf($zone, 'flat_rate');
        $this->dashboard()->patchJson("/api/dashboard/shipping-methods/toggle-method/{$flat->id}", [], $this->headers())->assertOk();
        $this->rates(['countryCode' => 'JP', 'state' => '13', 'postalCode' => '100-0001'])->assertStatus(422)->assertJsonPath('errorCode', 'NO_ELIGIBLE_RATES');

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
        $this->rates(['countryCode' => 'JP', 'state' => '13', 'postalCode' => '100-0001'])->assertOk()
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

        $this->rates(['countryCode' => 'FR', 'state' => 'IDF', 'postalCode' => '75001'])
            ->assertStatus(422)
            ->assertJsonPath('errorCode', 'NO_SHIPPING_ZONE')
            // Out of delivery zone: the store's message (default when not saved).
            ->assertJsonPath('message', \App\Models\ShippingSetting::DEFAULT_OUT_OF_DELIVERY_ZONE_MESSAGE)
            ->assertJsonPath('outOfDeliveryZone', true)
            ->assertJsonPath('data.rates.error', 'No shipping zone configured for this destination.');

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

    /** Dashboard or storefront get-shipping-rates for a 2-unit cart / order line. */
    private function destinationRates(string $route, array $destination)
    {
        $productId = DB::connection('tenant')->table('products')->where('name', 'Mug')->value('id')
            ?? DB::connection('tenant')->table('products')->insertGetId(['store_id' => self::STORE_ID, 'name' => 'Mug', 'price' => 12, 'weight' => 1.5]);
        if (!DB::connection('tenant')->table('carts')->where('session_id', 'guest-1')->exists()) {
            DB::connection('tenant')->table('carts')->insert(['store_id' => self::STORE_ID, 'session_id' => 'guest-1', 'product_id' => $productId, 'quantity' => 2]);
        }

        return $route === 'dashboard'
            ? $this->dashboard()->postJson('/api/dashboard/checkout/get-shipping-rates', [
                'destination' => $destination, 'currency' => 'USD', 'products' => [['product_id' => $productId, 'quantity' => 2]],
            ], $this->headers())
            : $this->dashboard()->postJson('/api/web/checkout/get-shipping-rates', [
                'destination' => $destination, 'currency' => 'USD',
            ], $this->headers() + ['X-Session-ID' => 'guest-1']);
    }

    public function test_shipping_rates_are_not_retrieved_without_country_state_and_postal_code(): void
    {
        $this->standardZones();
        $prefix = 'There was a problem retrieving your shipping quote. Please enter a valid ';
        // No package, zone, rate or carrier work at all.
        $this->app->instance(ShippingPackageBuilder::class, Mockery::mock(ShippingPackageBuilder::class)->shouldNotReceive('build')->getMock());
        $this->app->instance(ShippingRateService::class, Mockery::mock(ShippingRateService::class)->shouldNotReceive('getCheckoutShippingRates')->getMock());
        $this->app->instance(FedExRateService::class, Mockery::mock(FedExRateService::class)->shouldNotReceive('getRates')->getMock());

        foreach (['dashboard', 'storefront'] as $route) {
            // Country only (blank values count as missing): both fields.
            foreach ([['countryCode' => 'US'], ['countryCode' => 'US', 'state' => ' ', 'postalCode' => '']] as $destination) {
                $this->destinationRates($route, $destination)->assertStatus(422)
                    ->assertJsonPath('status', false)
                    ->assertJsonPath('errorCode', 'SHIPPING_DESTINATION_INCOMPLETE')
                    ->assertJsonPath('message', $prefix . 'state/province and postal code.')
                    ->assertJsonPath('errors', [
                        'destination.state' => [$prefix . 'state/province.'],
                        'destination.postal_code' => [$prefix . 'postal code.'],
                    ]);
            }
            // Country + state: the postal code.
            $this->destinationRates($route, ['countryCode' => 'US', 'state' => 'CA'])->assertStatus(422)
                ->assertJsonPath('message', $prefix . 'postal code.')
                ->assertJsonPath('errors', ['destination.postal_code' => [$prefix . 'postal code.']]);
            // Country + postal code (snake_case keys too): the state/province.
            $this->destinationRates($route, ['country_code' => 'US', 'postal_code' => '94105'])->assertStatus(422)
                ->assertJsonPath('message', $prefix . 'state/province.')
                ->assertJsonPath('errors', ['destination.state' => [$prefix . 'state/province.']]);
            // No country: the existing validation error.
            $this->destinationRates($route, ['state' => 'CA', 'postalCode' => '94105'])->assertStatus(422)
                ->assertJsonPath('message', 'Validation failed.')
                ->assertJsonValidationErrors('destination.country_code');
        }
    }

    public function test_shipping_rates_are_retrieved_with_country_state_and_postal_code(): void
    {
        $this->standardZones();

        foreach (['dashboard', 'storefront'] as $route) {
            $this->destinationRates($route, ['countryCode' => 'US', 'state' => 'CA', 'postalCode' => '94105'])->assertOk()
                ->assertJsonPath('status', true)
                ->assertJsonPath('data.rates.zone.name', 'California')
                ->assertJsonPath('data.rates.rates.0.display_name', 'California Standard')
                ->assertJsonPath('data.package.item_count', 2);
        }
    }

    /**
     * BigCommerce checkout rules: the state/province is required only in
     * countries that require one (US, CA, AU, BR, JP, MX); the postal code
     * only in countries that have postal codes.
     */
    public function test_state_and_postal_code_are_required_only_where_the_country_needs_them(): void
    {
        $this->standardZones();
        $hk = $this->zone(['name' => 'Hong Kong', 'zone_type' => 'country', 'countries' => ['HK']]);
        $this->flat($hk, 'HK Courier', 9);
        $de = $this->zone(['name' => 'Germany', 'zone_type' => 'country', 'countries' => ['DE']]);
        $this->flat($de, 'DHL Paket', 6);
        $prefix = 'There was a problem retrieving your shipping quote. Please enter a valid ';

        foreach (['dashboard', 'storefront'] as $route) {
            // No postal codes, no state required: the country alone is enough.
            $this->destinationRates($route, ['countryCode' => 'HK'])->assertOk()
                ->assertJsonPath('data.rates.zone.name', 'Hong Kong')
                ->assertJsonPath('data.rates.rates.0.display_name', 'HK Courier');
            $this->destinationRates($route, ['country_code' => 'hk', 'state' => '', 'postal_code' => ''])->assertOk()
                ->assertJsonPath('data.rates.zone.name', 'Hong Kong');
            // A country without postal codes and without its own zone: Rest of World.
            $this->destinationRates($route, ['countryCode' => 'AE', 'state' => 'Dubai'])->assertOk()
                ->assertJsonPath('data.rates.zone.type', 'rest_of_world')
                ->assertJsonPath('data.rates.rates.0.display_name', 'International');

            // State optional, postal code required.
            $this->destinationRates($route, ['countryCode' => 'DE', 'postalCode' => '10115'])->assertOk()
                ->assertJsonPath('data.rates.zone.name', 'Germany');
            $this->destinationRates($route, ['countryCode' => 'DE', 'state' => 'BY'])->assertStatus(422)
                ->assertJsonPath('errorCode', 'SHIPPING_DESTINATION_INCOMPLETE')
                ->assertJsonPath('message', $prefix . 'postal code.')
                ->assertJsonPath('errors', ['destination.postal_code' => [$prefix . 'postal code.']]);

            // State required (as US): Australia and Canada.
            $this->destinationRates($route, ['countryCode' => 'AU', 'postalCode' => '2000'])->assertStatus(422)
                ->assertJsonPath('message', $prefix . 'state/province.')
                ->assertJsonPath('errors', ['destination.state' => [$prefix . 'state/province.']]);
            $this->destinationRates($route, ['countryCode' => 'CA'])->assertStatus(422)
                ->assertJsonPath('message', $prefix . 'state/province and postal code.');
            $this->destinationRates($route, ['countryCode' => 'AU', 'state' => 'NSW', 'postalCode' => '2000'])->assertOk()
                ->assertJsonPath('data.rates.zone.type', 'rest_of_world');
        }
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
        $this->rates(['countryCode' => 'FR', 'state' => 'IDF', 'postalCode' => '75001'])->assertOk()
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

        // Disabled until the merchant enables it.
        $fedex = ShippingMethod::where('method_type', 'fedex_realtime')->firstOrFail();
        $this->assertFalse($fedex->is_active);
        // The credentials are the store's FedEx account, not connected until
        // verified from the dashboard; the zone keeps its settings.
        $account = DB::connection('tenant')->table('fedex_accounts')->where('store_id', self::STORE_ID)->first();
        $this->assertSame('cfg-client', $account->client_id);
        $this->assertSame('123456789', $account->account_number);
        $this->assertFalse((bool) $account->is_connected);
        $config = DB::connection('tenant')->table('fedex_configurations')->where('shipping_method_id', $fedex->id)->first();
        $this->assertNull($config->client_id);
        $this->assertSame('LIST', $config->rate_type);
        $this->assertSame('cfg-client', FedexConfiguration::where('shipping_method_id', $fedex->id)->first()->client_id);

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

    public function test_estimated_freight_ranges_are_validated_on_create_and_update(): void
    {
        $z = $this->standardZones();
        $add = "/api/dashboard/shipping-methods/add-method/{$z['us']->id}";
        $freight = fn (array $ranges) => ['methodType' => 'flat_rate_weight', 'displayName' => 'Estimated Freight Cost', 'chargeShippingBy' => 'by_order_total',
            'defaultShippingCost' => 5, 'rateDisplayType' => 'percentage', 'ranges' => $ranges];

        // Inclusive, non-overlapping ranges with gaps, in any order; decimals; a single-value range.
        $created = $this->dashboard()->postJson($add, $freight([
            ['from' => 5001, 'upTo' => 10000, 'cost' => 20],
            ['from' => 1000, 'upTo' => 5000, 'cost' => 10],
            ['from' => 10000.01, 'upTo' => 10000.01, 'cost' => 25.5],
        ]), $this->headers())->assertCreated()->assertJsonPath('data.ranges.0.upTo', 10000)->json('data');
        // Touching ranges (Up To = next From) stay valid: the shared value belongs to the lower range.
        $this->dashboard()->postJson($add, $freight([['from' => 0, 'upTo' => 10, 'cost' => 1], ['from' => 10, 'upTo' => 20, 'cost' => 2]]), $this->headers())
            ->assertCreated();
        $this->assertSame(1.0, ShippingMethod::where('display_name', 'Estimated Freight Cost')->latest('id')->first()->calculateStaticRate(10, 0));

        foreach ([
            ['ranges.1.from', [['from' => 0, 'upTo' => 100, 'cost' => 1], ['from' => 50, 'upTo' => 150, 'cost' => 2]]],      // overlap
            ['ranges.0.from', [['from' => 20, 'upTo' => 30, 'cost' => 1], ['from' => 0, 'upTo' => 25, 'cost' => 2]]],       // overlap, unsorted
            ['ranges.0.upTo', [['from' => 10, 'upTo' => 5, 'cost' => 1]]],                                                      // Up To < From
            ['ranges.0.cost', [['from' => 0, 'upTo' => 5, 'cost' => -1]]],                                                      // negative cost
            ['ranges.0.from', [['from' => -1, 'upTo' => 5, 'cost' => 1]]],                                                      // negative limit
            ['ranges.1.upTo', [['from' => 0, 'upTo' => 5, 'cost' => 1], ['from' => 6, 'upTo' => 'x', 'cost' => 1]]],          // not a number
        ] as [$field, $ranges]) {
            $this->dashboard()->postJson($add, $freight($ranges), $this->headers())
                ->assertStatus(422)->assertJsonValidationErrors($field);
        }
        $this->dashboard()->postJson($add, ['methodType' => 'flat_rate_weight', 'displayName' => 'X', 'defaultShippingCost' => -1], $this->headers())
            ->assertStatus(422)->assertJsonValidationErrors('defaultShippingCost');

        // Update: the same rules; nothing is saved on failure.
        $update = "/api/dashboard/shipping-methods/update-method/{$created['id']}";
        $this->dashboard()->putJson($update, ['ranges' => [['from' => 0, 'upTo' => 100, 'cost' => 1], ['from' => 99, 'upTo' => 200, 'cost' => 2]]], $this->headers())
            ->assertStatus(422)->assertJsonValidationErrors('ranges.1.from');
        $this->assertCount(3, ShippingMethod::find($created['id'])->ranges);
        $this->dashboard()->putJson($update, ['ranges' => []], $this->headers())->assertOk()->assertJsonPath('data.ranges', []);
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

        // Failure: same envelope with status false, errorCode and the snake_case data;
        // out of delivery zone appends its two keys.
        $fail = $this->rates(['countryCode' => 'FR', 'state' => 'IDF', 'postalCode' => '75001'], self::OTHER_STORE_ID)->assertStatus(422)->json();
        $this->assertSame(['status', 'message', 'errorCode', 'data', 'outOfDeliveryZone', 'outOfDeliveryZoneMessage'], array_keys($fail));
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
        $this->fakeFedex();
        $z = $this->standardZones();
        $fedex = $this->flat($z['us'], 'FedEx', 0, ['method_type' => 'fedex_realtime']);

        $saved = $this->dashboard()->postJson("/api/dashboard/fedex-config/save-config/{$fedex->id}", [
            'clientId' => 'cid', 'clientSecret' => 'secret', 'accountNumber' => '123',
            'rateType' => 'ACCOUNT', 'enabledServices' => ['FEDEX_GROUND'],
            'handlingFeeAmount' => 20, 'handlingFeeAmountType' => 'fixed',
        ], $this->headers())->assertOk()
            ->assertJsonPath('data.clientId', 'cid')
            ->assertJsonPath('data.clientSecret', null)
            ->assertJsonPath('data.isConnected', true)
            ->assertJsonPath('data.shippingMethodId', $fedex->id)
            ->assertJsonPath('data.enabledServices', ['FEDEX_GROUND'])
            ->assertJsonPath('data.handlingFeeAmount', '20.00')
            ->assertJsonPath('data.handlingFeeAmountType', 'fixed')
            ->json();
        $this->assertNoSnakeKeys($saved);

        // Credentials go to the store's one FedEx account; the zone row keeps
        // its own settings only.
        $row = DB::connection('tenant')->table('fedex_configurations')->where('shipping_method_id', $fedex->id)->first();
        $this->assertNull($row->client_id);
        $this->assertSame('ACCOUNT', $row->rate_type);
        $account = DB::connection('tenant')->table('fedex_accounts')->where('store_id', self::STORE_ID)->first();
        $this->assertSame('cid', $account->client_id);
        $this->assertNotSame('secret', $account->client_secret, 'The secret is still stored encrypted.');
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

        $fedexRates = Mockery::mock(FedExRateService::class);
        // Saved credentials are verified with FedEx before they connect.
        $fedexRates->shouldReceive('testConnection')->once()->andReturn(['success' => true, 'message' => 'Successfully connected to FedEx API.']);
        $this->app->instance(FedExRateService::class, $fedexRates);

        $this->dashboard()->postJson($saveEndpoint, $baseConfiguration + [
            'handlingFeeAmount' => 20,
            'handlingFeeAmountType' => 'fixed',
        ], $this->headers())->assertOk()
            ->assertJsonPath('data.isConnected', true)
            ->assertJsonPath('data.handlingFeeAmount', '20.00')
            ->assertJsonPath('data.handlingFeeAmountType', 'fixed')
            ->assertJsonPath('data.enabledServices', ['FEDEX_2_DAY', 'FIRST_OVERNIGHT']);

        $stored = DB::connection('tenant')->table('shipping_methods')->where('id', $method->id)->first();
        $this->assertSame(20.0, (float) $stored->handling_fee_amount);
        $this->assertSame('fixed', $stored->handling_fee_amount_type);

        $fedexRates->shouldReceive('getRates')->times(4)->andReturn([
            'success' => true,
            'rates' => [[
                'service_type' => 'FEDEX_2_DAY',
                'display_name' => 'FedEx 2Day',
                'total_charge' => 100.0,
                'currency' => 'USD',
            ]],
        ]);

        $fixedRate = $this->rates(['countryCode' => 'US', 'state' => 'CA', 'postalCode' => '90210'])->assertOk()->json('data.rates.rates.0');
        $this->assertEquals(120, $fixedRate['total_charge']);
        $this->assertEquals(100, $fixedRate['shippingCharge']);
        $this->assertEquals(20, $fixedRate['handlingFee']);

        $this->dashboard()->postJson($saveEndpoint, [
            'handlingFeeAmount' => 10,
            'handlingFeeAmountType' => 'percentage',
        ], $this->headers())->assertOk()
            ->assertJsonPath('data.handlingFeeAmount', '10.00')
            ->assertJsonPath('data.handlingFeeAmountType', 'percentage');
        $percentageRate = $this->rates(['countryCode' => 'US', 'state' => 'CA', 'postalCode' => '90210'])->assertOk()->json('data.rates.rates.0');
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
        $zero = $this->rates(['countryCode' => 'US', 'state' => 'CA', 'postalCode' => '90210'])->assertOk()->json('data.rates.rates.0');
        $this->assertEquals(100, $zero['total_charge']);
        $this->assertEquals(0, $zero['handlingFee']);

        $this->dashboard()->postJson($saveEndpoint, [
            'handlingFeeAmount' => 20,
            'handlingFeeAmountType' => 'fixed',
        ], $this->headers())->assertOk();
        DB::connection('tenant')->table('shipping_zones')->where('id', $zone->id)->update(['handling_fee_type' => 'none']);
        $noneRate = $this->rates(['countryCode' => 'US', 'state' => 'CA', 'postalCode' => '90210'])->assertOk()->json('data.rates.rates.0');
        $this->assertEquals(100, $noneRate['total_charge']);
        $this->assertEquals(0, $noneRate['handlingFee']);

        $retrieved = $this->dashboard()->getJson("/api/dashboard/fedex-config/get-config/{$method->id}", $this->headers())
            ->assertOk()
            ->assertJsonPath('data.handlingFeeAmount', '20.00')
            ->assertJsonPath('data.handlingFeeAmountType', 'fixed');
        $this->assertNoSnakeKeys($retrieved->json());
        $this->assertSame(20.0, (float) DB::connection('tenant')->table('shipping_methods')->where('id', $method->id)->value('handling_fee_amount'));
    }

    // =========================================== one FedEx account per store

    /** FedExRateService double: verification result and recorded quotes (no network). */
    private function fakeFedex(): void
    {
        $fedex = Mockery::mock(FedExRateService::class);
        $fedex->shouldReceive('testConnection')->andReturnUsing(function () {
            if ($this->duringVerification) {
                ($this->duringVerification)();
            }

            return $this->fedexConnects
                ? ['success' => true, 'message' => 'Successfully connected to FedEx API.']
                : ['success' => false, 'message' => 'Failed to connect. Please verify your credentials.'];
        });
        $fedex->shouldReceive('getRates')->andReturnUsing(function ($config) {
            $this->quotedConfigs[] = [
                'methodId' => (int) $config->shipping_method_id,
                'clientId' => $config->client_id,
                'accountNumber' => $config->account_number,
                'services' => $config->enabled_services,
                'packagingType' => $config->packaging_type,
            ];

            return ['success' => true, 'rates' => [[
                'service_type' => $config->enabled_services[0] ?? 'FEDEX_GROUND',
                'display_name' => 'FedEx', 'total_charge' => 25.0, 'currency' => 'USD',
            ]]];
        });
        $this->app->instance(FedExRateService::class, $fedex);
    }

    /** A country zone with a FedEx method configured through the API (zone settings only). */
    private function fedexZone(string $country, bool $active, array $settings = [], int $storeId = self::STORE_ID): ShippingMethod
    {
        $zone = $this->zone(['name' => "FedEx {$country}", 'zone_type' => 'country', 'countries' => [$country]], $storeId);
        $method = $this->flat($zone, 'FedEx', 0, ['method_type' => 'fedex_realtime', 'is_active' => $active]);
        $this->dashboard()->postJson("/api/dashboard/fedex-config/save-config/{$method->id}", $settings + [
            'enabledServices' => ['FEDEX_GROUND'], 'packagingType' => 'YOUR_PACKAGING',
        ], $this->headers($storeId))->assertOk();

        return $method;
    }

    private function connectAccount(array $credentials = ['clientId' => 'cid-1', 'clientSecret' => 'secret-1', 'accountNumber' => '111'], int $storeId = self::STORE_ID)
    {
        return $this->dashboard()->postJson('/api/dashboard/fedex-config/connect-account', $credentials, $this->headers($storeId));
    }

    private function activeFedexIds(int $storeId = self::STORE_ID): array
    {
        return ShippingMethod::where('store_id', $storeId)->where('method_type', 'fedex_realtime')->where('is_active', true)
            ->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    private function account(int $storeId = self::STORE_ID): ?object
    {
        return DB::connection('tenant')->table('fedex_accounts')->where('store_id', $storeId)->first();
    }

    private function fedexRows(): array
    {
        return DB::connection('tenant')->table('fedex_configurations')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    }

    public function test_every_zone_quotes_with_the_one_store_account_and_its_own_settings(): void
    {
        $this->fakeFedex();
        $this->connectAccount()->assertOk()->assertJsonPath('data.isConnected', true)->assertJsonMissingPath('data.clientSecret');
        $us = $this->fedexZone('US', true, ['enabledServices' => ['FEDEX_GROUND', 'FEDEX_2_DAY'], 'packagingType' => 'FEDEX_BOX']);
        $gb = $this->fedexZone('GB', true, ['enabledServices' => ['INTERNATIONAL_PRIORITY'], 'packagingType' => 'YOUR_PACKAGING', 'rateType' => 'ACCOUNT']);

        $this->assertSame(1, DB::connection('tenant')->table('fedex_accounts')->where('store_id', self::STORE_ID)->count());
        // No zone holds its own copy of the credentials.
        $this->assertSame(0, DB::connection('tenant')->table('fedex_configurations')->whereNotNull('client_id')->count());

        // Same credentials and connection; each zone its own settings, in the unchanged response.
        $usConfig = $this->dashboard()->getJson("/api/dashboard/fedex-config/get-config/{$us->id}", $this->headers())->assertOk()->json('data');
        $gbConfig = $this->dashboard()->getJson("/api/dashboard/fedex-config/get-config/{$gb->id}", $this->headers())->assertOk()->json('data');
        foreach ([$usConfig, $gbConfig] as $config) {
            $this->assertSame('cid-1', $config['clientId']);
            $this->assertSame('111', $config['accountNumber']);
            $this->assertTrue($config['isConnected']);
            foreach (['id', 'shippingMethodId', 'clientId', 'clientSecret', 'accountNumber', 'apiBaseUrl', 'displayName', 'dropoffType', 'packagingType', 'packingMethod', 'rateType', 'includePackageValue', 'destinationType', 'enabledServices', 'isConnected', 'handlingFeeAmount', 'handlingFeeAmountType'] as $key) {
                $this->assertArrayHasKey($key, $config);
            }
            $this->assertIsBool($config['isConnected']);
            $this->assertIsBool($config['includePackageValue']);
        }
        $this->assertSame(['FEDEX_GROUND', 'FEDEX_2_DAY'], $usConfig['enabledServices']);
        $this->assertSame('FEDEX_BOX', $usConfig['packagingType']);
        $this->assertSame(['INTERNATIONAL_PRIORITY'], $gbConfig['enabledServices']);
        $this->assertSame('ACCOUNT', $gbConfig['rateType']);

        // The zone list carries the same fedexConfiguration objects.
        $zones = collect($this->dashboard()->getJson('/api/dashboard/shipping-zones/get-zones', $this->headers())->json('data'));
        $listed = $zones->firstWhere('id', $us->shipping_zone_id)['shippingMethods'][0]['fedexConfiguration'];
        $this->assertSame('cid-1', $listed['clientId']);
        $this->assertTrue($listed['isConnected']);
        $this->assertSame(['FEDEX_GROUND', 'FEDEX_2_DAY'], $listed['enabledServices']);

        // Checkout: both zones quote with the store account and their own settings.
        $this->rates(['countryCode' => 'US', 'state' => 'NY', 'postalCode' => '10001'])->assertOk()->assertJsonPath('data.rates.rates.0.is_fedex', true);
        $this->rates(['countryCode' => 'GB', 'state' => 'ENG', 'postalCode' => 'SW1A 1AA'])->assertOk();
        $this->assertSame([
            ['methodId' => $us->id, 'clientId' => 'cid-1', 'accountNumber' => '111', 'services' => ['FEDEX_GROUND', 'FEDEX_2_DAY'], 'packagingType' => 'FEDEX_BOX'],
            ['methodId' => $gb->id, 'clientId' => 'cid-1', 'accountNumber' => '111', 'services' => ['INTERNATIONAL_PRIORITY'], 'packagingType' => 'YOUR_PACKAGING'],
        ], $this->quotedConfigs);

        // Changing one zone's settings leaves the other unchanged.
        $this->dashboard()->postJson("/api/dashboard/fedex-config/save-config/{$gb->id}", ['enabledServices' => ['INTERNATIONAL_ECONOMY']], $this->headers())->assertOk();
        $this->assertSame(['FEDEX_GROUND', 'FEDEX_2_DAY'], FedexConfiguration::where('shipping_method_id', $us->id)->first()->enabled_services);

        // Credentials saved from any zone update the one account for every zone.
        $this->dashboard()->postJson("/api/dashboard/fedex-config/save-config/{$gb->id}", ['accountNumber' => '222'], $this->headers())
            ->assertOk()->assertJsonPath('data.accountNumber', '222');
        $this->assertSame('222', FedexConfiguration::where('shipping_method_id', $us->id)->first()->account_number);
        $this->assertSame(1, DB::connection('tenant')->table('fedex_accounts')->count());
    }

    private function getConfig(int $methodId, int $storeId = self::STORE_ID)
    {
        return $this->dashboard()->getJson("/api/dashboard/fedex-config/get-config/{$methodId}", $this->headers($storeId));
    }

    /** Key => JSON type, at every level of the response. */
    private function shapeOf(array $json): array
    {
        return array_map(fn ($value) => is_array($value) && !array_is_list($value) ? $this->shapeOf($value) : gettype($value), $json);
    }

    public function test_existing_and_new_zones_without_a_saved_configuration_return_defaults(): void
    {
        $this->fakeFedex();
        // A zone from before the default methods, whose FedEx method was never configured.
        $existing = $this->flat($this->zone(['name' => 'Existing', 'zone_type' => 'country', 'countries' => ['US']]), 'FedEx', 0,
            ['method_type' => 'fedex_realtime', 'is_active' => false]);
        $this->connectAccount()->assertOk();
        $new = $this->methodOf($this->newZone('DE'), 'fedex_realtime');

        foreach ([$existing, $new] as $method) {
            $response = $this->getConfig($method->id)->assertOk()
                ->assertJsonPath('success', true)
                ->assertJsonPath('message', 'No FedEx configuration found.')
                ->assertJsonPath('connectedAccountAvailable', true)
                ->assertJsonPath('enabledServices', [])
                ->assertJsonPath('allServices.FEDEX_GROUND', 'FedEx Ground')
                ->assertJsonPath('pickupTypes.USE_SCHEDULED_PICKUP', 'Use Scheduled Pickup');
            $this->assertEquals([
                'id' => null, 'shippingMethodId' => $method->id,
                'clientId' => 'cid-1', 'clientSecret' => null, 'accountNumber' => '111', 'apiBaseUrl' => 'https://apis-sandbox.fedex.com',
                'wsKey' => null, 'meterNumber' => null,
                'displayName' => 'FedEx', 'dropoffType' => 'DROPOFF_AT_FEDEX_LOCATION', 'packagingType' => 'YOUR_PACKAGING',
                'packingMethod' => 'ALL_IN_ONE', 'rateType' => 'LIST', 'includePackageValue' => true, 'destinationType' => 'COMMERCIAL',
                'enabledServices' => [], 'isConnected' => true, 'createdAt' => null, 'updatedAt' => null,
                'handlingFeeAmount' => null, 'handlingFeeAmountType' => null,
            ], $response->json('data'));
            $this->assertStringNotContainsString('secret-1', $response->getContent());
            $this->assertNoSnakeKeys($response->json());
            $this->assertFalse((bool) $method->fresh()->is_active);
        }
        $this->assertSame([], $this->fedexRows(), 'Reading the defaults never creates a row.');

        // The first save stores exactly what the defaults showed, without
        // credentials, and does not enable the zone.
        $shown = $this->getConfig($new->id)->json('data');
        $saved = $this->dashboard()->postJson("/api/dashboard/fedex-config/save-config/{$new->id}", \Illuminate\Support\Arr::only($shown, [
            'displayName', 'dropoffType', 'packagingType', 'packingMethod', 'rateType', 'includePackageValue', 'destinationType', 'enabledServices',
        ]), $this->headers())->assertOk()->json('data');
        $generated = ['id' => 0, 'createdAt' => 0, 'updatedAt' => 0, 'wsKey' => 0, 'meterNumber' => 0];
        $this->assertEqualsCanonicalizing(array_keys(array_diff_key($shown, $generated)), array_keys(array_diff_key($saved, $generated)));
        foreach (array_diff_key($shown, $generated) as $key => $value) {
            $this->assertSame($value, $saved[$key], $key);
        }
        $this->assertCount(1, $this->fedexRows());
        $this->assertNull($this->fedexRows()[0]['client_id']);
        $this->assertNull($this->fedexRows()[0]['client_secret']);
        $this->assertNull($this->fedexRows()[0]['account_number']);
        $this->assertFalse((bool) $new->fresh()->is_active);
        $this->getConfig($existing->id)->assertJsonPath('data.id', null);
    }

    public function test_default_configuration_reports_the_account_and_activation_state(): void
    {
        $this->fakeFedex();
        $saved = $this->fedexZone('US', true);
        // A row from before the global account still holding its old flag.
        DB::connection('tenant')->table('fedex_configurations')->update(['is_connected' => true]);
        $unsaved = $this->methodOf($this->newZone('DE'), 'fedex_realtime');

        // No account yet.
        $this->getConfig($unsaved->id)->assertOk()->assertJsonPath('connectedAccountAvailable', false)
            ->assertJsonPath('data.isConnected', false)->assertJsonPath('data.clientId', null);

        $this->connectAccount()->assertOk();
        $this->dashboard()->patchJson("/api/dashboard/shipping-methods/toggle-method/{$unsaved->id}", [], $this->headers())->assertOk();
        $this->getConfig($unsaved->id)->assertJsonPath('connectedAccountAvailable', true)->assertJsonPath('data.isConnected', true);
        $this->assertTrue((bool) $unsaved->fresh()->is_active);

        // Disconnected: the old flag of the other zone's row is not the account's state.
        $rows = $this->fedexRows();
        $this->dashboard()->postJson('/api/dashboard/fedex-config/disconnect-account', [], $this->headers())->assertOk();
        $this->getConfig($unsaved->id)->assertOk()->assertJsonPath('connectedAccountAvailable', false)
            ->assertJsonPath('data.isConnected', false)->assertJsonPath('data.clientId', null);
        $this->getConfig($saved->id)->assertOk()->assertJsonPath('data.isConnected', false)->assertJsonPath('data.enabledServices', ['FEDEX_GROUND']);
        $this->assertSame($rows, $this->fedexRows(), 'Zone settings are kept.');

        // The reconnect restores both zones, with or without a saved configuration.
        $this->connectAccount()->assertOk();
        $this->assertSame([$saved->id, $unsaved->id], $this->activeFedexIds());
    }

    public function test_saved_configuration_response_contract_is_unchanged(): void
    {
        $this->fakeFedex();
        $this->connectAccount()->assertOk();
        $method = $this->fedexZone('US', false, [
            'displayName' => 'FedEx US', 'dropoffType' => 'USE_SCHEDULED_PICKUP', 'packagingType' => 'FEDEX_BOX', 'packingMethod' => 'INDIVIDUAL',
            'rateType' => 'ACCOUNT', 'includePackageValue' => false, 'destinationType' => 'RESIDENTIAL', 'enabledServices' => ['FEDEX_2_DAY'],
            'handlingFeeAmount' => 5, 'handlingFeeAmountType' => 'fixed',
        ]);
        $rows = $this->fedexRows();

        $json = $this->getConfig($method->id)->assertOk()->json();

        $this->assertSame(['success', 'data', 'allServices', 'pickupTypes', 'enabledServices'], array_keys($json));
        $this->assertSame([
            'id' => 'integer', 'shippingMethodId' => 'integer', 'clientId' => 'string', 'clientSecret' => 'NULL', 'accountNumber' => 'string',
            'apiBaseUrl' => 'string', 'displayName' => 'string', 'dropoffType' => 'string', 'packagingType' => 'string', 'packingMethod' => 'string',
            'rateType' => 'string', 'includePackageValue' => 'boolean', 'destinationType' => 'string', 'isConnected' => 'boolean',
            'enabledServices' => 'array', 'createdAt' => 'string', 'updatedAt' => 'string',
            'handlingFeeAmount' => 'string', 'handlingFeeAmountType' => 'string',
        ], $this->shapeOf($json['data']));
        $this->assertSame(['FedEx US', 'USE_SCHEDULED_PICKUP', 'FEDEX_BOX', 'INDIVIDUAL', 'ACCOUNT', false, 'RESIDENTIAL', ['FEDEX_2_DAY'], '5.00', 'fixed'], array_map(
            fn ($key) => $json['data'][$key],
            ['displayName', 'dropoffType', 'packagingType', 'packingMethod', 'rateType', 'includePackageValue', 'destinationType', 'enabledServices', 'handlingFeeAmount', 'handlingFeeAmountType']
        ));
        $this->assertSame(['FEDEX_2_DAY' => 'FedEx 2 Day'], $json['enabledServices']);
        $this->assertSame($rows, $this->fedexRows(), 'Reading changes nothing.');

        // Unsaved defaults: the same data keys, and the same top level keys plus the unsaved-only ones.
        $default = $this->getConfig($this->methodOf($this->newZone('DE'), 'fedex_realtime')->id)->json();
        $this->assertSame([], array_diff(array_keys($json['data']), array_keys($default['data'])));
        $this->assertSame(array_merge(array_keys($json), ['message', 'connectedAccountAvailable']), array_keys($default));
    }

    public function test_zone_configuration_requires_a_fedex_method_of_the_store(): void
    {
        $this->fakeFedex();
        $this->connectAccount()->assertOk();
        $zoneId = $this->newZone('US');
        $fedex = $this->methodOf($zoneId, 'fedex_realtime');
        $save = fn (int $id, int $storeId = self::STORE_ID) => $this->dashboard()
            ->postJson("/api/dashboard/fedex-config/save-config/{$id}", ['enabledServices' => ['FEDEX_GROUND']], $this->headers($storeId));

        foreach (['free_shipping', 'flat_rate', 'flat_rate_weight', 'pickup_in_store'] as $type) {
            $id = $this->methodOf($zoneId, $type)->id;
            foreach ([$this->getConfig($id), $save($id)] as $response) {
                $response->assertStatus(422)->assertJsonPath('success', false)->assertJsonMissingPath('data');
                $this->assertSame($response->json('message'), $response->json('errors.methodId.0'));
            }
        }
        // The zone's own ID is the ID of another method here, not of its FedEx method.
        $this->assertNotSame($zoneId, $fedex->id);
        $this->getConfig($zoneId)->assertStatus(422);

        // Another store's method, of any type, and an unknown one: not found.
        foreach ([$fedex->id, $this->methodOf($zoneId, 'flat_rate')->id, 9999] as $id) {
            $this->getConfig($id, self::OTHER_STORE_ID)->assertNotFound()->assertExactJson(['success' => false, 'message' => 'Shipping method not found.']);
            $save($id, self::OTHER_STORE_ID)->assertNotFound();
        }
        $this->assertSame([], $this->fedexRows());

        $save($fedex->id)->assertOk();
        $this->assertCount(1, $this->fedexRows());
    }

    public function test_disabled_zones_and_zones_without_services_have_no_fedex_rates(): void
    {
        // The real rate service: any request to FedEx is recorded.
        Http::fake(['*' => Http::response(['access_token' => 'token', 'expires_in' => 3600])]);
        $this->connectAccount()->assertOk();
        $disabled = $this->fedexZone('US', false);
        $unsaved = $this->methodOf($this->newZone('DE'), 'fedex_realtime');
        $unsaved->update(['is_active' => true]);
        $noServices = $this->fedexZone('FR', true, ['enabledServices' => []]);
        Http::assertSentCount(1); // The account verification.

        foreach ([['US', 'NY', '10001'], ['DE', 'BE', '10115'], ['FR', 'IDF', '75001']] as [$country, $state, $postalCode]) {
            $this->rates(['countryCode' => $country, 'state' => $state, 'postalCode' => $postalCode])->assertStatus(422)->assertJsonMissingPath('data.rates.rates.0');
        }

        Http::assertSentCount(1);
        $this->assertSame([$unsaved->id, $noServices->id], $this->activeFedexIds());
        $this->assertFalse((bool) $disabled->fresh()->is_active);
    }

    /** @return array<string, ShippingMethod> the FedEx method of a new zone per country (zones created through the API) */
    private function fedexMethodsOfNewZones(array $countries): array
    {
        $methods = [];
        foreach ($countries as $country) {
            $methods[$country] = $this->methodOf($this->newZone($country), 'fedex_realtime');
        }

        return $methods;
    }

    public function test_multi_zone_lifecycle_connect_disconnect_and_reconnect_from_any_zone(): void
    {
        $this->fakeFedex();
        $credentials = ['clientId' => 'cid-1', 'clientSecret' => 'secret-1', 'accountNumber' => '111'];
        $fedexApi = fn (string $action, ShippingMethod $method, array $body = []) => $this->dashboard()
            ->postJson("/api/dashboard/fedex-config/{$action}/{$method->id}", $body, $this->headers())->assertOk();
        $toggle = fn (ShippingMethod $method) => $this->dashboard()->patchJson("/api/dashboard/shipping-methods/toggle-method/{$method->id}", [], $this->headers())->assertOk();
        $address = ['US' => ['NY', '10001'], 'GB' => ['ENG', 'SW1A 1AA'], 'CA' => ['ON', 'M5V 2T6'], 'AU' => ['NSW', '2000'], 'DE' => ['BE', '10115']];
        $quotes = function (string $country) use ($address) {
            $this->quotedConfigs = [];
            $response = $this->rates(['countryCode' => $country, 'state' => $address[$country][0], 'postalCode' => $address[$country][1]]);

            return $response->status() === 200 ? array_column($this->quotedConfigs, 'methodId') : [];
        };

        // Four zones, each with its own FedEx method ID; AU never saves settings.
        $m = $this->fedexMethodsOfNewZones(['US', 'GB', 'CA', 'AU']);
        $this->assertCount(4, array_unique(array_map(fn ($method) => $method->id, $m)));
        $connectedEverywhere = function (bool $expected) use (&$m) {
            foreach ($m as $country => $method) {
                $this->getConfig($method->id)->assertOk()->assertJsonPath('data.isConnected', $expected)
                    ->assertJsonPath('data.accountNumber', $expected ? '111' : null)->assertJsonPath('data.shippingMethodId', $method->id);
            }
        };

        // Connected from the GB zone: one account, connected for every zone, none enabled.
        $fedexApi('save-config', $m['GB'], $credentials + ['enabledServices' => ['INTERNATIONAL_PRIORITY'], 'rateType' => 'ACCOUNT']);
        $connectedEverywhere(true);
        $this->assertSame([], $this->activeFedexIds());
        $fedexApi('save-config', $m['US'], ['enabledServices' => ['FEDEX_GROUND'], 'packagingType' => 'FEDEX_BOX']);
        $fedexApi('save-config', $m['CA'], ['enabledServices' => ['FEDEX_2_DAY'], 'destinationType' => 'RESIDENTIAL']);
        $this->assertSame(1, DB::connection('tenant')->table('fedex_accounts')->count());

        // Changing the US zone changes neither the other zones nor the account.
        $othersOf = fn () => array_values(array_filter($this->fedexRows(), fn ($row) => (int) $row['shipping_method_id'] !== $m['US']->id));
        [$others, $account] = [$othersOf(), (array) $this->account()];
        $fedexApi('save-config', $m['US'], ['packagingType' => 'FEDEX_PAK', 'displayName' => 'FedEx US']);
        $this->assertSame($others, $othersOf());
        $this->assertSame($account, (array) $this->account());

        // US and GB enabled; CA and AU stay disabled.
        $toggle($m['US']);
        $toggle($m['GB']);
        $settings = $this->fedexRows();
        $this->assertSame([$m['US']->id], $quotes('US'));
        $this->assertSame([], $quotes('CA'));

        for ($cycle = 1; $cycle <= 2; $cycle++) {
            // Disconnected from the CA zone (itself disabled): the whole store is disconnected.
            $fedexApi('disconnect', $m['CA']);
            $connectedEverywhere(false);
            $this->assertSame([], $this->activeFedexIds());
            $this->assertNotNull($this->account()->disconnected_at);
            $this->assertSame(['methodIds' => [$m['US']->id, $m['GB']->id]], json_decode($this->account()->activation_snapshot, true));
            $this->assertNotNull($this->account()->snapshot_fingerprint);
            foreach (['US', 'GB', 'CA', 'AU'] as $country) {
                $this->assertSame([], $quotes($country), "{$country} gives no FedEx rate while disconnected.");
            }
            $this->assertSame($settings, $this->fedexRows(), 'Every zone keeps its settings.');

            // Disconnecting again, from another zone, changes nothing.
            $fedexApi('disconnect', $m['US']);
            $this->assertSame(['methodIds' => [$m['US']->id, $m['GB']->id]], json_decode($this->account()->activation_snapshot, true));
            if ($cycle === 1) {
                $m += $this->fedexMethodsOfNewZones(['DE']); // Created while disconnected.
            }

            // Reconnected with the same account: exactly US and GB are enabled again (not CA, AU or the new DE).
            $this->dashboard()->postJson('/api/dashboard/fedex-config/connect-account', $credentials, $this->headers())->assertOk();
            $connectedEverywhere(true);
            $this->assertSame([$m['US']->id, $m['GB']->id], $this->activeFedexIds());
            $this->assertNull($this->account()->activation_snapshot);
            $this->assertNull($this->account()->snapshot_fingerprint);
            $this->assertNull($this->account()->disconnected_at);
            $this->assertNotNull($this->account()->connected_at);
            $this->assertSame($settings, $this->fedexRows());
            $this->assertSame([$m['US']->id], $quotes('US'));
            $this->assertSame([$m['GB']->id], $quotes('GB'));
            $this->assertSame([], $quotes('DE'));

            // Connecting again enables nothing more.
            $this->connectAccount($credentials)->assertOk();
            $this->assertSame([$m['US']->id, $m['GB']->id], $this->activeFedexIds());
        }

        // Reconnected through another zone's save-config: GB restores US too.
        $fedexApi('disconnect', $m['US']);
        $fedexApi('save-config', $m['GB'], $credentials);
        $this->assertSame([$m['US']->id, $m['GB']->id], $this->activeFedexIds());

        // A different account restores no zone.
        $fedexApi('disconnect', $m['GB']);
        $fedexApi('save-config', $m['US'], ['clientId' => 'cid-2', 'clientSecret' => 'secret-2', 'accountNumber' => '222']);
        $this->assertSame([], $this->activeFedexIds());
        $this->assertNull($this->account()->activation_snapshot);
        $this->assertSame(1, DB::connection('tenant')->table('fedex_accounts')->count());
        $this->assertSame(0, DB::connection('tenant')->table('fedex_configurations')
            ->where(fn ($query) => $query->whereNotNull('client_id')->orWhereNotNull('client_secret')->orWhereNotNull('account_number'))->count());
    }

    public function test_the_account_connected_in_one_zone_serves_the_form_of_every_zone(): void
    {
        $this->fakeFedex();
        $m = new \ArrayObject($this->fedexMethodsOfNewZones(['US', 'GB', 'CA']));
        $load = fn (string $zone) => $this->getConfig($m[$zone]->id)->assertOk()->json('data');
        // The dashboard form: everything loaded is sent back with the changes.
        $submit = fn (string $zone, array $changes = []) => $this->dashboard()->postJson(
            "/api/dashboard/fedex-config/save-config/{$m[$zone]->id}", array_merge($load($zone), $changes), $this->headers());
        $shared = fn (array $data) => \Illuminate\Support\Arr::only($data, ['clientId', 'clientSecret', 'accountNumber', 'apiBaseUrl', 'isConnected']);

        // Before any connection (the empty account every migrated store has)
        // the settings can be saved; nothing is connected by it.
        app(\App\Services\FedEx\FedexAccountService::class)->ensureAccount(self::STORE_ID);
        $submit('CA', ['packagingType' => 'FEDEX_TUBE'])->assertOk()->assertJsonPath('data.isConnected', false);
        $this->assertFalse((bool) $this->account()->is_connected);

        // Connected in the US zone with the credentials only.
        $this->dashboard()->postJson("/api/dashboard/fedex-config/save-config/{$m['US']->id}",
            ['clientId' => 'cid-1', 'clientSecret' => 'secret-1', 'accountNumber' => '111'], $this->headers())->assertOk();
        $m['DE'] = $this->fedexMethodsOfNewZones(['DE'])['DE']; // A zone created afterwards.

        // Every zone, saved or not, old or new, shows the same connected account.
        foreach (array_keys($m->getArrayCopy()) as $zone) {
            $this->assertEquals(['clientId' => 'cid-1', 'clientSecret' => null, 'accountNumber' => '111',
                'apiBaseUrl' => 'https://apis-sandbox.fedex.com', 'isConnected' => true], $shared($load($zone)), $zone);
        }
        $this->assertSame('FEDEX_TUBE', $load('CA')['packagingType']);
        $this->assertSame([], $load('DE')['enabledServices']);
        $this->assertSame([], $this->activeFedexIds());

        // Each zone saves its own settings from its form, without entering
        // credentials or verifying again; the account is not touched.
        $this->fedexConnects = false;
        $account = (array) $this->account();
        $submit('US')->assertOk(); // enabledServices is still null here.
        $submit('US', ['enabledServices' => ['FEDEX_GROUND'], 'handlingFeeAmount' => 5, 'handlingFeeAmountType' => 'fixed'])->assertOk();
        $before = [$load('US'), $load('CA'), $load('DE')];
        $submit('GB', ['displayName' => 'FedEx UK', 'rateType' => 'ACCOUNT', 'enabledServices' => ['INTERNATIONAL_PRIORITY'],
            'handlingFeeAmount' => 10, 'handlingFeeAmountType' => 'percentage'])->assertOk()->assertJsonPath('data.isConnected', true);
        $this->assertSame($before, [$load('US'), $load('CA'), $load('DE')]);
        $this->assertSame(['FedEx UK', 'ACCOUNT', ['INTERNATIONAL_PRIORITY'], '10.00', 'percentage'], array_map(fn ($key) => $load('GB')[$key],
            ['displayName', 'rateType', 'enabledServices', 'handlingFeeAmount', 'handlingFeeAmountType']));
        $this->assertSame($account, (array) $this->account());
        $this->assertSame([], $this->activeFedexIds());

        // Disconnected: every form still loads and saves; the account stays disconnected.
        $this->dashboard()->postJson("/api/dashboard/fedex-config/disconnect/{$m['DE']->id}", [], $this->headers())->assertOk();
        foreach (array_keys($m->getArrayCopy()) as $zone) {
            $this->assertFalse($load($zone)['isConnected']);
            $submit($zone, ['apiBaseUrl' => 'https://apis-sandbox.fedex.com'])->assertOk()->assertJsonPath('data.isConnected', false);
        }
        $this->assertFalse((bool) $this->account()->is_connected);
        $this->assertNull($this->account()->client_id);

        $this->assertSame(1, DB::connection('tenant')->table('fedex_accounts')->count());
        foreach ($this->fedexRows() as $row) {
            $this->assertSame([null, null, null], [$row['client_id'], $row['client_secret'], $row['account_number']]);
        }
    }

    public function test_a_repeated_disconnect_keeps_a_zone_enabled_while_disconnected(): void
    {
        $this->fakeFedex();
        $this->connectAccount()->assertOk();
        $us = $this->fedexZone('US', true);
        $gb = $this->fedexZone('GB', true);
        $ca = $this->fedexZone('CA', false);
        $disconnect = fn () => $this->dashboard()->postJson('/api/dashboard/fedex-config/disconnect-account', [], $this->headers())->assertOk();
        $toggle = fn ($method) => $this->dashboard()->patchJson("/api/dashboard/shipping-methods/toggle-method/{$method->id}", [], $this->headers())->assertOk();
        $disconnect();

        // While disconnected: CA is enabled; US is enabled, then disabled.
        $toggle($ca);
        $toggle($us);
        $toggle($us);
        $disconnect();
        $disconnect();

        // Both choices survive the repeated disconnects.
        $this->connectAccount()->assertOk();
        $this->assertSame([$gb->id, $ca->id], $this->activeFedexIds());
    }

    public function test_a_store_without_an_account_row_is_disconnected_for_every_zone(): void
    {
        $this->fakeFedex();
        $methods = [];
        foreach (['US', 'GB'] as $country) {
            $methods[$country] = $this->flat($this->zone(['name' => $country, 'zone_type' => 'country', 'countries' => [$country]]), 'FedEx', 0, ['method_type' => 'fedex_realtime']);
            FedexConfiguration::create(['shipping_method_id' => $methods[$country]->id, 'client_id' => 'old', 'client_secret' => 'old-secret',
                'account_number' => '000', 'enabled_services' => ['FEDEX_GROUND'], 'is_connected' => true]);
        }
        $this->assertNull($this->account());

        $this->dashboard()->postJson("/api/dashboard/fedex-config/disconnect/{$methods['US']->id}", [], $this->headers())
            ->assertOk()->assertExactJson(['success' => true, 'message' => 'FedEx disconnected successfully.']);

        $this->assertSame([], $this->activeFedexIds());
        foreach ($methods as $method) {
            $this->getConfig($method->id)->assertJsonPath('data.isConnected', false)->assertJsonPath('data.clientId', null)
                ->assertJsonPath('data.enabledServices', ['FEDEX_GROUND']);
        }
        $this->rates(['countryCode' => 'GB', 'state' => 'ENG', 'postalCode' => 'SW1A 1AA'])->assertStatus(422);
        $this->assertSame([], $this->quotedConfigs);

        $this->connectAccount()->assertOk();
        $this->assertSame([$methods['US']->id, $methods['GB']->id], $this->activeFedexIds());
    }

    public function test_zone_activation_is_per_zone_and_new_zones_start_disabled(): void
    {
        $this->fakeFedex();
        $this->connectAccount()->assertOk();
        $us = $this->fedexZone('US', true);
        $gb = $this->fedexZone('GB', true);

        // Disabling one zone's FedEx leaves the other zone enabled.
        $this->dashboard()->patchJson("/api/dashboard/shipping-methods/toggle-method/{$gb->id}", [], $this->headers())
            ->assertOk()->assertJsonPath('data.isActive', false);
        $this->assertSame([$us->id], $this->activeFedexIds());

        // A zone created while the account is connected has FedEx disabled,
        // and connecting again does not enable it.
        $newZoneId = $this->newZone('DE');
        $this->assertFalse((bool) $this->methodOf($newZoneId, 'fedex_realtime')->is_active);
        $this->connectAccount([])->assertOk();
        $this->assertSame([$us->id], $this->activeFedexIds());
    }

    public function test_global_disconnect_saves_activations_and_reconnect_restores_only_them(): void
    {
        $this->fakeFedex();
        $this->connectAccount()->assertOk();
        $us = $this->fedexZone('US', true, ['enabledServices' => ['FEDEX_2_DAY'], 'dropoffType' => 'REGULAR_PICKUP']);
        $gb = $this->fedexZone('GB', true);
        $ca = $this->fedexZone('CA', false);
        $settingsBefore = $this->fedexRows();

        // Disconnect (existing per-method endpoint): every zone's FedEx is
        // disabled and every stored credential is cleared.
        $this->dashboard()->postJson("/api/dashboard/fedex-config/disconnect/{$gb->id}", [], $this->headers())
            ->assertOk()->assertExactJson(['success' => true, 'message' => 'FedEx disconnected successfully.']);
        $this->assertSame([], $this->activeFedexIds());
        $account = $this->account();
        $this->assertFalse((bool) $account->is_connected);
        foreach (['client_id', 'client_secret', 'account_number', 'api_base_url', 'ws_key', 'ws_password', 'meter_number'] as $column) {
            $this->assertNull($account->{$column}, "{$column} is cleared.");
        }
        $this->assertSame(['methodIds' => [$us->id, $gb->id]], json_decode($account->activation_snapshot, true));
        // Zone settings are untouched; the account row is kept.
        $this->assertSame($settingsBefore, $this->fedexRows());
        $this->assertSame(1, DB::connection('tenant')->table('fedex_accounts')->where('store_id', self::STORE_ID)->count());

        // isConnected false everywhere; no credentials or snapshot returned.
        $config = $this->dashboard()->getJson("/api/dashboard/fedex-config/get-config/{$us->id}", $this->headers())->assertOk()
            ->assertJsonPath('data.isConnected', false)->assertJsonPath('data.clientId', null)->assertJsonPath('data.clientSecret', null)
            ->assertJsonPath('data.enabledServices', ['FEDEX_2_DAY']);
        $this->assertStringNotContainsStringIgnoringCase('snapshot', $config->getContent());
        $this->assertStringNotContainsStringIgnoringCase('snapshot', $this->dashboard()->getJson('/api/dashboard/shipping-zones/get-zones', $this->headers())->getContent());

        // No FedEx quote from any zone while disconnected, even a zone enabled again.
        DB::connection('tenant')->table('shipping_methods')->where('id', $us->id)->update(['is_active' => true]);
        $this->rates(['countryCode' => 'US', 'state' => 'NY', 'postalCode' => '10001'])->assertStatus(422)->assertJsonPath('errorCode', 'NO_ELIGIBLE_RATES');
        $this->assertSame([], $this->quotedConfigs);
        DB::connection('tenant')->table('shipping_methods')->where('id', $us->id)->update(['is_active' => false]);

        // A zone created while disconnected; a repeated disconnect keeps the snapshot.
        $newZoneId = $this->newZone('DE');
        $this->dashboard()->postJson('/api/dashboard/fedex-config/disconnect-account', [], $this->headers())->assertOk()
            ->assertJsonPath('data.isConnected', false)->assertJsonPath('data.hasCredentials', false);
        $this->assertSame(['methodIds' => [$us->id, $gb->id]], json_decode($this->account()->activation_snapshot, true));

        // Nothing to verify without fresh credentials.
        $this->dashboard()->postJson("/api/dashboard/fedex-config/test-connection/{$us->id}", [], $this->headers())
            ->assertOk()->assertJsonPath('success', false);

        // A failed reconnect with fresh credentials restores nothing and saves nothing.
        $this->fedexConnects = false;
        $this->connectAccount()->assertStatus(422)->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Failed to connect. Please verify your credentials.');
        $this->assertSame([], $this->activeFedexIds());
        $this->assertFalse((bool) $this->account()->is_connected);
        $this->assertNull($this->account()->client_id);
        $this->assertNotNull($this->account()->activation_snapshot);

        // A verified reconnect (save-config of any zone) restores exactly the zones enabled before.
        $this->fedexConnects = true;
        $this->dashboard()->postJson("/api/dashboard/fedex-config/save-config/{$ca->id}", ['clientId' => 'cid-1', 'clientSecret' => 'secret-1', 'accountNumber' => '111'], $this->headers())
            ->assertOk()->assertJsonPath('data.isConnected', true)->assertJsonPath('data.clientSecret', null);
        $this->assertSame([$us->id, $gb->id], $this->activeFedexIds());
        $this->assertFalse((bool) $ca->fresh()->is_active);
        $this->assertFalse((bool) $this->methodOf($newZoneId, 'fedex_realtime')->is_active);
        $this->assertTrue((bool) $this->account()->is_connected);
        $this->assertNull($this->account()->activation_snapshot);
        $this->dashboard()->getJson("/api/dashboard/fedex-config/get-config/{$us->id}", $this->headers())->assertJsonPath('data.isConnected', true);

        // test-connection verifies the stored credentials.
        $this->dashboard()->postJson("/api/dashboard/fedex-config/test-connection/{$ca->id}", [], $this->headers())
            ->assertOk()->assertExactJson(['success' => true, 'message' => 'Successfully connected to FedEx API.']);

        // Rates again, only from the restored zones.
        $this->rates(['countryCode' => 'US', 'state' => 'NY', 'postalCode' => '10001'])->assertOk();
        $this->rates(['countryCode' => 'CA', 'state' => 'ON', 'postalCode' => 'M5V 2T6'])->assertStatus(422);
        $this->assertSame([$us->id], array_column($this->quotedConfigs, 'methodId'));

        // A repeated reconnect enables nothing more.
        $this->dashboard()->patchJson("/api/dashboard/shipping-methods/toggle-method/{$gb->id}", [], $this->headers())->assertOk();
        $this->connectAccount()->assertOk();
        $this->assertSame([$us->id], $this->activeFedexIds());
    }

    public function test_changes_made_while_disconnected_are_kept_on_reconnect(): void
    {
        $this->fakeFedex();
        $this->connectAccount()->assertOk();
        $us = $this->fedexZone('US', true);
        $gb = $this->fedexZone('GB', true);
        $ca = $this->fedexZone('CA', false);
        $this->dashboard()->postJson('/api/dashboard/fedex-config/disconnect-account', [], $this->headers())->assertOk();

        // While disconnected the administrator enables CA, and enables then disables US.
        $toggle = fn ($id) => $this->dashboard()->patchJson("/api/dashboard/shipping-methods/toggle-method/{$id}", [], $this->headers())->assertOk();
        $toggle($ca->id);
        $toggle($us->id);
        $toggle($us->id);
        $this->assertSame(['methodIds' => [$gb->id]], json_decode($this->account()->activation_snapshot, true));

        $this->connectAccount()->assertOk();
        // Their choices stand: CA on, US off; GB restored from the snapshot.
        $this->assertSame([$gb->id, $ca->id], $this->activeFedexIds());
    }

    public function test_a_replaced_account_does_not_inherit_the_previous_activations(): void
    {
        $this->fakeFedex();
        $this->connectAccount()->assertOk();
        $us = $this->fedexZone('US', true);
        $this->dashboard()->postJson('/api/dashboard/fedex-config/disconnect-account', [], $this->headers())->assertOk();

        // A different FedEx account is connected.
        $this->connectAccount(['clientId' => 'cid-2', 'clientSecret' => 'secret-2', 'accountNumber' => '999'])->assertOk()
            ->assertJsonPath('data.accountNumber', '999');

        $this->assertSame([], $this->activeFedexIds());
        $this->assertNull($this->account()->activation_snapshot);
        $this->assertTrue((bool) $this->account()->is_connected);
        $this->assertFalse((bool) $us->fresh()->is_active);

        // The same account with a new secret is not a replacement.
        $this->dashboard()->patchJson("/api/dashboard/shipping-methods/toggle-method/{$us->id}", [], $this->headers())->assertOk();
        $this->dashboard()->postJson('/api/dashboard/fedex-config/disconnect-account', [], $this->headers())->assertOk();
        $this->connectAccount(['clientId' => 'cid-2', 'clientSecret' => 'secret-3', 'accountNumber' => '999'])->assertOk();
        $this->assertSame([$us->id], $this->activeFedexIds());
    }

    public function test_reconnect_and_disconnect_are_all_or_nothing(): void
    {
        $this->fakeFedex();
        $this->connectAccount()->assertOk();
        $us = $this->fedexZone('US', true);

        // Disconnect fails while disabling the methods: nothing is changed.
        $failing = true;
        DB::connection('tenant')->listen(function ($query) use (&$failing) {
            if ($failing && str_starts_with(strtolower($query->sql), 'update "shipping_methods"')) {
                $failing = false;
                throw new \RuntimeException('Simulated failure.');
            }
        });
        try {
            app(\App\Services\FedEx\FedexAccountService::class)->disconnect(self::STORE_ID);
            $this->fail('The simulated failure was not raised.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Simulated failure.', $e->getMessage());
        }
        $this->assertTrue((bool) $this->account()->is_connected);
        $this->assertSame('cid-1', $this->account()->client_id);
        $this->assertNull($this->account()->activation_snapshot);
        $this->assertSame([$us->id], $this->activeFedexIds());

        // The stored account changes while FedEx verifies: not connected, nothing saved or restored.
        $this->dashboard()->postJson('/api/dashboard/fedex-config/disconnect-account', [], $this->headers())->assertOk();
        $this->duringVerification = function () {
            $this->duringVerification = null;
            DB::connection('tenant')->table('fedex_accounts')->where('store_id', self::STORE_ID)->update(['account_number' => '777']);
        };
        $this->connectAccount()->assertStatus(422)->assertJsonPath('success', false);
        $this->assertFalse((bool) $this->account()->is_connected);
        $this->assertNull($this->account()->client_id);
        $this->assertSame([], $this->activeFedexIds());
        $this->assertNotNull($this->account()->activation_snapshot);
    }

    public function test_a_verified_account_replaces_the_zones_own_credentials(): void
    {
        $this->fakeFedex();
        // A zone configured before the global account (its own credential copy).
        $zone = $this->zone(['name' => 'Legacy', 'zone_type' => 'country', 'countries' => ['US']]);
        $method = $this->flat($zone, 'FedEx', 0, ['method_type' => 'fedex_realtime']);
        FedexConfiguration::create([
            'shipping_method_id' => $method->id, 'client_id' => 'old', 'client_secret' => 'old-secret',
            'account_number' => '000', 'enabled_services' => ['FEDEX_GROUND'], 'is_connected' => true,
        ]);
        $this->assertSame('old', FedexConfiguration::where('shipping_method_id', $method->id)->first()->client_id);

        $this->connectAccount()->assertOk();

        $row = DB::connection('tenant')->table('fedex_configurations')->where('shipping_method_id', $method->id)->first();
        $this->assertNull($row->client_id);
        $this->assertNull($row->client_secret);
        $this->assertSame('["FEDEX_GROUND"]', $row->enabled_services);
        $this->rates(['countryCode' => 'US', 'state' => 'NY', 'postalCode' => '10001'])->assertOk();
        $this->assertSame('cid-1', $this->quotedConfigs[0]['clientId']);
    }

    public function test_fedex_accounts_and_activations_are_isolated_per_store(): void
    {
        $this->fakeFedex();
        $this->connectAccount()->assertOk();
        $mine = $this->fedexZone('US', true);
        $theirs = $this->fedexZone('US', true, [], self::OTHER_STORE_ID);

        // The other store has no account and sees none.
        $this->dashboard()->getJson('/api/dashboard/fedex-config/get-account', $this->headers(self::OTHER_STORE_ID))
            ->assertOk()->assertJsonPath('data', null);
        $this->dashboard()->getJson("/api/dashboard/fedex-config/get-config/{$mine->id}", $this->headers(self::OTHER_STORE_ID))->assertNotFound();
        $other = $this->dashboard()->getJson("/api/dashboard/fedex-config/get-config/{$theirs->id}", $this->headers(self::OTHER_STORE_ID))->assertOk()->json('data');
        $this->assertNull($other['clientId']);

        // The other store connects its own account.
        $this->connectAccount(['clientId' => 'other', 'clientSecret' => 'x', 'accountNumber' => '555'], self::OTHER_STORE_ID)->assertOk();
        $this->assertSame('555', FedexConfiguration::where('shipping_method_id', $theirs->id)->first()->account_number);
        $this->assertSame('111', FedexConfiguration::where('shipping_method_id', $mine->id)->first()->account_number);

        // Disconnecting this store clears only its credentials and disables only its FedEx.
        $this->dashboard()->postJson('/api/dashboard/fedex-config/disconnect-account', [], $this->headers())->assertOk();
        $this->assertSame([], $this->activeFedexIds());
        $this->assertNull($this->account()->client_id);
        $this->assertSame([$theirs->id], $this->activeFedexIds(self::OTHER_STORE_ID));
        $theirAccount = $this->account(self::OTHER_STORE_ID);
        $this->assertTrue((bool) $theirAccount->is_connected);
        $this->assertSame('other', $theirAccount->client_id);
        $this->assertSame('555', FedexConfiguration::where('shipping_method_id', $theirs->id)->first()->account_number);
        $this->assertNull($theirAccount->activation_snapshot);
        $this->assertSame(['methodIds' => [$mine->id]], json_decode($this->account()->activation_snapshot, true));

        // Accounts, secrets and activation snapshots live only in the tenant database.
        $this->assertSame('tenant', (new \App\Models\FedexAccount())->getConnectionName());
        $this->assertSame('tenant', (new \App\Models\ShippingSetting())->getConnectionName());
        foreach (['fedex_accounts', 'shipping_settings', 'fedex_configurations'] as $table) {
            $this->assertFalse(Schema::connection('central')->hasTable($table), "{$table} must not exist in the central database.");
        }
    }

    public function test_migration_removes_zone_credentials_and_creates_a_disconnected_account_per_store(): void
    {
        $this->fakeFedex();
        // Before the migration: zones with their own credentials (different
        // accounts too), active or not, each with its own settings.
        $a = $this->flat($this->zone(['name' => 'A', 'countries' => ['US']]), 'FedEx', 0, ['method_type' => 'fedex_realtime']);
        $b = $this->flat($this->zone(['name' => 'B', 'countries' => ['GB']]), 'FedEx', 0, ['method_type' => 'fedex_realtime', 'is_active' => false]);
        $x = $this->flat($this->zone(['name' => 'X', 'countries' => ['US']], self::OTHER_STORE_ID), 'FedEx', 0, ['method_type' => 'fedex_realtime']);
        $settings = [
            $a->id => ['client_id' => 'one', 'client_secret' => 's1', 'account_number' => '1', 'display_name' => 'FedEx A', 'dropoff_type' => 'REGULAR_PICKUP',
                'packaging_type' => 'FEDEX_BOX', 'packing_method' => 'INDIVIDUAL', 'rate_type' => 'ACCOUNT', 'include_package_value' => false,
                'destination_type' => 'RESIDENTIAL', 'enabled_services' => ['FEDEX_2_DAY']],
            $b->id => ['client_id' => 'two', 'client_secret' => 's2', 'account_number' => '2', 'enabled_services' => ['INTERNATIONAL_PRIORITY']],
            $x->id => ['client_id' => 'three', 'client_secret' => 's3', 'account_number' => '3', 'enabled_services' => ['FEDEX_GROUND']],
        ];
        foreach ($settings as $methodId => $values) {
            FedexConfiguration::create(['shipping_method_id' => $methodId, 'is_connected' => true] + $values);
        }
        $settingColumns = ['display_name', 'dropoff_type', 'packaging_type', 'packing_method', 'rate_type', 'include_package_value', 'destination_type', 'enabled_services', 'is_connected'];
        $settingsOf = fn () => DB::connection('tenant')->table('fedex_configurations')->orderBy('id')->get($settingColumns)->map(fn ($r) => (array) $r)->all();
        $settingsBefore = $settingsOf();
        $activeBefore = ShippingMethod::orderBy('id')->pluck('is_active', 'id')->all();

        $migration = require database_path('migrations/tenant/2026_12_12_000002_create_fedex_accounts_table.php');
        $migration->up();
        app()->forgetScopedInstances();

        // One empty, disconnected account per store; no zone credentials left.
        $accounts = DB::connection('tenant')->table('fedex_accounts')->orderBy('store_id')->get();
        $this->assertSame([self::STORE_ID, self::OTHER_STORE_ID], $accounts->pluck('store_id')->map(fn ($id) => (int) $id)->all());
        foreach ($accounts as $account) {
            $this->assertFalse((bool) $account->is_connected);
            $this->assertNull($account->client_id);
            $this->assertNull($account->client_secret);
            $this->assertNull($account->activation_snapshot);
        }
        $this->assertSame(0, DB::connection('tenant')->table('fedex_configurations')
            ->where(fn ($q) => $q->whereNotNull('client_id')->orWhereNotNull('client_secret')->orWhereNotNull('account_number'))->count());
        // Zone settings and is_active are unchanged.
        $this->assertSame($settingsBefore, $settingsOf());
        $this->assertSame($activeBefore, ShippingMethod::orderBy('id')->pluck('is_active', 'id')->all());

        // The API reports every zone as not connected; no FedEx rate is requested.
        $this->dashboard()->getJson("/api/dashboard/fedex-config/get-config/{$a->id}", $this->headers())->assertOk()
            ->assertJsonPath('data.isConnected', false)->assertJsonPath('data.clientId', null)
            ->assertJsonPath('data.packagingType', 'FEDEX_BOX')->assertJsonPath('data.enabledServices', ['FEDEX_2_DAY']);
        $this->rates(['countryCode' => 'US', 'state' => 'NY', 'postalCode' => '10001'])->assertStatus(422)->assertJsonPath('errorCode', 'NO_ELIGIBLE_RATES');
        $this->rates(['countryCode' => 'US', 'state' => 'NY', 'postalCode' => '10001'], self::OTHER_STORE_ID)->assertStatus(422);
        $this->assertSame([], $this->quotedConfigs);

        // Disconnecting the never-connected account disables its FedEx zones
        // and records them; it had no credentials, so any verified account restores them.
        $this->dashboard()->postJson('/api/dashboard/fedex-config/disconnect-account', [], $this->headers())->assertOk()
            ->assertJsonPath('data.isConnected', false);
        $this->assertSame([], $this->activeFedexIds());
        $this->assertSame(['methodIds' => [$a->id]], json_decode($this->account()->activation_snapshot, true));

        // New credentials, verified: the zones that were enabled quote again.
        $this->connectAccount()->assertOk()->assertJsonPath('data.isConnected', true);
        $this->rates(['countryCode' => 'US', 'state' => 'NY', 'postalCode' => '10001'])->assertOk();
        $this->assertSame([['methodId' => $a->id, 'clientId' => 'cid-1', 'accountNumber' => '111', 'services' => ['FEDEX_2_DAY'], 'packagingType' => 'FEDEX_BOX']], $this->quotedConfigs);
        $this->assertFalse((bool) $b->fresh()->is_active);

        // Running it again changes nothing: the configured account is kept.
        $migration->up();
        $this->assertSame(['accountsCreated' => 0, 'zoneCredentialsCleared' => 0], app(\App\Services\FedEx\FedexAccountMigrator::class)->migrate());
        $this->assertSame(2, DB::connection('tenant')->table('fedex_accounts')->count());
        $this->assertTrue((bool) $this->account()->is_connected);
        $this->assertSame('cid-1', $this->account()->client_id);
        $this->assertFalse(Schema::connection('central')->hasTable('fedex_accounts'));
    }

    public function test_saving_credentials_connects_only_after_fedex_verifies_them(): void
    {
        $this->fakeFedex();
        $method = $this->flat($this->zone(['name' => 'US', 'zone_type' => 'country', 'countries' => ['US']]), 'FedEx', 0, ['method_type' => 'fedex_realtime']);
        $save = fn (array $body) => $this->dashboard()->postJson("/api/dashboard/fedex-config/save-config/{$method->id}", $body, $this->headers());
        $settings = ['displayName' => 'FedEx US', 'packagingType' => 'FEDEX_BOX', 'enabledServices' => ['FEDEX_GROUND']];

        // Rejected credentials: 422, nothing saved, not connected.
        $this->fedexConnects = false;
        $save($settings + ['clientId' => 'bad', 'clientSecret' => 'bad', 'accountNumber' => '1'])->assertStatus(422)
            ->assertJsonPath('success', false)->assertJsonPath('errors.credentials.0', 'Failed to connect. Please verify your credentials.');
        $this->assertNull($this->account());
        $this->assertNull(FedexConfiguration::where('shipping_method_id', $method->id)->first());

        // Incomplete credentials are never verified or connected.
        $this->fedexConnects = true;
        $save(['clientId' => 'cid-1'])->assertStatus(422)->assertJsonPath('success', false);
        $this->assertNull($this->account());

        // Valid credentials: verified, saved on the store account, connected.
        $saved = $save($settings + ['clientId' => 'cid-1', 'clientSecret' => 'secret-1', 'accountNumber' => '111', 'apiBaseUrl' => 'https://apis-sandbox.fedex.com'])
            ->assertOk()->assertJsonPath('message', 'FedEx configuration saved successfully.')
            ->assertJsonPath('data.isConnected', true)->assertJsonPath('data.clientId', 'cid-1')
            ->assertJsonPath('data.clientSecret', null)->assertJsonPath('data.packagingType', 'FEDEX_BOX');
        $this->assertStringNotContainsString('secret-1', $saved->getContent());
        $account = $this->account();
        $this->assertSame(1, (int) $account->is_connected);
        $this->assertSame('cid-1', $account->client_id);
        $this->assertNotSame('secret-1', $account->client_secret);
        $this->assertSame('secret-1', \App\Models\FedexAccount::where('store_id', self::STORE_ID)->first()->client_secret);
        $row = DB::connection('tenant')->table('fedex_configurations')->where('shipping_method_id', $method->id)->first();
        $this->assertNull($row->client_id);
        $this->assertSame('FedEx US', $row->display_name);
        $this->assertStringNotContainsString('secret-1', $this->dashboard()->getJson('/api/dashboard/shipping-zones/get-zones', $this->headers())->getContent());
        $this->assertStringNotContainsString('secret-1', $this->dashboard()->getJson("/api/dashboard/fedex-config/get-config/{$method->id}", $this->headers())->getContent());
        $this->rates(['countryCode' => 'US', 'state' => 'NY', 'postalCode' => '10001'])->assertOk();

        // Settings saved again with the same credentials (or a blank secret, as
        // a form sends it back) need no new verification.
        $this->fedexConnects = false;
        $save($settings + ['clientId' => 'cid-1', 'clientSecret' => '', 'accountNumber' => '111', 'rateType' => 'ACCOUNT'])
            ->assertOk()->assertJsonPath('data.isConnected', true)->assertJsonPath('data.rateType', 'ACCOUNT');

        // Changed credentials that FedEx rejects: 422; the verified account stays as it was.
        $save(['accountNumber' => '222'])->assertStatus(422);
        $this->assertSame('111', $this->account()->account_number);
        $this->assertSame(1, (int) $this->account()->is_connected);
        $this->assertSame('ACCOUNT', DB::connection('tenant')->table('fedex_configurations')->where('shipping_method_id', $method->id)->value('rate_type'));

        // Changed credentials that FedEx accepts replace them.
        $this->fedexConnects = true;
        $save(['accountNumber' => '222'])->assertOk()->assertJsonPath('data.accountNumber', '222')->assertJsonPath('data.isConnected', true);
    }

    public function test_fedex_authentication_through_the_auth_service_valid_invalid_and_timeout(): void
    {
        // The real FedExAuthService / FedExRateService::testConnection, with the
        // FedEx OAuth endpoint faked (no network).
        $method = $this->flat($this->zone(['name' => 'US', 'zone_type' => 'country', 'countries' => ['US']]), 'FedEx', 0, ['method_type' => 'fedex_realtime']);
        $connect = fn (string $secret) => $this->connectAccount(['clientId' => 'cid-1', 'clientSecret' => $secret, 'accountNumber' => '111']);
        \Illuminate\Support\Facades\Cache::flush();
        $mode = 'timeout';
        Http::fake(['*/oauth/token' => function () use (&$mode) {
            return match ($mode) {
                'timeout' => throw new \Illuminate\Http\Client\ConnectionException('cURL error 28: Operation timed out'),
                'rejected' => Http::response(['errors' => [['code' => 'NOT.AUTHORIZED.ERROR']]], 401),
                default => Http::response(['access_token' => 'token-1', 'expires_in' => 3600]),
            };
        }]);

        // Timeout: never connected.
        $connect('slow')->assertStatus(422)->assertJsonPath('data', null);
        $this->assertNull($this->account());

        // Rejected by FedEx (401): never connected.
        $mode = 'rejected';
        $connect('wrong')->assertStatus(422)->assertJsonPath('success', false);
        $this->assertNull($this->account());

        // Accepted: connected.
        $mode = 'ok';
        $connect('right')->assertOk()->assertJsonPath('data.isConnected', true)->assertJsonPath('data.hasCredentials', true);
        $this->assertSame(1, (int) $this->account()->is_connected);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/oauth/token') && $request['client_secret'] === 'right');

        // A later failed re-verification of the stored credentials disconnects.
        $mode = 'timeout';
        $this->dashboard()->postJson("/api/dashboard/fedex-config/test-connection/{$method->id}", [], $this->headers())
            ->assertOk()->assertJsonPath('success', false);
        $this->assertSame(0, (int) $this->account()->is_connected);
    }

    public function test_deleting_a_zone_removes_its_methods_and_configuration_only(): void
    {
        $this->fakeFedex();
        $this->connectAccount()->assertOk();
        $us = $this->fedexZone('US', true);
        $gb = $this->fedexZone('GB', true);
        $usZoneId = (int) $us->shipping_zone_id;
        $usFlat = $this->flat(ShippingZone::findOrFail($usZoneId), 'US Standard', 10);
        $theirs = $this->fedexZone('US', true, [], self::OTHER_STORE_ID);
        $this->dashboard()->postJson('/api/dashboard/fedex-config/disconnect-account', [], $this->headers())->assertOk();
        $this->assertSame(['methodIds' => [$us->id, $gb->id]], json_decode($this->account()->activation_snapshot, true));
        $otherBefore = [
            DB::connection('tenant')->table('fedex_configurations')->whereIn('shipping_method_id', [$gb->id, $theirs->id])->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
            DB::connection('tenant')->table('shipping_methods')->whereIn('id', [$gb->id, $theirs->id])->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
        ];
        $accountBefore = (array) $this->account();

        // A failed deletion leaves everything in place.
        $failing = true;
        DB::connection('tenant')->listen(function ($query) use (&$failing) {
            if ($failing && str_starts_with(strtolower($query->sql), 'delete from "shipping_zones"')) {
                $failing = false;
                throw new \RuntimeException('Simulated failure.');
            }
        });
        try {
            app(\App\Services\Shipping\ShippingZoneService::class)->delete(ShippingZone::findOrFail($usZoneId));
            $this->fail('The simulated failure was not raised.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Simulated failure.', $e->getMessage());
        }
        $this->assertNotNull(ShippingZone::find($usZoneId));
        $this->assertSame(2, ShippingMethod::where('shipping_zone_id', $usZoneId)->count());
        $this->assertSame(1, FedexConfiguration::where('shipping_method_id', $us->id)->count());
        $this->assertSame(['methodIds' => [$us->id, $gb->id]], json_decode($this->account()->activation_snapshot, true));

        // Deleting it removes its methods, their FedEx configuration and its snapshot entry.
        $this->dashboard()->deleteJson("/api/dashboard/shipping-zones/delete-zone/{$usZoneId}", [], $this->headers())->assertOk()
            ->assertExactJson(['success' => true, 'message' => 'Shipping zone deleted successfully.']);
        $this->assertNull(ShippingZone::find($usZoneId));
        $this->assertSame(0, ShippingMethod::whereIn('id', [$us->id, $usFlat->id])->count());
        $this->assertSame(0, FedexConfiguration::where('shipping_method_id', $us->id)->count());
        $this->assertSame(0, DB::connection('tenant')->table('fedex_configurations')->whereNotIn('shipping_method_id', ShippingMethod::query()->select('id'))->count(), 'No orphaned configuration.');
        $this->assertSame(['methodIds' => [$gb->id]], json_decode($this->account()->activation_snapshot, true));

        // Other zones, the other store and the store account are untouched.
        $this->assertSame($otherBefore, [
            DB::connection('tenant')->table('fedex_configurations')->whereIn('shipping_method_id', [$gb->id, $theirs->id])->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
            DB::connection('tenant')->table('shipping_methods')->whereIn('id', [$gb->id, $theirs->id])->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
        ]);
        $accountAfter = (array) $this->account();
        unset($accountBefore['activation_snapshot'], $accountBefore['updated_at'], $accountAfter['activation_snapshot'], $accountAfter['updated_at']);
        $this->assertSame($accountBefore, $accountAfter);

        // The deleted methods give no rates, even when asked for by ID.
        $this->connectAccount()->assertOk();
        $this->assertSame([$gb->id], $this->activeFedexIds());
        $this->rates(['countryCode' => 'US', 'state' => 'NY', 'postalCode' => '10001'])->assertStatus(422)->assertJsonPath('errorCode', 'NO_SHIPPING_ZONE');
        $package = ['total_weight' => 2, 'weight_unit' => 'LB', 'item_count' => 1, 'order_total' => 50, 'total_value' => 50];
        foreach ([$us->id, $usFlat->id] as $deletedId) {
            $quote = app(\App\Services\FedEx\ShippingRateService::class)->getCheckoutShippingRates(
                ['country_code' => 'US', 'postal_code' => '10001'], $package, self::STORE_ID, null, 'USD', $deletedId
            );
            $this->assertSame([], array_filter($quote['rates'] ?? [], fn ($rate) => (int) ($rate['method_id'] ?? 0) === $deletedId));
        }
        $this->assertSame([], array_column($this->quotedConfigs, 'methodId'));
    }

    // ============================================== Out of Delivery Zone message

    public function test_out_of_delivery_zone_message_dashboard_api(): void
    {
        $default = \App\Models\ShippingSetting::DEFAULT_OUT_OF_DELIVERY_ZONE_MESSAGE;
        $this->assertSame("Unfortunately one or more items in your cart can't be shipped to your location. Please choose a different delivery address.", $default);

        $this->dashboard()->getJson('/api/dashboard/shipping-settings/get-out-of-delivery-zone-message', $this->headers())
            ->assertOk()->assertExactJson(['success' => true, 'data' => ['outOfDeliveryZoneMessage' => $default]]);

        $this->dashboard()->putJson('/api/dashboard/shipping-settings/update-out-of-delivery-zone-message', ['outOfDeliveryZoneMessage' => '  We do not deliver there yet.  '], $this->headers())
            ->assertOk()->assertJsonPath('data.outOfDeliveryZoneMessage', 'We do not deliver there yet.');
        // Legacy snake_case key accepted.
        $this->dashboard()->putJson('/api/dashboard/shipping-settings/update-out-of-delivery-zone-message', ['out_of_delivery_zone_message' => 'Sorry, not here.'], $this->headers())
            ->assertOk()->assertJsonPath('data.outOfDeliveryZoneMessage', 'Sorry, not here.');

        foreach ([[], ['outOfDeliveryZoneMessage' => '   '], ['outOfDeliveryZoneMessage' => str_repeat('x', 1001)], ['outOfDeliveryZoneMessage' => ['a']]] as $invalid) {
            $this->dashboard()->putJson('/api/dashboard/shipping-settings/update-out-of-delivery-zone-message', $invalid, $this->headers())
                ->assertStatus(422)->assertJsonValidationErrors(['outOfDeliveryZoneMessage']);
        }

        $this->dashboard()->getJson('/api/dashboard/shipping-settings/get-out-of-delivery-zone-message', $this->headers())
            ->assertJsonPath('data.outOfDeliveryZoneMessage', 'Sorry, not here.');
        // One row per store; the other store keeps the default.
        $this->assertSame(1, DB::connection('tenant')->table('shipping_settings')->count());
        $this->dashboard()->getJson('/api/dashboard/shipping-settings/get-out-of-delivery-zone-message', $this->headers(self::OTHER_STORE_ID))
            ->assertJsonPath('data.outOfDeliveryZoneMessage', $default);
    }

    public function test_checkout_returns_the_out_of_delivery_zone_message_only_when_nothing_can_ship(): void
    {
        $us = $this->zone(['name' => 'US', 'zone_type' => 'country', 'countries' => ['US']]);
        $this->flat($us, 'US Standard', 10);
        $this->flat($this->zone(['name' => 'US (other store)', 'zone_type' => 'country', 'countries' => ['US']], self::OTHER_STORE_ID), 'Other', 5);
        DB::connection('tenant')->table('shipping_settings')->insert([
            ['store_id' => self::STORE_ID, 'out_of_delivery_zone_message' => 'We only ship within the US.'],
            ['store_id' => self::OTHER_STORE_ID, 'out_of_delivery_zone_message' => 'Other store message.'],
        ]);
        $outOfZone = fn ($response) => $response->assertStatus(422)
            ->assertJsonPath('message', 'We only ship within the US.')
            ->assertJsonPath('outOfDeliveryZone', true)
            ->assertJsonPath('outOfDeliveryZoneMessage', 'We only ship within the US.');

        // 1. No zone covers the address.
        $outOfZone($this->rates(['countryCode' => 'FR', 'state' => 'IDF', 'postalCode' => '75001']))->assertJsonPath('errorCode', 'NO_SHIPPING_ZONE');

        // 2. Rest of the World is active but has no active method.
        $row = $this->zone(['name' => 'Rest of World', 'zone_type' => 'rest_of_world', 'countries' => ['*']]);
        $outOfZone($this->rates(['countryCode' => 'FR', 'state' => 'IDF', 'postalCode' => '75001']))->assertJsonPath('errorCode', 'SHIPPING_NOT_AVAILABLE');

        // 3. Rest of the World has methods, but none applies to this order.
        ShippingMethod::create(['store_id' => self::STORE_ID, 'shipping_zone_id' => $row->id, 'method_type' => 'free_shipping',
            'display_name' => 'Free over 500', 'free_shipping_min_order' => 500, 'is_active' => true]);
        $outOfZone($this->rates(['countryCode' => 'FR', 'state' => 'IDF', 'postalCode' => '75001']))->assertJsonPath('errorCode', 'NO_ELIGIBLE_RATES');

        // 4. Rest of the World with an eligible method: normal rates.
        $this->flat($row, 'International', 40);
        $ok = $this->rates(['countryCode' => 'FR', 'state' => 'IDF', 'postalCode' => '75001'])->assertOk()
            ->assertJsonPath('message', 'Shipping rates retrieved successfully.')
            ->assertJsonPath('data.rates.rates.0.total_charge', 40)
            ->json();
        $this->assertArrayNotHasKey('outOfDeliveryZone', $ok);

        // 5. A matching country zone: normal rates; with no eligible rate it
        // keeps its own error (not out of delivery zone).
        $this->rates(['countryCode' => 'US', 'state' => 'NY', 'postalCode' => '10001'])->assertOk()->assertJsonPath('data.rates.rates.0.total_charge', 10);
        ShippingMethod::where('shipping_zone_id', $us->id)->update(['method_type' => 'free_shipping', 'free_shipping_min_order' => 500]);
        $countryFail = $this->rates(['countryCode' => 'US', 'state' => 'NY', 'postalCode' => '10001'])->assertStatus(422)
            ->assertJsonPath('errorCode', 'NO_ELIGIBLE_RATES')
            ->assertJsonPath('message', 'No shipping method is available for this destination and order.')
            ->json();
        $this->assertArrayNotHasKey('outOfDeliveryZone', $countryFail);

        // Each store's own message.
        $this->rates(['countryCode' => 'FR', 'state' => 'IDF', 'postalCode' => '75001'], self::OTHER_STORE_ID)->assertStatus(422)
            ->assertJsonPath('outOfDeliveryZoneMessage', 'Other store message.');
    }

    public function test_new_stores_get_the_default_message_and_a_saved_message_is_kept(): void
    {
        config(['services.fedex' => ['client_id' => null, 'client_secret' => null, 'account_number' => null]]);
        app(ShippingSeeder::class)->run(self::STORE_ID);
        $this->assertSame(\App\Models\ShippingSetting::DEFAULT_OUT_OF_DELIVERY_ZONE_MESSAGE,
            DB::connection('tenant')->table('shipping_settings')->where('store_id', self::STORE_ID)->value('out_of_delivery_zone_message'));

        DB::connection('tenant')->table('shipping_settings')->where('store_id', self::STORE_ID)->update(['out_of_delivery_zone_message' => 'Custom.']);
        app(ShippingSeeder::class)->run(self::STORE_ID);
        $this->assertSame('Custom.', DB::connection('tenant')->table('shipping_settings')->where('store_id', self::STORE_ID)->value('out_of_delivery_zone_message'));
        $this->assertSame(1, DB::connection('tenant')->table('shipping_settings')->count());
    }
}
