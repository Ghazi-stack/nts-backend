<?php

namespace Tests\Feature;

use App\Models\Currency;
use App\Models\FedexConfiguration;
use App\Models\ShippingMethod;
use App\Models\ShippingZone;
use App\Services\CheckoutShippingQuoteService;
use App\Services\CurrencyConversionService;
use App\Services\FedEx\FedExRateService;
use App\Services\FedEx\ShippingRateService;
use App\Services\Shipping\ShippingPackageBuilder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

/**
 * Product-level shipping rules (products.free_shipping and
 * products.fixed_shipping_cost) in a GBP store with 6 decimal places:
 *  - precedence: free_shipping, then fixed cost > 0, then the method;
 *  - fixed-only cart: one "Fixed Shipping" option, no carrier request;
 *  - mixed cart: fixed products are left out of the carrier request and
 *    their total is added to every carrier service;
 *  - free-only cart: one "Free Shipping" option, no carrier request;
 *  - the selected-method quote (order-calculate, placement, multi-address)
 *    returns the same rate as the full list.
 * FedEx and market conversion are mocked; no network.
 */
class FixedProductShippingTest extends TestCase
{
    private const STORE_ID = 4;
    private const GB = ['country_code' => 'GB', 'state' => null, 'postal_code' => 'SW1A 1AA', 'city' => 'London'];
    private const ORIGIN = ['postal_code' => 'M1 1AE', 'country_code' => 'GB', 'state' => null, 'city' => 'Manchester'];

    /** Carrier charges whose sums with the 11.3685 fixed cost are the reference totals. */
    private const CARRIER_RATES = [
        'FEDEX_EXPRESS_SAVER' => 35.613721,
        'FEDEX_2_DAY' => 37.758578,
        'FEDEX_2_DAY_AM' => 40.949337,
        'STANDARD_OVERNIGHT' => 56.850079,
        'PRIORITY_OVERNIGHT' => 59.472413,
        'FIRST_OVERNIGHT' => 89.780834,
    ];

