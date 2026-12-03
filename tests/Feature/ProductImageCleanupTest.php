<?php

namespace Tests\Feature;

use App\Http\Controllers\api\Admin\ProductController;
use App\Jobs\DeleteStoreMediaObject;
use App\Models\Product;
use App\Services\StoreScopedMedia;
use App\Services\TenantCredentialResolver;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

/**
 * S3 cleanup of product images on product deletion (fake S3 disk, sync
 * queue). The tenant schema has no foreign key from product_images to
 * products, as in production: images must be removed with their product
 * for the cleanup job to see the objects as unreferenced.
 */
class ProductImageCleanupTest extends TestCase
{
    private const STORE_HASH = 'store-abc123def456';
    private const LEGACY_ID = 710;
    private const OTHER_LEGACY_ID = 711;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.connections.central' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.connections.tenant' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.default' => 'central',
            'queue.default' => 'sync',
        ]);
        DB::purge('central');
        DB::purge('tenant');

        Schema::connection('central')->create('stores', function (Blueprint $table) {
            $table->id();
            $table->string('store_hash')->unique();
            $table->unsignedBigInteger('legacy_store_id');
            $table->string('provisioning_status')->default('active');
        });
        DB::connection('central')->table('stores')->insert([
            ['id' => 1, 'store_hash' => self::STORE_HASH, 'legacy_store_id' => self::LEGACY_ID, 'provisioning_status' => 'active'],
        ]);

        $tenant = Schema::connection('tenant');
        $tenant->create('products', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->string('name');
            $table->string('sku')->nullable();
            $table->decimal('price', 10, 2)->default(0);
            $table->timestamps();
        });
        // No foreign key to products (same as the tenant schema).
        $tenant->create('product_images', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id')->nullable();
            $table->unsignedBigInteger('product_id');
            $table->string('path');
            $table->string('url')->nullable();
            $table->boolean('is_primary')->default(false);
            $table->text('alt_text')->nullable();
            $table->timestamps();
        });
        $tenant->create('product_seo', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('product_id');
        });

        Storage::fake('s3');

        // The job's tenant middleware runs against the in-memory tenant.
        $resolver = Mockery::mock(TenantCredentialResolver::class);
        $resolver->shouldReceive('runForStoreHash')->andReturnUsing(fn ($hash, $callback) => $callback());
        $this->app->instance(TenantCredentialResolver::class, $resolver);

        $this->bindRequest();
    }

    public function test_deleting_a_product_removes_its_primary_gallery_and_variant_images(): void
    {
        $product = $this->product('Widget');
        $primary = $this->image($product, 'front.jpg', true);
        $gallery = [$this->image($product, 'side.jpg'), $this->image($product, 'back.jpg')];
        // A stored variant of an image (e.g. a resized copy) with its own row.
        $variant = $this->image($product, 'front-600x600.webp');
        $unrelated = $this->image($this->product('Other'), 'other.jpg');

        $this->destroy($product)->assertOk()->assertJsonPath('deletedIds', [$product]);

        foreach (array_merge([$primary, $variant], $gallery) as $key) {
            Storage::disk('s3')->assertMissing($key);
        }
        $this->assertSame(0, DB::connection('tenant')->table('product_images')->where('product_id', $product)->count());
        Storage::disk('s3')->assertExists($unrelated);
    }

    public function test_url_only_references_are_resolved_to_their_object_key(): void
    {
        $product = $this->product('Widget');
        $key = $this->putObject($product, 'front.jpg');
        DB::connection('tenant')->table('product_images')->insert([
            'store_id' => self::LEGACY_ID, 'product_id' => $product,
            'path' => app(StoreScopedMedia::class)->url($key), 'url' => app(StoreScopedMedia::class)->url($key),
        ]);

        $this->destroy($product)->assertOk();
        Storage::disk('s3')->assertMissing($key);
    }

    public function test_an_image_still_used_by_another_product_is_kept(): void
    {
        $a = $this->product('A');
        $b = $this->product('B');
        $shared = $this->image($a, 'shared.jpg');
        DB::connection('tenant')->table('product_images')->insert([
            'store_id' => self::LEGACY_ID, 'product_id' => $b, 'path' => $shared, 'url' => app(StoreScopedMedia::class)->url($shared),
        ]);

        $this->destroy($a)->assertOk();
        Storage::disk('s3')->assertExists($shared);

        // Once its last reference goes, it is removed.
        $this->destroy($b)->assertOk();
        Storage::disk('s3')->assertMissing($shared);
    }

    public function test_another_stores_and_legacy_root_objects_are_never_deleted(): void
    {
        $product = $this->product('Widget');
        $foreign = self::OTHER_LEGACY_ID . "/product_images/{$product}/foreign.jpg";
        $legacy = "product_images/{$product}/legacy.jpg";
        Storage::disk('s3')->put($foreign, 'x');
        Storage::disk('s3')->put($legacy, 'x');
        DB::connection('tenant')->table('product_images')->insert([
            ['store_id' => self::LEGACY_ID, 'product_id' => $product, 'path' => $foreign, 'url' => null],
            ['store_id' => self::LEGACY_ID, 'product_id' => $product, 'path' => $legacy, 'url' => null],
        ]);

        $this->destroy($product)->assertOk();
        Storage::disk('s3')->assertExists($foreign);
        Storage::disk('s3')->assertExists($legacy);

        // The job itself refuses a foreign key and a store identity that no
        // longer matches the central registry.
        Log::spy();
        (new DeleteStoreMediaObject(self::STORE_HASH, self::LEGACY_ID, $foreign))->handle(app(StoreScopedMedia::class));
        Storage::disk('s3')->assertExists($foreign);
        $this->expectException(\RuntimeException::class);
        (new DeleteStoreMediaObject(self::STORE_HASH, self::OTHER_LEGACY_ID, $foreign))->handle(app(StoreScopedMedia::class));
    }

    public function test_a_failed_s3_deletion_is_logged_and_rethrown_for_retry(): void
    {
        $product = $this->product('Widget');
        $key = $this->putObject($product, 'front.jpg');

        $disk = Mockery::mock(\Illuminate\Contracts\Filesystem\Filesystem::class);
        $disk->shouldReceive('url')->andReturn('https://bucket.example/' . $key);
        $disk->shouldReceive('exists')->with($key)->andReturn(true);
        $disk->shouldReceive('delete')->with($key)->andThrow(new \RuntimeException('S3 unavailable'));
        Storage::shouldReceive('disk')->with('s3')->andReturn($disk);
        Log::spy();

        $job = (new DeleteStoreMediaObject(self::STORE_HASH, self::LEGACY_ID, $key))->withLogContext(['product_id' => $product]);
        try {
            $job->handle(app(StoreScopedMedia::class));
            $this->fail('The failure was swallowed.');
        } catch (\RuntimeException $e) {
            $this->assertSame('S3 unavailable', $e->getMessage());
        }

        Log::shouldHaveReceived('error')->withArgs(fn ($message, $context) => $message === 'Store media cleanup failed and may be retried'
            && $context['key'] === $key && $context['product_id'] === $product && $context['legacy_store_id'] === self::LEGACY_ID
            && !str_contains(json_encode($context), 'secret'));
        $this->assertSame(5, $job->tries);
        $this->assertSame([30, 120, 600, 1800], $job->backoff);

        $job->failed(new \RuntimeException('S3 unavailable'));
        Log::shouldHaveReceived('critical')->withArgs(fn ($message, $context) => $message === 'Store media cleanup exhausted its retries'
            && $context['product_id'] === $product);
    }

    public function test_a_rolled_back_deletion_keeps_the_product_its_rows_and_its_objects(): void
    {
        $product = $this->product('Widget');
        $key = $this->image($product, 'front.jpg');

        try {
            DB::connection('tenant')->transaction(function () use ($product) {
                Product::query()->findOrFail($product)->delete();
                throw new \RuntimeException('later step failed');
            });
        } catch (\RuntimeException) {
        }

        $this->assertNotNull(DB::connection('tenant')->table('products')->find($product));
        $this->assertSame(1, DB::connection('tenant')->table('product_images')->where('product_id', $product)->count());
        Storage::disk('s3')->assertExists($key);
    }

    public function test_bulk_deletion_uses_the_same_cleanup(): void
    {
        $a = $this->product('A');
        $b = $this->product('B');
        $keys = [$this->image($a, 'a1.jpg'), $this->image($a, 'a2.jpg'), $this->image($b, 'b1.jpg')];

        $response = app(ProductController::class)->destroyProduct($this->bindRequest(['ids' => [$a, $b, 999]]));
        $this->assertSame([$a, $b], $response->getData(true)['deletedIds']);
        $this->assertCount(1, $response->getData(true)['failed']);

        foreach ($keys as $key) {
            Storage::disk('s3')->assertMissing($key);
        }
    }

    public function test_cleanup_jobs_are_idempotent_and_finish_partial_cleanups(): void
    {
        $product = $this->product('Widget');
        $first = $this->image($product, 'one.jpg');
        $second = $this->image($product, 'two.jpg');

        // A previous attempt already removed one object.
        Storage::disk('s3')->delete($first);
        $this->destroy($product)->assertOk();
        Storage::disk('s3')->assertMissing($second);

        // Re-running the jobs (queue retries) is harmless.
        foreach ([$first, $second] as $key) {
            (new DeleteStoreMediaObject(self::STORE_HASH, self::LEGACY_ID, $key))->handle(app(StoreScopedMedia::class));
            (new DeleteStoreMediaObject(self::STORE_HASH, self::LEGACY_ID, $key))->handle(app(StoreScopedMedia::class));
            Storage::disk('s3')->assertMissing($key);
        }
    }

    public function test_cleanup_is_queued_after_commit_with_product_context(): void
    {
        Queue::fake();
        $product = $this->product('Widget');
        $key = $this->image($product, 'front.jpg');

        $this->destroy($product)->assertOk();

        Queue::assertPushed(DeleteStoreMediaObject::class, 1);
        Queue::assertPushed(DeleteStoreMediaObject::class, fn (DeleteStoreMediaObject $job) => $job->key === $key
            && $job->storeHash === self::STORE_HASH && $job->legacyStoreId === self::LEGACY_ID
            && $job->logContext['product_id'] === $product && $job->afterCommit === true);
    }

    public function test_orphan_rows_of_earlier_deletions_are_reported_then_cleaned_on_request(): void
    {
        $gone = 9001; // product deleted before this fix: its image rows were left behind
        $key = self::LEGACY_ID . "/product_images/{$gone}/old.jpg";
        Storage::disk('s3')->put($key, 'x');
        DB::connection('tenant')->table('product_images')->insert(['store_id' => self::LEGACY_ID, 'product_id' => $gone, 'path' => $key]);
        $kept = $this->image($this->product('Live'), 'live.jpg');

        $resolver = Mockery::mock(TenantCredentialResolver::class);
        $resolver->shouldReceive('connectByStoreHash')->andReturn((object) ['legacy_store_id' => self::LEGACY_ID, 'store_hash' => self::STORE_HASH]);
        $resolver->shouldReceive('disconnect');
        $resolver->shouldReceive('runForStoreHash')->andReturnUsing(fn ($hash, $callback) => $callback());
        $this->app->instance(TenantCredentialResolver::class, $resolver);

        // Dry run (default): nothing changes.
        $this->artisan('products:cleanup-orphan-images')->assertSuccessful();
        $this->assertSame(1, DB::connection('tenant')->table('product_images')->where('product_id', $gone)->count());
        Storage::disk('s3')->assertExists($key);

        $this->artisan('products:cleanup-orphan-images', ['--execute' => true])->assertSuccessful();
        $this->assertSame(0, DB::connection('tenant')->table('product_images')->where('product_id', $gone)->count());
        Storage::disk('s3')->assertMissing($key);
        Storage::disk('s3')->assertExists($kept);
    }

    // ------------------------------------------------------------ helpers

    private function bindRequest(array $input = []): Request
    {
        $request = Request::create('/api/dashboard/products/delete-product', 'DELETE', $input);
        $store = (object) ['id' => 1, 'store_hash' => self::STORE_HASH, 'legacy_store_id' => self::LEGACY_ID];
        $request->attributes->set('resolved_store', $store);
        $request->attributes->set('store_hash', self::STORE_HASH);
        $this->app->instance('request', $request);

        return $request;
    }

    private function destroy(int $productId): \Illuminate\Testing\TestResponse
    {
        return \Illuminate\Testing\TestResponse::fromBaseResponse(
            app(ProductController::class)->destroyProduct($this->bindRequest(), $productId)
        );
    }

    private function product(string $name): int
    {
        return (int) DB::connection('tenant')->table('products')->insertGetId([
            'store_id' => self::LEGACY_ID, 'name' => $name, 'sku' => strtoupper($name), 'price' => 10,
        ]);
    }

    private function putObject(int $productId, string $file): string
    {
        return app(StoreScopedMedia::class)->put('bytes', 'product_images', self::LEGACY_ID, $productId, $file);
    }

    /** Stored like the upload code does: path = key, url = the S3 URL of the key. */
    private function image(int $productId, string $file, bool $primary = false): string
    {
        $key = $this->putObject($productId, $file);
        DB::connection('tenant')->table('product_images')->insert([
            'store_id' => self::LEGACY_ID, 'product_id' => $productId, 'path' => $key,
            'url' => app(StoreScopedMedia::class)->url($key), 'is_primary' => $primary,
        ]);

        return $key;
    }
}
