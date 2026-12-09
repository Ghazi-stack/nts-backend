<?php

namespace Tests\Feature;

use App\Models\StorePaymentMethod;
use App\Models\StorePaymentMethodProvider;
use App\Services\StripeAccountDisconnector;
use App\Services\StripePaymentSettingsResolver;
use App\Services\TenantCredentialResolver;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

class StorefrontPaymentMethodsTest extends TestCase
{
    private const STORE_HASH = 'store-abcdefghijkl';
    private const DASHBOARD = 'https://dashboard.advertsedge.com';
    private const STRIPE_PAGE = self::DASHBOARD . '/manage/settings/payment/stripeocs';
    private const STORE_ID = 10;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            // This suite exercises the store-specific Stripe Connect flow.
            'services.stripe.connect.connect_enabled' => true,
            'database.connections.central' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'foreign_key_constraints' => true,
            ],
            'database.connections.tenant' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'foreign_key_constraints' => true,
            ],
        ]);
        DB::purge('central');
        DB::purge('tenant');

        Schema::connection('central')->create('stores', function (Blueprint $table) {
            $table->id();
            $table->string('store_hash')->unique();
            $table->unsignedBigInteger('legacy_store_id')->nullable();
            $table->string('provisioning_status')->default('active');
            $table->string('stripe_account_id')->nullable();
            $table->boolean('stripe_livemode')->nullable();
            $table->timestamp('stripe_connected_at')->nullable();
            // Storefront URL: the domain Apple Pay / Google Pay run on.
            $table->string('base_url')->nullable();
            $table->timestamp('updated_at')->nullable();
        });
        Schema::connection('central')->create('stripe_currency_accounts', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('store_id'); $table->char('currency', 3);
            $table->string('stripe_account_id')->unique(); $table->string('connection_type')->default('standard');
            $table->boolean('livemode')->default(false); $table->boolean('is_active')->default(true);
            $table->timestamp('connected_at')->nullable(); $table->timestamps();
        });
        DB::connection('central')->table('stores')->insert([
            'store_hash' => self::STORE_HASH,
            'legacy_store_id' => self::STORE_ID,
        ]);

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
        Schema::connection('tenant')->create('currencies', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('store_id'); $table->char('code', 3);
            $table->boolean('enabled')->default(true); $table->boolean('is_default')->default(false);
            $table->boolean('is_transactional')->default(true);
        });
        DB::connection('tenant')->table('currencies')->insert([
            'store_id' => self::STORE_ID, 'code' => 'USD', 'enabled' => true,
            'is_default' => true, 'is_transactional' => true,
        ]);
        Schema::connection('tenant')->create('store_stripe_currency_connections', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('store_id'); $table->char('currency', 3);
            $table->string('stripe_account_id')->nullable(); $table->string('connection_type')->default('standard');
            $table->boolean('livemode')->nullable(); $table->boolean('is_connected')->default(false);
            $table->boolean('is_enabled')->default(false); $table->boolean('is_configured')->default(false);
            $table->json('configuration')->nullable(); $table->json('available_countries')->nullable();
            $table->text('credentials')->nullable(); $table->timestamp('connected_at')->nullable(); $table->timestamps();
        });

        Schema::connection('tenant')->create('store_payment_method_providers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->string('method_code');
            $table->string('provider_code');
            $table->boolean('is_enabled')->default(false);
            $table->boolean('is_available')->default(false);
            $table->json('configuration')->nullable();
            $table->timestamps();
        });

        $store = DB::connection('central')->table('stores')
            ->where('store_hash', self::STORE_HASH)
            ->first();
        $tenantResolver = Mockery::mock(TenantCredentialResolver::class);
        $tenantResolver->shouldReceive('connectByStoreHash')
            ->with(self::STORE_HASH)
            ->andReturn($store);
        $tenantResolver->shouldReceive('disconnect')->zeroOrMoreTimes();
        // One shared test database stands in for every store's tenant: the
        // after-response eligibility check "connects" its store's tenant.
        $tenantResolver->shouldReceive('runForStoreId')->zeroOrMoreTimes()
            ->andReturnUsing(fn (int $storeId, callable $callback) => $callback((object) ['legacy_store_id' => $storeId]));
        $this->app->instance(TenantCredentialResolver::class, $tenantResolver);

        // Apply the real tenant migrations that extend this schema.
        foreach ([
            '2026_12_01_000001_create_stripe_webhook_events_table.php',
            '2026_12_01_000002_add_account_status_to_store_stripe_currency_connections.php',
            '2026_12_02_000001_add_claim_token_to_stripe_webhook_events.php',
        ] as $migration) {
            (require database_path('migrations/tenant/' . $migration))->up();
        }

        // No test may reach Stripe; unknown API calls get resource_missing.
        $this->stripeApi = new \Tests\Support\FakeStripeHttpClient();
        \Stripe\ApiRequestor::setHttpClient($this->stripeApi);
        // Nor Stripe's OAuth endpoints (or anything else) over HTTP.
        Http::preventStrayRequests();
    }

    protected \Tests\Support\FakeStripeHttpClient $stripeApi;

    protected function tearDown(): void
    {
        \Stripe\ApiRequestor::setHttpClient(null);
        \Stripe\Stripe::setApiKey(null);
        parent::tearDown();
    }

    public function test_only_enabled_configured_methods_are_returned_and_credentials_are_not_exposed(): void
    {
        $this->method('bank_deposit', true, true, [
            'account_information' => 'Send funds to account 123.',
            'private_note' => 'DO NOT EXPOSE',
        ], ['api_secret' => 'PRIVATE-CREDENTIAL']);
        $this->method('cash_on_delivery', false, true);
        $this->method('paypal', true, false, [], ['client_secret' => 'PAYPAL-SECRET']);

        $response = $this->getJson('/api/web/payment-methods', [
            'X-Store-Hash' => self::STORE_HASH,
        ]);

        $response->assertOk()
            ->assertJsonPath('data.storeId', self::STORE_ID)
            ->assertJsonCount(1, 'data.paymentMethods')
            ->assertJsonPath('data.paymentMethods.0.methodCode', 'bank_deposit')
            ->assertJsonPath('data.paymentMethods.0.paymentInstructions', 'Send funds to account 123.')
            ->assertJsonPath('data.paymentMethods.0.isEnabled', true)
            ->assertJsonPath('data.paymentMethods.0.isConfigured', true)
            ->assertDontSee('PRIVATE-CREDENTIAL')
            ->assertDontSee('PAYPAL-SECRET')
            ->assertDontSee('DO NOT EXPOSE');
    }

    public function test_currency_and_country_filters_apply_to_saved_availability(): void
    {
        $this->method(
            'bank_deposit',
            true,
            true,
            ['account_information' => 'Bank instructions'],
            [],
            ['US'],
            ['USD', 'CAD']
        );

        $this->getJson('/api/web/payment-methods?currency=usd&country=us', [
            'X-Store-Hash' => self::STORE_HASH,
        ])->assertOk()->assertJsonCount(1, 'data.paymentMethods');

        $this->getJson('/api/web/payment-methods?currency=eur&country=us', [
            'X-Store-Hash' => self::STORE_HASH,
        ])->assertOk()->assertJsonCount(0, 'data.paymentMethods');

        $this->getJson('/api/web/payment-methods?currency=usd&country=ca', [
            'X-Store-Hash' => self::STORE_HASH,
        ])->assertOk()->assertJsonCount(0, 'data.paymentMethods');
    }

    public function test_methods_are_scoped_to_the_store_resolved_from_the_hash(): void
    {
        $this->method('bank_deposit', true, true, [
            'account_information' => 'This store instructions',
        ]);
        $this->method('cash_on_delivery', true, true, [
            'delivery_information' => 'Another store instructions',
        ], [], null, null, 11);

        $this->getJson('/api/web/payment-methods', [
            'X-Store-Hash' => self::STORE_HASH,
        ])->assertOk()
            ->assertJsonCount(1, 'data.paymentMethods')
            ->assertJsonPath('data.paymentMethods.0.methodCode', 'bank_deposit')
            ->assertDontSee('Another store instructions');
    }

    public function test_stripe_returns_only_enabled_public_payment_options(): void
    {
        config([
            'services.stripe.connect.sandbox.key' => 'pk_test_platform',
            'services.stripe.connect.sandbox.secret' => 'sk_test_platform',
        ]);
        DB::connection('central')->table('stores')
            ->where('store_hash', self::STORE_HASH)
            ->update([
                'stripe_account_id' => 'acct_public_id',
                'stripe_livemode' => false,
            ]);

        $this->method('stripe', true, true, [], [
            'stripe_user_id' => 'acct_public_id',
            'access_token' => 'STRIPE-ACCESS-SECRET',
            'livemode' => false,
        ]);
        $this->currencyConnection('USD', 'acct_public_id', true, true, [
            'payment_methods' => ['card' => true],
        ]);
        StorePaymentMethodProvider::create([
            'store_id' => self::STORE_ID,
            'method_code' => 'apple_pay',
            'provider_code' => 'stripe',
            'is_enabled' => true,
            'is_available' => true,
        ]);

        $stripeResolver = Mockery::mock(StripePaymentSettingsResolver::class);
        $stripeResolver->shouldReceive('resolve')->with(self::STORE_ID, 'USD')->andReturn([
            'active' => true,
            // Wallet availability is the resolver's (switch + verified
            // account and domain eligibility).
            'effective' => [
                'link' => true, 'adaptivePricing' => false,
                'applePay' => true, 'applePayUnavailableReason' => null,
                'googlePay' => false, 'googlePayUnavailableReason' => 'payment_method_domain_not_registered',
            ],
            'settings' => [
                'stripeLinkEnabled' => true,
                'paymentMethods' => [
                    'card' => true,
                    'applePay' => true,
                    'googlePay' => true,
                    'link' => true,
                ],
            ],
        ]);
        $this->app->instance(StripePaymentSettingsResolver::class, $stripeResolver);

        $this->getJson('/api/web/payment-methods', [
            'X-Store-Hash' => self::STORE_HASH,
        ])->assertOk()
            ->assertJsonPath('data.paymentMethods.0.methodCode', 'stripe')
            ->assertJsonPath('data.paymentMethods.0.paymentOptions.card', true)
            ->assertJsonPath('data.paymentMethods.0.paymentOptions.applePay', true)
            ->assertJsonPath('data.paymentMethods.0.paymentOptions.googlePay', false)
            ->assertJsonPath('data.paymentMethods.0.paymentOptionReasons.applePay', null)
            ->assertJsonPath('data.paymentMethods.0.paymentOptionReasons.googlePay', 'payment_method_domain_not_registered')
            ->assertJsonPath('data.paymentMethods.0.paymentOptions.link', true)
            ->assertJsonPath('data.paymentMethods.0.stripeAccountId', 'acct_public_id')
            ->assertJsonPath('data.paymentMethods.0.publishableKey', 'pk_test_platform')
            ->assertDontSee('STRIPE-ACCESS-SECRET')
            ->assertDontSee('sk_test_platform');
    }

    public function test_stripe_uses_platform_publishable_key_without_connected_account_when_connect_disabled(): void
    {
        config([
            'services.stripe.connect.connect_enabled' => false,
            'services.stripe.key' => 'pk_test_legacy_platform',
            'services.stripe.secret' => 'sk_test_legacy_platform',
            'services.stripe.connect.sandbox.key' => 'pk_test_connect',
        ]);
        DB::connection('central')->table('stores')
            ->where('store_hash', self::STORE_HASH)
            ->update(['stripe_account_id' => 'acct_public_id', 'stripe_livemode' => false]);
        $this->method('stripe', true, true, [], [
            'stripe_user_id' => 'acct_public_id',
            'access_token' => 'STRIPE-ACCESS-SECRET',
            'livemode' => false,
        ]);

        $stripeResolver = Mockery::mock(StripePaymentSettingsResolver::class);
        $stripeResolver->shouldReceive('resolve')->andReturn([
            'active' => true,
            'settings' => ['paymentMethods' => ['card' => true]],
        ]);
        $this->app->instance(StripePaymentSettingsResolver::class, $stripeResolver);

        $this->getJson('/api/web/payment-methods', [
            'X-Store-Hash' => self::STORE_HASH,
        ])->assertOk()
            ->assertJsonPath('data.paymentMethods.0.methodCode', 'stripe')
            ->assertJsonPath('data.paymentMethods.0.stripeAccountId', null)
            ->assertJsonPath('data.paymentMethods.0.publishableKey', 'pk_test_legacy_platform')
            ->assertDontSee('acct_public_id')
            ->assertDontSee('sk_test_legacy_platform');
    }

    public function test_stripe_storefront_context_matches_each_currency_and_environment(): void
    {
        config([
            'services.stripe.connect.sandbox.key' => 'pk_test_platform',
            'services.stripe.connect.sandbox.secret' => 'sk_test_platform',
            'services.stripe.connect.live.key' => 'pk_live_platform',
            'services.stripe.connect.live.secret' => 'sk_live_platform',
        ]);
        $this->method('stripe', true, true, [], [], null, ['*']);
        $this->currencyConnection('USD', 'acct_usd_test', true, true, [], false);
        $this->currencyConnection('CAD', 'acct_cad_live', true, true, [], true);

        $stripeResolver = Mockery::mock(StripePaymentSettingsResolver::class);
        $stripeResolver->shouldReceive('resolve')->andReturn([
            'active' => true,
            'settings' => [
                'stripeLinkEnabled' => false,
                'paymentMethods' => ['card' => true, 'applePay' => false, 'googlePay' => false, 'link' => false],
            ],
        ]);
        $this->app->instance(StripePaymentSettingsResolver::class, $stripeResolver);

        $this->getJson('/api/web/payment-methods?currency=USD', [
            'X-Store-Hash' => self::STORE_HASH,
        ])->assertOk()
            ->assertJsonPath('data.paymentMethods.0.stripeAccountId', 'acct_usd_test')
            ->assertJsonPath('data.paymentMethods.0.publishableKey', 'pk_test_platform');

        $this->getJson('/api/web/payment-methods?currency=CAD', [
            'X-Store-Hash' => self::STORE_HASH,
        ])->assertOk()
            ->assertJsonPath('data.paymentMethods.0.stripeAccountId', 'acct_cad_live')
            ->assertJsonPath('data.paymentMethods.0.publishableKey', 'pk_live_platform')
            ->assertDontSee('sk_live_platform');
    }

    public function test_disconnected_stripe_is_not_returned(): void
    {
        $this->method('stripe', true, true);

        $this->getJson('/api/web/payment-methods', [
            'X-Store-Hash' => self::STORE_HASH,
        ])->assertOk()->assertJsonCount(0, 'data.paymentMethods');
    }

    public function test_currency_configuration_updates_preserve_other_currencies_and_legacy_settings(): void
    {
        $method = $this->method('cash_on_delivery', true, true, [
            'delivery_information' => 'Legacy instructions',
        ], [], null, ['*']);
        $service = app(\App\Services\PaymentSettingsService::class);

        $service->saveCurrencyConfiguration(self::STORE_ID, 'cash_on_delivery', 'EUR', [
            'delivery_information' => 'EUR instructions',
        ]);
        $service->saveCurrencyConfiguration(self::STORE_ID, 'cash_on_delivery', 'USD', [
            'delivery_information' => 'USD instructions',
        ]);
        $service->saveCurrencyConfiguration(self::STORE_ID, 'cash_on_delivery', 'USD', [
            'delivery_information' => 'Updated USD instructions',
        ]);

        $stored = $method->fresh()->configuration;
        $this->assertSame('Legacy instructions', $stored['delivery_information']);
        $this->assertSame(
            'Updated USD instructions',
            $stored['currencySettings']['USD']['delivery_information']
        );
        $this->assertSame(
            'EUR instructions',
            $stored['currencySettings']['EUR']['delivery_information']
        );
        $this->assertTrue($stored['currencySettings']['USD']['isEnabled']);
        $this->assertTrue($stored['currencySettings']['EUR']['isConfigured']);
    }

    public function test_disabling_one_currency_clears_only_its_settings_and_keeps_stripe_credentials(): void
    {
        $credentials = [
            'stripe_user_id' => 'acct_shared',
            'access_token' => 'SHARED-STRIPE-TOKEN',
            'livemode' => false,
        ];
        $method = $this->method('stripe', true, true, [
            'currencySettings' => [
                'USD' => [
                    'isEnabled' => true,
                    'isConfigured' => true,
                    'statement_descriptor' => 'USD SHOP',
                    'payment_methods' => ['card' => true],
                ],
                'EUR' => [
                    'isEnabled' => true,
                    'isConfigured' => true,
                    'statement_descriptor' => 'EUR SHOP',
                    'payment_methods' => ['card' => false],
                ],
            ],
        ], $credentials, null, ['*']);

        app(\App\Services\PaymentSettingsService::class)
            ->disableCurrency(self::STORE_ID, 'stripe', 'USD');

        $stored = $method->fresh();
        $this->assertSame($credentials, $stored->credentials);
        $this->assertSame(
            ['isEnabled' => false, 'isConfigured' => false],
            $stored->configuration['currencySettings']['USD']
        );
        $this->assertSame(
            'EUR SHOP',
            $stored->configuration['currencySettings']['EUR']['statement_descriptor']
        );
        $this->assertTrue($stored->is_enabled);
        $this->assertTrue($stored->is_configured);
    }

    public function test_storefront_returns_only_requested_currency_settings_and_status(): void
    {
        $method = $this->method('cash_on_delivery', false, false, [], [], null, ['*']);
        $method->configuration = [
            'currencySettings' => [
                'USD' => [
                    'isEnabled' => true,
                    'isConfigured' => true,
                    'delivery_information' => 'USD-only instructions',
                ],
                'EUR' => [
                    'isEnabled' => true,
                    'isConfigured' => true,
                    'delivery_information' => 'EUR-only instructions',
                ],
            ],
        ];
        $method->save();

        $this->getJson('/api/web/payment-methods?currency=USD', [
            'X-Store-Hash' => self::STORE_HASH,
        ])->assertOk()
            ->assertJsonCount(1, 'data.paymentMethods')
            ->assertJsonPath('data.paymentMethods.0.paymentInstructions', 'USD-only instructions')
            ->assertJsonPath('data.paymentMethods.0.isEnabled', true)
            ->assertDontSee('EUR-only instructions')
            ->assertDontSee('currencySettings');

        app(\App\Services\PaymentSettingsService::class)
            ->disableCurrency(self::STORE_ID, 'cash_on_delivery', 'USD');

        $this->getJson('/api/web/payment-methods?currency=USD', [
            'X-Store-Hash' => self::STORE_HASH,
        ])->assertOk()->assertJsonCount(0, 'data.paymentMethods');

        $this->getJson('/api/web/payment-methods?currency=EUR', [
            'X-Store-Hash' => self::STORE_HASH,
        ])->assertOk()
            ->assertJsonCount(1, 'data.paymentMethods')
            ->assertJsonPath('data.paymentMethods.0.paymentInstructions', 'EUR-only instructions');
    }

    public function test_dashboard_selected_currency_reads_hide_other_currency_configuration(): void
    {
        $method = $this->method('cash_on_delivery', false, false, [], [], null, ['*']);
        $method->configuration = [
            'currencySettings' => [
                'USD' => [
                    'isEnabled' => true,
                    'isConfigured' => true,
                    'delivery_information' => 'USD dashboard instructions',
                ],
                'EUR' => [
                    'isEnabled' => false,
                    'isConfigured' => false,
                    'delivery_information' => 'EUR dashboard instructions',
                ],
            ],
        ];
        $method->save();

        $this->dashboard()
            ->getJson('/api/dashboard/payment-settings/cash_on_delivery?currency=USD', [
                'X-Store-Hash' => self::STORE_HASH,
            ])->assertOk()
            ->assertJsonPath('data.isEnabled', true)
            ->assertJsonPath('data.configuration.deliveryInformation', 'USD dashboard instructions')
            ->assertDontSee('EUR dashboard instructions')
            ->assertDontSee('currencySettings');
    }

    public function test_dashboard_stripe_configuration_reads_selected_currency_only(): void
    {
        $this->method('stripe', true, true, [
            'currencySettings' => [
                'USD' => [
                    'isEnabled' => true,
                    'isConfigured' => true,
                    'statement_descriptor' => 'USD STORE',
                    'payment_methods' => ['card' => true],
                ],
                'EUR' => [
                    'isEnabled' => true,
                    'isConfigured' => true,
                    'statement_descriptor' => 'EUR STORE',
                    'payment_methods' => ['card' => false],
                ],
            ],
        ], [
            'stripe_user_id' => 'acct_shared',
            'access_token' => 'SHARED-STRIPE-TOKEN',
            'livemode' => false,
        ]);
        $this->currencyConnection('USD', 'acct_shared', true, true, [
            'statement_descriptor' => 'USD STORE', 'payment_methods' => ['card' => true],
        ]);

        $this->dashboard()
            ->getJson('/api/dashboard/payment-settings/stripe/configuration?currency=USD', [
                'X-Store-Hash' => self::STORE_HASH,
            ])->assertOk()
            ->assertJsonPath('data.configuration.statementDescriptor', 'USD STORE')
            ->assertJsonPath('data.configuration.paymentMethods.card', true)
            ->assertDontSee('EUR STORE')
            ->assertDontSee('currencySettings')
            ->assertDontSee('SHARED-STRIPE-TOKEN');
    }

    public function test_stripe_configuration_fields_persist_and_resolve_per_currency(): void
    {
        $this->method('stripe', true, true, [], [
            'stripe_user_id' => 'acct_shared',
            'access_token' => 'SHARED-STRIPE-TOKEN',
            'livemode' => false,
        ]);
        $this->currencyConnection('GBP', 'acct_gbp', true, true, []);
        $this->currencyConnection('USD', 'acct_usd', true, true, []);
        $headers = ['X-Store-Hash' => self::STORE_HASH];

        $this->dashboard()
            ->putJson('/api/dashboard/payment-settings/stripe/configuration', [
                'currency' => 'GBP',
                'displayName' => 'Credit and debit card',
                'configuration' => [
                    'transactionType' => 'authorize_capture',
                    'testMode' => true,
                    'statementDescriptor' => 'GBP STORE',
                    'createCustomerOnPaymentAttempt' => true,
                    'sendReceiptEmail' => true,
                    'sortPaymentMethodsFirst' => true,
                    'stripeLinkEnabled' => true,
                    'adaptivePricingEnabled' => true,
                    'savedCardsEnabled' => true,
                    'paymentMethods' => [
                        'card' => true,
                        'applePay' => false,
                        'googlePay' => false,
                        'link' => true,
                    ],
                ],
            ], $headers)->assertOk()
            ->assertJsonPath('data.displayName', 'Credit and debit card')
            ->assertJsonPath('data.configuration.transactionType', 'authorize_capture')
            ->assertJsonPath('data.configuration.testMode', true)
            ->assertJsonPath('data.configuration.statementDescriptor', 'GBP STORE')
            ->assertJsonPath('data.configuration.createCustomerOnPaymentAttempt', true)
            ->assertJsonPath('data.configuration.sendReceiptEmail', true)
            ->assertJsonPath('data.configuration.sortPaymentMethodsFirst', true)
            ->assertJsonPath('data.configuration.stripeLinkEnabled', true)
            ->assertJsonPath('data.configuration.adaptivePricingEnabled', true)
            ->assertJsonPath('data.configuration.savedCardsEnabled', true)
            ->assertJsonPath('data.configuration.paymentMethods.link', true)
            ->assertDontSee('currencySettings')
            ->assertDontSee('SHARED-STRIPE-TOKEN');

        $this->dashboard()
            ->putJson('/api/dashboard/payment-settings/stripe/configuration', [
                'currency' => 'USD',
                'configuration' => [
                    'transactionType' => 'authorize_only',
                    'paymentMethods' => ['card' => true],
                ],
            ], $headers)->assertOk()
            ->assertJsonPath('data.configuration.transactionType', 'authorize_only');

        $this->dashboard()
            ->getJson('/api/dashboard/payment-settings/stripe/configuration?currency=GBP', $headers)
            ->assertOk()
            ->assertJsonPath('data.configuration.transactionType', 'authorize_capture')
            ->assertJsonPath('data.configuration.statementDescriptor', 'GBP STORE')
            ->assertJsonPath('data.configuration.paymentMethods.link', true)
            ->assertDontSee('currencySettings')
            ->assertDontSee('SHARED-STRIPE-TOKEN');

        $this->dashboard()
            ->getJson('/api/dashboard/payment-settings/stripe/configuration?currency=USD', $headers)
            ->assertOk()
            ->assertJsonPath('data.configuration.transactionType', 'authorize_only')
            ->assertJsonPath('data.configuration.statementDescriptor', null)
            ->assertDontSee('GBP STORE')
            ->assertDontSee('currencySettings');
    }

    public function test_stripe_settings_reject_unsupported_methods_and_incompatible_capture_mode(): void
    {
        $this->method('stripe', true, true, [], [
            'stripe_user_id' => 'acct_shared',
            'access_token' => 'SHARED-STRIPE-TOKEN',
            'livemode' => false,
        ]);
        $this->currencyConnection('GBP', 'acct_gbp', true, true, []);

        $this->dashboard()
            ->putJson('/api/dashboard/payment-settings/stripe/configuration', [
                'currency' => 'GBP',
                'configuration' => [
                    'paymentMethods' => ['card' => true, 'ideal' => true],
                ],
            ], ['X-Store-Hash' => self::STORE_HASH])->assertStatus(422);

        $this->dashboard()
            ->putJson('/api/dashboard/payment-settings/stripe/configuration', [
                'currency' => 'GBP',
                'configuration' => [
                    'transactionType' => 'authorize_only',
                    'paymentMethods' => [
                        'card' => false,
                        'applePay' => false,
                        'googlePay' => false,
                        'link' => true,
                    ],
                ],
            ], ['X-Store-Hash' => self::STORE_HASH])->assertStatus(422);

        $this->dashboard()
            ->putJson('/api/dashboard/payment-settings/stripe/configuration', [
                'currency' => 'GBP',
                'configuration' => ['testMode' => false],
            ], ['X-Store-Hash' => self::STORE_HASH])->assertStatus(422);
    }

    public function test_stripe_resolver_never_reuses_default_currency_account_for_other_currency(): void
    {
        config(['services.stripe.connect.dynamic_settings_enabled' => true]);
        $this->method('stripe', true, true, [
            'statement_descriptor' => 'Legacy descriptor',
            'payment_methods' => ['card' => true],
            'currencySettings' => [
                'USD' => [
                    'isEnabled' => true,
                    'isConfigured' => true,
                    'statement_descriptor' => 'USD descriptor',
                    'payment_methods' => ['card' => true],
                ],
                'EUR' => [
                    'isEnabled' => true,
                    'isConfigured' => true,
                    'statement_descriptor' => 'EUR descriptor',
                    'payment_methods' => ['card' => false],
                ],
            ],
        ], [
            'stripe_user_id' => 'acct_shared',
            'access_token' => 'SHARED-STRIPE-TOKEN',
            'livemode' => false,
        ]);
        DB::connection('central')->table('stores')->where('store_hash', self::STORE_HASH)->update([
            'stripe_account_id' => 'acct_shared', 'stripe_livemode' => false,
        ]);

        $resolver = app(StripePaymentSettingsResolver::class);
        $usd = $resolver->resolve(self::STORE_ID, 'USD');
        $eur = $resolver->resolve(self::STORE_ID, 'EUR');

        $this->assertTrue($usd['active']);
        $this->assertSame('USD descriptor', $usd['settings']['statementDescriptor']);
        $this->assertTrue($usd['settings']['paymentMethods']['card']);
        $this->assertFalse($eur['active']);
        $this->assertStringNotContainsString(
            'SHARED-STRIPE-TOKEN',
            json_encode([$usd, $eur])
        );
    }

    public function test_stripe_currency_settings_override_global_flags_and_currency_wildcard(): void
    {
        config(['services.stripe.connect.dynamic_settings_enabled' => true]);
        DB::connection('central')->table('stores')
            ->where('store_hash', self::STORE_HASH)
            ->update([
                'stripe_account_id' => 'acct_currency_scoped',
                'stripe_livemode' => false,
            ]);

        $method = $this->method('stripe', true, true, [
            'transaction_type' => 'authorize_only',
            'payment_methods' => ['card' => false],
            'currencySettings' => [
                'USD' => [
                    'isEnabled' => true,
                    'isConfigured' => true,
                    'transaction_type' => 'authorize_capture',
                    'payment_methods' => ['card' => true],
                ],
            ],
        ], [
            'stripe_user_id' => 'acct_currency_scoped',
            'access_token' => 'SHARED-STRIPE-TOKEN',
            'livemode' => false,
        ], null, ['*']);
        $this->currencyConnection('USD', 'acct_currency_scoped', true, true, [
            'transaction_type' => 'authorize_capture', 'payment_methods' => ['card' => true],
        ]);

        $headers = ['X-Store-Hash' => self::STORE_HASH];
        foreach (['USD' => true, 'GBP' => false, 'EUR' => false] as $currency => $enabled) {
            $this->dashboard()
                ->getJson('/api/dashboard/payment-settings?currency=' . $currency, $headers)
                ->assertOk()
                ->assertJsonPath('data.online.0.methodCode', 'stripe')
                ->assertJsonPath('data.online.0.isEnabled', $enabled)
                ->assertJsonPath('data.online.0.isConfigured', $enabled)
                ->assertJsonPath('data.online.0.availableCurrencies', ['*']);
        }

        $this->withMiddleware()
            ->getJson('/api/web/payment-methods?currency=USD&country=US', [
                'X-Store-Hash' => self::STORE_HASH,
            ])->assertOk()
            ->assertJsonCount(1, 'data.paymentMethods')
            ->assertJsonPath('data.paymentMethods.0.methodCode', 'stripe');

        foreach (['GBP', 'EUR'] as $currency) {
            $this->withMiddleware()
                ->getJson('/api/web/payment-methods?currency=' . $currency . '&country=US', [
                    'X-Store-Hash' => self::STORE_HASH,
                ])->assertOk()->assertJsonCount(0, 'data.paymentMethods');
        }

        $this->currencyConnection('GBP', 'acct_gbp', false, true, []);

        $configuration = $method->fresh()->configuration;
        $configuration['currencySettings']['GBP'] = [
            'isEnabled' => false,
            'isConfigured' => true,
            'transaction_type' => 'authorize_capture',
            'payment_methods' => ['card' => true],
        ];
        $method->configuration = $configuration;
        $method->save();

        $this->dashboard()
            ->patchJson('/api/dashboard/payment-settings/stripe/enable', [
                'currency' => 'GBP',
            ], $headers)->assertOk()
            ->assertJsonPath('data.isEnabled', true)
            ->assertJsonPath('data.isConfigured', true);

        $stored = $method->fresh();
        $this->assertTrue($stored->configuration['currencySettings']['USD']['isEnabled']);
        $this->assertSame(
            ['card' => true],
            $stored->configuration['currencySettings']['USD']['payment_methods']
        );
        $this->assertTrue($stored->configuration['currencySettings']['GBP']['isEnabled']);

        $this->withMiddleware()
            ->getJson('/api/web/payment-methods?currency=GBP&country=US', [
                'X-Store-Hash' => self::STORE_HASH,
            ])->assertOk()
            ->assertJsonCount(1, 'data.paymentMethods')
            ->assertJsonPath('data.paymentMethods.0.methodCode', 'stripe');

        // GBP has a dedicated connection, so disabling it revokes that account.
        config([
            'services.stripe.connect.sandbox.secret' => 'sk_test_platform',
            'services.stripe.connect.sandbox.client_id' => 'ca_sandbox',
        ]);
        Http::fake(['https://connect.stripe.com/oauth/deauthorize' => Http::response([], 200)]);

        $this->dashboard()
            ->patchJson('/api/dashboard/payment-settings/stripe/disable', [
                'currency' => 'GBP',
            ], $headers)->assertOk()
            ->assertJsonPath('data.isEnabled', false)
            ->assertJsonPath('data.isConfigured', false);

        Http::assertSent(fn ($request) => ($request['stripe_user_id'] ?? null) === 'acct_gbp');
        $stored = $method->fresh();
        $this->assertTrue($stored->configuration['currencySettings']['USD']['isEnabled']);
        $this->assertSame(['card' => true], $stored->configuration['currencySettings']['USD']['payment_methods']);
        $this->assertSame('SHARED-STRIPE-TOKEN', $stored->credentials['access_token']);
    }

    public function test_legacy_global_stripe_configuration_does_not_fall_back_to_non_default_currency(): void
    {
        config(['services.stripe.connect.dynamic_settings_enabled' => true]);
        DB::connection('central')->table('stores')
            ->where('store_hash', self::STORE_HASH)
            ->update([
                'stripe_account_id' => 'acct_legacy_global',
                'stripe_livemode' => false,
            ]);

        $this->method('stripe', true, true, [
            'payment_methods' => ['card' => true],
        ], [
            'stripe_user_id' => 'acct_legacy_global',
            'access_token' => 'LEGACY-SHARED-TOKEN',
            'livemode' => false,
        ], null, ['*']);

        $this->withMiddleware()
            ->getJson('/api/web/payment-methods?currency=GBP&country=US', [
                'X-Store-Hash' => self::STORE_HASH,
            ])->assertOk()
            ->assertJsonCount(0, 'data.paymentMethods')
            ->assertDontSee('LEGACY-SHARED-TOKEN');
    }

    public function test_stripe_currency_configuration_update_preserves_other_currency_and_credentials(): void
    {
        $credentials = [
            'stripe_user_id' => 'acct_shared',
            'access_token' => 'SHARED-STRIPE-TOKEN',
            'livemode' => false,
        ];
        $method = $this->method('stripe', true, true, [
            'currencySettings' => [
                'EUR' => [
                    'isEnabled' => true,
                    'isConfigured' => true,
                    'statement_descriptor' => 'EUR descriptor',
                    'payment_methods' => ['card' => false],
                ],
            ],
        ], $credentials);
        $this->currencyConnection('USD', 'acct_usd', true, true, [
            'statement_descriptor' => 'USD descriptor', 'payment_methods' => ['card' => true],
        ]);

        $this->dashboard()
            ->putJson('/api/dashboard/payment-settings/stripe/configuration?currency=USD', [
                'configuration' => [
                    'statementDescriptor' => 'USD descriptor',
                    'paymentMethods' => ['card' => true],
                ],
            ], [
                'X-Store-Hash' => self::STORE_HASH,
            ])->assertOk()
            ->assertJsonPath('data.configuration.statementDescriptor', 'USD descriptor')
            ->assertJsonPath('data.configuration.paymentMethods.card', true)
            ->assertDontSee('EUR descriptor')
            ->assertDontSee('SHARED-STRIPE-TOKEN');

        $stored = $method->fresh();
        $this->assertSame($credentials, $stored->credentials);
        $this->assertSame(
            'USD descriptor',
            $stored->configuration['currencySettings']['USD']['statement_descriptor']
        );
        $this->assertSame(
            'EUR descriptor',
            $stored->configuration['currencySettings']['EUR']['statement_descriptor']
        );
        $this->assertArrayNotHasKey(
            'account_id',
            $stored->configuration['currencySettings']['USD']
        );
        $this->assertArrayNotHasKey(
            'livemode',
            $stored->configuration['currencySettings']['USD']
        );
    }

    public function test_generic_dashboard_save_changes_only_the_selected_currency(): void
    {
        $method = $this->method('cash_on_delivery', true, true, [
            'delivery_information' => 'Legacy instructions',
            'currencySettings' => [
                'EUR' => [
                    'isEnabled' => true,
                    'isConfigured' => true,
                    'delivery_information' => 'EUR instructions',
                ],
            ],
        ], [], null, ['*']);

        $this->dashboard()
            ->postJson('/api/dashboard/payment-settings/cash_on_delivery', [
                'currency' => 'USD',
                'configuration' => [
                    'deliveryInformation' => 'USD instructions',
                ],
            ], [
                'X-Store-Hash' => self::STORE_HASH,
            ])->assertOk()
            ->assertJsonPath('data.configuration.deliveryInformation', 'USD instructions')
            ->assertDontSee('EUR instructions')
            ->assertDontSee('currencySettings');

        $this->assertSame(
            'USD instructions',
            $method->fresh()->configuration['currencySettings']['USD']['delivery_information']
        );
        $this->assertSame(
            'EUR instructions',
            $method->fresh()->configuration['currencySettings']['EUR']['delivery_information']
        );
    }

    public function test_currency_payment_operations_are_independent_in_both_directions(): void
    {
        $legacyConfiguration = ['delivery_information' => 'Legacy instructions'];
        $method = $this->method(
            'cash_on_delivery',
            false,
            false,
            $legacyConfiguration,
            [],
            null,
            ['*']
        );
        $globalState = [
            'is_enabled' => $method->is_enabled,
            'is_configured' => $method->is_configured,
            'legacy_configuration' => $legacyConfiguration,
        ];

        $assertGlobalStateUnchanged = function () use ($method, $globalState): void {
            $current = $method->fresh();
            $this->assertSame($globalState['is_enabled'], $current->is_enabled);
            $this->assertSame($globalState['is_configured'], $current->is_configured);
            $this->assertSame(
                $globalState['legacy_configuration'],
                array_diff_key($current->configuration, ['currencySettings' => true])
            );
        };

        $dashboard = $this->dashboard();
        $headers = ['X-Store-Hash' => self::STORE_HASH];

        $dashboard->postJson('/api/dashboard/payment-settings/cash_on_delivery', [
            'currency' => 'USD',
            'configuration' => ['deliveryInformation' => 'USD instructions'],
        ], $headers)->assertOk()
            ->assertJsonPath('data.configuration.deliveryInformation', 'USD instructions');
        $assertGlobalStateUnchanged();

        $dashboard->postJson('/api/dashboard/payment-settings/cash_on_delivery', [
            'currency' => 'GBP',
            'configuration' => ['deliveryInformation' => 'GBP instructions'],
        ], $headers)->assertOk()
            ->assertJsonPath('data.configuration.deliveryInformation', 'GBP instructions');
        $assertGlobalStateUnchanged();

        $savedCurrencies = $method->fresh()->configuration['currencySettings'];
        $this->assertSame('USD instructions', $savedCurrencies['USD']['delivery_information']);
        $this->assertTrue($savedCurrencies['USD']['isEnabled']);
        $this->assertSame('GBP instructions', $savedCurrencies['GBP']['delivery_information']);

        // Start both currencies in a configured but disabled state to exercise
        // enable operations independently from the save behavior.
        $configuration = $method->fresh()->configuration;
        $configuration['currencySettings']['USD']['isEnabled'] = false;
        $configuration['currencySettings']['GBP']['isEnabled'] = false;
        $method->configuration = $configuration;
        $method->save();

        $dashboard->patchJson('/api/dashboard/payment-settings/cash_on_delivery/enable', [
            'currency' => 'USD',
        ], $headers)->assertOk()->assertJsonPath('data.isEnabled', true);
        $assertGlobalStateUnchanged();
        $this->assertFalse($method->fresh()->configuration['currencySettings']['GBP']['isEnabled']);

        $dashboard->patchJson('/api/dashboard/payment-settings/cash_on_delivery/enable', [
            'currency' => 'GBP',
        ], $headers)->assertOk()->assertJsonPath('data.isEnabled', true);
        $assertGlobalStateUnchanged();
        $this->assertTrue($method->fresh()->configuration['currencySettings']['USD']['isEnabled']);

        $dashboard->patchJson('/api/dashboard/payment-settings/cash_on_delivery/disable', [
            'currency' => 'USD',
        ], $headers)->assertOk()->assertJsonPath('data.isEnabled', false);
        $assertGlobalStateUnchanged();
        $gbp = $method->fresh()->configuration['currencySettings']['GBP'];
        $this->assertTrue($gbp['isEnabled']);
        $this->assertTrue($gbp['isConfigured']);
        $this->assertSame('GBP instructions', $gbp['delivery_information']);

        $dashboard->postJson('/api/dashboard/payment-settings/cash_on_delivery', [
            'currency' => 'USD',
            'configuration' => ['deliveryInformation' => 'USD instructions'],
        ], $headers)->assertOk();
        $dashboard->patchJson('/api/dashboard/payment-settings/cash_on_delivery/enable', [
            'currency' => 'USD',
        ], $headers)->assertOk()->assertJsonPath('data.isEnabled', true);
        $dashboard->postJson('/api/dashboard/payment-settings/cash_on_delivery', [
            'currency' => 'GBP',
            'configuration' => ['deliveryInformation' => 'GBP instructions'],
        ], $headers)->assertOk();
        $dashboard->patchJson('/api/dashboard/payment-settings/cash_on_delivery/enable', [
            'currency' => 'GBP',
        ], $headers)->assertOk();
        $this->assertTrue($method->fresh()->configuration['currencySettings']['USD']['isEnabled']);
        $dashboard->patchJson('/api/dashboard/payment-settings/cash_on_delivery/disable', [
            'currency' => 'GBP',
        ], $headers)->assertOk()->assertJsonPath('data.isEnabled', false);
        $assertGlobalStateUnchanged();
        $usd = $method->fresh()->configuration['currencySettings']['USD'];
        $this->assertTrue($usd['isEnabled']);
        $this->assertTrue($usd['isConfigured']);
        $this->assertSame('USD instructions', $usd['delivery_information']);

        $dashboard->getJson('/api/dashboard/payment-settings?currency=GBP', $headers)
            ->assertOk()
            ->assertJsonPath('data.offline.0.isEnabled', false)
            // Disabling keeps the currency's configuration for re-enabling.
            ->assertJsonPath('data.offline.0.configuration.deliveryInformation', 'GBP instructions')
            ->assertDontSee('USD instructions')
            ->assertDontSee('currencySettings');

        $this->withMiddleware()->getJson('/api/web/payment-methods?currency=USD', [
            'X-Store-Hash' => self::STORE_HASH,
        ])->assertOk()
            ->assertJsonCount(1, 'data.paymentMethods')
            ->assertJsonPath('data.paymentMethods.0.paymentInstructions', 'USD instructions')
            ->assertDontSee('GBP instructions')
            ->assertDontSee('currencySettings');

        $this->withMiddleware()->getJson('/api/web/payment-methods?currency=GBP', [
            'X-Store-Hash' => self::STORE_HASH,
        ])->assertOk()->assertJsonCount(0, 'data.paymentMethods');
    }

    public function test_country_restrictions_persist_and_apply_per_currency(): void
    {
        $method = $this->method(
            'cash_on_delivery',
            true,
            true,
            ['delivery_information' => 'Legacy instructions'],
            [],
            ['US'],
            ['*']
        );
        $headers = ['X-Store-Hash' => self::STORE_HASH];

        $this->dashboard()
            ->postJson('/api/dashboard/payment-settings/cash_on_delivery', [
                'currency' => 'GBP',
                'availableCountries' => ['allCountries' => false],
                'configuration' => ['deliveryInformation' => 'GBP COD instructions'],
            ], $headers)->assertStatus(422);

        $this->dashboard()
            ->postJson('/api/dashboard/payment-settings/cash_on_delivery', [
                'currency' => 'GBP',
                'availableCountries' => [
                    'allCountries' => false,
                    'countries' => ['AS', 'AD', 'AO'],
                ],
                'configuration' => ['deliveryInformation' => 'GBP COD instructions'],
            ], $headers)->assertOk()
            ->assertJsonPath('data.availableCountries.allCountries', false)
            ->assertJsonPath('data.availableCountries.countries', ['AS', 'AD', 'AO']);

        $gbpSettings = $method->fresh()->configuration['currencySettings']['GBP'];
        $this->assertFalse($gbpSettings['available_countries']['all_countries']);
        $this->assertSame(['AS', 'AD', 'AO'], $gbpSettings['available_countries']['countries']);
        $this->assertSame(['US'], $method->fresh()->available_countries['countries']);

        $this->dashboard()
            ->getJson('/api/dashboard/payment-settings/cash_on_delivery?currency=GBP', $headers)
            ->assertOk()
            ->assertJsonPath('data.availableCountries.allCountries', false)
            ->assertJsonPath('data.availableCountries.countries', ['AS', 'AD', 'AO'])
            ->assertDontSee('currencySettings');

        $this->dashboard()
            ->postJson('/api/dashboard/payment-settings/cash_on_delivery', [
                'currency' => 'USD',
                'availableCountries' => [
                    'allCountries' => false,
                    'countries' => ['US', 'CA'],
                ],
                'configuration' => ['deliveryInformation' => 'USD COD instructions'],
            ], $headers)->assertOk()
            ->assertJsonPath('data.availableCountries.countries', ['US', 'CA']);

        $currencySettings = $method->fresh()->configuration['currencySettings'];
        $this->assertSame(['AS', 'AD', 'AO'], $currencySettings['GBP']['available_countries']['countries']);
        $this->assertSame(['US', 'CA'], $currencySettings['USD']['available_countries']['countries']);

        $this->withMiddleware()->getJson('/api/web/payment-methods?currency=GBP&country=AD', [
            'X-Store-Hash' => self::STORE_HASH,
        ])->assertOk()->assertJsonCount(1, 'data.paymentMethods')
            ->assertJsonPath('data.paymentMethods.0.availableCountries.countries', ['AS', 'AD', 'AO']);

        $this->withMiddleware()->getJson('/api/web/payment-methods?currency=GBP&country=US', [
            'X-Store-Hash' => self::STORE_HASH,
        ])->assertOk()->assertJsonCount(0, 'data.paymentMethods');

        $this->withMiddleware()->getJson('/api/web/payment-methods?currency=USD&country=US', [
            'X-Store-Hash' => self::STORE_HASH,
        ])->assertOk()->assertJsonCount(1, 'data.paymentMethods')
            ->assertJsonPath('data.paymentMethods.0.availableCountries.countries', ['US', 'CA']);

        $this->withMiddleware()->getJson('/api/web/payment-methods?currency=USD&country=AD', [
            'X-Store-Hash' => self::STORE_HASH,
        ])->assertOk()->assertJsonCount(0, 'data.paymentMethods');

        $this->dashboard()
            ->postJson('/api/dashboard/payment-settings/cash_on_delivery', [
                'currency' => 'EUR',
                'availableCountries' => [
                    'allCountries' => true,
                    'countries' => ['AS'],
                ],
                'configuration' => ['deliveryInformation' => 'EUR COD instructions'],
            ], $headers)->assertOk()
            ->assertJsonPath('data.availableCountries.allCountries', true)
            ->assertJsonPath('data.availableCountries.countries', []);

        $eurCountries = $method->fresh()->configuration['currencySettings']['EUR']['available_countries'];
        $this->assertTrue($eurCountries['all_countries']);
        $this->assertSame([], $eurCountries['countries']);
    }

    public function test_currency_specific_stripe_disable_removes_store_level_credentials_only_for_their_currency(): void
    {
        $this->configureStripeConnectPlatform();
        Http::fake(['https://connect.stripe.com/oauth/deauthorize' => Http::response(['stripe_user_id' => 'acct_shared'])]);
        $credentials = [
            'stripe_user_id' => 'acct_shared',
            'access_token' => 'SHARED-STRIPE-TOKEN',
            'livemode' => false,
        ];
        $method = $this->method('stripe', true, true, [
            'currencySettings' => [
                'USD' => [
                    'isEnabled' => true,
                    'isConfigured' => true,
                    'payment_methods' => ['card' => true],
                ],
                'EUR' => [
                    'isEnabled' => true,
                    'isConfigured' => true,
                    'payment_methods' => ['card' => true],
                ],
            ],
        ], $credentials, null, ['*']);

        // EUR has no connection; the store-level credentials serve USD (the default).
        $this->dashboard()
            ->patchJson('/api/dashboard/payment-settings/stripe/disable', [
                'currency' => 'USD',
            ], [
                'X-Store-Hash' => self::STORE_HASH,
            ])->assertOk()
            ->assertJsonPath('data.isEnabled', false)
            ->assertJsonPath('data.isConfigured', false)
            ->assertJsonPath('data.hasCredentials', false)
            ->assertJsonPath('data.connection.connected', false)
            ->assertDontSee('SHARED-STRIPE-TOKEN');

        Http::assertSent(fn ($request) => ($request['stripe_user_id'] ?? null) === 'acct_shared');
        $stored = $method->fresh();
        $this->assertNull($stored->credentials);
        // Only the USD settings were cleared; EUR's are kept.
        $this->assertSame(['isEnabled' => false, 'isConfigured' => false], $stored->configuration['currencySettings']['USD']);
        $this->assertSame(
            ['isEnabled' => true, 'isConfigured' => true, 'payment_methods' => ['card' => true]],
            $stored->configuration['currencySettings']['EUR']
        );
    }

    public function test_currency_disable_clears_legacy_fallback_when_a_stale_inactive_connection_row_exists(): void
    {
        $this->configureStripeConnectPlatform();
        Http::fake(['https://connect.stripe.com/oauth/deauthorize' => Http::response([], 200)]);
        $this->method('stripe', false, false, [
            'currencySettings' => ['USD' => ['isEnabled' => false, 'isConfigured' => false]],
            'account_id' => 'acct_legacy_usd',
            'livemode' => false,
        ], [
            'stripe_user_id' => 'acct_legacy_usd',
            'access_token' => 'LEGACY-STRIPE-TOKEN',
            'livemode' => false,
        ], null, ['*']);
        DB::connection('central')->table('stores')->where('store_hash', self::STORE_HASH)->update([
            'stripe_account_id' => 'acct_legacy_usd',
            'stripe_livemode' => false,
        ]);

        // A stale disconnected currency row used to make disable skip cleanup
        // of the still-resolvable legacy store-level account.
        $this->currencyConnection('USD', 'acct_stale_row', false, false, []);
        \App\Models\StoreStripeCurrencyConnection::forStore(self::STORE_ID)
            ->forCurrency('USD')->update(['is_connected' => false]);

        $headers = ['X-Store-Hash' => self::STORE_HASH];
        $this->dashboard()->patchJson('/api/dashboard/payment-settings/stripe/disable', [
            'currency' => 'USD',
        ], $headers)->assertOk()
            ->assertJsonPath('data.isEnabled', false)
            ->assertJsonPath('data.isConfigured', false)
            ->assertJsonPath('data.hasCredentials', false)
            ->assertJsonPath('data.connection.connected', false)
            ->assertJsonPath('data.connection.accountId', null)
            ->assertJsonPath('data.storefrontAvailability.isAvailable', false)
            ->assertDontSee('LEGACY-STRIPE-TOKEN');

        $this->assertNull(StorePaymentMethod::forStore(self::STORE_ID)->where('method_code', 'stripe')->value('credentials'));
        $this->assertNull(DB::connection('central')->table('stores')->where('legacy_store_id', self::STORE_ID)->value('stripe_account_id'));
        Http::assertSent(fn ($request) => str_contains($request->url(), 'oauth/deauthorize')
            && ($request['stripe_user_id'] ?? null) === 'acct_legacy_usd');

        $this->dashboard()->getJson('/api/dashboard/payment-settings/stripe/configuration?currency=USD', $headers)
            ->assertOk()->assertJsonPath('data.connection.connected', false)
            ->assertJsonPath('data.connection.accountId', null);
        $this->dashboard()->getJson('/api/dashboard/payment-settings?currency=USD', $headers)
            ->assertOk()->assertJsonPath('data.online.0.hasCredentials', false)
            ->assertJsonPath('data.online.0.connection.connected', false)
            ->assertJsonPath('data.online.0.connection.accountId', null);
        $this->assertNotContains('stripe', array_column($this->storefrontStripe('USD')->json('data.paymentMethods'), 'methodCode'));
        $this->assertFalse(app(\App\Services\StripePaymentSettingsResolver::class)->resolve(self::STORE_ID, 'USD')['active']);
    }

    public function test_stripe_configuration_get_does_not_reuse_default_currency_credentials_for_another_currency(): void
    {
        $this->configureStripeConnectPlatform();
        $this->additionalCurrencies();
        $this->method('stripe', true, true, [
            'currencySettings' => [
                'USD' => ['isEnabled' => true, 'isConfigured' => true, 'payment_methods' => ['card' => true]],
                'EUR' => ['isEnabled' => false, 'isConfigured' => false],
            ],
        ], [], null, ['*']);
        $this->legacyStripeOauth('acct_legacy_usd');

        $headers = ['X-Store-Hash' => self::STORE_HASH];
        $this->dashboard()->getJson('/api/dashboard/payment-settings/stripe/configuration?currency=EUR', $headers)
            ->assertOk()
            ->assertJsonPath('data.isEnabled', false)
            ->assertJsonPath('data.isConfigured', false)
            ->assertJsonPath('data.connection.connected', false)
            ->assertJsonPath('data.connection.accountId', null)
            ->assertJsonPath('data.connection.currency', 'EUR');
        $this->dashboard()->getJson('/api/dashboard/payment-settings?currency=EUR', $headers)
            ->assertOk()
            ->assertJsonPath('data.online.0.hasCredentials', false)
            ->assertJsonPath('data.online.0.connection.connected', false)
            ->assertJsonPath('data.online.0.connection.accountId', null);
    }

    public function test_global_stripe_disable_removes_every_currency_connection_and_the_store_level_account(): void
    {
        $this->configureStripeConnectPlatform();
        $this->additionalCurrencies();
        $method = $this->method('stripe', true, true, ['transaction_type' => 'authorize_capture'], [
            'stripe_user_id' => 'acct_shared',
            'access_token' => 'SHARED-STRIPE-TOKEN',
            'livemode' => false,
        ], null, ['*']);
        $this->currencyConnection('GBP', 'acct_gbp', true, true, ['payment_methods' => ['card' => true]]);
        $this->currencyConnection('EUR', 'acct_eur', true, true, ['payment_methods' => ['card' => true]]);
        Http::fake(['https://connect.stripe.com/oauth/deauthorize' => Http::response([])]);

        $this->dashboard()
            ->patchJson('/api/dashboard/payment-settings/stripe/disable', [], [
                'X-Store-Hash' => self::STORE_HASH,
            ])->assertOk()
            ->assertJsonPath('data.isEnabled', false)
            ->assertJsonPath('data.isConfigured', false)
            ->assertJsonPath('data.hasCredentials', false);

        foreach (['acct_gbp', 'acct_eur', 'acct_shared'] as $account) {
            Http::assertSent(fn ($request) => ($request['stripe_user_id'] ?? null) === $account);
        }
        $this->assertSame(0, \App\Models\StoreStripeCurrencyConnection::count());
        $this->assertSame(0, DB::connection('central')->table('stripe_currency_accounts')->count());
        $method->refresh();
        $this->assertNull($method->credentials);
        $this->assertNull($method->configuration);
    }

    public function test_legacy_global_configuration_is_used_when_currency_entry_is_missing(): void
    {
        $this->method('cash_on_delivery', true, true, [
            'delivery_information' => 'Legacy COD instructions',
        ], [], ['US'], ['*']);

        $this->getJson('/api/web/payment-methods?currency=GBP', [
            'X-Store-Hash' => self::STORE_HASH,
        ])->assertOk()
            ->assertJsonCount(1, 'data.paymentMethods')
            ->assertJsonPath('data.paymentMethods.0.paymentInstructions', 'Legacy COD instructions');

        $this->getJson('/api/web/payment-methods?currency=GBP&country=CA', [
            'X-Store-Hash' => self::STORE_HASH,
        ])->assertOk()->assertJsonCount(0, 'data.paymentMethods');
    }

    public function test_global_offline_disable_keeps_legacy_and_currency_configuration(): void
    {
        $method = $this->method('cash_on_delivery', true, true, [
            'delivery_information' => 'Legacy instructions',
            'currencySettings' => [
                'USD' => [
                    'isEnabled' => true,
                    'isConfigured' => true,
                    'delivery_information' => 'USD instructions',
                ],
            ],
        ], ['legacy_credential' => 'legacy']);

        $before = $method->fresh()->toArray();

        app(\App\Services\PaymentSettingsService::class)
            ->disableMethod(self::STORE_ID, 'cash_on_delivery');

        // Only isEnabled and isConfigured (which follows it) change, for
        // the method and its currencies.
        $after = $method->fresh()->toArray();
        $this->assertFalse($after['is_enabled']);
        $this->assertFalse($after['is_configured']);
        $before['configuration']['currencySettings']['USD']['isEnabled'] = false;
        $before['configuration']['currencySettings']['USD']['isConfigured'] = false;
        $flags = ['is_enabled' => 1, 'is_configured' => 1, 'updated_at' => 1];
        $this->assertEquals(array_diff_key($before, $flags), array_diff_key($after, $flags));

        $enabled = app(\App\Services\PaymentSettingsService::class)
            ->enableMethod(self::STORE_ID, 'cash_on_delivery');
        $this->assertTrue($enabled->is_enabled);
        $this->assertTrue($enabled->is_configured);
        $this->assertTrue($enabled->configuration['currencySettings']['USD']['isEnabled']);
        $this->assertTrue($enabled->configuration['currencySettings']['USD']['isConfigured']);
    }

    public function test_offline_method_disable_keeps_configuration_hides_it_at_checkout_and_re_enable_restores_it(): void
    {
        $method = $this->method('cash_on_delivery', false, false, [], [], null, ['*']);
        $bankDeposit = $this->method('bank_deposit', true, true, [
            'account_information' => 'Unrelated bank details',
        ], [], null, ['*']);
        $headers = ['X-Store-Hash' => self::STORE_HASH];
        $storefront = fn (string $query) => $this->withMiddleware()
            ->getJson('/api/web/payment-methods' . $query, ['X-Store-Hash' => self::STORE_HASH]);

        // Currency-scoped disable (the dashboard's per-currency toggle).
        $this->dashboard()->postJson('/api/dashboard/payment-settings/cash_on_delivery', [
            'currency' => 'USD',
            'availableCountries' => ['allCountries' => false, 'countries' => ['US']],
            'configuration' => ['deliveryInformation' => 'Old USD instructions'],
        ], $headers)->assertOk()->assertJsonPath('data.isEnabled', true);
        $storefront('?currency=USD&country=US')->assertOk()
            ->assertSee('Old USD instructions');

        $usdBefore = $method->fresh()->configuration['currencySettings']['USD'];
        $this->dashboard()->patchJson('/api/dashboard/payment-settings/cash_on_delivery/disable', [
            'currency' => 'USD',
        ], $headers)->assertOk()
            ->assertJsonPath('data.isEnabled', false)
            ->assertJsonPath('data.isConfigured', false)
            ->assertJsonPath('data.configuration.deliveryInformation', 'Old USD instructions');

        // Only this currency's isEnabled and isConfigured changed.
        $this->assertSame(
            array_merge($usdBefore, ['isEnabled' => false, 'isConfigured' => false]),
            $method->fresh()->configuration['currencySettings']['USD']
        );
        $this->dashboard()->getJson('/api/dashboard/payment-settings/cash_on_delivery?currency=USD', $headers)
            ->assertOk()->assertJsonPath('data.configuration.deliveryInformation', 'Old USD instructions')
            ->assertJsonPath('data.availableCountries.countries', ['US']);
        // Disabled: hidden at checkout.
        $storefront('?currency=USD&country=US')->assertOk()
            ->assertJsonMissing(['methodCode' => 'cash_on_delivery'])
            ->assertDontSee('Old USD instructions');

        // Re-enabling restores the saved configuration.
        $this->dashboard()->patchJson('/api/dashboard/payment-settings/cash_on_delivery/enable', [
            'currency' => 'USD',
        ], $headers)->assertOk()->assertJsonPath('data.isEnabled', true)->assertJsonPath('data.isConfigured', true);
        $this->assertSame(
            array_merge($usdBefore, ['isEnabled' => true, 'isConfigured' => true]),
            $method->fresh()->configuration['currencySettings']['USD']
        );
        $storefront('?currency=USD&country=US')->assertOk()->assertSee('Old USD instructions');

        // New configuration replaces the old instructions.
        $this->dashboard()->postJson('/api/dashboard/payment-settings/cash_on_delivery', [
            'currency' => 'USD',
            'configuration' => ['deliveryInformation' => 'New USD instructions'],
        ], $headers)->assertOk();
        $this->dashboard()->patchJson('/api/dashboard/payment-settings/cash_on_delivery/enable', [
            'currency' => 'USD',
        ], $headers)->assertOk()->assertJsonPath('data.isEnabled', true);
        $storefront('?currency=USD&country=US')->assertOk()
            ->assertSee('New USD instructions')
            ->assertDontSee('Old USD instructions');
        // The saved country restriction (US only) survived the disable.
        $storefront('?currency=USD&country=CA')->assertOk()
            ->assertJsonMissing(['methodCode' => 'cash_on_delivery']);

        // Global disable (no currency): only is_enabled changes.
        $this->dashboard()->postJson('/api/dashboard/payment-settings/cash_on_delivery', [
            'configuration' => ['deliveryInformation' => 'Store-wide instructions'],
        ], $headers)->assertOk()->assertJsonPath('data.isEnabled', true);
        $before = $method->fresh()->toArray();
        $this->dashboard()->patchJson('/api/dashboard/payment-settings/cash_on_delivery/disable', [], $headers)
            ->assertOk()->assertJsonPath('data.isEnabled', false)->assertJsonPath('data.isConfigured', false);
        $after = $method->fresh()->toArray();
        $this->assertFalse($after['is_enabled']);
        $this->assertFalse($after['is_configured']);
        $expected = $before;
        $expected['configuration']['currencySettings']['USD']['isEnabled'] = false;
        $expected['configuration']['currencySettings']['USD']['isConfigured'] = false;
        $flags = ['is_enabled' => 1, 'is_configured' => 1, 'updated_at' => 1];
        $this->assertEquals(array_diff_key($expected, $flags), array_diff_key($after, $flags));
        $storefront('')->assertOk()->assertJsonMissing(['methodCode' => 'cash_on_delivery']);
        $storefront('?currency=USD')->assertOk()->assertJsonMissing(['methodCode' => 'cash_on_delivery']);

        // Global re-enable restores the saved configuration.
        $this->dashboard()->patchJson('/api/dashboard/payment-settings/cash_on_delivery/enable', [], $headers)
            ->assertOk()->assertJsonPath('data.isEnabled', true)->assertJsonPath('data.isConfigured', true)
            ->assertJsonPath('data.configuration.deliveryInformation', 'Store-wide instructions');
        $this->assertEquals(
            array_diff_key($before, ['updated_at' => 1]),
            array_diff_key($method->fresh()->toArray(), ['updated_at' => 1])
        );
        // The USD entry the disable switched off is offered again.
        $storefront('?currency=USD&country=US')->assertOk()->assertSee('New USD instructions');

        // Unrelated payment methods are untouched throughout.
        $unrelated = $bankDeposit->fresh();
        $this->assertTrue($unrelated->is_enabled);
        $this->assertSame('Unrelated bank details', $unrelated->configuration['account_information']);
    }

    public function test_currency_stripe_disable_revokes_dedicated_connection_and_blocks_checkout_until_reconnected(): void
    {
        $this->configureStripeConnectPlatform();
        DB::connection('tenant')->table('currencies')->insert([
            'store_id' => self::STORE_ID, 'code' => 'GBP', 'enabled' => true,
            'is_default' => false, 'is_transactional' => true,
        ]);
        $settings = [
            'transaction_type' => 'authorize_only',
            'statement_descriptor' => 'OLD GBP SHOP',
            'payment_methods' => ['card' => true],
        ];
        $method = $this->method('stripe', true, true, [
            'currencySettings' => [
                'USD' => ['isEnabled' => true, 'isConfigured' => true, 'payment_methods' => ['card' => true]],
                'GBP' => ['isEnabled' => true, 'isConfigured' => true] + $settings,
            ],
        ], [], null, ['*']);
        $this->currencyConnection('USD', 'acct_usd_keep', true, true, ['payment_methods' => ['card' => true]]);
        $this->currencyConnection('GBP', 'acct_gbp_old', true, true, $settings);
        \App\Models\StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('GBP')
            ->update(['available_countries' => json_encode(['all_countries' => false, 'countries' => ['GB']])]);
        $paymentId = $this->historicalStripePayment('acct_gbp_old', 'GBP');

        $this->storefrontStripe('GBP')->assertJsonPath('data.paymentMethods.0.stripeAccountId', 'acct_gbp_old');

        Http::fake(['https://connect.stripe.com/oauth/deauthorize' => Http::response([], 200)]);
        $headers = ['X-Store-Hash' => self::STORE_HASH];
        $this->dashboard()
            ->patchJson('/api/dashboard/payment-settings/stripe/disable', ['currency' => 'GBP'], $headers)
            ->assertOk()
            ->assertJsonPath('data.isEnabled', false)
            ->assertJsonPath('data.isConfigured', false)
            ->assertJsonPath('data.hasCredentials', false)
            ->assertJsonPath('data.connection.connected', false)
            ->assertJsonPath('data.connection.accountId', null)
            ->assertDontSee('OLD GBP SHOP');

        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => ($request['stripe_user_id'] ?? null) === 'acct_gbp_old');

        // The complete connection record is removed from both owning tables.
        $this->assertNull(\App\Models\StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('GBP')->first());
        $this->assertFalse(DB::connection('central')->table('stripe_currency_accounts')
            ->where('currency', 'GBP')->exists());
        $this->assertSame(
            ['isEnabled' => false, 'isConfigured' => false],
            $method->fresh()->configuration['currencySettings']['GBP']
        );

        // Checkout cannot use the revoked account or its old settings.
        $resolver = app(\App\Services\StripeCurrencyConnectionResolver::class);
        $this->assertNull($resolver->resolve(self::STORE_ID, 'GBP'));
        $this->assertFalse(app(StripePaymentSettingsResolver::class)->isActive(self::STORE_ID, 'GBP'));
        $this->storefrontStripe('GBP')->assertJsonCount(0, 'data.paymentMethods')
            ->assertDontSee('acct_gbp_old');
        try {
            app(\App\Services\StripeConnectAccountResolver::class)
                ->optionsForRequest($this->storefrontRequest(), true, 'GBP');
            $this->fail('A disabled Stripe currency must not produce checkout options.');
        } catch (\App\Exceptions\StripeAccountUnavailableException) {
        }
        $this->dashboard()
            ->patchJson('/api/dashboard/payment-settings/stripe/enable', ['currency' => 'GBP'], $headers)
            ->assertStatus(422);

        // Other currencies and historical payment records are preserved.
        $this->assertSame('acct_usd_keep', $resolver->resolve(self::STORE_ID, 'USD')['stripeAccountId']);
        $this->assertTrue($resolver->resolve(self::STORE_ID, 'USD')['isEnabled']);
        $this->storefrontStripe('USD')->assertJsonPath('data.paymentMethods.0.stripeAccountId', 'acct_usd_keep');
        $payment = \App\Models\Payment::find($paymentId);
        $this->assertSame('acct_gbp_old', $payment->stripe_account_id);
        $this->assertSame('acct_gbp_old', $resolver->resolveForPayment($payment)['stripeAccountId']);

        // Re-enable: reconnect through OAuth, configure, then enable.
        app(\App\Services\StripeCurrencyConnectionService::class)->connect(self::STORE_ID, 'GBP', [
            'stripe_user_id' => 'acct_gbp_new', 'access_token' => 'gbp-new-token', 'livemode' => false,
        ], $this->verifiedStatus('GBP'));
        $this->dashboard()->postJson('/api/dashboard/payment-settings/stripe', [
            'currency' => 'GBP',
            'configuration' => ['transactionType' => 'authorize_capture', 'paymentMethods' => ['card' => true]],
        ], $headers)->assertOk();
        $this->dashboard()
            ->patchJson('/api/dashboard/payment-settings/stripe/enable', ['currency' => 'GBP'], $headers)
            ->assertOk()->assertJsonPath('data.isEnabled', true)
            ->assertJsonPath('data.connection.accountId', 'acct_gbp_new')
            ->assertDontSee('OLD GBP SHOP');

        $this->storefrontStripe('GBP')->assertJsonPath('data.paymentMethods.0.stripeAccountId', 'acct_gbp_new');
        $resolved = app(StripePaymentSettingsResolver::class)->resolve(self::STORE_ID, 'GBP');
        $this->assertTrue($resolved['active']);
        $this->assertSame('authorize_capture', $resolved['settings']['transactionType']);
        $this->assertNull($resolved['settings']['statementDescriptor']);
    }

    public function test_currency_stripe_disable_clears_revoked_legacy_reference_for_same_account(): void
    {
        $this->configureStripeConnectPlatform();
        DB::connection('central')->table('stores')->where('store_hash', self::STORE_HASH)->update([
            'stripe_account_id' => 'acct_backfilled_usd', 'stripe_livemode' => false,
        ]);
        $method = $this->method('stripe', true, true, [
            'connection_type' => 'standard',
            'account_id' => 'acct_backfilled_usd',
            'livemode' => false,
            'currencySettings' => [
                'USD' => ['isEnabled' => true, 'isConfigured' => true, 'payment_methods' => ['card' => true]],
                'EUR' => ['isEnabled' => true, 'isConfigured' => true, 'statement_descriptor' => 'EUR SHOP'],
            ],
        ], [
            'stripe_user_id' => 'acct_backfilled_usd', 'access_token' => 'revoked-soon', 'livemode' => false,
        ], null, ['*']);
        $this->currencyConnection('USD', 'acct_backfilled_usd', true, true, ['payment_methods' => ['card' => true]]);

        Http::fake(['https://connect.stripe.com/oauth/deauthorize' => Http::response([], 200)]);
        app(\App\Services\PaymentSettingsService::class)->disableCurrency(self::STORE_ID, 'stripe', 'USD');

        $stored = $method->fresh();
        $this->assertNull($stored->credentials);
        $this->assertArrayNotHasKey('account_id', $stored->configuration);
        $this->assertSame('EUR SHOP', $stored->configuration['currencySettings']['EUR']['statement_descriptor']);
        $this->assertNull(DB::connection('central')->table('stores')
            ->where('store_hash', self::STORE_HASH)->value('stripe_account_id'));
        $this->assertNull(app(\App\Services\StripeCurrencyConnectionResolver::class)->resolve(self::STORE_ID, 'USD'));
        $this->assertSame(
            ['active' => false, 'reason' => 'stripe_currency_connection_missing', 'storeId' => self::STORE_ID, 'settings' => null],
            app(StripePaymentSettingsResolver::class)->resolve(self::STORE_ID, 'USD')
        );
    }

    public function test_currency_stripe_disable_fails_closed_when_revocation_fails_and_retry_completes(): void
    {
        $this->configureStripeConnectPlatform();
        $this->method('stripe', true, true, [
            'currencySettings' => [
                'USD' => ['isEnabled' => true, 'isConfigured' => true, 'payment_methods' => ['card' => true]],
            ],
        ], [], null, ['*']);
        $this->currencyConnection('USD', 'acct_usd_flaky', true, true, ['payment_methods' => ['card' => true]]);
        $headers = ['X-Store-Hash' => self::STORE_HASH];

        Http::fakeSequence('https://connect.stripe.com/oauth/deauthorize')
            ->push(['error' => 'unavailable'], 503)
            ->push([], 200);

        $this->dashboard()
            ->patchJson('/api/dashboard/payment-settings/stripe/disable', ['currency' => 'USD'], $headers)
            ->assertStatus(422)
            ->assertJsonPath('status', false);

        $connection = \App\Models\StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('USD')->first();
        $this->assertFalse($connection->is_enabled);
        $this->assertFalse($connection->is_configured);
        $this->assertSame([], $connection->configuration);
        $this->assertFalse(app(StripePaymentSettingsResolver::class)->isActive(self::STORE_ID, 'USD'));
        $this->storefrontStripe('USD')->assertJsonCount(0, 'data.paymentMethods');

        $this->dashboard()
            ->patchJson('/api/dashboard/payment-settings/stripe/disable', ['currency' => 'USD'], $headers)
            ->assertOk()->assertJsonPath('data.connection.connected', false);

        $this->assertNull($connection->fresh());
        $this->assertFalse(DB::connection('central')->table('stripe_currency_accounts')->where('currency', 'USD')->exists());
        Http::assertSentCount(2);
    }

    public function test_dashboard_currency_list_returns_payment_providers_per_currency_type(): void
    {
        $this->currencyProvidersScenario();

        $response = $this->dashboardCurrencies();
        $response->assertJsonPath('data.default.code', 'USD')
            ->assertJsonPath('data.default.isDefault', true)
            // Existing currency fields are preserved.
            ->assertJsonPath('data.default.isDisplayOnly', false)
            ->assertJsonPath('data.additional.1.isTransactional', true)
            ->assertJsonPath('data.additional.1.rateMode', 'static');

        $usdProviders = [
            ['methodCode' => 'stripe', 'displayName' => 'Stripe', 'category' => 'online'],
            ['methodCode' => 'cash_on_delivery', 'displayName' => 'Cash on delivery', 'category' => 'offline'],
        ];
        $this->assertSame($usdProviders, $this->providersFor($response, 'USD'));
        // Display-only currencies are charged in USD.
        $this->assertSame($usdProviders, $this->providersFor($response, 'PKR'));
        $this->assertSame($usdProviders, $this->providersFor($response, 'EUR'));
        // Transactional GBP: only its own providers, not the legacy USD-wide COD.
        $this->assertSame([
            ['methodCode' => 'stripe', 'displayName' => 'Stripe', 'category' => 'online'],
            ['methodCode' => 'bank_deposit', 'displayName' => 'Bank deposit', 'category' => 'offline'],
        ], $this->providersFor($response, 'GBP'));
        // Transactional ZAR has nothing configured for it.
        $this->assertSame([], $this->providersFor($response, 'ZAR'));
        $response->assertJsonPath('data.additional.3.code', 'ZAR')
            ->assertJsonPath('data.additional.3.paymentProviders', []);

        // Disabled, incomplete, unverifiable or other-store providers never appear.
        foreach (['check', 'money_order', 'paypal', 'acct_', 'access_token', 'credentials'] as $hidden) {
            $response->assertDontSee($hidden);
        }

        // ?status filtering still applies, with providers on what remains.
        $this->dashboard()
            ->getJson('/api/dashboard/currencies?status=disabled', ['X-Store-Hash' => self::STORE_HASH])
            ->assertOk()->assertJsonCount(0, 'data.additional')
            ->assertJsonPath('data.default.paymentProviders.0.methodCode', 'stripe');
    }

    public function test_disabled_providers_disappear_from_the_matching_currency_responses(): void
    {
        // Strict account checks (sandbox platform fallback off).
        config(['services.stripe.connect.sandbox_platform_fallback' => false]);
        $this->currencyProvidersScenario();
        $headers = ['X-Store-Hash' => self::STORE_HASH];
        $codes = fn ($response, string $currency) => array_column($this->providersFor($response, $currency), 'methodCode');

        // Disabling Stripe for GBP affects GBP only.
        Http::fake(['https://connect.stripe.com/oauth/deauthorize' => Http::response([], 200)]);
        $this->dashboard()
            ->patchJson('/api/dashboard/payment-settings/stripe/disable', ['currency' => 'GBP'], $headers)
            ->assertOk();
        $response = $this->dashboardCurrencies();
        $this->assertSame(['bank_deposit'], $codes($response, 'GBP'));
        foreach (['USD', 'PKR', 'EUR'] as $currency) {
            $this->assertSame(['stripe', 'cash_on_delivery'], $codes($response, $currency));
        }

        // Disabling bank deposit for GBP leaves GBP with no providers.
        $this->dashboard()
            ->patchJson('/api/dashboard/payment-settings/bank_deposit/disable', ['currency' => 'GBP'], $headers)
            ->assertOk();
        $response = $this->dashboardCurrencies();
        $this->assertSame([], $codes($response, 'GBP'));

        // Disabling a default-currency provider removes it from USD and every
        // display-only currency.
        $this->dashboard()
            ->patchJson('/api/dashboard/payment-settings/cash_on_delivery/disable', [], $headers)
            ->assertOk();
        $response = $this->dashboardCurrencies();
        foreach (['USD', 'PKR', 'EUR'] as $currency) {
            $this->assertSame(['stripe'], $codes($response, $currency));
        }

        // A connected account that can no longer charge is not offered.
        \App\Models\StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('USD')->update([
            'account_status' => json_encode(['chargesEnabled' => false, 'cardPayments' => 'inactive', 'supportedCurrencies' => ['USD']]),
        ]);
        $response = $this->dashboardCurrencies();
        foreach (['USD', 'PKR', 'EUR', 'GBP', 'ZAR'] as $currency) {
            $this->assertSame([], $this->providersFor($response, $currency), $currency);
        }
    }

    public function test_currency_payment_providers_match_storefront_checkout_for_the_charge_currency(): void
    {
        $this->currencyProvidersScenario();
        $this->assertStorefrontMatchesDashboard([
            'USD' => ['stripe', 'cash_on_delivery'],
            'PKR' => ['stripe', 'cash_on_delivery'],
            'EUR' => ['stripe', 'cash_on_delivery'],
            // Only GBP's own providers; the store-wide COD is not GBP-specific.
            'GBP' => ['stripe', 'bank_deposit'],
            'ZAR' => [],
        ]);

        // Display-only currencies are charged (and Stripe.js initialized) in USD.
        $this->storefrontStripe('PKR')
            ->assertJsonPath('data.currency', 'PKR')
            ->assertJsonPath('data.chargeCurrency', 'USD')
            ->assertJsonPath('data.paymentMethods.0.stripeCurrency', 'USD')
            ->assertJsonPath('data.paymentMethods.0.stripeAccountId', 'acct_usd_default');
        $this->storefrontStripe('GBP')
            ->assertJsonPath('data.chargeCurrency', 'GBP')
            ->assertJsonPath('data.paymentMethods.0.stripeAccountId', 'acct_gbp_own');
    }

    /**
     * Rows created by PaymentMethodsSeeder without the wildcard currency
     * backfill keep available_currencies NULL. Configured through the real
     * dashboard and OAuth flows, they must still reach checkout.
     *
     * @dataProvider stripeModes
     */
    public function test_storefront_usd_us_lists_methods_seeded_without_currency_backfill(bool $connect, bool $dynamic): void
    {
        config([
            'services.stripe.connect.connect_enabled' => $connect,
            'services.stripe.connect.dynamic_settings_enabled' => $dynamic,
            'services.stripe.key' => 'pk_test_legacy_platform',
            'services.stripe.connect.sandbox.key' => 'pk_test_platform',
            'services.stripe.connect.sandbox.secret' => 'sk_test_platform',
            'services.stripe.connect.sandbox.client_id' => 'ca_sandbox',
        ]);
        $this->additionalCurrencies();
        (new \Database\Seeders\PaymentMethodsSeeder())->run(self::STORE_ID);
        $this->assertNull(StorePaymentMethod::forStore(self::STORE_ID)->where('method_code', 'stripe')->first()->available_currencies);
        $headers = ['X-Store-Hash' => self::STORE_HASH];

        // OAuth callback persistence, then the dashboard Stripe and offline saves.
        $this->stripeOauthCallback('USD', 'acct_usd_seeded');
        $this->stripeOauthCallback('GBP', 'acct_gbp_seeded');
        foreach (['USD', 'GBP'] as $currency) {
            $this->dashboard()->putJson('/api/dashboard/payment-settings/stripe/configuration', [
                'currency' => $currency, 'configuration' => ['paymentMethods' => ['card' => true]],
            ], $headers)->assertOk();
        }
        foreach (['cash_on_delivery' => 'deliveryInformation', 'bank_deposit' => 'accountInformation'] as $code => $field) {
            $this->dashboard()->postJson("/api/dashboard/payment-settings/{$code}", [
                'currency' => 'USD',
                'availableCountries' => ['allCountries' => false, 'countries' => ['US', 'CA']],
                'configuration' => [$field => "USD {$code} instructions"],
            ], $headers)->assertOk()->assertJsonPath('data.isEnabled', true);
        }
        $this->dashboard()->postJson('/api/dashboard/payment-settings/bank_deposit', [
            'currency' => 'GBP', 'configuration' => ['accountInformation' => 'GBP bank'],
        ], $headers)->assertOk();

        $response = $this->storefrontStripe('USD', 'US')
            ->assertJsonPath('data.chargeCurrency', 'USD')
            ->assertJsonPath('data.paymentMethods.0.paymentOptions.card', true)
            ->assertJsonPath('data.paymentMethods.0.stripeAccountMode', $connect ? 'connect' : 'platform')
            ->assertSee('USD cash_on_delivery instructions')
            ->assertSee('USD bank_deposit instructions');
        $this->assertSame(['stripe', 'bank_deposit', 'cash_on_delivery'], array_column($response->json('data.paymentMethods'), 'methodCode'));
        foreach (['tok-acct', 'access_token', 'credentials', 'sk_test_platform', 'currencySettings'] as $secret) {
            $response->assertDontSee($secret);
        }
        if (!$connect) {
            $response->assertDontSee('acct_usd_seeded');
        }
        // Country restrictions still apply.
        $this->assertSame(['stripe'], array_column($this->storefrontStripe('USD', 'DE')->json('data.paymentMethods'), 'methodCode'));

        $this->assertStorefrontMatchesDashboard([
            'USD' => ['stripe', 'bank_deposit', 'cash_on_delivery'],
            'PKR' => ['stripe', 'bank_deposit', 'cash_on_delivery'],
            'EUR' => ['stripe', 'bank_deposit', 'cash_on_delivery'],
            'GBP' => ['stripe', 'bank_deposit'],
            'ZAR' => [],
        ]);

        // Disabling providers removes them from the matching currencies.
        Http::fake(['https://connect.stripe.com/oauth/deauthorize' => Http::response([], 200)]);
        $this->dashboard()->patchJson('/api/dashboard/payment-settings/stripe/disable', ['currency' => 'USD'], $headers)->assertOk();
        $this->dashboard()->patchJson('/api/dashboard/payment-settings/cash_on_delivery/disable', ['currency' => 'USD'], $headers)->assertOk();
        $this->dashboard()->patchJson('/api/dashboard/payment-settings/bank_deposit/disable', ['currency' => 'GBP'], $headers)->assertOk();
        $this->assertStorefrontMatchesDashboard([
            'USD' => ['bank_deposit'],
            'PKR' => ['bank_deposit'],
            'EUR' => ['bank_deposit'],
            'GBP' => ['stripe'],
            'ZAR' => [],
        ]);

        // An explicit currency list is still enforced (NULL alone is unrestricted).
        StorePaymentMethod::forStore(self::STORE_ID)->where('method_code', 'bank_deposit')->update(['available_currencies' => json_encode(['EUR'])]);
        StorePaymentMethod::forStore(self::STORE_ID)->where('method_code', 'stripe')->update(['available_currencies' => json_encode([])]);
        $this->assertStorefrontMatchesDashboard(['USD' => [], 'PKR' => [], 'GBP' => [], 'ZAR' => []]);

        // Re-enabling Stripe for USD (reconnect + save) brings it back.
        StorePaymentMethod::forStore(self::STORE_ID)->where('method_code', 'stripe')->update(['available_currencies' => null]);
        $this->stripeOauthCallback('USD', 'acct_usd_reconnected');
        $this->dashboard()->putJson('/api/dashboard/payment-settings/stripe/configuration', [
            'currency' => 'USD', 'configuration' => ['paymentMethods' => ['card' => true]],
        ], $headers)->assertOk();
        $this->dashboard()->patchJson('/api/dashboard/payment-settings/stripe/enable', ['currency' => 'USD'], $headers)->assertOk();
        $this->assertStorefrontMatchesDashboard(['USD' => ['stripe'], 'PKR' => ['stripe'], 'GBP' => ['stripe']]);
    }

    /**
     * A store whose Stripe was set up before the central registry: the tenant
     * stripe record holds the OAuth credentials and store-wide settings, but
     * CopyStoresToCentralRegistry never copied stripe_account_id centrally
     * and no per-currency connection rows exist.
     */
    /**
     * Dashboard calls without auth/tenant/permission middleware. The store
     * is still resolved from X-Store-Hash by ResolveStoreByHash, as in
     * production; no client-supplied store ID is accepted.
     */
    private function dashboard(): self
    {
        return $this->withoutMiddleware([
            \App\Http\Middleware\Authenticate::class,
            \Illuminate\Auth\Middleware\Authenticate::class,
            \App\Http\Middleware\CheckPermission::class,
            \App\Http\Middleware\ConnectTenantDatabase::class,
            \App\Http\Middleware\ResolveDashboardTenant::class,
            \App\Http\Middleware\LogStaffSettingsChange::class,
        ]);
    }

    private function legacyRegistryStore(): void
    {
        $this->additionalCurrencies();
        $this->assertNull(DB::connection('central')->table('stores')->where('store_hash', self::STORE_HASH)->value('stripe_account_id'));
        $this->method('stripe', true, true, [
            'connection_type' => 'standard',
            'account_id' => 'acct_pre_registry',
            'livemode' => false,
            'transaction_type' => 'authorize_capture',
            'payment_methods' => ['card' => true],
        ], [
            'connection_type' => 'standard',
            'stripe_user_id' => 'acct_pre_registry',
            'access_token' => 'PRE-REGISTRY-TOKEN',
            'livemode' => false,
        ], null, ['*']);
        $this->method('cash_on_delivery', true, true, ['delivery_information' => 'Pay the courier'], [], null, ['*']);
        $this->gbpBankDeposit();
    }

    public function test_legacy_platform_mode_lists_stripe_from_its_payment_settings_without_a_connected_account(): void
    {
        config([
            'services.stripe.connect.connect_enabled' => false,
            'services.stripe.connect.dynamic_settings_enabled' => false,
            'services.stripe.key' => 'pk_test_legacy_platform',
        ]);
        $this->legacyRegistryStore();

        $this->assertStorefrontMatchesDashboard([
            'USD' => ['stripe', 'cash_on_delivery'],
            'PKR' => ['stripe', 'cash_on_delivery'],
            'EUR' => ['stripe', 'cash_on_delivery'],
            // Store-wide (legacy) settings belong to the default currency only.
            'GBP' => ['bank_deposit'],
            'ZAR' => [],
        ]);
        $this->storefrontStripe('USD', 'US')
            ->assertJsonPath('data.paymentMethods.0.stripeAccountMode', 'platform')
            ->assertJsonPath('data.paymentMethods.0.stripeAccountId', null)
            ->assertJsonPath('data.paymentMethods.0.publishableKey', 'pk_test_legacy_platform')
            ->assertDontSee('acct_pre_registry')
            ->assertDontSee('PRE-REGISTRY-TOKEN');

        // Per-currency Stripe settings are honoured in platform mode too.
        $headers = ['X-Store-Hash' => self::STORE_HASH];
        $method = StorePaymentMethod::forStore(self::STORE_ID)->where('method_code', 'stripe')->first();
        $configuration = $method->configuration;
        $configuration['currencySettings'] = [
            'USD' => ['isEnabled' => true, 'isConfigured' => true, 'payment_methods' => ['card' => true]],
            'GBP' => ['isEnabled' => true, 'isConfigured' => true, 'payment_methods' => ['card' => true]],
        ];
        $method->configuration = $configuration;
        $method->save();
        $this->assertStorefrontMatchesDashboard([
            'USD' => ['stripe', 'cash_on_delivery'],
            'PKR' => ['stripe', 'cash_on_delivery'],
            'GBP' => ['stripe', 'bank_deposit'],
            'ZAR' => [],
        ]);

        // Disabling Stripe for a currency removes it from that currency only.
        $this->dashboard()->patchJson('/api/dashboard/payment-settings/stripe/disable', ['currency' => 'GBP'], $headers)->assertOk();
        $this->assertStorefrontMatchesDashboard([
            'USD' => ['stripe', 'cash_on_delivery'],
            'GBP' => ['bank_deposit'],
        ]);
        // USD (the default) is served by the store-level account: it is revoked and removed.
        Http::fake(['https://connect.stripe.com/oauth/deauthorize' => Http::response([])]);
        $this->dashboard()->patchJson('/api/dashboard/payment-settings/stripe/disable', ['currency' => 'USD'], $headers)->assertOk();
        Http::assertSent(fn ($request) => ($request['stripe_user_id'] ?? null) === 'acct_pre_registry');
        $this->assertNull(StorePaymentMethod::forStore(self::STORE_ID)->where('method_code', 'stripe')->first()->credentials);
        $this->assertStorefrontMatchesDashboard([
            'USD' => ['cash_on_delivery'],
            'PKR' => ['cash_on_delivery'],
            'EUR' => ['cash_on_delivery'],
        ]);

        // Missing platform key: Stripe cannot be offered.
        $method->refresh();
        $configuration = $method->configuration;
        $configuration['currencySettings']['USD'] = ['isEnabled' => true, 'isConfigured' => true];
        $method->configuration = $configuration;
        $method->save();
        $this->assertStorefrontMatchesDashboard(['USD' => ['stripe', 'cash_on_delivery']]);
        config(['services.stripe.key' => '']);
        $this->assertStorefrontMatchesDashboard(['USD' => ['cash_on_delivery']]);
    }

    public function test_legacy_platform_mode_respects_disabled_and_incomplete_stripe_records(): void
    {
        config([
            'services.stripe.connect.connect_enabled' => false,
            'services.stripe.connect.dynamic_settings_enabled' => false,
            'services.stripe.key' => 'pk_test_legacy_platform',
        ]);
        $this->legacyRegistryStore();
        $stripe = StorePaymentMethod::forStore(self::STORE_ID)->where('method_code', 'stripe');

        $stripe->update(['is_enabled' => false]);
        $this->assertStorefrontMatchesDashboard(['USD' => ['cash_on_delivery'], 'PKR' => ['cash_on_delivery']]);

        $stripe->update(['is_enabled' => true, 'is_configured' => false]);
        $this->assertStorefrontMatchesDashboard(['USD' => ['cash_on_delivery'], 'PKR' => ['cash_on_delivery']]);

        // A revoked/disabled per-currency connection row wins over legacy flags.
        $stripe->update(['is_configured' => true]);
        \App\Models\StoreStripeCurrencyConnection::create([
            'store_id' => self::STORE_ID, 'currency' => 'USD', 'stripe_account_id' => null,
            'is_connected' => false, 'is_enabled' => false, 'is_configured' => false, 'configuration' => [],
        ]);
        $this->assertStorefrontMatchesDashboard(['USD' => ['cash_on_delivery']]);
    }

    /** Connect mode charges the connected account, so it must be verified. */
    public function test_dynamic_mode_keeps_stripe_excluded_without_a_verified_store_account(): void
    {
        // Strict account checks (sandbox platform fallback off).
        config(['services.stripe.connect.sandbox_platform_fallback' => false]);
        config([
            'services.stripe.connect.connect_enabled' => true,
            'services.stripe.connect.dynamic_settings_enabled' => true,
            'services.stripe.connect.sandbox.key' => 'pk_test_platform',
            'services.stripe.connect.sandbox.secret' => 'sk_test_platform',
        ]);
        $this->legacyRegistryStore();

        // No central association for the account: it cannot be charged.
        $this->assertStorefrontMatchesDashboard([
            'USD' => ['cash_on_delivery'],
            'PKR' => ['cash_on_delivery'],
            'GBP' => ['bank_deposit'],
        ]);

        // Associated through the registry but never verified: still excluded.
        DB::connection('central')->table('stores')->where('store_hash', self::STORE_HASH)
            ->update(['stripe_account_id' => 'acct_pre_registry', 'stripe_livemode' => false]);
        $this->assertStorefrontMatchesDashboard(['USD' => ['cash_on_delivery']]);

        // A verified connection that can charge USD is listed.
        $this->stripeOauthCallback('USD', 'acct_verified_usd');
        $this->assertStorefrontMatchesDashboard([
            'USD' => ['stripe', 'cash_on_delivery'],
            'PKR' => ['stripe', 'cash_on_delivery'],
            'GBP' => ['bank_deposit'],
        ]);
        $this->storefrontStripe('USD')->assertJsonPath('data.paymentMethods.0.stripeAccountId', 'acct_verified_usd');

        // Charges disabled: excluded again.
        \App\Models\StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('USD')
            ->update(['account_status' => json_encode(['chargesEnabled' => false])]);
        $this->assertStorefrontMatchesDashboard(['USD' => ['cash_on_delivery'], 'PKR' => ['cash_on_delivery']]);
    }

    /** Apple Pay and Google Pay switched on, and verified on the account for the storefront domain. */
    public function test_wallets_are_offered_when_enabled_and_verified_on_the_connected_account(): void
    {
        $this->suppliedRecordsStore(true);

        $this->storefrontStripe('USD', 'US')
            ->assertJsonPath('data.paymentMethods.0.methodCode', 'stripe')
            ->assertJsonPath('data.paymentMethods.0.stripeAccountId', 'acct_usd_supplied')
            ->assertJsonPath('data.paymentMethods.0.paymentOptions.applePay', true)
            ->assertJsonPath('data.paymentMethods.0.paymentOptions.googlePay', true)
            ->assertJsonPath('data.paymentMethods.0.paymentOptionReasons.applePay', null)
            ->assertJsonPath('data.paymentMethods.0.paymentOptionReasons.googlePay', null);
    }

    /**
     * Switched on is not enough: each missing Stripe requirement keeps the
     * wallet off with its own reason, and Stripe itself stays available.
     */
    public function test_enabled_wallets_are_unavailable_with_a_reason_until_stripe_can_serve_them(): void
    {
        $this->suppliedRecordsStore(true);
        $connection = fn () => \App\Models\StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('USD')->firstOrFail();
        $setWallets = function (?array $wallets) use ($connection) {
            $row = $connection();
            $status = $row->account_status;
            if ($wallets === null) {
                unset($status['wallets']);
            } else {
                $status['wallets'] = array_replace($status['wallets'], $wallets);
            }
            $row->account_status = $status;
            $row->save();
        };
        $reasons = function () {
            $response = $this->storefrontStripe('USD', 'US')->assertJsonPath('data.paymentMethods.0.methodCode', 'stripe');

            return [
                $response->json('data.paymentMethods.0.paymentOptions.applePay'),
                $response->json('data.paymentMethods.0.paymentOptionReasons.applePay'),
                $response->json('data.paymentMethods.0.paymentOptions.googlePay'),
                $response->json('data.paymentMethods.0.paymentOptionReasons.googlePay'),
            ];
        };
        $original = $connection()->account_status['wallets'];

        // Stripe reports Apple Pay inactive on the domain (e.g. not verified).
        $setWallets(['applePay' => ['status' => 'inactive', 'error' => 'Domain not verified']]);
        $this->assertSame([false, 'payment_method_domain_inactive', true, null], $reasons());

        // The domain was never registered on the connected account.
        $setWallets(['domainId' => null, 'applePay' => ['status' => null, 'error' => null], 'googlePay' => ['status' => null, 'error' => null]]);
        $this->assertSame([false, 'payment_method_domain_not_registered', false, 'payment_method_domain_not_registered'], $reasons());

        // Registered but disabled in Stripe.
        $setWallets(array_replace($original, ['domainEnabled' => false]));
        $this->assertSame([false, 'payment_method_domain_disabled', false, 'payment_method_domain_disabled'], $reasons());

        // Never checked (connected before wallet tracking).
        $setWallets(null);
        $this->assertSame([false, 'wallet_eligibility_unverified', false, 'wallet_eligibility_unverified'], $reasons());

        // Checked for another storefront domain.
        $this->verifiedWallets('USD');
        DB::connection('central')->table('stores')->where('store_hash', self::STORE_HASH)->update(['base_url' => 'https://new-shop.example.test']);
        $this->assertSame([false, 'wallet_eligibility_unverified', false, 'wallet_eligibility_unverified'], $reasons());

        // No storefront URL at all.
        DB::connection('central')->table('stores')->where('store_hash', self::STORE_HASH)->update(['base_url' => null]);
        $this->assertSame([false, 'storefront_domain_missing', false, 'storefront_domain_missing'], $reasons());

        // Verified again. A store-wide provider record switched off no longer
        // overrides the currency's Stripe setting (the one preference).
        $this->verifiedWallets('USD');
        StorePaymentMethodProvider::forStore(self::STORE_ID)->where('method_code', 'apple_pay')->update(['is_enabled' => false]);
        $this->assertSame([true, null, true, null], $reasons());

        // Switched off in the Stripe settings themselves.
        StorePaymentMethodProvider::forStore(self::STORE_ID)->where('method_code', 'apple_pay')->update(['is_enabled' => true]);
        $method = StorePaymentMethod::forStore(self::STORE_ID)->where('method_code', 'stripe')->firstOrFail();
        $configuration = $method->configuration;
        $configuration['currencySettings']['USD']['payment_methods']['google_pay'] = false;
        $method->configuration = $configuration;
        $method->save();
        $row = $connection();
        $rowConfiguration = $row->configuration;
        $rowConfiguration['payment_methods']['google_pay'] = false;
        $row->configuration = $rowConfiguration;
        $row->save();
        $this->assertSame([true, null, false, 'wallet_disabled_in_settings'], $reasons());

        // Card payments inactive: the account cannot charge, so Stripe itself is withheld.
        $row = $connection();
        $status = $row->account_status;
        $status['cardPayments'] = 'inactive';
        $row->account_status = $status;
        $row->save();
        $this->assertNotContains('stripe', array_column($this->storefrontStripe('USD', 'US')->json('data.paymentMethods'), 'methodCode'));
    }

    /** A Payment Method Configuration with the wallet off keeps it off. */
    public function test_wallet_turned_off_in_the_payment_method_configuration_is_unavailable(): void
    {
        $this->assertSame(
            ['available' => false, 'reason' => 'disabled_in_payment_method_configuration'],
            \App\Services\StripeWalletEligibilityService::availability('applePay', true, false, [
                'chargesEnabled' => true, 'cardPayments' => 'active',
                'wallets' => [
                    'domain' => 'shop.example.test', 'domainChecked' => true, 'domainId' => 'pmd_1', 'domainEnabled' => true,
                    'applePay' => ['status' => 'active'], 'googlePay' => ['status' => 'active'],
                    'paymentMethodConfiguration' => ['id' => 'pmc_123', 'applePay' => false, 'googlePay' => true],
                ],
            ], 'shop.example.test', 'pmc_123')
        );
        $this->assertSame(
            ['available' => true, 'reason' => null],
            \App\Services\StripeWalletEligibilityService::availability('googlePay', true, false, [
                'chargesEnabled' => true, 'cardPayments' => 'active',
                'wallets' => [
                    'domain' => 'shop.example.test', 'domainChecked' => true, 'domainId' => 'pmd_1', 'domainEnabled' => true,
                    'applePay' => ['status' => 'active'], 'googlePay' => ['status' => 'active'],
                    'paymentMethodConfiguration' => ['id' => 'pmc_123', 'applePay' => false, 'googlePay' => true],
                ],
            ], 'shop.example.test', 'pmc_123')
        );
        // Legacy platform mode cannot be verified from the store's records.
        $this->assertSame(
            ['available' => false, 'reason' => 'wallet_eligibility_unverified'],
            \App\Services\StripeWalletEligibilityService::availability('applePay', true, true, null, 'shop.example.test', null)
        );
    }

    /**
     * The status refresh reads the domain registration and wallet status
     * from the connected account (read-only) and the storefront follows it.
     * The merchant's explicit registration registers the storefront domain
     * on that connected account.
     */
    public function test_refresh_and_domain_registration_record_wallet_eligibility_on_the_connected_account(): void
    {
        $this->suppliedRecordsStore(true);
        $headers = ['X-Store-Hash' => self::STORE_HASH];
        $row = \App\Models\StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('USD')->firstOrFail();
        $status = $row->account_status;
        unset($status['wallets']);
        $row->account_status = $status;
        $row->save();

        $account = [
            'id' => 'acct_usd_supplied', 'object' => 'account', 'type' => 'standard', 'country' => 'US',
            'default_currency' => 'usd', 'charges_enabled' => true, 'payouts_enabled' => true, 'details_submitted' => true,
            'capabilities' => ['card_payments' => 'active', 'link_payments' => 'active'],
            'requirements' => ['currently_due' => [], 'past_due' => [], 'eventually_due' => [], 'pending_verification' => []],
        ];
        $domain = fn (string $apple, string $google) => [
            'id' => 'pmd_shop', 'object' => 'payment_method_domain', 'domain_name' => 'shop.example.test', 'enabled' => true,
            'apple_pay' => ['status' => $apple] + ($apple === 'active' ? [] : ['status_details' => ['error_message' => 'Apple Pay verification failed']]),
            'google_pay' => ['status' => $google],
            'link' => ['status' => 'active'], 'paypal' => ['status' => 'inactive'], 'amazon_pay' => ['status' => 'inactive'], 'klarna' => ['status' => 'inactive'],
            'livemode' => false, 'created' => 1,
        ];
        $this->stripeApi
            ->on('GET', '/v1/accounts/acct_usd_supplied', $account)
            ->on('GET', '/v1/country_specs/US', ['id' => 'US', 'object' => 'country_spec', 'supported_payment_currencies' => ['usd']])
            ->on('GET', '/v1/payment_method_domains', ['object' => 'list', 'data' => [], 'has_more' => false, 'url' => '/v1/payment_method_domains']);

        // Not registered yet: both wallets off, with the reason.
        $this->dashboard()->postJson('/api/dashboard/stripe/connect/refresh-status', ['currency' => 'USD'], $headers)
            ->assertOk()
            ->assertJsonPath('data.walletEligibility.domain', 'shop.example.test')
            ->assertJsonPath('data.walletEligibility.domainRegistered', false)
            ->assertJsonPath('data.walletEligibility.applePay.eligible', false)
            ->assertJsonPath('data.walletEligibility.applePay.unavailableReason', 'payment_method_domain_not_registered');
        $this->storefrontStripe('USD', 'US')
            ->assertJsonPath('data.paymentMethods.0.paymentOptions.applePay', false)
            ->assertJsonPath('data.paymentMethods.0.paymentOptionReasons.applePay', 'payment_method_domain_not_registered');

        // The merchant registers the domain: created on the CONNECTED account.
        $this->stripeApi->on('POST', '/v1/payment_method_domains', $domain('inactive', 'active'));
        $this->dashboard()->postJson('/api/dashboard/stripe/connect/wallet-domain', ['currency' => 'USD'], $headers)
            ->assertOk()
            ->assertJsonPath('data.walletEligibility.domainRegistered', true)
            ->assertJsonPath('data.walletEligibility.applePay.eligible', false)
            ->assertJsonPath('data.walletEligibility.applePay.unavailableReason', 'payment_method_domain_inactive')
            ->assertJsonPath('data.walletEligibility.applePay.stripeMessage', 'Apple Pay verification failed')
            ->assertJsonPath('data.walletEligibility.googlePay.eligible', true)
            ->assertDontSee('sk_test_platform');
        $creations = array_keys(array_filter($this->stripeApi->requests, fn ($r) => $r['method'] === 'POST' && $r['path'] === '/v1/payment_method_domains'));
        $this->assertCount(1, $creations);
        $this->assertSame('acct_usd_supplied', $this->stripeApi->stripeAccountHeaderFor($creations[0]));
        $this->assertSame('shop.example.test', $this->stripeApi->requests[$creations[0]]['params']['domain_name']);
        $this->storefrontStripe('USD', 'US')
            ->assertJsonPath('data.paymentMethods.0.paymentOptions.applePay', false)
            ->assertJsonPath('data.paymentMethods.0.paymentOptions.googlePay', true);

        // Stripe verifies Apple Pay; a later refresh picks it up (read-only).
        $this->stripeApi->on('GET', '/v1/payment_method_domains', ['object' => 'list', 'data' => [$domain('active', 'active')], 'has_more' => false, 'url' => '/v1/payment_method_domains']);
        $this->dashboard()->postJson('/api/dashboard/stripe/connect/refresh-status', ['currency' => 'USD'], $headers)
            ->assertOk()->assertJsonPath('data.walletEligibility.applePay.eligible', true);
        $this->assertCount(1, array_filter($this->stripeApi->requests, fn ($r) => $r['method'] === 'POST' && $r['path'] === '/v1/payment_method_domains'));
        $this->storefrontStripe('USD', 'US')
            ->assertJsonPath('data.paymentMethods.0.paymentOptions.applePay', true)
            ->assertJsonPath('data.paymentMethods.0.paymentOptions.googlePay', true);

        // account.updated carries no domain data: the wallet check is kept.
        app(\App\Services\StripeCurrencyConnectionService::class)->recordAccountStatus(
            self::STORE_ID,
            'acct_usd_supplied',
            app(\App\Services\StripeAccountStatusService::class)->fromAccountObject(\Stripe\Account::constructFrom($account), null)
        );
        $this->storefrontStripe('USD', 'US')->assertJsonPath('data.paymentMethods.0.paymentOptions.applePay', true);
    }

    /**
     * No manual refresh: a storefront read with a missing or stale wallet
     * snapshot re-checks it (read-only, on the connected account) after the
     * response; the next read returns Stripe's verified answer. Checks are
     * throttled, stale results expire, and a failed lookup keeps the last
     * known result.
     */
    public function test_wallet_eligibility_refreshes_itself_without_a_manual_refresh_call(): void
    {
        $this->suppliedRecordsStore(true);
        $row = fn () => \App\Models\StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('USD')->firstOrFail();
        $connection = $row();
        $status = $connection->account_status;
        unset($status['wallets']);
        $connection->account_status = $status;
        $connection->save();

        $domains = fn (string $apple, string $google) => ['object' => 'list', 'has_more' => false, 'url' => '/v1/payment_method_domains', 'data' => [[
            'id' => 'pmd_shop', 'object' => 'payment_method_domain', 'domain_name' => 'shop.example.test', 'enabled' => true,
            'apple_pay' => ['status' => $apple], 'google_pay' => ['status' => $google],
            'livemode' => false, 'created' => 1,
        ]]];
        $lookups = fn () => array_values(array_filter(
            array_keys($this->stripeApi->requests),
            fn ($i) => $this->stripeApi->requests[$i]['path'] === '/v1/payment_method_domains'
        ));
        $this->stripeApi->on('GET', '/v1/payment_method_domains', $domains('inactive', 'active'));

        // Never checked: the latest known answer, then a background check.
        $this->storefrontStripe('USD', 'US')
            ->assertJsonPath('data.paymentMethods.0.paymentOptions.googlePay', false)
            ->assertJsonPath('data.paymentMethods.0.paymentOptionReasons.googlePay', 'wallet_eligibility_unverified');
        $this->assertCount(1, $lookups());
        $this->assertSame('GET', $this->stripeApi->requests[$lookups()[0]]['method']);
        $this->assertSame('acct_usd_supplied', $this->stripeApi->stripeAccountHeaderFor($lookups()[0]));
        $this->assertSame('acct_usd_supplied', $row()->account_status['wallets']['accountId']);

        // Verified by Stripe: Google Pay offered, Apple Pay still off with Stripe's reason.
        $this->storefrontStripe('USD', 'US')
            ->assertJsonPath('data.paymentMethods.0.paymentOptions.googlePay', true)
            ->assertJsonPath('data.paymentMethods.0.paymentOptionReasons.googlePay', null)
            ->assertJsonPath('data.paymentMethods.0.paymentOptions.applePay', false)
            ->assertJsonPath('data.paymentMethods.0.paymentOptionReasons.applePay', 'payment_method_domain_inactive');
        // Fresh snapshot: no further Stripe call, and never a domain registration.
        $this->storefrontStripe('USD', 'US');
        $this->assertCount(1, $lookups());
        $this->assertSame([], array_filter($this->stripeApi->requests, fn ($r) => $r['method'] !== 'GET'));

        // Stripe verifies Apple Pay later: picked up once the inactive result expires.
        $this->stripeApi->on('GET', '/v1/payment_method_domains', $domains('active', 'active'));
        $this->travel(\App\Services\StripeWalletEligibilityRefresher::INACTIVE_TTL_MINUTES + 1)->minutes();
        $this->storefrontStripe('USD', 'US');
        $this->storefrontStripe('USD', 'US')
            ->assertJsonPath('data.paymentMethods.0.paymentOptions.applePay', true)
            ->assertJsonPath('data.paymentMethods.0.paymentOptions.googlePay', true);
        $this->assertCount(2, $lookups());

        // A storefront domain change makes it stale at once; repeated reads
        // inside the throttle period ask Stripe only once.
        $this->travel(\App\Services\StripeWalletEligibilityRefresher::THROTTLE_SECONDS + 1)->seconds();
        DB::connection('central')->table('stores')->where('store_hash', self::STORE_HASH)->update(['base_url' => 'https://new-shop.example.test']);
        $this->stripeApi->on('GET', '/v1/payment_method_domains', ['object' => 'list', 'data' => [], 'has_more' => false, 'url' => '/v1/payment_method_domains']);
        $this->storefrontStripe('USD', 'US');
        $this->storefrontStripe('USD', 'US')
            ->assertJsonPath('data.paymentMethods.0.paymentOptions.googlePay', false)
            ->assertJsonPath('data.paymentMethods.0.paymentOptionReasons.googlePay', 'payment_method_domain_not_registered');
        $this->storefrontStripe('USD', 'US');
        $this->assertCount(3, $lookups());
        $this->assertSame('new-shop.example.test', $this->stripeApi->requests[$lookups()[2]]['params']['domain_name']);

        // Stripe unreachable on a later check: the last known result is kept.
        $this->verifiedWallets('USD');
        $wallets = $row()->account_status['wallets'];
        $wallets['verifiedAt'] = now()->subDay()->toIso8601String();
        $connection = $row();
        $connection->account_status = array_replace($connection->account_status, ['wallets' => $wallets]);
        $connection->save();
        $this->stripeApi->on('GET', '/v1/payment_method_domains', ['error' => ['type' => 'api_error', 'message' => 'Unavailable']], 500);
        $this->travel(\App\Services\StripeWalletEligibilityRefresher::THROTTLE_SECONDS + 1)->seconds();
        $this->storefrontStripe('USD', 'US')->assertJsonPath('data.paymentMethods.0.paymentOptions.googlePay', true);
        $this->assertSame($wallets, $row()->account_status['wallets']);
    }

    /**
     * A recorded result is only valid for the account, storefront domain and
     * Payment Method Configuration it was made for; each part (account,
     * domain, configuration) goes stale on its own; sandbox and live are
     * checked independently with their own keys.
     */
    public function test_wallet_snapshot_is_tied_to_its_account_configuration_and_environment(): void
    {
        $status = [
            'accountId' => 'acct_new', 'chargesEnabled' => true, 'cardPayments' => 'active', 'linkPayments' => 'active',
            'verifiedAt' => now()->toIso8601String(),
            'wallets' => [
                'accountId' => 'acct_old', 'domain' => 'shop.example.test', 'domainChecked' => true, 'domainId' => 'pmd_1', 'domainEnabled' => true,
                'applePay' => ['status' => 'active'], 'googlePay' => ['status' => 'active'], 'link' => ['status' => 'active'],
                'paymentMethodConfiguration' => null, 'verifiedAt' => now()->toIso8601String(),
            ],
        ];
        $service = \App\Services\StripeWalletEligibilityService::class;
        $refresher = \App\Services\StripeWalletEligibilityRefresher::class;
        $all = ['card' => true, 'applePay' => true, 'googlePay' => true, 'link' => true];

        // Checked on another account: unverified, and the domain re-checked.
        $this->assertSame(['available' => false, 'reason' => 'wallet_eligibility_unverified'],
            $service::availability('googlePay', true, false, $status, 'shop.example.test', null));
        $this->assertSame([$refresher::PART_DOMAIN], $refresher::staleParts($status, 'shop.example.test', null, $all));

        // Same account: verified and fresh.
        $status['wallets']['accountId'] = 'acct_new';
        $this->assertSame(['available' => true, 'reason' => null],
            $service::availability('googlePay', true, false, $status, 'shop.example.test', null));
        $this->assertSame([], $refresher::staleParts($status, 'shop.example.test', null, $all));
        // A Payment Method Configuration chosen since: only that part; another domain: only the domain.
        $this->assertSame([$refresher::PART_CONFIGURATION], $refresher::staleParts($status, 'shop.example.test', 'pmc_123', $all));
        $this->assertSame([$refresher::PART_DOMAIN], $refresher::staleParts($status, 'other.example.test', null, $all));
        // Card alone never needs the domain.
        $this->assertSame([], $refresher::staleParts($status, 'other.example.test', null, ['card' => true]));

        // Fully active results last longer than inactive ones, per part.
        $status['wallets']['verifiedAt'] = now()->subMinutes($refresher::INACTIVE_TTL_MINUTES + 1)->toIso8601String();
        $status['verifiedAt'] = $status['wallets']['verifiedAt'];
        $this->assertSame([], $refresher::staleParts($status, 'shop.example.test', null, $all));
        $status['wallets']['googlePay']['status'] = 'inactive';
        $this->assertSame([$refresher::PART_DOMAIN], $refresher::staleParts($status, 'shop.example.test', null, $all));
        // ... unless that wallet is switched off: then its status does not matter.
        $this->assertSame([], $refresher::staleParts($status, 'shop.example.test', null, ['card' => true, 'applePay' => true, 'link' => true]));
        $status['linkPayments'] = 'inactive';
        // Link off: an inactive Link capability does not shorten the account lifetime.
        $this->assertSame([], $refresher::staleParts($status, 'shop.example.test', null, ['card' => true, 'applePay' => true]));
        $this->assertContains($refresher::PART_ACCOUNT, $refresher::staleParts($status, 'shop.example.test', null, $all));
        // A missing account status is always checked; no storefront URL: no domain check.
        $this->assertSame([$refresher::PART_ACCOUNT], $refresher::staleParts(null, null, null, $all));

        // A result older than MAX_AGE_DAYS is never used, even when kept after failures.
        $status['wallets']['googlePay']['status'] = 'active';
        $status['wallets']['verifiedAt'] = now()->subDays($refresher::MAX_AGE_DAYS + 1)->toIso8601String();
        $this->assertSame(['available' => false, 'reason' => 'wallet_eligibility_unverified'],
            $service::availability('googlePay', true, false, $status, 'shop.example.test', null));

        // Environment isolation: the sandbox connection is never refreshed
        // as live (no record in that environment, no Stripe call).
        $this->suppliedRecordsStore(true);
        $this->assertNull(app($refresher)->refresh(self::STORE_ID, 'USD', 'acct_usd_supplied', 'live'));
        $this->assertSame([], $this->stripeApi->requests);
    }

    /**
     * Each storefront option has its own rules, and one option's result
     * never changes another's. Switched off in the settings always wins;
     * only Stripe's own verified answers withhold an option that is on.
     */
    public function test_each_payment_option_is_decided_by_its_own_rules(): void
    {
        $resolver = \App\Services\StripePaymentSettingsResolver::class;
        $service = \App\Services\StripeWalletEligibilityService::class;
        $domain = 'shop.example.test';
        $status = fn (array $wallets = [], array $account = []) => array_replace([
            'accountId' => 'acct_1', 'chargesEnabled' => true, 'cardPayments' => 'active', 'linkPayments' => 'active',
            'verifiedAt' => now()->toIso8601String(),
            'wallets' => array_replace([
                'accountId' => 'acct_1', 'domain' => $domain, 'domainChecked' => true, 'domainId' => 'pmd_1', 'domainEnabled' => true,
                'applePay' => ['status' => 'active'], 'googlePay' => ['status' => 'active'], 'link' => ['status' => 'active'],
                'paymentMethodConfiguration' => ['id' => 'pmc_1', 'card' => true, 'link' => true, 'applePay' => true, 'googlePay' => true, 'verifiedAt' => now()->toIso8601String()],
                'verifiedAt' => now()->toIso8601String(),
            ], $wallets),
        ], $account);
        $ok = ['available' => true, 'reason' => null];
        $off = fn (string $reason) => ['available' => false, 'reason' => $reason];
        $pmc = fn (array $values, ?string $error = null) => ['paymentMethodConfiguration' => array_filter(
            array_replace(['id' => 'pmc_1', 'card' => true, 'link' => true, 'applePay' => true, 'googlePay' => true, 'verifiedAt' => now()->toIso8601String(), 'error' => $error], $values),
            fn ($value) => $value !== null
        )];

        // Card: the switch; Stripe's configuration; never the domain.
        $this->assertSame($off('card_disabled_in_settings'), $resolver::cardAvailability(false, false, $status(), 'pmc_1'));
        $this->assertSame($ok, $resolver::cardAvailability(true, false, $status(), 'pmc_1'));
        $this->assertSame($off('disabled_in_payment_method_configuration'), $resolver::cardAvailability(true, false, $status($pmc(['card' => false])), 'pmc_1'));
        $this->assertSame($ok, $resolver::cardAvailability(true, false, $status(['domainId' => null, 'domainEnabled' => false]), null), 'Card needs no payment method domain.');
        // A configuration Stripe could not read, or another configuration, is no verdict on card.
        $this->assertSame($ok, $resolver::cardAvailability(true, false, $status($pmc(['card' => null], 'configuration_lookup_failed')), 'pmc_1'));
        $this->assertSame($ok, $resolver::cardAvailability(true, false, $status($pmc(['card' => false])), 'pmc_other'));

        // Link: both switches, the account capability, then Stripe's verified domain/configuration answers.
        $link = fn (array $s, bool $switch = true, bool $method = true, ?string $configurationId = 'pmc_1') => $resolver::linkAvailability($switch, $method, false, $s, $domain, $configurationId);
        $this->assertSame($off('stripe_link_disabled'), $link($status(), false));
        $this->assertSame($off('link_payment_method_disabled'), $link($status(), true, false));
        $this->assertSame($ok, $link($status()));
        $this->assertSame($off('link_capability_unverified'), $link($status([], ['linkPayments' => null])));
        $this->assertSame($off('link_capability_inactive'), $link($status([], ['linkPayments' => 'inactive'])));
        $this->assertSame($off('disabled_in_payment_method_configuration'), $link($status($pmc(['link' => false]))));
        $this->assertSame($off('payment_method_domain_inactive'), $link($status(['link' => ['status' => 'inactive']])));
        $this->assertSame($off('payment_method_domain_disabled'), $link($status(['domainEnabled' => false])));
        // Not registered, not yet checked, or too old to use: no verdict, Link stays on its capability.
        $this->assertSame($ok, $link($status(['domainId' => null, 'link' => ['status' => null]])));
        $this->assertSame($ok, $link($status(['domainChecked' => false, 'link' => ['status' => 'inactive']])));
        $this->assertSame($ok, $link($status(['verifiedAt' => now()->subDays(8)->toIso8601String(), 'link' => ['status' => 'inactive']]), true, true, null));

        // Apple Pay / Google Pay: independent of each other and of Link.
        $wallets = $status(['applePay' => ['status' => 'inactive'], 'link' => ['status' => 'inactive']]);
        $this->assertSame($off('payment_method_domain_inactive'), $service::availability('applePay', true, false, $wallets, $domain, 'pmc_1'));
        $this->assertSame($ok, $service::availability('googlePay', true, false, $wallets, $domain, 'pmc_1'));
        $this->assertSame($off('wallet_disabled_in_settings'), $service::availability('googlePay', false, false, $wallets, $domain, 'pmc_1'));
        $this->assertSame($off('disabled_in_payment_method_configuration'), $service::availability('googlePay', true, false, $status($pmc(['googlePay' => false])), $domain, 'pmc_1'));
        // A wallet is never offered on an unread configuration.
        $this->assertSame($off('wallet_eligibility_unverified'), $service::availability('googlePay', true, false, $status($pmc(['googlePay' => null], 'configuration_lookup_failed')), $domain, 'pmc_1'));
        // Card and Link are unaffected by the wallets' failures.
        $this->assertSame($ok, $resolver::cardAvailability(true, false, $wallets, 'pmc_1'));

        // Adaptive Pricing: the switch, automatic capture, a verified chargeable account.
        $this->assertSame($off('adaptive_pricing_disabled'), $resolver::adaptivePricingAvailability(false, 'authorize_capture', false, $status()));
        $this->assertSame($off('requires_authorize_capture'), $resolver::adaptivePricingAvailability(true, 'authorize_only', false, $status()));
        $this->assertSame($off('account_unverified'), $resolver::adaptivePricingAvailability(true, 'authorize_capture', false, null));
        $this->assertSame($off('charges_disabled'), $resolver::adaptivePricingAvailability(true, 'authorize_capture', false, $status([], ['chargesEnabled' => false])));
        $this->assertSame($ok, $resolver::adaptivePricingAvailability(true, 'authorize_capture', false, $status(['domainId' => null])), 'Adaptive Pricing needs no domain.');
    }

    /**
     * Every option of the storefront response is refreshed without a manual
     * call: the account capabilities (card, Link), the payment method domain
     * (Apple Pay, Google Pay, Link) and the configuration. A temporary
     * Stripe failure keeps the last verified result until it is too old to
     * use; the reasons stay per option.
     */
    public function test_every_storefront_option_refreshes_itself_and_survives_stripe_failures(): void
    {
        $this->suppliedRecordsStore(true);
        $row = fn () => \App\Models\StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('USD')->firstOrFail();
        $connection = $row();
        $connection->account_status = [
            'chargesEnabled' => true, 'cardPayments' => 'active', 'linkPayments' => 'inactive', 'country' => 'US',
            'supportedCurrencies' => ['USD'], 'verifiedAt' => now()->subDay()->toIso8601String(),
        ];
        $connection->save();

        $account = ['id' => 'acct_usd_supplied', 'object' => 'account', 'type' => 'standard', 'country' => 'US', 'default_currency' => 'usd',
            'charges_enabled' => true, 'payouts_enabled' => true, 'details_submitted' => true,
            'capabilities' => ['card_payments' => 'active', 'link_payments' => 'active'],
            'requirements' => ['currently_due' => [], 'past_due' => [], 'eventually_due' => [], 'pending_verification' => []]];
        $domains = ['object' => 'list', 'has_more' => false, 'url' => '/v1/payment_method_domains', 'data' => [[
            'id' => 'pmd_shop', 'object' => 'payment_method_domain', 'domain_name' => 'shop.example.test', 'enabled' => true,
            'apple_pay' => ['status' => 'inactive', 'status_details' => ['error_message' => 'Apple Pay verification failed']],
            'google_pay' => ['status' => 'active'], 'link' => ['status' => 'active'], 'livemode' => false, 'created' => 1,
        ]]];
        $this->stripeApi
            ->on('GET', '/v1/accounts/acct_usd_supplied', $account)
            ->on('GET', '/v1/country_specs/US', ['id' => 'US', 'object' => 'country_spec', 'supported_payment_currencies' => ['usd']])
            ->on('GET', '/v1/payment_method_domains', $domains);
        $options = function () {
            $method = $this->storefrontStripe('USD', 'US')->json('data.paymentMethods.0');

            return [$method['paymentOptions'], $method['paymentOptionReasons']];
        };

        // Before any check: card on (verified capability), Link off on its
        // inactive capability, wallets unverified - each with its own reason.
        [$on, $why] = $options();
        $this->assertSame([true, false, false, false], [$on['card'], $on['link'], $on['applePay'], $on['googlePay']]);
        $this->assertSame([null, 'link_capability_inactive', 'wallet_eligibility_unverified', 'wallet_eligibility_unverified'],
            [$why['card'], $why['link'], $why['applePay'], $why['googlePay']]);
        $this->assertSame([false, 'adaptive_pricing_disabled'], [$on['adaptivePricing'], $why['adaptivePricing']]);

        // The background check read the account and the domain (read-only).
        $this->assertSame('active', $row()->account_status['linkPayments']);
        $this->assertSame('active', $row()->account_status['wallets']['link']['status']);
        [$on, $why] = $options();
        $this->assertSame([true, true, false, true], [$on['card'], $on['link'], $on['applePay'], $on['googlePay']]);
        $this->assertSame([null, null, 'payment_method_domain_inactive', null], [$why['card'], $why['link'], $why['applePay'], $why['googlePay']]);
        $this->assertSame([], array_filter($this->stripeApi->requests, fn ($r) => $r['method'] !== 'GET'));

        // Stripe down when the results go stale: the last verified results are kept.
        $verified = $row()->account_status;
        $this->stripeApi
            ->on('GET', '/v1/accounts/acct_usd_supplied', ['error' => ['type' => 'api_error', 'message' => 'Unavailable']], 500)
            ->on('GET', '/v1/payment_method_domains', ['error' => ['type' => 'api_error', 'message' => 'Unavailable']], 500);
        $this->travel(\App\Services\StripeWalletEligibilityRefresher::ACTIVE_TTL_MINUTES + 1)->minutes();
        $requestsBefore = count($this->stripeApi->requests);
        $options();
        $this->assertGreaterThan($requestsBefore, count($this->stripeApi->requests), 'The stale results were checked again.');
        $kept = $row()->account_status;
        // The failed parts are recorded (so they are retried); nothing else changes.
        $this->assertSame(['account', 'domain'], array_keys($kept['refreshFailures']));
        unset($kept['refreshFailures']);
        $this->assertSame($verified, $kept);
        [$on, $why] = $options();
        $this->assertSame([true, true, false, true], [$on['card'], $on['link'], $on['applePay'], $on['googlePay']]);

        // Still failing beyond MAX_AGE_DAYS: the wallets are no longer
        // offered on that old result; card and Link keep their capabilities.
        $this->travel(\App\Services\StripeWalletEligibilityRefresher::MAX_AGE_DAYS)->days();
        [$on, $why] = $options();
        $this->assertSame([true, true, false, false], [$on['card'], $on['link'], $on['applePay'], $on['googlePay']]);
        $this->assertSame('wallet_eligibility_unverified', $why['googlePay']);

        // Stripe answers again: verified once more on the next read.
        $this->stripeApi->on('GET', '/v1/accounts/acct_usd_supplied', $account)->on('GET', '/v1/payment_method_domains', $domains);
        $this->travel(\App\Services\StripeWalletEligibilityRefresher::THROTTLE_SECONDS + 1)->seconds();
        $options();
        [$on] = $options();
        $this->assertSame([true, true, false, true], [$on['card'], $on['link'], $on['applePay'], $on['googlePay']]);
    }

    /**
     * account.updated is applied only to the connection of its own
     * environment: a standard account has the same ID in test and live mode.
     */
    public function test_account_status_is_recorded_only_for_its_own_environment(): void
    {
        $this->currencyConnection('USD', 'acct_shared', true, true, ['payment_methods' => ['card' => true]], false);
        // The live connection of the same account (tenant row only).
        \App\Models\StoreStripeCurrencyConnection::create([
            'store_id' => self::STORE_ID, 'currency' => 'EUR', 'stripe_account_id' => 'acct_shared',
            'connection_type' => 'standard', 'livemode' => true, 'is_connected' => true,
            'is_enabled' => true, 'is_configured' => true, 'configuration' => ['payment_methods' => ['card' => true]],
            'account_status' => $this->verifiedStatus('EUR'),
            'credentials' => ['stripe_user_id' => 'acct_shared', 'access_token' => 'test-token-live', 'livemode' => true],
        ]);
        $sandbox = ['chargesEnabled' => false, 'cardPayments' => 'inactive', 'verifiedAt' => now()->toIso8601String()];

        $this->assertSame(1, app(\App\Services\StripeCurrencyConnectionService::class)
            ->recordAccountStatus(self::STORE_ID, 'acct_shared', $sandbox, false));

        $status = fn (string $currency) => \App\Models\StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency($currency)->firstOrFail()->account_status;
        $this->assertFalse($status('USD')['chargesEnabled']);
        $this->assertTrue($status('EUR')['chargesEnabled'], 'The live connection is untouched by a test-mode event.');
    }

    /**
     * Both dashboard endpoints resolve Stripe the same way: same stored
     * configuration (test mode from the connection), same connection, same
     * storefront availability and reasons. Neither GET changes the saved
     * settings.
     */
    public function test_both_dashboard_stripe_endpoints_return_the_same_settings_and_availability(): void
    {
        $this->suppliedRecordsStore(true);
        // A stale stored test_mode flag: the live/test mode is the connection's.
        $method = StorePaymentMethod::forStore(self::STORE_ID)->where('method_code', 'stripe')->firstOrFail();
        $configuration = $method->configuration;
        $configuration['currencySettings']['USD']['test_mode'] = false;
        $method->configuration = $configuration;
        $method->save();
        $row = \App\Models\StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('USD')->firstOrFail();
        $rowConfiguration = $row->configuration;
        $rowConfiguration['test_mode'] = false;
        $row->configuration = $rowConfiguration;
        $row->save();
        // Apple Pay not yet verified on the domain.
        $status = $row->account_status;
        $status['wallets']['applePay'] = ['status' => 'inactive', 'error' => null];
        $row->account_status = $status;
        $row->save();
        $storedBefore = [
            StorePaymentMethod::forStore(self::STORE_ID)->where('method_code', 'stripe')->value('configuration'),
            \App\Models\StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('USD')->value('configuration'),
        ];

        $headers = ['X-Store-Hash' => self::STORE_HASH];
        $configurationEndpoint = $this->dashboard()->getJson('/api/dashboard/payment-settings/stripe/configuration?currency=USD', $headers)
            ->assertOk()->json('data');
        $listing = collect($this->dashboard()->getJson('/api/dashboard/payment-settings?currency=USD', $headers)
            ->assertOk()->json('data.online'))->firstWhere('methodCode', 'stripe');

        $this->assertNotNull($listing);
        $this->assertSame($configurationEndpoint['configuration'], $listing['configuration']);
        $this->assertTrue($listing['configuration']['testMode']);
        $this->assertTrue($listing['configuration']['paymentMethods']['applePay']);
        $this->assertSame($configurationEndpoint['storefrontAvailability'], $listing['storefrontAvailability']);
        $this->assertFalse($listing['storefrontAvailability']['paymentOptions']['applePay']);
        $this->assertSame('payment_method_domain_inactive', $listing['storefrontAvailability']['paymentOptionReasons']['applePay']);
        $this->assertTrue($listing['storefrontAvailability']['paymentOptions']['googlePay']);
        foreach (['connected', 'accountId', 'livemode', 'connectionType', 'error'] as $key) {
            $this->assertSame($configurationEndpoint['connection'][$key], $listing['connection'][$key], $key);
        }
        $this->assertSame($configurationEndpoint['isEnabled'], $listing['isEnabled']);
        $this->assertSame($configurationEndpoint['isConfigured'], $listing['isConfigured']);
        // Availability is reported, never written into the saved settings.
        $this->assertSame($storedBefore, [
            StorePaymentMethod::forStore(self::STORE_ID)->where('method_code', 'stripe')->value('configuration'),
            \App\Models\StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('USD')->value('configuration'),
        ]);
    }

    // ------------------------------------------------------------ wallet providers per currency

    /** Full Stripe checks the refresher was asked for: [storeId, currency, accountId, environment, onlyIfStale]. */
    private array $eligibilityRefreshes = [];

    /**
     * Stripe for PKR (charged in PKR) on its own connected account with
     * verified wallets, next to the fixture's USD account. USD stays the
     * store's default currency. Stripe is never called: the refresher's
     * check is recorded instead, unless $realRefresher.
     */
    private function pkrStripeStore(bool $realRefresher = false): void
    {
        $this->suppliedRecordsStore(true);
        DB::connection('tenant')->table('currencies')->where('code', 'PKR')->update(['is_transactional' => true]);
        $pkrStripe = [
            'transaction_type' => 'authorize_capture',
            'payment_methods' => ['card' => true, 'link' => false, 'apple_pay' => true, 'google_pay' => true],
        ];
        $method = StorePaymentMethod::forStore(self::STORE_ID)->where('method_code', 'stripe')->firstOrFail();
        $configuration = $method->configuration;
        $configuration['currencySettings']['PKR'] = ['isEnabled' => true, 'isConfigured' => true] + $pkrStripe;
        $method->configuration = $configuration;
        $method->save();
        $this->currencyConnection('PKR', 'acct_pkr_supplied', true, true, $pkrStripe);
        $this->verifiedWallets('PKR');

        if (!$realRefresher) {
            $this->eligibilityRefreshes = [];
            $refresher = Mockery::mock(\App\Services\StripeWalletEligibilityRefresher::class)->makePartial();
            $refresher->shouldReceive('refresh')->andReturnUsing(
                function (int $storeId, string $currency, string $accountId, string $environment, bool $onlyIfStale = false) {
                    $this->eligibilityRefreshes[] = [$storeId, $currency, $accountId, $environment, $onlyIfStale];

                    return null;
                }
            );
            $this->app->instance(\App\Services\StripeWalletEligibilityRefresher::class, $refresher);
        }
    }

    private function walletProviders(string $wallet, ?string $currency): array
    {
        $query = $currency !== null ? '?currency=' . $currency : '';
        $response = $this->dashboard()
            ->getJson('/api/dashboard/payment-settings/' . $wallet . '/providers' . $query, ['X-Store-Hash' => self::STORE_HASH])
            ->assertOk()
            ->assertJsonPath('status', true);

        return collect($response->json('data'))->keyBy('providerCode')->all();
    }

    private function walletState(string $wallet, string $currency): array
    {
        $stripe = $this->walletProviders($wallet, $currency)['stripe'];

        return [$stripe['isEnabled'], $stripe['isAvailable'], $stripe['unavailableReason']];
    }

    private function stripeResolved(string $currency): array
    {
        return $this->dashboard()
            ->getJson('/api/dashboard/payment-settings/stripe/configuration?currency=' . $currency, ['X-Store-Hash' => self::STORE_HASH])
            ->assertOk()
            ->json('data.resolvedSettings');
    }

    private function putStripeWallets(string $currency, array $paymentMethods)
    {
        return $this->dashboard()->putJson('/api/dashboard/payment-settings/stripe/configuration', [
            'currency' => $currency, 'configuration' => ['paymentMethods' => $paymentMethods],
        ], ['X-Store-Hash' => self::STORE_HASH])->assertOk();
    }

    private function switchWalletProvider(string $action, string $wallet, string $provider, ?string $currency)
    {
        $query = $currency !== null ? '?currency=' . $currency : '';

        return $this->dashboard()->patchJson(
            '/api/dashboard/payment-settings/' . $wallet . '/providers/' . $provider . '/' . $action . $query,
            [],
            ['X-Store-Hash' => self::STORE_HASH]
        );
    }

    private function storefrontWallet(string $currency, string $option): array
    {
        $response = $this->storefrontStripe($currency, 'US')->assertJsonPath('data.paymentMethods.0.methodCode', 'stripe');

        return [
            $response->json('data.paymentMethods.0.paymentOptions.' . $option),
            $response->json('data.paymentMethods.0.paymentOptionReasons.' . $option),
        ];
    }

    private function storedWalletSwitch(string $currency, string $walletCode): ?bool
    {
        $method = StorePaymentMethod::forStore(self::STORE_ID)->where('method_code', 'stripe')->firstOrFail();
        $value = $method->configuration['currencySettings'][$currency]['payment_methods'][$walletCode] ?? null;

        return $value === null ? null : (bool) $value;
    }

    /**
     * Each currency's providers report exactly that currency's Stripe
     * configuration (resolvedSettings: the saved preference and the
     * effective result), never the default currency's account.
     */
    public function test_wallet_providers_follow_each_currencys_stripe_configuration(): void
    {
        $this->pkrStripeStore();
        // USD (the default currency): Apple Pay not verified on the domain.
        $this->verifiedWallets('USD', 'inactive');

        foreach (['google_pay' => 'googlePay', 'apple_pay' => 'applePay'] as $wallet => $key) {
            foreach (['PKR', 'USD', 'EUR'] as $currency) {
                $resolved = $this->stripeResolved($currency);
                $stripe = $this->walletProviders($wallet, $currency)['stripe'];
                $active = (bool) ($resolved['active'] ?? false);
                $expectedAvailable = (bool) ($resolved['effective'][$key] ?? false);

                $this->assertSame($currency, $stripe['currency'], "$wallet $currency");
                $this->assertSame($expectedAvailable, $stripe['isAvailable'], "$wallet $currency");
                $this->assertSame($expectedAvailable, $stripe['storefrontAvailable'], "$wallet $currency");
                $this->assertSame(
                    $expectedAvailable ? null : ($active ? $resolved['effective'][$key . 'UnavailableReason'] : $resolved['reason']),
                    $stripe['unavailableReason'],
                    "$wallet $currency"
                );
                if ($active) {
                    $this->assertSame($resolved['settings']['paymentMethods'][$key], $stripe['isEnabled'], "$wallet $currency");
                }
            }
        }

        // PKR: its own verified account; both wallets on and available.
        $this->assertSame([true, true, null], $this->walletState('apple_pay', 'PKR'));
        $this->assertTrue($this->walletProviders('apple_pay', 'PKR')['stripe']['isConnected']);
        // USD: Apple Pay on but blocked by its own account's domain check.
        $this->assertSame([true, false, 'payment_method_domain_inactive'], $this->walletState('apple_pay', 'USD'));
        $this->assertFalse($this->walletProviders('apple_pay', 'USD')['stripe']['isEligible']);
        $this->assertSame([true, true, null], $this->walletState('google_pay', 'USD'));
        // EUR: no Stripe connection for EUR, never USD's or PKR's.
        $eur = $this->walletProviders('google_pay', 'EUR')['stripe'];
        $this->assertSame([false, false, 'stripe_currency_connection_missing'], [$eur['isConnected'], $eur['isAvailable'], $eur['unavailableReason']]);
        // No currency: the store's default currency (USD).
        $this->assertSame('USD', $this->walletProviders('apple_pay', null)['stripe']['currency']);
        $this->assertSame([true, false, 'payment_method_domain_inactive'], [
            $this->walletProviders('apple_pay', null)['stripe']['isEnabled'],
            $this->walletProviders('apple_pay', null)['stripe']['isAvailable'],
            $this->walletProviders('apple_pay', null)['stripe']['unavailableReason'],
        ]);

        // The storefront agrees for each currency.
        $this->assertSame([true, null], $this->storefrontWallet('PKR', 'applePay'));
        $this->assertSame([false, 'payment_method_domain_inactive'], $this->storefrontWallet('USD', 'applePay'));
    }

    /**
     * Google Pay's preference is the currency's Stripe setting
     * paymentMethods.googlePay (PUT stripe/configuration): the providers,
     * the Stripe configuration and the storefront follow it at once, per
     * currency.
     */
    public function test_google_pay_follows_the_stripe_configuration_of_each_currency(): void
    {
        $this->pkrStripeStore();

        // Off for PKR: disabled though eligible; USD unchanged.
        $this->putStripeWallets('PKR', ['googlePay' => false]);
        $this->assertSame([false, true, null], $this->walletState('google_pay', 'PKR'));
        $this->assertFalse($this->walletProviders('google_pay', 'PKR')['stripe']['storefrontAvailable'], 'Checkout does not offer it.');
        $this->assertTrue($this->walletProviders('google_pay', 'PKR')['stripe']['isEligible']);
        $this->assertSame([false, 'wallet_disabled_in_settings'], $this->storefrontWallet('PKR', 'googlePay'));
        $this->assertSame([true, true, null], $this->walletState('google_pay', 'USD'));
        $this->assertSame([true, null], $this->storefrontWallet('USD', 'googlePay'));

        // On for PKR: reflected immediately everywhere.
        $this->putStripeWallets('PKR', ['googlePay' => true]);
        $this->assertSame([true, true, null], $this->walletState('google_pay', 'PKR'));
        $this->assertTrue($this->stripeResolved('PKR')['effective']['googlePay']);
        $this->assertSame([true, null], $this->storefrontWallet('PKR', 'googlePay'));
        // Apple Pay and the other PKR settings were not touched.
        $this->assertTrue($this->storedWalletSwitch('PKR', 'apple_pay'));
        $this->assertSame('authorize_capture', $this->stripeResolved('PKR')['settings']['transactionType']);

        // Stripe eligibility fails for PKR: enabled, but unavailable with its reason.
        $this->verifiedWallets('PKR', 'active', 'inactive');
        $this->assertSame([true, false, 'payment_method_domain_inactive'], $this->walletState('google_pay', 'PKR'));
        $this->assertSame([false, 'payment_method_domain_inactive'], $this->storefrontWallet('PKR', 'googlePay'));
        $this->assertSame([true, true, null], $this->walletState('google_pay', 'USD'));

        // The provider endpoints save the same setting (no second switch).
        $this->verifiedWallets('PKR');
        $this->switchWalletProvider('disable', 'google_pay', 'stripe', 'PKR')->assertOk()
            ->assertJsonPath('data.currency', 'PKR')->assertJsonPath('data.isEnabled', false);
        $this->assertFalse($this->storedWalletSwitch('PKR', 'google_pay'));
        $this->assertFalse($this->stripeResolved('PKR')['settings']['paymentMethods']['googlePay']);
        $this->assertSame([true, true, null], $this->walletState('google_pay', 'USD'));
    }

    /**
     * Apple Pay: the provider endpoints save the currency's own preference
     * (its Stripe setting paymentMethods.applePay); the Stripe
     * configuration and the storefront reflect it; other currencies are
     * unchanged; a store-wide provider record never overrides it.
     */
    public function test_apple_pay_preference_is_saved_per_currency_by_its_provider_endpoints(): void
    {
        $this->pkrStripeStore();

        // Off for PKR only.
        $this->switchWalletProvider('disable', 'apple_pay', 'stripe', 'PKR')->assertOk()
            ->assertJsonPath('data.methodCode', 'apple_pay')->assertJsonPath('data.currency', 'PKR')
            ->assertJsonPath('data.isEnabled', false)->assertJsonPath('data.isAvailable', true)
            ->assertJsonPath('data.unavailableReason', null)->assertJsonPath('data.storefrontAvailable', false);
        $this->assertFalse($this->stripeResolved('PKR')['effective']['applePay']);
        $this->assertSame([false, 'wallet_disabled_in_settings'], $this->storefrontWallet('PKR', 'applePay'));
        $this->assertSame([true, true, null], $this->walletState('apple_pay', 'USD'));
        $this->assertSame([true, null], $this->storefrontWallet('USD', 'applePay'));

        // On again for PKR: provider listing, Stripe configuration and storefront agree.
        $this->switchWalletProvider('enable', 'apple_pay', 'stripe', 'PKR')->assertOk()
            ->assertJsonPath('data.currency', 'PKR')->assertJsonPath('data.isEnabled', true)
            ->assertJsonPath('data.isAvailable', true)->assertJsonPath('data.unavailableReason', null)
            ->assertJsonPath('data.isConnected', true)->assertJsonPath('data.storefrontAvailable', true);
        $resolved = $this->stripeResolved('PKR');
        $this->assertSame([true, true, null], [$resolved['settings']['paymentMethods']['applePay'], $resolved['effective']['applePay'], $resolved['effective']['applePayUnavailableReason']]);
        $this->assertSame([true, true, null], $this->walletState('apple_pay', 'PKR'));
        $this->assertSame([true, null], $this->storefrontWallet('PKR', 'applePay'));

        // Off for USD does not touch PKR.
        $this->switchWalletProvider('disable', 'apple_pay', 'stripe', 'USD')->assertOk();
        $this->assertSame([false, true, null], $this->walletState('apple_pay', 'USD'));
        $this->assertSame([true, true, null], $this->walletState('apple_pay', 'PKR'));
        $this->assertSame([false, true], [$this->storedWalletSwitch('USD', 'apple_pay'), $this->storedWalletSwitch('PKR', 'apple_pay')]);
        // Google Pay and the other settings of each currency are kept.
        $this->assertSame([true, true], [$this->storedWalletSwitch('USD', 'google_pay'), $this->storedWalletSwitch('PKR', 'google_pay')]);
        $this->assertTrue($this->stripeResolved('USD')['settings']['paymentMethods']['card']);

        // A store-wide provider record switched off does not override PKR's preference.
        StorePaymentMethodProvider::forStore(self::STORE_ID)->where('method_code', 'apple_pay')->update(['is_enabled' => false]);
        $this->assertSame([true, true, null], $this->walletState('apple_pay', 'PKR'));
        $this->assertSame([true, null], $this->storefrontWallet('PKR', 'applePay'));

        // Without a currency: the default currency (USD).
        $this->switchWalletProvider('enable', 'apple_pay', 'stripe', null)->assertOk()->assertJsonPath('data.currency', 'USD');
        $this->assertTrue($this->storedWalletSwitch('USD', 'apple_pay'));
    }

    /**
     * Enabling is allowed only when that currency's account and domain pass
     * Stripe's wallet eligibility; a preference enabled while ineligible
     * stays unavailable with the reason.
     */
    public function test_wallet_enable_follows_the_eligibility_of_the_requested_currency(): void
    {
        $this->pkrStripeStore();
        $this->switchWalletProvider('disable', 'apple_pay', 'stripe', 'USD')->assertOk();
        $this->verifiedWallets('USD', 'inactive');

        // USD's own failing check blocks enabling for USD; nothing is saved.
        $this->switchWalletProvider('enable', 'apple_pay', 'stripe', 'USD')->assertStatus(422)
            ->assertJsonPath('message', 'This provider has not passed the required wallet eligibility checks for USD (payment_method_domain_inactive).');
        $this->assertFalse($this->storedWalletSwitch('USD', 'apple_pay'));
        // PKR's verified account is eligible: enabling is allowed although USD is not.
        $this->switchWalletProvider('disable', 'apple_pay', 'stripe', 'PKR')->assertOk();
        $this->switchWalletProvider('enable', 'apple_pay', 'stripe', 'PKR')->assertOk()->assertJsonPath('data.isAvailable', true);

        // Enabled while ineligible (Stripe configuration): enabled, unavailable, with the reason.
        $this->putStripeWallets('USD', ['applePay' => true]);
        $this->assertSame([true, false, 'payment_method_domain_inactive'], $this->walletState('apple_pay', 'USD'));
        $this->assertSame([false, 'payment_method_domain_inactive'], $this->storefrontWallet('USD', 'applePay'));

        // No Stripe connection for EUR.
        $this->switchWalletProvider('enable', 'apple_pay', 'stripe', 'EUR')->assertStatus(422)
            ->assertJsonPath('message', 'Connect this provider before enabling it.');
        // Not a store currency, or not a currency code.
        $this->switchWalletProvider('enable', 'apple_pay', 'stripe', 'JPY')->assertStatus(422)
            ->assertJsonPath('message', "The currency JPY is not one of the store's currencies.");
        $this->switchWalletProvider('disable', 'apple_pay', 'stripe', 'JPY')->assertStatus(422);
        $this->switchWalletProvider('enable', 'apple_pay', 'stripe', 'PK1')->assertStatus(422);
        $this->dashboard()->getJson('/api/dashboard/payment-settings/apple_pay/providers?currency=TOOLONG', ['X-Store-Hash' => self::STORE_HASH])
            ->assertStatus(422);
    }

    /**
     * The provider listing, enable and disable check the requested
     * currency's own connection with Stripe before deciding, once per
     * request; the Stripe configuration endpoints keep their full check.
     */
    public function test_wallet_provider_endpoints_refresh_the_requested_currencys_connection_once(): void
    {
        $this->pkrStripeStore();
        $full = fn () => array_values(array_filter($this->eligibilityRefreshes, fn ($refresh) => $refresh[4] === false));
        $run = function (callable $request) use ($full) {
            $this->eligibilityRefreshes = [];
            $request();

            return $full();
        };

        $this->assertSame([[self::STORE_ID, 'PKR', 'acct_pkr_supplied', 'sandbox', false]],
            $run(fn () => $this->walletProviders('google_pay', 'PKR')));
        $this->assertSame([[self::STORE_ID, 'USD', 'acct_usd_supplied', 'sandbox', false]],
            $run(fn () => $this->walletProviders('apple_pay', 'USD')));
        // Enable and disable: one check, before deciding; the save adds none.
        $this->assertSame([[self::STORE_ID, 'PKR', 'acct_pkr_supplied', 'sandbox', false]],
            $run(fn () => $this->switchWalletProvider('enable', 'apple_pay', 'stripe', 'PKR')->assertOk()));
        $this->assertSame([[self::STORE_ID, 'USD', 'acct_usd_supplied', 'sandbox', false]],
            $run(fn () => $this->switchWalletProvider('disable', 'apple_pay', 'stripe', 'USD')->assertOk()));
        // No connection for EUR: nothing to check.
        $this->assertSame([], $run(fn () => $this->walletProviders('apple_pay', 'EUR')));
        // GET and PUT stripe/configuration: a full check of that currency's connection.
        $this->assertSame([[self::STORE_ID, 'PKR', 'acct_pkr_supplied', 'sandbox', false]],
            $run(fn () => $this->stripeResolved('PKR')));
        $this->assertSame([[self::STORE_ID, 'PKR', 'acct_pkr_supplied', 'sandbox', false]],
            $run(fn () => $this->putStripeWallets('PKR', ['googlePay' => true])));
    }

    /**
     * The check records Stripe's account and domain status only: the
     * merchant's preferences are never changed, and a Stripe failure keeps
     * the last verified result and every setting.
     */
    public function test_wallet_refresh_never_changes_preferences_and_survives_stripe_failures(): void
    {
        $this->pkrStripeStore(true);
        $connection = fn () => \App\Models\StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('PKR')->firstOrFail();
        $accountPart = collect($connection()->account_status)->except(['wallets', 'refreshFailures'])->all();
        $settingsBefore = [$connection()->configuration, StorePaymentMethod::forStore(self::STORE_ID)->where('method_code', 'stripe')->value('configuration')];

        // Stripe now reports Apple Pay inactive on the domain.
        $this->partialMock(\App\Services\StripeAccountStatusService::class, fn ($mock) => $mock->shouldReceive('fetch')
            ->with('acct_pkr_supplied', 'sandbox', Mockery::any())->andReturn($accountPart));
        $eligibility = Mockery::mock(\App\Services\StripeWalletEligibilityService::class)->makePartial();
        $eligibility->shouldReceive('fetch')->andReturn([
            'domain' => 'shop.example.test', 'domainChecked' => true, 'domainId' => 'pmd_test_1', 'domainEnabled' => true,
            'applePay' => ['status' => 'inactive', 'error' => 'Domain not verified'],
            'googlePay' => ['status' => 'active', 'error' => null],
            'accountId' => 'acct_pkr_supplied', 'verifiedAt' => now()->toIso8601String(),
        ]);
        $this->app->instance(\App\Services\StripeWalletEligibilityService::class, $eligibility);

        // The listing uses the fresh result; the preference stays on.
        $this->assertSame([true, false, 'payment_method_domain_inactive'], $this->walletState('apple_pay', 'PKR'));
        $this->assertSame('inactive', $connection()->account_status['wallets']['applePay']['status']);
        $this->assertSame($settingsBefore, [$connection()->configuration, StorePaymentMethod::forStore(self::STORE_ID)->where('method_code', 'stripe')->value('configuration')]);

        // Stripe cannot be read: the last verified result and every setting are kept.
        $this->verifiedWallets('PKR');
        $this->partialMock(\App\Services\StripeAccountStatusService::class, fn ($mock) => $mock->shouldReceive('fetch')
            ->andThrow(new \RuntimeException('Stripe is unavailable')));
        $eligibility = Mockery::mock(\App\Services\StripeWalletEligibilityService::class)->makePartial();
        $eligibility->shouldReceive('fetch')->andReturn(['domainError' => 'Stripe is unavailable']);
        $this->app->instance(\App\Services\StripeWalletEligibilityService::class, $eligibility);

        $this->assertSame([true, true, null], $this->walletState('google_pay', 'PKR'));
        $this->switchWalletProvider('enable', 'apple_pay', 'stripe', 'PKR')->assertOk()->assertJsonPath('data.isAvailable', true);
        $this->assertSame('active', $connection()->account_status['wallets']['applePay']['status']);
        $this->assertSame($settingsBefore[0], $connection()->configuration);
    }

    /** The wallet entries of GET /payment-settings?currency=..., keyed by method code. */
    private function settingsWallets(string $currency): array
    {
        $data = $this->dashboard()
            ->getJson('/api/dashboard/payment-settings?currency=' . $currency, ['X-Store-Hash' => self::STORE_HASH])
            ->assertOk()
            ->json('data');

        return collect($data['wallet'] ?? [])->keyBy('methodCode')->all();
    }

    private function settingsWalletState(string $currency, string $wallet): array
    {
        $entry = $this->settingsWallets($currency)[$wallet];

        return array_intersect_key($entry, array_flip([
            'isEnabled', 'isConfigured', 'hasCredentials', 'isConnected', 'isAvailable', 'unavailableReason',
        ]));
    }

    /**
     * GET /payment-settings: Apple Pay and Google Pay are reported from the
     * requested currency's Stripe account and settings (no wallet
     * credentials or configuration of their own), and agree with the
     * providers listing and GET stripe/configuration.
     */
    public function test_payment_settings_wallets_come_from_the_currencys_stripe_resolution(): void
    {
        $this->pkrStripeStore();
        // Wallet rows as seeded: never enabled, configured or given credentials.
        DB::connection('tenant')->table('store_payment_methods')->insert(array_map(fn ($code) => [
            'store_id' => self::STORE_ID, 'method_code' => $code, 'category' => 'wallet',
            'display_name' => $code === 'apple_pay' ? 'Apple Pay' : 'Google Pay',
            'is_enabled' => false, 'is_configured' => false, 'available_currencies' => json_encode(['*']),
            'created_at' => now(), 'updated_at' => now(),
        ], ['apple_pay', 'google_pay']));
        $ready = ['isEnabled' => true, 'isConfigured' => true, 'hasCredentials' => true, 'isConnected' => true, 'isAvailable' => true, 'unavailableReason' => null];

        // Connected + enabled + eligible, both wallets.
        foreach (['google_pay', 'apple_pay'] as $wallet) {
            $this->assertSame($ready, $this->settingsWalletState('PKR', $wallet), $wallet);
        }
        $entry = $this->settingsWallets('PKR')['google_pay'];
        $this->assertSame(['google_pay', 'wallet', 'Google Pay', 'PKR'], [$entry['methodCode'], $entry['category'], $entry['displayName'], $entry['currency']]);

        // Disabled (Google Pay through Stripe configuration, Apple Pay through
        // its provider endpoint): configured and eligible, but not available.
        $this->putStripeWallets('PKR', ['googlePay' => false]);
        $this->switchWalletProvider('disable', 'apple_pay', 'stripe', 'PKR')->assertOk();
        foreach (['google_pay', 'apple_pay'] as $wallet) {
            $this->assertEquals(['isEnabled' => false] + $ready,
                $this->settingsWalletState('PKR', $wallet), $wallet);
            $this->assertTrue($this->settingsWallets('PKR')[$wallet]['isEligible']);
            // USD keeps its own settings.
            $this->assertSame($ready, $this->settingsWalletState('USD', $wallet), $wallet);
        }

        // Enabled but ineligible: configured and connected, unavailable with Stripe's reason.
        $this->putStripeWallets('PKR', ['googlePay' => true, 'applePay' => true]);
        $this->verifiedWallets('PKR', 'inactive', 'inactive');
        foreach (['google_pay', 'apple_pay'] as $wallet) {
            $this->assertEquals(['isAvailable' => false, 'unavailableReason' => 'payment_method_domain_inactive'] + $ready,
                $this->settingsWalletState('PKR', $wallet), $wallet);
        }
        $this->verifiedWallets('PKR');

        // Disconnected for the requested currency (EUR).
        foreach (['google_pay', 'apple_pay'] as $wallet) {
            $this->assertSame([false, false, false, false, 'stripe_currency_connection_missing'], array_values(array_intersect_key(
                $this->settingsWalletState('EUR', $wallet),
                array_flip(['isConfigured', 'hasCredentials', 'isConnected', 'isAvailable', 'unavailableReason'])
            )), $wallet);
        }

        // Agrees with the providers listing and GET stripe/configuration, per currency.
        foreach (['PKR', 'USD', 'EUR'] as $currency) {
            $resolved = $this->stripeResolved($currency);
            foreach (['google_pay' => 'googlePay', 'apple_pay' => 'applePay'] as $wallet => $key) {
                $entry = $this->settingsWallets($currency)[$wallet];
                $provider = $this->walletProviders($wallet, $currency)['stripe'];
                foreach (['isEnabled', 'isAvailable', 'isConnected', 'unavailableReason'] as $field) {
                    $this->assertSame($provider[$field], $entry[$field], "$wallet $currency $field");
                }
                $this->assertSame((bool) ($resolved['effective'][$key] ?? false), $entry['isAvailable'], "$wallet $currency");
            }
        }
    }

    /** Other methods' entries are unchanged, and PayPal stays absent. */
    public function test_payment_settings_other_methods_are_unchanged_and_paypal_absent(): void
    {
        $this->pkrStripeStore();
        DB::connection('tenant')->table('store_payment_methods')->insert([
            'store_id' => self::STORE_ID, 'method_code' => 'paypal', 'category' => 'online', 'display_name' => 'PayPal',
            'is_enabled' => true, 'is_configured' => true, 'available_currencies' => json_encode(['*']),
            'configuration' => json_encode(['client_id' => 'merchant-id']), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $data = $this->dashboard()->getJson('/api/dashboard/payment-settings?currency=USD', ['X-Store-Hash' => self::STORE_HASH])
            ->assertOk()->json('data');
        $entries = collect($data)->flatten(1)->keyBy('methodCode');

        $this->assertFalse($entries->has('paypal'));
        // Stripe and the offline methods keep exactly their own fields.
        foreach (['stripe', 'cash_on_delivery'] as $code) {
            $this->assertArrayNotHasKey('isEligible', $entries[$code], $code);
            $this->assertArrayNotHasKey('unavailableReason', $entries[$code], $code);
        }
        $cod = StorePaymentMethod::forStore(self::STORE_ID)->where('method_code', 'cash_on_delivery')->firstOrFail();
        $effective = app(\App\Services\PaymentSettingsService::class)->getEffectiveSettings($cod, 'USD');
        $this->assertSame([$effective['isEnabled'], $effective['isConfigured'], !empty($cod->credentials)],
            [$entries['cash_on_delivery']['isEnabled'], $entries['cash_on_delivery']['isConfigured'], $entries['cash_on_delivery']['hasCredentials']]);
        $this->assertTrue($entries['stripe']['isEnabled']);
        $this->assertTrue($entries['stripe']['hasCredentials']);
    }

    /** PayPal is excluded: not a wallet provider, and it cannot be enabled. */
    private function genericWallet(string $action, string $wallet, ?string $currency)
    {
        return $this->dashboard()->patchJson(
            '/api/dashboard/payment-settings/' . $wallet . '/' . $action,
            $currency !== null ? ['currency' => $currency] : [],
            ['X-Store-Hash' => self::STORE_HASH]
        );
    }

    private function walletRowsAsSeeded(): void
    {
        DB::connection('tenant')->table('store_payment_methods')->insert(array_map(fn ($code) => [
            'store_id' => self::STORE_ID, 'method_code' => $code, 'category' => 'wallet',
            'display_name' => $code === 'apple_pay' ? 'Apple Pay' : 'Google Pay',
            'is_enabled' => false, 'is_configured' => false, 'available_currencies' => json_encode(['*']),
            'created_at' => now(), 'updated_at' => now(),
        ], ['apple_pay', 'google_pay']));
    }

    /**
     * PATCH /payment-settings/{apple_pay|google_pay}/enable|disable save the
     * currency's Stripe setting (as the provider endpoints and PUT
     * stripe/configuration) and answer with the saved state; every related
     * API agrees, other currencies and stores are unchanged.
     */
    public function test_generic_wallet_enable_and_disable_save_the_currencys_stripe_setting(): void
    {
        $this->pkrStripeStore();
        $this->walletRowsAsSeeded();
        // Another store's Stripe settings with both wallets on for PKR.
        $otherStore = $this->method('stripe', true, true, ['currencySettings' => ['PKR' => [
            'isEnabled' => true, 'isConfigured' => true, 'payment_methods' => ['apple_pay' => true, 'google_pay' => true],
        ]]], [], null, ['*'], 20);
        $ready = ['isEnabled' => true, 'isConfigured' => true, 'hasCredentials' => true, 'isConnected' => true, 'isAvailable' => true, 'unavailableReason' => null];
        // Disabled by the merchant, still available at Stripe.
        $disabled = ['isEnabled' => false] + $ready;
        $state = fn (array $data) => array_intersect_key($data, $ready);

        foreach (['google_pay' => 'googlePay', 'apple_pay' => 'applePay'] as $wallet => $key) {
            // Disable PKR: the response is the saved state.
            $response = $this->genericWallet('disable', $wallet, 'PKR')->assertOk()
                ->assertJsonPath('status', true)
                ->assertJsonPath('message', 'Payment method disabled successfully.')
                ->assertJsonPath('data.methodCode', $wallet)
                ->assertJsonPath('data.currency', 'PKR')
                ->assertJsonPath('data.isEligible', true);
            $this->assertEquals($disabled, $state($response->json('data')), $wallet);
            $this->assertFalse($this->storedWalletSwitch('PKR', $wallet));

            // Fresh reads agree: listing, providers, Stripe configuration, storefront.
            $this->assertEquals($disabled, $this->settingsWalletState('PKR', $wallet), $wallet);
            $this->assertSame([false, true, null], $this->walletState($wallet, 'PKR'));
            $this->assertTrue($this->walletProviders($wallet, 'PKR')['stripe']['isConnected'], 'Stripe stays connected.');
            $this->assertFalse($this->stripeResolved('PKR')['settings']['paymentMethods'][$key]);
            $this->assertSame([false, 'wallet_disabled_in_settings'], $this->storefrontWallet('PKR', $key));
            // USD unchanged.
            $this->assertSame([true, true, null], $this->walletState($wallet, 'USD'));
            $this->assertSame([true, null], $this->storefrontWallet('USD', $key));

            // Enable PKR again.
            $response = $this->genericWallet('enable', $wallet, 'PKR')->assertOk()
                ->assertJsonPath('message', 'Payment method enabled successfully.')
                ->assertJsonPath('data.currency', 'PKR')
                ->assertJsonPath('data.isEligible', true);
            $this->assertEquals($ready, $state($response->json('data')), $wallet);
            $this->assertTrue($this->storedWalletSwitch('PKR', $wallet));
            $this->assertEquals($ready, $this->settingsWalletState('PKR', $wallet), $wallet);
            $this->assertSame([true, true, null], $this->walletState($wallet, 'PKR'));
            $this->assertTrue($this->stripeResolved('PKR')['settings']['paymentMethods'][$key]);
            $this->assertSame([true, null], $this->storefrontWallet('PKR', $key));
        }

        // The wallet rows themselves were never changed (no second setting).
        foreach (['apple_pay', 'google_pay'] as $wallet) {
            $row = StorePaymentMethod::forStore(self::STORE_ID)->where('method_code', $wallet)->firstOrFail();
            $this->assertSame([false, false, null], [(bool) $row->is_enabled, (bool) $row->is_configured, $row->configuration]);
        }

        // Generic and provider endpoints switch the same setting.
        $this->switchWalletProvider('disable', 'google_pay', 'stripe', 'PKR')->assertOk();
        $this->assertFalse($this->settingsWalletState('PKR', 'google_pay')['isEnabled']);
        $this->genericWallet('enable', 'google_pay', 'PKR')->assertOk();
        $this->assertSame([true, true, null], $this->walletState('google_pay', 'PKR'));
        $this->genericWallet('disable', 'google_pay', 'PKR')->assertOk();
        $this->assertFalse($this->walletProviders('google_pay', 'PKR')['stripe']['isEnabled']);
        $this->putStripeWallets('PKR', ['googlePay' => true]);
        $this->assertTrue($this->settingsWalletState('PKR', 'google_pay')['isEnabled']);

        // Stripe eligibility is still enforced: enabling an ineligible wallet
        // is refused and saves nothing; an enabled one reports Stripe's reason.
        $this->genericWallet('disable', 'apple_pay', 'PKR')->assertOk();
        $this->verifiedWallets('PKR', 'inactive', 'inactive');
        $this->genericWallet('enable', 'apple_pay', 'PKR')->assertStatus(422)->assertJsonPath('status', false);
        $this->assertFalse($this->storedWalletSwitch('PKR', 'apple_pay'));
        $this->assertEquals(['isAvailable' => false, 'unavailableReason' => 'payment_method_domain_inactive'] + $ready,
            $this->settingsWalletState('PKR', 'google_pay'));
        // Disabling is never blocked by eligibility.
        $this->genericWallet('disable', 'google_pay', 'PKR')->assertOk()->assertJsonPath('data.isEnabled', false);

        // A currency the store does not have: 422, nothing saved.
        $this->genericWallet('disable', 'apple_pay', 'JPY')->assertStatus(422);

        // Tenant isolation: the other store's settings are untouched.
        $this->assertSame(['apple_pay' => true, 'google_pay' => true],
            $otherStore->fresh()->configuration['currencySettings']['PKR']['payment_methods']);
    }

    /**
     * isEnabled (the merchant's preference for the currency) and isAvailable
     * (Stripe's connection and eligibility) are independent; checkout offers
     * a wallet only when both are true. Every dashboard API and the
     * storefront agree in all four combinations.
     */
    public function test_wallet_preference_and_availability_are_independent(): void
    {
        $this->pkrStripeStore();
        $this->walletRowsAsSeeded();

        $check = function (string $wallet, bool $enabled, bool $available, ?string $reason) {
            $key = $wallet === 'apple_pay' ? 'applePay' : 'googlePay';
            $label = $wallet . ' enabled=' . var_export($enabled, true) . ' available=' . var_export($available, true);
            $entry = $this->settingsWallets('PKR')[$wallet];
            $this->assertSame([$enabled, $available, $reason], [$entry['isEnabled'], $entry['isAvailable'], $entry['unavailableReason']], $label);
            $this->assertSame($available, $entry['isEligible'], $label);
            $provider = $this->walletProviders($wallet, 'PKR')['stripe'];
            $this->assertSame([$enabled, $available, $reason, $enabled && $available],
                [$provider['isEnabled'], $provider['isAvailable'], $provider['unavailableReason'], $provider['storefrontAvailable']], $label);
            // Stripe configuration: preference, eligibility and what checkout applies.
            $resolved = $this->stripeResolved('PKR');
            $this->assertSame([$enabled, $available, $enabled && $available], [
                $resolved['settings']['paymentMethods'][$key],
                $resolved['walletEligibility'][$key]['available'],
                $resolved['effective'][$key],
            ], $label);
            // Storefront: offered only when enabled and available.
            $this->assertSame($enabled && $available, $this->storefrontWallet('PKR', $key)[0], $label);
        };

        foreach (['google_pay', 'apple_pay'] as $wallet) {
            $this->verifiedWallets('PKR');

            // Enabled + eligible.
            $this->genericWallet('enable', $wallet, 'PKR')->assertOk()
                ->assertJsonPath('data.isEnabled', true)->assertJsonPath('data.isAvailable', true)->assertJsonPath('data.unavailableReason', null);
            $check($wallet, true, true, null);

            // Disabled + eligible: available stays true, no reason.
            $this->genericWallet('disable', $wallet, 'PKR')->assertOk()
                ->assertJsonPath('data.isEnabled', false)->assertJsonPath('data.isAvailable', true)->assertJsonPath('data.unavailableReason', null);
            $check($wallet, false, true, null);

            // Disabled + ineligible.
            $this->verifiedWallets('PKR', 'inactive', 'inactive');
            $check($wallet, false, false, 'payment_method_domain_inactive');
            // Enabling an ineligible wallet is refused; nothing is saved.
            $this->genericWallet('enable', $wallet, 'PKR')->assertStatus(422);
            $check($wallet, false, false, 'payment_method_domain_inactive');

            // Enabled, then ineligible.
            $this->verifiedWallets('PKR');
            $this->genericWallet('enable', $wallet, 'PKR')->assertOk();
            $this->verifiedWallets('PKR', 'inactive', 'inactive');
            $check($wallet, true, false, 'payment_method_domain_inactive');
            $this->genericWallet('disable', $wallet, 'PKR')->assertOk()
                ->assertJsonPath('data.isEnabled', false)->assertJsonPath('data.isAvailable', false)
                ->assertJsonPath('data.unavailableReason', 'payment_method_domain_inactive');
        }

        // USD keeps its own preference and availability throughout.
        foreach (['google_pay', 'apple_pay'] as $wallet) {
            $this->assertSame([true, true, null], $this->walletState($wallet, 'USD'));
        }
    }

    /** A stale enabled wallet row is never listed on the storefront when Stripe's preference is off. */
    public function test_storefront_lists_a_wallet_row_only_when_its_stripe_setting_allows_it(): void
    {
        $this->pkrStripeStore();
        // A store-wide wallet row, enabled (the default currency lists it).
        $this->method('google_pay', true, true, [], [], null, ['*']);
        $codes = fn () => array_column($this->storefrontStripe('USD', 'US')->json('data.paymentMethods'), 'methodCode');
        $this->assertContains('google_pay', $codes());

        $this->genericWallet('disable', 'google_pay', 'USD')->assertOk();
        $this->assertNotContains('google_pay', $codes());
        $this->assertSame([false, 'wallet_disabled_in_settings'], $this->storefrontWallet('USD', 'googlePay'));

        $this->genericWallet('enable', 'google_pay', 'USD')->assertOk();
        $this->assertContains('google_pay', $codes());
    }

    public function test_paypal_is_not_offered_as_a_wallet_provider_or_dashboard_method(): void
    {
        $this->pkrStripeStore();
        DB::connection('tenant')->table('store_payment_methods')->insert([
            'store_id' => self::STORE_ID, 'method_code' => 'paypal', 'category' => 'online', 'display_name' => 'PayPal',
            'is_enabled' => true, 'is_configured' => true, 'available_currencies' => json_encode(['*']),
            'configuration' => json_encode(['client_id' => 'merchant-id']), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $headers = ['X-Store-Hash' => self::STORE_HASH];

        foreach (['google_pay', 'apple_pay'] as $wallet) {
            $this->assertSame(['stripe'], array_keys($this->walletProviders($wallet, 'PKR')));
            $this->switchWalletProvider('enable', $wallet, 'paypal', 'PKR')->assertStatus(422)
                ->assertJsonPath('message', 'Unsupported wallet provider.');
            $this->switchWalletProvider('disable', $wallet, 'paypal', 'PKR')->assertNotFound();
        }

        // Dashboard listing, catalog, setup and the method's own endpoints.
        $listed = collect($this->dashboard()->getJson('/api/dashboard/payment-settings?currency=USD', $headers)->assertOk()->json('data'))
            ->flatten(1)->pluck('methodCode')->all();
        $this->assertNotContains('paypal', $listed);
        $this->assertContains('stripe', $listed);
        $catalog = $this->dashboard()->getJson('/api/dashboard/payment-settings/catalog', $headers)->assertOk()->json('data');
        $this->assertArrayNotHasKey('paypal', $catalog);
        $this->assertArrayHasKey('stripe', $catalog);
        $this->assertNotContains('paypal', $catalog['google_pay']['supportedProviders'] ?? []);
        $this->dashboard()->getJson('/api/dashboard/payment-settings/paypal/setup', $headers)->assertNotFound();
        $this->dashboard()->getJson('/api/dashboard/payment-settings/paypal', $headers)->assertNotFound();
        $this->dashboard()->patchJson('/api/dashboard/payment-settings/paypal/enable', [], $headers)->assertNotFound();

        // The merchant's PayPal row itself is kept.
        $this->assertTrue(DB::connection('tenant')->table('store_payment_methods')->where('method_code', 'paypal')->exists());
    }

    // ------------------------------------------------------------ PayPal defaults

    public function test_default_payment_methods_never_include_paypal_however_often_seeded(): void
    {
        // As the tenant migration: one row per store and method.
        Schema::connection('tenant')->table('store_payment_methods', fn (Blueprint $table) => $table->unique(['store_id', 'method_code']));
        $seeder = new \Database\Seeders\PaymentMethodsSeeder();
        $seeder->run(self::STORE_ID);
        $seeder->run(self::STORE_ID);
        (new \Database\Seeders\PaymentMethodsCurrencyBackfillSeeder())->run(self::STORE_ID);

        $codes = DB::connection('tenant')->table('store_payment_methods')->where('store_id', self::STORE_ID)->pluck('method_code')->all();
        $this->assertNotContains('paypal', $codes);
        $this->assertEqualsCanonicalizing(
            ['bank_deposit', 'cash_on_delivery', 'check', 'money_order', 'pay_in_store', 'apple_pay', 'google_pay', 'stripe'],
            $codes
        );
        $this->assertSame(['paypal'], \Database\Seeders\PaymentMethodsSeeder::excludedCodes());
        // PayPal's catalog entry and integration code stay.
        $this->assertNotNull(config('payment_methods.methods.paypal'));

        // Re-including it in the defaults is a configuration change only.
        config(['payment_methods.excludedDefaults' => []]);
        (new \Database\Seeders\PaymentMethodsSeeder())->run(self::STORE_ID + 1);
        $this->assertTrue(DB::connection('tenant')->table('store_payment_methods')->where('store_id', self::STORE_ID + 1)->where('method_code', 'paypal')->exists());
    }

    /**
     * Existing stores: only PayPal rows still exactly as the seeder created
     * them are removed; merchant-configured PayPal is kept.
     */
    public function test_pruning_removes_only_untouched_default_paypal_rows(): void
    {
        $paypal = function (int $storeId, array $overrides = []) {
            return DB::connection('tenant')->table('store_payment_methods')->insertGetId($overrides + [
                'store_id' => $storeId, 'method_code' => 'paypal', 'category' => 'online', 'display_name' => 'PayPal',
                'is_enabled' => false, 'is_configured' => false, 'available_countries' => null,
                'available_currencies' => json_encode(['*']), 'configuration' => null, 'credentials' => null,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        };
        (new \Database\Seeders\PaymentMethodsSeeder())->run(self::STORE_ID);
        $untouched = $paypal(self::STORE_ID);
        $configured = $paypal(self::STORE_ID + 1, ['configuration' => json_encode(['client_id' => 'merchant-id'])]);
        $enabled = $paypal(self::STORE_ID + 2, ['is_enabled' => true]);
        $credentials = $paypal(self::STORE_ID + 3, ['credentials' => 'encrypted-merchant-secret']);
        $limited = $paypal(self::STORE_ID + 4, ['available_currencies' => json_encode(['USD'])]);
        $bareDefault = $paypal(self::STORE_ID + 5, ['available_currencies' => null]);
        $count = fn () => DB::connection('tenant')->table('store_payment_methods')->count();
        $before = $count();

        // Dry run: reported, nothing deleted.
        $this->assertSame(['removed' => [$untouched], 'kept' => []], \Database\Seeders\PaymentMethodsSeeder::pruneExcludedDefaults(self::STORE_ID, true));
        $this->assertSame($before, $count());

        foreach ([self::STORE_ID => [$untouched], self::STORE_ID + 5 => [$bareDefault]] as $storeId => $removed) {
            $this->assertSame(['removed' => $removed, 'kept' => []], \Database\Seeders\PaymentMethodsSeeder::pruneExcludedDefaults($storeId));
        }
        foreach ([self::STORE_ID + 1 => $configured, self::STORE_ID + 2 => $enabled, self::STORE_ID + 3 => $credentials, self::STORE_ID + 4 => $limited] as $storeId => $id) {
            $this->assertSame(['removed' => [], 'kept' => [$id]], \Database\Seeders\PaymentMethodsSeeder::pruneExcludedDefaults($storeId));
        }

        $this->assertSame($before - 2, $count());
        $this->assertEqualsCanonicalizing([$configured, $enabled, $credentials, $limited],
            DB::connection('tenant')->table('store_payment_methods')->where('method_code', 'paypal')->pluck('id')->all());
        // The store's other default methods are untouched.
        $this->assertSame(8, DB::connection('tenant')->table('store_payment_methods')->where('store_id', self::STORE_ID)->count());
    }

    /** The tenant command, store by store, with a dry run. */
    public function test_prune_command_removes_untouched_default_paypal_per_store(): void
    {
        DB::connection('tenant')->table('store_payment_methods')->insert([
            'store_id' => self::STORE_ID, 'method_code' => 'paypal', 'category' => 'online', 'display_name' => 'PayPal',
            'is_enabled' => false, 'is_configured' => false, 'available_currencies' => json_encode(['*']),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $resolver = Mockery::mock(TenantCredentialResolver::class);
        $resolver->shouldReceive('connectByStoreHash')->with(self::STORE_HASH)
            ->andReturn((object) ['legacy_store_id' => self::STORE_ID]);
        $resolver->shouldReceive('disconnect');
        $this->app->instance(TenantCredentialResolver::class, $resolver);
        $exists = fn () => DB::connection('tenant')->table('store_payment_methods')->where('method_code', 'paypal')->exists();

        $this->artisan('tenants:prune-excluded-payment-methods', ['--dry-run' => true])->assertSuccessful();
        $this->assertTrue($exists());
        $this->artisan('tenants:prune-excluded-payment-methods', ['--store-hash' => self::STORE_HASH])->assertSuccessful();
        $this->assertFalse($exists());
    }

    /**
     * The tenant's records as reported: COD and Stripe both keep
     * per-currency state in configuration.currencySettings (USD and EUR).
     * Both also carry legacy store-wide is_enabled/is_configured = true.
     */
    private function suppliedRecordsStore(bool $dynamic, bool $eurTransactional = true): void
    {
        config([
            'services.stripe.connect.connect_enabled' => $dynamic,
            'services.stripe.connect.dynamic_settings_enabled' => $dynamic,
            'services.stripe.key' => 'pk_test_legacy_platform',
            'services.stripe.connect.sandbox.key' => 'pk_test_platform',
            'services.stripe.connect.sandbox.secret' => 'sk_test_platform',
            'services.stripe.connect.sandbox.client_id' => 'ca_sandbox',
        ]);
        foreach ([['PKR', false], ['EUR', $eurTransactional], ['GBP', true], ['ZAR', true]] as [$code, $transactional]) {
            DB::connection('tenant')->table('currencies')->insert([
                'store_id' => self::STORE_ID, 'code' => $code, 'enabled' => true,
                'is_default' => false, 'is_transactional' => $transactional,
            ]);
        }

        $this->method('cash_on_delivery', true, true, ['currencySettings' => [
            'USD' => [
                'delivery_information' => 'USD courier', 'isEnabled' => true, 'isConfigured' => true,
                'available_countries' => ['all_countries' => true, 'countries' => []],
            ],
            'EUR' => [
                'delivery_information' => 'EUR courier', 'isEnabled' => true, 'isConfigured' => true,
                'available_countries' => ['all_countries' => false, 'countries' => ['DE', 'FR']],
            ],
        ]], [], null, ['*']);

        $usdStripe = [
            'transaction_type' => 'authorize_capture',
            'stripe_link_enabled' => true,
            'payment_methods' => ['card' => true, 'link' => true, 'apple_pay' => true, 'google_pay' => true],
        ];
        $this->method('stripe', true, true, ['currencySettings' => [
            'USD' => ['isEnabled' => true, 'isConfigured' => true] + $usdStripe,
            'EUR' => ['isEnabled' => false, 'isConfigured' => false],
        ]], [], null, ['*']);
        if ($dynamic) {
            $this->currencyConnection('USD', 'acct_usd_supplied', true, true, $usdStripe);
            // Apple Pay / Google Pay are offered only when verified on the
            // account for the storefront domain.
            $this->verifiedWallets('USD');
        }
        foreach (['apple_pay', 'google_pay'] as $wallet) {
            StorePaymentMethodProvider::create([
                'store_id' => self::STORE_ID, 'method_code' => $wallet, 'provider_code' => 'stripe',
                'is_enabled' => true, 'is_available' => true,
            ]);
        }

        // GBP's own, explicitly configured provider.
        $this->gbpBankDeposit();
    }

    /** @return array{storefront: array<string, string[]>, dashboard: array<string, string[]>} */
    private function providerCodes(array $requests): array
    {
        $dashboard = $this->dashboardCurrencies();
        $result = ['storefront' => [], 'dashboard' => []];
        foreach ($requests as $request) {
            [$currency, $country] = array_pad(explode('/', $request), 2, null);
            $result['storefront'][$request] = array_column(
                $this->storefrontStripe($currency, $country)->json('data.paymentMethods'),
                'methodCode'
            );
            $result['dashboard'][$currency] = array_column($this->providersFor($dashboard, $currency), 'methodCode');
        }

        return $result;
    }

    /** @dataProvider stripeModes */
    public function test_supplied_records_resolve_each_currency_from_its_own_settings(bool $connect, bool $dynamic): void
    {
        $this->suppliedRecordsStore($connect && $dynamic);

        $codes = $this->providerCodes(['USD/US', 'EUR/DE', 'EUR/US', 'GBP/US', 'PKR/US', 'ZAR/US']);
        $this->assertSame([
            'USD/US' => ['stripe', 'cash_on_delivery'],
            // EUR: Stripe is disabled for EUR; COD only where EUR allows it.
            'EUR/DE' => ['cash_on_delivery'],
            'EUR/US' => [],
            'GBP/US' => ['bank_deposit'],
            // Display-only PKR is charged in USD.
            'PKR/US' => ['stripe', 'cash_on_delivery'],
            'ZAR/US' => [],
        ], $codes['storefront']);
        // The dashboard has no shopper country; otherwise identical.
        $this->assertSame([
            'USD' => ['stripe', 'cash_on_delivery'],
            'EUR' => ['cash_on_delivery'],
            'GBP' => ['bank_deposit'],
            'PKR' => ['stripe', 'cash_on_delivery'],
            'ZAR' => [],
        ], $codes['dashboard']);

        $usd = $this->storefrontStripe('USD', 'US')
            ->assertJsonPath('data.paymentMethods.1.paymentInstructions', 'USD courier')
            ->assertDontSee('EUR courier')
            ->assertDontSee('currencySettings');
        $this->storefrontStripe('EUR', 'DE')->assertJsonPath('data.paymentMethods.0.paymentInstructions', 'EUR courier');

        if ($dynamic) {
            // Dynamic mode: the USD configuration's payment methods.
            $usd->assertJsonPath('data.paymentMethods.0.stripeAccountMode', 'connect')
                ->assertJsonPath('data.paymentMethods.0.paymentOptions', [
                    'card' => true, 'applePay' => true, 'googlePay' => true, 'link' => true, 'adaptivePricing' => false,
                ]);
            $resolved = app(StripePaymentSettingsResolver::class)->resolve(self::STORE_ID, 'USD');
            $this->assertTrue($resolved['active']);
            $this->assertSame('authorize_capture', $resolved['settings']['transactionType']);
            $this->assertFalse(app(StripePaymentSettingsResolver::class)->isActive(self::STORE_ID, 'EUR'));
        } else {
            // Legacy platform mode charges with the default Stripe settings.
            $usd->assertJsonPath('data.paymentMethods.0.stripeAccountMode', 'platform')
                ->assertJsonPath('data.paymentMethods.0.stripeAccountId', null)
                ->assertJsonPath('data.paymentMethods.0.paymentOptions.card', true);
        }

        // No currency selected: checkout charges USD, so USD's settings apply
        // (not the legacy store-wide flags that ignore currencySettings).
        $this->withMiddleware()->getJson('/api/web/payment-methods', ['X-Store-Hash' => self::STORE_HASH])
            ->assertOk()
            ->assertJsonPath('data.currency', null)
            ->assertJsonPath('data.chargeCurrency', 'USD')
            ->assertJsonPath('data.paymentMethods.0.methodCode', 'stripe')
            ->assertJsonPath('data.paymentMethods.1.paymentInstructions', 'USD courier')
            ->assertJsonCount(2, 'data.paymentMethods');
    }

    /**
     * Store 4 / USD as reported: the dashboard showed the USD connected
     * account while the storefront answered "platform", and Link was on as
     * a payment method but off as a switch. Both now come from the same
     * account and option resolution.
     */
    public function test_dashboard_and_storefront_resolve_the_same_usd_account_and_effective_link(): void
    {
        $this->suppliedRecordsStore(true);
        $headers = ['X-Store-Hash' => self::STORE_HASH];
        $setLink = function (bool $switch, ?string $capability = 'active') {
            $connection = \App\Models\StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('USD')->firstOrFail();
            $connection->update([
                'configuration' => array_replace($connection->configuration, ['stripe_link_enabled' => $switch]),
                'account_status' => array_replace($connection->account_status, ['linkPayments' => $capability]),
            ]);
            $method = StorePaymentMethod::forStore(self::STORE_ID)->where('method_code', 'stripe')->firstOrFail();
            $configuration = $method->configuration;
            $configuration['currencySettings']['USD']['stripe_link_enabled'] = $switch;
            $method->update(['configuration' => $configuration]);
        };
        $both = function () use ($headers) {
            $dashboard = collect($this->dashboard()->getJson('/api/dashboard/payment-settings?currency=USD', $headers)
                ->assertOk()->json('data.online'))->firstWhere('methodCode', 'stripe');
            $storefront = collect($this->storefrontStripe('USD')->json('data.paymentMethods'))->firstWhere('methodCode', 'stripe');

            return [$dashboard, $storefront];
        };

        // stripeLinkEnabled false + paymentMethods.link true.
        $setLink(false);
        [$dashboard, $storefront] = $both();
        $this->assertSame('acct_usd_supplied', $dashboard['connection']['accountId']);
        $this->assertSame(['acct_usd_supplied', 'connect', 'sandbox', false, 'pk_test_platform'], [
            $storefront['stripeAccountId'], $storefront['stripeAccountMode'], $storefront['stripeEnvironment'],
            $storefront['sandboxPlatformFallback'], $storefront['publishableKey'],
        ]);
        $this->assertSame(['acct_usd_supplied', 'connect', 'sandbox'], [
            $dashboard['storefrontAvailability']['stripeAccountId'], $dashboard['storefrontAvailability']['stripeAccountMode'],
            $dashboard['storefrontAvailability']['stripeEnvironment'],
        ]);
        $this->assertSame($storefront['paymentOptions'], $dashboard['storefrontAvailability']['paymentOptions']);
        $this->assertFalse($storefront['paymentOptions']['link']);
        $this->assertSame('stripe_link_disabled', app(StripePaymentSettingsResolver::class)->resolve(self::STORE_ID, 'USD')['effective']['linkUnavailableReason']);

        // Both switches on and Link active on the account: offered by both.
        $setLink(true);
        [$dashboard, $storefront] = $both();
        $this->assertTrue($storefront['paymentOptions']['link']);
        $this->assertSame($storefront['paymentOptions'], $dashboard['storefrontAvailability']['paymentOptions']);

        // Settings on, but Stripe reports Link inactive on the account.
        $setLink(true, 'inactive');
        [$dashboard, $storefront] = $both();
        $this->assertFalse($storefront['paymentOptions']['link']);
        $this->assertFalse($dashboard['storefrontAvailability']['paymentOptions']['link']);
        $this->assertSame('link_capability_inactive', app(StripePaymentSettingsResolver::class)->resolve(self::STORE_ID, 'USD')['effective']['linkUnavailableReason']);
    }

    public function test_supplied_records_display_only_eur_inherits_the_default_usd_providers(): void
    {
        $this->suppliedRecordsStore(false, eurTransactional: false);

        // EUR is display-only: checkout charges USD, so EUR's own (disabled)
        // Stripe and country-restricted COD settings do not apply.
        $codes = $this->providerCodes(['EUR/US', 'EUR/DE', 'PKR/US']);
        $this->assertSame(['stripe', 'cash_on_delivery'], $codes['storefront']['EUR/US']);
        $this->assertSame(['stripe', 'cash_on_delivery'], $codes['storefront']['EUR/DE']);
        $this->assertSame(['stripe', 'cash_on_delivery'], $codes['dashboard']['EUR']);
        $this->storefrontStripe('EUR', 'US')
            ->assertJsonPath('data.chargeCurrency', 'USD')
            ->assertJsonPath('data.paymentMethods.1.paymentInstructions', 'USD courier');
    }

    /** @dataProvider stripeModes */
    public function test_supplied_records_enable_disable_and_country_changes_follow_each_currency(bool $connect, bool $dynamic): void
    {
        $dynamicMode = $connect && $dynamic;
        $this->suppliedRecordsStore($dynamicMode);
        $headers = ['X-Store-Hash' => self::STORE_HASH];
        $stripe = StorePaymentMethod::forStore(self::STORE_ID)->where('method_code', 'stripe')->first();
        $setStripe = function (string $currency, array $entry) use ($stripe): void {
            $stripe->refresh();
            $configuration = $stripe->configuration;
            $configuration['currencySettings'][$currency] = $entry;
            $stripe->configuration = $configuration;
            $stripe->save();
        };

        // currencySettings.USD disabled while the connection row still says
        // enabled: Stripe is excluded from listings and checkout settings.
        $setStripe('USD', ['isEnabled' => false, 'isConfigured' => true, 'payment_methods' => ['card' => true]]);
        $codes = $this->providerCodes(['USD/US', 'PKR/US']);
        $this->assertSame(['cash_on_delivery'], $codes['storefront']['USD/US']);
        $this->assertSame(['cash_on_delivery'], $codes['dashboard']['PKR']);
        if ($dynamicMode) {
            $this->assertSame('stripe_not_enabled_or_configured', app(StripePaymentSettingsResolver::class)->resolve(self::STORE_ID, 'USD')['reason']);
        }

        // Incomplete for USD: still excluded.
        $setStripe('USD', ['isEnabled' => true, 'isConfigured' => false, 'payment_methods' => ['card' => true]]);
        $this->assertSame(['cash_on_delivery'], $this->providerCodes(['USD/US'])['storefront']['USD/US']);

        // Re-enabled for USD: back for USD and display-only PKR, never for EUR.
        $setStripe('USD', ['isEnabled' => true, 'isConfigured' => true, 'payment_methods' => ['card' => true]]);
        $codes = $this->providerCodes(['USD/US', 'PKR/US', 'EUR/DE', 'GBP/US']);
        $this->assertSame(['stripe', 'cash_on_delivery'], $codes['storefront']['USD/US']);
        $this->assertSame(['stripe', 'cash_on_delivery'], $codes['storefront']['PKR/US']);
        $this->assertSame(['cash_on_delivery'], $codes['storefront']['EUR/DE']);
        $this->assertSame(['bank_deposit'], $codes['storefront']['GBP/US']);

        if ($dynamicMode) {
            // The USD connection is disconnected; currencySettings still says
            // enabled (disconnect does not rewrite it). Excluded.
            \App\Models\StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('USD')
                ->update(['is_connected' => false, 'is_enabled' => false, 'is_configured' => false, 'credentials' => null]);
            $this->assertSame(['cash_on_delivery'], $this->providerCodes(['USD/US'])['storefront']['USD/US']);
        } else {
            // Platform mode: enabling Stripe in EUR's own settings makes it
            // available for EUR only.
            $setStripe('EUR', ['isEnabled' => true, 'isConfigured' => true, 'payment_methods' => ['card' => true]]);
            $codes = $this->providerCodes(['EUR/DE', 'GBP/US', 'ZAR/US']);
            $this->assertSame(['stripe', 'cash_on_delivery'], $codes['storefront']['EUR/DE']);
            $this->assertSame(['bank_deposit'], $codes['storefront']['GBP/US']);
            $this->assertSame([], $codes['storefront']['ZAR/US']);
        }

        // COD country restriction for USD: only US.
        $this->dashboard()->postJson('/api/dashboard/payment-settings/cash_on_delivery', [
            'currency' => 'USD',
            'availableCountries' => ['allCountries' => false, 'countries' => ['US']],
            'configuration' => ['deliveryInformation' => 'USD courier'],
        ], $headers)->assertOk();
        $this->assertContains('cash_on_delivery', $this->providerCodes(['USD/US'])['storefront']['USD/US']);
        $this->assertNotContains('cash_on_delivery', $this->providerCodes(['USD/CA'])['storefront']['USD/CA']);

        // Disabling COD for EUR removes it from EUR only.
        $this->dashboard()->patchJson('/api/dashboard/payment-settings/cash_on_delivery/disable', ['currency' => 'EUR'], $headers)->assertOk();
        $codes = $this->providerCodes(['EUR/DE', 'USD/US']);
        $this->assertNotContains('cash_on_delivery', $codes['storefront']['EUR/DE']);
        $this->assertNotContains('cash_on_delivery', $codes['dashboard']['EUR']);
        $this->assertContains('cash_on_delivery', $codes['storefront']['USD/US']);
    }

    public static function productionStripeModes(): array
    {
        return [
            'platform, dynamic settings off' => [false, false, false, 'dynamic_settings_disabled'],
            'platform, dynamic settings on' => [false, true, true, null],
            'connect, dynamic settings on' => [true, true, true, null],
        ];
    }

    /**
     * Production state for store 4 / USD: parent stripe flags 0, while
     * currencySettings.USD, the tenant USD connection and the central USD
     * account (store_id = legacy store ID) are all enabled and configured.
     *
     * @dataProvider productionStripeModes
     */
    public function test_usd_stripe_is_active_from_its_currency_records_while_parent_flags_are_zero(
        bool $connect,
        bool $dynamic,
        bool $expectActive,
        ?string $expectReason
    ): void {
        $this->productionUsdStripeState($connect, $dynamic);
        $headers = ['X-Store-Hash' => self::STORE_HASH];

        $settings = $this->dashboard()
            ->getJson('/api/dashboard/payment-settings/stripe/configuration?currency=USD', $headers)
            ->assertOk()
            ->assertJsonPath('data.isEnabled', true)
            ->assertJsonPath('data.isConfigured', true)
            ->assertJsonPath('data.resolvedSettings.active', $expectActive)
            ->assertJsonPath('data.resolvedSettings.reason', $expectReason)
            ->assertJsonPath('data.connection.accountId', 'acct_usd_prod');
        if ($expectActive) {
            $settings->assertJsonPath('data.resolvedSettings.settings.transactionType', 'authorize_capture')
                ->assertJsonPath('data.resolvedSettings.settings.paymentMethods.card', true);
        }

        // Dashboard currency list and storefront use the same resolution.
        $this->assertContains('stripe', array_column($this->storefrontStripe('USD', 'US')->json('data.paymentMethods'), 'methodCode'));
        $this->assertSame('stripe', $this->dashboardCurrencies()->json('data.default.paymentProviders.0.methodCode'));
        // The records themselves were not changed by reading them.
        $this->assertFalse((bool) StorePaymentMethod::forStore(self::STORE_ID)->where('method_code', 'stripe')->value('is_enabled'));

        // Disabling USD still removes its connection and Stripe for USD.
        Http::fake(['https://connect.stripe.com/oauth/deauthorize' => Http::response([], 200)]);
        $this->dashboard()->patchJson('/api/dashboard/payment-settings/stripe/disable', ['currency' => 'USD'], $headers)->assertOk();
        $this->assertNull(\App\Models\StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('USD')->first());
        $this->assertFalse(DB::connection('central')->table('stripe_currency_accounts')->where('store_id', self::STORE_ID)->where('currency', 'USD')->exists());
        $this->dashboard()->getJson('/api/dashboard/payment-settings/stripe/configuration?currency=USD', $headers)
            ->assertJsonPath('data.isEnabled', false)
            ->assertJsonPath('data.resolvedSettings.active', false);
        $this->assertNotContains('stripe', array_column($this->storefrontStripe('USD', 'US')->json('data.paymentMethods'), 'methodCode'));
    }

    public function test_resolver_reason_names_the_actual_failure_instead_of_reporting_every_case_as_missing(): void
    {
        $this->productionUsdStripeState(true, true);
        $resolver = app(StripePaymentSettingsResolver::class);
        $reason = fn () => $resolver->resolve(self::STORE_ID, 'USD')['reason'];
        $tenantRow = fn () => \App\Models\StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('USD');
        $this->assertNull($reason());

        // The currency's own setting is off (connection still enabled).
        $method = StorePaymentMethod::forStore(self::STORE_ID)->where('method_code', 'stripe')->first();
        $configuration = $method->configuration;
        $configuration['currencySettings']['USD']['isEnabled'] = false;
        $method->update(['configuration' => $configuration]);
        $this->assertSame('stripe_not_enabled_or_configured', $reason());
        $configuration['currencySettings']['USD']['isEnabled'] = true;
        $method->update(['configuration' => $configuration]);

        // The connection is disabled.
        $tenantRow()->update(['is_enabled' => false]);
        $this->assertSame('stripe_not_enabled_or_configured', $reason());
        $tenantRow()->update(['is_enabled' => true]);

        // The record exists but its credentials belong to another account.
        $tenantRow()->first()->update(['credentials' => ['stripe_user_id' => 'acct_other', 'access_token' => 'x', 'livemode' => false]]);
        $this->assertSame('stripe_currency_connection_invalid', $reason());
        $tenantRow()->first()->update(['credentials' => ['stripe_user_id' => 'acct_usd_prod', 'access_token' => 'x', 'livemode' => false]]);
        $this->assertNull($reason());

        // Central account missing while the tenant record exists.
        DB::connection('central')->table('stripe_currency_accounts')->where('currency', 'USD')->delete();
        $this->assertSame('stripe_currency_connection_inconsistent', $reason());

        // No records at all.
        $tenantRow()->delete();
        $this->assertSame('stripe_currency_connection_missing', $reason());
    }

    public static function storefrontUsdStripeScenarios(): array
    {
        return [
            'connect, no country' => [true, null],
            'connect, US' => [true, 'US'],
            'platform, no country' => [false, null],
            'platform, US' => [false, 'US'],
        ];
    }

    /**
     * Production scenario: the dashboard shows USD Stripe enabled, configured
     * and connected (test mode, card on); the storefront must offer it next
     * to bank deposit and cash on delivery.
     *
     * @dataProvider storefrontUsdStripeScenarios
     */
    public function test_storefront_offers_usd_stripe_when_the_dashboard_shows_it_enabled(bool $connect, ?string $country): void
    {
        $this->productionUsdStripeState($connect, true);
        $this->offlineUsdMethods();
        $headers = ['X-Store-Hash' => self::STORE_HASH];

        $dashboard = collect($this->dashboard()->getJson('/api/dashboard/payment-settings?currency=USD', $headers)
            ->assertOk()->json('data.online'))->firstWhere('methodCode', 'stripe');
        $this->assertTrue($dashboard['isEnabled']);
        $this->assertTrue($dashboard['isConfigured']);
        $this->assertTrue($dashboard['storefrontAvailability']['isAvailable']);
        $this->assertNull($dashboard['storefrontAvailability']['unavailableReason']);
        if ($connect) {
            $this->assertTrue($dashboard['hasCredentials']);
            $this->assertSame(['currency' => 'USD', 'connected' => true, 'livemode' => false], array_intersect_key(
                $dashboard['connection'], array_flip(['currency', 'connected', 'livemode'])
            ));
        }

        $methods = collect($this->storefrontStripe('USD', $country)->json('data.paymentMethods'));
        $this->assertSame(['stripe', 'bank_deposit', 'cash_on_delivery'], $methods->pluck('methodCode')->all());
        $stripe = $methods->firstWhere('methodCode', 'stripe');
        $this->assertSame([true, true, true], [$stripe['isEnabled'], $stripe['isConfigured'], $stripe['isAvailable']]);
        $this->assertTrue($stripe['paymentOptions']['card']);
        $this->assertSame('USD', $stripe['stripeCurrency']);
        $this->assertSame('sandbox', $stripe['stripeEnvironment']);
        if ($connect) {
            $this->assertSame(['pk_test_platform', 'acct_usd_prod', 'connect'],
                [$stripe['publishableKey'], $stripe['stripeAccountId'], $stripe['stripeAccountMode']]);
        } else {
            $this->assertSame(['pk_test_legacy_platform', null, 'platform'],
                [$stripe['publishableKey'], $stripe['stripeAccountId'], $stripe['stripeAccountMode']]);
        }
    }

    public function test_unverified_usd_connection_is_verified_with_stripe_once_and_then_offered(): void
    {
        $this->productionUsdStripeState(true, true);
        $this->offlineUsdMethods();
        // Connected while Stripe could not be read: no capability snapshot.
        \App\Models\StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('USD')->update(['account_status' => null]);
        $this->stripeApi
            ->on('GET', '/v1/accounts/acct_usd_prod', [
                'id' => 'acct_usd_prod', 'object' => 'account', 'country' => 'US', 'default_currency' => 'usd',
                'charges_enabled' => true, 'details_submitted' => true, 'capabilities' => ['card_payments' => 'active'],
            ])
            ->on('GET', '/v1/country_specs/US', ['id' => 'US', 'object' => 'country_spec', 'supported_payment_currencies' => ['usd']]);

        foreach ([null, 'US'] as $country) {
            $this->assertContains('stripe', array_column($this->storefrontStripe('USD', $country)->json('data.paymentMethods'), 'methodCode'));
        }

        $status = \App\Models\StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('USD')->first()->account_status;
        $this->assertTrue($status['chargesEnabled']);
        $this->assertSame(['USD'], $status['supportedCurrencies']);
        // Read once (account + country spec); later requests use the snapshot.
        $this->assertCount(2, $this->stripeApi->requests);
        $this->assertSame(['GET'], array_values(array_unique(array_column($this->stripeApi->requests, 'method'))));
    }

    public function test_unverifiable_usd_connection_stays_hidden_and_the_dashboard_says_why(): void
    {
        // Strict account checks (sandbox platform fallback off).
        config(['services.stripe.connect.sandbox_platform_fallback' => false]);
        $this->productionUsdStripeState(true, true);
        $this->offlineUsdMethods();
        \App\Models\StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('USD')->update(['account_status' => null]);
        // Stripe cannot be read (no stubbed response).

        $this->assertSame(['bank_deposit', 'cash_on_delivery'],
            array_column($this->storefrontStripe('USD')->json('data.paymentMethods'), 'methodCode'));
        $dashboard = collect($this->dashboard()->getJson('/api/dashboard/payment-settings?currency=USD', ['X-Store-Hash' => self::STORE_HASH])
            ->json('data.online'))->firstWhere('methodCode', 'stripe');
        $this->assertTrue($dashboard['isEnabled']);
        $this->assertSame(
            ['isAvailable' => false, 'unavailableReason' => 'account_unverified', 'chargeCurrency' => 'USD'],
            $dashboard['storefrontAvailability']
        );
        $this->assertNull(\App\Models\StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('USD')->first()->account_status);
        // Throttled: one attempt for both requests.
        $this->assertCount(1, $this->stripeApi->requests);
    }

    public function test_dashboard_reports_the_storefront_reason_for_each_stripe_exclusion(): void
    {
        $this->productionUsdStripeState(true, true);
        $controller = app(\App\Http\Controllers\api\Web\StorefrontPaymentMethodController::class);
        $reason = fn (?string $country = null) => $controller->stripeStorefrontStatus($this->storefrontRequest(), self::STORE_ID, 'USD', $country)['unavailableReason'];
        $this->assertNull($reason());

        // Country restriction on the USD connection: allowed without a country, not for US.
        \App\Models\StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('USD')
            ->update(['available_countries' => json_encode(['all_countries' => false, 'countries' => ['GB']])]);
        $this->assertNull($reason());
        $this->assertSame('not_available_in_country', $reason('US'));
        $this->assertNull($reason('GB'));

        StorePaymentMethod::forStore(self::STORE_ID)->where('method_code', 'stripe')->update(['available_currencies' => json_encode(['GBP'])]);
        $this->assertSame('currency_not_in_available_currencies', $reason());
        StorePaymentMethod::forStore(self::STORE_ID)->where('method_code', 'stripe')->update(['available_currencies' => json_encode(['*'])]);

        config(['services.stripe.connect.sandbox.key' => null]);
        $this->assertSame('platform_publishable_key_missing', $reason());
    }

    /**
     * Issue 1: a blank Stripe test account (OAuth "skip setup") is connected
     * but Stripe reports charges_enabled=false until its requirements are
     * completed. The refresh shows why; once Stripe enables charges, the
     * refreshed snapshot makes it available. Nothing is forced.
     */
    public function test_blank_test_account_reports_stripe_requirements_until_stripe_enables_charges(): void
    {
        // Strict account checks (sandbox platform fallback off).
        config(['services.stripe.connect.sandbox_platform_fallback' => false]);
        $this->productionUsdStripeState(true, true);
        $this->offlineUsdMethods();
        $headers = ['X-Store-Hash' => self::STORE_HASH];
        $account = fn (bool $enabled) => [
            'id' => 'acct_usd_prod', 'object' => 'account', 'type' => 'standard', 'country' => 'US',
            'default_currency' => 'usd', 'charges_enabled' => $enabled, 'payouts_enabled' => $enabled,
            'details_submitted' => $enabled,
            'capabilities' => ['card_payments' => $enabled ? 'active' : 'inactive', 'transfers' => $enabled ? 'active' : 'inactive'],
            'requirements' => [
                'disabled_reason' => $enabled ? null : 'requirements.past_due',
                'currently_due' => $enabled ? [] : ['business_type', 'external_account', 'tos_acceptance.date'],
                'past_due' => $enabled ? [] : ['business_type', 'external_account', 'tos_acceptance.date'],
                'eventually_due' => $enabled ? [] : ['business_type', 'external_account', 'tos_acceptance.date'],
                'pending_verification' => [],
            ],
        ];
        $this->stripeApi
            ->on('GET', '/v1/accounts/acct_usd_prod', $account(false))
            ->on('GET', '/v1/country_specs/US', ['id' => 'US', 'object' => 'country_spec', 'supported_payment_currencies' => ['usd']]);

        $this->dashboard()->postJson('/api/dashboard/stripe/connect/refresh-status', ['currency' => 'USD'], $headers)
            ->assertOk()
            ->assertJsonPath('data.available', false)
            ->assertJsonPath('data.unavailableReason', 'charges_disabled')
            ->assertJsonPath('data.chargesEnabled', false)
            ->assertJsonPath('data.detailsSubmitted', false)
            ->assertJsonPath('data.cardPayments', 'inactive')
            ->assertJsonPath('data.accountType', 'standard')
            ->assertJsonPath('data.requirements.disabledReason', 'requirements.past_due')
            ->assertJsonPath('data.requirements.currentlyDue', ['business_type', 'external_account', 'tos_acceptance.date'])
            ->assertJsonMissingPath('data.accountId');
        $this->assertNotContains('stripe', array_column($this->storefrontStripe('USD')->json('data.paymentMethods'), 'methodCode'));

        // The merchant completes the test account in Stripe; Stripe enables charges.
        $this->stripeApi->on('GET', '/v1/accounts/acct_usd_prod', $account(true));
        $this->dashboard()->postJson('/api/dashboard/stripe/connect/refresh-status', ['currency' => 'USD'], $headers)
            ->assertOk()
            ->assertJsonPath('data.available', true)
            ->assertJsonPath('data.requirements.disabledReason', null);
        $this->assertContains('stripe', array_column($this->storefrontStripe('USD', 'US')->json('data.paymentMethods'), 'methodCode'));
    }

    public function test_diagnose_live_compares_the_stored_snapshot_with_stripe_without_saving(): void
    {
        $this->productionUsdStripeState(true, true);
        \App\Models\StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('USD')->update(['account_status' => json_encode([
            'chargesEnabled' => false, 'cardPayments' => 'inactive', 'supportedCurrencies' => ['USD'], 'country' => 'US',
        ])]);
        $this->stripeApi
            ->on('GET', '/v1/accounts/acct_usd_prod', [
                'id' => 'acct_usd_prod', 'object' => 'account', 'type' => 'standard', 'country' => 'US',
                'charges_enabled' => true, 'details_submitted' => true, 'capabilities' => ['card_payments' => 'active'],
                'requirements' => ['disabled_reason' => null, 'currently_due' => [], 'past_due' => [], 'eventually_due' => [], 'pending_verification' => []],
            ])
            ->on('GET', '/v1/country_specs/US', ['id' => 'US', 'object' => 'country_spec', 'supported_payment_currencies' => ['usd']]);

        $this->assertSame(0, Artisan::call('stripe:diagnose-currency', ['--store-hash' => self::STORE_HASH, '--currency' => 'USD', '--live' => true]));
        $report = json_decode(Artisan::output(), true);

        $this->assertSame('charges_disabled', $report['storedAccountStatus']['evaluation']);
        $this->assertSame('sandbox', $report['liveAccountStatus']['environmentQueried']);
        $this->assertSame('available', $report['liveAccountStatus']['evaluation']);
        $this->assertTrue($report['storedSnapshotStale']);
        $this->assertStringNotContainsString('acct_', Artisan::output());
        // Read-only: the stored snapshot is unchanged.
        $this->assertFalse(\App\Models\StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('USD')->first()->account_status['chargesEnabled']);
    }

    public static function inconsistentGbpRecords(): array
    {
        return [
            // Central GBP account, but the tenant GBP row was saved under another store ID.
            'tenant row under another store ID' => ['tenant_under_other_store'],
            // Tenant row still connected, central GBP account deactivated.
            'central account inactive' => ['central_inactive'],
            // Both exist but are in different environments.
            'environment mismatch' => ['livemode_mismatch'],
        ];
    }

    /**
     * Issue 2: GET /api/dashboard/payment-settings?currency=GBP failed with
     * "Unable to retrieve payment methods." because inconsistent GBP Stripe
     * records made the resolver throw. GBP Stripe is now reported unavailable
     * with the reason; the listing, USD and the storefront are unaffected.
     *
     * @dataProvider inconsistentGbpRecords
     */
    public function test_inconsistent_gbp_stripe_records_do_not_break_the_gbp_listing_or_usd(string $state): void
    {
        $this->productionUsdStripeState(true, true);
        $this->offlineUsdMethods();
        DB::connection('tenant')->table('currencies')->insert([
            'store_id' => self::STORE_ID, 'code' => 'GBP', 'enabled' => true, 'is_default' => false, 'is_transactional' => true,
        ]);
        $this->gbpBankDeposit();
        $this->currencyConnection('GBP', 'acct_gbp_prod', true, true, ['payment_methods' => ['card' => true]]);
        match ($state) {
            'tenant_under_other_store' => \App\Models\StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('GBP')->update(['store_id' => 2]),
            'central_inactive' => DB::connection('central')->table('stripe_currency_accounts')->where('currency', 'GBP')->update(['is_active' => false]),
            'livemode_mismatch' => DB::connection('central')->table('stripe_currency_accounts')->where('currency', 'GBP')->update(['livemode' => true]),
        };
        \Illuminate\Support\Facades\Log::spy();
        $headers = ['X-Store-Hash' => self::STORE_HASH];

        $gbp = $this->dashboard()->getJson('/api/dashboard/payment-settings?currency=GBP', $headers)
            ->assertOk()->assertJsonPath('status', true);
        $stripe = collect($gbp->json('data.online'))->firstWhere('methodCode', 'stripe');
        $this->assertFalse($stripe['isEnabled']);
        $this->assertFalse($stripe['connection']['connected']);
        $this->assertSame('connection_inconsistent', $stripe['connection']['error']);
        $this->assertSame('connection_inconsistent', $stripe['storefrontAvailability']['unavailableReason']);
        $this->assertContains('bank_deposit', array_column($gbp->json('data.offline'), 'methodCode'));
        \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')
            ->withArgs(fn ($message, $context = []) => str_contains($message, 'inconsistent')
                && ($context['currency'] ?? null) === 'GBP'
                && !str_contains(json_encode($context), 'acct_'));

        // The storefront and Stripe settings endpoint for GBP also answer.
        $this->assertSame(['bank_deposit'], array_column($this->storefrontStripe('GBP')->json('data.paymentMethods'), 'methodCode'));
        $this->dashboard()->getJson('/api/dashboard/payment-settings/stripe/configuration?currency=GBP', $headers)
            ->assertOk()->assertJsonPath('data.isEnabled', false);

        // USD is unaffected.
        $usd = collect($this->dashboard()->getJson('/api/dashboard/payment-settings?currency=USD', $headers)
            ->assertOk()->json('data.online'))->firstWhere('methodCode', 'stripe');
        $this->assertTrue($usd['isEnabled']);
        $this->assertTrue($usd['storefrontAvailability']['isAvailable']);
        $this->assertContains('stripe', array_column($this->storefrontStripe('USD', 'US')->json('data.paymentMethods'), 'methodCode'));
    }

    public function test_gbp_listing_without_any_gbp_stripe_setup_reports_not_configured(): void
    {
        $this->productionUsdStripeState(true, true);
        DB::connection('tenant')->table('currencies')->insert([
            'store_id' => self::STORE_ID, 'code' => 'GBP', 'enabled' => true, 'is_default' => false, 'is_transactional' => true,
        ]);

        $stripe = collect($this->dashboard()->getJson('/api/dashboard/payment-settings?currency=GBP', ['X-Store-Hash' => self::STORE_HASH])
            ->assertOk()->json('data.online'))->firstWhere('methodCode', 'stripe');

        // A missing configuration is never reported as a connection.
        $this->assertFalse($stripe['isEnabled']);
        $this->assertFalse($stripe['isConfigured']);
        $this->assertFalse($stripe['connection']['connected']);
        $this->assertNull($stripe['connection']['error']);
        $this->assertFalse($stripe['storefrontAvailability']['isAvailable']);
    }

    public static function offlineMethodConfigurations(): array
    {
        return [
            'bank deposit' => ['bank_deposit', 'accountInformation'],
            'cash on delivery' => ['cash_on_delivery', 'deliveryInformation'],
            'check' => ['check', 'paymentInformation'],
            'money order' => ['money_order', 'paymentInformation'],
            'pay in store' => ['pay_in_store', 'paymentInformation'],
        ];
    }

    /**
     * Central activation rule: saving a valid configuration enables the
     * method; an empty one does not; a manual disable sticks.
     *
     * @dataProvider offlineMethodConfigurations
     */
    public function test_saving_valid_offline_configuration_enables_the_method_and_invalid_does_not(string $code, string $field): void
    {
        $this->method($code, false, false, [], [], null, ['*']);
        $headers = ['X-Store-Hash' => self::STORE_HASH];
        $url = "/api/dashboard/payment-settings/{$code}";

        // Empty configuration: saved, not enabled.
        $this->dashboard()->postJson($url, ['configuration' => [$field => '   ']], $headers)->assertOk()
            ->assertJsonPath('data.isEnabled', false)->assertJsonPath('data.isConfigured', false);

        // Valid store-wide configuration: enabled, and persisted.
        $this->dashboard()->postJson($url, ['configuration' => [$field => 'Pay us here']], $headers)->assertOk()
            ->assertJsonPath('data.isEnabled', true)->assertJsonPath('data.isConfigured', true);
        $this->dashboard()->getJson($url, $headers)->assertOk()
            ->assertJsonPath('data.isEnabled', true)->assertJsonPath('data.isConfigured', true);

        // Per currency: a first incomplete save, then a valid one, enables it.
        $this->dashboard()->postJson($url, ['currency' => 'USD', 'configuration' => [$field => '']], $headers)->assertOk()
            ->assertJsonPath('data.isEnabled', false);
        $this->dashboard()->postJson($url, ['currency' => 'USD', 'configuration' => [$field => 'USD details']], $headers)->assertOk()
            ->assertJsonPath('data.isEnabled', true)->assertJsonPath('data.isConfigured', true);
        $this->dashboard()->getJson("{$url}?currency=USD", $headers)->assertOk()
            ->assertJsonPath('data.isEnabled', true)->assertJsonPath('data.isConfigured', true);

        // A manual disable remains in effect.
        $this->dashboard()->patchJson("{$url}/disable", ['currency' => 'USD'], $headers)->assertOk();
        $this->dashboard()->getJson("{$url}?currency=USD", $headers)->assertOk()->assertJsonPath('data.isEnabled', false);
        $this->dashboard()->patchJson("{$url}/disable", [], $headers)->assertOk();
        $this->dashboard()->getJson($url, $headers)->assertOk()->assertJsonPath('data.isEnabled', false);
    }

    public function test_paypal_is_enabled_only_once_its_credentials_are_complete(): void
    {
        // PayPal's integration, with PayPal re-included in the defaults.
        config(['payment_methods.excludedDefaults' => []]);
        $this->method('paypal', false, false, [], [], null, ['*']);
        $headers = ['X-Store-Hash' => self::STORE_HASH];

        $this->dashboard()->postJson('/api/dashboard/payment-settings/paypal', ['credentials' => ['clientId' => 'client-id']], $headers)
            ->assertOk()->assertJsonPath('data.isEnabled', false)->assertJsonPath('data.isConfigured', false);
        $this->dashboard()->postJson('/api/dashboard/payment-settings/paypal', ['credentials' => ['clientSecret' => 'client-secret']], $headers)
            ->assertOk()->assertJsonPath('data.isEnabled', true)->assertJsonPath('data.isConfigured', true);
        $this->dashboard()->getJson('/api/dashboard/payment-settings/paypal', $headers)
            ->assertOk()->assertJsonPath('data.isEnabled', true)->assertJsonPath('data.hasCredentials', true)
            ->assertDontSee('client-secret');
    }

    /**
     * Saving settings uses the same activation rule as connecting
     * (activationReadiness): a chargeable account, or a verified TEST
     * account Stripe has not enabled for charges yet, is configured and
     * enabled; an unverified account or a LIVE account that cannot charge is
     * not. Checkout always needs a chargeable account (no platform fallback).
     */
    public function test_stripe_settings_save_activates_only_when_the_account_can_charge_in_that_currency(): void
    {
        $this->configureStripeConnectPlatform();
        $this->method('stripe', false, false, ['currencySettings' => []], [], null, ['*']);
        $headers = ['X-Store-Hash' => self::STORE_HASH];
        $save = fn () => $this->dashboard()->postJson('/api/dashboard/payment-settings/stripe', [
            'currency' => 'USD',
            'configuration' => ['transactionType' => 'authorize_capture', 'paymentMethods' => ['card' => true]],
        ], $headers)->assertOk();
        $setStatus = fn (?array $status) => \App\Models\StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('USD')
            ->update(['account_status' => $status === null ? null : json_encode($status)]);

        // No connected account: saved, not configured (credentials are not enough either).
        $save()->assertJsonPath('data.isEnabled', false)->assertJsonPath('data.isConfigured', false);

        // Connected TEST account whose status Stripe never confirmed: not configured.
        $this->currencyConnection('USD', 'acct_usd_save', false, false, []);
        $setStatus(null);
        $save()->assertJsonPath('data.isEnabled', false)->assertJsonPath('data.isConfigured', false);

        // Verified TEST account Stripe has not enabled for charges yet:
        // configured and enabled, but checkout stays unavailable.
        $setStatus(['chargesEnabled' => false, 'cardPayments' => 'inactive', 'supportedCurrencies' => ['USD']]);
        $save()->assertJsonPath('data.isEnabled', true)->assertJsonPath('data.isConfigured', true);
        try {
            app(\App\Services\StripeConnectAccountResolver::class)->optionsForRequest($this->storefrontRequest(), true, 'USD');
            $this->fail('A test account that cannot charge must not produce checkout options.');
        } catch (\App\Exceptions\StripeAccountUnavailableException $e) {
            $this->assertSame('charges_disabled', $e->reason);
        }

        // Account that does not support the currency: never configured.
        $setStatus(['chargesEnabled' => true, 'cardPayments' => 'active', 'supportedCurrencies' => ['GBP']]);
        $save()->assertJsonPath('data.isEnabled', false)->assertJsonPath('data.isConfigured', false);

        // LIVE account Stripe has not enabled for charges: not configured.
        \App\Models\StoreStripeCurrencyConnection::query()->delete();
        DB::connection('central')->table('stripe_currency_accounts')->delete();
        $this->currencyConnection('USD', 'acct_usd_save_live', false, false, [], true);
        $setStatus(['chargesEnabled' => false, 'cardPayments' => 'inactive', 'supportedCurrencies' => ['USD']]);
        $save()->assertJsonPath('data.isEnabled', false)->assertJsonPath('data.isConfigured', false);

        // Stripe confirms the account can charge USD: configured and enabled.
        \App\Models\StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('USD')
            ->update(['account_status' => json_encode($this->verifiedStatus('USD'))]);
        $save()->assertJsonPath('data.isEnabled', true)->assertJsonPath('data.isConfigured', true);
        $this->dashboard()->getJson('/api/dashboard/payment-settings/stripe?currency=USD', $headers)
            ->assertOk()->assertJsonPath('data.isEnabled', true)->assertJsonPath('data.isConfigured', true);
    }

    private function offlineUsdMethods(): void
    {
        foreach (['bank_deposit', 'cash_on_delivery'] as $code) {
            $this->method($code, true, true, ['currencySettings' => ['USD' => [
                'isEnabled' => true, 'isConfigured' => true,
                'available_countries' => ['all_countries' => true, 'countries' => []],
            ]]], [], null, ['*']);
        }
    }

    public function test_platform_mode_settings_do_not_require_a_connected_account_record(): void
    {
        $this->productionUsdStripeState(false, true);
        // Platform mode charges the platform account: no connection records.
        \App\Models\StoreStripeCurrencyConnection::query()->delete();
        DB::connection('central')->table('stripe_currency_accounts')->delete();

        $resolved = app(StripePaymentSettingsResolver::class)->resolve(self::STORE_ID, 'USD');
        $this->assertTrue($resolved['active']);
        $this->assertSame('sandbox', $resolved['environment']);
        $this->assertSame('authorize_capture', $resolved['settings']['transactionType']);
        $this->storefrontStripe('USD', 'US')
            ->assertJsonPath('data.paymentMethods.0.methodCode', 'stripe')
            ->assertJsonPath('data.paymentMethods.0.stripeAccountMode', 'platform')
            ->assertJsonPath('data.paymentMethods.0.stripeAccountId', null);

        // Without a platform key there is nothing to charge with.
        config(['services.stripe.key' => null]);
        $this->assertSame('stripe_platform_not_configured', app(StripePaymentSettingsResolver::class)->resolve(self::STORE_ID, 'USD')['reason']);
    }

    public function test_diagnose_command_reports_each_check_without_account_ids(): void
    {
        $this->productionUsdStripeState(true, true);

        $exitCode = Artisan::call('stripe:diagnose-currency', ['--store-hash' => self::STORE_HASH, '--currency' => 'USD']);
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        foreach ([
            '"parentIsEnabled": false',
            '"currencyEntryIsEnabled": true',
            '"credentialsAccountMatchesRow": true',
            '"activeMatchesTenantAccount": true',
            '"resolvedActive": true',
        ] as $expected) {
            $this->assertStringContainsString($expected, $output);
        }
        $this->assertStringNotContainsString('acct_', $output);
        $this->assertStringNotContainsString('test-token', $output);
        // Read-only: nothing was written.
        $this->assertFalse((bool) StorePaymentMethod::forStore(self::STORE_ID)->where('method_code', 'stripe')->value('is_enabled'));
    }

    private function productionUsdStripeState(bool $connect, bool $dynamic): void
    {
        config([
            'services.stripe.connect.connect_enabled' => $connect,
            'services.stripe.connect.dynamic_settings_enabled' => $dynamic,
            'services.stripe.key' => 'pk_test_legacy_platform',
            'services.stripe.connect.sandbox.key' => 'pk_test_platform',
            'services.stripe.connect.sandbox.secret' => 'sk_test_platform',
            'services.stripe.connect.sandbox.client_id' => 'ca_sandbox',
        ]);
        // Parent flags 0; USD currency settings enabled and configured.
        $this->method('stripe', false, false, ['currencySettings' => ['USD' => [
            'isEnabled' => true, 'isConfigured' => true,
            'transaction_type' => 'authorize_capture', 'stripe_link_enabled' => true,
            'payment_methods' => ['card' => true, 'link' => true, 'apple_pay' => true, 'google_pay' => true],
            'available_countries' => ['all_countries' => true, 'countries' => []],
        ]]], [], null, ['*']);
        // Tenant connection + central account (store_id = legacy store ID).
        $this->currencyConnection('USD', 'acct_usd_prod', true, true, [
            'transaction_type' => 'authorize_capture',
            'payment_methods' => ['card' => true],
        ]);
    }

    public static function stripeModes(): array
    {
        return [
            'legacy platform mode' => [false, false],
            'dynamic connected-account mode' => [true, true],
        ];
    }

    /** What the OAuth callback persists for a currency (verified account). */
    private function stripeOauthCallback(string $currency, string $accountId): void
    {
        app(\App\Services\StripeCurrencyConnectionService::class)->connect(self::STORE_ID, $currency, [
            'stripe_user_id' => $accountId, 'access_token' => 'tok-' . $accountId, 'livemode' => false,
        ], $this->verifiedStatus($currency));
    }

    /** Storefront list for each currency equals the dashboard paymentProviders. */
    private function assertStorefrontMatchesDashboard(array $expected): void
    {
        $dashboard = $this->dashboardCurrencies();
        foreach ($expected as $currency => $codes) {
            $storefront = array_column($this->storefrontStripe($currency, 'US')->json('data.paymentMethods'), 'methodCode');
            $this->assertSame($codes, $storefront, "storefront {$currency}");
            $this->assertSame($codes, array_column($this->providersFor($dashboard, $currency), 'methodCode'), "dashboard {$currency}");
        }
    }

    /**
     * Default deployment flags (STRIPE_CONNECT_ENABLED=false,
     * STRIPE_DYNAMIC_SETTINGS_ENABLED=false): checkout charges USD through
     * the platform account with default Stripe settings, so an enabled,
     * OAuth-connected Stripe record must be listed for USD.
     */
    public function test_currency_providers_include_enabled_stripe_in_legacy_platform_mode(): void
    {
        config([
            'services.stripe.connect.connect_enabled' => false,
            'services.stripe.connect.dynamic_settings_enabled' => false,
            'services.stripe.key' => 'pk_test_legacy_platform',
            'services.stripe.connect.sandbox.secret' => 'sk_test_platform',
            'services.stripe.connect.sandbox.client_id' => 'ca_sandbox',
        ]);
        $this->additionalCurrencies();
        $this->gbpBankDeposit();
        $this->method('stripe', false, false, [], [], null, ['*']);
        $this->legacyStripeOauth('acct_legacy_usd');

        $response = $this->dashboardCurrencies();
        $stripe = [['methodCode' => 'stripe', 'displayName' => 'Stripe', 'category' => 'online']];
        foreach (['USD', 'PKR', 'EUR'] as $currency) {
            $this->assertSame($stripe, $this->providersFor($response, $currency), $currency);
        }
        $this->assertSame(['bank_deposit'], array_column($this->providersFor($response, 'GBP'), 'methodCode'));
        $this->assertSame([], $this->providersFor($response, 'ZAR'));
        $response->assertDontSee('acct_legacy_usd')->assertDontSee('pk_test_legacy_platform');

        // The same eligibility drives the storefront checkout list.
        $this->storefrontStripe('USD')
            ->assertJsonPath('data.paymentMethods.0.methodCode', 'stripe')
            ->assertJsonPath('data.paymentMethods.0.stripeAccountMode', 'platform')
            ->assertJsonPath('data.paymentMethods.0.paymentOptions', [
                'card' => true, 'applePay' => false, 'googlePay' => false, 'link' => false, 'adaptivePricing' => false,
            ]);

        // Disabling Stripe removes it from USD and the display-only currencies.
        Http::fake(['https://connect.stripe.com/oauth/deauthorize' => Http::response([], 200)]);
        $this->dashboard()
            ->patchJson('/api/dashboard/payment-settings/stripe/disable', [], ['X-Store-Hash' => self::STORE_HASH])
            ->assertOk();
        $response = $this->dashboardCurrencies();
        foreach (['USD', 'PKR', 'EUR', 'ZAR'] as $currency) {
            $this->assertSame([], $this->providersFor($response, $currency), $currency);
        }
        $this->assertSame(['bank_deposit'], array_column($this->providersFor($response, 'GBP'), 'methodCode'));

        // Reconnecting and enabling brings it back.
        $this->legacyStripeOauth('acct_legacy_usd_again');
        $response = $this->dashboardCurrencies();
        foreach (['USD', 'PKR', 'EUR'] as $currency) {
            $this->assertSame($stripe, $this->providersFor($response, $currency), $currency);
        }

        // A record that is connected but switched off is excluded.
        app(\App\Services\PaymentSettingsService::class)->disableCurrency(self::STORE_ID, 'stripe', 'USD');
        $response = $this->dashboardCurrencies();
        foreach (['USD', 'PKR', 'EUR'] as $currency) {
            $this->assertSame([], $this->providersFor($response, $currency), $currency);
        }
    }

    /** Stripe Connect on, dynamic settings off: per-currency accounts, default settings. */
    public function test_currency_providers_include_connected_stripe_when_dynamic_settings_are_off(): void
    {
        // Strict account checks (sandbox platform fallback off).
        config(['services.stripe.connect.sandbox_platform_fallback' => false]);
        config([
            'services.stripe.connect.connect_enabled' => true,
            'services.stripe.connect.dynamic_settings_enabled' => false,
            'services.stripe.connect.sandbox.key' => 'pk_test_platform',
            'services.stripe.connect.sandbox.secret' => 'sk_test_platform',
            'services.stripe.connect.sandbox.client_id' => 'ca_sandbox',
        ]);
        $this->additionalCurrencies();
        $this->method('stripe', false, false, [], [], null, ['*']);
        $service = app(\App\Services\StripeCurrencyConnectionService::class);
        $headers = ['X-Store-Hash' => self::STORE_HASH];

        // Connecting an account Stripe has verified for USD activates USD only.
        $service->connect(self::STORE_ID, 'USD', [
            'stripe_user_id' => 'acct_usd_connect', 'access_token' => 'usd-token', 'livemode' => false,
        ], $this->verifiedStatus('USD'));
        // GBP's account cannot charge yet: connected but not activated.
        $service->connect(self::STORE_ID, 'GBP', [
            'stripe_user_id' => 'acct_gbp_connect', 'access_token' => 'gbp-token', 'livemode' => false,
        ], ['chargesEnabled' => false, 'cardPayments' => 'inactive', 'supportedCurrencies' => ['GBP']]);
        $response = $this->dashboardCurrencies();
        foreach (['USD', 'PKR', 'EUR'] as $currency) {
            $this->assertSame(['stripe'], array_column($this->providersFor($response, $currency), 'methodCode'), $currency);
        }
        $this->assertSame([], $this->providersFor($response, 'GBP'));
        $this->assertSame([], $this->providersFor($response, 'ZAR'));

        // GBP is listed once Stripe verifies its account (status refresh).
        app(\App\Services\StripeCurrencyConnectionService::class)
            ->recordAccountStatus(self::STORE_ID, 'acct_gbp_connect', $this->verifiedStatus('GBP'));
        $this->assertSame(['stripe'], array_column($this->providersFor($this->dashboardCurrencies(), 'GBP'), 'methodCode'));
        $this->assertNotNull($headers);

        // An account that cannot charge stays excluded.
        \App\Models\StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('GBP')
            ->update(['account_status' => json_encode(['chargesEnabled' => false])]);
        $this->assertSame([], $this->providersFor($this->dashboardCurrencies(), 'GBP'));

        // Disabling USD removes it from USD and the display-only currencies.
        Http::fake(['https://connect.stripe.com/oauth/deauthorize' => Http::response([], 200)]);
        $this->dashboard()
            ->patchJson('/api/dashboard/payment-settings/stripe/disable', ['currency' => 'USD'], $headers)
            ->assertOk();
        $response = $this->dashboardCurrencies();
        foreach (['USD', 'PKR', 'EUR', 'ZAR'] as $currency) {
            $this->assertSame([], $this->providersFor($response, $currency), $currency);
        }
    }

    private function additionalCurrencies(): void
    {
        foreach ([['PKR', false], ['EUR', false], ['GBP', true], ['ZAR', true]] as [$code, $transactional]) {
            DB::connection('tenant')->table('currencies')->insert([
                'store_id' => self::STORE_ID, 'code' => $code, 'enabled' => true,
                'is_default' => false, 'is_transactional' => $transactional,
            ]);
        }
    }

    private function gbpBankDeposit(): void
    {
        $this->method('bank_deposit', false, false, [
            'currencySettings' => [
                'GBP' => ['isEnabled' => true, 'isConfigured' => true, 'account_information' => 'GBP bank'],
            ],
        ], [], null, ['*']);
    }

    /** What the legacy store-wide OAuth callback persisted (tenant + central). */
    private function legacyStripeOauth(string $accountId): void
    {
        app(\App\Services\PaymentSettingsService::class)->connectStripeAccount(self::STORE_ID, [
            'stripe_user_id' => $accountId, 'access_token' => 'tok-' . $accountId, 'livemode' => false,
        ]);
        DB::connection('central')->table('stores')->where('store_hash', self::STORE_HASH)->update([
            'stripe_account_id' => $accountId, 'stripe_livemode' => false,
        ]);
    }

    /**
     * USD default; PKR and EUR display-only; GBP transactional with its own
     * Stripe account and bank deposit; ZAR transactional with nothing set up.
     */
    private function currencyProvidersScenario(): void
    {
        $this->configureStripeConnectPlatform();
        foreach ([['PKR', false], ['EUR', false], ['GBP', true], ['ZAR', true]] as [$code, $transactional]) {
            DB::connection('tenant')->table('currencies')->insert([
                'store_id' => self::STORE_ID, 'code' => $code, 'enabled' => true,
                'is_default' => false, 'is_transactional' => $transactional,
            ]);
        }

        $card = ['payment_methods' => ['card' => true]];
        $this->method('stripe', true, true, [
            'currencySettings' => [
                'USD' => ['isEnabled' => true, 'isConfigured' => true] + $card,
                'GBP' => ['isEnabled' => true, 'isConfigured' => true] + $card,
            ],
        ], [], null, ['*']);
        $this->currencyConnection('USD', 'acct_usd_default', true, true, $card);
        $this->currencyConnection('GBP', 'acct_gbp_own', true, true, $card);

        // Store-wide (legacy) offline setup: the default currency's provider.
        $this->method('cash_on_delivery', true, true, ['delivery_information' => 'Pay on delivery'], [], null, ['*']);
        // Configured for GBP only.
        $this->method('bank_deposit', false, false, [
            'currencySettings' => [
                'GBP' => ['isEnabled' => true, 'isConfigured' => true, 'account_information' => 'GBP bank'],
            ],
        ], [], null, ['*']);
        // Disabled, incomplete and unverifiable providers.
        $this->method('check', false, true, ['payment_information' => 'Disabled'], [], null, ['*']);
        $this->method('paypal', true, true, [], ['client_id' => 'x', 'client_secret' => 'y'], null, ['*']);
        // Another tenant store's enabled provider.
        $this->method('money_order', true, true, ['payment_information' => 'Other store'], [], null, ['*'], 11);
    }

    private function dashboardCurrencies()
    {
        return $this->dashboard()
            ->getJson('/api/dashboard/currencies', ['X-Store-Hash' => self::STORE_HASH])
            ->assertOk()
            ->assertJsonPath('status', true);
    }

    private function providersFor($response, string $code): array
    {
        $currencies = array_merge([$response->json('data.default')], $response->json('data.additional'));
        foreach ($currencies as $currency) {
            if ($currency['code'] === $code) {
                $this->assertArrayHasKey('paymentProviders', $currency);

                return $currency['paymentProviders'];
            }
        }
        $this->fail("Currency {$code} is missing from the response.");
    }

    private function configureStripeConnectPlatform(): void
    {
        config([
            'services.stripe.connect.dynamic_settings_enabled' => true,
            'services.stripe.connect.sandbox.key' => 'pk_test_platform',
            'services.stripe.connect.sandbox.secret' => 'sk_test_platform',
            'services.stripe.connect.sandbox.client_id' => 'ca_sandbox',
        ]);
    }

    private function storefrontStripe(string $currency, ?string $country = null)
    {
        $query = 'currency=' . $currency . ($country !== null ? '&country=' . $country : '');

        return $this->withMiddleware()
            ->getJson('/api/web/payment-methods?' . $query, ['X-Store-Hash' => self::STORE_HASH])
            ->assertOk();
    }

    private function storefrontRequest(): \Illuminate\Http\Request
    {
        $request = \Illuminate\Http\Request::create('/api/web/payment-methods');
        $request->attributes->set('resolved_store', DB::connection('central')->table('stores')
            ->where('store_hash', self::STORE_HASH)->first());

        return $request;
    }

    private function historicalStripePayment(string $accountId, string $currency): int
    {
        Schema::connection('tenant')->create('orders', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('store_id'); $table->string('currency_code'); $table->softDeletes();
        });
        Schema::connection('tenant')->create('payments', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('order_id'); $table->string('stripe_session_id')->nullable();
            $table->string('stripe_account_id')->nullable(); $table->boolean('stripe_livemode')->nullable();
            $table->char('stripe_currency', 3)->nullable(); $table->string('payment_status')->default('authorized');
            $table->decimal('amount', 12, 2)->default(0); $table->timestamps();
        });
        $orderId = DB::connection('tenant')->table('orders')->insertGetId([
            'store_id' => self::STORE_ID, 'currency_code' => $currency,
        ]);

        return \App\Models\Payment::create([
            'order_id' => $orderId, 'stripe_session_id' => 'pi_historical', 'stripe_account_id' => $accountId,
            'stripe_livemode' => false, 'stripe_currency' => $currency, 'payment_status' => 'captured', 'amount' => 25,
        ])->id;
    }

    public function test_stripe_oauth_callback_persists_account_and_rejects_duplicate_code_exchange(): void
    {
        $method = $this->method('stripe', false, false);
        config([
            'services.stripe.connect.sandbox.secret' => 'sk_test_platform_secret',
            'services.stripe.connect.sandbox.client_id' => 'ca_test_platform',
            'app.dashboard_url' => '',
        ]);
        $state = 'new-callback-state-value';
        $this->cacheStripeState($state, self::STORE_HASH, 'sandbox');
        Http::fake([
            'https://connect.stripe.com/oauth/token' => Http::response([
                'stripe_user_id' => 'acct_fresh_test',
                'access_token' => 'tok_fresh_oauth_secret',
                'refresh_token' => 'rt_fresh_oauth_secret',
                'livemode' => false,
                'stripe_publishable_key' => 'pk_test_public',
                'scope' => 'read_write',
                'token_type' => 'bearer',
            ], 200),
        ]);
        Log::spy();

        $this->getJson('/api/web/stripe/connect/callback?code=fresh_mock_authorization_code&state=' . $state)
            ->assertOk()
            ->assertJsonPath('status', true);

        Http::assertSent(function ($request): bool {
            return $request->url() === 'https://connect.stripe.com/oauth/token'
                && $request['client_secret'] === 'sk_test_platform_secret'
                && $request['grant_type'] === 'authorization_code'
                && $request['code'] === 'fresh_mock_authorization_code';
        });

        $this->assertSame(
            'acct_fresh_test',
            DB::connection('central')->table('stores')
                ->where('store_hash', self::STORE_HASH)
                ->value('stripe_account_id')
        );
        $this->assertFalse((bool) DB::connection('central')->table('stores')
            ->where('store_hash', self::STORE_HASH)
            ->value('stripe_livemode'));
        $credentials = \App\Models\StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('USD')->first()->credentials;
        $this->assertSame('acct_fresh_test', $credentials['stripe_user_id']);
        $this->assertSame('tok_fresh_oauth_secret', $credentials['access_token']);
        $this->assertSame('rt_fresh_oauth_secret', $credentials['refresh_token']);
        $settingsService = app(\App\Services\PaymentSettingsService::class);
        foreach ([null, 'GBP'] as $currency) {
            $connectedOnlySettings = $settingsService
                ->getEffectiveSettings($method->fresh(), $currency);
            $this->assertFalse($connectedOnlySettings['isEnabled']);
            $this->assertFalse($connectedOnlySettings['isConfigured']);
        }

        $this->getJson('/api/web/stripe/connect/callback?code=fresh_mock_authorization_code&state=' . $state)
            ->assertStatus(400)
            ->assertJsonPath('message', 'Invalid or expired Stripe connection state.');
        Http::assertSentCount(1);

        Log::shouldHaveReceived('info')->with(
            'Stripe Connect callback stage',
            Mockery::on(function (array $context): bool {
                $encoded = json_encode($context);

                return ($context['stage'] ?? null) === 'connection_persisted'
                    && !str_contains($encoded, 'fresh_mock_authorization_code')
                    && !str_contains($encoded, 'tok_fresh_oauth_secret')
                    && !str_contains($encoded, 'rt_fresh_oauth_secret')
                    && !str_contains($encoded, 'sk_test_platform_secret');
            })
        );
    }

    public function test_concurrent_stripe_oauth_callback_delivery_claims_state_before_exchange(): void
    {
        $this->method('stripe', false, false);
        config([
            'services.stripe.connect.sandbox.secret' => 'sk_test_platform_secret',
            'services.stripe.connect.sandbox.client_id' => 'ca_test_platform',
            'app.dashboard_url' => '',
        ]);
        $state = 'concurrent-callback-state';
        $authorizationCode = 'concurrent_mock_authorization_code';
        $this->cacheStripeState($state, self::STORE_HASH, 'sandbox');

        $duplicateResponse = null;
        Http::fake(function ($request) use ($state, $authorizationCode, &$duplicateResponse) {
            $duplicateResponse = $this->getJson(
                '/api/web/stripe/connect/callback?code=' . $authorizationCode . '&state=' . $state
            );

            return Http::response([
                'stripe_user_id' => 'acct_concurrent_test',
                'access_token' => 'tok_concurrent_secret',
                'refresh_token' => 'rt_concurrent_secret',
                'livemode' => false,
            ], 200);
        });

        $this->getJson(
            '/api/web/stripe/connect/callback?code=' . $authorizationCode . '&state=' . $state
        )->assertOk()->assertJsonPath('status', true);

        $this->assertNotNull($duplicateResponse);
        $this->assertSame(400, $duplicateResponse->status());
        $duplicateResponse->assertJsonPath('message', 'Invalid or expired Stripe connection state.');
        Http::assertSentCount(1);
    }

    public function test_stripe_oauth_callback_validates_state_and_handles_provider_errors_safely(): void
    {
        config([
            'services.stripe.connect.sandbox.secret' => 'sk_test_platform_secret',
            'services.stripe.connect.sandbox.client_id' => 'ca_test_platform',
            'services.stripe.connect.sandbox.redirect_uri' => 'https://sandbox.example.test/api/web/stripe/connect/callback',
            'services.stripe.connect.live.secret' => 'sk_live_platform_secret',
            'services.stripe.connect.live.client_id' => 'ca_live_platform',
            'services.stripe.connect.live.redirect_uri' => 'https://live.example.test/api/web/stripe/connect/callback',
        ]);

        config(['app.dashboard_url' => self::DASHBOARD]);

        $this->get('/api/web/stripe/connect/callback?code=fresh_mock_code')
            ->assertRedirect(self::STRIPE_PAGE . '?stripe_status=expired');

        $this->cacheStripeState('error-flow-state', self::STORE_HASH, 'sandbox');
        $this->get('/api/web/stripe/connect/callback?error=access_denied&state=error-flow-state')
            ->assertRedirect(self::STRIPE_PAGE . '?stripe_status=cancelled&currency=USD');

        $this->cacheStripeState('missing-code-state', self::STORE_HASH, 'sandbox');
        $this->get('/api/web/stripe/connect/callback?state=missing-code-state')
            ->assertRedirect(self::STRIPE_PAGE . '?stripe_status=error&currency=USD');

        $this->get('/api/web/stripe/connect/callback?code=fresh_mock_code&state=expired-or-mismatched-state')
            ->assertRedirect(self::STRIPE_PAGE . '?stripe_status=expired');
        Http::assertNothingSent();

        // Without a configured dashboard URL (API clients) the JSON response is kept.
        config(['app.dashboard_url' => '']);
        $this->getJson('/api/web/stripe/connect/callback?code=fresh_mock_code')
            ->assertStatus(400)
            ->assertJsonPath('message', 'Stripe authorization state is missing or invalid.')
            ->assertJsonPath('stripeStatus', 'expired');
    }

    /**
     * Blank Stripe TEST account (onboarding skipped, charges not enabled)
     * connected through OAuth - including a reconnect after the currency
     * was disabled from the dashboard: the account is connected, but Stripe
     * stays unavailable (never the platform account), and the dashboard and
     * storefront agree.
     *
     * @dataProvider oauthCurrencies
     */
    public function test_blank_test_account_oauth_connects_but_stripe_stays_unavailable_without_platform_fallback(string $currency): void
    {
        $this->oauthCallbackSetup();
        DB::connection('tenant')->table('currencies')->where('code', 'EUR')->update(['is_transactional' => true]);
        $this->method('stripe', false, false, ['currencySettings' => []], [], null, ['*']);
        $headers = ['X-Store-Hash' => self::STORE_HASH];
        $account = 'acct_blank_' . strtolower($currency);
        $this->stripeApi->on('GET', "/v1/accounts/{$account}", [
            'id' => $account, 'object' => 'account', 'country' => 'US', 'charges_enabled' => false,
            'details_submitted' => false, 'capabilities' => ['card_payments' => 'inactive'],
        ]);
        Http::fake([
            'https://connect.stripe.com/oauth/token' => Http::response(['stripe_user_id' => $account, 'access_token' => 'tok_blank', 'livemode' => false]),
            'https://connect.stripe.com/oauth/deauthorize' => Http::response([]),
        ]);
        $connect = function (string $state) use ($currency) {
            $this->cacheStripeState($state, self::STORE_HASH, 'sandbox', $currency);
            $this->get("/api/web/stripe/connect/callback?code=c&state={$state}")
                ->assertRedirect(self::STRIPE_PAGE . "?stripe_status=success&currency={$currency}");
        };
        $assertConnectedButUnavailable = function () use ($currency, $headers, $account) {
            $dashboard = collect($this->dashboard()->getJson("/api/dashboard/payment-settings?currency={$currency}", $headers)
                ->assertOk()->json('data.online'))->firstWhere('methodCode', 'stripe');
            $this->assertTrue($dashboard['connection']['connected']);
            $this->assertSame($account, $dashboard['connection']['accountId']);
            $this->assertFalse($dashboard['storefrontAvailability']['isAvailable']);

            $this->assertNotContains('stripe', array_column($this->storefrontStripe($currency)->json('data.paymentMethods'), 'methodCode'));
        };

        $connect('first');
        $assertConnectedButUnavailable();

        // Disabled from the dashboard, then connected again through OAuth.
        $this->dashboard()->patchJson('/api/dashboard/payment-settings/stripe/disable', ['currency' => $currency], $headers)->assertOk()
            ->assertJsonPath('data.isEnabled', false);
        $connect('again');
        $assertConnectedButUnavailable();

        // Checkout: no options at all, never the platform TEST account.
        try {
            app(\App\Services\StripeConnectAccountResolver::class)->optionsForRequest($this->storefrontRequest(), true, $currency);
            $this->fail('A blank connected account must not produce checkout options.');
        } catch (\App\Exceptions\StripeAccountUnavailableException) {
        }

        // Other currencies are not connected or activated by this.
        foreach (array_diff(['USD', 'GBP', 'EUR'], [$currency]) as $other) {
            $this->assertNull(\App\Models\StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency($other)->first(), $other);
        }
    }

    /**
     * Regression (reported): a valid TEST account connected through OAuth
     * showed connected/hasCredentials but isEnabled/isConfigured false and
     * not_enabled_or_configured_for_currency. A successful connection of an
     * account that can charge enables and configures Stripe for that
     * currency only, and the dashboard and storefront show the connected
     * account in sandbox mode. Reconnecting the same account, and connecting
     * again after a disconnect, keep that behavior.
     */
    public function test_oauth_connected_chargeable_test_account_is_enabled_configured_and_offered(): void
    {
        $this->oauthCallbackSetup();
        $this->method('stripe', false, false, ['currencySettings' => []], [], null, ['*']);
        $headers = ['X-Store-Hash' => self::STORE_HASH];
        $account = 'acct_1RegressionUsd';
        $this->stripeAccountReadable($account, 'USD');
        Http::fake([
            'https://connect.stripe.com/oauth/token' => Http::response(['stripe_user_id' => $account, 'access_token' => 'tok_usd', 'livemode' => false]),
            'https://connect.stripe.com/oauth/deauthorize' => Http::response([]),
        ]);
        $connect = function (string $state) {
            $this->cacheStripeState($state, self::STORE_HASH, 'sandbox', 'USD');
            $this->get("/api/web/stripe/connect/callback?code=c&state={$state}")
                ->assertRedirect(self::STRIPE_PAGE . '?stripe_status=success&currency=USD');
        };
        $dashboard = fn () => collect($this->dashboard()->getJson('/api/dashboard/payment-settings?currency=USD', $headers)
            ->assertOk()->json('data.online'))->firstWhere('methodCode', 'stripe');
        $assertActive = function () use ($dashboard, $account) {
            $stripe = $dashboard();
            $this->assertSame([true, $account, false], [$stripe['connection']['connected'], $stripe['connection']['accountId'], $stripe['connection']['livemode']]);
            $this->assertSame([true, true, true], [$stripe['hasCredentials'], $stripe['isEnabled'], $stripe['isConfigured']]);
            $this->assertTrue($stripe['storefrontAvailability']['isAvailable']);
            $this->assertNull($stripe['storefrontAvailability']['unavailableReason']);
            $this->assertSame([$account, 'connect', 'sandbox'], [
                $stripe['storefrontAvailability']['stripeAccountId'], $stripe['storefrontAvailability']['stripeAccountMode'],
                $stripe['storefrontAvailability']['stripeEnvironment'],
            ]);

            $storefront = collect($this->storefrontStripe('USD')->json('data.paymentMethods'))->firstWhere('methodCode', 'stripe');
            $this->assertNotNull($storefront);
            $this->assertSame([$account, 'connect', 'sandbox', false, 'pk_test_platform'], [
                $storefront['stripeAccountId'], $storefront['stripeAccountMode'], $storefront['stripeEnvironment'],
                $storefront['sandboxPlatformFallback'], $storefront['publishableKey'],
            ]);
            $this->assertSame(['stripe_account' => $account], app(\App\Services\StripeConnectAccountResolver::class)
                ->optionsForRequest($this->storefrontRequest(), true, 'USD'));
        };

        $connect('first');
        $assertActive();
        // Only the connected currency is affected.
        $this->assertSame(['USD'], \App\Models\StoreStripeCurrencyConnection::pluck('currency')->all());
        $this->assertNotContains('stripe', array_column($this->storefrontStripe('GBP')->json('data.paymentMethods'), 'methodCode'));

        // Reconnecting the same, already connected account.
        $connect('again');
        $assertActive();

        // Disconnected: no longer enabled or offered. Connected again: active.
        app(\App\Services\StripeCurrencyConnectionService::class)->disconnect(self::STORE_ID, 'USD');
        $this->assertFalse($dashboard()['isEnabled']);
        $this->assertNotContains('stripe', array_column($this->storefrontStripe('USD')->json('data.paymentMethods'), 'methodCode'));
        $connect('after-disconnect');
        $assertActive();
    }

    /**
     * A TEST account Stripe verified but has not enabled for charges yet
     * (new or blank test account): the connection is enabled and configured
     * as before, but checkout stays unavailable with the real reason and is
     * never sent to the platform account. Once Stripe enables the account
     * (account.updated), the storefront offers it on the connected account.
     */
    public function test_oauth_connected_test_account_not_yet_charging_is_configured_but_never_charged_on_the_platform(): void
    {
        $this->oauthCallbackSetup();
        $this->method('stripe', false, false, ['currencySettings' => []], [], null, ['*']);
        $headers = ['X-Store-Hash' => self::STORE_HASH];
        $account = 'acct_test_not_charging';
        $this->stripeApi
            ->on('GET', "/v1/accounts/{$account}", [
                'id' => $account, 'object' => 'account', 'country' => 'US', 'charges_enabled' => false,
                'details_submitted' => false, 'capabilities' => ['card_payments' => 'inactive'],
            ])
            ->on('GET', '/v1/country_specs/US', ['id' => 'US', 'object' => 'country_spec', 'supported_payment_currencies' => ['usd']]);
        Http::fake(['https://connect.stripe.com/oauth/token' => Http::response(['stripe_user_id' => $account, 'access_token' => 'tok_t', 'livemode' => false])]);
        $this->cacheStripeState('state-not-charging', self::STORE_HASH, 'sandbox', 'USD');
        $this->get('/api/web/stripe/connect/callback?code=c&state=state-not-charging')
            ->assertRedirect(self::STRIPE_PAGE . '?stripe_status=success&currency=USD');
        $dashboard = fn () => collect($this->dashboard()->getJson('/api/dashboard/payment-settings?currency=USD', $headers)
            ->assertOk()->json('data.online'))->firstWhere('methodCode', 'stripe');

        $stripe = $dashboard();
        $this->assertSame([true, true, true, $account], [$stripe['hasCredentials'], $stripe['isEnabled'], $stripe['isConfigured'], $stripe['connection']['accountId']]);
        $this->assertFalse($stripe['storefrontAvailability']['isAvailable']);
        $this->assertSame('charges_disabled', $stripe['storefrontAvailability']['unavailableReason']);
        $this->assertNotContains('stripe', array_column($this->storefrontStripe('USD')->json('data.paymentMethods'), 'methodCode'));
        try {
            app(\App\Services\StripeConnectAccountResolver::class)->optionsForRequest($this->storefrontRequest(), true, 'USD');
            $this->fail('A test account that cannot charge must not produce checkout options.');
        } catch (\App\Exceptions\StripeAccountUnavailableException $e) {
            $this->assertSame('charges_disabled', $e->reason);
        }

        // Stripe enables the account (account.updated records the status).
        app(\App\Services\StripeCurrencyConnectionService::class)->recordAccountStatus(self::STORE_ID, $account, $this->verifiedStatus('USD'));
        $stripe = $dashboard();
        $this->assertTrue($stripe['storefrontAvailability']['isAvailable']);
        $this->assertSame([$account, 'connect', 'sandbox'], [
            $stripe['storefrontAvailability']['stripeAccountId'], $stripe['storefrontAvailability']['stripeAccountMode'],
            $stripe['storefrontAvailability']['stripeEnvironment'],
        ]);
        $this->assertSame($account, collect($this->storefrontStripe('USD')->json('data.paymentMethods'))
            ->firstWhere('methodCode', 'stripe')['stripeAccountId']);
    }

    /**
     * Stripe could not be read during OAuth: the connection is saved but not
     * enabled (unverified). The next payment-settings or storefront request
     * reads the account once (throttled); a valid account then activates
     * automatically. While Stripe stays unreadable it remains disabled.
     */
    public function test_oauth_connection_saved_without_account_status_activates_once_stripe_verifies_it(): void
    {
        $this->oauthCallbackSetup();
        $this->method('stripe', false, false, ['currencySettings' => []], [], null, ['*']);
        $headers = ['X-Store-Hash' => self::STORE_HASH];
        $account = 'acct_status_later';
        Http::fake(['https://connect.stripe.com/oauth/token' => Http::response(['stripe_user_id' => $account, 'access_token' => 'tok_l', 'livemode' => false])]);
        $this->cacheStripeState('state-later', self::STORE_HASH, 'sandbox', 'USD');
        // No Stripe route: the account read fails during the callback.
        $this->get('/api/web/stripe/connect/callback?code=c&state=state-later')
            ->assertRedirect(self::STRIPE_PAGE . '?stripe_status=success&currency=USD');
        $connection = fn () => \App\Models\StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('USD')->first();
        $this->assertNull($connection()->account_status);
        $this->assertFalse($connection()->is_enabled);

        // Still unreadable: stays disabled, nothing is enabled on a guess.
        $stripe = collect($this->dashboard()->getJson('/api/dashboard/payment-settings?currency=USD', $headers)
            ->assertOk()->json('data.online'))->firstWhere('methodCode', 'stripe');
        $this->assertSame([false, false], [$stripe['isEnabled'], $stripe['isConfigured']]);
        $this->assertNotContains('stripe', array_column($this->storefrontStripe('USD')->json('data.paymentMethods'), 'methodCode'));

        // Stripe readable again (after the throttle window): activated.
        Cache::flush();
        $this->stripeAccountReadable($account, 'USD');
        $stripe = collect($this->dashboard()->getJson('/api/dashboard/payment-settings?currency=USD', $headers)
            ->assertOk()->json('data.online'))->firstWhere('methodCode', 'stripe');
        $this->assertSame([true, true, true], [$stripe['isEnabled'], $stripe['isConfigured'], $stripe['storefrontAvailability']['isAvailable']]);
        $this->assertSame($account, $stripe['storefrontAvailability']['stripeAccountId']);
        $this->assertTrue($connection()->is_enabled);
        $this->assertTrue($connection()->account_status['chargesEnabled']);
    }

    public function test_ready_test_account_uses_connect_and_not_ready_live_or_disabled_fallback_stays_pending(): void
    {
        $this->oauthCallbackSetup();
        config([
            'services.stripe.connect.live.secret' => 'sk_live_platform', 'services.stripe.connect.live.key' => 'pk_live_platform',
            'services.stripe.connect.live.client_id' => 'ca_live',
        ]);
        $this->method('stripe', false, false, ['currencySettings' => []], [], null, ['*']);
        $headers = ['X-Store-Hash' => self::STORE_HASH];
        $notReady = fn (string $id) => ['id' => $id, 'object' => 'account', 'country' => 'GB', 'charges_enabled' => false,
            'details_submitted' => false, 'capabilities' => ['card_payments' => 'inactive']];
        $this->stripeAccountReadable('acct_ready_usd', 'USD');
        $this->stripeApi->on('GET', '/v1/accounts/acct_live_gbp', $notReady('acct_live_gbp'))
            ->on('GET', '/v1/accounts/acct_blank_eur', $notReady('acct_blank_eur'));
        DB::connection('tenant')->table('currencies')->where('code', 'EUR')->update(['is_transactional' => true]);
        Http::fake(['https://connect.stripe.com/oauth/token' => Http::sequence()
            ->push(['stripe_user_id' => 'acct_ready_usd', 'access_token' => 't1', 'livemode' => false])
            ->push(['stripe_user_id' => 'acct_live_gbp', 'access_token' => 't2', 'livemode' => true])
            ->push(['stripe_user_id' => 'acct_blank_eur', 'access_token' => 't3', 'livemode' => false])]);
        $status = fn (string $c) => collect($this->dashboard()->getJson("/api/dashboard/payment-settings?currency={$c}", $headers)
            ->json('data.online'))->firstWhere('methodCode', 'stripe');

        // Fully onboarded TEST account: the connected account itself.
        $this->cacheStripeState('ready', self::STORE_HASH, 'sandbox', 'USD');
        $this->get('/api/web/stripe/connect/callback?code=c&state=ready')->assertRedirect(self::STRIPE_PAGE . '?stripe_status=success&currency=USD');
        $this->assertTrue($status('USD')['isEnabled']);
        $usd = collect($this->storefrontStripe('USD')->json('data.paymentMethods'))->firstWhere('methodCode', 'stripe');
        $this->assertSame(['connect', 'acct_ready_usd', 'pk_test_platform', false],
            [$usd['stripeAccountMode'], $usd['stripeAccountId'], $usd['publishableKey'], $usd['sandboxPlatformFallback']]);

        // LIVE account that cannot charge: never the sandbox fallback; pending.
        $this->cacheStripeState('live', self::STORE_HASH, 'live', 'GBP');
        $this->get('/api/web/stripe/connect/callback?code=c&state=live')->assertRedirect(self::STRIPE_PAGE . '?stripe_status=success&currency=GBP');
        $gbp = $status('GBP');
        $this->assertSame([false, false, true], [$gbp['isEnabled'], $gbp['isConfigured'], $gbp['connection']['connected']]);
        $this->assertFalse($gbp['storefrontAvailability']['isAvailable']);
        $this->assertNotContains('stripe', array_column($this->storefrontStripe('GBP')->json('data.paymentMethods'), 'methodCode'));

        // Fallback switched off: a blank TEST account is not activated.
        config(['services.stripe.connect.sandbox_platform_fallback' => false]);
        $this->cacheStripeState('nofallback', self::STORE_HASH, 'sandbox', 'EUR');
        $this->get('/api/web/stripe/connect/callback?code=c&state=nofallback');
        $this->assertSame([false, false], [$status('EUR')['isEnabled'], $status('EUR')['isConfigured']]);
        $this->assertNotContains('stripe', array_column($this->storefrontStripe('EUR')->json('data.paymentMethods'), 'methodCode'));

        // USD is unaffected by the GBP and EUR outcomes.
        $this->assertTrue($status('USD')['storefrontAvailability']['isAvailable']);
    }

    public static function configurableProviders(): array
    {
        return [
            'bank deposit' => ['bank_deposit', ['configuration' => ['accountInformation' => 'Bank 123']]],
            'cash on delivery' => ['cash_on_delivery', ['configuration' => ['deliveryInformation' => 'Pay the courier']]],
            'check' => ['check', ['configuration' => ['paymentInformation' => 'Payable to Shop']]],
            'money order' => ['money_order', ['configuration' => ['paymentInformation' => 'Send to PO Box']]],
            'pay in store' => ['pay_in_store', ['configuration' => ['paymentInformation' => 'Pay at the counter']]],
            'paypal' => ['paypal', ['credentials' => ['clientId' => 'pp-client', 'clientSecret' => 'pp-secret']]],
        ];
    }

    /**
     * Disable: an offline method only switches off and keeps its saved
     * configuration (re-enabling restores it); PayPal's configuration and
     * credentials are removed as before. The method can be configured again.
     * Other methods and other stores are not touched.
     *
     * @dataProvider configurableProviders
     */
    public function test_disabling_a_method_keeps_offline_configuration_and_removes_provider_credentials(string $code, array $payload): void
    {
        $offline = $code !== 'paypal';
        // PayPal's integration, with PayPal re-included in the defaults.
        config(['payment_methods.excludedDefaults' => []]);
        $headers = ['X-Store-Hash' => self::STORE_HASH];
        $url = "/api/dashboard/payment-settings/{$code}";
        $this->method($code, false, false, [], [], null, ['*']);
        $this->method('cash_on_delivery' === $code ? 'bank_deposit' : 'cash_on_delivery', true, true,
            ['delivery_information' => 'Other', 'account_information' => 'Other'], [], null, ['*']);
        // The same method in another store (store ID 20).
        $this->method($code, true, true, ['payment_information' => 'Other store'], ['client_id' => 'x', 'client_secret' => 'y'], null, ['*'], 20);
        $others = StorePaymentMethod::where(fn ($q) => $q->where('store_id', 20)->orWhere('method_code', '!=', $code))->get()->toArray();

        $this->dashboard()->postJson($url, $payload, $headers)->assertOk()
            ->assertJsonPath('data.isEnabled', true)->assertJsonPath('data.isConfigured', true);

        $saved = StorePaymentMethod::forStore(self::STORE_ID)->where('method_code', $code)->first();

        $this->dashboard()->patchJson("{$url}/disable", [], $headers)->assertOk()
            ->assertJsonPath('data.isEnabled', false)->assertJsonPath('data.isConfigured', false)
            ->assertJsonPath('data.hasCredentials', false)
            ->assertDontSee('pp-secret');
        $stored = StorePaymentMethod::forStore(self::STORE_ID)->where('method_code', $code)->first();
        if ($offline) {
            $this->dashboard()->getJson($url, $headers)->assertOk()
                ->assertJsonPath('data.isEnabled', false)->assertJsonPath('data.isConfigured', false)
                ->assertJsonPath('data.configuration', $payload['configuration']);
            $this->assertSame($saved->configuration, $stored->configuration);
            $this->assertSame($saved->display_name, $stored->display_name);
        } else {
            $this->dashboard()->getJson($url, $headers)->assertOk()
                ->assertJsonPath('data.isEnabled', false)->assertJsonPath('data.isConfigured', false)
                ->assertJsonPath('data.hasCredentials', false)->assertJsonPath('data.configuration', []);
            $this->assertNull($stored->configuration);
            $this->assertNull($stored->credentials);
        }
        $this->assertNotContains($code, array_column($this->storefrontStripe('USD', 'US')->json('data.paymentMethods'), 'methodCode'));

        // Other methods and the other store are untouched.
        $this->assertEquals($others, StorePaymentMethod::where(fn ($q) => $q->where('store_id', 20)->orWhere('method_code', '!=', $code))->get()->toArray());

        // Configured again from scratch.
        $this->dashboard()->postJson($url, $payload, $headers)->assertOk()
            ->assertJsonPath('data.isEnabled', true)->assertJsonPath('data.isConfigured', true);
    }

    public static function offlineMethods(): array
    {
        return [
            'bank deposit' => ['bank_deposit', 'Bank deposit', ['account_information' => 'Bank 123']],
            'cash on delivery' => ['cash_on_delivery', 'Cash on delivery', ['delivery_information' => 'Pay the courier']],
            'check' => ['check', 'Check', ['payment_information' => 'Payable to Shop']],
            'money order' => ['money_order', 'Money order', ['payment_information' => 'Send to PO Box']],
            'pay in store' => ['pay_in_store', 'Pay in store', ['payment_information' => 'Pay at the counter']],
        ];
    }

    /**
     * Toggling an offline method (store-wide or per currency) changes only
     * isEnabled and isConfigured, which always equal each other; every other
     * saved setting is kept, and re-enabling restores the method as it was.
     *
     * @dataProvider offlineMethods
     */
    public function test_offline_is_configured_follows_is_enabled_and_other_settings_are_kept(string $code, string $name, array $configuration): void
    {
        $headers = ['X-Store-Hash' => self::STORE_HASH];
        $url = "/api/dashboard/payment-settings/{$code}";
        $method = $this->method($code, true, true, $configuration + [
            'currencySettings' => ['USD' => ['isEnabled' => true, 'isConfigured' => true] + $configuration],
        ], [], ['all_countries' => false, 'countries' => ['US', 'CA']], ['USD', 'GBP']);
        $method->update(['display_name' => "Custom {$name}"]);
        $original = $method->fresh()->toArray();
        $without = fn (array $row, array $keys) => array_diff_key($row, array_flip(array_merge(['updated_at'], $keys)));

        // Store-wide.
        $this->dashboard()->patchJson("{$url}/disable", [], $headers)->assertOk()
            ->assertJsonPath('data.isEnabled', false)
            ->assertJsonPath('data.isConfigured', false)
            ->assertJsonPath('data.displayName', "Custom {$name}")
            ->assertJsonPath('data.availableCurrencies', ['USD', 'GBP']);
        $disabled = $method->fresh()->toArray();
        $this->assertSame([false, false], [$disabled['is_enabled'], $disabled['is_configured']]);
        $expected = $original;
        $expected['configuration']['currencySettings']['USD']['isEnabled'] = false;
        $expected['configuration']['currencySettings']['USD']['isConfigured'] = false;
        $flags = ['is_enabled', 'is_configured'];
        $this->assertEquals($without($expected, $flags), $without($disabled, $flags));
        // Hidden at checkout, with or without a currency.
        foreach (['', '?currency=USD'] as $query) {
            $this->withMiddleware()->getJson('/api/web/payment-methods' . $query, $headers)->assertOk()
                ->assertJsonMissing(['methodCode' => $code]);
        }

        $this->dashboard()->patchJson("{$url}/enable", [], $headers)->assertOk()
            ->assertJsonPath('data.isEnabled', true)
            ->assertJsonPath('data.isConfigured', true);
        $this->assertEquals($without($original, []), $without($method->fresh()->toArray(), []));

        // One currency.
        $this->dashboard()->patchJson("{$url}/disable", ['currency' => 'USD'], $headers)->assertOk()
            ->assertJsonPath('data.isEnabled', false)
            ->assertJsonPath('data.isConfigured', false);
        $stored = $method->fresh()->toArray();
        $expected = $original;
        $expected['configuration']['currencySettings']['USD']['isEnabled'] = false;
        $expected['configuration']['currencySettings']['USD']['isConfigured'] = false;
        $this->assertEquals($without($expected, []), $without($stored, []));

        $this->dashboard()->patchJson("{$url}/enable", ['currency' => 'USD'], $headers)->assertOk()
            ->assertJsonPath('data.isEnabled', true)
            ->assertJsonPath('data.isConfigured', true);
        $this->assertEquals($without($original, []), $without($method->fresh()->toArray(), []));
    }

    /**
     * displayName is saved and returned, store-wide and with a currency, and
     * an update without it keeps the saved name.
     *
     * @dataProvider offlineMethods
     */
    public function test_offline_display_name_is_saved_returned_and_kept_when_omitted(string $code, string $name, array $configuration): void
    {
        $headers = ['X-Store-Hash' => self::STORE_HASH];
        $url = "/api/dashboard/payment-settings/{$code}";
        $method = $this->method($code, true, true, $configuration, [], null, ['*']);
        $camel = [\Illuminate\Support\Str::camel(array_key_first($configuration)) => 'Updated instructions'];

        // With a currency (the dashboard's per-currency form).
        $this->dashboard()->postJson($url, [
            'currency' => 'USD',
            'displayName' => "{$name}ss",
            'configuration' => $camel,
        ], $headers)->assertOk()->assertJsonPath('data.displayName', "{$name}ss");
        $this->assertSame("{$name}ss", $method->fresh()->display_name);
        $this->dashboard()->getJson("{$url}?currency=USD", $headers)->assertOk()
            ->assertJsonPath('data.displayName', "{$name}ss");

        // Store-wide.
        $this->dashboard()->postJson($url, [
            'displayName' => "{$name} (store)",
            'configuration' => $camel,
        ], $headers)->assertOk()->assertJsonPath('data.displayName', "{$name} (store)");
        $this->assertSame("{$name} (store)", $method->fresh()->display_name);

        // Omitted: the saved name is kept, with or without a currency.
        $this->dashboard()->postJson($url, ['currency' => 'USD', 'configuration' => $camel], $headers)
            ->assertOk()->assertJsonPath('data.displayName', "{$name} (store)");
        $this->dashboard()->postJson($url, ['configuration' => $camel], $headers)
            ->assertOk()->assertJsonPath('data.displayName', "{$name} (store)");
        $this->assertSame("{$name} (store)", $method->fresh()->display_name);

        // An empty name is rejected, as before.
        $this->dashboard()->postJson($url, ['currency' => 'USD', 'displayName' => '', 'configuration' => $camel], $headers)
            ->assertStatus(422);
        $this->assertSame("{$name} (store)", $method->fresh()->display_name);
    }

    public function test_disabling_a_wallet_switches_only_its_stripe_setting(): void
    {
        $headers = ['X-Store-Hash' => self::STORE_HASH];
        $this->pkrStripeStore();
        $this->method('apple_pay', true, true, ['merchant_name' => 'Shop'], [], null, ['*']);
        $this->method('google_pay', true, true, [], [], null, ['*']);
        $provider = fn (string $method, int $store = self::STORE_ID) => [
            'store_id' => $store, 'method_code' => $method, 'provider_code' => 'stripe',
            'is_enabled' => true, 'is_available' => true, 'configuration' => json_encode(['merchant' => 'x']),
        ];
        DB::connection('tenant')->table('store_payment_method_providers')->insert([
            $provider('apple_pay'), $provider('google_pay'), $provider('apple_pay', 20),
        ]);
        $googleBefore = $this->storedWalletSwitch('USD', 'google_pay');
        $providersBefore = DB::connection('tenant')->table('store_payment_method_providers')->orderBy('id')->get()->toArray();

        // No currency: the store's default currency (USD), Stripe preference only.
        $this->dashboard()->patchJson('/api/dashboard/payment-settings/apple_pay/disable', [], $headers)->assertOk()
            ->assertJsonPath('data.currency', 'USD')
            ->assertJsonPath('data.isEnabled', false)
            ->assertJsonPath('data.isAvailable', true)
            ->assertJsonPath('data.unavailableReason', null);

        $this->assertFalse($this->storedWalletSwitch('USD', 'apple_pay'));
        $this->assertSame($googleBefore, $this->storedWalletSwitch('USD', 'google_pay'));
        // Wallet rows and provider records are not a second setting: unchanged.
        $this->assertEquals($providersBefore, DB::connection('tenant')->table('store_payment_method_providers')->orderBy('id')->get()->toArray());
        $this->assertSame(['merchant_name' => 'Shop'], StorePaymentMethod::forStore(self::STORE_ID)->where('method_code', 'apple_pay')->first()->configuration);
        $this->assertTrue(StorePaymentMethod::forStore(self::STORE_ID)->where('method_code', 'google_pay')->first()->is_enabled);
    }

    /**
     * @dataProvider oauthCurrencies
     */
    public function test_disabling_stripe_for_one_currency_removes_only_that_currencys_connection(string $currency): void
    {
        $this->configureStripeConnectPlatform();
        $this->additionalCurrencies();
        DB::connection('tenant')->table('currencies')->where('code', 'EUR')->update(['is_transactional' => true]);
        $headers = ['X-Store-Hash' => self::STORE_HASH];
        $this->method('stripe', true, true, ['currencySettings' => []], [], null, ['*']);
        foreach (['USD', 'GBP', 'EUR'] as $code) {
            $this->currencyConnection($code, 'acct_' . strtolower($code), true, true, ['payment_methods' => ['card' => true]]);
        }
        // Another store's connection for the same currency.
        \App\Models\StoreStripeCurrencyConnection::create([
            'store_id' => 20, 'currency' => $currency, 'stripe_account_id' => 'acct_other_store', 'connection_type' => 'standard',
            'livemode' => false, 'is_connected' => true, 'is_enabled' => true, 'is_configured' => true,
            'credentials' => ['stripe_user_id' => 'acct_other_store', 'access_token' => 't', 'livemode' => false],
        ]);
        $paymentId = $this->historicalStripePayment('acct_' . strtolower($currency), $currency);
        Http::fake(['https://connect.stripe.com/oauth/deauthorize' => Http::response([])]);

        $this->dashboard()->patchJson('/api/dashboard/payment-settings/stripe/disable', ['currency' => $currency], $headers)->assertOk()
            ->assertJsonPath('data.isEnabled', false)->assertJsonPath('data.isConfigured', false)
            ->assertJsonPath('data.hasCredentials', false)->assertJsonPath('data.connection.connected', false);

        $this->assertNull(\App\Models\StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency($currency)->first());
        $this->assertFalse(DB::connection('central')->table('stripe_currency_accounts')->where('currency', $currency)->exists());
        foreach (array_diff(['USD', 'GBP', 'EUR'], [$currency]) as $other) {
            $this->assertTrue(\App\Models\StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency($other)->first()->is_enabled, $other);
        }
        $this->assertTrue(\App\Models\StoreStripeCurrencyConnection::forStore(20)->forCurrency($currency)->exists());
        $this->assertSame('acct_' . strtolower($currency), \App\Models\Payment::find($paymentId)->stripe_account_id);
        $this->assertNotContains('stripe', array_column($this->storefrontStripe($currency)->json('data.paymentMethods'), 'methodCode'));

        // A background status refresh does not recreate or re-enable it.
        $service = app(\App\Services\StripeCurrencyConnectionService::class);
        $service->recordAccountStatus(self::STORE_ID, 'acct_' . strtolower($currency), $this->verifiedStatus($currency));
        $this->assertNull(\App\Models\StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency($currency)->first());

        // Completing OAuth again is a user action: the currency is active again.
        $service->connect(self::STORE_ID, $currency, ['stripe_user_id' => 'acct_' . strtolower($currency), 'access_token' => 'new', 'livemode' => false], $this->verifiedStatus($currency));
        $this->dashboard()->getJson("/api/dashboard/payment-settings/stripe?currency={$currency}", $headers)->assertOk()
            ->assertJsonPath('data.isEnabled', true)->assertJsonPath('data.isConfigured', true)
            ->assertJsonPath('data.storefrontAvailability.isAvailable', true);
    }

    public static function oauthCurrencies(): array
    {
        return ['USD' => ['USD'], 'GBP' => ['GBP'], 'EUR' => ['EUR']];
    }

    /**
     * @dataProvider oauthCurrencies
     */
    public function test_successful_oauth_redirects_to_the_dashboard_with_its_currency_and_activates_only_it(string $currency): void
    {
        $this->oauthCallbackSetup();
        $this->method('stripe', false, false, ['currencySettings' => []], [], null, ['*']);
        $account = 'acct_' . strtolower($currency) . '_oauth';
        $this->stripeAccountReadable($account, $currency);
        $this->cacheStripeState("state-{$currency}", self::STORE_HASH, 'sandbox', $currency);
        Http::fake(['https://connect.stripe.com/oauth/token' => Http::response([
            'stripe_user_id' => $account, 'access_token' => 'tok_oauth_secret', 'livemode' => false,
        ], 200)]);

        $response = $this->get("/api/web/stripe/connect/callback?code=code_{$currency}&state=state-{$currency}")
            ->assertRedirect(self::STRIPE_PAGE . "?stripe_status=success&currency={$currency}");
        $this->assertStringNotContainsString('tok_oauth_secret', $response->headers->get('Location') . $response->getContent());

        $connection = \App\Models\StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency($currency)->first();
        $this->assertSame($account, $connection->stripe_account_id);
        $this->assertTrue($connection->is_enabled);
        $this->assertTrue($connection->is_configured);
        $this->assertSame(1, \App\Models\StoreStripeCurrencyConnection::count());
    }

    public function test_cancelled_authorization_redirects_and_keeps_the_existing_connection(): void
    {
        $this->oauthCallbackSetup();
        $this->method('stripe', true, true, ['currencySettings' => ['USD' => ['isEnabled' => true, 'isConfigured' => true]]], [], null, ['*']);
        $this->currencyConnection('USD', 'acct_existing_usd', true, true, ['payment_methods' => ['card' => true]]);
        $before = DB::connection('tenant')->table('store_stripe_currency_connections')->first();
        $this->cacheStripeState('cancel-state', self::STORE_HASH, 'sandbox', 'USD');

        $this->get('/api/web/stripe/connect/callback?error=access_denied&error_description=The+user+denied&state=cancel-state')
            ->assertRedirect(self::STRIPE_PAGE . '?stripe_status=cancelled&currency=USD');

        Http::assertNothingSent();
        $this->assertEquals($before, DB::connection('tenant')->table('store_stripe_currency_connections')->first());
        // The pending state was consumed: it cannot be used again.
        $this->assertNull(Cache::get('stripe_connect_state:' . hash('sha256', 'cancel-state')));
        $this->get('/api/web/stripe/connect/callback?code=late_code&state=cancel-state')
            ->assertRedirect(self::STRIPE_PAGE . '?stripe_status=expired');
        Http::assertNothingSent();
    }

    public function test_expired_replayed_and_failed_callbacks_redirect_without_creating_or_changing_connections(): void
    {
        $this->oauthCallbackSetup();
        $this->method('stripe', false, false, ['currencySettings' => []], [], null, ['*']);
        $this->currencyConnection('GBP', 'acct_existing_gbp', true, true, ['payment_methods' => ['card' => true]]);
        $before = DB::connection('tenant')->table('store_stripe_currency_connections')->get()->toArray();
        $unchanged = fn () => $this->assertEquals($before, DB::connection('tenant')->table('store_stripe_currency_connections')->get()->toArray());

        // Expired: the pending state is gone.
        $this->cacheStripeState('expired-state', self::STORE_HASH, 'sandbox', 'USD');
        Cache::forget('stripe_connect_state:' . hash('sha256', 'expired-state'));
        $this->get('/api/web/stripe/connect/callback?code=any&state=expired-state')
            ->assertRedirect(self::STRIPE_PAGE . '?stripe_status=expired');

        // Malformed state context (currency): rejected as expired.
        $this->cacheStripeState('bad-currency-state', self::STORE_HASH, 'sandbox', 'US$');
        $this->get('/api/web/stripe/connect/callback?code=any&state=bad-currency-state')
            ->assertRedirect(self::STRIPE_PAGE . '?stripe_status=expired');
        Http::assertNothingSent();
        $unchanged();

        // One token endpoint, answering each exchange in turn.
        Http::fake(['https://connect.stripe.com/oauth/token' => Http::sequence()
            ->push(['error' => 'invalid_client'], 401)
            ->push(['stripe_user_id' => 'acct_no_access', 'access_token' => 'tok_x', 'livemode' => false], 200)
            ->push(['stripe_user_id' => 'acct_unknown_store', 'access_token' => 'tok_y', 'livemode' => false], 200)]);

        // Token exchange failure (Stripe/platform problem).
        $this->cacheStripeState('token-error-state', self::STORE_HASH, 'sandbox', 'GBP');
        $this->get('/api/web/stripe/connect/callback?code=any&state=token-error-state')
            ->assertRedirect(self::STRIPE_PAGE . '?stripe_status=error&currency=GBP');
        $unchanged();

        // Replay of the same state after it was used.
        $this->get('/api/web/stripe/connect/callback?code=any&state=token-error-state')
            ->assertRedirect(self::STRIPE_PAGE . '?stripe_status=expired');
        Http::assertSentCount(1);

        // The connected account cannot be read with the new access: authorize again.
        $this->stripeApi->on('GET', '/v1/accounts/acct_no_access', ['error' => [
            'type' => 'invalid_request_error', 'code' => 'account_invalid', 'message' => 'The provided key does not have access to account',
        ]], 403);
        $this->cacheStripeState('no-access-state', self::STORE_HASH, 'sandbox', 'GBP');
        $this->get('/api/web/stripe/connect/callback?code=any&state=no-access-state')
            ->assertRedirect(self::STRIPE_PAGE . '?stripe_status=reconnect_required&currency=GBP');
        $unchanged();

        // Unexpected exception (unknown store in the state): never raw JSON.
        $this->cacheStripeState('unknown-store-state', 'store-unknownstore', 'sandbox', 'GBP');
        $response = $this->get('/api/web/stripe/connect/callback?code=any&state=unknown-store-state')
            ->assertRedirect(self::STRIPE_PAGE . '?stripe_status=error&currency=GBP');
        $this->assertStringNotContainsString('{', $response->headers->get('Location'));
        $unchanged();
    }

    public function test_callback_redirect_target_comes_only_from_configuration(): void
    {
        $this->oauthCallbackSetup();
        config(['services.stripe.connect.dashboard_return_path' => '//evil.example/steal']);

        $this->get('/api/web/stripe/connect/callback?state=x&redirect=https://evil.example&return_to=https://evil.example')
            ->assertRedirect(self::DASHBOARD . '/evil.example/steal?stripe_status=expired');

        // JSON API endpoints are unchanged.
        $this->dashboard()->getJson('/api/dashboard/stripe/connect/currencies', ['X-Store-Hash' => self::STORE_HASH])
            ->assertHeader('Content-Type', 'application/json');
    }

    private function oauthCallbackSetup(): void
    {
        config([
            'app.dashboard_url' => self::DASHBOARD,
            'services.stripe.connect.connect_enabled' => true,
            'services.stripe.connect.dynamic_settings_enabled' => true,
            'services.stripe.connect.sandbox.secret' => 'sk_test_platform_secret',
            'services.stripe.connect.sandbox.key' => 'pk_test_platform',
            'services.stripe.connect.sandbox.client_id' => 'ca_test_platform',
        ]);
        $this->additionalCurrencies();
    }

    private function stripeAccountReadable(string $account, string $currency): void
    {
        $country = ['USD' => 'US', 'GBP' => 'GB', 'EUR' => 'DE'][$currency];
        $this->stripeApi
            ->on('GET', "/v1/accounts/{$account}", [
                'id' => $account, 'object' => 'account', 'country' => $country, 'charges_enabled' => true,
                'details_submitted' => true, 'capabilities' => ['card_payments' => 'active'],
            ])
            ->on('GET', "/v1/country_specs/{$country}", [
                'id' => $country, 'object' => 'country_spec', 'supported_payment_currencies' => [strtolower($currency)],
            ]);
    }

    public function test_stripe_oauth_token_failure_logs_safe_diagnostics_only(): void
    {
        config([
            'services.stripe.connect.sandbox.secret' => 'sk_test_platform_secret',
            'services.stripe.connect.sandbox.client_id' => 'ca_test_platform',
            'services.stripe.connect.sandbox.redirect_uri' => 'https://sandbox.example.test/api/web/stripe/connect/callback',
            'services.stripe.connect.live.secret' => 'sk_live_platform_secret',
            'services.stripe.connect.live.client_id' => 'ca_live_platform',
            'services.stripe.connect.live.redirect_uri' => 'https://live.example.test/api/web/stripe/connect/callback',
        ]);
        $state = 'token-failure-state';
        $authCode = 'fresh_mock_failure_code';
        $this->cacheStripeState($state, self::STORE_HASH, 'sandbox');
        Http::fake([
            'https://connect.stripe.com/oauth/token' => Http::response([
                'error' => [
                    'type' => 'invalid_request_error',
                    'code' => 'invalid_grant',
                    'error_description' => 'Sensitive provider detail must not be logged.',
                ],
            ], 400),
        ]);
        Log::spy();

        config(['app.dashboard_url' => self::DASHBOARD]);
        $response = $this->get('/api/web/stripe/connect/callback?code=' . $authCode . '&state=' . $state)
            // invalid_grant: the code was expired, used or revoked.
            ->assertRedirect(self::STRIPE_PAGE . '?stripe_status=reconnect_required&currency=USD');
        $this->assertStringNotContainsString($authCode, $response->headers->get('Location'));
        $this->assertStringNotContainsString($state, $response->headers->get('Location'));
        $this->assertStringNotContainsString('Sensitive provider detail', $response->getContent());
        $this->assertStringNotContainsString('sk_test_platform_secret', $response->getContent());

        Log::shouldHaveReceived('info')->with(
            'Stripe Connect runtime configuration diagnostic',
            Mockery::on(function (array $context): bool {
                $sandbox = $context['environments']['sandbox'] ?? [];
                $live = $context['environments']['live'] ?? [];
                $encoded = json_encode($context);

                return ($context['selected_environment'] ?? null) === 'sandbox'
                    && is_bool($context['configuration_cached'] ?? null)
                    && ($sandbox['client_id_present'] ?? false) === true
                    && ($sandbox['client_id_fingerprint'] ?? null)
                        === substr(hash('sha256', 'ca_test_platform'), 0, 10)
                    && ($sandbox['platform_secret_present'] ?? false) === true
                    && ($sandbox['platform_secret_mode'] ?? null) === 'test'
                    && ($sandbox['platform_secret_fingerprint'] ?? null)
                        === substr(hash('sha256', 'sk_test_platform_secret'), 0, 10)
                    && ($sandbox['redirect_uri_present'] ?? false) === true
                    && ($sandbox['redirect_uri_fingerprint'] ?? null)
                        === substr(hash('sha256', 'https://sandbox.example.test/api/web/stripe/connect/callback'), 0, 10)
                    && ($live['client_id_present'] ?? false) === true
                    && ($live['client_id_fingerprint'] ?? null)
                        === substr(hash('sha256', 'ca_live_platform'), 0, 10)
                    && ($live['platform_secret_present'] ?? false) === true
                    && ($live['platform_secret_mode'] ?? null) === 'live'
                    && ($live['platform_secret_fingerprint'] ?? null)
                        === substr(hash('sha256', 'sk_live_platform_secret'), 0, 10)
                    && ($live['redirect_uri_present'] ?? false) === true
                    && ($live['redirect_uri_fingerprint'] ?? null)
                        === substr(hash('sha256', 'https://live.example.test/api/web/stripe/connect/callback'), 0, 10)
                    && !str_contains($encoded, 'ca_test_platform')
                    && !str_contains($encoded, 'sk_test_platform_secret')
                    && !str_contains($encoded, 'ca_live_platform')
                    && !str_contains($encoded, 'sk_live_platform_secret');
            })
        );

        Log::shouldHaveReceived('error')->once()->with(
            'Stripe Connect callback stage failed',
            Mockery::on(function (array $context) use ($authCode): bool {
                $encoded = json_encode($context);

                return ($context['stage'] ?? null) === 'token_exchange_failed'
                    && ($context['stripe_error_code'] ?? null) === 'invalid_grant'
                    && !str_contains($encoded, $authCode)
                    && !str_contains($encoded, 'sk_test_platform_secret')
                    && !str_contains($encoded, 'Sensitive provider detail');
            })
        );
    }

    public function test_stripe_oauth_uses_the_environment_saved_in_state_and_rejects_mode_mismatch(): void
    {
        $this->method('stripe', false, false);
        config([
            'services.stripe.connect.live.secret' => 'sk_live_platform_secret',
            'services.stripe.connect.live.client_id' => 'ca_live_platform',
            'app.dashboard_url' => '',
        ]);
        $state = 'fresh-live-mode-state';
        $this->cacheStripeState($state, self::STORE_HASH, 'live');
        Http::fake([
            'https://connect.stripe.com/oauth/token' => Http::response([
                'stripe_user_id' => 'acct_mode_mismatch',
                'access_token' => 'tok_mode_mismatch',
                'livemode' => false,
            ], 200),
        ]);

        $this->getJson('/api/web/stripe/connect/callback?code=fresh_live_mock_code&state=' . $state)
            ->assertStatus(422)
            ->assertJsonPath('message', 'The connected Stripe account environment does not match the selected environment.')
            ->assertDontSee('tok_mode_mismatch')
            ->assertDontSee('sk_live_platform_secret');

        Http::assertSent(function ($request): bool {
            return $request->url() === 'https://connect.stripe.com/oauth/token'
                && $request['client_secret'] === 'sk_live_platform_secret'
                && $request['grant_type'] === 'authorization_code'
                && $request['code'] === 'fresh_live_mock_code';
        });
        Http::assertSentCount(1);
        $this->assertNull(DB::connection('central')->table('stores')
            ->where('store_hash', self::STORE_HASH)
            ->value('stripe_account_id'));
    }

    public function test_stripe_authorization_urls_use_matching_environment_client_and_redirect_uri(): void
    {
        config([
            'services.stripe.connect.sandbox.client_id' => 'ca_sandbox_client',
            'services.stripe.connect.sandbox.redirect_uri' => 'https://sandbox.example.test/api/web/stripe/connect/callback',
            'services.stripe.connect.live.client_id' => 'ca_live_client',
            'services.stripe.connect.live.redirect_uri' => 'https://live.example.test/api/web/stripe/connect/callback',
        ]);

        $controller = app(\App\Http\Controllers\api\Admin\PaymentSettingsController::class);
        $method = new \ReflectionMethod($controller, 'generateStripeAuthorizationUrls');
        $method->setAccessible(true);
        $urls = $method->invoke($controller, self::STORE_ID, 'USD');

        foreach ([
            'sandbox' => [
                'client_id' => 'ca_sandbox_client',
                'redirect_uri' => 'https://sandbox.example.test/api/web/stripe/connect/callback',
                'state_environment' => 'sandbox',
                'currency' => 'USD',
            ],
            'live' => [
                'client_id' => 'ca_live_client',
                'redirect_uri' => 'https://live.example.test/api/web/stripe/connect/callback',
                'state_environment' => 'live',
                'currency' => 'USD',
            ],
        ] as $environment => $expected) {
            parse_str((string) parse_url($urls[$environment], PHP_URL_QUERY), $query);

            $this->assertSame($expected['client_id'], $query['client_id']);
            $this->assertSame($expected['redirect_uri'], $query['redirect_uri']);
            $this->assertSame('code', $query['response_type']);
            $this->assertSame('read_write', $query['scope']);
            $this->assertNotEmpty($query['state']);
            $this->assertSame(
                $expected['state_environment'],
                Cache::get('stripe_connect_state:' . hash('sha256', $query['state']))['environment']
            );
            $this->assertSame($expected['currency'], Cache::get('stripe_connect_state:' . hash('sha256', $query['state']))['currency']);
        }
    }

    public function test_currency_connections_preserve_legacy_usd_and_disconnect_only_selected_currency(): void
    {
        DB::connection('tenant')->table('currencies')->insert([
            ['store_id' => self::STORE_ID, 'code' => 'GBP', 'enabled' => true, 'is_default' => false, 'is_transactional' => true],
            ['store_id' => self::STORE_ID, 'code' => 'EUR', 'enabled' => true, 'is_default' => false, 'is_transactional' => true],
        ]);
        DB::connection('central')->table('stores')->where('store_hash', self::STORE_HASH)->update([
            'stripe_account_id' => 'acct_existing_usd', 'stripe_livemode' => false,
        ]);
        $this->method('stripe', true, true, [
            'transaction_type' => 'authorize_only',
            'payment_methods' => ['card' => true],
            'currencySettings' => [
                'GBP' => ['isEnabled' => true, 'isConfigured' => true],
                'EUR' => ['isEnabled' => true, 'isConfigured' => true],
            ],
        ], [
            'stripe_user_id' => 'acct_existing_usd',
            'access_token' => 'existing-usd-token',
            'refresh_token' => 'existing-usd-refresh',
            'livemode' => false,
        ], null, ['*']);

        $service = app(\App\Services\StripeCurrencyConnectionService::class);
        $service->connect(self::STORE_ID, 'GBP', [
            'stripe_user_id' => 'acct_gbp', 'access_token' => 'gbp-token', 'livemode' => false,
        ], $this->verifiedStatus('GBP'));
        $service->connect(self::STORE_ID, 'EUR', [
            'stripe_user_id' => 'acct_eur', 'access_token' => 'eur-token', 'livemode' => true,
        ], $this->verifiedStatus('EUR'));

        $resolver = app(\App\Services\StripeCurrencyConnectionResolver::class);
        $this->assertSame('acct_existing_usd', $resolver->resolve(self::STORE_ID, 'USD')['stripeAccountId']);
        $this->assertSame('acct_gbp', $resolver->resolve(self::STORE_ID, 'GBP')['stripeAccountId']);
        $this->assertSame('acct_eur', $resolver->resolve(self::STORE_ID, 'EUR')['stripeAccountId']);
        $this->assertSame('acct_existing_usd', DB::connection('central')->table('stores')->where('store_hash', self::STORE_HASH)->value('stripe_account_id'));
        $this->assertSame('existing-usd-token', StorePaymentMethod::forStore(self::STORE_ID)->where('method_code', 'stripe')->first()->credentials['access_token']);

        config([
            'services.stripe.connect.sandbox.secret' => 'sk_test_platform',
            'services.stripe.connect.sandbox.client_id' => 'ca_sandbox',
            'services.stripe.connect.live.secret' => 'sk_live_platform',
            'services.stripe.connect.live.client_id' => 'ca_live',
        ]);
        $request = \Illuminate\Http\Request::create('/api/web/payment-methods');
        $request->attributes->set('resolved_store', DB::connection('central')->table('stores')->where('store_hash', self::STORE_HASH)->first());
        app(\App\Services\StripeConnectAccountResolver::class)->optionsForRequest($request, true, 'GBP');
        $this->assertSame('sk_test_platform', \Stripe\Stripe::getApiKey());
        app(\App\Services\StripeConnectAccountResolver::class)->optionsForRequest($request, true, 'EUR');
        $this->assertSame('sk_live_platform', \Stripe\Stripe::getApiKey());

        config([
            'services.stripe.connect.sandbox.secret' => 'sk_test_platform',
            'services.stripe.connect.sandbox.client_id' => 'ca_sandbox',
        ]);
        Http::fake(['https://connect.stripe.com/oauth/deauthorize' => Http::response([], 200)]);
        $service->disconnect(self::STORE_ID, 'GBP');

        $this->assertNull($resolver->resolve(self::STORE_ID, 'GBP'));
        $this->assertSame('acct_existing_usd', $resolver->resolve(self::STORE_ID, 'USD')['stripeAccountId']);
        $this->assertSame('acct_eur', $resolver->resolve(self::STORE_ID, 'EUR')['stripeAccountId']);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => ($request['stripe_user_id'] ?? null) === 'acct_gbp');
    }

    public function test_currency_specific_storefront_uses_the_requested_stripe_account_and_configuration(): void
    {
        DB::connection('central')->table('stores')->where('store_hash', self::STORE_HASH)->update([
            'stripe_account_id' => 'acct_usd', 'stripe_livemode' => false,
        ]);
        $method = $this->method('stripe', true, true, [
            'currencySettings' => [
                'USD' => ['isEnabled' => true, 'isConfigured' => true, 'transaction_type' => 'authorize_only', 'payment_methods' => ['card' => true]],
                'GBP' => ['isEnabled' => true, 'isConfigured' => true, 'transaction_type' => 'authorize_capture', 'payment_methods' => ['card' => true]],
            ],
        ], [
            'stripe_user_id' => 'acct_usd', 'access_token' => 'usd-private-token', 'livemode' => false,
        ], null, ['*']);
        app(\App\Services\StripeCurrencyConnectionService::class)->connect(self::STORE_ID, 'USD', [
            'stripe_user_id' => 'acct_usd', 'access_token' => 'usd-private-token', 'livemode' => false,
        ], $this->verifiedStatus('USD'));
        app(\App\Services\StripeCurrencyConnectionService::class)->connect(self::STORE_ID, 'GBP', [
            'stripe_user_id' => 'acct_gbp', 'access_token' => 'gbp-private-token', 'livemode' => false,
        ], $this->verifiedStatus('GBP'));
        app(\App\Services\PaymentSettingsService::class)->saveCurrencyConfiguration(self::STORE_ID, 'stripe', 'GBP', [
            'transaction_type' => 'authorize_capture', 'payment_methods' => ['card' => true, 'apple_pay' => false, 'google_pay' => false, 'link' => false],
        ]);
        config(['services.stripe.connect.dynamic_settings_enabled' => true]);

        $this->getJson('/api/web/payment-methods?currency=GBP&country=GB', ['X-Store-Hash' => self::STORE_HASH])
            ->assertOk()->assertJsonPath('data.paymentMethods.0.methodCode', 'stripe')
            ->assertJsonPath('data.paymentMethods.0.paymentOptions.card', true)
            ->assertDontSee('acct_usd')->assertDontSee('private-token');
        $this->assertSame('acct_gbp', DB::connection('tenant')->table('store_stripe_currency_connections')->where('currency', 'GBP')->value('stripe_account_id'));
        $this->assertSame('acct_usd', DB::connection('tenant')->table('store_stripe_currency_connections')->where('currency', 'USD')->value('stripe_account_id'));
    }

    public function test_oauth_callback_persists_account_to_currency_saved_in_state(): void
    {
        DB::connection('central')->table('stores')->where('store_hash', self::STORE_HASH)->update([
            'stripe_account_id' => 'acct_usd_original', 'stripe_livemode' => false,
        ]);
        $method = $this->method('stripe', true, true, [], [
            'stripe_user_id' => 'acct_usd_original', 'access_token' => 'keep-usd-token', 'livemode' => false,
        ]);
        DB::connection('tenant')->table('currencies')->insert([
            'store_id' => self::STORE_ID, 'code' => 'GBP', 'enabled' => true, 'is_default' => false, 'is_transactional' => true,
        ]);
        config([
            'services.stripe.connect.sandbox.secret' => 'sk_test_platform',
            'services.stripe.connect.sandbox.client_id' => 'ca_sandbox',
            'app.dashboard_url' => '',
        ]);
        $this->cacheStripeState('state-for-gbp', self::STORE_HASH, 'sandbox', 'GBP');
        Http::fake(['https://connect.stripe.com/oauth/token' => Http::response([
            'stripe_user_id' => 'acct_gbp_callback', 'access_token' => 'gbp-callback-token', 'livemode' => false,
        ], 200)]);

        $this->getJson('/api/web/stripe/connect/callback?code=fresh_gbp_code&state=state-for-gbp')
            ->assertOk()->assertJsonPath('status', true);
        $this->assertSame('acct_gbp_callback', \App\Models\StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('GBP')->first()->stripe_account_id);
        $this->assertSame('acct_usd_original', DB::connection('central')->table('stores')->where('store_hash', self::STORE_HASH)->value('stripe_account_id'));
        $this->assertSame('keep-usd-token', $method->fresh()->credentials['access_token']);
    }

    public function test_payment_account_snapshot_remains_stable_for_capture_and_refund_resolution(): void
    {
        $this->method('stripe', true, true);
        $this->currencyConnection('GBP', 'acct_original_gbp', true, true, []);
        Schema::connection('tenant')->create('orders', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('store_id'); $table->string('currency_code'); $table->softDeletes();
        });
        Schema::connection('tenant')->create('payments', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('order_id'); $table->string('stripe_session_id')->nullable();
            $table->string('stripe_account_id')->nullable(); $table->boolean('stripe_livemode')->nullable();
            $table->char('stripe_currency', 3)->nullable(); $table->string('payment_status')->default('authorized');
            $table->decimal('amount', 12, 2)->default(0); $table->timestamps();
        });
        $orderId = DB::connection('tenant')->table('orders')->insertGetId([
            'store_id' => self::STORE_ID, 'currency_code' => 'GBP',
        ]);
        $payment = \App\Models\Payment::create([
            'order_id' => $orderId, 'stripe_session_id' => 'pi_gbp_snapshot', 'stripe_account_id' => 'acct_original_gbp',
            'stripe_livemode' => false, 'stripe_currency' => 'GBP', 'payment_status' => 'authorized', 'amount' => 12.34,
        ]);

        $resolved = app(\App\Services\StripeCurrencyConnectionResolver::class)->resolveForPayment($payment);
        $this->assertSame('acct_original_gbp', $resolved['stripeAccountId']);
        $this->assertSame('GBP', $resolved['currency']);

        DB::connection('central')->table('stripe_currency_accounts')->where('stripe_account_id', 'acct_original_gbp')->update(['is_active' => false]);
        $afterDisconnect = app(\App\Services\StripeCurrencyConnectionResolver::class)->resolveForPayment($payment);
        $this->assertSame('acct_original_gbp', $afterDisconnect['stripeAccountId']);
        $this->assertFalse($afterDisconnect['isConnected']);
    }

    public function test_legacy_connect_webhook_checks_test_and_live_modes(): void
    {
        DB::connection('central')->table('stores')->where('store_hash', self::STORE_HASH)->update([
            'stripe_account_id' => 'acct_legacy', 'stripe_livemode' => false,
        ]);
        // The other environment's events are acknowledged (Stripe sends
        // test events to live Connect endpoints too) but never applied.
        $this->signedConnectWebhook(false)->assertOk()->assertJsonMissingPath('ignored');
        $this->signedConnectWebhook(true)->assertOk()->assertJsonPath('ignored', 'environment_mismatch');

        DB::connection('central')->table('stores')->where('store_hash', self::STORE_HASH)->update(['stripe_livemode' => true]);
        $this->signedConnectWebhook(true)->assertOk()->assertJsonMissingPath('ignored');
        $this->signedConnectWebhook(false)->assertOk()->assertJsonPath('ignored', 'environment_mismatch');
    }

    public function test_connect_webhook_registry_mode_validation_remains_in_effect(): void
    {
        DB::connection('central')->table('stores')->where('store_hash', self::STORE_HASH)->update([
            'stripe_account_id' => 'acct_legacy', 'stripe_livemode' => false,
        ]);
        DB::connection('central')->table('stripe_currency_accounts')->insert([
            'store_id' => self::STORE_ID, 'currency' => 'USD', 'stripe_account_id' => 'acct_registry',
            'connection_type' => 'standard', 'livemode' => true, 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->signedConnectWebhook(true, 'acct_registry')->assertOk()->assertJsonMissingPath('ignored');
        $this->signedConnectWebhook(false, 'acct_registry')->assertOk()->assertJsonPath('ignored', 'environment_mismatch');
    }

    public function test_backfill_dry_run_reports_usd_account_and_does_not_write(): void
    {
        $this->prepareBackfill('acct_usd');

        $exitCode = Artisan::call('stripe:backfill-currency-connections', ['--dry-run' => true]);
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('"storeId":' . self::STORE_ID, $output);
        $this->assertStringContainsString('"storeHash":"' . self::STORE_HASH . '"', $output);
        $this->assertStringContainsString('"currency":"USD"', $output);
        $this->assertStringContainsString('"existingStripeAccountId":"acct_usd"', $output);
        $this->assertStringContainsString('"livemode":false', $output);
        $this->assertStringContainsString('"action":"create"', $output);
        $this->assertSame(0, DB::connection('central')->table('stripe_currency_accounts')->count());
        $this->assertSame(0, DB::connection('tenant')->table('store_stripe_currency_connections')->count());
    }

    public function test_backfill_uses_verified_default_currency_and_preserves_existing_usd_connection(): void
    {
        $this->prepareBackfill('acct_legacy');
        DB::connection('tenant')->table('currencies')->where('code', 'USD')->update(['is_default' => false]);
        DB::connection('tenant')->table('currencies')->insert([
            'store_id' => self::STORE_ID, 'code' => 'GBP', 'enabled' => true, 'is_default' => true, 'is_transactional' => true,
        ]);
        app(\App\Services\StripeCurrencyConnectionService::class)->connect(self::STORE_ID, 'USD', [
            'stripe_user_id' => 'acct_usd_existing', 'access_token' => 'usd-token-preserved', 'livemode' => false,
        ]);

        $this->assertSame(0, Artisan::call('stripe:backfill-currency-connections'));
        $this->assertSame('acct_legacy', DB::connection('tenant')->table('store_stripe_currency_connections')->where('currency', 'GBP')->value('stripe_account_id'));
        $this->assertSame('acct_usd_existing', DB::connection('tenant')->table('store_stripe_currency_connections')->where('currency', 'USD')->value('stripe_account_id'));
        $this->assertSame('usd-token-preserved', \App\Models\StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('USD')->first()->credentials['access_token']);
        $this->assertSame('GBP', DB::connection('central')->table('stripe_currency_accounts')->where('stripe_account_id', 'acct_legacy')->value('currency'));
    }

    public function test_backfill_skips_ambiguous_default_currency(): void
    {
        $this->prepareBackfill('acct_usd');
        DB::connection('tenant')->table('currencies')->insert([
            'store_id' => self::STORE_ID, 'code' => 'EUR', 'enabled' => true, 'is_default' => true, 'is_transactional' => true,
        ]);

        $this->assertNull(app(\App\Services\StripeCurrencyConnectionResolver::class)->defaultCurrency(self::STORE_ID));
        $this->assertSame(0, Artisan::call('stripe:backfill-currency-connections', ['--dry-run' => true]));
        $this->assertStringContainsString('"action":"skip"', Artisan::output());
    }

    public function test_backfill_reactivates_matching_inactive_mapping_and_is_repeatable(): void
    {
        $this->prepareBackfill('acct_usd');
        DB::connection('central')->table('stripe_currency_accounts')->insert([
            'store_id' => self::STORE_ID, 'currency' => 'USD', 'stripe_account_id' => 'acct_usd',
            'connection_type' => 'standard', 'livemode' => false, 'is_active' => false,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertSame(0, Artisan::call('stripe:backfill-currency-connections'));
        $this->assertTrue((bool) DB::connection('central')->table('stripe_currency_accounts')->where('stripe_account_id', 'acct_usd')->value('is_active'));
        $this->assertSame(0, Artisan::call('stripe:backfill-currency-connections'));
        $this->assertSame(1, DB::connection('central')->table('stripe_currency_accounts')->count());
        $this->assertSame(1, DB::connection('tenant')->table('store_stripe_currency_connections')->count());
    }

    public function test_backfill_recovers_tenant_only_partial_write_without_overwriting_it(): void
    {
        $this->prepareBackfill('acct_usd');
        \App\Models\StoreStripeCurrencyConnection::create([
            'store_id' => self::STORE_ID, 'currency' => 'USD', 'stripe_account_id' => 'acct_usd',
            'connection_type' => 'standard', 'livemode' => false, 'is_connected' => true,
            'is_enabled' => true, 'is_configured' => true, 'configuration' => ['preserve' => true],
            'credentials' => ['stripe_user_id' => 'acct_usd', 'access_token' => 'keep-existing-token', 'livemode' => false],
        ]);

        $this->assertSame(0, Artisan::call('stripe:backfill-currency-connections'));
        $this->assertSame(1, DB::connection('tenant')->table('store_stripe_currency_connections')->count());
        $this->assertSame(['preserve' => true], \App\Models\StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('USD')->first()->configuration);
        $this->assertSame('keep-existing-token', \App\Models\StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('USD')->first()->credentials['access_token']);
        $this->assertSame('acct_usd', DB::connection('central')->table('stripe_currency_accounts')->value('stripe_account_id'));
    }

    public function test_backfill_rejects_central_account_and_livemode_mismatches(): void
    {
        $this->prepareBackfill('acct_usd');
        DB::connection('central')->table('stripe_currency_accounts')->insert([
            'store_id' => 2, 'currency' => 'USD', 'stripe_account_id' => 'acct_usd',
            'connection_type' => 'standard', 'livemode' => false, 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertSame(1, Artisan::call('stripe:backfill-currency-connections', ['--dry-run' => true]));
        $this->assertStringContainsString('different store, currency, or livemode', Artisan::output());

        DB::connection('central')->table('stripe_currency_accounts')->delete();
        DB::connection('central')->table('stores')->where('store_hash', self::STORE_HASH)->update(['stripe_livemode' => true]);
        $this->assertSame(1, Artisan::call('stripe:backfill-currency-connections', ['--dry-run' => true]));
        $this->assertStringContainsString('account ID/livemode do not match', Artisan::output());
    }

    public function test_backfill_rejects_account_mismatch_and_snapshots_only_verified_payment_intents(): void
    {
        $this->prepareBackfill('acct_usd');
        foreach (['pi_legacy123', 'cs_session123', 'opaque-transaction'] as $identifier) {
            $orderId = DB::connection('tenant')->table('orders')->insertGetId(['store_id' => self::STORE_ID, 'currency_code' => 'USD']);
            DB::connection('tenant')->table('payments')->insert(['order_id' => $orderId, 'stripe_session_id' => $identifier]);
        }

        $this->assertSame(0, Artisan::call('stripe:backfill-currency-connections'));
        $this->assertSame('acct_usd', DB::connection('tenant')->table('payments')->where('stripe_session_id', 'pi_legacy123')->value('stripe_account_id'));
        $this->assertNull(DB::connection('tenant')->table('payments')->where('stripe_session_id', 'cs_session123')->value('stripe_account_id'));
        $this->assertNull(DB::connection('tenant')->table('payments')->where('stripe_session_id', 'opaque-transaction')->value('stripe_account_id'));
        $this->assertStringContainsString('Manual reconciliation required', Artisan::output());

        DB::connection('tenant')->table('store_stripe_currency_connections')->update(['stripe_account_id' => 'acct_conflict']);
        $this->assertSame(1, Artisan::call('stripe:backfill-currency-connections', ['--dry-run' => true]));
        $this->assertStringContainsString('different account ID', Artisan::output());
    }

    private function prepareBackfill(string $accountId): void
    {
        DB::connection('central')->table('stores')->where('store_hash', self::STORE_HASH)->update([
            'stripe_account_id' => $accountId, 'stripe_livemode' => false,
        ]);
        $this->method('stripe', true, true, [], [
            'stripe_user_id' => $accountId, 'access_token' => 'private-test-token', 'livemode' => false,
        ]);
        if (!Schema::connection('tenant')->hasTable('orders')) {
            Schema::connection('tenant')->create('orders', function (Blueprint $table) {
                $table->id(); $table->unsignedBigInteger('store_id'); $table->char('currency_code', 3);
            });
        }
        if (!Schema::connection('tenant')->hasTable('payments')) {
            Schema::connection('tenant')->create('payments', function (Blueprint $table) {
                $table->id(); $table->unsignedBigInteger('order_id'); $table->string('stripe_session_id')->nullable();
                $table->string('stripe_account_id')->nullable(); $table->boolean('stripe_livemode')->nullable();
                $table->char('stripe_currency', 3)->nullable();
            });
        }
    }

    private function signedConnectWebhook(bool $livemode, string $accountId = 'acct_legacy')
    {
        $secret = 'whsec_test_secret';
        config(['services.stripe.connect.webhook_secret' => $secret]);
        $payload = json_encode([
            'id' => 'evt_test_' . bin2hex(random_bytes(4)), 'object' => 'event', 'type' => 'account.updated',
            'account' => $accountId, 'livemode' => $livemode,
            'data' => ['object' => ['id' => $accountId, 'object' => 'account']],
        ]);
        $timestamp = time();
        $signature = hash_hmac('sha256', $timestamp . '.' . $payload, $secret);

        return $this->call('POST', '/api/stripe/connect/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => 't=' . $timestamp . ',v1=' . $signature,
        ], $payload);
    }

    private function cacheStripeState(string $state, string $storeHash, string $environment, string $currency = 'USD'): void
    {
        Cache::put(
            'stripe_connect_state:' . hash('sha256', $state),
            [
                'store_hash' => $storeHash,
                'environment' => $environment,
                'currency' => $currency,
                'created_at' => now()->timestamp,
            ],
            now()->addMinutes(10)
        );
    }

    /** Capability record of an account that can charge in $currency. */
    private function verifiedStatus(string $currency): array
    {
        return [
            'chargesEnabled' => true, 'cardPayments' => 'active', 'linkPayments' => 'active',
            'supportedCurrencies' => [strtoupper($currency)], 'verifiedAt' => now()->toIso8601String(),
        ];
    }

    /**
     * The storefront domain registered on the currency's account with Apple
     * Pay and Google Pay active (StripeWalletEligibilityService snapshot).
     */
    private function verifiedWallets(string $currency, string $applePay = 'active', string $googlePay = 'active', string $domain = 'shop.example.test'): void
    {
        DB::connection('central')->table('stores')->where('store_hash', self::STORE_HASH)
            ->update(['base_url' => 'https://' . $domain]);
        $connection = \App\Models\StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency($currency)->firstOrFail();
        $status = $connection->account_status ?? [];
        $status['wallets'] = [
            'domain' => $domain, 'domainChecked' => true, 'domainId' => 'pmd_test_1', 'domainEnabled' => true,
            'applePay' => ['status' => $applePay, 'error' => $applePay === 'active' ? null : 'Domain not verified'],
            'googlePay' => ['status' => $googlePay, 'error' => null],
            'paymentMethodConfiguration' => null,
            'verifiedAt' => now()->toIso8601String(),
        ];
        $connection->account_status = $status;
        $connection->save();
    }

    private function currencyConnection(string $currency, string $accountId, bool $enabled, bool $configured, array $configuration, bool $livemode = false): void
    {
        \App\Models\StoreStripeCurrencyConnection::create([
            'store_id' => self::STORE_ID, 'currency' => $currency, 'stripe_account_id' => $accountId,
            'connection_type' => 'standard', 'livemode' => $livemode, 'is_connected' => true,
            'is_enabled' => $enabled, 'is_configured' => $configured, 'configuration' => $configuration,
            'account_status' => $this->verifiedStatus($currency),
            'credentials' => ['stripe_user_id' => $accountId, 'access_token' => 'test-token-' . $accountId, 'livemode' => $livemode],
        ]);
        DB::connection('central')->table('stripe_currency_accounts')->insert([
            'store_id' => self::STORE_ID, 'currency' => $currency, 'stripe_account_id' => $accountId,
            'connection_type' => 'standard', 'livemode' => $livemode, 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function method(
        string $code,
        bool $enabled,
        bool $configured,
        array $configuration = [],
        array $credentials = [],
        ?array $countries = null,
        ?array $currencies = null,
        int $storeId = self::STORE_ID
    ): StorePaymentMethod {
        return StorePaymentMethod::create([
            'store_id' => $storeId,
            'method_code' => $code,
            'category' => $code === 'stripe' || $code === 'paypal'
                ? 'online'
                : 'offline',
            'display_name' => ucfirst(str_replace('_', ' ', $code)),
            'is_enabled' => $enabled,
            'is_configured' => $configured,
            'available_countries' => $countries === null
                ? null
                : ['all_countries' => false, 'countries' => $countries],
            'available_currencies' => $currencies,
            'configuration' => $configuration,
            'credentials' => $credentials,
        ]);
    }
}
