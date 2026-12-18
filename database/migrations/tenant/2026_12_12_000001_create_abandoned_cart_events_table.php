<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * abandoned_cart_events: one row per cart abandonment (a shopper's cart
 * inactive for an hour), for the store alerts of Settings > Miscellaneous:
 * - "Abandoned Cart Emails": email the store when carts are abandoned
 *   (every time, or after every N carts); notified_at marks the rows sent.
 * - "Converted Cart Emails": email the store when an abandoned cart saver
 *   email led to an order; converted_at / converted_order_id record it.
 *
 * New table only: existing tables are not changed.
 */
return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        $schema = Schema::connection('tenant');

        if ($schema->hasTable('abandoned_cart_events')) {
            return;
        }

        $schema->create('abandoned_cart_events', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->string('shopper_key', 191);
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('session_id', 191)->nullable();
            $table->string('email', 255)->nullable();
            // DATETIME (see the abandoned cart email logs migration).
            $table->dateTime('cart_activity_at');
            $table->unsignedInteger('item_count')->default(0);
            $table->string('subtotal', 64)->nullable();
            $table->timestamp('notified_at')->nullable();
            $table->unsignedBigInteger('converted_order_id')->nullable();
            $table->timestamp('converted_at')->nullable();
            $table->timestamps();

            $table->unique(['store_id', 'shopper_key', 'cart_activity_at'], 'abandoned_cart_events_abandonment_unique');
            $table->index(['store_id', 'notified_at'], 'abandoned_cart_events_notified_index');
        });
    }

    public function down(): void
    {
        Schema::connection('tenant')->dropIfExists('abandoned_cart_events');
    }
};
