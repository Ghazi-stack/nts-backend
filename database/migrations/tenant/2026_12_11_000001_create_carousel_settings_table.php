<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tenant: the home page carousel's settings, one row per store.
 *
 * Each store has one carousel; its slides stay rows of `carousels`. The
 * slide interval (swapInterval, seconds) used to be only echoed back by the
 * carousel API; it is saved here. store_id is the store's legacy ID
 * (stores.legacy_store_id), as in every tenant table. A store without a row
 * uses the previous default, 5 seconds. Existing slides are not changed.
 */
return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        $schema = Schema::connection('tenant');
        if ($schema->hasTable('carousel_settings')) {
            return;
        }

        $schema->create('carousel_settings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id')->unique();
            $table->unsignedInteger('swap_interval')->default(5);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::connection('tenant')->dropIfExists('carousel_settings');
    }
};
