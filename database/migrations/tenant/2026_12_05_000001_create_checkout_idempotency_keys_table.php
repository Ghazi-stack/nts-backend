<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tenant: one row per offline storefront checkout attempt (place-order with
 * an offline paymentMethodCode), so a retried or double-submitted request
 * returns the order already placed instead of creating a second one.
 *
 * The row is inserted inside the checkout transaction: a concurrent request
 * with the same scope waits on the unique index and then sees the committed
 * order; a failed checkout rolls its row back with the order. Card payments
 * are deduplicated by the Stripe PaymentIntent instead.
 */
return new class extends Migration
{
    public function up(): void
    {
        $schema = Schema::connection('tenant');
        if ($schema->hasTable('checkout_idempotency_keys')) {
            return;
        }

        $schema->create('checkout_idempotency_keys', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id');
            // sha256 of the shopper (account, or guest session + email) and
            // the Idempotency-Key header, or of the checkout itself when the
            // client sent no key.
            $table->string('scope_key', 64);
            // client: Idempotency-Key / checkout_id; fingerprint: no key
            // (deduplicates only within a short window).
            $table->string('kind', 20);
            // sha256 of the checkout content, to refuse a key reused for a
            // different checkout.
            $table->string('request_hash', 64);
            $table->json('order_ids')->nullable();
            $table->string('order_number', 255)->nullable();
            $table->timestamps();

            $table->unique(['store_id', 'scope_key'], 'checkout_idempotency_keys_scope_unique');
            $table->index('created_at', 'checkout_idempotency_keys_created_index');
        });
    }

    public function down(): void
    {
        Schema::connection('tenant')->dropIfExists('checkout_idempotency_keys');
    }
};
