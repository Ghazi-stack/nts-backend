<?php

namespace App\Services;

use App\Models\CustomerAddress;
use Illuminate\Support\Facades\Validator;

/**
 * A customer's saved addresses (customer_addresses), with the rules of
 * POST customer-address/store: the store and customer own the row, an
 * identical address (same fields after trimming and lower-casing, type
 * included) is never saved twice, type is Residential or Commercial
 * (Residential by default) and isDefault makes it the only default address.
 *
 * Used by customer-address/store and by dashboard order creation
 * (isSaveAddressForBilling / isSaveAddressForShipping).
 */
class CustomerAddressBook
{
    /** customer-address/store validation of the address fields (camelCase keys). */
    public const RULES = [
        'firstName'    => 'required|string|max:100',
        'lastName'     => 'required|string|max:100',
        'companyName'  => 'nullable|string|max:255',
        'phoneNumber'  => 'nullable|string|max:30',
        'addressLine1' => 'required|string|max:255',
        'addressLine2' => 'nullable|string|max:255',
        'city'         => 'required|string|max:100',
        'state'        => 'nullable|string|max:100',
        'zip'          => 'nullable|string|max:30',
        'country'      => 'required|string|max:100',
        'isDefault'    => 'nullable|boolean',
        'type'         => 'nullable|in:Residential,Commercial',
    ];

    /**
     * Saves the address unless the customer already has an identical one.
     * $address: validated camelCase fields (RULES).
     *
     * @return array{0: CustomerAddress, 1: bool} the saved or existing
     *         address, and whether it was created
     */
    public function save(int $storeId, ?int $customerId, array $address): array
    {
        $isDefault = !empty($address['isDefault']);
        $duplicate = $this->findDuplicate($storeId, $customerId, $address);

        if ($duplicate) {
            if ($isDefault) {
                CustomerAddress::where('customer_id', $customerId)
                    ->where('store_id', $storeId)
                    ->where('id', '!=', $duplicate->id)
                    ->update(['is_default' => false]);

                if (!$duplicate->is_default) {
                    $duplicate->update(['is_default' => true]);
                }
            }

            return [$duplicate->fresh(), false];
        }

        if ($isDefault) {
            CustomerAddress::where('customer_id', $customerId)
                ->where('store_id', $storeId)
                ->update(['is_default' => false]);
        }

        $created = CustomerAddress::create([
            'store_id'       => $storeId,
            'customer_id'    => $customerId,
            'first_name'     => $address['firstName'],
            'last_name'      => $address['lastName'],
            'company_name'   => $address['companyName'] ?? null,
            'phone_number'   => $address['phoneNumber'] ?? null,
            'address_line_1' => $address['addressLine1'],
            'address_line_2' => $address['addressLine2'] ?? null,
            'city'           => $address['city'],
            'state'          => $address['state'] ?? null,
            'zip'            => $address['zip'] ?? null,
            'country'        => $address['country'],
            'is_default'     => $isDefault,
            'type'           => $address['type'] ?? 'Residential',
        ]);

        return [$created, true];
    }

    /**
     * An order's billing or shipping address saved to the customer's
     * addresses (order address keys: firstName, lastName, companyName,
     * phone, addressLine1, addressLine2, city, state, zip, country). It
     * becomes the default only when the customer has no address yet, so
     * existing addresses are never changed. An address customer-address/store
     * would refuse (a required field missing) is skipped; null then.
     *
     * @return array{0: CustomerAddress, 1: bool}|null
     */
    public function saveFromOrder(int $storeId, int $customerId, array $orderAddress): ?array
    {
        $address = [
            'firstName'    => self::text($orderAddress['firstName'] ?? null),
            'lastName'     => self::text($orderAddress['lastName'] ?? null),
            'companyName'  => self::text($orderAddress['companyName'] ?? null),
            'phoneNumber'  => self::text($orderAddress['phoneNumber'] ?? $orderAddress['phone'] ?? null),
            'addressLine1' => self::text($orderAddress['addressLine1'] ?? null),
            'addressLine2' => self::text($orderAddress['addressLine2'] ?? null),
            'city'         => self::text($orderAddress['city'] ?? null),
            'state'        => self::text($orderAddress['state'] ?? null),
            'zip'          => self::text($orderAddress['zip'] ?? null),
            'country'      => self::text($orderAddress['country'] ?? null),
        ];

        if (Validator::make($address, self::RULES)->fails()) {
            return null;
        }

        $address['isDefault'] = !CustomerAddress::where('store_id', $storeId)->where('customer_id', $customerId)->exists();

        return $this->save($storeId, $customerId, $address);
    }

    /** customer-address/store duplicate check: every field, trimmed and case-insensitive. */
    private function findDuplicate(int $storeId, ?int $customerId, array $address): ?CustomerAddress
    {
        $normalize = fn ($value) => strtolower(trim((string) ($value ?? '')));

        return CustomerAddress::query()
            ->where('store_id', $storeId)
            ->where('customer_id', $customerId)
            ->whereRaw('LOWER(TRIM(COALESCE(first_name, ""))) = ?', [$normalize($address['firstName'] ?? null)])
            ->whereRaw('LOWER(TRIM(COALESCE(last_name, ""))) = ?', [$normalize($address['lastName'] ?? null)])
            ->whereRaw('LOWER(TRIM(COALESCE(company_name, ""))) = ?', [$normalize($address['companyName'] ?? null)])
            ->whereRaw('LOWER(TRIM(COALESCE(phone_number, ""))) = ?', [$normalize($address['phoneNumber'] ?? null)])
            ->whereRaw('LOWER(TRIM(COALESCE(address_line_1, ""))) = ?', [$normalize($address['addressLine1'] ?? null)])
            ->whereRaw('LOWER(TRIM(COALESCE(address_line_2, ""))) = ?', [$normalize($address['addressLine2'] ?? null)])
            ->whereRaw('LOWER(TRIM(COALESCE(city, ""))) = ?', [$normalize($address['city'] ?? null)])
            ->whereRaw('LOWER(TRIM(COALESCE(state, ""))) = ?', [$normalize($address['state'] ?? null)])
            ->whereRaw('LOWER(TRIM(COALESCE(zip, ""))) = ?', [$normalize($address['zip'] ?? null)])
            ->whereRaw('LOWER(TRIM(COALESCE(country, ""))) = ?', [$normalize($address['country'] ?? null)])
            ->whereRaw('LOWER(TRIM(COALESCE(type, ""))) = ?', [$normalize($address['type'] ?? 'Residential')])
            ->first();
    }

    /** A trimmed string, or null for an empty or non-string value. */
    private static function text(mixed $value): ?string
    {
        if (!is_scalar($value)) {
            return null;
        }
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
