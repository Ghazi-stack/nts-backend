<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;

/**
 * ECOMAPI-40: product read caches (detail by SKU/slug, search pages, brand
 * and "last week" lists, reviews) were never invalidated, so price, stock
 * and content changes stayed stale until each entry expired. Every product
 * cache key now embeds a per-store version; any product, image or review
 * change bumps it, which retires all of that store's cached product entries
 * at once. Old entries simply expire with their TTL.
 */
class ProductCache
{
    public static function key(int|string|null $storeId, string $key): string
    {
        return 'pv' . self::version($storeId) . '_' . $key;
    }

    public static function version(int|string|null $storeId): int
    {
        return (int) Cache::get(self::versionKey($storeId), 0);
    }

    public static function bump(int|string|null $storeId): void
    {
        if ($storeId === null || $storeId === '') {
            return;
        }

        try {
            $key = self::versionKey($storeId);
            Cache::add($key, 0);
            Cache::increment($key);
        } catch (\Throwable $e) {
            // A cache outage must never fail a product write.
            report($e);
        }
    }

    private static function versionKey(int|string|null $storeId): string
    {
        return 'product_cache_version_store_' . (int) $storeId;
    }
}
