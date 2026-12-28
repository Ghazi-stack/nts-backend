<?php

namespace App\Services;

use App\Models\StorePaymentMethod;
use App\Models\StorePaymentMethodProvider;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

class PaymentSettingsService
{
    private const CATEGORY_ORDER = ['online', 'wallet', 'offline'];

    public function getMethods(int $storeId)
    {
        return StorePaymentMethod::forStore($storeId)
            ->orderBy('id')
            ->get()
            ->sortBy(fn (StorePaymentMethod $method) => array_search(
                $method->category,
                self::CATEGORY_ORDER,
                true
            ))
            ->values();
    }

    public function getMethod(int $storeId, string $methodCode): ?StorePaymentMethod
    {
        return StorePaymentMethod::forStore($storeId)
            ->where('method_code', $methodCode)
            ->first();
    }

    public function getActiveMethods(int $storeId)
    {
        return StorePaymentMethod::forStore($storeId)
            ->enabled()
            ->configured()
            ->orderByRaw("FIELD(category, 'online', 'wallet', 'offline')")
            ->orderBy('id')
            ->get();
    }

    /**
     * Resolve either the legacy store-wide settings or one currency's settings.
     * The internal currency map is never returned as part of configuration.
     */
    public function getEffectiveSettings(
        StorePaymentMethod $method,
        ?string $currency = null
    ): array {
        if ($method->method_code === 'stripe' && $currency !== null
            && !StripeConnectAccountResolver::connectEnabled()) {
            return $this->platformStripeSettings($method, strtoupper(trim($currency)));
        }

        if ($method->method_code === 'stripe' && $currency !== null) {
            $currency = strtoupper(trim($currency));
            try {
                $resolvedConnection = app(StripeCurrencyConnectionResolver::class)->resolve((int) $method->store_id, $currency);
            } catch (RuntimeException $e) {
                // Tenant and central records for this currency disagree (one is
                // missing, or account/environment differ). Stripe is
                // unavailable for this currency only; nothing else fails.
                \Illuminate\Support\Facades\Log::warning('Stripe currency connection is inconsistent; Stripe is unavailable for this currency.', [
                    'store_id' => (int) $method->store_id,
                    'currency' => $currency,
                    'reason' => $e->getMessage(),
                ]);

                return [
                    'isEnabled' => false, 'isConfigured' => false, 'configuration' => [],
                    'availableCountries' => null, 'isCurrencySpecific' => true,
                    'connectionError' => 'connection_inconsistent',
                ];
            }
            if ($resolvedConnection && !$resolvedConnection['legacy']) {
                $entry = $this->stripeCurrencyEntry($method, $currency);

                return [
                    'isEnabled' => (bool) $resolvedConnection['isEnabled']
                        && (bool) ($entry['isEnabled'] ?? true),
                    'isConfigured' => (bool) $resolvedConnection['isConfigured']
                        && (bool) ($entry['isConfigured'] ?? true),
                    'configuration' => $resolvedConnection['configuration'] ?? [],
                    'availableCountries' => $resolvedConnection['availableCountries'] ?? null,
                    'isCurrencySpecific' => true,
                ];
            }
            if ($resolvedConnection && $resolvedConnection['legacy']) {
                $configuration = $resolvedConnection['configuration'] ?? [];
                $entry = $method->configuration['currencySettings'][$currency] ?? null;
                unset($configuration['isEnabled'], $configuration['isConfigured'], $configuration['available_countries'], $configuration['currencySettings'], $configuration['stripeLifecycle']);
                return [
                    'isEnabled' => (bool) ($entry['isEnabled'] ?? $resolvedConnection['isEnabled']),
                    'isConfigured' => (bool) ($entry['isConfigured'] ?? $resolvedConnection['isConfigured']),
                    'configuration' => $configuration,
                    'availableCountries' => $entry['available_countries'] ?? $method->available_countries,
                    'isCurrencySpecific' => true,
                ];
            }
            return [
                'isEnabled' => false, 'isConfigured' => false, 'configuration' => [],
                'availableCountries' => null, 'isCurrencySpecific' => true,
            ];
        }
        $storedConfiguration = $method->configuration ?? [];
        $currencySettings = $storedConfiguration['currencySettings'] ?? [];

        if ($currency !== null) {
            $currency = strtoupper(trim($currency));

            if (is_array($currencySettings)
                && array_key_exists($currency, $currencySettings)) {
                $entry = is_array($currencySettings[$currency])
                    ? $currencySettings[$currency]
                    : [];
                $configuration = $entry;
                unset($configuration['isEnabled'], $configuration['isConfigured']);
                unset($configuration['available_countries']);
                if ($method->method_code === 'stripe') {
                    unset(
                        $configuration['connection_type'],
                        $configuration['account_id'],
                        $configuration['livemode']
                    );
                }

                return [
                    'isEnabled' => (bool) ($entry['isEnabled'] ?? false),
                    'isConfigured' => array_key_exists('isConfigured', $entry)
                        ? (bool) $entry['isConfigured']
                        : $this->isConfigurationComplete(
                            $method->method_code,
                            $configuration,
                            $method->credentials ?? []
                        ),
                    'configuration' => $configuration,
                    'availableCountries' => $entry['available_countries']
                        ?? $method->available_countries,
                    'isCurrencySpecific' => true,
                ];
            }

        }

        // Stripe OAuth is a shared connection, not a currency-level
        // enablement decision. Once the record has entered the
        // currencySettings architecture, an unlisted (or unspecified)
        // currency is unavailable instead of falling back to legacy
        // store-wide flags. Records without this map retain legacy behavior.
        if ($method->method_code === 'stripe'
            && array_key_exists('currencySettings', $storedConfiguration)
            && is_array($currencySettings)) {
            return [
                'isEnabled' => false,
                'isConfigured' => false,
                'configuration' => [],
                'availableCountries' => null,
                'isCurrencySpecific' => true,
            ];
        }

        unset($storedConfiguration['currencySettings'], $storedConfiguration['stripeLifecycle']);

        return [
            'isEnabled' => (bool) $method->is_enabled,
            'isConfigured' => (bool) $method->is_configured,
            'configuration' => $storedConfiguration,
            'availableCountries' => $method->available_countries,
            'isCurrencySpecific' => false,
        ];
    }

