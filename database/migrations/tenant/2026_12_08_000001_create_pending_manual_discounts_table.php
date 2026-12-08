<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tenant: manual discount sessions of dashboard order creation.
 *
 * order-calculate with type "dashboard" and action "start_session" creates
 * one row per draft-creation workflow and returns its session token once;
 * later calculations name the session by that token, and creating the draft
 * (dashboard orders/existing-customer, orders/new-customer) copies the
 * discount to the order and deletes the row.
 *
 * - token_hash: sha256 of the server-generated token (the token itself is
 *   never stored);
 * - store_id: the store's legacy ID (stores.legacy_store_id), as in every
 *   tenant table; staff_user_id: the central users.id from the dashboard
 *   login token. Neither is ever read from the request;
 * - discount_amount: a fixed amount in currency_code, at exchange_rate when
 *   it was saved (as orders keep manual_discount);
 * - claimed_at: set while a draft is being created from the session, so two
 *   concurrent submissions cannot both use it.
 */
return new class extends Migration
{
    public function up(): void
    {
        $schema = Schema::connection('tenant');
        if ($schema->hasTable('pending_manual_discounts')) {
            return;
        }

        $schema->create('pending_manual_discounts', function (Blueprint $table) {
            $table->id();
            $table->char('token_hash', 64);
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('staff_user_id');
            $table->decimal('discount_amount', 18, 6)->default(0);
            $table->string('currency_code', 10);
            $table->decimal('exchange_rate', 18, 6)->default(1);
            $table->timestamp('expires_at');
            $table->timestamp('claimed_at')->nullable();
            $table->timestamps();

            $table->unique('token_hash', 'pending_manual_discounts_token_unique');
            $table->index(['store_id', 'staff_user_id'], 'pending_manual_discounts_staff_index');
            $table->index('expires_at', 'pending_manual_discounts_expires_index');
        });
    }

    public function down(): void
    {
        Schema::connection('tenant')->dropIfExists('pending_manual_discounts');
    }
};
