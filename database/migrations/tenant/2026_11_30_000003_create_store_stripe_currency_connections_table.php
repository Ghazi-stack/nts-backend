<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('tenant')->create(
            'store_stripe_currency_connections',
            function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('store_id');
                $table->char('currency', 3);
                $table->string('stripe_account_id', 255)->nullable();
                $table->string('connection_type', 50)->default('standard');
                $table->boolean('livemode')->nullable();
                $table->boolean('is_connected')->default(false);
                $table->boolean('is_enabled')->default(false);
                $table->boolean('is_configured')->default(false);
                $table->json('configuration')->nullable();
                $table->json('available_countries')->nullable();
                $table->longText('credentials')->nullable();
                $table->timestamp('connected_at')->nullable();
                $table->timestamps();

                $table->unique(
                    ['store_id', 'currency'],
                    'stripe_currency_connections_store_currency_unique'
                );
                $table->index(
                    ['store_id', 'is_connected', 'is_enabled'],
                    'stripe_currency_connections_store_status_index'
                );
                $table->index(
                    'stripe_account_id',
                    'stripe_currency_connections_account_index'
                );
            }
        );

        Schema::connection('tenant')->table('payments', function (Blueprint $table) {
            $table->string('stripe_account_id', 255)->nullable()->index();
            $table->boolean('stripe_livemode')->nullable();
            $table->char('stripe_currency', 3)->nullable();
        });
    }

    public function down(): void
    {
        Schema::connection('tenant')->table('payments', function (Blueprint $table) {
            $table->dropColumn([
                'stripe_account_id',
                'stripe_livemode',
                'stripe_currency',
            ]);
        });

        Schema::connection('tenant')->dropIfExists(
            'store_stripe_currency_connections'
        );
    }
};
