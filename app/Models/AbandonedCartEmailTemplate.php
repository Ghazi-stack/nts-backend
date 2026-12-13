<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** One abandoned cart saver email ("Send in" delay, coupon, phrases, HTML). */
class AbandonedCartEmailTemplate extends Model
{
    public const UNIT_HOUR = 'hour';
    public const UNIT_DAY = 'day';

    protected $connection = 'tenant';

    protected $fillable = [
        'store_id',
        'send_in_value',
        'send_in_unit',
        'coupon_code_id',
        'enabled',
        'subject',
        'body_html',
        'updated_by',
    ];

    protected $casts = [
        'send_in_value'  => 'integer',
        'coupon_code_id' => 'integer',
        'enabled'        => 'boolean',
    ];

    public function phrases()
    {
        return $this->hasMany(AbandonedCartEmailPhrase::class, 'template_id');
    }

    public function coupon()
    {
        return $this->belongsTo(CouponCode::class, 'coupon_code_id');
    }

    public function scopeOfStore(Builder $query, int $storeId): Builder
    {
        return $query->where('store_id', $storeId);
    }

    /** The delay in hours after the cart's last activity. */
    public function sendInHours(): int
    {
        return (int) $this->send_in_value * ($this->send_in_unit === self::UNIT_DAY ? 24 : 1);
    }

    /** "1 hour", "2 days". */
    public function sendInLabel(): string
    {
        $value = (int) $this->send_in_value;

        return $value . ' ' . $this->send_in_unit . ($value === 1 ? '' : 's');
    }
}
