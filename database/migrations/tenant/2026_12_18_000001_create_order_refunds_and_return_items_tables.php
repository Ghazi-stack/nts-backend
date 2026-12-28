<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tenant: BigCommerce-style refunds and item-level return requests.
 *
 *  - order_refunds: one row per refund on an order (partial, remaining,
 *    order-level), with its reason, totals and whether the merchant
 *    overrode the calculated amount.
 *  - order_refund_items: what a refund covered (PRODUCT quantity of an
 *    order item, SHIPPING / HANDLING amount, ORDER-level amount).
 *  - order_refund_payments: how the money went back (Stripe, store credit,
 *    a refund made outside the platform), with the gateway refund ID.
 *  - return_request_items: the order items and quantities of a return
 *    request. Existing return requests have no rows here and still mean
 *    "the whole order".
 *  - return_requests.staff_notes: the merchant's note on a return.
 *
 * Additive only: no existing column or row is changed.
 */
return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        $schema = Schema::connection('tenant');

        if (!$schema->hasTable('order_refunds')) {
            $schema->create('order_refunds', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('store_id');
                $table->unsignedBigInteger('order_id');
                $table->unsignedBigInteger('return_request_id')->nullable();
                // Central staff user who issued the refund.
                $table->unsignedBigInteger('user_id')->nullable();
                $table->text('reason')->nullable();
                $table->decimal('total_amount', 18, 6)->default(0);
                $table->decimal('total_tax', 18, 6)->default(0);
                $table->boolean('uses_merchant_override')->default(false);
                $table->boolean('returned_to_stock')->default(false);
                $table->string('currency_code', 3)->nullable();
                $table->timestamps();

                $table->index(['store_id', 'order_id']);
                $table->index('return_request_id');
            });
        }

        if (!$schema->hasTable('order_refund_items')) {
            $schema->create('order_refund_items', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('order_refund_id');
                $table->unsignedBigInteger('store_id');
                $table->unsignedBigInteger('order_id');
                // PRODUCT, SHIPPING, HANDLING or ORDER.
                $table->string('item_type', 20);
                $table->unsignedBigInteger('order_item_id')->nullable();
                $table->unsignedBigInteger('product_id')->nullable();
                $table->unsignedInteger('quantity')->nullable();
                $table->decimal('amount', 18, 6)->default(0);
                $table->boolean('returned_to_stock')->default(false);
                $table->timestamps();

                $table->index('order_refund_id');
                $table->index(['store_id', 'order_id']);
            });
        }

        if (!$schema->hasTable('order_refund_payments')) {
            $schema->create('order_refund_payments', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('order_refund_id');
                $table->unsignedBigInteger('store_id');
                $table->unsignedBigInteger('order_id');
                // stripe, storecredit or custom.
                $table->string('provider_id', 50);
                $table->string('provider_description')->nullable();
                $table->decimal('amount', 18, 6)->default(0);
                // True when no money was moved by the platform.
                $table->boolean('offline')->default(false);
                // refund (gateway refund) or void (authorization released).
                $table->string('action', 20)->default('refund');
                $table->boolean('is_declined')->default(false);
                $table->text('declined_message')->nullable();
                // Stripe refund ID (re_...) or PaymentIntent ID of a void.
                $table->string('transaction_id')->nullable();
                $table->timestamps();

                $table->index('order_refund_id');
                $table->index(['store_id', 'order_id']);
                $table->index('transaction_id');
            });
        }

        if (!$schema->hasTable('return_request_items')) {
            $schema->create('return_request_items', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('return_request_id');
                $table->unsignedBigInteger('store_id');
                $table->unsignedBigInteger('order_item_id');
                $table->unsignedBigInteger('product_id')->nullable();
                $table->unsignedInteger('quantity');
                $table->unsignedInteger('refunded_quantity')->default(0);
                $table->timestamps();

                $table->index('return_request_id');
                $table->index(['store_id', 'order_item_id']);
            });
        }

        if ($schema->hasTable('return_requests') && !$schema->hasColumn('return_requests', 'staff_notes')) {
            $schema->table('return_requests', function (Blueprint $table) {
                $table->text('staff_notes')->nullable();
            });
        }
    }

    public function down(): void
    {
        $schema = Schema::connection('tenant');

        if ($schema->hasTable('return_requests') && $schema->hasColumn('return_requests', 'staff_notes')) {
            $schema->table('return_requests', function (Blueprint $table) {
                $table->dropColumn('staff_notes');
            });
        }

        $schema->dropIfExists('return_request_items');
        $schema->dropIfExists('order_refund_payments');
        $schema->dropIfExists('order_refund_items');
        $schema->dropIfExists('order_refunds');
    }
};
