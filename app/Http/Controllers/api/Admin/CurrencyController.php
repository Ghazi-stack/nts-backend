<?php

namespace App\Http\Controllers\api\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Currency;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Services\CurrencyCatalog;
use App\Services\CurrencyConverter;
use App\Services\CurrencyRateService;
use App\Services\PaymentSettingsService;
use App\Services\StripeCurrencyConnectionResolver;
use App\Http\Controllers\api\Web\StorefrontPaymentMethodController;

class CurrencyController extends Controller
{
    private function rates(): CurrencyRateService
    {
        return app(CurrencyRateService::class);
    }

    /**
     * Store ID header se lo
     */
    private function getStoreId()
    {
        $storeId = current_store_id();

        if (!$storeId) {
            abort(response()->json([
                'status'  => false,
                'message' => 'Missing store-id in headers.',
            ], 400));
        }

        return $storeId;
    }

    /**
     * Currency ko camelCase response mein convert karo
     */
    private function formatCurrency($currency)
    {
        if (!$currency) return null;

        return [
            'id'                  => $currency->id,
            'storeId'             => $currency->store_id,
            'code'                => $currency->code,
            'name'                => $currency->name,
            'symbol'              => $currency->symbol,
            'symbolLocation'      => $currency->symbol_location,
            'decimalToken'        => $currency->decimal_token,
            'thousandsToken'      => $currency->thousands_token,
            'decimalPlaces'       => $currency->decimal_places,
            'exchangeRate'        => $currency->exchange_rate,
            'isDefault'           => $currency->is_default,
            'isTransactional'     => $currency->is_transactional,
            'autoUpdate'          => $currency->auto_update,
            'defaultForCountries' => $currency->default_for_countries,
            'enabled'             => $currency->enabled,
            'createdAt'           => $currency->created_at,
            'updatedAt'           => $currency->updated_at,
            // Added (BigCommerce-style currency module). Read-only.
            'isDisplayOnly'       => $currency->isDisplayOnly(),
            'rateMode'            => $currency->is_default ? 'base' : ($currency->usesDynamicRate() ? 'dynamic' : 'static'),
            'rateSource'          => $currency->rate_source,
            'rateUpdatedAt'       => $currency->rate_updated_at,
            'rateLastAttemptAt'   => $currency->rate_last_attempt_at,
            'rateLastError'       => $currency->rate_last_error,
        ];
    }

    private function catalog(): CurrencyCatalog
    {
        return app(CurrencyCatalog::class);
    }

    /** Enabled + configured payment methods that accept this currency at checkout. */
    private function paymentMethodsFor($storeId, string $code, ?\Illuminate\Support\Collection $storeMethods = null): array
    {
        try {
            return app(PaymentSettingsService::class)
                ->getStorefrontMethods((int) $storeId, $code, null, $storeMethods)
                ->map(fn($m) => ['code' => $m->method_code, 'name' => $m->display_name])
                ->values()
                ->all();
        } catch (\Throwable $e) {
            Log::warning('Currency payment availability check failed', ['code' => $code, 'error' => $e->getMessage()]);
            return [];
        }
    }

    /**
     * Whether the storefront offers this enabled currency: the default
     * currency and display-only currencies (charged in the default) always;
     * a transactional currency only while an enabled, configured payment
     * method accepts it (the checkout payment-method rules,
     * PaymentSettingsService::getStorefrontMethods).
     */
    private function storefrontAvailable(Currency $currency, ?\Illuminate\Support\Collection $storeMethods = null): bool
    {
        if ($currency->is_default || !$currency->is_transactional) {
            return true;
        }

        return $this->paymentMethodsFor($currency->store_id, (string) $currency->code, $storeMethods) !== [];
    }

    private function paymentAvailability(Currency $currency): array
    {
        // A display-only currency is charged in the default currency, so its
        // checkout uses the default currency's payment methods.
        $chargeCode = $currency->code;
        if ($currency->isDisplayOnly()) {
            $chargeCode = Currency::getDefaultForStore($currency->store_id)?->code ?? $currency->code;
        }

        $methods = $this->paymentMethodsFor($currency->store_id, $chargeCode);

        return [
            'chargeCurrency' => $chargeCode,
            'eligible'       => $methods !== [],
            'methods'        => $methods,
        ];
    }

