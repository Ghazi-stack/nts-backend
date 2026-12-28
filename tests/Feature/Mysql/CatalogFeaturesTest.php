<?php

namespace Tests\Feature\Mysql;

use App\Http\Controllers\api\Admin\InventoryItemController;
use App\Http\Controllers\api\Admin\PriceListController;
use App\Http\Controllers\api\Admin\ProductController;
use App\Http\Controllers\api\Admin\ProductOptionController;
use App\Http\Controllers\api\Admin\SharedOptionController;
use App\Http\Controllers\api\Admin\SkuTransferController;
use App\Http\Controllers\api\Admin\StorefrontFilterController;
use App\Http\Controllers\api\Web\OrderController;
use App\Models\Product;
use App\Models\User;
use App\Services\InventoryStock;
use App\Services\TenantCredentialResolver;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\Support\MysqlIntegrationTestCase;

/**
 * Options and variants, modifiers, price lists, pre-orders, manual related
 * products, filtering and SKU files: from the dashboard to the storefront,
 * the cart and the order.
 *
 * @group mysql
 */
class CatalogFeaturesTest extends MysqlIntegrationTestCase
{
    private const STORE_ID = 4;
    private const HEADERS = ['X-Store-Hash' => 'store-abcdefghijkl', 'X-Session-ID' => 'guest-features'];

