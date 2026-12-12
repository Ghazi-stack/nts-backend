<?php

namespace App\Services\Shipping;

use App\Models\FedexConfiguration;
use App\Models\ShippingMethod;
use App\Models\ShippingZone;
use App\Services\CouponDiscountCalculator;
use App\Services\CurrencyCatalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Validation, normalization and lifecycle of tenant shipping zones.
 *
 * The API accepts camelCase keys (zoneType, zipCodes, isActive, sortOrder)
 * and, for existing clients, the legacy snake_case keys (zone_type,
 * zip_ranges, is_active, sort_order). Data is stored in the existing
 * shipping_zones columns; no schema change is needed.
 */
class ShippingZoneService
{
    /** API zone types → stored zone_type. */
    private const TYPE_ALIASES = [
        'country'       => ShippingZone::TYPE_COUNTRY,
        'state'         => ShippingZone::TYPE_STATE,
        'zip'           => ShippingZone::TYPE_ZIP,
        'zip_range'     => ShippingZone::TYPE_ZIP,
        'rest_of_world' => ShippingZone::TYPE_REST_OF_WORLD,
        'global'        => ShippingZone::TYPE_REST_OF_WORLD,
    ];

    private const MAX_ZIP_ENTRIES = 1000;

    public function __construct(private CurrencyCatalog $catalog) {}

    /**
     * Validated attributes ready for ShippingZone::create()/update().
     *
     * @throws ValidationException
     */
    public function validatedAttributes(array $input, $storeId, ?ShippingZone $existing = null): array
    {
        $input = $this->aliasInput($input);

        // Structural validation of what was sent.
        $validator = Validator::make($input, [
            'name'       => [$existing ? 'sometimes' : 'required', 'string', 'max:255'],
            'zoneType'   => ['sometimes', 'nullable', 'string', 'in:' . implode(',', array_keys(self::TYPE_ALIASES))],
            'countries'  => ['sometimes', 'nullable', 'array'],
            'countries.*' => ['string', 'max:10'],
            'states'     => ['sometimes', 'nullable', 'array'],
            'states.*'   => ['string', 'max:10'],
            'zipCodes'   => ['sometimes', 'nullable', 'array', 'max:' . self::MAX_ZIP_ENTRIES],
            'isActive'   => ['sometimes', 'boolean'],
            'sortOrder'  => ['sometimes', 'integer', 'min:0'],

            // Handling Fee fields
            'handlingFeeType'         => ['sometimes', 'nullable', 'string', 'in:none,single,per_method'],
            'handlingFeeAmount'       => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'handlingFeeAmountType'   => ['sometimes', 'nullable', 'string', 'in:fixed,percentage'],
            'showHandlingFeeSeparately' => ['sometimes', 'boolean'],
        ], [], [
            'zoneType' => 'zone type',
            'zipCodes' => 'ZIP/postcodes',
            'isActive' => 'enabled',
            'sortOrder' => 'sort order',
            'handlingFeeType' => 'handling fee type',
            'handlingFeeAmount' => 'handling fee amount',
            'handlingFeeAmountType' => 'handling fee amount type',
            'showHandlingFeeSeparately' => 'show handling fee separately',
        ]);
        $validator->validate();

        $locationChanged = $existing === null
            || array_key_exists('zoneType', $input)
            || array_key_exists('countries', $input)
            || array_key_exists('states', $input)
            || array_key_exists('zipCodes', $input);

        $attributes = [];
        if (array_key_exists('name', $input)) {
            $attributes['name'] = trim((string) $input['name']);
        }
        if (array_key_exists('isActive', $input)) {
            $attributes['is_active'] = filter_var($input['isActive'], FILTER_VALIDATE_BOOLEAN);
        }
        if (array_key_exists('sortOrder', $input)) {
            $attributes['sort_order'] = (int) $input['sortOrder'];
        }

        // Handling Fee
        if (array_key_exists('handlingFeeType', $input)) {
            $attributes['handling_fee_type'] = $input['handlingFeeType'] ?? 'none';
        }
        if (array_key_exists('handlingFeeAmount', $input)) {
            $attributes['handling_fee_amount'] = $input['handlingFeeAmount'];
        }
        if (array_key_exists('handlingFeeAmountType', $input)) {
            $attributes['handling_fee_amount_type'] = $input['handlingFeeAmountType'];
        }
        if (array_key_exists('showHandlingFeeSeparately', $input)) {
            $attributes['show_handling_fee_separately'] = filter_var($input['showHandlingFeeSeparately'], FILTER_VALIDATE_BOOLEAN);
        }

        // The UI's handling-fee modes are mutually exclusive. A disabled
        // zone fee and method-owned fees must not retain an old shared zone
        // amount that could be applied on later quotes.
        if (array_key_exists('handlingFeeType', $input)
            && in_array($input['handlingFeeType'], ['none', 'per_method'], true)) {
            $attributes['handling_fee_amount'] = null;
            $attributes['handling_fee_amount_type'] = null;
        }

        if (!$locationChanged) {
            return $attributes;
        }

        // ... (baaki existing location logic same rehne do)
        // Resulting location data = existing values overridden by the request.
        $countries = array_key_exists('countries', $input) ? (array) ($input['countries'] ?? []) : (array) ($existing->countries ?? []);
        $states    = array_key_exists('states', $input) ? (array) ($input['states'] ?? []) : (array) ($existing->states ?? []);
        $zips      = array_key_exists('zipCodes', $input) ? (array) ($input['zipCodes'] ?? []) : (array) ($existing->zip_ranges ?? []);

        $type = isset($input['zoneType']) && $input['zoneType'] !== ''
            ? self::TYPE_ALIASES[$input['zoneType']]
            : ($existing ? $this->storedTypeOf($existing) : $this->inferType($countries, $states, $zips));

        $errors     = [];
        $normalized = $this->normalizeLocations($type, $countries, $states, $zips, $errors);

        if (empty($errors)) {
            $errors = $this->conflicts($storeId, $type, $normalized, $existing?->id);
        }
        if (!empty($errors)) {
            throw ValidationException::withMessages($errors);
        }

        return $attributes + ['zone_type' => $type] + $normalized;
    }

