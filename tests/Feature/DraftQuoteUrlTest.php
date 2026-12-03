<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Services\DraftQuoteService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Draft quote links use the storefront of the store whose operational ID
 * (central stores.legacy_store_id) owns the draft, never the store whose
 * central stores.id happens to equal that ID.
 *
 * sqlite in-memory central database; no tenant data is needed.
 */
class DraftQuoteUrlTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.connections.central' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.connections.tenant'  => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        ]);
        DB::purge('central');
        DB::purge('tenant');

        Schema::connection('central')->create('stores', function (Blueprint $table) {
            $table->id();
            $table->string('store_hash')->unique();
            $table->unsignedBigInteger('legacy_store_id')->nullable()->unique();
            $table->string('provisioning_status')->default('active');
            $table->string('tenant_database')->nullable();
            $table->string('base_url')->nullable();
            $table->timestamps();
        });

        // Store B's stores.id (4) equals store A's legacy_store_id (4).
        DB::connection('central')->table('stores')->insert([
            ['id' => 1, 'store_hash' => 'store-aaaaaaaaaaaa', 'legacy_store_id' => 4, 'base_url' => 'smartdeals.local', 'provisioning_status' => 'active'],
            ['id' => 4, 'store_hash' => 'store-bbbbbbbbbbbb', 'legacy_store_id' => 9, 'base_url' => 'https://beta.example/', 'provisioning_status' => 'active'],
            ['id' => 9, 'store_hash' => 'store-cccccccccccc', 'legacy_store_id' => 12, 'base_url' => 'https://gamma.example', 'provisioning_status' => 'active'],
            ['id' => 5, 'store_hash' => 'store-dddddddddddd', 'legacy_store_id' => 20, 'base_url' => 'https://suspended.example', 'provisioning_status' => 'suspended'],
            ['id' => 6, 'store_hash' => 'store-eeeeeeeeeeee', 'legacy_store_id' => 21, 'base_url' => null, 'provisioning_status' => 'active'],
        ]);
    }

    public function test_each_store_gets_its_own_storefront_by_legacy_store_id(): void
    {
        $service = app(DraftQuoteService::class);

        $this->assertSame('smartdeals.local', $service->storeFrontBaseUrl(4), 'Not stores.id 4 (beta).');
        $this->assertSame('https://beta.example', $service->storeFrontBaseUrl(9), 'Not stores.id 9 (gamma).');
        $this->assertSame('https://gamma.example', $service->storeFrontBaseUrl(12));
    }

    public function test_a_central_id_that_is_no_stores_legacy_id_never_resolves_another_store(): void
    {
        $service = app(DraftQuoteService::class);

        // stores.id 1 exists (store A), but no store has legacy_store_id 1.
        $this->assertSame('https://staging.sparemicro.com', $service->storeFrontBaseUrl(1));
        // Inactive store, store without a URL: the existing default.
        $this->assertSame('https://staging.sparemicro.com', $service->storeFrontBaseUrl(20));
        $this->assertSame('https://staging.sparemicro.com', $service->storeFrontBaseUrl(21));
    }

    public function test_production_never_falls_back_to_the_staging_domain(): void
    {
        $this->app->detectEnvironment(fn () => 'production');
        config(['services.draft_quote.fallback_url' => null]);
        $service = app(DraftQuoteService::class);
        $order = new Order();
        $order->id = 77;

        // Unresolvable store: no link at all, never another domain.
        $this->assertNull($service->storeFrontBaseUrl(1));
        $this->assertNull($service->storeFrontBaseUrl(21), 'Store without a URL.');
        $this->assertNull($service->makeDraftQuoteUrl($order, null, 1));

        // A resolvable store is unaffected in production.
        $this->assertStringStartsWith(
            'https://beta.example/cart?action=loadSavedQuote&quoteToken=',
            (string) $service->makeDraftQuoteUrl($order, null, 9)
        );

        // An explicitly configured fallback is used, normalized.
        config(['services.draft_quote.fallback_url' => 'https://shop.example.com/']);
        $this->assertSame('https://shop.example.com', $service->storeFrontBaseUrl(1));
        $this->assertSame('https://beta.example', $service->storeFrontBaseUrl(9), 'Own URL wins over the fallback.');
    }

    public function test_draft_quote_url_and_token_belong_to_the_owning_store(): void
    {
        $service = app(DraftQuoteService::class);
        $order = new Order();
        $order->id = 77;
        $user = (object) ['id' => 5, 'email' => 'ada@example.test'];

        foreach ([4 => 'smartdeals.local', 9 => 'https://beta.example'] as $storeId => $expectedBase) {
            $url = $service->makeDraftQuoteUrl($order, $user, $storeId);

            $prefix = $expectedBase . '/cart?action=loadSavedQuote&quoteToken=';
            $this->assertStringStartsWith($prefix, $url);

            // The token is unchanged in format and still decodes.
            $payload = $service->decode(substr($url, strlen($prefix)));
            $this->assertSame($storeId, $payload['store_id']);
            $this->assertSame(77, $payload['order_id']);
            $this->assertSame(5, $payload['user_id']);
            $this->assertSame('ada@example.test', $payload['email']);
            $this->assertSame($expectedBase, $payload['iss']);
        }
    }
}
