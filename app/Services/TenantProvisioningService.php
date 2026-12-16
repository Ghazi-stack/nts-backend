<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;
use Database\Seeders\TenantRoleSeeder;
use Database\Seeders\PaymentMethodsSeeder;
use Database\Seeders\PaymentMethodsCurrencyBackfillSeeder;
use Database\Seeders\ShippingSeeder;
use Database\Seeders\DefaultCurrencySeeder;
use Database\Seeders\DefaultUrlSettingsSeeder;
use Database\Seeders\DefaultMiscellaneousSettingsSeeder;
use Database\Seeders\DefaultLocalizationSettingsSeeder;
use Database\Seeders\TransactionalEmailTemplateSeeder;

class TenantProvisioningService
{
    public function __construct(
        private TenantCredentialCrypt $crypt,
        private TenantSchemaInstaller $schemaInstaller,
        private TenantDataMigrator $dataMigrator,
        private TenantRoleSeeder $tenantRoleSeeder,
        private PaymentMethodsSeeder $paymentMethodsSeeder,
        private PaymentMethodsCurrencyBackfillSeeder $paymentMethodsCurrencyBackfillSeeder,
        private ShippingSeeder $shippingSeeder,
        private DefaultCurrencySeeder $defaultCurrencySeeder,
        private DefaultUrlSettingsSeeder $defaultUrlSettingsSeeder,
        private DefaultMiscellaneousSettingsSeeder $defaultMiscellaneousSettingsSeeder,
        private DefaultLocalizationSettingsSeeder $defaultLocalizationSettingsSeeder,
        private TransactionalEmailTemplateSeeder $transactionalEmailTemplateSeeder
    ) {}

