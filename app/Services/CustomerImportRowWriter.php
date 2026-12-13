<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Writes one row of the mapped customer import (Customers > Import).
 *
 * Matching: with the Bulk Edit template and a "Customer ID" value, by ID;
 * otherwise by email address (case-insensitive), always inside the store.
 * A matched customer is updated only when "overwriteExisting" is on, else
 * the row is skipped. Updates change only mapped fields with a value: a
 * blank cell keeps the stored value.
 *
 * Addresses are added, never deleted: an address equal to one the customer
 * already has (line 1, line 2, city, zip, country) is not added again.
 *
 * A password creates or updates the customer's storefront login (tenant
 * users table), as POST /customers does. No email is sent.
 */
class CustomerImportRowWriter
{
    private const ADDRESS_KEYS = [
        'address first name' => 'firstName',
        'address last name'  => 'lastName',
        'address company'    => 'company',
        'address line 1'     => 'line1',
        'address line 2'     => 'line2',
        'city/suburb'        => 'city',
        'city'               => 'city',
        'state abbreviation' => 'state',
        'state/province'     => 'state',
        'state'              => 'state',
        'zip/postcode'       => 'zip',
        'zip'                => 'zip',
        'country'            => 'country',
        'address phone'      => 'phone',
        'address type'       => 'type',
    ];

    /** Customer columns limited to 255 characters (zip is 20). */
    private const MAX_LENGTH = 255;

    /**
     * @param  array{fieldMap: array<string, int|null>, overwriteExisting?: bool, bulkEditTemplate?: bool}  $options
     */
    public function __construct(private int $storeId, private array $options)
    {
    }

    /**
     * @param  array<int, mixed>  $cells  row cells by column index
     * @param  bool  $writtenBefore  a retried chunk already imported this row
     * @return array{outcome: string, action: ?string, error: ?string, warnings: array<int, string>}
     */
    public function write(array $cells, bool $writtenBefore = false): array
    {
        // A hash is shared only within one row (customer and its login).
        $this->lastPasswordHash = null;
        $values = $this->values($cells);
        $warnings = [];

        // Matched case-insensitively; stored as written.
        $email = isset($values['email']) ? mb_strtolower($values['email']) : null;
        if ($email !== null) {
            if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                return $this->failed('"' . $values['email'] . '" is not a valid email address.');
            }
        }

        $useId = ($this->options['bulkEditTemplate'] ?? false) && ($values['customerId'] ?? null) !== null;
        if ($useId) {
            if (!ctype_digit($values['customerId'])) {
                return $this->failed('Customer ID "' . $values['customerId'] . '" is not a number.');
            }
            $customer = Customer::where('store_id', $this->storeId)->whereKey((int) $values['customerId'])->first();
            if (!$customer) {
                return $this->failed('No customer with ID ' . $values['customerId'] . ' in this store.');
            }
        } elseif ($email !== null) {
            $customer = $this->byEmail($email);
        } else {
            return $this->failed('Email Address is required.');
        }

        if ($customer && !($this->options['overwriteExisting'] ?? false) && !$writtenBefore) {
            return [
                'outcome'  => 'skipped',
                'action'   => null,
                'error'    => 'Customer ' . ($customer->email ?: '#' . $customer->id) . ' already exists. Turn on "Override existing records" to update it.',
                'warnings' => [],
            ];
        }

        if ($customer && $email !== null && mb_strtolower((string) $customer->email) !== $email) {
            $other = $this->byEmail($email);
            if ($other && $other->id !== $customer->id) {
                return $this->failed('Another customer of this store already uses ' . $email . '.');
            }
        }

        // A matched customer keeps its email unless the row changes it.
        $newEmail = $email !== null && (!$customer || mb_strtolower((string) $customer->email) !== $email)
            ? $values['email'] : null;

        try {
            $columns = $this->columns($values, $newEmail);
        } catch (\InvalidArgumentException $e) {
            return $this->failed($e->getMessage());
        }

        $addresses = $this->addresses($values, $warnings);

