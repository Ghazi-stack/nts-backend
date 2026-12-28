<?php

namespace App\Services\Shipping;

use App\Models\LocalizationSetting;
use App\Models\Product;
use App\Support\MeasurementUnits;
use RuntimeException;

/**
 * Builds the shipping package that ShippingRateService quotes, from this
 * store's products only (never from client-supplied weights or prices).
 *
 * Weights are in the store's configured weight unit (localization
 * physical_dimensions.weight_unit), as products store them: weight_unit
 * names it (LB for lbs, as before). Carrier requests convert from it.
 *
 * Amounts are in the store's base currency (the currency of product prices
 * and of configured shipping amounts). The result keeps the existing
 * aggregate keys (total_weight, order_total, item_count, ...) and adds:
 *   - discounted_order_total: order_total minus the merchandise discount
 *     (coupon item discount + manual discount), used by methods with
 *     use_discounted_subtotal;
 *   - items: one entry per line with the product shipping rules
 *     (free_shipping, fixed_shipping_cost) that ShippingRateService applies.
 */
class ShippingPackageBuilder
{
    /**
     * @param array<int, array{product_id?: int, productId?: int, quantity: int, unit_price?: float|null}> $items
     *        unit_price (base currency) overrides the selling price
     *        (products.price), for callers whose line prices differ.
     * @param float $discount merchandise discount in base currency
     * @param bool $listPrice kept for the dashboard order paths; the
     *        checkout price is products.price as well
     *
     * @throws RuntimeException for unknown products or invalid quantities
     */
    public function build(int $storeId, array $items, float $discount = 0.0, bool $listPrice = false): array
    {
        $productIds = [];
        foreach ($items as $item) {
            if (!empty($item['custom'])) {
                continue;
            }
            $productIds[] = (int) ($item['product_id'] ?? $item['productId'] ?? 0);
        }
        $products = Product::query()
            ->where('store_id', $storeId)
            ->whereIn('id', array_unique(array_filter($productIds)))
            ->get()
            ->keyBy('id');

        // Base-currency amounts: the store default currency's precision.
        $moneyDecimals = app(\App\Services\CurrencyPrecision::class)->defaultDecimals($storeId);
        $quantities = \App\Services\ProductPricing::quantities($items);
        $lines = [];
        $weight = 0.0;
        $subtotal = 0.0;
        $count = 0;

        foreach ($items as $item) {
            if (!empty($item['custom'])) {
                // Dashboard custom product (not in the catalog), as in
                // BigCommerce: no weight, no dimensions, no product shipping
                // rules. Its price still counts in the order subtotal for
                // price-based conditions; the carrier is never sent it.
                $quantity = (int) ($item['quantity'] ?? 0);
                if ($quantity < 1) {
                    throw new RuntimeException('Invalid product allocation for shipping quote.');
                }
                $unitPrice = max(0.0, (float) ($item['unit_price'] ?? 0));
                $lines[] = [
                    'product_id'            => 0,
                    'is_custom'             => true,
                    'quantity'              => $quantity,
                    'unit_price'            => $unitPrice,
                    'line_total'            => round($unitPrice * $quantity, $moneyDecimals),
                    'weight'                => 0.0,
                    'free_shipping'         => false,
                    'fixed_shipping_cost'   => 0.0,
                    'name'                  => (string) ($item['name'] ?? ''),
                    'commodity_description' => null,
                    'country_of_origin'     => null,
                    'hs_codes'              => null,
                    'width'                 => null,
                    'height'                => null,
                    'depth'                 => null,
                ];
                $subtotal += $unitPrice * $quantity;
                $count += $quantity;
                continue;
            }
            $productId = (int) ($item['product_id'] ?? $item['productId'] ?? 0);
            $quantity = (int) ($item['quantity'] ?? 0);
            if ($productId < 1 || $quantity < 1) {
                throw new RuntimeException('Invalid product allocation for shipping quote.');
            }
            $product = $products->get($productId);
            if (!$product) {
                throw new RuntimeException('A checkout product is unavailable for shipping quote.');
            }

            $unitPrice = isset($item['unit_price']) && is_numeric($item['unit_price'])
                ? (float) $item['unit_price']
                : self::catalogPrice($product, $quantities[$productId] ?? $quantity);
            $unitWeight = self::unitWeight($product);
            $unitDimensions = self::unitDimensions($product);
            $fixed = (float) ($product->getAttribute('fixed_shipping_cost') ?? 0);

            $lines[] = [
                'product_id'          => $productId,
                'quantity'            => $quantity,
                'unit_price'          => $unitPrice,
                'line_total'          => round($unitPrice * $quantity, $moneyDecimals),
                'weight'              => round($unitWeight * $quantity, 4),
                'free_shipping'       => (bool) $product->getAttribute('free_shipping'),
                'fixed_shipping_cost' => $fixed > 0 ? round($fixed, $moneyDecimals) : 0.0,
                // Customs data for international carrier rates, as saved on
                // the product (never defaulted here).
                'name'                  => (string) ($product->getAttribute('name') ?? ''),
                'commodity_description' => $product->getAttribute('commodity_description'),
                'country_of_origin'     => $product->getAttribute('country_of_origin'),
                'hs_codes'              => $product->getAttribute('hs_codes'),
                // One unit's dimensions (dimensions JSON), in the store's
                // length unit; null when not saved.
                'width'                 => $unitDimensions['width'],
                'height'                => $unitDimensions['height'],
                'depth'                 => $unitDimensions['depth'],
            ];
            $weight += $unitWeight * $quantity;
            $subtotal += $unitPrice * $quantity;
            $count += $quantity;
        }

        $subtotal = round($subtotal, $moneyDecimals);

        return [
            'total_weight'           => round($weight, 2),
            'weight_unit'            => self::storeWeightUnit($storeId),
            'order_total'            => $subtotal,
            'item_count'             => $count,
            'package_value'          => $subtotal,
            'discounted_order_total' => round(max(0.0, $subtotal - max(0.0, $discount)), $moneyDecimals),
            'items'                  => $lines,
        ];
    }

