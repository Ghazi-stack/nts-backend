<?php

namespace App\Services\Promotions;

use App\Models\Product;
use App\Models\Promotion;
use App\Models\PromotionCouponCode;
use App\Models\PromotionSetting;
use App\Services\Catalog\SellableItems;
use App\Services\CouponDiscountCalculator;
use App\Services\StoreLocalization;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What the store's active promotions take off a cart, like BigCommerce.
 *
 * Order: featured promotions first, then cart promotions by priority (1 is
 * the highest; 0 = not ranked, last), then shipping promotions by priority.
 * Automatic promotions come before promotions with a coupon code. Every
 * price already includes sale, bulk and customer group pricing. Promotion
 * settings decide whether several promotions use the original or the already
 * discounted prices.
 *
 * Amounts are in the order currency. A promotion's own amounts are in the
 * store default currency, converted with the order's rate, unless the
 * promotion is limited to the order's currency.
 */
class PromotionEngine
{
    private const MAX_SETS = 1000;

    /**
     * @param array<int, array{product_id: int, quantity: int, price: float, custom?: bool}> $items
     *        price = unit price in the order currency; custom = set by staff
     * @param array{
     *   storeId: int, currencyCode: string, exchangeRate: float, decimals: int, customerGroup?: string,
     *   codes?: string[], hasCoupon?: bool, userId?: ?int, email?: ?string,
     *   shipments?: array<int, array{cost: ?float, handlingFee?: float, methodId?: ?int, countryCode?: ?string, state?: ?string, postalCode?: ?string}>
     * } $context shipments: one per address; cost null = shipping not chosen yet
     */
    public function evaluate(array $items, array $context): PromotionResult
    {
        $result = new PromotionResult();
        $storeId = (int) $context['storeId'];
        if (!$this->isInstalled()) {
            return $result;
        }
        $promotions = $this->activePromotions($storeId, $context['codes'] ?? [], $result);
        if ($promotions->isEmpty()) {
            return $result;
        }

        $settings = $this->settings($storeId);
        $cart = $this->cart($items, $settings, (int) $context['decimals']);
        if ($cart->lines === []) {
            return $result;
        }
        $shipments = array_map(fn ($shipment) => $shipment + ['left' => $shipment['cost'] === null
            ? null
            : max(0.0, (float) $shipment['cost'] - max(0.0, (float) ($shipment['handlingFee'] ?? 0)))], $context['shipments'] ?? []);

        $stopped = false;
        foreach ($this->inOrder($promotions) as [$promotion, $rules]) {
            if (!$this->targets($promotion, $context, $storeId)) {
                continue;
            }
            $combinable = (bool) $promotion->can_combine;
            $blocked = $stopped
                || $result->exclusive
                || (!$combinable && ($result->applied !== [] || !empty($context['hasCoupon'])));

            $before = $result->snapshot() + ['lines' => $cart->discount()];
            $progress = null;
            $applies = !$blocked && $this->apply($promotion, $rules, $cart, $shipments, $context, $result, $progress);
            if ($applies) {
                $result->record($promotion, $before, $cart->discount() - $before['lines']);
                $result->exclusive = !$combinable;
                $stopped = $stopped || ((bool) $promotion->stop_processing && !$promotion->is_featured);
            }
            if (!$blocked) {
                $result->stages[$promotion->id] = [
                    'promotion' => $promotion,
                    'progress'  => ($progress ?? []) + ['applied' => $applies],
                ];
            }
        }

        foreach ($cart->lines as $index => $line) {
            $result->lineDiscounts[$index] = $line['discount'];
        }
        $result->shippingLeft = array_map(fn ($shipment) => $shipment['left'], $shipments);

        return $result;
    }

    // ------------------------------------------------------------ rules

    private function apply(Promotion $promotion, array $rules, PromotionCart $cart, array &$shipments, array $context, PromotionResult $result, ?array &$progress): bool
    {
        // Tiered: only the last rule the cart qualifies for. Stacked: every
        // rule, from the last to the first.
        $applied = false;
        foreach (array_reverse($rules['rules']) as $rule) {
            $done = $this->applyRule($promotion, $rule, $cart, $shipments, $context, $result, $progress);
            $applied = $applied || $done;
            if ($done && $rules['mode'] === 'tiered') {
                break;
            }
        }

        return $applied;
    }

