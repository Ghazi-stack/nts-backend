<?php

namespace App\Services\Checkout;

use App\Models\Currency;
use App\Models\Order;
use App\Models\Promotion;
use App\Models\PromotionCouponCode;
use App\Services\Catalog\PriceContext;
use App\Services\CheckoutPricing;
use App\Services\GiftCertificates\GiftCertificateService;
use App\Services\Promotions\PromotionEngine;
use App\Services\Promotions\PromotionResult;
use App\Support\ApiCase;
use App\Support\GuestSession;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Promotions and gift certificates of one checkout, shared by
 * order-calculate, place-order, express checkout and dashboard orders so all
 * of them reach the same total:
 *
 *   products + shipping - promotions - coupon - manual discount
 *   + bought gift certificates - redeemed gift certificates
 *
 * A checkout without promotions and gift certificates is priced exactly as
 * before.
 */
class CheckoutAdjustments
{
    public function __construct(private PromotionEngine $engine, private GiftCertificateService $giftCertificates)
    {
    }

    // ------------------------------------------------------------ request

    /**
     * New optional request keys: promotionCodes, giftCertificateCodes and
     * giftCertificateItemIds (the cart certificates bought with this order).
     *
     * @return array{promotionCodes: string[], giftCertificateCodes: string[], giftCertificateItemIds: int[], useStoreCredit: bool}
     */
    public function input(Request $request): array
    {
        $input = ApiCase::camelInput($request->only([
            'promotionCodes', 'promotion_codes', 'giftCertificateCodes', 'gift_certificate_codes',
            'giftCertificateItemIds', 'gift_certificate_item_ids', 'useStoreCredit', 'use_store_credit',
        ]));
        $validated = validator($input, [
            'promotionCodes'           => 'nullable|array|max:20',
            'promotionCodes.*'         => 'required|string|max:120',
            'giftCertificateCodes'     => 'nullable|array|max:20',
            'giftCertificateCodes.*'   => 'required|string|max:50',
            'giftCertificateItemIds'   => 'nullable|array|max:50',
            'giftCertificateItemIds.*' => 'required|integer|min:1',
            // New optional: pay with the signed-in customer's store credit.
            'useStoreCredit'           => 'nullable|boolean',
        ])->validate();

        return [
            'promotionCodes'         => array_values($validated['promotionCodes'] ?? []),
            'giftCertificateCodes'   => array_values($validated['giftCertificateCodes'] ?? []),
            'giftCertificateItemIds' => array_values(array_unique(array_map('intval', $validated['giftCertificateItemIds'] ?? []))),
            'useStoreCredit'         => (bool) ($validated['useStoreCredit'] ?? false),
        ];
    }

    /**
     * The certificates bought with this checkout, from the shopper's own cart.
     *
     * @return Collection|string the cart rows, or why they cannot be bought
     */
    public function purchases(Request $request, int $storeId, ?int $userId, array $ids, string $currencyCode): Collection|string
    {
        if ($ids === []) {
            return collect();
        }
        $items = $this->giftCertificates->cartQuery($storeId, $userId, GuestSession::lookupValuesFromRequest($request))
            ->whereIn('id', $ids)->get();
        if ($items->count() !== count($ids)) {
            return 'A gift certificate is no longer in your cart.';
        }

        return $this->giftCertificates->purchaseProblem($storeId, $items, $currencyCode) ?? $items;
    }

    // ------------------------------------------------------------ promotions

    /**
     * @param array<int, array{product_id: int, quantity: int, price: float, custom?: bool}> $lines order currency
     * @param array<int, array> $shipments see PromotionEngine::evaluate()
     * @param array{codes?: string[], hasCoupon?: bool, userId?: ?int, email?: ?string} $options
     */
    public function promotions(int $storeId, Currency $currency, float $exchangeRate, int $decimals, array $lines, array $shipments, array $options = []): PromotionResult
    {
        return $this->engine->evaluate($lines, $options + [
            'storeId'       => $storeId,
            'currencyCode'  => (string) $currency->code,
            'exchangeRate'  => $exchangeRate,
            'decimals'      => $decimals,
            'customerGroup' => PriceContext::group(),
            'shipments'     => $shipments,
        ]);
    }

