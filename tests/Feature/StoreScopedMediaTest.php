<?php

namespace Tests\Feature;

use App\Jobs\DeleteStoreMediaObject;
use App\Services\StoreScopedMedia;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class StoreScopedMediaTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.connections.central' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.connections.tenant' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.default' => 'central',
        ]);
        DB::purge('central');
        DB::purge('tenant');
        Schema::connection('central')->create('stores', function (Blueprint $table) {
            $table->id();
            $table->string('store_hash')->unique();
            $table->unsignedBigInteger('legacy_store_id');
        });
        Schema::connection('tenant')->create('product_images', function (Blueprint $table) {
            $table->id();
            $table->string('path')->nullable();
            $table->string('url')->nullable();
        });
        Schema::connection('tenant')->create('blog_posts', function (Blueprint $table) {
            $table->id();
            $table->string('thumbnail_image')->nullable();
        });
        Storage::fake('s3');
    }

    public function test_upload_uses_legacy_store_then_folder_then_owner_id(): void
    {
        $media = app(StoreScopedMedia::class);
        $key = $media->putFile(UploadedFile::fake()->create('front.jpg', 4, 'image/jpeg'), 'product_images', 710, 42);

        $this->assertStringStartsWith('710/product_images/42/', $key);
        Storage::disk('s3')->assertExists($key);
        $this->assertSame($key, $media->ownedKey($media->url($key), 710));
    }

    public function test_legacy_root_and_other_store_keys_are_not_eligible_for_automatic_deletion(): void
    {
        $media = app(StoreScopedMedia::class);

        $this->assertNull($media->ownedKey('product_images/42/old.jpg', 710));
        $this->assertNull($media->ownedKey('711/product_images/42/foreign.jpg', 710));
        $this->assertNull($media->ownedKey('710/unknown_folder/brand.jpg', 710));
    }

    public function test_cleanup_preserves_shared_objects_and_deletes_unreferenced_owned_objects_idempotently(): void
    {
        DB::connection('central')->table('stores')->insert([
            'id' => 1,
            'store_hash' => 'store-abc123def456',
            'legacy_store_id' => 710,
        ]);

        $media = app(StoreScopedMedia::class);
        $key = $media->put('image bytes', 'product_images', 710, 42, 'image.jpg');
        DB::connection('tenant')->table('product_images')->insert(['path' => $key]);
        $job = new DeleteStoreMediaObject('store-abc123def456', 710, $key);

        $job->handle($media);
        Storage::disk('s3')->assertExists($key);

        DB::connection('tenant')->table('product_images')->delete();
        $job->handle($media);
        $job->handle($media);
        Storage::disk('s3')->assertMissing($key);
    }

    public function test_legacy_local_media_is_deleted_only_after_its_last_database_reference_is_removed(): void
    {
        $directory = public_path('blog_images');
        if (!is_dir($directory)) mkdir($directory, 0755, true);
        $filename = 'nts-media-cleanup-' . bin2hex(random_bytes(5)) . '.png';
        $path = $directory . DIRECTORY_SEPARATOR . $filename;
        file_put_contents($path, 'legacy media');

        try {
            DB::connection('tenant')->table('blog_posts')->insert(['thumbnail_image' => $filename]);
            $media = app(\App\Services\PersistentMedia::class);
            $media->deleteLegacyLocal($filename, 'blog_images');
            $this->assertFileExists($path, 'An object still referenced by another row is preserved.');

            DB::connection('tenant')->table('blog_posts')->where('thumbnail_image', $filename)->delete();
            $media->deleteLegacyLocal($filename, 'blog_images');
            $this->assertFileDoesNotExist($path);
            $media->deleteLegacyLocal('../' . $filename, 'blog_images');
            $this->assertFileDoesNotExist($path, 'Traversal is never accepted as a local media key.');
        } finally {
            @unlink($path);
        }
    }
}
