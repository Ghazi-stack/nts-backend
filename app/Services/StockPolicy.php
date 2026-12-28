<?php

namespace App\Services;

use App\Models\InventorySetting;
use App\Models\Product;
use App\Services\Catalog\SellableItems;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * How many units of a product can be sold, as in BigCommerce:
 *
 *   available to sell = on hand + backorder limit - qty backordered - safety stock
 *
 * On hand is products.current_stock. A backorder limit of null is unlimited, 0
 * turns backorders off. Only physical products with tracked inventory can be
 * backordered; products without tracking are always sold.
 */
class StockPolicy
{
    /** BigCommerce's texts until the store saves its own. */
    public const DEFAULT_AVAILABILITY_PROMPT = 'More available for backorder';
    public const DEFAULT_SHIPPING_EXPECTATION = "We ship available items right away, and backordered items as soon as they're in stock";

    public const PRODUCT_COLUMNS = ['safety_stock', 'backorder_limit', 'qty_backordered', 'backorder_message_id', 'inventory_available'];

    /** Tenant databases whose backorder columns were seen (per process). */
    private static array $ready = [];

    /** Whether this tenant database has the backorder columns (migration 2026_12_24_000001). */
    public static function ready(): bool
    {
        $database = (string) config('database.connections.tenant.database');
        if ($database !== ':memory:' && !empty(self::$ready[$database])) {
            return true;
        }
        try {
            $schema = Schema::connection('tenant');
            $exists = $schema->hasColumn('products', 'backorder_limit')
                && $schema->hasColumn('order_items', 'quantity_backordered')
                && $schema->hasColumn('orders', 'has_backorder');
        } catch (\Throwable) {
            return false;
        }
        if ($exists) {
            self::$ready[$database] = true;
        }

        return $exists;
    }

    /** The backorder columns, for product queries that select their columns. */
    public static function productColumns(): array
    {
        return self::ready() ? self::PRODUCT_COLUMNS : [];
    }

    /** The same for order item queries. */
    public static function orderItemColumns(): array
    {
        return self::ready() ? ['quantity_backordered', 'backorder_message'] : [];
    }

    /**
     * @return array{isTracked: bool, availableOnHand: int, availableForBackorder: ?int, unlimitedBackorder: bool, availableToSell: ?int}
     *   null: no limit
     */
    public function levels(Product $product): array
    {
        // A variant or configured item may share its product's stock.
        $product = SellableItems::stockSource($product);
        $onHand = (int) $product->current_stock;
        if (!$product->track_inventory) {
            return [
                'isTracked' => false, 'availableOnHand' => max(0, $onHand), 'availableForBackorder' => 0,
                'unlimitedBackorder' => false, 'availableToSell' => null,
            ];
        }

        // A product read without the columns cannot be backordered.
        $attributes = $product->getAttributes();
        // Edit inventory > Availability off: not sold, whatever its stock.
        if (!($attributes['inventory_available'] ?? true)) {
            return [
                'isTracked' => true, 'availableOnHand' => 0, 'availableForBackorder' => 0,
                'unlimitedBackorder' => false, 'availableToSell' => 0,
            ];
        }
        $limit = array_key_exists('backorder_limit', $attributes) ? $attributes['backorder_limit'] : 0;
        if (strtolower((string) $product->product_type) === 'digital') {
            $limit = 0;
        }
        $sellableOnHand = $onHand - (int) ($attributes['safety_stock'] ?? 0);
        if ($limit === null) {
            return [
                'isTracked' => true, 'availableOnHand' => max(0, $sellableOnHand), 'availableForBackorder' => null,
                'unlimitedBackorder' => true, 'availableToSell' => null,
            ];
        }

        $total = max(0, $sellableOnHand + (int) $limit - (int) ($attributes['qty_backordered'] ?? 0));
        $available = min(max(0, $sellableOnHand), $total);

        return [
            'isTracked' => true, 'availableOnHand' => $available, 'availableForBackorder' => $total - $available,
            'unlimitedBackorder' => false, 'availableToSell' => $total,
        ];
    }