    /**
     * A merchant's quote keeps the promotions it was made with: they are not
     * recalculated when the shopper opens or places it. Its free gifts are
     * not cart lines: they are the draft's items of price 0 that the request
     * does not name.
     */
    public function draftPromotions(Order $draft, Currency $currency, array $requestedLines): PromotionResult
    {
        $result = new PromotionResult();
        $requested = array_map(fn ($line) => (int) ($line['product_id'] ?? 0), $requestedLines);
        foreach ($draft->items as $item) {
            if ($item->isCustomLine()) {
                continue; // a custom product of price 0 is not a gift
            }
            if ((float) $item->price <= 0 && !in_array((int) $item->product_id, $requested, true)) {
                $result->freeItems[$item->product_id] = [
                    'productId' => (int) $item->product_id, 'name' => (string) $item->product?->name, 'sku' => $item->product?->sku, 'quantity' => (int) $item->quantity,
                ];
            }
        }
        $saved = (float) ($draft->getAttributes()['promotion_discount'] ?? 0);
        if ($saved <= 0) {
            return $result;
        }
        $total = app(CheckoutPricing::class)->savedManualDiscount(
            $saved, $draft->currency_code, (float) $draft->exchange_rate, (int) $draft->store_id, $currency
        )['charge'];
        $ratio = $total / $saved;
        foreach (DB::connection('tenant')->table('order_promotions')->where('order_id', $draft->id)->orderBy('id')->get() as $row) {
            $result->applied[] = [
                'id' => (int) $row->promotion_id, 'name' => $row->name, 'displayName' => null, 'code' => $row->code,
                'discount' => round($row->discount * $ratio, 6), 'shippingDiscount' => round($row->shipping_discount * $ratio, 6),
            ];
            $result->shippingDiscount += $row->shipping_discount * $ratio;
        }
        $result->shippingDiscount = round(min($result->shippingDiscount, $total), 6);
        $result->itemDiscount = round($total - $result->shippingDiscount, 6);

        return $result;
    }

    /** One shipment of a checkout, as the engine reads it. */
    public static function shipment(?float $cost, float $handlingFee, array $destination, mixed $methodId): array
    {
        return [
            'cost'        => $cost,
            'handlingFee' => $handlingFee,
            'methodId'    => $methodId ? (int) $methodId : null,
            'countryCode' => $destination['country_code'] ?? $destination['countryCode'] ?? null,
            'state'       => $destination['state'] ?? null,
            'postalCode'  => $destination['postal_code'] ?? $destination['postalCode'] ?? null,
        ];
    }

    /** New order-calculate response keys. */
    public static function promotionPayload(PromotionResult $result): array
    {
        return [
            'promotionDiscount'         => $result->discount(),
            'promotionItemDiscount'     => $result->itemDiscount,
            'promotionShippingDiscount' => $result->shippingDiscount,
            'promotions'                => $result->applied,
            'freeItems'                 => array_values($result->freeItems),
            'hasFreeShipping'           => $result->freeShipping,
            'invalidPromotionCodes'     => $result->invalidCodes,
        ];
    }

    // ------------------------------------------------------------ gift certificates

    /** @return array{error: ?string, code: ?string, total: float, rows: array} */
    public function redemption(int $storeId, array $codes, string $currencyCode, float $total, int $decimals, bool $lock = false): array
    {
        return $this->giftCertificates->quote($storeId, $codes, $currencyCode, $total, $decimals, $lock);
    }

    /** New order-calculate response keys. */
    public static function giftCertificatePayload(array $redemption, Collection $purchases): array
    {
        return [
            'giftCertificateAmount' => $redemption['total'],
            'giftCertificates'      => array_map(fn ($row) => [
                'code'             => $row['certificate']->code,
                'amountUsed'       => $row['amount'],
                'balanceBefore'    => (float) $row['certificate']->balance,
                'balanceRemaining' => round((float) $row['certificate']->balance - $row['amount'], 6),
                'currencyCode'     => $row['certificate']->currency_code,
                'expiresAt'        => $row['certificate']->expires_at?->toIso8601String(),
            ], $redemption['rows']),
            'giftCertificatePurchaseTotal' => round((float) $purchases->sum('amount'), 6),
        ];
    }

    // ------------------------------------------------------------ order

    /**
     * Order columns of these amounts. Empty when there is nothing to save,
     * so an ordinary order is written as before; a converted draft that had
     * a promotion always gets its new value.
     */
    public static function orderColumns(float $promotionDiscount, float $giftCertificateAmount = 0.0, float $purchases = 0.0, ?Order $existing = null): array
    {
        $columns = [];
        foreach (['promotion_discount' => $promotionDiscount, 'gift_certificate_amount' => $giftCertificateAmount, 'gift_certificate_purchases' => $purchases] as $column => $amount) {
            if ($amount > 0 || (float) ($existing?->getAttributes()[$column] ?? 0) > 0) {
                $columns[$column] = $amount;
            }
        }

        return $columns;
    }

