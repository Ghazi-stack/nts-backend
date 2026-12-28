<?php

namespace Tests\Feature;

use App\Services\CheckoutShippingQuoteService;
use App\Services\FedEx\ShippingRateService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class CheckoutShippingQuoteServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.connections.tenant' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.default' => 'tenant',
        ]);
        DB::purge('tenant');
        Schema::connection('tenant')->create('products', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->string('name');
            $table->decimal('price', 10, 2)->default(0);
            $table->decimal('sale_price', 10, 2)->nullable();
            $table->decimal('weight', 10, 2)->nullable();
            $table->json('dimensions')->nullable();
        });
        DB::connection('tenant')->table('products')->insert([
            'id' => 8, 'store_id' => 70, 'name' => 'Widget', 'price' => 25,
            'sale_price' => 20, 'weight' => 2.5, 'dimensions' => null,
        ]);
        // The store weighs its products in pounds (package weight_unit LB).
        Schema::connection('tenant')->create('localization_settings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id')->unique();
            $table->json('country')->nullable();
            $table->json('physical_dimensions')->nullable();
            $table->json('date_timezone')->nullable();
            $table->timestamps();
        });
        DB::connection('tenant')->table('localization_settings')->insert([
            'store_id' => 70,
            'physical_dimensions' => json_encode(['weight_unit' => 'lbs', 'length_unit' => 'in']),
        ]);
    }

    public function test_quote_uses_tenant_product_package_and_server_returned_rate(): void
    {
        $shipping = Mockery::mock(ShippingRateService::class);
        $shipping->shouldReceive('getCheckoutShippingRates')
            ->once()
            ->with(
                ['country_code' => 'US', 'postal_code' => null],
                Mockery::on(function (array $package) {
                    // Unchanged aggregate package, plus the product shipping
                    // rules (items) and the discounted subtotal (no discount).
                    // The sale price (20) is what the shopper pays, not the price (25).
                    $aggregate = ['total_weight' => 5.0, 'weight_unit' => 'LB', 'order_total' => 40.0, 'item_count' => 2, 'package_value' => 40.0];

                    return array_intersect_key($package, $aggregate) === $aggregate
                        && $package['discounted_order_total'] === 40.0
                        && $package['items'] === [[
                            'product_id' => 8, 'quantity' => 2, 'unit_price' => 20.0, 'line_total' => 40.0,
                            'weight' => 5.0, 'free_shipping' => false, 'fixed_shipping_cost' => 0.0,
                            // Customs data as saved on the product (none here).
                            'name' => 'Widget', 'commodity_description' => null,
                            'country_of_origin' => null, 'hs_codes' => null,
                            // No dimensions saved for this product.
                            'width' => null, 'height' => null, 'depth' => null,
                        ]];
                }),
                70,
                null,
                'GBP',
                // Full list: no selected method or service.
                null,
                null
            )
            ->andReturn(['success' => true, 'rates' => [
                ['method_id' => 12, 'service_type' => 'GROUND', 'total_charge' => 9.75],
            ]]);
        $this->app->instance(ShippingRateService::class, $shipping);

        $rate = app(CheckoutShippingQuoteService::class)->quote(
            70,
            'GBP',
            [['product_id' => 8, 'quantity' => 2]],
            ['countryCode' => 'US'],
            12,
            'GROUND'
        );

        $this->assertSame(9.75, $rate['total_charge']);
    }

    public function test_unavailable_method_is_rejected_instead_of_falling_back_to_client_amount(): void
    {
        $shipping = Mockery::mock(ShippingRateService::class);
        $shipping->shouldReceive('getCheckoutShippingRates')
            ->once()
            ->andReturn(['success' => true, 'rates' => [
                ['method_id' => 13, 'service_type' => 'GROUND', 'total_charge' => 0],
            ]]);
        $this->app->instance(ShippingRateService::class, $shipping);

        $this->expectException(RuntimeException::class);
        app(CheckoutShippingQuoteService::class)->quote(
            70, 'USD', [['product_id' => 8, 'quantity' => 1]],
            ['country_code' => 'US'], 12
        );
    }
}