    /** Deletes the zone and its methods (and their FedEx configuration). */
    public function delete(ShippingZone $zone): void
    {
        DB::connection($zone->getConnectionName())->transaction(function () use ($zone) {
            $methodIds = ShippingMethod::where('shipping_zone_id', $zone->id)
                ->where('store_id', $zone->store_id)
                ->pluck('id');

            if ($methodIds->isNotEmpty()) {
                FedexConfiguration::whereIn('shipping_method_id', $methodIds)->delete();
                ShippingMethod::whereIn('id', $methodIds)->delete();
                // A FedEx activation snapshot must not keep the deleted methods.
                // The store's FedEx account and its connection are unchanged.
                app(\App\Services\FedEx\FedexAccountService::class)->forgetSnapshotMethodIds((int) $zone->store_id, $methodIds);
            }

            $zone->delete();
        });
    }

    // ------------------------------------------------------------------

    private function aliasInput(array $input): array
    {
        $aliases = [
            'zone_type'  => 'zoneType',
            'type'       => 'zoneType',
            'zip_ranges' => 'zipCodes',
            'zipRanges'  => 'zipCodes',
            'postcodes'  => 'zipCodes',
            'is_active'  => 'isActive',
            'enabled'    => 'isActive',
            'sort_order' => 'sortOrder',
            // Handling Fee aliases (snake_case → camelCase)
            'handling_fee_type'             => 'handlingFeeType',
            'handling_fee_amount'           => 'handlingFeeAmount',
            'handling_fee_amount_type'      => 'handlingFeeAmountType',
            'show_handling_fee_separately'  => 'showHandlingFeeSeparately',
        ];

        foreach ($aliases as $legacy => $canonical) {
            if (array_key_exists($legacy, $input) && !array_key_exists($canonical, $input)) {
                $input[$canonical] = $input[$legacy];
            }
            unset($input[$legacy]);
        }

        if (isset($input['zoneType']) && is_string($input['zoneType'])) {
            $input['zoneType'] = strtolower(trim($input['zoneType']));
        }

        return $input;
    }

