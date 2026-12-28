<?php

namespace App\Services\Catalog;

use App\Models\Currency;
use App\Models\PriceListRecord;
use App\Models\Product;
use App\Support\CatalogFeatures;
use Illuminate\Support\Facades\DB;

/**
 * The price list record that replaces a product's catalog prices for this
 * request's customer group. Lists of the group come first, by priority, then
 * those of every shopper; a variant's record wins over its product's. Without
 * a record the catalog price counts.
 */
class PriceLists
{
    /**
     * @return array{price: float, salePrice: ?float, msrp: ?float, discountType: ?string, tiers: array, priceListId: int}|null
     *   amounts in the store default currency
     */
    public static function record(Product $source): ?array
    {
        $storeId = (int) $source->getAttribute('store_id');
        $listIds = self::activeLists($storeId);
        if ($listIds === []) {
            return null;
        }

        [$currencyCode, $rate, $defaultCode] = self::currency($storeId);
        $productIds = array_values(array_unique([(int) $source->getKey(), (int) $source->catalog_id]));
        $attributes = request()->attributes;
        $key = 'price_list_record_' . implode('_', [$storeId, implode('.', $listIds), $productIds[0], $currencyCode]);
        if (!$attributes->has($key)) {
            $records = PriceListRecord::query()->whereIn('price_list_id', $listIds)->whereIn('product_id', $productIds)
                ->whereIn('currency_code', [$currencyCode, $defaultCode])->get();
            $best = null;
            foreach ($listIds as $listId) {
                foreach ($productIds as $productId) {
                    foreach (array_unique([$currencyCode, $defaultCode]) as $code) {
                        $best ??= $records->first(fn ($record) => $record->price_list_id === $listId && $record->product_id === $productId && $record->currency_code === $code);
                    }
                }
            }
            $attributes->set($key, $best);
        }
        $record = $attributes->get($key);
        if (!$record) {
            return null;
        }

        // Every price is calculated in the default currency and converted at
        // the end; this brings a record in the charge currency back exactly.
        $divisor = $record->currency_code === $defaultCode ? 1.0 : $rate;
        $amount = fn ($value) => $value === null ? null : (float) $value / $divisor;

        return [
            'price'        => $amount($record->price),
            'salePrice'    => $amount($record->sale_price),
            'msrp'         => $amount($record->msrp),
            'discountType' => $record->discount_type,
            'tiers'        => array_map(fn ($tier) => $record->discount_type === 'percent' ? $tier : ['price' => $amount($tier['price'] ?? null)] + $tier, $record->bulk_pricing_tiers ?? []),
            'priceListId'  => (int) $record->price_list_id,
        ];
    }

    /** Active lists of this request's group, first to be asked first. @return int[] */
    public static function activeLists(int $storeId): array
    {
        if ($storeId < 1 || !CatalogFeatures::ready()) {
            return [];
        }
        $group = PriceContext::group();
        $attributes = request()->attributes;
        $key = "price_lists_{$storeId}_" . md5($group);
        if (!$attributes->has($key)) {
            $rows = DB::connection('tenant')->table('price_list_assignments as assignments')
                ->join('price_lists as lists', 'lists.id', '=', 'assignments.price_list_id')
                ->where('assignments.store_id', $storeId)->where('lists.is_active', 1)
                ->whereIn('assignments.customer_group', array_unique([$group, '']))
                ->get(['assignments.price_list_id', 'assignments.customer_group', 'assignments.priority']);
            $attributes->set($key, $rows->sortBy(fn ($row) => [$row->customer_group === '' ? 1 : 0, $row->priority])
                ->pluck('price_list_id')->map(fn ($id) => (int) $id)->unique()->values()->all());
        }

        return $attributes->get($key);
    }

    /** @return array{0: string, 1: float, 2: string} charge currency, its rate, default currency */
    private static function currency(int $storeId): array
    {
        $attributes = request()->attributes;
        $code = PriceContext::currency();
        $key = "price_list_currency_{$storeId}_{$code}";
        if (!$attributes->has($key)) {
            $currencies = Currency::query()->where('store_id', $storeId)->get();
            $default = $currencies->firstWhere('is_default', true);
            $defaultCode = strtoupper((string) ($default->code ?? 'USD'));
            $charge = $code ? $currencies->first(fn ($currency) => strtoupper((string) $currency->code) === $code) : null;
            $rate = (float) ($charge->exchange_rate ?? 0);
            $attributes->set($key, $charge && $code !== $defaultCode && $rate > 0 ? [$code, $rate, $defaultCode] : [$defaultCode, 1.0, $defaultCode]);
        }

        return $attributes->get($key);
    }
}
