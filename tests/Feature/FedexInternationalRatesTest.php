<?php

namespace Tests\Feature;

use App\Models\Currency;
use App\Models\FedexConfiguration;
use App\Models\ShippingMethod;
use App\Models\ShippingZone;
use App\Services\CurrencyConversionService;
use App\Services\FedEx\FedExAuthService;
use App\Services\FedEx\ShippingRateService;
use App\Services\Shipping\ShippingPackageBuilder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

/**
 * FedEx real-time rates by route, through the real package builder, rate
 * service and FedEx request builder. FedEx itself is mocked (Http::fake);
 * every request payload is captured and checked against the FedEx Rate
 * API (rate/v1/rates/quotes):
 *  - international: customsClearanceDetail.commodities from the products
 *    (description, quantity, unitPrice, customsValue, weight,
 *    countryOfManufacture, harmonizedCode), international services only
 *    (plus FedEx Ground between the US and Canada);
 *  - domestic: domestic services only, no customs;
 *  - recipient.address.residential is a boolean from the merchant's
 *    destination type; Ground Home Delivery only for residential;
 *  - no declared value for SMART_POST;
 *  - one service failing never hides the others.
 */
class FedexInternationalRatesTest extends TestCase
{
    private const STORE_ID = 7;

    /** The reported case: Covina, CA 91723. */
    private const ORIGIN = ['postal_code' => '91723', 'country_code' => 'US', 'state' => 'CA', 'city' => 'Covina'];
    private const LONDON = ['country_code' => 'GB', 'state' => null, 'postal_code' => 'EC1V 9LT', 'city' => 'London'];
    private const LOS_ANGELES = ['country_code' => 'US', 'state' => 'CA', 'postal_code' => '90012', 'city' => 'Los Angeles'];
    private const TORONTO = ['country_code' => 'CA', 'state' => 'ON', 'postal_code' => 'M5V 2T6', 'city' => 'Toronto'];
    private const TOKYO = ['country_code' => 'JP', 'state' => null, 'postal_code' => '100-0001', 'city' => 'Tokyo'];

    private const ALL_SERVICES = [
        'FEDEX_GROUND', 'GROUND_HOME_DELIVERY', 'SMART_POST', 'FEDEX_2_DAY', 'STANDARD_OVERNIGHT',
        'INTERNATIONAL_ECONOMY', 'INTERNATIONAL_PRIORITY',
    ];

    /** @var array<int, array> captured FedEx request payloads */
    private array $requests = [];

