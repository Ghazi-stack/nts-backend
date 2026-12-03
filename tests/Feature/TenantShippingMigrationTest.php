<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * 2026_12_03_161334: up() adds the free-shipping and handling-fee columns
 * and is safe to run twice; down() drops exactly those six columns (no other
 * migration or schema creates them) and leaves every other column and row.
 */
class TenantShippingMigrationTest extends TestCase
{
    private const METHOD_COLUMNS = ['use_discounted_subtotal', 'exclude_fixed_shipping_products'];
    private const ZONE_COLUMNS = ['handling_fee_type', 'handling_fee_amount', 'handling_fee_amount_type', 'show_handling_fee_separately'];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.connections.tenant' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.default' => 'tenant',
        ]);
        DB::purge('tenant');

        Schema::connection('tenant')->create('shipping_methods', function (Blueprint $table) {
            $table->id();
            $table->decimal('free_shipping_min_order', 10, 2)->nullable();
            $table->string('existing_custom_column')->nullable();
        });
        Schema::connection('tenant')->create('shipping_zones', function (Blueprint $table) {
            $table->id();
            $table->boolean('is_active')->default(true);
            $table->string('existing_custom_column')->nullable();
        });
        DB::connection('tenant')->table('shipping_methods')->insert(['existing_custom_column' => 'preserve-me']);
        DB::connection('tenant')->table('shipping_zones')->insert(['existing_custom_column' => 'preserve-me-too']);
    }

    private function migration(): object
    {
        return require database_path('migrations/tenant/2026_12_03_161334_add_free_shipping_and_handling_fee_fields.php');
    }

    public function test_up_adds_the_columns_with_defaults_and_is_idempotent(): void
    {
        $migration = $this->migration();
        $migration->up();
        $migration->up();

        $schema = Schema::connection('tenant');
        $this->assertTrue($schema->hasColumns('shipping_methods', self::METHOD_COLUMNS));
        $this->assertTrue($schema->hasColumns('shipping_zones', self::ZONE_COLUMNS));

        $method = DB::connection('tenant')->table('shipping_methods')->first();
        $this->assertSame(0, (int) $method->use_discounted_subtotal);
        $this->assertSame(0, (int) $method->exclude_fixed_shipping_products);
        $zone = DB::connection('tenant')->table('shipping_zones')->first();
        $this->assertSame('none', $zone->handling_fee_type);
        $this->assertNull($zone->handling_fee_amount);
        $this->assertSame(0, (int) $zone->show_handling_fee_separately);
    }

    public function test_rollback_drops_only_the_six_added_columns_and_keeps_other_data(): void
    {
        $migration = $this->migration();
        $migration->up();
        $migration->down();

        $schema = Schema::connection('tenant');
        foreach (self::METHOD_COLUMNS as $column) {
            $this->assertFalse($schema->hasColumn('shipping_methods', $column), $column);
        }
        foreach (self::ZONE_COLUMNS as $column) {
            $this->assertFalse($schema->hasColumn('shipping_zones', $column), $column);
        }
        $this->assertTrue($schema->hasColumns('shipping_methods', ['free_shipping_min_order', 'existing_custom_column']));
        $this->assertTrue($schema->hasColumns('shipping_zones', ['is_active', 'existing_custom_column']));
        $this->assertSame('preserve-me', DB::connection('tenant')->table('shipping_methods')->value('existing_custom_column'));
        $this->assertSame('preserve-me-too', DB::connection('tenant')->table('shipping_zones')->value('existing_custom_column'));

        // Re-applying after a rollback works.
        $migration->up();
        $this->assertTrue($schema->hasColumns('shipping_zones', self::ZONE_COLUMNS));
    }
}
