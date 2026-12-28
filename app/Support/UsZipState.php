<?php

namespace App\Support;

/**
 * Whether a US ZIP code belongs to the state entered with it (USPS three
 * digit prefixes). Other countries are not checked.
 */
class UsZipState
{
    /** state => [[first prefix, last prefix], ...] */
    private const PREFIXES = [
        'AL' => [[350, 369]], 'AK' => [[995, 999]], 'AZ' => [[850, 865]], 'AR' => [[716, 729], [755, 755]],
        'CA' => [[900, 961]], 'CO' => [[800, 816]], 'CT' => [[60, 69]], 'DE' => [[197, 199]],
        'DC' => [[200, 205], [569, 569]], 'FL' => [[320, 349]], 'GA' => [[300, 319], [398, 399]], 'HI' => [[967, 968]],
        'ID' => [[832, 838]], 'IL' => [[600, 629]], 'IN' => [[460, 479]], 'IA' => [[500, 528]],
        'KS' => [[660, 679]], 'KY' => [[400, 427]], 'LA' => [[700, 714]], 'ME' => [[39, 49]],
        'MD' => [[206, 219]], 'MA' => [[10, 27], [55, 55]], 'MI' => [[480, 499]], 'MN' => [[550, 567]],
        'MS' => [[386, 397]], 'MO' => [[630, 658]], 'MT' => [[590, 599]], 'NE' => [[680, 693]],
        'NV' => [[889, 898]], 'NH' => [[30, 38]], 'NJ' => [[70, 89]], 'NM' => [[870, 884]],
        'NY' => [[5, 5], [63, 63], [100, 149]], 'NC' => [[270, 289]], 'ND' => [[580, 588]], 'OH' => [[430, 459]],
        'OK' => [[730, 749]], 'OR' => [[970, 979]], 'PA' => [[150, 196]], 'RI' => [[28, 29]],
        'SC' => [[290, 299]], 'SD' => [[570, 577]], 'TN' => [[370, 385]], 'TX' => [[733, 733], [750, 799], [885, 885]],
        'UT' => [[840, 847]], 'VT' => [[50, 59]], 'VA' => [[201, 201], [220, 246]], 'WA' => [[980, 994]],
        'WV' => [[247, 268]], 'WI' => [[530, 549]], 'WY' => [[820, 831]],
        'PR' => [[6, 7], [9, 9]], 'VI' => [[8, 8]], 'GU' => [[969, 969]], 'AS' => [[967, 967]], 'MP' => [[969, 969]],
    ];

    /** The message to show, or null when the address is consistent or cannot be judged. */
    public static function warning(?string $countryCode, ?string $state, ?string $postalCode): ?string
    {
        if (strtoupper(trim((string) $countryCode)) !== 'US' || !preg_match('/^\s*(\d{3})\d{2}(-?\d{4})?\s*$/', (string) $postalCode, $match)) {
            return null;
        }
        $code = self::stateCode((string) $state);
        if ($code === null) {
            return null;
        }
        foreach (self::PREFIXES[$code] as [$from, $to]) {
            if ((int) $match[1] >= $from && (int) $match[1] <= $to) {
                return null;
            }
        }

        return 'ZIP code ' . trim((string) $postalCode) . ' is not in ' . trim((string) $state) . '. Check the address.';
    }

    private static function stateCode(string $state): ?string
    {
        $state = strtoupper(trim($state));
        $state = preg_replace('/^US-/', '', $state);
        if (isset(self::PREFIXES[$state])) {
            return $state;
        }

        return array_search($state, self::NAMES, true) ?: null;
    }

    private const NAMES = [
        'AL' => 'ALABAMA', 'AK' => 'ALASKA', 'AZ' => 'ARIZONA', 'AR' => 'ARKANSAS', 'CA' => 'CALIFORNIA', 'CO' => 'COLORADO',
        'CT' => 'CONNECTICUT', 'DE' => 'DELAWARE', 'DC' => 'DISTRICT OF COLUMBIA', 'FL' => 'FLORIDA', 'GA' => 'GEORGIA',
        'HI' => 'HAWAII', 'ID' => 'IDAHO', 'IL' => 'ILLINOIS', 'IN' => 'INDIANA', 'IA' => 'IOWA', 'KS' => 'KANSAS',
        'KY' => 'KENTUCKY', 'LA' => 'LOUISIANA', 'ME' => 'MAINE', 'MD' => 'MARYLAND', 'MA' => 'MASSACHUSETTS',
        'MI' => 'MICHIGAN', 'MN' => 'MINNESOTA', 'MS' => 'MISSISSIPPI', 'MO' => 'MISSOURI', 'MT' => 'MONTANA',
        'NE' => 'NEBRASKA', 'NV' => 'NEVADA', 'NH' => 'NEW HAMPSHIRE', 'NJ' => 'NEW JERSEY', 'NM' => 'NEW MEXICO',
        'NY' => 'NEW YORK', 'NC' => 'NORTH CAROLINA', 'ND' => 'NORTH DAKOTA', 'OH' => 'OHIO', 'OK' => 'OKLAHOMA',
        'OR' => 'OREGON', 'PA' => 'PENNSYLVANIA', 'RI' => 'RHODE ISLAND', 'SC' => 'SOUTH CAROLINA', 'SD' => 'SOUTH DAKOTA',
        'TN' => 'TENNESSEE', 'TX' => 'TEXAS', 'UT' => 'UTAH', 'VT' => 'VERMONT', 'VA' => 'VIRGINIA', 'WA' => 'WASHINGTON',
        'WV' => 'WEST VIRGINIA', 'WI' => 'WISCONSIN', 'WY' => 'WYOMING', 'PR' => 'PUERTO RICO', 'VI' => 'VIRGIN ISLANDS',
        'GU' => 'GUAM', 'AS' => 'AMERICAN SAMOA', 'MP' => 'NORTHERN MARIANA ISLANDS',
    ];
}
