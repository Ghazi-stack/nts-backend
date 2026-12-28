<?php

namespace App\Services\Customers;

use App\Models\CustomerGroup;
use App\Models\PriceListAssignment;
use App\Models\Promotion;
use Illuminate\Support\Facades\DB;

/**
 * Customer groups, like BigCommerce. A customer, a price list assignment and
 * a promotion refer to a group by name, so a rename or a delete is carried
 * to them here.
 *
 * Nothing changes until the tenant migration
 * 2026_12_28_000002_create_customer_groups_table has run.
 */
class CustomerGroups
{
    /** @var array<string, bool> only "yes" is remembered */
    private static array $installed = [];

    public static function installed(): bool
    {
        $connection = DB::connection('tenant');
        $key = (string) $connection->getDatabaseName();
        if (self::$installed[$key] ?? false) {
            return true;
        }
        // "No" is asked again only in the next request.
        $missingKey = "customer_groups_missing_{$key}";
        if ($key !== ':memory:' && request()->attributes->get($missingKey)) {
            return false;
        }
        try {
            $exists = $connection->getSchemaBuilder()->hasTable('customer_groups');
        } catch (\Throwable) {
            $exists = false;
        }
        if ($exists && $key !== ':memory:') {
            self::$installed[$key] = true;
        } elseif (!$exists) {
            request()->attributes->set($missingKey, true);
        }

        return $exists;
    }

