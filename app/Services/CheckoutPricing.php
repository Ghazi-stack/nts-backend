<?php

namespace App\Services;

use App\Models\Currency;
use App\Models\Order;
use App\Models\Product;
use App\Services\Shipping\ShippingPackageBuilder;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Authoritative checkout amounts, shared by order-calculate and place-order
 * so both price the same cart identically. Every amount comes from the
 * store's own records (product price, currency settings, the shopper's
 * server-side draft), never from the request.
 *
 * Currency convention (CurrencyConverter): catalog prices are in the store
 * default currency; currencies.exchange_rate is "1 default = X of this
 * currency"; the default currency's rate is always 1. Amounts are converted
 * with exact decimals and rounded half-up to the charge currency's decimals.
 */
class CheckoutPricing
{
    public function __construct(private CurrencyConverter $converter)
    {
    }

    /**
     * The charge currency's exchange rate as a float for the existing
     * checkout code (coupon context, shipping discount).
     *
     * @throws \InvalidArgumentException when a non-default currency has no valid rate
     */
    public function exchangeRate(Currency $currency): float
    {
        return (float) $this->converter->rate($currency);
    }

    /**
     * One checkout line: the product's selling price (base currency: sale
     * price and bulk pricing included), its converted unit price and the line
     * total in the charge currency. $pricingQuantity is the product's quantity
     * over all addresses, which decides the bulk pricing tier.
     *
     * @return array{unitPrice: float, convertedPrice: float, lineTotal: float}
     */
    public function line(Product $product, int $quantity, Currency $currency, ?int $pricingQuantity = null): array
    {
        $unitPrice = ShippingPackageBuilder::catalogPrice($product, $pricingQuantity ?? $quantity);
        $converted = $this->converter->fromDefault($unitPrice, $currency);
        $lineTotal = BigDecimal::of($converted)->multipliedBy($quantity)
            ->toScale($this->decimals($currency), RoundingMode::HALF_UP);

        return [
            'unitPrice'      => $unitPrice,
            'convertedPrice' => (float) $converted,
            'lineTotal'      => (float) (string) $lineTotal,
        ];
    }

    /**
     * A line at a staff-set unit price (dashboard "Manually set the price"),
     * already in $currency. Same shape as line(); unitPrice is the custom price.
     */
    public function customLine(float $customPrice, int $quantity, Currency $currency): array
    {
        $unitPrice = round(max(0.0, $customPrice), $this->decimals($currency));
        $lineTotal = BigDecimal::of((string) $unitPrice)->multipliedBy($quantity)
            ->toScale($this->decimals($currency), RoundingMode::HALF_UP);

        return [
            'unitPrice'      => $unitPrice,
            'convertedPrice' => $unitPrice,
            'lineTotal'      => (float) (string) $lineTotal,
        ];
    }

