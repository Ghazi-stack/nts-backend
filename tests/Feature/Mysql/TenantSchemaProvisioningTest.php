<?php

namespace Tests\Feature\Mysql;

use App\Services\TenantProvisioningService;
use Illuminate\Support\Facades\DB;
use PDO;
use Tests\Support\MysqlIntegrationTestCase;

/**
 * Regression coverage for fresh tenant provisioning on a real MySQL 8 server.
 *
 * MySQL 8.4 failed `2026_10_20_000002_create_consolidated_tenant_schema` with
 * SQLSTATE[HY000] 6125 "Missing unique key for constraint
 * 'carts_product_id_foreign' in referenced table 'products'".
 *
 * The provisioning test runs the real TenantProvisioningService. It creates
 * `tenant_*` databases and `tn_*` MySQL users on the opt-in test server and
 * drops exactly the ones it created. Never point NTS_MYSQL_TEST_PORT at a
 * shared or production server.
 *
 * @group mysql
 */
class TenantSchemaProvisioningTest extends MysqlIntegrationTestCase
{
    /** name => [table, column, referenced table, referenced column, ON DELETE] */
    private const EXPECTED_FOREIGN_KEYS = [
        'carts_product_id_foreign' => ['carts', 'product_id', 'products', 'id', 'CASCADE'],
        'carts_user_id_foreign' => ['carts', 'user_id', 'users', 'id', 'CASCADE'],
        'categories_parent_id_foreign' => ['categories', 'parent_id', 'categories', 'id', 'CASCADE'],
        'checkout_form_data_user_id_foreign' => ['checkout_form_data', 'user_id', 'users', 'id', 'SET NULL'],
        'coupon_usages_coupon_id_foreign' => ['coupon_usages', 'coupon_id', 'coupon_code', 'id', 'CASCADE'],
        'customer_addresses_customer_id_foreign' => ['customer_addresses', 'customer_id', 'customers', 'id', 'CASCADE'],
        'fedex_configurations_shipping_method_id_foreign' => ['fedex_configurations', 'shipping_method_id', 'shipping_methods', 'id', 'CASCADE'],
        'fedex_quote_logs_fedex_configuration_id_foreign' => ['fedex_quote_logs', 'fedex_configuration_id', 'fedex_configurations', 'id', 'CASCADE'],
        'order_timelines_order_id_foreign' => ['order_timelines', 'order_id', 'orders', 'id', 'CASCADE'],
        'product_extra_product_id_foreign' => ['product_extra', 'product_id', 'products', 'id', 'CASCADE'],
        'reviews_product_id_foreign' => ['reviews', 'product_id', 'products', 'id', 'CASCADE'],
        'reviews_user_id_foreign' => ['reviews', 'user_id', 'users', 'id', 'CASCADE'],
        'stripe_customers_user_id_foreign' => ['stripe_customers', 'user_id', 'users', 'id', 'CASCADE'],
        'transactional_email_phrases_template_id_foreign' => ['transactional_email_phrases', 'template_id', 'transactional_email_templates', 'id', 'CASCADE'],
    ];

    /** Unique keys the application relies on; checked by name and columns. */
    private const EXPECTED_UNIQUE_KEYS = [
        ['carts', 'PRIMARY', 'id'],
        ['checkout_form_data', 'PRIMARY', 'id'],
        ['reviews', 'PRIMARY', 'id'],
        ['products', 'PRIMARY', 'id'],
        ['products', 'products_store_id_sku_unique', 'store_id,sku'],
        ['users', 'PRIMARY', 'id'],
        ['users', 'users_email_store_unique', 'email,store_id'],
        ['customers', 'PRIMARY', 'id'],
        ['coupon_code', 'coupon_code_store_code_unique', 'store_id,couponCode'],
        ['payments', 'stripe_session_id', 'stripe_session_id'],
        ['payments', 'payments_stripe_checkout_session_id_unique', 'stripe_checkout_session_id'],
        ['stripe_checkout_sessions', 'stripe_checkout_sessions_reference_unique', 'reference'],
        ['stripe_checkout_sessions', 'stripe_checkout_sessions_session_unique', 'stripe_session_id'],
        ['personal_access_tokens', 'personal_access_tokens_token_unique', 'token'],
        ['url_settings', 'url_settings_store_id_entity_type_unique', 'store_id,entity_type'],
        // One saved-cards Stripe customer per shopper, account and mode.
        ['stripe_customers', 'stripe_customers_owner_account_unique', 'store_id,user_id,account_key,livemode'],
        // A Stripe Customer belongs to one shopper per account and mode.
        ['stripe_customers', 'stripe_customers_account_customer_unique', 'account_key,livemode,stripe_customer_id'],
    ];

