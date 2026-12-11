<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** The home page carousel's settings of one store (carousel_settings). */
class CarouselSetting extends Model
{
    /** Slide interval (seconds) of a store that never saved one. */
    public const DEFAULT_SWAP_INTERVAL = 5;

    protected $connection = 'tenant';

    protected $fillable = ['store_id', 'swap_interval'];

    protected $casts = ['swap_interval' => 'integer'];

    /** The store's saved slide interval, else the default. */
    public static function swapIntervalFor(int $storeId): int
    {
        $saved = static::query()->where('store_id', $storeId)->value('swap_interval');

        return $saved !== null ? (int) $saved : self::DEFAULT_SWAP_INTERVAL;
    }
}
