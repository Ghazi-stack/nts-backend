<?php

namespace App\Services;

use App\Models\CouponCode;
use App\Models\Order;
use Illuminate\Support\Facades\DB;

/**
 * Coupon rules and discount (BigCommerce-style).
 *
 * Applies to: when a coupon is limited to products or categories, only
 * those cart items are eligible (categories: only the selected ones, not
 * their sub-categories). The cart must contain at least one eligible item.
 *
 * Currency: a coupon is created in the store default currency of that time
 * (coupon_code.currencyCode) and applies only to orders charged in that
 * currency (context currencyCode; the store default currency when not
 * given). A coupon without a currency uses the store default currency.
 *
 * Discount types (coupon amounts and minimum are in the coupon's currency.
 * When the caller names the order currency (context currencyCode) and it is
 * the coupon's, they are used as they are: a GBP 10 coupon takes GBP 10 off
 * a GBP order, even after the store default changed to another currency.
 * Without currencyCode the order's exchangeRate is applied as before; it is 1
 * for the store default currency. Percentages are never converted):
 *  - per_item_discount   amount off each eligible item (x quantity), never more than the item price
 *  - percentage_discount percent off the eligible items' subtotal
 *  - per_total_discount  amount off the order subtotal (all items), never more than the subtotal
 *  - shipping_discount   amount off shipping, never more than the shipping cost
 *  - free_shipping       the whole shipping cost
 *
 * The returned `discount` is the amount to subtract from the order total,
 * in the order currency (shipping discounts included), so callers keep
 * their existing "total - discount" formula.
 *
 * Advanced settings (each only when its switch is on and a value is set):
 * minimum purchase (cart subtotal), exclude cart-level discounts (no manual
 * discount), total uses, uses per customer, location, shipping method.
 */
class CouponDiscountCalculator
{
    public const MSG_NOT_ENABLED       = 'This coupon is not enabled.';
    public const MSG_EXPIRED           = 'This coupon has expired.';
    public const MSG_PRODUCTS_REQUIRED = 'Product IDs are required to apply this coupon.';
    public const MSG_NOT_APPLICABLE    = 'This coupon is not applicable to the products in your cart.';
    public const MSG_NOT_COMBINABLE    = 'This coupon cannot be combined with other discounts.';
    public const MSG_TOTAL_LIMIT       = 'This coupon has reached its usage limit.';
    public const MSG_CUSTOMER_LIMIT    = 'You have already used this coupon.';
    public const MSG_LOCATION          = 'This coupon is not available for your shipping address.';
    public const MSG_SHIPPING          = 'This coupon is not available for the selected shipping method.';
    public const MSG_CURRENCY          = 'This coupon can only be used for orders in %s.';
    // Applying a coupon before shipping is estimated (BigCommerce's message):
    // the address or the shipping method the coupon needs is missing.
    public const MSG_ESTIMATE_SHIPPING = "Please click 'Estimate Shipping & Tax' before applying a coupon code with free/discounted shipping.";
    public const MSG_ADDRESS_REQUIRED  = self::MSG_ESTIMATE_SHIPPING;
    public const MSG_SHIPPING_REQUIRED = self::MSG_ESTIMATE_SHIPPING;