    public function test_fresh_tenant_schema_has_primary_keys_unique_keys_and_foreign_keys(): void
    {
        $this->assertTenantSchemaIsComplete(self::TENANT_DB);
    }

    public function test_foreign_keys_are_enforced_on_the_fixed_tables(): void
    {
        $tenant = DB::connection('tenant');
        $userId = $tenant->table('users')->insertGetId(['name' => 'U', 'email' => 'u@example.test', 'password' => 'x', 'store_id' => 1]);
        $productId = $tenant->table('products')->insertGetId(['name' => 'P', 'store_id' => 1]);
        $cartId = $tenant->table('carts')->insertGetId(['store_id' => 1, 'user_id' => $userId, 'product_id' => $productId]);
        $reviewId = $tenant->table('reviews')->insertGetId(['store_id' => 1, 'user_id' => $userId, 'product_id' => $productId, 'rating' => 5]);
        $formId = $tenant->table('checkout_form_data')->insertGetId(['store_id' => 1, 'user_id' => $userId]);
        $this->assertGreaterThan(0, $cartId);
        $this->assertGreaterThan(0, $reviewId);
        $this->assertGreaterThan(0, $formId);

        try {
            $tenant->table('carts')->insert(['store_id' => 1, 'product_id' => $productId + 1000]);
            $this->fail('carts.product_id accepted a missing product.');
        } catch (\Illuminate\Database\QueryException $e) {
            $this->assertStringContainsString('carts_product_id_foreign', $e->getMessage());
        }

        $tenant->table('users')->where('id', $userId)->delete();
        $this->assertSame(0, $tenant->table('carts')->where('id', $cartId)->count(), 'carts_user_id_foreign must cascade.');
        $this->assertSame(0, $tenant->table('reviews')->where('id', $reviewId)->count(), 'reviews_user_id_foreign must cascade.');
        $this->assertNull($tenant->table('checkout_form_data')->where('id', $formId)->value('user_id'), 'checkout_form_data_user_id_foreign must set null.');
    }