    /**
     * Units ready to ship, on backorder, and beyond what can be sold.
     *
     * @param int $taken units of the product used by earlier lines
     * @return array{quantityOnHand: int, quantityBackordered: int, quantityOutOfStock: int}
     */
    public function split(Product $product, int $quantity, int $taken = 0): array
    {
        $levels = $this->levels($product);
        if (!$levels['isTracked'] || $product->isCustomItem()) {
            return ['quantityOnHand' => $quantity, 'quantityBackordered' => 0, 'quantityOutOfStock' => 0];
        }

        $portion = function (int $units) use ($levels): array {
            $onHand = min($units, $levels['availableOnHand']);
            $backordered = $levels['unlimitedBackorder']
                ? $units - $onHand
                : min($units - $onHand, $levels['availableForBackorder']);

            return [$onHand, $backordered, $units - $onHand - $backordered];
        };
        $before = $portion($taken);
        $after = $portion($taken + $quantity);

        return [
            'quantityOnHand'      => $after[0] - $before[0],
            'quantityBackordered' => $after[1] - $before[1],
            'quantityOutOfStock'  => $after[2] - $before[2],
        ];
    }

    /** BigCommerce's stockPosition of a cart or order line. */
    public function position(Product $product, int $quantity, int $taken = 0): array
    {
        $split = $this->split($product, $quantity, $taken);

        return $split + ['backorderMessage' => $split['quantityBackordered'] > 0 ? $this->message($product) : null];
    }

    /**
     * The position of each line. Lines of the same product share its stock in
     * order: with several addresses, the first gets the units on hand.
     *
     * @param iterable<array{productId: int, quantity: int}> $lines
     * @param Collection<int, Product> $catalog products keyed by id
     * @return array<int, array>
     */
    public function positions(iterable $lines, Collection $catalog): array
    {
        $taken = [];
        $positions = [];
        foreach ($lines as $line) {
            $productId = (int) $line['productId'];
            $quantity = (int) $line['quantity'];
            $product = $catalog->get($productId);
            if (!$product) {
                continue;
            }
            $positions[] = ['productId' => $productId, 'quantity' => $quantity]
                + $this->position($product, $quantity, $taken[$stockId = (int) SellableItems::stockSource($product)->id] ?? 0);
            $taken[$stockId] = ($taken[$stockId] ?? 0) + $quantity;
        }

        return $positions;
    }

    public function canSell(Product $product, int $quantity): bool
    {
        return $this->split($product, $quantity)['quantityOutOfStock'] === 0;
    }

    /** More than the stock on hand can be ordered now. */
    public function canBackorder(Product $product): bool
    {
        $levels = $this->levels($product);

        return $levels['unlimitedBackorder'] || (int) $levels['availableForBackorder'] > 0;
    }

    /** The product's backorder message for shoppers: its own, or the store's default. */
    public function message(Product $product): ?string
    {
        $messages = collect($this->settings((int) ($product->store_id ?: current_store_id()))?->backorder_messages ?? []);
        $assigned = $product->getAttributes()['backorder_message_id'] ?? null;
        $message = ($assigned ? $messages->first(fn ($row) => (int) ($row['id'] ?? 0) === (int) $assigned) : null)
            ?? $messages->first(fn ($row) => !empty($row['isDefault']));
        $text = trim((string) ($message['message'] ?? ''));

        return $text === '' ? null : $text;
    }

    /** Shown when something in the cart or order is on backorder; null while the setting is off. */
    public function shippingExpectation(int $storeId): ?string
    {
        $setting = $this->settings($storeId);

        return $setting?->show_shipping_expectation
            ? ($setting->shipping_expectation_message ?: self::DEFAULT_SHIPPING_EXPECTATION)
            : null;
    }

