<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Services\OrderNumberGenerator;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Regression coverage for orders_store_order_number_unique collisions
 * (Duplicate entry '4-') caused by inserting an empty order_number.
 *
 * The tenant schema is MySQL-only SQL, so these tests rebuild the relevant
 * columns and the same composite unique index on SQLite and exercise the
 * real Order model and OrderNumberGenerator used by every order flow.
 */
class OrderNumberAssignmentTest extends TestCase
{
    private const STORE_ID = 4;
    private const OTHER_STORE_ID = 5;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.connections.tenant' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'foreign_key_constraints' => true,
            ],
        ]);
        DB::purge('tenant');

        Schema::connection('tenant')->create('orders', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('order_number')->nullable();
            $table->string('status')->nullable();
            $table->boolean('is_draft')->default(false);
            $table->string('channel')->nullable();
            $table->decimal('total_amount', 10, 2)->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['store_id', 'order_number'], 'orders_store_order_number_unique');
        });

        Schema::connection('tenant')->create('store_settings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->json('miscellaneous')->nullable();
            $table->timestamps();
        });

        foreach ([self::STORE_ID => '000100', self::OTHER_STORE_ID => '5000'] as $storeId => $start) {
            DB::connection('tenant')->table('store_settings')->insert([
                'store_id' => $storeId,
                'miscellaneous' => json_encode(['startingOrderNumber' => $start]),
            ]);
        }
    }

    /** Mirrors OrderController::storeFromDashboard (existing customer). */
    private function createExistingCustomerOrder(bool $isDraft = false, int $storeId = self::STORE_ID): Order
    {
        return DB::connection('tenant')->transaction(function () use ($isDraft, $storeId) {
            $order = Order::create([
                'store_id' => $storeId,
                'customer_id' => 1507,
                'user_id' => 414,
                // The value the flow used to send; must never be persisted.
                'order_number' => '',
                'status' => 'Awaiting Payment',
                'is_draft' => $isDraft,
                'channel' => 'admin-panel',
                'total_amount' => 10,
            ]);
            if (!$isDraft) {
                app(OrderNumberGenerator::class)->assign($order, $storeId);
                $order->refresh();
            }

            return $order;
        });
    }

    /** Mirrors OrderController::storeNewCustomerOrder / store (storefront). */
    private function createOrderWithNullNumber(string $channel, bool $isDraft = false): Order
    {
        return DB::connection('tenant')->transaction(function () use ($channel, $isDraft) {
            $order = Order::create([
                'store_id' => self::STORE_ID,
                'customer_id' => 1,
                'order_number' => null,
                'status' => 'Awaiting Payment',
                'is_draft' => $isDraft,
                'channel' => $channel,
            ]);
            if (!$isDraft) {
                app(OrderNumberGenerator::class)->assign($order, self::STORE_ID);
                $order->refresh();
            }

            return $order;
        });
    }

    private function assertValidOrderNumber(?string $number): void
    {
        $this->assertNotNull($number);
        $this->assertNotSame('', $number);
        $this->assertMatchesRegularExpression('/^\d+$/', $number);
    }

    public function test_index_rejects_two_empty_order_numbers_in_one_store_like_production(): void
    {
        DB::connection('tenant')->table('orders')->insert(['store_id' => self::STORE_ID, 'order_number' => '']);

        $this->expectException(QueryException::class);
        DB::connection('tenant')->table('orders')->insert(['store_id' => self::STORE_ID, 'order_number' => '']);
    }

    public function test_existing_customer_manual_order_gets_a_valid_order_number(): void
    {
        $order = $this->createExistingCustomerOrder();

        $this->assertValidOrderNumber($order->order_number);
        $this->assertSame('000100', $order->order_number);
    }

    public function test_repeated_existing_customer_orders_and_drafts_no_longer_collide(): void
    {
        // Drafts never receive a number; previously each stayed '' and blocked
        // every later existing-customer order in the store.
        $draftA = $this->createExistingCustomerOrder(true);
        $draftB = $this->createExistingCustomerOrder(true);
        $first = $this->createExistingCustomerOrder();
        $second = $this->createExistingCustomerOrder();

        $this->assertNull($draftA->fresh()->order_number);
        $this->assertNull($draftB->fresh()->order_number);
        $this->assertSame('000100', $first->order_number);
        $this->assertSame('000101', $second->order_number);
        $this->assertSame(0, DB::connection('tenant')->table('orders')->where('order_number', '')->count());
    }

    public function test_new_customer_manual_order_still_gets_a_valid_order_number(): void
    {
        $order = $this->createOrderWithNullNumber('admin-panel');

        $this->assertValidOrderNumber($order->order_number);
    }

    public function test_storefront_order_generation_is_unaffected(): void
    {
        $order = $this->createOrderWithNullNumber('storefront');

        $this->assertSame('000100', $order->order_number);

        $settings = json_decode(
            DB::connection('tenant')->table('store_settings')
                ->where('store_id', self::STORE_ID)->value('miscellaneous'),
            true
        );
        // Sequence advances with zero-padding preserved.
        $this->assertSame('000101', $settings['startingOrderNumber']);
    }

    public function test_orders_from_all_flows_receive_distinct_sequential_numbers_per_store(): void
    {
        $numbers = [
            $this->createOrderWithNullNumber('storefront')->order_number,
            $this->createExistingCustomerOrder()->order_number,
            $this->createOrderWithNullNumber('admin-panel')->order_number,
            $this->createExistingCustomerOrder()->order_number,
        ];
        $otherStore = $this->createExistingCustomerOrder(false, self::OTHER_STORE_ID)->order_number;

        foreach ([...$numbers, $otherStore] as $number) {
            $this->assertValidOrderNumber($number);
        }
        $this->assertSame(['000100', '000101', '000102', '000103'], $numbers);
        $this->assertSame('5000', $otherStore);
    }

    public function test_blank_order_number_is_normalised_to_null_on_any_write(): void
    {
        foreach (['', '   ', null] as $blank) {
            $order = Order::create(['store_id' => self::STORE_ID, 'order_number' => $blank, 'is_draft' => true]);
            $this->assertNull($order->fresh()->order_number);
        }
    }

    public function test_legacy_empty_string_row_is_treated_as_unassigned_and_numbered(): void
    {
        $id = DB::connection('tenant')->table('orders')->insertGetId([
            'store_id' => self::STORE_ID,
            'order_number' => '',
        ]);

        $number = app(OrderNumberGenerator::class)->assign(Order::findOrFail($id), self::STORE_ID);

        $this->assertSame('000100', $number);
        $this->assertSame('000100', Order::findOrFail($id)->order_number);
    }

    public function test_failed_number_assignment_rolls_back_the_order_insert(): void
    {
        DB::connection('tenant')->table('store_settings')->where('store_id', self::STORE_ID)->delete();

        try {
            $this->createExistingCustomerOrder();
            $this->fail('Order number assignment should have failed.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Store settings not found.', $e->getMessage());
        }

        $this->assertSame(0, DB::connection('tenant')->table('orders')->count());
    }

    public function test_order_controller_never_inserts_an_empty_order_number(): void
    {
        $source = file_get_contents(app_path('Http/Controllers/api/Web/OrderController.php'));

        // Ignore commented-out legacy code; only live statements matter.
        $this->assertDoesNotMatchRegularExpression(
            "~^(?!\\s*//).*'order_number'\\s*=>\\s*(''|\"\")~m",
            $source
        );
    }
}
