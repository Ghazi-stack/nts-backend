<?php

namespace App\Services\Catalog;

use App\Models\Product;
use App\Models\StoreSetting;
use App\Services\StoreLocalization;
use App\Support\StoreFormat;

/**
 * Purchasability "coming soon, take pre-orders": the product is sold like an
 * available one, with its release date and message. With "remove pre-order
 * status on this date" it becomes an available product that day; without it,
 * it stays a pre-order.
 */
class PreOrders
{
    /** BigCommerce's text until the store saves its own (Settings > General > Display). */
    public const DEFAULT_MESSAGE = 'Expected release date is %%DATE%%';

    /** The status shoppers see: available, notAvailable, preOrder, or what was saved. */
    public static function status(Product $product): ?string
    {
        $status = $product->getAttribute('purchasability_status');
        if (strtolower((string) $status) !== 'preorder') {
            return $status;
        }
        $releaseDate = $product->release_date?->format('Y-m-d');
        $isReleased = $product->remove_pre_order_on_release && $releaseDate !== null
            && $releaseDate <= app(StoreLocalization::class)->today((int) $product->store_id);

        return $isReleased ? 'available' : Product::STATUS_PRE_ORDER;
    }

    public static function isPreOrder(Product $product): bool
    {
        return self::status($product) === Product::STATUS_PRE_ORDER;
    }

    public static function message(Product $product): ?string
    {
        if (!self::isPreOrder($product)) {
            return null;
        }
        $date = $product->release_date ? StoreFormat::calendarDate($product->release_date->format('Y-m-d'), (int) $product->store_id) : null;
        $message = trim((string) $product->pre_order_message);
        if ($message === '') {
            $message = self::defaultMessage((int) $product->store_id);
        }

        // A text about the date says nothing without one.
        return $date === null && str_contains($message, '%%DATE%%') ? null : str_replace('%%DATE%%', (string) $date, $message);
    }

    /** For product responses. */
    public static function fields(Product $product): array
    {
        return [
            'isPreOrder'               => self::isPreOrder($product),
            'releaseDate'              => $product->release_date?->format('Y-m-d'),
            'preOrderMessage'          => self::message($product),
        ];
    }

    private static function defaultMessage(int $storeId): string
    {
        $attributes = request()->attributes;
        $key = "pre_order_message_{$storeId}";
        if (!$attributes->has($key)) {
            $display = rescue(fn () => StoreSetting::query()->where('store_id', $storeId)->first()?->display, null, false);
            $attributes->set($key, trim((string) ($display['defaultPreOrderMessage'] ?? '')) ?: self::DEFAULT_MESSAGE);
        }

        return $attributes->get($key);
    }
}
