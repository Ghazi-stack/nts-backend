<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tenant: the products and quantities of a shipment, so an order can be
 * shipped in parts (BigCommerce "Ship items" / "Partially Shipped").
 *
 * Shipments created before this table have no rows here and still mean
 * "the whole order". Additive only.
 */
return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        $schema = Schema::connection('tenant');
        if ($schema->hasTable('shipment_items')) {
            return;
        }

        $schema->create('shipment_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('shipment_id');
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('order_id');
            // Matched by product: editing an order recreates its order_items.
            $table->unsignedBigInteger('product_id');
            $table->unsignedInteger('quantity');
            $table->timestamps();

            $table->index('shipment_id');
            $table->index(['store_id', 'order_id']);
        });
    }

    public function down(): void
    {
        Schema::connection('tenant')->dropIfExists('shipment_items');
    }
};
