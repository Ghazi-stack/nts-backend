<?php

namespace Tests\Unit;

use App\Models\CouponCode;
use App\Services\CouponDiscountCalculator;
use Tests\TestCase;

/**
 * CouponDiscountCalculator rules, without a database: categories and usage
 * counts come from the fake below.
 */
class CouponDiscountCalculatorTest extends TestCase
{
    private function calculator(array $categories = [], int $totalUses = 0, int $customerUses = 0): CouponDiscountCalculator
    {
        return new class($categories, $totalUses, $customerUses) extends CouponDiscountCalculator {
            public function __construct(private array $categories, private int $total, private int $customer) {}

            protected function productCategoryIds(array $productIds): array
            {
                return array_intersect_key($this->categories, array_flip($productIds));
            }

            protected function countTotalUses(CouponCode $coupon): int
            {
                return $this->total;
            }

            protected function countCustomerUses(CouponCode $coupon, ?int $userId, ?string $email): int
            {
                return $this->customer;
            }

            /** Store default currency: USD. */
            protected function defaultCurrencyCode(int|string|null $storeId): ?string
            {
                return 'USD';
            }

            /** Shipping methods: 13 = flat rate per order (US zone), 21 = flat rate per order (Afghanistan zone), 30 = FedEx. */
            protected function shippingTypeOf(int $methodId): ?string
            {
                return [13 => 'flat_rate_per_order', 21 => 'flat_rate_per_order', 30 => 'fedex'][$methodId] ?? null;
            }

            /** Store currencies: GBP (£, 6 decimals) and USD ($); others not configured. */
            protected function currencyFor(int|string|null $storeId, string $code): ?\App\Models\Currency
            {
                $symbols = ['GBP' => '£', 'USD' => '$'];

                return isset($symbols[$code])
                    ? (new \App\Models\Currency())->forceFill(['code' => $code, 'symbol' => $symbols[$code], 'decimal_places' => 6, 'symbol_location' => 'left'])
                    : null;
            }
        };
    }

    private function coupon(array $attributes): CouponCode
    {
        return new CouponCode($attributes + [
            'couponCode'      => 'SAVE',
            'enabled'         => true,
            'discountType'    => 'per_total_discount',
            'discountAmount'  => '10',
            'minimumPurchase' => '0',
        ]);
    }

    /** Product 1: $20 x 2 (category 5), product 2: $50 x 1 (category 9). Subtotal $90. */
    private function cart(): array
    {
        return [
            ['product_id' => 1, 'quantity' => 2, 'price' => 20],
            ['product_id' => 2, 'quantity' => 1, 'price' => 50],
        ];
    }

    private const CATEGORIES = [1 => [5], 2 => [9]];

    public function test_per_item_discount_only_on_selected_products(): void
    {
        $coupon = $this->coupon(['discountType' => 'per_item_discount', 'discountAmount' => '5', 'appliesToProducts' => true, 'productIds' => '[1]']);

        $out = $this->calculator()->calculate($coupon, $this->cart());

        $this->assertTrue($out['valid']);
        $this->assertSame(10.0, $out['discount']); // $5 x 2, product 2 untouched
        $this->assertSame([1], $out['eligibleProductIds']);
    }

    public function test_per_item_discount_never_exceeds_item_price(): void
    {
        $coupon = $this->coupon(['discountType' => 'per_item_discount', 'discountAmount' => '30']);

        $out = $this->calculator()->calculate($coupon, $this->cart());

        $this->assertSame(70.0, $out['discount']); // min(30,20)x2 + min(30,50)x1
    }

    public function test_percentage_discount_only_on_selected_categories(): void
    {
        $coupon = $this->coupon(['discountType' => 'percentage_discount', 'discountAmount' => '10', 'appliesToCategories' => true, 'categoryIds' => '[9]']);

        $out = $this->calculator(self::CATEGORIES)->calculate($coupon, $this->cart());

        $this->assertTrue($out['valid']);
        $this->assertSame(5.0, $out['discount']); // 10% of product 2 ($50) only
        $this->assertSame([2], $out['eligibleProductIds']);
    }

