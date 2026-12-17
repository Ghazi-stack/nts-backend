<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;

/**
 * One import of a kind (customers, ...) per store at a time.
 *
 * The same lease as ProductImportLock, keyed by import kind and store hash
 * and owned by the import's progress key: taken by the start request,
 * refreshed by every queued chunk, released when the import ends, and
 * expiring after config("imports.{kind}.lockSeconds") without a refresh so
 * a dead worker never blocks a store for good. A lease whose import already
 * reached a final status, or was cancelled, no longer blocks.
 *
 * ProductImportLock is left as it is; this class serves the newer imports.
 */
final class StoreImportLock
{
    private const FINAL_STATUSES = ['completed', 'completed_with_errors', 'failed'];

    public static function key(string $kind, string $storeHash): string
    {
        return $kind . '_import_lock:' . $storeHash;
    }

    public static function acquire(string $kind, string $storeHash, string $owner): bool
    {
        if (Cache::add(self::key($kind, $storeHash), $owner, self::seconds($kind))) {
            return true;
        }

        return self::guarded($kind, $storeHash, function () use ($kind, $storeHash, $owner): bool {
            $holder = Cache::get(self::key($kind, $storeHash));
            if ($holder !== null && $holder !== $owner && !self::hasEnded($holder)) {
                return false;
            }

            Cache::put(self::key($kind, $storeHash), $owner, self::seconds($kind));

            return true;
        }, false);
    }

    public static function refresh(string $kind, string $storeHash, string $owner): void
    {
        self::guarded($kind, $storeHash, function () use ($kind, $storeHash, $owner): void {
            if (Cache::get(self::key($kind, $storeHash)) === $owner) {
                Cache::put(self::key($kind, $storeHash), $owner, self::seconds($kind));
            }
        });
    }

    public static function release(string $kind, string $storeHash, string $owner): void
    {
        self::guarded($kind, $storeHash, function () use ($kind, $storeHash, $owner): void {
            if (Cache::get(self::key($kind, $storeHash)) === $owner) {
                Cache::forget(self::key($kind, $storeHash));
            }
        });
    }

    public static function holder(string $kind, string $storeHash): ?string
    {
        $holder = Cache::get(self::key($kind, $storeHash));

        return is_string($holder) ? $holder : null;
    }

    public static function seconds(string $kind): int
    {
        return max(60, (int) config('imports.' . $kind . '.lockSeconds', 7200));
    }

    private static function hasEnded(mixed $holder): bool
    {
        if (!is_string($holder) || Cache::get($holder . '_cancel')) {
            return true;
        }

        $progress = Cache::get($holder);

        return is_array($progress) && in_array($progress['status'] ?? null, self::FINAL_STATUSES, true);
    }

    private static function guarded(string $kind, string $storeHash, callable $callback, mixed $fallback = null): mixed
    {
        try {
            return Cache::lock(self::key($kind, $storeHash) . ':guard', 10)->block(5, $callback);
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException) {
            return $fallback;
        }
    }
}
