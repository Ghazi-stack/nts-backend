<?php

namespace App\Services\Catalog;

use App\Models\Customer;

/**
 * Who prices are for in this request: the customer group and the currency of
 * price lists. On the storefront the group is the signed-in customer's; the
 * dashboard sets the customer of the order being made.
 */
class PriceContext
{
    private const GROUP = 'price_context_group';
    private const CURRENCY = 'price_context_currency';

    public static function forCustomer(?Customer $customer): void
    {
        request()->attributes->set(self::GROUP, trim((string) $customer?->customer_group));
    }

    /** The charge currency: records in it are used as they are, without conversion. */
    public static function useCurrency(?string $currencyCode): void
    {
        request()->attributes->set(self::CURRENCY, strtoupper((string) $currencyCode));
    }

    /** '' : no group. */
    public static function group(): string
    {
        $attributes = request()->attributes;
        if (!$attributes->has(self::GROUP)) {
            // Resolved again when the request later has a signed-in customer.
            return self::signedInGroup();
        }

        return (string) $attributes->get(self::GROUP);
    }

    public static function currency(): ?string
    {
        $code = request()->attributes->get(self::CURRENCY) ?: request()->query('currencyCode');

        return is_string($code) && preg_match('/^[A-Za-z]{3}$/', $code) ? strtoupper($code) : null;
    }

    private static function signedInGroup(): string
    {
        // A dashboard user is staff, not a customer.
        if (request()->is('api/dashboard/*')) {
            return '';
        }
        $user = auth('sanctum')->user();
        if (!$user) {
            // BigCommerce "Group for guests": shoppers who are not signed in.
            return \App\Services\Customers\CustomerGroups::guestName((int) current_store_id());
        }
        $attributes = request()->attributes;
        $key = 'price_context_user_' . $user->getKey();
        if (!$attributes->has($key)) {
            $storeId = current_store_id();
            $customer = $user->customer_id
                ? Customer::query()->where('store_id', $storeId)->find($user->customer_id)
                : Customer::query()->where('store_id', $storeId)->where('email', $user->email)->first();
            $attributes->set($key, trim((string) $customer?->customer_group));
        }

        return (string) $attributes->get($key);
    }
}
