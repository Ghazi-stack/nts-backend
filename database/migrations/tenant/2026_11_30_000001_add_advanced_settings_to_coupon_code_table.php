<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Tenant table: always run against the tenant connection. */
    protected $connection = 'tenant';

    /**
     * Values for the coupon "Advanced Settings" (BigCommerce-style).
     * The existing boolean flags (limitTotalUses, limitUsesPerCustomer,
     * limitByLocation, limitByShipping) stay the on/off switches; these
     * columns hold the values the switches use. All nullable, so existing
     * coupons are unaffected.
     */
    public function up(): void
    {
        Schema::connection('tenant')->table('coupon_code', function (Blueprint $table) {
            $table->unsignedInteger('maxTotalUses')->nullable()->after('limitTotalUses');
            $table->unsignedInteger('maxUsesPerCustomer')->nullable()->after('limitUsesPerCustomer');
            // [{"countryCode":"US","states":["CA","NY"]}, ...]  (states optional)
            $table->json('allowedLocations')->nullable()->after('limitByLocation');
            // [3, 7]  shipping_methods.id
            $table->json('allowedShippingMethodIds')->nullable()->after('limitByShipping');
        });
    }

    public function down(): void
    {
        Schema::connection('tenant')->table('coupon_code', function (Blueprint $table) {
            $table->dropColumn(['maxTotalUses', 'maxUsesPerCustomer', 'allowedLocations', 'allowedShippingMethodIds']);
        });
    }
};