    private function applyRule(Promotion $promotion, array $rule, PromotionCart $cart, array &$shipments, array $context, PromotionResult $result, ?array &$progress): bool
    {
        $condition = $rule['condition'];
        $reward = $rule['reward'];
        $rate = $this->amountRate($promotion, $context);
        $cart->startRule();

        // ---- Condition: how many times the cart meets it ----
        $times = 1;
        switch ($condition['type']) {
            case Promotion::CONDITION_ORDER_SUBTOTAL:
                $required = $condition['amount'] * $rate;
                $matched = $cart->subtotal();
                break;
            case Promotion::CONDITION_BUYS_PRODUCTS:
                $required = $condition['by'] === 'value' ? $condition['minimum'] * $rate : $condition['minimum'];
                $matched = $cart->total($condition['products'], $condition['by']);
                break;
            default:
                $required = $matched = null;
        }
        if ($required !== null) {
            $required = round($required, $cart->decimals);
            $matched = round($matched, $cart->decimals);
            $progress = ['required' => $required, 'matched' => $matched, 'remaining' => max(0.0, round($required - $matched, $cart->decimals)),
                'unit' => ($condition['by'] ?? 'value')];
            if ($matched < $required) {
                return false;
            }
            $times = $rule['unlimited'] ? min(self::MAX_SETS, (int) floor($matched / max($required, 0.000001) + 0.0000001)) : 1;
        }

        // ---- Reward ----
        switch ($reward['type']) {
            case Promotion::REWARD_FREE_SHIPPING:
            case Promotion::REWARD_DISCOUNT_SHIPPING:
                return $this->shippingReward($reward, $rate, $shipments, $context, $result, $cart->decimals);

            case Promotion::REWARD_GIFT:
                return $this->giftReward($reward, $times, $context, $result);

            case Promotion::REWARD_DISCOUNT_SUBTOTAL:
                $subtotal = $cart->subtotal();
                $discount = $reward['percentage'] ? $subtotal * min(100.0, $reward['value']) / 100 : $reward['value'] * $rate * $times;

                return $cart->spread($this->limited($discount, $reward, $rate)) > 0;

            case Promotion::REWARD_FIXED_PRICE:
                return $this->setPrices($cart, [['products' => $reward['products'], 'quantity' => $reward['quantity']]], $reward['value'] * $rate, $rule['unlimited']);

            case PromotionRules::REWARD_SET_PRICE:
                return $this->setPrices($cart, $condition['items'], $reward['value'] * $rate, $rule['unlimited']);

            case Promotion::REWARD_DISCOUNT_PRODUCTS:
                return $this->productReward($rule, $cart, $rate, $times, $progress);
        }

        return false;
    }

    private function productReward(array $rule, PromotionCart $cart, float $rate, int $times, ?array &$progress): bool
    {
        $condition = $rule['condition'];
        $reward = $rule['reward'];
        $needsProducts = $condition['type'] === Promotion::CONDITION_BUYS_PRODUCTS && !$reward['includeConditionItems'];
        $required = $needsProducts ? ($condition['by'] === 'value' ? $condition['minimum'] * $rate : $condition['minimum']) : 0;
        $budget = $reward['maximum'] !== null ? $reward['maximum'] * $rate : INF;

        // All matching products: once, whatever the frequency.
        if ($reward['quantity'] === null) {
            if ($needsProducts) {
                $cart->take($condition['products'], $condition['by'], $required);
            }
            $times = 1;
        }

        $total = 0.0;
        for ($set = 0; $set < $times && $budget > 0; $set++) {
            // The products that met the condition are not discounted, so
            // every set needs its own (buy 1, get 1).
            if ($needsProducts && $reward['quantity'] !== null && !$cart->take($condition['products'], $condition['by'], $required)) {
                break;
            }
            $units = $cart->pick($reward['products'], $reward['quantity'], $reward['cheapestFirst'], $reward['includeSaleItems']);
            if ($units === []) {
                break;
            }
            $discount = $cart->discountUnits($units, $reward['value'] * ($reward['percentage'] ? 1 : $rate), $reward['percentage'], $reward['perProduct'], $budget);
            $budget -= $discount;
            $total += $discount;
        }
        if ($total <= 0 && $progress !== null) {
            // The condition is met; the product to discount is not in the cart.
            $progress['rewardMissing'] = true;
        }

        return $total > 0;
    }

