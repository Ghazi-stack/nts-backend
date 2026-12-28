<?php

namespace Tests\Feature\Mysql;

use App\Http\Controllers\api\Admin\BlogPostController;
use App\Http\Controllers\api\Admin\CarouselController;
use App\Imports\ProductImport;
use App\Jobs\BulkCreateProductRedirects;
use App\Mail\PasswordResetSuccessMail;
use App\Models\BlogPost;
use App\Models\User;
use App\Services\TenantCredentialCrypt;
use App\Services\TenantCredentialResolver;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Maatwebsite\Excel\Facades\Excel;
use Tests\Support\MysqlIntegrationTestCase;

/**
 * Runtime audit (2026-12-03): tenant connection lifecycle outside the
 * request middleware, on a real server with real per-store credentials.
 *
 * Two tenants, each with its own database login that can only open its own
 * database (nothing broader):
 *  - store A: central id 1, legacy 4, nts_test_tenant,   login nts_tenant_a
 *  - store B: central id 2, legacy 9, nts_test_tenant_b, login nts_tenant_b
 *  - store C: central id 3, legacy 12, A's database with a wrong password
 *
 * @group mysql
 */
class TenantRuntimeLifecycleTest extends MysqlIntegrationTestCase
{
    private const HASH_A = 'store-aaaaaaaaaaaa';
    private const HASH_B = 'store-bbbbbbbbbbbb';
    private const HASH_C = 'store-cccccccccccc';
    private const TENANT_B_DB = 'nts_test_tenant_b';

    private int $ownerId;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();

