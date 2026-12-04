<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;

/**
 * One product import per store at a time (IC-02).
 *
 * The lock is a lease in the shared cache, keyed by the store hash (unique
 * per store, unlike the numeric store IDs) and owned by the import's
 * progress key. It is taken by the upload request before any heavy work
 * and held through every queued chunk job:
 * - every chunk refreshes it (refresh());
 * - the import releases it when it ends: after the last chunk (completed,
 *   with errors, or cancelled), when a chunk fails for good, or when the
 *   upload request itself fails;
 * - it expires after config('imports.products.lockSeconds') without a
 *   refresh, so a worker that died cannot block the store for good;
 * - a lease whose import already reached a final status, or was cancelled,
 *   no longer blocks.
 *
 * Only the owner can refresh or release it. Compare-and-set steps run under
 * a short cache lock, so two workers or requests never both win. Use a
 * cache store shared by every web and queue server (Redis or database):
 * the file and array stores only lock within one server.
 */
final class ProductImportLock
{
    /** Progress statuses that only appear once an import has ended. */
    private const FINAL_STATUSES = ['completed', 'completed_with_errors', 'failed'];

    public static function key(string $storeHash): string
    {
        return 'product_import_lock:' . $storeHash;
    }

    /** True when this owner now holds the store's import lock. */
    public static function acquire(string $storeHash, string $owner): bool
    {
        if (Cache::add(self::key($storeHash), $owner, self::seconds())) {
            return true;
        }

        return self::guarded($storeHash, function () use ($storeHash, $owner): bool {
            $holder = Cache::get(self::key($storeHash));
            if ($holder !== null && $holder !== $owner && !self::hasEnded($holder)) {
                return false;
            }

            Cache::put(self::key($storeHash), $owner, self::seconds());

            return true;
        }, false);
    }

    /** Extends the lease while its owner's import is still running. */
    public static function refresh(string $storeHash, string $owner): void
    {
        self::guarded($storeHash, function () use ($storeHash, $owner): void {
            if (Cache::get(self::key($storeHash)) === $owner) {
                Cache::put(self::key($storeHash), $owner, self::seconds());
            }
        });
    }

    /** Releases the lock if this owner still holds it. */
    public static function release(string $storeHash, string $owner): void
    {
        self::guarded($storeHash, function () use ($storeHash, $owner): void {
            if (Cache::get(self::key($storeHash)) === $owner) {
                Cache::forget(self::key($storeHash));
            }
        });
    }

    public static function holder(string $storeHash): ?string
    {
        $holder = Cache::get(self::key($storeHash));

        return is_string($holder) ? $holder : null;
    }

    public static function seconds(): int
    {
        return max(60, (int) config('imports.products.lockSeconds', 7200));
    }

    /**
     * The holder's import has published a final status, or was cancelled:
     * its remaining chunks then skip every row and write nothing, so a new
     * import need not wait for them to drain.
     */
    private static function hasEnded(mixed $holder): bool
    {
        if (!is_string($holder) || Cache::get($holder . '_cancel')) {
            return true;
        }

        $progress = Cache::get($holder);

        return is_array($progress) && in_array($progress['status'] ?? null, self::FINAL_STATUSES, true);
    }

    /**
     * Runs a compare-and-set step under a short lock. When that lock cannot
     * be had in time, returns $fallback (acquire: refuse; others: skip, the
     * lease still expires on its own).
     */
    private static function guarded(string $storeHash, callable $callback, mixed $fallback = null): mixed
    {
        try {
            return Cache::lock(self::key($storeHash) . ':guard', 10)->block(5, $callback);
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException) {
            return $fallback;
        }
    }
}