        $action = DB::connection('tenant')->transaction(function () use ($customer, $columns, $values, $addresses, &$warnings) {
            if ($customer) {
                if ($columns !== []) {
                    $customer->fill($columns)->save();
                }
                $action = 'updated';
            } else {
                $customer = Customer::create($columns + ['store_id' => $this->storeId]);
                $action = 'created';
            }
            $emailChanged = $action === 'updated' && $customer->wasChanged('email');

            if (($values['password'] ?? null) !== null) {
                $this->saveLogin($customer, $values['password'], $warnings);
            } elseif ($emailChanged) {
                $this->syncLoginEmail($customer, $warnings);
            }
            $this->saveAddresses($customer, $addresses);

            return $action;
        });

        return ['outcome' => 'imported', 'action' => $action, 'error' => null, 'warnings' => $warnings];
    }

    // ------------------------------------------------------------ values

    /** @return array<string, string> mapped, supported fields with a non-blank value */
    private function values(array $cells): array
    {
        $values = [];
        foreach ($this->options['fieldMap'] as $field => $index) {
            if ($index === null || !\App\Support\CustomerImportFields::isSupported($field)) {
                continue;
            }
            $value = $cells[$index] ?? null;
            if (is_bool($value)) {
                $value = $value ? '1' : '0';
            }
            $value = trim((string) $value);
            if ($value !== '') {
                $values[$field] = $value;
            }
        }

        return $values;
    }

    /**
     * Customer columns from the row (snake_case: the database).
     *
     * @throws \InvalidArgumentException a value the row cannot be written with
     */
    private function columns(array $values, ?string $email): array
    {
        $columns = [];
        $text = [
            'firstName'     => 'first_name',
            'lastName'      => 'last_name',
            'company'       => 'company_name',
            'phone'         => 'phone',
            'customerGroup' => 'customer_group',
            'taxExemptCode' => 'tax_exempt_code',
        ];
        foreach ($text as $field => $column) {
            if (isset($values[$field])) {
                if (mb_strlen($values[$field]) > self::MAX_LENGTH) {
                    throw new \InvalidArgumentException($this->label($field) . ' is longer than ' . self::MAX_LENGTH . ' characters.');
                }
                $columns[$column] = $values[$field];
            }
        }
        if ($email !== null) {
            if (mb_strlen($email) > self::MAX_LENGTH) {
                throw new \InvalidArgumentException('Email Address is longer than ' . self::MAX_LENGTH . ' characters.');
            }
            $columns['email'] = $email;
        }
        if (isset($values['notes'])) {
            $columns['notes'] = $values['notes'];
        }
        if (isset($values['storeCredit'])) {
            $credit = preg_replace('/[\s,]|^[^\d\-.]+/u', '', $values['storeCredit']);
            if (!is_numeric($credit) || (float) $credit < 0) {
                throw new \InvalidArgumentException('Store Credit "' . $values['storeCredit'] . '" is not a valid amount.');
            }
            $columns['store_credit'] = round((float) $credit, 2);
        }
        foreach (['receiveReviewEmails' => 'receive_review_emails', 'forcePasswordReset' => 'force_password_reset'] as $field => $column) {
            if (isset($values[$field])) {
                $bool = self::toBool($values[$field]);
                if ($bool === null) {
                    throw new \InvalidArgumentException($this->label($field) . ' must be Y or N, not "' . $values[$field] . '".');
                }
                $columns[$column] = $bool;
            }
        }
        if (isset($values['password'])) {
            if (mb_strlen($values['password']) < 7) {
                throw new \InvalidArgumentException('Customer Password must be at least 7 characters.');
            }
            // As the original import: the customer row keeps the hash too.
            $columns['password'] = $this->passwordHash($values['password']);
        }

        return $columns;
    }

    public static function toBool(string $value): ?bool
    {
        return match (mb_strtolower(trim($value))) {
            'y', 'yes', 'true', '1', 'on' => true,
            'n', 'no', 'false', '0', 'off' => false,
            default => null,
        };
    }

    // --------------------------------------------------------- addresses

    /** @return array<int, array<string, string>> */
    private function addresses(array $values, array &$warnings): array
    {
        $list = [];
        if (isset($values['addresses'])) {
            foreach (self::parseAddresses($values['addresses']) as $address) {
                $list[] = $address;
            }
        }

        $single = [];
        foreach ([
            'addressFirstName' => 'firstName', 'addressLastName' => 'lastName', 'addressCompany' => 'company',
            'addressLine1' => 'line1', 'addressLine2' => 'line2', 'addressCity' => 'city', 'addressState' => 'state',
            'addressZip' => 'zip', 'addressCountry' => 'country', 'addressPhone' => 'phone', 'addressType' => 'type',
        ] as $field => $key) {
            if (isset($values[$field])) {
                $single[$key] = $values[$field];
            }
        }
        if ($single !== []) {
            $list[] = $single;
        }

        $kept = [];
        foreach ($list as $number => $address) {
            if (($address['line1'] ?? '') === '') {
                $warnings[] = 'Address ' . ($number + 1) . ' was not imported: it has no Address Line 1.';
                continue;
            }
            $kept[] = $address;
        }

        return $kept;
    }

    /**
     * "Address First Name: Jo, Address Line 1: 1 Main St, City/Suburb: X|..."
     * (CustomerExport and BigCommerce's Bulk Edit export). A value may hold
     * commas: a part only starts at ", <known key>:".
     *
     * @return array<int, array<string, string>>
     */
    public static function parseAddresses(string $cell): array
    {
        $keys = implode('|', array_map(fn ($k) => preg_quote($k, '/'), array_keys(self::ADDRESS_KEYS)));
        $addresses = [];
        foreach (preg_split('/\s*\|\s*/', $cell) as $chunk) {
            if (trim($chunk) === '') {
                continue;
            }
            $parts = preg_split('/,\s*(?=(?:' . $keys . ')\s*:)/i', $chunk);
            $address = [];
            foreach ($parts as $part) {
                if (!preg_match('/^\s*(' . $keys . ')\s*:\s*(.*)$/is', $part, $m)) {
                    continue;
                }
                $value = trim($m[2]);
                if ($value !== '') {
                    $address[self::ADDRESS_KEYS[mb_strtolower($m[1])]] = $value;
                }
            }
            if ($address !== []) {
                $addresses[] = $address;
            }
        }

        return $addresses;
    }

    private function saveAddresses(Customer $customer, array $addresses): void
    {
        if ($addresses === []) {
            return;
        }

        $existing = CustomerAddress::where('store_id', $this->storeId)->where('customer_id', $customer->id)->get();
        $hasDefault = $existing->contains(fn ($a) => (bool) $a->is_default);
        $seen = $existing->map(fn ($a) => $this->addressKey([
            'line1' => $a->address_line_1, 'line2' => $a->address_line_2, 'city' => $a->city,
            'zip' => $a->zip, 'country' => $a->country,
        ]))->flip()->all();

        $first = null;
        foreach ($addresses as $address) {
            $key = $this->addressKey($address);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            $created = CustomerAddress::create([
                'store_id'       => $this->storeId,
                'customer_id'    => $customer->id,
                'first_name'     => $address['firstName'] ?? (string) ($customer->first_name ?? ''),
                'last_name'      => $address['lastName'] ?? (string) ($customer->last_name ?? ''),
                'company_name'   => $address['company'] ?? $customer->company_name,
                'phone_number'   => $address['phone'] ?? $customer->phone,
                'address_line_1' => $address['line1'],
                'address_line_2' => $address['line2'] ?? '',
                'city'           => $address['city'] ?? '',
                'state'          => $address['state'] ?? '',
                'zip'            => $address['zip'] ?? '',
                'country'        => $address['country'] ?? '',
                'is_default'     => !$hasDefault && $first === null,
                'type'           => $address['type'] ?? 'shipping',
            ]);
            $first ??= $created;
        }

        // As POST /customers: the customer row carries its first address.
        if ($first && blank($customer->address)) {
            $customer->fill([
                'address'        => $first->address_line_1,
                'address_line_2' => $customer->address_line_2 ?: ($first->address_line_2 ?: null),
                'city'           => $customer->city ?: ($first->city ?: null),
                'state'          => $customer->state ?: ($first->state ?: null),
                'zip'            => $customer->zip ?: (mb_substr((string) $first->zip, 0, 20) ?: null),
                'country'        => $customer->country ?: ($first->country ?: null),
            ])->save();
        }
    }

    private function addressKey(array $address): string
    {
        return implode('|', array_map(
            fn ($part) => mb_strtolower(trim((string) ($address[$part] ?? ''))),
            ['line1', 'line2', 'city', 'zip', 'country']
        ));
    }

    // ------------------------------------------------------------- login

    /** @var array{0: string, 1: string}|null the last password and its hash */
    private ?array $lastPasswordHash = null;

    /**
     * bcrypt is slow on purpose (tens of milliseconds). The customer row and
     * its storefront login take the same password: hash it once and use the
     * hash for both.
     */
    private function passwordHash(string $password): string
    {
        if ($this->lastPasswordHash === null || !hash_equals($this->lastPasswordHash[0], $password)) {
            $this->lastPasswordHash = [$password, Hash::make($password)];
        }

        return $this->lastPasswordHash[1];
    }

    /** The storefront login (tenant users), created or given the new password. */
    private function saveLogin(Customer $customer, string $password, array &$warnings): void
    {
        if (blank($customer->email)) {
            $warnings[] = 'The password was not set: the customer has no email address.';

            return;
        }

        $users = User::on('tenant');
        $user = (clone $users)->where('store_id', $this->storeId)->where('customer_id', $customer->id)->first()
            ?? (clone $users)->where('store_id', $this->storeId)->where('email', $customer->email)->first();

        if ($user && $user->customer_id !== null && (int) $user->customer_id !== (int) $customer->id) {
            $warnings[] = 'The password was not set: the login ' . $customer->email . ' belongs to another customer.';

            return;
        }

        $name = trim(($customer->first_name ?? '') . ' ' . ($customer->last_name ?? '')) ?: $customer->email;
        if ($user) {
            $user->forceFill([
                'customer_id' => $customer->id,
                'email'       => $customer->email,
                'password'    => $this->passwordHash($password),
            ])->save();

            return;
        }

        $users->create([
            'name'        => $name,
            'email'       => $customer->email,
            'password'    => $this->passwordHash($password),
            'customer_id' => $customer->id,
            'store_id'    => $this->storeId,
            'userRole'    => 2,
        ]);
    }

    /** A changed email address moves the customer's login with it. */
    private function syncLoginEmail(Customer $customer, array &$warnings): void
    {
        if (blank($customer->email)) {
            return;
        }
        $user = User::on('tenant')->where('store_id', $this->storeId)->where('customer_id', $customer->id)->first();
        if (!$user) {
            return;
        }
        $taken = User::on('tenant')->where('store_id', $this->storeId)->where('email', $customer->email)
            ->where('id', '!=', $user->id)->exists();
        if ($taken) {
            $warnings[] = 'The login email was not changed: ' . $customer->email . ' is used by another login.';

            return;
        }
        $user->forceFill(['email' => $customer->email])->save();
    }

    // ----------------------------------------------------------- helpers

    private function byEmail(string $email): ?Customer
    {
        return Customer::where('store_id', $this->storeId)
            ->whereRaw('LOWER(email) = ?', [$email])
            ->orderBy('id')
            ->first();
    }

    private function label(string $field): string
    {
        foreach (\App\Support\CustomerImportFields::catalogue() as $item) {
            if ($item['field'] === $field) {
                return $item['label'];
            }
        }

        return $field;
    }

    private function failed(string $error): array
    {
        return ['outcome' => 'failed', 'action' => null, 'error' => $error, 'warnings' => []];
    }
}
