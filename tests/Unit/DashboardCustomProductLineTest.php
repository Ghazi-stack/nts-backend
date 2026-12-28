<?php

namespace Tests\Unit;

use App\Http\Controllers\api\Web\OrderController;
use App\Models\OrderItem;
use App\Services\Shipping\ShippingPackageBuilder;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

/**
 * Dashboard "Add a custom product" (as in BigCommerce): a line with its own
 * name, optional SKU, price and quantity, not in the catalog. These checks
 * need no database.
 */
class DashboardCustomProductLineTest extends TestCase
{
    private function invokeController(string $method, ...$arguments)
    {
        $controller = (new \ReflectionClass(OrderController::class))->newInstanceWithoutConstructor();
        $reflection = new \ReflectionMethod(OrderController::class, $method);
        $reflection->setAccessible(true);

        return $reflection->isStatic()
            ? $reflection->invoke(null, ...$arguments)
            : $reflection->invoke($controller, ...$arguments);
    }

    /** Rules of a dashboard order endpoint (existing-customer, new-customer). */
    private function dashboardRules(): array
    {
        return [
            'products'              => 'required|array|min:1',
            'products.*.productId'  => 'exclude_if:products.*.custom,true|required_without:products.*.product_id|integer',
            'products.*.product_id' => 'exclude_if:products.*.custom,true|required_without:products.*.productId|integer',
            'products.*.quantity'   => 'required|integer|min:1',
            'products.*.price'      => 'nullable|numeric|min:0',
            ...$this->invokeController('customProductRules', 'products.*', true),
        ];
    }

    public function test_a_custom_line_needs_no_product_but_a_name_and_price(): void
    {
        $validator = Validator::make(['products' => [
            ['productId' => 5, 'quantity' => 1],
            ['custom' => true, 'name' => 'Gift wrap', 'sku' => 'GW-1', 'price' => 4.5, 'quantity' => 2],
        ]], $this->dashboardRules());

        $this->assertFalse($validator->fails(), json_encode($validator->errors()->toArray()));
        $validated = $validator->validated()['products'];
        $this->assertSame(5, $validated[0]['productId']);
        $this->assertSame('Gift wrap', $validated[1]['name']);
        $this->assertArrayNotHasKey('productId', $validated[1]);

        $missing = Validator::make(['products' => [['custom' => true, 'quantity' => 1]]], $this->dashboardRules());
        $this->assertTrue($missing->fails());
        $this->assertArrayHasKey('products.0.name', $missing->errors()->toArray());
        $this->assertArrayHasKey('products.0.price', $missing->errors()->toArray());
    }

    public function test_a_catalog_line_still_needs_its_product(): void
    {
        $validator = Validator::make(['products' => [['quantity' => 1]]], $this->dashboardRules());

        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('products.0.productId', $validator->errors()->toArray());
    }

    public function test_order_calculate_keeps_a_price_only_on_custom_lines(): void
    {
        $rules = [
            'products.*.product_id' => 'exclude_if:products.*.custom,true|required|integer',
            'products.*.quantity'   => 'required|integer|min:1',
            ...$this->invokeController('customProductRules', 'products.*', false),
        ];
        $validated = Validator::make(['products' => [
            ['product_id' => 3, 'quantity' => 1, 'price' => 0.01],
            ['custom' => true, 'name' => 'Setup fee', 'price' => 20, 'quantity' => 1],
        ]], $rules)->validate()['products'];

        $this->assertArrayNotHasKey('price', $validated[0], 'A storefront catalog price is never read.');
        $this->assertSame(20, $validated[1]['price']);
    }

    public function test_custom_lines_are_refused_outside_the_dashboard(): void
    {
        $refusal = $this->invokeController('customProductRefusal', [['custom' => true, 'name' => 'X', 'price' => 1, 'quantity' => 1]], false);
        $this->assertSame(422, $refusal->status());

        $this->assertNull($this->invokeController('customProductRefusal', [['product_id' => 1, 'quantity' => 1]], false));
    }

    public function test_custom_line_shape(): void
    {
        $line = $this->invokeController('customProductLine', ['custom' => 'true', 'name' => '  Engraving ', 'sku' => '', 'price' => '12.345', 'quantity' => '3'], 2);

        $this->assertSame([
            'product_id' => 0,
            'custom'     => true,
            'name'       => 'Engraving',
            'sku'        => null,
            'quantity'   => 3,
            'price'      => 12.35,
        ], $line);
        $this->assertSame(['product_id' => null, 'product_name' => 'Engraving', 'product_sku' => null, 'is_custom' => true], $this->invokeController('customOrderItemColumns', $line));
    }

    public function test_shipping_lines_carry_the_custom_price_without_a_product(): void
    {
        $lines = ShippingPackageBuilder::dashboardLines([
            ['product_id' => 7, 'quantity' => 2],
            ['custom' => true, 'name' => 'Engraving', 'price' => 30, 'quantity' => 1],
        ], 1.5);

        $this->assertSame(['product_id' => 7, 'quantity' => 2], $lines[0]);
        $this->assertTrue($lines[1]['custom']);
        $this->assertSame(1, $lines[1]['quantity']);
        $this->assertEqualsWithDelta(20.0, $lines[1]['unit_price'], 0.0001, 'Charge price in the store default currency.');
    }

    public function test_order_item_names_a_custom_line_by_its_own_name(): void
    {
        $item = (new OrderItem())->forceFill([
            'product_id' => null, 'is_custom' => 1, 'product_name' => 'Engraving', 'product_sku' => 'ENG',
            'price' => 30, 'quantity' => 2,
        ]);

        $this->assertTrue($item->isCustomLine());
        $this->assertSame('Engraving', $item->displayName());
        $this->assertSame('ENG', $item->displaySku());
        $array = $item->customProductArray();
        $this->assertNull($array['id']);
        $this->assertTrue($array['isCustom']);
        $this->assertSame(2, $array['quantity']);

        $catalogLine = (new OrderItem())->forceFill(['product_id' => 3, 'price' => 10, 'quantity' => 1]);
        $this->assertFalse($catalogLine->isCustomLine());
    }
}
