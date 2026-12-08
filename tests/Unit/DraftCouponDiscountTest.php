<?php

namespace Tests\Unit;

use App\Models\CouponCode;
use App\Services\CouponDiscountCalculator;
use App\Services\DraftCouponDiscount;
use Tests\TestCase;

/**
 * Draft order coupon discount, without a database: the coupon lookup and
 * usage counts come from the fakes below.
 */
class DraftCouponDiscountTest extends TestCase
{
    private function service(?CouponCode $coupon): DraftCouponDiscount
    {
        $calculator = new class extends CouponDiscountCalculator {
            protected function countTotalUses(CouponCode $coupon): int
            {
                return 0;
            }

            protected function countCustomerUses(CouponCode $coupon, ?int $userId, ?string $email): int
            {
                return 0;
            }

            protected function defaultCurrencyCode(int|string|null $storeId): ?string
            {
                return 'USD';
            }
        };

        return new class($calculator, $coupon) extends DraftCouponDiscount {
            public function __construct(CouponDiscountCalculator $calculator, private ?CouponCode $coupon)
            {
                parent::__construct($calculator);
            }

            protected function findCoupon(int $storeId, string $couponCode): ?CouponCode
            {
                return $this->coupon;
            }

            protected function decimals(int $storeId): int
            {
                return 2;
            }
        };
    }

    private function coupon(array $attributes): CouponCode
    {
        return new CouponCode($attributes + [
            'store_id'        => 1,
            'couponCode'      => 'SAVE',
            'enabled'         => true,
            'discountType'    => 'per_total_discount',
            'discountAmount'  => '10',
            'minimumPurchase' => '0',
        ]);
    }

    /** Product 1: $50 x 1, product 2: $30 x 2. Subtotal $110. */
    private function items(): array
    {
        return [
            ['product_id' => 1, 'quantity' => 1, 'price' => 50],
            ['product_id' => 2, 'quantity' => 2, 'price' => 30],
        ];
    }

    public function test_discount_follows_the_coupon_type_not_the_flat_amount(): void
    {
        $this->assertSame(10.0, $this->service($this->coupon([]))->calculate(1, 'SAVE', $this->items(), 15));
        $this->assertSame(30.0, $this->service($this->coupon(['discountType' => 'per_item_discount']))->calculate(1, 'SAVE', $this->items(), 15));
        $this->assertSame(11.0, $this->service($this->coupon(['discountType' => 'percentage_discount']))->calculate(1, 'SAVE', $this->items(), 15));
        $this->assertSame(10.0, $this->service($this->coupon(['discountType' => 'shipping_discount']))->calculate(1, 'SAVE', $this->items(), 15));
        $this->assertSame(15.0, $this->service($this->coupon(['discountType' => 'free_shipping', 'discountAmount' => '0']))->calculate(1, 'SAVE', $this->items(), 15));
    }

    public function test_shipping_coupons_give_nothing_before_shipping_is_chosen(): void
    {
        $this->assertSame(0.0, $this->service($this->coupon(['discountType' => 'free_shipping', 'discountAmount' => '0']))->calculate(1, 'SAVE', $this->items(), 0));
    }

    public function test_product_coupon_gives_nothing_when_its_product_is_removed(): void
    {
        $coupon = $this->coupon(['appliesToProducts' => true, 'productIds' => '[3]']);

        $this->assertSame(0.0, $this->service($coupon)->calculate(1, 'SAVE', $this->items(), 15));
    }

    public function test_minimum_purchase_not_met_gives_nothing(): void
    {
        $coupon = $this->coupon(['discountType' => 'free_shipping', 'discountAmount' => '0', 'minimumPurchase' => '200']);

        $this->assertSame(0.0, $this->service($coupon)->calculate(1, 'SAVE', $this->items(), 15));
    }

    public function test_disabled_coupon_gives_nothing(): void
    {
        $this->assertSame(0.0, $this->service($this->coupon(['enabled' => false]))->calculate(1, 'SAVE', $this->items(), 15));
    }

    public function test_unknown_or_missing_code_keeps_the_existing_discount(): void
    {
        $this->assertNull($this->service(null)->calculate(1, 'TYPED-BY-MERCHANT', $this->items(), 15));
        $this->assertNull($this->service($this->coupon([]))->calculate(1, null, $this->items(), 15));
        $this->assertNull($this->service($this->coupon([]))->calculate(1, '  ', $this->items(), 15));
    }

    public function test_coupon_of_another_currency_gives_nothing(): void
    {
        // Drafts are in the store default currency (USD here).
        $this->assertSame(0.0, $this->service($this->coupon(['currencyCode' => 'GBP']))->calculate(1, 'SAVE', $this->items(), 15));
        $this->assertSame(10.0, $this->service($this->coupon(['currencyCode' => 'USD']))->calculate(1, 'SAVE', $this->items(), 15));
    }
}