    /**
     * Splits a combined discount of one destination into its parts, so the
     * parts of all destinations add up to the whole.
     *
     * @param array<string, float> $left what is still to be shared out, by part (reduced here)
     * @return array<string, float>
     */
    public static function splitShare(float $share, array &$left, int $decimals, bool $last): array
    {
        $sum = array_sum($left);
        $parts = [];
        $remaining = $share;
        $lastKey = array_key_last($left);
        foreach ($left as $key => $amount) {
            $part = $last || $key === $lastKey
                ? min($remaining, $last ? $amount : $remaining)
                : min($remaining, round($sum > 0 ? $share * $amount / $sum : 0, $decimals));
            $parts[$key] = round(max(0.0, $part), $decimals);
            $remaining = round($remaining - $parts[$key], $decimals);
        }
        foreach ($parts as $key => $part) {
            $left[$key] = max(0.0, round($left[$key] - $part, $decimals));
        }

        return $parts;
    }

    /**
     * Saves which promotions an order used and, for a placed order, counts
     * the uses. Runs in the checkout transaction with the promotion rows
     * locked, so a limited promotion is never used too often.
     *
     * @return string|null an error message when a promotion was used up meanwhile
     */
    public function recordPromotions(Order $order, PromotionResult $result, ?int $userId, ?string $email): ?string
    {
        if ($result->applied === []) {
            return null;
        }
        $table = fn () => DB::connection('tenant')->table('order_promotions');
        $table()->where('order_id', $order->id)->delete();

        foreach (collect($result->applied)->sortBy('id') as $row) {
            if (!$order->is_draft) {
                $promotion = Promotion::query()->where('store_id', $order->store_id)->lockForUpdate()->find($row['id']);
                if ($promotion) {
                    if ($promotion->max_redemptions !== null && $promotion->redemptions >= $promotion->max_redemptions) {
                        return "The promotion \"{$promotion->name}\" is no longer available. Review your order total and try again.";
                    }
                    $promotion->increment('redemptions');
                }
                if (isset($result->codes[$row['id']]) && !$this->useCode($promotion, $result->codes[$row['id']]['id'])) {
                    return "The code {$result->codes[$row['id']]['code']} has already been used.";
                }
            }
            $table()->insert([
                'store_id' => $order->store_id, 'order_id' => $order->id, 'promotion_id' => $row['id'],
                'name' => $row['displayName'] ?? $row['name'], 'code' => $row['code'],
                'discount' => $row['discount'], 'shipping_discount' => $row['shippingDiscount'],
                'user_id' => $userId, 'email' => $email ? strtolower(trim($email)) : null,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return null;
    }

    /** A generated (bulk) code works once; a single shared code until the promotion's limit. */
    private function useCode(?Promotion $promotion, int $codeId): bool
    {
        $bulk = ($promotion?->coupon['mode'] ?? 'single') === 'bulk';
        $query = PromotionCouponCode::query()->whereKey($codeId);

        return $bulk
            ? $query->where('status', '!=', 'used')->update(['status' => 'used', 'used_at' => now()]) === 1
            : (bool) $query->update(['used_at' => now()]);
    }

    /**
     * Adds the promotion gifts to an order as free lines. A gift that sold
     * out meanwhile is left out; it never stops the order.
     */
    public function addFreeItems(Order $order, PromotionResult $result, callable $reserve): void
    {
        if ($result->freeItems === []) {
            return;
        }
        // Multi-address order: gifts ship to the first address.
        $consignmentId = $order->is_multi_address && \App\Models\OrderConsignment::installed()
            ? \App\Models\OrderConsignment::query()->where('order_id', $order->id)->orderBy('sequence')->value('id')
            : null;
        foreach ($result->freeItems as $gift) {
            $product = \App\Models\Product::query()->where('store_id', $order->store_id)->find($gift['productId']);
            if (!$product) {
                continue;
            }
            $line = $order->items()->create([
                'store_id' => $order->store_id, 'product_id' => $product->id, 'quantity' => $gift['quantity'], 'price' => 0,
            ] + ($consignmentId ? ['consignment_id' => $consignmentId] : []));
            if (!$order->is_draft && !$reserve($order, $line, $product)) {
                $line->delete();
            }
        }
    }

    public function giftCertificates(): GiftCertificateService
    {
        return $this->giftCertificates;
    }
}
