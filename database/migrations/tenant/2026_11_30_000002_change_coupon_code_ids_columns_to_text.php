<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Tenant table: always run against the tenant connection. */
    protected $connection = 'tenant';

    /**
     * categoryIds / productIds hold a JSON list of ids ("[12,45,...]").
     * As varchar(255) the list is cut off at roughly 40 ids, so a coupon
     * limited to many products or categories loses part of its selection.
     * TEXT keeps the same values and allows ~65,000 characters.
     */
    public function up(): void
    {
        Schema::connection('tenant')->table('coupon_code', function (Blueprint $table) {
            $table->text('categoryIds')->nullable()->change();
            $table->text('productIds')->nullable()->change();
        });
    }

    /**
     * Rollback note: back to varchar(255). Fails (strict mode) or cuts the
     * value if a coupon saved more than 255 characters of ids meanwhile.
     */
    public function down(): void
    {
        Schema::connection('tenant')->table('coupon_code', function (Blueprint $table) {
            $table->string('categoryIds')->nullable()->change();
            $table->string('productIds')->nullable()->change();
        });
    }
};