    public function test_category_coupon_does_not_include_other_categories(): void
    {
        // Category 7 (e.g. a sub-category of 5) is not selected.
        $coupon = $this->coupon(['discountType' => 'percentage_discount', 'discountAmount' => '10', 'appliesToCategories' => true, 'categoryIds' => '[7]']);

        $out = $this->calculator(self::CATEGORIES)->calculate($coupon, $this->cart());

        $this->assertFalse($out['valid']);
        $this->assertSame(CouponDiscountCalculator::MSG_NOT_APPLICABLE, $out['message']);
        $this->assertSame(0.0, $out['discount']);
    }

    public function test_order_total_discount_applies_to_whole_order_when_an_item_matches(): void
    {
        $coupon = $this->coupon(['discountType' => 'per_total_discount', 'discountAmount' => '60', 'appliesToProducts' => true, 'productIds' => '[1]']);

        $out = $this->calculator()->calculate($coupon, $this->cart());

        $this->assertSame(60.0, $out['discount']); // not limited to product 1's $40
    }

    public function test_order_total_discount_never_exceeds_subtotal(): void
    {
        $out = $this->calculator()->calculate($this->coupon(['discountAmount' => '500']), $this->cart());

        $this->assertSame(90.0, $out['discount']);
    }

    public function test_shipping_discounts_apply_to_shipping_only(): void
    {
        $partial = $this->calculator()->calculate($this->coupon(['discountType' => 'shipping_discount', 'discountAmount' => '5']), $this->cart(), ['shippingCost' => 12]);
        $capped  = $this->calculator()->calculate($this->coupon(['discountType' => 'shipping_discount', 'discountAmount' => '50']), $this->cart(), ['shippingCost' => 12]);
        $free    = $this->calculator()->calculate($this->coupon(['discountType' => 'free_shipping', 'discountAmount' => '0']), $this->cart(), ['shippingCost' => 12]);

        $this->assertSame(5.0, $partial['discount']);
        $this->assertSame(0.0, $partial['itemDiscount']);
        $this->assertSame(12.0, $capped['discount']);
        $this->assertSame(12.0, $free['discount']);
        $this->assertTrue($free['freeShipping']);
    }

    public function test_per_item_discount_on_every_item_of_an_unrestricted_coupon(): void
    {
        // $10 off each unit: product 1 x2 + product 2 x1 = 3 units.
        $result = $this->calculator()->calculate($this->coupon(['discountType' => 'per_item_discount']), $this->cart(), ['shippingCost' => 12]);

        $this->assertSame(30.0, $result['discount']);
        $this->assertSame(0.0, $result['shippingDiscount']);
    }

    public function test_percentage_discount_on_every_item_of_an_unrestricted_coupon(): void
    {
        $result = $this->calculator()->calculate($this->coupon(['discountType' => 'percentage_discount', 'discountAmount' => '10']), $this->cart(), ['shippingCost' => 12]);

        $this->assertSame(9.0, $result['discount']); // 10% of $90, shipping untouched
        $this->assertSame(0.0, $result['shippingDiscount']);
    }

    public function test_free_shipping_needs_the_minimum_purchase(): void
    {
        $coupon = $this->coupon(['discountType' => 'free_shipping', 'discountAmount' => '0', 'minimumPurchase' => '50']);
        $met    = $this->calculator()->calculate($coupon, $this->cart(), ['shippingCost' => 12]);
        $notMet = $this->calculator()->calculate($coupon, [['product_id' => 2, 'quantity' => 1, 'price' => 40]], ['shippingCost' => 12]);

        $this->assertTrue($met['valid']);
        $this->assertSame(12.0, $met['shippingDiscount']);
        $this->assertSame(0.0, $met['itemDiscount']);
        $this->assertFalse($notMet['valid']);
        $this->assertSame(0.0, $notMet['discount']);
    }

    public function test_product_coupon_fails_when_its_product_is_removed(): void
    {
        $coupon = $this->coupon(['appliesToProducts' => true, 'productIds' => '[1]']);
        $result = $this->calculator()->calculate($coupon, [['product_id' => 2, 'quantity' => 1, 'price' => 50]]);

        $this->assertFalse($result['valid']);
        $this->assertSame(CouponDiscountCalculator::MSG_NOT_APPLICABLE, $result['message']);
    }

