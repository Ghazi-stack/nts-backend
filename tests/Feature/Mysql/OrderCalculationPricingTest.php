<?php

namespace Tests\Feature\Mysql;

use App\Http\Controllers\api\Web\OrderController;
use App\Models\User;
use App\Services\CurrencyConversionService;
use App\Services\FedEx\ShippingRateService;
use App\Services\TenantCredentialResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\Support\MysqlIntegrationTestCase;

/**
 * Order calculation on MySQL 8.4 through the real order-calculate and
 * place-order code: the selling price is products.price, a real sale price
 * and the bulk pricing tier of the quantity, currencies
 * and shipping come from the store's own settings, and monetary values in
 * the request never change the result.
 *
 * Every product carries deliberately different msrp / price / cost_price
 * values, so a wrong column cannot go unnoticed. sale_price is 0.00 (blank,
 * as imported) unless a test starts a sale.
 *
 * @group mysql
 */
class OrderCalculationPricingTest extends MysqlIntegrationTestCase
{
    private const STORE_ID = 4;
    private const OTHER_STORE_ID = 5;
    private const STORE_HASH = 'store-abcdefghijkl';

    private const PRODUCT_ID = 94612;     // msrp 100, price 75.61, cost 40, no sale
    private const FLAT = 41;              // US: 12.50 per order
    private const FREE = 42;              // US: free from 80.00 (selling price)
    private const PER_ITEM = 43;          // US: 3.00 per item
    private const DISABLED = 44;          // US: inactive
    private const CANADA = 46;            // CA: 30.00 per order
    private const OTHER_STORE_METHOD = 47; // store 5: 1.00 per order

    private const US = ['country_code' => 'US', 'state' => 'CA', 'postal_code' => '93313'];
    private const CA = ['country_code' => 'CA', 'state' => 'ON', 'postal_code' => 'M5V 2T6'];

    private int $usd;
    private int $eur;
    private int $jpy;
    private int $gbp;
    private int $mug;          // msrp 30, price 20, cost 5, no sale
    private int $otherProduct; // another store's product
    private User $shopper;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();

