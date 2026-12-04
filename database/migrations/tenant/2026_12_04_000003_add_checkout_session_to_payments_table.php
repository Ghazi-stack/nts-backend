<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tenant: payments made through a Stripe Checkout Session keep the session
 * ID (one order per session, enforced by the unique index) and what the
 * shopper actually paid. Existing rows are unchanged (all columns nullable).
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
            if (!$schema->hasColumn('payments', 'stripe_checkout_session_id')) {
                $table->string('stripe_checkout_session_id', 255)->nullable();
                $table->unique('stripe_checkout_session_id', 'payments_stripe_checkout_session_id_unique');
            }
            if (!$schema->hasColumn('payments', 'presentment_currency')) {
                $table->string('presentment_currency', 3)->nullable();
            }
            if (!$schema->hasColumn('payments', 'presentment_amount')) {
                $table->unsignedBigInteger('presentment_amount')->nullable();
            }
        });
    }

    public function down(): void
    {
        $schema = Schema::connection('tenant');
        if (!$schema->hasTable('payments')) {
            return;
        }

        $schema->table('payments', function (Blueprint $table) use ($schema) {
            if ($schema->hasColumn('payments', 'stripe_checkout_session_id')) {
                $table->dropUnique('payments_stripe_checkout_session_id_unique');
                $table->dropColumn('stripe_checkout_session_id');
            }
            foreach (['presentment_currency', 'presentment_amount'] as $column) {
                if ($schema->hasColumn('payments', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