    /**
     * Stripe settings for one currency in legacy platform mode
     * (STRIPE_CONNECT_ENABLED=false). Payments are charged on the platform
     * account and never use a connected account, so availability follows the
     * store's own Stripe payment settings rather than a connected-account
     * association, which stores registered before the central registry
     * (CopyStoresToCentralRegistry) do not have. Same stored sources and
     * precedence as connect mode:
     *
     * 1. this currency's store_stripe_currency_connections row (also carries
     *    disable/revoke state);
     * 2. this currency's currencySettings entry on the stripe record;
     * 3. the store-wide (legacy) flags, for the store default currency only
     *    (as StripeCurrencyConnectionResolver::resolveLegacyDefaultConnection
     *    does in connect mode).
     */
    private function platformStripeSettings(StorePaymentMethod $method, string $currency): array
    {
        $unavailable = [
            'isEnabled' => false, 'isConfigured' => false, 'configuration' => [],
            'availableCountries' => null, 'isCurrencySpecific' => true,
        ];
        $strip = fn (array $configuration) => array_diff_key($configuration, array_flip([
            'isEnabled', 'isConfigured', 'available_countries', 'currencySettings', 'stripeLifecycle',
            'connection_type', 'account_id', 'livemode',
        ]));

        $connection = \App\Models\StoreStripeCurrencyConnection::forStore((int) $method->store_id)
            ->forCurrency($currency)
            ->first();
        if ($connection) {
            $entry = $this->stripeCurrencyEntry($method, $currency);

            return [
                'isEnabled' => (bool) $connection->is_enabled && (bool) ($entry['isEnabled'] ?? true),
                'isConfigured' => (bool) $connection->is_configured && (bool) ($entry['isConfigured'] ?? true),
                'configuration' => $strip($connection->configuration ?? []),
                'availableCountries' => $connection->available_countries,
                'isCurrencySpecific' => true,
            ];
        }

        $stored = $method->configuration ?? [];
        $currencySettings = $stored['currencySettings'] ?? null;
        $entry = is_array($currencySettings) ? ($currencySettings[$currency] ?? null) : null;
        if (is_array($entry)) {
            return [
                'isEnabled' => (bool) ($entry['isEnabled'] ?? false),
                'isConfigured' => (bool) ($entry['isConfigured'] ?? false),
                'configuration' => $strip($entry),
                'availableCountries' => $entry['available_countries'] ?? $method->available_countries,
                'isCurrencySpecific' => true,
            ];
        }

        if (app(StripeCurrencyConnectionResolver::class)->defaultCurrency((int) $method->store_id) !== $currency) {
            return $unavailable;
        }

        return [
            'isEnabled' => (bool) $method->is_enabled,
            'isConfigured' => (bool) $method->is_configured,
            'configuration' => $strip($stored),
            'availableCountries' => $method->available_countries,
            // The legacy store-wide record is the default currency's own setup.
            'isCurrencySpecific' => true,
        ];
    }

    /**
     * The stripe record's currencySettings entry for one currency, if any.
     *
     * Stripe keeps currency state in two places: the stripe record's
     * currencySettings (written by every dashboard save/enable/disable) and
     * the currency's store_stripe_currency_connections row (connection state,
     * also changed by disconnect and Stripe's revocation webhook, which do not
     * touch currencySettings). Stripe is available for a currency only when
     * neither says it is disabled or unconfigured.
     */
    private function stripeCurrencyEntry(StorePaymentMethod $method, string $currency): ?array
    {
        $entry = ($method->configuration ?? [])['currencySettings'][$currency] ?? null;

        return is_array($entry) ? $entry : null;
    }

    /**
     * Return enabled, configured methods that match storefront filters.
     * A missing filter does not make a method unavailable; configured
     * restrictions are applied when the shopper supplies that dimension.
     */
    public function getStorefrontMethods(
        int $storeId,
        ?string $currency = null,
        ?string $country = null,
        // The store's methods when the caller asks for several currencies.
        ?\Illuminate\Support\Collection $storeMethods = null
    ) {
        $currency = $currency !== null ? strtoupper(trim($currency)) : null;
        $country = $country !== null ? strtoupper(trim($country)) : null;

        // Keep this query portable across supported tenant database drivers;
        // the dashboard's getActiveMethods currently orders with MySQL FIELD().
        return ($storeMethods ?? StorePaymentMethod::forStore($storeId)
            ->orderBy('id')
            ->get())
            ->filter(function (StorePaymentMethod $method) use ($currency, $country) {
                $effective = $this->getEffectiveSettings($method, $currency);

                if (!$effective['isEnabled'] || !$effective['isConfigured']) {
                    return false;
                }

                if ($currency !== null && !$this->acceptsCurrency($method, $currency)) {
                    return false;
                }

                if ($country !== null) {
                    $availability = $effective['availableCountries'];

                    if (is_array($availability)
                        && !($availability['all_countries'] ?? false)) {
                        $countries = array_map(
                            fn ($code) => strtoupper(trim((string) $code)),
                            $availability['countries'] ?? []
                        );

                        if (!in_array($country, $countries, true)) {
                            return false;
                        }
                    }
                }

                return true;
            })
            ->sortBy(fn (StorePaymentMethod $method) => array_search(
                $method->category,
                self::CATEGORY_ORDER,
                true
            ))
            ->values();
    }

    // public function getGroupedMethods(int $storeId): array
    // {
    //     $methods = $this->getMethods($storeId);

    //     $grouped = [];

    //     foreach (self::CATEGORY_ORDER as $category) {
    //         $grouped[$category] = $methods
    //             ->where('category', $category)
    //             ->values();
    //     }

    //     return $grouped;
    // }

    
    public function getGroupedMethods(
        int $storeId,
        ?string $currency = null
    ): array {
        // Methods excluded from the defaults (e.g. PayPal) are not listed,
        // even where a merchant-configured row was kept.
        $methods = $this->getMethods($storeId)
            ->reject(fn ($method) => $this->isExcludedMethod((string) $method->method_code))
            ->values();

        // Without a selected currency, show offline methods only.
        if ($currency === null || trim($currency) === '') {
            $methods = $methods
                ->where('category', 'offline')
                ->values();
        } else {
            $currency = strtoupper(trim($currency));

            $methods = $methods
                ->filter(fn ($method) => $this->acceptsCurrency($method, $currency))
                ->values();
        }

        $grouped = [];

        foreach (self::CATEGORY_ORDER as $category) {
            $grouped[$category] = $methods
                ->where('category', $category)
                ->values();
        }

        return $grouped;
    }

    /**
     * Whether a method's currency list accepts this currency.
     *
     * NULL means the record predates currency restrictions: rows created by
     * PaymentMethodsSeeder (tenants:seed-payment-methods) or before the
     * tenants:backfill-payment-currencies wildcard backfill. Those are
     * unrestricted, exactly as the backfill's ['*'] makes them. An explicit
     * list, including an empty one, is enforced as saved.
     */
    public function acceptsCurrency(StorePaymentMethod $method, string $currency): bool
    {
        $currencies = $method->available_currencies;

        if ($currencies === null) {
            return true;
        }

        if (!is_array($currencies)) {
            return false;
        }

        $currencies = array_map(
            fn ($code) => strtoupper(trim((string) $code)),
            $currencies
        );

        return in_array('*', $currencies, true)
            || in_array(strtoupper(trim($currency)), $currencies, true);
    }

    public function getCatalog(): array
    {
        return config('payment_methods.methods', []);
    }

    /**
     * Methods temporarily excluded (config payment_methods.excludedDefaults,
     * e.g. PayPal): never seeded, untouched default rows removed by
     * app:migrate-all-tenants, and hidden from the dashboard. Their catalog
     * entries and integration code stay (order history still reads them);
     * removing a code from the list restores the method.
     */
    public function isExcludedMethod(string $methodCode): bool
    {
        return in_array(
            $methodCode,
            array_map('strval', (array) config('payment_methods.excludedDefaults', [])),
            true
        );
    }

    /** The catalog shown in the dashboard: without excluded methods or providers. */
    public function getDashboardCatalog(): array
    {
        $methods = [];

        foreach ($this->getCatalog() as $code => $method) {
            if ($this->isExcludedMethod((string) ($method['methodCode'] ?? $code))) {
                continue;
            }
            if (isset($method['supportedProviders']) && is_array($method['supportedProviders'])) {
                $method['supportedProviders'] = array_values(array_filter(
                    $method['supportedProviders'],
                    fn ($provider) => !$this->isExcludedMethod((string) $provider)
                ));
            }
            $methods[$code] = $method;
        }

        return $methods;
    }

    public function getCatalogMethod(string $methodCode): ?array
    {
        $catalog = $this->getCatalog();

        return $catalog[$methodCode] ?? null;
    }