        $root = DB::connection('central');
        $root->statement('DROP DATABASE IF EXISTS `' . self::TENANT_B_DB . '`');
        $root->statement('CREATE DATABASE `' . self::TENANT_B_DB . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        foreach (['products', 'product_seo', 'redirects', 'product_searches', 'categories', 'category_product', 'shipments'] as $table) {
            $root->statement('CREATE TABLE `' . self::TENANT_B_DB . "`.`{$table}` LIKE `" . self::TENANT_DB . "`.`{$table}`");
        }
        foreach ([['nts_tenant_a', 'pw-a', self::TENANT_DB], ['nts_tenant_b', 'pw-b', self::TENANT_B_DB]] as [$login, $password, $database]) {
            $root->statement("CREATE USER IF NOT EXISTS '{$login}'@'%' IDENTIFIED BY '{$password}'");
            $root->statement("ALTER USER '{$login}'@'%' IDENTIFIED BY '{$password}'");
            $root->statement("GRANT ALL PRIVILEGES ON `{$database}`.* TO '{$login}'@'%'");
        }

        $this->ownerId = $root->table('users')->insertGetId([
            'name' => 'Owner', 'email' => 'owner@example.test', 'password' => bcrypt('secret123'),
            'userRole' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $crypt = app(TenantCredentialCrypt::class);
        $port = (int) getenv('NTS_MYSQL_TEST_PORT');
        $store = fn (int $id, int $legacy, string $hash, string $name, string $db, string $login, string $password) => [
            'id' => $id, 'legacy_store_id' => $legacy, 'store_hash' => $hash, 'name' => $name,
            'base_url' => 'https://' . strtolower($name) . '.example', 'user_id' => $this->ownerId,
            'tenant_database' => $db, 'db_host' => '127.0.0.1', 'db_port' => $port, 'db_username' => $login,
            'db_password_encrypted' => $crypt->encrypt($password), 'provisioning_status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ];
        $root->table('stores')->insert([
            $store(1, 4, self::HASH_A, 'Alpha', self::TENANT_DB, 'nts_tenant_a', 'pw-a'),
            $store(2, 9, self::HASH_B, 'Beta', self::TENANT_B_DB, 'nts_tenant_b', 'pw-b'),
            $store(3, 12, self::HASH_C, 'Gamma', 'nts_test_tenant_c', 'nts_tenant_a', 'wrong-password'),
        ]);
    }

    protected function tearDown(): void
    {
        DB::connection('central')->statement('DROP DATABASE IF EXISTS `' . self::TENANT_B_DB . '`');
        parent::tearDown();
    }

    // ---------------------------------------------------------------
    // Connection helper: own credentials, restored afterwards
    // ---------------------------------------------------------------

    public function test_run_for_store_uses_the_stores_own_login_and_restores_the_previous_connection(): void
    {
        $before = config('database.connections.tenant');
        DB::setDefaultConnection('central');

        $inside = app(TenantCredentialResolver::class)->runForStoreHash(self::HASH_A, function ($store) {
            return [
                'store' => $store->legacy_store_id,
                'default' => DB::getDefaultConnection(),
                'row' => DB::connection('tenant')->selectOne('SELECT CURRENT_USER() AS u, DATABASE() AS d'),
            ];
        });

        $this->assertSame(4, (int) $inside['store']);
        $this->assertSame('tenant', $inside['default']);
        $this->assertStringStartsWith('nts_tenant_a@', $inside['row']->u);
        $this->assertSame(self::TENANT_DB, $inside['row']->d);
        $this->assertSame('central', DB::getDefaultConnection(), 'Default connection restored.');
        $this->assertSame($before, config('database.connections.tenant'), 'Tenant configuration restored.');
        DB::setDefaultConnection('tenant');
    }

    public function test_one_stores_login_cannot_reach_another_stores_database(): void
    {
        $this->expectException(\Illuminate\Database\QueryException::class);

        app(TenantCredentialResolver::class)->runForStoreHash(self::HASH_B, function () {
            return DB::connection('tenant')->select('SELECT COUNT(*) AS c FROM `' . self::TENANT_DB . '`.`products`');
        });
    }

    // ---------------------------------------------------------------
    // RT-03: bulk redirect jobs
    // ---------------------------------------------------------------

    public function test_redirect_job_runs_in_its_own_tenant_with_its_own_login_and_cleans_up(): void
    {
        $this->product(self::TENANT_DB, 4, 'Alpha Widget', '/alpha-old/');
        $this->product(self::TENANT_B_DB, 9, 'Beta Widget', '/beta-old/');
        $before = config('database.connections.tenant');
        Cache::put('redirect-b', ['total' => 1], 600);

        BulkCreateProductRedirects::dispatchSync(9, 'redirect-b',
            ['format_type' => 'seo_optimized_short', 'custom_format' => null],
            self::HASH_B, 'beta.example', 'dynamic', true);

        $this->assertSame('completed', Cache::get('redirect-b')['status']);
        $this->assertSame(1, DB::table(self::TENANT_B_DB . '.redirects')->where('store_id', 9)->where('old_url', '/beta-old/')->count());
        $this->assertSame('/beta-widget/', DB::table(self::TENANT_B_DB . '.product_seo')->value('product_url'));
        $this->assertSame(0, DB::table(self::TENANT_DB . '.redirects')->count(), 'Store A untouched.');
        $this->assertSame('/alpha-old/', DB::table(self::TENANT_DB . '.product_seo')->value('product_url'));
        $this->assertSame($before, config('database.connections.tenant'), 'Worker connection state restored.');
    }

    public function test_redirect_job_that_cannot_connect_fails_visibly(): void
    {
        Cache::put('redirect-c', ['total' => 3, 'current' => 0, 'status' => 'queued'], 600);

        try {
            BulkCreateProductRedirects::dispatchSync(12, 'redirect-c',
                ['format_type' => 'seo_optimized_short', 'custom_format' => null],
                self::HASH_C, 'gamma.example', 'dynamic', true);
            $this->fail('A job that cannot connect must fail.');
        } catch (\Throwable $e) {
            $this->assertNotInstanceOf(\PHPUnit\Framework\AssertionFailedError::class, $e);
        }

        $this->assertSame('failed', Cache::get('redirect-c')['status']);
    }

    // ---------------------------------------------------------------
    // RT-02 / RT-10: product import
    // ---------------------------------------------------------------

    public function test_product_import_runs_in_the_stores_tenant_and_reports_partial_failures(): void
    {
        $key = 'import_progress_s4_550e8400-e29b-41d4-a716-446655440000';
        $this->startImport($key, 3);
        Storage::disk('local')->put('imports/a.csv', "Product Name,SKU,Price\nWidget One,W-1,10\nWidget Two,W-2,12\n,NO-NAME,5\n");

        Excel::queueImport(new ProductImport(4, $key, Storage::disk('local')->path('imports/a.csv'), [], self::HASH_A), 'imports/a.csv');

        $progress = Cache::get($key);
        $this->assertSame('completed_with_errors', $progress['status'], json_encode([$progress, Cache::get($key . '_errors')]));
        $this->assertSame(2, $progress['imported']);
        $this->assertSame(1, $progress['skipped']);
        $this->assertSame(['W-1', 'W-2'], DB::table(self::TENANT_DB . '.products')->where('store_id', 4)->orderBy('sku')->pluck('sku')->all());
        $this->assertSame(0, DB::table(self::TENANT_B_DB . '.products')->count(), 'Store B untouched.');

        // The progress endpoint exposes the outcome and the row error.
        $request = Request::create('/api/dashboard/products/import-progress/' . $key);
        $request->attributes->set('resolved_store', DB::connection('central')->table('stores')->where('id', 1)->first());
        $this->app->instance('request', $request);
        $endpoint = app(\App\Http\Controllers\api\Admin\ProductController::class)->importProgress($key)->getData(true);
        $this->assertSame('completed_with_errors', $endpoint['status']);
        $this->assertSame(1, $endpoint['skipped']);
        $this->assertNotEmpty($endpoint['errors']);
    }

    public function test_product_import_that_cannot_connect_is_reported_failed_not_done(): void
    {
        $key = 'import-c';
        $this->startImport($key, 2);
        Storage::disk('local')->put('imports/c.csv', "Product Name,SKU,Price\nWidget One,W-1,10\nWidget Two,W-2,12\n");

        try {
            Excel::queueImport(new ProductImport(12, $key, Storage::disk('local')->path('imports/c.csv'), [], self::HASH_C), 'imports/c.csv');
        } catch (\Throwable $e) {
            // The failing chunk job surfaces the error (sync queue).
        }

        $progress = Cache::get($key);
        $this->assertSame('failed', $progress['status']);
        $this->assertSame(0, $progress['imported']);
        $this->assertSame(0, DB::table(self::TENANT_DB . '.products')->count());
    }

    // ---------------------------------------------------------------
    // RT-05: streamed CSV through the real middleware stack
    // ---------------------------------------------------------------

    public function test_shipments_csv_stream_keeps_the_tenant_connection_until_it_is_consumed(): void
    {
        DB::table(self::TENANT_DB . '.shipments')->insert([
            'store_id' => 4, 'order_id' => 999, 'shipped_to' => 'Ada Lovelace', 'tracking_number' => 'TRK-A',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table(self::TENANT_B_DB . '.shipments')->insert([
            'store_id' => 9, 'order_id' => 999, 'shipped_to' => 'Beta Person', 'tracking_number' => 'TRK-B',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        Sanctum::actingAs(User::on('central')->findOrFail($this->ownerId), ['*'], 'sanctum');

        $response = $this->get('/api/dashboard/shipments/export-csv', ['X-Store-Hash' => self::HASH_A]);
        $response->assertOk();

        // The callback runs after every middleware has returned.
        $csv = $response->streamedContent();
        $this->assertStringContainsString('TRK-A', $csv);
        $this->assertStringNotContainsString('TRK-B', $csv);
        $this->assertNull(config('database.connections.tenant.database'), 'Released after the stream.');
    }

    // ---------------------------------------------------------------
    // RT-08: product search counts
    // ---------------------------------------------------------------

    public function test_product_search_counts_are_written_to_the_requesting_stores_tenant(): void
    {
        $productId = $this->product(self::TENANT_DB, 4, 'Searchable Widget', '/searchable/');
        $this->product(self::TENANT_B_DB, 9, 'Searchable Widget', '/searchable-b/');

        $this->getJson('/api/web/products/search-product?query=Searchable', ['X-Store-Hash' => self::HASH_A])->assertOk();

        $this->assertSame(1, (int) DB::connection('central')->table(self::TENANT_DB . '.product_searches')
            ->where('product_id', $productId)->where('store_id', 4)->value('search_count'));
        $this->assertSame(0, DB::connection('central')->table(self::TENANT_B_DB . '.product_searches')->count());
    }

    public function test_storefront_product_search_and_retrieval_return_the_database_msrp(): void
    {
        $productId = $this->product(self::TENANT_DB, 4, 'MSRP Search Widget', '/msrp-search/');
        $otherTenantProductId = $this->product(self::TENANT_B_DB, 9, 'MSRP Search Widget', '/msrp-search-b/');
        DB::table(self::TENANT_DB . '.products')->where('id', $productId)->update([
            'sku' => 'BXG16185', 'price' => 236.43, 'msrp' => 300.00,
            'cost_price' => 51.25, 'sale_price' => 199.99,
        ]);
        // Same public SKU in another tenant must not affect this store's response.
        DB::table(self::TENANT_B_DB . '.products')->where('id', $otherTenantProductId)->update([
            'sku' => 'BXG16185', 'price' => 9.99, 'msrp' => 999.00,
        ]);

        $search = $this->getJson('/api/web/products/search-product?query=BXG16185', ['X-Store-Hash' => self::HASH_A])
            ->assertOk();
        $searchProduct = $search->json('data.0');
        $this->assertSame($productId, (int) $searchProduct['id']);
        $this->assertEquals(300.00, (float) $searchProduct['msrp']);
        $this->assertEquals(63.57, (float) $searchProduct['retailPrice']);
        $this->assertEquals(236.43, (float) $searchProduct['price']);
        $this->assertArrayNotHasKey('costPrice', $searchProduct, 'The cost is never shown to shoppers.');
        $this->assertEquals(199.99, (float) $searchProduct['salePrice']);

        $detail = $this->getJson('/api/web/products/get-product/BXG16185', ['X-Store-Hash' => self::HASH_A])
            ->assertOk()->json('data');
        $this->assertEquals(300.00, (float) $detail['msrp']);
        $this->assertEquals(63.57, (float) $detail['retailPrice']);

        $list = $this->getJson('/api/web/products/products', ['X-Store-Hash' => self::HASH_A])
            ->assertOk()->json('data');
        $listedProduct = collect($list)->firstWhere('id', $productId);
        $this->assertNotNull($listedProduct);
        $this->assertEquals(300.00, (float) $listedProduct['msrp']);
    }

    public function test_storefront_search_preserves_zero_and_null_msrp_without_using_other_price_columns(): void
    {
        $zeroId = $this->product(self::TENANT_DB, 4, 'Zero MSRP Widget', '/zero-msrp/');
        $nullId = $this->product(self::TENANT_DB, 4, 'Null MSRP Widget', '/null-msrp/');
        DB::table(self::TENANT_DB . '.products')->where('id', $zeroId)->update([
            'sku' => 'MSRP-ZERO', 'price' => 75, 'msrp' => 0, 'cost_price' => 20, 'sale_price' => 30,
        ]);
        DB::table(self::TENANT_DB . '.products')->where('id', $nullId)->update([
            'sku' => 'MSRP-NULL', 'price' => 80, 'msrp' => null, 'cost_price' => 25, 'sale_price' => 35,
        ]);

        foreach ([[$zeroId, 'MSRP-ZERO'], [$nullId, 'MSRP-NULL']] as [$id, $sku]) {
            $response = $this->getJson('/api/web/products/search-product?query=' . $sku, ['X-Store-Hash' => self::HASH_A])
                ->assertOk();
            $product = $response->json('data.0');
            $this->assertSame($id, (int) $product['id']);
            $this->assertEquals(0, (float) $product['msrp']);
            $this->assertEquals(0, (float) $product['retailPrice']);
        }
    }

    // ---------------------------------------------------------------
    // RT-07: carousel and blog media on persistent storage
    // ---------------------------------------------------------------

    public function test_carousel_images_are_stored_persistently_and_replaced_and_deleted_there(): void
    {
        Storage::fake('s3');
        $controller = app(CarouselController::class);

        $created = $controller->store($this->mediaRequest(['slides' => [['heading' => 'One', 'order' => 1]]],
            ['slides' => [['image' => UploadedFile::fake()->image('one.jpg')]]]));
        $this->assertSame(201, $created->status(), $created->getContent());
        $first = DB::table('carousels')->value('image_url');
        $firstKey = $this->key($first, 'carousel_images');
        $this->assertMatchesRegularExpression('#^4/carousel_images/[^/]+\.jpg$#', $firstKey);
        Storage::disk('s3')->assertExists($firstKey);

        // The slide is identified by its ID (update-carousel contract).
        $slideId = (int) DB::table('carousels')->value('id');
        $updated = $controller->update($this->mediaRequest(['slides' => [['id' => $slideId, 'heading' => 'One']]],
            ['slides' => [['image' => UploadedFile::fake()->image('two.jpg')]]]), $slideId);
        $this->assertSame(200, $updated->status(), $updated->getContent());
        $this->assertSame(1, DB::table('carousels')->count());
        $second = DB::table('carousels')->value('image_url');
        Storage::disk('s3')->assertMissing($firstKey);
        Storage::disk('s3')->assertExists($this->key($second, 'carousel_images'));

        $controller->destroy((string) DB::table('carousels')->value('id'));
        Storage::disk('s3')->assertMissing($this->key($second, 'carousel_images'));
    }

    public function test_blog_thumbnails_are_stored_persistently_and_legacy_files_still_resolve(): void
    {
        Storage::fake('s3');
        $controller = app(BlogPostController::class);

        $created = $controller->store($this->mediaRequest(['title' => 'Hello', 'body' => 'Text'],
            ['thumbnail' => UploadedFile::fake()->image('thumb.png')]));
        $this->assertContains($created->status(), [200, 201], $created->getContent());
        $post = BlogPost::query()->firstOrFail();
        $key = $this->key($post->thumbnail_image, 'blog_images');
        Storage::disk('s3')->assertExists($key);
        $this->assertSame($post->thumbnail_image, $post->thumbnail_url);

        // A thumbnail saved before the change (file name under public/).
        @mkdir(public_path('blog_images'), 0755, true);
        file_put_contents(public_path('blog_images/legacy-test.png'), 'x');
        try {
            $legacy = BlogPost::query()->create(['store_id' => 4, 'title' => 'Old', 'slug' => 'old', 'thumbnail_image' => 'legacy-test.png']);
            $this->assertStringEndsWith('/blog_images/legacy-test.png', $legacy->thumbnail_url);

            $controller->destroy($post->id . ',' . $legacy->id);
            Storage::disk('s3')->assertMissing($key);
            $this->assertFileDoesNotExist(public_path('blog_images/legacy-test.png'));
        } finally {
            @unlink(public_path('blog_images/legacy-test.png'));
        }
    }

    // ---------------------------------------------------------------
    // RT-09: admin password reset confirmation
    // ---------------------------------------------------------------

    public function test_admin_password_reset_sends_the_confirmation_for_a_central_user(): void
    {
        // A token issued through store Alpha: bound to its store hash, and
        // the reset page sends storeHash back from the reset link.
        DB::connection('central')->table('password_reset_tokens')->insert([
            'email' => 'owner@example.test',
            'token' => Hash::make(hash('sha256', 'store:' . self::HASH_A . '|reset-token')),
            'created_at' => now(),
        ]);

        $this->postJson('/api/admin/reset-password', [
            'email' => 'owner@example.test', 'token' => 'reset-token', 'storeHash' => self::HASH_A,
            'password' => 'new-secret-123', 'password_confirmation' => 'new-secret-123',
        ])->assertOk();

        Mail::assertSent(PasswordResetSuccessMail::class, function (PasswordResetSuccessMail $mail) {
            $html = $mail->render();

            return $mail->hasTo('owner@example.test')
                && $mail->store?->id === 1
                && str_contains($html, 'Alpha')
                && !str_contains($html, 'reset-token');
        });
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    // ---------------------------------------------------------------
    // Stripe payment eligibility refresh (after the response)
    // ---------------------------------------------------------------

    /**
     * The eligibility check is dispatched with afterResponse(), so it runs
     * after ConnectTenantDatabase has already released the tenant
     * connection (host, database and login cleared). It must connect to its
     * own store's tenant (stores.legacy_store_id) itself, record the result
     * there, and leave the released state as it found it.
     */
    public function test_eligibility_refresh_after_the_tenant_was_released_runs_in_its_own_store(): void
    {
        $this->stripeEligibilitySetup();
        // What ConnectTenantDatabase leaves behind once the response is built.
        app(TenantCredentialResolver::class)->disconnect();
        DB::setDefaultConnection('central');

        // Without its tenant, the refresh's first query cannot run at all.
        try {
            \App\Models\StoreStripeCurrencyConnection::query()->first();
            $this->fail('The released tenant connection must not reach a database.');
        } catch (\Illuminate\Database\QueryException $released) {
            // No SQLSTATE: the connector refuses before reaching a server.
            $this->assertStringContainsString('Database hosts array is empty', (string) $released->getPrevious()?->getMessage());
        }

        (new \App\Jobs\RefreshStripeWalletEligibility(4, 'USD', 'acct_usd_sandbox', 'sandbox', false))
            ->handle(app(\App\Services\StripeWalletEligibilityRefresher::class));

        // Recorded in store 4's own tenant database (with its own login).
        $status = json_decode((string) DB::connection('central')->table(self::TENANT_DB . '.store_stripe_currency_connections')
            ->where('store_id', 4)->where('currency', 'USD')->value('account_status'), true);
        $this->assertTrue($status['chargesEnabled']);
        $this->assertSame('active', $status['cardPayments']);
        $this->assertArrayNotHasKey('refreshFailures', $status);
        // The released state is restored: no tenant is left connected.
        $this->assertNull(config('database.connections.tenant.database'));
        $this->assertSame('central', DB::getDefaultConnection());
        DB::setDefaultConnection('tenant');
    }

    /**
     * Connected to another store's tenant (e.g. nested in its request): the
     * check still runs in its own store's tenant and restores the other.
     */
    public function test_eligibility_refresh_never_runs_in_another_stores_tenant(): void
    {
        $this->stripeEligibilitySetup();
        app(TenantCredentialResolver::class)->connectByStoreHash(self::HASH_B);

        (new \App\Jobs\RefreshStripeWalletEligibility(4, 'USD', 'acct_usd_sandbox', 'sandbox', false))
            ->handle(app(\App\Services\StripeWalletEligibilityRefresher::class));

        $status = json_decode((string) DB::connection('central')->table(self::TENANT_DB . '.store_stripe_currency_connections')
            ->where('store_id', 4)->where('currency', 'USD')->value('account_status'), true);
        $this->assertTrue($status['chargesEnabled']);
        $this->assertSame(self::TENANT_B_DB, DB::connection('tenant')->getDatabaseName(), 'The other tenant is restored.');
    }

    /**
     * A database failure during the check is logged with its SQLSTATE,
     * driver code, connection and the failing statement (no bindings, no
     * credentials), keeps the last result and never blocks the next check.
     */
    public function test_eligibility_refresh_database_failure_is_logged_with_its_sql_context(): void
    {
        $this->stripeEligibilitySetup();
        \Illuminate\Support\Facades\Log::spy();
        app(TenantCredentialResolver::class)->disconnect();

        // Run directly (not through the job) on the released connection.
        $this->assertNull(app(\App\Services\StripeWalletEligibilityRefresher::class)->refresh(4, 'USD', 'acct_usd_sandbox', 'sandbox', false));

        \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')->withArgs(
            fn ($message, $context = []) => $message === 'Stripe payment eligibility could not be refreshed.'
                && $context['exception_type'] === \Illuminate\Database\QueryException::class
                && $context['db_connection'] === 'tenant'
                && array_key_exists('sqlstate', $context)
                && str_contains($context['db_message'], 'Database hosts array is empty')
                && str_contains((string) $context['sql'], 'store_stripe_currency_connections')
                && str_starts_with((string) $context['origin'], 'app/')
                && !str_contains(json_encode($context), 'pw-a')
        )->once();

        // Nothing is left locked or pending: the next check runs normally.
        $this->assertTrue(\Illuminate\Support\Facades\Cache::lock('probe-' . uniqid(), 5)->get());
        (new \App\Jobs\RefreshStripeWalletEligibility(4, 'USD', 'acct_usd_sandbox', 'sandbox', false))
            ->handle(app(\App\Services\StripeWalletEligibilityRefresher::class));
        $status = json_decode((string) DB::connection('central')->table(self::TENANT_DB . '.store_stripe_currency_connections')
            ->where('store_id', 4)->where('currency', 'USD')->value('account_status'), true);
        $this->assertTrue($status['chargesEnabled']);
    }

    /** Store 4 (store A) with a sandbox USD connection and Stripe answering read-only calls. */
    private function stripeEligibilitySetup(): void
    {
        config(['services.stripe.connect.sandbox.secret' => 'sk_test_connect_platform']);
        $stripe = new \Tests\Support\FakeStripeHttpClient();
        \Stripe\ApiRequestor::setHttpClient($stripe);
        $stripe
            ->on('GET', '/v1/accounts/acct_usd_sandbox', [
                'id' => 'acct_usd_sandbox', 'object' => 'account', 'country' => 'US', 'default_currency' => 'usd',
                'charges_enabled' => true, 'details_submitted' => true, 'capabilities' => ['card_payments' => 'active'],
            ])
            ->on('GET', '/v1/country_specs/US', ['id' => 'US', 'object' => 'country_spec', 'supported_payment_currencies' => ['usd']])
            ->on('GET', '/v1/payment_method_domains', ['object' => 'list', 'url' => '/v1/payment_method_domains', 'has_more' => false, 'data' => []]);

        DB::connection('central')->table(self::TENANT_DB . '.store_stripe_currency_connections')->insert([
            'store_id' => 4, 'currency' => 'USD', 'stripe_account_id' => 'acct_usd_sandbox',
            'connection_type' => 'standard', 'livemode' => false, 'is_connected' => true,
            'is_enabled' => true, 'is_configured' => true,
            'configuration' => json_encode(['payment_methods' => ['card' => true]]),
            'account_status' => json_encode(['chargesEnabled' => false, 'cardPayments' => 'inactive']),
            'credentials' => json_encode(['stripe_user_id' => 'acct_usd_sandbox', 'livemode' => false]),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function product(string $database, int $storeId, string $name, string $url): int
    {
        $id = DB::table("{$database}.products")->insertGetId([
            'store_id' => $storeId, 'name' => $name, 'sku' => strtoupper(substr($name, 0, 3)) . '-' . $storeId,
            'slug' => \Illuminate\Support\Str::slug($name), 'price' => 10, 'visible_on_storefront' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table("{$database}.product_seo")->insert([
            'store_id' => $storeId, 'product_id' => $id, 'product_url' => $url, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    private function startImport(string $key, int $total): void
    {
        Cache::put($key, ['current' => 0, 'status' => 'queued'], 600);
        Cache::put($key . '_cancel', false, 600);
        Cache::put($key . '_count', 0, 600);
        Cache::put($key . '_total', $total, 600);
    }

    private function mediaRequest(array $data, array $files): Request
    {
        $request = Request::create('/api/dashboard/media', 'POST', $data, [], $files);
        $request->attributes->set('resolved_store', DB::connection('central')->table('stores')->where('id', 1)->first());
        $request->attributes->set('store_hash', self::HASH_A);
        $this->app->instance('request', $request);

        return $request;
    }

    private function key(string $url, string $folder): string
    {
        preg_match('#(\d+/' . preg_quote($folder, '#') . '/[^/]+)$#', (string) parse_url($url, PHP_URL_PATH), $m);

        return $m[1] ?? '';
    }
}
