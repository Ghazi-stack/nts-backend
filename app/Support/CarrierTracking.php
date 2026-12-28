<?php

namespace App\Support;

/** Public tracking page of a shipment, for the carriers recognised by name. */
final class CarrierTracking
{
    private const URLS = [
        'fedex' => 'https://www.fedex.com/fedextrack/?trknbr=',
        'usps'  => 'https://tools.usps.com/go/TrackConfirmAction?tLabels=',
        'ups'   => 'https://www.ups.com/track?tracknum=',
        'dhl'   => 'https://www.dhl.com/en/express/tracking.html?AWB=',
    ];

    /** Null without a tracking number or for an unknown carrier. */
    public static function url(?string $carrier, ?string $method, ?string $trackingNumber): ?string
    {
        $trackingNumber = trim((string) $trackingNumber);
        if ($trackingNumber === '') {
            return null;
        }

        // The carrier chosen by staff, else the one in the method's name.
        foreach ([$carrier, $method] as $name) {
            foreach (self::URLS as $key => $url) {
                if (preg_match('/(^|[^a-z])' . $key . '([^a-z]|$)/i', (string) $name)) {
                    return $url . rawurlencode($trackingNumber);
                }
            }
        }

        return null;
    }
}
