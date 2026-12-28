<?php

namespace App\Support;

/**
 * Fields, statuses and texts of the tracking-number import wizard, as
 * BigCommerce's Orders > Tracking numbers.
 */
final class TrackingImportFields
{
    /** Field => label on the "Link import fields" step. */
    public const FIELDS = [
        'orderNumber'     => 'Order number',
        'trackingNumber'  => 'Tracking number',
        'trackingCarrier' => 'Tracking carrier',
    ];

    /** Fields that must be linked, with BigCommerce's message name. */
    public const REQUIRED = [
        'orderNumber'    => 'Order Number',
        'trackingNumber' => 'Tracking Number',
    ];

    /**
     * "Update order status to": stored status => BigCommerce label, in
     * BigCommerce's order. Null is "-- Do not update --".
     */
    public const STATUSES = [
        'Pending'                      => 'Pending',
        'Awaiting Payment'             => 'Awaiting payment',
        'Awaiting Fulfillment'         => 'Awaiting fulfillment',
        'Awaiting Shipment'            => 'Awaiting shipment',
        'Awaiting Pickup'              => 'Awaiting pickup',
        'Partially Shipped'            => 'Partially shipped',
        'Completed'                    => 'Completed',
        'Shipped'                      => 'Shipped',
        'Cancelled'                    => 'Cancelled',
        'Declined'                     => 'Declined',
        'Refunded'                     => 'Refunded',
        'Disputed'                     => 'Disputed',
        'Manual Verification Required' => 'Manual verification required',
        'Partially Refunded'           => 'Partially refunded',
    ];

    public const DEFAULT_STATUS = 'Shipped';

    /**
     * Headings a column must have to be linked by itself: the field label
     * and BigCommerce's sample file column (order_number ...), compared
     * without case, spaces or punctuation.
     */
    private const HEADINGS = [
        'orderNumber'     => ['ordernumber'],
        'trackingNumber'  => ['trackingnumber'],
        'trackingCarrier' => ['trackingcarrier'],
    ];

    /** @return array<int, string> */
    public static function keys(): array
    {
        return array_keys(self::FIELDS);
    }

    /** @return array<int, array{key: string, label: string, required: bool}> */
    public static function catalogue(): array
    {
        $fields = [];
        foreach (self::FIELDS as $key => $label) {
            $fields[] = ['key' => $key, 'label' => $label, 'required' => isset(self::REQUIRED[$key])];
        }

        return $fields;
    }

    /** @return array<int, array{value: ?string, label: string}> */
    public static function statusOptions(): array
    {
        $options = [['value' => null, 'label' => '-- Do not update --']];
        foreach (self::STATUSES as $value => $label) {
            $options[] = ['value' => $value, 'label' => $label];
        }

        return $options;
    }

    /**
     * Suggested map: the first column whose heading names the field.
     *
     * @param  array<int, string>  $headings
     * @return array<string, int|null>
     */
    public static function autoMap(array $headings): array
    {
        $map = array_fill_keys(self::keys(), null);
        foreach ($headings as $index => $heading) {
            $normalized = preg_replace('/[^a-z0-9]/', '', mb_strtolower((string) $heading));
            foreach (self::HEADINGS as $field => $names) {
                if ($map[$field] === null && in_array($normalized, $names, true)) {
                    $map[$field] = (int) $index;
                }
            }
        }

        return $map;
    }

    /** BigCommerce's message for a required field left on "Ignore". */
    public static function notLinkedMessage(string $field): string
    {
        return "The '" . self::REQUIRED[$field] . "' field is not linked. You must link this field to continue.";
    }
}