    /**
     * A draft's staff-set unit prices (dashboard "Manually set the price",
     * order_cart_item_products), keyed by product id, in the draft's own
     * currency; the latest row per product. Empty without a draft.
     *
     * @return array<int, float>
     */
    /**
     * The draft's own shipping, kept like its prices (a merchant quote): the
     * draft's shipping cost in the charge currency, its saved shipping
     * snapshot and method id. Null, so shipping is quoted as usual, when there
     * is no draft, the draft has no shipping set, the shopper changed the
     * quote's lines (products or quantities differ from the draft cart) or
     * picked another shipping method.
     *
     * @param array<int, array{product_id: int|string, quantity: int|string}> $products
     * @return array{cost: float, methodId: ?int, snapshot: array}|null
     */
    public function draftShipping(?Order $draft, array $products, mixed $methodId, Currency $currency): ?array
    {
        if (!$draft) {
            return null;
        }
        // A draft of custom products only has no cart lines: its quote is
        // unchanged while the shopper sends no products either.
        $customOnly = empty($products) && $this->isCustomOnlyDraft($draft);
        if (empty($products) && !$customOnly) {
            return null;
        }

        $draftUrl = (string) ($draft->isdrafturl ?? '');
        $quoteToken = str_contains($draftUrl, 'quoteToken=')
            ? substr($draftUrl, strpos($draftUrl, 'quoteToken=') + 11)
            : null;
        if (!$quoteToken) {
            return null;
        }

        $snapshot = $draft->billingInformation?->shipping_data ?? [];
        if (is_string($snapshot)) {
            $snapshot = json_decode($snapshot, true) ?: [];
        }
        $snapshot = is_array($snapshot) ? $snapshot : [];
        $draftCost = (float) ($draft->shipping_cost ?? 0);
        if (empty($snapshot) && $draftCost <= 0) {
            return null;
        }
        // The merchant's shipping counts only while it is still the draft's
        // (as BigCommerce): a cart change resets the draft's shipping and a
        // shopper's newly saved rate replaces it; the checkout then quotes.
        $savedTotal = $snapshot['total_charge'] ?? null;
        if (is_numeric($savedTotal) && abs((float) $savedTotal - $draftCost) > 0.005) {
            return null;
        }

        $draftMethodId = isset($snapshot['method_id']) && is_numeric($snapshot['method_id'])
            ? (int) $snapshot['method_id']
            : null;
        if ($methodId !== null && $methodId !== '' && (int) $methodId !== $draftMethodId) {
            return null;
        }

        $requested = [];
        foreach ($products as $item) {
            $productId = (int) ($item['product_id'] ?? 0);
            $requested[$productId] = ($requested[$productId] ?? 0) + (int) ($item['quantity'] ?? 0);
        }
        $draftLines = \App\Models\Cart::query()
            ->where('store_id', $draft->store_id)
            ->where('user_id', $draft->user_id)
            ->where('quote_token', $quoteToken)
            ->where('isdraftcart', 1)
            ->get(['product_id', 'quantity'])
            ->groupBy(fn ($row) => (int) $row->product_id)
            ->map(fn ($rows) => (int) $rows->sum('quantity'))
            ->all();
        ksort($requested);
        ksort($draftLines);
        if (($draftLines === [] && !$customOnly) || $draftLines !== $requested) {
            return null;
        }

        // Saved in the draft's currency; converted only for another one.
        $cost = $this->savedManualDiscount(
            $draftCost,
            $draft->currency_code,
            (float) ($draft->exchange_rate ?? 0),
            $draft->store_id,
            $currency
        )['charge'];

        return [
            'cost'     => $cost,
            'methodId' => $draftMethodId,
            'snapshot' => array_merge($snapshot, [
                'method_id'    => $draftMethodId,
                'total_charge' => $cost,
                'currency'     => strtoupper((string) $currency->code),
            ]),
        ];
    }

    /**
     * Multi-address draft (dashboard): each checkout destination that is
     * still one of the draft's consignments (same address, same products
     * and quantities, same shipping method) keeps the merchant's shipping
     * for it, handling fee included, instead of the new quote, as a
     * single-address draft keeps its shipping (draftShipping). Any other
     * destination keeps its quote. Destinations are returned unchanged for
     * any other order.
     *
     * @param array $destinations quoted destinations (resolveMultiDestinationQuotes)
     */
    public function draftConsignmentShipping(?Order $draft, array $destinations, Currency $currency): array
    {
        try {
            if (!$draft || !$draft->is_draft || !$draft->is_multi_address || !\App\Models\OrderConsignment::installed()) {
                return $destinations;
            }
            $consignments = \App\Models\OrderConsignment::where('order_id', $draft->id)->orderBy('sequence')->orderBy('id')->get();
            if ($consignments->isEmpty()) {
                return $destinations;
            }
            // Only while the merchant's shipping is still the draft's: a
            // cart change resets the draft's shipping, then every address
            // is quoted (as BigCommerce re-quotes a changed draft).
            if (abs((float) $consignments->sum(fn ($consignment) => (float) $consignment->shipping_cost) - (float) $draft->shipping_cost) > 0.005) {
                return $destinations;
            }
            $items = \App\Models\OrderItem::where('order_id', $draft->id)->get();
            $used = [];

            foreach ($destinations as $index => $destination) {
                foreach ($consignments as $consignment) {
                    if (isset($used[$consignment->id]) || !$this->sameConsignment($destination, $consignment, $items)) {
                        continue;
                    }
                    $used[$consignment->id] = true;
                    $draftCost = (float) $consignment->shipping_cost;
                    // Saved in the draft's currency; converted only for another one.
                    $cost = $this->savedManualDiscount(
                        $draftCost,
                        $draft->currency_code,
                        (float) ($draft->exchange_rate ?? 0),
                        $draft->store_id,
                        $currency
                    )['charge'];
                    $ratio = $draftCost > 0 ? $cost / $draftCost : 1.0;
                    $snapshot = is_array($consignment->shipping_data) ? $consignment->shipping_data : [];
                    foreach (['shipping_charge', 'handling_fee'] as $amountKey) {
                        if (isset($snapshot[$amountKey]) && is_numeric($snapshot[$amountKey])) {
                            $snapshot[$amountKey] = round((float) $snapshot[$amountKey] * $ratio, 6);
                        }
                    }
                    if (isset($snapshot['breakdown']['handling_fee']) && is_numeric($snapshot['breakdown']['handling_fee'])) {
                        $snapshot['breakdown']['handling_fee'] = round((float) $snapshot['breakdown']['handling_fee'] * $ratio, 6);
                    }
                    $snapshot = array_merge($snapshot, [
                        'method_id'    => (int) $consignment->shipping_method_id,
                        'total_charge' => $cost,
                        'currency'     => strtoupper((string) $currency->code),
                    ]);

                    $destinations[$index]['shippingCost']   = $cost;
                    $destinations[$index]['shippingData']   = $snapshot;
                    $destinations[$index]['shippingMethod'] = $consignment->shipping_method ?? ($destination['shippingMethod'] ?? null);
                    $destinations[$index]['serviceType']    = $consignment->service_type ?? ($destination['serviceType'] ?? null);
                    $destinations[$index]['isDraftShipping'] = true;
                    break;
                }
            }

            return $destinations;
        } catch (\Throwable $e) {
            // The quoted shipping stays: a checkout never fails on this.
            report($e);

            return $destinations;
        }
    }

