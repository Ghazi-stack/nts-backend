<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tenant: automatic promotions and gift certificates at checkout, like
 * BigCommerce. Additive only: new nullable columns and new tables; no
 * existing column or row is changed.
 */
return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        $schema = Schema::connection('tenant');

        // What an order took off (promotions, redeemed certificates) and what
        // it sold (purchased certificates), in the order's currency.
        foreach (['promotion_discount', 'gift_certificate_amount', 'gift_certificate_purchases'] as $column) {
            if (!$schema->hasColumn('orders', $column)) {
                $schema->table('orders', fn (Blueprint $table) => $table->decimal($column, 18, 6)->nullable());
            }
        }

        if (!$schema->hasColumn('promotions', 'stop_processing')) {
            $schema->table('promotions', fn (Blueprint $table) => $table->boolean('stop_processing')->default(false));
        }

        if (!$schema->hasTable('order_promotions')) {
            $schema->create('order_promotions', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('store_id');
                $table->unsignedBigInteger('order_id')->index();
                $table->unsignedBigInteger('promotion_id');
                $table->string('name');
                $table->string('code', 120)->nullable();
                $table->decimal('discount', 18, 6)->default(0);
                $table->decimal('shipping_discount', 18, 6)->default(0);
                $table->unsignedBigInteger('user_id')->nullable();
                $table->string('email')->nullable();
                $table->timestamps();
                $table->index(['store_id', 'promotion_id']);
            });
        }

        foreach ([
            'template'          => fn (Blueprint $table) => $table->string('template', 50)->nullable(),
            'purchase_order_id' => fn (Blueprint $table) => $table->unsignedBigInteger('purchase_order_id')->nullable()->index(),
            'emailed_at'        => fn (Blueprint $table) => $table->timestamp('emailed_at')->nullable(),
        ] as $column => $definition) {
            if (!$schema->hasColumn('gift_certificates', $column)) {
                $schema->table('gift_certificates', $definition);
            }
        }
        if (!$schema->hasColumn('gift_certificate_entries', 'order_id')) {
            $schema->table('gift_certificate_entries', fn (Blueprint $table) => $table->unsignedBigInteger('order_id')->nullable()->index());
        }

        if (!$schema->hasTable('gift_certificate_settings')) {
            $schema->create('gift_certificate_settings', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('store_id');
                $table->string('currency_code', 3);
                $table->boolean('is_enabled')->default(false);
                $table->string('value_mode', 20)->default('list');
                $table->json('allowed_values')->nullable();
                $table->decimal('minimum_value', 18, 6)->nullable();
                $table->decimal('maximum_value', 18, 6)->nullable();
                $table->boolean('expires')->default(false);
                $table->unsignedInteger('expiry_number')->nullable();
                $table->string('expiry_unit', 10)->nullable();
                $table->timestamps();
                $table->unique(['store_id', 'currency_code']);
            });
        }

        // Only the templates a store edited; the others use the built-in design.
        if (!$schema->hasTable('gift_certificate_templates')) {
            $schema->create('gift_certificate_templates', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('store_id');
                $table->string('template', 50);
                $table->longText('html');
                $table->timestamps();
                $table->unique(['store_id', 'template']);
            });
        }

        // Certificates in a shopper's cart (carts.product_id needs a product).
        if (!$schema->hasTable('cart_gift_certificates')) {
            $schema->create('cart_gift_certificates', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('store_id');
                $table->unsignedBigInteger('user_id')->nullable();
                $table->string('session_id')->nullable();
                $table->string('currency_code', 3);
                $table->decimal('amount', 18, 6);
                $table->string('sender_name');
                $table->string('sender_email');
                $table->string('recipient_name');
                $table->string('recipient_email');
                $table->text('message')->nullable();
                $table->string('template', 50);
                $table->timestamps();
                $table->index(['store_id', 'user_id']);
                $table->index(['store_id', 'session_id']);
            });
        }
    }

    public function down(): void
    {
        $schema = Schema::connection('tenant');
        foreach (['cart_gift_certificates', 'gift_certificate_templates', 'gift_certificate_settings', 'order_promotions'] as $table) {
            $schema->dropIfExists($table);
        }
        foreach ([
            'orders'                   => ['promotion_discount', 'gift_certificate_amount', 'gift_certificate_purchases'],
            'promotions'               => ['stop_processing'],
            'gift_certificates'        => ['template', 'purchase_order_id', 'emailed_at'],
            'gift_certificate_entries' => ['order_id'],
        ] as $table => $columns) {
            foreach ($columns as $column) {
                if ($schema->hasColumn($table, $column)) {
                    $schema->table($table, fn (Blueprint $blueprint) => $blueprint->dropColumn($column));
                }
            }
        }
    }
};