    public function test_amounts_are_converted_but_percentages_are_not(): void
    {
        $fixed   = $this->calculator()->calculate($this->coupon(['discountAmount' => '10']), $this->cart(), ['exchangeRate' => 0.8]);
        $percent = $this->calculator()->calculate($this->coupon(['discountType' => 'percentage_discount', 'discountAmount' => '10']), $this->cart(), ['exchangeRate' => 0.8]);

        $this->assertSame(8.0, $fixed['discount']);
        $this->assertSame(9.0, $percent['discount']); // 10% of the cart prices as given
    }

    public function test_minimum_purchase_uses_cart_subtotal(): void
    {
        $coupon = $this->coupon(['minimumPurchase' => '100']);

        $this->assertFalse($this->calculator()->calculate($coupon, $this->cart())['valid']);
        $this->assertTrue($this->calculator()->calculate($coupon, $this->cart(), ['checkMinimum' => false])['valid']);
        $this->assertTrue($this->calculator()->calculate($this->coupon(['minimumPurchase' => '90']), $this->cart())['valid']);
    }

    public function test_disabled_and_expired_coupons_fail(): void
    {
        $disabled = $this->calculator()->calculate($this->coupon(['enabled' => false]), $this->cart());
        $expired  = $this->calculator()->calculate($this->coupon(['expiration' => '2020-01-01']), $this->cart());

        $this->assertSame(CouponDiscountCalculator::MSG_NOT_ENABLED, $disabled['message']);
        $this->assertSame(CouponDiscountCalculator::MSG_EXPIRED, $expired['message']);
    }

    public function test_exclude_cart_discounts_rejects_manual_discount(): void
    {
        $coupon = $this->coupon(['excludeCartDiscounts' => true]);

        $this->assertSame(CouponDiscountCalculator::MSG_NOT_COMBINABLE, $this->calculator()->calculate($coupon, $this->cart(), ['manualDiscount' => 5])['message']);
        $this->assertTrue($this->calculator()->calculate($coupon, $this->cart())['valid']);
    }

    public function test_usage_limits(): void
    {
        $total = $this->coupon(['limitTotalUses' => true, 'maxTotalUses' => 3]);
        $this->assertSame(CouponDiscountCalculator::MSG_TOTAL_LIMIT, $this->calculator([], 3)->calculate($total, $this->cart())['message']);
        $this->assertTrue($this->calculator([], 2)->calculate($total, $this->cart())['valid']);

        // Switch on without a number: not enforced (older coupons).
        $this->assertTrue($this->calculator([], 99)->calculate($this->coupon(['limitTotalUses' => true]), $this->cart())['valid']);

        $perCustomer = $this->coupon(['limitUsesPerCustomer' => true, 'maxUsesPerCustomer' => 2]);
        $this->assertSame(CouponDiscountCalculator::MSG_CUSTOMER_LIMIT, $this->calculator([], 0, 2)->calculate($perCustomer, $this->cart(), ['email' => 'a@b.com'])['message']);
        $this->assertTrue($this->calculator([], 0, 1)->calculate($perCustomer, $this->cart(), ['email' => 'a@b.com'])['valid']);
        // Unknown customer: checked later, when the order is placed with an email.
        $this->assertTrue($this->calculator([], 0, 5)->calculate($perCustomer, $this->cart())['valid']);

        // Switch off: no per-customer limit.
        $this->assertTrue($this->calculator([], 0, 5)->calculate($this->coupon([]), $this->cart(), ['email' => 'a@b.com'])['valid']);
    }

