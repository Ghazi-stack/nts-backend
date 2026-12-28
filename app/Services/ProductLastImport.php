<?php

namespace App\Services;

use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;

/**
 * The "Last imported" view of the product list, as in BigCommerce: the
 * products created or updated by the store's most recent import. Skipped and
 * failed rows are not part of it.
 */
class ProductLastImport
{
    private const COLUMN = 'last_imported_at';

    /** Tenant databases whose column was seen (per process). */
    private static array $ready = [];

    /** Whether this tenant database has the column (migration 2026_12_24_000002). */
    public static function ready(): bool
    {
        $database = (string) config('database.connections.tenant.database');
        if ($database !== ':memory:' && !empty(self::$ready[$database])) {
            return true;
        }
        if (!Schema::connection('tenant')->hasColumn('products', self::COLUMN)) {
            return false;
        }

        return self::$ready[$database] = true;
    }

    /** A new import's mark: its start time, shared by all its products. */
    public static function newMark(): string
    {
        return now()->format('Y-m-d H:i:s.u');
    }

    /**
     * Marks the product as written by the import; the caller saves it.
     *
     * @param ?string $mark null: an import queued before marks existed
     */
    public static function mark(Product $product, ?string $mark): void
    {
        if ($mark !== null && self::ready()) {
            $product->setAttribute(self::COLUMN, $mark);
        }
    }

    /** Only the products of the store's most recent import; none without an import. */
    public static function filter(Builder $query, int $storeId): void
    {
        $latest = self::ready()
            ? Product::query()->where('store_id', $storeId)->max(self::COLUMN)
            : null;

        $latest === null
            ? $query->whereRaw('1 = 0')
            : $query->where(self::COLUMN, $latest);
    }
}
