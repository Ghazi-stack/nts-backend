<?php

namespace App\Services;

use App\Models\Product;
use App\Services\Catalog\CustomerGroupDiscounts;
use App\Services\Catalog\ModifierPricing;
use App\Services\Catalog\PriceLists;
use App\Services\Catalog\SellableItems;

/**
 * The unit price a shopper pays for a product, in the store default currency,
 * in BigCommerce's order:
 *
 *   1. products.price (a variant's own price, or its product's)
 *   2. the sale price, when it is set and below the price
 *   3. the customer's price list replaces both, and the bulk pricing
 *   4. chosen modifiers are added
 *   5. the bulk pricing tier of the quantity: percent and amount off come off
 *      the price of step 4, a fixed price replaces it
 *
 * A blank sale price is stored as NULL or 0.00: both mean "no sale", never a
 * free product. msrp and cost_price are never the selling price.
 */
class ProductPricing
{
    /** Columns a query must select for the price to be right. */
    public const COLUMNS = ['id', 'store_id', 'item_type', 'parent_id', 'price', 'sale_price', 'discount_type', 'bulk_pricing_tiers'];

    /** Set on a draft quote's product: its price is final, no sale or list applies. */
    public const QUOTED = 'is_quoted_price';

    /** The price before bulk pricing: the sale price when on sale, else the price. */
    public static function basePrice(Product $product): float
    {
        $prices = self::prices($product);

        return $prices['salePrice'] ?? $prices['price'];
    }

    public static function isOnSale(Product $product): bool
    {
        return self::prices($product)['salePrice'] !== null;
    }

    /** @param int $quantity all units of the product in the cart, not only those of one address */
    public static function unitPrice(Product $product, int $quantity = 1): float
    {
        $prices = self::prices($product);
        $unitPrice = $prices['salePrice'] ?? $prices['price'];
        foreach (self::tiersOf($prices) as $tier) {
            if ($quantity < $tier['minQuantity']) {
                break;
            }
            $unitPrice = $tier['unitPrice'];
        }

        return $unitPrice;
    }

    /**
     * The usable bulk pricing tiers, lowest quantity first. The saved shape is
     * [{minQty, price, unitPrice}]; the saved unitPrice is only the dashboard's
     * preview, so it is calculated again from the current price.
     *
     * @return array<int, array{minQuantity: int, maxQuantity: ?int, discountType: string, discountValue: float, unitPrice: float}>
     */
    public static function tiers(Product $product): array
    {
        return self::tiersOf(self::prices($product));
    }

    /**
     * Units per product over all the lines of a cart or order: bulk pricing
     * counts them together when they go to several addresses, and counts a
     * product's variants together.
     *
     * @return array<int, int> each line's product id => units
     */
    public static function quantities(iterable $lines): array
    {
        $quantities = [];
        foreach ($lines as $line) {
            $productId = (int) (data_get($line, 'product_id') ?? data_get($line, 'productId') ?? 0);
            $quantities[$productId] = ($quantities[$productId] ?? 0) + (int) (data_get($line, 'quantity') ?? 0);
        }

        $roots = SellableItems::roots(array_keys($quantities));
        $perProduct = [];
        foreach ($quantities as $productId => $quantity) {
            $root = $roots[$productId] ?? $productId;
            $perProduct[$root] = ($perProduct[$root] ?? 0) + $quantity;
        }

        return array_combine(
            array_keys($quantities),
            array_map(fn ($productId) => $perProduct[$roots[$productId] ?? $productId], array_keys($quantities))
        );
    }

    /** Prices for API responses (camelCase), in the store default currency. */
    public static function fields(Product $product): array
    {
        $prices = self::prices($product);

        return [
            'calculatedPrice' => $prices['salePrice'] ?? $prices['price'],
            'isOnSale'        => $prices['salePrice'] !== null,
            'wasPrice'        => $prices['salePrice'] !== null ? $prices['price'] : null,
            'priceTiers'      => self::tiersOf($prices),
            // Set when the shopper's price list decides the price.
            'priceListId'     => $prices['priceListId'],
            // Per unit, before modifiers: what the shopper's customer group
            // discount took off (null: none).
            'customerGroupDiscount' => $prices['groupDiscount'],
        ];
    }