    /** N products (or a combination) together for one price. */
    private function setPrices(PromotionCart $cart, array $groups, float $price, bool $unlimited): bool
    {
        $total = 0.0;
        for ($set = 0; $set < ($unlimited ? self::MAX_SETS : 1); $set++) {
            $units = [];
            foreach ($groups as $group) {
                $picked = $cart->pick($group['products'], $group['quantity'], false, true);
                if (array_sum($picked) < $group['quantity']) {
                    return $total > 0;
                }
                foreach ($picked as $index => $quantity) {
                    $units[$index] = ($units[$index] ?? 0) + $quantity;
                }
            }
            $discount = $cart->discountUnits($units, max(0.0, $cart->value($units) - $price), false, false, INF);
            if ($discount <= 0) {
                break;
            }
            $total += $discount;
        }

        return $total > 0;
    }

    private function shippingReward(array $reward, float $rate, array &$shipments, array $context, PromotionResult $result, int $decimals): bool
    {
        // Shipping not chosen yet: a promotion for every zone / method is
        // still known to apply, its amount is not.
        if ($shipments === []) {
            $applies = ($reward['zoneIds'] ?? null) === null && ($reward['methodIds'] ?? null) === null;
            $result->freeShipping = $result->freeShipping || ($applies && $reward['type'] === Promotion::REWARD_FREE_SHIPPING);

            return $applies;
        }

        $applied = false;
        $budget = isset($reward['maximum']) ? $reward['maximum'] * $rate : INF;
        $amountLeft = ($reward['percentage'] ?? true) ? INF : $reward['value'] * $rate;
        foreach ($shipments as $index => $shipment) {
            if (($reward['zoneIds'] ?? null) !== null && !in_array($this->zoneId((int) $context['storeId'], $shipment), $reward['zoneIds'], true)) {
                continue;
            }
            if (($reward['methodIds'] ?? null) !== null && !in_array((int) ($shipment['methodId'] ?? 0), $reward['methodIds'], true)) {
                continue;
            }
            $applied = true;
            if ($shipment['left'] === null) {
                $result->freeShipping = $result->freeShipping || $reward['type'] === Promotion::REWARD_FREE_SHIPPING;
                continue;
            }
            $discount = match (true) {
                $reward['type'] === Promotion::REWARD_FREE_SHIPPING => $shipment['left'],
                $reward['percentage'] => $shipment['left'] * min(100.0, $reward['value']) / 100,
                default => min($amountLeft, $shipment['left']),
            };
            $discount = round(min($discount, $budget, $shipment['left']), $decimals);
            $shipments[$index]['left'] = round($shipment['left'] - $discount, $decimals);
            $amountLeft -= $discount;
            $budget -= $discount;
            $result->shippingDiscount = round($result->shippingDiscount + $discount, $decimals);
            $result->freeShipping = $result->freeShipping || $reward['type'] === Promotion::REWARD_FREE_SHIPPING;
        }

        return $applied;
    }

    private function giftReward(array $reward, int $times, array $context, PromotionResult $result): bool
    {
        $quantity = $reward['quantity'] * $times;
        $product = $this->giftProduct((int) $context['storeId'], $reward['productId'], $quantity + ($result->freeItems[$reward['productId']]['quantity'] ?? 0));
        if (!$product) {
            return false;
        }
        $result->freeItems[$product->id] = [
            'productId' => (int) $product->id,
            'name'      => $product->name,
            'sku'       => $product->sku,
            'quantity'  => ($result->freeItems[$product->id]['quantity'] ?? 0) + $quantity,
        ];

        return true;
    }

    private function limited(float $discount, array $reward, float $rate): float
    {
        return $reward['maximum'] !== null ? min($discount, $reward['maximum'] * $rate) : $discount;
    }

    /** Rate for a promotion's own amounts: 1 when it is made for the order currency. */
    private function amountRate(Promotion $promotion, array $context): float
    {
        return strtoupper((string) $promotion->currency) === strtoupper((string) $context['currencyCode'])
            ? 1.0
            : ((float) $context['exchangeRate'] ?: 1.0);
    }

    // ------------------------------------------------------------ who and when

    private function targets(Promotion $promotion, array $context, int $storeId): bool
    {
        $currency = strtoupper(trim((string) $promotion->currency));
        if (!in_array($currency, ['', 'ANY', '*'], true) && $currency !== strtoupper((string) $context['currencyCode'])) {
            return false;
        }

        $targeting = \App\Support\ApiCase::camelInput((array) $promotion->targeting);

        $groups = (array) ($targeting['customerGroups'] ?? []);
        if (in_array($groups['mode'] ?? null, ['include', 'exclude'], true)) {
            // Guests and customers without a group: "".
            $own = mb_strtolower(trim((string) ($context['customerGroup'] ?? '')));
            $listed = in_array($own, array_map(fn ($group) => mb_strtolower(trim((string) $group)), (array) ($groups['groups'] ?? [])), true);
            if ($listed !== ($groups['mode'] === 'include')) {
                return false;
            }
        }

        $destinations = (array) ($targeting['shippingDestinations'] ?? []);
        if (in_array($destinations['mode'] ?? null, ['include', 'exclude'], true)) {
            $countries = array_map(fn ($code) => strtoupper(trim((string) $code)), (array) ($destinations['countries'] ?? []));
            $shipments = $context['shipments'] ?? [];
            if ($shipments === []) {
                return false;
            }
            foreach ($shipments as $shipment) {
                $country = CouponDiscountCalculator::countryCode($shipment['countryCode'] ?? null);
                if ($country === null || in_array($country, $countries, true) !== ($destinations['mode'] === 'include')) {
                    return false;
                }
            }
        }

        return $this->customerMayUse($promotion, $context, $storeId);
    }