    /**
     * Validate defaultForCountries: ISO alpha-2 codes known to the catalog,
     * and not already the default for another currency of this store.
     * Returns [normalizedCountries, errorResponse|null].
     */
    private function validateCountryDefaults($storeId, ?array $countries, ?int $ignoreId = null): array
    {
        if ($countries === null) {
            return [null, null];
        }

        $normalized = array_values(array_unique(array_map(
            fn($c) => strtoupper(trim((string) $c)),
            $countries
        )));

        $invalid = array_values(array_filter($normalized, fn($c) => !$this->catalog()->isCountry($c)));
        if ($invalid !== []) {
            return [null, response()->json([
                'status'  => false,
                'message' => 'Invalid country code(s): ' . implode(', ', $invalid),
                'errors'  => ['defaultForCountries' => ['Use ISO 3166-1 alpha-2 country codes.']],
            ], 422)];
        }

        $conflicts = [];
        $others = Currency::where('store_id', $storeId)
            ->when($ignoreId, fn($q) => $q->where('id', '!=', $ignoreId))
            ->get(['id', 'code', 'default_for_countries']);

        foreach ($others as $other) {
            foreach ((array) $other->default_for_countries as $country) {
                if (in_array(strtoupper((string) $country), $normalized, true)) {
                    $conflicts[] = ['country' => strtoupper((string) $country), 'currency' => $other->code];
                }
            }
        }

        if ($conflicts !== []) {
            return [null, response()->json([
                'status'    => false,
                'message'   => 'Each country can be the default for only one currency.',
                'conflicts' => $conflicts,
            ], 422)];
        }

        return [$normalized, null];
    }

    /**
     * Currencies List (Default + Additional)
     * Optional ?status=enabled|disabled filters the additional currencies.
     */
    public function index(Request $request)
    {
        $storeId = $this->getStoreId();

        $request->validate(['status' => 'nullable|in:enabled,disabled,all']);

        $currencies = Currency::where('store_id', $storeId)
            ->orderBy('is_default', 'desc')
            ->orderBy('code')
            ->get();

        $default    = $currencies->firstWhere('is_default', true);
        $additional = $currencies->where('is_default', false)->values();

        if ($request->input('status') === 'enabled') {
            $additional = $additional->where('enabled', true)->values();
        } elseif ($request->input('status') === 'disabled') {
            $additional = $additional->where('enabled', false)->values();
        }

        $providers = $this->paymentProviderResolver($request, (int) $storeId);

        $withProviders = fn($currency) => $currency
            ? $this->formatCurrency($currency) + ['paymentProviders' => $providers($currency)]
            : null;

        return response()->json([
            'status' => true,
            'data'   => [
                'default'    => $withProviders($default),
                'additional' => $additional->map($withProviders)->values(),
            ],
        ]);
    }

    /**
     * paymentProviders for each listed currency. Uses the storefront
     * checkout's own resolution (StorefrontPaymentMethodController::
     * checkoutPaymentMethods), so both APIs apply the same eligibility and
     * currency rules: default = its eligible providers; display-only = the
     * default currency's; transactional = only providers configured for it.
     */
    private function paymentProviderResolver(Request $request, int $storeId): \Closure
    {
        // The dashboard middleware sets the trusted store. When it is absent,
        // resolve the same tenant's registry row so Stripe checks still apply.
        $context = $request->duplicate();
        if (!$context->attributes->get('resolved_store') && !$context->attributes->get('tenant_store')) {
            $centralStore = app(StripeCurrencyConnectionResolver::class)->centralStoreForTenantId($storeId);
            if ($centralStore) {
                $context->attributes->set('resolved_store', $centralStore);
            }
        }

        $cache = [];

        return function (Currency $currency) use ($context, $storeId, &$cache): array {
            $code = strtoupper((string) $currency->code);
            if (array_key_exists($code, $cache)) {
                return $cache[$code];
            }

            try {
                $checkout = app(StorefrontPaymentMethodController::class)
                    ->checkoutPaymentMethods($context, $storeId, $code);

                $providers = array_map(fn(array $entry) => [
                    'methodCode'  => $entry['data']['methodCode'],
                    'displayName' => $entry['data']['displayName'],
                    'category'    => $entry['data']['category'],
                ], $checkout['methods']);
            } catch (\Throwable $e) {
                Log::warning('Currency payment provider lookup failed', ['code' => $code, 'error' => $e->getMessage()]);
                $providers = [];
            }

            return $cache[$code] = $providers;
        };
    }

