<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * BigCommerce's "Last imported" product view: every product an import writes
 * gets the start time of that import, so the products of one import share one
 * value. Microseconds keep two imports apart. null: never imported (or
 * imported before this column existed).
 */
return new class extends Migration
{
    public function up(): void
    {
        $schema = Schema::connection('tenant');

        if ($schema->hasTable('products') && !$schema->hasColumn('products', 'last_imported_at')) {
            $schema->table('products', function (Blueprint $table) {
                $table->dateTime('last_imported_at', 6)->nullable();
                $table->index(['store_id', 'last_imported_at'], 'products_store_last_imported_index');
            });
        }
    }

    public function down(): void
    {
        $schema = Schema::connection('tenant');

        if ($schema->hasTable('products') && $schema->hasColumn('products', 'last_imported_at')) {
            $schema->table('products', fn (Blueprint $table) => $table->dropIndex('products_store_last_imported_index'));
            $schema->table('products', fn (Blueprint $table) => $table->dropColumn('last_imported_at'));
        }
    }
};