    public function test_location_limit(): void
    {
        $coupon = $this->coupon(['limitByLocation' => true, 'allowedLocations' => [
            ['countryCode' => 'US', 'states' => ['CA']],
            ['countryCode' => 'GB'],
        ]]);
        $calc = $this->calculator();

        $this->assertTrue($calc->calculate($coupon, $this->cart(), ['countryCode' => 'us', 'state' => 'ca'])['valid']);
        $this->assertTrue($calc->calculate($coupon, $this->cart(), ['countryCode' => 'US', 'state' => 'US-CA'])['valid']); // ISO prefix ignored
        $this->assertSame('CA', CouponDiscountCalculator::normalizeState(' us-ca '));
        $this->assertSame('ENG', CouponDiscountCalculator::normalizeState('GB-ENG'));
        $this->assertTrue($calc->calculate($coupon, $this->cart(), ['countryCode' => 'GB', 'state' => 'Kent'])['valid']);
        $this->assertSame(CouponDiscountCalculator::MSG_LOCATION, $calc->calculate($coupon, $this->cart(), ['countryCode' => 'US', 'state' => 'NY'])['message']);
        $this->assertSame(CouponDiscountCalculator::MSG_LOCATION, $calc->calculate($coupon, $this->cart(), ['countryCode' => 'PK'])['message']);

        // Address not known yet: allowed while browsing, required when placing the order.
        $this->assertTrue($calc->calculate($coupon, $this->cart())['valid']);
        $this->assertSame(CouponDiscountCalculator::MSG_LOCATION, $calc->calculate($coupon, $this->cart(), ['requireDestination' => true])['message']);
    }

    public function test_postal_code_limit_with_wildcards(): void
    {
        $coupon = $this->coupon(['limitByLocation' => true, 'allowedLocations' => [
            ['countryCode' => 'US', 'zipCodes' => ['90001', '902*', '1000?']],
            ['countryCode' => 'GB', 'zipCodes' => ['SW1A*']],
        ]]);
        $calc = $this->calculator();
        $at = fn($country, $zip) => $calc->calculate($coupon, $this->cart(), ['countryCode' => $country, 'postalCode' => $zip]);

        $this->assertTrue($at('US', '90001')['valid']);          // exact
        $this->assertTrue($at('US', '90001-1234')['valid']);     // ZIP+4
        $this->assertTrue($at('US', '90210')['valid']);          // 902*
        $this->assertTrue($at('US', '10005')['valid']);          // 1000?
        $this->assertTrue($at('GB', 'sw1a 1aa')['valid']);       // case and spaces ignored
        $this->assertSame(CouponDiscountCalculator::MSG_LOCATION, $at('US', '90002')['message']);
        $this->assertSame(CouponDiscountCalculator::MSG_LOCATION, $at('US', '100055')['message']); // ? = one character
        $this->assertSame(CouponDiscountCalculator::MSG_LOCATION, $at('GB', '90001')['message']);   // other country's list

        // ZIP not known yet: allowed while browsing, required when placing the order.
        $this->assertTrue($calc->calculate($coupon, $this->cart(), ['countryCode' => 'US'])['valid']);
        $this->assertSame(CouponDiscountCalculator::MSG_LOCATION, $calc->calculate($coupon, $this->cart(), ['countryCode' => 'US', 'requireDestination' => true])['message']);
    }

    public function test_shipping_method_limit(): void
    {
        $coupon = $this->coupon(['limitByShipping' => true, 'allowedShippingMethodIds' => [3, 7]]);
        $calc = $this->calculator();

        $this->assertTrue($calc->calculate($coupon, $this->cart(), ['shippingMethodId' => 7])['valid']);
        $this->assertSame(CouponDiscountCalculator::MSG_SHIPPING, $calc->calculate($coupon, $this->cart(), ['shippingMethodId' => 4])['message']);
        $this->assertTrue($calc->calculate($coupon, $this->cart(), ['requireDestination' => true])['valid']); // no method id sent
    }

    public function test_restricted_coupon_needs_products(): void
    {
        $coupon = $this->coupon(['appliesToProducts' => true, 'productIds' => '[1]']);

        $this->assertSame(CouponDiscountCalculator::MSG_PRODUCTS_REQUIRED, $this->calculator()->calculate($coupon, [])['message']);
    }

