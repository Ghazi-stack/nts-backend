<?php

namespace App\Services\Shipping;

/**
 * Which shipping address fields a country needs, as BigCommerce checkout
 * decides it (its storefront countries list: requiresState, hasPostalCodes).
 *
 *  - State/province is required only in the countries listed below. Other
 *    countries may still have a state list; the state is then optional.
 *  - A postal code is required in every country except those that do not
 *    use postal codes.
 *
 * Countries not listed (including codes unknown to BigCommerce) need a postal
 * code and no state, BigCommerce's default.
 */
class ShippingAddressRules
{
    /** Countries whose checkout requires a state/province. */
    public const STATE_REQUIRED_COUNTRIES = [
        'AU', 'BR', 'CA', 'JP', 'MX', 'US',
    ];

    /**
     * Countries with a state list in BigCommerce whose checkout leaves the
     * state optional. BigCommerce's cart "Estimate Shipping" form still asks
     * for it ("Please enter a valid subdivision."), as for the countries
     * above: see cartRequiresState().
     */
    public const CART_STATE_COUNTRIES = [
        'AE', 'AR', 'AT', 'CH', 'CL', 'DE', 'ES', 'ID', 'IE', 'IN',
        'IT', 'MM', 'MY', 'NL', 'NZ', 'PH', 'QA', 'RO', 'ZA',
    ];

    /** Countries without postal codes: no postal code is asked for or required. */
    public const NO_POSTAL_CODE_COUNTRIES = [
        'AE', 'AG', 'AO', 'AW', 'BF', 'BI', 'BJ', 'BM', 'BO', 'BQ', 'BS', 'BW', 'BZ', 'CD', 'CF',
        'CG', 'CI', 'CK', 'CM', 'CW', 'DJ', 'DM', 'ER', 'FJ', 'GA', 'GD', 'GH', 'GM', 'GN', 'GQ',
        'GY', 'HK', 'HM', 'JM', 'KE', 'KI', 'KM', 'KN', 'LC', 'LY', 'ML', 'MO', 'MR', 'MS', 'MU',
        'MW', 'NA', 'NR', 'NU', 'PA', 'QA', 'RW', 'SA', 'SB', 'SC', 'SL', 'SO', 'SR', 'ST', 'SX',
        'SY', 'TD', 'TF', 'TG', 'TK', 'TL', 'TO', 'TT', 'TV', 'TZ', 'UG', 'VU', 'YE', 'ZA', 'ZW',
    ];

    /**
     * US "states" that carriers rate as their own country (BigCommerce sends
     * them to FedEx that way: US + Puerto Rico is quoted exactly as country
     * PR, with international services). Zones still treat them as US states.
     */
    public const US_TERRITORIES = ['AS', 'FM', 'GU', 'MH', 'MP', 'PR', 'PW', 'VI'];

    /** US military "states" (APO/FPO/DPO): BigCommerce gets no FedEx rates for them. */
    public const US_MILITARY = ['AA', 'AE', 'AP'];

    /**
     * The address a carrier (FedEx) is quoted for, as BigCommerce sends it:
     * a US territory becomes its own country without a state; a US military
     * address has no carrier service (null). Other addresses are unchanged
     * (country uppercased, state code without its "US-" style prefix).
     *
     * @return array{countryCode: string, stateCode: ?string}|null
     */
    public static function carrierAddress(?string $countryCode, ?string $state): ?array
    {
        $country = self::code($countryCode);
        $stateCode = strtoupper(trim((string) $state));
        if (preg_match('/\A([A-Z]{2})-([A-Z0-9]{1,3})\z/', $stateCode, $parts) && $parts[1] === $country) {
            $stateCode = $parts[2];
        }

        if ($country === 'US' && in_array($stateCode, self::US_TERRITORIES, true)) {
            return ['countryCode' => $stateCode, 'stateCode' => null];
        }
        if ($country === 'US' && in_array($stateCode, self::US_MILITARY, true)) {
            return null;
        }

        return ['countryCode' => $country, 'stateCode' => $stateCode === '' ? null : $stateCode];
    }

    public static function requiresState(?string $countryCode): bool
    {
        return in_array(self::code($countryCode), self::STATE_REQUIRED_COUNTRIES, true);
    }

    public static function hasPostalCodes(?string $countryCode): bool
    {
        return !in_array(self::code($countryCode), self::NO_POSTAL_CODE_COUNTRIES, true);
    }

    /** Whether BigCommerce's cart "Estimate Shipping" form asks for the state. */
    public static function cartRequiresState(?string $countryCode): bool
    {
        return self::requiresState($countryCode)
            || in_array(self::code($countryCode), self::CART_STATE_COUNTRIES, true);
    }

    /** @return array{requiresState: bool, cartRequiresState: bool, hasPostalCodes: bool} */
    public static function forCountry(?string $countryCode): array
    {
        return [
            'requiresState' => self::requiresState($countryCode),
            'cartRequiresState' => self::cartRequiresState($countryCode),
            'hasPostalCodes' => self::hasPostalCodes($countryCode),
        ];
    }

    private static function code(?string $countryCode): string
    {
        return strtoupper(trim((string) $countryCode));
    }
}
