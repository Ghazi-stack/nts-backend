<?php

namespace Tests\Feature;

use App\Casts\MoneyDecimal;
use App\Models\Currency;
use App\Models\ShippingMethod;
use App\Models\ShippingZone;
use App\Services\CurrencyConversionService;
use App\Services\CurrencyConverter;
use App\Services\CurrencyPrecision;
use App\Services\FedEx\FedExRateService;
use App\Services\FedEx\ShippingRateService;
use App\Services\Shipping\ShippingDisplayCurrency;
use App\Services\Shipping\ShippingPackageBuilder;
use App\Services\TransactionalEmailContext;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

/**
 * Dynamic currency precision: every amount uses the decimal_places of its
 * currency from the store's settings (USD 2, EUR 2, GBP 6, PKR 3 here),
 * card amounts are capped at Stripe's minor unit, and a settings change
 * applies without code changes. SQLite tenant connection, no network.
 */
class CurrencyPrecisionTest extends TestCase
{
    private const STORE = 4;
    private const OTHER_STORE = 9;
    private const US = ['country_code' => 'US', 'state' => 'CA', 'postal_code' => '90210'];
    private const ORIGIN = ['postal_code' => '33139', 'country_code' => 'US', 'state' => 'FL', 'city' => 'Miami'];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['database.connections.tenant' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('tenant');
        MoneyDecimal::flushCache();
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
            $table->decimal('handling_fee_amount', 16, 6)->nullable();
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
            $table->decimal('flat_rate_amount', 16, 6)->nullable();
            $table->string('flat_rate_type')->nullable();
            $table->decimal('weight_threshold', 10, 2)->nullable();
            $table->decimal('weight_rate_amount', 16, 6)->nullable();
            $table->decimal('default_shipping_cost', 16, 6)->nullable();
            $table->string('rate_display_type')->nullable()->default('fixed');
            $table->json('ranges')->nullable();
            $table->decimal('free_shipping_min_order', 16, 6)->nullable();
            $table->boolean('use_discounted_subtotal')->default(false);
            $table->boolean('exclude_fixed_shipping_products')->default(false);
            $table->decimal('handling_fee_amount', 16, 6)->nullable();
            $table->string('handling_fee_amount_type')->nullable();
            $table->text('custom_description')->nullable();
            $table->timestamps();
        });
        $schema->create('fedex_configurations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('shipping_method_id');
            $table->timestamps();
        });
        $schema->create('products', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->string('name');
            $table->decimal('price', 16, 6)->default(0);
            $table->decimal('sale_price', 16, 6)->nullable();
            $table->decimal('weight', 10, 2)->nullable();
            $table->longText('dimensions')->nullable();
            $table->boolean('free_shipping')->default(false);
            $table->decimal('fixed_shipping_cost', 16, 6)->nullable();
        });
        $schema->create('store_shipping_address', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id')->nullable();
            $table->boolean('is_active')->default(true);
        });

        $this->app->instance(CurrencyConversionService::class, Mockery::mock(CurrencyConversionService::class));
        $this->app->instance(FedExRateService::class, Mockery::mock(FedExRateService::class));
    }

    // ------------------------------------------------------------ fixtures

    /** USD default (2), EUR transactional (2), GBP transactional (6), PKR display-only (3). */
    private function seedCurrencies(int $storeId = self::STORE, string $default = 'USD'): void
    {
        $rows = [
            'USD' => ['symbol' => '$', 'decimal_places' => 2, 'exchange_rate' => 1, 'is_transactional' => true],
            'EUR' => ['symbol' => '€', 'decimal_places' => 2, 'exchange_rate' => 0.9, 'is_transactional' => true],
            'GBP' => ['symbol' => '£', 'decimal_places' => 6, 'exchange_rate' => 0.8, 'is_transactional' => true],
            'PKR' => ['symbol' => 'Rs', 'decimal_places' => 3, 'exchange_rate' => 276.9316, 'is_transactional' => false],
        ];
        foreach ($rows as $code => $row) {
            Currency::create($row + [
                'store_id' => $storeId, 'code' => $code, 'name' => $code, 'enabled' => true,
                'is_default' => $code === $default,
            ]);
        }
    }

    private function currency(string $code, int $storeId = self::STORE): Currency
    {
        return Currency::where('store_id', $storeId)->where('code', $code)->firstOrFail();
    }

    private function rates(string $currency, int $storeId = self::STORE): array
    {
        $productId = DB::connection('tenant')->table('products')->insertGetId(['store_id' => $storeId, 'name' => 'P', 'price' => 10, 'weight' => 1]);
        $package = app(ShippingPackageBuilder::class)->build($storeId, [['product_id' => $productId, 'quantity' => 1]]);

        return app(ShippingRateService::class)->getCheckoutShippingRates(self::US, $package, $storeId, self::ORIGIN, $currency);
    }

    // ------------------------------------------------------ converter

    public function test_converter_uses_each_currencys_configured_decimals(): void
    {
        $this->seedCurrencies();
        $converter = app(CurrencyConverter::class);

        $this->assertSame(2, $converter->decimals($this->currency('USD')));
        $this->assertSame(2, $converter->decimals($this->currency('EUR')));
        $this->assertSame(6, $converter->decimals($this->currency('GBP')));
        $this->assertSame(3, $converter->decimals($this->currency('PKR')));

        $this->assertSame('12.35', $converter->round('12.345', $this->currency('USD')));
        $this->assertSame('12.35', $converter->round('12.345', $this->currency('EUR')));
        $this->assertSame('1.234568', $converter->round('1.2345675', $this->currency('GBP')));
        $this->assertSame('2769.316', $converter->fromDefault('10', $this->currency('PKR')));
        $this->assertSame('8.888889', $converter->fromDefault('11.1111111', $this->currency('GBP')));
    }

    public function test_unset_decimal_places_falls_back_to_the_provider_unit_not_two(): void
    {
        $converter = app(CurrencyConverter::class);

        $this->assertSame(2, $converter->decimals(new Currency(['code' => 'USD', 'decimal_places' => null])));
        $this->assertSame(0, $converter->decimals(new Currency(['code' => 'JPY', 'decimal_places' => null])));
        $this->assertSame(3, $converter->decimals(new Currency(['code' => 'KWD', 'decimal_places' => null])));
    }

    public function test_card_amounts_use_stripes_minor_unit_for_each_currency(): void
    {
        $this->seedCurrencies();
        $converter = app(CurrencyConverter::class);

        // USD/EUR unchanged: x100.
        $this->assertSame(1235, $converter->toMinorUnits('12.345', 'USD'));
        $this->assertSame(1235, $converter->toMinorUnits('12.345', $this->currency('EUR')));
        // GBP set to 6 decimals is still charged in pence.
        $this->assertSame(2, $converter->cardDecimals($this->currency('GBP')));
        $this->assertSame(123, $converter->toMinorUnits('1.234567', $this->currency('GBP')));
        // PKR set to 3 is capped at Stripe's 2.
        $this->assertSame(2, $converter->cardDecimals($this->currency('PKR')));
        $this->assertSame(276932, $converter->toMinorUnits('2769.316', $this->currency('PKR')));
        // Zero- and three-decimal currencies.
        $this->assertSame(1000, $converter->toMinorUnits('1000', 'JPY'));
        $this->assertSame(12345, $converter->toMinorUnits('12.345', 'KWD'));

        $this->assertSame('12.35', $converter->fromMinorUnits(1235, 'USD'));
        $this->assertSame('1000', $converter->fromMinorUnits(1000, 'JPY'));
        $this->assertSame('12.345', $converter->fromMinorUnits(12345, 'KWD'));
    }

    public function test_isk_and_ugx_are_charged_in_whole_units_sent_as_two_decimal_values(): void
    {
        $converter = app(CurrencyConverter::class);

        // docs.stripe.com/currencies: 5 ISK / 5 UGX is sent as 500; no fractions.
        foreach (['ISK', 'UGX'] as $code) {
            $this->assertSame(0, CurrencyConverter::providerExponent($code));
            $this->assertSame(2, CurrencyConverter::apiExponent($code));
            $this->assertSame(500, $converter->toMinorUnits('5', $code));
            $this->assertSame(500, $converter->toMinorUnits('5.4', $code));
            $this->assertSame(600, $converter->toMinorUnits('5.5', $code));
            $this->assertSame('5.00', $converter->fromMinorUnits(500, $code));
        }
        // Every other currency: the exponent of what is charged.
        foreach (['USD' => 2, 'EUR' => 2, 'GBP' => 2, 'PKR' => 2, 'HUF' => 2, 'TWD' => 2, 'JPY' => 0, 'KRW' => 0, 'KWD' => 3] as $code => $exponent) {
            $this->assertSame($exponent, CurrencyConverter::apiExponent($code), $code);
            $this->assertSame($exponent, CurrencyConverter::providerExponent($code), $code);
        }
        $this->assertSame(1250, $converter->toMinorUnits('12.5', 'HUF'));
    }

    // ------------------------------------------------------ precision helper

    public function test_precision_helper_reads_the_stores_own_settings(): void
    {
        $this->seedCurrencies();
        $this->seedCurrencies(self::OTHER_STORE, 'PKR');
        Currency::where('store_id', self::OTHER_STORE)->where('code', 'GBP')->update(['decimal_places' => 2]);
        $precision = app(CurrencyPrecision::class);

        $this->assertSame(6, $precision->decimals(self::STORE, 'gbp'));
        $this->assertSame(2, $precision->decimals(self::OTHER_STORE, 'GBP'), 'Each store has its own settings.');
        $this->assertSame(2, $precision->defaultDecimals(self::STORE));
        $this->assertSame(3, $precision->defaultDecimals(self::OTHER_STORE));
        $this->assertSame(0, $precision->decimals(self::STORE, 'JPY'), 'Not configured: provider unit.');

        $this->assertSame(1.234568, $precision->round(1.2345675, self::STORE, 'GBP'));
        $this->assertSame('1,234.568', $precision->number(1234.5678, self::STORE, 'PKR'));
        $this->assertSame('12.35', $precision->number(12.345, self::STORE, 'USD', ''));
        $this->assertSame('$12.35', $precision->format(12.345, self::STORE, 'USD'));
        $this->assertSame('£1.234568', $precision->format(1.2345675, self::STORE, 'GBP'));
    }

    public function test_changing_decimal_places_takes_effect_without_code_changes(): void
    {
        $this->seedCurrencies();
        $this->assertSame('1,234.568', app(CurrencyPrecision::class)->number(1234.5678, self::STORE, 'PKR'));

        $this->currency('PKR')->update(['decimal_places' => 0]);

        $this->assertSame('1,235', app(CurrencyPrecision::class)->number(1234.5678, self::STORE, 'PKR'));
        $this->assertSame('1235', app(CurrencyConverter::class)->round('1234.5678', $this->currency('PKR')));
    }

    public function test_email_money_uses_the_order_currency_format(): void
    {
        $this->seedCurrencies();

        $usd = TransactionalEmailContext::currencyFormat(['store_id' => self::STORE, 'currency_code' => 'USD', 'currency_symbol' => '$']);
        $pkr = TransactionalEmailContext::currencyFormat(['store_id' => self::STORE, 'currency_code' => 'PKR', 'currency_symbol' => 'Rs']);
        $jpy = TransactionalEmailContext::currencyFormat(['store_id' => self::STORE, 'currency_code' => 'JPY', 'currency_symbol' => '¥']);

        $this->assertSame('$1,234.50', TransactionalEmailContext::money(1234.5, $usd));
        $this->assertSame('Rs1,234.568', TransactionalEmailContext::money(1234.5678, $pkr));
        $this->assertSame('¥1,235', TransactionalEmailContext::money(1234.5, $jpy));
    }

    // ------------------------------------------------------ money cast

    public function test_money_cast_minimum_decimals_is_zero(): void
    {
        $this->assertSame('1000', MoneyDecimal::normalize('1000.000000'));
        $this->assertSame('12.5', MoneyDecimal::normalize('12.500000'));
        $this->assertSame('5.125', MoneyDecimal::normalize('5.125'));
        $this->assertSame('1.123457', MoneyDecimal::normalize(1.1234567));
        $this->assertSame('12.50', MoneyDecimal::normalize('12.5', 2));
        $this->assertSame('0', MoneyDecimal::normalize('0.000000'));
    }

    public function test_money_cast_shows_the_store_default_currency_decimals(): void
    {
        $this->seedCurrencies();
        $zone = ShippingZone::create(['store_id' => self::STORE, 'name' => 'US', 'countries' => ['US'], 'handling_fee_amount' => 2.5]);
        $method = ShippingMethod::create([
            'store_id' => self::STORE, 'shipping_zone_id' => $zone->id, 'display_name' => 'M',
            'method_type' => 'flat_rate', 'flat_rate_amount' => 7.1234,
        ]);

        // USD (2): unchanged "12.50"-style strings, extra digits kept.
        $this->assertSame('2.50', $zone->fresh()->handling_fee_amount);
        $this->assertSame('7.1234', $method->fresh()->flat_rate_amount);

        // A JPY (0 decimals) default store: no forced ".00".
        $this->seedCurrencies(self::OTHER_STORE, 'GBP');
        Currency::create(['store_id' => self::OTHER_STORE, 'code' => 'JPY', 'name' => 'JPY', 'decimal_places' => 0, 'exchange_rate' => 150, 'enabled' => true]);
        Currency::where('store_id', self::OTHER_STORE)->update(['is_default' => false]);
        Currency::where('store_id', self::OTHER_STORE)->where('code', 'JPY')->update(['is_default' => true]);
        MoneyDecimal::flushCache();
        $jpyZone = ShippingZone::create(['store_id' => self::OTHER_STORE, 'name' => 'JP', 'countries' => ['JP'], 'handling_fee_amount' => 500]);

        $this->assertSame('500', $jpyZone->fresh()->handling_fee_amount);
    }

    // ------------------------------------------------------ shipping

    public function test_shipping_rates_use_the_quoted_currencys_decimals(): void
    {
        $this->seedCurrencies();
        $zone = ShippingZone::create([
            'store_id' => self::STORE, 'name' => 'US', 'countries' => ['US'],
            'handling_fee_type' => 'single', 'handling_fee_amount' => 1.111, 'handling_fee_amount_type' => 'fixed',
            'show_handling_fee_separately' => true,
        ]);
        $method = ShippingMethod::create([
            'store_id' => self::STORE, 'shipping_zone_id' => $zone->id, 'display_name' => 'Flat',
            'method_type' => 'flat_rate', 'flat_rate_amount' => 7.123, 'flat_rate_type' => 'per_order',
        ]);

        // USD (default, 2): settings amounts are rounded to 2.
        $usd = collect($this->rates('USD')['rates'])->firstWhere('method_id', $method->id);
        $this->assertSame(8.23, $usd['total_charge']);
        $this->assertSame(1.11, $usd['handling_fee']);
        $this->assertSame(7.12, $usd['shipping_charge']);

        // GBP (transactional, 6): converted once with the saved rate, 6 decimals, parts add up.
        $gbp = collect($this->rates('GBP')['rates'])->firstWhere('method_id', $method->id);
        $this->assertSame('GBP', $gbp['currency']);
        $this->assertSame(6.584, $gbp['total_charge']);
        $this->assertSame(0.888, $gbp['handling_fee']);
        $this->assertEqualsWithDelta($gbp['total_charge'], $gbp['shipping_charge'] + $gbp['handling_fee'], 1e-9);
    }

    public function test_display_only_rate_parts_are_shown_at_display_precision_and_charge_stays_default(): void
    {
        $this->seedCurrencies();
        $rate = [
            'total_charge' => 8.23, 'shipping_charge' => 7.12, 'handling_fee' => 1.11, 'currency' => 'USD', 'decimals' => 2,
            'breakdown' => ['method_charge' => 7.12, 'fixed_product_charge' => 0.0, 'handling_fee' => 1.11],
        ];

        $shown = app(ShippingDisplayCurrency::class)->convertRate($rate, $this->currency('PKR'), $this->currency('USD'));

        $this->assertSame('PKR', $shown['currency']);
        $this->assertSame(2279.147, $shown['total_charge']);
        $this->assertSame(307.394, $shown['handling_fee']);
        $this->assertSame(1971.753, $shown['shipping_charge']);
        $this->assertSame(3, $shown['decimals']);
        $this->assertEqualsWithDelta($shown['total_charge'], $shown['breakdown']['method_charge'] + $shown['breakdown']['handling_fee'], 1e-9);
        // The charged amount stays in the default currency (display only).
        $this->assertSame(8.23, $shown['chargeTotal']);
        $this->assertSame('USD', $shown['chargeCurrency']);
    }

    public function test_display_only_quote_is_converted_once(): void
    {
        $this->seedCurrencies();
        [$quoteIn, $display, $charge] = app(ShippingDisplayCurrency::class)->resolve(self::STORE, 'PKR');

        // Rates are quoted in the default (charge) currency, not converted twice.
        $this->assertSame('USD', $quoteIn);
        $this->assertSame('PKR', $display->code);
        $this->assertSame('USD', $charge->code);
    }
}
