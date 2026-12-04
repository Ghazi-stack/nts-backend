<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Services\CouponDiscountCalculator;

class ShippingZone extends Model
{
    use HasFactory;
    protected $connection = 'tenant';

    protected $fillable = [
        'store_id',
        'name',
        'zone_type',
        'countries',
        'states',
        'zip_ranges',
        'is_active',
        'sort_order',
        'handling_fee_type',
        'handling_fee_amount',
        'handling_fee_amount_type',
        'show_handling_fee_separately',
    ];

    protected $casts = [
        'countries' => 'array',
        'states' => 'array',
        'zip_ranges' => 'array',
        'show_handling_fee_separately' => 'boolean',
        'handling_fee_amount' => \App\Casts\MoneyDecimal::class,
        'is_active' => 'boolean'
    ];

    public function shippingMethods()
    {
        return $this->hasMany(ShippingMethod::class)->orderBy('sort_order');
    }

    public function activeShippingMethods()
    {
        return $this->hasMany(ShippingMethod::class)->where('is_active', true)->orderBy('sort_order');
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function scopeForStore($query, $storeId)
    {
        return $query->where('store_id', $storeId);
    }

    /**
     * Zone handling fee for one shipment, in the base currency of the
     * configured amounts. Added once to each method's quote:
     *  - none (or missing/invalid configuration, or amount <= 0): 0;
     *  - single / per_method: "fixed" (or no amount type) is the amount
     *    itself; "percentage" is that percentage of the method's own
     *    shipping charge (BigCommerce percentage_surcharge: "applied to
     *    shipping cost"), never of the order subtotal: a percentage of the
     *    subtotal put (part of) the product subtotal inside every method's
     *    total_charge, and a 0.00 method was charged it too.
     *
     * $merchandiseSubtotal is no longer used; kept for callers.
     */
    public function handlingFee(float $methodShippingCharge, float $merchandiseSubtotal = 0.0): float
    {
        $type = (string) ($this->getAttribute('handling_fee_type') ?? 'none');
        $amount = $this->getAttribute('handling_fee_amount');
        if (!in_array($type, ['single', 'per_method'], true) || !is_numeric($amount) || (float) $amount <= 0) {
            return 0.0;
        }
        $amount = (float) $amount;

        if ($this->getAttribute('handling_fee_amount_type') !== 'percentage') {
            return round($amount, $this->moneyDecimals());
        }

        return round(max(0.0, $methodShippingCharge) * $amount / 100, $this->moneyDecimals());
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

    /** Whether the storefront shows the handling fee as its own line. */
    public function showsHandlingFeeSeparately(): bool
    {
        return (bool) $this->getAttribute('show_handling_fee_separately');
    }

    public function matchesDestination(string $countryCode, ?string $stateCode = null): bool
    {
        $countries = $this->countries ?? [];
        if (in_array('*', $countries)) return true;
        if (!in_array($countryCode, $countries)) return false;
        $states = $this->states ?? [];
        if (!empty($states) && $stateCode) return in_array($stateCode, $states);
        return true;
    }

    // ------------------------------------------------------------------
    // Zone types (BigCommerce: zip, state, country, global)
    // ------------------------------------------------------------------

    /** Stored `zone_type` values. `zip_range` is the existing stored name for ZIP zones. */
    public const TYPE_COUNTRY       = 'country';
    public const TYPE_STATE         = 'state';
    public const TYPE_ZIP           = 'zip_range';
    public const TYPE_REST_OF_WORLD = 'rest_of_world';

    /** Normalized match types used by checkout matching and the API (`matchType`). */
    public const MATCH_ZIP           = 'zip';
    public const MATCH_STATE         = 'state';
    public const MATCH_COUNTRY       = 'country';
    public const MATCH_REST_OF_WORLD = 'rest_of_world';

    /**
     * How the zone matches addresses. Inferred from the stored data so rows
     * created before zone types were enforced keep working: a `*` country
     * means Rest of World; a ZIP zone needs postcodes; any zone with states
     * is a state zone (as the previous matcher treated it); otherwise country.
     */
    public function matchType(): string
    {
        $type = strtolower((string) $this->zone_type);

        if (in_array($type, [self::TYPE_REST_OF_WORLD, 'global'], true) || in_array('*', (array) ($this->countries ?? []), true)) {
            return self::MATCH_REST_OF_WORLD;
        }
        if (in_array($type, [self::TYPE_ZIP, 'zip'], true) && !empty($this->zip_ranges)) {
            return self::MATCH_ZIP;
        }
        if (!empty($this->states)) {
            return self::MATCH_STATE;
        }

        return self::MATCH_COUNTRY;
    }

    /**
     * Specificity of this zone for an address (higher = more specific within
     * the zone's level), or null when the zone does not cover the address.
     * Inputs must already be normalized (country ISO-2 uppercase, state code
     * without country prefix, postcode uppercase without spaces).
     */
    public function matchScore(string $country, string $state = '', string $postal = ''): ?float
    {
        $countries = array_map(fn($c) => strtoupper(trim((string) $c)), (array) ($this->countries ?? []));

        switch ($this->matchType()) {
            case self::MATCH_REST_OF_WORLD:
                return 0.0;

            case self::MATCH_COUNTRY:
                return in_array($country, $countries, true) ? 0.0 : null;

            case self::MATCH_STATE:
                if ($state === '') {
                    return null;
                }
                foreach ((array) $this->states as $entry) {
                    $entry = strtoupper(trim((string) $entry));
                    if (preg_match('/^([A-Z]{2})-([A-Z0-9]{1,3})$/', $entry, $m)) {
                        if ($m[1] === $country && $m[2] === $state) {
                            return 0.0;
                        }
                    } elseif ($entry === $state && in_array($country, $countries, true)) {
                        return 0.0;
                    }
                }
                return null;

            case self::MATCH_ZIP:
                if ($postal === '' || !in_array($country, $countries, true)) {
                    return null;
                }
                $best = null;
                foreach ((array) $this->zip_ranges as $entry) {
                    $score = self::postcodeScore($postal, $entry);
                    if ($score !== null && ($best === null || $score > $best)) {
                        $best = $score;
                    }
                }
                return $best;
        }

        return null;
    }

    /**
     * Score of one ZIP entry: exact code 3, range {from, to} 2, wildcard
     * pattern (`*` any characters, `?` one character) 1 + fixed characters.
     */
    public static function postcodeScore(string $postal, $entry): ?float
    {
        if (is_array($entry)) {
            $from = \App\Services\CouponDiscountCalculator::normalizePostalCode($entry['from'] ?? '');
            $to   = \App\Services\CouponDiscountCalculator::normalizePostalCode($entry['to'] ?? '');
            if ($from === '' || $to === '') {
                return null;
            }
            foreach (self::postcodeCandidates($postal) as $candidate) {
                if (strlen($candidate) === strlen($from) && strcmp($candidate, $from) >= 0 && strcmp($candidate, $to) <= 0) {
                    return 2.0;
                }
            }
            return null;
        }

        $pattern = \App\Services\CouponDiscountCalculator::normalizePostalCode($entry);
        if ($pattern === '') {
            return null;
        }
        if (!\App\Services\CouponDiscountCalculator::postalCodeMatches($postal, [$pattern])) {
            return null;
        }
        if (strpbrk($pattern, '*?') === false) {
            return 3.0;
        }

        $fixed = strlen(str_replace(['*', '?'], '', $pattern));
        return 1.0 + min($fixed, 99) / 100;
    }

    /** The postcode, plus the first part of a US ZIP+4 ("90001-1234" → "90001"). */
    private static function postcodeCandidates(string $postal): array
    {
        $candidates = [$postal];
        if (str_contains($postal, '-')) {
            $candidates[] = strstr($postal, '-', true);
        }
        return $candidates;
    }

    /**
     * BigCommerce-style location list (camelCase), derived from the stored
     * countries/states/zip_ranges columns.
     */
    public function locations(): array
    {
        $type      = $this->matchType();
        $countries = array_values(array_filter((array) ($this->countries ?? []), fn($c) => $c !== '*'));
        $locations = [];

        if ($type === self::MATCH_REST_OF_WORLD) {
            return [];
        }

        if ($type === self::MATCH_COUNTRY) {
            foreach ($countries as $country) {
                $locations[] = ['countryCode' => $country, 'stateCode' => null, 'zip' => null, 'zipFrom' => null, 'zipTo' => null];
            }
            return $locations;
        }

        if ($type === self::MATCH_STATE) {
            foreach ((array) $this->states as $state) {
                $state = strtoupper((string) $state);
                if (preg_match('/^([A-Z]{2})-([A-Z0-9]{1,3})$/', $state, $m)) {
                    $locations[] = ['countryCode' => $m[1], 'stateCode' => $m[2], 'zip' => null, 'zipFrom' => null, 'zipTo' => null];
                } else {
                    foreach ($countries as $country) {
                        $locations[] = ['countryCode' => $country, 'stateCode' => $state, 'zip' => null, 'zipFrom' => null, 'zipTo' => null];
                    }
                }
            }
            return $locations;
        }

        foreach ((array) $this->zip_ranges as $entry) {
            foreach ($countries as $country) {
                $locations[] = is_array($entry)
                    ? ['countryCode' => $country, 'stateCode' => null, 'zip' => null, 'zipFrom' => $entry['from'] ?? null, 'zipTo' => $entry['to'] ?? null]
                    : ['countryCode' => $country, 'stateCode' => null, 'zip' => (string) $entry, 'zipFrom' => null, 'zipTo' => null];
            }
        }

        return $locations;
    }

    /**
     * API representation (camelCase keys). Columns are converted to camelCase
     * (zone_type → zoneType, created_at → createdAt, loaded shipping_methods
     * → shippingMethods). `zip_ranges` is returned as `zipCodes`, the same
     * name the create/update request uses. Derived fields are added.
     */
    public function toApiArray(): array
    {
        $data = \App\Support\ApiCase::toCamel($this->toArray(), ['zip_ranges' => 'zipCodes']);

        $data['matchType']     = $this->matchType();
        $data['isRestOfWorld'] = $this->matchType() === self::MATCH_REST_OF_WORLD;
        $data['isActive']      = (bool) $this->is_active;
        $data['locations']     = $this->locations();

        if ($this->relationLoaded('shippingMethods')) {
            $active = $this->shippingMethods->where('is_active', true)->count();
            $data['methodsCount']       = $this->shippingMethods->count();
            $data['activeMethodsCount'] = $active;
            // An enabled zone without active methods blocks shipping to its area.
            $data['blocksShipping']     = (bool) $this->is_active && $active === 0;
        }

        return $data;
    }
}