    public function test_country_code_helper(): void
    {
        $this->assertSame('US', CouponDiscountCalculator::countryCode(' us '));
        $this->assertNull(CouponDiscountCalculator::countryCode('United States'));
        $this->assertNull(CouponDiscountCalculator::countryCode(null));
    }

    // ---- Currency: only the currency the coupon was created in ----

    public function test_coupon_applies_to_orders_in_its_currency(): void
    {
        $result = $this->calculator()->calculate($this->coupon(['currencyCode' => 'USD']), $this->cart(), ['currencyCode' => 'USD']);

        $this->assertTrue($result['valid']);
        $this->assertSame(10.0, $result['discount']);
    }

    public function test_coupon_is_rejected_for_orders_in_another_currency(): void
    {
        $result = $this->calculator()->calculate($this->coupon(['currencyCode' => 'USD']), $this->cart(), ['currencyCode' => 'GBP', 'exchangeRate' => 0.8]);

        $this->assertFalse($result['valid']);
        $this->assertSame('This coupon can only be used for orders in USD.', $result['message']);
        $this->assertSame(0.0, $result['discount']);
    }

    public function test_every_discount_type_is_rejected_in_another_currency(): void
    {
        foreach (['per_total_discount', 'per_item_discount', 'percentage_discount', 'shipping_discount', 'free_shipping'] as $type) {
            $result = $this->calculator()->calculate(
                $this->coupon(['currencyCode' => 'USD', 'discountType' => $type]),
                $this->cart(),
                ['currencyCode' => 'EUR', 'shippingCost' => 15]
            );
            $this->assertFalse($result['valid'], $type);
        }
    }

    public function test_coupon_without_currency_uses_the_store_default_currency(): void
    {
        $this->assertTrue($this->calculator()->calculate($this->coupon([]), $this->cart(), ['currencyCode' => 'USD'])['valid']);
        $this->assertTrue($this->calculator()->calculate($this->coupon([]), $this->cart())['valid']);
        $this->assertSame(
            'This coupon can only be used for orders in USD.',
            $this->calculator()->calculate($this->coupon([]), $this->cart(), ['currencyCode' => 'GBP'])['message']
        );
    }

    public function test_order_without_currency_is_in_the_store_default_currency(): void
    {
        // Coupon created when GBP was the default; the store default is now USD.
        $result = $this->calculator()->calculate($this->coupon(['currencyCode' => 'GBP']), $this->cart());

        $this->assertFalse($result['valid']);
        $this->assertSame('This coupon can only be used for orders in GBP.', $result['message']);
        $this->assertTrue($this->calculator()->calculate($this->coupon(['currencyCode' => 'GBP']), $this->cart(), ['currencyCode' => 'GBP'])['valid']);
    }

    public function test_currency_codes_are_compared_case_insensitively(): void
    {
        $this->assertTrue($this->calculator()->calculate($this->coupon(['currencyCode' => 'usd']), $this->cart(), ['currencyCode' => 'Usd'])['valid']);
    }

    // ---- Coupon currency differs from the (changed) store default ----

    /** Live case: default USD, coupon created in GBP, order in GBP (rate 0.758239). */
    public function test_coupon_amount_is_not_converted_in_its_own_currency(): void
    {
        $items = [
            ['product_id' => 94434, 'quantity' => 1, 'price' => 56.640453],
            ['product_id' => 94432, 'quantity' => 1, 'price' => 56.632871],
        ];
        $context = ['currencyCode' => 'GBP', 'exchangeRate' => 0.758239, 'decimals' => 6, 'shippingCost' => 25.780126];
        $gbp = fn (array $attributes) => $this->coupon($attributes + ['currencyCode' => 'GBP']);

        $this->assertSame(20.0, $this->calculator()->calculate($gbp(['discountType' => 'per_item_discount']), $items, $context)['discount']);
        $this->assertSame(10.0, $this->calculator()->calculate($gbp([]), $items, $context)['discount']);
        $this->assertSame(10.0, $this->calculator()->calculate($gbp(['discountType' => 'shipping_discount']), $items, $context)['discount']);
        $this->assertSame(25.780126, $this->calculator()->calculate($gbp(['discountType' => 'free_shipping', 'discountAmount' => '0']), $items, $context)['discount']);
        $this->assertSame(11.327332, $this->calculator()->calculate($gbp(['discountType' => 'percentage_discount']), $items, $context)['discount']);
    }

