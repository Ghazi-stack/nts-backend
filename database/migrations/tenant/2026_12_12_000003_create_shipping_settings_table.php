<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tenant: store-wide shipping settings, one row per store (store_id =
 * stores.legacy_store_id). Holds the Out of Delivery Zone message shown when
 * no shipping is available for the customer's address.
 *
 * Every store already present in this tenant gets the default message;
 * an existing row (a customized message) is never changed. New stores get
 * theirs when provisioning seeds the shipping defaults (ShippingSeeder).
 */
return new class extends Migration
{
    protected $connection = 'tenant';

    private const DEFAULT_MESSAGE = "Unfortunately one or more items in your cart can't be shipped to your location. Please choose a different delivery address.";

    public function up(): void
    {
        $schema = Schema::connection('tenant');

        if (!$schema->hasTable('shipping_settings')) {
            $schema->create('shipping_settings', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('store_id')->unique();
                $table->text('out_of_delivery_zone_message');
                $table->timestamps();
            });
        }

        // The stores of this tenant: those with shipping zones, store
        // settings, currencies or localization settings.
        $storeIds = collect();
        foreach (['shipping_zones', 'store_settings', 'currencies', 'localization_settings'] as $source) {
            if ($schema->hasTable($source) && $schema->hasColumn($source, 'store_id')) {
                $storeIds = $storeIds->merge(
                    DB::connection('tenant')->table($source)->whereNotNull('store_id')->distinct()->pluck('store_id')
                );
            }
        }

        $now = now();
        foreach ($storeIds->map(fn ($id) => (int) $id)->filter(fn ($id) => $id > 0)->unique()->values() as $storeId) {
            DB::connection('tenant')->table('shipping_settings')->insertOrIgnore([
                'store_id' => $storeId,
                'out_of_delivery_zone_message' => self::DEFAULT_MESSAGE,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::connection('tenant')->dropIfExists('shipping_settings');
    }
};