    public function isEnabled(
        int $storeId,
        string $methodCode,
        ?string $currency = null
    ): bool
    {
        $method = $this->getMethod($storeId, $methodCode);

        if (!$method) {
            return false;
        }

        $effective = $this->getEffectiveSettings($method, $currency);

        return $effective['isEnabled'] && $effective['isConfigured'];
    }

    public function getConfiguration(
        int $storeId,
        string $methodCode,
        ?string $currency = null
    ): ?array
    {
        $method = $this->getMethod($storeId, $methodCode);

        return $method
            ? $this->getEffectiveSettings($method, $currency)['configuration']
            : null;
    }

    public function getCredentials(int $storeId, string $methodCode): ?array
    {
        $method = $this->getMethod($storeId, $methodCode);

        if (!$method || !$method->is_configured) {
            return null;
        }

        return $method->credentials ?? [];
    }

    /**
     * Determine whether the method has completed its required setup.
     * Credentials are deliberately not considered complete merely
     * because an arbitrary credentials array was submitted.
     */
    private function isConfigurationComplete(
        string $methodCode,
        array $configuration,
        array $credentials
    ): bool {
        $requiredFields = [
            'bank_deposit' => ['account_information'],
            'cash_on_delivery' => ['delivery_information'],
            'check' => ['payment_information'],
            'money_order' => ['payment_information'],
            'pay_in_store' => ['payment_information'],
        ];

        if (isset($requiredFields[$methodCode])) {
            foreach ($requiredFields[$methodCode] as $field) {
                if (empty(trim((string) ($configuration[$field] ?? '')))) {
                    return false;
                }
            }

            return true;
        }

        // Stripe is configured through Stripe Connect OAuth.
        if ($methodCode === 'stripe') {
            return !empty($credentials['stripe_user_id'])
                && !empty($credentials['access_token']);
        }

        // PayPal is not considered configured until its credentials
        // have been supplied. Actual API verification is a later step.
        if ($methodCode === 'paypal') {
            return !empty($credentials['client_id'])
                && !empty($credentials['client_secret']);
        }

        // Wallets require a verified provider, not just a saved form.
        if (in_array($methodCode, ['apple_pay', 'google_pay'], true)) {
            return false;
        }

        return false;
    }

    // public function saveConfiguration(
    //     int $storeId,
    //     string $methodCode,
    //     array $data
    // ): StorePaymentMethod {
    //     return DB::connection('tenant')->transaction(function () use (
    //         $storeId,
    //         $methodCode,
    //         $data
    //     ) {
    //         $method = StorePaymentMethod::forStore($storeId)
    //             ->where('method_code', $methodCode)
    //             ->lockForUpdate()
    //             ->first();

    //         if (!$method) {
    //             throw new RuntimeException(
    //                 'Payment method not found for this store.'
    //             );
    //         }

    //         if (array_key_exists('display_name', $data)) {
    //             $method->display_name = $data['display_name'];
    //         }

    //         if (array_key_exists('available_countries', $data)) {
    //             $method->available_countries = $data['available_countries'];
    //         }

    //         if (array_key_exists('configuration', $data)) {
    //             $method->configuration = array_replace_recursive(
    //                 $method->configuration ?? [],
    //                 $data['configuration'] ?? []
    //             );
    //         }

    //         if (array_key_exists('credentials', $data)) {
    //             $method->credentials = array_merge(
    //                 $method->credentials ?? [],
    //                 $data['credentials'] ?? []
    //             );
    //         }

    //         $method->is_configured = $this->isConfigurationComplete(
    //             $methodCode,
    //             $method->configuration ?? [],
    //             $method->credentials ?? []
    //         );

    //         // Do not silently leave an enabled method active if its
    //         // required configuration has become incomplete.
    //         if (!$method->is_configured) {
    //             $method->is_enabled = false;
    //         }

    //         $method->save();

    //         return $method->fresh();
    //     });
    // }

    public function saveConfiguration(
        int $storeId,
        string $methodCode,
        array $data
    ): StorePaymentMethod {
        return DB::connection('tenant')->transaction(function () use (
            $storeId,
            $methodCode,
            $data
        ) {
            $method = StorePaymentMethod::forStore($storeId)
                ->where('method_code', $methodCode)
                ->lockForUpdate()
                ->first();

            if (!$method) {
                throw new RuntimeException(
                    'Payment method not found for this store.'
                );
            }

            if (array_key_exists('display_name', $data)) {
                $method->display_name = $data['display_name'];
            }

            if (array_key_exists('available_countries', $data)) {
                $method->available_countries = $data['available_countries'];
            }

            // Save supported currency codes.
            if (array_key_exists('available_currencies', $data)) {
                $method->available_currencies = $data['available_currencies'];
            }

            if (array_key_exists('configuration', $data)) {
                $existingCurrencySettings = $method->configuration['currencySettings'] ?? null;
                $configuration = array_replace_recursive(
                    $method->configuration ?? [],
                    array_diff_key($data['configuration'] ?? [], [
                        'currencySettings' => true,
                    ])
                );

                // Assigned whole: an indirect write to the cast attribute
                // would throw, failing the save (display name included).
                if (is_array($existingCurrencySettings)) {
                    $configuration['currencySettings'] = $existingCurrencySettings;
                }
                $method->configuration = $configuration;
            }

            if (array_key_exists('credentials', $data)) {
                $method->credentials = array_merge(
                    $method->credentials ?? [],
                    $data['credentials'] ?? []
                );
            }

            // Central rule (configurationReadiness): enable automatically when
            // the configuration is complete and ready; keep it disabled otherwise.
            $method->is_configured = $this->configurationReadiness(
                $method,
                $method->configuration ?? []
            )['configured'];
            $method->is_enabled = $method->is_configured;

            $method->save();

            return $method->fresh();
        });
    }

    /**
     * Central activation rule for every payment method: whether saved
     * configuration (store-wide, or for one currency) is complete and the
     * method is ready to take payments. A ready method is configured and
     * enabled on save; anything else is saved but stays disabled.
     *
     * - Offline methods: their required instructions are filled in.
     * - PayPal: client ID and secret are present.
     * - Stripe: never credentials alone. Connect mode needs this currency's
     *   connection and a Stripe-verified account that can charge in it;
     *   platform mode needs the platform keys. A payment-option selection
     *   that turns every option off is not ready.
     * - Wallets: enabled through their provider, never by a saved form.
     *
     * @return array{configured: bool, reason: ?string}
     */
    public function configurationReadiness(StorePaymentMethod $method, array $configuration, ?string $currency = null): array
    {
        if ($method->method_code !== 'stripe') {
            $complete = $this->isConfigurationComplete($method->method_code, $configuration, $method->credentials ?? []);

            return ['configured' => $complete, 'reason' => $complete ? null : 'configuration_incomplete'];
        }

        $storeId = (int) $method->store_id;
        $currency = $currency !== null
            ? strtoupper(trim($currency))
            : app(StripeCurrencyConnectionResolver::class)->defaultCurrency($storeId);
        if ($currency === null) {
            return ['configured' => false, 'reason' => 'currency_unresolved'];
        }

        $options = $configuration['payment_methods'] ?? null;
        if (is_array($options) && $options !== [] && !in_array(true, array_map('boolval', $options), true)) {
            return ['configured' => false, 'reason' => 'no_payment_options_enabled'];
        }

        if (!StripeConnectAccountResolver::connectEnabled()) {
            $platform = StripePlatformKeys::legacy();
            $secret = config('services.stripe.secret');
            if ($platform['reason'] === StripePlatformKeys::MISMATCH) {
                return ['configured' => false, 'reason' => StripePlatformKeys::MISMATCH];
            }

            return $platform['key'] !== null && is_string($secret) && $secret !== ''
                ? ['configured' => true, 'reason' => null]
                : ['configured' => false, 'reason' => 'platform_not_configured'];
        }

        $connection = \App\Models\StoreStripeCurrencyConnection::forStore($storeId)->forCurrency($currency)->first();
        if (!$connection || !$connection->is_connected) {
            return ['configured' => false, 'reason' => 'not_connected'];
        }
        // Same rule as activation on connect (syncActivation). Taking a
        // payment still requires a chargeable account (optionsForRequest).
        $readiness = StripeConnectAccountResolver::activationReadiness(
            $connection->account_status,
            $connection->livemode === null ? null : (bool) $connection->livemode,
            $currency
        );

        return $readiness['ready']
            ? ['configured' => true, 'reason' => null]
            : ['configured' => false, 'reason' => $readiness['reason']];
    }

