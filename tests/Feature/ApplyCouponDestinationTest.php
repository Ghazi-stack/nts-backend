<?php

namespace Tests\Feature;

use App\Http\Controllers\api\Admin\CouponCodeController;
use App\Models\CouponCode;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * apply-couponcode checks the coupon's location / shipping-method limits
 * against the shopper's destination (the order-calculate payload, or the
 * shipping chosen for the cart), so the error comes when applying.
 * sqlite in-memory tenant database, no HTTP.
 */
class ApplyCouponDestinationTest extends TestCase
{
    private const STORE = 4;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.connections.tenant' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.default' => 'tenant',
        ]);
        DB::purge('tenant');

        Schema::connection('tenant')->create('products', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->decimal('price', 12, 2)->default(0);
        });
        Schema::connection('tenant')->create('cart_shipping_rates', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('session_id')->nullable();
            $table->string('quote_token')->nullable();
            $table->unsignedBigInteger('shipping_method_id')->nullable();
            $table->string('country')->nullable();
            $table->string('state')->nullable();
            $table->string('zip')->nullable();
            $table->timestamps();
        });
        DB::table('products')->insert([
            ['id' => 94434, 'store_id' => self::STORE, 'price' => 60],
            ['id' => 94432, 'store_id' => self::STORE, 'price' => 60],
        ]);
    }

    private function controller(): CouponCodeController
    {
        return app(CouponCodeController::class);
    }

    private function invokePrivate(string $method, array $args)
    {
        $reflection = new \ReflectionMethod(CouponCodeController::class, $method);
        $reflection->setAccessible(true);

        return $reflection->invoke($this->controller(), ...$args);
    }

    private function destinations(array $payload, $user = null, ?string $session = 'sess-1', ?string $draft = null): array
    {
        return $this->invokePrivate('couponDestinations', [Request::create('/', 'POST', $payload), self::STORE, $user, $session, $draft]);
    }

    /** SHIPFREE: free shipping, only for New York. */
    private function coupon(array $attributes = []): CouponCode
    {
        return (new CouponCode())->forceFill($attributes + [
            'id' => 54, 'store_id' => self::STORE, 'couponCode' => 'SHIPFREE', 'enabled' => true,
            'discountType' => 'free_shipping', 'discountAmount' => 0, 'minimumPurchase' => 0,
            'currencyCode' => 'USD',
            'limitByLocation' => true,
            'allowedLocations' => [['countryCode' => 'US', 'states' => ['NY'], 'zipCodes' => []]],
        ]);
    }

    private function rules(array $payload, ?array $destination): array
    {
        $request = Request::create('/', 'POST', $payload);

        return $this->invokePrivate('checkCouponRules', [$this->coupon(), self::STORE, [94434, 94432], $request, [], $destination]);
    }

    public function test_order_calculate_payload_destination_is_used(): void
    {
        $payload = [
            'method_id' => 13,
            'destination' => ['country_code' => 'US', 'state' => 'CA', 'postal_code' => '90001'],
        ];

        $this->assertSame(
            [['countryCode' => 'US', 'state' => 'CA', 'postalCode' => '90001', 'shippingMethodId' => 13]],
            $this->destinations($payload)
        );
    }

    public function test_existing_keys_win(): void
    {
        $payload = [
            'countryCode' => 'us', 'state' => 'NY', 'postalCode' => '10001', 'shippingMethodId' => 7,
            'destination' => ['country_code' => 'US', 'state' => 'CA'],
        ];

        $this->assertSame(
            [['countryCode' => 'US', 'state' => 'NY', 'postalCode' => '10001', 'shippingMethodId' => 7]],
            $this->destinations($payload)
        );
    }

    public function test_multi_address_destinations_are_each_listed(): void
    {
        $payload = ['destinations' => [
            ['country' => 'US', 'state' => 'NY', 'zip' => '10001', 'methodId' => 13],
            ['destination' => ['country_code' => 'US', 'state' => 'CA', 'postal_code' => '90001'], 'method_id' => 14],
        ]];

        $this->assertSame([
            ['countryCode' => 'US', 'state' => 'NY', 'postalCode' => '10001', 'shippingMethodId' => 13],
            ['countryCode' => 'US', 'state' => 'CA', 'postalCode' => '90001', 'shippingMethodId' => 14],
        ], $this->destinations($payload));
    }

    public function test_falls_back_to_the_shipping_chosen_for_the_cart(): void
    {
        DB::table('cart_shipping_rates')->insert([
            ['store_id' => self::STORE, 'session_id' => 'sess-1', 'country' => 'US', 'state' => 'TX', 'zip' => '73301', 'shipping_method_id' => 11],
            ['store_id' => self::STORE, 'session_id' => 'sess-1', 'country' => 'US', 'state' => 'CA', 'zip' => '90001', 'shipping_method_id' => 13],
            ['store_id' => self::STORE, 'session_id' => 'sess-2', 'country' => 'US', 'state' => 'NY', 'zip' => '10001', 'shipping_method_id' => 9],
        ]);

        // Latest rate of this guest's normal cart.
        $this->assertSame(
            [['countryCode' => 'US', 'state' => 'CA', 'postalCode' => '90001', 'shippingMethodId' => 13]],
            $this->destinations([])
        );
        // Signed-in shopper: by user id.
        DB::table('cart_shipping_rates')->insert(['store_id' => self::STORE, 'user_id' => 9, 'country' => 'CA', 'state' => 'ON', 'zip' => 'M5V', 'shipping_method_id' => 5]);
        $this->assertSame('CA', $this->destinations([], (object) ['id' => 9, 'email' => null], null)[0]['countryCode']);
    }

    public function test_nothing_known_gives_one_empty_destination(): void
    {
        $this->assertSame(
            [['countryCode' => null, 'state' => null, 'postalCode' => null, 'shippingMethodId' => null]],
            $this->destinations([])
        );
    }

    public function test_coupon_for_another_address_is_rejected_on_apply(): void
    {
        $result = $this->rules([], ['countryCode' => 'US', 'state' => 'CA', 'postalCode' => '90001', 'shippingMethodId' => 13]);

        $this->assertFalse($result['valid']);
        $this->assertSame('This coupon is not available for your shipping address.', $result['message']);
    }

    public function test_coupon_for_this_address_or_unknown_address_is_accepted(): void
    {
        $this->assertTrue($this->rules([], ['countryCode' => 'US', 'state' => 'NY', 'postalCode' => '10001', 'shippingMethodId' => 13])['valid']);
        // Address not entered yet: checked again by order-calculate, as before.
        $this->assertTrue($this->rules([], ['countryCode' => null, 'state' => null, 'postalCode' => null, 'shippingMethodId' => null])['valid']);
    }

    public function test_minimum_purchase_from_order_calculate_products(): void
    {
        $coupon = $this->coupon(['limitByLocation' => false, 'minimumPurchase' => 200]);
        $nowhere = ['countryCode' => null, 'state' => null, 'postalCode' => null, 'shippingMethodId' => null];
        $payload = ['products' => [['product_id' => 94434, 'quantity' => 1], ['product_id' => 94432, 'quantity' => 1]]];

        // 2 x $60 = $120 < $200, as order-calculate would reject it.
        $result = $this->invokePrivate('checkCouponRules', [$coupon, self::STORE, [94434, 94432], Request::create('/', 'POST', $payload), [], $nowhere]);
        $this->assertFalse($result['valid']);
        $this->assertStringStartsWith('A minimum purchase of ', $result['message']);
    }

    public function test_manual_discount_with_a_coupon_that_excludes_it(): void
    {
        $coupon = $this->coupon(['limitByLocation' => false, 'excludeCartDiscounts' => true]);
        $nowhere = ['countryCode' => null, 'state' => null, 'postalCode' => null, 'shippingMethodId' => null];
        $request = Request::create('/', 'POST', []);

        $this->assertSame(
            'This coupon cannot be combined with other discounts.',
            $this->invokePrivate('checkCouponRules', [$coupon, self::STORE, [94434], $request, ['manualDiscount' => 5.0], $nowhere])['message']
        );
        $this->assertTrue($this->invokePrivate('checkCouponRules', [$coupon, self::STORE, [94434], $request, ['manualDiscount' => 0.0], $nowhere])['valid']);
    }
}
