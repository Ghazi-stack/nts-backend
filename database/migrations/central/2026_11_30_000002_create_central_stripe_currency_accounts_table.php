<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('central')->create(
            'stripe_currency_accounts',
            function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('store_id');
                $table->char('currency', 3);
                $table->string('stripe_account_id', 255)->unique();
                $table->string('connection_type', 50)->default('standard');
                $table->boolean('livemode')->default(false);
                $table->boolean('is_active')->default(true);
                $table->timestamp('connected_at')->nullable();
                $table->timestamps();

                $table->foreign('store_id', 'stripe_currency_accounts_store_fk')
                    ->references('id')
                    ->on('stores')
                    ->cascadeOnDelete();
                // Multiple historical account associations are retained for
                // existing payments and webhook routing. The tenant table
                // enforces one current configuration per store/currency.
                $table->index(
                    ['store_id', 'currency', 'is_active'],
                    'stripe_currency_accounts_store_currency_active_index'
                );
            }
        );
    }

    public function down(): void
    {
        Schema::connection('central')->dropIfExists('stripe_currency_accounts');
    }
};