    /** Save configuration for one currency without modifying global state. */
    public function saveCurrencyConfiguration(
        int $storeId,
        string $methodCode,
        string $currency,
        array $configuration,
        ?array $availableCountries = null,
        ?string $displayName = null
    ): StorePaymentMethod {
        $currency = strtoupper(trim($currency));
        // Set inside the transaction; the eligibility check is scheduled
        // only once the save is committed.
        $eligibilityCheck = null;

        $saved = DB::connection('tenant')->transaction(function () use (
            $storeId,
            $methodCode,
            $currency,
            $configuration,
            $availableCountries,
            $displayName,
            &$eligibilityCheck
        ) {
            $method = StorePaymentMethod::forStore($storeId)
                ->where('method_code', $methodCode)
                ->lockForUpdate()
                ->first();

            if (!$method) {
                throw new RuntimeException('Payment method not found for this store.');
            }

            // The display name is method-level; omitted keeps the saved one.
            if ($displayName !== null) {
                $method->display_name = $displayName;
            }

            $stored = $method->configuration ?? [];
            $currencySettings = $stored['currencySettings'] ?? [];
            $currencySettings = is_array($currencySettings) ? $currencySettings : [];
            if (is_array($currencySettings[$currency] ?? null)) {
                $entry = $currencySettings[$currency];
                unset($entry['isEnabled'], $entry['isConfigured']);
            } else {
                $entry = $stored;
                unset($entry['currencySettings'], $entry['stripeLifecycle']);
            }

            if ($methodCode === 'stripe') {
                unset(
                    $entry['connection_type'],
                    $entry['account_id'],
                    $entry['livemode']
                );
            }

            $configuration = array_diff_key($configuration, [
                'currencySettings' => true,
                'isEnabled' => true,
                'isConfigured' => true,
            ]);

            $entry = array_replace_recursive($entry, $configuration);

            if ($availableCountries !== null) {
                $allCountries = (bool) ($availableCountries['all_countries'] ?? false);
                $entry['available_countries'] = [
                    'all_countries' => $allCountries,
                    'countries' => $allCountries
                        ? []
                        : array_values($availableCountries['countries'] ?? []),
                ];
            }

            $stripeConnection = $methodCode === 'stripe'
                ? \App\Models\StoreStripeCurrencyConnection::forStore($storeId)->forCurrency($currency)->first()
                : null;

            // Central rule: valid, ready configuration is configured and
            // enabled; anything else is saved but stays disabled.
            $readiness = $this->configurationReadiness($method, $entry, $currency);
            $isConfigured = $readiness['configured'];
            // A deliberate Stripe disable for this currency is kept until an
            // explicit enable; saving settings does not lift it.
            $userDisabled = $methodCode === 'stripe'
                && !empty($stored['stripeLifecycle'][$currency]['disabledByUser']);
            $isEnabled = $isConfigured && !$userDisabled;

            if ($methodCode === 'stripe' && !$userDisabled) {
                if ($isEnabled) {
                    unset($stored['stripeLifecycle'][$currency]);
                } elseif ($stripeConnection && $stripeConnection->is_connected) {
                    // Saved, but the account is not chargeable yet: activate
                    // once a status refresh confirms it.
                    $stored['stripeLifecycle'][$currency] = ['activationPending' => true];
                }
            }

            $currencySettings[$currency] = array_merge(
                $entry,
                [
                    'isEnabled' => $isEnabled,
                    'isConfigured' => $isConfigured,
                ]
            );
            $stored['currencySettings'] = $currencySettings;

            if ($methodCode === 'stripe' && $stripeConnection) {
                $stripeConnection->configuration = $entry;
                $stripeConnection->available_countries = $entry['available_countries'] ?? $stripeConnection->available_countries ?? $method->available_countries;
                $stripeConnection->is_enabled = $isEnabled;
                $stripeConnection->is_configured = $isConfigured;
                $stripeConnection->save();

                $eligibilityCheck = $stripeConnection;
            }

            $method->configuration = $stored;
            $method->save();

            return $method->fresh();
        });

        // Saved: re-check the eligibility of every option (card, wallets,
        // Link, Adaptive Pricing) from Stripe, on the connection's own
        // account and environment, after the response - on every save,
        // changed or not (StripeWalletEligibilityRefresher).
        if ($eligibilityCheck !== null) {
            app(StripeWalletEligibilityRefresher::class)->scheduleAfterSettingsSave(
                $storeId,
                $currency,
                $eligibilityCheck
            );
        }

        return $saved;
    }

    /** Enable one configured currency, preserving every other entry. */
    public function enableCurrency(
        int $storeId,
        string $methodCode,
        string $currency
    ): StorePaymentMethod {
        $currency = strtoupper(trim($currency));

        return DB::connection('tenant')->transaction(function () use (
            $storeId,
            $methodCode,
            $currency
        ) {
            $method = StorePaymentMethod::forStore($storeId)
                ->where('method_code', $methodCode)
                ->lockForUpdate()
                ->first();

            if (!$method) {
                throw new RuntimeException('Payment method not found.');
            }

            $stored = $method->configuration ?? [];
            $currencySettings = $stored['currencySettings'] ?? [];
            $currencySettings = is_array($currencySettings) ? $currencySettings : [];

            if (array_key_exists($currency, $currencySettings)
                && is_array($currencySettings[$currency])) {
                $entry = $currencySettings[$currency];
                unset($entry['isEnabled'], $entry['isConfigured']);
            } else {
                $entry = $stored;
                unset($entry['currencySettings'], $entry['stripeLifecycle']);
            }

            if ($methodCode === 'stripe') {
                unset(
                    $entry['connection_type'],
                    $entry['account_id'],
                    $entry['livemode']
                );
            }

            if (!$this->isConfigurationComplete(
                $methodCode,
                $entry,
                $methodCode === 'stripe'
                    ? ((\App\Models\StoreStripeCurrencyConnection::forStore($storeId)->forCurrency($currency)->first()?->credentials) ?? [])
                    : ($method->credentials ?? [])
            )) {
                throw new RuntimeException(
                    'Please complete the required configuration for this currency before enabling this payment method.'
                );
            }

            $currencySettings[$currency] = array_merge(
                $entry,
                ['isEnabled' => true, 'isConfigured' => true]
            );
            $stored['currencySettings'] = $currencySettings;
            if ($methodCode === 'stripe') {
                // An explicit enable lifts a previous explicit disable.
                unset($stored['stripeLifecycle'][$currency]);
                $connection = \App\Models\StoreStripeCurrencyConnection::forStore($storeId)->forCurrency($currency)->first();
                if (!$connection || !$connection->is_connected) {
                    throw new RuntimeException('Connect a Stripe account for this currency before enabling Stripe.');
                }
                $connection->configuration = $entry;
                $connection->is_enabled = true;
                $connection->is_configured = true;
                $connection->save();
            }
            $method->configuration = $stored;
            $method->save();

            return $method->fresh();
        });
    }

