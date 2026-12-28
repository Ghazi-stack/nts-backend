<?php

namespace App\Services\Catalog;

use App\Services\Customers\CustomerGroups;
use Illuminate\Support\Facades\DB;

/**
 * The customer group discount of a product, like BigCommerce ("Price Order
 * of Operations"): it comes after the product's (or variant's) sale price
 * and before bulk pricing and modifiers, and a price list record replaces
 * it.
 *
 * Rules of the group (customer_groups.discount_rules):
 *   type   product  > category > all (the most specific rule decides)
 *   method percent  (% off) | fixed ($ off) | price (fixed price)
 * A category rule covers the category's subcategories unless
 * includeSubcategories is false. With several category rules for the same
 * product the lowest price counts.
 */
class CustomerGroupDiscounts
{
    /** The price after the group discount, in the store default currency. */
    public static function apply(int $storeId, int $productId, float $price): float
    {
        $rule = self::ruleFor($storeId, $productId);
        if ($rule === null) {
            return $price;
        }
        if ($rule['type'] === 'category' && isset($rule['candidates'])) {
            return min(array_map(fn ($candidate) => self::priceAfter($candidate, $price), $rule['candidates']));
        }

        return self::priceAfter($rule, $price);
    }

    /** Whether this request's group has discount rules at all (cheap check). */
    public static function hasRules(int $storeId): bool
    {
        return self::rules($storeId) !== [];
    }

    private static function priceAfter(array $rule, float $price): float
    {
        $amount = (float) $rule['amount'];

        return round(max(0.0, match ($rule['method']) {
            'percent' => $price * (1 - min(max($amount, 0.0), 100.0) / 100),
            'fixed'   => $price - $amount,
            'price'   => $amount,
            default   => $price,
        }), 6);
    }

    /** @return array|null the rule that decides, category rules as candidates */
    private static function ruleFor(int $storeId, int $productId): ?array
    {
        $rules = self::rules($storeId);
        if ($rules === []) {
            return null;
        }

        foreach ($rules as $rule) {
            if ($rule['type'] === 'product' && (int) ($rule['productId'] ?? 0) === $productId) {
                return $rule;
            }
        }

        $categoryRules = array_values(array_filter($rules, fn ($rule) => $rule['type'] === 'category'));
        if ($categoryRules !== []) {
            $own = self::categoriesOf($productId);
            $candidates = [];
            foreach ($categoryRules as $rule) {
                $categoryId = (int) ($rule['categoryId'] ?? 0);
                $covered = ($rule['includeSubcategories'] ?? true) ? self::withDescendants($storeId, $categoryId) : [$categoryId];
                if (array_intersect($own, $covered) !== []) {
                    $candidates[] = $rule;
                }
            }
            if ($candidates !== []) {
                return ['type' => 'category', 'candidates' => $candidates];
            }
        }

        foreach ($rules as $rule) {
            if ($rule['type'] === 'all') {
                return $rule;
            }
        }

        return null;
    }

    /** The usable rules of this request's group. */
    private static function rules(int $storeId): array
    {
        if ($storeId < 1) {
            return [];
        }
        $group = PriceContext::group();
        if ($group === '') {
            return [];
        }
        $attributes = request()->attributes;
        $key = "customer_group_rules_{$storeId}_" . md5(mb_strtolower($group));
        if (!$attributes->has($key)) {
            $rules = [];
            foreach ((array) (CustomerGroups::named($storeId, $group)?->discount_rules ?? []) as $rule) {
                if (!is_array($rule) || !in_array($rule['type'] ?? null, ['all', 'category', 'product'], true)
                    || !in_array($rule['method'] ?? null, ['percent', 'fixed', 'price'], true) || !is_numeric($rule['amount'] ?? null)) {
                    continue;
                }
                $rules[] = $rule;
            }
            $attributes->set($key, $rules);
        }

        return $attributes->get($key);
    }

    /** @return int[] */
    private static function categoriesOf(int $productId): array
    {
        $attributes = request()->attributes;
        $key = "customer_group_product_categories_{$productId}";
        if (!$attributes->has($key)) {
            $attributes->set($key, DB::connection('tenant')->table('category_product')->where('product_id', $productId)
                ->pluck('category_id')->map(fn ($id) => (int) $id)->all());
        }

        return $attributes->get($key);
    }

    /** @return int[] the category and every category below it */
    private static function withDescendants(int $storeId, int $categoryId): array
    {
        $attributes = request()->attributes;
        $treeKey = "customer_group_category_tree_{$storeId}";
        if (!$attributes->has($treeKey)) {
            $children = [];
            foreach (DB::connection('tenant')->table('categories')->where('store_id', $storeId)->get(['id', 'parent_id']) as $row) {
                $children[(int) $row->parent_id][] = (int) $row->id;
            }
            $attributes->set($treeKey, $children);
        }
        $children = $attributes->get($treeKey);

        $found = [$categoryId => true];
        $queue = [$categoryId];
        while ($queue !== []) {
            foreach ($children[array_shift($queue)] ?? [] as $child) {
                if (!isset($found[$child])) {
                    $found[$child] = true;
                    $queue[] = $child;
                }
            }
        }

        return array_keys($found);
    }
}
