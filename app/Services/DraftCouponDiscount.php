<?php

namespace App\Services;

use App\Models\CouponCode;

/**
 * Coupon discount of a draft order (merchant quote) for its current items
 * and shipping, by the coupon's rules (CouponDiscountCalculator): discount
 * type, applies-to products/categories, minimum purchase, exclude cart-level
 * discounts and usage limits.
 *
 * Draft amounts are kept in the store's default currency (draft line prices
 * are the catalog / override prices), so no exchange rate is applied.
 *
 * Returns 0 when the coupon's rules do not allow it for these items (e.g.
 * its product was removed from the cart, the minimum purchase is no longer
 * met, or it was disabled). Returns null when there is no coupon code or no
 * coupon of this store has that code (e.g. a code typed by the merchant on a
 * dashboard draft): the caller then keeps the draft's existing discount, as
 * before. Place-order validates the coupon again with the checkout's own
 * items, shipping and address.
 */
class DraftCouponDiscount
{
    public function __construct(private CouponDiscountCalculator $calculator) {}

    /**
     * @param array<int, array{product_id: int, quantity: int, price: float}> $items
     */
    public function calculate(int $storeId, ?string $couponCode, array $items, float $shippingCost, float $manualDiscount = 0.0, ?object $user = null): ?float
    {
        $couponCode = trim((string) $couponCode);
        if ($couponCode === '') {
            return null;
        }

        $coupon = $this->findCoupon($storeId, $couponCode);
        if (!$coupon) {
            return null;
        }

        if (!filter_var($coupon->enabled, FILTER_VALIDATE_BOOLEAN)) {
            return 0.0;
        }

        $result = $this->calculator->calculate($coupon, $items, [
            'shippingCost'   => max(0.0, $shippingCost),
            'exchangeRate'   => 1.0,
            'decimals'       => $this->decimals($storeId),
            'manualDiscount' => $manualDiscount,
            'userId'         => $user->id ?? null,
            'email'          => $user->email ?? null,
        ]);

        return $result['valid'] ? (float) $result['discount'] : 0.0;
    }

    // ------------------------------------------------------------ data (overridable in tests)

    protected function findCoupon(int $storeId, string $couponCode): ?CouponCode
    {
        return CouponCode::query()
            ->where('store_id', $storeId)
            ->where('couponCode', $couponCode)
            ->first();
    }

    protected function decimals(int $storeId): int
    {
        return app(CurrencyPrecision::class)->defaultDecimals($storeId);
    }
}
