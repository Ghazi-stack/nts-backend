<?php

namespace Tests\Unit;

use App\Http\Controllers\api\Web\OrderController;
use Tests\TestCase;

/**
 * Multi-address checkout: each destination's coupon location / shipping-method
 * context comes from its server-resolved address and method.
 */
class CouponDestinationContextTest extends TestCase
{
    private function context(array $dest): array
    {
        $controller = (new \ReflectionClass(OrderController::class))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod(OrderController::class, 'couponDestinationContext');
        $method->setAccessible(true);

        return $method->invoke($controller, $dest);
    }

    public function test_resolved_address_and_method_are_used(): void
    {
        $context = $this->context([
            'country'     => 'United States',
            'state'       => 'California',
            'zip'         => '90001',
            'methodId'    => 31,
            'destination' => ['country_code' => 'us', 'state' => 'CA', 'postal_code' => '90001'],
        ]);

        $this->assertSame(['countryCode' => 'US', 'state' => 'CA', 'postalCode' => '90001', 'shippingMethodId' => 31], $context);
    }

    public function test_row_fields_are_used_without_a_resolved_address(): void
    {
        $context = $this->context(['country' => 'PK', 'state' => 'PB', 'zip' => '54000', 'method_id' => 7]);

        $this->assertSame(['countryCode' => 'PK', 'state' => 'PB', 'postalCode' => '54000', 'shippingMethodId' => 7], $context);
    }
}
