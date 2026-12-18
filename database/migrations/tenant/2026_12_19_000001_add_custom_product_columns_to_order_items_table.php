<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Custom products on dashboard orders, as in BigCommerce ("Add a custom
 * product"): a line with its own name, optional SKU, price and quantity that
 * is not in the catalog. Such a line has no product, so product_id becomes
 * nullable and the line keeps its own name and SKU.
 *
 * Additive only: existing order items keep their product_id, is_custom = 0
 * and NULL product_name / product_sku, and are read exactly as before.
 */
return new class extends Migration
{
    /** Tenant tables: always run against the tenant connection. */
    protected $connection = 'tenant';

    public function up(): void
    {
        $schema = Schema::connection('tenant');

        if (!$schema->hasTable('order_items')) {
            return;
        }

        // A custom line has no catalog product. The foreign key (if any)
        // stays: NULL values are allowed by it.
        $schema->table('order_items', function (Blueprint $table) {
            $table->unsignedBigInteger('product_id')->nullable()->change();
        });

        if (!$schema->hasColumn('order_items', 'product_name')) {
            $schema->table('order_items', function (Blueprint $table) {
                $table->string('product_name')->nullable();
            });
        }

        if (!$schema->hasColumn('order_items', 'product_sku')) {
            $schema->table('order_items', function (Blueprint $table) {
                $table->string('product_sku')->nullable();
            });
        }

        if (!$schema->hasColumn('order_items', 'is_custom')) {
            $schema->table('order_items', function (Blueprint $table) {
                $table->boolean('is_custom')->default(false);
            });
        }
    }

    /**
     * Drops only the new columns. product_id stays nullable: making it NOT
     * NULL again would fail while custom lines exist.
     */
    public function down(): void
    {
        $schema = Schema::connection('tenant');

        foreach (['is_custom', 'product_sku', 'product_name'] as $column) {
            if ($schema->hasTable('order_items') && $schema->hasColumn('order_items', $column)) {
                $schema->table('order_items', function (Blueprint $table) use ($column) {
                    $table->dropColumn($column);
                });
            }
        }
    }
};