    /** "Limit to certain weeks / days / time", in the store's timezone. */
    private function isScheduledNow(Promotion $promotion, int $storeId): bool
    {
        $schedule = \App\Support\ApiCase::camelInput((array) $promotion->schedule);
        if ($schedule === []) {
            return true;
        }
        $now = app(StoreLocalization::class)->now($storeId);

        $days = array_map(fn ($day) => substr(strtolower(trim((string) $day)), 0, 3), (array) ($schedule['days'] ?? []));
        if ($days !== [] && !in_array(strtolower($now->format('D')), $days, true)) {
            return false;
        }

        $every = (int) ($schedule['everyWeeks'] ?? 1);
        if ($every > 1 && $promotion->starts_at) {
            $start = $promotion->starts_at->copy()->setTimezone($now->getTimezone())->startOfWeek();
            if ((int) round(abs($start->diffInDays($now->copy()->startOfWeek())) / 7) % $every !== 0) {
                return false;
            }
        }

        $time = $now->format('H:i');
        $from = (string) ($schedule['timeFrom'] ?? '');
        $to = (string) ($schedule['timeTo'] ?? '');

        return ($from === '' || $time >= $from) && ($to === '' || $time <= $to);
    }

    /** Featured, then cart promotions, then shipping promotions; each by priority. */
    private function inOrder(Collection $promotions): array
    {
        $rows = $promotions->map(fn (Promotion $promotion) => [$promotion, PromotionRules::of($promotion)])
            ->filter(fn (array $row) => $row[1]['rules'] !== [])
            ->values()
            ->all();
        usort($rows, fn (array $a, array $b) => $this->rank($a) <=> $this->rank($b));

        return $rows;
    }

    private function rank(array $row): array
    {
        [$promotion, $rules] = $row;

        return [
            $promotion->kind === Promotion::KIND_COUPON ? 1 : 0,
            $promotion->is_featured ? 0 : 1,
            PromotionRules::isShipping($rules) ? 1 : 0,
            (int) $promotion->priority > 0 ? 0 : 1,
            (int) $promotion->priority,
            (int) $promotion->id,
        ];
    }

    private function cart(array $items, PromotionSetting $settings, int $decimals): PromotionCart
    {
        $ids = array_values(array_unique(array_filter(array_map(fn ($item) => (int) ($item['product_id'] ?? 0), $items))));
        $catalog = $this->catalog($ids);

        $lines = [];
        foreach (array_values($items) as $index => $item) {
            $id = (int) ($item['product_id'] ?? 0);
            $price = (float) ($item['price'] ?? 0);
            if ((int) ($item['quantity'] ?? 0) < 1
                || ($price <= 0 && !$settings->allow_zero_price_products)
                || (!empty($item['custom']) && !$settings->allow_custom_price_overrides)) {
                continue;
            }
            $lines[$index] = ['quantity' => (int) $item['quantity'], 'price' => $price, 'discount' => 0.0]
                + ($catalog[$id] ?? ['products' => [$id], 'categories' => [], 'brand' => 0, 'onSale' => false]);
        }

        return new PromotionCart($lines, $decimals, (bool) $settings->calculate_cumulatively && !$settings->calculate_independently);
    }

    // ------------------------------------------------------------ data (overridable in tests)

    /** Active promotions of now: automatic ones, and those whose code was given. */
    /**
     * A store whose checkout migration has not run yet is priced as before:
     * an order could not save which promotions it used.
     */
    protected function isInstalled(): bool
    {
        return DB::connection('tenant')->getSchemaBuilder()->hasTable('order_promotions');
    }

