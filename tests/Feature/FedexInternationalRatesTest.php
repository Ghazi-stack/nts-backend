<?php

namespace Tests\Feature;

use App\Http\Controllers\api\FedEx\FedexConfigurationController;
use App\Models\Currency;
use App\Models\FedexConfiguration;
use App\Models\ShippingMethod;
use App\Models\ShippingZone;
use App\Services\CurrencyConversionService;
use App\Services\FedEx\FedExAuthService;
use App\Services\FedEx\FedExRateService;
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
 * FedEx real-time rates through the real package builder, rate service and
 * FedEx request builder. FedEx itself is mocked (Http::fake); every request
 * payload is captured and checked against the FedEx Rate API
 * (rate/v1/rates/quotes) and the FedEx API Reference (service types,
 * package types, currency codes):
 *  - weights in the store's configured unit, converted to LB or KG
 *    (dimensions to IN or CM), never relabelled;
 *  - customs and declared values in the order currency, with its FedEx
 *    code (GBP -> UKL);
 *  - recipient.address.residential: the matched zone's FedEx destination
 *    type, as a JSON boolean;
 *  - services, packaging and settings of the matched zone's configuration
 *    (country zone before Rest of the World);
 *  - international: customsClearanceDetail.commodities from the products;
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

    /** Store exchange rates (USD default). */
    private const RATES = ['USD' => 1, 'GBP' => 0.8, 'PKR' => 280];

    /** @var array<int, array> captured FedEx request payloads */
    private array $requests = [];

    /** @var array<string, array{0:int, 1:array}> FedEx service code => [status, body] overrides */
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
        $schema->create('localization_settings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id')->unique();
            $table->json('country')->nullable();
            $table->json('physical_dimensions')->nullable();
            $table->json('date_timezone')->nullable();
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
        // Column defaults as migrated (packaging YOUR_PACKAGING, destination COMMERCIAL).
        $schema->create('fedex_configurations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('shipping_method_id');
            $table->string('client_id');
            $table->text('client_secret');
            $table->string('account_number');
            $table->string('api_base_url')->default('https://apis-sandbox.fedex.com');
            $table->string('ws_key')->nullable();
            $table->text('ws_password')->nullable();
            $table->string('meter_number')->nullable();
            $table->string('display_name')->default('FedEx');
            $table->string('dropoff_type')->default('DROPOFF_AT_FEDEX_LOCATION');
            $table->string('packaging_type')->default('YOUR_PACKAGING');
            $table->string('packing_method')->default('ALL_IN_ONE');
            $table->string('rate_type')->default('LIST');
            $table->boolean('include_package_value')->default(true);
            $table->string('destination_type')->default('COMMERCIAL');
            $table->json('enabled_services')->nullable();
            $table->boolean('is_connected')->default(false);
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

        foreach (self::RATES as $code => $rate) {
            Currency::create([
                'store_id' => self::STORE_ID, 'code' => $code, 'name' => $code, 'symbol' => $code,
                'decimal_places' => 2, 'exchange_rate' => $rate, 'is_default' => $code === 'USD',
                'is_transactional' => true, 'enabled' => true,
            ]);
        }

        // The store's own exchange rates are used; never an external rate.
        $conversion = Mockery::mock(CurrencyConversionService::class);
        $conversion->shouldNotReceive('convert');
        $this->app->instance(CurrencyConversionService::class, $conversion);

        // The existing OAuth flow is not under test: a token is issued.
        $auth = Mockery::mock(FedExAuthService::class);
        $auth->shouldReceive('getAccessToken')->andReturn('test-token');
        $this->app->instance(FedExAuthService::class, $auth);

        // Pounds and inches unless a test sets other units.
        $this->units('lbs', 'in');

        Http::fake(function (Request $request) {
            $payload = $request->data();
            $this->requests[] = $payload;
            $service = $payload['requestedShipment']['serviceType'] ?? '';

            if (isset($this->serviceErrors[$service])) {
                [$status, $body] = $this->serviceErrors[$service];

                return Http::response($body, $status);
            }

            // FedEx returns the account (USD) charge and, when a preferred
            // currency was asked for, the charge in that currency under its
            // FedEx code (GBP -> UKL).
            $details = [[
                'rateType' => 'ACCOUNT',
                'totalNetCharge' => $this->chargeFor($service),
                'currency' => 'USD',
            ]];
            $preferred = $payload['requestedShipment']['preferredCurrency'] ?? null;
            if ($preferred && $preferred !== 'USD') {
                array_unshift($details, [
                    'rateType' => 'PREFERRED_ACCOUNT_SHIPMENT',
                    'totalNetCharge' => round($this->chargeFor($service) * self::RATES[$preferred], 2),
                    'currency' => FedExRateService::fedexCurrencyCode($preferred),
                ]);
            }

            return Http::response(['output' => ['quoteDate' => '2026-12-09', 'rateReplyDetails' => [[
                'serviceType' => $service,
                'serviceName' => $service,
                'ratedShipmentDetails' => $details,
            ]]]]);
        });
    }

    // ------------------------------------------------------------ fixtures

    private function chargeFor(string $service): float
    {
        return 20 + (crc32($service) % 5000) / 100;
    }

    /** The store's localization physical dimensions units. */
    private function units(string $weight, string $length, string $factoring = 'product_depth'): void
    {
        DB::connection('tenant')->table('localization_settings')->updateOrInsert(['store_id' => self::STORE_ID], [
            'physical_dimensions' => json_encode([
                'length_unit' => $length, 'weight_unit' => $weight, 'decimal_token' => '.',
                'decimal_places' => 2, 'thousands_token' => ',', 'factoring_dimension' => $factoring,
            ]),
        ]);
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

    /** A zone (country, or Rest of the World for '*') with a flat rate and a FedEx method. */
    private function zone(string $country, array $fedex = []): array
    {
        $zone = ShippingZone::create([
            'store_id' => self::STORE_ID, 'name' => $country,
            'zone_type' => $country === '*' ? 'rest_of_world' : 'country',
            'countries' => [$country], 'is_active' => true,
        ]);
        $flat = ShippingMethod::create([
            'store_id' => self::STORE_ID, 'shipping_zone_id' => $zone->id, 'display_name' => 'Flat', 'is_active' => true,
            'method_type' => 'flat_rate', 'flat_rate_amount' => 30, 'flat_rate_type' => 'per_order',
        ]);
        $method = ShippingMethod::create([
            'store_id' => self::STORE_ID, 'shipping_zone_id' => $zone->id, 'display_name' => 'FedEx', 'is_active' => true,
            'method_type' => 'fedex_realtime', 'sort_order' => 1,
        ]);
        $config = null;
        if ($fedex !== ['none' => true]) {
            $config = FedexConfiguration::create(array_merge([
                'shipping_method_id' => $method->id, 'client_id' => 'client-a', 'client_secret' => 'secret-a',
                'account_number' => '740561073', 'api_base_url' => 'https://apis-sandbox.fedex.com',
                'rate_type' => 'ACCOUNT', 'dropoff_type' => 'DROPOFF_AT_FEDEX_LOCATION', 'destination_type' => 'RESIDENTIAL',
                'enabled_services' => self::ALL_SERVICES, 'include_package_value' => true, 'is_connected' => true,
            ], $fedex));
        }

        return ['zone' => $zone, 'flat' => $flat, 'fedex' => $method, 'config' => $config];
    }

    /** @param array<int, array{0:int,1:int}> $lines [productId, quantity] */
    private function rates(array $destination, array $lines, string $currency = 'USD'): array
    {
        $package = $this->package($lines);

        return app(ShippingRateService::class)->getCheckoutShippingRates($destination, $package, self::STORE_ID, self::ORIGIN, $currency);
    }

    private function package(array $lines): array
    {
        return app(ShippingPackageBuilder::class)->build(
            self::STORE_ID,
            array_map(fn ($line) => ['product_id' => $line[0], 'quantity' => $line[1]], $lines)
        );
    }

    /** @return array<int, string> service codes as sent to FedEx */
    private function requestedServices(): array
    {
        return array_map(fn ($payload) => $payload['requestedShipment']['serviceType'], $this->requests);
    }

    /** The request for a FedEx service code (as sent). */
    private function requestFor(string $service): array
    {
        foreach ($this->requests as $payload) {
            if ($payload['requestedShipment']['serviceType'] === $service) {
                return $payload;
            }
        }

        $this->fail("No FedEx request for {$service}.");
    }

    /** @return array<int, string> service codes of the returned FedEx rates (merchant codes) */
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
        // INTERNATIONAL_PRIORITY is sent as FedEx names it, and returned under the merchant's code.
        $this->assertEqualsCanonicalizing(['INTERNATIONAL_ECONOMY', 'FEDEX_INTERNATIONAL_PRIORITY'], $this->requestedServices());
        $this->assertSame(['INTERNATIONAL_ECONOMY', 'INTERNATIONAL_PRIORITY'], $this->fedexServices($response));

        $shipment = $this->requestFor('FEDEX_INTERNATIONAL_PRIORITY')['requestedShipment'];
        $this->assertSame(['postalCode' => '91723', 'countryCode' => 'US'], $shipment['shipper']['address']);
        $this->assertSame(['postalCode' => 'EC1V 9LT', 'countryCode' => 'GB', 'residential' => true], $shipment['recipient']['address']);
        $this->assertSame('YOUR_PACKAGING', $shipment['packagingType']);
        $this->assertSame('DROPOFF_AT_FEDEX_LOCATION', $shipment['pickupType']);
        $this->assertSame(['ACCOUNT', 'PREFERRED'], $shipment['rateRequestType']);

        // products.weight 0.00 -> dimensions.weight 4, in the store unit (lbs).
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

        // Package weight and value: the FedEx-shipped products only, and
        // the sum of the commodities.
        $this->assertSame('11.25', $shipment['requestedPackageLineItems'][0]['weight']['value']);
        $this->assertEqualsWithDelta(11.25, $commodities->sum(fn ($c) => $c['weight']['value']), 0.0001);
        $this->assertSame(201.94, $shipment['requestedPackageLineItems'][0]['declaredValue']['amount']);
    }

    /** The store's localization country. */
    private function storeCountry(string $code): void
    {
        DB::connection('tenant')->table('localization_settings')->where('store_id', self::STORE_ID)
            ->update(['country' => json_encode(['country_code' => $code, 'default_country' => $code])]);
    }

    public function test_a_product_without_a_country_of_origin_uses_the_store_default_country(): void
    {
        $this->zone('GB');
        // Not the US: the fallback is the store's saved country, not a constant.
        $this->storeCountry('PK');
        $marked = $this->product(['name' => 'Fan', 'commodity_description' => 'Cooling fan', 'country_of_origin' => 'CN']);
        $unmarked = $this->product(['name' => 'Rail', 'commodity_description' => 'Rail kit', 'country_of_origin' => null]);
        $blank = $this->product(['name' => 'Cable', 'commodity_description' => 'Power cable', 'country_of_origin' => '']);

        $response = $this->rates(self::LONDON, [[$marked, 1], [$unmarked, 2], [$blank, 1]]);

        $this->assertSame(['INTERNATIONAL_ECONOMY', 'INTERNATIONAL_PRIORITY'], $this->fedexServices($response));
        $countries = collect($this->requestFor('INTERNATIONAL_ECONOMY')['requestedShipment']['customsClearanceDetail']['commodities'])
            ->pluck('countryOfManufacture', 'description')->all();
        // The product's own country takes precedence.
        $this->assertSame(['Cooling fan' => 'CN', 'Rail kit' => 'PK', 'Power cable' => 'PK'], $countries);
    }

    public function test_without_a_valid_store_country_a_missing_product_country_is_reported(): void
    {
        $zone = $this->zone('GB');
        $this->storeCountry('');
        $noCountry = $this->product(['country_of_origin' => null]);

        $response = $this->rates(self::LONDON, [[$noCountry, 1]]);

        // Nothing invented: no FedEx request; the zone's other methods remain.
        $this->assertSame([], $this->requests);
        $this->assertSame([$zone['flat']->id], collect($response['rates'])->pluck('method_id')->all());

        $result = app(FedExRateService::class)->getRates(FedexConfiguration::query()->firstOrFail(), [
            'origin_postal_code' => '91723', 'origin_country_code' => 'US',
            'destination_postal_code' => 'EC1V 9LT', 'destination_country_code' => 'GB',
            'total_weight' => 4, 'weight_unit' => 'LB', 'package_value' => 74.72, 'value_currency' => 'USD',
            'customs_items' => [['product_id' => $noCountry, 'name' => 'Server Rail Kit', 'quantity' => 1, 'unit_price' => 74.72, 'line_total' => 74.72, 'weight' => 4]],
        ]);
        $this->assertSame(
            "Customs information is missing for international FedEx rates: product {$noCountry}: countryOfOrigin",
            $result['error']
        );
    }

    public function test_a_product_without_any_description_still_blocks_and_keeps_other_methods(): void
    {
        $zone = $this->zone('GB');
        $ok = $this->product();
        $nothing = $this->product(['name' => '', 'commodity_description' => '', 'country_of_origin' => 'US']);

        $response = $this->rates(self::LONDON, [[$ok, 1], [$nothing, 1]]);

        $this->assertSame([], $this->requests);
        $this->assertTrue($response['success']);
        $this->assertSame([$zone['flat']->id], collect($response['rates'])->pluck('method_id')->all());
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

    public function test_the_selected_service_is_quoted_under_its_merchant_code(): void
    {
        $zone = $this->zone('GB');

        $response = app(ShippingRateService::class)->getCheckoutShippingRates(
            self::LONDON, $this->package([[$this->product(), 1]]), self::STORE_ID, self::ORIGIN, 'USD',
            $zone['fedex']->id, 'INTERNATIONAL_PRIORITY'
        );

        $this->assertSame(['FEDEX_INTERNATIONAL_PRIORITY'], $this->requestedServices());
        $this->assertSame(['INTERNATIONAL_PRIORITY'], $this->fedexServices($response));
    }

    // ------------------------------------------------------- other routes

    public function test_california_to_canada_adds_fedex_international_ground(): void
    {
        $this->zone('CA');

        $response = $this->rates(self::TORONTO, [[$this->product(), 1]]);

        $this->assertTrue($response['success']);
        $this->assertEqualsCanonicalizing(['FEDEX_GROUND', 'INTERNATIONAL_ECONOMY', 'FEDEX_INTERNATIONAL_PRIORITY'], $this->requestedServices());

        $ground = $this->requestFor('FEDEX_GROUND')['requestedShipment'];
        $this->assertSame('US', $ground['customsClearanceDetail']['commodities'][0]['countryOfManufacture']);
        $this->assertSame('CA', $ground['recipient']['address']['countryCode']);
    }

    public function test_california_to_japan(): void
    {
        $this->zone('JP');

        $response = $this->rates(self::TOKYO, [[$this->product(), 1]]);

        $this->assertTrue($response['success']);
        $this->assertEqualsCanonicalizing(['INTERNATIONAL_ECONOMY', 'FEDEX_INTERNATIONAL_PRIORITY'], $this->requestedServices());
        $this->assertNotEmpty($this->requestFor('INTERNATIONAL_ECONOMY')['requestedShipment']['customsClearanceDetail']['commodities']);
    }

    public function test_a_country_without_postal_codes_is_quoted_without_a_postal_code(): void
    {
        $this->zone('HK');

        $response = $this->rates(['country_code' => 'HK', 'state' => null, 'postal_code' => null, 'city' => 'Hong Kong'], [[$this->product(), 1]]);

        $this->assertTrue($response['success']);
        $this->assertNotEmpty($this->requests);
        foreach ($this->requests as $request) {
            $this->assertSame('HK', $request['requestedShipment']['recipient']['address']['countryCode']);
            $this->assertArrayNotHasKey('postalCode', $request['requestedShipment']['recipient']['address']);
        }
    }

    public function test_us_and_canadian_addresses_send_their_state_code(): void
    {
        $this->zone('US');
        $this->rates(['country_code' => 'US', 'state' => 'US-CA', 'postal_code' => '90012', 'city' => 'Los Angeles'], [[$this->product(), 1]]);
        $this->assertNotEmpty($this->requests);
        foreach ($this->requests as $request) {
            $this->assertSame('CA', $request['requestedShipment']['recipient']['address']['stateOrProvinceCode']);
            // The store origin is sent without a state, as before.
            $this->assertArrayNotHasKey('stateOrProvinceCode', $request['requestedShipment']['shipper']['address']);
        }

        $this->requests = [];
        $this->zone('CA');
        $this->rates(self::TORONTO, [[$this->product(), 1]]);
        $this->assertSame('ON', $this->requests[0]['requestedShipment']['recipient']['address']['stateOrProvinceCode']);

        // Other countries: no state is sent, even when one is entered.
        $this->requests = [];
        $this->zone('GB');
        $this->rates(['country_code' => 'GB', 'state' => 'ENG', 'postal_code' => 'EC1V 9LT', 'city' => 'London'], [[$this->product(), 1]]);
        $this->assertArrayNotHasKey('stateOrProvinceCode', $this->requests[0]['requestedShipment']['recipient']['address']);
    }

    /** BigCommerce: US + Puerto Rico is quoted by FedEx exactly as country PR (international). */
    public function test_a_us_territory_is_quoted_as_its_own_country_in_the_us_zone(): void
    {
        $this->zone('US');

        $response = $this->rates(['country_code' => 'US', 'state' => 'PR', 'postal_code' => '00901', 'city' => 'San Juan'], [[$this->product(), 1]]);

        $this->assertTrue($response['success']);
        $this->assertSame('US', $response['zone']['name']);
        $this->assertEqualsCanonicalizing(['INTERNATIONAL_ECONOMY', 'FEDEX_INTERNATIONAL_PRIORITY'], $this->requestedServices());
        foreach ($this->requests as $request) {
            $address = $request['requestedShipment']['recipient']['address'];
            $this->assertSame('PR', $address['countryCode']);
            $this->assertSame('00901', $address['postalCode']);
            $this->assertArrayNotHasKey('stateOrProvinceCode', $address);
            $this->assertNotEmpty($request['requestedShipment']['customsClearanceDetail']['commodities']);
        }
    }

    /** BigCommerce offers no FedEx rate to APO/FPO addresses (US + AA/AE/AP); other methods stay. */
    public function test_a_us_military_address_gets_no_fedex_request(): void
    {
        $this->zone('US');

        $response = $this->rates(['country_code' => 'US', 'state' => 'AE', 'postal_code' => '09001', 'city' => 'APO'], [[$this->product(), 1]]);

        $this->assertSame([], $this->requests);
        $this->assertSame(['Flat'], array_column($response['rates'], 'display_name'));
    }

    // ------------------------------------------------------- zones

    public function test_a_country_zone_wins_over_rest_of_the_world_and_its_configuration_is_used(): void
    {
        $this->zone('*', ['enabled_services' => ['INTERNATIONAL_PRIORITY'], 'destination_type' => 'COMMERCIAL', 'packaging_type' => 'FEDEX_BOX']);
        $this->zone('GB', ['enabled_services' => ['INTERNATIONAL_ECONOMY'], 'destination_type' => 'RESIDENTIAL', 'packaging_type' => 'FEDEX_PAK', 'rate_type' => 'LIST']);

        $this->rates(self::LONDON, [[$this->product(), 1]]);

        $this->assertSame(['INTERNATIONAL_ECONOMY'], $this->requestedServices());
        $shipment = $this->requests[0]['requestedShipment'];
        $this->assertTrue($shipment['recipient']['address']['residential']);
        $this->assertSame('FEDEX_PAK', $shipment['packagingType']);
        $this->assertSame(['LIST', 'PREFERRED'], $shipment['rateRequestType']);
    }

    public function test_rest_of_the_world_is_used_when_no_country_zone_matches(): void
    {
        $this->zone('*', ['enabled_services' => ['INTERNATIONAL_PRIORITY'], 'destination_type' => 'COMMERCIAL', 'packaging_type' => 'FEDEX_BOX']);
        $this->zone('GB', ['enabled_services' => ['INTERNATIONAL_ECONOMY']]);

        $response = $this->rates(self::TOKYO, [[$this->product(), 1]]);

        $this->assertSame(['FEDEX_INTERNATIONAL_PRIORITY'], $this->requestedServices());
        $this->assertSame('rest_of_world', $response['zone']['type']);
        $shipment = $this->requests[0]['requestedShipment'];
        $this->assertFalse($shipment['recipient']['address']['residential']);
        $this->assertSame('FEDEX_BOX', $shipment['packagingType']);
    }

    public function test_an_invalid_packaging_type_is_not_sent(): void
    {
        $this->zone('US', ['enabled_services' => ['FEDEX_GROUND'], 'packaging_type' => 'NOT_A_BOX']);

        $this->rates(self::LOS_ANGELES, [[$this->product(), 1]]);

        $this->assertArrayNotHasKey('packagingType', $this->requests[0]['requestedShipment']);
    }

    // ------------------------------------------------------- destination type

    public function test_residential_configuration_sends_true_and_allows_home_delivery(): void
    {
        $this->zone('US', ['destination_type' => 'RESIDENTIAL']);

        $this->rates(self::LOS_ANGELES, [[$this->product(), 1]]);

        $this->assertContains('GROUND_HOME_DELIVERY', $this->requestedServices());
        foreach ($this->requests as $payload) {
            $this->assertTrue($payload['requestedShipment']['recipient']['address']['residential']);
        }
    }

    public function test_commercial_configuration_sends_false_and_skips_home_delivery(): void
    {
        $this->zone('US', ['destination_type' => 'COMMERCIAL']);

        $this->rates(self::LOS_ANGELES, [[$this->product(), 1]]);

        $this->assertNotContains('GROUND_HOME_DELIVERY', $this->requestedServices());
        $this->assertContains('FEDEX_GROUND', $this->requestedServices());
        foreach ($this->requests as $payload) {
            $this->assertFalse($payload['requestedShipment']['recipient']['address']['residential']);
        }
    }

    public function test_each_zone_uses_its_own_destination_type(): void
    {
        $this->zone('GB', ['destination_type' => 'COMMERCIAL']);
        $this->zone('JP', ['destination_type' => 'RESIDENTIAL']);
        $product = $this->product();

        $this->rates(self::LONDON, [[$product, 1]]);
        $london = $this->requests;
        $this->requests = [];
        $this->rates(self::TOKYO, [[$product, 1]]);

        $this->assertFalse($london[0]['requestedShipment']['recipient']['address']['residential']);
        $this->assertTrue($this->requests[0]['requestedShipment']['recipient']['address']['residential']);
    }

    public function test_changing_the_dashboard_setting_changes_the_next_request(): void
    {
        $zone = $this->zone('US', ['enabled_services' => ['FEDEX_GROUND'], 'destination_type' => 'RESIDENTIAL']);
        $product = $this->product();

        $this->rates(self::LOS_ANGELES, [[$product, 1]]);
        $zone['config']->update(['destination_type' => 'COMMERCIAL']);
        $this->rates(self::LOS_ANGELES, [[$product, 1]]);

        $this->assertTrue($this->requests[0]['requestedShipment']['recipient']['address']['residential']);
        $this->assertFalse($this->requests[1]['requestedShipment']['recipient']['address']['residential']);
    }

    // ------------------------------------------------------- weight and dimensions

    public function test_a_kilogram_store_sends_kilograms(): void
    {
        $this->units('kg', 'cm');
        $this->zone('GB');
        $first = $this->product(['weight' => 1.5, 'dimensions' => null]);
        $second = $this->product(['weight' => 0, 'dimensions' => json_encode(['weight' => 2.25])]);

        $package = $this->package([[$first, 2], [$second, 1]]);
        $this->rates(self::LONDON, [[$first, 2], [$second, 1]]);

        // The package stays in the store unit (no conversion before FedEx).
        $this->assertSame('KG', $package['weight_unit']);
        $this->assertSame(5.25, $package['total_weight']);

        $shipment = $this->requestFor('INTERNATIONAL_ECONOMY')['requestedShipment'];
        $this->assertSame(['units' => 'KG', 'value' => '5.25'], $shipment['requestedPackageLineItems'][0]['weight']);
        $weights = array_column($shipment['customsClearanceDetail']['commodities'], 'weight');
        $this->assertSame([['units' => 'KG', 'value' => 3.0], ['units' => 'KG', 'value' => 2.25]], $weights);
    }

    public function test_a_pound_store_sends_pounds(): void
    {
        $this->units('lbs', 'in');
        $this->zone('US', ['enabled_services' => ['FEDEX_GROUND']]);
        $productId = $this->product(['weight' => 3.5, 'dimensions' => null]);

        $package = $this->package([[$productId, 2]]);
        $this->rates(self::LOS_ANGELES, [[$productId, 2]]);

        $this->assertSame('LB', $package['weight_unit']);
        $this->assertSame(['units' => 'LB', 'value' => '7'], $this->requests[0]['requestedShipment']['requestedPackageLineItems'][0]['weight']);
    }

    public function test_a_gram_store_is_converted_to_kilograms(): void
    {
        $this->units('g', 'cm');
        $this->zone('GB');
        $first = $this->product(['weight' => 1500, 'dimensions' => null]);
        $second = $this->product(['weight' => 250, 'dimensions' => null]);

        $package = $this->package([[$first, 1], [$second, 3]]);
        $this->rates(self::LONDON, [[$first, 1], [$second, 3]]);

        $this->assertSame('G', $package['weight_unit']);
        $this->assertSame(2250.0, $package['total_weight']);
        $shipment = $this->requestFor('INTERNATIONAL_ECONOMY')['requestedShipment'];
        $this->assertSame(['units' => 'KG', 'value' => '2.25'], $shipment['requestedPackageLineItems'][0]['weight']);
        $this->assertSame(
            [['units' => 'KG', 'value' => 1.5], ['units' => 'KG', 'value' => 0.75]],
            array_column($shipment['customsClearanceDetail']['commodities'], 'weight')
        );
    }

    public function test_an_ounce_store_is_converted_to_pounds(): void
    {
        $this->units('oz', 'in');
        $this->zone('US', ['enabled_services' => ['FEDEX_GROUND']]);

        $this->rates(self::LOS_ANGELES, [[$this->product(['weight' => 24, 'dimensions' => null]), 2]]);

        $this->assertSame(['units' => 'LB', 'value' => '3'], $this->requests[0]['requestedShipment']['requestedPackageLineItems'][0]['weight']);
    }

    public function test_a_store_without_localization_settings_keeps_pounds(): void
    {
        // No setting: the default (lbs) applies, so historical weights,
        // always sent to FedEx as pounds, are read the same way.
        DB::connection('tenant')->table('localization_settings')->delete();
        $this->zone('US', ['enabled_services' => ['FEDEX_GROUND']]);
        $productId = $this->product();

        $package = $this->package([[$productId, 1]]);
        $this->rates(self::LOS_ANGELES, [[$productId, 1]]);

        $this->assertSame('LB', $package['weight_unit']);
        $this->assertSame(['units' => 'LB', 'value' => '4'], $this->requests[0]['requestedShipment']['requestedPackageLineItems'][0]['weight']);
    }

    public function test_a_merchant_kilogram_setting_is_not_replaced_by_the_default(): void
    {
        $this->units('kg', 'in');
        $this->zone('US', ['enabled_services' => ['FEDEX_GROUND']]);

        $this->rates(self::LOS_ANGELES, [[$this->product(), 1]]);

        $this->assertSame(['units' => 'KG', 'value' => '4'], $this->requests[0]['requestedShipment']['requestedPackageLineItems'][0]['weight']);
    }

    // ------------------------------------------------------- product dimensions

    public function test_kg_cm_store_sends_the_product_dimensions_json(): void
    {
        $this->units('kg', 'cm');
        $this->zone('GB');
        // Values as the dashboard saves them (strings).
        $productId = $this->product(['weight' => 0, 'dimensions' => json_encode(['weight' => '4', 'width' => '10', 'height' => '5', 'depth' => '20'])]);

        $this->rates(self::LONDON, [[$productId, 1]]);

        $package = $this->requestFor('INTERNATIONAL_ECONOMY')['requestedShipment']['requestedPackageLineItems'][0];
        $this->assertSame(['units' => 'KG', 'value' => '4'], $package['weight']);
        // FedEx length is the product depth; centimetres stay centimetres.
        $this->assertSame(['length' => 20, 'width' => 10, 'height' => 5, 'units' => 'CM'], $package['dimensions']);
    }

    public function test_the_dimensions_json_weight_is_not_replaced_by_the_top_level_weight(): void
    {
        $this->zone('US', ['enabled_services' => ['FEDEX_GROUND']]);
        $productId = $this->product(['weight' => 9, 'dimensions' => json_encode(['weight' => '4', 'width' => '0', 'height' => '0', 'depth' => '0'])]);

        $package = $this->package([[$productId, 2]]);
        $this->rates(self::LOS_ANGELES, [[$productId, 2]]);

        $this->assertSame(8.0, $package['total_weight']);
        $this->assertSame(['units' => 'LB', 'value' => '8'], $this->requests[0]['requestedShipment']['requestedPackageLineItems'][0]['weight']);
    }

    public function test_the_top_level_weight_is_used_only_without_a_dimensions_weight(): void
    {
        $this->zone('US', ['enabled_services' => ['FEDEX_GROUND']]);
        $productId = $this->product(['weight' => 3, 'dimensions' => json_encode(['width' => '1'])]);

        $this->rates(self::LOS_ANGELES, [[$productId, 1]]);

        $this->assertSame(['units' => 'LB', 'value' => '3'], $this->requests[0]['requestedShipment']['requestedPackageLineItems'][0]['weight']);
    }

    public function test_multiple_products_and_quantities_build_the_package(): void
    {
        $this->units('kg', 'cm');
        $this->zone('GB');
        $a = $this->product(['name' => 'A', 'commodity_description' => 'A', 'dimensions' => json_encode(['weight' => '1.5', 'width' => '10', 'height' => '5', 'depth' => '20'])]);
        $b = $this->product(['name' => 'B', 'commodity_description' => 'B', 'dimensions' => json_encode(['weight' => '0.5', 'width' => '12', 'height' => '3', 'depth' => '4'])]);
        // Free and fixed-cost products do not ship with FedEx: not in the box.
        $free = $this->product(['name' => 'F', 'free_shipping' => true, 'dimensions' => json_encode(['weight' => '50', 'width' => '99', 'height' => '99', 'depth' => '99'])]);
        $fixed = $this->product(['name' => 'X', 'fixed_shipping_cost' => 5, 'dimensions' => json_encode(['weight' => '50', 'width' => '0', 'height' => '0', 'depth' => '0'])]);

        $this->rates(self::LONDON, [[$a, 2], [$b, 3], [$free, 1], [$fixed, 1]]);

        $shipment = $this->requestFor('INTERNATIONAL_ECONOMY')['requestedShipment'];
        $package = $shipment['requestedPackageLineItems'][0];
        // 1.5 x 2 + 0.5 x 3
        $this->assertSame(['units' => 'KG', 'value' => '4.5'], $package['weight']);
        // Depth (the store's factoring dimension) stacks: 20 x 2 + 4 x 3;
        // width and height are the largest product's.
        $this->assertSame(['length' => 52, 'width' => 12, 'height' => 5, 'units' => 'CM'], $package['dimensions']);
        $this->assertSame(
            [['units' => 'KG', 'value' => 3.0], ['units' => 'KG', 'value' => 1.5]],
            array_column($shipment['customsClearanceDetail']['commodities'], 'weight')
        );
    }

    public function test_the_store_factoring_dimension_decides_which_side_stacks(): void
    {
        $this->units('lbs', 'in', 'product_height');
        $this->zone('US', ['enabled_services' => ['FEDEX_GROUND']]);
        $a = $this->product(['dimensions' => json_encode(['weight' => '1', 'width' => '10', 'height' => '5', 'depth' => '20'])]);
        $b = $this->product(['dimensions' => json_encode(['weight' => '1', 'width' => '12', 'height' => '3', 'depth' => '4'])]);

        $this->rates(self::LOS_ANGELES, [[$a, 2], [$b, 3]]);

        // Height stacks: 5 x 2 + 3 x 3; depth (length) and width are maxima.
        $this->assertSame(
            ['length' => 20, 'width' => 12, 'height' => 19, 'units' => 'IN'],
            $this->requests[0]['requestedShipment']['requestedPackageLineItems'][0]['dimensions']
        );
    }

    public function test_width_factoring_stacks_widths_with_quantities(): void
    {
        $this->units('kg', 'cm', 'product_width');
        $this->zone('US', ['enabled_services' => ['FEDEX_GROUND']]);
        $a = $this->product(['dimensions' => json_encode(['weight' => '1', 'width' => '10', 'height' => '5', 'depth' => '20'])]);
        $b = $this->product(['dimensions' => json_encode(['weight' => '1', 'width' => '12', 'height' => '3', 'depth' => '4'])]);

        $this->rates(self::LOS_ANGELES, [[$a, 2], [$b, 3]]);

        // Width stacks: 10 x 2 + 12 x 3; depth (length) and height are maxima.
        $this->assertSame(
            ['length' => 20, 'width' => 56, 'height' => 5, 'units' => 'CM'],
            $this->requests[0]['requestedShipment']['requestedPackageLineItems'][0]['dimensions']
        );
    }

    public function test_zero_or_missing_dimensions_send_no_dimensions(): void
    {
        $this->units('kg', 'cm');
        $this->zone('US', ['enabled_services' => ['FEDEX_GROUND']]);
        $zero = $this->product(['dimensions' => json_encode(['weight' => '4', 'width' => '0', 'height' => '0', 'depth' => '0'])]);
        $missing = $this->product(['dimensions' => json_encode(['weight' => '1'])]);
        $complete = $this->product(['dimensions' => json_encode(['weight' => '1', 'width' => '10', 'height' => '5', 'depth' => '20'])]);

        $this->rates(self::LOS_ANGELES, [[$zero, 1]]);
        $this->rates(self::LOS_ANGELES, [[$missing, 1]]);
        // One product without dimensions: the box is unknown, so none is sent.
        $this->rates(self::LOS_ANGELES, [[$complete, 1], [$zero, 1]]);

        foreach ($this->requests as $payload) {
            $package = $payload['requestedShipment']['requestedPackageLineItems'][0];
            $this->assertArrayNotHasKey('dimensions', $package);
            $this->assertSame('KG', $package['weight']['units']);
        }
        $this->assertSame('5', $this->requests[2]['requestedShipment']['requestedPackageLineItems'][0]['weight']['value']);
    }

    /** @return array<string, array{0:string, 1:string, 2:string, 3:string}> store weight, store length, FedEx weight, FedEx length */
    public static function unitCombinations(): array
    {
        return [
            'lbs + cm (defaults)' => ['lbs', 'cm', 'LB', 'CM'],
            'lbs + in' => ['lbs', 'in', 'LB', 'IN'],
            'kg + cm' => ['kg', 'cm', 'KG', 'CM'],
            'kg + in' => ['kg', 'in', 'KG', 'IN'],
        ];
    }

    /**
     * Weight and dimension units are independent: weight follows the
     * store's weight_unit, dimensions its length_unit (FedEx Rate API:
     * weight.units LB|KG, dimensions.units IN|CM, each only required to
     * be the same across packages).
     *
     * @dataProvider unitCombinations
     */
    public function test_weight_and_dimension_units_are_sent_independently(string $weight, string $length, string $fedexWeight, string $fedexLength): void
    {
        $this->units($weight, $length);
        $this->zone('US', ['enabled_services' => ['FEDEX_GROUND']]);

        // A package with dimensions and no units of its own: the store's.
        app(ShippingRateService::class)->getCheckoutShippingRates(self::LOS_ANGELES, [
            'total_weight' => 4, 'order_total' => 10, 'item_count' => 1, 'package_value' => 10,
            'package_length' => 30, 'package_width' => 20, 'package_height' => 10,
        ], self::STORE_ID, self::ORIGIN, 'USD');

        $package = $this->requests[0]['requestedShipment']['requestedPackageLineItems'][0];
        $this->assertSame(['units' => $fedexWeight, 'value' => '4'], $package['weight']);
        // Not converted to match the weight unit.
        $this->assertSame(['length' => 30, 'width' => 20, 'height' => 10, 'units' => $fedexLength], $package['dimensions']);
    }

    public function test_dimensions_keep_the_package_length_unit_whatever_the_weight_unit(): void
    {
        $this->zone('US', ['enabled_services' => ['FEDEX_GROUND']]);
        $config = FedexConfiguration::query()->firstOrFail();
        $base = [
            'origin_postal_code' => '91723', 'origin_country_code' => 'US',
            'destination_postal_code' => '90012', 'destination_country_code' => 'US',
            'package_value' => 10, 'value_currency' => 'USD',
            'package_length' => 30.48, 'package_width' => 20, 'package_height' => 10.4,
        ];

        app(FedExRateService::class)->getRates($config, $base + ['total_weight' => 2, 'weight_unit' => 'LB', 'dimension_unit' => 'CM']);
        app(FedExRateService::class)->getRates($config, $base + ['total_weight' => 2, 'weight_unit' => 'KG', 'dimension_unit' => 'IN']);
        // Grams are converted to KG; centimetres stay centimetres.
        app(FedExRateService::class)->getRates($config, $base + ['total_weight' => 2500, 'weight_unit' => 'G', 'dimension_unit' => 'CM']);

        $packages = array_map(fn ($payload) => $payload['requestedShipment']['requestedPackageLineItems'][0], $this->requests);
        $this->assertSame([
            [['units' => 'LB', 'value' => '2'], ['length' => 30, 'width' => 20, 'height' => 10, 'units' => 'CM']],
            [['units' => 'KG', 'value' => '2'], ['length' => 30, 'width' => 20, 'height' => 10, 'units' => 'IN']],
            [['units' => 'KG', 'value' => '2.5'], ['length' => 30, 'width' => 20, 'height' => 10, 'units' => 'CM']],
        ], array_map(fn ($package) => [$package['weight'], $package['dimensions']], $packages));
    }

    public function test_an_unknown_length_unit_sends_no_dimensions(): void
    {
        $this->zone('US', ['enabled_services' => ['FEDEX_GROUND']]);
        $config = FedexConfiguration::query()->firstOrFail();

        app(FedExRateService::class)->getRates($config, [
            'origin_postal_code' => '91723', 'origin_country_code' => 'US',
            'destination_postal_code' => '90012', 'destination_country_code' => 'US',
            'total_weight' => 2, 'weight_unit' => 'LB', 'dimension_unit' => 'FT',
            'package_length' => 3, 'package_width' => 2, 'package_height' => 1,
        ]);

        $package = $this->requests[0]['requestedShipment']['requestedPackageLineItems'][0];
        $this->assertSame(['units' => 'LB', 'value' => '2'], $package['weight']);
        $this->assertArrayNotHasKey('dimensions', $package);
    }

    public function test_an_unknown_weight_unit_is_never_relabelled(): void
    {
        $this->zone('US', ['enabled_services' => ['FEDEX_GROUND']]);
        $config = FedexConfiguration::query()->firstOrFail();

        $result = app(FedExRateService::class)->getRates($config, [
            'origin_postal_code' => '91723', 'origin_country_code' => 'US',
            'destination_postal_code' => '90012', 'destination_country_code' => 'US',
            'total_weight' => 2, 'weight_unit' => 'STONE',
        ]);

        $this->assertFalse($result['success']);
        $this->assertSame([], $this->requests);
    }

    // ------------------------------------------------------- currency

    public function test_a_usd_order_sends_usd(): void
    {
        $this->zone('GB');

        $this->rates(self::LONDON, [[$this->product(), 1]], 'USD');

        $shipment = $this->requestFor('INTERNATIONAL_ECONOMY')['requestedShipment'];
        $this->assertSame(['amount' => 74.72, 'currency' => 'USD'], $shipment['requestedPackageLineItems'][0]['declaredValue']);
        $this->assertSame('USD', $shipment['customsClearanceDetail']['commodities'][0]['customsValue']['currency']);
    }

    public function test_a_gbp_order_sends_gbp_values_with_the_fedex_code_and_returns_gbp(): void
    {
        $this->zone('GB');

        $response = $this->rates(self::LONDON, [[$this->product(), 2]], 'GBP');

        $shipment = $this->requestFor('INTERNATIONAL_ECONOMY')['requestedShipment'];
        // ISO code as the preferred currency; FedEx code for monetary values.
        $this->assertSame('GBP', $shipment['preferredCurrency']);
        $this->assertSame(['amount' => 119.55, 'currency' => 'UKL'], $shipment['requestedPackageLineItems'][0]['declaredValue']);
        $commodity = $shipment['customsClearanceDetail']['commodities'][0];
        $this->assertSame(['amount' => 59.78, 'currency' => 'UKL'], $commodity['unitPrice']);
        $this->assertSame(['amount' => 119.55, 'currency' => 'UKL'], $commodity['customsValue']);

        // FedEx's UKL charge is returned as GBP, unconverted.
        $rate = collect($response['rates'])->firstWhere('service_type', 'INTERNATIONAL_ECONOMY');
        $this->assertSame('GBP', $rate['currency']);
        $this->assertSame(round($this->chargeFor('INTERNATIONAL_ECONOMY') * 0.8, 2), $rate['total_charge']);
    }

    public function test_a_pkr_order_sends_pkr(): void
    {
        $this->zone('GB');

        $response = $this->rates(self::LONDON, [[$this->product(), 1]], 'PKR');

        $shipment = $this->requestFor('INTERNATIONAL_ECONOMY')['requestedShipment'];
        $this->assertSame('PKR', $shipment['preferredCurrency']);
        $this->assertSame(['amount' => 20921.6, 'currency' => 'PKR'], $shipment['requestedPackageLineItems'][0]['declaredValue']);
        $this->assertSame(['amount' => 20921.6, 'currency' => 'PKR'], $shipment['customsClearanceDetail']['commodities'][0]['customsValue']);
        $this->assertSame('PKR', collect($response['rates'])->firstWhere('service_type', 'INTERNATIONAL_ECONOMY')['currency']);
    }

    public function test_a_domestic_gbp_order_declares_its_value_in_gbp(): void
    {
        $this->zone('US', ['enabled_services' => ['FEDEX_GROUND']]);

        $this->rates(self::LOS_ANGELES, [[$this->product(), 1]], 'GBP');

        $this->assertSame(
            ['amount' => 59.78, 'currency' => 'UKL'],
            $this->requests[0]['requestedShipment']['requestedPackageLineItems'][0]['declaredValue']
        );
    }

    public function test_without_a_selected_currency_the_store_default_is_used(): void
    {
        Currency::query()->update(['is_default' => false]);
        Currency::query()->where('code', 'GBP')->update(['is_default' => true, 'exchange_rate' => 1]);
        Currency::query()->where('code', 'USD')->update(['exchange_rate' => 1.25]);
        $this->zone('US', ['enabled_services' => ['FEDEX_GROUND']]);

        $response = app(ShippingRateService::class)->getCheckoutShippingRates(
            self::LOS_ANGELES, $this->package([[$this->product(), 1]]), self::STORE_ID, self::ORIGIN, null
        );

        $shipment = $this->requests[0]['requestedShipment'];
        $this->assertArrayNotHasKey('preferredCurrency', $shipment);
        $this->assertSame(['amount' => 74.72, 'currency' => 'UKL'], $shipment['requestedPackageLineItems'][0]['declaredValue']);
        $this->assertSame('GBP', collect($response['rates'])->firstWhere('is_fedex', true)['currency']);
    }

    public function test_currency_codes_follow_the_fedex_table(): void
    {
        $this->assertSame('UKL', FedExRateService::fedexCurrencyCode('gbp'));
        $this->assertSame('JYE', FedExRateService::fedexCurrencyCode('JPY'));
        $this->assertSame('PKR', FedExRateService::fedexCurrencyCode('PKR'));
        $this->assertSame('USD', FedExRateService::fedexCurrencyCode('USD'));
        $this->assertSame('GBP', FedExRateService::isoCurrencyCode('UKL'));
        $this->assertSame('EUR', FedExRateService::isoCurrencyCode('EUR'));
        $this->assertTrue(FedExRateService::supportsCurrency('PKR'));
        $this->assertFalse(FedExRateService::supportsCurrency('XYZ'));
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

    // ------------------------------------------------------- one FedEx account for every zone

    public function test_a_new_zone_reuses_the_connected_fedex_account(): void
    {
        $this->zone('US', ['client_id' => 'connected-client', 'client_secret' => 'connected-secret', 'account_number' => '510087']);
        $uk = $this->zone('GB', ['none' => true]);
        request()->attributes->set('resolved_store', (object) ['legacy_store_id' => self::STORE_ID]);
        $controller = app(FedexConfigurationController::class);

        $shown = $controller->show($uk['fedex']->id)->getData(true);
        $saved = $controller->storeOrUpdate(\Illuminate\Http\Request::create('/', 'POST', [
            'enabledServices' => ['INTERNATIONAL_PRIORITY'],
            'destinationType' => 'COMMERCIAL',
        ]), $uk['fedex']->id)->getData(true);

        $this->assertTrue($shown['connectedAccountAvailable']);
        $this->assertTrue($saved['success']);
        $config = FedexConfiguration::query()->where('shipping_method_id', $uk['fedex']->id)->firstOrFail();
        $this->assertSame('connected-client', $config->client_id);
        $this->assertSame('connected-secret', $config->client_secret);
        $this->assertSame('510087', $config->account_number);
        $this->assertTrue($config->is_connected);
        // The zone keeps its own settings.
        $this->assertSame(['INTERNATIONAL_PRIORITY'], $config->enabled_services);
        $this->assertSame('COMMERCIAL', $config->destination_type);

        // Quotes for the zone use the shared account (and its cached token).
        $this->rates(self::LONDON, [[$this->product(), 1]]);
        $this->assertSame('510087', $this->requests[0]['accountNumber']['value']);
        $this->assertSame(
            FedExAuthService::tokenCacheKey(FedexConfiguration::query()->where('shipping_method_id', '!=', $uk['fedex']->id)->firstOrFail()),
            FedExAuthService::tokenCacheKey($config)
        );
    }

    public function test_credentials_sent_for_a_zone_are_kept(): void
    {
        $this->zone('US');
        $uk = $this->zone('GB', ['none' => true]);
        request()->attributes->set('resolved_store', (object) ['legacy_store_id' => self::STORE_ID]);

        app(FedexConfigurationController::class)->storeOrUpdate(\Illuminate\Http\Request::create('/', 'POST', [
            'clientId' => 'own-client', 'clientSecret' => 'own-secret', 'accountNumber' => '999',
        ]), $uk['fedex']->id);

        $config = FedexConfiguration::query()->where('shipping_method_id', $uk['fedex']->id)->firstOrFail();
        $this->assertSame('own-client', $config->client_id);
        $this->assertFalse((bool) $config->is_connected);
    }
}
