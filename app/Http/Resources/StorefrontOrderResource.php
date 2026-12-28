<?php

namespace App\Http\Resources;

use App\Support\StorefrontOrderAccess;
use Illuminate\Http\Request;

/**
 * OrderResource for the storefront (a shopper reading their own order).
 *
 * Same shape as OrderResource, without the fields that belong to the
 * merchant only: staff notes (kept as null), the shopper's IP address,
 * payment internals (internal payment id, Stripe payment intent / session id,
 * risk score and level), internal ids of the billing record, the merchant's
 * notes about the customer, and catalog cost / tax configuration of products.
 *
 * The dashboard keeps using OrderResource unchanged.
 */
class StorefrontOrderResource extends OrderResource
{
    /** Order keys the storefront never receives. */
    private const HIDDEN_ORDER_KEYS = ['ipAddress', 'availableActions', 'isArchived', 'fraudStatus', 'fraudStatusLabel', 'isHighRisk'];

    /** Payment keys the storefront never receives. */
    private const HIDDEN_PAYMENT_KEYS = ['id', 'payment_intent_id', 'risk_score', 'risk_level', 'paymentMethod', 'description', 'fraudStatus', 'fraudStatusLabel', 'isHighRisk'];

    /** Billing-information keys the storefront never receives (internal ids). */
    private const HIDDEN_BILLING_KEYS = ['id', 'storeId', 'customerId', 'userId'];

    /** Customer keys the storefront never receives (merchant notes). */
    private const HIDDEN_CUSTOMER_KEYS = ['notes'];

    /** Product keys the storefront never receives (merchant-only catalog data). */
    private const HIDDEN_PRODUCT_KEYS = ['costPrice', 'taxClass', 'taxProviderCode', 'stopProcessingRules'];

    public function toArray(Request $request): array
    {
        return self::sanitizeOrder(parent::toArray($request), $request);
    }

    /**
     * Strip merchant-only fields from an order array (OrderResource shape or
     * any storefront order payload with the same keys).
     */
    public static function sanitizeOrder(array $data, ?Request $request = null): array
    {
        $request ??= request();

        if (array_key_exists('staffNotes', $data)) {
            $data['staffNotes'] = null;
        }
        foreach (self::HIDDEN_ORDER_KEYS as $key) {
            unset($data[$key]);
        }

        if (isset($data['payment'])) {
            $payment = self::plain($data['payment'], $request);
            if (is_array($payment)) {
                foreach (self::HIDDEN_PAYMENT_KEYS as $key) {
                    unset($payment[$key]);
                }
                // camelCase only (paymentStatus replaces payment_status).
                if (array_key_exists('payment_status', $payment)) {
                    $payment['paymentStatus'] = $payment['payment_status'];
                    unset($payment['payment_status']);
                }
            }
            $data['payment'] = $payment;
        }

        if (isset($data['billingInformation'])) {
            $data['billingInformation'] = self::sanitizeBillingInformation(self::plain($data['billingInformation'], $request));
        }

        if (isset($data['customer'])) {
            $data['customer'] = self::sanitizeCustomer(self::plain($data['customer'], $request));
        }

        if (isset($data['products'])) {
            $products = self::plain($data['products'], $request);
            if (is_array($products)) {
                $products = array_map(
                    fn ($product) => self::sanitizeProduct(self::plain($product, $request)),
                    $products
                );
            }
            $data['products'] = $products;
        }

        return $data;
    }

    public static function sanitizeProduct(mixed $product): mixed
    {
        if (!is_array($product)) {
            return $product;
        }
        foreach (self::HIDDEN_PRODUCT_KEYS as $key) {
            unset($product[$key]);
        }

        return $product;
    }

    public static function sanitizeCustomer(mixed $customer): mixed
    {
        if (!is_array($customer)) {
            return $customer;
        }
        foreach (self::HIDDEN_CUSTOMER_KEYS as $key) {
            unset($customer[$key]);
        }
        if (isset($customer['billingInformation']) && is_array($customer['billingInformation'])) {
            $customer['billingInformation'] = array_map(
                fn ($row) => self::sanitizeBillingInformation(self::plain($row, request())),
                $customer['billingInformation']
            );
        }

        return $customer;
    }

    public static function sanitizeBillingInformation(mixed $billing): mixed
    {
        if (!is_array($billing)) {
            return $billing;
        }
        foreach (self::HIDDEN_BILLING_KEYS as $key) {
            unset($billing[$key]);
        }

        return $billing;
    }

    /** Resolve nested resources / collections / arrayables to plain arrays. */
    private static function plain(mixed $value, Request $request): mixed
    {
        if ($value instanceof \Illuminate\Http\Resources\MissingValue) {
            return $value;
        }
        if ($value instanceof \Illuminate\Http\Resources\Json\JsonResource) {
            $value = $value->resolve($request);
        } elseif ($value instanceof \Illuminate\Contracts\Support\Arrayable) {
            $value = $value->toArray();
        }

        return is_array($value)
            ? array_map(fn ($item) => ($item instanceof \Illuminate\Http\Resources\Json\JsonResource || $item instanceof \Illuminate\Contracts\Support\Arrayable)
                ? self::plain($item, $request)
                : $item, $value)
            : $value;
    }

    /** ISO-8601 helper shared by storefront order payloads. */
    public static function iso(mixed $value): ?string
    {
        return StorefrontOrderAccess::iso($value);
    }
}
