<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tenant: what happened to the payment of a Checkout Session that was paid
 * but can never become an order because Stripe's session or PaymentIntent
 * does not match the pending checkout (amount_mismatch / session_mismatch).
 *
 * payment_release_status: canceled | refunded | manual_review (final), or
 * not_charged | pending_release | release_failed (checked again on the next
 * completion call or webhook). Rows with a release status are never pruned.
 * Additive only: existing rows keep null.
 */
return new class extends Migration
{
    public function up(): void
    {
        $schema = Schema::connection('tenant');
        if (!$schema->hasTable('stripe_checkout_sessions')) {
            return;
        }

        $schema->table('stripe_checkout_sessions', function (Blueprint $table) use ($schema) {
            if (!$schema->hasColumn('stripe_checkout_sessions', 'payment_release_status')) {
                $table->string('payment_release_status', 30)->nullable();
            }
            if (!$schema->hasColumn('stripe_checkout_sessions', 'payment_release_reference')) {
                // Stripe refund ID (re_...) or the canceled PaymentIntent ID.
                $table->string('payment_release_reference', 255)->nullable();
            }
            if (!$schema->hasColumn('stripe_checkout_sessions', 'payment_release_details')) {
                // JSON: Stripe IDs, amounts and the failed checks, for support.
                $table->text('payment_release_details')->nullable();
            }
            if (!$schema->hasColumn('stripe_checkout_sessions', 'payment_released_at')) {
                $table->timestamp('payment_released_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        $schema = Schema::connection('tenant');
        if (!$schema->hasTable('stripe_checkout_sessions')) {
            return;
        }

        $schema->table('stripe_checkout_sessions', function (Blueprint $table) use ($schema) {
            foreach (['payment_release_status', 'payment_release_reference', 'payment_release_details', 'payment_released_at'] as $column) {
                if ($schema->hasColumn('stripe_checkout_sessions', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