    /**
     * @param array<int, array{product_id: int, quantity: int, price?: float, category_ids?: int[]}> $items
     *        price = unit price in the order currency
     * @param array{
     *   shippingCost?: float, handlingFee?: float, exchangeRate?: float, decimals?: int, manualDiscount?: float,
     *   userId?: int|null, email?: string|null, currencyCode?: string|null,
     *   countryCode?: string|null, state?: string|null, postalCode?: string|null, shippingMethodId?: int|null,
     *   requireDestination?: bool, checkMinimum?: bool
     * } $context requireDestination: fail a location limit when the country
     *   is unknown (used when placing the order). checkMinimum: false when
     *   the cart quantities/prices are not known (coupon lookup only).
     *
     * @return array{valid: bool, message: ?string, discount: float, itemDiscount: float,
     *   shippingDiscount: float, eligibleProductIds: int[], freeShipping: bool}
     */
    public function calculate(CouponCode $coupon, array $items, array $context = []): array
    {
        $rate      = (float) ($context['exchangeRate'] ?? 1) ?: 1.0;
        // Charge-currency decimals from the caller; else the store default
        // currency's (the coupon amounts' currency, rate 1).
        $decimals  = (int) ($context['decimals'] ?? app(\App\Services\CurrencyPrecision::class)->defaultDecimals($coupon->store_id ?? current_store_id()));
        // A handling fee shown separately stays payable with a shipping coupon.
        $shipping  = max(0.0, (float) ($context['shippingCost'] ?? 0) - max(0.0, (float) ($context['handlingFee'] ?? 0)));
        $items     = $this->normalizeItems($items);

        if (!$this->bool($coupon->enabled)) {
            return $this->fail(self::MSG_NOT_ENABLED);
        }

        if (!empty($coupon->expiration) && strtotime((string) $coupon->expiration) < strtotime(app(\App\Services\StoreLocalization::class)->today(\App\Support\StoreFormat::store($coupon->store_id ?? null)))) {
            return $this->fail(self::MSG_EXPIRED);
        }

        // ---- Currency (only the currency the coupon was created in) ----
        if ($message = $this->currencyError($coupon, $context)) {
            return $this->fail($message);
        }
        // The order is in the coupon's own currency: its amounts need no
        // conversion (the items and shipping are in that currency too).
        if ($this->orderInCouponCurrency($coupon, $context)) {
            $rate = 1.0;
        }

        // ---- Applies to (products / categories) ----
        $restricted = $this->bool($coupon->appliesToProducts) || $this->bool($coupon->appliesToCategories);

        if ($restricted && empty($items)) {
            return $this->fail(self::MSG_PRODUCTS_REQUIRED);
        }

        $eligible = $this->eligibleItems($coupon, $items);

        if ($restricted && empty($eligible)) {
            return $this->fail(self::MSG_NOT_APPLICABLE);
        }

        $subtotal = $this->subtotal($items);

        // ---- Minimum purchase (whole cart subtotal) ----
        $minimum = round((float) ($coupon->minimumPurchase ?? 0) * $rate, $decimals);
        $checkMinimum = ($context['checkMinimum'] ?? true) !== false;
        if ($checkMinimum && $minimum > 0 && !empty($items) && round($subtotal, $decimals) < $minimum) {
            return $this->fail('A minimum purchase of ' . $this->money($coupon, $context, $minimum, $decimals) . ' is required to use this coupon.');
        }

        // ---- Exclude cart-level discounts ----
        if ($this->bool($coupon->excludeCartDiscounts) && (float) ($context['manualDiscount'] ?? 0) > 0) {
            return $this->fail(self::MSG_NOT_COMBINABLE);
        }

        // ---- Usage limits ----
        if ($message = $this->usageLimitError($coupon, $context)) {
            return $this->fail($message);
        }

        // ---- Location ----
        if ($message = $this->locationError($coupon, $context)) {
            return $this->fail($message);
        }

        // ---- Shipping method ----
        if ($message = $this->shippingMethodError($coupon, $context)) {
            return $this->fail($message);
        }

        // ---- Discount ----
        $type   = (string) $coupon->discountType;
        $amount = (float) ($coupon->discountAmount ?? 0);
        $itemDiscount = 0.0;
        $shippingDiscount = 0.0;

        switch ($type) {
            case 'per_item_discount':
                $off = $amount * $rate;
                foreach ($eligible as $item) {
                    $itemDiscount += min($off, $item['price']) * $item['quantity'];
                }
                break;

            case 'percentage_discount':
                $percent = min(100.0, max(0.0, $amount));
                $itemDiscount = $this->subtotal($eligible) * $percent / 100;
                break;

            case 'per_total_discount':
                $itemDiscount = min($amount * $rate, $subtotal);
                break;

            case 'shipping_discount':
                $shippingDiscount = min($amount * $rate, $shipping);
                break;

            case 'free_shipping':
                $shippingDiscount = $shipping;
                break;
        }

        $itemDiscount     = round(max(0.0, $itemDiscount), $decimals);
        $shippingDiscount = round(max(0.0, $shippingDiscount), $decimals);

        return [
            'valid'              => true,
            'message'            => null,
            'discount'           => round($itemDiscount + $shippingDiscount, $decimals),
            'itemDiscount'       => $itemDiscount,
            'shippingDiscount'   => $shippingDiscount,
            'eligibleProductIds' => array_values(array_unique(array_map(fn($i) => $i['product_id'], $eligible))),
            'freeShipping'       => $type === 'free_shipping',
        ];
    }

