<?php

namespace Tests\Feature;

use App\Http\Controllers\api\Admin\GiftCertificateController;
use App\Http\Controllers\api\Admin\OrderExportController;
use App\Http\Controllers\api\Admin\OrderToolController;
use App\Http\Controllers\api\Admin\OrderViewController;
use App\Models\GiftCertificate;
use App\Models\OrderExportFile;
use App\Models\OrderView;
use App\Models\Payment;
use App\Models\Product;
use App\Services\OrderExportWriter;
use App\Services\StockPolicy;
use App\Support\FraudStatus;
use App\Support\UsZipState;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Saved views, exports, gift certificates, custom products, stock warnings, fraud status, ZIP check. */
class OrderToolsTest extends TestCase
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
        $this->request([]);
    }

    protected function tearDown(): void
    {
        DB::purge('tenant');
        DB::purge('central');
        parent::tearDown();
    }

    public function test_views_are_saved_per_store_with_known_filters_only(): void
    {
        $views = app(OrderViewController::class);
        $row = $views->store($this->request(['name' => 'UK unpaid', 'filters' => ['status' => 'Awaiting Payment', 'guest' => true, 'coupon' => '']]))->getData(true)['data'];
        $this->assertSame(['status' => 'Awaiting Payment', 'guest' => 'true'], $row['filters']);

        $this->assertInvalid(fn () => $views->store($this->request(['name' => 'UK unpaid', 'filters' => ['status' => 'Shipped']])), 'name');
        $this->assertInvalid(fn () => $views->store($this->request(['name' => 'Bad', 'filters' => ['store_id' => 9]])), 'filters');
        $this->assertInvalid(fn () => $views->store($this->request(['name' => 'Empty', 'filters' => ['status' => '']])), 'filters');

        OrderView::create(['store_id' => 9, 'name' => 'Other store', 'filters' => ['status' => 'Shipped']]);
        $this->assertCount(1, $views->index()->getData(true)['data']);
        $this->assertSame(404, $views->destroy(OrderView::where('store_id', 9)->value('id'))->status());
    }

    public function test_payment_notes_are_added_to_an_edited_confirmation_template(): void
    {
        $this->mock(\App\Services\OrderPaymentMethodDetails::class)
            ->shouldReceive('forOrder')->andReturn(['accountInformation' => "ACME <Bank>\nAcc 1"]);
        $order = [
            'store_id' => self::STORE, 'currency_code' => 'USD', 'exchange_rate' => 1, 'total_amount' => 100,
            'display_currency_code' => 'GBP', 'display_currency_symbol' => '£', 'display_exchange_rate' => 0.75,
            'billingInformation' => ['payment_method' => 'Bank deposit', 'country' => 'GB'],
        ];

        $html = \App\Support\OrderPaymentEmailNotes::addTo('<body><p>Hi</p><a href="x" class="check-btn">Check</a></body>', $order);
        $this->assertStringContainsString('ACME &lt;Bank&gt;', $html);
        $this->assertStringContainsString('£75.00 GBP', $html);
        $this->assertLessThan(strpos($html, 'check-btn'), strpos($html, 'ACME'));

        // Nothing to say: the email is unchanged.
        $this->assertSame('<p>Hi</p>', \App\Support\OrderPaymentEmailNotes::addTo('<p>Hi</p>', ['currency_code' => 'USD']));
    }

    public function test_shipping_zone_comes_from_the_saved_rate(): void
    {
        $schema = Schema::connection('tenant');
        $schema->create('shipping_zones', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->string('name');
        });
        $schema->create('shipping_methods', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('shipping_zone_id');
        });
        $tenant = DB::connection('tenant');
        $tenant->table('shipping_zones')->insert([['id' => 1, 'store_id' => self::STORE, 'name' => 'UK'], ['id' => 2, 'store_id' => 9, 'name' => 'Other store']]);
        $tenant->table('shipping_methods')->insert([['id' => 11, 'shipping_zone_id' => 1], ['id' => 12, 'shipping_zone_id' => 2]]);
        $order = fn (array $rate) => ['store_id' => self::STORE, 'billingInformation' => ['shipping_data' => $rate]];

        $this->assertSame('UK', \App\Support\OrderShippingZone::nameFor($order(['method_id' => 11])));
        $this->assertNull(\App\Support\OrderShippingZone::nameFor($order(['method_id' => 12])));
        $this->assertNull(\App\Support\OrderShippingZone::nameFor($order(['display_name' => 'Custom'])));
    }

    public function test_gift_certificates_keep_a_balance_history_and_expire(): void
    {
        $gifts = app(GiftCertificateController::class);
        $created = $gifts->store($this->request(['amount' => 50, 'recipientEmail' => 'qa@example.test']));
        $this->assertSame(201, $created->status());
        $gift = $created->getData(true)['data'];
        $this->assertMatchesRegularExpression('/\A([A-Z2-9]{4}-){3}[A-Z2-9]{4}\z/', $gift['code']);
        $this->assertSame('USD', $gift['currencyCode']);

        $updated = $gifts->update($this->request(['balance' => 20, 'note' => 'Phone order']), $gift['id'])->getData(true)['data'];
        $this->assertEquals([50, -30], array_column($updated['history'], 'amount'));
        $this->assertInvalid(fn () => $gifts->update($this->request(['balance' => 60]), $gift['id']), 'balance');
        $this->assertSame(409, $gifts->destroy($gift['id'])->status());

        GiftCertificate::whereKey($gift['id'])->update(['expires_at' => now()->subDay()]);
        $this->assertSame('expired', $gifts->show($gift['id'])->getData(true)['data']['status']);
        $this->assertCount(1, $gifts->index($this->request(['status' => 'expired'], 'GET'))->getData(true)['data']);
        $this->assertCount(0, $gifts->index($this->request(['status' => 'active'], 'GET'))->getData(true)['data']);

        GiftCertificate::whereKey($gift['id'])->update(['store_id' => 9]);
        $this->assertSame(404, $gifts->show($gift['id'])->status());
    }

    public function test_export_options_and_templates_use_known_columns(): void
    {
        $columns = OrderExportWriter::columns(self::STORE);
        $this->assertSame('Order ID', $columns['orderId']);
        $this->assertCount(55, $columns, 'every heading has its own key');

        $exports = app(OrderExportController::class);
        $this->assertSame(201, $exports->saveTemplate($this->request(['name' => 'Short', 'format' => 'xml', 'columns' => ['orderId', 'orderStatus']]))->status());
        $this->assertInvalid(fn () => $exports->saveTemplate($this->request(['name' => 'Bad', 'columns' => ['password']])), 'columns.0');
        $this->assertSame(404, $exports->export($this->request(['templateId' => 99]), app(OrderExportWriter::class))->status());
    }

    /** Guest orders with one email share a customer record; the export shows the name on the order. */
    public function test_export_shows_the_name_on_a_guest_order(): void
    {
        $order = new \App\Models\Order();
        $order->forceFill([
            'store_id' => 1, 'order_number' => '1001', 'user_type' => 'guest', 'created_at' => now(),
            'billing_address' => ['firstName' => 'Zoe', 'lastName' => 'Billing', 'phone' => '555-0101'],
        ]);
        $order->setRelations([
            'customer' => (new \App\Models\Customer())->forceFill(['first_name' => 'Ali', 'last_name' => 'Khan', 'phone' => '555-0199']),
            'billingInformation' => (new \App\Models\BillingInformation())->forceFill(['first_name' => 'Zoe', 'last_name' => 'Shipping']),
            'payment' => null, 'shipment' => null, 'shipments' => collect(), 'consignments' => collect(), 'refunds' => collect(), 'items' => collect(), 'manualDiscounts' => collect(), 'notes' => collect(),
        ]);
        $export = (new \ReflectionClass(\App\Exports\OrdersExport::class))->newInstanceWithoutConstructor();
        (function () { $this->storeId = 1; $this->channelName = 'Test'; })->call($export);
        $row = fn () => array_combine($export->headings(), $export->map($order));

        $this->assertSame('Zoe Billing', $row()['Customer Name']);
        $this->assertSame('555-0101', $row()['Customer Phone']);

        // A registered customer's order keeps the customer's name.
        $order->user_type = null;
        $this->assertSame('Ali Khan', $row()['Customer Name']);

        // Refund Amount: the order's refund records added up.
        $this->assertSame('0', $row()['Refund Amount']);
        $refund = fn (string $amount) => (new \App\Models\OrderRefund())->forceFill(['total_amount' => $amount]);
        $order->forceFill(['total_amount' => 50.5, 'status' => 'Refunded']);
        $order->setRelation('refunds', collect([$refund('20.000000'), $refund('30.500000')]));
        $this->assertSame('50.5', $row()['Refund Amount']);
        // Refunded in full before refund records existed: the whole total.
        $order->setRelation('refunds', collect());
        $this->assertSame('50.5', $row()['Refund Amount']);
    }

    public function test_printed_store_address_is_the_one_typed_in_store_profile(): void
    {
        $html = fn (mixed $address, ?string $full = null) => view('pdf.partials.store-address', [
            'store' => (object) ['store_address' => $address, 'store_address_full' => $full],
        ])->render();

        // Store profile saves plain text.
        $this->assertStringContainsString('Lytchett House<br>Poole &amp; Dorset<br>', $html("Lytchett House\n\nPoole & Dorset"));
        $this->assertStringContainsString('1 Main St<br>Austin, TX 78701<br>', $html(['line1' => '1 Main St', 'city' => 'Austin', 'state' => 'TX', 'zip' => '78701']));
        $this->assertStringContainsString('Full address<br>', $html(null, 'Full address'));
        $this->assertStringNotContainsString('Address:', $html(null));
    }

    public function test_a_method_saved_with_its_code_as_name_is_labelled(): void
    {
        $label = function (string $method, string $displayName) {
            $order = new \App\Models\Order();
            $order->setRelation('billingInformation', (new \App\Models\BillingInformation())->forceFill([
                'shipping_method' => $method, 'shipping_data' => ['display_name' => $displayName],
            ]));

            return \App\Support\ShippingMethodLabel::for($method, $order);
        };

        $this->assertSame('Flat Rate', $label('flat_rate', 'flat_rate'));
        $this->assertSame('FedEx Ground', $label('FEDEX_GROUND', 'FEDEX_GROUND'));
        $this->assertSame('QA pickup', $label('flat_rate', 'QA pickup'));
    }

    public function test_search_options_list_the_payment_methods_with_manual_payment(): void
    {
        $schema = Schema::connection('tenant');
        $table = fn (array $columns) => function (Blueprint $table) use ($columns) {
            $table->id();
            foreach ($columns as $column) {
                $table->string($column)->nullable();
            }
            $table->timestamps();
            $table->softDeletes();
        };
        $schema->create('orders', $table(['store_id', 'is_draft', 'channel', 'tracking_carrier_name']));
        $schema->create('billing_information', $table(['store_id', 'shipping_method', 'payment_method']));
        $schema->create('coupon_code', $table(['store_id', 'couponCode']));
        $rows = [[self::STORE, 'Bank deposit'], [self::STORE, 'bank_deposit'], [self::STORE, 'draft'], [self::STORE, null], [9, 'Other store method']];
        foreach ($rows as [$storeId, $method]) {
            DB::connection('tenant')->table('billing_information')->insert(['store_id' => $storeId, 'payment_method' => $method]);
        }

        $options = app(OrderToolController::class)->searchOptions()->getData(true)['data']['paymentMethods'];

        // Its code and its name are one entry; drafts and other stores are left out.
        $this->assertSame(['bank deposit', 'manual payment'], array_map('strtolower', array_column($options, 'value')));
        $this->assertSame(array_column($options, 'value'), array_column($options, 'label'));
    }

    public function test_saved_export_is_only_served_to_its_store(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('order-exports/9/a.csv', 'secret');
        $file = OrderExportFile::create(['store_id' => 9, 'file_name' => 'a.csv', 'format' => 'csv', 'path' => 'order-exports/9/a.csv']);

        $exports = app(OrderExportController::class);
        $this->assertSame(404, $exports->download($file->id)->getStatusCode());
        $this->assertSame(404, $exports->destroy($file->id)->getStatusCode());
        Storage::disk('local')->assertExists('order-exports/9/a.csv');

        $file->update(['store_id' => self::STORE]);
        $this->assertSame(200, $exports->download($file->id)->getStatusCode());
        $exports->destroy($file->id);
        Storage::disk('local')->assertMissing('order-exports/9/a.csv');
    }

    public function test_custom_product_is_hidden_from_the_catalog(): void
    {
        Product::withoutEvents(fn () => Product::create(['store_id' => self::STORE, 'name' => 'Catalog', 'sku' => 'A', 'price' => 5]));
        $custom = app(OrderToolController::class)->storeCustomProduct($this->request(['name' => 'Engraving', 'sku' => 'A', 'price' => 12.5]));
        $this->assertSame(201, $custom->status());

        $product = Product::find($custom->getData(true)['data']['productId']);
        $this->assertTrue($product->isCustomItem());
        $this->assertFalse($product->visible_on_storefront);
        $this->assertSame(['Catalog'], Product::catalog()->where('store_id', self::STORE)->pluck('name')->all());
    }

    public function test_stock_warnings_block_unless_the_product_can_be_backordered(): void
    {
        $product = Product::create(['store_id' => self::STORE, 'name' => 'Tracked', 'sku' => 'T', 'price' => 5, 'track_inventory' => true, 'current_stock' => 3]);
        $catalog = collect([$product->id => $product]);
        $lines = [['productId' => $product->id, 'quantity' => 2], ['productId' => $product->id, 'quantity' => 2]];

        $policy = app(StockPolicy::class);
        $this->assertSame([], $policy->warnings(self::STORE, [$lines[0]], $catalog));
        $warning = $policy->warnings(self::STORE, $lines, $catalog)[0];
        $this->assertTrue($warning['isBlocking']);
        $this->assertSame(4, $warning['requestedQuantity']);

        $product->backorder_limit = 1;
        $warning = $policy->warnings(self::STORE, $lines, $catalog)[0];
        $this->assertFalse($warning['isBlocking']);
        $this->assertSame(1, $warning['backorderQuantity']);
    }

    public function test_product_responses_say_whether_the_product_can_be_backordered(): void
    {
        $product = (new Product())->forceFill(['id' => 1, 'store_id' => self::STORE, 'name' => 'Sold out', 'sku' => 'S', 'price' => 5, 'current_stock' => 0]);
        foreach (['brand', 'content', 'seo', 'identifiers'] as $relation) {
            $product->setRelation($relation, null);
        }
        foreach (['categories', 'images', 'reviews'] as $relation) {
            $product->setRelation($relation, collect());
        }
        $responses = function () use ($product) {
            $request = $this->request([]);

            return [
                (new \App\Http\Resources\ProductResource($product))->resolve($request),
                (new \App\Http\Resources\ProductListResource($product))->resolve($request),
            ];
        };

        [$detail, $list] = $responses();
        $this->assertFalse($detail['canBackorder']);
        $this->assertFalse($list['canBackorder']);
        $this->assertSame('https://schema.org/OutOfStock', $detail['schema']['offers']['availability']);

        $product->forceFill(['track_inventory' => true, 'backorder_limit' => null]);
        [$detail, $list] = $responses();
        $this->assertTrue($detail['canBackorder']);
        $this->assertTrue($list['canBackorder']);
        $this->assertSame('https://schema.org/BackOrder', $detail['schema']['offers']['availability']);
    }

    public function test_fraud_status_follows_the_payment_risk(): void
    {
        $status = fn ($level, $score) => FraudStatus::for((new Payment())->forceFill(['risk_level' => $level, 'risk_score' => $score]))['fraudStatus'];
        $this->assertSame('high_risk', $status('highest', 90));
        $this->assertSame('suspicious', $status('elevated', 66));
        $this->assertSame('suspicious', $status('normal', 70));
        $this->assertSame('approved', $status('normal', 0));
        $this->assertSame('not_checked', $status('normal', null));
        $this->assertSame('not_checked', FraudStatus::for(null)['fraudStatus']);
    }

    public function test_zip_code_is_compared_with_its_us_state(): void
    {
        $this->assertNotNull(UsZipState::warning('US', 'Texas', '91722'));
        $this->assertNull(UsZipState::warning('US', 'CA', '91722'));
        $this->assertNull(UsZipState::warning('us', 'new york', '10001-1234'));
        $this->assertNull(UsZipState::warning('US', 'NJ', '07030'));
        $this->assertNull(UsZipState::warning('GB', 'London', 'SW1A 2AA'));
        $this->assertNull(UsZipState::warning('US', 'Elsewhere', '10001'), 'an unknown state is not judged');
    }

    private function assertInvalid(callable $call, string $key): void
    {
        try {
            $call();
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($key, $e->errors());

            return;
        }
        $this->fail('Expected a validation error on ' . $key);
    }

    private function request(array $body, string $method = 'POST'): Request
    {
        $request = Request::create('/api/dashboard/x', $method, $body);
        $request->attributes->set('resolved_store', (object) ['id' => 1, 'legacy_store_id' => self::STORE, 'name' => 'QA']);
        $this->app->instance('request', $request);

        return $request;
    }

    private function createSchema(): void
    {
        Schema::connection('central')->create('stores', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('legacy_store_id')->nullable();
            $table->string('name')->nullable();
        });
        $schema = Schema::connection('tenant');
        $schema->create('inventory_settings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->timestamps();
        });
        $schema->create('currencies', function (Blueprint $table) {
            $table->id();
            foreach (['store_id', 'code', 'symbol', 'is_default', 'enabled', 'is_active', 'exchange_rate', 'decimal_places'] as $column) {
                $table->string($column)->nullable();
            }
            $table->timestamps();
        });
        $schema->create('products', function (Blueprint $table) {
            $table->id();
            foreach (['store_id', 'name', 'slug', 'sku', 'price', 'item_type', 'product_type', 'dimensions', 'track_inventory', 'current_stock',
                'visible_on_storefront', 'purchasability_status', 'allow_purchase', 'is_featured'] as $column) {
                $table->string($column)->nullable();
            }
            $table->timestamps();
        });
        DB::connection('tenant')->table('currencies')->insert(['store_id' => self::STORE, 'code' => 'USD', 'symbol' => '$', 'is_default' => 1, 'enabled' => 1, 'exchange_rate' => 1]);
        (require base_path('database/migrations/tenant/2026_12_20_000001_create_order_tools_tables.php'))->up();
        (require base_path('database/migrations/tenant/2026_12_24_000001_add_backorder_inventory.php'))->up();
    }
}
