<?php

namespace App\Support;

/**
 * A shipping method as people read it. Orders and shipments store the rate's
 * service type (flat_rate_weight, FEDEX_GROUND); the name shown at checkout is
 * kept in billing_information.shipping_data.display_name.
 */
final class ShippingMethodLabel
{
    private const NAMES = [
        'flat_rate'        => 'Flat Rate',
        'flat_rate_weight' => 'By Weight',
        'free_shipping'    => 'Free shipping',
        'pickup_in_store'  => 'Pickup In Store',
        'custom_label'     => 'Custom Shipping',
        'FEDEX_2_DAY'      => 'FedEx 2 Day',
    ];

    /** The name of a built-in method code, null for any other value. */
    public static function known(string $code): ?string
    {
        return self::NAMES[$code] ?? null;
    }

    /** The label of $value, preferring the order's own rate name for its code. */
    public static function for(mixed $value, mixed $order = null): ?string
    {
        $value = is_string($value) ? trim($value) : '';
        if ($value === '') {
            return null;
        }

        $billing = $order?->billingInformation;
        $data = $billing?->shipping_data;
        if (is_string($data)) {
            $data = json_decode($data, true);
        }
        if (is_array($data) && !empty($data['display_name'])
            && in_array($value, [$billing->shipping_method, $data['service_type'] ?? null, $data['method_type'] ?? null], true)) {
            // Some orders saved the code itself as the name (flat_rate): label it below.
            $value = (string) $data['display_name'];
        }

        if (isset(self::NAMES[$value])) {
            return self::NAMES[$value];
        }
        // FEDEX_EXPRESS_SAVER -> FedEx Express Saver; any other text is a name already.
        if (preg_match('/^[A-Z0-9]+(_[A-Z0-9]+)+$/', $value)) {
            return str_replace('Fedex', 'FedEx', ucwords(strtolower(str_replace('_', ' ', $value))));
        }

        return $value;
    }
}
