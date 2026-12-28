<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tenant: store credit used at checkout, like BigCommerce. Additive only:
 * one new nullable orders column and one new table; no existing column or
 * row is changed.
 *
 *  - orders.store_credit_amount: what the customer's store credit paid of
 *    the order, in the order's currency (null: none).
 *  - customer_store_credit_transactions: every change of a customer's
 *    balance made by an order (used at checkout, given back by a refund),
 *    in the store's default currency, like customers.store_credit.
 */
return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        $schema = Schema::connection('tenant');

        if (!$schema->hasColumn('orders', 'store_credit_amount')) {
            $schema->table('orders', fn (Blueprint $table) => $table->decimal('store_credit_amount', 18, 6)->nullable());
        }

        if (!$schema->hasTable('customer_store_credit_transactions')) {
            $schema->create('customer_store_credit_transactions', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('store_id');
                $table->unsignedBigInteger('customer_id');
                $table->unsignedBigInteger('order_id')->nullable()->index();
                // redeemed (used at checkout), refunded (refund as store credit)
                $table->string('event', 30);
                // Signed, in the store's default currency.
                $table->decimal('amount', 18, 6);
                $table->decimal('balance_after', 18, 6)->nullable();
                // The same amount in the order's currency.
                $table->decimal('order_amount', 18, 6)->nullable();
                $table->string('currency_code', 3)->nullable();
                $table->string('note')->nullable();
                $table->unsignedBigInteger('user_id')->nullable();
                $table->timestamps();
                $table->index(['store_id', 'customer_id']);
            });
        }
    }

    public function down(): void
    {
        $schema = Schema::connection('tenant');
        $schema->dropIfExists('customer_store_credit_transactions');
        if ($schema->hasColumn('orders', 'store_credit_amount')) {
            $schema->table('orders', fn (Blueprint $table) => $table->dropColumn('store_credit_amount'));
        }
    }
};
