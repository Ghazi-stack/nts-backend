<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Gift certificate purchase rules of one store currency. */
class GiftCertificateSetting extends Model
{
    public const VALUES_LIST = 'list';
    public const VALUES_RANGE = 'range';
    public const EXPIRY_UNITS = ['days', 'weeks', 'months', 'years'];

    protected $connection = 'tenant';

    protected $fillable = [
        'store_id', 'currency_code', 'is_enabled', 'value_mode', 'allowed_values',
        'minimum_value', 'maximum_value', 'expires', 'expiry_number', 'expiry_unit',
    ];

    protected $casts = [
        'is_enabled'     => 'boolean',
        'allowed_values' => 'array',
        'expires'        => 'boolean',
        'expiry_number'  => 'integer',
    ];

    protected $attributes = ['is_enabled' => false, 'value_mode' => self::VALUES_LIST, 'expires' => false];

    public function allows(float $amount): bool
    {
        return $this->value_mode === self::VALUES_RANGE
            ? $amount > 0 && $amount >= (float) $this->minimum_value && $amount <= (float) $this->maximum_value
            : collect($this->allowed_values)->contains(fn ($value) => abs((float) $value - $amount) < 0.000001);
    }

    /** Expiry date of a certificate bought now; null = never. */
    public function expiryDate(): ?\Illuminate\Support\Carbon
    {
        if (!$this->expires || $this->expiry_number < 1 || !in_array($this->expiry_unit, self::EXPIRY_UNITS, true)) {
            return null;
        }

        return now()->{['days' => 'addDays', 'weeks' => 'addWeeks', 'months' => 'addMonthsNoOverflow', 'years' => 'addYearsNoOverflow'][$this->expiry_unit]}($this->expiry_number);
    }
}
