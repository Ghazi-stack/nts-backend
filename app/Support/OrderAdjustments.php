<?php

namespace App\Support;

use App\Models\Order;

/**
 * Promotions and gift certificates of an order for API responses. The
 * details are read only for orders that have them, so lists of ordinary
 * orders run no extra query.
 */
final class OrderAdjustments
{
    public static function for(Order $order, int $decimals): array
    {
        $amount = fn (string $column) => round((float) ($order->getAttributes()[$column] ?? 0), $decimals);
        $promotions = $amount('promotion_discount');
        $used = $amount('gift_certificate_amount');
        $bought = $amount('gift_certificate_purchases');
        $storeCredit = $amount('store_credit_amount');

        return [
            // New: what the customer's store credit paid (order currency), and
            // the payment method as BigCommerce shows it ("Cash on delivery /
            // Store Credit ($20.00)"); null without store credit.
            'storeCreditAmount'            => $storeCredit,
            'paymentMethodDisplay'         => $storeCredit > 0 ? self::paymentMethodDisplay($order, $storeCredit, $decimals) : null,
            'promotionDiscount'            => $promotions,
            'promotions'                   => $promotions > 0 ? $order->orderPromotions->map(fn ($row) => [
                'id' => $row->promotion_id, 'name' => $row->name, 'code' => $row->code,
                'discount' => round((float) $row->discount, $decimals), 'shippingDiscount' => round((float) $row->shipping_discount, $decimals),
            ])->values()->all() : [],
            'giftCertificateAmount'        => $used,
            'giftCertificates'             => $used > 0 ? $order->giftCertificateRedemptions->map(fn ($row) => [
                'code' => $row->certificate?->code, 'amountUsed' => round(abs((float) $row->amount), $decimals),
                'balanceRemaining' => round((float) $row->balance_after, $decimals),
            ])->values()->all() : [],
            'giftCertificatePurchaseTotal' => $bought,
            // The code goes to the recipient's email only.
            'purchasedGiftCertificates'    => $bought > 0 ? $order->purchasedGiftCertificates->map(fn ($row) => [
                'id' => $row->id, 'amount' => round((float) $row->amount, $decimals), 'recipientName' => $row->recipient_name,
                'recipientEmail' => $row->recipient_email, 'status' => $row->currentStatus(),
            ])->values()->all() : [],
        ];
    }

    private static function paymentMethodDisplay(Order $order, float $storeCredit, int $decimals): string
    {
        $credit = 'Store Credit (' . $order->currency_symbol . number_format($storeCredit, max(0, $decimals), '.', ',') . ')';
        $method = trim((string) $order->billingInformation?->payment_method);

        return ($method === '' || strcasecmp($method, 'Store Credit') === 0) ? $credit : $method . ' / ' . $credit;
    }
}
