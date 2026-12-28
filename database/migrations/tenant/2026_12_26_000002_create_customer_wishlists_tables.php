<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tenant: named wish lists of a customer, private or shared by link, like
 * BigCommerce. The older single-list `wishlists` table is not touched.
 * Additive only.
 */
return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        $schema = Schema::connection('tenant');

        if (!$schema->hasTable('customer_wishlists')) {
            $schema->create('customer_wishlists', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('store_id');
                $table->unsignedBigInteger('user_id');
                $table->string('name');
                $table->boolean('is_public')->default(false);
                $table->uuid('share_token')->unique();
                $table->timestamps();

                $table->index(['store_id', 'user_id']);
            });
        }

        if (!$schema->hasTable('customer_wishlist_items')) {
            $schema->create('customer_wishlist_items', function (Blueprint $table) {
                $table->id();
                $table->foreignId('wishlist_id')->constrained('customer_wishlists')->cascadeOnDelete();
                $table->unsignedBigInteger('product_id');
                $table->timestamps();

                // Adding a product twice keeps one item.
                $table->unique(['wishlist_id', 'product_id']);
                $table->index('product_id');
            });
        }
    }

    public function down(): void
    {
        Schema::connection('tenant')->dropIfExists('customer_wishlist_items');
        Schema::connection('tenant')->dropIfExists('customer_wishlists');
    }
};
