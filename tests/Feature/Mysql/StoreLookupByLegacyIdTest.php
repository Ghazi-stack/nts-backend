<?php

namespace Tests\Feature\Mysql;

use App\Http\Controllers\api\Admin\StoreProfileController;
use App\Http\Controllers\api\AuthController;
use App\Http\Controllers\api\SitemapController;
use App\Http\Controllers\api\Web\CustomerMessageController;
use App\Http\Controllers\api\Web\OrderController;
use App\Http\Controllers\api\Web\ShipmentController;
use App\Http\Resources\BulkInquiryResource;
use App\Models\BulkInquiry;
use App\Models\User;
use App\Services\StoreIdentity;
use App\Services\TenantCredentialResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\View;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\Support\MysqlIntegrationTestCase;

/**
 * Operational store lookups use central stores.legacy_store_id (what
 * current_store_id() and every tenant store_id column hold), never central
 * stores.id. Store B's stores.id equals store A's legacy_store_id, so a
 * lookup by stores.id returns store B for store A's data.
 *
 *  - store A: stores.id 1, legacy 4, "Alpha Store", https://alpha.example, this tenant
 *  - store B: stores.id 4, legacy 9, "Beta Store",  https://beta.example,  another tenant
 *
 * @group mysql
 */
class StoreLookupByLegacyIdTest extends MysqlIntegrationTestCase
{
    private const STORE_ID = 4;
    private const OWNER_ID = 77;

    private int $customerId;
    private int $productId;
    private int $orderId;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();

        DB::connection('central')->table('stores')->insert([
            ['id' => 1, 'store_hash' => 'store-abcdefghijkl', 'legacy_store_id' => self::STORE_ID, 'name' => 'Alpha Store',
                'base_url' => 'https://alpha.example', 'tenant_database' => self::TENANT_DB, 'user_id' => self::OWNER_ID,
                'provisioning_status' => 'active', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 4, 'store_hash' => 'store-mnopqrstuvwx', 'legacy_store_id' => 9, 'name' => 'Beta Store',
                'base_url' => 'https://beta.example', 'tenant_database' => 'nts_test_other', 'user_id' => self::OWNER_ID,
                'provisioning_status' => 'active', 'created_at' => now(), 'updated_at' => now()],
        ]);
        $store = DB::connection('central')->table('stores')->where('id', 1)->first();
        $resolver = Mockery::mock(TenantCredentialResolver::class);
        $resolver->shouldReceive('connectByStoreHash')->andReturn($store);
        $resolver->shouldReceive('disconnect')->zeroOrMoreTimes();
        $this->app->instance(TenantCredentialResolver::class, $resolver);