    private $fedex;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['database.connections.tenant' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('tenant');
        $schema = Schema::connection('tenant');

        $schema->create('currencies', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id')->index();
            $table->string('code', 3);
            $table->string('name');
            $table->string('symbol', 10)->nullable();
            $table->string('symbol_location')->default('left');
            $table->string('decimal_token', 1)->default('.');
            $table->string('thousands_token', 1)->default(',');
            $table->unsignedTinyInteger('decimal_places')->nullable()->default(2);
            $table->decimal('exchange_rate', 15, 6)->default(1);
            $table->boolean('is_default')->default(false);
            $table->boolean('is_transactional')->default(false);
            $table->boolean('auto_update')->default(false);
            $table->json('default_for_countries')->nullable();
            $table->boolean('enabled')->default(true);
            $table->timestamps();
        });
        $schema->create('shipping_zones', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id')->nullable();
            $table->string('name');
            $table->string('zone_type')->default('country');
            $table->longText('countries')->nullable();
            $table->longText('states')->nullable();
            $table->longText('zip_ranges')->nullable();
            $table->boolean('is_active')->default(true);
            $table->string('handling_fee_type')->default('none');
            $table->decimal('handling_fee_amount', 10, 2)->nullable();
            $table->string('handling_fee_amount_type')->nullable();
            $table->boolean('show_handling_fee_separately')->default(false);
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
            $table->string('client_id')->default('x');
            $table->text('client_secret')->nullable();
            $table->string('account_number')->default('x');
            $table->boolean('is_connected')->default(true);
            $table->boolean('include_package_value')->default(false);
            $table->timestamps();
        });
        $schema->create('products', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->string('name');
            $table->decimal('price', 16, 6)->default(0);
            $table->decimal('sale_price', 16, 6)->nullable();
            $table->decimal('weight', 10, 2)->nullable();
            $table->longText('dimensions')->nullable();
            $table->boolean('free_shipping')->default(false);
            $table->decimal('fixed_shipping_cost', 16, 6)->nullable();
        });
        $schema->create('store_shipping_address', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id')->nullable();
            $table->boolean('is_active')->default(true);
        });

        Currency::create([
            'store_id' => self::STORE_ID, 'code' => 'GBP', 'name' => 'GBP', 'symbol' => '£',
            'decimal_places' => 6, 'exchange_rate' => 1, 'is_default' => true, 'is_transactional' => true, 'enabled' => true,
        ]);

        // Every amount here is in the store default currency: no market conversion.
        $conversion = Mockery::mock(CurrencyConversionService::class);
        $conversion->shouldNotReceive('convert');
        $this->app->instance(CurrencyConversionService::class, $conversion);

        $this->fedex = Mockery::mock(FedExRateService::class);
        $this->app->instance(FedExRateService::class, $this->fedex);
    }

    // ------------------------------------------------------------ fixtures

    private function product(array $attrs): int
    {
        return DB::connection('tenant')->table('products')->insertGetId(array_merge(
            ['store_id' => self::STORE_ID, 'name' => 'P', 'price' => 10, 'weight' => 1], $attrs
        ));
    }

    private function zone(array $attrs = []): ShippingZone
    {
        return ShippingZone::create(array_merge([
            'store_id' => self::STORE_ID, 'name' => 'UK', 'zone_type' => 'country', 'countries' => ['GB'], 'is_active' => true,
        ], $attrs));
    }

    private function method(ShippingZone $zone, array $attrs): ShippingMethod
    {
        return ShippingMethod::create(array_merge([
            'store_id' => self::STORE_ID, 'shipping_zone_id' => $zone->id, 'display_name' => 'M', 'is_active' => true,
        ], $attrs));
    }

    private function fedexMethod(ShippingZone $zone, array $config = []): ShippingMethod
    {
        $method = $this->method($zone, ['method_type' => 'fedex_realtime', 'display_name' => 'FedEx', 'sort_order' => 1]);
        FedexConfiguration::unguarded(fn () => FedexConfiguration::create(array_merge(
            ['shipping_method_id' => $method->id, 'client_id' => 'x', 'account_number' => 'x', 'is_connected' => true],
            $config
        )));

        return $method;
    }

    /** A typical zone: flat rate, free shipping over 500, FedEx. */
    private function typicalZone(array $zoneAttrs = []): array
    {
        $zone = $this->zone($zoneAttrs);

        return [
            'zone' => $zone,
            'flat' => $this->method($zone, ['method_type' => 'flat_rate', 'display_name' => 'Flat', 'flat_rate_amount' => 4.5, 'flat_rate_type' => 'per_order']),
            'free' => $this->method($zone, ['method_type' => 'free_shipping', 'display_name' => 'Free', 'free_shipping_min_order' => 500, 'sort_order' => 2]),
            'fedex' => $this->fedexMethod($zone),
        ];
    }

    private function lines(array $lines): array
    {
        return array_map(fn ($l) => ['product_id' => $l[0], 'quantity' => $l[1]], $lines);
    }

    /** @param array<int, array{0:int,1:int}> $lines [productId, quantity] */
    private function rates(array $lines): array
    {
        $package = app(ShippingPackageBuilder::class)->build(self::STORE_ID, $this->lines($lines));

        return app(ShippingRateService::class)->getCheckoutShippingRates(self::GB, $package, self::STORE_ID, self::ORIGIN, 'GBP');
    }

    private function carrierResponse(?array $only = null): array
    {
        $rates = [];
        foreach (self::CARRIER_RATES as $service => $charge) {
            if ($only !== null && !in_array($service, $only, true)) {
                continue;
            }
            $rates[] = ['service_type' => $service, 'display_name' => $service, 'total_charge' => $charge, 'currency' => 'GBP'];
        }

        return ['success' => true, 'rates' => $rates];
    }

    // ---------------------------------------------------------- precedence

    public function test_free_shipping_takes_precedence_over_a_fixed_cost(): void
    {
        $this->typicalZone();
        $both = $this->product(['free_shipping' => true, 'fixed_shipping_cost' => 25]);
        $this->fedex->shouldNotReceive('getRates');

        $rates = $this->rates([[$both, 3]])['rates'];

        $this->assertCount(1, $rates);
        $this->assertSame('Free Shipping', $rates[0]['display_name']);
        $this->assertSame(0.0, $rates[0]['total_charge']);
    }

    public function test_zero_fixed_cost_ships_normally(): void
    {
        $setup = $this->typicalZone();
        $normal = $this->product(['fixed_shipping_cost' => 0, 'weight' => 2]);
        $this->fedex->shouldReceive('getRates')->once()->andReturn($this->carrierResponse(['FEDEX_2_DAY']));

        $response = $this->rates([[$normal, 1]]);

        $byMethod = collect($response['rates'])->keyBy('method_id');
        $this->assertSame(4.5, $byMethod[$setup['flat']->id]['total_charge']);
        $this->assertSame(37.758578, $byMethod[$setup['fedex']->id]['total_charge']);
        $this->assertNotContains('Fixed shipping', array_column($response['rates'], 'display_name'));
    }

    // ------------------------------------------------- A: fixed-only cart

    public function test_fixed_only_cart_has_one_fixed_shipping_option_and_no_carrier_request(): void
    {
        $setup = $this->typicalZone(['handling_fee_type' => 'single', 'handling_fee_amount' => 3, 'handling_fee_amount_type' => 'fixed']);
        $fixed = $this->product(['fixed_shipping_cost' => 11.3685]);
        $this->fedex->shouldNotReceive('getRates');

        $response = $this->rates([[$fixed, 1]]);

        $this->assertTrue($response['success']);
        $this->assertCount(1, $response['rates']);
        $rate = $response['rates'][0];
        $this->assertSame('Fixed shipping', $rate['display_name']);
        $this->assertSame('fixed_shipping', $rate['method_type']);
        $this->assertSame('flat_rate', $rate['service_type'], 'The carrying method, for selected-method quotes.');
        // The fixed product charge plus the zone's fixed handling fee (3), once.
        $this->assertSame(14.3685, $rate['total_charge']);
        $this->assertSame('GBP', $rate['currency']);
        $this->assertSame($setup['flat']->id, $rate['method_id'], 'Keyed to the first offering method of the zone.');
        $this->assertSame(['method_charge' => 0.0, 'fixed_product_charge' => 11.3685, 'handling_fee' => 3.0], $rate['breakdown']);
    }

    public function test_fixed_only_cart_sums_cost_times_quantity_at_six_decimals(): void
    {
        $this->typicalZone();
        $a = $this->product(['fixed_shipping_cost' => 11.3685]);
        $b = $this->product(['fixed_shipping_cost' => 5]);
        $this->fedex->shouldNotReceive('getRates');

        $rates = $this->rates([[$a, 2], [$b, 3]])['rates'];

        $this->assertCount(1, $rates);
        $this->assertEqualsWithDelta(37.737, $rates[0]['total_charge'], 1e-9);
        $this->assertSame('Fixed shipping', $rates[0]['display_name']);
    }

    public function test_fixed_only_cart_keeps_pickup_as_a_separate_choice(): void
    {
        $setup = $this->typicalZone();
        $pickup = $this->method($setup['zone'], ['method_type' => 'pickup_in_store', 'display_name' => 'Pickup', 'sort_order' => 3]);
        $fixed = $this->product(['fixed_shipping_cost' => 11.3685]);
        $this->fedex->shouldNotReceive('getRates');

        $rates = collect($this->rates([[$fixed, 1]])['rates'])->keyBy('method_id');

        $this->assertCount(2, $rates);
        $this->assertSame('Fixed shipping', $rates[$setup['flat']->id]['display_name']);
        $this->assertSame(0.0, $rates[$pickup->id]['total_charge']);
    }

    public function test_fixed_only_cart_in_a_carrier_only_zone_is_keyed_to_the_carrier_method(): void
    {
        $zone = $this->zone();
        $fedex = $this->fedexMethod($zone);
        $fixed = $this->product(['fixed_shipping_cost' => 11.3685]);
        $this->fedex->shouldNotReceive('getRates');

        $rates = $this->rates([[$fixed, 1]])['rates'];

        $this->assertCount(1, $rates);
        $this->assertSame($fedex->id, $rates[0]['method_id']);
        $this->assertSame('fedex_realtime', $rates[0]['service_type']);
        $this->assertSame('Fixed shipping', $rates[0]['display_name']);
        $this->assertSame(11.3685, $rates[0]['total_charge']);
    }

    // ------------------------------------------------ B: mixed cart (+ D)

    public function test_mixed_cart_adds_the_fixed_total_to_every_carrier_service(): void
    {
        $setup = $this->typicalZone();
        $setup['fedex']->fedexConfiguration()->update(['include_package_value' => true]);
        $normal = $this->product(['price' => 20, 'weight' => 3]);
        $fixed = $this->product(['price' => 50, 'weight' => 40, 'fixed_shipping_cost' => 11.3685]);
        $free = $this->product(['price' => 30, 'weight' => 25, 'free_shipping' => true]);

        // Only the normal product is sent to the carrier: its weight and value.
        $this->fedex->shouldReceive('getRates')->once()
            ->withArgs(fn ($config, array $shipment, $currency, $services) => $shipment['total_weight'] === 3.0
                && (float) $shipment['package_value'] === 20.0
                && $currency === 'GBP'
                && $services === null)
            ->andReturn($this->carrierResponse());

        $response = $this->rates([[$normal, 1], [$fixed, 1], [$free, 1]]);

        $carrier = array_values(array_filter($response['rates'], fn ($r) => (int) $r['method_id'] === $setup['fedex']->id));
        $this->assertSame(array_keys(self::CARRIER_RATES), array_column($carrier, 'service_type'));
        $expected = [46.982221, 49.127078, 52.317837, 68.218579, 70.840913, 101.149334];
        foreach ($expected as $i => $total) {
            $this->assertEqualsWithDelta($total, $carrier[$i]['total_charge'], 1e-9);
            $this->assertEqualsWithDelta(11.3685, $carrier[$i]['breakdown']['fixed_product_charge'], 1e-9);
        }
        $this->assertNotContains('Fixed shipping', array_column($response['rates'], 'display_name'));

        // Static methods charge for the normal product and add the fixed total too.
        $flat = collect($response['rates'])->firstWhere('method_id', $setup['flat']->id);
        $this->assertEqualsWithDelta(4.5 + 11.3685, $flat['total_charge'], 1e-9);
    }

    public function test_mixed_cart_per_item_rate_counts_only_normal_products(): void
    {
        $zone = $this->zone();
        $perItem = $this->method($zone, ['method_type' => 'flat_rate', 'flat_rate_amount' => 2, 'flat_rate_type' => 'per_item']);
        $normal = $this->product([]);
        $fixed = $this->product(['fixed_shipping_cost' => 11.3685]);
        $free = $this->product(['free_shipping' => true]);

        $rate = $this->rates([[$normal, 2], [$fixed, 2], [$free, 5]])['rates'][0];

        $this->assertSame($perItem->id, $rate['method_id']);
        $this->assertEqualsWithDelta(4 + 22.737, $rate['total_charge'], 1e-9);
        $this->assertSame(4.0, $rate['breakdown']['method_charge']);
    }

    // ------------------------------------------------- C: free-only cart

    public function test_free_only_cart_has_one_free_shipping_option_and_no_carrier_request(): void
    {
        $this->typicalZone(['handling_fee_type' => 'single', 'handling_fee_amount' => 3, 'handling_fee_amount_type' => 'fixed']);
        $free = $this->product(['free_shipping' => true, 'price' => 10]);
        $this->fedex->shouldNotReceive('getRates');

        $rates = $this->rates([[$free, 2]])['rates'];

        $this->assertCount(1, $rates);
        $this->assertSame('Free Shipping', $rates[0]['display_name']);
        // Free shipping, plus the zone handling fee like every other rate.
        $this->assertSame(3.0, $rates[0]['total_charge']);
        $this->assertSame(['method_charge' => 0.0, 'fixed_product_charge' => 0.0, 'handling_fee' => 3.0], $rates[0]['breakdown']);
    }

    public function test_free_and_fixed_only_cart_charges_only_the_fixed_products(): void
    {
        $this->typicalZone();
        $free = $this->product(['free_shipping' => true]);
        $fixed = $this->product(['fixed_shipping_cost' => 5]);
        $this->fedex->shouldNotReceive('getRates');

        $rates = $this->rates([[$free, 4], [$fixed, 3]])['rates'];

        $this->assertCount(1, $rates);
        $this->assertSame('Fixed shipping', $rates[0]['display_name']);
        $this->assertSame(15.0, $rates[0]['total_charge']);
    }

    // ----------------------------------------- consistency with placement

    public function test_selected_method_quote_matches_the_listed_fixed_shipping_rate(): void
    {
        $this->typicalZone();
        $a = $this->product(['fixed_shipping_cost' => 11.3685]);
        $b = $this->product(['fixed_shipping_cost' => 5]);
        $this->fedex->shouldNotReceive('getRates');
        $listed = $this->rates([[$a, 2], [$b, 3]])['rates'][0];

        $quoteService = app(CheckoutShippingQuoteService::class);
        foreach ([false, true] as $onlySelected) {
            $quoted = $quoteService->quote(self::STORE_ID, 'GBP', $this->lines([[$a, 2], [$b, 3]]), self::GB, $listed['method_id'], $listed['service_type'], 0.0, $onlySelected);
            $this->assertSame($listed['total_charge'], $quoted['total_charge']);
            $this->assertSame('Fixed shipping', $quoted['display_name']);
        }
    }

    public function test_selected_carrier_service_quote_matches_the_listed_mixed_rate_per_destination(): void
    {
        $setup = $this->typicalZone();
        $normal = $this->product(['weight' => 3]);
        $fixed = $this->product(['fixed_shipping_cost' => 11.3685]);
        $this->fedex->shouldReceive('getRates')
            ->withArgs(fn ($config, array $shipment, $currency, $services) => $services === ['FEDEX_EXPRESS_SAVER'])
            ->once() // The fixed-only destination makes no carrier request.
            ->andReturn($this->carrierResponse(['FEDEX_EXPRESS_SAVER']));

        // Two destinations of one multi-address order, quoted in one scope.
        $quoteService = app(CheckoutShippingQuoteService::class);
        $quotes = $quoteService->withinQuote(fn () => [
            $quoteService->quote(self::STORE_ID, 'GBP', $this->lines([[$normal, 1], [$fixed, 1]]), self::GB, $setup['fedex']->id, 'FEDEX_EXPRESS_SAVER', 0.0, true),
            $quoteService->quote(self::STORE_ID, 'GBP', $this->lines([[$fixed, 2]]), self::GB, $setup['flat']->id, 'flat_rate', 0.0, true),
        ]);

        $this->assertEqualsWithDelta(46.982221, $quotes[0]['total_charge'], 1e-9);
        $this->assertSame('FEDEX_EXPRESS_SAVER', $quotes[0]['service_type']);
        // The second destination holds only the fixed product: Fixed Shipping.
        $this->assertSame('Fixed shipping', $quotes[1]['display_name']);
        $this->assertEqualsWithDelta(22.737, $quotes[1]['total_charge'], 1e-9);
    }

    // --------------------------- fixed total on every normal shipping method

    public function test_fixed_total_is_added_once_to_every_method_in_a_mixed_cart(): void
    {
        $zone = $this->zone();
        $perOrder = $this->method($zone, ['method_type' => 'flat_rate', 'flat_rate_amount' => 10, 'flat_rate_type' => 'per_order']);
        $perItem = $this->method($zone, ['method_type' => 'flat_rate', 'flat_rate_amount' => 2.5, 'flat_rate_type' => 'per_item']);
        $byWeight = $this->method($zone, ['method_type' => 'flat_rate_weight', 'charge_shipping_by' => 'by_weight',
            'ranges' => [['from' => 0, 'up_to' => 5, 'cost' => 15], ['from' => 5, 'up_to' => 100, 'cost' => 30]]]);
        $byTotal = $this->method($zone, ['method_type' => 'flat_rate_weight', 'charge_shipping_by' => 'by_order_total',
            'ranges' => [['from' => 0, 'up_to' => 100, 'cost' => 12], ['from' => 100, 'up_to' => 1000, 'cost' => 6]]]);
        $pickup = $this->method($zone, ['method_type' => 'pickup_in_store', 'display_name' => 'Pickup']);
        $fedex = $this->fedexMethod($zone);
        $normal = $this->product(['price' => 20, 'weight' => 2]);
        $fixed = $this->product(['price' => 50, 'weight' => 30, 'fixed_shipping_cost' => 11.3685]);
        $this->fedex->shouldReceive('getRates')->once()
            ->withArgs(fn ($config, array $shipment) => $shipment['total_weight'] === 4.0)
            ->andReturn(['success' => true, 'rates' => [
                ['service_type' => 'FEDEX_EXPRESS_SAVER', 'display_name' => 'Express Saver', 'total_charge' => 35.0, 'currency' => 'GBP'],
            ]]);

        // 2 normal units (4 lb, subtotal 40 + 50 = 90) + 1 fixed unit.
        $rates = collect($this->rates([[$normal, 2], [$fixed, 1]])['rates'])->keyBy('method_id');

        $this->assertEqualsWithDelta(46.3685, $rates[$fedex->id]['total_charge'], 1e-9);
        $this->assertEqualsWithDelta(21.3685, $rates[$perOrder->id]['total_charge'], 1e-9);
        $this->assertEqualsWithDelta(5 + 11.3685, $rates[$perItem->id]['total_charge'], 1e-9, 'Per item counts the 2 normal units only.');
        $this->assertEqualsWithDelta(26.3685, $rates[$byWeight->id]['total_charge'], 1e-9, 'Weight excludes the 30 lb fixed product.');
        $this->assertEqualsWithDelta(23.3685, $rates[$byTotal->id]['total_charge'], 1e-9, 'Order total (90) includes the fixed product price.');
        $this->assertSame(0.0, $rates[$pickup->id]['total_charge'], 'Pickup never receives fixed product charges.');
        foreach ([$fedex, $perOrder, $perItem, $byWeight, $byTotal] as $method) {
            $this->assertEqualsWithDelta(11.3685, $rates[$method->id]['breakdown']['fixed_product_charge'], 1e-9);
        }
        $this->assertCount(6, $rates);
    }

    // ------------------------------------------- Free Shipping: threshold

    private function freeMethod(ShippingZone $zone, array $attrs = []): ShippingMethod
    {
        return $this->method($zone, array_merge(['method_type' => 'free_shipping', 'display_name' => 'Free Shipping'], $attrs));
    }

    private function freeRate(array $response, ShippingMethod $method): ?array
    {
        return collect($response['rates'])->firstWhere('method_id', $method->id);
    }

    public function test_free_shipping_without_a_minimum_always_qualifies(): void
    {
        $zone = $this->zone();
        $free = $this->freeMethod($zone);
        $this->method($zone, ['method_type' => 'flat_rate', 'flat_rate_amount' => 4, 'flat_rate_type' => 'per_order']);

        $rate = $this->freeRate($this->rates([[$this->product(['price' => 1]), 1]]), $free);

        $this->assertSame(0.0, $rate['total_charge']);
    }

    public function test_free_shipping_minimum_below_at_and_above(): void
    {
        $zone = $this->zone();
        $free = $this->freeMethod($zone, ['free_shipping_min_order' => 100]);
        $this->method($zone, ['method_type' => 'flat_rate', 'flat_rate_amount' => 4, 'flat_rate_type' => 'per_order']);
        $p = $this->product(['price' => 25]);

        $this->assertNull($this->freeRate($this->rates([[$p, 3]]), $free), '75 is below 100.');
        $this->assertSame(0.0, $this->freeRate($this->rates([[$p, 4]]), $free)['total_charge'], 'Exactly 100 qualifies.');
        $this->assertSame(0.0, $this->freeRate($this->rates([[$p, 5]]), $free)['total_charge'], '125 qualifies.');
    }

    public function test_discounted_subtotal_option_decides_the_threshold(): void
    {
        $zone = $this->zone();
        $regular = $this->freeMethod($zone, ['free_shipping_min_order' => 100]);
        $discounted = $this->freeMethod($zone, ['free_shipping_min_order' => 100, 'use_discounted_subtotal' => true]);
        $p = $this->product(['price' => 120]);
        $quoteService = app(CheckoutShippingQuoteService::class);

        // Subtotal 120, merchandise discount (coupon + manual) 30 => 90.
        $build = fn () => app(ShippingPackageBuilder::class)->build(self::STORE_ID, $this->lines([[$p, 1]]), 30.0);
        $response = app(ShippingRateService::class)->getCheckoutShippingRates(self::GB, $build(), self::STORE_ID, self::ORIGIN, 'GBP');
        $this->assertSame(0.0, $this->freeRate($response, $regular)['total_charge'], 'Disabled: 120 >= 100 qualifies.');
        $this->assertNull($this->freeRate($response, $discounted), 'Enabled: 90 < 100 does not qualify.');

        // The placement quote applies the same discount.
        $this->assertSame(0.0, $quoteService->quote(self::STORE_ID, 'GBP', $this->lines([[$p, 1]]), self::GB, $regular->id, 'free_shipping', 30.0, true)['total_charge']);
        $this->expectException(\RuntimeException::class);
        $quoteService->quote(self::STORE_ID, 'GBP', $this->lines([[$p, 1]]), self::GB, $discounted->id, 'free_shipping', 30.0, true);
    }

    // ------------------------------- Free Shipping: fixed product exclusion

    /** Product A: price 70, fixed 11.3685; Product B: price 50, normal. Subtotal 120. */
    private function exclusionCart(): array
    {
        return [
            [$this->product(['price' => 70, 'fixed_shipping_cost' => 11.3685]), 1],
            [$this->product(['price' => 50, 'weight' => 2]), 1],
        ];
    }

    public function test_exclusion_disabled_waives_fixed_shipping_when_the_order_qualifies(): void
    {
        $zone = $this->zone();
        $free = $this->freeMethod($zone, ['free_shipping_min_order' => 100]);
        $flat = $this->method($zone, ['method_type' => 'flat_rate', 'flat_rate_amount' => 10, 'flat_rate_type' => 'per_order']);

        $response = $this->rates($this->exclusionCart());

        $this->assertSame(0.0, $this->freeRate($response, $free)['total_charge']);
        $this->assertEqualsWithDelta(21.3685, $this->freeRate($response, $flat)['total_charge'], 1e-9, 'Other methods keep the fixed charge.');
    }

    public function test_exclusion_enabled_keeps_fixed_shipping_payable_and_prices_count_toward_the_minimum(): void
    {
        $zone = $this->zone();
        $free = $this->freeMethod($zone, ['free_shipping_min_order' => 100, 'exclude_fixed_shipping_products' => true]);

        // B alone (50) is below 100; with A's price (70) the order qualifies.
        $rate = $this->freeRate($this->rates($this->exclusionCart()), $free);

        $this->assertEqualsWithDelta(11.3685, $rate['total_charge'], 1e-9);
        $this->assertSame(0.0, $rate['breakdown']['method_charge']);
    }

    public function test_exclusion_enabled_with_several_fixed_products_and_quantities(): void
    {
        $zone = $this->zone();
        $free = $this->freeMethod($zone, ['free_shipping_min_order' => 100, 'exclude_fixed_shipping_products' => true]);
        $a = $this->product(['price' => 30, 'fixed_shipping_cost' => 11.3685]);
        $b = $this->product(['price' => 10, 'fixed_shipping_cost' => 5]);
        $normal = $this->product(['price' => 20]);
        $productFree = $this->product(['price' => 10, 'fixed_shipping_cost' => 99, 'free_shipping' => true]);

        $rate = $this->freeRate($this->rates([[$a, 2], [$b, 3], [$normal, 1], [$productFree, 1]]), $free);

        // 22.737 + 15; the product-level free product's 99 is never charged.
        $this->assertEqualsWithDelta(37.737, $rate['total_charge'], 1e-9);
    }

    public function test_order_below_the_minimum_has_no_free_option_and_other_methods_keep_fixed_charges(): void
    {
        $zone = $this->zone();
        $free = $this->freeMethod($zone, ['free_shipping_min_order' => 500]);
        $flat = $this->method($zone, ['method_type' => 'flat_rate', 'flat_rate_amount' => 10, 'flat_rate_type' => 'per_order']);

        $response = $this->rates($this->exclusionCart());

        $this->assertNull($this->freeRate($response, $free));
        $this->assertEqualsWithDelta(21.3685, $this->freeRate($response, $flat)['total_charge'], 1e-9);
    }

    public function test_fixed_only_cart_qualifying_for_free_shipping_follows_the_exclusion_setting(): void
    {
        foreach ([false => 0.0, true => 37.737] as $exclude => $expected) {
            ShippingMethod::query()->delete();
            ShippingZone::query()->delete();
            $zone = $this->zone();
            $this->method($zone, ['method_type' => 'flat_rate', 'flat_rate_amount' => 10, 'flat_rate_type' => 'per_order']);
            $free = $this->freeMethod($zone, ['free_shipping_min_order' => 100, 'exclude_fixed_shipping_products' => (bool) $exclude, 'sort_order' => 2]);
            $a = $this->product(['price' => 40, 'fixed_shipping_cost' => 11.3685]);
            $b = $this->product(['price' => 10, 'fixed_shipping_cost' => 5]);
            $this->fedex->shouldNotReceive('getRates');

            // Subtotal 80 + 30 = 110 qualifies.
            $rates = $this->rates([[$a, 2], [$b, 3]])['rates'];

            $this->assertCount(1, $rates, 'One option, no separate Fixed Shipping rate.');
            $this->assertSame($free->id, $rates[0]['method_id']);
            // Excluded fixed-cost products keep their fixed charge: Fixed
            // shipping, not the Free Shipping method's name.
            $this->assertSame($exclude ? 'Fixed shipping' : 'Free Shipping', $rates[0]['display_name']);
            $this->assertSame($exclude ? 'fixed_shipping' : 'free_shipping', $rates[0]['method_type']);
            $this->assertSame('free_shipping', $rates[0]['service_type']);
            $this->assertEqualsWithDelta($expected, $rates[0]['total_charge'], 1e-9);

            // Placement quotes the selected method to the same amount.
            $quoted = app(CheckoutShippingQuoteService::class)->quote(self::STORE_ID, 'GBP', $this->lines([[$a, 2], [$b, 3]]), self::GB, $free->id, 'free_shipping', 0.0, true);
            $this->assertSame($rates[0]['total_charge'], $quoted['total_charge']);
        }
    }

    public function test_fixed_only_cart_below_the_free_minimum_gets_fixed_shipping(): void
    {
        $zone = $this->zone();
        $flat = $this->method($zone, ['method_type' => 'flat_rate', 'flat_rate_amount' => 10, 'flat_rate_type' => 'per_order', 'sort_order' => 2]);
        $this->freeMethod($zone, ['free_shipping_min_order' => 100]);
        $a = $this->product(['price' => 10, 'fixed_shipping_cost' => 11.3685]);

        $rates = $this->rates([[$a, 1]])['rates'];

        $this->assertCount(1, $rates);
        $this->assertSame($flat->id, $rates[0]['method_id']);
        $this->assertSame('Fixed shipping', $rates[0]['display_name']);
        $this->assertSame(11.3685, $rates[0]['total_charge']);
    }

    // ------------------------------- fixed shipping with a zone handling fee

    public function test_fixed_product_shipping_in_a_zone_with_free_shipping_is_fixed_shipping_plus_the_zone_fee(): void
    {
        // The reported case: a $50 fixed-shipping product, US zone with Free
        // Shipping enabled (fixed-cost products excluded from it) and a fixed
        // $10 zone handling fee shown separately; store currency USD.
        DB::connection('tenant')->table('currencies')->update(['code' => 'USD', 'name' => 'USD', 'symbol' => '$', 'decimal_places' => 2]);
        $us = ['country_code' => 'US', 'state' => 'NY', 'postal_code' => '10001', 'city' => 'New York'];
        $zone = ShippingZone::create([
            'store_id' => self::STORE_ID, 'name' => 'United States', 'zone_type' => 'country', 'countries' => ['US'], 'is_active' => true,
            'handling_fee_type' => 'single', 'handling_fee_amount' => 10, 'handling_fee_amount_type' => 'fixed', 'show_handling_fee_separately' => true,
        ]);
        $free = $this->freeMethod($zone, ['display_name' => 'Free shipping', 'free_shipping_min_order' => 0, 'exclude_fixed_shipping_products' => true]);
        $product = $this->product(['price' => 100, 'fixed_shipping_cost' => 50]);
        $this->fedex->shouldNotReceive('getRates');
        $quote = fn (array $lines) => app(ShippingRateService::class)->getCheckoutShippingRates(
            $us, app(ShippingPackageBuilder::class)->build(self::STORE_ID, $this->lines($lines)), self::STORE_ID, self::ORIGIN, 'USD'
        );

        $rates = $quote([[$product, 1]])['rates'];

        $this->assertCount(1, $rates);
        $rate = $rates[0];
        $this->assertSame('fixed_shipping', $rate['method_type']);
        $this->assertSame('Fixed shipping', $rate['display_name']);
        $this->assertSame('USD', $rate['currency']);
        $this->assertSame(60.0, $rate['total_charge']);
        $this->assertSame($free->id, $rate['method_id']);
        $this->assertSame('free_shipping', $rate['service_type'], 'Placement quotes the carrying method.');
        $this->assertSame(['method_charge' => 0.0, 'fixed_product_charge' => 50.0, 'handling_fee' => 10.0], $rate['breakdown']);
        // As the checkout rates API returns it: the fee apart from the shipping charge, once.
        $api = ShippingRateService::responseRate($rate);
        $this->assertSame(50.0, $api['shippingCharge']);
        $this->assertSame(10.0, $api['handlingFee']);
        $this->assertTrue($api['showHandlingFeeSeparately']);
        $this->assertSame(60.0, $api['totalCharge']);
        $this->assertSame($api['totalCharge'], round($api['shippingCharge'] + $api['handlingFee'], 2));

        // Placement (server quote of the selected method) charges the same 60.
        $placed = app(CheckoutShippingQuoteService::class)->quote(self::STORE_ID, 'USD', $this->lines([[$product, 1]]), $us, $free->id, 'free_shipping', 0.0, true);
        $this->assertSame(60.0, (float) $placed['total_charge']);

        // Two of them: 2 x 50 + one handling fee.
        $this->assertSame(110.0, $quote([[$product, 2]])['rates'][0]['total_charge']);

        // Free shipping without a fixed-shipping product stays Free shipping:
        // no shipping charge, plus the zone fee.
        $plain = $this->product(['price' => 100]);
        $freeRate = $quote([[$plain, 1]])['rates'][0];
        $this->assertSame('free_shipping', $freeRate['method_type']);
        $this->assertSame('Free shipping', $freeRate['display_name']);
        $this->assertSame(10.0, $freeRate['total_charge']);
        $this->assertSame(['method_charge' => 0.0, 'fixed_product_charge' => 0.0, 'handling_fee' => 10.0], $freeRate['breakdown']);

        // A Free Shipping method that also waives fixed costs: free, plus the fee.
        $free->update(['exclude_fixed_shipping_products' => false]);
        $waived = $quote([[$product, 1]])['rates'][0];
        $this->assertSame('free_shipping', $waived['method_type']);
        $this->assertSame('Free shipping', $waived['display_name']);
        $this->assertSame(10.0, $waived['total_charge']);
        $this->assertSame(0.0, $waived['breakdown']['fixed_product_charge']);

        // A percentage zone fee has no method charge to apply to (fixed
        // product shipping is never a percentage base): fixed cost only.
        $free->update(['exclude_fixed_shipping_products' => true]);
        $zone->update(['handling_fee_amount_type' => 'percentage']);
        $this->assertSame(50.0, $quote([[$product, 1]])['rates'][0]['total_charge']);
    }

    // ------------------- mixed cart: fixed shipping and fees on every rate

    private const US = ['country_code' => 'US', 'state' => 'TX', 'postal_code' => '78232', 'city' => 'San Antonio'];

    /** USD store, US zone (fee settings given), Free Shipping excluding fixed-cost products, FedEx. */
    private function usZone(array $zoneAttrs): array
    {
        DB::connection('tenant')->table('currencies')->update(['code' => 'USD', 'name' => 'USD', 'symbol' => '$', 'decimal_places' => 2]);
        $zone = ShippingZone::create(array_merge([
            'store_id' => self::STORE_ID, 'name' => 'United States', 'zone_type' => 'country', 'countries' => ['US'], 'is_active' => true,
        ], $zoneAttrs));

        return [
            'zone' => $zone,
            'free' => $this->freeMethod($zone, ['display_name' => 'Free shipping', 'free_shipping_min_order' => 0, 'exclude_fixed_shipping_products' => true, 'sort_order' => 1]),
            'fedex' => $this->fedexMethod($zone),
        ];
    }

    private function usCarrier(): void
    {
        // Carrier charges of the regular product; the $25 fixed cost is added.
        $this->fedex->shouldReceive('getRates')->andReturn(['success' => true, 'rates' => [
            ['service_type' => 'FEDEX_GROUND', 'display_name' => 'FedEx Ground', 'total_charge' => 24.77, 'currency' => 'USD'],
            ['service_type' => 'FEDEX_EXPRESS_SAVER', 'display_name' => 'FedEx Express', 'total_charge' => 68.24, 'currency' => 'USD'],
        ]]);
    }

    private function usRates(array $lines): array
    {
        $package = app(ShippingPackageBuilder::class)->build(self::STORE_ID, $this->lines($lines));
        $rates = app(ShippingRateService::class)->getCheckoutShippingRates(self::US, $package, self::STORE_ID, self::ORIGIN, 'USD')['rates'];

        return collect($rates)->keyBy(fn ($r) => $r['method_id'].'|'.$r['service_type'])->all();
    }

    private function usQuote(array $lines, int $methodId, string $serviceType): float
    {
        return (float) app(CheckoutShippingQuoteService::class)->quote(self::STORE_ID, 'USD', $this->lines($lines), self::US, $methodId, $serviceType, 0.0, true)['total_charge'];
    }

    public function test_mixed_cart_fixed_charge_under_free_shipping_is_fixed_shipping_and_every_rate_gets_the_fee_once(): void
    {
        // The reported case: a $25 fixed-cost product and a regular product,
        // US / TX / 78232, single fixed $10 zone fee shown separately.
        $setup = $this->usZone(['handling_fee_type' => 'single', 'handling_fee_amount' => 10, 'handling_fee_amount_type' => 'fixed', 'show_handling_fee_separately' => true]);
        $this->usCarrier();
        $fixed = $this->product(['price' => 40, 'fixed_shipping_cost' => 25]);
        $regular = $this->product(['price' => 30, 'weight' => 2]);
        $cart = [[$fixed, 1], [$regular, 1]];

        $rates = $this->usRates($cart);
        $this->assertCount(3, $rates);

        $fixedRate = $rates[$setup['free']->id.'|free_shipping'];
        $this->assertSame('fixed_shipping', $fixedRate['method_type']);
        $this->assertSame('Fixed shipping', $fixedRate['display_name']);
        $this->assertSame(['method_charge' => 0.0, 'fixed_product_charge' => 25.0, 'handling_fee' => 10.0], $fixedRate['breakdown']);
        $api = ShippingRateService::responseRate($fixedRate);
        $this->assertSame([
            'methodId' => $setup['free']->id, 'methodType' => 'fixed_shipping', 'displayName' => 'Fixed shipping', 'currency' => 'USD',
            'transitDays' => null, 'deliveryDate' => null, 'serviceType' => 'free_shipping', 'isFedex' => false,
            'totalCharge' => 35.0, 'shippingCharge' => 25.0, 'handlingFee' => 10.0, 'showHandlingFeeSeparately' => true,
        ], $api);

        // FedEx keeps its fee: carrier charge + fixed cost + $10.
        $ground = ShippingRateService::responseRate($rates[$setup['fedex']->id.'|FEDEX_GROUND']);
        $express = ShippingRateService::responseRate($rates[$setup['fedex']->id.'|FEDEX_EXPRESS_SAVER']);
        $this->assertSame([49.77, 10.0, 59.77], [$ground['shippingCharge'], $ground['handlingFee'], $ground['totalCharge']]);
        $this->assertSame([93.24, 10.0, 103.24], [$express['shippingCharge'], $express['handlingFee'], $express['totalCharge']]);

        // Exactly once on every rate: total = shipping + one fee.
        foreach ($rates as $rate) {
            $this->assertSame(10.0, $rate['breakdown']['handling_fee']);
            $this->assertSame($rate['total_charge'], round($rate['shipping_charge'] + $rate['handling_fee'], 2));
        }

        // Cart save-rate and order placement quote the selected rate to the same amount.
        $this->assertSame(35.0, $this->usQuote($cart, $setup['free']->id, 'free_shipping'));
        $this->assertSame(59.77, $this->usQuote($cart, $setup['fedex']->id, 'FEDEX_GROUND'));

        // A per-shipment fee is not multiplied by quantity.
        $this->assertSame(85.0, $this->usRates([[$fixed, 3], [$regular, 1]])[$setup['free']->id.'|free_shipping']['total_charge']);

        // Without the fixed-cost product the Free Shipping rate is genuinely
        // free: its own label, $0 shipping + $10 fee.
        $free = ShippingRateService::responseRate($this->usRates([[$regular, 1]])[$setup['free']->id.'|free_shipping']);
        $this->assertSame(['free_shipping', 'Free shipping', 0.0, 10.0, 10.0], [$free['methodType'], $free['displayName'], $free['shippingCharge'], $free['handlingFee'], $free['totalCharge']]);

        // A Free Shipping method that waives fixed costs stays free (+ fee).
        $setup['free']->update(['exclude_fixed_shipping_products' => false]);
        $waived = $this->usRates($cart)[$setup['free']->id.'|free_shipping'];
        $this->assertSame(['free_shipping', 'Free shipping', 10.0, 0.0], [$waived['method_type'], $waived['display_name'], $waived['total_charge'], $waived['breakdown']['fixed_product_charge']]);
    }

    public function test_per_method_fees_apply_each_methods_own_fee_including_free_shipping(): void
    {
        $setup = $this->usZone(['handling_fee_type' => 'per_method', 'show_handling_fee_separately' => true]);
        $setup['free']->update(['handling_fee_amount' => 4, 'handling_fee_amount_type' => 'fixed']);
        $flat = $this->method($setup['zone'], ['method_type' => 'flat_rate', 'display_name' => 'Flat', 'flat_rate_amount' => 20, 'flat_rate_type' => 'per_order', 'sort_order' => 3,
            'handling_fee_amount' => 10, 'handling_fee_amount_type' => 'percentage']);
        FedexConfiguration::query()->update(['is_connected' => false]);
        $fixed = $this->product(['price' => 40, 'fixed_shipping_cost' => 25]);
        $regular = $this->product(['price' => 30]);
        $cart = [[$fixed, 1], [$regular, 1]];

        $rates = $this->usRates($cart);
        $fixedRate = $rates[$setup['free']->id.'|free_shipping'];
        $this->assertSame('fixed_shipping', $fixedRate['method_type']);
        $this->assertSame(['method_charge' => 0.0, 'fixed_product_charge' => 25.0, 'handling_fee' => 4.0], $fixedRate['breakdown']);
        // Percentage of the method's own charge (20), never of the fixed cost.
        $this->assertSame(['method_charge' => 20.0, 'fixed_product_charge' => 25.0, 'handling_fee' => 2.0], $rates[$flat->id.'|flat_rate']['breakdown']);
        $this->assertSame(29.0, $this->usQuote($cart, $setup['free']->id, 'free_shipping'));

        // Fixed-only cart: the one Fixed shipping option carries the free method's own fee.
        $only = $this->usRates([[$fixed, 1]]);
        $this->assertCount(1, $only);
        $this->assertSame(['fixed_shipping', 'Fixed shipping', 29.0], [current($only)['method_type'], current($only)['display_name'], current($only)['total_charge']]);

        // A percentage fee on Free Shipping has no method charge to apply to.
        $setup['free']->update(['handling_fee_amount_type' => 'percentage']);
        $this->assertSame(0.0, $this->usRates([[$regular, 1]])[$setup['free']->id.'|free_shipping']['total_charge']);
    }

    public function test_none_suppresses_every_fee_and_pickup_and_ship_on_my_own_keep_their_rules(): void
    {
        $setup = $this->usZone(['handling_fee_type' => 'none', 'handling_fee_amount' => 10, 'handling_fee_amount_type' => 'fixed']);
        $setup['free']->update(['handling_fee_amount' => 4, 'handling_fee_amount_type' => 'fixed']);
        $pickup = $this->method($setup['zone'], ['method_type' => 'pickup_in_store', 'display_name' => 'Pickup', 'sort_order' => 4, 'handling_fee_amount' => 1.5, 'handling_fee_amount_type' => 'fixed']);
        $label = $this->method($setup['zone'], ['method_type' => 'custom_label', 'display_name' => 'Ship on my own', 'sort_order' => 5, 'handling_fee_amount' => 3, 'handling_fee_amount_type' => 'fixed']);
        $this->usCarrier();
        $fixed = $this->product(['price' => 40, 'fixed_shipping_cost' => 25]);
        $regular = $this->product(['price' => 30]);
        $cart = [[$fixed, 1], [$regular, 1]];

        $rates = $this->usRates($cart);
        foreach ($rates as $rate) {
            $this->assertSame(0.0, $rate['breakdown']['handling_fee'], $rate['display_name']);
        }
        $this->assertSame(['fixed_shipping', 25.0], [$rates[$setup['free']->id.'|free_shipping']['method_type'], $rates[$setup['free']->id.'|free_shipping']['total_charge']]);
        $this->assertSame(49.77, $rates[$setup['fedex']->id.'|FEDEX_GROUND']['total_charge']);

        // Single mode: the zone fee on Free Shipping and FedEx; Pickup keeps
        // its own fixed fee, Ship on my own charges nothing.
        $setup['zone']->update(['handling_fee_type' => 'single']);
        $rates = $this->usRates($cart);
        $this->assertSame(35.0, $rates[$setup['free']->id.'|free_shipping']['total_charge']);
        $this->assertSame(59.77, $rates[$setup['fedex']->id.'|FEDEX_GROUND']['total_charge']);
        $this->assertSame(1.5, $rates[$pickup->id.'|pickup_in_store']['breakdown']['handling_fee']);
        $this->assertSame('pickup_in_store', $rates[$pickup->id.'|pickup_in_store']['method_type']);
        $this->assertSame(0.0, $rates[$label->id.'|custom_label']['total_charge']);
        $this->assertSame('custom_label', $rates[$label->id.'|custom_label']['method_type']);
    }

    // ------------------------------------------------- response shape

    public function test_rate_keys_are_unchanged(): void
    {
        $this->typicalZone();
        $fixed = $this->product(['fixed_shipping_cost' => 11.3685]);
        $this->fedex->shouldNotReceive('getRates');

        $rate = ShippingRateService::responseRate($this->rates([[$fixed, 1]])['rates'][0]);

        $this->assertSame([
            'methodId', 'methodType', 'displayName', 'currency', 'transitDays', 'deliveryDate',
            'serviceType', 'isFedex', 'totalCharge', 'shippingCharge', 'handlingFee', 'showHandlingFeeSeparately',
        ], array_keys($rate));
    }
}