    /**
     * Disable one currency without clearing shared provider credentials.
     *
     * Legacy store-level Stripe credentials are shared and are retained. A
     * dedicated Stripe currency connection belongs to this currency only, so
     * its connected account is revoked and its local credentials, account
     * references and settings are cleared, matching the global disable.
     */
    public function disableCurrency(
        int $storeId,
        string $methodCode,
        string $currency
    ): StorePaymentMethod {
        $currency = strtoupper(trim($currency));

        // Disable locally first so checkout fails closed even if the
        // subsequent Stripe revocation cannot be completed.
        $method = $this->disableCurrencySettings($storeId, $methodCode, $currency);

        if ($methodCode === 'stripe') {
            $this->revokeStripeCurrencyConnection($storeId, $currency);
            $method = $method->fresh();
        }

        return $method;
    }

    private function revokeStripeCurrencyConnection(int $storeId, string $currency): void
    {
        $connection = \App\Models\StoreStripeCurrencyConnection::forStore($storeId)
            ->forCurrency($currency)
            ->first();

        // Always run: a connected record is revoked at Stripe, and any record
        // for this currency (connected or stale) is deleted.
        $accountId = $connection && $connection->is_connected
            ? (string) ($connection->stripe_account_id ?? '')
            : '';

        try {
            app(StripeCurrencyConnectionService::class)->disconnect($storeId, $currency);
        } catch (\Throwable $e) {
            if (!$e instanceof RuntimeException) {
                report($e);
            }

            throw new RuntimeException(
                "Stripe was disabled for {$currency}, but its connected account could not be disconnected. "
                . 'Disable it again to retry.',
                0,
                $e
            );
        }

        if ($accountId === '') {
            return;
        }

        DB::connection('tenant')->transaction(function () use ($storeId, $accountId) {

            // A backfilled default-currency account is also referenced by the
            // legacy store-level record. Its tokens were just revoked, so they
            // must not remain stored. Other currency settings are preserved.
            $method = StorePaymentMethod::forStore($storeId)
                ->where('method_code', 'stripe')
                ->lockForUpdate()
                ->first();

            if (!$method || !hash_equals(
                (string) (($method->credentials ?? [])['stripe_user_id'] ?? ''),
                $accountId
            )) {
                return;
            }

            $configuration = $method->configuration ?? [];
            if (hash_equals((string) ($configuration['account_id'] ?? ''), $accountId)) {
                unset(
                    $configuration['connection_type'],
                    $configuration['account_id'],
                    $configuration['livemode']
                );
            }

            $method->credentials = null;
            $method->configuration = $configuration;
            $method->save();
        });
    }

    private function disableCurrencySettings(
        int $storeId,
        string $methodCode,
        string $currency
    ): StorePaymentMethod {
        return DB::connection('tenant')->transaction(function () use (
            $storeId,
            $methodCode,
            $currency
        ) {
            $method = StorePaymentMethod::forStore($storeId)
                ->where('method_code', $methodCode)
                ->lockForUpdate()
                ->first();

            if (!$method) {
                throw new RuntimeException('Payment method not found.');
            }

            $stored = $method->configuration ?? [];
            $currencySettings = $stored['currencySettings'] ?? [];
            $currencySettings = is_array($currencySettings) ? $currencySettings : [];
            if ($method->category === 'offline') {
                // Offline methods: only this currency's isEnabled (and
                // isConfigured, which follows it) changes; its saved settings
                // are kept for re-enabling.
                $entry = is_array($currencySettings[$currency] ?? null)
                    ? $currencySettings[$currency]
                    : array_diff_key($stored, ['currencySettings' => true, 'stripeLifecycle' => true]);
                $currencySettings[$currency] = array_merge($entry, ['isEnabled' => false, 'isConfigured' => false]);
            } else {
                $currencySettings[$currency] = [
                    'isEnabled' => false,
                    'isConfigured' => false,
                ];
            }
            if ($methodCode === 'stripe') {
                $connection = \App\Models\StoreStripeCurrencyConnection::forStore($storeId)->forCurrency($currency)->first();
                if ($connection) {
                    $connection->configuration = [];
                    $connection->available_countries = null;
                    $connection->is_enabled = false;
                    $connection->is_configured = false;
                    $connection->save();
                }
                // A deliberate disable: reconnecting this currency must not
                // re-enable it; only an explicit enable does.
                $stored['stripeLifecycle'][$currency] = ['disabledByUser' => true];
            }
            $stored['currencySettings'] = $currencySettings;

            $method->configuration = $stored;
            $method->save();

            return $method->fresh();
        });
    }

    public function enableMethod(
        int $storeId,
        string $methodCode
    ): StorePaymentMethod {
        return DB::connection('tenant')->transaction(function () use (
            $storeId,
            $methodCode
        ) {
            $method = StorePaymentMethod::forStore($storeId)
                ->where('method_code', $methodCode)
                ->lockForUpdate()
                ->first();

            if (!$method) {
                throw new RuntimeException('Payment method not found.');
            }

            $offline = $method->category === 'offline';
            if ($offline) {
                // isConfigured follows isEnabled for offline methods, so a
                // disabled one reads as not configured: whether it can be
                // enabled is decided by its saved configuration (store-wide,
                // or any currency's).
                $method->configuration = $this->offlineCurrencySwitch($method->method_code, $method->configuration, true);
                $method->is_configured = $this->offlineConfigurationComplete($method);
            }

            if (!$method->is_configured) {
                throw new RuntimeException(
                    'Please complete the required configuration before enabling this payment method.'
                );
            }

            $method->is_enabled = true;
            $method->save();

            return $method->fresh();
        });
    }

    /**
     * An offline method's per-currency entries with isEnabled and
     * isConfigured (which follows it) switched: off for every entry, or back
     * on for every entry whose saved configuration is complete. Nothing else
     * in the configuration changes.
     */
    private function offlineCurrencySwitch(string $methodCode, ?array $configuration, bool $enabled): ?array
    {
        if (!is_array($configuration['currencySettings'] ?? null)) {
            return $configuration;
        }

        foreach ($configuration['currencySettings'] as $currency => $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $on = $enabled && $this->isConfigurationComplete($methodCode, $entry, []);
            $configuration['currencySettings'][$currency]['isEnabled'] = $on;
            $configuration['currencySettings'][$currency]['isConfigured'] = $on;
        }

        return $configuration;
    }

    /**
     * An offline method's saved configuration is complete: store-wide, or
     * for at least one currency.
     */
    private function offlineConfigurationComplete(StorePaymentMethod $method): bool
    {
        $configuration = $method->configuration ?? [];
        $storeWide = array_diff_key($configuration, ['currencySettings' => true, 'stripeLifecycle' => true]);
        if ($this->isConfigurationComplete($method->method_code, $storeWide, [])) {
            return true;
        }

        foreach ((array) ($configuration['currencySettings'] ?? []) as $entry) {
            if (is_array($entry) && $this->isConfigurationComplete($method->method_code, $entry, [])) {
                return true;
            }
        }

        return false;
    }

