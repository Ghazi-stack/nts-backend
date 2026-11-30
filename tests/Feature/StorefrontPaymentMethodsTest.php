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
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

class StorefrontPaymentMethodsTest extends TestCase
{
    private const STORE_HASH = 'store-abcdefghijkl';
    private const STORE_ID = 10;

    protected function setUp(): void
    {
        parent::setUp();

        config([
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
            $table->timestamp('updated_at')->nullable();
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
        $this->app->instance(TenantCredentialResolver::class, $tenantResolver);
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
        StorePaymentMethodProvider::create([
            'store_id' => self::STORE_ID,
            'method_code' => 'apple_pay',
            'provider_code' => 'stripe',
            'is_enabled' => true,
            'is_available' => true,
        ]);

        $stripeResolver = Mockery::mock(StripePaymentSettingsResolver::class);
        $stripeResolver->shouldReceive('resolve')->with(self::STORE_ID, null)->andReturn([
            'active' => true,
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
            ->assertJsonPath('data.paymentMethods.0.paymentOptions.link', true)
            ->assertDontSee('STRIPE-ACCESS-SECRET')
            ->assertDontSee('acct_public_id');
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

        $this->withoutMiddleware()
            ->getJson('/api/dashboard/payment-settings/cash_on_delivery?currency=USD', [
                'storeId' => (string) self::STORE_ID,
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

        $this->withoutMiddleware()
            ->getJson('/api/dashboard/payment-settings/stripe/configuration?currency=USD', [
                'storeId' => (string) self::STORE_ID,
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
        $headers = ['storeId' => (string) self::STORE_ID];

        $this->withoutMiddleware()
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

        $this->withoutMiddleware()
            ->putJson('/api/dashboard/payment-settings/stripe/configuration', [
                'currency' => 'USD',
                'configuration' => [
                    'transactionType' => 'authorize_only',
                    'paymentMethods' => ['card' => true],
                ],
            ], $headers)->assertOk()
            ->assertJsonPath('data.configuration.transactionType', 'authorize_only');

        $this->withoutMiddleware()
            ->getJson('/api/dashboard/payment-settings/stripe/configuration?currency=GBP', $headers)
            ->assertOk()
            ->assertJsonPath('data.configuration.transactionType', 'authorize_capture')
            ->assertJsonPath('data.configuration.statementDescriptor', 'GBP STORE')
            ->assertJsonPath('data.configuration.paymentMethods.link', true)
            ->assertDontSee('currencySettings')
            ->assertDontSee('SHARED-STRIPE-TOKEN');

        $this->withoutMiddleware()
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

        $this->withoutMiddleware()
            ->putJson('/api/dashboard/payment-settings/stripe/configuration', [
                'currency' => 'GBP',
                'configuration' => [
                    'paymentMethods' => ['card' => true, 'ideal' => true],
                ],
            ], ['storeId' => (string) self::STORE_ID])->assertStatus(422);

        $this->withoutMiddleware()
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
            ], ['storeId' => (string) self::STORE_ID])->assertStatus(422);

        $this->withoutMiddleware()
            ->putJson('/api/dashboard/payment-settings/stripe/configuration', [
                'currency' => 'GBP',
                'configuration' => ['testMode' => false],
            ], ['storeId' => (string) self::STORE_ID])->assertStatus(422);
    }

    public function test_stripe_resolver_uses_currency_specific_settings_with_shared_credentials(): void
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

        $resolver = app(StripePaymentSettingsResolver::class);
        $usd = $resolver->resolve(self::STORE_ID, 'USD');
        $eur = $resolver->resolve(self::STORE_ID, 'EUR');

        $this->assertTrue($usd['active']);
        $this->assertSame('USD descriptor', $usd['settings']['statementDescriptor']);
        $this->assertTrue($usd['settings']['paymentMethods']['card']);
        $this->assertTrue($eur['active']);
        $this->assertSame('EUR descriptor', $eur['settings']['statementDescriptor']);
        $this->assertFalse($eur['settings']['paymentMethods']['card']);
        $this->assertStringNotContainsString(
            'SHARED-STRIPE-TOKEN',
            json_encode([$usd, $eur])
        );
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

        $this->withoutMiddleware()
            ->putJson('/api/dashboard/payment-settings/stripe/configuration?currency=USD', [
                'configuration' => [
                    'statementDescriptor' => 'USD descriptor',
                    'paymentMethods' => ['card' => true],
                ],
            ], [
                'storeId' => (string) self::STORE_ID,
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

        $this->withoutMiddleware()
            ->postJson('/api/dashboard/payment-settings/cash_on_delivery', [
                'currency' => 'USD',
                'configuration' => [
                    'deliveryInformation' => 'USD instructions',
                ],
            ], [
                'storeId' => (string) self::STORE_ID,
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

        $dashboard = $this->withoutMiddleware();
        $headers = ['storeId' => (string) self::STORE_ID];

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
            ->assertJsonPath('data.offline.0.configuration', [])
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
        $headers = ['storeId' => (string) self::STORE_ID];

        $this->withoutMiddleware()
            ->postJson('/api/dashboard/payment-settings/cash_on_delivery', [
                'currency' => 'GBP',
                'availableCountries' => ['allCountries' => false],
                'configuration' => ['deliveryInformation' => 'GBP COD instructions'],
            ], $headers)->assertStatus(422);

        $this->withoutMiddleware()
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

        $this->withoutMiddleware()
            ->getJson('/api/dashboard/payment-settings/cash_on_delivery?currency=GBP', $headers)
            ->assertOk()
            ->assertJsonPath('data.availableCountries.allCountries', false)
            ->assertJsonPath('data.availableCountries.countries', ['AS', 'AD', 'AO'])
            ->assertDontSee('currencySettings');

        $this->withoutMiddleware()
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

        $this->withoutMiddleware()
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

    public function test_currency_specific_stripe_disable_does_not_disconnect_oauth(): void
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
                    'payment_methods' => ['card' => true],
                ],
                'EUR' => [
                    'isEnabled' => true,
                    'isConfigured' => true,
                    'payment_methods' => ['card' => true],
                ],
            ],
        ], $credentials, null, ['*']);

        $disconnector = Mockery::mock(StripeAccountDisconnector::class);
        $disconnector->shouldNotReceive('disconnectForStoreId');
        $this->app->instance(StripeAccountDisconnector::class, $disconnector);

        $this->withoutMiddleware()
            ->patchJson('/api/dashboard/payment-settings/stripe/disable', [
                'currency' => 'USD',
            ], [
                'storeId' => (string) self::STORE_ID,
            ])->assertOk()
            ->assertJsonPath('data.isEnabled', false)
            ->assertJsonPath('data.isConfigured', false);

        $stored = $method->fresh();
        $this->assertSame($credentials, $stored->credentials);
        $this->assertTrue($stored->is_enabled);
        $this->assertSame(
            ['isEnabled' => true, 'isConfigured' => true, 'payment_methods' => ['card' => true]],
            $stored->configuration['currencySettings']['EUR']
        );
    }

    public function test_global_stripe_disable_still_uses_the_existing_disconnector(): void
    {
        $this->method('stripe', true, true, [], [
            'stripe_user_id' => 'acct_shared',
            'access_token' => 'SHARED-STRIPE-TOKEN',
            'livemode' => false,
        ]);

        $disconnector = Mockery::mock(StripeAccountDisconnector::class);
        $disconnector->shouldReceive('disconnectForStoreId')
            ->once()
            ->with(self::STORE_ID);
        $this->app->instance(StripeAccountDisconnector::class, $disconnector);

        $this->withoutMiddleware()
            ->patchJson('/api/dashboard/payment-settings/stripe/disable', [], [
                'storeId' => (string) self::STORE_ID,
            ])->assertOk()
            ->assertJsonPath('data.isEnabled', false)
            ->assertJsonPath('data.isConfigured', false);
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

    public function test_global_disable_still_clears_legacy_and_currency_configuration(): void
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

        app(\App\Services\PaymentSettingsService::class)
            ->disableMethod(self::STORE_ID, 'cash_on_delivery');

        $stored = $method->fresh();
        $this->assertFalse($stored->is_enabled);
        $this->assertFalse($stored->is_configured);
        $this->assertNull($stored->configuration);
        $this->assertNull($stored->credentials);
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
        $credentials = $method->fresh()->credentials;
        $this->assertSame('acct_fresh_test', $credentials['stripe_user_id']);
        $this->assertSame('tok_fresh_oauth_secret', $credentials['access_token']);
        $this->assertSame('rt_fresh_oauth_secret', $credentials['refresh_token']);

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

        $this->getJson('/api/web/stripe/connect/callback?code=fresh_mock_code')
            ->assertStatus(400)
            ->assertJsonPath('message', 'Stripe authorization state is missing or invalid.');

        $this->cacheStripeState('error-flow-state', self::STORE_HASH, 'sandbox');
        $this->getJson('/api/web/stripe/connect/callback?error=access_denied&state=error-flow-state')
            ->assertStatus(400)
            ->assertJsonPath('message', 'Stripe authorization was canceled or denied.');

        $this->cacheStripeState('missing-code-state', self::STORE_HASH, 'sandbox');
        $this->getJson('/api/web/stripe/connect/callback?state=missing-code-state')
            ->assertStatus(422)
            ->assertJsonPath('message', 'Stripe authorization code is missing or invalid.');

        $this->getJson('/api/web/stripe/connect/callback?code=fresh_mock_code&state=expired-or-mismatched-state')
            ->assertStatus(400)
            ->assertJsonPath('message', 'Invalid or expired Stripe connection state.');
        Http::assertNothingSent();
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

        $this->getJson('/api/web/stripe/connect/callback?code=' . $authCode . '&state=' . $state)
            ->assertStatus(422)
            ->assertJsonPath('message', 'Stripe could not complete this authorization. Start a fresh connection attempt.')
            ->assertDontSee($authCode)
            ->assertDontSee('sk_test_platform_secret')
            ->assertDontSee('Sensitive provider detail');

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
        $urls = $method->invoke($controller, self::STORE_ID);

        foreach ([
            'sandbox' => [
                'client_id' => 'ca_sandbox_client',
                'redirect_uri' => 'https://sandbox.example.test/api/web/stripe/connect/callback',
                'state_environment' => 'sandbox',
            ],
            'live' => [
                'client_id' => 'ca_live_client',
                'redirect_uri' => 'https://live.example.test/api/web/stripe/connect/callback',
                'state_environment' => 'live',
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
        }
    }

    private function cacheStripeState(string $state, string $storeHash, string $environment): void
    {
        Cache::put(
            'stripe_connect_state:' . hash('sha256', $state),
            [
                'store_hash' => $storeHash,
                'environment' => $environment,
                'created_at' => now()->timestamp,
            ],
            now()->addMinutes(10)
        );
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