    private function storedTypeOf(ShippingZone $zone): string
    {
        return [
            ShippingZone::MATCH_ZIP           => ShippingZone::TYPE_ZIP,
            ShippingZone::MATCH_STATE         => ShippingZone::TYPE_STATE,
            ShippingZone::MATCH_COUNTRY       => ShippingZone::TYPE_COUNTRY,
            ShippingZone::MATCH_REST_OF_WORLD => ShippingZone::TYPE_REST_OF_WORLD,
        ][$zone->matchType()];
    }

    private function inferType(array $countries, array $states, array $zips): string
    {
        if (in_array('*', $countries, true)) {
            return ShippingZone::TYPE_REST_OF_WORLD;
        }
        if (!empty($zips)) {
            return ShippingZone::TYPE_ZIP;
        }
        if (!empty($states)) {
            return ShippingZone::TYPE_STATE;
        }
        return ShippingZone::TYPE_COUNTRY;
    }

    /**
     * Normalized countries/states/zip_ranges for the zone type. Fields that
     * do not apply to the type are cleared so matching stays unambiguous.
     */
    private function normalizeLocations(string $type, array $countries, array $states, array $zips, array &$errors): array
    {
        if ($type === ShippingZone::TYPE_REST_OF_WORLD) {
            return ['countries' => ['*'], 'states' => null, 'zip_ranges' => null];
        }

        $codes = [];
        foreach ($countries as $i => $country) {
            $code = strtoupper(trim((string) $country));
            if ($code === '*') {
                $errors['countries'][] = 'Use the rest_of_world zone type for "*" (all other countries).';
                continue;
            }
            if (!preg_match('/^[A-Z]{2}$/', $code) || !$this->catalog->isCountry($code)) {
                $errors["countries.$i"][] = "\"{$country}\" is not a valid ISO 3166-1 alpha-2 country code.";
                continue;
            }
            $codes[$code] = true;
        }
        $codes = array_keys($codes);

        if (empty($codes)) {
            $errors['countries'][] = 'At least one country is required.';
            return [];
        }

        if ($type === ShippingZone::TYPE_COUNTRY) {
            return ['countries' => $codes, 'states' => null, 'zip_ranges' => null];
        }

        if (count($codes) !== 1) {
            $errors['countries'][] = $type === ShippingZone::TYPE_STATE
                ? 'A state/province zone must have exactly one country.'
                : 'A ZIP/postcode zone must have exactly one country.';
            return [];
        }
        $country = $codes[0];

        if ($type === ShippingZone::TYPE_STATE) {
            $stateCodes = [];
            foreach ($states as $i => $state) {
                $raw = strtoupper(trim((string) $state));
                if (!preg_match('/^(?:([A-Z]{2})-)?([A-Z0-9]{1,3})$/', $raw, $m)) {
                    $errors["states.$i"][] = "\"{$state}\" is not a valid state/province code (ISO 3166-2 subdivision, up to 3 letters/digits, e.g. CA or US-CA).";
                    continue;
                }
                if ($m[1] !== '' && $m[1] !== $country) {
                    $errors["states.$i"][] = "\"{$state}\" does not belong to {$country}.";
                    continue;
                }
                $stateCodes[$m[2]] = true;
            }
            if (empty($stateCodes) && empty($errors)) {
                $errors['states'][] = 'At least one state/province is required.';
            }
            return ['countries' => [$country], 'states' => array_keys($stateCodes), 'zip_ranges' => null];
        }

        // ZIP / postcode zone.
        $entries = [];
        foreach ($zips as $i => $zip) {
            if (is_array($zip)) {
                $from = CouponDiscountCalculator::normalizePostalCode($zip['from'] ?? '');
                $to   = CouponDiscountCalculator::normalizePostalCode($zip['to'] ?? ($zip['upTo'] ?? ''));
                if (!preg_match('/^[A-Z0-9-]{1,12}$/', $from) || !preg_match('/^[A-Z0-9-]{1,12}$/', $to)) {
                    $errors["zipCodes.$i"][] = 'A postcode range needs "from" and "to" postcodes (letters, digits, hyphen; no wildcards).';
                    continue;
                }
                if (strlen($from) !== strlen($to) || strcmp($from, $to) > 0) {
                    $errors["zipCodes.$i"][] = "Invalid postcode range {$from}–{$to}: both ends need the same length and \"from\" must not be after \"to\".";
                    continue;
                }
                $entries['R:' . $from . ':' . $to] = ['from' => $from, 'to' => $to];
                continue;
            }

            $code = CouponDiscountCalculator::normalizePostalCode($zip);
            if (!preg_match('/^[A-Z0-9*?-]{1,12}$/', $code) || !preg_match('/[A-Z0-9]/', $code)) {
                $errors["zipCodes.$i"][] = "\"{$zip}\" is not a valid ZIP/postcode or pattern (letters, digits, hyphen, * and ? wildcards).";
                continue;
            }
            $entries['P:' . $code] = $code;
        }
        if (empty($entries) && empty($errors)) {
            $errors['zipCodes'][] = 'At least one ZIP/postcode is required.';
        }

        return ['countries' => [$country], 'states' => null, 'zip_ranges' => array_values($entries)];
    }

