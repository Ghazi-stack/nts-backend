<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Tenant tables: always run against the tenant connection. */
    protected $connection = 'tenant';

    /**
     * Money columns keep up to 6 decimals, the most a currency's
     * decimal_places can be (CurrencyController validates 0..6). Amounts are
     * rounded to the applicable currency's precision before they are saved;
     * these columns used to cut them to 2 decimals (e.g. PKR at 3, GBP at 6).
     *
     * Only precision and size grow: values, NULL/NOT NULL and defaults are
     * unchanged. Columns that are already wider (order_items.price,
     * products.price, order_calculations.*) are not touched.
     *
     * [table, column, new type, NOT NULL, default (SQL) or null, old type]
     */
    private const COLUMNS = [
        ['orders', 'shipping_cost', 'DECIMAL(16,6)', true, "'0.000000'", 'DECIMAL(10,2)'],
        ['orders', 'total_amount', 'DECIMAL(18,6)', true, null, 'DECIMAL(12,2)'],
        ['orders', 'manual_discount', 'DECIMAL(18,6)', false, "'0.000000'", 'DECIMAL(12,2)'],
        ['payments', 'amount', 'DECIMAL(16,6)', true, null, 'DECIMAL(10,2)'],
        ['cart_shipping_rates', 'total_charge', 'DECIMAL(16,6)', true, null, 'DECIMAL(10,2)'],
        ['order_cart_item_products', 'price', 'DECIMAL(16,6)', true, "'0.000000'", 'DECIMAL(12,2)'],
        ['manual_discounts', 'discount_amount', 'DECIMAL(18,6)', true, "'0.000000'", 'DECIMAL(12,2)'],
        ['manual_discounts', 'total_amount', 'DECIMAL(18,6)', true, "'0.000000'", 'DECIMAL(12,2)'],
        // Configured in the store default currency.
        ['products', 'fixed_shipping_cost', 'DECIMAL(16,6)', false, null, 'DECIMAL(10,2)'],
        ['shipping_methods', 'flat_rate_amount', 'DECIMAL(16,6)', false, null, 'DECIMAL(10,2)'],
        ['shipping_methods', 'weight_rate_amount', 'DECIMAL(16,6)', false, null, 'DECIMAL(10,2)'],
        ['shipping_methods', 'default_shipping_cost', 'DECIMAL(16,6)', false, null, 'DECIMAL(10,2)'],
        ['shipping_methods', 'free_shipping_min_order', 'DECIMAL(16,6)', false, null, 'DECIMAL(10,2)'],
        ['shipping_methods', 'handling_fee_amount', 'DECIMAL(16,6)', false, null, 'DECIMAL(10,2)'],
        ['shipping_zones', 'handling_fee_amount', 'DECIMAL(16,6)', false, null, 'DECIMAL(10,2)'],
    ];

    public function up(): void
    {
        foreach (self::COLUMNS as [$table, $column, $type, $notNull, $default]) {
            $this->modify($table, $column, $type, $notNull, $default === null ? null : $default);
        }
    }

    public function down(): void
    {
        foreach (self::COLUMNS as [$table, $column, , $notNull, $default, $oldType]) {
            $this->modify($table, $column, $oldType, $notNull, $default === null ? null : "'0.00'");
        }
    }

    private function modify(string $table, string $column, string $type, bool $notNull, ?string $default): void
    {
        $schema = Schema::connection('tenant');
        if (!$schema->hasTable($table) || !$schema->hasColumn($table, $column)) {
            return;
        }

        $definition = $type . ($notNull ? ' NOT NULL' : ' NULL') . ($default !== null ? " DEFAULT {$default}" : '');
        DB::connection('tenant')->statement("ALTER TABLE `{$table}` MODIFY `{$column}` {$definition}");
    }
};
