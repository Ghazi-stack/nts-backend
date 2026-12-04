<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tenant: the Stripe Customer that holds a storefront shopper's saved cards,
 * one per Stripe account context and mode. Stripe Customers belong to one
 * account (a currency's connected account, or the platform), so a shopper
 * has a separate customer, and separate saved cards, on each.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::connection('tenant')->hasTable('stripe_customers')) {
            return;
        }

        Schema::connection('tenant')->create('stripe_customers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            // Connected account ID (acct_...), or "platform".
            $table->string('account_key', 255);
            $table->boolean('livemode')->default(false);
            $table->string('stripe_customer_id', 255);
            $table->timestamps();

            $table->unique(['store_id', 'user_id', 'account_key', 'livemode'], 'stripe_customers_owner_account_unique');
            $table->index('stripe_customer_id', 'stripe_customers_customer_index');
        });
    }

    public function down(): void
    {
        Schema::connection('tenant')->dropIfExists('stripe_customers');
    }
};
