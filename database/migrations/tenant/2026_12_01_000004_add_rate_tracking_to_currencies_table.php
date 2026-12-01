<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Tenant table: always run against the tenant connection. */
    protected $connection = 'tenant';

    /**
     * Exchange-rate tracking for store currencies.
     *
     * rate_source:          where the current exchange_rate came from
     *                       ('manual' = merchant entered, 'frankfurter' = live provider).
     * rate_updated_at:      last time exchange_rate was successfully set.
     * rate_last_attempt_at: last automatic/manual provider refresh attempt.
     * rate_last_error:      last provider failure message (no secrets), cleared on success.
     *
     * All nullable: existing currencies are unaffected.
     */
    public function up(): void
    {
        Schema::connection('tenant')->table('currencies', function (Blueprint $table) {
            $table->string('rate_source', 30)->nullable()->after('exchange_rate');
            $table->timestamp('rate_updated_at')->nullable()->after('rate_source');
            $table->timestamp('rate_last_attempt_at')->nullable()->after('rate_updated_at');
            $table->string('rate_last_error', 255)->nullable()->after('rate_last_attempt_at');
        });
    }

    public function down(): void
    {
        Schema::connection('tenant')->table('currencies', function (Blueprint $table) {
            $table->dropColumn(['rate_source', 'rate_updated_at', 'rate_last_attempt_at', 'rate_last_error']);
        });
    }
};
