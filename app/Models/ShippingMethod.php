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
                // Estimated Freight Cost. $orderTotal is conditionSubtotal()
                // (the discounted subtotal only for By Order Total with
                // use_discounted_subtotal); $totalWeight is the method-charged
                // products' weight in the store's localization weight unit.
                // Shipping charge = the cost of the one range the value falls
                // in; when no range matches (gap, below or above every range,
                // or no ranges), the default shipping cost. Never both. The
                // handling fee is added by the caller (ShippingRateService),
                // once.
                $value = $this->chargesByOrderTotal() ? $orderTotal : $totalWeight;
                $default = $this->defaultShippingCost($orderTotal);

                if (!empty($this->ranges) && is_array($this->ranges)) {
                    // No range matched and no default configured: the method
                    // is not offered (never a silent free rate).
                    return $this->matchingRangeCost($value) ?? $default;
                }

                // No ranges: the default shipping cost when configured.
                if ($default !== null) {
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

    /** Estimated Freight Cost charged by order total (else by weight). */
    public function chargesByOrderTotal(): bool
    {
        return $this->getAttribute('charge_shipping_by') === 'by_order_total';
    }

    /** Tolerance for comparing a weight or amount with a range limit. */
    private const RANGE_EPSILON = 1e-9;

    /**
     * Cost of the one range containing $value, or null when none does.
     *
     * Both limits are inclusive: a range matches From <= value <= Up To
     * (1,000 – 5,000 matches 1,000 and 5,000; 10 – 50 kg matches 50 kg and
     * 50.01 – 100 starts after it). Ranges are tried in ascending From, so
     * when two ranges touch (one's Up To equals the next one's From, as in
     * ranges saved before limits became inclusive) that shared value belongs
     * to the lower range only: every value matches at most one range. A
     * value in a gap between ranges, or below or above all of them, matches
     * none (the caller then applies the default shipping cost). A range
     * without a numeric Up To or cost, with a negative limit or cost, or
     * with Up To below From never matches.
     */
    public function matchingRangeCost(float $value): ?float
    {
        foreach (self::validRanges((array) $this->ranges) as $range) {
            if ($value >= $range['from'] - self::RANGE_EPSILON && $value <= $range['upTo'] + self::RANGE_EPSILON) {
                return round($range['cost'], $this->moneyDecimals());
            }
        }

        return null;
    }

    /**
     * The usable stored ranges ({from, up_to, cost}; camelCase upTo also
     * read), as floats {from, upTo, cost}, in ascending From (stable).
     *
     * @return array<int, array{from: float, upTo: float, cost: float}>
     */
    private static function validRanges(array $ranges): array
    {
        $valid = [];
        foreach ($ranges as $range) {
            if (!is_array($range)) {
                continue;
            }
            $upTo = $range['up_to'] ?? $range['upTo'] ?? null;
            $from = $range['from'] ?? 0;
            $cost = $range['cost'] ?? null;
            if (!is_numeric($upTo) || !is_numeric($cost) || !is_numeric($from)
                || (float) $from < 0 || (float) $cost < 0 || (float) $upTo < (float) $from) {
                continue;
            }
            $valid[] = ['from' => (float) $from, 'upTo' => (float) $upTo, 'cost' => (float) $cost];
        }
        usort($valid, fn (array $a, array $b) => $a['from'] <=> $b['from']);

        return $valid;
    }

    /**
     * Validation errors of dashboard ranges ({from, upTo, cost}, already
     * numeric and >= 0), keyed ranges.{index}.{field} as the request sends
     * them: Up To below From, or a range overlapping another one. Ranges
     * may touch (Up To of one = From of the next; the shared value belongs
     * to the lower range) and may leave gaps (the default cost applies).
     *
     * @return array<string, string>
     */
    public static function rangeErrors(array $ranges): array
    {
        $errors = [];
        $ordered = [];
        foreach ($ranges as $index => $range) {
            $from = (float) ($range['from'] ?? 0);
            $upTo = (float) ($range['upTo'] ?? 0);
            if ($upTo < $from) {
                $errors["ranges.{$index}.upTo"] = 'Up to must be greater than or equal to From.';
                continue;
            }
            $ordered[] = ['index' => $index, 'from' => $from, 'upTo' => $upTo];
        }
        usort($ordered, fn (array $a, array $b) => [$a['from'], $a['upTo']] <=> [$b['from'], $b['upTo']]);

        $previous = null;
        foreach ($ordered as $range) {
            if ($previous !== null && $range['from'] < $previous['upTo'] - self::RANGE_EPSILON) {
                $errors["ranges.{$range['index']}.from"] = sprintf(
                    'This range overlaps the range %s – %s. Ranges may not overlap; a From equal to the previous Up To belongs to the previous range.',
                    self::rangeLimit($previous['from']),
                    self::rangeLimit($previous['upTo'])
                );
            }
            if ($previous === null || $range['upTo'] > $previous['upTo']) {
                $previous = $range;
            }
        }

        return $errors;
    }

    private static function rangeLimit(float $value): string
    {
        return rtrim(rtrim(number_format($value, 6, '.', ''), '0'), '.');
    }

    /**
     * Default shipping cost of Estimated Freight Cost, charged only when no
     * range matches: default_shipping_cost as a fixed amount (store default
     * currency), or with rate_display_type "percentage" that percentage of
     * $orderTotal, the conditionSubtotal() basis: the discounted subtotal
     * only for By Order Total with use_discounted_subtotal, else the regular
     * subtotal. Always money, never a percentage of weight. Null when not
     * configured.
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
        // Estimated Freight Cost by weight: "Use discounted order subtotal"
        // belongs to By Order Total only, so a percentage default cost is a
        // percentage of the regular subtotal (a stored flag is ignored).
        $usesDiscounted = $this->use_discounted_subtotal
            && !($this->method_type === 'flat_rate_weight' && !$this->chargesByOrderTotal());
        $basis = $usesDiscounted ? $discountedSubtotal : $subtotal;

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
