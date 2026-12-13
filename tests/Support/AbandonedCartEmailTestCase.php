<?php

namespace Tests\Support;

use App\Http\Controllers\api\Admin\AbandonedCartEmailController;
use App\Services\AbandonedCart\AbandonedCartEmailScheduler;
use App\Services\TenantCredentialResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Mockery;

/**
 * Fixtures for the abandoned cart saver email tests: store 4 ("Alpha Store",
 * https://alpha.example), a mocked tenant resolver, one product (Widget,
 * $25) and one customer (Ada Lovelace) with a tenant user.
 */
abstract class AbandonedCartEmailTestCase extends MysqlIntegrationTestCase
{
    protected const STORE_ID = 4;
    protected const STORE_HASH = 'store-abcdefghijkl';

    protected int $productId;
    protected int $userId;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();

        DB::connection('central')->table('stores')->insert([
            'id' => 1, 'store_hash' => self::STORE_HASH, 'legacy_store_id' => self::STORE_ID, 'name' => 'Alpha Store',
            'base_url' => 'https://alpha.example', 'tenant_database' => self::TENANT_DB,
            'provisioning_status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $store = DB::connection('central')->table('stores')->where('id', 1)->first();
        $resolver = Mockery::mock(TenantCredentialResolver::class)->makePartial();
        $resolver->shouldReceive('connectByStoreHash')->andReturn($store);
        $resolver->shouldReceive('disconnect')->zeroOrMoreTimes();
        $this->app->instance(TenantCredentialResolver::class, $resolver);

        $this->productId = DB::table('products')->insertGetId([
            'store_id' => self::STORE_ID, 'name' => 'Widget', 'sku' => 'W-1', 'price' => 25.00,
            'current_stock' => 10, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $customerId = DB::table('customers')->insertGetId([
            'store_id' => self::STORE_ID, 'first_name' => 'Ada', 'last_name' => 'Lovelace',
            'email' => 'ada@example.test', 'receive_review_emails' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->userId = DB::table('users')->insertGetId([
            'store_id' => self::STORE_ID, 'customer_id' => $customerId, 'name' => 'Ada Lovelace',
            'email' => 'ada@example.test', 'password' => bcrypt('secret123'), 'userRole' => 2,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->request('GET', '/');
    }

    // ------------------------------------------------------------ helpers

    protected function runScheduler(): array
    {
        return app(AbandonedCartEmailScheduler::class)->queueDueEmails(self::STORE_HASH, self::STORE_ID);
    }

    protected function controller(): AbandonedCartEmailController
    {
        return app(AbandonedCartEmailController::class);
    }

    protected function cart(array $owner, $updatedAt): int
    {
        return DB::table('carts')->insertGetId($owner + [
            'store_id' => self::STORE_ID, 'product_id' => $this->productId, 'quantity' => 2,
            'isdraftcart' => 0, 'created_at' => $updatedAt, 'updated_at' => $updatedAt,
        ]);
    }

    protected function coupon(string $code): int
    {
        return DB::table('coupon_code')->insertGetId([
            'store_id' => self::STORE_ID, 'couponCode' => $code, 'couponName' => $code, 'discountType' => 'percentage_discount',
            'discountAmount' => '10', 'enabled' => 1, 'appliesToProducts' => 0, 'appliesToCategories' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    protected function body(JsonResponse $response): array
    {
        return $response->getData(true);
    }

    protected function request(string $method, string $uri, array $parameters = [], array $headers = []): Request
    {
        $server = [];
        foreach ($headers as $name => $value) {
            $server['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
        }
        $request = Request::create($uri, $method, $parameters, [], [], $server);
        $request->attributes->set('resolved_store', DB::connection('central')->table('stores')->where('id', 1)->first());
        $this->app->instance('request', $request);

        return $request;
    }
}
