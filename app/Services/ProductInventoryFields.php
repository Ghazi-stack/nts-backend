<?php

namespace App\Services;

use App\Models\InventorySetting;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** The inventory fields of Products > Edit inventory, and the backorder filters of the product list. */
class ProductInventoryFields
{
    private const MAX = 2147483647;

    /** request key => column */
    private const COLUMNS = [
        'safetyStock'        => 'safety_stock',
        'backorderLimit'     => 'backorder_limit',
        'qtyBackordered'     => 'qty_backordered',
        'backorderMessageId' => 'backorder_message_id',
        'availability'       => 'inventory_available',
    ];

    public static function rules(string $prefix = ''): array
    {
        return [
            $prefix . 'safetyStock'        => 'sometimes|required|integer|min:0|max:' . self::MAX,
            // null: unlimited
            $prefix . 'backorderLimit'     => 'sometimes|nullable|integer|min:0|max:' . self::MAX,
            $prefix . 'qtyBackordered'     => 'sometimes|required|integer|min:0|max:' . self::MAX,
            // null: the store's default message
            $prefix . 'backorderMessageId' => 'sometimes|nullable|integer|min:1',
            // false: cannot be bought, whatever its stock
            $prefix . 'availability'       => 'sometimes|required|boolean',
        ];
    }

    /**
     * Columns of the fields that were sent.
     *
     * @param string $errorKey prefix of the field in validation errors
     * @throws ValidationException when the message does not exist
     */
    public static function columns(array $validated, int $storeId, string $errorKey = ''): array
    {
        if (!StockPolicy::ready()) {
            return [];
        }
        $columns = [];
        foreach (self::COLUMNS as $key => $column) {
            if (array_key_exists($key, $validated)) {
                $columns[$column] = $validated[$key] === null || $validated[$key] === '' ? null : (int) $validated[$key];
            }
        }
        $messageId = $columns['backorder_message_id'] ?? null;
        if ($messageId !== null && !in_array($messageId, self::messageIds($storeId), true)) {
            throw ValidationException::withMessages([$errorKey . 'backorderMessageId' => ['The selected backorder message does not exist.']]);
        }

        return $columns;
    }

    /** @return array<int, int> */
    public static function messageIds(int $storeId): array
    {
        $messages = InventorySetting::query()->where('store_id', $storeId)->first()?->backorder_messages ?? [];

        return array_map(fn ($message) => (int) ($message['id'] ?? 0), $messages);
    }

    /** {field}Min / {field}Max of the product list. An unlimited product is above every minimum. */
    public static function filter(Builder $query, Request $request): void
    {
        $fields = [
            'qtyBackordered'  => ['qty_backordered', null],
            'backorderLimit'  => ['backorder_limit', 'backorder_limit IS NULL'],
            'availableToSell' => [self::availableToSellSql(), 'track_inventory = 1 AND inventory_available = 1 AND backorder_limit IS NULL'],
        ];
        foreach ($fields as $key => [$expression, $unlimited]) {
            foreach (['Min' => '>=', 'Max' => '<='] as $suffix => $operator) {
                $value = $request->input($key . $suffix);
                if (!is_numeric($value) || !StockPolicy::ready()) {
                    continue;
                }
                $query->where(function ($match) use ($expression, $operator, $value, $unlimited, $key) {
                    $match->where(function ($limited) use ($expression, $operator, $value, $unlimited, $key) {
                        $limited->whereRaw("{$expression} {$operator} ?", [(int) $value]);
                        if ($key === 'availableToSell') {
                            $limited->where('track_inventory', 1);
                        }
                        if ($unlimited) {
                            $limited->whereNotNull('backorder_limit');
                        }
                    });
                    if ($operator === '>=' && $unlimited) {
                        $match->orWhereRaw("({$unlimited})");
                    }
                });
            }
        }
    }

    /** @param string $sortBy lower-case sortBy of the product list */
    public static function sort(Builder $query, string $sortBy, string $direction): bool
    {
        $expression = [
            'qtybackordered'  => 'qty_backordered',
            'backorderlimit'  => 'backorder_limit',
            'availabletosell' => self::availableToSellSql(),
        ][$sortBy] ?? null;
        if ($expression === null || !StockPolicy::ready()) {
            return false;
        }
        $direction = $direction === 'asc' ? 'asc' : 'desc';
        if (in_array($sortBy, ['backorderlimit', 'availabletosell'], true)) {
            // Unlimited sorts as the largest value.
            $query->orderByRaw("CASE WHEN backorder_limit IS NULL THEN 1 ELSE 0 END {$direction}");
        }
        $query->orderByRaw("{$expression} {$direction}");

        return true;
    }

    /** CAST: the columns are unsigned and MySQL refuses a negative result. */
    private static function availableToSellSql(): string
    {
        $cast = DB::connection('tenant')->getDriverName() === 'mysql' ? 'SIGNED' : 'INTEGER';

        return "(CASE WHEN inventory_available = 0 THEN 0 ELSE current_stock + CAST(backorder_limit AS {$cast}) - CAST(qty_backordered AS {$cast}) - CAST(safety_stock AS {$cast}) END)";
    }
}