    // public function disableMethod(
    //     int $storeId,
    //     string $methodCode
    // ): StorePaymentMethod {
    //     $method = $this->getMethod($storeId, $methodCode);

    //     if (!$method) {
    //         throw new RuntimeException('Payment method not found.');
    //     }

    //     $method->is_enabled = false;
    //     $method->save();

    //     return $method->fresh();
    // }


    
    public function disableMethod(
        int $storeId,
        string $methodCode
    ): StorePaymentMethod {
        return DB::connection('tenant')->transaction(function () use (
            $storeId,
            $methodCode
        ) {
            $method = StorePaymentMethod::forStore($storeId)
                ->where('method_code', $methodCode)
                ->lockForUpdate()
                ->first();

            if (!$method) {
                throw new RuntimeException('Payment method not found.');
            }

            // Stripe must be disconnected through OAuth first.
            if ($methodCode === 'stripe') {
                throw new RuntimeException(
                    'Stripe must be disconnected through the Stripe OAuth disconnect flow.'
                );
            }

            // Offline methods: disabling only switches them off. Their
            // configuration, display name, countries and currencies are kept,
            // so re-enabling restores them.
            if ($method->category === 'offline') {
                $method->is_enabled = false;
                // isConfigured follows isEnabled for offline methods.
                $method->is_configured = false;
                // Per-currency entries are read at checkout on their own, so
                // they are switched off too; everything else in them is kept.
                $method->configuration = $this->offlineCurrencySwitch($method->method_code, $method->configuration, false);
                $method->save();

                return $method->fresh();
            }

            // Clear configuration for every other non-Stripe payment method.
            $method->configuration = null;
            $method->credentials = null;
            $method->is_configured = false;
            $method->is_enabled = false;

            $method->save();

            return $method->fresh();
        });
    }



    /**
     * Wallet provider options for one currency. Providers excluded from the
     * defaults (config payment_methods.excludedDefaults, e.g. PayPal) are
     * not offered.
     *
     * Stripe, for the requested currency only (no other currency's account,
     * settings or result is used):
     * - isEnabled: the merchant's preference, the currency's Stripe setting
     *   paymentMethods.applePay / googlePay (PUT stripe/configuration and
     *   the provider enable/disable endpoints both save it).
     * - isEligible: whether the currency's account and storefront domain
     *   would serve the wallet, whatever the preference.
     * - isAvailable / unavailableReason: exactly
     *   GET stripe/configuration resolvedSettings.effective and the
     *   storefront (StripePaymentSettingsResolver).
     * The currency's connection is checked with Stripe first, once per
     * request (StripeWalletEligibilityRefresher::refreshForDashboard()).
     *
     * Without a currency, the store's default currency
     * (StripeCurrencyConnectionResolver), as the Stripe settings endpoints.
     */
    public function getWalletProviders(
        int $storeId,
        string $methodCode,
        ?string $currency = null
    ): array {
        $providerCodes = $this->walletProviderCodes($methodCode);
        $currency = $this->walletCurrency($storeId, $currency);

        $records = StorePaymentMethodProvider::forStore($storeId)
            ->where('method_code', $methodCode)
            ->get()
            ->keyBy('provider_code');

        $result = [];

        foreach ($providerCodes as $providerCode) {
            $result[] = $this->walletProviderStatus(
                $storeId,
                $methodCode,
                $providerCode,
                $currency,
                $records->get($providerCode)
            );
        }

        return $result;
    }

    /**
     * The wallet's providers offered in the dashboard: the catalog's, minus
     * those excluded from the defaults.
     */
    private function walletProviderCodes(string $methodCode): array
    {
        $catalogMethod = $this->getCatalogMethod($methodCode);

        if (
            !$catalogMethod ||
            !in_array($methodCode, ['apple_pay', 'google_pay'], true)
        ) {
            throw new RuntimeException('Wallet payment method not found.');
        }

        return array_values(array_filter(
            $catalogMethod['supportedProviders'] ?? [],
            fn ($providerCode) => !$this->isExcludedMethod((string) $providerCode)
        ));
    }

    /** One provider's state for one currency (see getWalletProviders()). */
    private function walletProviderStatus(
        int $storeId,
        string $methodCode,
        string $providerCode,
        ?string $currency,
        ?StorePaymentMethodProvider $record
    ): array {
        if ($providerCode === 'stripe') {
            $stripe = $this->stripeWalletStatus($storeId, $methodCode, $currency);
        } else {
            // A provider without a wallet integration remains disconnected
            // until its connection flow and credential verification exist.
            $stripe = [
                'connected' => false,
                'enabled' => (bool) ($record?->is_enabled ?? false),
                'eligible' => false,
                'eligibilityReason' => 'provider_not_connected',
                'available' => false,
                'reason' => 'provider_not_connected',
            ];
        }

        return [
            'providerCode' => $providerCode,
            'currency' => $currency,
            'isEnabled' => $stripe['enabled'],
            'isEligible' => $stripe['eligible'],
            'isAvailable' => $stripe['available'],
            'unavailableReason' => $stripe['available'] ? null : $stripe['reason'],
            'isConnected' => $stripe['connected'],
            // Kept for existing clients: whether checkout offers the wallet
            // (enabled by the merchant and available at Stripe).
            'storefrontAvailable' => $stripe['enabled'] && $stripe['available'],
            'configuration' => $record?->configuration ?? [],
        ];
    }

    /** The requested currency (upper case), or the store's default currency. */
    private function walletCurrency(int $storeId, ?string $currency): ?string
    {
        $currency = $currency !== null ? strtoupper(trim($currency)) : '';

        return $currency !== ''
            ? $currency
            : app(StripeCurrencyConnectionResolver::class)->defaultCurrency($storeId);
    }

    /**
     * The currency a wallet preference is saved for: the requested one, or
     * the store's default currency. It must be one of the store's currencies.
     */
    private function walletSwitchCurrency(int $storeId, ?string $currency): string
    {
        $resolved = $this->walletCurrency($storeId, $currency);

        if ($resolved === null) {
            throw new InvalidArgumentException(
                'A currency is required: the store has no single default currency.'
            );
        }

        $exists = DB::connection('tenant')
            ->table('currencies')
            ->where('store_id', $storeId)
            ->where('code', $resolved)
            ->exists();

        if (!$exists) {
            throw new InvalidArgumentException(
                "The currency {$resolved} is not one of the store's currencies."
            );
        }

        return $resolved;
    }