    /**
     * Two-letter country code from a checkout value ("US", "us"); null for
     * anything else (e.g. a full country name), so callers can pass any field.
     */
    public static function countryCode($value): ?string
    {
        $value = strtoupper(trim((string) $value));

        return preg_match('/^[A-Z]{2}$/', $value) ? $value : null;
    }

    // ------------------------------------------------------------ rules

    /**
     * The coupon's currency (store default currency when it has none), e.g. "USD";
     * null when neither is known.
     */
    public function couponCurrencyCode(CouponCode $coupon): ?string
    {
        $code = strtoupper(trim((string) ($coupon->currencyCode ?? '')));

        return $code !== '' ? $code : $this->defaultCurrencyCode($coupon->store_id ?? current_store_id());
    }

    /** Whether the caller named the order currency and it is the coupon's currency. */
    private function orderInCouponCurrency(CouponCode $coupon, array $context): bool
    {
        $orderCurrency = strtoupper(trim((string) ($context['currencyCode'] ?? '')));

        return $orderCurrency !== '' && $orderCurrency === $this->couponCurrencyCode($coupon);
    }

    /** Error when the order is charged in a currency other than the coupon's. */
    private function currencyError(CouponCode $coupon, array $context): ?string
    {
        $couponCurrency = $this->couponCurrencyCode($coupon);
        $orderCurrency  = strtoupper(trim((string) ($context['currencyCode'] ?? '')));
        if ($orderCurrency === '') {
            $orderCurrency = (string) $this->defaultCurrencyCode($coupon->store_id ?? current_store_id());
        }

        if ($couponCurrency === null || $orderCurrency === '' || $couponCurrency === $orderCurrency) {
            return null;
        }

        return sprintf(self::MSG_CURRENCY, $couponCurrency);
    }

    private function usageLimitError(CouponCode $coupon, array $context): ?string
    {
        $maxTotal = (int) ($coupon->maxTotalUses ?? 0);
        if ($this->bool($coupon->limitTotalUses) && $maxTotal > 0
            && $this->countTotalUses($coupon) >= $maxTotal) {
            return self::MSG_TOTAL_LIMIT;
        }

        if ($this->bool($coupon->limitUsesPerCustomer)) {
            $maxPerCustomer = (int) ($coupon->maxUsesPerCustomer ?? 0) ?: 1;
            $userId = $context['userId'] ?? null;
            $email  = strtolower(trim((string) ($context['email'] ?? '')));

            if (($userId || $email !== '')
                && $this->countCustomerUses($coupon, $userId ? (int) $userId : null, $email ?: null) >= $maxPerCustomer) {
                return self::MSG_CUSTOMER_LIMIT;
            }
        }

        return null;
    }

    /**
     * For applying a coupon (apply-couponcode): the coupon limits the
     * location or the shipping method, and the shipping address / method it
     * needs was not given. Null when nothing is missing.
     *
     * Call it after calculate() passed: an address that is known and not
     * allowed is calculate()'s MSG_LOCATION. This only reports what is
     * missing: no country, or the state / ZIP an allowed location of that
     * country requires; no shipping method id for a shipping-method limit;
     * no shipping method id for a shipping_discount / free_shipping coupon
     * (its discount is off a shipping cost not estimated yet). All return
     * MSG_ESTIMATE_SHIPPING, as BigCommerce does.
     *
     * @param array{countryCode?: ?string, state?: ?string, postalCode?: ?string, shippingMethodId?: ?int} $context
     */
    public function missingDestinationMessage(CouponCode $coupon, array $context): ?string
    {
        // Lenient passes (checked by calculate) but strict fails: something
        // the allowed locations need was not given.
        if ($this->locationError($coupon, $context + ['requireDestination' => false]) === null
            && $this->locationError($coupon, ['requireDestination' => true] + $context) !== null) {
            return self::MSG_ADDRESS_REQUIRED;
        }

        $methodIds = $this->jsonList($coupon->allowedShippingMethodIds);
        if ($this->bool($coupon->limitByShipping) && !empty($methodIds) && empty($context['shippingMethodId'])) {
            return self::MSG_SHIPPING_REQUIRED;
        }

        // Free / discounted shipping needs the shipping estimated first.
        if (in_array((string) $coupon->discountType, ['shipping_discount', 'free_shipping'], true)
            && empty($context['shippingMethodId'])) {
            return self::MSG_ESTIMATE_SHIPPING;
        }

        return null;
    }

