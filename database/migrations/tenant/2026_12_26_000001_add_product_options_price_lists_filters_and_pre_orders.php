<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * BigCommerce catalog features: options, modifiers and variants, manual
 * related products, pre-orders, price lists and storefront filtering.
 *
 * A variant (or a product with chosen modifiers) is sold through its own row
 * in products (item_type "variant" / "configured", parent_id = the catalog
 * product), so carts, orders, stock, shipping, refunds and returns keep
 * working by product_id. product_variants and product_configurations describe
 * those rows.
 */
return new class extends Migration
{
    private const PRODUCT_COLUMNS = ['has_options', 'inventory_tracking', 'related_product_ids', 'release_date', 'pre_order_message', 'remove_pre_order_on_release'];

    public function up(): void
    {
        $schema = Schema::connection('tenant');

        if (!$schema->hasTable('product_options')) {
            $schema->create('product_options', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('store_id');
                // null: a shared option or modifier (Products > Options).
                $table->unsignedBigInteger('product_id')->nullable();
                // Set on a product's row that uses a shared one.
                $table->unsignedBigInteger('shared_option_id')->nullable()->index();
                $table->string('kind', 10); // option | modifier
                $table->string('name');
                $table->string('display_name');
                $table->string('type', 30);
                $table->boolean('is_required')->default(false);
                $table->unsignedInteger('sort_order')->default(0);
                $table->json('settings')->nullable();
                $table->timestamps();
                $table->index(['store_id', 'product_id', 'kind'], 'product_options_store_product_kind_index');
            });
        }
        if (!$schema->hasTable('product_option_values')) {
            $schema->create('product_option_values', function (Blueprint $table) {
                $table->id();
                $table->foreignId('option_id')->constrained('product_options')->cascadeOnDelete();
                $table->string('label');
                $table->boolean('is_default')->default(false);
                $table->unsignedInteger('sort_order')->default(0);
                // Swatch colours or image, price and weight adjustment, picked product.
                $table->json('settings')->nullable();
                $table->timestamps();
            });
        }
        if (!$schema->hasTable('product_variants')) {
            $schema->create('product_variants', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('store_id');
                $table->unsignedBigInteger('product_id')->index();
                $table->unsignedBigInteger('sellable_product_id')->unique();
                // Sorted value ids, "12-31".
                $table->string('combination');
                $table->json('option_value_ids');
                // null: the product's own value is used.
                $table->decimal('price', 16, 6)->nullable();
                $table->decimal('sale_price', 16, 6)->nullable();
                $table->decimal('msrp', 16, 6)->nullable();
                $table->decimal('cost_price', 16, 6)->nullable();
                foreach (['weight', 'width', 'height', 'depth'] as $column) {
                    $table->decimal($column, 12, 4)->nullable();
                }
                $table->boolean('is_purchasable')->default(true);
                $table->unsignedBigInteger('image_id')->nullable();
                $table->timestamps();
                $table->unique(['product_id', 'combination'], 'product_variants_combination_unique');
            });
        }
        if (!$schema->hasTable('product_configurations')) {
            $schema->create('product_configurations', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('store_id');
                $table->unsignedBigInteger('product_id')->index();
                // The product or variant the modifiers were chosen for.
                $table->unsignedBigInteger('source_product_id');
                $table->unsignedBigInteger('sellable_product_id')->unique();
                $table->char('selection_hash', 64);
                $table->json('selections');
                $table->timestamps();
                $table->unique(['source_product_id', 'selection_hash'], 'product_configurations_selection_unique');
            });
        }

        if (!$schema->hasTable('price_lists')) {
            $schema->create('price_lists', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('store_id')->index();
                $table->string('name');
                $table->boolean('is_active')->default(false);
                $table->timestamps();
                $table->unique(['store_id', 'name'], 'price_lists_store_name_unique');
            });
            $schema->create('price_list_assignments', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('store_id');
                $table->foreignId('price_list_id')->constrained('price_lists')->cascadeOnDelete();
                // customers.customer_group; '' = every shopper of the storefront.
                $table->string('customer_group')->default('');
                // 1 is asked first; the next ones are fallbacks.
                $table->unsignedTinyInteger('priority')->default(1);
                $table->timestamps();
                $table->unique(['store_id', 'customer_group', 'priority'], 'price_list_assignments_unique');
            });
            $schema->create('price_list_records', function (Blueprint $table) {
                $table->id();
                $table->foreignId('price_list_id')->constrained('price_lists')->cascadeOnDelete();
                // A catalog product, or a variant's sellable product.
                $table->unsignedBigInteger('product_id')->index();
                $table->string('currency_code', 3);
                $table->decimal('price', 16, 6);
                $table->decimal('sale_price', 16, 6)->nullable();
                $table->decimal('msrp', 16, 6)->nullable();
                $table->string('discount_type', 20)->nullable();
                $table->json('bulk_pricing_tiers')->nullable();
                $table->timestamps();
                $table->unique(['price_list_id', 'product_id', 'currency_code'], 'price_list_records_unique');
            });
        }

        if ($schema->hasTable('product_filters') && !$schema->hasColumn('product_filters', 'source_name')) {
            $schema->table('product_filters', function (Blueprint $table) {
                // null: the storefront default; else the override of one category.
                $table->unsignedBigInteger('category_id')->nullable()->index();
                // Option display name or custom field name.
                $table->string('source_name')->nullable();
                $table->string('sort_by', 20)->default('alphabetical');
                $table->unsignedSmallInteger('items_to_show')->default(10);
                $table->boolean('show_product_count')->default(true);
                $table->boolean('is_collapsed')->default(false);
                // "Other": which of its choices are offered.
                $table->json('settings')->nullable();
            });
        }
        if (!$schema->hasTable('product_filter_settings')) {
            $schema->create('product_filter_settings', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('store_id')->unique();
                $table->boolean('is_enabled')->default(false);
                $table->timestamps();
            });
        }

        if ($schema->hasTable('products') && !$schema->hasColumn('products', 'has_options')) {
            $schema->table('products', function (Blueprint $table) {
                $table->boolean('has_options')->default(false);
                // product | variant: whose stock is counted when it is tracked.
                $table->string('inventory_tracking', 10)->default('product');
                $table->json('related_product_ids')->nullable();
                $table->date('release_date')->nullable();
                $table->string('pre_order_message')->nullable();
                $table->boolean('remove_pre_order_on_release')->default(false);
                $table->index('parent_id', 'products_parent_id_index');
            });
        }
        if ($schema->hasTable('order_items') && !$schema->hasColumn('order_items', 'options')) {
            $schema->table('order_items', function (Blueprint $table) {
                // What the shopper chose, as it was when the order was placed.
                $table->json('options')->nullable();
                $table->boolean('is_pre_order')->default(false);
                $table->date('release_date')->nullable();
                $table->string('pre_order_message')->nullable();
            });
        }
    }

    public function down(): void
    {
        $schema = Schema::connection('tenant');

        if ($schema->hasTable('order_items') && $schema->hasColumn('order_items', 'options')) {
            $schema->table('order_items', fn (Blueprint $table) => $table->dropColumn(['options', 'is_pre_order', 'release_date', 'pre_order_message']));
        }
        if ($schema->hasTable('products') && $schema->hasColumn('products', 'has_options')) {
            $schema->table('products', function (Blueprint $table) {
                $table->dropIndex('products_parent_id_index');
                $table->dropColumn(self::PRODUCT_COLUMNS);
            });
        }
        if ($schema->hasTable('product_filters') && $schema->hasColumn('product_filters', 'source_name')) {
            $schema->table('product_filters', fn (Blueprint $table) => $table->dropColumn(['category_id', 'source_name', 'sort_by', 'items_to_show', 'show_product_count', 'is_collapsed', 'settings']));
        }
        foreach (['product_filter_settings', 'price_list_records', 'price_list_assignments', 'price_lists', 'product_configurations', 'product_variants', 'product_option_values', 'product_options'] as $table) {
            $schema->dropIfExists($table);
        }
    }
};