    /**
     * Stripe's Apple Pay / Google Pay state for one currency, read from
     * StripePaymentSettingsResolver (the source of
     * resolvedSettings.effective and of the storefront) after a check of
     * that currency's connection with Stripe; never computed here a second
     * time.
     *
     * @return array{connected: bool, configured: bool, enabled: bool, eligible: bool, eligibilityReason: ?string, available: bool, reason: ?string}
     */
    private function stripeWalletStatus(int $storeId, string $methodCode, ?string $currency): array
    {
        $walletKey = $methodCode === 'apple_pay' ? 'applePay' : 'googlePay';

        if ($currency === null) {
            // Several default currencies, or none: nothing to resolve.
            return [
                'connected' => false, 'configured' => false, 'enabled' => false, 'eligible' => false,
                'eligibilityReason' => 'currency_not_resolved', 'available' => false, 'reason' => 'currency_not_resolved',
            ];
        }

        if (!StripeConnectAccountResolver::connectEnabled()) {
            // Legacy platform mode charges the platform account.
            $connected = StripePlatformKeys::legacy()['key'] !== null;
        } else {
            try {
                $connection = app(StripeCurrencyConnectionResolver::class)->resolve($storeId, $currency);
            } catch (RuntimeException) {
                // Tenant and central records disagree.
                return [
                    'connected' => false, 'configured' => false,
                    'enabled' => $this->storedWalletPreference($storeId, $currency, $walletKey),
                    'eligible' => false, 'eligibilityReason' => 'stripe_currency_connection_inconsistent',
                    'available' => false, 'reason' => 'stripe_currency_connection_inconsistent',
                ];
            }
            $connected = (bool) ($connection['isConnected'] ?? false);
            // Current account and domain status before deciding.
            app(StripeWalletEligibilityRefresher::class)->refreshForDashboard(
                $storeId,
                $currency,
                is_array($connection) ? $connection : null
            );
        }

        $resolved = app(StripePaymentSettingsResolver::class)->resolve($storeId, $currency);
        if (!($resolved['active'] ?? false)) {
            $reason = (string) ($resolved['reason'] ?? 'stripe_settings_inactive');

            return [
                'connected' => $connected,
                // Stripe is not active for this currency (not connected,
                // not enabled or configured, or dynamic settings off).
                'configured' => false,
                'enabled' => $this->storedWalletPreference($storeId, $currency, $walletKey),
                'eligible' => false,
                'eligibilityReason' => $reason,
                'available' => false,
                'reason' => $reason,
            ];
        }

        // Availability is Stripe's: the account and domain would serve the
        // wallet (walletEligibility, the switch taken as on). It never
        // depends on the merchant's preference (enabled); checkout offers a
        // wallet only when both are true (resolved effective).
        $eligibility = $resolved['walletEligibility'][$walletKey] ?? ['available' => false, 'reason' => 'wallet_eligibility_unverified'];
        $eligible = (bool) ($eligibility['available'] ?? false);

        return [
            'connected' => $connected,
            'configured' => $connected,
            'enabled' => (bool) ($resolved['settings']['paymentMethods'][$walletKey] ?? false),
            'eligible' => $eligible,
            'eligibilityReason' => $eligibility['reason'] ?? null,
            'available' => $eligible,
            'reason' => $eligible ? null : ($eligibility['reason'] ?? 'wallet_eligibility_unverified'),
        ];
    }

    /**
     * An Apple Pay / Google Pay entry of GET /payment-settings, for one
     * currency (default: the store's default currency). Wallets have no
     * credentials or configuration of their own: they run on the currency's
     * Stripe account, so this is the Stripe resolution of the providers
     * listing (getWalletProviders()), never the wallet's own row.
     *
     * - isEnabled: the currency's Stripe preference (paymentMethods.applePay / googlePay).
     * - isConnected / hasCredentials: the currency's Stripe account is connected.
     * - isConfigured: Stripe is connected and active (enabled and
     *   configured) for the currency.
     * - isEligible: the account and domain would serve the wallet.
     * - isAvailable / unavailableReason: Stripe's availability (connection,
     *   account and domain eligibility), independent of isEnabled; the
     *   reason is null whenever Stripe can serve the wallet. Checkout offers
     *   the wallet only when isEnabled and isAvailable are both true.
     */
    public function walletDashboardStatus(int $storeId, string $methodCode, ?string $currency): array
    {
        $currency = $this->walletCurrency($storeId, $currency);
        $stripe = $this->stripeWalletStatus($storeId, $methodCode, $currency);

        return [
            'currency' => $currency,
            'isEnabled' => $stripe['enabled'],
            'isConfigured' => $stripe['connected'] && $stripe['configured'],
            'hasCredentials' => $stripe['connected'],
            'isConnected' => $stripe['connected'],
            'isEligible' => $stripe['eligible'],
            'isAvailable' => $stripe['available'],
            'unavailableReason' => $stripe['available'] ? null : $stripe['reason'],
        ];
    }

    /**
     * The saved preference when Stripe settings cannot be resolved for the
     * currency (not connected): the currency's own Stripe settings entry.
     */
    private function storedWalletPreference(int $storeId, string $currency, string $walletKey): bool
    {
        $method = StorePaymentMethod::forStore($storeId)->where('method_code', 'stripe')->first();
        $entry = $method?->configuration['currencySettings'][$currency] ?? null;
        $walletCode = $walletKey === 'applePay' ? 'apple_pay' : 'google_pay';

        return is_array($entry) && (bool) ($entry['payment_methods'][$walletCode] ?? false);
    }

    /**
     * Turns the wallet on for one currency (default: the store's default
     * currency) only: saves that currency's Stripe setting
     * paymentMethods.applePay / googlePay, exactly as PUT
     * stripe/configuration does. Allowed only when the provider is connected
     * and the currency's account and domain pass Stripe's wallet eligibility
     * (checked with Stripe first). Other currencies are unchanged.
     *
     * @return array the provider's state for that currency (getWalletProviders())
     */
    public function enableWalletProvider(
        int $storeId,
        string $methodCode,
        string $providerCode,
        ?string $currency = null
    ): array {
        if (!in_array($providerCode, $this->walletProviderCodes($methodCode), true)) {
            throw new RuntimeException('Unsupported wallet provider.');
        }

        $currency = $this->walletSwitchCurrency($storeId, $currency);
        // Only Stripe has a wallet integration; any other provider is never connected.
        $stripe = $providerCode === 'stripe'
            ? $this->stripeWalletStatus($storeId, $methodCode, $currency)
            : ['connected' => false];

        if (!$stripe['connected']) {
            throw new RuntimeException(
                'Connect this provider before enabling it.'
            );
        }

        if (!$stripe['eligible']) {
            throw new RuntimeException(
                'This provider has not passed the required wallet eligibility checks for '
                . $currency . ' (' . ($stripe['eligibilityReason'] ?? 'wallet_eligibility_unverified') . ').'
            );
        }

        $this->saveWalletPreference($storeId, $methodCode, $currency, true);

        return $this->walletProviderResult($storeId, $methodCode, $providerCode, $currency);
    }

    /**
     * Turns the wallet off for one currency (default: the store's default
     * currency) only, in that currency's Stripe settings. Never blocked by
     * eligibility. Other currencies are unchanged.
     *
     * @return array the provider's state for that currency (getWalletProviders())
     */
    public function disableWalletProvider(
        int $storeId,
        string $methodCode,
        string $providerCode,
        ?string $currency = null
    ): array {
        try {
            $supported = in_array($providerCode, $this->walletProviderCodes($methodCode), true);
        } catch (RuntimeException) {
            $supported = false;
        }
        if (!$supported || $providerCode !== 'stripe') {
            throw new RuntimeException('Wallet provider record not found.');
        }

        $currency = $this->walletSwitchCurrency($storeId, $currency);
        // The connection is checked with Stripe before the save, so the
        // save does not schedule a second check (refreshForDashboard()).
        $this->stripeWalletStatus($storeId, $methodCode, $currency);
        $this->saveWalletPreference($storeId, $methodCode, $currency, false);

        return $this->walletProviderResult($storeId, $methodCode, $providerCode, $currency);
    }

    /**
     * One wallet switch in one currency's Stripe settings
     * (saveCurrencyConfiguration(), as PUT stripe/configuration); every
     * other setting and currency is kept.
     */
    private function saveWalletPreference(int $storeId, string $methodCode, string $currency, bool $enabled): void
    {
        $this->saveCurrencyConfiguration($storeId, 'stripe', $currency, [
            'payment_methods' => [$methodCode => $enabled],
        ]);
    }

