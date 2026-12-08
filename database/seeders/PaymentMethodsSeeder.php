<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class PaymentMethodsSeeder extends Seeder
{
    public function run(?int $storeId = null): void
    {
        if (!$storeId) {
            throw new \RuntimeException(
                'Tenant store ID is required for payment method seeding.'
            );
        }

        // Methods temporarily left out of the defaults
        // (config payment_methods.excludedDefaults, e.g. PayPal) are never
        // created, however often this seeder runs.
        $methods = array_values(array_filter(
            self::definitions(),
            fn (array $method) => !in_array($method['method_code'], self::excludedCodes(), true)
        ));

        $now = now();

        $records = [];

        foreach ($methods as $method) {
            $records[] = array_merge($method, self::defaultState(), [
                'store_id' => $storeId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        if ($records === []) {
            return;
        }

        DB::connection('tenant')
            ->table('store_payment_methods')
            ->insertOrIgnore($records);
    }

    /** Method codes this seeder does not create (config payment_methods.excludedDefaults). */
    public static function excludedCodes(): array
    {
        return array_values(array_map('strval', (array) config('payment_methods.excludedDefaults', [])));
    }

    /** The values every seeded row starts with. */
    public static function defaultState(): array
    {
        return [
            'is_enabled' => false,
            'is_configured' => false,
            'available_countries' => null,
            'configuration' => null,
            'credentials' => null,
        ];
    }

    /**
     * Deletes this store's rows of excluded methods that are still exactly
     * as this seeder (and PaymentMethodsCurrencyBackfillSeeder) left them:
     * never enabled or configured, no configuration, credentials or country
     * limits, and no currency limits other than the wildcard. A row a
     * merchant changed in any way is kept. Orders and payments store the
     * method as text, so no history refers to these rows.
     *
     * @return array{removed: int[], kept: int[]} row IDs
     */
    public static function pruneExcludedDefaults(int $storeId, bool $dryRun = false): array
    {
        $codes = self::excludedCodes();
        if ($codes === []) {
            return ['removed' => [], 'kept' => []];
        }

        $rows = DB::connection('tenant')
            ->table('store_payment_methods')
            ->where('store_id', $storeId)
            ->whereIn('method_code', $codes)
            ->get();

        $removed = [];
        $kept = [];
        foreach ($rows as $row) {
            if (self::isUntouchedDefault($row)) {
                $removed[] = (int) $row->id;
            } else {
                $kept[] = (int) $row->id;
            }
        }

        if (!$dryRun && $removed !== []) {
            DB::connection('tenant')
                ->table('store_payment_methods')
                ->where('store_id', $storeId)
                ->whereIn('id', $removed)
                // Re-checked in the statement itself, so a row changed in
                // the meantime is never deleted.
                ->where('is_enabled', false)
                ->where('is_configured', false)
                ->whereNull('configuration')
                ->whereNull('credentials')
                ->whereNull('available_countries')
                ->delete();
        }

        return ['removed' => $removed, 'kept' => $kept];
    }

    private static function isUntouchedDefault(object $row): bool
    {
        $currencies = $row->available_currencies === null ? null : json_decode((string) $row->available_currencies, true);

        return !$row->is_enabled
            && !$row->is_configured
            && self::isEmptyJson($row->configuration)
            && ($row->credentials === null || $row->credentials === '')
            && self::isEmptyJson($row->available_countries)
            && ($currencies === null || $currencies === ['*']);
    }

    private static function isEmptyJson(mixed $value): bool
    {
        return $value === null || $value === '' || $value === 'null';
    }

    /** Every default method, including those currently excluded. */
    public static function definitions(): array
    {
        return [
            // Offline payment methods
            [
                'method_code' => 'bank_deposit',
                'category' => 'offline',
                'display_name' => 'Bank deposit',
            ],
            [
                'method_code' => 'cash_on_delivery',
                'category' => 'offline',
                'display_name' => 'Cash on delivery',
            ],
            [
                'method_code' => 'check',
                'category' => 'offline',
                'display_name' => 'Check',
            ],
            [
                'method_code' => 'money_order',
                'category' => 'offline',
                'display_name' => 'Money order',
            ],
            [
                'method_code' => 'pay_in_store',
                'category' => 'offline',
                'display_name' => 'Pay in-store',
            ],

            // Digital wallets
            [
                'method_code' => 'apple_pay',
                'category' => 'wallet',
                'display_name' => 'Apple Pay',
            ],
            [
                'method_code' => 'google_pay',
                'category' => 'wallet',
                'display_name' => 'Google Pay',
            ],

            // Online payment gateways
            [
                'method_code' => 'stripe',
                'category' => 'online',
                'display_name' => 'Stripe',
            ],
            // Temporarily excluded (config payment_methods.excludedDefaults).
            [
                'method_code' => 'paypal',
                'category' => 'online',
                'display_name' => 'PayPal',
            ],
        ];
    }
}