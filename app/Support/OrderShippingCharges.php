<?php

namespace App\Support;

use App\Models\Order;

/**
 * The shipping charge and handling fee of a placed or draft order, from the
 * rate saved with it (billing_information.shipping_data: the server-quoted
 * rate snapshot with total_charge, shipping_charge, handling_fee,
 * show_handling_fee_separately and breakdown.handling_fee).
 *
 * orders.shipping_cost is the shipping charged, handling fee included; it
 * is never recalculated here. The saved fee is used only while the saved
 * rate is still the order's shipping (same total), so an order whose
 * shipping was edited later never shows a stale fee, and an order without a
 * saved fee (orders placed before fees were saved, custom shipping) shows
 * no fee: nothing is invented and no total changes.
 */
class OrderShippingCharges
{
    /** Two amounts are the same charge below this difference (decimal(16,6) storage). */
    private const SAME_AMOUNT = 0.0000005;

    /**
     * @return array{shippingCharge: float|null, handlingFee: float|null, showHandlingFeeSeparately: bool}
     *         shippingCharge + handlingFee = the order's shippingCost
     */
    public static function for(mixed $order): array
    {
        if (!$order instanceof Order || $order->shipping_cost === null) {
            return ['shippingCharge' => null, 'handlingFee' => null, 'showHandlingFeeSeparately' => false];
        }

        $storedTotal = max(0.0, (float) $order->shipping_cost);
        $rate = $order->billingInformation?->shipping_data;
        $rate = is_array($rate) ? $rate : [];

        $savedTotal = $rate['total_charge'] ?? null;
        // The full fee, also when it was shown combined (handling_fee is 0 then).
        $savedFee = $rate['breakdown']['handling_fee'] ?? $rate['handling_fee'] ?? null;
        $isOrderRate = is_numeric($savedTotal) && abs((float) $savedTotal - $storedTotal) < self::SAME_AMOUNT;

        // Shown at the order currency's configured precision; the charge is
        // the shown total minus the shown fee, so the two parts always add
        // up to the shown shippingCost.
        $decimals = OrderMoney::decimalsFor($order);
        $total = round($storedTotal, $decimals);
        $fee = $isOrderRate && is_numeric($savedFee) ? round(min(max(0.0, (float) $savedFee), $storedTotal), $decimals) : 0.0;

        return [
            'shippingCharge'            => round($total - $fee, $decimals),
            'handlingFee'               => $fee,
            'showHandlingFeeSeparately' => $isOrderRate && $fee > 0 && (bool) ($rate['show_handling_fee_separately'] ?? false),
        ];
    }
}
