<?php

namespace App\Http\Controllers\api\Admin;

use App\Http\Controllers\Controller;
use App\Models\CouponCode;
use App\Models\CouponUsage;
use Illuminate\Http\Request;
use Exception;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use App\Services\CartContextService;
use App\Services\DraftQuoteService;
use App\Models\Order;
use App\Models\Product;
use App\Support\GuestSession;

class CouponCodeController extends Controller
{
    private $draftQuote;

    public function __construct(
        CartContextService $cartContext,
        DraftQuoteService $draftQuote
    ) {
        $this->cartContext = $cartContext;
        $this->draftQuote = $draftQuote;
    }

    private function getStoreId()
    {
        $storeId = current_store_id();

        if (!$storeId) {
            abort(response()->json([
                'status' => false,
                'message' => 'Store not selected or token invalid.'
            ], 400));
        }

        return $storeId;
    }

    private function resolveIdentity(Request $request): array
    {
        $user = auth('sanctum')->user();

        $sessionId = $user
            ? null
            : $request->header('X-Session-ID');

        return [$user, $sessionId];
    }

    public function store(Request $request)
    {
        try {
            $storeId = $this->getStoreId();

            $validated = $request->validate([
                'couponCode' => [
                    'required',
                    'string',
                    'max:255',
                    Rule::unique('coupon_code', 'couponCode')->where(fn($q) => $q->where('store_id', $storeId)),
                ],
                'couponName' => [
                    'required',
                    'string',
                    'max:255',
                    Rule::unique('coupon_code', 'couponName')->where(fn($q) => $q->where('store_id', $storeId)),
                ],
                'discountType' => [
                    'required',
                    'string',
                    Rule::in([
                        'per_total_discount',
                        'per_item_discount',
                        'percentage_discount',
                        'shipping_discount',
                        'free_shipping',
                    ]),
                ],
                'discountAmount' => [
                    Rule::requiredIf(fn() => $request->discountType !== 'free_shipping'),
                    'nullable',
                    'numeric',
                    'min:0',
                    function ($attribute, $value, $fail) use ($request) {
                        if ($request->discountType === 'percentage_discount' && (float) $value > 100) {
                            $fail('Percentage discount cannot be greater than 100.');
                        }
                    },
                ],
                'minimumPurchase'       => 'required|numeric|min:0',
                'expiration'            => 'nullable|date',

                'enabled'               => 'nullable|boolean',
                'excludeCartDiscounts'  => 'nullable|boolean',
                'limitTotalUses'        => 'nullable|boolean',
                'limitUsesPerCustomer'  => 'nullable|boolean',
                'appliesToCategories'   => 'nullable|boolean',
                'appliesToProducts'     => 'nullable|boolean',
                'limitByLocation'       => 'nullable|boolean',
                'limitByShipping'       => 'nullable|boolean',

                'categoryIds'           => 'nullable',
                'productIds'            => 'nullable',
            ] + $this->advancedSettingsRules($storeId), [
                'couponCode.unique' => 'This coupon code already exists.',
                'couponName.unique' => 'This coupon name already exists.',
                'minimumPurchase.required' => 'Minimum purchase is required. Enter 0 for no minimum.',
                'minimumPurchase.numeric'  => 'Minimum purchase must be a number.',
                'minimumPurchase.min'      => 'Minimum purchase cannot be negative.',
                'allowedLocations.*.states.*.regex'   => 'Use state codes such as CA or ON, not full state names.',
                'allowedLocations.*.zipCodes.*.regex' => 'ZIP/postal codes may only contain letters, numbers, spaces, -, * and ?.',
            ]);

            $appliesToCategories = $request->boolean('appliesToCategories');
            $appliesToProducts   = $request->boolean('appliesToProducts');

            if ($appliesToCategories && $appliesToProducts) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Coupon can apply to categories or products, not both.',
                ], 422);
            }

            $categoryIds = $this->normalizeIds($request->input('categoryIds'));
            $productIds  = $this->normalizeIds($request->input('productIds'));

            if ($appliesToCategories && empty($categoryIds)) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Please select at least one category.',
                ], 422);
            }

            if ($appliesToProducts && empty($productIds)) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Please select at least one product.',
                ], 422);
            }

            $advancedFlags = [
                'limitTotalUses'       => $request->boolean('limitTotalUses'),
                'limitUsesPerCustomer' => $request->boolean('limitUsesPerCustomer'),
                'limitByLocation'      => $request->boolean('limitByLocation'),
                'limitByShipping'      => $request->boolean('limitByShipping'),
            ];
            $advanced = $this->advancedSettingsData($request, $advancedFlags);

            if ($error = $this->advancedSettingsError($advancedFlags, $advanced)) {
                return response()->json([
                    'status'  => false,
                    'message' => $error,
                ], 422);
            }

            $coupon = CouponCode::create($advanced + [
                'store_id'             => $storeId,
                'couponCode'           => $validated['couponCode'],
                'couponName'           => $validated['couponName'],
                'discountType'         => $validated['discountType'],
                'discountAmount'       => $validated['discountType'] === 'free_shipping'
                    ? '0'
                    : (string) ($validated['discountAmount'] ?? 0),
                'minimumPurchase'      => (string) ($validated['minimumPurchase'] ?? 0),
                // The coupon is in the store default currency of today and
                // applies only to orders charged in it.
                'currencyCode'         => ($code = app(\App\Services\CurrencyPrecision::class)->defaultCurrency($storeId)?->code) ? strtoupper((string) $code) : null,
                'expiration'           => $validated['expiration'] ?? null,

                'enabled'              => $request->has('enabled') ? $request->boolean('enabled') : true,
                'excludeCartDiscounts' => $request->boolean('excludeCartDiscounts'),
                'limitTotalUses'       => $request->boolean('limitTotalUses'),
                'limitUsesPerCustomer' => $request->boolean('limitUsesPerCustomer'),
                'appliesToCategories'  => $appliesToCategories,
                'appliesToProducts'    => $appliesToProducts,
                'limitByLocation'      => $request->boolean('limitByLocation'),
                'limitByShipping'      => $request->boolean('limitByShipping'),

                'categoryIds'          => $appliesToCategories ? json_encode($categoryIds) : null,
                'productIds'           => $appliesToProducts ? json_encode($productIds) : null,
            ]);

            return response()->json([
                'status'  => true,
                'message' => 'Coupon added successfully',
                'data'    => $this->formatCoupon($coupon),
            ], 201);
        } catch (ValidationException $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Validation failed',
                'errors'  => $e->errors(),
            ], 422);
        } catch (Exception $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Something went wrong',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * The coupon "Limit by shipping" list: shipping types, the same for every
     * country / zone (BigCommerce style). `id` is the type key the coupon
     * saves in allowedShippingMethodIds; the coupon then applies to that kind
     * of method in any zone. `isActive`: at least one enabled method of the
     * type exists; `methodIds`: those methods. activeOnly=1 lists only active
     * types. perMethod=1 returns the previous per-zone method list.
     */
    public function shippingMethods(Request $request)
    {
        try {
            $storeId = $this->getStoreId();

            if (!$request->boolean('perMethod')) {
                $byType = [];
                foreach (\App\Models\ShippingMethod::query()
                    ->where('store_id', $storeId)
                    ->get(['id', 'method_type', 'flat_rate_type', 'charge_shipping_by', 'is_active']) as $method) {
                    $key = \App\Support\CouponShippingTypes::keyFor($method);
                    if ($key === null) {
                        continue;
                    }
                    $byType[$key]['methodIds'][] = (int) $method->id;
                    $byType[$key]['isActive'] = ($byType[$key]['isActive'] ?? false) || (bool) $method->is_active;
                }

                $types = collect(\App\Support\CouponShippingTypes::TYPES)
                    ->map(fn ($name, $key) => [
                        'id'         => $key,
                        'name'       => $name,
                        'methodType' => \App\Support\CouponShippingTypes::METHOD_TYPES[$key],
                        'isActive'   => (bool) ($byType[$key]['isActive'] ?? false),
                        'methodIds'  => $byType[$key]['methodIds'] ?? [],
                    ])
                    ->when($request->boolean('activeOnly'), fn ($c) => $c->filter(fn ($t) => $t['isActive']))
                    ->values();

                return response()->json([
                    'status'  => true,
                    'message' => 'Shipping methods fetched successfully',
                    'data'    => $types,
                ]);
            }

            $methods = \App\Models\ShippingMethod::query()
                ->where('store_id', $storeId)
                ->when($request->boolean('activeOnly'), fn($q) => $q->where('is_active', true))
                ->with(['shippingZone:id,name,sort_order'])
                ->get()
                ->sortBy([
                    fn($a, $b) => ($a->shippingZone->sort_order ?? 0) <=> ($b->shippingZone->sort_order ?? 0),
                    fn($a, $b) => ($a->sort_order ?? 0) <=> ($b->sort_order ?? 0),
                ])
                ->values()
                ->map(fn($method) => [
                    'id'         => $method->id,
                    'name'       => $method->display_name ?: ucwords(str_replace('_', ' ', (string) $method->method_type)),
                    'methodType' => $method->method_type,
                    'zoneId'     => $method->shipping_zone_id,
                    'zoneName'   => $method->shippingZone->name ?? null,
                    'isActive'   => (bool) $method->is_active,
                ]);

            return response()->json([
                'status'  => true,
                'message' => 'Shipping methods fetched successfully',
                'data'    => $methods,
            ]);
        } catch (Exception $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Something went wrong',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    private function formatCoupon($coupon)
    {
        $coupon->categoryIds = $coupon->categoryIds ? json_decode($coupon->categoryIds, true) : [];
        $coupon->productIds  = $coupon->productIds ? json_decode($coupon->productIds, true) : [];

        $coupon->discountAmount  = $coupon->discountAmount !== null ? (float) $coupon->discountAmount : 0;
        $coupon->minimumPurchase = $coupon->minimumPurchase !== null ? (float) $coupon->minimumPurchase : 0;
        // Currency of the coupon's amounts; the only order currency it applies to.
        $coupon->currencyCode    = app(\App\Services\CouponDiscountCalculator::class)->couponCurrencyCode($coupon);

        return $coupon;
    }

    /**
     * Validation rules for the Advanced Settings values (add and update).
     */
    private function advancedSettingsRules($storeId, bool $partial = false): array
    {
        $sometimes = $partial ? ['sometimes'] : [];

        return [
            'maxTotalUses'               => [...$sometimes, 'nullable', 'integer', 'min:1'],
            'maxUsesPerCustomer'         => [...$sometimes, 'nullable', 'integer', 'min:1'],
            'allowedLocations'           => [...$sometimes, 'nullable', 'array'],
            'allowedLocations.*.countryCode' => ['required', 'string', 'size:2'],
            'allowedLocations.*.states'  => ['nullable', 'array'],
            // State/province codes as the checkout sends them ("CA", "ON", "ENG"), or "US-CA".
            'allowedLocations.*.states.*' => ['string', 'regex:/^([A-Za-z]{2}-)?[A-Za-z0-9]{1,3}$/'],
            'allowedLocations.*.zipCodes' => ['nullable', 'array'],
            'allowedLocations.*.zipCodes.*' => ['string', 'max:20', 'regex:/^[A-Za-z0-9 \-\*\?]+$/'],
            'allowedShippingMethodIds'   => [...$sometimes, 'nullable', 'array'],
            // A shipping type key from GET coupons/shipping-methods (fedex,
            // flat_rate_per_order, ...), or a shipping method id of this
            // store (coupons saved before types).
            'allowedShippingMethodIds.*' => [
                function ($attribute, $value, $fail) use ($storeId) {
                    if (\App\Support\CouponShippingTypes::isKey($value)) {
                        return;
                    }
                    $isId = is_int($value) || (is_string($value) && ctype_digit($value));
                    if ($isId && \App\Models\ShippingMethod::where('store_id', $storeId)->whereKey((int) $value)->exists()) {
                        return;
                    }
                    $fail('Please select a valid shipping method.');
                },
            ],
        ];
    }

    /**
     * Advanced Settings values to save. A value is kept only while its switch
     * is on; with the switch off it is cleared. Locations are stored as
     * [{"countryCode":"US","states":["CA"],"zipCodes":["902*"]}] (states and
     * zipCodes optional).
     *
     * @param array $flags final switch values: limitTotalUses, limitUsesPerCustomer, limitByLocation, limitByShipping
     */
    private function advancedSettingsData(Request $request, array $flags, bool $partial = false): array
    {
        $data = [];

        $fields = [
            'maxTotalUses'             => 'limitTotalUses',
            'maxUsesPerCustomer'       => 'limitUsesPerCustomer',
            'allowedLocations'         => 'limitByLocation',
            'allowedShippingMethodIds' => 'limitByShipping',
        ];

        foreach ($fields as $field => $flag) {
            $flagSent = $request->exists($flag);

            if (!$flags[$flag]) {
                if (!$partial || $flagSent || $request->exists($field)) {
                    $data[$field] = null;
                }
                continue;
            }

            if ($partial && !$request->exists($field)) {
                continue;
            }

            $value = $request->input($field);

            if ($field === 'allowedLocations') {
                $value = collect((array) $value)
                    ->map(fn($l) => [
                        'countryCode' => strtoupper(trim((string) ($l['countryCode'] ?? ''))),
                        'states'      => array_values(array_unique(array_filter(array_map(
                            fn($s) => \App\Services\CouponDiscountCalculator::normalizeState($s),
                            (array) ($l['states'] ?? [])
                        )))),
                        // One postal/ZIP code per item; * and ? wildcards.
                        'zipCodes'    => array_values(array_unique(array_filter(array_map(
                            fn($z) => strtoupper(trim((string) $z)),
                            (array) ($l['zipCodes'] ?? [])
                        )))),
                    ])
                    ->filter(fn($l) => $l['countryCode'] !== '')
                    ->values()
                    ->all();
                $value = $value ?: null;
            } elseif ($field === 'allowedShippingMethodIds') {
                // Type keys first (as listed), then legacy method ids.
                $split = \App\Support\CouponShippingTypes::split((array) $value);
                $value = array_merge($split['types'], $split['ids']) ?: null;
            } else {
                $value = $value === null || $value === '' ? null : (int) $value;
            }

            $data[$field] = $value;
        }

        return $data;
    }

    /**
     * A switched-on location or shipping limit needs at least one value
     * (same rule as "Applies to" categories/products).
     */
    private function advancedSettingsError(array $flags, array $values): ?string
    {
        if ($flags['limitByLocation'] && empty($values['allowedLocations'])) {
            return 'Please select at least one location.';
        }

        if ($flags['limitByShipping'] && empty($values['allowedShippingMethodIds'])) {
            return 'Please select at least one shipping method.';
        }

        return $this->locationsError($values['allowedLocations'] ?? null);
    }

    /**
     * The three "Limit by location" options (BigCommerce-style) must not be
     * mixed: countries only, countries with states, or countries with ZIP
     * codes. In the states / ZIP options every country needs at least one
     * state / ZIP code; otherwise that whole country would be allowed.
     */
    private function locationsError($locations): ?string
    {
        if (empty($locations) || !is_array($locations)) {
            return null;
        }

        $withStates = array_filter($locations, fn($l) => !empty($l['states']));
        $withZips   = array_filter($locations, fn($l) => !empty($l['zipCodes']));

        if ($withStates && $withZips) {
            return 'Limit by location: use either states or ZIP codes, not both.';
        }

        foreach ($locations as $location) {
            if ($withStates && empty($location['states'])) {
                return "Please select at least one state for {$location['countryCode']}.";
            }

            if ($withZips && empty($location['zipCodes'])) {
                return "Please enter at least one ZIP/postal code for {$location['countryCode']}.";
            }
        }

        return null;
    }

    /**
     * Coupon rules for the coupon lookup endpoints (CouponDiscountCalculator):
     * minimum purchase (only when the request sends cart quantities), usage
     * limits, location and shipping method (when the request sends them).
     * The discount itself is calculated at checkout (orders/order-calculate).
     */
    /**
     * Shipping destinations a coupon is checked against when the shopper
     * applies it (location and shipping-method limits), so those errors come
     * from apply-couponcode instead of first from order-calculate. The first
     * source that names an address or a method is used:
     *  1. countryCode / state / postalCode / shippingMethodId (existing keys);
     *  2. order-calculate's keys: destination {country_code, state,
     *     postal_code} (camelCase accepted) and method_id / methodId;
     *  3. destinations[] (multi-address): each row's destination (or its
     *     country / state / zip) and methodId / method_id, each checked;
     *  4. the shipping chosen for this cart (cart_shipping_rates).
     * One empty entry when none is known: the limits are then checked by
     * order-calculate / place-order, as before.
     *
     * @return array<int, array{countryCode: ?string, state: ?string, postalCode: ?string, shippingMethodId: ?int}>
     */
    private function couponDestinations(Request $request, $storeId, $user, ?string $sessionId, ?string $draftToken): array
    {
        $entry = fn ($country, $state, $postal, $method) => [
            'countryCode'      => \App\Services\CouponDiscountCalculator::countryCode($country),
            'state'            => ($state !== null && $state !== '') ? (string) $state : null,
            'postalCode'       => ($postal !== null && $postal !== '') ? (string) $postal : null,
            'shippingMethodId' => is_numeric($method) && (int) $method > 0 ? (int) $method : null,
        ];
        $known = fn (array $e) => $e['countryCode'] !== null || $e['shippingMethodId'] !== null;

        // 1. Existing keys.
        $existing = $entry($request->input('countryCode'), $request->input('state'), $request->input('postalCode'), $request->input('shippingMethodId'));
        if ($known($existing)) {
            return [$existing];
        }

        // 2. order-calculate's single destination.
        $to = $request->input('destination');
        $to = is_array($to) ? $to : [];
        $single = $entry(
            $to['country_code'] ?? $to['countryCode'] ?? null,
            $to['state'] ?? null,
            $to['postal_code'] ?? $to['postalCode'] ?? $to['zip'] ?? null,
            $request->input('method_id', $request->input('methodId'))
        );
        if ($known($single)) {
            return [$single];
        }

        // 3. Multi-address destinations.
        $rows = [];
        foreach ((array) $request->input('destinations', []) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $rowTo = is_array($row['destination'] ?? null) ? $row['destination'] : [];
            $e = $entry(
                $rowTo['country_code'] ?? $rowTo['countryCode'] ?? $row['countryCode'] ?? $row['country'] ?? null,
                ($rowTo['state'] ?? null) ?: ($row['state'] ?? null),
                ($rowTo['postal_code'] ?? $rowTo['postalCode'] ?? null) ?: ($row['zip'] ?? $row['postalCode'] ?? null),
                $row['methodId'] ?? $row['method_id'] ?? $row['shippingMethodId'] ?? null
            );
            if ($known($e)) {
                $rows[] = $e;
            }
        }
        if ($rows) {
            return $rows;
        }

        // 4. The shipping chosen for this cart.
        try {
            $saved = \App\Models\CartShippingRate::query()
                ->where('store_id', $storeId)
                ->when($user, fn ($q) => $q->where('user_id', $user->id))
                ->when(!$user, fn ($q) => $q->whereNull('user_id')
                    ->whereIn('session_id', GuestSession::spellings($sessionId, [$request->header('X-Session-ID')])))
                ->when(
                    !empty($draftToken),
                    fn ($q) => $q->where('quote_token', $draftToken),
                    fn ($q) => $q->where(fn ($w) => $w->whereNull('quote_token')->orWhere('quote_token', ''))
                )
                ->latest('id')
                ->first();
        } catch (\Throwable $e) {
            report($e);
            $saved = null;
        }
        if ($saved && ($user || $sessionId)) {
            $fromCart = $entry($saved->country, $saved->state, $saved->zip, $saved->shipping_method_id);
            if ($known($fromCart)) {
                return [$fromCart];
            }
        }

        return [$entry(null, null, null, null)];
    }

    /**
     * @param  array|null  $destination  countryCode / state / postalCode /
     *   shippingMethodId to check (couponDestinations); null reads the
     *   request's countryCode / state / postalCode / shippingMethodId, as before.
     */
    private function checkCouponRules(CouponCode $coupon, $storeId, array $productIds, Request $request, array $context, ?array $destination = null): array
    {
        $quantities = [];
        // `cart`; for the storefront apply / check (it passes $destination)
        // also order-calculate's `products` (same line shape). The dashboard
        // draft caller reads `cart` only, as before.
        $lines = $request->input('cart') ?: ($destination !== null ? $request->input('products', []) : []);
        foreach ((array) $lines as $line) {
            $productId = (int) ($line['productId'] ?? $line['product_id'] ?? 0);
            if ($productId > 0) {
                $quantities[$productId] = ($quantities[$productId] ?? 0) + max(1, (int) ($line['quantity'] ?? 1));
            }
        }

        $prices = empty($productIds)
            ? []
            : \App\Models\Product::where('store_id', $storeId)->whereIn('id', $productIds)->pluck('price', 'id')->all();

        // Optional shopper currency (charge currency): prices and shipping are
        // converted into it, so the discount is in that currency and a coupon
        // of another currency is rejected. Without it: default currency, as before.
        $chargeCurrency = $this->couponChargeCurrency($storeId, $request, $destination !== null);
        $converter = app(\App\Services\CurrencyConverter::class);
        $toCharge = function (float $amount) use ($chargeCurrency, $converter): float {
            if (!$chargeCurrency) {
                return $amount;
            }
            try {
                return (float) $converter->fromDefault($amount, $chargeCurrency);
            } catch (\InvalidArgumentException) {
                return $amount;
            }
        };

        $items = array_map(fn($productId) => [
            'product_id' => $productId,
            'quantity'   => $quantities[$productId] ?? 1,
            'price'      => $toCharge((float) ($prices[$productId] ?? 0)),
        ], $productIds);

        $shippingCost = is_numeric($request->input('shippingCost')) ? max(0.0, (float) $request->input('shippingCost')) : 0.0;

        return app(\App\Services\CouponDiscountCalculator::class)->calculate($coupon, $items, $context + [
            'checkMinimum'     => !empty($quantities),
            'currencyCode'     => $chargeCurrency ? strtoupper((string) $chargeCurrency->code) : null,
            'exchangeRate'     => $chargeCurrency ? (float) $converter->rate($chargeCurrency) : 1.0,
            'decimals'         => $chargeCurrency ? $converter->decimals($chargeCurrency) : null,
            // Optional (default currency): lets the response show a shipping / free shipping discount.
            'shippingCost'     => $toCharge($shippingCost),
            // Optional: the part of shippingCost that is a separate handling fee.
            'handlingFee'      => is_numeric($request->input('handlingFee')) ? $toCharge(max(0.0, (float) $request->input('handlingFee'))) : 0.0,
            'countryCode'      => $destination !== null ? $destination['countryCode'] : $request->input('countryCode'),
            'state'            => $destination !== null ? $destination['state'] : $request->input('state'),
            'postalCode'       => $destination !== null ? $destination['postalCode'] : $request->input('postalCode'),
            'shippingMethodId' => $destination !== null ? $destination['shippingMethodId'] : $request->input('shippingMethodId'),
        ]);
    }

    /**
     * Charge currency of the optional `currencyId` (or `currencyCode`)
     * request value, as checkout charges it: a display-only currency is
     * charged in the store default currency. Null when not sent, unknown or
     * without a valid rate (the calculator then uses the store default currency).
     */
    private function couponChargeCurrency($storeId, Request $request, bool $acceptSelectedCurrency = false): ?\App\Models\Currency
    {
        $currencyId   = $request->input('currencyId');
        // Storefront apply / check: also order-calculate's selectedCurrency.id.
        if (empty($currencyId) && $acceptSelectedCurrency && is_array($request->input('selectedCurrency'))) {
            $currencyId = $request->input('selectedCurrency.id');
        }
        $currencyCode = strtoupper(trim((string) $request->input('currencyCode', '')));
        if (empty($currencyId) && $currencyCode === '') {
            return null;
        }

        $currency = \App\Models\Currency::where('store_id', $storeId)
            ->when(!empty($currencyId), fn ($q) => $q->where('id', (int) $currencyId), fn ($q) => $q->where('code', $currencyCode))
            ->where('enabled', true)
            ->first();
        if (!$currency) {
            return null;
        }

        if (!$currency->is_default && !$currency->is_transactional) {
            $currency = \App\Models\Currency::where('store_id', $storeId)->where('is_default', true)->first() ?? $currency;
        }

        try {
            app(\App\Services\CurrencyConverter::class)->rate($currency);
        } catch (\InvalidArgumentException) {
            return null;
        }

        return $currency;
    }

    private function normalizeIds($ids): array
    {
        if (empty($ids)) {
            return [];
        }

        if (is_string($ids)) {
            $decoded = json_decode($ids, true);
            $ids = json_last_error() === JSON_ERROR_NONE ? $decoded : explode(',', $ids);
        }

        if (!is_array($ids)) {
            $ids = [$ids];
        }

        return array_values(array_unique(array_filter(array_map('intval', $ids))));
    }

    public function index(Request $request)
    {
        try {
            $storeId = $this->getStoreId();

            $query = CouponCode::where('store_id', $storeId);

            if ($request->filled('search')) {
                $search = $request->search;

                $query->where(function ($q) use ($search) {
                    $q->where('couponCode', 'like', "%{$search}%")
                        ->orWhere('couponName', 'like', "%{$search}%")
                        ->orWhere('discountType', 'like', "%{$search}%")
                        ->orWhere('expiration', 'like', "%{$search}%");
                });
            }

            if ($request->filled('enabled')) {
                $query->where('enabled', $request->boolean('enabled') ? 1 : 0);
            }

            if ($request->filled('discountType')) {
                $query->where('discountType', $request->discountType);
            }

            $coupons = $query->orderBy('id', 'desc')
                ->paginate($request->get('per_page', 10));

            // New: numberOfUses (placed orders with the coupon, archived ones
            // included, as the usage limit counts them) and isExpired.
            $uses = \App\Models\Order::withTrashed()
                ->where('store_id', $storeId)
                ->where('is_draft', 0)
                ->whereIn('coupon_code', $coupons->getCollection()->pluck('couponCode')->filter()->all())
                ->groupBy('coupon_code')
                ->selectRaw('coupon_code, COUNT(*) as uses')
                ->pluck('uses', 'coupon_code')
                ->mapWithKeys(fn ($count, $code) => [mb_strtolower((string) $code) => (int) $count]);
            $today = app(\App\Services\StoreLocalization::class)->today(\App\Support\StoreFormat::store($storeId));

            $coupons->getCollection()->transform(function ($coupon) use ($uses, $today) {
                $coupon = $this->formatCoupon($coupon);
                $coupon->numberOfUses = $uses[mb_strtolower((string) $coupon->couponCode)] ?? 0;
                $coupon->isExpired = !empty($coupon->expiration) && strtotime((string) $coupon->expiration) < strtotime($today);

                return $coupon;
            });

            return response()->json([
                'status'     => true,
                'message'    => 'Coupons fetched successfully',
                'couponcode' => $coupons,
            ]);
        } catch (Exception $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Something went wrong',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    public function show($id)
    {
        try {
            $storeId = $this->getStoreId();

            $coupon = CouponCode::where('id', $id)
                ->where('store_id', $storeId)
                ->first();

            if (!$coupon) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Record not found',
                ], 404);
            }

            return response()->json([
                'status'  => true,
                'message' => 'Coupon fetched successfully',
                'data'    => $this->formatCoupon($coupon),
            ]);
        } catch (Exception $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Something went wrong',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    // show CouponCode web
    // public function showWebCouponCode(Request $request, $id = null)
    // {
    //     try {
    //         $storeId = $this->getStoreId();

    //         $query = CouponCode::where('store_id', $storeId);

    //         if ($request->filled('couponCode')) {
    //             $query->where('couponCode', $request->couponCode);
    //         } elseif ($id) {
    //             $query->where('id', $id);
    //         } else {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'CouponCode or ID is required',
    //             ], 400);
    //         }

    //         $coupon = $query->first();

    //         if (!$coupon) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Invalid coupon code',
    //             ], 404);
    //         }

    //         if (!$coupon->enabled) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'This coupon is not enabled.',
    //             ], 400);
    //         }

    //         if (!empty($coupon->expiration) && strtotime($coupon->expiration) < strtotime(date('Y-m-d'))) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'This coupon has expired.',
    //             ], 400);
    //         }

    //         $user = $request->user('sanctum') ?? auth('sanctum')->user();

    //         if (!$user && $request->bearerToken()) {
    //             $token = \Laravel\Sanctum\PersonalAccessToken::findToken($request->bearerToken());
    //             $user  = $token?->tokenable;
    //         }

    //         $userId    = $user?->id;
    //         $sessionId = $request->header('X-Session-ID');

    //         $usageQuery = CouponUsage::where('store_id', $storeId)
    //             ->where(function ($q) use ($coupon) {
    //                 $q->where('coupon_id', $coupon->id)
    //                     ->orWhere('coupon_code', $coupon->couponCode);
    //             });

    //         if ($userId) {
    //             $userEmail = strtolower(trim($user->email ?? ''));

    //             $usageQuery->where(function ($q) use ($userId, $userEmail) {
    //                 $q->where('user_id', $userId);

    //                 if ($userEmail) {
    //                     $q->orWhereRaw('LOWER(email) = ?', [$userEmail]);
    //                 }
    //             });
    //         } elseif ($sessionId) {
    //             $usageQuery->where('session_id', $sessionId);
    //         } else {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Token or X-Session-ID is required',
    //             ], 400);
    //         }

    //         $existingUsage = $usageQuery->orderBy('id', 'desc')->first();

    //         if ($existingUsage && (int) $existingUsage->is_delete === 1) {
    //             $existingUsage = null;
    //         }

    //         if ($existingUsage && (int) $existingUsage->user_used === 1) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'You have already used this coupon.',
    //             ], 400);
    //         }

    //         $coupon = $this->formatCoupon($coupon);

    //         $productIds = $this->normalizeIds($request->input('productIds', $request->input('product_id')));

    //         if (empty($productIds) && $request->filled('cart')) {
    //             foreach ((array) $request->input('cart') as $item) {
    //                 if (isset($item['productId']) || isset($item['product_id'])) {
    //                     $productIds[] = (int) ($item['productId'] ?? $item['product_id']);
    //                 }
    //             }
    //             $productIds = array_values(array_unique(array_filter($productIds)));
    //         }

    //         if ($coupon->appliesToCategories) {
    //             if (empty($productIds)) {
    //                 return response()->json([
    //                     'status'  => false,
    //                     'message' => 'Product IDs are required to apply this coupon.',
    //                 ], 400);
    //             }

    //             $pivotCategoryIds = DB::table('category_product')
    //                 ->whereIn('product_id', $productIds)
    //                 ->pluck('category_id')
    //                 ->toArray();

    //             $productTableCategoryIds = DB::table('products')
    //                 ->whereIn('id', $productIds)
    //                 ->whereNotNull('category_id')
    //                 ->pluck('category_id')
    //                 ->toArray();

    //             $productCategoryIds = collect($pivotCategoryIds)
    //                 ->merge($productTableCategoryIds)
    //                 ->map(fn($id) => (int) $id)
    //                 ->filter()
    //                 ->unique()
    //                 ->values()
    //                 ->toArray();

    //             $allowedCategoryIds = $coupon->categoryIds ?? [];
    //             $matchedCategoryIds = array_values(array_intersect($productCategoryIds, $allowedCategoryIds));

    //             if (empty($matchedCategoryIds)) {
    //                 return response()->json([
    //                     'status'  => false,
    //                     'message' => 'This coupon is not applicable to the products in your cart.',
    //                 ], 400);
    //             }

    //             $coupon->applicableCategoryIds = $matchedCategoryIds;
    //         }

    //         if ($coupon->appliesToProducts) {
    //             if (empty($productIds)) {
    //                 return response()->json([
    //                     'status'  => false,
    //                     'message' => 'Product IDs are required to apply this coupon.',
    //                 ], 400);
    //             }

    //             $allowedProductIds = $coupon->productIds ?? [];
    //             $matchedProductIds = array_values(array_intersect($productIds, $allowedProductIds));

    //             if (empty($matchedProductIds)) {
    //                 return response()->json([
    //                     'status'  => false,
    //                     'message' => 'This coupon is not applicable to the products in your cart.',
    //                 ], 400);
    //             }

    //             $coupon->applicableProductIds = $matchedProductIds;
    //         }

    //         if (!$existingUsage) {
    //             [$currentUser, $currentSessionId] = $this->resolveIdentity($request);

    //             $draftToken = $this->cartContext->getCurrentQuoteToken(
    //                 $storeId,
    //                 $currentUser,
    //                 $currentSessionId
    //             );

    //             $usage = CouponUsage::create([
    //                 'store_id'        => $storeId,
    //                 'user_id'         => $currentUser?->id,
    //                 'session_id'      => $currentSessionId,
    //                 'coupon_id'       => $coupon->id,
    //                 'coupon_code'     => $coupon->couponCode,
    //                 'discount_amount' => $coupon->discountAmount,
    //                 'user_used'       => 0,
    //                 'email'           => $email,
    //                 'is_draft'        => 1,
    //                 'draft_token'     => $draftToken,
    //             ]);
    //         }

    //         return response()->json([
    //             'status'  => true,
    //             'message' => 'Coupon is valid.',
    //             'data'    => $coupon,
    //         ]);
    //     } catch (\Exception $e) {
    //         return response()->json([
    //             'status'  => false,
    //             'message' => 'Something went wrong',
    //             'error'   => $e->getMessage(),
    //         ], 500);
    //     }
    // }

    /**
     * Synchronize the coupon state with the currently active draft order.
     *
     * Cart remains the source of truth for products/quantities.
     * CouponUsage remains the source of truth for coupon/discount.
     */
    private function syncDraftCouponToOrder(
        int $storeId,
        $user,
        ?string $quoteToken
    ): void {
        if (!$user || !$quoteToken) {
            return;
        }

        /*
        |--------------------------------------------------------------------------
        | Decode current draft token
        |--------------------------------------------------------------------------
        */
        try {
            $payload = $this->draftQuote->decode($quoteToken);
        } catch (\Throwable $e) {
            return;
        }

        $tokenStoreId = (int) ($payload['store_id'] ?? 0);
        $orderId      = (int) ($payload['order_id'] ?? 0);
        $tokenUserId  = (int) ($payload['user_id'] ?? 0);

        /*
        |--------------------------------------------------------------------------
        | Validate token
        |--------------------------------------------------------------------------
        */
        if (
            $tokenStoreId !== (int) $storeId ||
            $orderId <= 0 ||
            $tokenUserId !== (int) $user->id
        ) {
            return;
        }

        /*
        |--------------------------------------------------------------------------
        | Get exact draft order
        |--------------------------------------------------------------------------
        */
        $order = Order::query()
            ->where('id', $orderId)
            ->where('store_id', $storeId)
            ->where('user_id', $user->id)
            ->where('is_draft', 1)
            ->first();

        if (!$order) {
            return;
        }

        /*
        |--------------------------------------------------------------------------
        | Get currently active coupon for this exact draft
        |--------------------------------------------------------------------------
        */
        $usage = CouponUsage::query()
            ->where('store_id', $storeId)
            ->where('is_draft', 1)
            ->where('draft_token', $quoteToken)
            ->where('is_delete', 0)
            ->where('user_used', 0)
            ->orderBy('id', 'desc')
            ->first();

        $couponCode = $usage
            ? $usage->coupon_code
            : null;

        /*
        |--------------------------------------------------------------------------
        | Calculate current draft subtotal
        |
        | Cart synchronization already keeps order items synchronized.
        |--------------------------------------------------------------------------
        */
        $subtotal = 0;
        $couponItems = [];

        $orderItems = $order->items()->get();

        foreach ($orderItems as $item) {
            $subtotal +=
                ((float) ($item->price ?? 0))
                * ((int) ($item->quantity ?? 0));

            $couponItems[] = [
                'product_id' => (int) $item->product_id,
                'quantity'   => (int) ($item->quantity ?? 0),
                'price'      => (float) ($item->price ?? 0),
            ];
        }

        /*
        |--------------------------------------------------------------------------
        | Preserve existing shipping
        |--------------------------------------------------------------------------
        */
        $shippingCost = (float) ($order->shipping_cost ?? 0);

        /*
        |--------------------------------------------------------------------------
        | IMPORTANT:
        | Preserve existing manual discount exactly as it is.
        |--------------------------------------------------------------------------
        */
        $manualDiscount = (float) ($order->manual_discount ?? 0);

        /*
        |--------------------------------------------------------------------------
        | Coupon discount by its type and rules (not the flat coupon amount):
        | per item, percentage, order total, shipping or free shipping, only
        | on the coupon's products/categories, with its minimum purchase.
        |--------------------------------------------------------------------------
        */
        $discount = app(\App\Services\DraftCouponDiscount::class)->calculate(
            $storeId,
            $couponCode,
            $couponItems,
            $shippingCost,
            $manualDiscount,
            $user
        ) ?? ($usage ? (float) ($usage->discount_amount ?? 0) : 0.0);

        /*
        |--------------------------------------------------------------------------
        | Recalculate total
        |--------------------------------------------------------------------------
        */
        $totalAmount =
            $subtotal
            + $shippingCost
            - $discount
            - $manualDiscount;

        if ($totalAmount < 0) {
            $totalAmount = 0;
        }

        /*
        |--------------------------------------------------------------------------
        | Update ONLY coupon-related order fields + total
        |
        | manual_discount is NOT changed.
        |--------------------------------------------------------------------------
        */
        $order->update([
            'discountAmount' => $discount,
            'coupon_code'    => $couponCode,
            'total_amount'   => $totalAmount,
        ]);
    }
    /**
     * GET /api/web/coupons/get-couponcode: checks a coupon code. Read-only:
     * it never creates coupon_usages rows and never changes a draft order.
     */
    public function showWebCouponCode(Request $request, $id = null)
    {
        return $this->webCouponCode($request, $id, false);
    }

    /**
     * POST /api/web/coupons/apply-couponcode: the same checks, then records
     * the coupon as the shopper's pending coupon (a coupon_usages row with
     * user_used = 0, reused when one is already pending) and, for an active
     * draft quote, applies it to the draft order. The storefront restores the
     * applied coupon from GET my-coupon-usage and removes it with DELETE
     * my-coupon-usage. The checkout discount itself is always computed from
     * the coupon code sent to order-calculate / place-order.
     */
    public function applyWebCouponCode(Request $request, $id = null)
    {
        return $this->webCouponCode($request, $id, true);
    }

    private function webCouponCode(Request $request, $id, bool $recordUsage)
    {
        try {
            $storeId = $this->getStoreId();

            /*
            |--------------------------------------------------------------------------
            | FIND COUPON
            |--------------------------------------------------------------------------
            */
            $query = CouponCode::where('store_id', $storeId);

            // order-calculate's payload names the coupon as coupon.couponCode / coupon.id.
            $nested = $request->input('coupon');
            $nested = is_array($nested) ? $nested : [];

            if ($request->filled('couponCode')) {
                $query->where('couponCode', $request->couponCode);
            } elseif ($id) {
                $query->where('id', $id);
            } elseif (!empty($nested['couponCode']) && is_string($nested['couponCode'])) {
                $query->where('couponCode', $nested['couponCode']);
            } elseif (!empty($nested['id']) && is_numeric($nested['id'])) {
                $query->where('id', (int) $nested['id']);
            } else {
                return response()->json([
                    'status'  => false,
                    'message' => 'CouponCode or ID is required',
                ], 400);
            }

            $coupon = $query->first();

            if (!$coupon) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Invalid coupon code',
                ], 404);
            }

            /*
            |--------------------------------------------------------------------------
            | COUPON STATUS
            |--------------------------------------------------------------------------
            */
            if (!$coupon->enabled) {
                // Shoppers get the unknown-code answer, so codes cannot be probed.
                return $request->is('api/web/*')
                    ? response()->json(['status' => false, 'message' => 'Invalid coupon code'], 404)
                    : response()->json([
                        'status'  => false,
                        'message' => 'This coupon is not enabled.',
                    ], 400);
            }

            if (
                !empty($coupon->expiration) &&
                strtotime($coupon->expiration) < strtotime(app(\App\Services\StoreLocalization::class)->today(\App\Support\StoreFormat::store($coupon->store_id ?? null)))
            ) {
                return response()->json([
                    'status'  => false,
                    'message' => 'This coupon has expired.',
                ], 400);
            }

            /*
            |--------------------------------------------------------------------------
            | RESOLVE USER / SESSION
            |--------------------------------------------------------------------------
            */
            $user = $request->user('sanctum') ?? auth('sanctum')->user();

            if (!$user && $request->bearerToken()) {
                $token = \Laravel\Sanctum\PersonalAccessToken::findToken(
                    $request->bearerToken()
                );

                $user = $token?->tokenable;
            }

            $userId = $user?->id;

            // Normalized guest session (trimmed, surrounding quotes removed).
            $sessionId = $user
                ? null
                : GuestSession::fromRequest($request);

            /*
            |--------------------------------------------------------------------------
            | RESOLVE CURRENT CART / DRAFT
            |--------------------------------------------------------------------------
            */
            $draftToken = $this->cartContext->getCurrentQuoteToken(
                $storeId,
                $user,
                $sessionId
            );

            /*
            |--------------------------------------------------------------------------
            | FORMAT COUPON
            |--------------------------------------------------------------------------
            */
            $coupon = $this->formatCoupon($coupon);

            /*
            |--------------------------------------------------------------------------
            | PRODUCT IDS
            |--------------------------------------------------------------------------
            */
            $productIds = $this->normalizeIds(
                $request->input(
                    'productIds',
                    $request->input('product_id')
                )
            );

            // `cart`, else order-calculate's `products` (same line shape),
            // so the storefront can send the order-calculate payload as is.
            $cartLines = $request->input('cart') ?: $request->input('products');
            if (empty($productIds) && !empty($cartLines) && is_array($cartLines)) {
                foreach ($cartLines as $item) {
                    if (
                        isset($item['productId']) ||
                        isset($item['product_id'])
                    ) {
                        $productIds[] = (int) (
                            $item['productId']
                            ?? $item['product_id']
                        );
                    }
                }

                $productIds = array_values(
                    array_unique(
                        array_filter($productIds)
                    )
                );
            }

            /*
            |--------------------------------------------------------------------------
            | CATEGORY VALIDATION
            |--------------------------------------------------------------------------
            */
            if ($coupon->appliesToCategories) {

                if (empty($productIds)) {
                    return response()->json([
                        'status'  => false,
                        'message' => 'Product IDs are required to apply this coupon.',
                    ], 400);
                }

                $pivotCategoryIds = DB::table('category_product')
                    ->whereIn('product_id', $productIds)
                    ->pluck('category_id')
                    ->toArray();

                $productTableCategoryIds = DB::table('products')
                    ->whereIn('id', $productIds)
                    ->whereNotNull('category_id')
                    ->pluck('category_id')
                    ->toArray();

                $productCategoryIds = collect($pivotCategoryIds)
                    ->merge($productTableCategoryIds)
                    ->map(fn($id) => (int) $id)
                    ->filter()
                    ->unique()
                    ->values()
                    ->toArray();

                $allowedCategoryIds = $coupon->categoryIds ?? [];

                $matchedCategoryIds = array_values(
                    array_intersect(
                        $productCategoryIds,
                        $allowedCategoryIds
                    )
                );

                if (empty($matchedCategoryIds)) {
                    return response()->json([
                        'status'  => false,
                        'message' => 'This coupon is not applicable to the products in your cart.',
                    ], 400);
                }

                $coupon->applicableCategoryIds = $matchedCategoryIds;
            }

            /*
            |--------------------------------------------------------------------------
            | PRODUCT VALIDATION
            |--------------------------------------------------------------------------
            */
            if ($coupon->appliesToProducts) {

                if (empty($productIds)) {
                    return response()->json([
                        'status'  => false,
                        'message' => 'Product IDs are required to apply this coupon.',
                    ], 400);
                }

                $allowedProductIds = $coupon->productIds ?? [];

                $matchedProductIds = array_values(
                    array_intersect(
                        $productIds,
                        $allowedProductIds
                    )
                );

                if (empty($matchedProductIds)) {
                    return response()->json([
                        'status'  => false,
                        'message' => 'This coupon is not applicable to the products in your cart.',
                    ], 400);
                }

                $coupon->applicableProductIds = $matchedProductIds;
            }

            /*
            |--------------------------------------------------------------------------
            | ADVANCED RULES (minimum purchase, usage limits, location, shipping)
            |--------------------------------------------------------------------------
            */
            // Checked against the shopper's shipping address / method (sent
            // like order-calculate sends them, else the shipping chosen for
            // the cart), each destination of a multi-address cart included,
            // so "not available for your shipping address" comes from here.
            $rules = null;
            // A guest's uses per customer are counted by the checkout email:
            // sent with the request, else the one saved by the checkout form.
            $customerEmail = $user->email ?? null;
            if (!$user && filter_var($request->input('email'), FILTER_VALIDATE_EMAIL)) {
                $customerEmail = $request->input('email');
            } elseif (!$user) {
                $customerEmail = \App\Support\CheckoutBillingAddress::guestEmail((int) $storeId, $sessionId, $draftToken);
            }
            foreach ($this->couponDestinations($request, $storeId, $user, $sessionId, $draftToken) as $destination) {
                $result = $this->checkCouponRules($coupon, $storeId, $productIds, $request, [
                    'userId' => $userId,
                    'email'  => $customerEmail,
                    // As order-calculate reads it: "Exclude cart-level
                    // discounts" fails here too when a manual discount is sent.
                    'manualDiscount' => is_numeric($request->input('manualDiscount')) ? max(0.0, (float) $request->input('manualDiscount')) : 0.0,
                ], $destination);
                // A coupon limited by location / shipping method needs the
                // shipping address / method when it is applied: without it
                // the shopper is asked for it here (the other rules, checked
                // above, report first).
                if ($result['valid']) {
                    $missing = app(\App\Services\CouponDiscountCalculator::class)->missingDestinationMessage($coupon, $destination);
                    if ($missing !== null) {
                        $result = ['valid' => false, 'message' => $missing] + $result;
                    }
                }
                // The first destination's discount is shown; any failure wins.
                $rules ??= $result;
                if (!$result['valid']) {
                    $rules = $result;
                    break;
                }
            }

            if (!$rules['valid']) {
                return response()->json([
                    'status'  => false,
                    'message' => $rules['message'],
                ], 400);
            }

            /*
            |--------------------------------------------------------------------------
            | CALCULATED DISCOUNT (new fields; existing fields unchanged)
            |--------------------------------------------------------------------------
            |
            | The discount by the coupon's type for the cart sent (store default
            | currency, catalog prices; quantities from `cart`, else 1 each;
            | shipping from the optional `shippingCost`). For display only: the
            | charged discount is always the one order-calculate / place-order
            | returns. Null when no products were sent.
            |
            */
            $hasCart = !empty($productIds);
            $coupon->calculatedDiscount = $hasCart ? (float) $rules['discount'] : null;
            $coupon->itemDiscount       = $hasCart ? (float) $rules['itemDiscount'] : null;
            $coupon->shippingDiscount   = $hasCart ? (float) $rules['shippingDiscount'] : null;
            $coupon->freeShipping       = $coupon->discountType === 'free_shipping';

            if (!$user && !$sessionId) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Token or X-Session-ID is required',
                ], 400);
            }

            /*
            |--------------------------------------------------------------------------
            | CHECK ONLY (GET)
            |--------------------------------------------------------------------------
            |
            | The check never writes: no coupon_usages row, no draft order
            | change. Applying is POST apply-couponcode.
            |
            */
            if (!$recordUsage) {
                return response()->json([
                    'status'  => true,
                    'message' => 'Coupon is valid.',
                    'data'    => $coupon,
                ]);
            }

            /*
            |--------------------------------------------------------------------------
            | CHECK EXISTING COUPON USAGE
            |--------------------------------------------------------------------------
            |
            | Dashboard logic:
            | - For a draft, only check the current draft_token.
            | - For normal website cart, check user/email or session.
            |
            */
            if (!empty($draftToken)) {

                $existingUsage = CouponUsage::where('store_id', $storeId)
                    ->where('coupon_id', $coupon->id)
                    ->where('is_draft', 1)
                    ->where('draft_token', $draftToken)
                    ->where('is_delete', 0)
                    ->orderBy('id', 'desc')
                    ->first();
            } elseif ($user) {

                $userEmail = strtolower(
                    trim($user->email ?? '')
                );

                $existingUsageQuery = CouponUsage::where(
                    'store_id',
                    $storeId
                )
                    ->where('coupon_id', $coupon->id)
                    ->where('is_draft', 0)
                    ->where('is_delete', 0)
                    ->where(function ($q) use ($userId, $userEmail) {

                        $q->where('user_id', $userId);

                        if ($userEmail) {
                            $q->orWhereRaw(
                                'LOWER(email) = ?',
                                [$userEmail]
                            );
                        }
                    });

                $existingUsage = $existingUsageQuery
                    ->orderBy('id', 'desc')
                    ->first();
            } elseif ($sessionId) {

                $existingUsage = CouponUsage::where(
                    'store_id',
                    $storeId
                )
                    ->where('coupon_id', $coupon->id)
                    ->whereIn('session_id', GuestSession::spellings($sessionId, [$request->header('X-Session-ID')]))
                    ->where('is_draft', 0)
                    ->where('is_delete', 0)
                    ->orderBy('id', 'desc')
                    ->first();
            } else {

                return response()->json([
                    'status'  => false,
                    'message' => 'Token or X-Session-ID is required',
                ], 400);
            }

            /*
            |--------------------------------------------------------------------------
            | ALREADY USED
            |--------------------------------------------------------------------------
            |
            | Reuse is decided by the coupon's "Limit uses per customer"
            | setting (checked above). A usage row from an earlier order is
            | not reused: a new one is created for this cart.
            */
            if (
                $existingUsage &&
                (int) $existingUsage->user_used === 1
            ) {
                $existingUsage = null;
            }

            /*
            |--------------------------------------------------------------------------
            | CREATE / REUSE COUPON USAGE
            |--------------------------------------------------------------------------
            */
            if (!$existingUsage) {

                DB::transaction(function () use (
                    $storeId,
                    $userId,
                    $sessionId,
                    $user,
                    $coupon,
                    $draftToken
                ) {

                    CouponUsage::create([
                        'store_id'        => $storeId,
                        'user_id'         => $userId,
                        'session_id'      => $userId ? null : $sessionId,
                        'coupon_id'       => $coupon->id,
                        'coupon_code'     => $coupon->couponCode,
                        'discount_amount' => $coupon->discountAmount,
                        'user_used'       => 0,
                        'is_delete'       => 0,
                        'email'           => $user->email ?? null,

                        /*
                        |--------------------------------------------------------------------------
                        | Draft coupon belongs to the persistent draft context
                        |--------------------------------------------------------------------------
                        */
                        'is_draft'    => !empty($draftToken) ? 1 : 0,
                        'draft_token' => $draftToken ?: null,
                    ]);

                    /*
                    |--------------------------------------------------------------------------
                    | Sync coupon immediately to active draft order
                    |--------------------------------------------------------------------------
                    */
                    if (!empty($draftToken) && $user) {
                        $this->syncDraftCouponToOrder(
                            $storeId,
                            $user,
                            $draftToken
                        );
                    }
                });
            } else {

                /*
                |--------------------------------------------------------------------------
                | Existing draft usage
                |--------------------------------------------------------------------------
                |
                | Keep the existing usage tied to the current draft.
                | This prevents duplicate CouponUsage rows every time
                | the website calls the coupon API again.
                |
                */
                $usage = $existingUsage;
            }

            /*
            |--------------------------------------------------------------------------
            | RESPONSE
            |--------------------------------------------------------------------------
            */
            return response()->json([
                'status'  => true,
                'message' => 'Coupon is valid.',
                'data'    => $coupon,
            ]);
        } catch (\Exception $e) {

            return response()->json([
                'status'  => false,
                'message' => 'Something went wrong',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    public function showDashboardCouponCode(Request $request, $id = null)
    {
        try {
            $storeId = $this->getStoreId();

            $admin = $request->user('sanctum') ?? auth('sanctum')->user();

            if (!$admin && $request->bearerToken()) {
                $token = \Laravel\Sanctum\PersonalAccessToken::findToken($request->bearerToken());
                $admin = $token?->tokenable;
            }

            // Any dashboard user: the store owner, or staff whom the route's
            // permission middleware let through (add_order / coupon_codes),
            // whatever their role. Only a customer account (userRole 2) is
            // refused.
            if (!$admin || (int) $admin->userRole === 2) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Unauthorized. Admin token required.',
                ], 403);
            }

            $request->validate([
                'email' => 'required|email',
            ]);

            $email = strtolower(trim($request->email));

            $query = CouponCode::where('store_id', $storeId);

            if ($request->filled('couponCode')) {
                $query->where('couponCode', $request->couponCode);
            } elseif ($id) {
                $query->where('id', $id);
            } else {
                return response()->json([
                    'status'  => false,
                    'message' => 'CouponCode or ID is required',
                ], 400);
            }

            $coupon = $query->first();

            if (!$coupon) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Invalid coupon code',
                ], 404);
            }

            if (!$coupon->enabled) {
                // Shoppers get the unknown-code answer, so codes cannot be probed.
                return $request->is('api/web/*')
                    ? response()->json(['status' => false, 'message' => 'Invalid coupon code'], 404)
                    : response()->json([
                        'status'  => false,
                        'message' => 'This coupon is not enabled.',
                    ], 400);
            }

            if (!empty($coupon->expiration) && strtotime($coupon->expiration) < strtotime(app(\App\Services\StoreLocalization::class)->today(\App\Support\StoreFormat::store($coupon->store_id ?? null)))) {
                return response()->json([
                    'status'  => false,
                    'message' => 'This coupon has expired.',
                ], 400);
            }

            // Reuse is decided by the coupon's "Limit uses per customer"
            // setting (checkCouponRules below), not by any earlier usage row.

            $coupon = $this->formatCoupon($coupon);

            $productIds = $this->normalizeIds($request->input('productIds', $request->input('product_id')));

            // `cart`, else order-calculate's `products` (same line shape), so
            // the dashboard can send its order-calculate payload as is.
            $lines = $request->input('cart') ?: $request->input('products');
            if (empty($productIds) && !empty($lines) && is_array($lines)) {
                foreach ($lines as $item) {
                    if (is_array($item) && (isset($item['productId']) || isset($item['product_id']))) {
                        $productIds[] = (int) ($item['productId'] ?? $item['product_id']);
                    }
                }
                $productIds = array_values(array_unique(array_filter($productIds)));
            }

            if ($coupon->appliesToCategories) {
                if (empty($productIds)) {
                    return response()->json([
                        'status'  => false,
                        'message' => 'Product IDs are required to apply this coupon.',
                    ], 400);
                }

                $pivotCategoryIds = DB::table('category_product')
                    ->whereIn('product_id', $productIds)
                    ->pluck('category_id')
                    ->toArray();

                $productTableCategoryIds = DB::table('products')
                    ->whereIn('id', $productIds)
                    ->whereNotNull('category_id')
                    ->pluck('category_id')
                    ->toArray();

                $productCategoryIds = collect($pivotCategoryIds)
                    ->merge($productTableCategoryIds)
                    ->map(fn($id) => (int) $id)
                    ->filter()
                    ->unique()
                    ->values()
                    ->toArray();

                $allowedCategoryIds = $coupon->categoryIds ?? [];
                $matchedCategoryIds = array_values(array_intersect($productCategoryIds, $allowedCategoryIds));

                if (empty($matchedCategoryIds)) {
                    return response()->json([
                        'status'  => false,
                        'message' => 'This coupon is not applicable to the products in your cart.',
                    ], 400);
                }

                $coupon->applicableCategoryIds = $matchedCategoryIds;
            }

            if ($coupon->appliesToProducts) {
                if (empty($productIds)) {
                    return response()->json([
                        'status'  => false,
                        'message' => 'Product IDs are required to apply this coupon.',
                    ], 400);
                }

                $allowedProductIds = $coupon->productIds ?? [];
                $matchedProductIds = array_values(array_intersect($productIds, $allowedProductIds));

                if (empty($matchedProductIds)) {
                    return response()->json([
                        'status'  => false,
                        'message' => 'This coupon is not applicable to the products in your cart.',
                    ], 400);
                }

                $coupon->applicableProductIds = $matchedProductIds;
            }

            // As the storefront apply: checked against the order's shipping
            // address / method (countryCode / state / postalCode /
            // shippingMethodId, or order-calculate's destination + methodId /
            // method_id, or every destinations[] row), so the errors
            // order-calculate would give come from here. A coupon limited by
            // location / shipping, or a free / discounted shipping coupon,
            // needs them: without them the BigCommerce "Estimate Shipping &
            // Tax" message is returned. The dashboard has no cart, so no
            // saved cart shipping is read (no user / session given).
            $calculator = app(\App\Services\CouponDiscountCalculator::class);
            $rules = null;
            foreach ($this->couponDestinations($request, $storeId, null, null, null) as $destination) {
                $result = $this->checkCouponRules($coupon, $storeId, $productIds, $request, [
                    'email'          => $email,
                    'manualDiscount' => is_numeric($request->input('manualDiscount')) ? max(0.0, (float) $request->input('manualDiscount')) : 0.0,
                ], $destination);
                if ($result['valid']) {
                    $missing = $calculator->missingDestinationMessage($coupon, $destination);
                    if ($missing !== null) {
                        $result = ['valid' => false, 'message' => $missing] + $result;
                    }
                }
                $rules ??= $result;
                if (!$result['valid']) {
                    $rules = $result;
                    break;
                }
            }

            if (!$rules['valid']) {
                return response()->json([
                    'status'  => false,
                    'message' => $rules['message'],
                ], 400);
            }

            // An unused usage row for this customer is reused (applying the
            // coupon again does not create duplicates); a row already tied to
            // another draft's quote stays with that draft.
            $usage = CouponUsage::where('store_id', $storeId)
                ->where('coupon_id', $coupon->id)
                ->whereRaw('LOWER(email) = ?', [$email])
                ->where('user_used', 0)
                ->where('is_delete', 0)
                ->whereNull('draft_token')
                ->orderBy('id', 'desc')
                ->first()
                ?? CouponUsage::create([
                    'store_id'        => $storeId,
                    'user_id'         => null,
                    'session_id'      => null,
                    'coupon_id'       => $coupon->id,
                    'coupon_code'     => $coupon->couponCode,
                    'discount_amount' => $coupon->discountAmount,
                    'user_used'       => 0,
                    'email'           => $email,
                    'is_draft'        => 1,
                ]);

            $coupon->couponUsageId    = $usage->id;
            $coupon->couponUsageEmail = $usage->email;

            return response()->json([
                'status'  => true,
                'message' => 'Coupon is valid.',
                'data'    => $coupon,
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Validation failed',
                'errors'  => $e->errors(),
            ], 422);
        } catch (\Exception $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Something went wrong',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }
    // public function getMyCouponUsage(Request $request)
    // {
    //     try {
    //         $storeId = $this->getStoreId();

    //         $user = $request->user('sanctum') ?? auth('sanctum')->user();

    //         if (!$user && $request->bearerToken()) {
    //             $token = \Laravel\Sanctum\PersonalAccessToken::findToken($request->bearerToken());
    //             $user  = $token?->tokenable;
    //         }

    //         $userId     = $user?->id;
    //         $sessionId  = $request->header('X-Session-ID');
    //         $draftToken = $request->query('draft_token')
    //             ?: $request->input('draft_token')
    //             ?: $request->header('X-Draft-Token');

    //         $query = CouponUsage::where('store_id', $storeId)
    //             ->where('is_delete', 0)
    //             ->where('user_used', 0);

    //         if (!empty($draftToken)) {
    //             $byToken = (clone $query)
    //                 ->where('is_draft', 1)
    //                 ->where('draft_token', $draftToken)
    //                 ->orderBy('id', 'desc')
    //                 ->first();

    //             if ($byToken) {
    //                 return response()->json([
    //                     'status'  => true,
    //                     'message' => 'Coupon usages fetched successfully',
    //                     'data'    => $byToken,
    //                 ]);
    //             }
    //             // token match nahi → ignore, neeche website flow
    //         }

    //         if ($userId) {
    //             $userEmail = strtolower(trim($user->email ?? ''));

    //             $query->where(function ($q) use ($userId, $userEmail) {
    //                 $q->where('user_id', $userId);

    //                 if ($userEmail) {
    //                     $q->orWhereRaw('LOWER(email) = ?', [$userEmail]);
    //                 }
    //             });
    //         } elseif ($sessionId) {
    //             $query->where('session_id', $sessionId);
    //         } else {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Token or X-Session-ID is required',
    //             ], 400);
    //         }

    //         $usage = $query
    //             ->where('is_draft', 0)
    //             ->orderBy('id', 'desc')
    //             ->first();

    //         return response()->json([
    //             'status'  => true,
    //             'message' => 'Coupon usages fetched successfully',
    //             'data'    => $usage,
    //         ]);
    //     } catch (\Exception $e) {
    //         return response()->json([
    //             'status'  => false,
    //             'message' => 'Something went wrong',
    //         ], 500);
    //     }
    // }

    // public function getMyCouponUsage(Request $request)
    // {
    //     try {
    //         $storeId = $this->getStoreId();

    //         $user = $request->user('sanctum') ?? auth('sanctum')->user();

    //         if (!$user && $request->bearerToken()) {
    //             $token = \Laravel\Sanctum\PersonalAccessToken::findToken(
    //                 $request->bearerToken()
    //             );

    //             $user = $token?->tokenable;
    //         }

    //         $sessionId = $user
    //             ? null
    //             : $request->header('X-Session-ID');

    //         $query = CouponUsage::where('store_id', $storeId)
    //             ->where('is_delete', 0)
    //             ->where('user_used', 0);

    //         /*
    //         * Resolve the current draft from the backend context.
    //         * Do not take draft_token from the frontend.
    //         */
    //         $draftToken = $this->cartContext->getCurrentQuoteToken(
    //             $storeId,
    //             $user,
    //             $sessionId
    //         );

    //         /*
    //         * If a draft is currently active, fetch its coupon usage.
    //         */
    //         if (!empty($draftToken)) {
    //             $byToken = (clone $query)
    //                 ->where('is_draft', 1)
    //                 ->where('draft_token', $draftToken)
    //                 ->orderBy('id', 'desc')
    //                 ->first();

    //             if ($byToken) {
    //                 return response()->json([
    //                     'status'  => true,
    //                     'message' => 'Coupon usages fetched successfully',
    //                     'data'    => $byToken,
    //                 ]);
    //             }

    //             // No matching draft coupon usage.
    //             // Continue with the normal cart flow below.
    //         }

    //         /*
    //         * Normal logged-in user flow.
    //         */
    //         if ($user) {
    //             $userId = $user->id;
    //             $userEmail = strtolower(trim($user->email ?? ''));

    //             $query->where(function ($q) use ($userId, $userEmail) {
    //                 $q->where('user_id', $userId);

    //                 if ($userEmail) {
    //                     $q->orWhereRaw('LOWER(email) = ?', [$userEmail]);
    //                 }
    //             });
    //         }

    //         /*
    //         * Normal guest flow.
    //         */
    //         elseif ($sessionId) {
    //             $query->where('session_id', $sessionId);
    //         }

    //         /*
    //         * Neither authenticated user nor guest session.
    //         */
    //         else {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Token or X-Session-ID is required',
    //             ], 400);
    //         }

    //         $usage = $query
    //             ->where('is_draft', 0)
    //             ->orderBy('id', 'desc')
    //             ->first();

    //         return response()->json([
    //             'status'  => true,
    //             'message' => 'Coupon usages fetched successfully',
    //             'data'    => $usage,
    //         ]);

    //     } catch (\Exception $e) {
    //         return response()->json([
    //             'status'  => false,
    //             'message' => 'Something went wrong',
    //         ], 500);
    //     }
    // }

    // public function getMyCouponUsage(Request $request)
    // {
    //     try {
    //         $storeId = $this->getStoreId();

    //         \Log::info('=== getMyCouponUsage START ===');

    //         /*
    //         * ============================================================
    //         * STORE
    //         * ============================================================
    //         */
    //         \Log::info('getMyCouponUsage storeId', [
    //             'store_id' => $storeId,
    //         ]);

    //         /*
    //         * ============================================================
    //         * RESOLVE USER
    //         * ============================================================
    //         */
    //         $user = $request->user('sanctum') ?? auth('sanctum')->user();

    //         \Log::info('getMyCouponUsage authenticated user', [
    //             'user_exists' => (bool) $user,
    //             'user_id'     => $user?->id,
    //             'user_email'  => $user?->email,
    //         ]);

    //         if (!$user && $request->bearerToken()) {

    //             \Log::info('getMyCouponUsage bearer token found');

    //             $token = \Laravel\Sanctum\PersonalAccessToken::findToken(
    //                 $request->bearerToken()
    //             );

    //             $user = $token?->tokenable;

    //             \Log::info('getMyCouponUsage bearer token resolved user', [
    //                 'user_exists' => (bool) $user,
    //                 'user_id'     => $user?->id,
    //                 'user_email'  => $user?->email,
    //             ]);
    //         }

    //         $sessionId = $user
    //             ? null
    //             : $request->header('X-Session-ID');

    //         \Log::info('getMyCouponUsage identity', [
    //             'user_id'    => $user?->id,
    //             'session_id' => $sessionId,
    //         ]);

    //         /*
    //         * ============================================================
    //         * GET CURRENT QUOTE TOKEN
    //         * ============================================================
    //         */
    //         $draftToken = $this->cartContext->getCurrentQuoteToken(
    //             $storeId,
    //             $user,
    //             $sessionId
    //         );

    //         \Log::info('getMyCouponUsage current cart context', [
    //             'draft_token_exists' => !empty($draftToken),
    //             'draft_token_length' => $draftToken ? strlen($draftToken) : 0,
    //             'draft_token_prefix' => $draftToken
    //                 ? substr($draftToken, 0, 30)
    //                 : null,
    //         ]);

    //         /*
    //         * ============================================================
    //         * MANUAL DISCOUNT
    //         * ============================================================
    //         */
    //         $manualDiscount = 0;
    //         $orderId = null;
    //         $payload = null;

    //         if (!empty($draftToken)) {

    //             \Log::info('getMyCouponUsage draft token exists');

    //             try {

    //                 /*
    //                 * Decode current draft token.
    //                 */
    //                 $payload = $this->draftQuote->decode($draftToken);

    //                 \Log::info('getMyCouponUsage decoded quote payload', [
    //                     'payload' => $payload,
    //                 ]);

    //                 $tokenStoreId = (int) ($payload['store_id'] ?? 0);
    //                 $orderId      = (int) ($payload['order_id'] ?? 0);
    //                 $tokenUserId  = (int) ($payload['user_id'] ?? 0);

    //                 \Log::info('getMyCouponUsage decoded identifiers', [
    //                     'token_store_id' => $tokenStoreId,
    //                     'token_order_id' => $orderId,
    //                     'token_user_id'  => $tokenUserId,
    //                     'current_store_id' => (int) $storeId,
    //                     'current_user_id'  => $user?->id,
    //                 ]);

    //                 /*
    //                 * Check token ownership.
    //                 */
    //                 $storeMatches = $tokenStoreId === (int) $storeId;
    //                 $orderExists  = $orderId > 0;
    //                 $userMatches  = !$user || $tokenUserId === (int) $user->id;

    //                 \Log::info('getMyCouponUsage token validation', [
    //                     'store_matches' => $storeMatches,
    //                     'order_exists'  => $orderExists,
    //                     'user_matches'  => $userMatches,
    //                 ]);

    //                 if (
    //                     $storeMatches &&
    //                     $orderExists &&
    //                     $userMatches
    //                 ) {

    //                     \Log::info('getMyCouponUsage loading draft order', [
    //                         'order_id' => $orderId,
    //                     ]);

    //                     $order = \App\Models\Order::query()
    //                         ->where('id', $orderId)
    //                         ->where('store_id', $storeId)
    //                         ->where('user_id', $user->id)
    //                         ->where('is_draft', 1)
    //                         ->first();

    //                     \Log::info('getMyCouponUsage order lookup result', [
    //                         'order_found' => (bool) $order,
    //                         'order_id'    => $order?->id,
    //                         'order_store_id' => $order?->store_id,
    //                         'order_user_id' => $order?->user_id,
    //                         'order_is_draft' => $order?->is_draft,
    //                     ]);

    //                     if ($order) {

    //                         \Log::info('getMyCouponUsage order manual discount inspection', [
    //                             'manual_discount_property' => $order->manual_discount ?? null,
    //                             'manualDiscount_property'  => $order->manualDiscount ?? null,
    //                             'attributes'               => $order->getAttributes(),
    //                         ]);

    //                         $manualDiscount = round(
    //                             (float) ($order->manual_discount ?? 0),
    //                             2
    //                         );

    //                         \Log::info('getMyCouponUsage manual discount resolved', [
    //                             'manual_discount' => $manualDiscount,
    //                         ]);
    //                     } else {

    //                         \Log::warning(
    //                             'getMyCouponUsage draft order NOT FOUND',
    //                             [
    //                                 'order_id' => $orderId,
    //                                 'store_id' => $storeId,
    //                                 'user_id'  => $user?->id,
    //                             ]
    //                         );
    //                     }

    //                 } else {

    //                     \Log::warning(
    //                         'getMyCouponUsage token validation FAILED',
    //                         [
    //                             'store_matches' => $storeMatches,
    //                             'order_exists'  => $orderExists,
    //                             'user_matches'  => $userMatches,
    //                             'token_store_id' => $tokenStoreId,
    //                             'token_user_id'  => $tokenUserId,
    //                             'current_store_id' => (int) $storeId,
    //                             'current_user_id' => $user?->id,
    //                             'order_id' => $orderId,
    //                         ]
    //                     );
    //                 }

    //             } catch (\Throwable $e) {

    //                 \Log::error(
    //                     'getMyCouponUsage quote token decode FAILED',
    //                     [
    //                         'message' => $e->getMessage(),
    //                         'file'    => $e->getFile(),
    //                         'line'    => $e->getLine(),
    //                         'trace'   => $e->getTraceAsString(),
    //                     ]
    //                 );

    //                 $manualDiscount = 0;
    //             }

    //         } else {

    //             \Log::warning(
    //                 'getMyCouponUsage NO ACTIVE DRAFT TOKEN'
    //             );
    //         }

    //         /*
    //         * ============================================================
    //         * COUPON QUERY
    //         * ============================================================
    //         */
    //         $query = CouponUsage::where('store_id', $storeId)
    //             ->where('is_delete', 0)
    //             ->where('user_used', 0);

    //         \Log::info('getMyCouponUsage coupon base query', [
    //             'store_id' => $storeId,
    //             'draft_token_exists' => !empty($draftToken),
    //             'draft_token_prefix' => $draftToken
    //                 ? substr($draftToken, 0, 30)
    //                 : null,
    //         ]);

    //         /*
    //         * ============================================================
    //         * ACTIVE DRAFT
    //         * ============================================================
    //         */
    //         if (!empty($draftToken)) {

    //             $usage = (clone $query)
    //                 ->where('is_draft', 1)
    //                 ->where('draft_token', $draftToken)
    //                 ->orderBy('id', 'desc')
    //                 ->first();

    //             \Log::info('getMyCouponUsage draft coupon lookup', [
    //                 'usage_found' => (bool) $usage,
    //                 'usage_id'    => $usage?->id,
    //                 'coupon_code' => $usage?->coupon_code,
    //                 'discount_amount' => $usage?->discount_amount,
    //                 'usage_is_draft' => $usage?->is_draft,
    //                 'usage_draft_token_prefix' => $usage?->draft_token
    //                     ? substr($usage->draft_token, 0, 30)
    //                     : null,
    //             ]);

    //             \Log::info('getMyCouponUsage FINAL RESULT', [
    //                 'manual_discount' => $manualDiscount,
    //                 'order_id'        => $orderId,
    //                 'coupon_usage_id' => $usage?->id,
    //             ]);

    //             return response()->json([
    //                 'status'         => true,
    //                 'message'        => 'Coupon usages fetched successfully',
    //                 'data'           => $usage,
    //                 'manualDiscount' => $manualDiscount,
    //             ]);
    //         }

    //         /*
    //         * ============================================================
    //         * NORMAL CART
    //         * ============================================================
    //         */
    //         if ($user) {

    //             $userId = $user->id;
    //             $userEmail = strtolower(trim($user->email ?? ''));

    //             \Log::info('getMyCouponUsage normal user coupon lookup', [
    //                 'user_id' => $userId,
    //                 'email'   => $userEmail,
    //             ]);

    //             $query->where(function ($q) use ($userId, $userEmail) {

    //                 $q->where('user_id', $userId);

    //                 if ($userEmail) {
    //                     $q->orWhereRaw(
    //                         'LOWER(email) = ?',
    //                         [$userEmail]
    //                     );
    //                 }
    //             });

    //         } elseif ($sessionId) {

    //             \Log::info('getMyCouponUsage guest coupon lookup', [
    //                 'session_id' => $sessionId,
    //             ]);

    //             $query->where('session_id', $sessionId);

    //         } else {

    //             \Log::warning(
    //                 'getMyCouponUsage no user or session'
    //             );

    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Token or X-Session-ID is required',
    //             ], 400);
    //         }

    //         $usage = $query
    //             ->where('is_draft', 0)
    //             ->orderBy('id', 'desc')
    //             ->first();

    //         \Log::info('getMyCouponUsage normal coupon result', [
    //             'usage_found' => (bool) $usage,
    //             'usage_id'    => $usage?->id,
    //             'coupon_code' => $usage?->coupon_code,
    //             'discount_amount' => $usage?->discount_amount,
    //             'manual_discount' => $manualDiscount,
    //         ]);

    //         \Log::info('=== getMyCouponUsage END ===');

    //         return response()->json([
    //             'status'         => true,
    //             'message'        => 'Coupon usages fetched successfully',
    //             'data'           => $usage,
    //             'manualDiscount' => $manualDiscount,
    //         ]);

    //     } catch (\Throwable $e) {

    //         \Log::error('getMyCouponUsage FATAL ERROR', [
    //             'message' => $e->getMessage(),
    //             'file'    => $e->getFile(),
    //             'line'    => $e->getLine(),
    //             'trace'   => $e->getTraceAsString(),
    //         ]);

    //         return response()->json([
    //             'status'  => false,
    //             'message' => 'Something went wrong',
    //         ], 500);
    //     }
    // }

    public function getMyCouponUsage(Request $request)
    {
        try {
            $storeId = $this->getStoreId();

            /*
            |--------------------------------------------------------------------------
            | RESOLVE USER
            |--------------------------------------------------------------------------
            */
            $user = $request->user('sanctum') ?? auth('sanctum')->user();

            if (!$user && $request->bearerToken()) {
                $token = \Laravel\Sanctum\PersonalAccessToken::findToken(
                    $request->bearerToken()
                );

                $user = $token?->tokenable;
            }

            $sessionId = $user
                ? null
                : GuestSession::fromRequest($request);

            /*
            |--------------------------------------------------------------------------
            | GET CURRENT QUOTE TOKEN
            |--------------------------------------------------------------------------
            */
            $draftToken = $this->cartContext->getCurrentQuoteToken(
                $storeId,
                $user,
                $sessionId
            );

            /*
            |--------------------------------------------------------------------------
            | MANUAL DISCOUNT
            |--------------------------------------------------------------------------
            */
            $manualDiscount = 0;
            $orderId = null;

            if (!empty($draftToken)) {

                try {

                    $payload = $this->draftQuote->decode($draftToken);

                    $tokenStoreId = (int) ($payload['store_id'] ?? 0);
                    $orderId      = (int) ($payload['order_id'] ?? 0);
                    $tokenUserId  = (int) ($payload['user_id'] ?? 0);

                    /*
                    |--------------------------------------------------------------------------
                    | Validate token ownership
                    |--------------------------------------------------------------------------
                    */
                    $storeMatches = $tokenStoreId === (int) $storeId;
                    $orderExists  = $orderId > 0;
                    $userMatches  = !$user || $tokenUserId === (int) $user->id;

                    if (
                        $storeMatches &&
                        $orderExists &&
                        $userMatches &&
                        $user
                    ) {

                        $order = \App\Models\Order::query()
                            ->where('id', $orderId)
                            ->where('store_id', $storeId)
                            ->where('user_id', $user->id)
                            ->where('is_draft', 1)
                            ->first();

                        if ($order) {

                            /*
                            |--------------------------------------------------------------------------
                            | IMPORTANT:
                            | Keep reading manual_discount exactly like the
                            | working version.
                            |--------------------------------------------------------------------------
                            */
                            $manualDiscount = round(
                                (float) ($order->manual_discount ?? 0),
                                2
                            );
                        }
                    }
                } catch (\Throwable $e) {

                    $manualDiscount = 0;
                }
            }

            /*
            |--------------------------------------------------------------------------
            | COUPON QUERY
            |--------------------------------------------------------------------------
            */
            $query = CouponUsage::where('store_id', $storeId)
                ->where('is_delete', 0)
                ->where('user_used', 0);

            /*
            |--------------------------------------------------------------------------
            | ACTIVE DRAFT
            |--------------------------------------------------------------------------
            */
            if (!empty($draftToken)) {

                $usage = (clone $query)
                    ->where('is_draft', 1)
                    ->where('draft_token', $draftToken)
                    ->orderBy('id', 'desc')
                    ->first();

                return response()->json([
                    'status'         => true,
                    'message'        => 'Coupon usages fetched successfully',
                    'data'           => $usage,
                    'manualDiscount' => $manualDiscount,
                ]);
            }

            /*
            |--------------------------------------------------------------------------
            | NORMAL CART
            |--------------------------------------------------------------------------
            */
            if ($user) {

                $userId = $user->id;
                $userEmail = strtolower(trim($user->email ?? ''));

                $query->where(function ($q) use ($userId, $userEmail) {

                    $q->where('user_id', $userId);

                    if ($userEmail) {
                        $q->orWhereRaw(
                            'LOWER(email) = ?',
                            [$userEmail]
                        );
                    }
                });
            } elseif ($sessionId) {

                $query->whereIn('session_id', GuestSession::spellings($sessionId, [$request->header('X-Session-ID')]));
            } else {

                return response()->json([
                    'status'  => false,
                    'message' => 'Token or X-Session-ID is required',
                ], 400);
            }

            $usage = $query
                ->where('is_draft', 0)
                ->orderBy('id', 'desc')
                ->first();

            return response()->json([
                'status'         => true,
                'message'        => 'Coupon usages fetched successfully',
                'data'           => $usage,
                'manualDiscount' => $manualDiscount,
            ]);
        } catch (\Throwable $e) {

            return response()->json([
                'status'  => false,
                'message' => 'Something went wrong',
            ], 500);
        }
    }

    // public function deleteMyCouponUsage(Request $request, $id = null)
    // {
    //     try {
    //         $storeId = $this->getStoreId();

    //         $user = $request->user('sanctum') ?? auth('sanctum')->user();

    //         if (!$user && $request->bearerToken()) {
    //             $token = \Laravel\Sanctum\PersonalAccessToken::findToken($request->bearerToken());
    //             $user  = $token?->tokenable;
    //         }

    //         $userId    = $user?->id;
    //         $sessionId = $request->header('X-Session-ID');

    //         $query = CouponUsage::where('store_id', $storeId)
    //             ->where('is_delete', 0)
    //             ->where('user_used', 0);

    //         if ($userId) {
    //             $userEmail = strtolower(trim($user->email ?? ''));

    //             $query->where(function ($q) use ($userId, $userEmail) {
    //                 $q->where('user_id', $userId);

    //                 if ($userEmail) {
    //                     $q->orWhereRaw('LOWER(email) = ?', [$userEmail]);
    //                 }
    //             });
    //         } elseif ($sessionId) {
    //             $query->where('session_id', $sessionId);
    //         } else {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Token or X-Session-ID is required',
    //             ], 400);
    //         }

    //         if ($id) {
    //             $query->where('id', $id);
    //         }

    //         if ($request->filled('coupon_id')) {
    //             $query->where('coupon_id', $request->coupon_id);
    //         }

    //         $usages = $query->get();

    //         if ($usages->isEmpty()) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Record not found',
    //             ], 404);
    //         }

    //         $updatedIds = $usages->pluck('id')->values();

    //         $query->update([
    //             'is_delete' => 1,
    //             'is_draft'  => 0,
    //         ]);

    //         return response()->json([
    //             'status'     => true,
    //             'message'    => 'Coupon usage deleted successfully',
    //             'deletedIds' => $updatedIds,
    //         ]);
    //     } catch (\Exception $e) {
    //         return response()->json([
    //             'status'  => false,
    //             'message' => 'Something went wrong',
    //         ], 500);
    //     }
    // }

    public function deleteMyCouponUsage(Request $request, $id = null)
    {
        try {
            $storeId = $this->getStoreId();

            /*
            |--------------------------------------------------------------------------
            | Resolve user
            |--------------------------------------------------------------------------
            */
            $user = $request->user('sanctum') ?? auth('sanctum')->user();

            if (!$user && $request->bearerToken()) {
                $token = \Laravel\Sanctum\PersonalAccessToken::findToken(
                    $request->bearerToken()
                );

                $user = $token?->tokenable;
            }

            $sessionId = $user
                ? null
                : GuestSession::fromRequest($request);

            /*
            |--------------------------------------------------------------------------
            | Get current draft context
            |--------------------------------------------------------------------------
            */
            $draftToken = $this->cartContext->getCurrentQuoteToken(
                $storeId,
                $user,
                $sessionId
            );

            /*
            |--------------------------------------------------------------------------
            | Base query
            |--------------------------------------------------------------------------
            */
            $query = CouponUsage::where('store_id', $storeId)
                ->where('is_delete', 0)
                ->where('user_used', 0);

            /*
            |--------------------------------------------------------------------------
            | ACTIVE DRAFT
            |--------------------------------------------------------------------------
            */
            if (!empty($draftToken)) {

                $query
                    ->where('is_draft', 1)
                    ->where('draft_token', $draftToken);
            } elseif ($user) {

                $userId = $user->id;
                $userEmail = strtolower(trim($user->email ?? ''));

                $query->where(function ($q) use ($userId, $userEmail) {

                    $q->where('user_id', $userId);

                    if ($userEmail) {
                        $q->orWhereRaw(
                            'LOWER(email) = ?',
                            [$userEmail]
                        );
                    }
                });

                $query->where('is_draft', 0);
            } elseif ($sessionId) {

                $query
                    ->whereIn('session_id', GuestSession::spellings($sessionId, [$request->header('X-Session-ID')]))
                    ->where('is_draft', 0);
            } else {

                return response()->json([
                    'status'  => false,
                    'message' => 'Token or X-Session-ID is required',
                ], 400);
            }

            /*
            |--------------------------------------------------------------------------
            | Specific usage ID
            |--------------------------------------------------------------------------
            */
            if ($id) {
                $query->where('id', $id);
            }

            /*
            |--------------------------------------------------------------------------
            | Specific coupon ID
            |--------------------------------------------------------------------------
            */
            if ($request->filled('coupon_id')) {
                $query->where('coupon_id', $request->coupon_id);
            }

            $usages = $query->get();

            if ($usages->isEmpty()) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Record not found',
                ], 404);
            }

            $updatedIds = $usages->pluck('id')->values();

            /*
            |--------------------------------------------------------------------------
            | Soft delete
            |--------------------------------------------------------------------------
            */
            CouponUsage::whereIn('id', $updatedIds)
                ->update([
                    'is_delete' => 1,
                ]);

            /*
            |--------------------------------------------------------------------------
            | Sync active draft
            |--------------------------------------------------------------------------
            */
            if (!empty($draftToken) && $user) {

                $this->syncDraftCouponToOrder(
                    $storeId,
                    $user,
                    $draftToken
                );
            }

            return response()->json([
                'status'     => true,
                'message'    => 'Coupon usage deleted successfully',
                'deletedIds' => $updatedIds,
            ]);
        } catch (\Throwable $e) {

            return response()->json([
                'status'  => false,
                'message' => 'Something went wrong',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    public function deleteCouponUsageByEmail(Request $request, $id = null)
    {
        try {
            $storeId = $this->getStoreId();

            $request->validate([
                // 'email' => 'required|email',
                'id'    => $id ? 'nullable' : 'required|integer',
            ]);

            // $email    = strtolower(trim($request->email));
            $recordId = $id ?: $request->id;

            $usage = CouponUsage::where('store_id', $storeId)
                ->where('id', $recordId)
                ->first();
            //->whereRaw('LOWER(email) = ?', [$email])

            if (!$usage) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Record not found',
                ], 404);
            }

            $deletedId = $usage->id;
            $usage->delete();

            return response()->json([
                'status'     => true,
                'message'    => 'Coupon usage deleted successfully',
                'deletedIds' => [$deletedId],
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Validation failed',
                'errors'  => $e->errors(),
            ], 422);
        } catch (\Exception $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Something went wrong',
            ], 500);
        }
    }

    // public function updateMyCouponDraft(Request $request)
    // {
    //     try {
    //         $storeId = $this->getStoreId();

    //         $request->validate([
    //             'email'       => 'nullable|email',
    //             'draft_token' => 'nullable|string',
    //         ]);

    //         $email = strtolower(trim($request->email));

    //         $usage = CouponUsage::where('store_id', $storeId)
    //             ->whereRaw('LOWER(email) = ?', [$email])
    //             ->orderBy('id', 'desc')
    //             ->first();

    //         if (!$usage) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Record not found',
    //             ], 404);
    //         }

    //         $usage->draft_token = $request->draft_token;
    //         $usage->save();

    //         return response()->json([
    //             'status'  => true,
    //             'message' => 'Draft token updated successfully',
    //             'data'    => $usage,
    //         ]);
    //     } catch (\Illuminate\Validation\ValidationException $e) {
    //         return response()->json([
    //             'status'  => false,
    //             'message' => 'Validation failed',
    //             'errors'  => $e->errors(),
    //         ], 422);
    //     } catch (\Exception $e) {
    //         return response()->json([
    //             'status'  => false,
    //             'message' => 'Something went wrong',
    //         ], 500);
    //     }
    // }

    public function updateMyCouponDraft(Request $request)
    {
        try {
            $storeId = $this->getStoreId();

            $request->validate([
                'email' => 'nullable|email',
            ]);

            $email = $request->filled('email')
                ? strtolower(trim($request->email))
                : null;

            $user = $request->user('sanctum') ?? auth('sanctum')->user();

            if (!$user && $request->bearerToken()) {
                $token = \Laravel\Sanctum\PersonalAccessToken::findToken(
                    $request->bearerToken()
                );

                $user = $token?->tokenable;
            }

            $sessionId = $user
                ? null
                : $request->header('X-Session-ID');

            /*
            * Resolve the currently active persistent draft cart.
            *
            * user_cart_contexts.quote_token
            * is the same value stored in
            * coupon_usages.draft_token.
            */
            $draftToken = $this->cartContext->getCurrentQuoteToken(
                $storeId,
                $user,
                $sessionId
            );

            if (empty($draftToken)) {
                return response()->json([
                    'status'  => false,
                    'message' => 'No active draft cart found.',
                ], 404);
            }

            /*
            * Find the coupon usage belonging to the
            * currently active draft cart.
            */
            $usage = CouponUsage::where('store_id', $storeId)
                ->where('is_draft', 1)
                ->where('is_delete', 0)
                ->where('user_used', 0)
                ->where('draft_token', $draftToken)
                ->orderBy('id', 'desc')
                ->first();

            if (!$usage) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Coupon usage not found.',
                ], 404);
            }

            /*
            * Update email only when supplied.
            */
            if ($email !== null) {
                $usage->email = $email;
            }

            /*
            * Keep draft_token synchronized with the
            * current persistent cart context.
            */
            $usage->draft_token = $draftToken;

            /*
            * Keep ownership information synchronized.
            */
            $usage->user_id = $user?->id;
            $usage->session_id = $sessionId;

            $usage->save();

            return response()->json([
                'status'  => true,
                'message' => 'Coupon usage updated successfully',
                'data'    => $usage,
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Validation failed',
                'errors'  => $e->errors(),
            ], 422);
        } catch (\Exception $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Something went wrong',
            ], 500);
        }
    }
    public function update(Request $request, $id)
    {
        try {
            $storeId = $this->getStoreId();

            if ($request->input('expiration') === '') {
                $request->merge(['expiration' => null]);
            }

            $coupon = CouponCode::where('id', $id)
                ->where('store_id', $storeId)
                ->first();

            if (!$coupon) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Record not found',
                ], 404);
            }

            $validated = $request->validate([
                'couponCode' => [
                    'sometimes',
                    'required',
                    'string',
                    'max:255',
                    Rule::unique('coupon_code', 'couponCode')
                        ->where(fn($q) => $q->where('store_id', $storeId))
                        ->ignore($coupon->id),
                ],
                'couponName' => [
                    'sometimes',
                    'required',
                    'string',
                    'max:255',
                    Rule::unique('coupon_code', 'couponName')
                        ->where(fn($q) => $q->where('store_id', $storeId))
                        ->ignore($coupon->id),
                ],
                'discountType' => [
                    'sometimes',
                    'required',
                    'string',
                    Rule::in([
                        'per_total_discount',
                        'per_item_discount',
                        'percentage_discount',
                        'shipping_discount',
                        'free_shipping',
                    ]),
                ],
                'discountAmount' => [
                    'sometimes',
                    'nullable',
                    'numeric',
                    'min:0',
                    function ($attribute, $value, $fail) use ($request, $coupon) {
                        $type = $request->input('discountType', $coupon->discountType);
                        if ($type === 'percentage_discount' && $value !== null && (float) $value > 100) {
                            $fail('Percentage discount cannot be greater than 100.');
                        }
                    },
                ],
                // Required for every coupon type (0 = no minimum); not sent
                // keeps the stored value, an empty value is refused.
                'minimumPurchase'       => 'sometimes|required|numeric|min:0',
                'expiration'            => 'sometimes|nullable|date',
                'enabled'               => 'sometimes|boolean',
                'excludeCartDiscounts'  => 'sometimes|boolean',
                'limitTotalUses'        => 'sometimes|boolean',
                'limitUsesPerCustomer'  => 'sometimes|boolean',
                'appliesToCategories'   => 'sometimes|boolean',
                'appliesToProducts'     => 'sometimes|boolean',
                'limitByLocation'       => 'sometimes|boolean',
                'limitByShipping'       => 'sometimes|boolean',
                'categoryIds'           => 'sometimes|nullable',
                'productIds'            => 'sometimes|nullable',
            ] + $this->advancedSettingsRules($storeId, true), [
                'couponCode.unique' => 'This coupon code already exists.',
                'couponName.unique' => 'This coupon name already exists.',
                'minimumPurchase.required' => 'Minimum purchase is required. Enter 0 for no minimum.',
                'minimumPurchase.numeric'  => 'Minimum purchase must be a number.',
                'minimumPurchase.min'      => 'Minimum purchase cannot be negative.',
                'allowedLocations.*.states.*.regex'   => 'Use state codes such as CA or ON, not full state names.',
                'allowedLocations.*.zipCodes.*.regex' => 'ZIP/postal codes may only contain letters, numbers, spaces, -, * and ?.',
            ]);

            $data = [];

            foreach (
                [
                    'couponCode',
                    'couponName',
                    'discountType',
                    'minimumPurchase',
                    'expiration',
                ] as $field
            ) {
                if ($request->exists($field)) {
                    $data[$field] = $validated[$field] ?? null;
                }
            }

            if ($request->exists('discountAmount')) {
                $data['discountAmount'] = (string) ($validated['discountAmount'] ?? 0);
            }

            foreach (
                [
                    'enabled',
                    'excludeCartDiscounts',
                    'limitTotalUses',
                    'limitUsesPerCustomer',
                    'appliesToCategories',
                    'appliesToProducts',
                    'limitByLocation',
                    'limitByShipping',
                ] as $field
            ) {
                if ($request->exists($field)) {
                    $data[$field] = $request->boolean($field);
                }
            }

            $appliesToCategories = $data['appliesToCategories'] ?? (bool) $coupon->appliesToCategories;
            $appliesToProducts   = $data['appliesToProducts'] ?? (bool) $coupon->appliesToProducts;

            if ($appliesToCategories && $appliesToProducts) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Coupon can apply to categories or products, not both.',
                ], 422);
            }

            if ($request->exists('categoryIds')) {
                $categoryIds = $this->normalizeIds($request->input('categoryIds'));
                $data['categoryIds'] = $appliesToCategories ? json_encode($categoryIds) : null;
            }

            if ($request->exists('productIds')) {
                $productIds = $this->normalizeIds($request->input('productIds'));
                $data['productIds'] = $appliesToProducts ? json_encode($productIds) : null;
            }

            if ($request->exists('appliesToCategories') && !$appliesToCategories) {
                $data['categoryIds'] = null;
            }

            if ($request->exists('appliesToProducts') && !$appliesToProducts) {
                $data['productIds'] = null;
            }

            $discountType = $data['discountType'] ?? $coupon->discountType;
            if ($discountType === 'free_shipping') {
                $data['discountAmount'] = '0';
            }

            if ($appliesToCategories) {
                $finalCategoryIds = $this->normalizeIds($data['categoryIds'] ?? $coupon->categoryIds);
                if (empty($finalCategoryIds)) {
                    return response()->json([
                        'status'  => false,
                        'message' => 'Please select at least one category.',
                    ], 422);
                }
            }

            if ($appliesToProducts) {
                $finalProductIds = $this->normalizeIds($data['productIds'] ?? $coupon->productIds);
                if (empty($finalProductIds)) {
                    return response()->json([
                        'status'  => false,
                        'message' => 'Please select at least one product.',
                    ], 422);
                }
            }

            // Advanced Settings values. A switch turned on in this request needs
            // its value (location / shipping); untouched switches are left as is.
            $advancedFlags = [];
            foreach (['limitTotalUses', 'limitUsesPerCustomer', 'limitByLocation', 'limitByShipping'] as $flag) {
                $advancedFlags[$flag] = $data[$flag] ?? (bool) $coupon->{$flag};
            }
            $advanced = $this->advancedSettingsData($request, $advancedFlags, true);
            $data = $advanced + $data;

            $finalAdvanced = [
                'allowedLocations'         => array_key_exists('allowedLocations', $advanced) ? $advanced['allowedLocations'] : $coupon->allowedLocations,
                'allowedShippingMethodIds' => array_key_exists('allowedShippingMethodIds', $advanced) ? $advanced['allowedShippingMethodIds'] : $coupon->allowedShippingMethodIds,
            ];
            $changedFlags = array_filter([
                'limitTotalUses'       => false,
                'limitUsesPerCustomer' => false,
                'limitByLocation'      => $advancedFlags['limitByLocation'] && ($request->exists('limitByLocation') || $request->exists('allowedLocations')),
                'limitByShipping'      => $advancedFlags['limitByShipping'] && ($request->exists('limitByShipping') || $request->exists('allowedShippingMethodIds')),
            ]) + array_fill_keys(['limitTotalUses', 'limitUsesPerCustomer', 'limitByLocation', 'limitByShipping'], false);

            if ($error = $this->advancedSettingsError($changedFlags, $finalAdvanced)) {
                return response()->json([
                    'status'  => false,
                    'message' => $error,
                ], 422);
            }

            unset($data['store_id']);

            // Saved from the edit form: the coupon takes the store default
            // currency of today (its amounts are entered in it), e.g. USD -> GBP
            // after the default changed. Unchanged while the default is the same.
            $defaultCurrencyCode = app(\App\Services\CurrencyPrecision::class)->defaultCurrency($storeId)?->code;
            if ($defaultCurrencyCode) {
                $data['currencyCode'] = strtoupper((string) $defaultCurrencyCode);
            }

            if (!empty($data)) {
                $coupon->update($data);
            }

            return response()->json([
                'status'  => true,
                'message' => 'Coupon updated successfully',
                'data'    => $this->formatCoupon($coupon->fresh()),
            ]);
        } catch (ValidationException $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Validation failed',
                'errors'  => $e->errors(),
            ], 422);
        } catch (Exception $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Something went wrong',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    public function updateEnabled(Request $request, $id)
    {
        try {
            $storeId = $this->getStoreId();

            $request->validate([
                'enabled' => 'required|boolean',
            ]);

            $coupon = CouponCode::where('id', $id)
                ->where('store_id', $storeId)
                ->first();

            if (!$coupon) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Record not found',
                ], 404);
            }

            $coupon->update([
                'enabled' => $request->boolean('enabled'),
            ]);

            return response()->json([
                'status'  => true,
                'message' => 'Coupon status updated successfully',
                'data'    => $this->formatCoupon($coupon->fresh()),
            ]);
        } catch (ValidationException $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Validation failed',
                'errors'  => $e->errors(),
            ], 422);
        } catch (Exception $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Something went wrong',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }
    public function destroy($id)
    {
        try {
            $storeId = $this->getStoreId();

            $coupon = CouponCode::where('id', $id)
                ->where('store_id', $storeId)
                ->first();

            if (!$coupon) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Record not found',
                ], 404);
            }

            $coupon->delete();

            return response()->json([
                'status'  => true,
                'message' => 'Coupon deleted successfully',
            ]);
        } catch (Exception $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Something went wrong',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    public function getBasic(Request $request)
    {
        try {
            // id ya ids dono accept karega
            $ids = $request->input('ids', $request->input('id'));

            if (empty($ids)) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Product id or ids required.'
                ], 200);
            }

            // Agar string aaye to array bana do (1,2,3)
            if (!is_array($ids)) {
                $ids = explode(',', $ids);
            }

            // Clean + unique + integer
            $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));

            if (empty($ids)) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Invalid product ids.'
                ], 200);
            }

            $products = Product::where('store_id', current_store_id())
                ->whereIn('id', $ids)
                ->select('id', 'name', 'sku')
                ->get();

            if ($products->isEmpty()) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Product not found.'
                ], 200);
            }

            return response()->json([
                'status'  => true,
                'message' => 'Product(s) fetched successfully.',
                'data'    => $products
            ]);
        } catch (Exception $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Something went wrong.',
                'error'   => $e->getMessage()
            ], 500);
        }
    }
}