    protected function activePromotions(int $storeId, array $codes, PromotionResult $result): Collection
    {
        $active = fn ($query) => $query->where('store_id', $storeId)
            ->where('status', Promotion::STATUS_ACTIVE)
            ->where(fn ($date) => $date->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn ($date) => $date->whereNull('ends_at')->orWhere('ends_at', '>', now()))
            ->where(fn ($uses) => $uses->whereNull('max_redemptions')->orWhereColumn('redemptions', '<', 'max_redemptions'));

        $promotions = $active(Promotion::query())->where('kind', Promotion::KIND_AUTOMATIC)->get();

        foreach (array_unique(array_filter(array_map(fn ($code) => strtoupper(trim((string) $code)), $codes))) as $code) {
            $row = PromotionCouponCode::query()->where('store_id', $storeId)->where('code', $code)
                ->where('status', '!=', 'used')
                ->where(fn ($date) => $date->whereNull('valid_from')->orWhere('valid_from', '<=', now()))
                ->where(fn ($date) => $date->whereNull('valid_until')->orWhere('valid_until', '>', now()))
                ->first();
            $promotion = $row ? $active(Promotion::query())->where('kind', Promotion::KIND_COUPON)->find($row->promotion_id) : null;
            if (!$promotion) {
                $result->invalidCodes[] = $code;
                continue;
            }
            $result->codes[$promotion->id] = ['id' => (int) $row->id, 'code' => $row->code];
            $promotions->push($promotion);
        }

        return $promotions->unique('id')->filter(fn (Promotion $promotion) => $this->isScheduledNow($promotion, $storeId))->values();
    }

    protected function settings(int $storeId): PromotionSetting
    {
        return PromotionSetting::query()->where('store_id', $storeId)->first()
            ?? new PromotionSetting(['calculate_independently' => true]);
    }

    /** "Limit uses per customer", counted on the orders that used the promotion. */
    protected function customerMayUse(Promotion $promotion, array $context, int $storeId): bool
    {
        $limit = (int) $promotion->per_customer_limit;
        $userId = (int) ($context['userId'] ?? 0);
        $email = strtolower(trim((string) ($context['email'] ?? '')));
        if ($limit < 1 || ($userId < 1 && $email === '')) {
            return true;
        }

        return DB::connection('tenant')->table('order_promotions')
            ->where('store_id', $storeId)
            ->where('promotion_id', $promotion->id)
            ->where(fn ($query) => $query
                ->when($userId > 0, fn ($match) => $match->orWhere('user_id', $userId))
                ->when($email !== '', fn ($match) => $match->orWhere('email', $email)))
            ->count() < $limit;
    }

    /**
     * What product filters look at. A filter for a product or category also
     * counts the product's variants.
     *
     * @return array<int, array{products: int[], categories: int[], brand: int, onSale: bool}>
     */
    protected function catalog(array $productIds): array
    {
        $roots = SellableItems::roots($productIds);
        $all = array_values(array_unique(array_merge($productIds, array_values($roots))));
        $products = DB::connection('tenant')->table('products')->whereIn('id', $all)
            ->get(['id', 'brand_id', 'category_id', 'price', 'sale_price'])->keyBy('id');
        $categories = [];
        foreach (DB::connection('tenant')->table('category_product')->whereIn('product_id', $all)->get(['product_id', 'category_id']) as $row) {
            $categories[(int) $row->product_id][] = (int) $row->category_id;
        }

        $result = [];
        foreach ($productIds as $id) {
            $root = (int) ($roots[$id] ?? $id);
            $row = $products->get($id);
            $main = $products->get($root) ?? $row;
            $result[$id] = [
                'products'   => array_values(array_unique([$id, $root])),
                'categories' => array_values(array_unique(array_merge($categories[$root] ?? [], $categories[$id] ?? [], array_filter([(int) $main?->category_id])))),
                'brand'      => (int) ($main->brand_id ?? $row->brand_id ?? 0),
                'onSale'     => (float) ($row->sale_price ?? 0) > 0 && (float) $row->sale_price < (float) $row->price,
            ];
        }

        return $result;
    }

    /** A gift is given only while the store can sell it. */
    protected function giftProduct(int $storeId, int $productId, int $quantity): ?Product
    {
        $product = Product::query()->where('store_id', $storeId)->find($productId);

        return $product && app(\App\Services\StockPolicy::class)->canSell($product, $quantity) ? $product : null;
    }

    protected function zoneId(int $storeId, array $shipment): ?int
    {
        return app(\App\Services\Shipping\ShippingZoneMatcher::class)
            ->match($storeId, $shipment['countryCode'] ?? null, $shipment['state'] ?? null, $shipment['postalCode'] ?? null)?->id;
    }
}
