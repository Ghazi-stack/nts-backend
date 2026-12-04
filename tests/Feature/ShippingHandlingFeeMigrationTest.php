<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ShippingHandlingFeeMigrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'tenant',
            'database.connections.tenant' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        ]);
        DB::purge('tenant');

        Schema::connection('tenant')->create('shipping_zones', function (Blueprint $table) {
            $table->id();
            $table->string('handling_fee_type')->default('none');
            $table->decimal('handling_fee_amount', 10, 2)->nullable();
            $table->string('handling_fee_amount_type')->nullable();
        });
        Schema::connection('tenant')->create('shipping_methods', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('shipping_zone_id');
            $table->string('method_type');
        });
    }

    public function test_migration_copies_legacy_shared_per_method_fee_once_and_skips_free_pickup_methods(): void
    {
        $zoneId = DB::table('shipping_zones')->insertGetId([
            'handling_fee_type' => 'per_method',
            'handling_fee_amount' => 8,
            'handling_fee_amount_type' => 'percentage',
        ]);
        $flatId = DB::table('shipping_methods')->insertGetId(['shipping_zone_id' => $zoneId, 'method_type' => 'flat_rate']);
        $freeId = DB::table('shipping_methods')->insertGetId(['shipping_zone_id' => $zoneId, 'method_type' => 'free_shipping']);
        $pickupId = DB::table('shipping_methods')->insertGetId(['shipping_zone_id' => $zoneId, 'method_type' => 'pickup_in_store']);

        $migration = require base_path('database/migrations/tenant/2026_12_04_000001_add_method_handling_fee_fields.php');
        $migration->up();
        $migration->up();

        $this->assertSame(8.0, (float) DB::table('shipping_methods')->where('id', $flatId)->value('handling_fee_amount'));
        $this->assertSame('percentage', DB::table('shipping_methods')->where('id', $flatId)->value('handling_fee_amount_type'));
        foreach ([$freeId, $pickupId] as $excludedId) {
            $this->assertNull(DB::table('shipping_methods')->where('id', $excludedId)->value('handling_fee_amount'));
        }
        $this->assertSame(8.0, (float) DB::table('shipping_zones')->where('id', $zoneId)->value('handling_fee_amount'));
    }
}