    /**
     * GET /currencies/all
     * Sab currencies ek list mein (default sabse upar)
     */
    public function allCurrencyWeb()
    {
        $storeId = $this->getStoreId();

        // Storefront: every currency the merchant made visible (BigCommerce
        // lists all visible currencies in the switcher, including a
        // transactional one whose payment provider is not set up yet).
        // `paymentAvailable` tells the storefront whether checkout can be
        // paid in it.
        $currencies = Currency::where('store_id', $storeId)
            ->where('enabled', true)
            ->orderBy('is_default', 'desc')
            ->orderBy('code')
            ->get();

        // Read once for all currencies, and only when one needs it.
        $storeMethods = $currencies->contains(fn ($c) => !$c->is_default && $c->is_transactional)
            ? \App\Models\StorePaymentMethod::forStore((int) $storeId)->orderBy('id')->get()
            : null;

        // Storefront-safe fields only (the storefront currency object plus
        // the non-internal flags enabled / autoUpdate / rateMode). Internal
        // fields of the dashboard format (storeId, rateSource,
        // rateLastAttemptAt, rateLastError, createdAt, updatedAt) are not
        // exposed publicly.
        return response()->json([
            'status' => true,
            'data'   => $currencies->map(fn($c) => $this->formatStorefrontCurrency($c) + [
                'enabled'    => $c->enabled,
                'autoUpdate' => $c->auto_update,
                'rateMode'   => $c->is_default ? 'base' : ($c->usesDynamicRate() ? 'dynamic' : 'static'),
                'paymentAvailable' => $this->storefrontAvailable($c, $storeMethods),
            ])->values(),
        ]);
    }
    /**
     * GET /currencies/{id}
     * Single currency by ID
     */
    public function show(Currency $currency)
    {
        $storeId = $this->getStoreId();

        if ($currency->store_id != $storeId) {
            return response()->json([
                'status'  => false,
                'message' => 'Unauthorized',
            ], 403);
        }

        return response()->json([
            'status' => true,
            'data'   => $this->formatCurrency($currency) + [
                'paymentAvailability' => $this->paymentAvailability($currency),
            ],
        ]);
    }

    /**
     * Currency Codes Dropdown — ISO 4217 currencies in current use.
     * Source: bundled Unicode CLDR catalog (no external call). Keeps the
     * original keys (code, name, label) and adds symbol, decimalPlaces,
     * countries and whether the store already added the currency.
     */
    public function options()
    {
        $storeId = $this->getStoreId();
        $added   = Currency::where('store_id', $storeId)->pluck('code')->map(fn($c) => strtoupper($c))->all();

        $options = array_map(fn($c) => [
            'code'          => $c['code'],
            'name'          => $c['name'],
            'label'         => $c['code'] . ' - ' . $c['name'],
            'symbol'        => $c['symbol'],
            'narrowSymbol'  => $c['narrowSymbol'],
            'decimalPlaces' => $c['decimalPlaces'],
            'countries'     => $c['countries'],
            'isAdded'       => in_array($c['code'], $added, true),
        ], $this->catalog()->all());

        return response()->json([
            'status' => true,
            'data'   => $options,
            'source' => $this->catalog()->source(),
        ]);
    }

    /**
     * Previous options() implementation (countries.dev, external call).
     * Kept for reference; no route points to it.
     */
    public function optionsFromCountriesApi()
    {
        $options = Cache::remember('currency_options_all_countries_v1', now()->addDays(7), function () {
            try {
                $response = Http::timeout(25)->get(
                    'https://countries.dev/countries?fields=name,alpha2Code,currencies'
                );

                if (!$response->successful()) {
                    return [];
                }

                $countries = $response->json();
                $currencies = [];

                foreach ($countries as $country) {
                    if (!isset($country['currencies']) || !is_array($country['currencies'])) {
                        continue;
                    }

                    foreach ($country['currencies'] as $currency) {
                        $code = $currency['code'] ?? null;
                        $name = $currency['name'] ?? null;

                        if ($code && $name && strlen($code) === 3) {
                            $currencies[$code] = [
                                'code'  => strtoupper($code),
                                'name'  => $name,
                                'label' => strtoupper($code) . ' - ' . $name,
                            ];
                        }
                    }
                }

                return collect($currencies)
                    ->sortBy('code')
                    ->values()
                    ->toArray();
            } catch (\Exception $e) {
                \Log::error('Currency options failed: ' . $e->getMessage());
                return [];
            }
        });

        return response()->json([
            'status' => true,
            'data'   => $options,
        ]);
    }

