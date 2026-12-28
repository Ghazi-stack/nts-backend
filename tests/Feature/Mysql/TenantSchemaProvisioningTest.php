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
        'abandoned_cart_email_phrases_template_foreign' => ['abandoned_cart_email_phrases', 'template_id', 'abandoned_cart_email_templates', 'id', 'CASCADE'],
        'carts_product_id_foreign' => ['carts', 'product_id', 'products', 'id', 'CASCADE'],
        'carts_user_id_foreign' => ['carts', 'user_id', 'users', 'id', 'CASCADE'],
        'categories_parent_id_foreign' => ['categories', 'parent_id', 'categories', 'id', 'CASCADE'],
        'checkout_form_data_user_id_foreign' => ['checkout_form_data', 'user_id', 'users', 'id', 'SET NULL'],
        'coupon_usages_coupon_id_foreign' => ['coupon_usages', 'coupon_id', 'coupon_code', 'id', 'CASCADE'],
        'customer_addresses_customer_id_foreign' => ['customer_addresses', 'customer_id', 'customers', 'id', 'CASCADE'],
        'customer_wishlist_items_wishlist_id_foreign' => ['customer_wishlist_items', 'wishlist_id', 'customer_wishlists', 'id', 'CASCADE'],
        'fedex_configurations_shipping_method_id_foreign' => ['fedex_configurations', 'shipping_method_id', 'shipping_methods', 'id', 'CASCADE'],
        'fedex_quote_logs_fedex_configuration_id_foreign' => ['fedex_quote_logs', 'fedex_configuration_id', 'fedex_configurations', 'id', 'CASCADE'],
        'order_timelines_order_id_foreign' => ['order_timelines', 'order_id', 'orders', 'id', 'CASCADE'],
        'price_list_assignments_price_list_id_foreign' => ['price_list_assignments', 'price_list_id', 'price_lists', 'id', 'CASCADE'],
        'price_list_records_price_list_id_foreign' => ['price_list_records', 'price_list_id', 'price_lists', 'id', 'CASCADE'],
        'product_option_values_option_id_foreign' => ['product_option_values', 'option_id', 'product_options', 'id', 'CASCADE'],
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
        // Provisioning (and the email template seeder it runs) sends no email.
        \Illuminate\Support\Facades\Mail::fake();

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

                $urlDefaults = $this->rows("SELECT entity_type, format_type, custom_format FROM `{$store->tenant_database}`.`url_settings` WHERE store_id = ? ORDER BY CAST(entity_type AS CHAR)",[$store->legacy_store_id]);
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
                // New tenants: the United States standard (ounces, inches, ordinal-day formats).
                $physical = json_decode($localization[0]->physical_dimensions, true);
                $dateTimezone = json_decode($localization[0]->date_timezone, true);
                $this->assertSame(['oz', 'in'], [$physical['weight_unit'], $physical['length_unit']]);
                $this->assertSame(['M jS Y', 'M jS Y @ g:i A', 'America/New_York', true], [$dateTimezone['date_format'], $dateTimezone['extended_date_time_format'], $dateTimezone['timezone'], $dateTimezone['dst_enabled']]);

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

                $this->assertDefaultShipping($store);
                $this->assertDefaultEmailTemplates($store);
            }

            // Never created in the central database.
            $centralHasTemplates = $this->scalar(
                "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'transactional_email_templates'",
                [self::CENTRAL_DB]
            ) > 0;
            if ($centralHasTemplates) {
                $this->assertSame(0, $this->scalar(
                    'SELECT COUNT(*) FROM `' . self::CENTRAL_DB . '`.`transactional_email_templates` WHERE store_id IN (?, ?)',
                    array_map(fn ($store) => (int) $store->legacy_store_id, array_values($stores))
                ));
            }

            // Re-running both seeders on a configured tenant changes nothing.
            // The tenant connection still points at the last provisioned store.
            $this->assertSeedersKeepTenantConfiguration($b);
            $this->assertShippingAccountAndMessage($b);

            \Illuminate\Support\Facades\Mail::assertNothingSent();
            \Illuminate\Support\Facades\Mail::assertNothingQueued();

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

    /** One disabled United States zone; every default method in it, disabled. */
    private function assertDefaultShipping(object $store): void
    {
        $db = $store->tenant_database;
        $storeId = (int) $store->legacy_store_id;

        $zones = $this->rows("SELECT * FROM `{$db}`.`shipping_zones`");
        $this->assertCount(1, $zones, "{$db}: exactly one default shipping zone.");
        $zone = $zones[0];
        $this->assertSame($storeId, (int) $zone->store_id);
        $this->assertSame('United States', $zone->name);
        $this->assertSame('country', $zone->zone_type);
        $this->assertSame(['US'], json_decode($zone->countries, true));
        $this->assertSame(0, (int) $zone->is_active);
        $this->assertSame(0, $this->scalar("SELECT COUNT(*) FROM `{$db}`.`shipping_zones` WHERE zone_type = 'rest_of_world' OR name = 'Rest of the World'"));

        $methods = $this->rows("SELECT * FROM `{$db}`.`shipping_methods` ORDER BY sort_order, id");
        $this->assertSame(
            ['free_shipping', 'custom_label', 'flat_rate_weight', 'flat_rate_weight', 'pickup_in_store', 'flat_rate', 'fedex_realtime'],
            array_map(fn ($m) => $m->method_type, $methods)
        );
        foreach ($methods as $method) {
            $this->assertSame((int) $zone->id, (int) $method->shipping_zone_id, "{$db}: {$method->display_name} is in the US zone.");
            $this->assertSame($storeId, (int) $method->store_id);
            $this->assertSame(0, (int) $method->is_active, "{$db}: {$method->display_name} is disabled.");
        }

        // Existing names, descriptions and configuration are preserved.
        $byName = [];
        foreach ($methods as $method) {
            $byName[$method->display_name] = $method;
        }
        $this->assertSame('Use free shipping to improve checkout conversion, increase average order value and reduce abandoned carts.', $byName['Free shipping']->custom_description);
        $this->assertSame('I will provide the shipping label/others (Mentions the details on below comments box)', $byName['Ship on my own/company shipping account (mention shipping account on order comments)']->custom_description);
        $this->assertEquals(10.0, (float) $byName['Flat Rate for under 10 LBS']->weight_threshold);
        $this->assertEquals(10.0, (float) $byName['Flat Rate for under 10 LBS']->weight_rate_amount);
        $this->assertSame('Calculate shipping cost based on order value or the total weight of items.', $byName['Estimated Freight Cost']->custom_description);
        $this->assertEquals(0.0, (float) $byName['Estimated Freight Cost']->weight_rate_amount);
        $this->assertSame('per_order', $byName['Flat rate']->flat_rate_type);
        $this->assertSame('Charge a fixed shipping cost per order or per item.', $byName['Flat rate']->custom_description);
        $this->assertSame('Let customers collect their order from your store at no shipping cost.', $byName['Pickup in store']->custom_description);
        $this->assertSame(6, (int) $byName['FedEx']->sort_order);
    }

    /** Every default template (with its phrases) exists for this store only. */
    private function assertDefaultEmailTemplates(object $store): void
    {
        $db = $store->tenant_database;
        $expected = array_column((new \Database\Seeders\TransactionalEmailTemplateSeeder())->legacyTemplates(), 'key');
        sort($expected);

        $keys = $this->column("SELECT `key` FROM `{$db}`.`transactional_email_templates` WHERE store_id = ? ORDER BY `key`", [(int) $store->legacy_store_id]);
        $this->assertSame($expected, $keys, "{$db}: default transactional email templates.");
        $this->assertSame(0, $this->scalar("SELECT COUNT(*) FROM `{$db}`.`transactional_email_templates` WHERE store_id <> ?", [(int) $store->legacy_store_id]));
        $this->assertGreaterThan(0, $this->scalar("SELECT COUNT(*) FROM `{$db}`.`transactional_email_phrases`"));
        $this->assertSame(0, $this->scalar("SELECT COUNT(*) FROM (SELECT `key` FROM `{$db}`.`transactional_email_templates` GROUP BY store_id, `key` HAVING COUNT(*) > 1) d"));
    }

    private function assertSeedersKeepTenantConfiguration(object $store): void
    {
        $db = $store->tenant_database;
        $storeId = (int) $store->legacy_store_id;
        $tenant = DB::connection('tenant');
        $this->assertSame($db, $tenant->getDatabaseName());

        // The merchant configures the store.
        $tenant->table('shipping_zones')->update(['is_active' => 1]);
        $tenant->table('shipping_methods')->where('method_type', 'flat_rate')->update(['is_active' => 1, 'flat_rate_amount' => 7.5]);
        $tenant->table('transactional_email_templates')->where('key', 'password_reset')->update(['subject' => 'Owner subject', 'body_html' => '<p>Owner</p>', 'enabled' => 0]);
        $templateId = $tenant->table('transactional_email_templates')->where('key', 'password_reset')->value('id');
        $tenant->table('transactional_email_phrases')->where('template_id', $templateId)->where('phrase_name', 'title')->update(['phrase_value' => 'Owner title']);
        // A template the store deleted is restored; nothing else is added.
        $tenant->table('transactional_email_templates')->where('key', 'account_created')->delete();

        $snapshot = fn () => [
            $this->rows("SELECT * FROM `{$db}`.`shipping_zones` ORDER BY id"),
            $this->rows("SELECT * FROM `{$db}`.`shipping_methods` ORDER BY id"),
            $this->rows("SELECT * FROM `{$db}`.`transactional_email_templates` WHERE `key` <> 'account_created' ORDER BY id"),
            $this->rows("SELECT * FROM `{$db}`.`transactional_email_phrases` WHERE template_id IN (SELECT id FROM `{$db}`.`transactional_email_templates` WHERE `key` <> 'account_created') ORDER BY id"),
        ];
        $before = $snapshot();
        $templateCount = $this->scalar("SELECT COUNT(*) FROM `{$db}`.`transactional_email_templates`");

        $shipping = app(\Database\Seeders\ShippingSeeder::class)->run($storeId);
        $this->assertFalse($shipping['zones']);
        $this->assertSame(0, $shipping['default_methods']);
        $this->assertSame(1, (new \Database\Seeders\TransactionalEmailTemplateSeeder())->run($storeId));
        $this->assertSame(0, (new \Database\Seeders\TransactionalEmailTemplateSeeder())->run($storeId));

        $this->assertEquals($before, $snapshot());
        $this->assertSame($templateCount + 1, $this->scalar("SELECT COUNT(*) FROM `{$db}`.`transactional_email_templates`"));
        $this->assertSame(1, $this->scalar("SELECT COUNT(*) FROM `{$db}`.`transactional_email_templates` WHERE `key` = 'account_created'"));
        $this->assertSame('Owner subject', $tenant->table('transactional_email_templates')->where('key', 'password_reset')->value('subject'));
        $this->assertSame('Owner title', $tenant->table('transactional_email_phrases')->where('template_id', $templateId)->where('phrase_name', 'title')->value('phrase_value'));
        $this->assertSame(1, (int) $tenant->table('shipping_zones')->value('is_active'));
    }

    /**
     * Tenant migrations 2026_12_12_000002/000003 on MySQL: one disconnected
     * FedEx account per store from provisioning (zone credentials nullable,
     * same types), existing zone credentials removed when the migration runs
     * on an existing tenant (zone settings and is_active kept, the account
     * kept), and the Out of Delivery Zone message (default at provisioning, a
     * saved message kept when the migration runs again).
     */
    private function assertShippingAccountAndMessage(object $store): void
    {
        $db = $store->tenant_database;
        $storeId = (int) $store->legacy_store_id;
        $tenant = DB::connection('tenant');
        $this->assertSame($db, $tenant->getDatabaseName());

        $columns = [];
        foreach ($this->rows("SELECT COLUMN_NAME, DATA_TYPE, IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'fedex_configurations'", [$db]) as $column) {
            $columns[$column->COLUMN_NAME] = [$column->DATA_TYPE, $column->IS_NULLABLE];
        }
        $this->assertSame(['varchar', 'YES'], $columns['client_id']);
        $this->assertSame(['text', 'YES'], $columns['client_secret']);
        $this->assertSame(['varchar', 'YES'], $columns['account_number']);
        $this->assertSame(1, $this->scalar("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'fedex_accounts' AND COLUMN_NAME = 'store_id' AND NON_UNIQUE = 0", [$db]));

        // Provisioning: this store's account only, not connected (whether or not FEDEX_* config is set).
        $accounts = $this->rows("SELECT store_id, is_connected, activation_snapshot FROM `{$db}`.`fedex_accounts`");
        $this->assertCount(1, $accounts);
        $this->assertSame($storeId, (int) $accounts[0]->store_id);
        $this->assertSame(0, (int) $accounts[0]->is_connected);
        $this->assertNull($accounts[0]->activation_snapshot);
        $accountBefore = $this->rows("SELECT * FROM `{$db}`.`fedex_accounts`");

        // Default message for this store only, from provisioning.
        $messages = $this->rows("SELECT store_id, out_of_delivery_zone_message, country_list_strategy FROM `{$db}`.`shipping_settings`");
        $this->assertCount(1, $messages);
        $this->assertSame($storeId, (int) $messages[0]->store_id);
        $this->assertSame(\App\Models\ShippingSetting::DEFAULT_OUT_OF_DELIVERY_ZONE_MESSAGE, $messages[0]->out_of_delivery_zone_message);
        $this->assertSame('DISPLAY_ALL_COUNTRIES', $messages[0]->country_list_strategy);

        // A zone holding its own credentials from before the global account, enabled.
        $methodId = (int) $tenant->table('shipping_methods')->where('method_type', 'fedex_realtime')->value('id');
        $tenant->table('fedex_configurations')->where('shipping_method_id', $methodId)->delete();
        $tenant->table('fedex_configurations')->insert([
            'shipping_method_id' => $methodId, 'client_id' => 'legacy-client',
            'client_secret' => \Illuminate\Support\Facades\Crypt::encryptString('legacy-secret'), 'account_number' => '123',
            'packaging_type' => 'FEDEX_BOX', 'enabled_services' => json_encode(['FEDEX_GROUND']), 'is_connected' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $tenant->table('shipping_methods')->where('id', $methodId)->update(['is_active' => 1]);
        $tenant->table('shipping_settings')->where('store_id', $storeId)->update(['out_of_delivery_zone_message' => 'Custom message.', 'country_list_strategy' => 'DISPLAY_ONLY_SHIPPABLE_COUNTRIES']);

        // Run both migrations again (twice), as a deployment would on an existing tenant.
        foreach ([1, 2] as $run) {
            foreach (['2026_12_12_000002_create_fedex_accounts_table', '2026_12_12_000003_create_shipping_settings_table', '2026_12_15_000001_add_country_list_strategy_to_shipping_settings_table'] as $name) {
                (require database_path("migrations/tenant/{$name}.php"))->up();
            }
        }
        app()->forgetScopedInstances();

        // Zone credentials removed; its settings and is_active kept; the account unchanged.
        $config = $tenant->table('fedex_configurations')->where('shipping_method_id', $methodId)->first();
        $this->assertNull($config->client_id);
        $this->assertNull($config->client_secret);
        $this->assertNull($config->account_number);
        $this->assertSame('FEDEX_BOX', $config->packaging_type);
        $this->assertSame(['FEDEX_GROUND'], json_decode($config->enabled_services, true));
        $this->assertSame(1, (int) $tenant->table('shipping_methods')->where('id', $methodId)->value('is_active'));
        $this->assertEquals($accountBefore, $this->rows("SELECT * FROM `{$db}`.`fedex_accounts`"));
        // Not connected: the zone reports it and is not quoted.
        $this->assertFalse((bool) \App\Models\FedexConfiguration::where('shipping_method_id', $methodId)->first()->is_connected);
        $this->assertSame('Custom message.', $tenant->table('shipping_settings')->where('store_id', $storeId)->value('out_of_delivery_zone_message'));
        $this->assertSame('DISPLAY_ONLY_SHIPPABLE_COUNTRIES', $tenant->table('shipping_settings')->where('store_id', $storeId)->value('country_list_strategy'));
        $this->assertSame(1, $this->scalar("SELECT COUNT(*) FROM `{$db}`.`shipping_settings`"));
        $this->assertSame(['accountsCreated' => 0, 'zoneCredentialsCleared' => 0], app(\App\Services\FedEx\FedexAccountMigrator::class)->migrate());

        // Never in the central database: no FedEx account, credentials or activation state there.
        $this->assertSame(0, $this->scalar(
            "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME IN ('fedex_accounts', 'shipping_settings')",
            [self::CENTRAL_DB]
        ));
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
