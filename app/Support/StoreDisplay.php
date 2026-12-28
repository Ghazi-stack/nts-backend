<?php

namespace App\Support;

use App\Models\StoreSetting;

/** Options of Settings > Display that change what the storefront API offers. */
class StoreDisplay
{
    /** Whether a display checkbox (e.g. enableWishlist) is on. Not saved yet means $default. */
    public static function enabled(int|string|null $storeId, string $option, bool $default = false): bool
    {
        $display = StoreSetting::where('store_id', $storeId)->first()?->display;
        $value = is_array($display) ? ($display[$option] ?? null) : null;

        return $value === null ? $default : filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }
}