    /**
     * Whether a checkout destination is still this consignment of the draft:
     * the same address (country, state, postal code, and city when both
     * have one), the same shipping method and the same products and
     * quantities (catalog products by id, custom products by customItemId).
     */
    private function sameConsignment(array $destination, \App\Models\OrderConsignment $consignment, $items): bool
    {
        $to = is_array($destination['destination'] ?? null) ? $destination['destination'] : [];
        $norm = static fn ($value) => strtoupper(preg_replace('/\s+/', '', trim((string) $value)));

        $country = $to['country_code'] ?? $to['countryCode'] ?? $destination['countryCode'] ?? $destination['country'] ?? null;
        $state = $to['state'] ?? $destination['state'] ?? null;
        $zip = $to['postal_code'] ?? $to['postalCode'] ?? $destination['zip'] ?? null;
        $city = $to['city'] ?? $destination['city'] ?? null;
        if ($norm($country) !== $norm($consignment->country)
            || $norm($state) !== $norm($consignment->state)
            || $norm($zip) !== $norm($consignment->zip)) {
            return false;
        }
        if ($norm($city) !== '' && $norm($consignment->city) !== '' && strtolower(trim((string) $city)) !== strtolower(trim((string) $consignment->city))) {
            return false;
        }

        $methodId = $destination['methodId'] ?? $destination['method_id'] ?? null;
        if (!is_numeric($methodId) || (int) $methodId !== (int) $consignment->shipping_method_id) {
            return false;
        }

        $wanted = [];
        foreach ($destination['products'] ?? [] as $line) {
            $quantity = (int) ($line['quantity'] ?? 0);
            if (!empty($line['customItemId'])) {
                $key = 'c' . (int) $line['customItemId'];
            } elseif (!empty($line['custom'])) {
                return false; // A new custom line, not one of the draft's.
            } else {
                $key = 'p' . (int) ($line['product_id'] ?? $line['productId'] ?? 0);
            }
            $wanted[$key] = ($wanted[$key] ?? 0) + $quantity;
        }
        $saved = [];
        foreach ($items->where('consignment_id', $consignment->id) as $item) {
            $key = $item->isCustomLine() ? 'c' . (int) $item->id : 'p' . (int) $item->product_id;
            $saved[$key] = ($saved[$key] ?? 0) + (int) $item->quantity;
        }
        ksort($wanted);
        ksort($saved);

        return $wanted !== [] && $wanted === $saved;
    }

    /**
     * A merchant draft of custom products only (dashboard "Add a custom
     * product", no catalog product): it has custom order items and no cart
     * lines under its quote token. Such a draft is checked out with no cart
     * products, as BigCommerce allows. False for any other draft or order.
     */
    /**
     * The signed-in shopper's current draft (merchant quote opened from its
     * link) in this store, or null: a guest, a normal cart, or a quote token
     * of another store or user. Never read from the request body.
     */
    public function currentDraftFor(int $storeId, ?object $user): ?Order
    {
        if (!$storeId || !$user) {
            return null;
        }
        try {
            $quoteToken = app(\App\Services\CartContextService::class)->getCurrentQuoteToken($storeId, $user, null);
            if (!is_string($quoteToken) || $quoteToken === '') {
                return null;
            }
            $payload = app(\App\Services\DraftQuoteService::class)->decode($quoteToken);
        } catch (\Throwable $e) {
            return null;
        }
        if ((int) ($payload['store_id'] ?? 0) !== $storeId
            || (int) ($payload['user_id'] ?? 0) !== (int) $user->id
            || (int) ($payload['order_id'] ?? 0) <= 0) {
            return null;
        }

        return Order::query()
            ->where('id', (int) $payload['order_id'])
            ->where('store_id', $storeId)
            ->where('user_id', $user->id)
            ->where('is_draft', 1)
            ->first();
    }

