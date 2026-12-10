<?php

namespace Tests\Unit;

use App\Models\Order;
use App\Support\OrderCouponShipping;
use Tests\TestCase;

class OrderCouponShippingTest extends TestCase
{
    private function order(array $attributes): Order
    {
        return (new Order())->forceFill($attributes + [
            'is_draft'       => false,
            'coupon_code'    => '6ybcuF2iR',
            'shipping_cost'  => '55.000000',
            'discountAmount' => '10',
        ]);
    }

    public function test_shipping_discount_coupon_gives_shipping_after_discount(): void
    {
        // Live order 600130: $55 shipping with a $10 shipping coupon.
        $order = $this->order([]);

        $this->assertSame('45.000000', OrderCouponShipping::afterDiscount($order, 'shipping_discount'));
        // The stored values are not touched.
        $this->assertSame('55.000000', $order->shipping_cost);
        $this->assertSame('10', $order->discountAmount);
    }

    public function test_free_shipping_gives_zero(): void
    {
        $this->assertSame('0.000000', OrderCouponShipping::afterDiscount($this->order(['discountAmount' => '55']), 'free_shipping'));
    }

    public function test_product_coupons_and_orders_without_a_coupon_keep_the_shipping(): void
    {
        foreach (['per_item_discount', 'per_total_discount', 'percentage_discount', null] as $type) {
            $this->assertSame('55.000000', OrderCouponShipping::afterDiscount($this->order([]), $type));
        }

        $this->assertSame('55.000000', OrderCouponShipping::afterDiscount($this->order(['coupon_code' => null]), 'shipping_discount'));
    }

    public function test_resource_and_email_helpers_use_a_preloaded_coupon_type(): void
    {
        $order = $this->order(['coupon_type_for_shipping' => 'shipping_discount']);

        $this->assertSame('45.000000', OrderCouponShipping::afterDiscountFor($order));
        $this->assertSame(10.0, OrderCouponShipping::shippingPartFor($order));

        // Not an order model (e.g. an array in an email): nothing to show.
        $this->assertNull(OrderCouponShipping::afterDiscountFor(['shipping_cost' => 55]));
        $this->assertSame(0.0, OrderCouponShipping::shippingPartFor(['shipping_cost' => 55]));
    }

    public function test_coupon_type_key(): void
    {
        $this->assertSame(
            ['shippingCostAfterDiscount' => '45.000000', 'couponType' => 'shipping_discount'],
            OrderCouponShipping::display($this->order([]), 'shipping_discount')
        );
        $this->assertSame('percentage_discount', OrderCouponShipping::display($this->order([]), 'percentage_discount')['couponType']);
        // No coupon: null.
        $this->assertNull(OrderCouponShipping::display($this->order(['coupon_code' => null]), 'shipping_discount')['couponType']);

        // Preloaded type (lists); '' = looked up, none found.
        $this->assertSame('free_shipping', OrderCouponShipping::couponTypeFor($this->order(['coupon_type_for_shipping' => 'free_shipping'])));
        $this->assertNull(OrderCouponShipping::couponTypeFor($this->order(['coupon_type_for_shipping' => ''])));
        $this->assertSame(0.0, OrderCouponShipping::shippingPartFor($this->order(['coupon_type_for_shipping' => ''])));
        // A draft with a coupon still names its type, but keeps its shipping.
        $draft = $this->order(['is_draft' => true, 'coupon_type_for_shipping' => 'shipping_discount']);
        $this->assertSame('shipping_discount', OrderCouponShipping::couponTypeFor($draft));
        $this->assertSame('55.000000', OrderCouponShipping::afterDiscountFor($draft));
        // Not an order, or no coupon: null.
        $this->assertNull(OrderCouponShipping::couponTypeFor(['coupon_code' => 'X']));
        $this->assertNull(OrderCouponShipping::couponTypeFor($this->order(['coupon_code' => null])));
    }

    public function test_drafts_keep_the_shipping(): void
    {
        $this->assertSame('55.000000', OrderCouponShipping::afterDiscount($this->order(['is_draft' => true]), 'shipping_discount'));
    }
}
