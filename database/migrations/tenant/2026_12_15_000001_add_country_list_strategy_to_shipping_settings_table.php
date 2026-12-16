<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tenant: which countries the storefront shipping address dropdown lists.
 *  - DISPLAY_ALL_COUNTRIES (default)
 *  - DISPLAY_ONLY_SHIPPABLE_COUNTRIES
 *
 * Existing rows get the default only while they have no value; a saved
 * choice is never changed, so running this again is safe. New stores get
 * theirs when provisioning seeds the shipping defaults (ShippingSeeder).
 */
return new class extends Migration
{
    protected $connection = 'tenant';

    private const DEFAULT_STRATEGY = 'DISPLAY_ALL_COUNTRIES';

    public function up(): void
    {
        $schema = Schema::connection('tenant');

        if (!$schema->hasColumn('shipping_settings', 'country_list_strategy')) {
            $schema->table('shipping_settings', function (Blueprint $table) {
                $table->string('country_list_strategy', 50)
                    ->nullable()
                    ->default(self::DEFAULT_STRATEGY)
                    ->after('out_of_delivery_zone_message');
            });
        }

        DB::connection('tenant')->table('shipping_settings')
            ->where(fn ($query) => $query->whereNull('country_list_strategy')->orWhere('country_list_strategy', ''))
            ->update(['country_list_strategy' => self::DEFAULT_STRATEGY]);
    }

    public function down(): void
    {
        $schema = Schema::connection('tenant');

        if ($schema->hasColumn('shipping_settings', 'country_list_strategy')) {
            $schema->table('shipping_settings', function (Blueprint $table) {
                $table->dropColumn('country_list_strategy');
            });
        }
    }
};