    private function locationError(CouponCode $coupon, array $context): ?string
    {
        $locations = $this->jsonList($coupon->allowedLocations);
        if (!$this->bool($coupon->limitByLocation) || empty($locations)) {
            return null;
        }

        $country = self::countryCode($context['countryCode'] ?? null);
        if ($country === null) {
            return !empty($context['requireDestination']) ? self::MSG_LOCATION : null;
        }

        $required = !empty($context['requireDestination']);
        $state    = self::normalizeState($context['state'] ?? null);
        $postal   = self::normalizePostalCode($context['postalCode'] ?? null);

        foreach ($locations as $location) {
            $allowedCountry = strtoupper(trim((string) (data_get($location, 'countryCode') ?? data_get($location, 'country') ?? '')));
            if ($allowedCountry !== $country) {
                continue;
            }

            $states = array_filter(array_map(fn($s) => self::normalizeState($s), (array) (data_get($location, 'states') ?? [])));
            $zips   = array_filter(array_map(fn($z) => self::normalizePostalCode($z), (array) (data_get($location, 'zipCodes') ?? [])));

            // A value not known yet (before the address is entered) only
            // fails when placing the order.
            $stateOk = empty($states) || ($state !== '' ? in_array($state, $states, true) : !$required);
            $zipOk   = empty($zips) || ($postal !== '' ? self::postalCodeMatches($postal, $zips) : !$required);

            if ($stateOk && $zipOk) {
                return null;
            }
        }

        return self::MSG_LOCATION;
    }

    /**
     * State/province code as compared: uppercase, without an ISO country
     * prefix ("us-ca" → "CA"). The checkout sends codes (shipping zones and
     * FedEx use codes), and coupons store codes.
     */
    public static function normalizeState($value): string
    {
        $value = strtoupper(trim((string) $value));

        return preg_match('/^[A-Z]{2}-([A-Z0-9]{1,3})$/', $value, $m) ? $m[1] : $value;
    }

    /** Uppercase, without spaces: "sw1a 1aa" → "SW1A1AA". */
    public static function normalizePostalCode($value): string
    {
        return strtoupper(preg_replace('/\s+/', '', trim((string) $value)));
    }

