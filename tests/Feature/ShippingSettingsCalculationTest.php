<?php

namespace Tests\Feature;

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
use RuntimeException;
use Tests\TestCase;

/**
 * Runtime behaviour of every shipping setting, through the real
 * ShippingPackageBuilder + ShippingRateService (currency conversion and the
 * FedEx API are mocked; no network):
 *  - product rules: free_shipping, fixed_shipping_cost;
 *  - method: use_discounted_subtotal, exclude_fixed_shipping_products,
 *    free_shipping_min_order, flat per order / per item, ranges by weight /
 *    order total, default_shipping_cost (+ percentage rate_display_type);
 *  - zone: handling_fee_type / _amount / _amount_type and
 *    show_handling_fee_separately;
 *  - currency conversion, FedEx rates, store isolation.
 */
class ShippingSettingsCalculationTest extends TestCase
{
    private const STORE_ID = 4;
    private const OTHER_STORE_ID = 9;
    private const US = ['country_code' => 'US', 'state' => 'CA', 'postal_code' => '90210'];
    private const ORIGIN = ['postal_code' => '33139', 'country_code' => 'US', 'state' => 'FL', 'city' => 'Miami'];

    /** @var array<string, float> target currency => rate from USD */
    private array $fx = ['USD' => 1.0, 'GBP' => 0.8];
    private int $convertCalls = 0;
    private $fedex;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['database.connections.tenant' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('tenant');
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
            $table->boolean('free_shipping')->default(false);
            $table->decimal('fixed_shipping_cost', 10, 2)->nullable();
        });
        // No origin configured: the configured fallback origin is used.
        $schema->create('store_shipping_address', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id')->nullable();
            $table->boolean('is_active')->default(true);
        });

        $conversion = Mockery::mock(CurrencyConversionService::class);
        $conversion->shouldReceive('convert')->andReturnUsing(function (float $amount, string $from, string $to) {
            $this->convertCalls++;
            if (!isset($this->fx[$to])) {
                throw new RuntimeException('unavailable');
            }

            return round($amount * $this->fx[$to], 2);
        });
        $this->app->instance(CurrencyConversionService::class, $conversion);

        $this->fedex = Mockery::mock(FedExRateService::class);
        $this->app->instance(FedExRateService::class, $this->fedex);
    }

    // ------------------------------------------------------------ fixtures

    private function product(array $attrs, int $storeId = self::STORE_ID): int
    {
        return DB::connection('tenant')->table('products')->insertGetId(array_merge(
            ['store_id' => $storeId, 'name' => 'P', 'price' => 10, 'weight' => 1], $attrs
        ));
    }

    private function zone(array $attrs = [], int $storeId = self::STORE_ID): ShippingZone
    {
        return ShippingZone::create(array_merge([
            'store_id' => $storeId, 'name' => 'US', 'zone_type' => 'country', 'countries' => ['US'], 'is_active' => true,
        ], $attrs));
    }

    private function method(ShippingZone $zone, array $attrs): ShippingMethod
    {
        return ShippingMethod::create(array_merge([
            'store_id' => $zone->store_id, 'shipping_zone_id' => $zone->id, 'display_name' => 'M', 'is_active' => true,
        ], $attrs));
    }

    private function flat(ShippingZone $zone, float $amount, string $type = 'per_order', array $attrs = []): ShippingMethod
    {
        return $this->method($zone, array_merge(['method_type' => 'flat_rate', 'flat_rate_amount' => $amount, 'flat_rate_type' => $type], $attrs));
    }

    /** @param array<int, array{0:int,1:int}> $lines [productId, quantity] */
    private function rates(array $lines, float $discount = 0.0, string $currency = 'USD', int $storeId = self::STORE_ID): array
    {
        $package = app(ShippingPackageBuilder::class)->build(
            $storeId,
            array_map(fn ($l) => ['product_id' => $l[0], 'quantity' => $l[1]], $lines),
            $discount
        );

        return app(ShippingRateService::class)->getCheckoutShippingRates(self::US, $package, $storeId, self::ORIGIN, $currency);
    }

    private function rateFor(array $response, int $methodId): ?array
    {
        foreach ($response['rates'] ?? [] as $rate) {
            if ((int) $rate['method_id'] === $methodId) {
                return $rate;
            }
        }

        return null;
    }

    // ------------------------------------------------------- baseline

    public function test_without_new_settings_rates_are_unchanged_and_carry_a_breakdown(): void
    {
        $zone = $this->zone();
        $perOrder = $this->flat($zone, 7.5);
        $perItem = $this->flat($zone, 2, 'per_item');
        $p = $this->product(['price' => 20]);

        $response = $this->rates([[$p, 3]]);

        $this->assertTrue($response['success']);
        $rate = $this->rateFor($response, $perOrder->id);
        $this->assertSame(7.5, $rate['total_charge']);
        $this->assertSame(7.5, $rate['shipping_charge']);
        $this->assertSame(0.0, $rate['handling_fee']);
        $this->assertFalse($rate['show_handling_fee_separately']);
        $this->assertSame(['method_charge' => 7.5, 'fixed_product_charge' => 0.0, 'handling_fee' => 0.0], $rate['breakdown']);
        $this->assertSame(6.0, $this->rateFor($response, $perItem->id)['total_charge']);
    }

    // --------------------------------------------- use_discounted_subtotal

    public function test_free_shipping_minimum_uses_the_discounted_subtotal_only_when_enabled(): void
    {
        $zone = $this->zone();
        $plain = $this->method($zone, ['method_type' => 'free_shipping', 'free_shipping_min_order' => 50]);
        $discounted = $this->method($zone, ['method_type' => 'free_shipping', 'free_shipping_min_order' => 50, 'use_discounted_subtotal' => true]);
        $p = $this->product(['price' => 30]);

        // Subtotal 60, discount 15 => discounted 45 (< 50).
        $response = $this->rates([[$p, 2]], 15.0);
        $this->assertSame(0.0, $this->rateFor($response, $plain->id)['total_charge']);
        $this->assertNull($this->rateFor($response, $discounted->id), 'Discounted subtotal is below the minimum.');

        // Without a discount both qualify.
        $this->assertNotNull($this->rateFor($this->rates([[$p, 2]]), $discounted->id));
    }

    public function test_order_total_ranges_use_the_discounted_subtotal_when_enabled(): void
    {
        $zone = $this->zone();
        $ranges = [['from' => 0, 'up_to' => 49.99, 'cost' => 9], ['from' => 50, 'up_to' => 1000, 'cost' => 4]];
        $plain = $this->method($zone, ['method_type' => 'flat_rate_weight', 'charge_shipping_by' => 'by_order_total', 'ranges' => $ranges]);
        $discounted = $this->method($zone, ['method_type' => 'flat_rate_weight', 'charge_shipping_by' => 'by_order_total', 'ranges' => $ranges, 'use_discounted_subtotal' => true]);
        $p = $this->product(['price' => 30]);

        $response = $this->rates([[$p, 2]], 20.0); // 60 vs discounted 40
        $this->assertSame(4.0, $this->rateFor($response, $plain->id)['total_charge']);
        $this->assertSame(9.0, $this->rateFor($response, $discounted->id)['total_charge']);
    }

    // --------------------------------- fixed shipping products / exclusion

    public function test_fixed_shipping_products_are_charged_their_cost_and_not_by_the_method(): void
    {
        $zone = $this->zone();
        $perItem = $this->flat($zone, 2, 'per_item');
        $normal = $this->product(['price' => 10]);
        $fixed = $this->product(['price' => 10, 'fixed_shipping_cost' => 5]);

        // Method charges 2 x 2 normal items; the fixed product adds 5 x 1.
        $rate = $this->rateFor($this->rates([[$normal, 2], [$fixed, 1]]), $perItem->id);
        $this->assertSame(9.0, $rate['total_charge']);
        $this->assertSame(['method_charge' => 4.0, 'fixed_product_charge' => 5.0, 'handling_fee' => 0.0], $rate['breakdown']);
    }

    public function test_fixed_cost_products_count_toward_the_free_threshold_and_the_flag_keeps_their_charges(): void
    {
        $zone = $this->zone();
        $including = $this->method($zone, ['method_type' => 'free_shipping', 'free_shipping_min_order' => 50]);
        $excluding = $this->method($zone, ['method_type' => 'free_shipping', 'free_shipping_min_order' => 50, 'exclude_fixed_shipping_products' => true]);
        $normal = $this->product(['price' => 30]);
        $fixed = $this->product(['price' => 30, 'fixed_shipping_cost' => 4]);

        // Subtotal 60 (both products' prices count) >= 50: both methods qualify.
        $response = $this->rates([[$normal, 1], [$fixed, 1]]);
        $this->assertSame(0.0, $this->rateFor($response, $including->id)['total_charge'], 'The whole cart ships free.');
        $this->assertSame(4.0, $this->rateFor($response, $excluding->id)['total_charge'], 'Fixed-cost product is excluded from free shipping and pays its fixed cost.');
    }

    public function test_discounted_subtotal_includes_fixed_cost_products(): void
    {
        $zone = $this->zone();
        $ranges = [['from' => 0, 'up_to' => 24.99, 'cost' => 8], ['from' => 25, 'up_to' => 1000, 'cost' => 3]];
        $both = $this->method($zone, [
            'method_type' => 'flat_rate_weight', 'charge_shipping_by' => 'by_order_total', 'ranges' => $ranges,
            'use_discounted_subtotal' => true, 'exclude_fixed_shipping_products' => true,
        ]);
        $normal = $this->product(['price' => 40]);
        $fixed = $this->product(['price' => 40, 'fixed_shipping_cost' => 1]);

        // Subtotal 80, discount 40 => 40 => range 3, plus the fixed product's 1.
        $rate = $this->rateFor($this->rates([[$normal, 1], [$fixed, 1]], 40.0), $both->id);
        $this->assertSame(4.0, $rate['total_charge']);
    }

    // -------------------------------------------------- product free shipping

    public function test_free_shipping_products_add_no_weight_count_or_charge(): void
    {
        $zone = $this->zone();
        $perItem = $this->flat($zone, 3, 'per_item');
        $byWeight = $this->method($zone, ['method_type' => 'flat_rate_weight', 'charge_shipping_by' => 'by_weight',
            'ranges' => [['from' => 0, 'up_to' => 2, 'cost' => 5], ['from' => 2.01, 'up_to' => 100, 'cost' => 12]]]);
        $normal = $this->product(['weight' => 1]);
        $free = $this->product(['weight' => 50, 'free_shipping' => true]);

        $response = $this->rates([[$normal, 1], [$free, 4]]);
        $this->assertSame(3.0, $this->rateFor($response, $perItem->id)['total_charge']);
        $this->assertSame(5.0, $this->rateFor($response, $byWeight->id)['total_charge']);
    }

    public function test_cart_of_only_free_and_fixed_products_has_no_method_charge(): void
    {
        $zone = $this->zone();
        $perOrder = $this->flat($zone, 7.5);
        $freeMin = $this->method($zone, ['method_type' => 'free_shipping', 'free_shipping_min_order' => 100]);
        $free = $this->product(['price' => 20, 'free_shipping' => true]);
        $fixed = $this->product(['price' => 20, 'fixed_shipping_cost' => 2.5]);

        $response = $this->rates([[$free, 1], [$fixed, 2]]);
        $rate = $this->rateFor($response, $perOrder->id);
        $this->assertSame(5.0, $rate['total_charge']);
        $this->assertSame(0.0, $rate['breakdown']['method_charge']);
        $this->assertNull($this->rateFor($response, $freeMin->id), 'Free-shipping minimum still applies.');
    }

    // -------------------------------------------------------- default cost

    public function test_ranges_fall_back_to_the_default_cost_fixed_or_percentage(): void
    {
        $zone = $this->zone();
        $ranges = [['from' => 0, 'up_to' => 10, 'cost' => 4]];
        $noDefault = $this->method($zone, ['method_type' => 'flat_rate_weight', 'charge_shipping_by' => 'by_order_total', 'ranges' => $ranges]);
        $fixedDefault = $this->method($zone, ['method_type' => 'flat_rate_weight', 'charge_shipping_by' => 'by_order_total', 'ranges' => $ranges, 'default_shipping_cost' => 15]);
        $percentDefault = $this->method($zone, ['method_type' => 'flat_rate_weight', 'charge_shipping_by' => 'by_order_total', 'ranges' => $ranges,
            'default_shipping_cost' => 10, 'rate_display_type' => 'percentage']);
        $p = $this->product(['price' => 45]);

        $response = $this->rates([[$p, 1]]);
        $this->assertNull($this->rateFor($response, $noDefault->id));
        $this->assertSame(15.0, $this->rateFor($response, $fixedDefault->id)['total_charge']);
        $this->assertSame(4.5, $this->rateFor($response, $percentDefault->id)['total_charge']);
    }

    // ----------------------------------------------------------- handling

    public function test_single_fixed_handling_fee_is_added_once_and_shown_separately_only_when_enabled(): void
    {
        $zone = $this->zone(['handling_fee_type' => 'single', 'handling_fee_amount' => 3, 'handling_fee_amount_type' => 'fixed', 'show_handling_fee_separately' => true]);
        $flat = $this->flat($zone, 7.5);
        $free = $this->method($zone, ['method_type' => 'free_shipping']);
        $p = $this->product([]);

        $response = $this->rates([[$p, 1]]);
        $rate = $this->rateFor($response, $flat->id);
        $this->assertSame(10.5, $rate['total_charge']);
        $this->assertSame(7.5, $rate['shipping_charge']);
        $this->assertSame(3.0, $rate['handling_fee']);
        $this->assertTrue($rate['show_handling_fee_separately']);
        $freeRate = $this->rateFor($response, $free->id);
        $this->assertSame(3.0, $freeRate['total_charge'], 'Free shipping receives the zone handling fee too.');
        $this->assertSame(0.0, $freeRate['shipping_charge']);
        $this->assertSame(3.0, $freeRate['handling_fee']);

        // Included in the shipping amount: same total, no separate fee.
        $zone->update(['show_handling_fee_separately' => false]);
        $rate = $this->rateFor($this->rates([[$p, 1]]), $flat->id);
        $this->assertSame(10.5, $rate['total_charge']);
        $this->assertSame(10.5, $rate['shipping_charge']);
        $this->assertSame(0.0, $rate['handling_fee']);
        $this->assertSame(3.0, $rate['breakdown']['handling_fee']);
    }

    public function test_per_method_percentage_fee_follows_each_method_charge(): void
    {
        $zone = $this->zone(['handling_fee_type' => 'per_method', 'show_handling_fee_separately' => true]);
        $cheap = $this->flat($zone, 5);
        $cheap->update(['handling_fee_amount' => 10, 'handling_fee_amount_type' => 'percentage']);
        $dear = $this->flat($zone, 20);
        $dear->update(['handling_fee_amount' => 10, 'handling_fee_amount_type' => 'percentage']);
        $fixed = $this->product(['fixed_shipping_cost' => 10]);
        $normal = $this->product([]);

        $response = $this->rates([[$normal, 1], [$fixed, 1]]);
        // (5 + 10 fixed) * 10% = 1.5 ; (20 + 10) * 10% = 3
        $this->assertSame(15.5, $this->rateFor($response, $cheap->id)['total_charge']);
        $this->assertSame(0.5, $this->rateFor($response, $cheap->id)['handling_fee']);
        $this->assertSame(32.0, $this->rateFor($response, $dear->id)['total_charge']);
    }

    public function test_none_mode_overrides_method_fees_for_all_methods_and_checkout_quotes(): void
    {
        $zone = $this->zone([
            'handling_fee_type' => 'none',
            // A stale display flag must not expose a separate fee line either.
            'show_handling_fee_separately' => true,
        ]);
        $fixed = $this->flat($zone, 7, 'per_order', [
            'handling_fee_amount' => 4,
            'handling_fee_amount_type' => 'fixed',
        ]);
        $percentage = $this->flat($zone, 10, 'per_order', [
            'handling_fee_amount' => 10,
            'handling_fee_amount_type' => 'percentage',
        ]);
        $pickup = $this->method($zone, [
            'method_type' => 'pickup_in_store',
            'handling_fee_amount' => 3,
            'handling_fee_amount_type' => 'fixed',
        ]);
        $fedexMethod = $this->method($zone, [
            'method_type' => 'fedex_realtime',
            'handling_fee_amount' => 10,
            'handling_fee_amount_type' => 'percentage',
        ]);
        FedexConfiguration::unguarded(fn () => FedexConfiguration::create([
            'shipping_method_id' => $fedexMethod->id,
            'client_id' => 'x',
            'account_number' => 'x',
            'is_connected' => true,
        ]));
        $this->fedex->shouldReceive('getRates')->twice()->andReturn([
            'success' => true,
            'rates' => [[
                'service_type' => 'FEDEX_GROUND',
                'display_name' => 'Ground',
                'total_charge' => 20.0,
                'currency' => 'USD',
            ]],
        ]);
        $product = $this->product(['price' => 25, 'weight' => 2]);

        $response = $this->rates([[$product, 4]]);
        foreach ([$fixed, $percentage, $pickup, $fedexMethod] as $method) {
            $rate = $this->rateFor($response, $method->id);
            $this->assertNotNull($rate, 'Every active method in the zone remains available.');
            $this->assertSame(0.0, $rate['handling_fee']);
            $this->assertSame(0.0, $rate['breakdown']['handling_fee']);
            $this->assertFalse($rate['show_handling_fee_separately']);
        }
        $this->assertSame(7.0, $this->rateFor($response, $fixed->id)['total_charge']);
        $this->assertSame(10.0, $this->rateFor($response, $percentage->id)['total_charge']);
        $this->assertSame(0.0, $this->rateFor($response, $pickup->id)['total_charge']);
        $this->assertSame(20.0, $this->rateFor($response, $fedexMethod->id)['total_charge']);

        // Order calculation and placement use this same authoritative quote
        // service, so a client cannot reintroduce a method fee after rates load.
        $quote = app(CheckoutShippingQuoteService::class)->quote(
            self::STORE_ID,
            'USD',
            [['product_id' => $product, 'quantity' => 4]],
            self::US,
            $fixed->id
        );
        $this->assertSame(7.0, $quote['total_charge']);
        $this->assertSame(0.0, $quote['handling_fee']);
        $this->assertSame(0.0, $quote['breakdown']['handling_fee']);
    }

    public function test_single_percentage_fee_is_a_share_of_each_methods_shipping_charge(): void
    {
        $zone = $this->zone(['handling_fee_type' => 'single', 'handling_fee_amount' => 5, 'handling_fee_amount_type' => 'percentage']);
        $a = $this->flat($zone, 5);
        $b = $this->flat($zone, 20);
        $p = $this->product(['price' => 30]);

        // 5% of each method's own charge; the 60 subtotal never leaks in.
        $response = $this->rates([[$p, 2]]);
        $this->assertSame(5.25, $this->rateFor($response, $a->id)['total_charge']);
        $this->assertSame(21.0, $this->rateFor($response, $b->id)['total_charge']);
    }

    public function test_missing_invalid_or_zero_handling_configuration_adds_nothing(): void
    {
        $p = $this->product([]);
        foreach ([
            ['handling_fee_type' => 'none', 'handling_fee_amount' => 5],
            ['handling_fee_type' => 'single', 'handling_fee_amount' => null],
            ['handling_fee_type' => 'single', 'handling_fee_amount' => 0],
            ['handling_fee_type' => 'bogus', 'handling_fee_amount' => 5],
        ] as $i => $config) {
            ShippingZone::query()->delete();
            ShippingMethod::query()->delete();
            $flat = $this->flat($this->zone($config), 7.5);
            $this->assertSame(7.5, $this->rateFor($this->rates([[$p, 1]]), $flat->id)['total_charge'], (string) $i);
        }
    }

    // ---------------------------------------------------------- currency

    public function test_converted_rates_keep_parts_that_add_up_and_convert_once_per_method(): void
    {
        $zone = $this->zone(['handling_fee_type' => 'single', 'handling_fee_amount' => 2.5, 'show_handling_fee_separately' => true]);
        $flat = $this->flat($zone, 7.5);
        $normal = $this->product([]);
        $fixed = $this->product(['fixed_shipping_cost' => 5]);

        $this->convertCalls = 0;
        $rate = $this->rateFor($this->rates([[$normal, 1], [$fixed, 1]], 0.0, 'GBP'), $flat->id);

        // USD: method 7.5 + fixed 5 + fee 2.5 = 15 => GBP 12.0
        $this->assertSame(12.0, $rate['total_charge']);
        $this->assertSame('GBP', $rate['currency']);
        $this->assertSame(2.0, $rate['handling_fee']);
        $this->assertSame(10.0, $rate['shipping_charge']);
        $this->assertEqualsWithDelta($rate['total_charge'], array_sum($rate['breakdown']), 0.001);
        $this->assertSame(1, $this->convertCalls);
    }

    public function test_conversion_failure_returns_no_rates(): void
    {
        $this->flat($this->zone(['handling_fee_type' => 'single', 'handling_fee_amount' => 1]), 7.5);
        $response = $this->rates([[$this->product([]), 1]], 0.0, 'JPY');

        $this->assertFalse($response['success']);
        $this->assertSame('SHIPPING_CURRENCY_CONVERSION_FAILED', $response['code']);
        $this->assertSame([], $response['rates']);
    }

    // -------------------------------------------------------------- FedEx

    public function test_fedex_rates_get_fixed_product_charges_and_handling_with_carrier_weight_only(): void
    {
        $zone = $this->zone(['handling_fee_type' => 'per_method', 'show_handling_fee_separately' => true]);
        $fedexMethod = $this->method($zone, ['method_type' => 'fedex_realtime']);
        $fedexMethod->update(['handling_fee_amount' => 10, 'handling_fee_amount_type' => 'percentage']);
        FedexConfiguration::unguarded(fn () => FedexConfiguration::create(['shipping_method_id' => $fedexMethod->id, 'client_id' => 'x', 'account_number' => 'x', 'is_connected' => true]));
        $normal = $this->product(['weight' => 3]);
        $free = $this->product(['weight' => 40, 'free_shipping' => true]);
        $fixed = $this->product(['weight' => 10, 'fixed_shipping_cost' => 4]);

        $this->fedex->shouldReceive('getRates')->once()
            ->withArgs(fn ($config, array $shipment, $currency) => $shipment['total_weight'] === 3.0 && $currency === 'GBP')
            ->andReturn(['success' => true, 'rates' => [
                ['service_type' => 'FEDEX_GROUND', 'display_name' => 'Ground', 'total_charge' => 20.0, 'currency' => 'GBP'],
                ['service_type' => 'FEDEX_2_DAY', 'display_name' => '2Day', 'total_charge' => 40.0, 'currency' => 'GBP'],
            ]]);

        $allRates = array_values(array_filter(
            $this->rates([[$normal, 1], [$free, 1], [$fixed, 1]], 0.0, 'GBP')['rates'],
            fn ($rate) => (int) $rate['method_id'] === $fedexMethod->id
        ));
        // fixed 4 USD => 3.2 GBP; fee is 10% of the carrier charge only.
        $this->assertSame(['FEDEX_GROUND', 'FEDEX_2_DAY'], array_column($allRates, 'service_type'));
        $this->assertSame([25.2, 47.2], array_column($allRates, 'total_charge'));
        $this->assertSame([2.0, 4.0], array_column($allRates, 'handling_fee'));
        $this->assertSame([
            ['method_charge' => 20.0, 'fixed_product_charge' => 3.2, 'handling_fee' => 2.0],
            ['method_charge' => 40.0, 'fixed_product_charge' => 3.2, 'handling_fee' => 4.0],
        ], array_column($allRates, 'breakdown'));
    }

    public function test_fedex_fixed_fee_is_added_once_to_each_service_and_rate_response(): void
    {
        $zone = $this->zone(['handling_fee_type' => 'per_method', 'show_handling_fee_separately' => true]);
        $fedexMethod = $this->method($zone, [
            'method_type' => 'fedex_realtime',
            'handling_fee_amount' => 5,
            'handling_fee_amount_type' => 'fixed',
        ]);
        FedexConfiguration::unguarded(fn () => FedexConfiguration::create([
            'shipping_method_id' => $fedexMethod->id, 'client_id' => 'x', 'account_number' => 'x', 'is_connected' => true,
        ]));
        $carrierRates = [
            ['service_type' => 'FEDEX_GROUND', 'display_name' => 'Ground', 'total_charge' => 20.0, 'currency' => 'USD'],
            ['service_type' => 'FEDEX_2_DAY', 'display_name' => '2Day', 'total_charge' => 40.0, 'currency' => 'USD'],
        ];
        $this->fedex->shouldReceive('getRates')->twice()->andReturn(['success' => true, 'rates' => $carrierRates]);

        $rates = array_values(array_filter(
            $this->rates([[$this->product(['weight' => 2]), 1]])['rates'],
            fn ($rate) => (int) $rate['method_id'] === $fedexMethod->id
        ));

        $this->assertSame([25.0, 45.0], array_column($rates, 'total_charge'));
        $this->assertSame([5.0, 5.0], array_column($rates, 'handling_fee'));
        $this->assertSame([20.0, 40.0], array_column($rates, 'shipping_charge'));
        $this->assertSame([20.0, 40.0], array_column($carrierRates, 'total_charge'), 'The carrier response is not mutated or fee-adjusted in place.');

        $apiRate = ShippingRateService::responseRate($rates[0]);
        $this->assertSame(25.0, $apiRate['totalCharge']);
        $this->assertSame(20.0, $apiRate['shippingCharge']);
        $this->assertSame(5.0, $apiRate['handlingFee']);
        $this->assertTrue($apiRate['showHandlingFeeSeparately']);
        $this->assertArrayNotHasKey('handling_fee', $apiRate);

        $quote = app(CheckoutShippingQuoteService::class)->quote(
            self::STORE_ID,
            'USD',
            [['product_id' => $this->product(['weight' => 2]), 'quantity' => 1]],
            self::US,
            $fedexMethod->id,
            'FEDEX_GROUND'
        );
        $this->assertSame(25.0, $quote['total_charge']);
        $this->assertSame(5.0, $quote['handling_fee']);
        $this->assertSame(5.0, $quote['breakdown']['handling_fee']);
    }

    public function test_fedex_zero_method_fee_leaves_the_carrier_rate_unchanged(): void
    {
        $zone = $this->zone(['handling_fee_type' => 'per_method', 'show_handling_fee_separately' => true]);
        $fedexMethod = $this->method($zone, [
            'method_type' => 'fedex_realtime',
            'handling_fee_amount' => 0,
            'handling_fee_amount_type' => 'fixed',
        ]);
        FedexConfiguration::unguarded(fn () => FedexConfiguration::create([
            'shipping_method_id' => $fedexMethod->id, 'client_id' => 'x', 'account_number' => 'x', 'is_connected' => true,
        ]));
        $this->fedex->shouldReceive('getRates')->once()->andReturn(['success' => true, 'rates' => [
            ['service_type' => 'FEDEX_GROUND', 'display_name' => 'Ground', 'total_charge' => 20.0, 'currency' => 'USD'],
        ]]);

        $rate = $this->rateFor($this->rates([[$this->product(['weight' => 2]), 1]]), $fedexMethod->id);
        $this->assertSame(20.0, $rate['total_charge']);
        $this->assertSame(0.0, $rate['handling_fee']);
        $this->assertSame(0.0, $rate['breakdown']['handling_fee']);
    }

    public function test_fedex_is_not_called_when_no_product_needs_a_carrier_shipment(): void
    {
        $zone = $this->zone();
        $fedexMethod = $this->method($zone, ['method_type' => 'fedex_realtime', 'display_name' => 'FedEx']);
        FedexConfiguration::unguarded(fn () => FedexConfiguration::create(['shipping_method_id' => $fedexMethod->id, 'client_id' => 'x', 'account_number' => 'x', 'is_connected' => true]));
        $fixed = $this->product(['fixed_shipping_cost' => 6]);
        $this->fedex->shouldNotReceive('getRates');

        $rate = $this->rateFor($this->rates([[$fixed, 1]]), $fedexMethod->id);
        $this->assertSame('fedex_realtime', $rate['service_type']);
        $this->assertSame(6.0, $rate['total_charge']);
    }

    // --------------------------------------------------- integrity / tenancy

    public function test_another_stores_zone_methods_and_products_never_apply(): void
    {
        $ours = $this->flat($this->zone(), 7.5);
        $other = $this->zone(['handling_fee_type' => 'single', 'handling_fee_amount' => 50], self::OTHER_STORE_ID);
        $this->flat($other, 1);
        $foreignProduct = $this->product(['fixed_shipping_cost' => 99], self::OTHER_STORE_ID);

        $rates = $this->rates([[$this->product([]), 1]])['rates'];
        $this->assertCount(1, $rates);
        $this->assertSame($ours->id, $rates[0]['method_id']);
        $this->assertSame(7.5, $rates[0]['total_charge']);

        $this->expectException(RuntimeException::class);
        $this->rates([[$foreignProduct, 1]]);
    }

    public function test_package_builder_uses_store_prices_and_discount_never_below_zero(): void
    {
        $sale = $this->product(['price' => 50, 'sale_price' => 40, 'weight' => 2]);
        $builder = app(ShippingPackageBuilder::class);

        $package = $builder->build(self::STORE_ID, [['productId' => $sale, 'quantity' => 2]], 500);
        // products.price is the selling price; sale_price is an internal field.
        $this->assertSame(100.0, $package['order_total']);
        $this->assertSame(4.0, $package['total_weight']);
        $this->assertSame(0.0, $package['discounted_order_total']);

        $this->assertSame(100.0, $builder->build(self::STORE_ID, [['product_id' => $sale, 'quantity' => 2]], 0, true)['order_total'], 'Dashboard list price.');

        $this->expectException(RuntimeException::class);
        $builder->build(self::STORE_ID, [['product_id' => $sale, 'quantity' => 0]]);
    }

    public function test_quote_service_applies_settings_and_ignores_nothing_from_the_client(): void
    {
        $zone = $this->zone(['handling_fee_type' => 'single', 'handling_fee_amount' => 2]);
        $free = $this->method($zone, ['method_type' => 'free_shipping', 'free_shipping_min_order' => 50, 'use_discounted_subtotal' => true]);
        $flat = $this->flat($zone, 7.5);
        $p = $this->product(['price' => 30]);
        $quote = app(CheckoutShippingQuoteService::class);

        // The server total (fee included) is returned; clients send only ids.
        $this->assertSame(9.5, $quote->quote(self::STORE_ID, 'USD', [['product_id' => $p, 'quantity' => 2]], ['countryCode' => 'US'], $flat->id)['total_charge']);
        // Free shipping: no shipping charge, the zone fee only.
        $this->assertSame(2.0, $quote->quote(self::STORE_ID, 'USD', [['product_id' => $p, 'quantity' => 2]], ['countryCode' => 'US'], $free->id)['total_charge']);

        // A merchandise discount can make the discounted-subtotal method unavailable.
        $this->expectException(RuntimeException::class);
        $quote->quote(self::STORE_ID, 'USD', [['product_id' => $p, 'quantity' => 2]], ['countryCode' => 'US'], $free->id, null, 20.0);
    }

    // ------------------------------------- BigCommerce-style rule scenarios

    public function test_free_shipping_over_100_is_inclusive_at_the_threshold(): void
    {
        $zone = $this->zone();
        $free = $this->method($zone, ['method_type' => 'free_shipping', 'free_shipping_min_order' => 100]);
        $p = $this->product(['price' => 25]);
        $cent = $this->product(['price' => 99.99]);

        $this->assertNull($this->rateFor($this->rates([[$cent, 1]]), $free->id), '99.99 < 100');
        $this->assertSame(0.0, $this->rateFor($this->rates([[$p, 4]]), $free->id)['total_charge'], 'exactly 100 qualifies');
        $this->assertSame(0.0, $this->rateFor($this->rates([[$p, 6]]), $free->id)['total_charge'], '150 qualifies');
    }

    public function test_free_shipping_on_the_discounted_subtotal(): void
    {
        $zone = $this->zone();
        $discounted = $this->method($zone, ['method_type' => 'free_shipping', 'free_shipping_min_order' => 100, 'use_discounted_subtotal' => true]);
        $gross = $this->method($zone, ['method_type' => 'free_shipping', 'free_shipping_min_order' => 100]);
        $p = $this->product(['price' => 60]);

        $response = $this->rates([[$p, 2]], 30.0); // 120 - 30 = 90
        $this->assertNull($this->rateFor($response, $discounted->id), '90 after discount < 100');
        $this->assertSame(0.0, $this->rateFor($response, $gross->id)['total_charge'], '120 before discount >= 100');
    }

    public function test_fixed_cost_product_price_reaches_the_threshold_but_its_cost_is_still_charged_when_excluded(): void
    {
        $zone = $this->zone();
        $free = $this->method($zone, ['method_type' => 'free_shipping', 'free_shipping_min_order' => 100, 'exclude_fixed_shipping_products' => true]);
        $normal = $this->product(['price' => 40]);
        $fixed = $this->product(['price' => 70, 'fixed_shipping_cost' => 12]);

        // 40 alone does not qualify; 40 + 2 x 70 = 180 does, the fixed product pays 12 x 2.
        $this->assertNull($this->rateFor($this->rates([[$normal, 1]]), $free->id));
        $rate = $this->rateFor($this->rates([[$normal, 1], [$fixed, 2]]), $free->id);
        $this->assertSame(24.0, $rate['total_charge']);
        $this->assertSame(['method_charge' => 0.0, 'fixed_product_charge' => 24.0, 'handling_fee' => 0.0], $rate['breakdown']);
    }

    public function test_flat_rate_per_item_and_per_order_are_independent(): void
    {
        $zone = $this->zone();
        $perItem = $this->flat($zone, 34, 'per_item');
        $perOrder = $this->flat($zone, 34);
        $p = $this->product(['price' => 75.61]);

        $one = $this->rates([[$p, 1]]);
        $this->assertSame(34.0, $this->rateFor($one, $perItem->id)['total_charge']);
        $this->assertSame(34.0, $this->rateFor($one, $perOrder->id)['total_charge']);
        $three = $this->rates([[$p, 3]]);
        $this->assertSame(102.0, $this->rateFor($three, $perItem->id)['total_charge']);
        $this->assertSame(34.0, $this->rateFor($three, $perOrder->id)['total_charge']);
    }

    public function test_order_total_ranges_are_inclusive_and_the_default_applies_only_outside_them(): void
    {
        $zone = $this->zone();
        $method = $this->method($zone, [
            'method_type' => 'flat_rate_weight', 'charge_shipping_by' => 'by_order_total', 'default_shipping_cost' => 30,
            'ranges' => [['from' => 601, 'up_to' => 701, 'cost' => 600]],
        ]);
        // The matching range's cost alone (From and Up To inclusive); the default alone outside every range.
        $cases = ['601' => 600.0, '700.99' => 600.0, '701' => 600.0, '701.01' => 30.0, '600.99' => 30.0, '50' => 30.0];
        foreach ($cases as $price => $expected) {
            $p = $this->product(['price' => (float) $price]);
            $this->assertSame($expected, $this->rateFor($this->rates([[$p, 1]]), $method->id)['total_charge'], "subtotal {$price}");
        }
    }

    public function test_order_total_range_default_as_a_percentage_of_the_discounted_subtotal(): void
    {
        $zone = $this->zone();
        $method = $this->method($zone, [
            'method_type' => 'flat_rate_weight', 'charge_shipping_by' => 'by_order_total', 'use_discounted_subtotal' => true,
            'default_shipping_cost' => 10, 'rate_display_type' => 'percentage',
            'ranges' => [['from' => 601, 'up_to' => 701, 'cost' => 600]],
        ]);
        $p = $this->product(['price' => 800]);

        // 800 - 100 = 700 -> range 600 only; 800 without discount -> no range, 10% default of 800 = 80.
        $this->assertSame(600.0, $this->rateFor($this->rates([[$p, 1]], 100.0), $method->id)['total_charge']);
        $this->assertSame(80.0, $this->rateFor($this->rates([[$p, 1]]), $method->id)['total_charge']);
    }

    public function test_invalid_ranges_are_ignored(): void
    {
        $zone = $this->zone();
        $method = $this->method($zone, [
            'method_type' => 'flat_rate_weight', 'charge_shipping_by' => 'by_order_total', 'default_shipping_cost' => 30,
            'ranges' => [
                ['from' => 0, 'cost' => 1],                         // no upper bound
                ['from' => 100, 'up_to' => 50, 'cost' => 2],        // inverted
                ['from' => 0, 'up_to' => 1000, 'cost' => 'abc'],    // non-numeric cost
            ],
        ]);
        $p = $this->product(['price' => 75]);

        $this->assertSame(30.0, $this->rateFor($this->rates([[$p, 1]]), $method->id)['total_charge']);
    }

    public function test_pickup_and_ship_on_my_own_are_zero_and_pickup_respects_is_active(): void
    {
        $zone = $this->zone(['handling_fee_type' => 'single', 'handling_fee_amount' => 10, 'handling_fee_amount_type' => 'percentage']);
        $label = $this->method($zone, ['method_type' => 'custom_label', 'display_name' => 'Ship on my own']);
        $pickup = $this->method($zone, ['method_type' => 'pickup_in_store', 'display_name' => 'Pickup']);
        $disabledPickup = $this->method($zone, ['method_type' => 'pickup_in_store', 'display_name' => 'Pickup 2', 'is_active' => false]);
        $normal = $this->product(['price' => 75.61]);
        $fixed = $this->product(['price' => 20, 'fixed_shipping_cost' => 9]);

        $response = $this->rates([[$normal, 10], [$fixed, 1]]);
        $this->assertSame(0.0, $this->rateFor($response, $label->id)['total_charge']);
        $this->assertSame(0.0, $this->rateFor($response, $pickup->id)['total_charge']);
        $this->assertNull($this->rateFor($response, $disabledPickup->id), 'A disabled pickup method is not offered.');

        // Fixed zone fee: still no charge on the no-charge methods.
        ShippingZone::query()->whereKey($zone->id)->update(['handling_fee_amount_type' => 'fixed']);
        $response = $this->rates([[$normal, 1]]);
        $this->assertSame(0.0, $this->rateFor($response, $label->id)['total_charge']);
        $this->assertSame(0.0, $this->rateFor($response, $pickup->id)['total_charge']);
    }

    public function test_pickup_uses_its_own_fixed_fee_without_zone_fee_or_percentage(): void
    {
        $zone = $this->zone(['handling_fee_type' => 'single', 'handling_fee_amount' => 25, 'handling_fee_amount_type' => 'percentage', 'show_handling_fee_separately' => true]);
        // Even a legacy/corrupt percentage marker is treated as fixed for Pickup.
        $pickup = $this->method($zone, ['method_type' => 'pickup_in_store', 'handling_fee_amount' => 5, 'handling_fee_amount_type' => 'percentage']);
        $rate = $this->rateFor($this->rates([[$this->product(['price' => 500]), 3]]), $pickup->id);

        $this->assertSame(0.0, $rate['breakdown']['method_charge']);
        $this->assertSame(0.0, $rate['breakdown']['fixed_product_charge']);
        $this->assertSame(5.0, $rate['handling_fee']);
        $this->assertSame(5.0, $rate['total_charge']);
    }

    public function test_rate_response_exposes_separate_checkout_amounts_in_camel_case(): void
    {
        $rate = ShippingRateService::responseRate([
            'total_charge' => 37.4, 'shipping_charge' => 34.0, 'handling_fee' => 3.4,
            'show_handling_fee_separately' => true, 'breakdown' => ['handling_fee' => 3.4],
        ]);

        $this->assertSame(37.4, $rate['totalCharge']);
        $this->assertArrayNotHasKey('total_charge', $rate);
        $this->assertSame(34.0, $rate['shippingCharge']);
        $this->assertSame(3.4, $rate['handlingFee']);
        $this->assertTrue($rate['showHandlingFeeSeparately']);
        $this->assertArrayNotHasKey('handling_fee', $rate);
    }

    /** The reported bug: a percentage zone fee added a share of the subtotal to every method. */
    public function test_the_subtotal_is_never_added_to_any_method(): void
    {
        $zone = $this->zone(['handling_fee_type' => 'single', 'handling_fee_amount' => 10, 'handling_fee_amount_type' => 'percentage']);
        $label = $this->method($zone, ['method_type' => 'custom_label']);
        $freight = $this->method($zone, [
            'method_type' => 'flat_rate_weight', 'charge_shipping_by' => 'by_order_total', 'default_shipping_cost' => 30,
            'ranges' => [['from' => 601, 'up_to' => 701, 'cost' => 600]],
        ]);
        $flat = $this->flat($zone, 34);
        $fedexMethod = $this->method($zone, ['method_type' => 'fedex_realtime']);
        FedexConfiguration::unguarded(fn () => FedexConfiguration::create(['shipping_method_id' => $fedexMethod->id, 'client_id' => 'x', 'account_number' => 'x', 'is_connected' => true]));
        $this->fedex->shouldReceive('getRates')->once()->andReturn(['success' => true, 'rates' => [
            ['service_type' => 'FEDEX_GROUND', 'display_name' => 'Ground', 'total_charge' => 19.11, 'currency' => 'USD'],
            ['service_type' => 'PRIORITY_OVERNIGHT', 'display_name' => 'Priority', 'total_charge' => 116.99, 'currency' => 'USD'],
        ]]);
        $p = $this->product(['price' => 75.61]);

        $response = $this->rates([[$p, 10]]); // subtotal 756.10: no range (>= 701), default 30
        $this->assertSame(0.0, $this->rateFor($response, $label->id)['total_charge']);
        $this->assertSame(33.0, $this->rateFor($response, $freight->id)['total_charge'], '30 + 10% of 30');
        $this->assertSame(37.4, $this->rateFor($response, $flat->id)['total_charge'], '34 + 10% of 34');

        $fedex = array_values(array_filter($response['rates'], fn ($r) => (int) $r['method_id'] === $fedexMethod->id));
        $this->assertCount(2, $fedex, 'Each FedEx service stays a separate option.');
        $this->assertSame(['FEDEX_GROUND', 'PRIORITY_OVERNIGHT'], array_column($fedex, 'service_type'));
        $this->assertSame([21.02, 128.69], array_column($fedex, 'total_charge'), 'carrier charge + 10% of it');
    }

    public function test_fedex_services_without_fees_return_the_carrier_charge_only(): void
    {
        $zone = $this->zone();
        $fedexMethod = $this->method($zone, ['method_type' => 'fedex_realtime']);
        FedexConfiguration::unguarded(fn () => FedexConfiguration::create(['shipping_method_id' => $fedexMethod->id, 'client_id' => 'x', 'account_number' => 'x', 'is_connected' => true]));
        $this->fedex->shouldReceive('getRates')->once()->andReturn(['success' => true, 'rates' => [
            ['service_type' => 'FEDEX_GROUND', 'display_name' => 'Ground', 'total_charge' => 19.11, 'currency' => 'USD'],
            ['service_type' => 'FEDEX_2_DAY', 'display_name' => '2Day', 'total_charge' => 48.5, 'currency' => 'USD'],
        ]]);
        $p = $this->product(['price' => 75.61]);

        $fedex = array_values(array_filter($this->rates([[$p, 1]])['rates'], fn ($r) => (int) $r['method_id'] === $fedexMethod->id));
        $this->assertSame([19.11, 48.5], array_column($fedex, 'total_charge'));
    }

    // ------------------------------------------ Estimated Freight Cost

    private const FREIGHT_TOTAL_RANGES = [
        ['from' => 1000, 'up_to' => 5000, 'cost' => 10],
        ['from' => 5001, 'up_to' => 10000, 'cost' => 20],
        ['from' => 10001, 'up_to' => 20000, 'cost' => 30],
    ];

    private const FREIGHT_WEIGHT_RANGES = [
        ['from' => 10, 'up_to' => 50, 'cost' => 10],
        ['from' => 50.01, 'up_to' => 100, 'cost' => 20],
        ['from' => 100.01, 'up_to' => 200, 'cost' => 30],
    ];

    private function freight(ShippingZone $zone, string $by, array $attrs = []): ShippingMethod
    {
        return $this->method($zone, array_merge([
            'method_type' => 'flat_rate_weight', 'display_name' => 'Estimated Freight Cost', 'charge_shipping_by' => $by,
            'ranges' => $by === 'by_order_total' ? self::FREIGHT_TOTAL_RANGES : self::FREIGHT_WEIGHT_RANGES,
        ], $attrs));
    }

    /** The store's Localization -> Physical Dimensions weight unit. */
    private function storeWeightUnit(string $unit): void
    {
        $this->app->scoped(\App\Services\StoreLocalization::class, fn () => new class($unit) extends \App\Services\StoreLocalization {
            public function __construct(private string $unit) {}

            public function settings(?int $storeId): array
            {
                $settings = \App\Models\LocalizationSetting::defaultSettings();
                $settings['physical_dimensions']['weight_unit'] = $this->unit;

                return $settings;
            }
        });
    }

    private function freightCharge(ShippingMethod $method, array $lines, float $discount = 0.0, string $currency = 'USD'): ?float
    {
        return $this->rateFor($this->rates($lines, $discount, $currency), $method->id)['total_charge'] ?? null;
    }

    public function test_freight_by_order_total_matches_inclusive_ranges_and_falls_back_to_a_fixed_default(): void
    {
        $method = $this->freight($this->zone(), 'by_order_total', ['default_shipping_cost' => 7]);

        $cases = [
            '1000' => 10.0, '5000' => 10.0,         // both limits of the first range
            '5001' => 20.0, '10000' => 20.0, '10001' => 30.0, '20000' => 30.0,
            '5000.5' => 7.0,                          // between two ranges
            '999.99' => 7.0,                          // below every range
            '20000.01' => 7.0,                        // above every range
        ];
        foreach ($cases as $price => $expected) {
            $p = $this->product(['price' => (float) $price]);
            $this->assertSame($expected, $this->freightCharge($method, [[$p, 1]]), "subtotal {$price}");
        }

        // Multiple products and quantities: 2 x 1500 + 3 x 1000 = 6000.
        $this->assertSame(20.0, $this->freightCharge($method, [[$this->product(['price' => 1500]), 2], [$this->product(['price' => 1000]), 3]]));
    }

    public function test_freight_by_order_total_uses_the_subtotal_selected_by_the_discount_checkbox(): void
    {
        $zone = $this->zone();
        $ranges = ['ranges' => [['from' => 1000, 'up_to' => 5000, 'cost' => 10]], 'default_shipping_cost' => 5, 'rate_display_type' => 'percentage'];
        $regular = $this->freight($zone, 'by_order_total', $ranges);
        $discounted = $this->freight($zone, 'by_order_total', $ranges + ['use_discounted_subtotal' => true]);
        $p = $this->product(['price' => 8000]);

        // 8,000, no matching range: 5% default = 400.
        $this->assertSame(400.0, $this->freightCharge($regular, [[$p, 1]]));
        $this->assertSame(400.0, $this->freightCharge($discounted, [[$p, 1]]));

        // 1,000 off (7,000): the percentage of each method's own subtotal.
        $response = $this->rates([[$p, 1]], 1000.0);
        $this->assertSame(400.0, $this->rateFor($response, $regular->id)['total_charge'], '5% of 8,000 (before discounts)');
        $this->assertSame(350.0, $this->rateFor($response, $discounted->id)['total_charge'], '5% of 7,000 (after discounts)');

        // 4,000 off (4,000): only the discounted method reaches the range.
        $response = $this->rates([[$p, 1]], 4000.0);
        $this->assertSame(400.0, $this->rateFor($response, $regular->id)['total_charge']);
        $this->assertSame(10.0, $this->rateFor($response, $discounted->id)['total_charge']);

        // Checkout / order placement quote the same amounts (with the discount).
        $quote = app(CheckoutShippingQuoteService::class);
        $lines = [['product_id' => $p, 'quantity' => 1]];
        $this->assertSame(10.0, $quote->quote(self::STORE_ID, 'USD', $lines, ['countryCode' => 'US'], $discounted->id, null, 4000.0)['total_charge']);
        $this->assertSame(400.0, $quote->quote(self::STORE_ID, 'USD', $lines, ['countryCode' => 'US'], $regular->id, null, 4000.0)['total_charge']);
    }

    public function test_freight_without_ranges_uses_the_default_and_without_either_is_not_offered(): void
    {
        $zone = $this->zone();
        $fixedTotal = $this->freight($zone, 'by_order_total', ['ranges' => [], 'default_shipping_cost' => 12]);
        $percentTotal = $this->freight($zone, 'by_order_total', ['ranges' => null, 'default_shipping_cost' => 10, 'rate_display_type' => 'percentage']);
        $fixedWeight = $this->freight($zone, 'by_weight', ['ranges' => [], 'default_shipping_cost' => 6]);
        $nothing = $this->freight($zone, 'by_weight', ['ranges' => []]);
        $noDefault = $this->freight($zone, 'by_weight');
        $p = $this->product(['price' => 250, 'weight' => 3]);

        $response = $this->rates([[$p, 2]]);
        $this->assertSame(12.0, $this->rateFor($response, $fixedTotal->id)['total_charge']);
        $this->assertSame(50.0, $this->rateFor($response, $percentTotal->id)['total_charge'], '10% of 500');
        $this->assertSame(6.0, $this->rateFor($response, $fixedWeight->id)['total_charge']);
        $this->assertNull($this->rateFor($response, $nothing->id), 'No ranges and no default: not offered.');
        $this->assertNull($this->rateFor($response, $noDefault->id), '6 lb is below every range and there is no default.');
    }

    public function test_freight_by_weight_matches_decimal_ranges_and_falls_back_to_a_fixed_default(): void
    {
        $zone = $this->zone();
        $method = $this->freight($zone, 'by_weight', ['default_shipping_cost' => 5]);
        $gapped = $this->freight($zone, 'by_weight', ['ranges' => [['from' => 0, 'up_to' => 10, 'cost' => 1], ['from' => 20, 'up_to' => 30, 'cost' => 3]], 'default_shipping_cost' => 2]);

        $cases = [
            '10' => 10.0, '50' => 10.0,               // both limits of the first range
            '50.01' => 20.0, '100' => 20.0, '100.01' => 30.0, '200' => 30.0,
            '9.99' => 5.0,                            // below every range
            '200.01' => 5.0,                          // above every range
            '0' => 5.0,                               // no weight: below every range
        ];
        foreach ($cases as $weight => $expected) {
            $p = $this->product(['price' => 10, 'weight' => (float) $weight]);
            $this->assertSame($expected, $this->freightCharge($method, [[$p, 1]]), "weight {$weight}");
        }

        // Between two ranges: the default.
        $this->assertSame(2.0, $this->freightCharge($gapped, [[$this->product(['weight' => 15]), 1]]));
        $this->assertSame(1.0, $this->freightCharge($gapped, [[$this->product(['weight' => 0]), 1]]), 'A range from 0 covers weightless products.');
        $this->assertSame(1.0, $this->freightCharge($gapped, [[$this->product(['weight' => null]), 1]]), 'Missing weight counts as 0.');

        // Quantities and several products: 2 x 25.5 + 3 x 0 = 51.
        $this->assertSame(20.0, $this->freightCharge($method, [[$this->product(['weight' => 25.5]), 2], [$this->product(['weight' => 0]), 3]]));

        // Only method-charged products are weighed (not free or fixed-cost ones).
        $heavyFree = $this->product(['weight' => 500, 'free_shipping' => true]);
        $this->assertSame(10.0, $this->freightCharge($method, [[$this->product(['weight' => 20]), 1], [$heavyFree, 1]]));
    }

    public function test_freight_by_weight_percentage_default_is_money_from_the_regular_subtotal(): void
    {
        // Percentage default by weight: a percentage of the order subtotal
        // (never of the weight); "use discounted subtotal" is By Order Total only.
        $method = $this->freight($this->zone(), 'by_weight', [
            'default_shipping_cost' => 10, 'rate_display_type' => 'percentage', 'use_discounted_subtotal' => true,
        ]);
        $p = $this->product(['price' => 200, 'weight' => 300]); // above every range

        $this->assertSame(20.0, $this->freightCharge($method, [[$p, 1]]));
        $this->assertSame(20.0, $this->freightCharge($method, [[$p, 1]], 50.0), '10% of 200, not of 150 or of the weight');
    }

    public function test_freight_weight_ranges_follow_the_store_weight_unit(): void
    {
        $zone = $this->zone();
        $method = $this->freight($zone, 'by_weight', ['default_shipping_cost' => 5]);
        $quote = fn (float $weight, ?string $unit) => $this->rateFor(app(ShippingRateService::class)->getCheckoutShippingRates(
            self::US,
            array_filter(['total_weight' => $weight, 'weight_unit' => $unit, 'order_total' => 100, 'item_count' => 1], fn ($v) => $v !== null),
            self::STORE_ID, self::ORIGIN, 'USD'
        ), $method->id)['total_charge'];

        // Kilogram store: ranges and product weights are kilograms.
        $this->storeWeightUnit('kg');
        $this->assertSame(10.0, $this->freightCharge($method, [[$this->product(['weight' => 50]), 1]]), '50 kg');
        $this->assertSame(10.0, $quote(50, null), 'A package without a unit is in the store unit.');
        $this->assertSame(10.0, $quote(110.23, 'LB'), '110.23 lb = 50.00 kg');
        $this->assertSame(20.0, $quote(110.27, 'LB'), '110.27 lb = 50.02 kg');

        // Pound store: the same ranges are pounds.
        $this->storeWeightUnit('lbs');
        $this->assertSame(10.0, $this->freightCharge($method, [[$this->product(['weight' => 50]), 1]]), '50 lb');
        $this->assertSame(30.0, $quote(50, 'KG'), '50 kg = 110.23 lb');
        $this->assertSame(10.0, $quote(50, 'LB'));
    }

    public function test_freight_handling_fee_follows_the_zone_mode_once_per_rate(): void
    {
        $zone = $this->zone(['handling_fee_type' => 'single', 'handling_fee_amount' => 3, 'handling_fee_amount_type' => 'fixed', 'show_handling_fee_separately' => true]);
        $method = $this->freight($zone, 'by_weight', ['default_shipping_cost' => 5, 'handling_fee_amount' => 50, 'handling_fee_amount_type' => 'percentage']);
        $p = $this->product(['price' => 10, 'weight' => 4]);

        // Single: the zone fee once, whatever the quantity (5 x 4 = 20 kg -> 10).
        $rate = $this->rateFor($this->rates([[$p, 5]]), $method->id);
        $this->assertSame([13.0, 10.0, 3.0], [$rate['total_charge'], $rate['shipping_charge'], $rate['handling_fee']]);
        $this->assertSame(['method_charge' => 10.0, 'fixed_product_charge' => 0.0, 'handling_fee' => 3.0], $rate['breakdown']);
        $rate = $this->rateFor($this->rates([[$p, 20]]), $method->id); // 80 -> 20
        $this->assertSame([23.0, 20.0, 3.0], [$rate['total_charge'], $rate['shipping_charge'], $rate['handling_fee']]);

        // Single percentage: of the freight charge.
        $zone->update(['handling_fee_amount_type' => 'percentage', 'handling_fee_amount' => 10]);
        $this->assertSame(22.0, $this->freightCharge($method, [[$p, 20]]));

        // Per method: the method's own fee (50% of 20), not the zone's.
        $zone->update(['handling_fee_type' => 'per_method']);
        $rate = $this->rateFor($this->rates([[$p, 20]]), $method->id);
        $this->assertSame([30.0, 20.0, 10.0], [$rate['total_charge'], $rate['shipping_charge'], $rate['handling_fee']]);

        // None: no fee at all.
        $zone->update(['handling_fee_type' => 'none']);
        $rate = $this->rateFor($this->rates([[$p, 20]]), $method->id);
        $this->assertSame([20.0, 20.0, 0.0], [$rate['total_charge'], $rate['shipping_charge'], $rate['handling_fee']]);

        // Fixed-cost products: their total is added once, and is no fee base.
        $zone->update(['handling_fee_type' => 'single', 'handling_fee_amount_type' => 'percentage', 'handling_fee_amount' => 10]);
        $fixed = $this->product(['price' => 10, 'weight' => 100, 'fixed_shipping_cost' => 7]);
        $rate = $this->rateFor($this->rates([[$p, 20], [$fixed, 2]]), $method->id);
        $this->assertSame(['method_charge' => 20.0, 'fixed_product_charge' => 14.0, 'handling_fee' => 2.0], $rate['breakdown']);
        $this->assertSame(36.0, $rate['total_charge']);
    }

    public function test_freight_ranges_are_matched_in_the_store_currency_and_converted_once(): void
    {
        $zone = $this->zone(['handling_fee_type' => 'single', 'handling_fee_amount' => 3, 'handling_fee_amount_type' => 'fixed', 'show_handling_fee_separately' => true]);
        $method = $this->freight($zone, 'by_order_total', ['default_shipping_cost' => 5, 'rate_display_type' => 'percentage']);
        // 1,100 USD is in the first range; its GBP value (880) would not be.
        $p = $this->product(['price' => 1100]);

        $rate = $this->rateFor($this->rates([[$p, 1]], 0.0, 'GBP'), $method->id);
        $this->assertSame('GBP', $rate['currency']);
        $this->assertSame(10.4, $rate['total_charge'], '(10 + 3) x 0.8');
        $this->assertSame(10.4, round($rate['shipping_charge'] + $rate['handling_fee'], 2));
        $this->assertSame(2.4, $rate['handling_fee']);

        // No range (25,000): 5% of the store-currency subtotal, then converted.
        $this->assertSame(1002.4, $this->freightCharge($method, [[$this->product(['price' => 25000]), 1]], 0.0, 'GBP'), '(1250 + 3) x 0.8');

        // Selection quotes the same converted amount.
        $quoted = app(CheckoutShippingQuoteService::class)->quote(self::STORE_ID, 'GBP', [['product_id' => $p, 'quantity' => 1]], ['countryCode' => 'US'], $method->id);
        $this->assertSame(10.4, $quoted['total_charge']);
    }

    public function test_freight_of_another_store_never_applies(): void
    {
        $ours = $this->freight($this->zone(), 'by_weight', ['default_shipping_cost' => 5]);
        $theirs = $this->freight($this->zone([], self::OTHER_STORE_ID), 'by_weight', ['default_shipping_cost' => 99]);

        $rates = $this->rates([[$this->product(['weight' => 20]), 1]])['rates'];
        $this->assertSame([$ours->id], array_map(fn ($r) => (int) $r['method_id'], $rates));
        $this->assertSame(10.0, $rates[0]['total_charge']);
        $this->assertNull($this->rateFor(['rates' => $rates], $theirs->id));
    }
}