    /** Read once per request and store, so lists run one query. */
    public function settings(int $storeId): ?InventorySetting
    {
        if ($storeId <= 0) {
            return null;
        }
        $attributes = request()->attributes;
        $key = "inventory_setting_store_{$storeId}";
        if (!$attributes->has($key)) {
            try {
                $attributes->set($key, InventorySetting::query()->where('store_id', $storeId)->first());
            } catch (\Illuminate\Database\QueryException) {
                $attributes->set($key, null); // no inventory settings in this database
            }
        }

        return $attributes->get($key);
    }

    /** Stock fields of a product response (storefront and dashboard). */
    public function productFields(Product $product): array
    {
        $levels = $this->levels($product);
        $canBackorder = $this->canBackorder($product);

        return [
            // More than the stock on hand can be ordered.
            'canBackorder'          => $canBackorder,
            // null: not limited (inventory not tracked, or unlimited backorders).
            'availableToSell'       => $levels['availableToSell'],
            'availableOnHand'       => $levels['availableOnHand'],
            'availableForBackorder' => $levels['availableForBackorder'],
            'unlimitedBackorder'    => $levels['unlimitedBackorder'],
            'backorderMessage'      => $canBackorder ? $this->message($product) : null,
        ];
    }

    /** The merchant's inventory fields, for the dashboard only. */
    public function merchantFields(Product $product): array
    {
        $attributes = $product->getAttributes();

        return [
            'safetyStock'        => (int) ($attributes['safety_stock'] ?? 0),
            // null: unlimited
            'backorderLimit'     => array_key_exists('backorder_limit', $attributes)
                ? ($attributes['backorder_limit'] === null ? null : (int) $attributes['backorder_limit'])
                : 0,
            'qtyBackordered'     => (int) ($attributes['qty_backordered'] ?? 0),
            // null: the default message
            'backorderMessageId' => isset($attributes['backorder_message_id']) ? (int) $attributes['backorder_message_id'] : null,
            'availability'       => (bool) ($attributes['inventory_available'] ?? true),
        ];
    }

    /**
     * The lines asking for more than the stock on hand, quantities of the same
     * product added together. isBlocking: the order would be refused.
     *
     * @param array<int, array{productId: int, quantity: int}> $lines
     * @param Collection<int, Product> $catalog products keyed by id
     */
    public function warnings(int $storeId, array $lines, Collection $catalog): array
    {
        $requested = [];
        $products = [];
        foreach ($lines as $line) {
            $product = $catalog->get((int) $line['productId']);
            if (!$product || $product->isCustomItem()) {
                continue;
            }
            // Lines sharing one stock are added together.
            $stockId = (int) SellableItems::stockSource($product)->id;
            $products[$stockId] ??= $product;
            $requested[$stockId] = ($requested[$stockId] ?? 0) + (int) $line['quantity'];
        }

        $warnings = [];
        foreach ($requested as $stockId => $quantity) {
            $product = $products[$stockId];
            $levels = $this->levels($product);
            $available = $levels['availableOnHand'];
            if ($quantity <= $available) {
                continue;
            }
            $split = $this->split($product, $quantity);
            $blocking = $split['quantityOutOfStock'] > 0;
            $backordered = $blocking ? 0 : $split['quantityBackordered'];

            $warnings[] = [
                'productId'                    => (int) $product->id,
                'sku'                          => $product->sku,
                'name'                         => $product->name,
                'requestedQuantity'            => $quantity,
                'availableQuantity'            => $available,
                'backorderQuantity'            => $backordered,
                // null: unlimited
                'availableQuantityForBackorder' => $levels['availableForBackorder'],
                'isBlocking'                   => $blocking,
                'message'                      => $backordered > 0
                    ? "Only {$available} of {$product->name} in stock; {$backordered} will be backordered."
                    : ($blocking && $levels['availableForBackorder'] > 0
                        ? "Only {$available} of {$product->name} in stock and {$levels['availableForBackorder']} available for backorder."
                        : "Only {$available} of {$product->name} in stock."),
            ];
        }

        return $warnings;
    }
}