    /**
     * Countries Dropdown (250+ countries)
     */
    public function countries()
    {
        $countries = Cache::remember('countries_list_v3', now()->addDays(30), function () {
            try {
                $response = Http::timeout(20)->get(
                    'https://countries.dev/countries?fields=name,alpha2Code'
                );

                if (!$response->successful()) {
                    return [];
                }

                $data = $response->json();

                if (!is_array($data)) {
                    return [];
                }

                return collect($data)
                    ->filter(fn($c) => isset($c['alpha2Code']) && isset($c['name']))
                    ->map(fn($c) => [
                        'code' => $c['alpha2Code'],
                        'name' => $c['name'],
                    ])
                    ->sortBy('name')
                    ->values()
                    ->toArray();
            } catch (\Exception $e) {
                \Log::error('Countries API failed: ' . $e->getMessage());
                return [];
            }
        });

        return response()->json([
            'status' => true,
            'data'   => $countries,
        ]);
    }

    /**
     * Add New Currency
     */
    public function store(Request $request)
    {
        $storeId = $this->getStoreId();

        $validated = $request->validate([
            'code'                => 'required|string|size:3',
            'name'                => 'required|string|max:100',
            'symbol'              => 'nullable|string|max:10',
            'symbolLocation'      => 'in:left,right',
            'decimalToken'        => 'nullable|string|size:1',
            'thousandsToken'      => 'nullable|string|size:1',
            'decimalPlaces'       => 'integer|min:0|max:6',
            'exchangeRate'        => 'nullable|numeric|gt:0|max:999999999',
            'isTransactional'     => 'boolean',
            'autoUpdate'          => 'boolean',
            'defaultForCountries' => 'nullable|array',
            'defaultForCountries.*' => 'string|size:2',
            'enabled'             => 'boolean',
            'isDefault'           => 'boolean',
        ]);

        $code = strtoupper($validated['code']);

        // ISO 4217 code in current use (bundled CLDR catalog).
        $catalogEntry = $this->catalog()->find($code);
        if (!$catalogEntry) {
            return response()->json([
                'status'  => false,
                'message' => "Unsupported currency code: {$code}.",
                'errors'  => ['code' => ['Use an ISO 4217 currency code that is currently in use.']],
            ], 422);
        }

        // Duplicate check (same store)
        if (Currency::where('store_id', $storeId)->where('code', $code)->exists()) {
            return response()->json([
                'status'  => false,
                'message' => 'This currency is already added for this store.',
            ], 422);
        }

        [$countries, $countryError] = $this->validateCountryDefaults($storeId, $validated['defaultForCountries'] ?? null);
        if ($countryError) {
            return $countryError;
        }

        $existingDefault = Currency::getDefaultForStore($storeId);

        // The first currency of a store always becomes its default.
        $isDefault       = $request->boolean('isDefault', false) || !$existingDefault;
        $isTransactional = $isDefault || $request->boolean('isTransactional', false);
        // BigCommerce: only display-only currencies (transacting currency =
        // default) can auto-update; transactional rates are static.
        $autoUpdate      = !$isTransactional && $request->boolean('autoUpdate', true);

        // The default currency must always be enabled.
        if ($isDefault && $request->has('enabled') && !$request->boolean('enabled')) {
            return response()->json([
                'status'  => false,
                'message' => 'The default currency must be enabled.',
            ], 422);
        }

        // A transactional currency may be added before a payment method
        // accepts it (payment methods are configured afterwards). The
        // storefront lists it right away, with paymentAvailable=false until
        // one does (storefrontAvailable).

        // Rate = "1 current default currency = X of this currency".
        // Not sent → take the live rate (same source as "Get current rate").
        $exchangeRate = $validated['exchangeRate'] ?? null;
        $rateSource   = Currency::RATE_SOURCE_MANUAL;
        if ($exchangeRate === null && $existingDefault) {
            $exchangeRate = $this->rates()->fetchRate($existingDefault->code, $code);
            if ($exchangeRate === null) {
                return response()->json([
                    'status'  => false,
                    'message' => "Could not load a live rate for {$existingDefault->code}→{$code}. Enter the exchange rate manually.",
                    'errors'  => ['exchangeRate' => ['Exchange rate is required.']],
                ], 422);
            }
            $exchangeRate = round($exchangeRate, 6);
            $rateSource   = Currency::RATE_SOURCE_PROVIDER;
        }
        if (!$existingDefault) {
            $exchangeRate = 1;
        }

        $currency = DB::connection('tenant')->transaction(function () use (
            $storeId, $code, $validated, $request, $isDefault, $isTransactional, $autoUpdate, $exchangeRate,
            $catalogEntry, $countries, $rateSource
        ) {
            // Agar isDefault true hai to pehle wali hata do
            if ($isDefault) {
                Currency::where('store_id', $storeId)
                    ->where('is_default', true)
                    ->update(['is_default' => false]);
            }

            $currency = Currency::create([
                'store_id'              => $storeId,
                'code'                  => $code,
                'name'                  => $validated['name'],
                // Not sent → catalog (CLDR) values.
                'symbol'                => $validated['symbol'] ?? $catalogEntry['symbol'],
                'symbol_location'       => $validated['symbolLocation'] ?? 'left',
                'decimal_token'         => $validated['decimalToken'] ?? '.',
                'thousands_token'       => $validated['thousandsToken'] ?? ',',
                'decimal_places'        => $validated['decimalPlaces'] ?? $catalogEntry['decimalPlaces'],
                'exchange_rate'         => $exchangeRate,
                'rate_source'           => $rateSource,
                'rate_updated_at'       => now(),
                'is_transactional'      => $isTransactional,
                'auto_update'           => $isDefault ? false : $autoUpdate,
                'default_for_countries' => $countries,
                'enabled'               => $isDefault ? true : $request->boolean('enabled', true),
                'is_default'            => $isDefault,
            ]);

            // New default: re-express all rates against it (its rate → 1).
            if ($isDefault) {
                $this->rates()->rebaseToDefault((int) $storeId);
            }

            return $currency;
        });

        return response()->json([
            'status'  => true,
            'message' => 'Currency added successfully',
            'data'    => $this->formatCurrency($currency->fresh()),
        ], 201);
    }