    /** The group of this name in the store (case and spaces ignored). */
    public static function named(int $storeId, ?string $name): ?CustomerGroup
    {
        $name = trim((string) $name);
        if ($name === '' || $storeId < 1 || !self::installed()) {
            return null;
        }
        $attributes = request()->attributes;
        $key = "customer_group_{$storeId}_" . md5(mb_strtolower($name));
        if (!$attributes->has($key)) {
            $attributes->set($key, CustomerGroup::query()->where('store_id', $storeId)
                ->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($name)])->first());
        }

        return $attributes->get($key);
    }

    /** "Default group for new customers": its name, or null. */
    public static function defaultName(int $storeId): ?string
    {
        if ($storeId < 1 || !self::installed()) {
            return null;
        }

        return CustomerGroup::query()->where('store_id', $storeId)->where('is_default', true)->value('name');
    }

    /** "Group for guests": its name, or '' when the store has none. */
    public static function guestName(int $storeId): string
    {
        if ($storeId < 1) {
            return '';
        }
        $attributes = request()->attributes;
        $key = "customer_group_guests_{$storeId}";
        if (!$attributes->has($key)) {
            // Asked on every storefront request of a guest: kept in the cache
            // until a group changes (forgetCached), so usually no query.
            $cacheKey = self::guestCacheKey($storeId);
            $name = \Illuminate\Support\Facades\Cache::get($cacheKey);
            if (!is_string($name)) {
                try {
                    $name = (string) CustomerGroup::query()->where('store_id', $storeId)
                        ->where('is_group_for_guests', true)->value('name');
                    \Illuminate\Support\Facades\Cache::put($cacheKey, $name, now()->addDay());
                } catch (\Illuminate\Database\QueryException) {
                    // The tenant migration has not run yet: no groups.
                    $name = '';
                }
            }
            $attributes->set($key, $name);
        }

        return $attributes->get($key);
    }

    /** After a group is saved or deleted. */
    public static function forgetCached(int $storeId): void
    {
        \Illuminate\Support\Facades\Cache::forget(self::guestCacheKey($storeId));
        foreach (array_keys(request()->attributes->all()) as $key) {
            if (str_starts_with((string) $key, 'customer_group')) {
                request()->attributes->remove($key);
            }
        }
    }

    private static function guestCacheKey(int $storeId): string
    {
        return 'customer_groups_guest_' . md5((string) DB::connection('tenant')->getDatabaseName()) . "_{$storeId}";
    }

    /**
     * A name given to a customer (add/edit, import, Add order) becomes a
     * group too, so every group a customer has is in the list.
     */
    public static function ensure(int $storeId, ?string $name): void
    {
        $name = trim((string) $name);
        if ($name === '' || $storeId < 1 || !self::installed() || self::named($storeId, $name)) {
            return;
        }
        try {
            CustomerGroup::query()->create(['store_id' => $storeId, 'name' => mb_substr($name, 0, 255)]);
        } catch (\Illuminate\Database\QueryException) {
            // Made at the same moment by another request.
        }
        request()->attributes->remove("customer_group_{$storeId}_" . md5(mb_strtolower($name)));
    }

    /** The price list of the group (BigCommerce: one per group), or null. */
    public static function priceListId(int $storeId, string $name): ?int
    {
        if (!self::priceListsInstalled()) {
            return null;
        }
        $id = PriceListAssignment::query()->where('store_id', $storeId)->where('customer_group', $name)
            ->orderBy('priority')->value('price_list_id');

        return $id === null ? null : (int) $id;
    }

    /** @return array<string, int> group name => price list id */
    public static function priceListIds(int $storeId): array
    {
        if (!self::priceListsInstalled()) {
            return [];
        }
        $ids = [];
        foreach (PriceListAssignment::query()->where('store_id', $storeId)->where('customer_group', '!=', '')
            ->orderByDesc('priority')->get(['customer_group', 'price_list_id']) as $row) {
            $ids[mb_strtolower($row->customer_group)] = (int) $row->price_list_id;
        }

        return $ids;
    }

    /** Make $priceListId the group's only price list (null: none). */
    public static function setPriceList(int $storeId, string $name, ?int $priceListId): void
    {
        if (!self::priceListsInstalled()) {
            return;
        }
        PriceListAssignment::query()->where('store_id', $storeId)->where('customer_group', $name)->delete();
        if ($priceListId) {
            PriceListAssignment::query()->create([
                'store_id' => $storeId, 'price_list_id' => $priceListId, 'customer_group' => $name, 'priority' => 1,
            ]);
        }
    }

    /** A renamed group keeps its customers, price list and promotions. */
    public static function rename(int $storeId, string $old, string $new): void
    {
        if ($old === $new) {
            return;
        }
        DB::connection('tenant')->table('customers')->where('store_id', $storeId)
            ->whereRaw('LOWER(TRIM(customer_group)) = ?', [mb_strtolower(trim($old))])
            ->update(['customer_group' => $new]);
        if (self::priceListsInstalled()) {
            PriceListAssignment::query()->where('store_id', $storeId)->where('customer_group', $old)->update(['customer_group' => $new]);
        }
        self::replaceInPromotions($storeId, $old, $new);
    }

    /**
     * BigCommerce: the group's customers stay, without a group; its price
     * list is no longer assigned to it.
     */
    public static function delete(CustomerGroup $group): void
    {
        $storeId = (int) $group->store_id;
        DB::connection('tenant')->table('customers')->where('store_id', $storeId)
            ->whereRaw('LOWER(TRIM(customer_group)) = ?', [mb_strtolower(trim($group->name))])
            ->update(['customer_group' => null]);
        if (self::priceListsInstalled()) {
            PriceListAssignment::query()->where('store_id', $storeId)->where('customer_group', $group->name)->delete();
        }
        self::replaceInPromotions($storeId, $group->name, null);
        $group->delete();
    }

    private static function replaceInPromotions(int $storeId, string $old, ?string $new): void
    {
        if (!DB::connection('tenant')->getSchemaBuilder()->hasTable('promotions')) {
            return;
        }
        $oldKey = mb_strtolower(trim($old));
        foreach (Promotion::query()->where('store_id', $storeId)->whereNotNull('targeting')->get() as $promotion) {
            $targeting = (array) $promotion->targeting;
            $field = array_key_exists('customerGroups', $targeting) ? 'customerGroups' : (array_key_exists('customer_groups', $targeting) ? 'customer_groups' : null);
            if ($field === null || !is_array($targeting[$field]['groups'] ?? null)) {
                continue;
            }
            $changed = false;
            $groups = [];
            foreach ($targeting[$field]['groups'] as $name) {
                if (mb_strtolower(trim((string) $name)) === $oldKey) {
                    $changed = true;
                    if ($new !== null) {
                        $groups[] = $new;
                    }
                } else {
                    $groups[] = $name;
                }
            }
            if ($changed) {
                $targeting[$field]['groups'] = array_values($groups);
                $promotion->targeting = $targeting;
                $promotion->save();
            }
        }
    }

    private static function priceListsInstalled(): bool
    {
        return \App\Support\CatalogFeatures::ready();
    }
}
