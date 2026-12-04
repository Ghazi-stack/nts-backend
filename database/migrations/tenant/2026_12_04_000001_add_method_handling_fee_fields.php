<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shipping_methods', function (Blueprint $table) {
            if (!Schema::hasColumn('shipping_methods', 'handling_fee_amount')) {
                $table->decimal('handling_fee_amount', 10, 2)->nullable();
            }
            if (!Schema::hasColumn('shipping_methods', 'handling_fee_amount_type')) {
                $table->string('handling_fee_amount_type')->nullable();
            }
        });

        // Preserve the existing meaning of zones already configured as
        // per_method (one shared amount per offered method) by copying that
        // amount to each current method before moving to method-owned settings.
        if (Schema::hasTable('shipping_zones') && Schema::hasColumn('shipping_zones', 'handling_fee_type')) {
            DB::table('shipping_methods as methods')
                ->join('shipping_zones as zones', 'zones.id', '=', 'methods.shipping_zone_id')
                ->where('zones.handling_fee_type', 'per_method')
                ->whereNotIn('methods.method_type', ['free_shipping', 'custom_label', 'pickup_in_store'])
                ->whereNull('methods.handling_fee_amount')
                ->select([
                    'methods.id',
                    'zones.handling_fee_amount as amount',
                    'zones.handling_fee_amount_type as amount_type',
                ])
                ->orderBy('methods.id')
                ->get()
                ->each(function ($row) {
                    DB::table('shipping_methods')->where('id', $row->id)->whereNull('handling_fee_amount')->update([
                        'handling_fee_amount' => $row->amount,
                        'handling_fee_amount_type' => $row->amount_type ?: 'fixed',
                    ]);
                });
        }
    }

    public function down(): void
    {
        Schema::table('shipping_methods', function (Blueprint $table) {
            $columns = array_filter([
                Schema::hasColumn('shipping_methods', 'handling_fee_amount') ? 'handling_fee_amount' : null,
                Schema::hasColumn('shipping_methods', 'handling_fee_amount_type') ? 'handling_fee_amount_type' : null,
            ]);
            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });
    }
};
