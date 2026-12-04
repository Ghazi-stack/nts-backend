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

    public function test_excluding_fixed_shipping_products_from_the_condition_subtotal_keeps_their_charges(): void
    {
        $zone = $this->zone();
        $including = $this->method($zone, ['method_type' => 'free_shipping', 'free_shipping_min_order' => 50]);
        $excluding = $this->method($zone, ['method_type' => 'free_shipping', 'free_shipping_min_order' => 50, 'exclude_fixed_shipping_products' => true]);
        $normal = $this->product(['price' => 30]);
        $fixed = $this->product(['price' => 30, 'fixed_shipping_cost' => 4]);

        $response = $this->rates([[$normal, 1], [$fixed, 1]]); // subtotal 60, fixed value 30
        $rate = $this->rateFor($response, $including->id);
        $this->assertSame(4.0, $rate['total_charge'], 'Free method shipping, fixed product still charged.');
        $this->assertNull($this->rateFor($response, $excluding->id), 'Without the fixed product the subtotal is 30 < 50.');
    }

    public function test_discounted_and_excluded_subtotal_combine_proportionally(): void
    {
        $zone = $this->zone();
        $ranges = [['from' => 0, 'up_to' => 24.99, 'cost' => 8], ['from' => 25, 'up_to' => 1000, 'cost' => 3]];
        $both = $this->method($zone, [
            'method_type' => 'flat_rate_weight', 'charge_shipping_by' => 'by_order_total', 'ranges' => $ranges,
            'use_discounted_subtotal' => true, 'exclude_fixed_shipping_products' => true,
        ]);
        $normal = $this->product(['price' => 40]);
        $fixed = $this->product(['price' => 40, 'fixed_shipping_cost' => 1]);

        // Subtotal 80, discount 40 => 40; minus the fixed product's half => 20 => range 8, plus fixed 1.
        $rate = $this->rateFor($this->rates([[$normal, 1], [$fixed, 1]], 40.0), $both->id);
        $this->assertSame(9.0, $rate['total_charge']);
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
        $this->assertSame(3.0, $this->rateFor($response, $free->id)['total_charge'], 'The fee applies to every method.');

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
        $zone = $this->zone(['handling_fee_type' => 'per_method', 'handling_fee_amount' => 10, 'handling_fee_amount_type' => 'percentage', 'show_handling_fee_separately' => true]);
        $cheap = $this->flat($zone, 5);
        $dear = $this->flat($zone, 20);
        $fixed = $this->product(['fixed_shipping_cost' => 10]);
        $normal = $this->product([]);

        $response = $this->rates([[$normal, 1], [$fixed, 1]]);
        // (5 + 10 fixed) * 10% = 1.5 ; (20 + 10) * 10% = 3
        $this->assertSame(16.5, $this->rateFor($response, $cheap->id)['total_charge']);
        $this->assertSame(1.5, $this->rateFor($response, $cheap->id)['handling_fee']);
        $this->assertSame(33.0, $this->rateFor($response, $dear->id)['total_charge']);
    }

    public function test_single_percentage_fee_is_a_share_of_the_merchandise_subtotal(): void
    {
        $zone = $this->zone(['handling_fee_type' => 'single', 'handling_fee_amount' => 5, 'handling_fee_amount_type' => 'percentage']);
        $a = $this->flat($zone, 5);
        $b = $this->flat($zone, 20);
        $p = $this->product(['price' => 30]);

        $response = $this->rates([[$p, 2]]); // 5% of 60 = 3 on both
        $this->assertSame(8.0, $this->rateFor($response, $a->id)['total_charge']);
        $this->assertSame(23.0, $this->rateFor($response, $b->id)['total_charge']);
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
        $fixed = $this->product(['fixed_shipping_cost' => 5]);

        $this->convertCalls = 0;
        $rate = $this->rateFor($this->rates([[$fixed, 1]], 0.0, 'GBP'), $flat->id);

        // USD: method 0 (only a fixed product) + fixed 5 + fee 2.5 = 7.5 => GBP 6.0
        $this->assertSame(6.0, $rate['total_charge']);
        $this->assertSame('GBP', $rate['currency']);
        $this->assertSame(2.0, $rate['handling_fee']);
        $this->assertSame(4.0, $rate['shipping_charge']);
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
        $zone = $this->zone(['handling_fee_type' => 'per_method', 'handling_fee_amount' => 10, 'handling_fee_amount_type' => 'percentage', 'show_handling_fee_separately' => true]);
        $fedexMethod = $this->method($zone, ['method_type' => 'fedex_realtime']);
        FedexConfiguration::unguarded(fn () => FedexConfiguration::create(['shipping_method_id' => $fedexMethod->id, 'client_id' => 'x', 'account_number' => 'x', 'is_connected' => true]));
        $normal = $this->product(['weight' => 3]);
        $free = $this->product(['weight' => 40, 'free_shipping' => true]);
        $fixed = $this->product(['weight' => 10, 'fixed_shipping_cost' => 4]);

        $this->fedex->shouldReceive('getRates')->once()
            ->withArgs(fn ($config, array $shipment, $currency) => $shipment['total_weight'] === 3.0 && $currency === 'GBP')
            ->andReturn(['success' => true, 'rates' => [
                ['service_type' => 'FEDEX_GROUND', 'display_name' => 'Ground', 'total_charge' => 20.0, 'currency' => 'GBP'],
            ]]);

        $rate = $this->rateFor($this->rates([[$normal, 1], [$free, 1], [$fixed, 1]], 0.0, 'GBP'), $fedexMethod->id);
        // fixed 4 USD => 3.2 GBP; fee 10% of (20 + 3.2) = 2.32
        $this->assertSame('FEDEX_GROUND', $rate['service_type']);
        $this->assertSame(25.52, $rate['total_charge']);
        $this->assertSame(2.32, $rate['handling_fee']);
        $this->assertSame(['method_charge' => 20.0, 'fixed_product_charge' => 3.2, 'handling_fee' => 2.32], $rate['breakdown']);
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
        $this->assertSame(2.0, $quote->quote(self::STORE_ID, 'USD', [['product_id' => $p, 'quantity' => 2]], ['countryCode' => 'US'], $free->id)['total_charge']);

        // A merchandise discount can make the discounted-subtotal method unavailable.
        $this->expectException(RuntimeException::class);
        $quote->quote(self::STORE_ID, 'USD', [['product_id' => $p, 'quantity' => 2]], ['countryCode' => 'US'], $free->id, null, 20.0);
    }
}