    /**
     * Whether a postal code matches one of the patterns. `*` = any characters,
     * `?` = one character; without wildcards the code must match exactly.
     * A US ZIP+4 ("90001-1234") also matches on its first part ("90001").
     *
     * @param string[] $patterns normalized patterns
     */
    public static function postalCodeMatches(string $postal, array $patterns): bool
    {
        $candidates = [$postal];
        if (str_contains($postal, '-')) {
            $candidates[] = strstr($postal, '-', true);
        }

        foreach ($patterns as $pattern) {
            $regex = '/^' . str_replace(['\*', '\?'], ['.*', '.'], preg_quote($pattern, '/')) . '$/';

            foreach ($candidates as $candidate) {
                if (preg_match($regex, $candidate)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function shippingMethodError(CouponCode $coupon, array $context): ?string
    {
        // Shipping types (fedex, flat_rate_per_order, ...: any zone's method
        // of that kind) and, for coupons saved before types, method ids.
        $allowed = \App\Support\CouponShippingTypes::split($this->jsonList($coupon->allowedShippingMethodIds));
        if (!$this->bool($coupon->limitByShipping) || (empty($allowed['types']) && empty($allowed['ids']))) {
            return null;
        }

        // Checked only when the checkout sends a shipping method id: methods
        // chosen without an id cannot be matched, so they are not blocked.
        $methodId = $context['shippingMethodId'] ?? null;
        if (!$methodId) {
            return null;
        }

        if (in_array((int) $methodId, $allowed['ids'], true)) {
            return null;
        }

        if (!empty($allowed['types']) && in_array($this->shippingTypeOf((int) $methodId), $allowed['types'], true)) {
            return null;
        }

        return self::MSG_SHIPPING;
    }

    /** Coupon shipping type key of a shipping method id (null when unknown). */
    protected function shippingTypeOf(int $methodId): ?string
    {
        try {
            return \App\Support\CouponShippingTypes::keyForId($methodId);
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    // ------------------------------------------------------------ items

    private function eligibleItems(CouponCode $coupon, array $items): array
    {
        if ($this->bool($coupon->appliesToProducts)) {
            $allowed = array_map('intval', $this->jsonList($coupon->productIds));

            return array_values(array_filter($items, fn($i) => in_array($i['catalog_id'], $allowed, true)));
        }

        if ($this->bool($coupon->appliesToCategories)) {
            $allowed = array_map('intval', $this->jsonList($coupon->categoryIds));

            $missing = array_values(array_unique(array_map(
                fn($i) => $i['catalog_id'],
                array_filter($items, fn($i) => $i['category_ids'] === null)
            )));
            $loaded = $missing ? $this->productCategoryIds($missing) : [];

            return array_values(array_filter($items, function ($i) use ($allowed, $loaded) {
                $categories = $i['category_ids'] ?? ($loaded[$i['catalog_id']] ?? []);

                return !empty(array_intersect($categories, $allowed));
            }));
        }

        return $items;
    }

    private function normalizeItems(array $items): array
    {
        $out = [];
        // A coupon for a product or category also counts its variants.
        $roots = $this->catalogProductIds(array_map(fn($item) => (int) (data_get($item, 'product_id') ?? data_get($item, 'productId') ?? 0), $items));

        foreach ($items as $item) {
            $productId = (int) (data_get($item, 'product_id') ?? data_get($item, 'productId') ?? 0);
            $quantity  = (int) (data_get($item, 'quantity') ?? 0);

            if ($productId <= 0 || $quantity <= 0) {
                continue;
            }

            $categories = data_get($item, 'category_ids');

            $out[] = [
                'product_id'   => $productId,
                'catalog_id'   => $roots[$productId] ?? $productId,
                'quantity'     => $quantity,
                'price'        => max(0.0, (float) (data_get($item, 'price') ?? 0)),
                'category_ids' => is_array($categories) ? array_map('intval', $categories) : null,
            ];
        }

        return $out;
    }

    private function subtotal(array $items): float
    {
        return array_reduce($items, fn($sum, $i) => $sum + $i['price'] * $i['quantity'], 0.0);
    }

    // ------------------------------------------------------------ data (overridable in tests)

    /** @return array<int, int> product id => the catalog product it is a variant of (itself otherwise) */
    protected function catalogProductIds(array $productIds): array
    {
        return \App\Services\Catalog\SellableItems::roots($productIds);
    }

    /**
     * Category ids per product: the category_product pivot plus the
     * product's own category_id (same sources the coupon check used before).
     *
     * @param int[] $productIds
     * @return array<int, int[]>
     */
    protected function productCategoryIds(array $productIds): array
    {
        $map = [];

        $pivot = DB::connection('tenant')->table('category_product')
            ->whereIn('product_id', $productIds)
            ->get(['product_id', 'category_id']);

        foreach ($pivot as $row) {
            $map[(int) $row->product_id][] = (int) $row->category_id;
        }

        $own = DB::connection('tenant')->table('products')
            ->whereIn('id', $productIds)
            ->whereNotNull('category_id')
            ->get(['id', 'category_id']);

        foreach ($own as $row) {
            $map[(int) $row->id][] = (int) $row->category_id;
        }

        return array_map(fn($ids) => array_values(array_unique($ids)), $map);
    }

    /** Set while lockedUsageLimitError() runs: counts use locking reads. */
    private bool $lockingReads = false;

    /**
     * ECOMAPI-23: usage-limit check for the checkout transaction. Locks the
     * coupon row (serialising concurrent checkouts with the same coupon) and
     * counts with locking reads, which see orders committed by a checkout
     * that held the lock before. Must run inside the open tenant transaction.
     * Returns an error message, or null when the coupon may still be used.
     */
    public function lockedUsageLimitError(CouponCode $coupon, array $context = []): ?string
    {
        $locked = CouponCode::query()
            ->whereKey($coupon->getKey())
            ->where('store_id', $coupon->store_id)
            ->lockForUpdate()
            ->first();

        if (!$locked || !$this->bool($locked->enabled)) {
            return self::MSG_TOTAL_LIMIT;
        }

        $this->lockingReads = true;
        try {
            return $this->usageLimitError($locked, $context);
        } finally {
            $this->lockingReads = false;
        }
    }

    /** Placed (non-draft) orders that used this coupon. */
    protected function countTotalUses(CouponCode $coupon): int
    {
        // Archived orders used the coupon too.
        return Order::withTrashed()
            ->where('store_id', $coupon->store_id)
            ->where('coupon_code', $coupon->couponCode)
            ->where('is_draft', 0)
            ->when($this->lockingReads, fn ($query) => $query->sharedLock())
            ->count();
    }

    /** Placed (non-draft) orders by this customer (account or email) that used this coupon. */
    protected function countCustomerUses(CouponCode $coupon, ?int $userId, ?string $email): int
    {
        // Archived orders used the coupon too.
        return Order::withTrashed()
            ->where('store_id', $coupon->store_id)
            ->where('coupon_code', $coupon->couponCode)
            ->where('is_draft', 0)
            ->where(function ($q) use ($userId, $email) {
                if ($userId) {
                    $q->orWhere('user_id', $userId);
                }
                if ($email) {
                    // Orders have no email column: the checkout email is on
                    // the order's billing_informations row.
                    $q->orWhereIn('billing_information_id', function ($billing) use ($email) {
                        $billing->select('id')
                            ->from((new \App\Models\BillingInformation())->getTable())
                            ->whereRaw('LOWER(email) = ?', [$email]);
                    });
                }
            })
            ->when($this->lockingReads, fn ($query) => $query->sharedLock())
            ->count();
    }

    /** The store's default currency code (e.g. "USD"), or null. */
    protected function defaultCurrencyCode(int|string|null $storeId): ?string
    {
        $code = app(CurrencyPrecision::class)->defaultCurrency($storeId)?->code;

        return $code ? strtoupper((string) $code) : null;
    }

    // ------------------------------------------------------------ helpers

    /**
     * Amount for a shopper message in the order currency, with its symbol
     * ("$100.000000"), using the store's own currency formatting (symbol,
     * its position, separators). The number keeps the same decimals as
     * before (all of them, e.g. 6). Without a configured currency:
     * "USD 100.000000"; plain number on failure.
     */
    private function money(CouponCode $coupon, array $context, float $amount, int $decimals): string
    {
        try {
            $code = strtoupper(trim((string) ($context['currencyCode'] ?? ''))) ?: $this->couponCurrencyCode($coupon);
            if ($code) {
                $currency = $this->currencyFor($coupon->store_id ?? current_store_id(), $code);

                if ($currency) {
                    $currency = (clone $currency)->forceFill(['decimal_places' => $decimals]);

                    return app(\App\Services\CurrencyConverter::class)->format($amount, $currency);
                }

                return $code . ' ' . number_format($amount, $decimals);
            }
        } catch (\Throwable $e) {
            report($e);
        }

        return number_format($amount, $decimals);
    }

    /** The store's currency for a code (symbol and formatting), or null. */
    protected function currencyFor(int|string|null $storeId, string $code): ?\App\Models\Currency
    {
        return app(CurrencyPrecision::class)->currency($storeId, $code);
    }

    private function jsonList($value): array
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            $value = json_last_error() === JSON_ERROR_NONE ? $decoded : explode(',', $value);
        }

        return is_array($value) ? array_values(array_filter($value, fn($v) => $v !== null && $v !== '')) : [];
    }

    private function bool($value): bool
    {
        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    private function fail(string $message): array
    {
        return [
            'valid'              => false,
            'message'            => $message,
            'discount'           => 0.0,
            'itemDiscount'       => 0.0,
            'shippingDiscount'   => 0.0,
            'eligibleProductIds' => [],
            'freeShipping'       => false,
        ];
    }
}
