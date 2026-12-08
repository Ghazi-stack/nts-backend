<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * BigCommerce user Status (Active / Inactive) for one store.
 *
 * Stored in central store_user.is_active, keyed by the central registry
 * store ID (stores.id). Until that column's migration has run, every user
 * is active, so existing behaviour does not change.
 * The store owner is always active.
 */
class StoreUserStatus
{
    public const ACTIVE   = 'active';
    public const INACTIVE = 'inactive';

    private static ?bool $supported = null;

    /** Whether central store_user has the is_active column. */
    public static function supported(): bool
    {
        if (self::$supported === null) {
            try {
                self::$supported = Schema::connection('central')->hasColumn('store_user', 'is_active');
            } catch (\Throwable $e) {
                self::$supported = false;
            }
        }

        return self::$supported;
    }

    /** Forget the column check (tests, or after running the migration). */
    public static function flush(): void
    {
        self::$supported = null;
    }

    /** False only when this store membership is marked inactive. */
    public static function isActive(int $userId, int $registryStoreId): bool
    {
        if (!self::supported()) {
            return true;
        }

        $value = DB::connection('central')->table('store_user')
            ->where('user_id', $userId)
            ->where('store_id', $registryStoreId)
            ->value('is_active');

        return $value === null || (bool) $value;
    }

    public static function statusFor(int $userId, int $registryStoreId): string
    {
        return self::isActive($userId, $registryStoreId) ? self::ACTIVE : self::INACTIVE;
    }

    /** Central store IDs where this user's membership is inactive. */
    public static function inactiveStoreIds(int $userId): array
    {
        if (!self::supported()) {
            return [];
        }

        return DB::connection('central')->table('store_user')
            ->where('user_id', $userId)
            ->where('is_active', false)
            ->pluck('store_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /** Statuses for many users of one store: [userId => 'active'|'inactive']. */
    public static function statusesFor(array $userIds, int $registryStoreId): array
    {
        $statuses = array_fill_keys(array_map('intval', $userIds), self::ACTIVE);

        if (!self::supported() || $statuses === []) {
            return $statuses;
        }

        DB::connection('central')->table('store_user')
            ->where('store_id', $registryStoreId)
            ->whereIn('user_id', array_keys($statuses))
            ->where('is_active', false)
            ->pluck('user_id')
            ->each(function ($userId) use (&$statuses) {
                $statuses[(int) $userId] = self::INACTIVE;
            });

        return $statuses;
    }

    /** Sets the status of an existing membership. */
    public static function set(int $userId, int $registryStoreId, bool $active): void
    {
        if (!self::supported()) {
            throw new \RuntimeException('User status is not available until the store_user migration has run.');
        }

        DB::connection('central')->table('store_user')
            ->where('user_id', $userId)
            ->where('store_id', $registryStoreId)
            ->update(['is_active' => $active, 'updated_at' => now()]);
    }
}