        $this->productId = DB::table('products')->insertGetId([
            'store_id' => self::STORE_ID, 'name' => 'Widget', 'sku' => 'W-1', 'slug' => 'widget', 'price' => 25,
            'current_stock' => 10, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->customerId = DB::table('customers')->insertGetId([
            'store_id' => self::STORE_ID, 'first_name' => 'Ada', 'last_name' => 'Lovelace',
            'email' => 'ada@example.test', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $billingId = DB::table('billing_information')->insertGetId([
            'store_id' => self::STORE_ID, 'customer_id' => $this->customerId, 'first_name' => 'Ada', 'last_name' => 'Lovelace',
            'email' => 'ada@example.test', 'address_line_1' => '1 Test Street', 'payment_method' => 'card',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->orderId = DB::table('orders')->insertGetId([
            'store_id' => self::STORE_ID, 'order_number' => '1001', 'is_draft' => false, 'status' => 'Awaiting Fulfillment',
            'customer_id' => $this->customerId, 'billing_information_id' => $billingId, 'total_amount' => 25,
            'shipping_cost' => 0, 'currency_code' => 'USD', 'currency_symbol' => '$', 'exchange_rate' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('order_items')->insert([
            'store_id' => self::STORE_ID, 'order_id' => $this->orderId, 'product_id' => $this->productId,
            'quantity' => 1, 'price' => 25, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_store_identity_resolves_by_legacy_id_and_owning_tenant_only(): void
    {
        $identity = app(StoreIdentity::class);

        $this->assertSame('Alpha Store', $identity->storeModelForStoreId(self::STORE_ID)?->name);
        $this->assertInstanceOf(\App\Models\Store::class, $identity->storeModelForStoreId(self::STORE_ID));
        // stores.id 1 is no store's legacy id; store B owns another tenant DB.
        $this->assertNull($identity->storeModelForStoreId(1));
        $this->assertNull($identity->storeModelForStoreId(9));
    }

    public function test_invoices_and_packing_slips_render_the_owning_store(): void
    {
        $stores = [];
        View::creator(['pdf.invoice', 'pdf.packing-slip'], function ($view) use (&$stores) {
            $stores[$view->getName()][] = $view->getData()['store']?->name;
        });
        $this->request('GET', '/x');

        $this->assertSame(200, app(OrderController::class)->downloadInvoice('1001')->getStatusCode());
        $this->assertSame(200, app(ShipmentController::class)->printPackingSlip('1001')->getStatusCode());

        $this->assertSame(['Alpha Store'], $stores['pdf.invoice']);
        $this->assertSame(['Alpha Store'], $stores['pdf.packing-slip']);
    }

    public function test_draft_list_channel_and_customer_messages_use_the_owning_store_name(): void
    {
        DB::table('orders')->insert([
            'id' => 500, 'store_id' => self::STORE_ID, 'order_number' => null, 'is_draft' => true, 'status' => 'Draft',
            'customer_id' => $this->customerId, 'total_amount' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $drafts = app(OrderController::class)->getDraftOrders($this->request('GET', '/x?isDraft=1'))->getData(true)['data'];
        $this->assertSame('Alpha Store', $drafts[0]['channelName']);

        DB::table('customer_messages')->insert([
            'store_id' => self::STORE_ID, 'customer_id' => $this->customerId, 'order_id' => $this->orderId,
            'order_number' => '1001', 'sender_type' => 'admin', 'subject' => 'Update', 'message' => 'Shipped',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $messages = app(CustomerMessageController::class)->adminMessages($this->request('GET', '/x'))->getData(true)['data'];
        $this->assertSame('Alpha Store said', $messages[0]['senderLabel']);
    }

    /** The draft list loads product details and customer order counts once, not once per draft. */
    public function test_draft_list_query_count_does_not_grow_with_the_drafts(): void
    {
        $addDraft = function (int $id) {
            DB::table('orders')->insert([
                'id' => $id, 'store_id' => self::STORE_ID, 'order_number' => null, 'is_draft' => true, 'status' => 'Draft',
                'customer_id' => $this->customerId, 'total_amount' => 10, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('order_items')->insert([
                'store_id' => self::STORE_ID, 'order_id' => $id, 'product_id' => $this->productId, 'quantity' => 1, 'price' => 10,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        };
        $request = $this->request('GET', '/x?isDraft=1');
        $count = function () use ($request) {
            DB::connection('tenant')->flushQueryLog();
            DB::connection('tenant')->enableQueryLog();
            $drafts = app(OrderController::class)->getDraftOrders($request)->getData(true)['data'];

            return [count(DB::connection('tenant')->getQueryLog()), $drafts];
        };

        $addDraft(500);
        $count(); // warms the per-request caches
        [$one] = $count();
        foreach (range(501, 505) as $id) {
            $addDraft($id);
        }
        [$six, $drafts] = $count();

        $this->assertCount(6, $drafts);
        $this->assertSame($one, $six);
        // One placed order in the fixture; drafts are not counted.
        $this->assertSame(1, $drafts[0]['customer']['totalOrders']);
    }

    public function test_sitemap_abandoned_cart_and_bulk_inquiry_links_use_the_owning_storefront(): void
    {
        $this->request('GET', '/sitemap.xml');
        $siteUrl = new \ReflectionMethod(SitemapController::class, 'siteUrl');
        $this->assertSame('https://alpha.example', $siteUrl->invoke(app(SitemapController::class)));

        $checkout = new \ReflectionMethod(\App\Console\Commands\SendAbandonedCartEmails::class, 'getCheckoutLink');
        $this->assertSame('https://alpha.example/checkout', $checkout->invoke(app(\App\Console\Commands\SendAbandonedCartEmails::class), self::STORE_ID));

        DB::table('product_seo')->insert([
            'store_id' => self::STORE_ID, 'product_id' => $this->productId, 'product_url' => '/widget-page/',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $inquiryId = DB::table('bulk_inquiries')->insertGetId([
            'store_id' => self::STORE_ID, 'email' => 'buyer@example.test', 'full_name' => 'Buyer', 'phone' => '555-0100', 'quantity' => 50,
            'sku' => 'W-1', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $resource = (new BulkInquiryResource(BulkInquiry::findOrFail($inquiryId)))->resolve();
        $this->assertSame('https://alpha.example/widget-page/', $resource['productLink']);
        $this->assertSame('Alpha Store', $resource['storeName']);
    }

    public function test_store_profile_reads_and_updates_only_the_owning_store(): void
    {
        $controller = app(StoreProfileController::class);

        $show = $controller->show($this->request('GET', '/api/dashboard/settings/store-profile', [], self::OWNER_ID));
        $this->assertSame(200, $show->status(), $show->getContent());
        $this->assertSame('Alpha Store', $show->getData(true)['data']['store_name']);
        $this->assertSame('https://alpha.example', $show->getData(true)['data']['base_url']);

        $update = $controller->update($this->request('PUT', '/api/dashboard/settings/store-profile', [
            'name' => 'Alpha Store Renamed', 'store_address' => "1 Main St\nLondon", 'address_type' => 'Retail',
            'email' => 'owner@alpha.example',
        ], self::OWNER_ID));
        $this->assertSame(200, $update->status(), $update->getContent());
        $this->assertSame('Alpha Store Renamed', DB::connection('central')->table('stores')->where('id', 1)->value('name'));
        $this->assertSame('Beta Store', DB::connection('central')->table('stores')->where('id', 4)->value('name'), 'stores.id 4 must not be written.');
    }

    public function test_customer_profile_and_magic_link_resolve_the_store_by_legacy_id(): void
    {
        $userId = DB::table('users')->insertGetId([
            'store_id' => self::STORE_ID, 'customer_id' => $this->customerId, 'name' => 'Ada Lovelace',
            'email' => 'ada@example.test', 'password' => bcrypt('secret123'), 'userRole' => 2,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $user = User::on('tenant')->findOrFail($userId);
        Sanctum::actingAs($user);

        $profile = app(AuthController::class)->getCustomerProfile($this->request('GET', '/api/web/customer/profile', [], null, $user));
        $this->assertSame(200, $profile->status(), $profile->getContent());
        $this->assertSame('Alpha Store', $profile->getData(true)['store']['name'] ?? null);

        // The store-existence check accepts the legacy id (before, it
        // checked stores.id and only passed because store B has id 4).
        DB::connection('central')->table('stores')->where('id', 4)->delete();
        $magic = app(AuthController::class)->sendMagicLink($this->request('POST', '/api/web/auth/magic-link', ['email' => 'ada@example.test']));
        $this->assertNotSame(422, $magic->status(), $magic->getContent());
    }

    private function request(string $method, string $uri, array $parameters = [], ?int $centralUserId = null, $user = null): Request
    {
        $request = Request::create($uri, $method, $parameters);
        $request->attributes->set('resolved_store', DB::connection('central')->table('stores')->where('id', 1)->first());
        // Bind first: rebinding the request resets its user resolver.
        $this->app->instance('request', $request);
        if ($centralUserId !== null) {
            $request->setUserResolver(fn () => (object) ['id' => $centralUserId]);
        } elseif ($user !== null) {
            $request->setUserResolver(fn () => $user);
        }

        return $request;
    }
}
