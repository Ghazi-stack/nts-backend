<?php

namespace App\Support;

use App\Services\OrderPaymentMethodDetails;
use App\Services\TransactionalEmailContext;

/**
 * The two lines BigCommerce prints in the order confirmation email under the
 * totals: how to pay (bank account, cash on delivery or cheque text) and, for
 * a shopper who browsed in a display-only currency, the total in it.
 *
 * Both are added to the rendered email, so a store whose template was edited
 * before they existed shows them too.
 */
class OrderPaymentEmailNotes
{
    /** The store's payment text for the order's method, null when it has none. */
    public static function instructions($order): ?string
    {
        $storeId = (int) data_get($order, 'store_id');
        $method = data_get($order, 'billingInformation.payment_method');
        if ($storeId <= 0 || !$method) {
            return null;
        }

        try {
            $details = app(OrderPaymentMethodDetails::class)->forOrder(
                $storeId,
                (string) $method,
                data_get($order, 'currency_code'),
                data_get($order, 'billingInformation.country'),
                orderPlaced: true
            );
        } catch (\Throwable $e) {
            // The email is sent without the text rather than not at all.
            \Log::warning('Payment instructions could not be read for an order email.', ['error' => $e->getMessage()]);

            return null;
        }

        $text = $details['accountInformation']
            ?? $details['deliveryInformation']
            ?? $details['paymentInformation']
            ?? null;

        return is_string($text) && trim($text) !== '' ? trim($text) : null;
    }

    /** e.g. "£121.80 GBP"; null when the shopper saw the charged currency. */
    public static function displayTotal($order): ?string
    {
        $displayCode = strtoupper((string) data_get($order, 'display_currency_code'));
        $chargeRate = (float) (data_get($order, 'exchange_rate') ?: 1);
        $displayRate = (float) data_get($order, 'display_exchange_rate');
        if ($displayCode === '' || $displayRate <= 0 || $chargeRate <= 0
            || $displayCode === strtoupper((string) data_get($order, 'currency_code'))) {
            return null;
        }

        $format = TransactionalEmailContext::currencyFormat([
            'store_id'        => data_get($order, 'store_id'),
            'currency_code'   => $displayCode,
            'currency_symbol' => data_get($order, 'display_currency_symbol') ?: $displayCode . ' ',
        ]);
        $total = (float) data_get($order, 'total_amount') * $displayRate / $chargeRate;

        return TransactionalEmailContext::money($total, $format) . ' ' . $displayCode;
    }

    /** The notes as email HTML, '' when there are none. */
    public static function html($order): string
    {
        $html = '';
        $displayTotal = self::displayTotal($order);
        if ($displayTotal !== null) {
            $html .= '<p style="font-size:14px;color:#333">Total in your selected currency: <strong>'
                . e($displayTotal) . '</strong> (you are charged in '
                . e((string) data_get($order, 'currency_code')) . ')</p>';
        }

        $instructions = self::instructions($order);
        if ($instructions !== null) {
            $html .= '<h2>Payment instructions</h2><p style="font-size:14px;color:#333">'
                . nl2br(e($instructions)) . '</p>';
        }

        return $html;
    }

    /** Places the notes above the order status button, or at the end of the email. */
    public static function addTo(string $emailHtml, $order): string
    {
        $notes = self::html($order);
        if ($notes === '') {
            return $emailHtml;
        }

        foreach (['/<a\b[^>]*class="check-btn"/i', '/<div\b[^>]*class="footer"/i', '/<\/body>/i'] as $place) {
            if (preg_match($place, $emailHtml, $match, PREG_OFFSET_CAPTURE)) {
                return substr_replace($emailHtml, $notes, $match[0][1], 0);
            }
        }

        return $emailHtml . $notes;
    }
}
