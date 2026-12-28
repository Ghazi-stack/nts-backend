<?php

namespace App\Support;

use App\Models\CheckoutFormData;

/**
 * The billing address of a checkout whose "same as shipping" box is unticked:
 * place-order's billingAddress, else the one the checkout form saved
 * (checkout_form_data.billing_form_data) for this shopper or guest session.
 */
final class CheckoutBillingAddress
{
    private const FORM_KEYS = [
        'firstName'    => 'billingFirstName',
        'lastName'     => 'billingLastName',
        'companyName'  => 'billingCompany',
        'phone'        => 'billingPhone',
        'addressLine1' => 'billingAddress1',
        'addressLine2' => 'billingAddress2',
        'city'         => 'billingCity',
        'state'        => 'billingState',
        'zip'          => 'billingZip',
        'country'      => 'billingCountry',
    ];

    /**
     * @param  array<string, mixed>|null  $sent  billingAddress of the request
     * @return array<string, mixed>|null  orders.billing_address shape, null when there is none
     */
    public static function resolve(?array $sent, int $storeId, ?int $userId, ?string $sessionId, ?string $quoteToken, ?string $email): ?array
    {
        $address = null;
        if (trim((string) ($sent['addressLine1'] ?? '')) !== '') {
            $address = array_intersect_key($sent, self::FORM_KEYS);
        } elseif ($userId || $sessionId) {
            $form = self::savedForm($storeId, $userId, $sessionId, $quoteToken)?->billing_form_data;
            if (is_array($form) && trim((string) ($form['billingAddress1'] ?? '')) !== '') {
                $address = array_map(fn ($key) => $form[$key] ?? null, self::FORM_KEYS);
            }
        }
        if ($address === null) {
            return null;
        }

        $address += array_fill_keys(array_keys(self::FORM_KEYS), null);

        return [
            'name'  => trim($address['firstName'] . ' ' . $address['lastName']) ?: null,
            'email' => $sent['email'] ?? $email,
        ] + $address;
    }

    /** The email a guest entered at checkout (checkout_form_data), lowercase; null before that step. */
    public static function guestEmail(int $storeId, ?string $sessionId, ?string $quoteToken): ?string
    {
        $form = $sessionId ? self::savedForm($storeId, null, $sessionId, $quoteToken)?->shipping_form_data : null;
        $email = is_array($form) && is_string($form['email'] ?? null) ? strtolower(trim($form['email'])) : '';

        return $email !== '' ? $email : null;
    }

    private static function savedForm(int $storeId, ?int $userId, ?string $sessionId, ?string $quoteToken): ?CheckoutFormData
    {
        return CheckoutFormData::query()
            ->where('store_id', $storeId)
            ->when(
                $userId,
                fn ($query) => $query->where('user_id', $userId),
                fn ($query) => $query->whereNull('user_id')->whereIn('session_id', GuestSession::spellings($sessionId))
            )
            ->when(
                $quoteToken,
                fn ($query) => $query->where('quote_token', $quoteToken),
                fn ($query) => $query->whereNull('quote_token')
            )
            ->latest('updated_at')->latest('id')
            ->first();
    }
}