    public function isCustomOnlyDraft(?Order $draft): bool
    {
        if (!$draft || !(bool) $draft->is_draft || !\App\Models\OrderItem::customInstalled()) {
            return false;
        }

        $hasCustom = \App\Models\OrderItem::query()
            ->where('order_id', $draft->id)
            ->where('is_custom', true)
            ->exists();
        if (!$hasCustom) {
            return false;
        }

        $draftUrl = (string) ($draft->isdrafturl ?? '');
        $quoteToken = str_contains($draftUrl, 'quoteToken=')
            ? substr($draftUrl, strpos($draftUrl, 'quoteToken=') + 11)
            : null;
        if (!$quoteToken) {
            return true;
        }

        return !\App\Models\Cart::query()
            ->where('store_id', $draft->store_id)
            ->where('user_id', $draft->user_id)
            ->where('quote_token', $quoteToken)
            ->where('isdraftcart', 1)
            ->exists();
    }

    public function draftItemPrices(?Order $draft): array
    {
        if (!$draft) {
            return [];
        }

        $prices = [];
        $rows = \App\Models\OrderCartItemProduct::query()
            ->where('order_id', $draft->id)
            ->orderBy('id')
            ->get(['product_id', 'price']);
        foreach ($rows as $row) {
            $prices[(int) $row->product_id] = (float) $row->price;
        }

        return $prices;
    }

    /**
     * A line at a draft's staff-set unit price, converted from the draft's
     * currency to the charge currency the same way as its manual discount.
     */
    public function draftLine(float $draftPrice, Order $draft, int $quantity, Currency $currency): array
    {
        $charge = $this->savedManualDiscount(
            $draftPrice,
            $draft->currency_code,
            (float) ($draft->exchange_rate ?? 0),
            $draft->store_id,
            $currency
        )['charge'];

        return $this->customLine($charge, $quantity, $currency);
    }

    /** Sum of amounts, exact, rounded to the currency's decimals. */
    public function sum(array $amounts, Currency $currency): float
    {
        $total = BigDecimal::zero();
        foreach ($amounts as $amount) {
            $total = $total->plus(BigDecimal::of($this->converter->round($amount, $currency)));
        }

        return (float) (string) $total->toScale($this->decimals($currency), RoundingMode::HALF_UP);
    }

    /**
     * A draft order's manual discount in the charge currency and in the base
     * currency. The dashboard stores it in the draft's own currency
     * (orders.currency_code / orders.exchange_rate), so it is converted only
     * when the shopper checks out in another currency.
     *
     * @return array{charge: float, base: float}
     */
    public function draftManualDiscount(?Order $draft, Currency $currency): array
    {
        return $this->savedManualDiscount(
            $draft ? (float) ($draft->manual_discount ?? 0) : 0.0,
            $draft?->currency_code,
            $draft ? (float) ($draft->exchange_rate ?? 0) : null,
            $draft?->store_id,
            $currency
        );
    }

    /**
     * A manual discount saved on the server (a draft order, or a staff
     * member's pending discount) in the currency it was saved in, as an
     * amount in the charge currency and in the base currency.
     *
     * @return array{charge: float, base: float}
     */
    public function savedManualDiscount(float $amount, ?string $savedCurrencyCode, ?float $savedExchangeRate, ?int $storeId, Currency $currency): array
    {
        $amount = max(0.0, $amount);
        if ($amount <= 0) {
            return ['charge' => 0.0, 'base' => 0.0];
        }

        $chargeRate = BigDecimal::of($this->converter->rate($currency));
        $draftCode = strtoupper((string) ($savedCurrencyCode ?? ''));
        $draftRate = (float) ($savedExchangeRate ?? 0);

        if ($draftCode === '' || $draftCode === strtoupper((string) $currency->code) || $draftRate <= 0) {
            $charge = BigDecimal::of($this->converter->round($amount, $currency));
        } else {
            $charge = BigDecimal::of((string) $amount)
                ->multipliedBy($chargeRate)
                ->dividedBy(BigDecimal::of(sprintf('%.6F', $draftRate)), $this->decimals($currency), RoundingMode::HALF_UP);
        }

        return [
            'charge' => (float) (string) $charge,
            // Base (store default) currency amount at that currency's precision.
            'base'   => round(
                (float) (string) $charge->dividedBy($chargeRate, 6, RoundingMode::HALF_UP),
                app(\App\Services\CurrencyPrecision::class)->defaultDecimals($storeId ?? $currency->store_id)
            ),
        ];
    }

    private function decimals(Currency $currency): int
    {
        return $this->converter->decimals($currency);
    }
}