    public function provisionDatabase(int $registryStoreId): object
    {
        $central = DB::connection('central');
        $admin = DB::connection('provisioner');

        $store = $central->table('stores')
            ->where('id', $registryStoreId)
            ->first();

        if (!$store) {
            throw new RuntimeException('Store registry record not found.');
        }

        if (
            $store->provisioning_status !== 'pending'
            || !empty($store->tenant_database)
        ) {
            throw new RuntimeException(
                'Store is not eligible for new database provisioning.'
            );
        }

        // Tenant records (including payment methods) are owned by the store
        // ID, stores.legacy_store_id. stores.id is never substituted for it.
        if ((int) ($store->legacy_store_id ?? 0) < 1) {
            throw new RuntimeException(
                'Store has no legacy_store_id; it cannot be provisioned.'
            );
        }

        $database = 'tenant_' . $registryStoreId . '_'
            . Str::lower(Str::random(12));

        $username = 'tn_' . Str::lower(Str::random(12));
        $password = Str::random(48);

        $host = (string) config('database.connections.provisioner.host');

        $port = (int) config('database.connections.provisioner.port', 3306);

        $accountHost = (string) config(
            'database.connections.tenant.account_host',
            '127.0.0.1'
        );

        if (
            !preg_match('/^[a-zA-Z0-9_]+$/', $database)
            || !preg_match('/^[a-zA-Z0-9_]+$/', $username)
        ) {
            throw new RuntimeException('Invalid database identifiers.');
        }

        if (
            $port < 1
            || $port > 65535
            || !preg_match('/^[a-zA-Z0-9_.:%-]+$/', $accountHost)
        ) {
            throw new RuntimeException(
                'Invalid database connection settings.'
            );
        }

        $exists = $admin->selectOne(
            'SELECT SCHEMA_NAME
             FROM information_schema.SCHEMATA
             WHERE SCHEMA_NAME = ?',
            [$database]
        );

        if ($exists) {
            throw new RuntimeException(
                'Generated tenant database already exists.'
            );
        }

        $encryptedPassword = $this->crypt->encrypt($password);

        $claimed = $central->table('stores')
            ->where('id', $registryStoreId)
            ->where('provisioning_status', 'pending')
            ->whereNull('tenant_database')
            ->update([
                'tenant_database' => $database,
                'db_host' => $host,
                'db_port' => $port,
                'db_username' => $username,
                'db_password_encrypted' => $encryptedPassword,
                'provisioning_status' => 'provisioning',
                'updated_at' => now(),
            ]);

        if ($claimed !== 1) {
            throw new RuntimeException(
                'Store provisioning was already claimed or changed.'
            );
        }

        try {
            $quotedDatabase = '`' . $database . '`';
            $quotedUsername = $admin->getPdo()->quote($username);
            $quotedHost = $admin->getPdo()->quote($accountHost);
            $quotedPassword = $admin->getPdo()->quote($password);

            $admin->statement(
                "CREATE DATABASE {$quotedDatabase}
                 CHARACTER SET utf8mb4
                 COLLATE utf8mb4_unicode_ci"
            );

            $admin->statement(
                "CREATE USER {$quotedUsername}@{$quotedHost}
                 IDENTIFIED BY {$quotedPassword}"
            );

            
            $admin->statement(
                "GRANT ALL PRIVILEGES ON {$quotedDatabase}.*
                TO {$quotedUsername}@{$quotedHost}"
            );

            // 1. Configure the tenant connection for the newly created database.
            config([
                'database.connections.tenant.host' => $host,
                'database.connections.tenant.port' => $port,
                'database.connections.tenant.database' => $database,
                'database.connections.tenant.username' => $username,
                'database.connections.tenant.password' => $password,
            ]);

            // Discard any cached connection to the sandbox or previous tenant.
            DB::purge('tenant');

            // Verify that the connection reaches the intended tenant database.
            $tenantConnection = DB::connection('tenant');
            $tenantConnection->getPdo();

            if ($tenantConnection->getDatabaseName() !== $database) {
                throw new RuntimeException(
                    'Tenant connection points to the wrong database. '
                    . 'Schema installation and import were stopped.'
                );
            }

            // 2. Install the tenant schema in the correct database.
            $this->schemaInstaller->install($registryStoreId);

            $this->tenantRoleSeeder->run();
            $tenantStoreId = (int) $store->legacy_store_id;

            $this->paymentMethodsSeeder->run($tenantStoreId);
            $this->paymentMethodsCurrencyBackfillSeeder->run($tenantStoreId);

            // Verify the schema installer did not change the target connection.
            DB::purge('tenant');
            $tenantConnection = DB::connection('tenant');
            $tenantConnection->getPdo();

            if ($tenantConnection->getDatabaseName() !== $database) {
                throw new RuntimeException(
                    'Tenant schema installation used the wrong database.'
                );
            }

            // 3. Import legacy data into this tenant.
            $result = $this->dataMigrator->migrateStoreData($registryStoreId);

            logger()->info('Tenant data migration completed.', [
                'registry_store_id' => $registryStoreId,
                'legacy_store_id' => $result['legacy_store_id'],
                'tables' => $result['tables'],
                'rows' => $result['rows'],
            ]);

            // Add only absent miscellaneous settings after legacy import so
            // customized tenant values are preserved.
            $miscellaneousResult = $this->defaultMiscellaneousSettingsSeeder->run($tenantStoreId);
            if ($miscellaneousResult === DefaultMiscellaneousSettingsSeeder::NO_TABLE) {
                throw new RuntimeException('Tenant schema has no store_settings table; miscellaneous defaults were not created.');
            }

            // Seed after imported tenant data so customized legacy URL values
            // remain intact; missing rows and fields receive existing defaults.
            $urlSettingsResult = $this->defaultUrlSettingsSeeder->run($tenantStoreId);
            if ($urlSettingsResult['status'] === DefaultUrlSettingsSeeder::NO_TABLE) {
                throw new RuntimeException('Tenant schema has no url_settings table; URL defaults were not created.');
            }
            logger()->info('Default tenant URL settings ensured.', [
                'registry_store_id' => $registryStoreId,
                'legacy_store_id' => $tenantStoreId,
                'inserted_entities' => $urlSettingsResult['inserted'],
                'updated_entities' => $urlSettingsResult['updated'],
                'preserved_entities' => $urlSettingsResult['existing'],
            ]);

            // Localization defaults (country, physical dimensions,
            // date/timezone) after the import: an imported store keeps its
            // own settings; only missing categories are added, with the
            // new-store defaults (United States standard).
            $localizationResult = $this->defaultLocalizationSettingsSeeder->run($tenantStoreId, true);
            if ($localizationResult['status'] === DefaultLocalizationSettingsSeeder::NO_TABLE) {
                throw new RuntimeException('Tenant schema has no localization_settings table; localization defaults were not created.');
            }
            logger()->info('Default tenant localization settings ensured.', [
                'registry_store_id' => $registryStoreId,
                'legacy_store_id' => $tenantStoreId,
                'created_categories' => $localizationResult['created'],
                'preserved_categories' => $localizationResult['existing'],
            ]);

            // Default USD currency, after the import for the same reason as
            // shipping below: the importer refuses non-empty tables, and a
            // store whose legacy data has currencies keeps them (skipped).
            // Required: the store is not activated without a currency.
            $currencyResult = $this->defaultCurrencySeeder->run($tenantStoreId);

            if ($currencyResult === DefaultCurrencySeeder::NO_TABLE) {
                throw new RuntimeException(
                    'Tenant schema has no currencies table; the default currency was not created.'
                );
            }

            // Default transactional email templates, after the import for the
            // same reason: templates imported for this store are kept, only
            // missing ones are added. Runs on the `tenant` connection, which
            // points at this new database (checked above), for this store's
            // tenant ID. Required: provisioning fails without them.
            try {
                $templatesCreated = $this->transactionalEmailTemplateSeeder->run($tenantStoreId);
            } catch (Throwable $emailException) {
                logger()->error('Default transactional email templates could not be seeded.', [
                    'registry_store_id' => $registryStoreId,
                    'legacy_store_id' => $tenantStoreId,
                    'error' => $emailException->getMessage(),
                ]);

                throw new RuntimeException(
                    'Default transactional email templates could not be seeded.',
                    0,
                    $emailException
                );
            }
            logger()->info('Default transactional email templates ensured.', [
                'registry_store_id' => $registryStoreId,
                'legacy_store_id' => $tenantStoreId,
                'created_templates' => $templatesCreated,
            ]);

            // Default shipping runs after the import: the importer refuses
            // tables that already contain data, and a store whose legacy data
            // includes shipping zones keeps them (the seeder skips it).
            // Not fatal: the store can be seeded later with
            // `php artisan tenants:seed-shipping --store-hash=...`.
            try {
                $this->shippingSeeder->run($tenantStoreId);
            } catch (Throwable $shippingException) {
                report($shippingException);
            }

            // 3. Activate only after schema installation and import succeed.
            $activated = $central->table('stores')
                ->where('id', $registryStoreId)
                ->where('provisioning_status', 'provisioning')
                ->where('tenant_database', $database)
                ->update([
                    'provisioning_status' => 'active',
                    'updated_at' => now(),
                ]);

            if ($activated !== 1) {
                throw new RuntimeException(
                    'Tenant installation completed, but activation failed.'
                );
            }

            return $central->table('stores')
                ->where('id', $registryStoreId)
                ->first();

        } catch (Throwable $e) {
            report($e);

            $central->table('stores')
                ->where('id', $registryStoreId)
                ->where('provisioning_status', 'provisioning')
                ->update([
                    'provisioning_status' => 'provisioning_failed',
                    'updated_at' => now(),
                ]);

            // Preserve resources for recovery; do not drop automatically.
            throw new RuntimeException(
                'Tenant provisioning failed. Database resources were '
                . 'retained for recovery. Check the application log.',
                0,
                $e
            );
        }
    }
}
