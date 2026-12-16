<?php

namespace Tests\Feature;

use App\Http\Controllers\api\Admin\CouponCodeController;
use App\Models\User;
use App\Services\CouponDiscountCalculator;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Dashboard order coupon apply (get-couponcode-dashboard /
 * apply-couponcode-dashboard) runs the same checks as the storefront apply:
 * shipping address, shipping method and the BigCommerce
 * "Estimate Shipping & Tax" message. sqlite in-memory, no HTTP.
 */
class DashboardApplyCouponTest extends TestCase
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
        Schema::connection('tenant')->create('coupon_code', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->string('couponCode');
            $table->string('couponName')->nullable();
            $table->string('discountType');
            $table->decimal('discountAmount', 12, 2)->default(0);
            $table->decimal('minimumPurchase', 12, 2)->default(0);
            $table->string('currencyCode')->nullable();
            $table->boolean('enabled')->default(true);
            $table->date('expiration')->nullable();
            $table->boolean('appliesToCategories')->default(false);
            $table->boolean('appliesToProducts')->default(false);
            $table->text('categoryIds')->nullable();
            $table->text('productIds')->nullable();
            $table->boolean('excludeCartDiscounts')->default(false);
            $table->boolean('limitByLocation')->default(false);
            $table->boolean('limitByShipping')->default(false);
            $table->boolean('limitTotalUses')->default(false);
            $table->boolean('limitUsesPerCustomer')->default(false);
            $table->integer('maxTotalUses')->nullable();
            $table->integer('maxUsesPerCustomer')->nullable();
            $table->text('allowedLocations')->nullable();
            $table->text('allowedShippingMethodIds')->nullable();
            $table->timestamps();
        });
        Schema::connection('tenant')->create('coupon_usages', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('session_id')->nullable();
            $table->unsignedBigInteger('coupon_id');
            $table->string('coupon_code')->nullable();
            $table->decimal('discount_amount', 12, 2)->nullable();
            $table->string('email')->nullable();
            $table->boolean('user_used')->default(false);
            $table->boolean('is_delete')->default(false);
            $table->boolean('is_draft')->default(false);
            $table->string('draft_token')->nullable();
            $table->timestamps();
        });

        DB::table('products')->insert(['id' => 94434, 'store_id' => self::STORE, 'price' => 60]);
        DB::table('coupon_code')->insert([
            // Free shipping, only for New York.
            ['id' => 54, 'store_id' => self::STORE, 'couponCode' => 'SHIPFREE', 'discountType' => 'free_shipping',
                'currencyCode' => 'USD', 'limitByLocation' => true, 'limitByShipping' => false,
                'allowedLocations' => json_encode([['countryCode' => 'US', 'states' => ['NY'], 'zipCodes' => []]]),
                'allowedShippingMethodIds' => null],
            // 10% off, no limits.
            ['id' => 55, 'store_id' => self::STORE, 'couponCode' => 'TEN', 'discountType' => 'percentage_discount',
                'currencyCode' => 'USD', 'limitByLocation' => false, 'limitByShipping' => false,
                'allowedLocations' => null, 'allowedShippingMethodIds' => null],
        ]);

        $this->app->instance(CouponDiscountCalculator::class, new class extends CouponDiscountCalculator {
            protected function currencyFor(int|string|null $storeId, string $code): ?\App\Models\Currency
            {
                return null;
            }

            protected function shippingTypeOf(int $methodId): ?string
            {
                return 'flat_rate_per_order';
            }
        });

        $admin = (new User())->forceFill(['id' => 1, 'userRole' => 1, 'email' => 'owner@example.test']);
        $this->actingAs($admin, 'sanctum');
    }

    private function apply(array $payload): array
    {
        $request = Request::create('/', 'POST', $payload + ['email' => 'customer@example.test']);
        $request->headers->set('storeId', (string) self::STORE);
        $this->app->instance('request', $request);
        $request->setUserResolver(fn () => auth('sanctum')->user());

        $response = app(CouponCodeController::class)->showDashboardCouponCode($request);

        return [$response->getStatusCode(), $response->getData(true)];
    }

    public function test_shipping_coupon_without_address_asks_to_estimate_shipping(): void
    {
        [$status, $body] = $this->apply(['couponCode' => 'SHIPFREE', 'products' => [['product_id' => 94434, 'quantity' => 1]]]);

        $this->assertSame(400, $status);
        $this->assertSame(CouponDiscountCalculator::MSG_ESTIMATE_SHIPPING, $body['message']);
    }

    public function test_wrong_address_is_rejected_when_applying(): void
    {
        [$status, $body] = $this->apply([
            'couponCode' => 'SHIPFREE',
            'products'   => [['product_id' => 94434, 'quantity' => 1]],
            'methodId'   => 13,
            'destination' => ['country_code' => 'US', 'state' => 'CA', 'postal_code' => '90001'],
        ]);

        $this->assertSame(400, $status);
        $this->assertStringContainsString('shipping address', $body['message']);
    }

    public function test_matching_address_and_method_applies(): void
    {
        [$status, $body] = $this->apply([
            'couponCode' => 'SHIPFREE',
            'products'   => [['product_id' => 94434, 'quantity' => 1]],
            'methodId'   => 13,
            'destination' => ['country_code' => 'US', 'state' => 'NY', 'postal_code' => '10001'],
        ]);

        $this->assertSame(200, $status, json_encode($body));
        $this->assertTrue($body['status']);
        $this->assertSame(1, DB::table('coupon_usages')->where('coupon_id', 54)->where('is_draft', 1)->count());
    }

    public function test_staff_user_of_any_role_can_apply(): void
    {
        // A staff member the owner created (not userRole 1); the route's
        // permission middleware (add_order / coupon_codes) decides access.
        $this->actingAs((new User())->forceFill(['id' => 7, 'userRole' => 3, 'email' => 'staff@example.test']), 'sanctum');

        [$status, $body] = $this->apply(['couponCode' => 'TEN', 'cart' => [['productId' => 94434, 'quantity' => 1]]]);

        $this->assertSame(200, $status, json_encode($body));
        $this->assertTrue($body['status']);
    }

    public function test_customer_account_is_refused(): void
    {
        $this->actingAs((new User())->forceFill(['id' => 9, 'userRole' => 2, 'email' => 'shopper@example.test']), 'sanctum');

        [$status, $body] = $this->apply(['couponCode' => 'TEN', 'cart' => [['productId' => 94434, 'quantity' => 1]]]);

        $this->assertSame(403, $status);
        $this->assertFalse($body['status']);
    }

    public function test_product_coupon_without_limits_applies_without_address(): void
    {
        [$status, $body] = $this->apply(['couponCode' => 'TEN', 'cart' => [['productId' => 94434, 'quantity' => 1]]]);

        $this->assertSame(200, $status, json_encode($body));
        $this->assertTrue($body['status']);
    }
}
