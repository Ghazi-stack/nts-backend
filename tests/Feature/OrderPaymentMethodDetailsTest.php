<?php

namespace Tests\Feature;

use App\Services\OrderPaymentMethodDetails;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class OrderPaymentMethodDetailsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.tenant' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '',
        ]]);
        DB::purge('tenant');
        Schema::connection('tenant')->create('store_payment_methods', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->string('method_code');
            $table->string('category');
            $table->string('display_name');
            $table->boolean('is_enabled')->default(false);
            $table->boolean('is_configured')->default(false);
            $table->json('available_countries')->nullable();
            $table->json('available_currencies')->nullable();
            $table->json('configuration')->nullable();
            $table->text('credentials')->nullable();
        });
    }

    protected function tearDown(): void
    {
        DB::purge('tenant');
        parent::tearDown();
    }

    public function test_returns_only_instructions_for_the_order_currency(): void
    {
        $this->method([
            'EUR' => $this->entry('Instructions for EUR'),
            'PKR' => $this->entry('Instructions for PKR'),
            'USD' => $this->entry('Instructions for USD'),
        ]);
        $details = app(OrderPaymentMethodDetails::class);

        foreach (['EUR', 'PKR', 'USD'] as $currency) {
            $result = $details->forOrder(17, 'Cash on delivery', $currency, 'AF');
            $this->assertSame('cash_on_delivery', $result['code']);
            $this->assertSame($currency, $result['currencyCode']);
            $this->assertTrue($result['isConfigured']);
            $this->assertTrue($result['isAvailable']);
            $this->assertSame("Instructions for {$currency}", $result['deliveryInformation']);
            $this->assertArrayNotHasKey('configuration', $result);
            $this->assertArrayNotHasKey('credentials', $result);
        }
    }

    public function test_country_restrictions_are_checked_against_the_order_destination(): void
    {
        $this->method([
            'EUR' => $this->entry('Afghanistan only', [
                'countries' => ['AF'],
                'all_countries' => false,
            ]),
            'USD' => $this->entry('Available worldwide', [
                'countries' => [],
                'all_countries' => true,
            ]),
        ]);
        $details = app(OrderPaymentMethodDetails::class);

        $allowed = $details->forOrder(17, 'Cash on delivery', 'EUR', 'AF');
        $blocked = $details->forOrder(17, 'Cash on delivery', 'EUR', 'US');
        $worldwide = $details->forOrder(17, 'Cash on delivery', 'USD', 'US');

        $this->assertTrue($allowed['isAvailable']);
        $this->assertSame('Afghanistan only', $allowed['deliveryInformation']);
        $this->assertTrue($blocked['isConfigured']);
        $this->assertFalse($blocked['isAvailable']);
        $this->assertNull($blocked['deliveryInformation']);
        $this->assertTrue($worldwide['isAvailable']);
        $this->assertSame('Available worldwide', $worldwide['deliveryInformation']);
    }

    public function test_a_placed_order_keeps_its_instructions_in_every_country(): void
    {
        $this->method([
            'EUR' => $this->entry('Pay here', ['countries' => ['AF'], 'all_countries' => false]),
            'USD' => $this->entry('Disabled', [], false),
        ]);
        $details = app(OrderPaymentMethodDetails::class);

        $placed = $details->forOrder(17, 'Cash on delivery', 'EUR', 'US', orderPlaced: true);
        $this->assertSame('Pay here', $placed['deliveryInformation']);
        $this->assertFalse($placed['isAvailable']);
        $this->assertNull($details->forOrder(17, 'Cash on delivery', 'USD', 'US', orderPlaced: true)['deliveryInformation']);
    }

    public function test_disabled_unconfigured_and_missing_currency_entries_never_return_instructions(): void
    {
        $this->method([
            'USD' => $this->entry('Disabled instructions', [], false, true),
            'EUR' => $this->entry('Unconfigured instructions', [], true, false),
        ]);
        $details = app(OrderPaymentMethodDetails::class);

        $disabled = $details->forOrder(17, 'Cash on delivery', 'USD', 'US');
        $unconfigured = $details->forOrder(17, 'Cash on delivery', 'EUR', 'US');
        $missing = $details->forOrder(17, 'Cash on delivery', 'PKR', 'US');

        $this->assertFalse($disabled['isEnabled']);
        $this->assertNull($disabled['deliveryInformation']);
        $this->assertFalse($unconfigured['isConfigured']);
        $this->assertNull($unconfigured['deliveryInformation']);
        $this->assertFalse($missing['isEnabled']);
        $this->assertFalse($missing['isConfigured']);
        $this->assertNull($missing['deliveryInformation']);
    }

    public function test_payment_instructions_are_scoped_to_the_current_tenant_store_id(): void
    {
        $this->method(['USD' => $this->entry('Store 17 instructions')], storeId: 17);
        $this->method(['USD' => $this->entry('Store 18 instructions')], storeId: 18);

        $result = app(OrderPaymentMethodDetails::class)
            ->forOrder(17, 'Cash on delivery', 'USD', 'US');

        $this->assertSame('Store 17 instructions', $result['deliveryInformation']);
    }

    /** @param array<string, mixed> $countries */
    private function entry(string $instructions, array $countries = [], bool $enabled = true, bool $configured = true): array
    {
        return [
            'isEnabled' => $enabled,
            'isConfigured' => $configured,
            'available_countries' => $countries === []
                ? ['countries' => [], 'all_countries' => true]
                : $countries,
            'delivery_information' => $instructions,
        ];
    }

    /** @param array<string, array<string, mixed>> $currencySettings */
    private function method(array $currencySettings, int $storeId = 17): void
    {
        DB::connection('tenant')->table('store_payment_methods')->insert([
            'store_id' => $storeId,
            'method_code' => 'cash_on_delivery',
            'category' => 'offline',
            'display_name' => 'Cash on delivery',
            'is_enabled' => true,
            'is_configured' => true,
            'available_currencies' => json_encode(['*']),
            'configuration' => json_encode(['currencySettings' => $currencySettings]),
            'credentials' => null,
        ]);
    }
}
