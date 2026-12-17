<?php

namespace App\Support;

/**
 * The customer fields a mapped customer import can fill (BigCommerce's
 * "Link Import Fields" step of Customers > Import), and the automatic
 * matching of spreadsheet columns to them.
 *
 * Field keys are the API contract (camelCase). Labels are BigCommerce's
 * customer CSV headings. Bulk-edit aliases apply only when the file was
 * exported with the Bulk Edit template; our own customer export
 * (CustomerExport) uses those headings, so it maps back to itself.
 */
final class CustomerImportFields
{
    /**
     * key => [label, aliases, bulk-edit aliases, supported, group].
     * Aliases are compared after ProductImportFields::normalizeHeading().
     */
    private const FIELDS = [
        'customerId'          => ['Customer ID', [], ['Customer ID'], true, 'customer'],
        'email'               => ['Email Address', ['email', 'e mail', 'email id'], ['Email'], true, 'customer'],
        'firstName'           => ['First Name', ['firstname', 'given name'], ['First Name'], true, 'customer'],
        'lastName'            => ['Last Name', ['lastname', 'surname', 'family name'], ['Last Name'], true, 'customer'],
        'company'             => ['Company', ['company name'], ['Company'], true, 'customer'],
        'phone'               => ['Phone', ['phone number', 'telephone', 'mobile'], ['Phone'], true, 'customer'],
        'notes'               => ['Notes', ['note', 'customer notes'], ['Notes'], true, 'customer'],
        'storeCredit'         => ['Store Credit', [], ['Store Credit'], true, 'customer'],
        'customerGroup'       => ['Customer Group', ['group'], ['Customer Group'], true, 'customer'],
        'password'            => ['Customer Password', ['password'], [], true, 'account'],
        'forcePasswordReset'  => ['Force Password Reset?', ['force password reset', 'force reset password'], [], true, 'account'],
        'receiveReviewEmails' => ['Receive Review/Abandoned Cart Emails?', ['receive review emails', 'receive abandoned cart emails', 'receive review abandoned cart emails'], ['Receive Review/Abandoned Cart Emails?'], true, 'account'],
        'taxExemptCode'       => ['Tax Exempt Category', ['tax exempt code', 'tax exempt'], ['Tax Exempt Category'], true, 'account'],
        'dateJoined'          => ['Date Joined', [], ['Date Joined'], false, 'customer'],
        // Every address of the customer in one cell, as the Bulk Edit
        // export writes it: "Address First Name: ..., Address Line 1: ...|...".
        'addresses'           => ['Addresses', [], ['Addresses'], true, 'address'],
        // One address in its own columns.
        'addressFirstName'    => ['Address First Name', ['address first name'], [], true, 'address'],
        'addressLastName'     => ['Address Last Name', ['address last name'], [], true, 'address'],
        'addressCompany'      => ['Address Company', [], [], true, 'address'],
        'addressLine1'        => ['Address Line 1', ['address', 'address 1', 'street', 'street address', 'address1'], [], true, 'address'],
        'addressLine2'        => ['Address Line 2', ['address 2', 'address2', 'apartment', 'suite'], [], true, 'address'],
        'addressCity'         => ['City/Suburb', ['city', 'suburb', 'town'], [], true, 'address'],
        'addressState'        => ['State/Province', ['state', 'province', 'state abbreviation', 'region'], [], true, 'address'],
        'addressZip'          => ['Zip/Postcode', ['zip', 'postcode', 'postal code', 'zip code'], [], true, 'address'],
        'addressCountry'      => ['Country', [], [], true, 'address'],
        'addressPhone'        => ['Address Phone', [], [], true, 'address'],
        'addressType'         => ['Address Type', [], [], true, 'address'],
    ];

    /** Fields that identify a customer: at least one must be mapped. */
    public const IDENTIFYING = ['email', 'customerId'];

    /** @return array<int, array{field: string, label: string, group: string, supported: bool}> */
    public static function catalogue(): array
    {
        $fields = [];
        foreach (self::FIELDS as $key => [$label, , , $supported, $group]) {
            $fields[] = ['field' => $key, 'label' => $label, 'group' => $group, 'supported' => $supported];
        }

        return $fields;
    }

    /** @return array<int, string> */
    public static function keys(): array
    {
        return array_keys(self::FIELDS);
    }

    public static function isSupported(string $field): bool
    {
        return (bool) (self::FIELDS[$field][3] ?? false);
    }

    /**
     * Column index for each field, matched by heading. A column is used for
     * one field at most; unmatched fields are null. "Customer ID" is matched
     * only with the Bulk Edit template: only then are rows matched by ID.
     *
     * @param  array<int, string>  $headings  column index => heading
     * @return array<string, int|null>
     */
    public static function autoMap(array $headings, bool $bulkEditTemplate = false): array
    {
        $byHeading = [];
        foreach ($headings as $index => $heading) {
            $normalized = ProductImportFields::normalizeHeading((string) $heading);
            if ($normalized !== '' && !isset($byHeading[$normalized])) {
                $byHeading[$normalized] = (int) $index;
            }
        }

        $map = array_fill_keys(self::keys(), null);
        $used = [];
        $take = function (string $field, array $candidates) use (&$map, &$used, $byHeading): void {
            if ($map[$field] !== null) {
                return;
            }
            foreach ($candidates as $candidate) {
                $index = $byHeading[ProductImportFields::normalizeHeading($candidate)] ?? null;
                if ($index !== null && !isset($used[$index])) {
                    $map[$field] = $index;
                    $used[$index] = true;

                    return;
                }
            }
        };

        if ($bulkEditTemplate) {
            foreach (self::FIELDS as $key => [, , $bulkAliases]) {
                $take($key, $bulkAliases);
            }
        }
        foreach (self::FIELDS as $key => [$label]) {
            if ($key !== 'customerId' || $bulkEditTemplate) {
                $take($key, [$label]);
            }
        }
        foreach (self::FIELDS as $key => [, $aliases]) {
            $take($key, $aliases);
        }

        foreach ($map as $field => $index) {
            if ($index !== null && !self::isSupported($field)) {
                $map[$field] = null;
            }
        }

        return $map;
    }
}
