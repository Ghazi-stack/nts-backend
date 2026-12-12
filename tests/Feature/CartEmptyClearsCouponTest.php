<?php

namespace Tests\Feature;

use App\Http\Controllers\api\Web\CartController;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * A coupon applied to a cart is removed once that cart is empty, so it is
 * not restored (GET my-coupon-usage) for products added later.
 * sqlite in-memory tenant database, no HTTP.
 */
class CartEmptyClearsCouponTest extends TestCase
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

        Schema::connection('tenant')->create('carts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('session_id')->nullable();
            $table->unsignedBigInteger('product_id');
            $table->integer('quantity')->default(1);
            $table->string('quote_token')->nullable();
            $table->boolean('isdraftcart')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::connection('tenant')->create('coupon_usages', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('session_id')->nullable();
            $table->unsignedBigInteger('coupon_id');
            $table->string('coupon_code')->nullable();
            $table->decimal('discount_amount', 12, 6)->nullable();
            $table->string('email')->nullable();
            $table->boolean('user_used')->default(0);
            $table->boolean('is_delete')->default(0);
            $table->boolean('is_draft')->default(0);
            $table->string('draft_token')->nullable();
            $table->timestamps();
        });
    }

    private function clear($user, ?string $sessionId, ?string $quoteToken = null): void
    {
        $method = new \ReflectionMethod(CartController::class, 'clearPendingCouponIfCartEmpty');
        $method->setAccessible(true);
        $method->invoke(app(CartController::class), self::STORE, $user, $sessionId, $quoteToken);
    }

    private function usage(array $attributes): int
    {
        return DB::table('coupon_usages')->insertGetId($attributes + [
            'store_id' => self::STORE, 'coupon_id' => 45, 'coupon_code' => '6ybcuF2iR',
            'user_used' => 0, 'is_delete' => 0, 'is_draft' => 0,
        ]);
    }

    private function deleted(int $id): bool
    {
        return (bool) DB::table('coupon_usages')->where('id', $id)->value('is_delete');
    }

    public function test_guest_empty_cart_removes_the_pending_coupon_only(): void
    {
        $pending = $this->usage(['session_id' => 'sess-1']);
        $placed  = $this->usage(['session_id' => 'sess-1', 'user_used' => 1]);
        $other   = $this->usage(['session_id' => 'sess-2']);
        $draft   = $this->usage(['session_id' => 'sess-1', 'is_draft' => 1, 'draft_token' => 'tok']);

        $this->clear(null, 'sess-1');

        $this->assertTrue($this->deleted($pending));
        $this->assertFalse($this->deleted($placed));  // a placed order's coupon
        $this->assertFalse($this->deleted($other));   // another shopper
        $this->assertFalse($this->deleted($draft));   // a draft's coupon
    }

    public function test_cart_with_items_keeps_the_coupon(): void
    {
        $pending = $this->usage(['session_id' => 'sess-1']);
        DB::table('carts')->insert(['store_id' => self::STORE, 'session_id' => 'sess-1', 'product_id' => 7, 'quantity' => 1, 'isdraftcart' => 0]);

        $this->clear(null, 'sess-1');

        $this->assertFalse($this->deleted($pending));
    }

    public function test_removed_items_do_not_count(): void
    {
        $pending = $this->usage(['session_id' => 'sess-1']);
        DB::table('carts')->insert(['store_id' => self::STORE, 'session_id' => 'sess-1', 'product_id' => 7, 'quantity' => 1, 'isdraftcart' => 0, 'deleted_at' => now()]);

        $this->clear(null, 'sess-1');

        $this->assertTrue($this->deleted($pending));
    }

    public function test_signed_in_shopper_by_user_id_or_email(): void
    {
        $user = (object) ['id' => 9, 'email' => 'Shopper@Example.com'];
        $byId    = $this->usage(['user_id' => 9]);
        $byEmail = $this->usage(['email' => 'shopper@example.com']);
        $other   = $this->usage(['user_id' => 10, 'email' => 'other@example.com']);

        $this->clear($user, null);

        $this->assertTrue($this->deleted($byId));
        $this->assertTrue($this->deleted($byEmail));
        $this->assertFalse($this->deleted($other));
    }

    public function test_empty_draft_removes_only_that_drafts_coupon(): void
    {
        $user = (object) ['id' => 9, 'email' => 'shopper@example.com'];
        $draft  = $this->usage(['user_id' => 9, 'is_draft' => 1, 'draft_token' => 'tok']);
        $other  = $this->usage(['user_id' => 9, 'is_draft' => 1, 'draft_token' => 'tok-2']);
        $normal = $this->usage(['user_id' => 9]);

        $this->clear($user, null, 'tok');

        $this->assertTrue($this->deleted($draft));
        $this->assertFalse($this->deleted($other));
        $this->assertFalse($this->deleted($normal)); // the normal cart's coupon
    }
}
