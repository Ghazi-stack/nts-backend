<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/**
 * Store-wide shipping settings (tenant table shipping_settings, one row per
 * store_id = stores.legacy_store_id). Holds the Out of Delivery Zone message
 * shown when no shipping is available for the customer's address, and which
 * countries the storefront shipping address dropdown lists.
 */
class ShippingSetting extends Model
{
    protected $connection = 'tenant';

    protected $table = 'shipping_settings';

    public const DEFAULT_OUT_OF_DELIVERY_ZONE_MESSAGE = "Unfortunately one or more items in your cart can't be shipped to your location. Please choose a different delivery address.";

    public const DISPLAY_ALL_COUNTRIES = 'DISPLAY_ALL_COUNTRIES';
    public const DISPLAY_ONLY_SHIPPABLE_COUNTRIES = 'DISPLAY_ONLY_SHIPPABLE_COUNTRIES';

    public const COUNTRY_LIST_STRATEGIES = [
        self::DISPLAY_ALL_COUNTRIES,
        self::DISPLAY_ONLY_SHIPPABLE_COUNTRIES,
    ];

    public const DEFAULT_COUNTRY_LIST_STRATEGY = self::DISPLAY_ALL_COUNTRIES;

    protected $fillable = ['store_id', 'out_of_delivery_zone_message', 'country_list_strategy'];

    /** The store's saved message; the default when none is saved. */
    public static function outOfDeliveryZoneMessage(int $storeId): string
    {
        if (!Schema::connection('tenant')->hasTable('shipping_settings')) {
            return self::DEFAULT_OUT_OF_DELIVERY_ZONE_MESSAGE;
        }

        $message = static::query()->where('store_id', $storeId)->value('out_of_delivery_zone_message');

        return is_string($message) && trim($message) !== '' ? $message : self::DEFAULT_OUT_OF_DELIVERY_ZONE_MESSAGE;
    }

    /** The store's saved country list strategy; the default when none is saved. */
    public static function countryListStrategy(int $storeId): string
    {
        if (!self::hasCountryListStrategy()) {
            return self::DEFAULT_COUNTRY_LIST_STRATEGY;
        }

        $strategy = static::query()->where('store_id', $storeId)->value('country_list_strategy');

        return in_array($strategy, self::COUNTRY_LIST_STRATEGIES, true) ? $strategy : self::DEFAULT_COUNTRY_LIST_STRATEGY;
    }

    /** False until the tenant migration added the column. */
    private static function hasCountryListStrategy(): bool
    {
        return Schema::connection('tenant')->hasColumn('shipping_settings', 'country_list_strategy');
    }

    /** Adds the store's default row; existing (customized) values are kept. */
    public static function ensureDefaults(int $storeId): void
    {
        if (!Schema::connection('tenant')->hasTable('shipping_settings')) {
            return;
        }

        $hasStrategy = self::hasCountryListStrategy();

        static::query()->insertOrIgnore([
            'store_id' => $storeId,
            'out_of_delivery_zone_message' => self::DEFAULT_OUT_OF_DELIVERY_ZONE_MESSAGE,
            'created_at' => now(),
            'updated_at' => now(),
        ] + ($hasStrategy ? ['country_list_strategy' => self::DEFAULT_COUNTRY_LIST_STRATEGY] : []));

        if ($hasStrategy) {
            static::query()->where('store_id', $storeId)->whereNull('country_list_strategy')
                ->update(['country_list_strategy' => self::DEFAULT_COUNTRY_LIST_STRATEGY]);
        }
    }
}
