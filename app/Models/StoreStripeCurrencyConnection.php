<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class StoreStripeCurrencyConnection extends Model
{
    protected $connection = 'tenant';

    protected $table = 'store_stripe_currency_connections';

    protected $fillable = [
        'store_id',
        'currency',
        'stripe_account_id',
        'connection_type',
        'livemode',
        'is_connected',
        'is_enabled',
        'is_configured',
        'configuration',
        'available_countries',
        'account_status',
        'credentials',
        'connected_at',
    ];

    protected $hidden = ['credentials'];

    protected $casts = [
        'livemode' => 'boolean',
        'is_connected' => 'boolean',
        'is_enabled' => 'boolean',
        'is_configured' => 'boolean',
        'configuration' => 'array',
        'available_countries' => 'array',
        'account_status' => 'array',
        'credentials' => 'encrypted:array',
        'connected_at' => 'datetime',
    ];

    public function scopeForStore(Builder $query, int $storeId): Builder
    {
        return $query->where('store_id', $storeId);
    }

    public function scopeForCurrency(Builder $query, string $currency): Builder
    {
        return $query->where('currency', strtoupper(trim($currency)));
    }
}