    /**
     * Dashboard order lines (get-shipping-rates, order-calculate,
     * existing-customer, new-customer) as build() items: product_id and
     * quantity, plus the optional staff-set selling price `price` (in the
     * charge currency, $chargeRate units per store default currency unit)
     * as unit_price in the store default currency. A line without `price`
     * keeps the catalog price. The price only moves price-based shipping
     * conditions (order-total ranges, free-shipping minimums) and the
     * declared value; weight, dimensions, fixed shipping costs and free
     * shipping always come from the product record.
     *
     * @return array<int, array{product_id: int, quantity: int, unit_price?: float}>
     */
    public static function dashboardLines(array $products, float $chargeRate): array
    {
        $lines = [];
        foreach (array_values($products) as $product) {
            $line = [
                'product_id' => (int) ($product['product_id'] ?? $product['productId'] ?? 0),
                'quantity'   => (int) ($product['quantity'] ?? 0),
            ];
            // Custom product line: no catalog product, its own name and price.
            if (filter_var($product['custom'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                $line = ['custom' => true, 'name' => (string) ($product['name'] ?? ''), 'quantity' => $line['quantity']];
            }
            $price = $product['price'] ?? null;
            if ($price !== null && $price !== '' && is_numeric($price)) {
                $line['unit_price'] = max(0.0, (float) $price) / ($chargeRate > 0 ? $chargeRate : 1.0);
            }
            $lines[] = $line;
        }

        return $lines;
    }

    /**
     * Base-currency item discount of an enabled coupon of this store for
     * these items, for shipping estimates (rates, saved cart rate). Never
     * the coupon's shipping discount. 0 for a missing, unknown, disabled or
     * invalid coupon; order placement re-quotes with the order's own
     * validated coupon.
     */
    public function estimateCouponItemDiscount(int $storeId, mixed $couponCode, array $items, ?object $user = null): float
    {
        if (!is_string($couponCode) || trim($couponCode) === '' || $items === []) {
            return 0.0;
        }

        $coupon = \App\Models\CouponCode::query()
            ->where('store_id', $storeId)
            ->where('couponCode', trim($couponCode))
            ->where('enabled', true)
            ->first();
        if (!$coupon) {
            return 0.0;
        }

        $products = Product::query()
            ->where('store_id', $storeId)
            ->whereIn('id', array_map(fn ($item) => (int) ($item['product_id'] ?? $item['productId'] ?? 0), $items))
            ->get()
            ->keyBy('id');
        $quantities = \App\Services\ProductPricing::quantities($items);
        $lines = [];
        foreach ($items as $item) {
            $product = $products->get((int) ($item['product_id'] ?? $item['productId'] ?? 0));
            if ($product && (int) ($item['quantity'] ?? 0) > 0) {
                $lines[] = ['product_id' => $product->id, 'quantity' => (int) $item['quantity'], 'price' => self::catalogPrice($product, $quantities[(int) $product->id] ?? (int) $item['quantity'])];
            }
        }

        $result = app(\App\Services\CouponDiscountCalculator::class)->calculate($coupon, $lines, [
            'shippingCost' => 0.0,
            'exchangeRate' => 1.0,
            'userId'       => $user->id ?? null,
            'email'        => $user->email ?? null,
        ]);

        return $result['valid'] ? (float) $result['itemDiscount'] : 0.0;
    }

    /**
     * Manual discount (base currency) of the signed-in customer's active
     * draft order: the only trusted manual discount, the same one order
     * placement applies. 0 without an active, valid draft of this user and
     * store. Guests never have a draft.
     */
    public function activeDraftManualDiscount(int $storeId, ?object $user): float
    {
        $token = $this->currentQuoteToken($storeId, $user, null);
        if (!$user || !$token) {
            return 0.0;
        }

        try {
            $payload = app(\App\Services\DraftQuoteService::class)->decode($token);
        } catch (\Throwable) {
            return 0.0;
        }

        $orderId = (int) ($payload['order_id'] ?? 0);
        if ((int) ($payload['store_id'] ?? 0) !== $storeId || (int) ($payload['user_id'] ?? 0) !== (int) $user->id || $orderId < 1) {
            return 0.0;
        }

        $draft = \App\Models\Order::query()
            ->where('id', $orderId)
            ->where('store_id', $storeId)
            ->where('user_id', $user->id)
            ->where('is_draft', 1)
            ->first();

        return $draft ? max(0.0, (float) ($draft->manual_discount ?? 0)) : 0.0;
    }

    /** Current draft quote token of this identity (null: normal cart). */
    public function currentQuoteToken(int $storeId, ?object $user, ?string $sessionId): ?string
    {
        $token = app(\App\Services\CartContextService::class)->getCurrentQuoteToken($storeId, $user, $user ? null : $sessionId);

        return is_string($token) && $token !== '' ? $token : null;
    }

    /**
     * Limit a Cart query to the identity's current cart: the active draft's
     * rows, else the normal cart (same rule as the Cart API), so estimates
     * never mix a draft quote with the normal cart.
     */
    public function applyCurrentCartContext($query, ?string $quoteToken)
    {
        if ($quoteToken) {
            return $query->where('quote_token', $quoteToken)->where('isdraftcart', 1);
        }

        return $query
            ->where(fn ($q) => $q->whereNull('quote_token')->orWhere('quote_token', ''))
            ->where(fn ($q) => $q->where('isdraftcart', 0)->orWhereNull('isdraftcart'));
    }

    /**
     * Selling unit price (base currency) used by every checkout path: the
     * price, a real sale price and the bulk pricing tier of $quantity
     * (ProductPricing). msrp and cost_price are never the selling price, and
     * a blank sale price stored as 0.00 is no sale.
     */
    public static function catalogPrice(Product $product, int $quantity = 1): float
    {
        return \App\Services\ProductPricing::unitPrice($product, $quantity);
    }

    /** products.weight, else dimensions.weight (existing checkout rule). */
    /**
     * The package label (LB, KG, OZ, G, TONNES) of the store's configured
     * weight unit: the unit products.weight and dimensions.weight are
     * entered in.
     */
    public static function storeWeightUnit(?int $storeId): string
    {
        // The request's cached store settings (StoreLocalization): the same
        // values as LocalizationSetting::forStore(), read once per request.
        $unit = app(\App\Services\StoreLocalization::class)->settings($storeId)['physical_dimensions']['weight_unit'] ?? null;

        return MeasurementUnits::weightLabel($unit)
            ?? MeasurementUnits::weightLabel(LocalizationSetting::fallbackSettings()['physical_dimensions']['weight_unit']);
    }

    /**
     * One unit's shipping weight, in the store's weight unit: the weight in
     * the product's dimensions JSON (what the dashboard and the importer
     * save), else the top-level products.weight (legacy rows).
     */
    public static function unitWeight(Product $product): float
    {
        $dimensions = self::dimensionsOf($product);
        if (isset($dimensions['weight']) && is_numeric($dimensions['weight']) && (float) $dimensions['weight'] > 0) {
            return (float) $dimensions['weight'];
        }

        return max(0.0, (float) ($product->getAttribute('weight') ?? 0));
    }

    /**
     * One unit's width, height and depth from the product's dimensions JSON,
     * in the store's length unit. A missing, non-numeric or non-positive
     * value is null (never invented).
     *
     * @return array{width: float|null, height: float|null, depth: float|null}
     */
    public static function unitDimensions(Product $product): array
    {
        $dimensions = self::dimensionsOf($product);
        $result = [];
        foreach (['width', 'height', 'depth'] as $side) {
            $value = $dimensions[$side] ?? null;
            $result[$side] = is_numeric($value) && (float) $value > 0 ? (float) $value : null;
        }

        return $result;
    }

    /** The product's dimensions JSON as an array. */
    private static function dimensionsOf(Product $product): array
    {
        $dimensions = $product->dimensions;
        if (is_string($dimensions)) {
            $dimensions = json_decode($dimensions, true);
        }

        return is_array($dimensions) ? $dimensions : [];
    }
}
