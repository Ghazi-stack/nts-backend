<?php

namespace App\Services;

use App\Models\Currency;

/**
 * What Stripe shows about an order: the description ("Order # 0108 for
 * shopper@example.com"), the shipping contact and an itemized summary.
 * Stripe metadata is kept to the references payment processing reads
 * (store_id / storeId, pendingCheckoutId, checkout_type, currency); order
 * and customer details are not copied into it. Every amount comes from the backend's own checkout
 * calculation (CheckoutPricing lines, quoted shipping, coupon/manual
 * discounts). A summary that does not add up exactly to the amount charged
 * is never sent, so Stripe never shows fabricated or rounded-off figures.
 */
class StripeOrderSummary
{
    /** Stripe's limits for PaymentIntent amount_details line items. */
    private const MAX_LINE_ITEMS = 100;
    private const MAX_PRODUCT_CODE = 12;

    /**
     * The payment description: "Order # {order number} for {billing email}",
     * e.g. "Order # 600106 for test@test.com" (the public order number,
     * never orders.id). Without an email: "Order # 600106". Nothing else is
     * added (no product or store names).
     */
    public static function description(?string $orderNumber, ?string $email = null): ?string
    {
        $orderNumber = trim((string) $orderNumber);
        if ($orderNumber === '') {
            return null;
        }
        $email = trim((string) $email);
        $description = 'Order # ' . $orderNumber . ($email !== '' ? ' for ' . $email : '');

        // Stripe's limit for description.
        return mb_substr($description, 0, 1000);
    }

    /**
     * The PaymentIntent `shipping` field from the checkout's single shipping
     * address, or null when it is incomplete (multi-address orders have no
     * single address).
     */
    public static function shipping(array $validated): ?array
    {
        if (!empty($validated['isMultiAddress'])) {
            return null;
        }
        $name = trim(($validated['firstName'] ?? '') . ' ' . ($validated['lastName'] ?? ''));
        $line1 = trim((string) ($validated['addressLine1'] ?? ''));
        if ($name === '' || $line1 === '') {
            return null;
        }

        $country = $validated['destination']['country_code'] ?? $validated['destination']['countryCode'] ?? null;
        if (!$country && is_string($validated['country'] ?? null) && preg_match('/^[A-Za-z]{2}$/', trim($validated['country']))) {
            $country = trim($validated['country']);
        }

        return [
            'name' => $name,
            'phone' => self::clean($validated['phone'] ?? null),
            'address' => array_filter([
                'line1' => $line1,
                'line2' => self::clean($validated['addressLine2'] ?? null),
                'city' => self::clean($validated['city'] ?? null),
                'state' => self::clean($validated['state'] ?? null),
                'postal_code' => self::clean($validated['zip'] ?? null),
                'country' => $country ? strtoupper((string) $country) : null,
            ], fn ($value) => $value !== null),
        ];
    }

    /**
     * Itemized lines in the charge currency's minor unit, or null when they
     * cannot be shown exactly.
     *
     * @param  array<int, array{name?: ?string, sku?: ?string, quantity: int|string, convertedPrice: float|int|string, lineTotal: float|int|string}>  $items
     * @return array{items: array<int, array{name: string, sku: ?string, quantity: int, unitAmount: int, lineAmount: int}>, shippingAmount: int, discountAmount: int, totalAmount: int}|null
     */
    public static function lines(array $items, float $shipping, float $discount, int $chargedAmount, Currency $currency): ?array
    {
        if ($items === [] || count($items) > self::MAX_LINE_ITEMS) {
            return null;
        }

        $converter = app(CurrencyConverter::class);
        $toMinor = fn (float $value) => $converter->toMinorUnits(
            $converter->roundTo($value, $converter->cardDecimals($currency)),
            $currency
        );

        $lines = [];
        $subtotal = 0;
        foreach ($items as $item) {
            $quantity = (int) ($item['quantity'] ?? 0);
            $name = trim((string) ($item['name'] ?? ''));
            if ($quantity < 1 || $name === '') {
                return null;
            }
            $unitAmount = $toMinor((float) $item['convertedPrice']);
            $lineAmount = $toMinor((float) $item['lineTotal']);
            // The unit price must reproduce the calculated line total.
            if ($unitAmount * $quantity !== $lineAmount) {
                return null;
            }
            $lines[] = [
                'name' => mb_substr($name, 0, 250),
                'sku' => self::clean($item['sku'] ?? null),
                'quantity' => $quantity,
                'unitAmount' => $unitAmount,
                'lineAmount' => $lineAmount,
            ];
            $subtotal += $lineAmount;
        }

        $shippingAmount = $shipping > 0 ? $toMinor($shipping) : 0;
        $discountAmount = $discount > 0 ? $toMinor($discount) : 0;
        // A discount larger than the order is clamped to zero by checkout;
        // that total cannot be itemized exactly.
        if ($subtotal + $shippingAmount - $discountAmount !== $chargedAmount) {
            return null;
        }

        return [
            'items' => $lines,
            'shippingAmount' => $shippingAmount,
            'discountAmount' => $discountAmount,
            'totalAmount' => $chargedAmount,
        ];
    }