    public function test_real_provisioning_workflow_installs_two_independent_fresh_tenants(): void
    {
        $created = [];
        $previousKey = getenv('TENANT_CREDENTIALS_KEY');
        $this->setEnv('TENANT_CREDENTIALS_KEY', base64_encode(random_bytes(32)));

        $root = config('database.connections.tenant');
        config([
            'database.connections.provisioner' => array_merge($root, ['database' => self::CENTRAL_DB]),
            // The Windows test host reaches the disposable Docker MySQL server
            // through its gateway address; tenant users remain scoped to each
            // generated database, but use '%' for this isolated test server.
            'database.connections.tenant.account_host' => '%',
        ]);
        DB::purge('provisioner');

        try {
            $stores = [];
            foreach (['nts-test-provision-a', 'nts-test-provision-b'] as $name) {
                $legacyStoreId = 100 + count($stores);
                $registryId = DB::connection('central')->table('stores')->insertGetId([
                    'name' => $name,
                    'legacy_store_id' => $legacyStoreId,
                    'provisioning_status' => 'pending',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                try {
                    $store = app(TenantProvisioningService::class)->provisionDatabase($registryId);
                } finally {
                    $row = DB::connection('central')->table('stores')->where('id', $registryId)->first();
                    if ($row && $row->tenant_database) {
                        $created[] = [$row->tenant_database, $row->db_username];
                    }
                }

                $this->assertSame('active', $store->provisioning_status);
                $this->assertMatchesRegularExpression('/^tenant_' . $registryId . '_[a-z0-9]{12}$/', $store->tenant_database);
                $stores[$registryId] = $store;
            }

            [$a, $b] = array_values($stores);
            $this->assertNotSame($a->tenant_database, $b->tenant_database);

            $baseline = $this->indexSnapshot(self::TENANT_DB);
            foreach ($stores as $registryId => $store) {
                $this->assertTenantSchemaIsComplete($store->tenant_database);
                $this->assertSame($baseline, $this->indexSnapshot($store->tenant_database), "{$store->tenant_database} schema differs from a runner-built tenant.");

                // Seeders ran against this tenant only, scoped to its own store id.
                $this->assertSame(1, $this->scalar("SELECT COUNT(*) FROM `{$store->tenant_database}`.`roles` WHERE user_role_id = 2"));
                $this->assertGreaterThan(0, $this->scalar("SELECT COUNT(*) FROM `{$store->tenant_database}`.`store_payment_methods` WHERE store_id = ?", [$store->legacy_store_id]));
                $this->assertSame(0, $this->scalar("SELECT COUNT(*) FROM `{$store->tenant_database}`.`store_payment_methods` WHERE store_id <> ?", [$store->legacy_store_id]));

                $urlDefaults = $this->rows("SELECT entity_type, format_type, custom_format FROM `{$store->tenant_database}`.`url_settings` WHERE store_id = ? ORDER BY entity_type", [$store->legacy_store_id]);
                $this->assertSame([
                    ['entity_type' => 'category', 'format_type' => 'seo_optimized_short', 'custom_format' => '/%categoryname%/'],
                    ['entity_type' => 'product', 'format_type' => 'seo_optimized_short', 'custom_format' => '/%sku%/'],
                    ['entity_type' => 'webpage', 'format_type' => 'seo_optimized_short', 'custom_format' => '/%pagename%'],
                ], array_map(fn ($row) => [
                    'entity_type' => $row->entity_type,
                    'format_type' => $row->format_type,
                    'custom_format' => $row->custom_format,
                ], $urlDefaults));

                // Default localization settings: one row, this store only, all three categories.
                $localization = $this->rows("SELECT * FROM `{$store->tenant_database}`.`localization_settings`");
                $this->assertCount(1, $localization);
                $this->assertSame((int) $store->legacy_store_id, (int) $localization[0]->store_id);
                $this->assertEquals(\App\Models\LocalizationSetting::defaultSettings()['country'], json_decode($localization[0]->country, true));
                $this->assertEquals(\App\Models\LocalizationSetting::defaultSettings()['physical_dimensions'], json_decode($localization[0]->physical_dimensions, true));
                $this->assertEquals(\App\Models\LocalizationSetting::defaultSettings()['date_timezone'], json_decode($localization[0]->date_timezone, true));

                // Default USD currency in this tenant, for its own store ID (legacy_store_id, not stores.id).
                $currencies = $this->rows("SELECT * FROM `{$store->tenant_database}`.`currencies`");
                $this->assertCount(1, $currencies);
                $usd = (object) $currencies[0];
                $this->assertSame((int) $store->legacy_store_id, (int) $usd->store_id);
                $this->assertNotSame((int) $registryId, (int) $usd->store_id);
                $this->assertSame(['USD', 'US Dollars', '$', 'left', '.', ',', 2, '1.000000', 'manual', 1, 1, 0, 1], [
                    $usd->code, $usd->name, $usd->symbol, $usd->symbol_location, $usd->decimal_token, $usd->thousands_token,
                    (int) $usd->decimal_places, (string) $usd->exchange_rate, $usd->rate_source,
                    (int) $usd->is_default, (int) $usd->is_transactional, (int) $usd->auto_update, (int) $usd->enabled,
                ]);
                $this->assertSame(['US'], json_decode($usd->default_for_countries, true));
                $this->assertNotNull($usd->rate_updated_at);
                $this->assertNull($usd->rate_last_attempt_at);
                $this->assertNull($usd->rate_last_error);
            }

            // Never created in the central database.
            $centralHasCurrencies = $this->scalar(
                "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'currencies'",
                [self::CENTRAL_DB]
            ) > 0;
            if ($centralHasCurrencies) {
                $legacyIds = array_map(fn ($store) => (int) $store->legacy_store_id, array_values($stores));
                $this->assertSame(0, $this->scalar(
                    'SELECT COUNT(*) FROM `' . self::CENTRAL_DB . '`.`currencies` WHERE store_id IN (?, ?)',
                    $legacyIds
                ));
            }
        } finally {
            $this->dropProvisionedResources($created);
            $this->setEnv('TENANT_CREDENTIALS_KEY', $previousKey === false ? null : $previousKey);
        }
    }

    private function assertTenantSchemaIsComplete(string $schema): void
    {
        $withoutPrimaryKey = $this->column(
            "SELECT t.TABLE_NAME FROM information_schema.TABLES t
             LEFT JOIN information_schema.TABLE_CONSTRAINTS c
               ON c.TABLE_SCHEMA = t.TABLE_SCHEMA AND c.TABLE_NAME = t.TABLE_NAME AND c.CONSTRAINT_TYPE = 'PRIMARY KEY'
             WHERE t.TABLE_SCHEMA = ? AND t.TABLE_TYPE = 'BASE TABLE' AND c.CONSTRAINT_NAME IS NULL",
            [$schema]
        );
        $this->assertSame([], $withoutPrimaryKey, "{$schema}: tables without a primary key.");

        $notInnoDb = $this->column(
            "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = 'BASE TABLE' AND ENGINE <> 'InnoDB'",
            [$schema]
        );
        $this->assertSame([], $notInnoDb, "{$schema}: tables not using InnoDB.");

        $foreignKeys = [];
        foreach ($this->rows(
            "SELECT k.CONSTRAINT_NAME n, k.TABLE_NAME t, k.COLUMN_NAME c, k.REFERENCED_TABLE_NAME rt, k.REFERENCED_COLUMN_NAME rc, r.DELETE_RULE d
             FROM information_schema.KEY_COLUMN_USAGE k
             JOIN information_schema.REFERENTIAL_CONSTRAINTS r
               ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME AND r.TABLE_NAME = k.TABLE_NAME
             WHERE k.TABLE_SCHEMA = ? AND k.REFERENCED_TABLE_NAME IS NOT NULL",
            [$schema]
        ) as $fk) {
            $this->assertArrayNotHasKey($fk->n, $foreignKeys, "{$schema}: duplicate foreign key {$fk->n}.");
            $foreignKeys[$fk->n] = [$fk->t, $fk->c, $fk->rt, $fk->rc, $fk->d];
        }
        ksort($foreignKeys);
        $expected = self::EXPECTED_FOREIGN_KEYS;
        ksort($expected);
        $this->assertSame($expected, $foreignKeys, "{$schema}: foreign key set differs.");

        foreach (self::EXPECTED_UNIQUE_KEYS as [$table, $index, $columns]) {
            $actual = $this->column(
                'SELECT COLUMN_NAME FROM information_schema.STATISTICS
                 WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND INDEX_NAME = ? AND NON_UNIQUE = 0 ORDER BY SEQ_IN_INDEX',
                [$schema, $table, $index]
            );
            $this->assertSame($columns, implode(',', $actual), "{$schema}: unique key {$table}.{$index}.");
        }

        // Laravel strips every `.php` segment when deriving a migration name;
        // one historical source file has the deployed name `.php.php`.
        $migrationFiles = array_map(fn ($f) => str_replace('.php', '', basename($f)), glob(database_path('migrations/tenant/*.php')));
        $ran = $this->column("SELECT migration FROM `{$schema}`.`tenant_migrations`");
        sort($migrationFiles);
        sort($ran);
        $this->assertSame($migrationFiles, $ran, "{$schema}: not every tenant migration ran.");
    }

    /** @return list<string> table.index(non_unique):columns for every index, sorted. */
    private function indexSnapshot(string $schema): array
    {
        $rows = $this->rows(
            "SELECT TABLE_NAME t, INDEX_NAME i, NON_UNIQUE u, INDEX_TYPE y, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) c
             FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = ?
             GROUP BY TABLE_NAME, INDEX_NAME, NON_UNIQUE, INDEX_TYPE ORDER BY TABLE_NAME, INDEX_NAME",
            [$schema]
        );

        return array_map(fn ($r) => "{$r->t}.{$r->i}({$r->u},{$r->y}):{$r->c}", $rows);
    }

    private function dropProvisionedResources(array $created): void
    {
        $pdo = $this->rootPdo();
        foreach ($created as [$database, $username]) {
            if (preg_match('/^tenant_\d+_[a-z0-9]{12}$/', (string) $database)) {
                $pdo->exec("DROP DATABASE IF EXISTS `{$database}`");
            }
            if (preg_match('/^tn_[a-z0-9]{12}$/', (string) $username)) {
                $pdo->exec('DROP USER IF EXISTS ' . $pdo->quote($username) . '@' . $pdo->quote('%'));
            }
        }
    }

    private function rootPdo(): PDO
    {
        return new PDO(
            'mysql:host=127.0.0.1;port=' . getenv('NTS_MYSQL_TEST_PORT'),
            getenv('NTS_MYSQL_TEST_USER') ?: 'root',
            getenv('NTS_MYSQL_TEST_PASSWORD') ?: '',
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
    }

    private function rows(string $sql, array $bindings = []): array
    {
        $statement = $this->rootPdo()->prepare($sql);
        $statement->execute($bindings);

        return $statement->fetchAll(PDO::FETCH_OBJ);
    }

    private function column(string $sql, array $bindings = []): array
    {
        return array_map(fn ($row) => array_values((array) $row)[0], $this->rows($sql, $bindings));
    }

    private function scalar(string $sql, array $bindings = []): int
    {
        return (int) ($this->column($sql, $bindings)[0] ?? 0);
    }

    private function setEnv(string $name, ?string $value): void
    {
        if ($value === null) {
            putenv($name);
            unset($_ENV[$name], $_SERVER[$name]);
            $this->syncConfig($name, null);

            return;
        }
        putenv("{$name}={$value}");
        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
        $this->syncConfig($name, $value);
    }

    // TenantCredentialCrypt reads the key from config (not env()).
    private function syncConfig(string $name, ?string $value): void
    {
        if ($name === 'TENANT_CREDENTIALS_KEY') {
            config(['database.tenant_credentials_key' => $value]);
        }
    }
}
