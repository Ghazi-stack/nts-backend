<?php

namespace Tests\Feature\Mysql;

use Illuminate\Support\Facades\Schema;
use Tests\Support\MysqlIntegrationTestCase;

/**
 * @group mysql
 */
class SchemaSmokeTest extends MysqlIntegrationTestCase
{
    public function test_real_central_and_tenant_migrations_build_the_stripe_schema(): void
    {
        $this->assertTrue(Schema::connection('central')->hasTable('stores'));
        $this->assertTrue(Schema::connection('central')->hasTable('stripe_currency_accounts'));
        foreach (['orders', 'payments', 'customers', 'users', 'products', 'stripe_webhook_events', 'store_stripe_currency_connections'] as $table) {
            $this->assertTrue(Schema::connection('tenant')->hasTable($table), "Missing tenant table {$table}");
        }
        $this->assertTrue(Schema::connection('tenant')->hasColumn('store_stripe_currency_connections', 'account_status'));
    }
}
