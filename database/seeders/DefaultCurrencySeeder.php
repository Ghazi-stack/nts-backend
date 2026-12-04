<?php

namespace Database\Seeders;

use App\Casts\MoneyDecimal;
use App\Models\Currency;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Default currency for one tenant store: USD as the default and
 * transactional currency (rate 1, 2 decimals, default for US shoppers).
 *
 * Runs against the current `tenant` connection (never central) and must
 * receive the tenant store ID, stores.legacy_store_id; stores.id is never
 * used. A store that already has any currency keeps its own settings:
 * nothing is inserted or changed. Safe to run repeatedly and concurrently:
 * the (store_id, code) unique key stops a second USD row.
 *
 * Used by tenant provisioning, `php artisan currencies:ensure-default-usd`
 * and `php artisan app:migrate-all-tenants`.
 */
class DefaultCurrencySeeder extends Seeder
{
    public const CREATED = 'created';
    public const EXISTS = 'exists';
    public const NO_TABLE = 'no_table';

    public const CODE = 'USD';

    /** @return string self::CREATED, self::EXISTS or self::NO_TABLE */
    public function run(?int $storeId = null): string
    {
        if (!$storeId || $storeId < 1) {
            throw new RuntimeException('Tenant store ID (legacy_store_id) is required for currency seeding.');
        }

        $connection = DB::connection('tenant');
        $schema = Schema::connection('tenant');

        if (!$schema->hasTable('currencies')) {
            return self::NO_TABLE;
        }

        // Any currency of this store (enabled or not) means it is configured.
        if ($connection->table('currencies')->where('store_id', $storeId)->exists()) {
            return self::EXISTS;
        }

        $now = now();
        $row = [
            'store_id'              => $storeId,
            'code'                  => self::CODE,
            'name'                  => 'US Dollars',
            'symbol'                => '$',
            'symbol_location'       => 'left',
            'decimal_token'         => '.',
            'thousands_token'       => ',',
            'decimal_places'        => 2,
            'exchange_rate'         => '1.000000',
            'is_default'            => 1,
            'is_transactional'      => 1,
            'auto_update'           => 0,
            'default_for_countries' => json_encode(['US']),
            'enabled'               => 1,
            'created_at'            => $now,
            'updated_at'            => $now,
        ];

        // Rate tracking columns exist once 2026_12_01_000004 has run.
        $rateColumns = [
            'rate_source'          => Currency::RATE_SOURCE_MANUAL,
            'rate_updated_at'      => $now,
            'rate_last_attempt_at' => null,
            'rate_last_error'      => null,
        ];
        foreach ($rateColumns as $column => $value) {
            if ($schema->hasColumn('currencies', $column)) {
                $row[$column] = $value;
            }
        }

        $inserted = $connection->table('currencies')->insertOrIgnore($row);

        // Query builder writes skip model events: drop cached precision.
        MoneyDecimal::flushCache();

        $this->command?->info(sprintf(
            'Default currency for store %d: %s.',
            $storeId,
            $inserted > 0 ? 'USD created' : 'already present (skipped)'
        ));

        return $inserted > 0 ? self::CREATED : self::EXISTS;
    }
}