    /** @var array<string, array{0:int, 1:array}> service => [status, body] overrides */
    private array $serviceErrors = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['database.connections.tenant' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('tenant');
        $schema = Schema::connection('tenant');

        $schema->create('currencies', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id')->index();
            $table->string('code', 3);
            $table->string('name');
            $table->string('symbol', 10)->nullable();
            $table->string('symbol_location')->default('left');
            $table->string('decimal_token', 1)->default('.');
            $table->string('thousands_token', 1)->default(',');
            $table->unsignedTinyInteger('decimal_places')->nullable()->default(2);
            $table->decimal('exchange_rate', 15, 6)->default(1);
            $table->boolean('is_default')->default(false);
            $table->boolean('is_transactional')->default(false);
            $table->boolean('auto_update')->default(false);
            $table->json('default_for_countries')->nullable();
            $table->boolean('enabled')->default(true);
            $table->timestamps();
        });
        $schema->create('shipping_zones', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id')->nullable();
            $table->string('name');
            $table->string('zone_type')->default('country');
            $table->longText('countries')->nullable();
            $table->longText('states')->nullable();
            $table->longText('zip_ranges')->nullable();
            $table->boolean('is_active')->default(true);
            $table->string('handling_fee_type')->default('none');
            $table->decimal('handling_fee_amount', 10, 2)->nullable();
            $table->string('handling_fee_amount_type')->nullable();
            $table->boolean('show_handling_fee_separately')->default(false);
            $table->integer('sort_order')->default(0);
            $table->timestamps();
        });
        $schema->create('shipping_methods', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('shipping_zone_id');
            $table->unsignedBigInteger('store_id')->nullable();
            $table->string('method_type');
            $table->string('charge_shipping_by')->nullable();
            $table->string('display_name');
            $table->boolean('is_active')->default(true);
            $table->integer('sort_order')->default(0);
            $table->decimal('flat_rate_amount', 10, 2)->nullable();
            $table->string('flat_rate_type')->nullable();
            $table->decimal('free_shipping_min_order', 10, 2)->nullable();
            $table->boolean('use_discounted_subtotal')->default(false);
            $table->boolean('exclude_fixed_shipping_products')->default(false);
            $table->decimal('handling_fee_amount', 10, 2)->nullable();
            $table->string('handling_fee_amount_type')->nullable();
            $table->timestamps();
        });
        $schema->create('fedex_configurations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('shipping_method_id');
            $table->string('client_id')->default('x');
            $table->text('client_secret')->nullable();
            $table->string('account_number')->default('x');
            $table->string('api_base_url')->nullable();
            $table->string('display_name')->nullable();
            $table->string('dropoff_type')->nullable();
            $table->string('rate_type')->nullable();
            $table->string('destination_type')->nullable();
            $table->text('enabled_services')->nullable();
            $table->boolean('is_connected')->default(true);
            $table->boolean('include_package_value')->default(false);
            $table->timestamps();
        });
        $schema->create('products', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->string('name');
            $table->decimal('price', 16, 6)->default(0);
            $table->decimal('weight', 10, 2)->nullable();
            $table->longText('dimensions')->nullable();
            $table->boolean('free_shipping')->default(false);
            $table->decimal('fixed_shipping_cost', 16, 6)->nullable();
            $table->text('commodity_description')->nullable();
            $table->string('country_of_origin')->nullable();
            $table->longText('hs_codes')->nullable();
        });
        $schema->create('store_shipping_address', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id')->nullable();
            $table->boolean('is_active')->default(true);
        });

        Currency::create([
            'store_id' => self::STORE_ID, 'code' => 'USD', 'name' => 'USD', 'symbol' => '$',
            'decimal_places' => 2, 'exchange_rate' => 1, 'is_default' => true, 'is_transactional' => true, 'enabled' => true,
        ]);

        $conversion = Mockery::mock(CurrencyConversionService::class);
        $conversion->shouldNotReceive('convert');
        $this->app->instance(CurrencyConversionService::class, $conversion);

        // The existing OAuth flow is not under test: a token is issued.
        $auth = Mockery::mock(FedExAuthService::class);
        $auth->shouldReceive('getAccessToken')->andReturn('test-token');
        $this->app->instance(FedExAuthService::class, $auth);

        Http::fake(function (Request $request) {
            $payload = $request->data();
            $this->requests[] = $payload;
            $service = $payload['requestedShipment']['serviceType'] ?? '';

            if (isset($this->serviceErrors[$service])) {
                [$status, $body] = $this->serviceErrors[$service];

                return Http::response($body, $status);
            }

            return Http::response(['output' => ['quoteDate' => '2026-12-09', 'rateReplyDetails' => [[
                'serviceType' => $service,
                'serviceName' => $service,
                'ratedShipmentDetails' => [[
                    'rateType' => 'ACCOUNT',
                    'totalNetCharge' => $this->chargeFor($service),
                    'currency' => 'USD',
                ]],
            ]]]]);
        });
    }

    // ------------------------------------------------------------ fixtures

    private function chargeFor(string $service): float
    {
        return 20 + (crc32($service) % 5000) / 100;
    }

    private function product(array $attrs = []): int
    {
        return DB::connection('tenant')->table('products')->insertGetId(array_merge([
            'store_id' => self::STORE_ID, 'name' => 'Server Rail Kit', 'price' => 74.72, 'weight' => 0,
            'dimensions' => json_encode(['weight' => 4, 'width' => 0, 'height' => 0, 'depth' => 0]),
            'commodity_description' => 'Steel server mounting rail kit',
            'country_of_origin' => 'US',
            'hs_codes' => json_encode([['country' => '', 'code' => '8473.30']]),
        ], $attrs));
    }

    /** A zone for the destination with a FedEx method and a flat rate. */
    private function zone(string $country, array $fedex = []): array
    {
        $zone = ShippingZone::create([
            'store_id' => self::STORE_ID, 'name' => $country, 'zone_type' => 'country', 'countries' => [$country], 'is_active' => true,
        ]);
        $flat = ShippingMethod::create([
            'store_id' => self::STORE_ID, 'shipping_zone_id' => $zone->id, 'display_name' => 'Flat', 'is_active' => true,
            'method_type' => 'flat_rate', 'flat_rate_amount' => 30, 'flat_rate_type' => 'per_order',
        ]);
        $method = ShippingMethod::create([
            'store_id' => self::STORE_ID, 'shipping_zone_id' => $zone->id, 'display_name' => 'FedEx', 'is_active' => true,
            'method_type' => 'fedex_realtime', 'sort_order' => 1,
        ]);
        FedexConfiguration::unguarded(fn () => FedexConfiguration::create(array_merge([
            'shipping_method_id' => $method->id, 'client_id' => 'x', 'account_number' => '740561073',
            'api_base_url' => 'https://apis-sandbox.fedex.com', 'rate_type' => 'ACCOUNT',
            'dropoff_type' => 'DROPOFF_AT_FEDEX_LOCATION', 'destination_type' => 'RESIDENTIAL',
            'enabled_services' => self::ALL_SERVICES, 'include_package_value' => true, 'is_connected' => true,
        ], $fedex)));

        return ['zone' => $zone, 'flat' => $flat, 'fedex' => $method];
    }

    /** @param array<int, array{0:int,1:int}> $lines [productId, quantity] */
    private function rates(array $destination, array $lines): array
    {
        $package = app(ShippingPackageBuilder::class)->build(
            self::STORE_ID,
            array_map(fn ($line) => ['product_id' => $line[0], 'quantity' => $line[1]], $lines)
        );

        return app(ShippingRateService::class)->getCheckoutShippingRates($destination, $package, self::STORE_ID, self::ORIGIN, 'USD');
    }

    /** @return array<int, string> */
    private function requestedServices(): array
    {
        return array_map(fn ($payload) => $payload['requestedShipment']['serviceType'], $this->requests);
    }

    private function requestFor(string $service): array
    {
        foreach ($this->requests as $payload) {
            if ($payload['requestedShipment']['serviceType'] === $service) {
                return $payload;
            }
        }

        $this->fail("No FedEx request for {$service}.");
    }

    /** @return array<int, string> */
    private function fedexServices(array $response): array
    {
        return collect($response['rates'] ?? [])->where('is_fedex', true)->pluck('service_type')->sort()->values()->all();
    }

    // ------------------------------------------------------- California → UK

    public function test_california_to_london_requests_only_international_services_with_customs(): void
    {
        $this->zone('GB');
        $productId = $this->product();

        $response = $this->rates(self::LONDON, [[$productId, 1]]);

        $this->assertTrue($response['success']);
        $this->assertEqualsCanonicalizing(['INTERNATIONAL_ECONOMY', 'INTERNATIONAL_PRIORITY'], $this->requestedServices());
        $this->assertSame(['INTERNATIONAL_ECONOMY', 'INTERNATIONAL_PRIORITY'], $this->fedexServices($response));

        $shipment = $this->requestFor('INTERNATIONAL_PRIORITY')['requestedShipment'];
        $this->assertSame(['postalCode' => '91723', 'countryCode' => 'US'], $shipment['shipper']['address']);
        $this->assertSame(['postalCode' => 'EC1V 9LT', 'countryCode' => 'GB', 'residential' => true], $shipment['recipient']['address']);

        // products.weight 0.00 → dimensions.weight 4, in LB.
        $package = $shipment['requestedPackageLineItems'][0];
        $this->assertSame(['units' => 'LB', 'value' => '4'], $package['weight']);
        $this->assertSame(['amount' => 74.72, 'currency' => 'USD'], $package['declaredValue']);

        $this->assertSame([[
            'description' => 'Steel server mounting rail kit',
            'name' => 'Steel server mounting rail kit',
            'quantity' => 1,
            'quantityUnits' => 'PCS',
            'unitPrice' => ['amount' => 74.72, 'currency' => 'USD'],
            'customsValue' => ['amount' => 74.72, 'currency' => 'USD'],
            'countryOfManufacture' => 'US',
            'weight' => ['units' => 'LB', 'value' => 4.0],
            'harmonizedCode' => '847330',
        ]], $shipment['customsClearanceDetail']['commodities']);
    }

    public function test_multiple_products_with_quantities_countries_and_destination_hs_codes(): void
    {
        $this->zone('GB');
        $rails = $this->product();
        $fans = $this->product([
            'name' => 'Cooling fan', 'price' => 12.5, 'weight' => 0.75, 'dimensions' => null,
            'commodity_description' => null, 'country_of_origin' => 'cn',
            'hs_codes' => json_encode([['country' => 'ALL', 'code' => '841459'], ['country' => 'GB', 'code' => '8414599000']]),
        ]);
        $cables = $this->product(['name' => 'Power cable', 'price' => 3, 'weight' => 0.2, 'dimensions' => null,
            'commodity_description' => 'PVC power cable', 'country_of_origin' => 'MX', 'hs_codes' => null]);
        // Free and fixed-cost products ship outside FedEx: no commodity.
        $free = $this->product(['name' => 'Free sticker', 'free_shipping' => true, 'country_of_origin' => null]);

        $response = $this->rates(self::LONDON, [[$rails, 2], [$fans, 3], [$cables, 5], [$free, 1]]);

        $this->assertTrue($response['success']);
        $shipment = $this->requestFor('INTERNATIONAL_ECONOMY')['requestedShipment'];
        $commodities = collect($shipment['customsClearanceDetail']['commodities'])->keyBy('description');

        $this->assertSame(['Steel server mounting rail kit', 'Cooling fan', 'PVC power cable'], $commodities->keys()->all());

        $this->assertSame(2, $commodities['Steel server mounting rail kit']['quantity']);
        $this->assertSame(149.44, $commodities['Steel server mounting rail kit']['customsValue']['amount']);
        $this->assertSame(['units' => 'LB', 'value' => 8.0], $commodities['Steel server mounting rail kit']['weight']);

        // No commodity description: the product name; GB-specific HS code wins.
        $this->assertSame(3, $commodities['Cooling fan']['quantity']);
        $this->assertSame('CN', $commodities['Cooling fan']['countryOfManufacture']);
        $this->assertSame('8414599000', $commodities['Cooling fan']['harmonizedCode']);
        $this->assertSame(37.5, $commodities['Cooling fan']['customsValue']['amount']);
        $this->assertSame(12.5, $commodities['Cooling fan']['unitPrice']['amount']);

        // No HS code: omitted (FedEx uses it only for duty estimates).
        $this->assertSame('MX', $commodities['PVC power cable']['countryOfManufacture']);
        $this->assertArrayNotHasKey('harmonizedCode', $commodities['PVC power cable']);

        // Package weight and value: the FedEx-shipped products only.
        $this->assertSame('11.25', $shipment['requestedPackageLineItems'][0]['weight']['value']);
        $this->assertSame(201.94, $shipment['requestedPackageLineItems'][0]['declaredValue']['amount']);
    }

    public function test_missing_customs_information_sends_nothing_and_keeps_other_methods(): void
    {
        $zone = $this->zone('GB');
        $ok = $this->product();
        $noCountry = $this->product(['name' => 'Unmarked part', 'country_of_origin' => null]);
        $nothing = $this->product(['name' => '', 'commodity_description' => '', 'country_of_origin' => 'USA']);

        $response = $this->rates(self::LONDON, [[$ok, 1], [$noCountry, 1], [$nothing, 1]]);

        // No FedEx request at all: customs data is never invented.
        $this->assertSame([], $this->requests);
        $this->assertSame([], $this->fedexServices($response));

        // The zone's other methods are still offered.
        $this->assertTrue($response['success']);
        $this->assertSame([$zone['flat']->id], collect($response['rates'])->pluck('method_id')->all());
    }

    public function test_missing_customs_information_is_reported_per_product(): void
    {
        $this->zone('GB');
        $noCountry = $this->product(['country_of_origin' => null]);
        $config = FedexConfiguration::query()->firstOrFail();

        $result = app(\App\Services\FedEx\FedExRateService::class)->getRates($config, [
            'origin_postal_code' => '91723', 'origin_country_code' => 'US',
            'destination_postal_code' => 'EC1V 9LT', 'destination_country_code' => 'GB',
            'total_weight' => 4, 'weight_unit' => 'LB', 'package_value' => 74.72, 'value_currency' => 'USD',
            'customs_items' => [['product_id' => $noCountry, 'name' => 'Server Rail Kit', 'quantity' => 1, 'unit_price' => 74.72, 'line_total' => 74.72, 'weight' => 4]],
        ]);

        $this->assertFalse($result['success']);
        $this->assertSame(
            "Customs information is missing for international FedEx rates: product {$noCountry}: countryOfOrigin",
            $result['error']
        );
        $this->assertSame([], $this->requests);
    }

    public function test_a_dashboard_package_without_products_has_no_international_fedex_rates(): void
    {
        $this->zone('GB');

        $response = app(ShippingRateService::class)->getCheckoutShippingRates(self::LONDON, [
            'total_weight' => 4, 'weight_unit' => 'LB', 'order_total' => 74.72, 'item_count' => 1, 'package_value' => 74.72,
        ], self::STORE_ID, self::ORIGIN, 'USD');

        $this->assertSame([], $this->requests);
        $this->assertSame([], $this->fedexServices($response));
    }

    public function test_one_rejected_international_service_does_not_hide_the_others(): void
    {
        $this->zone('GB', ['enabled_services' => ['INTERNATIONAL_ECONOMY', 'INTERNATIONAL_PRIORITY']]);
        $this->serviceErrors['INTERNATIONAL_ECONOMY'] = [400, ['errors' => [[
            'code' => 'SERVICETYPE.NOT.ALLOWED', 'message' => 'Selected service is not allowed between origin and destination.',
        ]]]];

        $response = $this->rates(self::LONDON, [[$this->product(), 1]]);

        $this->assertTrue($response['success']);
        $this->assertSame(['INTERNATIONAL_PRIORITY'], $this->fedexServices($response));
    }

    public function test_no_enabled_service_for_the_route_makes_no_request(): void
    {
        $zone = $this->zone('GB', ['enabled_services' => ['FEDEX_GROUND', 'GROUND_HOME_DELIVERY', 'SMART_POST', 'FEDEX_2_DAY']]);

        $response = $this->rates(self::LONDON, [[$this->product(), 1]]);

        $this->assertSame([], $this->requests);
        $this->assertSame([$zone['flat']->id], collect($response['rates'])->pluck('method_id')->all());
    }

    // ------------------------------------------------------- other routes

    public function test_usa_to_canada_adds_fedex_international_ground(): void
    {
        $this->zone('CA');

        $response = $this->rates(self::TORONTO, [[$this->product(), 1]]);

        $this->assertTrue($response['success']);
        $this->assertEqualsCanonicalizing(['FEDEX_GROUND', 'INTERNATIONAL_ECONOMY', 'INTERNATIONAL_PRIORITY'], $this->requestedServices());

        $ground = $this->requestFor('FEDEX_GROUND')['requestedShipment'];
        $this->assertSame('US', $ground['customsClearanceDetail']['commodities'][0]['countryOfManufacture']);
        $this->assertSame('CA', $ground['recipient']['address']['countryCode']);
    }

    public function test_usa_to_another_international_destination(): void
    {
        $this->zone('JP');

        $response = $this->rates(self::TOKYO, [[$this->product(), 1]]);

        $this->assertTrue($response['success']);
        $this->assertEqualsCanonicalizing(['INTERNATIONAL_ECONOMY', 'INTERNATIONAL_PRIORITY'], $this->requestedServices());
        $this->assertNotEmpty($this->requestFor('INTERNATIONAL_ECONOMY')['requestedShipment']['customsClearanceDetail']['commodities']);
    }

    // ------------------------------------------------------- domestic (regression)

    public function test_usa_to_usa_requests_domestic_services_without_customs(): void
    {
        $this->zone('US');

        $response = $this->rates(self::LOS_ANGELES, [[$this->product(), 1]]);

        $this->assertTrue($response['success']);
        $this->assertEqualsCanonicalizing(
            ['FEDEX_GROUND', 'GROUND_HOME_DELIVERY', 'SMART_POST', 'FEDEX_2_DAY', 'STANDARD_OVERNIGHT'],
            $this->requestedServices()
        );

        foreach ($this->requests as $payload) {
            $this->assertArrayNotHasKey('customsClearanceDetail', $payload['requestedShipment']);
            $this->assertSame(['units' => 'LB', 'value' => '4'], $payload['requestedShipment']['requestedPackageLineItems'][0]['weight']);
        }
    }

    public function test_california_rates_keep_their_charges_and_response_keys(): void
    {
        $this->zone('US', ['enabled_services' => ['FEDEX_GROUND', 'FEDEX_2_DAY']]);

        $response = $this->rates(self::LOS_ANGELES, [[$this->product(), 1]]);

        $ground = collect($response['rates'])->firstWhere('service_type', 'FEDEX_GROUND');
        $this->assertSame(round($this->chargeFor('FEDEX_GROUND'), 2), $ground['total_charge']);
        $this->assertSame('USD', $ground['currency']);
        $this->assertTrue($ground['is_fedex']);
        $this->assertSame('fedex_realtime', $ground['method_type']);
        $this->assertSame(['FEDEX_2_DAY', 'FEDEX_GROUND'], $this->fedexServices($response));
    }

    public function test_declared_value_is_not_sent_for_smart_post(): void
    {
        $this->zone('US');

        $this->rates(self::LOS_ANGELES, [[$this->product(), 1]]);

        $this->assertArrayNotHasKey('declaredValue', $this->requestFor('SMART_POST')['requestedShipment']['requestedPackageLineItems'][0]);
        $this->assertSame(
            ['amount' => 74.72, 'currency' => 'USD'],
            $this->requestFor('FEDEX_2_DAY')['requestedShipment']['requestedPackageLineItems'][0]['declaredValue']
        );
    }

    // ------------------------------------------------------- residential / business

    public function test_residential_destination_is_a_boolean_and_allows_home_delivery(): void
    {
        $this->zone('US', ['destination_type' => 'RESIDENTIAL']);

        $this->rates(self::LOS_ANGELES, [[$this->product(), 1]]);

        $this->assertContains('GROUND_HOME_DELIVERY', $this->requestedServices());
        foreach ($this->requests as $payload) {
            $this->assertTrue($payload['requestedShipment']['recipient']['address']['residential']);
        }
    }

    public function test_business_destination_skips_home_delivery(): void
    {
        $this->zone('US', ['destination_type' => 'COMMERCIAL']);

        $this->rates(self::LOS_ANGELES, [[$this->product(), 1]]);

        $this->assertNotContains('GROUND_HOME_DELIVERY', $this->requestedServices());
        $this->assertContains('FEDEX_GROUND', $this->requestedServices());
        foreach ($this->requests as $payload) {
            $this->assertFalse($payload['requestedShipment']['recipient']['address']['residential']);
        }
    }

    public function test_business_destination_abroad_is_sent_as_not_residential(): void
    {
        $this->zone('GB', ['destination_type' => 'COMMERCIAL']);

        $this->rates(self::LONDON, [[$this->product(), 1]]);

        $this->assertFalse($this->requestFor('INTERNATIONAL_PRIORITY')['requestedShipment']['recipient']['address']['residential']);
    }
}
