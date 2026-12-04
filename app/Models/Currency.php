<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class Currency extends Model
{
    protected static function booted(): void
    {
        // decimal_places drives money formatting; drop cached precision.
        static::saved(fn () => \App\Casts\MoneyDecimal::flushCache());
        static::deleted(fn () => \App\Casts\MoneyDecimal::flushCache());
    }

    use HasFactory;

    // Aapke Category model jaisa tenant connection
    protected $connection = 'tenant';

    protected $fillable = [
        'store_id',
        'code',
        'name',
        'symbol',
        'symbol_location',
        'decimal_token',
        'thousands_token',
        'decimal_places',
        'exchange_rate',
        'rate_source',
        'rate_updated_at',
        'rate_last_attempt_at',
        'rate_last_error',
        'is_default',
        'is_transactional',
        'auto_update',
        'default_for_countries',
        'enabled',
    ];

    protected $casts = [
        'default_for_countries' => 'array',
        'is_default'            => 'boolean',
        'is_transactional'      => 'boolean',
        'auto_update'           => 'boolean',
        'enabled'               => 'boolean',
        'exchange_rate'         => 'decimal:6',
        'rate_updated_at'       => 'datetime',
        'rate_last_attempt_at'  => 'datetime',
    ];

    public const RATE_SOURCE_MANUAL   = 'manual';
    public const RATE_SOURCE_PROVIDER = 'frankfurter';

    /** Display-only (BigCommerce "active") currency: shown, but charged in the default. */
    public function isDisplayOnly(): bool
    {
        return !$this->is_default && !$this->is_transactional;
    }

    /** BigCommerce: dynamic (auto-updated) rates apply to display-only currencies only. */
    public function usesDynamicRate(): bool
    {
        return $this->isDisplayOnly() && (bool) $this->auto_update;
    }

    public function store()
    {
        return $this->belongsTo(Store::class);
    }

    public static function getDefaultForStore($storeId)
    {
        return self::where('store_id', $storeId)
            ->where('is_default', true)
            ->first();
    }
}
