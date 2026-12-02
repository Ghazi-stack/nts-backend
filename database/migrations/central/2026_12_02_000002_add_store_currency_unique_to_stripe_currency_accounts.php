<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One Stripe account record per store and currency.
 *
 * Earlier code kept every previously connected account for a store currency
 * as an inactive row. Those rows must be resolved first with
 * `php artisan stripe:repair-currency-connections` (dry run, then --apply);
 * this migration never chooses or deletes rows itself and stops if any
 * duplicates remain.
 */
return new class extends Migration
{
    private const INDEX = 'stripe_currency_accounts_store_currency_unique';

    public function up(): void
    {
        $duplicates = DB::connection('central')
            ->table('stripe_currency_accounts')
            ->select('store_id', 'currency', DB::raw('COUNT(*) as row_count'))
            ->groupBy('store_id', 'currency')
            ->having('row_count', '>', 1)
            ->get();

        if ($duplicates->isNotEmpty()) {
            $list = $duplicates
                ->map(fn ($row) => "store {$row->store_id} {$row->currency} ({$row->row_count} rows)")
                ->implode(', ');

            throw new RuntimeException(
                'stripe_currency_accounts has more than one record for: ' . $list
                . '. Run `php artisan stripe:repair-currency-connections` (review, then --apply) before this migration.'
            );
        }

        Schema::connection('central')->table('stripe_currency_accounts', function (Blueprint $table) {
            $table->unique(['store_id', 'currency'], self::INDEX);
        });
    }

    public function down(): void
    {
        Schema::connection('central')->table('stripe_currency_accounts', function (Blueprint $table) {
            $table->dropUnique(self::INDEX);
        });
    }
};