    /** @return array{price: float, salePrice: ?float, discountType: string, tiers: array, priceListId: ?int} */
    private static function prices(Product $product): array
    {
        $isQuoted = (bool) $product->getAttribute(self::QUOTED);
        $source = $isQuoted ? $product : SellableItems::source($product);
        $record = $isQuoted ? null : PriceLists::record($source);

        $price = $record['price'] ?? (float) ($source->getAttribute('price') ?? 0);
        $salePrice = (float) ($record ? $record['salePrice'] : ($isQuoted ? 0 : $source->getAttribute('sale_price')));
        $tiers = $record ? $record['tiers'] : ($isQuoted ? [] : $source->getAttribute('bulk_pricing_tiers'));
        if (is_string($tiers)) {
            $tiers = json_decode($tiers, true);
        }
        $isOnSale = $salePrice > 0 && $salePrice < $price;

        // The shopper's customer group discount (BigCommerce: after the sale
        // price, before bulk pricing and modifiers; a price list replaces it).
        $groupDiscount = null;
        if (!$isQuoted && !$record) {
            $storeId = (int) $source->getAttribute('store_id');
            if (CustomerGroupDiscounts::hasRules($storeId)) {
                $before = $isOnSale ? $salePrice : $price;
                $after = CustomerGroupDiscounts::apply($storeId, (int) $source->catalog_id, $before);
                if (abs($after - $before) > 0.0000001) {
                    $groupDiscount = round($before - $after, 6);
                    if ($isOnSale && $after < $price) {
                        $salePrice = $after;
                    } else {
                        // A group's fixed price at or above the price is the price.
                        $price = $after;
                        $isOnSale = false;
                    }
                }
            }
        }

        if ($source !== $product) {
            $selections = $product->configuration?->selections;
            $price = ModifierPricing::price($price, $selections);
            $salePrice = ModifierPricing::price($salePrice, $selections);
        }

        return [
            'price'        => $price,
            'salePrice'    => $isOnSale ? $salePrice : null,
            'discountType' => strtolower(trim((string) ($record ? $record['discountType'] : $source->getAttribute('discount_type')))),
            'tiers'        => is_array($tiers) ? $tiers : [],
            'priceListId'  => $record['priceListId'] ?? null,
            'groupDiscount' => $groupDiscount,
        ];
    }

    private static function tiersOf(array $prices): array
    {
        $discountType = $prices['discountType'];
        if (!in_array($discountType, ['percent', 'fixed', 'off-unit'], true)) {
            return [];
        }

        $basePrice = $prices['salePrice'] ?? $prices['price'];
        $tiers = [];
        foreach ($prices['tiers'] as $row) {
            $minQuantity = is_array($row) ? ($row['minQty'] ?? null) : null;
            $discount = is_array($row) ? ($row['price'] ?? null) : null;
            // An unfinished row (blank or zero amount) is not a tier.
            if (!is_numeric($minQuantity) || (int) $minQuantity < 1 || !is_numeric($discount) || (float) $discount <= 0) {
                continue;
            }
            $discount = (float) $discount;
            $tiers[(int) $minQuantity] = [
                'minQuantity'   => (int) $minQuantity,
                'maxQuantity'   => null,
                'discountType'  => $discountType,
                'discountValue' => $discount,
                'unitPrice'     => round(max(0.0, match ($discountType) {
                    'percent'  => $basePrice * (1 - min($discount, 100.0) / 100),
                    'fixed'    => $discount,
                    'off-unit' => $basePrice - $discount,
                }), 6),
            ];
        }
        ksort($tiers);
        $tiers = array_values($tiers);
        foreach ($tiers as $index => $tier) {
            if (isset($tiers[$index + 1])) {
                $tiers[$index]['maxQuantity'] = $tiers[$index + 1]['minQuantity'] - 1;
            }
        }

        return $tiers;
    }
}
