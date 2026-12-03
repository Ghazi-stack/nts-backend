<?php

namespace App\Models\Concerns;

use App\Services\ProductCache;
use Illuminate\Database\Eloquent\Model;

/**
 * ECOMAPI-40: retire the store's cached product reads whenever a product
 * (or its images/reviews) is created, updated or deleted through Eloquent.
 */
trait BumpsProductCache
{
    public static function bootBumpsProductCache(): void
    {
        $bump = static fn (Model $model) => ProductCache::bump($model->getAttribute('store_id'));

        static::saved($bump);
        // increment()/decrement() fire "updated" but not "saved".
        static::updated($bump);
        static::deleted($bump);
    }
}