    /**
     * PaymentIntent `amount_details`: the products, shipping and order
     * discount, shown on the payment in the Stripe Dashboard. Arithmetic
     * validation is reported rather than enforced, so a Stripe-side check
     * can never fail the payment itself.
     */
    public static function amountDetails(?array $lines, ?array $shippingAddress): ?array
    {
        if ($lines === null) {
            return null;
        }

        $lineItems = array_map(fn (array $line) => array_filter([
            'product_name' => $line['name'],
            'product_code' => $line['sku'] !== null ? mb_substr($line['sku'], 0, self::MAX_PRODUCT_CODE) : null,
            'quantity' => $line['quantity'],
            'unit_cost' => $line['unitAmount'],
        ], fn ($value) => $value !== null), $lines['items']);

        return array_filter([
            'line_items' => $lineItems,
            'shipping' => $lines['shippingAmount'] > 0 || $shippingAddress !== null
                ? array_filter([
                    'amount' => $lines['shippingAmount'],
                    'to_postal_code' => $shippingAddress['address']['postal_code'] ?? null,
                ], fn ($value) => $value !== null)
                : null,
            'discount_amount' => $lines['discountAmount'] > 0 ? $lines['discountAmount'] : null,
            'enforce_arithmetic_validation' => false,
        ], fn ($value) => $value !== null);
    }

    /**
     * Checkout Session `line_items`: one per product plus a separate
     * shipping line. A discount cannot be a negative line: it is applied as
     * the session's discount (checkoutSessionDiscount), so the products
     * stay itemized.
     *
     * @return array<int, array<string, mixed>>|null
     */
    public static function checkoutSessionLineItems(?array $lines, string $currencyCode): ?array
    {
        if ($lines === null) {
            return null;
        }
        $currency = strtolower($currencyCode);
        $lineItems = [];
        foreach ($lines['items'] as $line) {
            $lineItems[] = [
                'price_data' => [
                    'currency' => $currency,
                    'unit_amount' => $line['unitAmount'],
                    'product_data' => array_filter([
                        'name' => $line['name'],
                        'metadata' => $line['sku'] !== null ? ['sku' => $line['sku']] : null,
                    ], fn ($value) => $value !== null),
                ],
                'quantity' => $line['quantity'],
            ];
        }
        if ($lines['shippingAmount'] > 0) {
            $lineItems[] = [
                'price_data' => [
                    'currency' => $currency,
                    'unit_amount' => $lines['shippingAmount'],
                    'product_data' => ['name' => 'Shipping'],
                ],
                'quantity' => 1,
            ];
        }

        return $lineItems;
    }

    /** The order discount (minor units) the Checkout Session lines leave out; 0 without one. */
    public static function checkoutSessionDiscount(?array $lines): int
    {
        return $lines !== null ? max(0, (int) $lines['discountAmount']) : 0;
    }

    private static function clean(mixed $value): ?string
    {
        if (!is_string($value) && !is_numeric($value)) {
            return null;
        }
        $value = trim((string) $value);

        return $value !== '' ? $value : null;
    }
}