    private object $store;
    private int $usd;
    private int $shirt;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Storage::fake('s3');
        config(['mail.admin_notification_address' => null]);
        DB::connection('central')->table('stores')->insert([
            'id' => 1, 'store_hash' => 'store-abcdefghijkl', 'legacy_store_id' => self::STORE_ID, 'name' => 'Alpha Store',
            'base_url' => 'https://alpha.example', 'tenant_database' => self::TENANT_DB,
            'provisioning_status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->store = DB::connection('central')->table('stores')->where('id', 1)->first();
        $resolver = Mockery::mock(TenantCredentialResolver::class);
        $resolver->shouldReceive('connectByStoreHash')->andReturn($this->store);
        $resolver->shouldReceive('disconnect')->zeroOrMoreTimes();
        $this->app->instance(TenantCredentialResolver::class, $resolver);

        $currency = ['store_id' => self::STORE_ID, 'decimal_places' => 2, 'enabled' => true, 'is_transactional' => true, 'created_at' => now(), 'updated_at' => now()];
        $this->usd = DB::table('currencies')->insertGetId($currency + ['code' => 'USD', 'name' => 'USD', 'symbol' => '$', 'exchange_rate' => 1, 'is_default' => true]);
        DB::table('currencies')->insert($currency + ['code' => 'EUR', 'name' => 'EUR', 'symbol' => '€', 'exchange_rate' => 0.5, 'is_default' => false]);
        DB::table('store_settings')->insert(['store_id' => self::STORE_ID, 'miscellaneous' => json_encode(['startingOrderNumber' => '1001']), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('store_payment_methods')->insert(['store_id' => self::STORE_ID, 'method_code' => 'cash_on_delivery', 'category' => 'offline', 'display_name' => 'Cash on delivery', 'is_enabled' => true, 'is_configured' => true, 'available_currencies' => json_encode(['*']), 'configuration' => json_encode(['delivery_information' => 'Pay the courier.']), 'created_at' => now(), 'updated_at' => now()]);
        $zone = DB::table('shipping_zones')->insertGetId(['store_id' => self::STORE_ID, 'name' => 'US', 'zone_type' => 'country', 'countries' => json_encode(['US']), 'is_active' => true, 'handling_fee_type' => 'none', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('shipping_methods')->insert(['id' => 41, 'shipping_zone_id' => $zone, 'store_id' => self::STORE_ID, 'method_type' => 'flat_rate', 'display_name' => 'Standard', 'is_active' => true, 'flat_rate_amount' => 5, 'flat_rate_type' => 'per_order', 'use_discounted_subtotal' => false, 'created_at' => now(), 'updated_at' => now()]);

        $this->shirt = $this->product('SHIRT', ['price' => 20, 'track_inventory' => 1, 'weight' => 1]);
    }

    // ------------------------------------------------- options and variants

    public function test_variants_are_made_priced_sold_and_their_stock_follows(): void
    {
        $data = $this->withVariants();
        $this->assertCount(4, $data['variants']);
        [$small, $large] = [$this->variantOf($data, 'S', 'Red'), $this->variantOf($data, 'L', 'Red')];
        $data = $this->saveVariants([
            ['id' => $small['id'], 'currentStock' => 3],
            ['id' => $large['id'], 'sku' => 'SHIRT-L-RED', 'price' => 25, 'currentStock' => 2, 'upc' => '012345'],
        ], ['inventoryTracking' => 'variant']);
        $this->assertEquals(25, $this->variantOf($data, 'L', 'Red')['calculatedPrice']);
        $this->assertSame(5, $this->stock($this->shirt), 'The product shows the sum of its variants.');

        // Storefront: choices and prices, no variant rows in lists.
        $page = $this->getJson('/api/web/products/get-product/SHIRT', self::HEADERS)->assertOk()->json();
        $product = $page['data'] ?? $page['product'] ?? $page;
        $this->assertTrue($product['hasOptions'], json_encode($page));
        $this->assertEquals(['min' => 20, 'max' => 25], $product['priceRange']);
        $this->assertSame(['Size', 'Color'], array_column($product['options'], 'displayName'));
        $list = $this->getJson('/api/web/products/products', self::HEADERS)->assertOk()->json('data');
        $this->assertSame(['SHIRT'], array_column($list, 'sku'));
        $found = $this->getJson('/api/web/search?q=SHIRT-L-RED', self::HEADERS)->assertOk()->json('data.products.items');
        $this->assertSame(['SHIRT'], array_column($found, 'sku'), 'A variant SKU finds its product.');

        $chosen = $this->postJson("/api/web/products/{$this->shirt}/selection", ['selections' => $this->selections($data, ['Size' => 'L', 'Color' => 'Red'])], self::HEADERS)->assertOk()->json('data');
        $this->assertEquals([25, 'SHIRT-L-RED', 2], [$chosen['unitPrice'], $chosen['sku'], $chosen['availableToSell']]);

        // The product itself is not sold without its choices.
        $this->adds(422, ['productId' => $this->shirt, 'quantity' => 1]);
        $this->adds(422, ['productId' => $this->shirt, 'quantity' => 3, 'variantId' => $large['id']]);
        $this->adds(201, ['productId' => $this->shirt, 'quantity' => 2, 'selections' => $this->selections($data, ['Size' => 'L', 'Color' => 'Red'])]);
        $line = $this->cart()[0];
        $this->assertSame([$large['productId'], $this->shirt], [$line['productId'], $line['catalogProductId']], json_encode($line));
        $this->assertSame(['L', 'Red'], array_column($line['productOptions'], 'value'));

        $this->placeOrder([[$this->shirt, 1]], 2500, 'no-options')->assertStatus(422);
        $order = $this->placeOrder([[$large['productId'], 2]], 5500, 'variant');
        $order->assertOk();
        $this->assertSame([0, 3], [$this->stock($large['productId']), $this->stock($this->shirt)]);
        $item = DB::table('order_items')->first();
        $this->assertSame(['L', 'Red'], array_column(json_decode($item->options, true), 'value'));
        $this->assertEquals(25, $item->price);

        // Given back: the variant and the sum.
        app(InventoryStock::class)->giveBack(self::STORE_ID, $large['productId'], 2);
        $this->assertSame([2, 5], [$this->stock($large['productId']), $this->stock($this->shirt)]);
    }

    public function test_changing_options_keeps_variants_and_removes_what_is_gone(): void
    {
        $data = $this->withVariants();
        $large = $this->variantOf($data, 'L', 'Red');
        $this->saveVariants([['id' => $large['id'], 'sku' => 'KEEP', 'price' => 30]]);

        $options = $data['options'];
        array_splice($options[1]['values'], 1, 1); // no Blue
        $options[0]['values'][] = ['label' => 'XL'];
        $after = $this->saveOptions(['options' => $options]);
        $this->assertCount(3, $after['variants']);
        $kept = $this->variantOf($after, 'L', 'Red');
        $this->assertSame([$large['id'], 'KEEP', $large['productId']], [$kept['id'], $kept['sku'], $kept['productId']]);

        // The product's price and name reach variants without their own.
        app(ProductController::class)->updateSingleProduct($this->request(['name' => 'Tee', 'price' => 22, 'purchasabilityStatus' => 'available']), $this->shirt);
        $small = Product::findOrFail($this->variantOf($after, 'S', 'Red')['productId']);
        $this->assertEquals([22, 'Tee (Size: S, Color: Red)'], [(float) $small->price, $small->name]);
        $this->assertEquals(30, (float) Product::findOrFail($kept['productId'])->price);

        $this->assertSame([], $this->saveOptions(['options' => []])['variants']);
        DB::table('products')->where('id', $this->shirt)->update(['current_stock' => 1]);
        $this->adds(201, ['productId' => $this->shirt, 'quantity' => 1]);
    }

    public function test_a_sku_belongs_to_one_product_or_variant(): void
    {
        $data = $this->withVariants();
        $this->product('MUG', []);
        [$first, $second] = $data['variants'];
        $swapped = $this->saveVariants([['id' => $first['id'], 'sku' => $second['sku']], ['id' => $second['id'], 'sku' => $first['sku']]])['variants'];
        $this->assertSame([$second['sku'], $first['sku']], [$swapped[0]['sku'], $swapped[1]['sku']]);
        try {
            $this->saveVariants([['id' => $data['variants'][0]['id'], 'sku' => 'mug']]);
            $this->fail('The SKU is taken.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('variants.0.sku', $exception->errors());
        }
        $response = app(ProductController::class)->addProduct($this->request(['name' => 'X', 'price' => 1, 'sku' => $data['variants'][0]['sku'], 'dimensions' => ['weight' => 1]]));
        $this->assertSame(422, $response->status(), $response->getContent());
    }

    public function test_shared_options_reach_every_product_using_them(): void
    {
        $shared = app(SharedOptionController::class)->store($this->request(['kind' => 'option', 'name' => 'Cup size', 'displayName' => 'Size', 'type' => 'dropdown', 'values' => [['label' => 'Small'], ['label' => 'Big']]]))->getData(true)['data'];
        $data = $this->saveOptions(['options' => [['sharedOptionId' => $shared['id']]]]);
        $this->assertCount(2, $data['variants']);

        app(SharedOptionController::class)->update($this->request(['values' => [...$shared['values'], ['label' => 'Huge']]]), $shared['id']);
        $data = app(ProductOptionController::class)->show($this->shirt)->getData(true)['data'];
        $this->assertSame(['Small', 'Big', 'Huge'], array_column($data['options'][0]['values'], 'label'));
        $this->assertCount(3, $data['variants']);
    }

    // ------------------------------------------------------------ modifiers

    public function test_modifiers_change_price_and_weight_and_stay_with_the_order(): void
    {
        $gift = $this->product('GIFT', ['price' => 4, 'track_inventory' => 1, 'current_stock' => 3]);
        DB::table('products')->where('id', $this->shirt)->update(['current_stock' => 10]);
        $data = $this->saveOptions(['modifiers' => [
            ['displayName' => 'Engraving', 'type' => 'textField', 'isRequired' => true, 'settings' => ['maxLength' => 5]],
            ['displayName' => 'Gift wrap', 'type' => 'checkbox', 'values' => [['label' => 'Yes', 'priceAdjustment' => ['type' => 'fixed', 'value' => 3], 'weightAdjustment' => ['type' => 'fixed', 'value' => 0.5]]]],
            ['displayName' => 'Extra', 'type' => 'productPickList', 'settings' => ['adjustsInventory' => true, 'adjustsPrice' => true], 'values' => [['label' => 'Gift', 'productId' => $gift]]],
            ['displayName' => 'Logo', 'type' => 'fileUpload'],
        ]]);
        [$engraving, $wrap, $extra, $logo] = $data['modifiers'];
        $token = $this->post("/api/web/products/{$this->shirt}/option-files", ['optionId' => $logo['id'], 'file' => UploadedFile::fake()->createWithContent('logo.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='))], self::HEADERS)->assertCreated()->json('data.fileToken');
        $this->post("/api/web/products/{$this->shirt}/option-files", ['optionId' => $logo['id'], 'file' => UploadedFile::fake()->create('x.php', 1)], self::HEADERS + ['Accept' => 'application/json'])->assertStatus(422);

        $selections = [['optionId' => $engraving['id'], 'value' => 'Sam'], ['optionId' => $wrap['id'], 'value' => true], ['optionId' => $extra['id'], 'valueId' => $extra['values'][0]['id']], ['optionId' => $logo['id'], 'value' => $token]];
        $price = $this->postJson("/api/web/products/{$this->shirt}/selection", ['selections' => $selections], self::HEADERS)->assertOk()->json('data');
        $this->assertEquals([27, 1.5], [$price['unitPrice'], $price['weight']]);

        $this->adds(422, ['productId' => $this->shirt, 'quantity' => 1]);
        $this->adds(422, ['productId' => $this->shirt, 'quantity' => 1, 'selections' => [['optionId' => $engraving['id'], 'value' => 'Too long']]]);
        $this->adds(201, ['productId' => $this->shirt, 'quantity' => 2, 'selections' => $selections]);
        $this->adds(201, ['productId' => $this->shirt, 'quantity' => 1, 'selections' => [['optionId' => $engraving['id'], 'value' => 'Kim']]]);
        $lines = $this->cart();
        $this->assertCount(2, $lines, 'Different choices are different lines.');
        $line = collect($lines)->firstWhere('quantity', 2);

        $this->placeOrder([[$line['productId'], 2]], 5900, 'modifiers')->assertOk();
        $this->assertSame([8, 1], [$this->stock($this->shirt), $this->stock($gift)]);
        $this->assertSame('SHIRT', \App\Models\OrderItem::first()->product->sku);
        $options = json_decode(DB::table('order_items')->value('options'), true);
        $this->assertSame(['Sam', 'Yes', 'Gift', 'logo.png'], array_column($options, 'value'));
    }

    // ---------------------------------------------------------- price lists

    public function test_price_lists_change_prices_for_a_group_and_a_currency(): void
    {
        $data = $this->withVariants();
        $large = $this->variantOf($data, 'L', 'Red');
        $lists = app(PriceListController::class);
        $created = $lists->save($this->request(['name' => 'Trade', 'isActive' => true, 'assignments' => [['customerGroup' => 'vip']]]));
        $this->assertSame(201, $created->status(), $created->getContent());
        $id = $created->getData(true)['data']['id'];
        $lists->saveRecords($this->request(['records' => [
            ['productId' => $large['productId'], 'price' => 15, 'bulkPricingTiers' => [['minQty' => 3, 'price' => 10]], 'discountType' => 'percent'],
            ['productId' => $this->shirt, 'currencyCode' => 'EUR', 'price' => 7],
        ]]), $id);
        $rows = $lists->records($this->request(['search' => 'SHIRT', 'onlyPriced' => 1], 'GET'), $id)->getData(true)['data'];
        $this->assertSame([$large['productId']], array_column($rows, 'productId'));

        $calculate = fn (int $quantity) => $this->calculate([[$large['productId'], $quantity]]);
        $this->assertSame(2000, $calculate(1)['amount'], 'Not for guests.');
        $this->signIn('vip');
        $this->assertSame(1500, $calculate(1)['amount']);
        $this->assertSame(4050, $calculate(3)['amount']);

        $lists->save($this->request(['isActive' => false]), $id);
        $this->assertSame(2000, $calculate(1)['amount']);
    }

    public function test_two_price_lists_cannot_have_the_same_group_and_priority(): void
    {
        $lists = app(PriceListController::class);
        $lists->save($this->request(['name' => 'A', 'assignments' => [['customerGroup' => null]]]));
        $this->expectException(ValidationException::class);
        $lists->save($this->request(['name' => 'B', 'assignments' => [['customerGroup' => null]]]));
    }

    // ------------------------------------------------ pre-orders and related

    public function test_a_pre_order_is_sold_with_its_date_until_release(): void
    {
        $this->request([]);
        $release = now()->addDays(5)->format('Y-m-d');
        $response = app(ProductController::class)->updateSingleProduct($this->request(['purchasabilityStatus' => 'preOrder', 'releaseDate' => $release, 'preOrderMessage' => 'Ships %%DATE%%', 'removePreOrderOnRelease' => true]), $this->shirt);
        $this->assertSame(200, $response->status(), $response->getContent());
        DB::table('products')->where('id', $this->shirt)->update(['current_stock' => 5]);

        $read = function () {
            $page = $this->getJson('/api/web/products/get-product/SHIRT', self::HEADERS)->assertOk()->json();

            return $page['data'] ?? $page;
        };
        $this->assertSame([true, $release], [$read()['isPreOrder'], $read()['releaseDate']]);
        $this->assertStringStartsWith('Ships ', $read()['preOrderMessage']);
        $this->adds(201, ['productId' => $this->shirt, 'quantity' => 1]);
        $this->placeOrder([[$this->shirt, 1]], 2500, 'pre-order')->assertOk();
        $this->assertSame([1, $release], [(int) DB::table('order_items')->value('is_pre_order'), substr((string) DB::table('order_items')->value('release_date'), 0, 10)]);

        $this->travel(6)->days();
        \App\Services\ProductCache::bump(self::STORE_ID);
        $this->assertFalse($read()['isPreOrder']);
        $this->assertSame('available', $read()['purchasabilityStatus']);
    }

    public function test_related_products_can_be_chosen(): void
    {
        [$mug, $cap] = [$this->product('MUG', []), $this->product('CAP', [])];
        $response = app(ProductController::class)->updateSingleProduct($this->request(['showRelatedProducts' => false, 'relatedProductIds' => [$cap, $mug]]), $this->shirt);
        $this->assertSame(200, $response->status(), $response->getContent());
        $related = $this->getJson("/api/web/products/related-products?productId={$this->shirt}", self::HEADERS)->assertOk()->json('data');
        $this->assertSame(['CAP', 'MUG'], array_column($related, 'sku'));
    }

    // ------------------------------------------------------------ filtering

    public function test_filters_narrow_lists_and_count(): void
    {
        $this->withVariants();
        $category = DB::table('categories')->insertGetId(['store_id' => self::STORE_ID, 'name' => 'Clothes', 'slug' => 'clothes', 'description' => '', 'channel' => 'web', 'is_visible' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $mug = $this->product('MUG', ['price' => 5, 'free_shipping' => 1, 'custom_fields' => json_encode(['Material' => 'Clay'])]);
        $cap = $this->product('CAP', ['price' => 50, 'sale_price' => 9, 'custom_fields' => json_encode(['Material' => 'Wool'])]);
        foreach ([$this->shirt, $mug, $cap] as $id) {
            DB::table('category_product')->insert(['category_id' => $category, 'product_id' => $id]);
        }
        $search = fn (array $filters = []) => $this->getJson('/api/web/search?' . http_build_query(['categories' => $category, 'filters' => $filters]), self::HEADERS)->assertOk()->json('data');
        $this->assertSame([false, []], [$search()['filteringEnabled'], $search()['filters']]);

        $controller = app(StorefrontFilterController::class);
        $filters = $controller->show($this->request([], 'GET'))->getData(true)['data']['filters'];
        $this->assertSame(['category', 'brand', 'price', 'rating', 'other', 'option', 'option', 'customField'], array_column($filters, 'type'));
        $filters = array_map(fn ($filter) => ['isVisible' => true] + $filter, $filters);
        $saved = $controller->update($this->request(['isEnabled' => true, 'filters' => $filters]));
        $this->assertSame(200, $saved->status(), $saved->getContent());

        $data = $search();
        $facets = collect($data['filters'])->keyBy('displayName');
        $this->assertEquals([5, 20], [$facets['Price']['min'], $facets['Price']['max']], 'The sale price counts.');
        $this->assertSame([['Clay', 1], ['Wool', 1]], array_map(fn ($value) => [$value['label'], $value['count']], $facets['Material']['values']));
        $this->assertSame(['L', 'S'], array_column($facets['Size']['values'], 'label'));

        $skus = fn (array $filters) => collect($search($filters)['products']['items'])->pluck('sku')->sort()->values()->all();
        $this->assertSame(['CAP', 'MUG'], $skus([$facets['Material']['key'] => ['Clay', 'Wool']]));
        $this->assertSame(['SHIRT'], $skus([$facets['Size']['key'] => ['L']]));
        $this->assertSame(['CAP', 'MUG'], $skus(['price' => ['max' => 10]]));
        $this->assertSame(['MUG'], $skus(['price' => ['max' => 10], 'other' => ['hasFreeShipping']]));
        $narrowed = collect($search([$facets['Material']['key'] => ['Clay']])['filters'])->keyBy('displayName');
        $this->assertCount(2, $narrowed['Material']['values'], 'Its own choice does not hide the others.');
        $this->assertTrue($narrowed['Material']['values'][0]['isSelected']);

        // One category's own list, and back.
        $controller->update($this->request(['categoryId' => $category, 'filters' => [['type' => 'brand', 'displayName' => 'Maker', 'isVisible' => true], ['type' => 'price', 'displayName' => 'Cost', 'isVisible' => true]]]));
        $this->assertSame(['Cost'], array_column($search()['filters'], 'displayName'), 'A filter without values is not shown.');
        $controller->reset($category);
        $this->assertContains('Price', array_column($search()['filters'], 'displayName'));

        // Prices of a customer group may differ from the catalog.
        $this->signIn('vip');
        $this->assertNotContains('Price', array_column($search()['filters'], 'displayName'));
    }

    // ----------------------------------------------- SKU files and inventory

    public function test_skus_are_exported_and_imported_row_by_row(): void
    {
        $data = $this->withVariants();
        $this->saveVariants([], ['inventoryTracking' => 'variant']);
        $response = app(SkuTransferController::class)->export($this->request([], 'GET'));
        $rows = array_map(fn ($line) => str_getcsv($line, ',', '"', ''), file($response->getFile()->getPathname(), FILE_IGNORE_NEW_LINES));
        $this->assertCount(5, $rows);
        $this->assertSame('Size=S; Color=Red', $rows[1][3]);

        $csv = "Product SKU,Options,SKU,Price,Stock Level\nSHIRT,color=red; size = l,NEW-L,31,7\nSHIRT,Size=Z; Color=Red,A,1,1\nSHIRT,Size=S; Color=Red,NEW-L,1,1\n";
        $result = app(SkuTransferController::class)->import($this->request([], 'POST', ['file' => UploadedFile::fake()->createWithContent('skus.csv', $csv)]))->getData(true)['data'];
        $this->assertSame([1, 2, [3, 4]], [$result['updated'], $result['skipped'], array_column($result['errors'], 'row')], json_encode($result));
        $large = Product::findOrFail($this->variantOf($data, 'L', 'Red')['productId']);
        $this->assertEquals(['NEW-L', 31, 7], [$large->sku, (float) $large->price, $large->current_stock]);
        $this->assertSame(7, $this->stock($this->shirt));
    }

    public function test_edit_inventory_lists_the_variants_that_hold_the_stock(): void
    {
        $data = $this->withVariants();
        $inventory = app(InventoryItemController::class);
        $list = fn () => $inventory->index($this->request(['productIds' => (string) $this->shirt], 'GET'))->getData(true)['data'];
        $this->assertSame([$this->shirt], array_column($list(), 'productId'));

        $this->saveVariants([], ['inventoryTracking' => 'variant']);
        $this->assertSame(array_column($data['variants'], 'productId'), array_column($list(), 'productId'));
        $saved = $inventory->update($this->request(['items' => [['productId' => $data['variants'][0]['productId'], 'adjustBy' => 4]]], 'PUT'));
        $this->assertSame(200, $saved->status(), $saved->getContent());
        $this->assertSame(4, $this->stock($this->shirt));
    }

    public function test_deleting_a_product_removes_its_variants(): void
    {
        $this->withVariants();
        $response = app(ProductController::class)->destroyProduct($this->request([], 'DELETE'), $this->shirt);
        $this->assertSame(200, $response->status(), $response->getContent());
        $this->assertSame([0, 0, 0], [DB::table('products')->where('parent_id', $this->shirt)->count(), DB::table('product_variants')->count(), DB::table('product_options')->count()]);
    }

    // -------------------------------------------------------------- helpers

    private function withVariants(): array
    {
        return $this->saveOptions(['options' => [
            ['displayName' => 'Size', 'type' => 'rectangleList', 'values' => [['label' => 'S'], ['label' => 'L']]],
            ['displayName' => 'Color', 'type' => 'swatch', 'values' => [['label' => 'Red', 'swatchColors' => ['#ff0000']], ['label' => 'Blue']]],
        ]]);
    }

    private function saveOptions(array $input): array
    {
        $response = app(ProductOptionController::class)->update($this->request($input, 'PUT'), $this->shirt, app(\App\Services\Catalog\OptionWriter::class));

        return $response->getData(true)['data'];
    }

    private function saveVariants(array $variants, array $extra = []): array
    {
        return app(ProductOptionController::class)->updateVariants($this->request($extra + ['variants' => $variants], 'PUT'), $this->shirt)->getData(true)['data'];
    }

    private function variantOf(array $data, string ...$labels): array
    {
        return collect($data['variants'])->first(fn ($variant) => array_column($variant['choices'], 'value') === $labels) ?? $this->fail(implode('/', $labels) . ' is missing: ' . json_encode($data['variants']));
    }

    private function selections(array $data, array $choices): array
    {
        return collect($data['options'])->map(fn ($option) => ['optionId' => $option['id'], 'valueId' => collect($option['values'])->firstWhere('label', $choices[$option['displayName']])['id']])->all();
    }

    private function product(string $sku, array $columns): int
    {
        $id = DB::table('products')->insertGetId($columns + ['store_id' => self::STORE_ID, 'name' => ucfirst(strtolower($sku)), 'slug' => strtolower($sku), 'sku' => $sku, 'price' => 20,
            'visible_on_storefront' => 1, 'allow_purchase' => 1, 'purchasability_status' => 'available', 'created_at' => now(), 'updated_at' => now()]);
        \App\Services\ProductCache::bump(self::STORE_ID);

        return $id;
    }

    private function stock(int $productId): int
    {
        return (int) DB::table('products')->where('id', $productId)->value('current_stock');
    }

    private function signIn(string $group): void
    {
        $customer = DB::table('customers')->insertGetId(['store_id' => self::STORE_ID, 'first_name' => 'Ada', 'last_name' => 'L', 'email' => 'ada@example.test', 'customer_group' => $group, 'created_at' => now(), 'updated_at' => now()]);
        $user = DB::table('users')->insertGetId(['store_id' => self::STORE_ID, 'customer_id' => $customer, 'name' => 'Ada', 'email' => 'ada@example.test', 'password' => bcrypt('secret123'), 'userRole' => 2, 'created_at' => now(), 'updated_at' => now()]);
        Sanctum::actingAs(User::on('tenant')->findOrFail($user));
    }

    private function adds(int $status, array $line): void
    {
        $response = $this->postJson('/api/web/cart/add-cart', $line, self::HEADERS);
        $this->assertSame($status, $response->status(), $response->getContent());
    }

    private function cart(): array
    {
        return $this->getJson('/api/web/cart/list', self::HEADERS)->assertOk()->json('data');
    }

    private function calculate(array $lines): array
    {
        $response = $this->postJson('/api/web/orders/order-calculate', ['isMultiAddress' => false, 'selectedCurrency' => ['id' => $this->usd, 'exchangeRate' => 1], 'coupon' => null, 'manualDiscount' => 0,
            'products' => array_map(fn ($line) => ['product_id' => $line[0], 'quantity' => $line[1]], $lines)], self::HEADERS);
        $response->assertOk();

        return $response->json('data');
    }

    private function placeOrder(array $lines, int $amount, string $key)
    {
        return $this->postJson('/api/web/orders/place-order', [
            'paymentMethod' => 'Cash on delivery', 'paymentMethodCode' => 'cash_on_delivery', 'firstName' => 'Ada', 'lastName' => 'L', 'email' => 'ada@example.test',
            'addressLine1' => '1 Main Street', 'city' => 'Bakersfield', 'state' => 'CA', 'zip' => '93313', 'country' => 'US', 'isMultiAddress' => false, 'amount' => $amount,
            'method_id' => 41, 'destination' => ['country_code' => 'US', 'state' => 'CA', 'postal_code' => '93313'], 'selectedCurrency' => ['id' => $this->usd, 'exchangeRate' => 1],
            'products' => array_map(fn ($line) => ['product_id' => $line[0], 'quantity' => $line[1]], $lines),
        ], self::HEADERS + ['Idempotency-Key' => $key]);
    }

    private function request(array $data, string $method = 'POST', array $files = []): Request
    {
        $request = Request::create('/api/dashboard/products', $method, $data, [], $files);
        $request->headers->set('Accept', 'application/json');
        $request->attributes->set('resolved_store', $this->store);
        $request->attributes->set('tenant_store', (object) ['id' => self::STORE_ID]);
        $this->app->instance('request', $request);

        return $request;
    }
}
