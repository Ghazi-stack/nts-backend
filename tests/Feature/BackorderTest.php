<?php

namespace Tests\Feature;

use App\Http\Controllers\api\Admin\InventoryItemController;
use App\Http\Controllers\api\Admin\InventorySettingController;
use App\Http\Controllers\api\Web\OrderItemController;
use App\Http\Controllers\api\Web\StorefrontInventorySettingController;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Services\InventoryStock;
use App\Services\OrderStockReturn;
use App\Services\ProductInventoryFields;
use App\Services\StockPolicy;
use App\Support\OrderBackorder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Backorders as in BigCommerce. The numbers of the first tests were checked on
 * a BigCommerce store: on hand 5, safety stock 1, backorder limit 10.
 */
class BackorderTest extends TestCase
{
    private const STORE = 4;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.connections.central' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.connections.tenant' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        ]);
        DB::purge('central');
        DB::purge('tenant');
        $this->createSchema();
        $this->migration()->up();
        $this->request([]);
    }

    protected function tearDown(): void
    {
        DB::purge('tenant');
        DB::purge('central');
        parent::tearDown();
    }

    public function test_units_split_between_on_hand_and_backorder(): void
    {
        $policy = app(StockPolicy::class);
        $product = $this->product();
        $split = fn (int $quantity) => array_values($policy->split($product, $quantity));

        $this->assertSame(14, $policy->levels($product)['availableToSell']);
        $this->assertSame([4, 0, 0], $split(4));
        $this->assertSame([4, 2, 0], $split(6));
        $this->assertSame([4, 10, 0], $split(14));
        $this->assertSame([4, 10, 1], $split(15));

        $product->backorder_limit = null;
        $this->assertSame([4, 996, 0], $split(1000));
        $product->backorder_limit = 0;
        $this->assertSame([4, 0, 2], $split(6));
        $this->assertFalse($policy->canBackorder($product));

        // Digital products cannot be backordered; untracked ones always sell.
        $product->backorder_limit = 10;
        $product->product_type = 'digital';
        $this->assertSame([4, 0, 2], $split(6));
        $product->track_inventory = false;
        $this->assertSame([60, 0, 0], $split(60));
    }

    public function test_the_first_address_gets_the_units_on_hand(): void
    {
        $product = $this->product();
        $line = ['productId' => $product->id, 'quantity' => 3];
        $positions = app(StockPolicy::class)->positions([$line, $line], collect([$product->id => $product]));

        $this->assertSame([3, 1], array_column($positions, 'quantityOnHand'));
        $this->assertSame([0, 2], array_column($positions, 'quantityBackordered'));
    }

    public function test_an_order_takes_stock_and_a_cancelled_one_returns_it(): void
    {
        DB::connection('tenant')->table('inventory_settings')->insert(['store_id' => self::STORE, 'show_shipping_expectation' => 1, 'auto_adjust_stock_on_refund_cancel' => 1,
            'backorder_messages' => json_encode([['id' => 1, 'name' => 'Default', 'message' => 'Ships in 2 weeks', 'isDefault' => true]])]);
        [$order, $item, $product] = $this->placedOrder(6);

        $this->assertStock($product, 1, 2);
        $this->assertTrue($order->fresh()->has_backorder);
        $this->assertSame(StockPolicy::DEFAULT_SHIPPING_EXPECTATION, $order->fresh()->backorder_shipping_expectation_message);
        $this->assertSame(
            ['quantityReadyToShip' => 4, 'quantityBackordered' => 2, 'quantityBackorderedRefunded' => 0, 'backorderMessage' => 'Ships in 2 weeks'],
            OrderBackorder::line($item->fresh())
        );
        $this->assertSame(8, app(StockPolicy::class)->levels($product->fresh())['availableToSell']);

        $order->update(['status' => 'Cancelled']);
        $this->assertFalse($order->fresh()->has_backorder);
        app(OrderStockReturn::class)->onCancelled($order);
        $this->assertStock($product, 5, 0);
        app(OrderStockReturn::class)->onCancelled($order);
        $this->assertStock($product, 5, 0);
    }

    public function test_an_order_beyond_the_limit_changes_nothing(): void
    {
        $product = $this->product();
        $this->assertNull(app(InventoryStock::class)->take($product, 15));
        $this->assertStock($product, 5, 0);
    }

    public function test_editing_an_order_returns_backordered_units_first(): void
    {
        [$order, $item, $product] = $this->placedOrder(6);
        $items = app(OrderItemController::class);

        $items->update($this->request(['quantity' => 5]), $item->id);
        $this->assertStock($product, 1, 1);
        $this->assertSame(1, (int) $item->fresh()->quantity_backordered);

        $this->assertInvalid(fn () => $items->update($this->request(['quantity' => 50]), $item->id), 'quantity');
        $this->assertSame(5, (int) $item->fresh()->quantity, 'nothing is saved');

        $items->update($this->request(['quantity' => 2]), $item->id);
        $this->assertStock($product, 3, 0);
        $this->assertFalse($order->fresh()->has_backorder);

        $items->destroy($item->id);
        $this->assertStock($product, 5, 0);
    }

    public function test_an_order_line_of_another_store_cannot_be_edited(): void
    {
        [, $item] = $this->placedOrder(1);
        OrderItem::query()->whereKey($item->id)->update(['store_id' => 9]);
        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        app(OrderItemController::class)->destroy($item->id);
    }

    public function test_backorder_messages_keep_their_ids_and_one_default(): void
    {
        $settings = app(InventorySettingController::class);
        $save = fn (array $body) => $settings->saveSettings($this->request($body));
        $row = fn (string $name, array $more = []) => $more + ['name' => $name, 'message' => $name];

        $saved = $save(['backorderMessages' => [$row('A'), $row('B'), $row('C')], 'showBackorderMessage' => true])->getData(true)['data'];
        $this->assertSame([1, 2, 3], array_column($saved['backorderMessages'], 'id'));
        $this->assertSame([true, false, false], array_column($saved['backorderMessages'], 'isDefault'));
        $this->assertArrayNotHasKey('allowBackorders', $saved);

        // B removed: C keeps its id, B's product goes back to the default, unsent switches stay.
        $product = $this->product(['backorder_message_id' => 2]);
        $saved = $save(['backorderMessages' => [$row('A', ['id' => 1]), $row('C', ['id' => 3])], 'allowBackorders' => true])->getData(true)['data'];
        $this->assertSame([1, 3], array_column($saved['backorderMessages'], 'id'));
        $this->assertNull($product->fresh()->backorder_message_id);
        $this->assertTrue($saved['showBackorderMessage']);

        $this->assertSame(422, $save(['backorderMessages' => [$row('C', ['id' => 3])]])->status(), 'the default cannot be deleted');
        $this->assertSame(422, $save(['backorderMessages' => [$row('A', ['id' => 1, 'message' => str_repeat('x', 51)])]])->status());
        $this->assertSame(422, $save(['backorderMessages' => array_fill(0, 11, $row('A'))])->status());
        $this->assertSame(422, $save(['shippingExpectationMessage' => str_repeat('x', 201)])->status());

        $added = $settings->storeBackorderMessage($this->request($row('D')))->getData(true)['data'];
        $this->assertSame(['id' => 4, 'name' => 'D', 'message' => 'D', 'isDefault' => false], $added);
        $messages = $settings->listBackorderMessages()->getData(true)['data'];
        $this->assertSame([1, 3, 4], array_column($messages, 'id'));
        $this->assertSame([true, false, false], array_column($messages, 'isDefault'));
    }

    public function test_storefront_settings_hide_the_merchants_emails(): void
    {
        DB::connection('tenant')->table('inventory_settings')->insert(['store_id' => self::STORE, 'low_stock_email' => 'owner@example.test', 'show_quantity_on_hand' => 1]);
        $data = app(StorefrontInventorySettingController::class)->show(app(StockPolicy::class))->getData(true)['data'];
        $this->assertTrue($data['showQuantityOnHand']);
        $this->assertSame(StockPolicy::DEFAULT_AVAILABILITY_PROMPT, $data['backorderAvailabilityPrompt']);
        $this->assertStringNotContainsString('owner@example.test', json_encode($data));
    }

    public function test_inventory_of_several_products_is_saved_together_or_not_at_all(): void
    {
        $inventory = app(InventoryItemController::class);
        $first = $this->product();
        $second = $this->product(['sku' => 'B']);
        $save = fn (array $items) => $inventory->update($this->request(['items' => $items], 'PUT'));

        $rows = $save([
            ['productId' => $first->id, 'adjustBy' => 3, 'backorderLimit' => null, 'bpn' => 'BIN-1'],
            ['productId' => $second->id, 'onHand' => 0, 'safetyStock' => 0, 'backorderLimit' => 7, 'qtyBackordered' => 2],
        ])->getData(true)['data'];
        $this->assertSame([8, null, true, 'BIN-1'], [$rows[0]['onHand'], $rows[0]['backorderLimit'], $rows[0]['unlimitedBackorder'], $rows[0]['bpn']]);
        $this->assertSame([0, 7, 2, 5], [$rows[1]['onHand'], $rows[1]['backorderLimit'], $rows[1]['qtyBackordered'], $rows[1]['availableToSell']]);
        $this->assertSame(2, DB::connection('tenant')->table('staff_logs')->count());

        $other = $this->product(['store_id' => 9]);
        $this->assertInvalid(fn () => $save([['productId' => $first->id, 'onHand' => 99], ['productId' => $other->id, 'onHand' => 1]]), 'items.1.productId');
        $this->assertSame(8, (int) $first->fresh()->current_stock);
        $untracked = $this->product(['track_inventory' => 0]);
        $this->assertInvalid(fn () => $save([['productId' => $untracked->id, 'onHand' => 1]]), 'items.0.productId');
        $this->assertInvalid(fn () => $save([['productId' => $first->id, 'onHand' => 1, 'adjustBy' => 1]]), 'items.0.adjustBy');
        $this->assertInvalid(fn () => $save([['productId' => $first->id, 'backorderMessageId' => 5]]), 'items.0.backorderMessageId');

        // Availability off: not sold, whatever its stock and backorder limit.
        $row = $save([['productId' => $first->id, 'availability' => false]])->getData(true)['data'][0];
        $this->assertSame([false, 0, 8], [$row['availability'], $row['availableToSell'], $row['onHand']]);
        $this->assertFalse(app(StockPolicy::class)->canSell($first->fresh(), 1));

        $listed = $inventory->index($this->request([], 'GET'))->getData(true);
        $this->assertSame(3, $listed['pagination']['total']);
        $this->assertNull(collect($listed['data'])->firstWhere('productId', $untracked->id)['onHand']);
    }

    public function test_products_are_filtered_and_sorted_by_backorder_fields(): void
    {
        $limited = $this->product();
        $unlimited = $this->product(['backorder_limit' => null]);
        $ids = function (array $filters) {
            $query = Product::query()->orderBy('id');
            ProductInventoryFields::filter($query, new Request($filters));

            return $query->pluck('id')->all();
        };
        $this->assertSame([$limited->id, $unlimited->id], $ids(['availableToSellMin' => 14]));
        $this->assertSame([$unlimited->id], $ids(['availableToSellMin' => 15]));
        $this->assertSame([$limited->id], $ids(['availableToSellMax' => 14]));
        $this->assertSame([$unlimited->id], $ids(['backorderLimitMin' => 11]));
        $this->product(['inventory_available' => 0, 'backorder_limit' => null]);
        $this->assertSame([$limited->id, $unlimited->id], $ids(['availableToSellMin' => 1]));
        Product::query()->where('inventory_available', 0)->delete();

        $query = Product::query();
        $this->assertTrue(ProductInventoryFields::sort($query, 'availabletosell', 'desc'));
        $this->assertSame([$unlimited->id, $limited->id], $query->pluck('id')->all());
        $this->assertFalse(ProductInventoryFields::sort($query, 'name', 'desc'));
    }

    public function test_the_migration_converts_stores_that_allowed_backorders(): void
    {
        $this->migration()->down();
        $tenant = DB::connection('tenant');
        Schema::connection('tenant')->table('inventory_settings', fn (Blueprint $table) => $table->boolean('allow_backorders')->default(false));
        $tenant->table('inventory_settings')->insert([['store_id' => self::STORE, 'allow_backorders' => 1], ['store_id' => 9, 'allow_backorders' => 0]]);
        foreach ([[1, self::STORE, 1, -4], [2, self::STORE, 0, -4], [3, 9, 1, -4]] as [$id, $store, $tracked, $stock]) {
            $tenant->table('products')->insert(['id' => $id, 'store_id' => $store, 'track_inventory' => $tracked, 'current_stock' => $stock]);
        }
        $this->migration()->up();

        $rows = $tenant->table('products')->orderBy('id')->get()->map(fn ($row) => [(int) $row->current_stock, $row->backorder_limit, (int) $row->qty_backordered])->all();
        $this->assertSame([[0, null, 4], [-4, 0, 0], [-4, 0, 0]], $rows);

        $this->migration()->down();
        $this->assertSame([-4, -4, -4], $tenant->table('products')->orderBy('id')->pluck('current_stock')->map(fn ($stock) => (int) $stock)->all());
    }

    public function test_without_the_migration_products_sell_their_stock_only(): void
    {
        $this->migration()->down();
        DB::purge('tenant');
        $this->createTenantSchema();
        $product = Product::withoutEvents(fn () => Product::query()->create(['store_id' => self::STORE, 'name' => 'Old', 'sku' => 'O', 'price' => 5, 'track_inventory' => 1, 'current_stock' => 2]));

        $this->assertFalse(StockPolicy::ready());
        $this->assertSame(0, app(InventoryStock::class)->take($product, 2));
        $this->assertNull(app(InventoryStock::class)->take($product, 1));
        $this->assertTrue(app(InventoryStock::class)->giveBack(self::STORE, $product->id, 1, 1));
        $this->assertSame(1, (int) $product->fresh()->current_stock);
    }

    private function product(array $values = []): Product
    {
        $product = new Product();
        $product->forceFill($values + ['store_id' => self::STORE, 'name' => 'Widget', 'sku' => 'A', 'price' => 10, 'product_type' => 'physical',
            'track_inventory' => 1, 'current_stock' => 5, 'safety_stock' => 1, 'backorder_limit' => 10, 'qty_backordered' => 0])->saveQuietly();

        return $product;
    }

    /** @return array{0: Order, 1: OrderItem, 2: Product} */
    private function placedOrder(int $quantity): array
    {
        $product = $this->product();
        $order = new Order();
        $order->forceFill(['store_id' => self::STORE, 'status' => 'Awaiting Payment', 'is_draft' => 0, 'order_number' => '100', 'total_amount' => 0])->saveQuietly();
        $item = OrderItem::create(['store_id' => self::STORE, 'order_id' => $order->id, 'product_id' => $product->id, 'quantity' => $quantity, 'price' => 10]);
        $this->assertTrue(app(InventoryStock::class)->reserveLine($order, $item, $product));

        return [$order, $item, $product];
    }

    private function assertStock(Product $product, int $onHand, int $backordered): void
    {
        $fresh = $product->fresh();
        $this->assertSame([$onHand, $backordered], [(int) $fresh->current_stock, (int) $fresh->qty_backordered]);
    }

    private function assertInvalid(callable $call, string $field): void
    {
        try {
            $call();
            $this->fail("Expected {$field} to be refused.");
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($field, $e->errors());
        }
    }

    private function request(array $body, string $method = 'POST'): Request
    {
        $request = Request::create('/api/dashboard/x', $method, $body);
        $request->attributes->set('resolved_store', (object) ['id' => 1, 'legacy_store_id' => self::STORE, 'name' => 'QA']);
        $this->app->instance('request', $request);

        return $request;
    }

    private function migration(): object
    {
        return require base_path('database/migrations/tenant/2026_12_24_000001_add_backorder_inventory.php');
    }

    private function createSchema(): void
    {
        Schema::connection('central')->create('stores', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('legacy_store_id')->nullable();
            $table->string('name')->nullable();
        });
        $this->createTenantSchema();
    }

    private function createTenantSchema(): void
    {
        $tables = [
            'products' => ['name', 'slug', 'sku', 'price', 'item_type', 'product_type', 'dimensions'],
            'product_identifiers' => ['product_id', 'mpn', 'upc', 'gtin', 'bpn'],
            'orders' => ['status', 'order_number', 'user_id', 'deleted_at'],
            'order_items' => ['order_id', 'product_id', 'price', 'total'],
            'order_timelines' => ['order_id', 'event_type', 'title', 'details', 'icon'],
            // Read by the product resource.
            'categories' => ['name', 'parent_id'],
            'category_product' => ['product_id', 'category_id'],
            'product_images' => ['product_id', 'path', 'url', 'is_primary', 'sort_order'],
            'product_contents' => ['product_id'],
            'product_seo' => ['product_id'],
            'reviews' => ['product_id', 'rating', 'status'],
            'brands' => ['name'],
            'staff_logs' => ['user_id', 'username', 'action', 'ip_address', 'action_type', 'model_type', 'model_id', 'old_values', 'new_values'],
            'inventory_settings' => ['product_no_longer_sold', 'option_no_longer_sold', 'update_stock_levels', 'stock_level_display', 'out_of_stock_message',
                'backorder_messages', 'more_available_for_backorder', 'shipping_expectation_message', 'low_stock_email', 'out_of_stock_email'],
        ];
        $numbers = [
            'products' => ['track_inventory', 'current_stock', 'low_stock'],
            'orders' => ['is_draft', 'total_amount', 'shipping_cost'],
            'order_items' => ['quantity'],
            'inventory_settings' => ['auto_adjust_stock_on_refund_cancel', 'show_oos_on_listing', 'show_quantity_on_backorder', 'show_backorder_message',
                'show_quantity_on_hand', 'show_backorder_availability_prompt', 'show_shipping_expectation'],
        ];
        foreach ($tables as $name => $columns) {
            Schema::connection('tenant')->create($name, function (Blueprint $table) use ($columns, $numbers, $name) {
                $table->id();
                $table->unsignedBigInteger('store_id')->nullable();
                foreach ($columns as $column) {
                    $table->text($column)->nullable();
                }
                foreach ($numbers[$name] ?? [] as $column) {
                    $table->integer($column)->default(0);
                }
                $table->timestamps();
            });
        }
    }
}