    /**
     * Location conflicts with the store's other zones (enabled or not, so
     * enabling a zone later can never create an ambiguous match).
     */
    private function conflicts($storeId, string $type, array $normalized, ?int $ignoreId): array
    {
        $others = ShippingZone::query()
            ->where('store_id', $storeId)
            ->when($ignoreId, fn($q) => $q->where('id', '!=', $ignoreId))
            ->get();

        $errors = [];

        foreach ($others as $other) {
            $otherType = $other->matchType();
            $label     = "\"{$other->name}\" (#{$other->id})";

            if ($type === ShippingZone::TYPE_REST_OF_WORLD && $otherType === ShippingZone::MATCH_REST_OF_WORLD) {
                $errors['zoneType'][] = "A Rest of World zone already exists: {$label}.";
                continue;
            }

            if ($type === ShippingZone::TYPE_COUNTRY && $otherType === ShippingZone::MATCH_COUNTRY) {
                $dupes = array_intersect($normalized['countries'], $this->upper((array) $other->countries));
                if ($dupes) {
                    $errors['countries'][] = 'Already in country zone ' . $label . ': ' . implode(', ', $dupes) . '.';
                }
                continue;
            }

            if ($type === ShippingZone::TYPE_STATE && $otherType === ShippingZone::MATCH_STATE) {
                $country = $normalized['countries'][0];
                $dupes   = array_values(array_filter($normalized['states'], fn($s) => $other->matchScore($country, $s) !== null));
                if ($dupes) {
                    $errors['states'][] = "Already in state zone {$label}: " . implode(', ', array_map(fn($s) => "{$country}-{$s}", $dupes)) . '.';
                }
                continue;
            }

            if ($type === ShippingZone::TYPE_ZIP && $otherType === ShippingZone::MATCH_ZIP) {
                if (!in_array($normalized['countries'][0], $this->upper((array) $other->countries), true)) {
                    continue;
                }
                $existing = array_map(fn($e) => is_array($e)
                    ? 'R:' . CouponDiscountCalculator::normalizePostalCode($e['from'] ?? '') . ':' . CouponDiscountCalculator::normalizePostalCode($e['to'] ?? '')
                    : 'P:' . CouponDiscountCalculator::normalizePostalCode($e), (array) $other->zip_ranges);

                $dupes = [];
                foreach ($normalized['zip_ranges'] as $entry) {
                    $key = is_array($entry) ? "R:{$entry['from']}:{$entry['to']}" : "P:{$entry}";
                    if (in_array($key, $existing, true)) {
                        $dupes[] = is_array($entry) ? "{$entry['from']}-{$entry['to']}" : $entry;
                    }
                }
                if ($dupes) {
                    $errors['zipCodes'][] = "Already in ZIP/postcode zone {$label}: " . implode(', ', $dupes) . '.';
                }
            }
        }

        return $errors;
    }

    private function upper(array $values): array
    {
        return array_map(fn($v) => strtoupper(trim((string) $v)), $values);
    }
}
