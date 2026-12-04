<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tenant: a storefront checkout paid through a Stripe Checkout Session.
 *
 * POST web/checkout/stripe-session stores the validated checkout payload
 * here before the shopper pays. place-order (with checkoutSessionId) or the
 * checkout.session.* webhook then creates the order from it, exactly once:
 * the row is locked while the order is created and order_id records it.
 *
 * Rows that never lead to an order are pruned after the Stripe session has
 * expired (see StripeCheckoutSessionService::prune()).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::connection('tenant')->hasTable('stripe_checkout_sessions')) {
            return;
        }

        Schema::connection('tenant')->create('stripe_checkout_sessions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id');
            // Sent to Stripe as metadata.pendingCheckoutId before the
            // session ID exists.
            $table->uuid('reference');
            // Null only while the Stripe session is being created.
            $table->string('stripe_session_id', 255)->nullable();
            // Connected account the session was created on; null = platform
            // account (Stripe Connect disabled).
            $table->string('stripe_account_id', 255)->nullable();
            $table->boolean('livemode')->default(false);
            // Charge currency and re-priced total (minor units).
            $table->string('currency', 3);
            $table->unsignedBigInteger('amount');
            $table->string('capture_method', 20);
            // Encrypted checkout payload; cleared once the order exists or
            // the session expires.
            $table->longText('payload')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('cart_session_id', 255)->nullable();
            // pending | awaiting_payment | completed | failed | expired
            $table->string('status', 30)->default('pending');
            $table->string('failure_reason', 255)->nullable();
            $table->string('payment_intent_id', 255)->nullable();
            $table->unsignedBigInteger('order_id')->nullable();
            // What the shopper actually paid (differs with Adaptive Pricing).
            $table->string('presentment_currency', 3)->nullable();
            $table->unsignedBigInteger('presentment_amount')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->unique('reference', 'stripe_checkout_sessions_reference_unique');
            $table->unique('stripe_session_id', 'stripe_checkout_sessions_session_unique');
            $table->index(['store_id', 'status', 'expires_at'], 'stripe_checkout_sessions_store_status_index');
        });
    }

    public function down(): void
    {
        Schema::connection('tenant')->dropIfExists('stripe_checkout_sessions');
    }
};
