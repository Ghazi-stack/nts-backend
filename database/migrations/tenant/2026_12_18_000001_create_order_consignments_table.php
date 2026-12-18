<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Multi-address orders (ISSUE-000209/210), as in BigCommerce: one order with
 * one consignment per shipping address. Each consignment keeps its own
 * address, shipping method and shipping cost; each order item belongs to
 * one consignment.
 *
 * Additive only: existing orders keep is_multi_address = 0 and their items a
 * NULL consignment_id, and are read exactly as before.
 */
return new class extends Migration
{
    /** Tenant tables: always run against the tenant connection. */
    protected $connection = 'tenant';

    public function up(): void
    {
        $schema = Schema::connection('tenant');

        if (!$schema->hasTable('order_consignments')) {
            $schema->create('order_consignments', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('store_id')->index();
                $table->unsignedBigInteger('order_id')->index();
                // 1, 2, ...: "Consignment 1" / "Destination #1".
                $table->unsignedInteger('sequence')->default(1);
                $table->string('first_name')->nullable();
                $table->string('last_name')->nullable();
                $table->string('company_name')->nullable();
                $table->string('email')->nullable();
                $table->string('phone', 50)->nullable();
                $table->string('address_line_1')->nullable();
                $table->string('address_line_2')->nullable();
                $table->string('city', 100)->nullable();
                $table->string('state', 100)->nullable();
                $table->string('zip', 50)->nullable();
                $table->string('country', 100)->nullable();
                // Shipping of this consignment only.
                $table->string('shipping_method')->nullable();
                $table->string('shipping_provider')->nullable();
                $table->unsignedBigInteger('shipping_method_id')->nullable();
                $table->string('service_type')->nullable();
                $table->decimal('shipping_cost', 16, 6)->default(0);
                $table->json('shipping_data')->nullable();
                $table->timestamps();

                $table->index(['order_id', 'sequence']);
            });
        }

        if ($schema->hasTable('order_items') && !$schema->hasColumn('order_items', 'consignment_id')) {
            $schema->table('order_items', function (Blueprint $table) {
                $table->unsignedBigInteger('consignment_id')->nullable()->index();
            });
        }

        if ($schema->hasTable('orders') && !$schema->hasColumn('orders', 'is_multi_address')) {
            $schema->table('orders', function (Blueprint $table) {
                $table->boolean('is_multi_address')->default(false);
            });
        }

        // A multi-address order ships per consignment ("Ship items" on each
        // shipping address); other shipments keep a NULL consignment_id.
        if ($schema->hasTable('shipments') && !$schema->hasColumn('shipments', 'consignment_id')) {
            $schema->table('shipments', function (Blueprint $table) {
                $table->unsignedBigInteger('consignment_id')->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        $schema = Schema::connection('tenant');

        if ($schema->hasTable('shipments') && $schema->hasColumn('shipments', 'consignment_id')) {
            $schema->table('shipments', function (Blueprint $table) {
                $table->dropIndex(['consignment_id']);
                $table->dropColumn('consignment_id');
            });
        }

        if ($schema->hasTable('orders') && $schema->hasColumn('orders', 'is_multi_address')) {
            $schema->table('orders', function (Blueprint $table) {
                $table->dropColumn('is_multi_address');
            });
        }

        if ($schema->hasTable('order_items') && $schema->hasColumn('order_items', 'consignment_id')) {
            $schema->table('order_items', function (Blueprint $table) {
                $table->dropIndex(['consignment_id']);
                $table->dropColumn('consignment_id');
            });
        }

        $schema->dropIfExists('order_consignments');
    }
};
