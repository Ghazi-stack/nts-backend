<?php

namespace App\Services\Catalog;

use App\Models\Product;
use App\Services\Customers\CustomerGroups;
use App\Support\CatalogFeatures;
use Illuminate\Support\Facades\DB;

/**
 * BigCommerce customer group "category access" on the storefront: a group
 * with access to specific categories (or none) sees only those categories
 * and only products in at least one of them. The shopper's group is the
 * signed-in customer's, or the "group for guests" for guests.
 *
 * Products in no category at all stay visible. The dashboard is never
 * restricted, and neither is a shopper whose group can access all
 * categories (the default), so nothing changes for them.
 */
class CategoryAccess
{
    /** @return int[]|null the categories this shopper may see; null: all */
    public static function allowedCategoryIds(): ?array
    {
        if (request()->is('api/dashboard/*') || app()->runningInConsole() && !app()->runningUnitTests()) {
            return null;
        }
        $storeId = (int) current_store_id();
        if ($storeId < 1) {
            return null;
        }
        // No group (most shoppers): nothing to ask the database.
        $group = PriceContext::group();
        if ($group === '' || !CustomerGroups::installed()) {
            return null;
        }
        $attributes = request()->attributes;
        $key = "category_access_{$storeId}_" . md5(mb_strtolower($group));
        if (!$attributes->has($key)) {
            $row = CustomerGroups::named($storeId, $group);
            $type = $row?->category_access_type ?: 'all';
            $attributes->set($key, match ($type) {
                'specific' => array_values(array_map('intval', (array) ($row->category_access_ids ?? []))),
                'none'     => [],
                default    => null,
            });
        }

        return $attributes->get($key);
    }

    /** For cache keys of storefront lists: '' unless this shopper is restricted. */
    public static function cacheSuffix(): string
    {
        $allowed = self::allowedCategoryIds();

        return $allowed === null ? '' : '_access_' . md5(implode(',', $allowed) ?: 'none');
    }

    public static function isRestricted(): bool
    {
        return self::allowedCategoryIds() !== null;
    }

    /**
     * Keeps only products this shopper may see. $table is the products
     * table or its alias in the query; a variant row counts by its product.
     */
    public static function applyToProducts($query, string $table = 'products'): void
    {
        $allowed = self::allowedCategoryIds();
        if ($allowed === null) {
            return;
        }
        $catalogId = self::catalogIdSql($table);
        $query->where(function ($match) use ($catalogId, $allowed) {
            $match->whereRaw("NOT EXISTS (SELECT 1 FROM category_product AS access_any WHERE access_any.product_id = {$catalogId})");
            if ($allowed !== []) {
                $match->orWhereRaw(
                    "EXISTS (SELECT 1 FROM category_product AS access_ok WHERE access_ok.product_id = {$catalogId} AND access_ok.category_id IN ("
                    . implode(',', array_fill(0, count($allowed), '?')) . '))',
                    $allowed
                );
            }
        });
    }

    /** Whether this shopper may see the product (catalog or variant row id). */
    public static function allowsProduct(?int $productId): bool
    {
        if ($productId === null || $productId < 1 || !self::isRestricted()) {
            return true;
        }
        $query = Product::query()->withoutGlobalScopes()->whereKey($productId);
        self::applyToProducts($query);

        return $query->exists();
    }

    /** Keeps only categories this shopper may see. */
    public static function applyToCategories($query, string $table = 'categories'): void
    {
        $allowed = self::allowedCategoryIds();
        if ($allowed === null) {
            return;
        }
        $allowed === [] ? $query->whereRaw('1 = 0') : $query->whereIn("{$table}.id", $allowed);
    }

    public static function allowsCategory(?int $categoryId): bool
    {
        $allowed = self::allowedCategoryIds();

        return $allowed === null || ($categoryId !== null && in_array($categoryId, $allowed, true));
    }

    /** The product id that category_product uses for a row of $table. */
    private static function catalogIdSql(string $table): string
    {
        $table = preg_replace('/[^A-Za-z0-9_]/', '', $table);
        if (!CatalogFeatures::ready()) {
            return "{$table}.id";
        }
        $types = implode(', ', array_map(fn ($type) => DB::connection('tenant')->getPdo()->quote($type), Product::SELLABLE_TYPES));

        return "(CASE WHEN {$table}.item_type IN ({$types}) THEN {$table}.parent_id ELSE {$table}.id END)";
    }
}
