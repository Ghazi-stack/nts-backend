<?php

namespace Tests\Feature;

use App\Models\Currency;
use App\Services\CurrencyCatalog;
use App\Services\CurrencyConverter;
use App\Services\CurrencyRateService;
use App\Services\TenantCredentialResolver;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

/**
 * Currency module (BigCommerce-style): catalog, conversion, rates,
 * dashboard management and storefront endpoints.
 *
 * sqlite in-memory central + tenant databases, no external calls:
 * the exchange-rate provider is faked with Http::fake().
 */
class CurrencyModuleTest extends TestCase
{
    private const STORE_HASH = 'store-abcdefghijkl';
    private const STORE_ID = 10;
    private const OTHER_STORE_ID = 11;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.connections.central' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.connections.tenant'  => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        ]);
        DB::purge('central');
        DB::purge('tenant');

        Schema::connection('central')->create('stores', function (Blueprint $table) {
            $table->id();
            $table->string('store_hash')->unique();
            $table->unsignedBigInteger('legacy_store_id')->nullable();
            $table->string('provisioning_status')->default('active');
            $table->timestamp('updated_at')->nullable();
        });
        DB::connection('central')->table('stores')->insert([
            'store_hash' => self::STORE_HASH, 'legacy_store_id' => self::STORE_ID,
        ]);

        // Mirrors database/migrations/tenant/2026_10_22_000001_create_currencies_table.php.php
        Schema::connection('tenant')->create('currencies', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id')->index();
            $table->string('code', 3);
            $table->string('name');
            $table->string('symbol', 10)->nullable();
            $table->string('symbol_location')->default('left');
            $table->string('decimal_token', 1)->default('.');
            $table->string('thousands_token', 1)->default(',');
            $table->unsignedTinyInteger('decimal_places')->default(2);
            $table->decimal('exchange_rate', 15, 6)->default(1);
            $table->boolean('is_default')->default(false);
            $table->boolean('is_transactional')->default(false);
            $table->boolean('auto_update')->default(false);
            $table->json('default_for_countries')->nullable();
            $table->boolean('enabled')->default(true);
            $table->timestamps();
            $table->unique(['store_id', 'code']);
        });
        (require database_path('migrations/tenant/2026_12_01_000004_add_rate_tracking_to_currencies_table.php'))->up();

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
            $table->timestamps();
        });

        $store = DB::connection('central')->table('stores')->first();
        $resolver = Mockery::mock(TenantCredentialResolver::class);
        $resolver->shouldReceive('connectByStoreHash')->andReturn($store);
        $resolver->shouldReceive('disconnect')->zeroOrMoreTimes();
        $this->app->instance(TenantCredentialResolver::class, $resolver);

        // Never reach the real provider.
        Http::preventStrayRequests();
    }

    // ---------------------------------------------------------------- helpers

    private function currency(string $code, array $attrs = []): Currency
    {
        return Currency::create(array_merge([
            'store_id' => self::STORE_ID, 'code' => $code, 'name' => $code, 'symbol' => $code,
            'exchange_rate' => 1, 'decimal_places' => 2, 'enabled' => true,
            'is_default' => false, 'is_transactional' => false, 'auto_update' => false,
        ], $attrs));
    }

    private function gbpDefault(): Currency
    {
        return $this->currency('GBP', ['symbol' => '£', 'is_default' => true, 'is_transactional' => true]);
    }

    private function offlinePaymentMethod(array $currencies = ['*']): void
    {
        DB::connection('tenant')->table('store_payment_methods')->insert([
            'store_id' => self::STORE_ID, 'method_code' => 'cod', 'category' => 'offline',
            'display_name' => 'Cash on delivery', 'is_enabled' => true, 'is_configured' => true,
            'available_currencies' => json_encode($currencies), 'configuration' => json_encode([]),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function fakeRates(array $rates): void
    {
        Http::fake([
            'api.frankfurter.dev/v2/rate/*' => function ($request) use ($rates) {
                $to = strtoupper(basename(parse_url($request->url(), PHP_URL_PATH)));
                return isset($rates[$to])
                    ? Http::response(['date' => '2026-12-01', 'rate' => $rates[$to]])
                    : Http::response(['message' => 'not found'], 404);
            },
            'api.frankfurter.dev/v2/rates*' => function () use ($rates) {
                return Http::response(array_map(
                    fn($code, $rate) => ['date' => '2026-12-01', 'base' => 'GBP', 'quote' => $code, 'rate' => $rate],
                    array_keys($rates),
                    $rates
                ));
            },
        ]);
    }

    /**
     * Dashboard calls without auth/store/permission middleware (the store
     * comes from the storeId header); route model binding stays active.
     */
    private function dashboard(): self
    {
        return $this->withoutMiddleware([
            \App\Http\Middleware\Authenticate::class,
            \Illuminate\Auth\Middleware\Authenticate::class,
            \App\Http\Middleware\CheckPermission::class,
            \App\Http\Middleware\ResolveStoreByHash::class,
            \App\Http\Middleware\ConnectTenantDatabase::class,
            \App\Http\Middleware\ResolveDashboardTenant::class,
            \App\Http\Middleware\LogStaffSettingsChange::class,
        ]);
    }

    private function headers(): array
    {
        return ['storeId' => (string) self::STORE_ID];
    }

    private function web(string $uri)
    {
        return $this->getJson($uri, ['X-Store-Hash' => self::STORE_HASH]);
    }

    // ------------------------------------------------------- catalog/convert

    public function test_catalog_has_iso_currencies_with_cldr_metadata(): void
    {
        $catalog = app(CurrencyCatalog::class);

        $this->assertSame('£', $catalog->find('gbp')['symbol']);
        $this->assertSame(0, $catalog->find('JPY')['decimalPlaces']);
        $this->assertSame(3, $catalog->find('KWD')['decimalPlaces']);
        $this->assertNull($catalog->find('XXX'));
        $this->assertSame(['PKR'], $catalog->currenciesForCountry('pk'));
        $this->assertContains('EUR', $catalog->currenciesForCountry('DE'));
        $this->assertTrue($catalog->isCountry('GB'));
        $this->assertFalse($catalog->isCountry('ZZ'));
    }

    public function test_conversion_direction_rounding_and_reverse(): void
    {
        $gbp = $this->gbpDefault();
        $pkr = $this->currency('PKR', ['exchange_rate' => 364.874523, 'symbol' => 'Rs', 'symbol_location' => 'right',
            'thousands_token' => ',', 'decimal_token' => '.']);
        $jpy = $this->currency('JPY', ['exchange_rate' => 197.5, 'decimal_places' => 0]);
        $converter = app(CurrencyConverter::class);

        // 1 default = rate × target
        $this->assertSame('36487.45', $converter->fromDefault('100', $pkr));
        $this->assertSame('100.00', $converter->toDefault('36487.45', $pkr, $gbp));
        $this->assertSame('100.00', $converter->fromDefault(100, $gbp));
        $this->assertSame('1975', $converter->fromDefault('9.999', $jpy)); // 1974.80 → 1975 (0 decimals)
        $this->assertSame('0.30', $converter->round(0.1 + 0.2, $gbp));     // no float artefacts
        $this->assertSame(3648745, $converter->toMinorUnits('36487.45', $pkr));
        $this->assertSame('36,487.45 Rs', $converter->format('36487.45', $pkr));
        $this->assertSame('£1,234.50', $converter->format('1234.5', $gbp));
    }

    public function test_converter_rejects_invalid_rate(): void
    {
        $this->gbpDefault();
        $bad = $this->currency('EUR', ['exchange_rate' => 0]);

        $this->expectException(\InvalidArgumentException::class);
        app(CurrencyConverter::class)->fromDefault('10', $bad);
    }

    // --------------------------------------------------------------- rates

    public function test_rebase_makes_default_one_and_is_idempotent(): void
    {
        $this->currency('USD', ['exchange_rate' => 1, 'is_transactional' => true]);
        $this->currency('GBP', ['exchange_rate' => 0.758180, 'is_default' => true, 'is_transactional' => true]);
        $this->currency('PKR', ['exchange_rate' => 276.96, 'is_transactional' => true]);
        $service = app(CurrencyRateService::class);

        $this->assertSame(3, $service->rebaseToDefault(self::STORE_ID));
        $this->assertSame(0, $service->rebaseToDefault(self::STORE_ID));

        $rates = Currency::pluck('exchange_rate', 'code');
        $this->assertSame('1.000000', $rates['GBP']);
        $this->assertSame('1.318948', $rates['USD']);
        $this->assertSame('365.295840', $rates['PKR']);
    }

    public function test_scheduled_refresh_updates_only_display_only_auto_currencies(): void
    {
        $this->gbpDefault();
        $this->currency('PKR', ['exchange_rate' => 300, 'is_transactional' => true, 'auto_update' => true]);
        $this->currency('EUR', ['exchange_rate' => 1.1, 'auto_update' => true]);
        $this->currency('ZAR', ['exchange_rate' => 20, 'auto_update' => false]);
        $this->fakeRates(['PKR' => 362.24, 'EUR' => 1.2022, 'ZAR' => 22.66]);

        $this->artisan('currencies:update-rates')->assertExitCode(0);

        $rows = Currency::get()->keyBy('code');
        $this->assertSame('300.000000', $rows['PKR']->exchange_rate); // transactional: static
        $this->assertSame('1.202200', $rows['EUR']->exchange_rate);   // display-only + auto
        $this->assertSame('20.000000', $rows['ZAR']->exchange_rate);  // static
        $this->assertSame('frankfurter', $rows['EUR']->rate_source);
        $this->assertNotNull($rows['EUR']->rate_updated_at);
    }

    public function test_scheduled_refresh_fails_visibly_when_the_rate_provider_is_down(): void
    {
        $this->gbpDefault();
        $eur = $this->currency('EUR', ['exchange_rate' => 1.1, 'auto_update' => true]);
        Http::fake(['api.frankfurter.dev/*' => Http::response(['message' => 'down'], 500)]);

        // Nothing could be refreshed: a failed run, not "Done".
        $this->artisan('currencies:update-rates')->assertExitCode(1);

        $this->assertSame('1.100000', $eur->refresh()->exchange_rate);
    }

    public function test_provider_failure_keeps_previous_rate_and_records_error(): void
    {
        $this->gbpDefault();
        $eur = $this->currency('EUR', ['exchange_rate' => 1.1, 'auto_update' => true]);
        Http::fake(['api.frankfurter.dev/*' => Http::response(['message' => 'down'], 500)]);

        $result = app(CurrencyRateService::class)->refreshAutoRates(self::STORE_ID);

        $this->assertSame(['EUR'], $result['missing']);
        $eur->refresh();
        $this->assertSame('1.100000', $eur->exchange_rate);
        $this->assertNotNull($eur->rate_last_error);
        $this->assertNotNull($eur->rate_last_attempt_at);
    }

    public function test_invalid_provider_rates_are_rejected(): void
    {
        $this->assertFalse(CurrencyRateService::isValidRate(0));
        $this->assertFalse(CurrencyRateService::isValidRate(-1));
        $this->assertFalse(CurrencyRateService::isValidRate('abc'));
        $this->assertFalse(CurrencyRateService::isValidRate(1e12));
        $this->assertTrue(CurrencyRateService::isValidRate('364.874523'));
    }

    // ------------------------------------------------------------ dashboard

    public function test_first_currency_becomes_enabled_default_with_rate_one(): void
    {
        $response = $this->dashboard()->postJson('/api/dashboard/currencies', [
            'code' => 'gbp', 'name' => 'British pound', 'exchangeRate' => 5, 'enabled' => true,
        ], $this->headers());

        $response->assertStatus(201)
            ->assertJsonPath('data.isDefault', true)
            ->assertJsonPath('data.isTransactional', true)
            ->assertJsonPath('data.exchangeRate', '1.000000')
            ->assertJsonPath('data.symbol', '£')       // from catalog
            ->assertJsonPath('data.rateMode', 'base');
    }

    public function test_store_rejects_unknown_code_zero_rate_and_duplicates(): void
    {
        $this->gbpDefault();

        $this->dashboard()->postJson('/api/dashboard/currencies', ['code' => 'XYZ', 'name' => 'X', 'exchangeRate' => 1], $this->headers())
            ->assertStatus(422)->assertJsonPath('message', 'Unsupported currency code: XYZ.');
        $this->dashboard()->postJson('/api/dashboard/currencies', ['code' => 'EUR', 'name' => 'Euro', 'exchangeRate' => 0], $this->headers())
            ->assertStatus(422);
        $this->dashboard()->postJson('/api/dashboard/currencies', ['code' => 'GBP', 'name' => 'Pound', 'exchangeRate' => 1], $this->headers())
            ->assertStatus(422)->assertJsonPath('message', 'This currency is already added for this store.');
    }

    public function test_display_only_currency_loads_live_rate_and_auto_updates(): void
    {
        $this->gbpDefault();
        $this->fakeRates(['EUR' => 1.2022]);

        $this->dashboard()->postJson('/api/dashboard/currencies', [
            'code' => 'EUR', 'name' => 'Euro', 'isTransactional' => false, 'autoUpdate' => true,
        ], $this->headers())
            ->assertStatus(201)
            ->assertJsonPath('data.exchangeRate', '1.202200')
            ->assertJsonPath('data.isDisplayOnly', true)
            ->assertJsonPath('data.rateMode', 'dynamic')
            ->assertJsonPath('data.rateSource', 'frankfurter')
            ->assertJsonPath('data.symbol', '€')
            ->assertJsonPath('data.decimalPlaces', 2);
    }

    /**
     * A transactional currency can be added before any payment method
     * accepts it. As in BigCommerce the storefront lists every visible
     * currency; paymentAvailable is true only while an enabled payment
     * method of this store accepts it (exact code or "*"). Display-only
     * currencies are always payable (charged in the default).
     */
    public function test_transactional_currency_can_be_added_before_its_payment_method(): void
    {
        $this->gbpDefault();
        $this->currency('EUR', ['exchange_rate' => 1.2]); // display-only

        $created = $this->dashboard()->postJson('/api/dashboard/currencies', [
            'code' => 'ALL', 'name' => 'Albanian Lek', 'symbol' => 'ALL', 'symbolLocation' => 'left',
            'decimalToken' => '.', 'thousandsToken' => ',', 'decimalPlaces' => 2, 'exchangeRate' => 82.67,
            'isTransactional' => true, 'autoUpdate' => true, 'defaultForCountries' => ['AL'], 'enabled' => true, 'isDefault' => false,
        ], $this->headers());
        $created->assertStatus(201)
            ->assertJsonPath('data.code', 'ALL')
            ->assertJsonPath('data.isTransactional', true)
            ->assertJsonPath('data.autoUpdate', false)  // transactional -> static
            ->assertJsonPath('data.rateMode', 'static')
            ->assertJsonPath('data.rateSource', 'manual');
        $this->assertTrue((bool) Currency::where('store_id', self::STORE_ID)->where('code', 'ALL')->value('is_transactional'));
        // Storefront requests below run with their middleware (store from
        // X-Store-Hash): drop the no-op stand-ins dashboard() bound.
        foreach ([\App\Http\Middleware\ResolveStoreByHash::class, \App\Http\Middleware\ConnectTenantDatabase::class] as $middleware) {
            unset($this->app[$middleware]);
        }

        // code => paymentAvailable
        $storefront = fn () => collect($this->web('/api/web/currencies')->assertOk()->json('data'))
            ->mapWithKeys(fn ($c) => [$c['code'] => $c['paymentAvailable']])->all();
        $listed = ['GBP' => true, 'ALL' => true, 'EUR' => true];
        $unpaid = ['GBP' => true, 'ALL' => false, 'EUR' => true];
        $methods = DB::connection('tenant')->table('store_payment_methods');
        $method = fn (string $code, array $currencies, int $storeId = self::STORE_ID) => $methods->insertGetId([
            'store_id' => $storeId, 'method_code' => $code, 'category' => 'offline', 'display_name' => $code,
            'is_enabled' => true, 'is_configured' => true, 'available_currencies' => json_encode($currencies),
            'configuration' => json_encode([]), 'created_at' => now(), 'updated_at' => now(),
        ]);

        // No payment method accepts ALL: still listed (BigCommerce), not payable;
        // the country mapping still matches it.
        $this->assertSame($unpaid, $storefront());
        $this->web('/api/web/currencies/for-country?country=AL')->assertOk()
            ->assertJsonPath('data.matched', true)->assertJsonPath('data.currency.code', 'ALL');
        // Another store's payment method never counts.
        $method('bank_deposit', ['ALL'], self::STORE_ID + 1);
        $this->assertSame($unpaid, $storefront());

        // An enabled method of this store accepts ALL: payable, no change to the currency needed.
        $own = $method('cash_on_delivery', ['ALL']);
        $this->assertSame($listed, $storefront());

        // Disabled again: listed but no longer payable.
        $methods->where('id', $own)->update(['is_enabled' => false]);
        $this->assertSame($unpaid, $storefront());

        // A method accepting every currency ("*") also counts.
        $method('check', ['*']);
        $this->assertSame($listed, $storefront());

        // Editing: a display-only currency may become transactional without a
        // payment method (accepted here by "*"); nothing else changed.
        $eur = Currency::where('store_id', self::STORE_ID)->where('code', 'EUR')->firstOrFail();
        $this->dashboard()->putJson("/api/dashboard/currencies/{$eur->id}", ['isTransactional' => true], $this->headers())
            ->assertOk()->assertJsonPath('data.isTransactional', true);
        $this->assertSame(3, Currency::where('store_id', self::STORE_ID)->count());
    }

    public function test_country_defaults_validated_and_unique_per_store(): void
    {
        $this->gbpDefault();
        $this->currency('EUR', ['exchange_rate' => 1.2, 'default_for_countries' => ['DE', 'FR']]);
        $usd = $this->currency('USD', ['exchange_rate' => 1.3]);

        $this->dashboard()->putJson("/api/dashboard/currencies/{$usd->id}", ['defaultForCountries' => ['ZZ']], $this->headers())
            ->assertStatus(422)->assertJsonPath('message', 'Invalid country code(s): ZZ');

        $this->dashboard()->putJson("/api/dashboard/currencies/{$usd->id}", ['defaultForCountries' => ['us', 'de']], $this->headers())
            ->assertStatus(422)
            ->assertJsonPath('conflicts.0.country', 'DE')
            ->assertJsonPath('conflicts.0.currency', 'EUR');

        $this->dashboard()->putJson("/api/dashboard/currencies/{$usd->id}", ['defaultForCountries' => ['us', 'US', 'pr']], $this->headers())
            ->assertOk()->assertJsonPath('data.defaultForCountries', ['US', 'PR']);
    }

    public function test_default_currency_cannot_be_disabled_and_keeps_rate_one(): void
    {
        $gbp = $this->gbpDefault();

        $this->dashboard()->putJson("/api/dashboard/currencies/{$gbp->id}", ['enabled' => false], $this->headers())
            ->assertStatus(422);

        $this->dashboard()->putJson("/api/dashboard/currencies/{$gbp->id}", ['exchangeRate' => 3, 'isTransactional' => false], $this->headers())
            ->assertOk()
            ->assertJsonPath('data.exchangeRate', '1.000000')
            ->assertJsonPath('data.isTransactional', true);
    }

    public function test_set_default_requires_enabled_and_rebases_rates_without_touching_others(): void
    {
        $this->gbpDefault();
        $usd = $this->currency('USD', ['exchange_rate' => 1.25, 'is_transactional' => true]);
        $eur = $this->currency('EUR', ['exchange_rate' => 1.2, 'enabled' => false]);

        $this->dashboard()->postJson("/api/dashboard/currencies/{$eur->id}/set-default", [], $this->headers())
            ->assertStatus(422);

        $this->dashboard()->postJson("/api/dashboard/currencies/{$usd->id}/set-default", [], $this->headers())
            ->assertOk()->assertJsonPath('data.isDefault', true)->assertJsonPath('data.exchangeRate', '1.000000');

        $rates = Currency::pluck('exchange_rate', 'code');
        $this->assertSame('0.800000', $rates['GBP']); // 1 / 1.25
        $this->assertSame('0.960000', $rates['EUR']); // 1.2 / 1.25
        $this->assertSame(1, Currency::where('is_default', true)->count());
    }

    public function test_manual_refresh_success_and_failure(): void
    {
        $this->gbpDefault();
        $pkr = $this->currency('PKR', ['exchange_rate' => 300, 'is_transactional' => true]);
        $this->fakeRates(['PKR' => 362.24]);

        $this->dashboard()->postJson("/api/dashboard/currencies/{$pkr->id}/refresh-rate", [], $this->headers())
            ->assertOk()->assertJsonPath('data.exchangeRate', '362.240000')->assertJsonPath('data.rateSource', 'frankfurter');

        $afn = $this->currency('AFN', ['exchange_rate' => 87.5]);
        $this->dashboard()->postJson("/api/dashboard/currencies/{$afn->id}/refresh-rate", [], $this->headers())
            ->assertStatus(503)->assertJsonPath('data.exchangeRate', '87.500000');
    }

    public function test_list_filter_show_payment_availability_and_cross_store_access(): void
    {
        $this->gbpDefault();
        $this->currency('EUR', ['exchange_rate' => 1.2, 'enabled' => false]);
        $pkr = $this->currency('PKR', ['exchange_rate' => 364, 'is_transactional' => true]);
        $this->offlinePaymentMethod(['GBP', 'PKR']);
        $foreign = Currency::create(['store_id' => self::OTHER_STORE_ID, 'code' => 'USD', 'name' => 'USD', 'exchange_rate' => 1, 'is_default' => true]);

        $this->dashboard()->getJson('/api/dashboard/currencies?status=disabled', $this->headers())
            ->assertOk()->assertJsonCount(1, 'data.additional')->assertJsonPath('data.additional.0.code', 'EUR');

        $this->dashboard()->getJson("/api/dashboard/currencies/{$pkr->id}", $this->headers())
            ->assertOk()
            ->assertJsonPath('data.paymentAvailability.eligible', true)
            ->assertJsonPath('data.paymentAvailability.chargeCurrency', 'PKR')
            ->assertJsonPath('data.paymentAvailability.methods.0.code', 'cod');

        $this->dashboard()->getJson("/api/dashboard/currencies/{$foreign->id}", $this->headers())->assertStatus(403);
        $this->dashboard()->putJson("/api/dashboard/currencies/{$foreign->id}", ['name' => 'x'], $this->headers())->assertStatus(403);
    }

    public function test_convert_preview_shows_display_and_charge_amounts(): void
    {
        $this->gbpDefault();
        $this->currency('EUR', ['exchange_rate' => 1.2022, 'symbol' => '€']);

        $this->dashboard()->getJson('/api/dashboard/currencies/convert-preview?amount=100', $this->headers())
            ->assertOk()
            ->assertJsonPath('data.1.code', 'EUR')
            ->assertJsonPath('data.1.amount', '120.22')
            ->assertJsonPath('data.1.formatted', '€120.22')
            ->assertJsonPath('data.1.isDisplayOnly', true)
            ->assertJsonPath('data.1.chargeCurrency', 'GBP')
            ->assertJsonPath('data.1.chargeAmount', '100.00');
    }

    public function test_options_come_from_catalog(): void
    {
        $this->gbpDefault();

        $response = $this->dashboard()->getJson('/api/dashboard/currencies/options', $this->headers())->assertOk();
        $gbp = collect($response->json('data'))->firstWhere('code', 'GBP');

        $this->assertSame('GBP - British Pound', $gbp['label']);
        $this->assertTrue($gbp['isAdded']);
    }

    // ------------------------------------------------------------- checkout

    private function productsTable(): int
    {
        // `exists:products,id` validation uses the default connection.
        config(['database.default' => 'tenant']);
        Schema::connection('tenant')->create('products', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->string('name');
            $table->string('sku')->nullable();
            $table->decimal('price', 16, 6);
            $table->decimal('sale_price', 10, 2)->nullable();
            $table->decimal('weight', 10, 2)->nullable();
            $table->json('dimensions')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        return DB::connection('tenant')->table('products')->insertGetId([
            'store_id' => self::STORE_ID, 'name' => 'Widget', 'sku' => 'W-1', 'price' => 100,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function calculate(int $currencyId, int $productId)
    {
        return $this->postJson('/api/web/orders/order-calculate', [
            'isMultiAddress'   => false,
            'selectedCurrency' => ['id' => $currencyId, 'exchangeRate' => 999], // client rate is ignored
            'products'         => [['product_id' => $productId, 'quantity' => 2]],
            'shippingCost'     => 0,
        ], ['X-Store-Hash' => self::STORE_HASH]);
    }

    public function test_checkout_calculation_charges_display_only_currency_in_default(): void
    {
        $productId = $this->productsTable();
        $this->gbpDefault();
        $eur = $this->currency('EUR', ['exchange_rate' => 1.2022, 'symbol' => '€']);

        $this->calculate($eur->id, $productId)
            ->assertOk()
            ->assertJsonPath('data.currency.code', 'GBP')          // charged
            ->assertJsonPath('data.displayCurrency.code', 'EUR')   // shown
            ->assertJsonPath('data.isDisplayOnlyCurrency', true)
            ->assertJsonPath('data.amount', 20000)                 // £200.00
            ->assertJsonPath('data.displayAmountDecimal', 240.44)  // €, same as order-detail
            ->assertJsonPath('data.displayShippingCost', 0);
    }

    public function test_shipping_rates_for_display_only_currency_use_saved_store_rate(): void
    {
        $gbp = $this->gbpDefault();
        $eur = $this->currency('EUR', ['exchange_rate' => 1.2022, 'symbol' => '€']);
        $pkr = $this->currency('PKR', ['exchange_rate' => 364.874523, 'is_transactional' => true]);

        $controller = app(\App\Http\Controllers\api\FedEx\CheckoutShippingController::class);
        $resolve = new \ReflectionMethod($controller, 'resolveShippingCurrencies');
        $convert = new \ReflectionMethod($controller, 'convertRatesForDisplay');

        // Display-only EUR → quote in GBP (charge currency).
        [$rateCurrency, $display, $charge] = $resolve->invoke($controller, self::STORE_ID, 'EUR');
        $this->assertSame('GBP', $rateCurrency);
        $this->assertSame($eur->id, $display->id);
        $this->assertSame($gbp->id, $charge->id);

        // Transactional / default / unknown → unchanged.
        $this->assertSame(['PKR', null, null], $resolve->invoke($controller, self::STORE_ID, 'PKR'));
        $this->assertSame(['GBP', null, null], $resolve->invoke($controller, self::STORE_ID, 'GBP'));
        $this->assertSame(['JPY', null, null], $resolve->invoke($controller, self::STORE_ID, 'JPY'));

        $rates = $convert->invoke($controller, [
            'success' => true,
            'rates'   => [['method_id' => 1, 'total_charge' => 10, 'currency' => 'GBP']],
        ], $display, $charge);

        $this->assertSame(12.02, $rates['rates'][0]['total_charge']);   // 10 × 1.2022
        $this->assertSame('EUR', $rates['rates'][0]['currency']);
        $this->assertSame(10.0, $rates['rates'][0]['chargeTotal']);
        $this->assertSame('GBP', $rates['rates'][0]['chargeCurrency']);
        $this->assertTrue($rates['isDisplayOnlyCurrency']);
    }

    public function test_checkout_calculation_with_an_address_but_no_shipping_method_has_no_shipping(): void
    {
        $productId = $this->productsTable();
        $gbp = $this->gbpDefault();

        // Address entered, no shipping method chosen yet: products only,
        // shipping 0 (was 422 "Both a shipping method and destination...").
        $this->postJson('/api/web/orders/order-calculate', [
            'isMultiAddress'   => false,
            'selectedCurrency' => ['id' => $gbp->id, 'exchangeRate' => '1.000000'],
            'destination'      => ['country_code' => 'PK', 'state' => 'SD'],
            'coupon'           => null,
            'manualDiscount'   => 0,
            'products'         => [['product_id' => $productId, 'quantity' => 2]],
        ], ['X-Store-Hash' => self::STORE_HASH])
            ->assertOk()
            ->assertJsonPath('data.amount', 20000)
            ->assertJsonPath('data.shippingCost', 0)
            ->assertJsonPath('data.matchedRate', null);

        // A method without an address still cannot be quoted.
        $this->postJson('/api/web/orders/order-calculate', [
            'isMultiAddress'   => false,
            'selectedCurrency' => ['id' => $gbp->id],
            'methodId'         => 3,
            'products'         => [['product_id' => $productId, 'quantity' => 2]],
        ], ['X-Store-Hash' => self::STORE_HASH])
            ->assertStatus(422);

        // A non-zero shipping cost still needs a server-quoted method.
        $this->postJson('/api/web/orders/order-calculate', [
            'isMultiAddress'   => false,
            'selectedCurrency' => ['id' => $gbp->id],
            'destination'      => ['country_code' => 'PK'],
            'shippingCost'     => 10,
            'products'         => [['product_id' => $productId, 'quantity' => 2]],
        ], ['X-Store-Hash' => self::STORE_HASH])
            ->assertStatus(422)
            ->assertJsonPath('message', 'A server-quoted shipping method and destination are required for non-zero shipping.');
    }

    public function test_checkout_calculation_charges_transactional_currency_with_saved_rate(): void
    {
        $productId = $this->productsTable();
        $this->gbpDefault();
        $pkr = $this->currency('PKR', ['exchange_rate' => 364.874523, 'is_transactional' => true]);

        $this->calculate($pkr->id, $productId)
            ->assertOk()
            ->assertJsonPath('data.currency.code', 'PKR')
            ->assertJsonPath('data.isDisplayOnlyCurrency', false)
            ->assertJsonPath('data.amount', 7297490);              // 2 × 36,487.45
    }

    private function orderDetailTables(): void
    {
        Schema::connection('tenant')->create('orders', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->unsignedBigInteger('billing_information_id')->nullable();
            $table->string('order_number');
            $table->boolean('is_draft')->default(false);
            $table->string('status')->nullable();
            $table->decimal('shipping_cost', 15, 2)->nullable();
            $table->text('staff_notes')->nullable();
            $table->string('tracking_number')->nullable();
            $table->timestamp('shipped_at')->nullable();
            $table->decimal('discountAmount', 15, 2)->nullable();
            $table->decimal('manual_discount', 15, 2)->nullable();
            $table->string('coupon_code')->nullable();
            $table->decimal('total_amount', 15, 2);
            $table->string('currency_code', 3)->nullable();
            $table->string('currency_symbol', 10)->nullable();
            $table->decimal('exchange_rate', 15, 6)->nullable();
            $table->string('display_currency_code', 3)->nullable();
            $table->string('display_currency_symbol', 10)->nullable();
            $table->decimal('display_exchange_rate', 15, 6)->nullable();
            $table->json('billing_address')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::connection('tenant')->create('billing_information', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->string('email')->nullable();
            $table->timestamps();
        });
        foreach (['order_items', 'payments', 'customer_messages'] as $name) {
            Schema::connection('tenant')->create($name, function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('order_id');
                $table->unsignedBigInteger('product_id')->nullable();
                $table->timestamps();
            });
        }
        Schema::connection('tenant')->create('shipments', function ($table) {
            $table->id();
            $table->unsignedBigInteger('order_id');
        });
        Schema::connection('tenant')->create('order_calculations', function (Blueprint $table) {
            $table->id();
            $table->string('order_id');
            $table->unsignedBigInteger('store_id');
            $table->decimal('amount_decimal', 15, 2)->nullable();
            $table->timestamps();
        });
    }

    private function insertOrder(string $number, array $attrs): void
    {
        $billingInformationId = DB::connection('tenant')->table('billing_information')->insertGetId([
            'store_id' => self::STORE_ID, 'email' => 'shopper@example.test',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::connection('tenant')->table('orders')->insert(array_merge([
            'store_id' => self::STORE_ID, 'order_number' => $number, 'status' => 'pending',
            'billing_information_id' => $billingInformationId,
            'total_amount' => 200, 'shipping_cost' => 10,
            'currency_code' => 'GBP', 'currency_symbol' => '£', 'exchange_rate' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ], $attrs));
    }

    public function test_order_detail_returns_display_currency_like_checkout(): void
    {
        $this->orderDetailTables();
        $this->gbpDefault();
        $this->currency('EUR', ['exchange_rate' => 1.2022, 'symbol' => '€']);

        // Display-only EUR order: charged £200 + £10 shipping in GBP.
        $this->insertOrder('600059', [
            'display_currency_code' => 'EUR', 'display_currency_symbol' => '€', 'display_exchange_rate' => 1.2022,
        ]);
        // Legacy order without display fields.
        $this->insertOrder('600060', []);

        $response = $this->web('/api/web/orders/order-detail?orderId=600059&email=shopper%40example.test');
        $this->assertSame(200, $response->status(), $response->getContent());
        $response
            ->assertJsonPath('data.currencyCode', 'GBP')
            ->assertJsonPath('data.displayCurrencyCode', 'EUR')
            ->assertJsonPath('data.displayCurrencySymbol', '€')
            ->assertJsonPath('data.displayExchangeRate', '1.202200')
            ->assertJsonPath('data.isDisplayOnlyCurrency', true)
            ->assertJsonPath('data.displayTotalAmount', 240.44)
            ->assertJsonPath('data.displayShippingCost', 12.02);

        $response = $this->web('/api/web/orders/order-detail?orderId=600060&email=shopper%40example.test');
        $this->assertSame(200, $response->status(), $response->getContent());
        $response
            ->assertJsonPath('data.displayCurrencyCode', 'GBP')
            ->assertJsonPath('data.isDisplayOnlyCurrency', false)
            ->assertJsonPath('data.displayTotalAmount', 200);
    }

    public function test_return_request_shows_order_price_in_transactional_currency(): void
    {
        $productId = $this->productsTable();   // catalog price 100 (default GBP)
        $product = \App\Models\Product::find($productId);
        // Only the products table exists here: preset ProductResource relations.
        foreach (['categories', 'images', 'reviews', 'faq', 'custom_fields', 'bulk_pricing_tiers'] as $many) {
            $product->setRelation($many, collect());
        }
        foreach (['brand', 'content', 'seo', 'identifiers'] as $one) {
            $product->setRelation($one, null);
        }

        $order = new \App\Models\Order(['currency_code' => 'PKR', 'currency_symbol' => 'Rs', 'exchange_rate' => 364.874523]);
        $item = new \App\Models\OrderItem(['product_id' => $productId, 'quantity' => 2, 'price' => 36487.45]);
        $item->id = 7;
        $item->setRelation('product', $product);
        $order->setRelation('items', collect([$item]));
        $order->setRelation('customer', null);

        $returnRequest = new \App\Models\ReturnRequest(['status' => 'Pending']);
        $returnRequest->setRelation('order', $order);
        $returnRequest->setRelation('user', null);

        $data = (new \App\Http\Resources\ReturnRequestResource($returnRequest))->resolve(request());
        $line = $data['product'][0];

        $this->assertSame('PKR', $data['currencyCode']);
        $this->assertSame('Rs', $data['currencySymbol']);
        $this->assertSame(36487.45, $line['orderPrice']);
        $this->assertSame(2, $line['orderQuantity']);
        $this->assertSame(72974.9, $line['orderLineTotal']);
        $this->assertSame('PKR', $line['currencyCode']);
        $this->assertSame(7, $line['orderItemId']);
        $this->assertEquals(100, $line['price']);              // catalog price unchanged
    }

    // ----------------------------------------------------------- storefront

    public function test_storefront_lists_only_enabled_currencies(): void
    {
        $this->gbpDefault();
        $this->currency('EUR', ['exchange_rate' => 1.2]);
        $this->currency('ZAR', ['exchange_rate' => 22, 'enabled' => false]);

        $codes = collect($this->web('/api/web/currencies')->assertOk()->json('data'))->pluck('code')->all();
        $this->assertSame(['GBP', 'EUR'], $codes);
    }

    public function test_storefront_currency_list_returns_only_storefront_safe_fields(): void
    {
        $this->gbpDefault();
        $eur = $this->currency('EUR', ['exchange_rate' => 1.2022, 'symbol' => '€', 'auto_update' => true]);
        $eur->forceFill(['rate_source' => 'frankfurter', 'rate_last_error' => 'provider timeout', 'rate_last_attempt_at' => now()])->save();

        $items = $this->web('/api/web/currencies')->assertOk()->json('data');

        $this->assertSame(['GBP', 'EUR'], array_column($items, 'code'));
        foreach ($items as $item) {
            // Internal / dashboard-only fields are not exposed publicly.
            foreach (['storeId', 'rateSource', 'rateLastAttemptAt', 'rateLastError', 'createdAt', 'updatedAt'] as $internal) {
                $this->assertArrayNotHasKey($internal, $item, $internal);
            }
            // What the storefront needs is still there.
            foreach (['id', 'code', 'name', 'symbol', 'symbolLocation', 'decimalToken', 'thousandsToken', 'decimalPlaces',
                'exchangeRate', 'isDefault', 'isTransactional', 'isDisplayOnly', 'defaultForCountries', 'rateUpdatedAt',
                'enabled', 'autoUpdate', 'rateMode'] as $key) {
                $this->assertArrayHasKey($key, $item, $key);
            }
        }
        $this->assertSame('1.000000', $items[0]['exchangeRate']);
        $this->assertSame('base', $items[0]['rateMode']);
        $this->assertSame('1.202200', $items[1]['exchangeRate']);
        $this->assertTrue($items[1]['isDisplayOnly']);
        $this->assertSame('dynamic', $items[1]['rateMode']);
        $this->assertSame([], $items[1]['defaultForCountries']);
    }

    public function test_storefront_default_and_country_lookup_with_fallback(): void
    {
        $this->gbpDefault();
        $this->currency('PKR', ['exchange_rate' => 364, 'default_for_countries' => ['PK'], 'is_transactional' => true]);
        $this->currency('ZAR', ['exchange_rate' => 22, 'default_for_countries' => ['ZA'], 'enabled' => false]);
        // PKR is transactional: offered (and mapped) while a payment method accepts it.
        $this->offlinePaymentMethod(['PKR']);

        $this->web('/api/web/currencies/default')->assertOk()->assertJsonPath('data.code', 'GBP');

        $this->web('/api/web/currencies/for-country?country=pk')->assertOk()
            ->assertJsonPath('data.matched', true)->assertJsonPath('data.currency.code', 'PKR');

        // Disabled mapping and unmapped country fall back to the default.
        $this->web('/api/web/currencies/for-country?country=ZA')->assertOk()
            ->assertJsonPath('data.matched', false)->assertJsonPath('data.currency.code', 'GBP');
        $this->web('/api/web/currencies/for-country?country=US')->assertOk()
            ->assertJsonPath('data.currency.code', 'GBP');
    }

    public function test_storefront_convert_uses_saved_rates_and_reports_charge_currency(): void
    {
        $this->gbpDefault();
        $eur = $this->currency('EUR', ['exchange_rate' => 1.2022, 'symbol' => '€']);
        $pkr = $this->currency('PKR', ['exchange_rate' => 364.874523, 'is_transactional' => true]);
        $off = $this->currency('ZAR', ['exchange_rate' => 22, 'enabled' => false]);

        $this->web("/api/web/currencies/convert?currencyId={$eur->id}&amounts[]=100&amounts[]=19.99")
            ->assertOk()
            ->assertJsonPath('data.chargeCurrency', 'GBP')
            ->assertJsonPath('data.amounts.0.amount', '120.22')
            ->assertJsonPath('data.amounts.1.amount', '24.03');

        $this->web("/api/web/currencies/convert?currencyId={$pkr->id}&amounts[]=100")
            ->assertOk()->assertJsonPath('data.chargeCurrency', 'PKR');

        $this->web("/api/web/currencies/convert?currencyId={$off->id}&amounts[]=1")->assertStatus(404);
    }
}
