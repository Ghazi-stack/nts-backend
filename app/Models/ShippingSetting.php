<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/**
 * Store-wide shipping settings (tenant table shipping_settings, one row per
 * store_id = stores.legacy_store_id). Holds the Out of Delivery Zone message
 * shown when no shipping is available for the customer's address.
 */
class ShippingSetting extends Model
{
    protected $connection = 'tenant';

    protected $table = 'shipping_settings';

    public const DEFAULT_OUT_OF_DELIVERY_ZONE_MESSAGE = "Unfortunately one or more items in your cart can't be shipped to your location. Please choose a different delivery address.";

    protected $fillable = ['store_id', 'out_of_delivery_zone_message'];

    /** The store's saved message; the default when none is saved. */
    public static function outOfDeliveryZoneMessage(int $storeId): string
    {
        if (!Schema::connection('tenant')->hasTable('shipping_settings')) {
            return self::DEFAULT_OUT_OF_DELIVERY_ZONE_MESSAGE;
        }

        $message = static::query()->where('store_id', $storeId)->value('out_of_delivery_zone_message');

        return is_string($message) && trim($message) !== '' ? $message : self::DEFAULT_OUT_OF_DELIVERY_ZONE_MESSAGE;
    }

    /** Adds the store's default row; an existing (customized) message is kept. */
    public static function ensureDefaults(int $storeId): void
    {
        if (!Schema::connection('tenant')->hasTable('shipping_settings')) {
            return;
        }

        static::query()->insertOrIgnore([
            'store_id' => $storeId,
            'out_of_delivery_zone_message' => self::DEFAULT_OUT_OF_DELIVERY_ZONE_MESSAGE,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