    private function walletProviderResult(int $storeId, string $methodCode, string $providerCode, string $currency): array
    {
        $record = StorePaymentMethodProvider::forStore($storeId)
            ->where('method_code', $methodCode)
            ->where('provider_code', $providerCode)
            ->first();

        return ['methodCode' => $methodCode]
            + $this->walletProviderStatus($storeId, $methodCode, $providerCode, $currency, $record);
    }

    public function connectStripeAccount(
        int $storeId,
        array $oauthData
    ): StorePaymentMethod {
        return DB::connection('tenant')->transaction(function () use (
            $storeId,
            $oauthData
        ) {
            $method = StorePaymentMethod::forStore($storeId)
                ->where('method_code', 'stripe')
                ->lockForUpdate()
                ->first();

            if (!$method) {
                throw new RuntimeException(
                    'Stripe payment method not found for this store.'
                );
            }

            $method->credentials = array_merge(
                $method->credentials ?? [],
                [
                    'connection_type' => 'standard',
                    'stripe_user_id' => $oauthData['stripe_user_id'],
                    'access_token' => $oauthData['access_token'],
                    'refresh_token' => $oauthData['refresh_token'] ?? null,
                    'publishable_key' => $oauthData['stripe_publishable_key'] ?? null,
                    'scope' => $oauthData['scope'] ?? 'read_write',
                    'token_type' => $oauthData['token_type'] ?? 'bearer',
                    'livemode' => (bool) ($oauthData['livemode'] ?? false),
                ]
            );

            $configuration = $method->configuration ?? [];
            $hasLegacySettings = array_diff_key($configuration, [
                'currencySettings' => true,
                'connection_type' => true,
                'account_id' => true,
                'livemode' => true,
            ]) !== [];

            // A fresh OAuth connection must not become a global Stripe
            // enablement for every currency. Preserve genuine legacy global
            // setups, but initialize the currency-scoped structure for a
            // connection that has no prior payment configuration.
            if (!array_key_exists('currencySettings', $configuration)
                && !$hasLegacySettings
                && !$method->is_enabled
                && !$method->is_configured) {
                $configuration['currencySettings'] = [];
            }

            $method->configuration = array_replace_recursive(
                $configuration,
                [
                    'connection_type' => 'standard',
                    'account_id' => $oauthData['stripe_user_id'],
                    'livemode' => (bool) ($oauthData['livemode'] ?? false),
                ]
            );

            $method->is_configured = true;
            $method->is_enabled = true;
            $method->save();

            return $method->fresh();
        });
    }

    public function disconnectStripeAccount(int $storeId): void
    {
        DB::connection('tenant')->transaction(function () use ($storeId) {
            $method = StorePaymentMethod::forStore($storeId)
                ->where('method_code', 'stripe')
                ->lockForUpdate()
                ->first();

            if (!$method) {
                throw new RuntimeException(
                    'Stripe payment method not found.'
                );
            }

            $method->credentials = null;
            $method->configuration = null;
            $method->is_enabled = false;
            $method->is_configured = false;
            $method->save();

            // Disable wallet provider selections that depend on Stripe.
            StorePaymentMethodProvider::forStore($storeId)
                ->where('provider_code', 'stripe')
                ->update(['is_enabled' => false]);
        });
    }

    public function getStripeConnectionStatus(int $storeId): array
    {
        $resolver = app(StripeCurrencyConnectionResolver::class);
        $defaultCurrency = $resolver->defaultCurrency($storeId);
        $currencyConnection = $defaultCurrency
            ? \App\Models\StoreStripeCurrencyConnection::forStore($storeId)->forCurrency($defaultCurrency)->first()
            : null;
        if ($currencyConnection) {
            $resolved = $resolver->resolve($storeId, $defaultCurrency);
            return [
                'connected' => (bool) ($resolved['isConnected'] ?? false),
                'account_id' => $resolved['stripeAccountId'] ?? null,
                'livemode' => $resolved['livemode'] ?? null,
                'is_enabled' => (bool) $currencyConnection->is_enabled,
                'is_configured' => (bool) $currencyConnection->is_configured,
                'currency' => $defaultCurrency,
                'connection_type' => $resolved['connectionType'] ?? null,
            ];
        }

        $method = $this->getMethod($storeId, 'stripe');
        $credentials = $method?->credentials ?? [];

        $connected = !empty($credentials['stripe_user_id'])
            && !empty($credentials['access_token']);

        return [
            'connected' => $connected,
            'account_id' => $connected
                ? $credentials['stripe_user_id']
                : null,
            'livemode' => $connected
                ? (bool) ($credentials['livemode'] ?? false)
                : null,
            'is_enabled' => (bool) ($method?->is_enabled ?? false),
            'is_configured' => (bool) ($method?->is_configured ?? false),
        ];
    }

    public function getStripeCurrencyConnectionStatus(int $storeId, string $currency): array
    {
        $connection = app(StripeCurrencyConnectionResolver::class)->resolve($storeId, $currency);
        return [
            'connected' => (bool) ($connection['isConnected'] ?? false),
            'account_id' => $connection['stripeAccountId'] ?? null,
            'livemode' => $connection['livemode'] ?? null,
            'is_enabled' => (bool) ($connection['isEnabled'] ?? false),
            'is_configured' => (bool) ($connection['isConfigured'] ?? false),
            'currency' => strtoupper($currency),
            'connection_type' => $connection['connectionType'] ?? null,
        ];
    }

    /**
     * Get resolved Stripe settings for a store.
     *
     * Dynamic settings remain inactive until the feature flag is enabled.
     */
    /**
     * The Stripe settings shown by the dashboard, resolved once for both
     * GET /payment-settings and GET /payment-settings/stripe/configuration:
     * the stored configuration over the defaults (snake_case, as stored),
     * the currency's connection, and test mode taken from that connection
     * (Stripe's OAuth connection decides the mode, not a stored flag).
     * Read-only: nothing stored is changed.
     *
     * @return array{effective: array, configuration: array, connection: ?array, connectionError: ?string, connectionCurrency: ?string}
     */
    public function stripeDashboardSettings(StorePaymentMethod $method, ?string $currency): array
    {
        $currency = $currency !== null ? strtoupper(trim($currency)) : null;
        $storeId = (int) $method->store_id;
        $effective = $this->getEffectiveSettings($method, $currency);
        $configuration = array_replace_recursive(
            config('stripe_payment.defaults', []),
            $effective['configuration'] ?? []
        );

        $connectionCurrency = $currency ?? app(StripeCurrencyConnectionResolver::class)->defaultCurrency($storeId);
        $connection = null;
        $connectionError = null;
        try {
            $connection = $connectionCurrency !== null
                ? app(StripeCurrencyConnectionResolver::class)->resolve($storeId, $connectionCurrency)
                : null;
        } catch (\RuntimeException) {
            // Inconsistent tenant/central records (logged by
            // getEffectiveSettings): reported as not connected.
            $connectionError = 'connection_inconsistent';
        }

        $credentials = $connection['credentials'] ?? [];
        if (array_key_exists('livemode', $credentials)) {
            $configuration['test_mode'] = !(bool) $credentials['livemode'];
        }

        return [
            'effective' => $effective,
            'configuration' => $configuration,
            'connection' => $connection,
            'connectionError' => $connectionError,
            'connectionCurrency' => $connectionCurrency,
        ];
    }

    public function getResolvedStripeSettings(
        int $storeId,
        ?string $currency = null
    ): array
    {
        return app(StripePaymentSettingsResolver::class)
            ->resolve($storeId, $currency);
    }
}