        DB::connection('central')->table('stores')->insert([
            'id' => 1, 'store_hash' => self::STORE_HASH, 'legacy_store_id' => self::STORE_ID, 'name' => 'Alpha Store',
            'base_url' => 'https://alpha.example', 'tenant_database' => self::TENANT_DB,
            'provisioning_status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $store = DB::connection('central')->table('stores')->where('id', 1)->first();
        $resolver = Mockery::mock(TenantCredentialResolver::class);
        $resolver->shouldReceive('connectByStoreHash')->andReturn($store);
        $resolver->shouldReceive('disconnect')->zeroOrMoreTimes();
        $this->app->instance(TenantCredentialResolver::class, $resolver);

        // Store rates only: the market rate service must never be asked.
        $market = Mockery::mock(CurrencyConversionService::class);
        $market->shouldReceive('convert')->andThrow(new \RuntimeException('Market rates must not be used.'));
        $this->app->instance(CurrencyConversionService::class, $market);

        $this->usd = $this->currency('USD', 1, 2, default: true);
        $this->eur = $this->currency('EUR', 0.9, 2);
        $this->jpy = $this->currency('JPY', 150, 0);
        $this->gbp = $this->currency('GBP', 0.8, 2, transactional: false); // display-only
        $this->currency('CHF', 0.95, 2, enabled: false);
        $this->currency('AUD', 1.5, 2, storeId: self::OTHER_STORE_ID);

        DB::table('products')->insert($this->product(self::PRODUCT_ID, 'Imported lamp', 100, 75.61, 40, 0));
        $this->mug = DB::table('products')->insertGetId($this->product(null, 'Mug', 30, 20, 5, 0));
        $this->otherProduct = DB::table('products')->insertGetId(
            ['store_id' => self::OTHER_STORE_ID] + $this->product(null, 'Other store lamp', 120, 99, 50, 60)
        );

        $us = $this->zone(self::STORE_ID, 'United States', 'US');
        $ca = $this->zone(self::STORE_ID, 'Canada', 'CA');
        $otherUs = $this->zone(self::OTHER_STORE_ID, 'Other store US', 'US');
        DB::table('shipping_methods')->insert([
            $this->method(self::FLAT, $us, 'flat_rate', 'Standard', ['flat_rate_amount' => 12.50, 'flat_rate_type' => 'per_order']),
            $this->method(self::FREE, $us, 'free_shipping', 'Free', ['free_shipping_min_order' => 80]),
            $this->method(self::PER_ITEM, $us, 'flat_rate', 'Per item', ['flat_rate_amount' => 3, 'flat_rate_type' => 'per_item']),
            $this->method(self::DISABLED, $us, 'flat_rate', 'Retired', ['flat_rate_amount' => 1, 'flat_rate_type' => 'per_order', 'is_active' => false]),
            $this->method(self::CANADA, $ca, 'flat_rate', 'Canada Post', ['flat_rate_amount' => 30, 'flat_rate_type' => 'per_order']),
            $this->method(self::OTHER_STORE_METHOD, $otherUs, 'flat_rate', 'Other store', ['flat_rate_amount' => 1, 'flat_rate_type' => 'per_order', 'store_id' => self::OTHER_STORE_ID]),
        ]);

        $customerId = DB::table('customers')->insertGetId([
            'store_id' => self::STORE_ID, 'first_name' => 'Ada', 'last_name' => 'Lovelace',
            'email' => 'ada@example.test', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $shopperId = DB::table('users')->insertGetId([
            'store_id' => self::STORE_ID, 'customer_id' => $customerId, 'name' => 'Ada Lovelace',
            'email' => 'ada@example.test', 'password' => bcrypt('secret123'), 'userRole' => 2,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->shopper = User::on('tenant')->findOrFail($shopperId);
        Sanctum::actingAs($this->shopper);
    }

    // ------------------------------------------------------------ product pricing

    public function test_the_selling_price_is_products_price_not_msrp_or_cost(): void
    {
        // The reported request: USD, no destination, no shipping method.
        $data = $this->calculate([[self::PRODUCT_ID, 1]]);

        $this->assertSame(7561, $data['amount']);
        $this->assertEquals(75.61, $data['amountDecimal']);
        $this->assertSame('USD', $data['currency']['code']);
        $this->assertSame('1.000000', $data['currency']['exchangeRate']);
        $this->assertEquals(0, $data['shippingCost']);
        $this->assertNull($data['matchedRate']);
        $this->assertCount(1, $data['items']);
        $item = $data['items'][0];
        $this->assertSame(self::PRODUCT_ID, $item['productId']);
        $this->assertEquals(75.61, $item['basePrice']);
        $this->assertEquals(75.61, $item['convertedPrice']);
        $this->assertSame(1, $item['quantity']);
        $this->assertEquals(75.61, $item['lineTotal']);
        foreach ([100.0, 40.0, 0.0] as $wrong) {
            $this->assertNotEquals($wrong, $item['convertedPrice']);
        }
    }

    public function test_a_blank_sale_price_stored_as_zero_does_not_zero_the_price(): void
    {
        DB::table('products')->where('id', self::PRODUCT_ID)->update(['sale_price' => 0]);

        $this->assertEquals(75.61, $this->calculate([[self::PRODUCT_ID, 1]])['amountDecimal']);
    }

    public function test_a_sale_price_below_the_price_is_charged(): void
    {
        DB::table('products')->where('id', self::PRODUCT_ID)->update(['sale_price' => 50]);

        $data = $this->calculate([[self::PRODUCT_ID, 2]]);
        $this->assertEquals(50, $data['items'][0]['convertedPrice']);
        $this->assertEquals(75.61, $data['items'][0]['basePrice'], 'The list price, for "Was".');
        $this->assertEquals(100, $data['amountDecimal']);

        // A "sale" above the price is not a sale.
        DB::table('products')->where('id', self::PRODUCT_ID)->update(['sale_price' => 80]);
        $this->assertEquals(75.61, $this->calculate([[self::PRODUCT_ID, 1]])['amountDecimal']);
    }

    public function test_bulk_pricing_tiers_follow_the_quantity_and_come_off_the_sale_price(): void
    {
        $tiers = fn (string $type, float $price, array $rows) => DB::table('products')->where('id', $this->mug)->update([
            'discount_type' => $type, 'sale_price' => $price,
            'bulk_pricing_tiers' => json_encode(array_map(fn ($row) => ['minQty' => (string) $row[0], 'price' => (string) $row[1], 'unitPrice' => '999'], $rows)),
        ]);
        $unit = fn (int $quantity) => (float) $this->calculate([[$this->mug, $quantity]])['items'][0]['convertedPrice'];

        $tiers('fixed', 0, [[10, 4], [3, 5]]); // saved in any order
        $this->assertSame([20.0, 5.0, 5.0, 4.0], [$unit(2), $unit(3), $unit(9), $unit(10)]);
        $this->assertEquals(15, $this->calculate([[$this->mug, 3]])['amountDecimal']);

        $tiers('percent', 16, [[3, 5]]);
        $this->assertSame([16.0, 15.2], [$unit(1), $unit(3)]);

        $tiers('off-unit', 0, [[3, 1.5]]);
        $this->assertSame([20.0, 18.5], [$unit(1), $unit(3)]);

        // Several addresses: the units of the whole cart decide the tier.
        $tiers('fixed', 0, [[3, 5]]);
        $response = app(OrderController::class)->calculate($this->request('/api/web/orders/order-calculate', [
            'isMultiAddress' => true, 'selectedCurrency' => ['id' => $this->usd, 'exchangeRate' => 1],
            'destinations' => array_map(fn ($quantity) => [
                'methodId' => self::FLAT, 'destination' => self::US, 'shippingCost' => 0,
                'products' => [['product_id' => $this->mug, 'quantity' => $quantity]],
            ], [1, 2]),
        ]));
        $this->assertSame(200, $response->status(), $response->getContent());
        $this->assertEquals([5.0, 5.0], array_column($response->getData(true)['data']['items'], 'convertedPrice'));
    }

    public function test_place_order_saves_the_sale_and_bulk_unit_price_it_charges(): void
    {
        $this->enableOfflinePayment();
        DB::table('products')->where('id', self::PRODUCT_ID)->update(['sale_price' => 50]);
        DB::table('products')->where('id', $this->mug)->update([
            'discount_type' => 'fixed', 'bulk_pricing_tiers' => json_encode([['minQty' => 3, 'price' => 5, 'unitPrice' => 5]]),
        ]);

        $lines = [[self::PRODUCT_ID, 1], [$this->mug, 3]];
        $amount = $this->calculate($lines)['amount'];
        $this->assertSame(6500, $amount); // 50 + 3 x 5
        $order = $this->ok($this->placeOrder($lines, $amount + 1250, 'sale-and-bulk')); // + flat shipping
        $this->assertNotEmpty($order);
        $this->assertEquals([50.0, 5.0], DB::table('order_items')->orderBy('id')->pluck('price')->map(fn ($price) => (float) $price)->all());
    }

    public function test_monetary_values_in_the_request_are_ignored(): void
    {
        $data = $this->calculate([[self::PRODUCT_ID, 1]], extra: [
            'selectedCurrency' => ['id' => $this->usd, 'exchangeRate' => '9.990000'],
            'products' => [[
                'product_id' => self::PRODUCT_ID, 'quantity' => 1,
                'price' => 1, 'basePrice' => 1, 'convertedPrice' => 1, 'lineTotal' => 1, 'salePrice' => 1,
            ]],
            'amount' => 1, 'amountDecimal' => 0.01, 'subtotal' => 1,
            'discountAmount' => 50, 'manualDiscount' => 30,
        ]);

        $this->assertEquals(75.61, $data['amountDecimal']);
        $this->assertEquals(75.61, $data['items'][0]['lineTotal']);
        $this->assertEquals(0, $data['manualDiscount']);
        $this->assertSame('1.000000', $data['currency']['exchangeRate']);
    }

    public function test_multiple_products_and_quantities(): void
    {
        $data = $this->calculate([[self::PRODUCT_ID, 2], [$this->mug, 3]]);

        // 2 x 75.61 + 3 x 20.00
        $this->assertEquals([151.22, 60.0], array_column($data['items'], 'lineTotal'));
        $this->assertEquals(211.22, $data['amountDecimal']);
        $this->assertSame(21122, $data['amount']);
    }

    public function test_another_currency_uses_the_store_configured_rate(): void
    {
        $data = $this->calculate([[self::PRODUCT_ID, 2], [$this->mug, 3]], currencyId: $this->eur, extra: [
            'selectedCurrency' => ['id' => $this->eur, 'exchangeRate' => '5.000000'], // manipulated
        ]);

        // 75.61 x 0.9 = 68.049 -> 68.05 (x2 = 136.10); 20 x 0.9 = 18.00 (x3 = 54.00)
        $this->assertSame('EUR', $data['currency']['code']);
        $this->assertSame('0.900000', $data['currency']['exchangeRate']);
        $this->assertEquals([68.05, 18.0], array_column($data['items'], 'convertedPrice'));
        $this->assertEquals([136.10, 54.0], array_column($data['items'], 'lineTotal'));
        $this->assertEquals(190.10, $data['amountDecimal']);
    }

    public function test_zero_decimal_currency_rounds_half_up_to_whole_units(): void
    {
        $data = $this->calculate([[self::PRODUCT_ID, 1]], currencyId: $this->jpy);

        // 75.61 x 150 = 11341.5 -> 11342
        $this->assertEquals(11342, $data['items'][0]['convertedPrice']);
        $this->assertEquals(11342, $data['amountDecimal']);
    }

    public function test_display_only_currency_is_charged_in_the_default_currency(): void
    {
        $data = $this->calculate([[self::PRODUCT_ID, 1]], currencyId: $this->gbp);

        $this->assertTrue($data['isDisplayOnlyCurrency']);
        $this->assertSame('USD', $data['currency']['code']);
        $this->assertSame('GBP', $data['displayCurrency']['code']);
        $this->assertEquals(75.61, $data['amountDecimal']);
        $this->assertEquals(60.49, $data['displayAmountDecimal']); // 75.61 x 0.8 = 60.488
    }

    public function test_unavailable_currencies_are_rejected(): void
    {
        $disabled = (int) DB::table('currencies')->where('code', 'CHF')->value('id');
        $otherStore = (int) DB::table('currencies')->where('code', 'AUD')->value('id');
        foreach ([99999, $disabled, $otherStore] as $currencyId) {
            $response = $this->calculateResponse([[self::PRODUCT_ID, 1]], currencyId: $currencyId);
            $this->assertSame(404, $response->status(), "Currency {$currencyId}: " . $response->getContent());
            $this->assertSame('Currency not found', $response->getData(true)['message']);
        }

        // A transactional currency without a usable rate is an error, never a zero total.
        DB::table('currencies')->where('id', $this->eur)->update(['exchange_rate' => 0]);
        $response = $this->calculateResponse([[self::PRODUCT_ID, 1]], currencyId: $this->eur);
        $this->assertSame(422, $response->status(), $response->getContent());
        $this->assertSame('The selected currency has no valid exchange rate.', $response->getData(true)['message']);
    }

    public function test_unknown_and_other_store_products_are_rejected(): void
    {
        $response = $this->calculateResponse([[$this->otherProduct, 1]]);
        $this->assertSame(422, $response->status(), $response->getContent());
        $this->assertSame(['status' => false, 'message' => 'Product not found.', 'productId' => $this->otherProduct], $response->getData(true));

        $response = $this->calculateResponse([[987654, 1]]);
        $this->assertSame(422, $response->status(), $response->getContent());
        $this->assertArrayHasKey('products.0.product_id', $response->getData(true)['errors']);

        $response = $this->calculateResponse([[self::PRODUCT_ID, 0]]);
        $this->assertSame(422, $response->status(), $response->getContent());
        $this->assertArrayHasKey('products.0.quantity', $response->getData(true)['errors']);
    }

    public function test_coupon_discount_shipping_and_currency_give_the_payable_amount(): void
    {
        $couponId = DB::table('coupon_code')->insertGetId([
            'store_id' => self::STORE_ID, 'couponCode' => 'SAVE10', 'discountType' => 'per_total_discount',
            'discountAmount' => 10, 'currencyCode' => 'EUR', 'enabled' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $data = $this->calculate([[self::PRODUCT_ID, 1]], self::FLAT, self::US, $this->eur, [
            'coupon' => ['id' => $couponId, 'couponCode' => 'SAVE10'],
        ]);

        // 68.05 + shipping 12.50 x 0.9 = 11.25 - coupon 10.00 (already in EUR, not converted)
        $this->assertEquals(11.25, $data['shippingCost']);
        $this->assertEquals(10.0, $data['convertedCouponDiscount']);
        $this->assertEquals(69.30, $data['amountDecimal']);
        $this->assertSame(6930, $data['amount']);
    }

    // ------------------------------------------------------------ shipping

    public function test_every_active_method_of_the_store_is_offered_from_the_selling_price(): void
    {
        // 75.61 < 80: no free shipping (msrp 100 would have qualified).
        $this->assertSame([self::PER_ITEM, self::FLAT], $this->offeredMethods([[self::PRODUCT_ID, 1]])); // 3.00, 12.50
        // 151.22 >= 80: free shipping is offered too.
        $this->assertSame([self::FREE, self::PER_ITEM, self::FLAT], $this->offeredMethods([[self::PRODUCT_ID, 2]])); // 0, 6.00, 12.50
        // Canada has its own method only.
        $this->assertSame([self::CANADA], $this->offeredMethods([[self::PRODUCT_ID, 1]], self::CA));
    }

    public function test_the_selected_method_is_charged_from_its_own_configuration(): void
    {
        // A manipulated shipping cost is ignored.
        $data = $this->calculate([[self::PRODUCT_ID, 1]], self::FLAT, self::US, extra: ['shippingCost' => 0.01]);
        $this->assertEquals(12.50, $data['shippingCost']);
        $this->assertSame(self::FLAT, $data['matchedRate']['methodId']);
        $this->assertEquals(75.61, $data['items'][0]['lineTotal']);
        $this->assertEquals(88.11, $data['amountDecimal']);

        // Several methods do not overwrite each other: each keeps its own charge.
        $lines = [[self::PRODUCT_ID, 2], [$this->mug, 1]]; // 171.22, 3 items
        $this->assertEquals(12.50, $this->calculate($lines, self::FLAT, self::US)['shippingCost']);
        $this->assertEquals(9.00, $this->calculate($lines, self::PER_ITEM, self::US)['shippingCost']);
        $free = $this->calculate($lines, self::FREE, self::US);
        $this->assertEquals(0, $free['shippingCost']);
        $this->assertSame(self::FREE, $free['matchedRate']['methodId']);
        $this->assertEquals(171.22, $free['amountDecimal']);

        // Different destination, its own zone's rate.
        $this->assertEquals(30.0, $this->calculate([[self::PRODUCT_ID, 1]], self::CANADA, self::CA)['shippingCost']);
    }

    public function test_unavailable_or_mismatched_methods_are_rejected(): void
    {
        $cases = [
            'disabled method'         => [self::DISABLED, self::US],
            'other zone\'s method'    => [self::CANADA, self::US],
            'other store\'s method'   => [self::OTHER_STORE_METHOD, self::US],
            'unknown method'          => [99999, self::US],
            'free below its minimum'  => [self::FREE, self::US],
            'no zone for destination' => [self::FLAT, ['country_code' => 'DE']],
        ];
        foreach ($cases as $case => [$methodId, $destination]) {
            $response = $this->calculateResponse([[self::PRODUCT_ID, 1]], $methodId, $destination);
            $this->assertSame(422, $response->status(), "{$case}: " . $response->getContent());
            $this->assertSame('The selected shipping method is not available for this destination.', $response->getData(true)['message'], $case);
        }
    }

    public function test_missing_shipping_information_never_zeroes_the_product_subtotal(): void
    {
        // No method, no destination: product subtotal with zero shipping.
        $data = $this->calculate([[self::PRODUCT_ID, 1]], extra: ['destination' => []]);
        $this->assertEquals(75.61, $data['amountDecimal']);
        $this->assertEquals(0, $data['shippingCost']);

        // A method without a usable destination is a validation error, not a zero total.
        foreach ([[], ['state' => 'CA']] as $destination) {
            $response = $this->calculateResponse([[self::PRODUCT_ID, 1]], self::FLAT, $destination);
            $this->assertSame(422, $response->status(), $response->getContent());
        }
    }

    public function test_multi_address_quotes_each_destination_with_its_own_products(): void
    {
        $response = app(OrderController::class)->calculate($this->request('/api/web/orders/order-calculate', [
            'isMultiAddress' => true,
            'selectedCurrency' => ['id' => $this->usd, 'exchangeRate' => 1],
            'destinations' => [
                ['methodId' => self::FLAT, 'destination' => self::US, 'shippingCost' => 0.01,
                    'products' => [['product_id' => self::PRODUCT_ID, 'quantity' => 1]]],
                ['methodId' => self::CANADA, 'destination' => self::CA, 'shippingCost' => 0.01,
                    'products' => [['product_id' => $this->mug, 'quantity' => 2]]],
            ],
        ]));
        $this->assertSame(200, $response->status(), $response->getContent());
        $data = $response->getData(true)['data'];

        $this->assertEquals([75.61, 40.0], array_column($data['items'], 'lineTotal'));
        $this->assertEquals(42.50, $data['shippingCost']);            // 12.50 + 30.00
        $this->assertEquals([self::FLAT, self::CANADA], array_column($data['matchedRate'], 'methodId'));
        $this->assertEquals(158.11, $data['amountDecimal']);          // 115.61 + 42.50
    }

    public function test_shipping_in_another_currency_uses_the_store_rate(): void
    {
        $eur = $this->calculate([[self::PRODUCT_ID, 1]], self::FLAT, self::US, $this->eur);
        $this->assertEquals(11.25, $eur['shippingCost']);           // 12.50 x 0.9, not a market rate
        $this->assertSame('EUR', $eur['matchedRate']['currency']);
        $this->assertEquals(79.30, $eur['amountDecimal']);          // 68.05 + 11.25

        // Display-only currency: charged in USD, shown in GBP.
        $gbp = $this->calculate([[self::PRODUCT_ID, 1]], self::FLAT, self::US, $this->gbp);
        $this->assertEquals(12.50, $gbp['shippingCost']);
        $this->assertEquals(10.00, $gbp['displayShippingCost']);
        $this->assertEquals(88.11, $gbp['amountDecimal']);
        $this->assertEquals(70.49, $gbp['displayAmountDecimal']);   // 88.11 x 0.8
    }

    // ------------------------------------------------------------ place-order

    public function test_place_order_recalculates_the_same_total_and_records_the_selling_price(): void
    {
        $this->enableOfflinePayment();
        $calculated = $this->calculate([[self::PRODUCT_ID, 2], [$this->mug, 1]], self::FLAT, self::US);
        $this->assertSame(18372, $calculated['amount']); // 151.22 + 20 + 12.50

        // A manipulated total is refused.
        $refused = $this->placeOrder([[self::PRODUCT_ID, 2], [$this->mug, 1]], 9999, 'po-refused');
        $refused->assertStatus(422)->assertJsonPath('message', 'Amount mismatch. Order cannot be placed.')
            ->assertJsonPath('calculated', 18372);

        // The calculated amount is accepted; manipulated prices and costs are ignored.
        $this->ok($this->placeOrder([[self::PRODUCT_ID, 2], [$this->mug, 1]], $calculated['amount'], 'po-ok', [
            'shippingCost' => 0.01, 'discountAmount' => 99, 'manualDiscount' => 99,
        ]))->assertJsonPath('status', true);

        $order = DB::table('orders')->where('is_draft', 0)->latest('id')->first();
        $this->assertEquals(183.72, (float) $order->total_amount);
        $this->assertEquals(12.50, (float) $order->shipping_cost);
        $this->assertEquals(
            [self::PRODUCT_ID => 75.61, $this->mug => 20.0],
            DB::table('order_items')->where('order_id', $order->id)->pluck('price', 'product_id')->map(fn ($p) => (float) $p)->all()
        );
    }

    public function test_place_order_matches_calculate_in_another_currency(): void
    {
        $this->enableOfflinePayment();
        $calculated = $this->calculate([[self::PRODUCT_ID, 1]], self::FLAT, self::US, $this->eur);
        $this->assertSame(7930, $calculated['amount']);

        $this->ok($this->placeOrder([[self::PRODUCT_ID, 1]], $calculated['amount'], 'po-eur', [
            'selectedCurrency' => ['id' => $this->eur, 'exchangeRate' => '5.000000'],
        ]))->assertJsonPath('status', true);

        $order = DB::table('orders')->where('is_draft', 0)->latest('id')->first();
        $this->assertSame('EUR', $order->currency_code);
        $this->assertEquals(79.30, (float) $order->total_amount);
        $this->assertEquals(68.05, (float) DB::table('order_items')->where('order_id', $order->id)->value('price'));
    }

    public function test_draft_manual_discount_is_converted_once_in_calculate_and_place_order(): void
    {
        $this->enableOfflinePayment();
        // A merchant draft in USD with a 10.00 manual discount (the staff member's session).
        [$staff, $sessionToken] = $this->staffWithDiscountSession(10);
        $this->actingAs($staff, 'sanctum');
        $draftResponse = app(OrderController::class)->storeFromDashboard($this->request('/api/dashboard/orders/existing-customer', [
            'customerId' => $this->shopper->customer_id,
            'sessionToken' => $sessionToken,
            'isDraft' => true,
            'products' => [['product_id' => self::PRODUCT_ID, 'quantity' => 1]],
            'selectedCurrency' => ['id' => $this->usd, 'exchangeRate' => 1],
            'billingInformation' => [
                'firstName' => 'Ada', 'lastName' => 'Lovelace', 'email' => 'ada@example.test',
                'addressLine1' => '1 Main Street', 'city' => 'Bakersfield', 'state' => 'CA', 'zip' => '93313', 'country' => 'US',
            ],
        ]));
        $this->assertSame(200, $draftResponse->status(), $draftResponse->getContent());
        $draft = DB::table('orders')->where('is_draft', 1)->first();
        $token = substr((string) $draft->isdrafturl, strpos((string) $draft->isdrafturl, 'quoteToken=') + strlen('quoteToken='));

        Sanctum::actingAs($this->shopper);
        app(\App\Services\CartContextService::class)->setCurrentDraft(self::STORE_ID, $this->shopper, null, $token);
        DB::table('carts')->where('quote_token', $token)->delete();
        DB::table('carts')->insert([
            'store_id' => self::STORE_ID, 'user_id' => $this->shopper->id, 'product_id' => self::PRODUCT_ID, 'quantity' => 1,
            'isdraftcart' => 1, 'quote_token' => $token, 'created_at' => now(), 'updated_at' => now(),
        ]);

        // EUR checkout: 68.05 + 11.25 - (10.00 USD x 0.9 = 9.00)
        $calculated = $this->calculate([[self::PRODUCT_ID, 1]], self::FLAT, self::US, $this->eur);
        $this->assertEquals(9.0, $calculated['manualDiscount']);
        $this->assertEquals(70.30, $calculated['amountDecimal']);

        $this->ok($this->placeOrder([[self::PRODUCT_ID, 1]], $calculated['amount'], 'po-draft', [
            'selectedCurrency' => ['id' => $this->eur, 'exchangeRate' => 0.9],
        ]))->assertJsonPath('status', true);
        $this->assertEquals(70.30, (float) DB::table('orders')->where('is_draft', 0)->latest('id')->value('total_amount'));
    }

    public function test_place_order_multi_address_matches_calculate(): void
    {
        $this->enableOfflinePayment();
        $destinations = [
            ['methodId' => self::FLAT, 'destination' => self::US, 'products' => [['product_id' => self::PRODUCT_ID, 'quantity' => 1]]]
                + $this->address('Bakersfield', 'CA', '93313', 'US'),
            ['methodId' => self::CANADA, 'destination' => self::CA, 'products' => [['product_id' => $this->mug, 'quantity' => 2]]]
                + $this->address('Toronto', 'ON', 'M5V 2T6', 'CA'),
        ];
        $calculated = app(OrderController::class)->calculate($this->request('/api/web/orders/order-calculate', [
            'isMultiAddress' => true,
            'selectedCurrency' => ['id' => $this->usd, 'exchangeRate' => 1],
            'destinations' => $destinations,
        ]))->getData(true)['data'];
        $this->assertSame(15811, $calculated['amount']);

        $this->ok($this->postJson('/api/web/orders/place-order', [
            'paymentMethod' => 'Cash on delivery', 'paymentMethodCode' => 'cash_on_delivery',
            'email' => 'ada@example.test', 'isMultiAddress' => true,
            'amount' => $calculated['amount'],
            'selectedCurrency' => ['id' => $this->usd, 'exchangeRate' => 1],
            'destinations' => array_map(fn ($d) => $d + ['shippingCost' => 0.01], $destinations),
        ], ['X-Store-Hash' => self::STORE_HASH, 'X-Session-ID' => 'order-calc-guest-session', 'Idempotency-Key' => 'po-multi'])
            )->assertJsonPath('status', true);
        // The shopper is signed in (Sanctum): authenticated orders never
        // store the guest session header; one order for every destination.
        $this->assertSame(
            [null],
            DB::table('orders')->orderBy('id')->pluck('session_id')->all()
        );
    }

    // ------------------------------------------------------------ helpers

    // ------------------------------------------------------------ currency precision

    public function test_three_decimal_currency_keeps_three_decimals_through_place_order(): void
    {
        $this->enableOfflinePayment();
        $pkr = $this->currency('PKR', 276.9316, 3);

        $calculated = $this->calculate([[self::PRODUCT_ID, 1]], self::FLAT, self::US, $pkr);

        // 75.61 x 276.9316 = 20938.798276 -> 20938.798; 12.50 x 276.9316 = 3461.645
        $this->assertSame('PKR', $calculated['currency']['code']);
        $this->assertEquals(20938.798, $calculated['items'][0]['convertedPrice']);
        $this->assertEquals(24400.443, $calculated['amountDecimal']);
        // Provider minor units are still x100 for PKR: 24400.44.
        $this->assertSame(2440044, $calculated['amount']);

        $this->ok($this->placeOrder([[self::PRODUCT_ID, 1]], $calculated['amount'], 'po-pkr', [
            'selectedCurrency' => ['id' => $pkr, 'exchangeRate' => '276.931600'],
        ]))->assertJsonPath('status', true);

        // Offline payment: stored at the configured 3 decimals (columns widened).
        $order = DB::table('orders')->where('is_draft', 0)->latest('id')->first();
        $this->assertSame('PKR', $order->currency_code);
        $this->assertSame('24400.443000', (string) $order->total_amount);
        $this->assertSame('3461.645000', (string) $order->shipping_cost);
        $this->assertEquals(20938.798, (float) DB::table('order_items')->where('order_id', $order->id)->value('price'));
    }

    public function test_six_decimal_currency_is_priced_at_six_and_charged_at_stripes_unit(): void
    {
        DB::table('currencies')->where('id', $this->gbp)->update(['decimal_places' => 6, 'exchange_rate' => 0.812345, 'is_transactional' => true]);

        $data = $this->calculate([[self::PRODUCT_ID, 1]], currencyId: $this->gbp);

        // 75.61 x 0.812345 = 61.42140545 -> 61.421405 (6 decimals)
        $this->assertSame('GBP', $data['currency']['code']);
        $this->assertEquals(61.421405, $data['items'][0]['convertedPrice']);
        // A card can only be charged in pence: 61.42.
        $this->assertSame(6142, $data['amount']);
    }

    public function test_display_only_amount_uses_the_display_currency_precision_and_charge_stays_default(): void
    {
        DB::table('currencies')->where('id', $this->gbp)->update(['decimal_places' => 6, 'exchange_rate' => 0.812345]);

        $data = $this->calculate([[self::PRODUCT_ID, 1]], currencyId: $this->gbp);

        $this->assertTrue($data['isDisplayOnlyCurrency']);
        $this->assertSame('USD', $data['currency']['code']);
        $this->assertEquals(75.61, $data['amountDecimal']);
        $this->assertSame(7561, $data['amount']);
        $this->assertEquals(61.421405, $data['displayAmountDecimal']);
    }

    public function test_changing_decimal_places_changes_rounding_without_code_changes(): void
    {
        $pkr = $this->currency('PKR', 276.9316, 3);
        $this->assertEquals(20938.798, $this->calculate([[self::PRODUCT_ID, 1]], currencyId: $pkr)['amountDecimal']);

        DB::table('currencies')->where('id', $pkr)->update(['decimal_places' => 0]);

        $this->assertEquals(20939, $this->calculate([[self::PRODUCT_ID, 1]], currencyId: $pkr)['amountDecimal']);
    }

    public function test_usd_totals_are_unchanged(): void
    {
        $data = $this->calculate([[self::PRODUCT_ID, 2], [$this->mug, 1]], self::FLAT, self::US);

        $this->assertSame(18372, $data['amount']);
        $this->assertEquals(183.72, $data['amountDecimal']);
    }

    private function ok($response)
    {
        $this->assertSame(200, $response->status(), $response->getContent());

        return $response;
    }

    private function calculate(array $lines, ?int $methodId = null, ?array $destination = null, ?int $currencyId = null, array $extra = []): array
    {
        $response = $this->calculateResponse($lines, $methodId, $destination, $currencyId, $extra);
        $this->assertSame(200, $response->status(), $response->getContent());

        return $response->getData(true)['data'];
    }

    private function calculateResponse(array $lines, ?int $methodId = null, ?array $destination = null, ?int $currencyId = null, array $extra = [])
    {
        $payload = $extra + [
            'isMultiAddress' => false,
            'selectedCurrency' => ['id' => $currencyId ?? $this->usd, 'exchangeRate' => '1.000000'],
            'coupon' => null,
            'manualDiscount' => 0,
            'products' => array_map(fn ($l) => ['product_id' => $l[0], 'quantity' => $l[1]], $lines),
        ];
        if ($methodId !== null) {
            $payload['method_id'] = $methodId;
        }
        if ($destination !== null) {
            $payload['destination'] = $destination;
        }

        return app(OrderController::class)->calculate($this->request('/api/web/orders/order-calculate', $payload));
    }

    private function placeOrder(array $lines, int $amount, string $idempotencyKey, array $extra = [])
    {
        return $this->postJson('/api/web/orders/place-order', $extra + [
            'paymentMethod' => 'Cash on delivery', 'paymentMethodCode' => 'cash_on_delivery',
            'firstName' => 'Ada', 'lastName' => 'Lovelace', 'email' => 'ada@example.test',
            'addressLine1' => '1 Main Street', 'city' => 'Bakersfield', 'state' => 'CA', 'zip' => '93313', 'country' => 'US',
            'isMultiAddress' => false,
            'amount' => $amount,
            'method_id' => self::FLAT,
            'destination' => self::US,
            'selectedCurrency' => ['id' => $this->usd, 'exchangeRate' => 1],
            'products' => array_map(fn ($l) => ['product_id' => $l[0], 'quantity' => $l[1]], $lines),
        ], ['X-Store-Hash' => self::STORE_HASH, 'X-Session-ID' => 'order-calc-guest-session', 'Idempotency-Key' => $idempotencyKey]);
    }

    /** @return int[] method ids offered for these lines, cheapest first */
    private function offeredMethods(array $lines, array $destination = self::US): array
    {
        $package = app(\App\Services\Shipping\ShippingPackageBuilder::class)->build(
            self::STORE_ID,
            array_map(fn ($l) => ['product_id' => $l[0], 'quantity' => $l[1]], $lines)
        );
        $rates = app(ShippingRateService::class)->getCheckoutShippingRates($destination, $package, self::STORE_ID, null, 'USD');

        return array_map(fn ($rate) => (int) $rate['method_id'], $rates['rates'] ?? []);
    }

    private function enableOfflinePayment(): void
    {
        DB::table('store_settings')->insert([
            'store_id' => self::STORE_ID, 'miscellaneous' => json_encode(['startingOrderNumber' => '1001']),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('store_payment_methods')->insert([
            'store_id' => self::STORE_ID, 'method_code' => 'cash_on_delivery', 'category' => 'offline',
            'display_name' => 'Cash on delivery', 'is_enabled' => true, 'is_configured' => true,
            'available_currencies' => json_encode(['*']), 'configuration' => json_encode([
                'delivery_information' => 'Pay the courier.',
                // Offered for EUR too (a non-default currency needs its own entry).
                'currencySettings' => [
                    'EUR' => ['isEnabled' => true, 'isConfigured' => true, 'delivery_information' => 'Pay the courier.'],
                    'PKR' => ['isEnabled' => true, 'isConfigured' => true, 'delivery_information' => 'Pay the courier.'],
                ],
            ]),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * A dashboard staff member (central user) with a manual discount session
     * (as order-calculate type "dashboard" start_session creates it): the
     * draft takes its discount from that session, named by sessionToken, not
     * from the request. Returns the staff member and the session token.
     *
     * @return array{0: \App\Models\CentralUser, 1: string}
     */
    private function staffWithDiscountSession(float $amount): array
    {
        $staffId = DB::connection('central')->table('users')->insertGetId([
            'name' => 'Staff', 'email' => 'staff' . uniqid() . '@example.test', 'password' => bcrypt('secret123'),
            'userRole' => 3, 'created_at' => now(), 'updated_at' => now(),
        ]);
        [$token, $hash] = \App\Models\PendingManualDiscount::newToken();
        DB::table('pending_manual_discounts')->insert([
            'token_hash' => $hash, 'store_id' => self::STORE_ID, 'staff_user_id' => $staffId, 'discount_amount' => $amount,
            'currency_code' => 'USD', 'exchange_rate' => 1, 'expires_at' => now()->addHour(),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return [\App\Models\CentralUser::on('central')->findOrFail($staffId), $token];
    }

    private function admin(): User
    {
        $adminId = DB::table('users')->insertGetId([
            'store_id' => self::STORE_ID, 'name' => 'Admin', 'email' => 'admin' . uniqid() . '@example.test',
            'password' => bcrypt('secret123'), 'userRole' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return User::on('tenant')->findOrFail($adminId);
    }

    private function address(string $city, string $state, string $zip, string $country): array
    {
        return [
            'firstName' => 'Ada', 'lastName' => 'Lovelace', 'addressLine1' => '1 Main Street',
            'city' => $city, 'state' => $state, 'zip' => $zip, 'country' => $country,
        ];
    }

    private function currency(string $code, float $rate, int $decimals, bool $default = false, bool $transactional = true, bool $enabled = true, int $storeId = self::STORE_ID): int
    {
        return DB::table('currencies')->insertGetId([
            'store_id' => $storeId, 'code' => $code, 'name' => $code, 'symbol' => $code, 'exchange_rate' => $rate,
            'decimal_places' => $decimals, 'enabled' => $enabled, 'is_default' => $default, 'is_transactional' => $default || $transactional,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function product(?int $id, string $name, float $msrp, float $price, float $cost, float $sale): array
    {
        return array_filter(['id' => $id], fn ($v) => $v !== null) + [
            'store_id' => self::STORE_ID, 'name' => $name, 'sku' => strtoupper(substr(md5($name), 0, 8)),
            'msrp' => $msrp, 'price' => $price, 'cost_price' => $cost, 'sale_price' => $sale,
            'weight' => 1, 'current_stock' => 50, 'created_at' => now(), 'updated_at' => now(),
        ];
    }

    private function zone(int $storeId, string $name, string $country): int
    {
        return DB::table('shipping_zones')->insertGetId([
            'store_id' => $storeId, 'name' => $name, 'zone_type' => 'country',
            'countries' => json_encode([$country]), 'is_active' => true, 'handling_fee_type' => 'none',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function method(int $id, int $zoneId, string $type, string $name, array $fields): array
    {
        return array_merge([
            'id' => $id, 'shipping_zone_id' => $zoneId, 'store_id' => self::STORE_ID, 'method_type' => $type,
            'display_name' => $name, 'is_active' => true, 'flat_rate_amount' => null, 'flat_rate_type' => null,
            'free_shipping_min_order' => null, 'use_discounted_subtotal' => false,
            'created_at' => now(), 'updated_at' => now(),
        ], $fields);
    }

    private function request(string $uri, array $parameters): Request
    {
        $request = Request::create($uri, 'POST', $parameters);
        $request->attributes->set('resolved_store', DB::connection('central')->table('stores')->where('id', 1)->first());
        $this->app->instance('request', $request);

        return $request;
    }
}
