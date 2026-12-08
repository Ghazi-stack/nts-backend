<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Tenant table: always run against the tenant connection. */
    protected $connection = 'tenant';

    /**
     * The currency a coupon was created in (the store default currency at
     * that time, e.g. "USD"). Its amounts are in this currency and it can
     * only be applied to orders charged in it.
     *
     * Existing coupons get their store's current default currency. A coupon
     * left without one (no default currency configured) uses the store's
     * default currency at checkout, as before.
     */
    public function up(): void
    {
        $schema = Schema::connection('tenant');

        if (!$schema->hasColumn('coupon_code', 'currencyCode')) {
            $schema->table('coupon_code', function (Blueprint $table) {
                $table->string('currencyCode', 10)->nullable()->after('discountAmount');
            });
        }

        if (!$schema->hasTable('currencies')) {
            return;
        }

        $db = DB::connection('tenant');
        $defaults = $db->table('currencies')
            ->where('is_default', true)
            ->orderBy('id')
            ->get(['store_id', 'code'])
            ->unique('store_id');

        foreach ($defaults as $currency) {
            $db->table('coupon_code')
                ->where('store_id', $currency->store_id)
                ->whereNull('currencyCode')
                ->update(['currencyCode' => strtoupper((string) $currency->code)]);
        }
    }

    public function down(): void
    {
        $schema = Schema::connection('tenant');

        if ($schema->hasColumn('coupon_code', 'currencyCode')) {
            $schema->table('coupon_code', function (Blueprint $table) {
                $table->dropColumn('currencyCode');
            });
        }
    }
};
