<?php

namespace App\Services;

use App\Jobs\DeleteStoreMediaObject;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/** Backward-compatible API for blog and carousel media. */
class PersistentMedia
{
    public const DISK = StoreScopedMedia::DISK;

    public function store(UploadedFile $file, string $folder, int $storeId): string
    {
        $legacyStoreId = function_exists('current_legacy_store_id') ? current_legacy_store_id() : null;
        if (!$legacyStoreId || (int) (current_store_id() ?? 0) !== $storeId) {
            throw new RuntimeException('Trusted legacy store context is required for media uploads.');
        }

        $key = app(StoreScopedMedia::class)->putFile($file, $folder, $legacyStoreId);
        return app(StoreScopedMedia::class)->url($key);
    }

    /** Queues cleanup only for an unambiguously store-scoped key. */
    public function delete(?string $stored, string $folder): void
    {
        $legacyStoreId = function_exists('current_legacy_store_id') ? current_legacy_store_id() : null;
        $storeHash = function_exists('current_store_hash') ? current_store_hash() : null;
        if (!$stored || !$legacyStoreId || !$storeHash) return;

        $key = app(StoreScopedMedia::class)->ownedKey($stored, $legacyStoreId);
        if (!$key || !str_contains($key, '/' . $folder . '/')) {
            Log::info('Preserving legacy or ambiguous media key for reviewed migration', [
                'legacy_store_id' => $legacyStoreId,
                'folder' => $folder,
                'key_hash' => substr(hash('sha256', $stored), 0, 12),
            ]);
            return;
        }

        DeleteStoreMediaObject::dispatch($storeHash, $legacyStoreId, $key)->afterCommit();
    }

    /** Delete only an unshared legacy basename directly inside its public folder. */
    public function deleteLegacyLocal(?string $stored, string $folder): void
    {
        $allowedFolders = ['blog_images', 'carousel_images', 'product_images', 'brand_logos', 'category_images', 'logos'];
        if (!$stored || !in_array($folder, $allowedFolders, true) || basename($stored) !== $stored) return;

        $directory = realpath(public_path($folder));
        $path = realpath(public_path($folder . DIRECTORY_SEPARATOR . $stored));
        if (!$directory || !$path || !str_starts_with($path, $directory . DIRECTORY_SEPARATOR) || !is_file($path)) return;

        $references = [
            'product_images' => ['path', 'url'],
            'brands' => ['logo'],
            'categories' => ['image'],
            'logos' => ['logo_url', 'favicon_url'],
            'carousels' => ['image_url'],
            'blog_posts' => ['thumbnail_image'],
        ];
        foreach ($references as $table => $columns) {
            if (!Schema::connection('tenant')->hasTable($table)) continue;
            foreach ($columns as $column) {
                if (Schema::connection('tenant')->hasColumn($table, $column)
                    && DB::connection('tenant')->table($table)->where($column, $stored)->exists()) {
                    return;
                }
            }
        }

        if (!@unlink($path)) {
            Log::warning('Legacy local media cleanup failed', [
                'folder' => $folder,
                'file_hash' => substr(hash('sha256', $stored), 0, 12),
            ]);
        }
    }

    /** Existing absolute URLs and root-level paths remain readable. */
    public function url(?string $stored, string $folder): ?string
    {
        if (!$stored) return null;
        if (preg_match('#^https?://#i', $stored)) return $stored;
        // Some S3 adapters/fakes return a root-relative URL. Keep that
        // already-public path stable instead of passing it back through
        // Storage::url(), which can prepend a second `/storage` segment.
        if (str_starts_with($stored, '/storage/')) return $stored;

        $legacyLocalFile = public_path($folder . '/' . basename($stored));
        if (is_file($legacyLocalFile)) return url($folder . '/' . basename($stored));

        return app(StoreScopedMedia::class)->url(ltrim($stored, '/'));
    }
}
