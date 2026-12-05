<?php

namespace App\Support;

/**
 * A checkout shipping destination as the services read it.
 *
 * The storefront may send camelCase (countryCode, postalCode) or the legacy
 * snake_case keys (country_code, postal_code). The shipping and coupon
 * services read snake_case, so camelCase values are copied over; a
 * snake_case value sent together with its camelCase twin wins.
 */
class CheckoutDestination
{
    private const ALIASES = [
        'countryCode' => 'country_code',
        'postalCode' => 'postal_code',
    ];

    public static function normalize(array $destination): array
    {
        foreach (self::ALIASES as $camel => $snake) {
            $camelValue = $destination[$camel] ?? null;
            if (($destination[$snake] ?? null) === null || $destination[$snake] === '') {
                if ($camelValue !== null && $camelValue !== '') {
                    $destination[$snake] = $camelValue;
                }
            }
        }

        return $destination;
    }
}
