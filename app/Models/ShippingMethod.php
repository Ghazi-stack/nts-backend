<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ShippingMethod extends Model
{
    use HasFactory;
    protected $connection = 'tenant';

    protected $fillable = [
        'store_id',
        'shipping_zone_id',
        'method_type',
        'display_name',
        'is_active',
        'sort_order',
        'flat_rate_amount',
        'flat_rate_type',
        'weight_threshold',
        'weight_rate_amount',
        'free_shipping_min_order',
        'custom_description',
        'charge_shipping_by',
        'default_shipping_cost',
        'rate_display_type',
        'ranges',
        'use_discounted_subtotal',
        'exclude_fixed_shipping_products',
        'handling_fee_amount',
        'handling_fee_amount_type',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'flat_rate_amount' => \App\Casts\MoneyDecimal::class,
        'weight_threshold' => 'decimal:2',
        'weight_rate_amount' => \App\Casts\MoneyDecimal::class,
        'free_shipping_min_order' => \App\Casts\MoneyDecimal::class,
        'default_shipping_cost' => \App\Casts\MoneyDecimal::class,
        'ranges' => 'array',
        'use_discounted_subtotal' => 'boolean',
        'exclude_fixed_shipping_products' => 'boolean',
        'handling_fee_amount' => \App\Casts\MoneyDecimal::class,
    ];

    protected static function booted(): void
    {
        // An administrator enabling or disabling a FedEx method while the
        // store's FedEx account is disconnected: the choice stands and is not
        // overridden by the reconnect (FedexAccountService). The global
        // disconnect / reconnect update rows in bulk and never come here.
        static::updated(function (ShippingMethod $method) {
            if ($method->method_type === 'fedex_realtime' && $method->wasChanged('is_active')) {
                app(\App\Services\FedEx\FedexAccountService::class)->forgetSnapshotMethod($method);
            }
        });
    }

    public function shippingZone()
    {
        return $this->belongsTo(ShippingZone::class);
    }
    public function fedexConfiguration()
    {
        return $this->hasOne(FedexConfiguration::class);
    }
    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }
    /**
     * The id when it is one of this store's shipping methods, else null.
     * Used to accept a client-supplied method_id without trusting it.
     */
    public static function idForStore(mixed $methodId, int $storeId): ?int
    {
        if (is_string($methodId)) {
            $methodId = trim($methodId);
        }
        if ($methodId === null || $methodId === '' || !is_numeric($methodId) || (int) $methodId < 1) {
            return null;
        }

        $id = static::query()
            ->where('store_id', $storeId)
            ->whereKey((int) $methodId)
            ->value('id');

        return $id !== null ? (int) $id : null;
    }

    public function isFedexRealtime(): bool
    {
        return $this->method_type === 'fedex_realtime';
    }

    /**
     * Static rate calculate karta hai.
     * Return null => method us order pe SHOW nahi hoga.
     */
    public function calculateStaticRate(float $orderTotal, float $totalWeight, int $itemCount = 1): ?float
    {
        switch ($this->method_type) {
            case 'free_shipping':
                if ($this->free_shipping_min_order && $orderTotal < $this->free_shipping_min_order) return null;
                return 0.00;

            case 'flat_rate':
                // No amount configured: not offered (never a silent free rate).
                if ($this->flat_rate_amount === null) return null;
                return $this->flat_rate_type === 'per_item' ? $this->flat_rate_amount * $itemCount : $this->flat_rate_amount;

            case 'flat_rate_weight':
                // by_weight ya by_order_total — konsi value pe range check karni hai
                $value = $this->charge_shipping_by === 'by_order_total' ? $orderTotal : $totalWeight;

                // Shipping charge = default shipping cost + the cost of the
                // one range the weight / order total falls in. The handling
                // fee is added by the caller (ShippingRateService), once.
                $default = $this->defaultShippingCost($orderTotal);

                // ── Ranges defined hain to unke hisaab se ──
                if (!empty($this->ranges) && is_array($this->ranges)) {
                    $rangeCost = $this->matchingRangeCost($value);
                    if ($rangeCost !== null) {
                        return ($default ?? 0.0) + $rangeCost;
                    }
                    // No range matched: the default shipping cost applies
                    // when configured, otherwise the method is not offered.
                    return $default;
                }

                // Only a default shipping cost configured (no ranges and no
                // legacy weight rate): that cost.
                if ($this->weight_rate_amount === null && $default !== null) {
                    return $default;
                }

                // ── Ranges nahi hain to single weight_threshold logic ──
                // value threshold se ZYADA => method SHOW nahi hoga
                if ($this->weight_threshold !== null && $value > (float) $this->weight_threshold) {
                    return null;
                }
                return $this->weight_rate_amount !== null ? (float) $this->weight_rate_amount : null;

            case 'custom_label':
            case 'pickup_in_store':
                // No carrier charge (customer label / collection in store).
                return 0.00;

            default:
                return null;
        }
    }

    /**
     * Cost of the first valid range containing $value, or null when none
     * does. "From" is inclusive and "Up to (but not including)" exclusive,
     * as the dashboard labels it: 601 up to 701 matches 601 .. 700.99, not
     * 701. A range without a valid upper limit or cost never matches. Only
     * one range's cost is ever returned.
     */
    public function matchingRangeCost(float $value): ?float
    {
        foreach ((array) $this->ranges as $range) {
            if (!is_array($range) || !isset($range['up_to'], $range['cost'])
                || !is_numeric($range['up_to']) || !is_numeric($range['cost'])) {
                continue;
            }
            $from = isset($range['from']) && is_numeric($range['from']) ? (float) $range['from'] : 0.0;
            $upTo = (float) $range['up_to'];
            if ($upTo <= $from) {
                continue;
            }
            if ($value >= $from && $value < $upTo) {
                return max(0.0, (float) $range['cost']);
            }
        }

        return null;
    }

    /**
     * Default shipping cost of a ranges method (always part of its charge):
     * default_shipping_cost,
     * as a fixed amount or (rate_display_type "percentage") as that
     * percentage of the order total basis. Null when not configured.
     */
    public function defaultShippingCost(float $orderTotal): ?float
    {
        $default = $this->getAttribute('default_shipping_cost');
        if ($default === null || $default === '' || !is_numeric($default) || (float) $default < 0) {
            return null;
        }

        return $this->getAttribute('rate_display_type') === 'percentage'
            ? round(max(0.0, $orderTotal) * (float) $default / 100, $this->moneyDecimals())
            : (float) $default;
    }

    /**
     * Subtotal this method evaluates its conditions on (free-shipping
     * minimum, order-total ranges, percentage default cost): the order's
     * merchandise subtotal at selling prices, after the merchandise discount
     * when use_discounted_subtotal is on. Products with a fixed shipping
     * cost always count toward it; exclude_fixed_shipping_products only
     * decides whether they still pay that cost under free shipping
     * (chargesFixedProductShipping()).
     *
     * $fixedProductsValue is no longer used; kept for callers.
     */
    public function conditionSubtotal(float $subtotal, float $discountedSubtotal, float $fixedProductsValue = 0.0): float
    {
        $subtotal = max(0.0, $subtotal);
        $discountedSubtotal = min($subtotal, max(0.0, $discountedSubtotal));
        $basis = $this->use_discounted_subtotal ? $discountedSubtotal : $subtotal;

        return round(max(0.0, $basis), $this->moneyDecimals());
    }

    /**
     * Whether this method charges the products' own fixed shipping costs.
     *  - Ship on my own (custom_label) and Pickup in Store never charge
     *    anything: the shopper provides the label or collects the order.
     *  - Free shipping charges them only with "Make products with a fixed
     *    shipping cost ineligible for free shipping"; otherwise those
     *    products ship free too.
     *  - Every other method charges them.
     */
    public function chargesFixedProductShipping(): bool
    {
        if ($this->isNoChargeMethod() || $this->method_type === 'pickup_in_store') {
            return false;
        }

        return $this->method_type !== 'free_shipping' || (bool) $this->exclude_fixed_shipping_products;
    }

    /**
     * Precision of amounts configured on this record: the store default
     * currency's decimal_places. ShippingRateService sets it once per quote;
     * otherwise it is looked up for this record's store.
     */
    public ?int $baseDecimals = null;

    public function moneyDecimals(): int
    {
        return $this->baseDecimals
            ?? app(\App\Services\CurrencyPrecision::class)->defaultDecimals($this->getAttribute('store_id'));
    }

    /** Ship on my own (custom_label) has no shipping charge or handling fee. */
    public function isNoChargeMethod(): bool
    {
        return $this->method_type === 'custom_label';
    }

    public function handlingFee(float $shippingCharge, string $zoneFeeType): float
    {
        // Ship on my own has no fee. Free Shipping charges its own fee in
        // per-method mode like any other method.
        if ($this->isNoChargeMethod()) {
            return 0.0;
        }

        // Pickup accepts an amount only; its fee is always fixed and never
        // inherits a zone fee.
        if ($this->method_type === 'pickup_in_store') {
            return is_numeric($this->handling_fee_amount) ? round(max(0.0, (float) $this->handling_fee_amount), $this->moneyDecimals()) : 0.0;
        }

        if ($zoneFeeType === 'single') {
            return 0.0; // The caller applies the zone's single fee.
        }

        $amount = $this->getAttribute('handling_fee_amount');
        $amountType = $this->getAttribute('handling_fee_amount_type');
        if (is_numeric($amount) && (float) $amount > 0) {
            return $amountType === 'percentage'
                ? round(max(0.0, $shippingCharge) * (float) $amount / 100, $this->moneyDecimals())
                : round((float) $amount, $this->moneyDecimals());
        }

        return 0.0;
    }
}
