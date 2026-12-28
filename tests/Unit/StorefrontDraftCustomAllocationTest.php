<?php

namespace Tests\Unit;

use App\Http\Controllers\api\Web\OrderController;
use App\Models\Currency;
use App\Models\Order;
use App\Models\OrderConsignment;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

/**
 * Storefront multi-address checkout of a merchant draft: the shopper splits
 * the draft's custom products between the addresses with
 * {customItemId, quantity} lines, as BigCommerce allocates line items.
 * No database: the consignment install check is primed.
 */
class StorefrontDraftCustomAllocationTest extends TestCase
{
    private function allocate(array $destinations, array $draftLines, ?Order $draft)
    {
        $controller = (new \ReflectionClass(OrderController::class))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod(OrderController::class, 'allocateDraftCustomItems');
        $method->setAccessible(true);

        return $method->invoke($controller, $destinations, $draftLines, $draft, $this->usd());
    }

    private function usd(): Currency
    {
        return (new Currency())->forceFill(['code' => 'USD', 'decimal_places' => 2]);
    }

    private function primeConsignmentsInstalled(): void
    {
        $key = (string) (new OrderConsignment())->getConnection()->getDatabaseName();
        $property = new \ReflectionProperty(OrderConsignment::class, 'installed');
        $property->setAccessible(true);
        $property->setValue(null, [$key => true]);
    }

    protected function tearDown(): void
    {
        // Never leave the primed install check to other tests.
        $property = new \ReflectionProperty(OrderConsignment::class, 'installed');
        $property->setAccessible(true);
        $property->setValue(null, []);

        parent::tearDown();
    }

    private function draftLines(): array
    {
        return [
            ['orderItemId' => 11, 'name' => 'Engraving', 'sku' => 'ENG-1', 'quantity' => 3, 'convertedPrice' => 10.5, 'lineTotal' => 31.5],
            ['orderItemId' => 12, 'name' => 'Setup fee', 'sku' => null, 'quantity' => 1, 'convertedPrice' => 99.0, 'lineTotal' => 99.0],
        ];
    }

    public function test_without_custom_item_lines_nothing_changes(): void
    {
        $destinations = [['products' => [['product_id' => 5, 'quantity' => 1]]]];

        [$result, $allocated] = $this->allocate($destinations, $this->draftLines(), new Order());

        $this->assertFalse($allocated);
        $this->assertSame($destinations, $result);
    }

    public function test_custom_items_are_split_between_addresses_at_the_draft_price(): void
    {
        $this->primeConsignmentsInstalled();
        $destinations = [
            ['products' => [['product_id' => 5, 'quantity' => 1], ['customItemId' => 11, 'quantity' => 2]]],
            ['products' => [['customItemId' => 11, 'quantity' => 1], ['customItemId' => 12, 'quantity' => 1]]],
        ];

        [$result, $allocated] = $this->allocate($destinations, $this->draftLines(), new Order());

        $this->assertTrue($allocated);
        $this->assertSame(['product_id' => 5, 'quantity' => 1], $result[0]['products'][0]);
        $this->assertSame(true, $result[0]['products'][1]['custom']);
        $this->assertSame('Engraving', $result[0]['products'][1]['name']);
        $this->assertSame(2, $result[0]['products'][1]['quantity']);
        $this->assertSame(21.0, $result[0]['products'][1]['lineTotal']);
        $this->assertSame(10.5, $result[1]['products'][0]['lineTotal']);
        $this->assertSame(99.0, $result[1]['products'][1]['lineTotal']);
        $this->assertSame(0, $result[1]['products'][1]['product_id']);
    }

    public function test_every_custom_item_must_be_fully_assigned(): void
    {
        $this->primeConsignmentsInstalled();

        $partial = $this->allocate([
            ['products' => [['customItemId' => 11, 'quantity' => 2]]],
            ['products' => [['customItemId' => 12, 'quantity' => 1]]],
        ], $this->draftLines(), new Order());
        $this->assertInstanceOf(JsonResponse::class, $partial);
        $this->assertSame(422, $partial->getStatusCode());
        $this->assertSame(11, $partial->getData(true)['customItemId']);

        $missing = $this->allocate([
            ['products' => [['customItemId' => 11, 'quantity' => 3]]],
        ], $this->draftLines(), new Order());
        $this->assertSame(12, $missing->getData(true)['customItemId']);

        $unknown = $this->allocate([
            ['products' => [['customItemId' => 99, 'quantity' => 1]]],
        ], $this->draftLines(), new Order());
        $this->assertSame(422, $unknown->getStatusCode());
        $this->assertSame(99, $unknown->getData(true)['customItemId']);
    }

    public function test_custom_item_lines_without_a_draft_are_refused(): void
    {
        $response = $this->allocate([['products' => [['customItemId' => 11, 'quantity' => 1]]]], [], null);

        $this->assertInstanceOf(JsonResponse::class, $response);
        $this->assertSame(422, $response->getStatusCode());
    }

    public function test_a_custom_item_line_needs_no_product_id(): void
    {
        $rules = [
            'destinations.*.products'              => 'required|array|min:1',
            'destinations.*.products.*.product_id' => 'exclude_with:destinations.*.products.*.customItemId|required|integer',
            'destinations.*.products.*.quantity'   => 'required|integer|min:1',
            'destinations.*.products.*.customItemId' => 'nullable|integer|min:1',
        ];

        $valid = Validator::make(['destinations' => [['products' => [
            ['customItemId' => 11, 'quantity' => 1],
            ['product_id' => 5, 'quantity' => 1],
        ]]]], $rules);
        $this->assertFalse($valid->fails(), json_encode($valid->errors()->toArray()));

        $invalid = Validator::make(['destinations' => [['products' => [['quantity' => 1]]]]], $rules);
        $this->assertTrue($invalid->fails());
        $this->assertArrayHasKey('destinations.0.products.0.product_id', $invalid->errors()->toArray());
    }
}
