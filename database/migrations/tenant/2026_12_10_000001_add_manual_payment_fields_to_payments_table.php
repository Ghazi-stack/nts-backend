<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tenant: payments recorded without a payment gateway (dashboard "Manual
 * payment").
 *  - payment_method: the method code of a non-gateway payment
 *    (manual_payment); null for existing rows (Stripe).
 *  - description: the staff description of a manual payment (optional).
 *  - stripe_session_id becomes nullable: a manual payment has no
 *    PaymentIntent. The unique index stays (several NULLs are allowed), and
 *    every Stripe lookup matches on a specific intent id, so these rows are
 *    never treated as Stripe payments (refunds already skip rows without one).
 * Existing rows are unchanged.
 */
return new class extends Migration
{
    public function up(): void
    {
        $schema = Schema::connection('tenant');
        if (!$schema->hasTable('payments')) {
            return;
        }

        $schema->table('payments', function (Blueprint $table) use ($schema) {
            if (!$schema->hasColumn('payments', 'payment_method')) {
                $table->string('payment_method', 50)->nullable();
            }
            if (!$schema->hasColumn('payments', 'description')) {
                $table->text('description')->nullable();
            }
        });

        $schema->table('payments', function (Blueprint $table) {
            $table->string('stripe_session_id', 255)->nullable()->change();
        });
    }

    public function down(): void
    {
        $schema = Schema::connection('tenant');
        if (!$schema->hasTable('payments')) {
            return;
        }

        $schema->table('payments', function (Blueprint $table) use ($schema) {
            foreach (['payment_method', 'description'] as $column) {
                if ($schema->hasColumn('payments', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
        // stripe_session_id stays nullable: rows without a PaymentIntent may
        // exist and would block making it NOT NULL again.
    }
};