    public function test_minimum_purchase_is_not_converted_in_the_coupon_currency(): void
    {
        $context = ['currencyCode' => 'GBP', 'exchangeRate' => 0.758239];

        // Subtotal 90 (GBP): a GBP 100 minimum is not met, a GBP 90 minimum is.
        $this->assertSame(
            'A minimum purchase of £100.00 is required to use this coupon.',
            $this->calculator()->calculate($this->coupon(['currencyCode' => 'GBP', 'minimumPurchase' => '100']), $this->cart(), $context + ['decimals' => 2])['message']
        );
        $this->assertTrue($this->calculator()->calculate($this->coupon(['currencyCode' => 'GBP', 'minimumPurchase' => '90']), $this->cart(), $context + ['decimals' => 2])['valid']);
    }

    public function test_apply_asks_for_the_missing_shipping_address(): void
    {
        $calc = $this->calculator();
        // New York only (state required).
        $ny = $this->coupon(['limitByLocation' => true, 'allowedLocations' => [['countryCode' => 'US', 'states' => ['NY'], 'zipCodes' => []]]]);

        $this->assertSame(CouponDiscountCalculator::MSG_ADDRESS_REQUIRED, $calc->missingDestinationMessage($ny, []));
        $this->assertSame(CouponDiscountCalculator::MSG_ADDRESS_REQUIRED, $calc->missingDestinationMessage($ny, ['countryCode' => 'US']));
        $this->assertNull($calc->missingDestinationMessage($ny, ['countryCode' => 'US', 'state' => 'NY']));
        // Known and not allowed: calculate()'s own message, not "missing".
        $this->assertNull($calc->missingDestinationMessage($ny, ['countryCode' => 'US', 'state' => 'CA']));

        // Whole country allowed: the country is enough.
        $us = $this->coupon(['limitByLocation' => true, 'allowedLocations' => [['countryCode' => 'US', 'states' => [], 'zipCodes' => []]]]);
        $this->assertNull($calc->missingDestinationMessage($us, ['countryCode' => 'US']));

        // ZIP list: the ZIP is needed.
        $zip = $this->coupon(['limitByLocation' => true, 'allowedLocations' => [['countryCode' => 'US', 'states' => [], 'zipCodes' => ['900*']]]]);
        $this->assertSame(CouponDiscountCalculator::MSG_ADDRESS_REQUIRED, $calc->missingDestinationMessage($zip, ['countryCode' => 'US', 'state' => 'CA']));
        $this->assertNull($calc->missingDestinationMessage($zip, ['countryCode' => 'US', 'postalCode' => '90001']));

        // No location limit: nothing is needed.
        $this->assertNull($calc->missingDestinationMessage($this->coupon([]), []));
    }

    public function test_apply_asks_for_the_missing_shipping_method(): void
    {
        $calc = $this->calculator();
        $coupon = $this->coupon(['limitByShipping' => true, 'allowedShippingMethodIds' => [13]]);

        $this->assertSame(CouponDiscountCalculator::MSG_SHIPPING_REQUIRED, $calc->missingDestinationMessage($coupon, ['countryCode' => 'US']));
        $this->assertNull($calc->missingDestinationMessage($coupon, ['shippingMethodId' => 13]));
        // Switch off: the stored list is ignored.
        $this->assertNull($calc->missingDestinationMessage($this->coupon(['limitByShipping' => false, 'allowedShippingMethodIds' => [13]]), []));
    }