    /**
     * GET /currencies/default
     * Default + Enabled currency ka data
     */
    public function getDefault()
    {
        $storeId = $this->getStoreId();

        $default = Currency::where('store_id', $storeId)
            ->where('is_default', true)
            ->where('enabled', true)
            ->first();

        if (!$default) {
            return response()->json([
                'status'  => false,
                'message' => 'No default currency found.',
            ], 404);
        }

        return response()->json([
            'status' => true,
            'data'   => [
                'code'           => $default->code,
                'name'           => $default->name,
                'symbol'         => $default->symbol,
                'symbolLocation' => $default->symbol_location,
                'decimalToken'   => $default->decimal_token,
                'thousandsToken' => $default->thousands_token,
                'decimalPlaces'  => $default->decimal_places,
                'exchangeRate'   => $default->exchange_rate,
                'isDefault'      => $default->is_default,
            ],
        ]);
    }

    /**
     * Update Currency (sirf jo bhejo wahi update hoga)
     */
    public function update(Request $request, Currency $currency)
    {
        $storeId = $this->getStoreId();

        if ($currency->store_id != $storeId) {
            return response()->json(['status' => false, 'message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'name'                => 'sometimes|string|max:100',
            'symbol'              => 'nullable|string|max:10',
            'symbolLocation'      => 'in:left,right',
            'decimalToken'        => 'nullable|string|size:1',
            'thousandsToken'      => 'nullable|string|size:1',
            'decimalPlaces'       => 'integer|min:0|max:6',
            'exchangeRate'        => 'nullable|numeric|gt:0|max:999999999',
            'isTransactional'     => 'boolean',
            'autoUpdate'          => 'boolean',
            'defaultForCountries' => 'nullable|array',
            'defaultForCountries.*' => 'string|size:2',
            'enabled'             => 'boolean',
        ]);

        // The default currency must always be enabled.
        if ($currency->is_default && $request->has('enabled') && !$request->boolean('enabled')) {
            return response()->json([
                'status'  => false,
                'message' => 'The default currency cannot be disabled. Set another currency as default first.',
            ], 422);
        }

        if (isset($validated['defaultForCountries'])) {
            [$countries, $countryError] = $this->validateCountryDefaults(
                $storeId,
                $validated['defaultForCountries'],
                $currency->id
            );
            if ($countryError) {
                return $countryError;
            }
            $validated['defaultForCountries'] = $countries;
        }

        // A currency may become transactional before a payment method
        // accepts it; the storefront lists it only once one does.

        $data = [];

        if (isset($validated['name'])) $data['name'] = $validated['name'];
        if (isset($validated['symbol'])) $data['symbol'] = $validated['symbol'];
        if (isset($validated['symbolLocation'])) $data['symbol_location'] = $validated['symbolLocation'];
        if (isset($validated['decimalToken'])) $data['decimal_token'] = $validated['decimalToken'];
        if (isset($validated['thousandsToken'])) $data['thousands_token'] = $validated['thousandsToken'];
        if (isset($validated['decimalPlaces'])) $data['decimal_places'] = $validated['decimalPlaces'];
        if (isset($validated['exchangeRate'])) {
            $data['exchange_rate']   = $validated['exchangeRate'];
            $data['rate_source']     = Currency::RATE_SOURCE_MANUAL;
            $data['rate_updated_at'] = now();
        }
        if ($request->has('isTransactional')) $data['is_transactional'] = $request->boolean('isTransactional');
        if ($request->has('autoUpdate')) $data['auto_update'] = $request->boolean('autoUpdate');
        if (isset($validated['defaultForCountries'])) $data['default_for_countries'] = $validated['defaultForCountries'];
        if ($request->has('enabled')) $data['enabled'] = $request->boolean('enabled');

        if ($currency->is_default) {
            // Default currency: rate is always 1, always transactional,
            // never auto-updated (it is the base of every other rate).
            $data['exchange_rate']    = 1;
            $data['is_transactional'] = true;
            $data['auto_update']      = false;
            unset($data['rate_source'], $data['rate_updated_at']);
        } else {
            $willBeTransactional = $data['is_transactional'] ?? $currency->is_transactional;
            $willAutoUpdate      = $data['auto_update'] ?? $currency->auto_update;

            // BigCommerce: transactional currencies use a static rate.
            if ($willBeTransactional) {
                $data['auto_update'] = false;
            } elseif ($willAutoUpdate && !isset($validated['exchangeRate'])
                && (!$currency->auto_update || $currency->is_transactional)) {
                // Automatic rate switched on now → load the live rate at once
                // instead of waiting for the 4-hour job.
                $default = Currency::getDefaultForStore($storeId);
                $live    = $default ? $this->rates()->fetchRate($default->code, $currency->code) : null;
                if ($live !== null) {
                    $data['exchange_rate']   = round($live, 6);
                    $data['rate_source']     = Currency::RATE_SOURCE_PROVIDER;
                    $data['rate_updated_at'] = now();
                }
            }
        }

        $currency->update($data);

        return response()->json([
            'status'  => true,
            'message' => 'Currency updated successfully',
            'data'    => $this->formatCurrency($currency->fresh()),
        ]);
    }

    /**
     * Set as Default Currency
     */
    public function setAsDefault(Currency $currency)
    {
        $storeId = $this->getStoreId();

        if ($currency->store_id != $storeId) {
            return response()->json(['status' => false, 'message' => 'Unauthorized'], 403);
        }

        // Protected operation: the default must be an enabled currency.
        // Catalog prices are NOT recalculated and historical orders keep
        // their own currency snapshot; only exchange rates are re-based.
        if (!$currency->enabled) {
            return response()->json([
                'status'  => false,
                'message' => 'Enable this currency before setting it as the default.',
            ], 422);
        }

        if ($currency->is_default) {
            return response()->json([
                'status'  => true,
                'message' => 'Currency is already the default',
                'data'    => $this->formatCurrency($currency),
            ]);
        }

        DB::connection('tenant')->transaction(function () use ($storeId, $currency) {
            Currency::where('store_id', $storeId)
                ->where('is_default', true)
                ->update(['is_default' => false]);

            $currency->update([
                'is_default'       => true,
                'is_transactional' => true,
                'auto_update'      => false,
                'enabled'          => true,
            ]);

            // Rates were relative to the old default; re-express them
            // against the new one (new default → 1, others ÷ its old rate).
            $this->rates()->rebaseToDefault((int) $storeId);
        });

        return response()->json([
            'status'  => true,
            'message' => 'Currency set as default successfully',
            'data'    => $this->formatCurrency($currency->fresh()),
        ]);
    }

    /**
     * Delete Currency
     */
    public function destroy(Currency $currency)
    {
        $storeId = $this->getStoreId();

        if ($currency->store_id != $storeId) {
            return response()->json(['status' => false, 'message' => 'Unauthorized'], 403);
        }

        if ($currency->is_default) {
            return response()->json([
                'status'  => false,
                'message' => 'Default currency cannot be deleted',
            ], 422);
        }

        $currency->delete();

        return response()->json([
            'status'  => true,
            'message' => 'Currency deleted successfully',
        ]);
    }

    /**
     * Get Current Exchange Rate
     */
    public function getCurrentRate(Request $request)
    {
        $request->validate([
            'from' => 'nullable|string|size:3',
            'to'   => 'required|string|size:3',
        ]);

        // `from` omitted → the store's default currency (rates are always
        // "1 default = X currency").
        $from = $request->from;
        if (!$from) {
            $default = Currency::getDefaultForStore($this->getStoreId());
            if (!$default) {
                return response()->json(['status' => false, 'message' => 'No default currency found.'], 404);
            }
            $from = $default->code;
        }

        $from = strtoupper($from);
        $to   = strtoupper($request->to);

        try {
            $response = Http::timeout(10)->get("https://api.frankfurter.dev/v2/rate/{$from}/{$to}");

            if ($response->successful()) {
                return response()->json([
                    'status' => true,
                    'from'   => $from,
                    'to'     => $to,
                    'rate'   => $response->json('rate'),
                    'date'   => $response->json('date'),
                ]);
            }

            return response()->json(['status' => false, 'message' => 'Failed to fetch rate'], 503);
        } catch (\Exception $e) {
            return response()->json(['status' => false, 'message' => 'Rate service unavailable'], 503);
        }
    }

    /**
     * POST /currencies/{currency}/refresh-rate
     * Fetch the live rate (default → this currency) and save it now.
     * On provider failure the previous rate is kept (503).
     */
    public function refreshRate(Currency $currency)
    {
        $storeId = $this->getStoreId();

        if ($currency->store_id != $storeId) {
            return response()->json(['status' => false, 'message' => 'Unauthorized'], 403);
        }

        if ($currency->is_default) {
            return response()->json([
                'status'  => false,
                'message' => 'The default currency rate is always 1.',
            ], 422);
        }

        $result = $this->rates()->refreshOne($currency);

        if (!$result['ok']) {
            return response()->json([
                'status'  => false,
                'message' => $result['error'] . ' The previous rate was kept.',
                'data'    => $this->formatCurrency($currency->fresh()),
            ], 503);
        }

        return response()->json([
            'status'  => true,
            'message' => 'Exchange rate updated',
            'data'    => $this->formatCurrency($currency->fresh()),
        ]);
    }

    /**
     * POST /currencies/refresh-rates
     * Run the automatic update now for this store (same rules as the
     * 4-hour job: display-only currencies with autoUpdate on).
     */
    public function refreshRates()
    {
        $storeId = $this->getStoreId();
        $result  = $this->rates()->refreshAutoRates((int) $storeId);

        return response()->json([
            'status' => true,
            'data'   => [
                'updated' => $result['updated'],
                'failed'  => $result['missing'],
            ],
        ]);
    }

    /**
     * GET /currencies/convert-preview?amount=100[&currencyId=5]
     * Converts a default-currency amount into one (or every enabled)
     * store currency using the saved rates. Read-only.
     */
    public function convertPreview(Request $request)
    {
        $storeId = $this->getStoreId();

        $validated = $request->validate([
            'amount'     => 'required|numeric|min:0|max:999999999',
            'currencyId' => 'nullable|integer',
        ]);

        $currencies = Currency::where('store_id', $storeId)
            ->when($validated['currencyId'] ?? null, fn($q, $id) => $q->where('id', $id))
            ->orderBy('is_default', 'desc')
            ->orderBy('code')
            ->get();

        if ($currencies->isEmpty()) {
            return response()->json(['status' => false, 'message' => 'Currency not found'], 404);
        }

        return response()->json([
            'status' => true,
            'data'   => $this->conversionRows((string) $validated['amount'], $currencies, $storeId),
        ]);
    }

    /**
     * Shared by dashboard preview and storefront convert.
     */
    private function conversionRows(string $amount, $currencies, $storeId): array
    {
        $converter = app(CurrencyConverter::class);
        $default   = Currency::getDefaultForStore($storeId);

        return $currencies->map(function (Currency $currency) use ($converter, $amount, $default) {
            try {
                $converted = $converter->fromDefault($amount, $currency);
            } catch (\InvalidArgumentException $e) {
                return [
                    'currencyId' => $currency->id,
                    'code'       => $currency->code,
                    'error'      => $e->getMessage(),
                ];
            }

            $chargeCurrency = $currency->isDisplayOnly() ? $default : $currency;

            return [
                'currencyId'      => $currency->id,
                'code'            => $currency->code,
                'exchangeRate'    => $currency->is_default ? '1.000000' : (string) $currency->exchange_rate,
                'amount'          => $converted,
                'formatted'       => $converter->format($converted, $currency),
                'isDisplayOnly'   => $currency->isDisplayOnly(),
                // What checkout would charge for this amount.
                'chargeCurrency'  => $chargeCurrency?->code,
                'chargeAmount'    => $chargeCurrency ? $converter->fromDefault($amount, $chargeCurrency) : null,
            ];
        })->values()->all();
    }

    // ------------------------------------------------------------------
    // Storefront (public, X-Store-Hash) endpoints
    // ------------------------------------------------------------------

    /**
     * Storefront-safe currency payload (no internal tracking fields).
     */
    private function formatStorefrontCurrency(Currency $currency): array
    {
        return [
            'id'                  => $currency->id,
            'code'                => $currency->code,
            'name'                => $currency->name,
            'symbol'              => $currency->symbol,
            'symbolLocation'      => $currency->symbol_location,
            'decimalToken'        => $currency->decimal_token,
            'thousandsToken'      => $currency->thousands_token,
            'decimalPlaces'       => $currency->decimal_places,
            'exchangeRate'        => $currency->is_default ? '1.000000' : $currency->exchange_rate,
            'isDefault'           => $currency->is_default,
            'isTransactional'     => $currency->is_transactional,
            'isDisplayOnly'       => $currency->isDisplayOnly(),
            'defaultForCountries' => $currency->default_for_countries ?? [],
            'rateUpdatedAt'       => $currency->rate_updated_at,
        ];
    }

    /**
     * GET /web/currencies/default
     */
    public function webDefault()
    {
        $storeId = $this->getStoreId();
        $default = Currency::where('store_id', $storeId)->where('is_default', true)->where('enabled', true)->first();

        if (!$default) {
            return response()->json(['status' => false, 'message' => 'No default currency found.'], 404);
        }

        return response()->json(['status' => true, 'data' => $this->formatStorefrontCurrency($default)]);
    }

    /**
     * GET /web/currencies/for-country?country=PK
     * The enabled currency the merchant mapped to this country, or the store
     * default (fallback). `matched` tells the storefront which one it got.
     */
    public function webForCountry(Request $request)
    {
        $storeId = $this->getStoreId();

        $validated = $request->validate(['country' => 'required|string|size:2']);
        $country   = strtoupper($validated['country']);

        $enabled = Currency::where('store_id', $storeId)->where('enabled', true)
            ->orderBy('is_default', 'desc')->orderBy('code')->get();
        $default = $enabled->firstWhere('is_default', true);

        if (!$default) {
            return response()->json(['status' => false, 'message' => 'No default currency found.'], 404);
        }

        // Any visible currency mapped to the country (same list as
        // allCurrencyWeb), as in BigCommerce.
        $mapped = $enabled->first(fn(Currency $c) => in_array(
            $country,
            array_map(fn($x) => strtoupper((string) $x), (array) $c->default_for_countries),
            true
        ));

        return response()->json([
            'status' => true,
            'data'   => [
                'country'  => $country,
                'matched'  => (bool) $mapped,
                'currency' => $this->formatStorefrontCurrency($mapped ?? $default),
            ],
        ]);
    }

    /**
     * GET /web/currencies/convert?currencyId=5&amounts[]=10&amounts[]=19.99
     * Server-side conversion of default-currency amounts for display.
     * Uses only saved rates; client-provided rates are never accepted.
     */
    public function webConvert(Request $request)
    {
        $storeId = $this->getStoreId();

        $validated = $request->validate([
            'currencyId' => 'required|integer',
            'amounts'    => 'required|array|min:1|max:200',
            'amounts.*'  => 'numeric|min:0|max:999999999',
        ]);

        $currency = Currency::where('store_id', $storeId)->where('enabled', true)
            ->where('id', $validated['currencyId'])->first();

        if (!$currency) {
            return response()->json(['status' => false, 'message' => 'Currency not found or disabled.'], 404);
        }

        $converter = app(CurrencyConverter::class);

        try {
            $amounts = array_map(fn($amount) => [
                'original'  => (string) $amount,
                'amount'    => $converter->fromDefault((string) $amount, $currency),
                'formatted' => $converter->format($converter->fromDefault((string) $amount, $currency), $currency),
            ], array_values($validated['amounts']));
        } catch (\InvalidArgumentException $e) {
            return response()->json(['status' => false, 'message' => $e->getMessage()], 422);
        }

        $default = Currency::getDefaultForStore($storeId);

        return response()->json([
            'status' => true,
            'data'   => [
                'currency'       => $this->formatStorefrontCurrency($currency),
                'chargeCurrency' => $currency->isDisplayOnly() ? $default?->code : $currency->code,
                'amounts'        => $amounts,
            ],
        ]);
    }
}
