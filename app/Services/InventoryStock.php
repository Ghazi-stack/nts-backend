<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Services\Catalog\SellableItems;
use App\Services\Catalog\VariantCatalog;
use Illuminate\Support\Collection;

/**
 * Moves stock for orders. Units on hand are sold first, then units on
 * backorder; when units come back, the backordered ones come back first, as
 * in BigCommerce.
 */
class InventoryStock
{
    public function __construct(private StockPolicy $policy)
    {
    }

    /**
     * Take units for an order. The product row is locked, so two concurrent
     * checkouts cannot both take the last unit.
     *
     * @return int|null units taken on backorder, null when there are not enough
     */
    public function take(Product $product, int $quantity): ?int
    {
        $linked = SellableItems::linkedStock($product);
        if ($linked === []) {
            return $this->takeOwn(SellableItems::stockSource($product), $quantity);
        }

        // Pick list products go down with the line, or nothing does.
        try {
            return $product->getConnection()->transaction(function () use ($product, $quantity, $linked) {
                $taken = $this->takeOwn(SellableItems::stockSource($product), $quantity);
                foreach ($taken === null ? [] : $linked as $picked) {
                    $taken = $this->takeOwn($picked, $quantity) === null ? null : $taken;
                }

                return $taken ?? throw new \UnderflowException();
            });
        } catch (\UnderflowException) {
            return null;
        }
    }

    private function takeOwn(Product $product, int $quantity): ?int
    {
        if (!$product->track_inventory) {
            $product->decrement('current_stock', $quantity);

            return 0;
        }

        return $product->getConnection()->transaction(function () use ($product, $quantity) {
            $locked = Product::query()->whereKey($product->id)->where('store_id', $product->store_id)->lockForUpdate()->first();
            if (!$locked) {
                return null;
            }
            $split = $this->policy->split($locked, $quantity);
            if ($split['quantityOutOfStock'] > 0) {
                return null;
            }

            $changes = ['current_stock' => (int) $locked->current_stock - $split['quantityOnHand']];
            if ($split['quantityBackordered'] > 0) {
                $changes['qty_backordered'] = (int) $locked->qty_backordered + $split['quantityBackordered'];
            }
            // Query update: no model event, so retire cached stock.
            Product::query()->whereKey($locked->id)->update($changes);
            ProductCache::bump($product->store_id);
            $this->refreshParent($locked);

            return $split['quantityBackordered'];
        });
    }

    /**
     * Put units of an order back.
     *
     * @param int $backordered how many of them were on backorder
     */
    public function giveBack(int $storeId, int $productId, int $quantity, int $backordered = 0): bool
    {
        if ($quantity <= 0) {
            return false;
        }

        $product = Product::query()->where('store_id', $storeId)->find($productId);
        if (!$product) {
            return false;
        }
        foreach (SellableItems::linkedStock($product) as $picked) {
            $this->giveBackOwn($storeId, (int) $picked->id, $quantity, 0);
        }

        return $this->giveBackOwn($storeId, (int) SellableItems::stockSource($product)->id, $quantity, $backordered);
    }

    private function giveBackOwn(int $storeId, int $productId, int $quantity, int $backordered): bool
    {
        return (new Product())->getConnection()->transaction(function () use ($storeId, $productId, $quantity, $backordered) {
            $locked = Product::query()->whereKey($productId)->where('store_id', $storeId)->lockForUpdate()->first();
            if (!$locked) {
                return false;
            }
            // Units no longer counted as backordered (the merchant lowered
            // Qty backordered once stock arrived) go back on hand.
            $fromBackorder = StockPolicy::ready() ? min($quantity, max(0, $backordered), (int) $locked->qty_backordered) : 0;
            $changes = ['current_stock' => (int) $locked->current_stock + $quantity - $fromBackorder];
            if ($fromBackorder > 0) {
                $changes['qty_backordered'] = (int) $locked->qty_backordered - $fromBackorder;
            }
            Product::query()->whereKey($locked->id)->update($changes);
            ProductCache::bump($storeId);
            $this->refreshParent($locked);

            return true;
        });
    }

    /** A product whose variants hold the stock shows their sum. */
    private function refreshParent(Product $row): void
    {
        $parent = $row->getAttribute('item_type') === Product::ITEM_TYPE_VARIANT ? Product::query()->find($row->parent_id) : null;
        if ($parent) {
            app(VariantCatalog::class)->refreshStock($parent);
        }
    }

    /** Take the units of a new order line and keep on it what was backordered. */
    public function reserveLine(Order $order, OrderItem $item, Product $product): bool
    {
        $backordered = $this->take($product, (int) $item->quantity);
        if ($backordered === null) {
            return false;
        }
        if ($backordered > 0) {
            $this->recordLine($item, $product, $backordered);
            $this->refreshOrder($order);
        }

        return true;
    }

    /**
     * Change how many units of a product a placed order holds.
     *
     * @param int $held units held before, of which $heldBackordered on backorder
     * @return int|null units on backorder after the change, null when there are not enough
     */
    public function change(Product $product, int $held, int $heldBackordered, int $wanted): ?int
    {
        if ($wanted > $held) {
            $added = $this->take($product, $wanted - $held);

            return $added === null ? null : $heldBackordered + $added;
        }
        if ($wanted < $held) {
            $returned = min($held - $wanted, $heldBackordered);
            $this->giveBack((int) $product->store_id, (int) $product->id, $held - $wanted, $returned);

            return $heldBackordered - $returned;
        }

        return $heldBackordered;
    }

    /**
     * Spread a product's backordered units over its lines: the first lines
     * get the units on hand.
     *
     * @param Collection<int, OrderItem> $items lines of one product, in order
     */
    public function recordLines(Collection $items, Product $product, int $backordered): void
    {
        if (!StockPolicy::ready()) {
            return;
        }
        foreach ($items->reverse() as $item) {
            $units = min((int) $item->quantity, $backordered);
            $backordered -= $units;
            $this->recordLine($item, $product, $units);
        }
    }

    /** Bring the order's own backorder fields in line with its items. */
    public function refreshOrder(Order $order): void
    {
        if (!StockPolicy::ready()) {
            return;
        }
        $has = OrderItem::query()->where('order_id', $order->id)->where('quantity_backordered', '>', 0)->exists();
        $values = [
            'has_backorder' => $has,
            'backorder_shipping_expectation_message' => $has ? $this->policy->shippingExpectation((int) $order->store_id) : null,
        ];
        Order::query()->whereKey($order->id)->update($values);
        foreach ($values as $key => $value) {
            $order->setAttribute($key, $value)->syncOriginalAttribute($key);
        }
    }

    private function recordLine(OrderItem $item, Product $product, int $backordered): void
    {
        $item->forceFill([
            'quantity_backordered' => $backordered,
            'backorder_message'    => $backordered > 0 ? $this->policy->message($product) : null,
        ])->save();
    }
}