    public function test_free_or_discounted_shipping_needs_shipping_estimated_first(): void
    {
        $calc = $this->calculator();
        $bigCommerce = "Please click 'Estimate Shipping & Tax' before applying a coupon code with free/discounted shipping.";

        foreach (['free_shipping', 'shipping_discount'] as $type) {
            $coupon = $this->coupon(['discountType' => $type]);
            $this->assertSame($bigCommerce, $calc->missingDestinationMessage($coupon, []), $type);
            $this->assertSame($bigCommerce, $calc->missingDestinationMessage($coupon, ['countryCode' => 'US', 'state' => 'CA']), $type);
            $this->assertNull($calc->missingDestinationMessage($coupon, ['shippingMethodId' => 13]), $type);
        }

        // Product coupons without limits need no shipping.
        foreach (['per_item_discount', 'percentage_discount', 'per_total_discount'] as $type) {
            $this->assertNull($calc->missingDestinationMessage($this->coupon(['discountType' => $type]), []), $type);
        }

        // Location / shipping limits missing their value: the same message.
        $this->assertSame($bigCommerce, CouponDiscountCalculator::MSG_ADDRESS_REQUIRED);
        $this->assertSame($bigCommerce, CouponDiscountCalculator::MSG_SHIPPING_REQUIRED);
    }

    public function test_shipping_type_matches_that_kind_of_method_in_every_zone(): void
    {
        $calc = $this->calculator();
        $flatPerOrder = $this->coupon(['limitByShipping' => true, 'allowedShippingMethodIds' => ['flat_rate_per_order']]);

        // Any zone's flat rate per order method.
        $this->assertTrue($calc->calculate($flatPerOrder, $this->cart(), ['shippingMethodId' => 13])['valid']);
        $this->assertTrue($calc->calculate($flatPerOrder, $this->cart(), ['shippingMethodId' => 21])['valid']);
        // Another kind of shipping.
        $this->assertSame(
            CouponDiscountCalculator::MSG_SHIPPING,
            $calc->calculate($flatPerOrder, $this->cart(), ['shippingMethodId' => 30])['message']
        );
        // Unknown method id: not that type.
        $this->assertFalse($calc->calculate($flatPerOrder, $this->cart(), ['shippingMethodId' => 99])['valid']);
    }

    public function test_coupons_saved_with_method_ids_keep_working(): void
    {
        $calc = $this->calculator();
        $legacy = $this->coupon(['limitByShipping' => true, 'allowedShippingMethodIds' => [13]]);

        $this->assertTrue($calc->calculate($legacy, $this->cart(), ['shippingMethodId' => 13])['valid']);
        // Only that one method, as before (not every flat rate per order).
        $this->assertFalse($calc->calculate($legacy, $this->cart(), ['shippingMethodId' => 21])['valid']);

        // Types and ids together.
        $mixed = $this->coupon(['limitByShipping' => true, 'allowedShippingMethodIds' => ['fedex', 13]]);
        $this->assertTrue($calc->calculate($mixed, $this->cart(), ['shippingMethodId' => 30])['valid']);
        $this->assertTrue($calc->calculate($mixed, $this->cart(), ['shippingMethodId' => 13])['valid']);
        $this->assertFalse($calc->calculate($mixed, $this->cart(), ['shippingMethodId' => 21])['valid']);
    }

    public function test_minimum_purchase_message_shows_the_currency_symbol(): void
    {
        // Currency with 6 decimals: all of them are shown, as before.
        $this->assertSame(
            'A minimum purchase of $100.000000 is required to use this coupon.',
            $this->calculator()->calculate($this->coupon(['currencyCode' => 'USD', 'minimumPurchase' => '100']), $this->cart(), ['currencyCode' => 'USD', 'decimals' => 6])['message']
        );
        // Currency not configured in the store: its code.
        $this->assertSame(
            'A minimum purchase of EUR 100.000000 is required to use this coupon.',
            $this->calculator()->calculate($this->coupon(['currencyCode' => 'EUR', 'minimumPurchase' => '100']), $this->cart(), ['currencyCode' => 'EUR', 'decimals' => 6])['message']
        );
    }

    public function test_default_currency_coupon_is_unchanged(): void
    {
        // Coupon and order in the store default (USD): rate 1, as before.
        $result = $this->calculator()->calculate($this->coupon(['currencyCode' => 'USD', 'discountType' => 'per_item_discount']), $this->cart(), ['currencyCode' => 'USD', 'exchangeRate' => 1]);

        $this->assertSame(30.0, $result['discount']);
    }
}
