<?php

namespace App\Support;

use App\Models\OrderItem;
use Illuminate\Support\Facades\Storage;

/** The options and pre-order details of an order line, as they were when it was ordered. */
final class OrderItemChoices
{
    /** Columns of the fields below, for order item queries that select their columns. */
    public static function columns(): array
    {
        return CatalogFeatures::ready() ? ['options', 'is_pre_order', 'release_date', 'pre_order_message'] : [];
    }

    public static function line(OrderItem $item): array
    {
        return [
            'productOptions'  => self::choices($item->options ?? []),
            'isPreOrder'      => (bool) $item->is_pre_order,
            'releaseDate'     => $item->release_date?->format('Y-m-d'),
            'preOrderMessage' => $item->pre_order_message,
        ];
    }

    /** Uploaded files are private: each gets a link that works for an hour. */
    public static function choices(array $choices): array
    {
        return array_values(array_map(function (array $choice) {
            $path = $choice['filePath'] ?? null;
            unset($choice['filePath']);

            return $choice + ($path ? ['fileUrl' => rescue(fn () => Storage::disk('s3')->temporaryUrl($path, now()->addHour()), null, false)] : []);
        }, $choices));
    }
}
