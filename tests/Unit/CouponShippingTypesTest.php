<?php

namespace Tests\Unit;

use App\Models\ShippingMethod;
use App\Support\CouponShippingTypes;
use Tests\TestCase;

class CouponShippingTypesTest extends TestCase
{
    private function method(array $attributes): ShippingMethod
    {
        return (new ShippingMethod())->forceFill($attributes);
    }

    public function test_each_method_maps_to_its_type(): void
    {
        $this->assertSame('fedex', CouponShippingTypes::keyFor($this->method(['method_type' => 'fedex_realtime'])));
        $this->assertSame('ship_by_order_total', CouponShippingTypes::keyFor($this->method(['method_type' => 'flat_rate_weight', 'charge_shipping_by' => 'by_order_total'])));
        $this->assertSame('ship_by_weight', CouponShippingTypes::keyFor($this->method(['method_type' => 'flat_rate_weight', 'charge_shipping_by' => 'by_weight'])));
        $this->assertSame('ship_by_weight', CouponShippingTypes::keyFor($this->method(['method_type' => 'flat_rate_weight'])));
        $this->assertSame('flat_rate_per_item', CouponShippingTypes::keyFor($this->method(['method_type' => 'flat_rate', 'flat_rate_type' => 'per_item'])));
        $this->assertSame('flat_rate_per_order', CouponShippingTypes::keyFor($this->method(['method_type' => 'flat_rate', 'flat_rate_type' => 'per_order'])));
        $this->assertSame('flat_rate_per_order', CouponShippingTypes::keyFor($this->method(['method_type' => 'flat_rate'])));
        $this->assertSame('pickup_in_store', CouponShippingTypes::keyFor($this->method(['method_type' => 'pickup_in_store'])));
        // Not coupon shipping types (not in BigCommerce either).
        $this->assertNull(CouponShippingTypes::keyFor($this->method(['method_type' => 'free_shipping'])));
        $this->assertNull(CouponShippingTypes::keyFor($this->method(['method_type' => 'custom_label'])));
        $this->assertFalse(CouponShippingTypes::isKey('free_shipping'));
        $this->assertFalse(CouponShippingTypes::isKey('custom_label'));
        $this->assertNull(CouponShippingTypes::keyFor($this->method(['method_type' => 'something_else'])));
    }

    public function test_every_type_has_a_method_type(): void
    {
        $this->assertSame(array_keys(CouponShippingTypes::TYPES), array_keys(CouponShippingTypes::METHOD_TYPES));
    }

    public function test_saved_list_splits_types_and_legacy_ids(): void
    {
        $this->assertSame(
            ['types' => ['fedex', 'flat_rate_per_order'], 'ids' => [13, 21]],
            CouponShippingTypes::split(['fedex', '13', 21, 'flat_rate_per_order', 'unknown', 0, 'fedex', 13])
        );
    }
}
