<?php

namespace App\Services;

use App\Jobs\DeleteStoreMediaObject;
use Illuminate\Support\Facades\Log;

/**
 * Queues S3 cleanup of product images (product_images.path / .url) once
 * their product_images rows are gone.
 *
 * Only keys owned by this store (StoreScopedMedia::ownedKey():
 * "{legacy_store_id}/product_images/...") are queued. Each job runs after the
 * surrounding database transaction commits (nothing is queued on rollback)
 * and, before deleting, re-checks the store identity against the central
 * registry and that no tenant row still references the key, so shared
 * images are kept. Legacy root-level keys ("product_images/...") are
 * ambiguous across stores and are never deleted automatically.
 */
class ProductMediaCleanup
{
    public const FOLDER = 'product_images';

    public function __construct(private StoreScopedMedia $media)
    {
    }

    /**
     * @param array<int, string|null> $storedValues product_images path/url values
     * @param array<string, mixed> $context log context (product_id, source, ...)
     * @return int number of cleanup jobs queued
     */
    public function queue(array $storedValues, ?int $legacyStoreId, ?string $storeHash, array $context = []): int
    {
        $storedValues = array_values(array_filter($storedValues, fn ($value) => is_string($value) && $value !== ''));
        if ($storedValues === []) {
            return 0;
        }

        if (!$legacyStoreId || !$storeHash) {
            // Observable instead of silently leaving objects behind.
            Log::warning('Product image cleanup could not be queued without trusted tenant identity', $context + [
                'images' => count($storedValues),
            ]);

            return 0;
        }

        $keys = [];
        $skipped = 0;
        foreach ($storedValues as $stored) {
            $key = $this->media->ownedKey($stored, $legacyStoreId);
            if ($key !== null && str_contains($key, '/' . self::FOLDER . '/')) {
                $keys[$key] = true;
            } else {
                $skipped++;
            }
        }

        if ($skipped > 0) {
            Log::info('Product images with legacy or unscoped keys were left in storage', $context + [
                'legacy_store_id' => $legacyStoreId,
                'skipped' => $skipped,
            ]);
        }

        foreach (array_keys($keys) as $key) {
            DeleteStoreMediaObject::dispatch($storeHash, $legacyStoreId, $key)
                ->withLogContext($context)
                ->afterCommit();
        }

        return count($keys);
    }
}
