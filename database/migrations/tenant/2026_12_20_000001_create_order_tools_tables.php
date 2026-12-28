<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tenant: saved order views, order export templates, exports kept on the
 * server, gift certificates, and the "allow backorders" inventory setting.
 * Additive only: no existing column or row changes.
 */
return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        $schema = Schema::connection('tenant');

        if (!$schema->hasTable('order_views')) {
            $schema->create('order_views', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('store_id')->index();
                $table->string('name', 100);
                $table->json('filters');
                $table->string('sort_by', 50)->nullable();
                $table->string('sort_direction', 4)->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();
                $table->unique(['store_id', 'name']);
            });
        }

        if (!$schema->hasTable('order_export_templates')) {
            $schema->create('order_export_templates', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('store_id')->index();
                $table->string('name', 100);
                $table->string('format', 10)->default('csv');
                $table->json('columns');
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();
                $table->unique(['store_id', 'name']);
            });
        }

        if (!$schema->hasTable('order_export_files')) {
            $schema->create('order_export_files', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('store_id')->index();
                $table->string('file_name');
                $table->string('format', 10);
                $table->string('path');
                $table->unsignedBigInteger('file_size')->default(0);
                $table->unsignedInteger('row_count')->default(0);
                $table->string('template_name', 100)->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();
            });
        }

        if (!$schema->hasTable('gift_certificates')) {
            $schema->create('gift_certificates', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('store_id')->index();
                $table->string('code', 50);
                $table->decimal('amount', 18, 6);
                $table->decimal('balance', 18, 6);
                $table->string('currency_code', 3);
                $table->string('status', 20)->default('pending');
                $table->string('sender_name')->nullable();
                $table->string('sender_email')->nullable();
                $table->string('recipient_name')->nullable();
                $table->string('recipient_email')->nullable();
                $table->text('message')->nullable();
                $table->string('order_number')->nullable();
                $table->timestamp('expires_at')->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();
                $table->unique(['store_id', 'code']);
                $table->index(['store_id', 'status']);
            });
        }

        if (!$schema->hasTable('gift_certificate_entries')) {
            $schema->create('gift_certificate_entries', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('store_id');
                $table->unsignedBigInteger('gift_certificate_id')->index();
                $table->string('event', 30);
                $table->decimal('amount', 18, 6)->default(0);
                $table->decimal('balance_after', 18, 6);
                $table->string('note')->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();
            });
        }

        if ($schema->hasTable('inventory_settings') && !$schema->hasColumn('inventory_settings', 'allow_backorders')) {
            $schema->table('inventory_settings', function (Blueprint $table) {
                // Off: tracked stock cannot go below zero (as before).
                $table->boolean('allow_backorders')->default(false);
            });
        }
    }

    public function down(): void
    {
        $schema = Schema::connection('tenant');
        foreach (['gift_certificate_entries', 'gift_certificates', 'order_export_files', 'order_export_templates', 'order_views'] as $table) {
            $schema->dropIfExists($table);
        }
        if ($schema->hasTable('inventory_settings') && $schema->hasColumn('inventory_settings', 'allow_backorders')) {
            $schema->table('inventory_settings', fn (Blueprint $table) => $table->dropColumn('allow_backorders'));
        }
    }
};
