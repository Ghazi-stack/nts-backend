<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tenant: records processed Stripe webhook events so redelivered events
 * (platform or connected-account) are applied at most once per store.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::connection('tenant')->hasTable('stripe_webhook_events')) {
            return;
        }

        Schema::connection('tenant')->create('stripe_webhook_events', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->string('event_id', 255);
            $table->string('event_type', 255);
            $table->string('stripe_account_id', 255)->nullable();
            $table->boolean('livemode')->default(false);
            $table->string('source', 20);
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->unique(['store_id', 'event_id'], 'stripe_webhook_events_store_event_unique');
        });
    }

    public function down(): void
    {
        Schema::connection('tenant')->dropIfExists('stripe_webhook_events');
    }
};
