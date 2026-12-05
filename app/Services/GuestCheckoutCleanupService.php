<?php

namespace App\Services;

use App\Models\Cart;
use App\Models\CartShippingRate;
use App\Models\CheckoutFormData;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Clears a guest's normal cart, its shipping selection and its saved
 * checkout form after that guest's order has been placed and committed.
 *
 * The cart and checkout-form APIs store the normalized X-Session-ID
 * (App\Support\GuestSession). Rows saved earlier hold the value exactly as the
 * storefront sent it (often wrapped in quotes), so rows are matched by every
 * spelling of that one session, never by store or cart ID alone.
 *
 * Deleting is idempotent: running it again (retried request, redelivered
 * webhook) finds nothing more to delete. A failure is logged and never
 * changes the outcome of the order that was already placed.
 */
class GuestCheckoutCleanupService
{
    /**
     * @param int $storeId stores.legacy_store_id of the current tenant
     * @param string $sessionId the guest session saved on the order
     * @param array $receivedSessionValues header values as received, kept only when they are the same session
     * @param DateTimeInterface|null $cartsAddedBefore keep cart items added after this moment (checkout started earlier)
     * @param array $orderIds for the log only
     * @return array{carts:int, shippingRates:int, checkoutForms:int}
     */
    public function clearGuestSession(
        int $storeId,
        string $sessionId,
        array $receivedSessionValues = [],
        ?DateTimeInterface $cartsAddedBefore = null,
        array $orderIds = []
    ): array {
        $result = ['carts' => 0, 'shippingRates' => 0, 'checkoutForms' => 0];
        $sessionValues = self::sessionValues($sessionId, $receivedSessionValues);
        if ($storeId < 1 || $sessionValues === []) {
            return $result;
        }

        try {
            DB::connection('tenant')->transaction(function () use ($storeId, $sessionValues, $cartsAddedBefore, &$result) {
                $cartIds = $this->normalCartQuery(Cart::query(), $storeId, $sessionValues)
                    ->where(function ($query) {
                        $query->where('isdraftcart', 0)->orWhereNull('isdraftcart');
                    })
                    ->when($cartsAddedBefore, fn ($query) => $query->where('created_at', '<=', $cartsAddedBefore))
                    ->pluck('id')
                    ->all();

                if ($cartIds === []) {
                    return;
                }

                // Soft delete, as CartController::clearCart does.
                $result['carts'] = Cart::query()->whereIn('id', $cartIds)->delete();

                // The session's shipping selection for those cart items.
                $result['shippingRates'] = $this->normalCartQuery(CartShippingRate::query(), $storeId, $sessionValues)
                    ->where(function ($query) use ($cartIds) {
                        foreach ($cartIds as $cartId) {
                            $query->orWhereJsonContains('cart_ids', (int) $cartId)
                                ->orWhereJsonContains('cart_ids', (string) $cartId);
                        }
                    })
                    ->delete();
            });
        } catch (Throwable $exception) {
            Log::warning('Guest cart could not be cleared after the order was placed.', [
                'store_id' => $storeId,
                'order_ids' => $orderIds,
                'exception_type' => get_class($exception),
                'error' => $exception->getMessage(),
            ]);
        }

        try {
            $result['checkoutForms'] = $this->normalCartQuery(CheckoutFormData::query(), $storeId, $sessionValues)->delete();
        } catch (Throwable $exception) {
            Log::warning('Guest checkout form data could not be cleared after the order was placed.', [
                'store_id' => $storeId,
                'order_ids' => $orderIds,
                'exception_type' => get_class($exception),
                'error' => $exception->getMessage(),
            ]);
        }

        return $result;
    }

    /**
     * The spellings of one guest session: the normalized value, the value
     * wrapped in quotes, and any received value that normalizes to it.
     *
     * @return string[]
     */
    public static function sessionValues(string $sessionId, array $receivedSessionValues = []): array
    {
        return \App\Support\GuestSession::spellings($sessionId, $receivedSessionValues);
    }

    /** Guest rows of this session in the normal (non-draft) cart context. */
    private function normalCartQuery($query, int $storeId, array $sessionValues)
    {
        return $query
            ->where('store_id', $storeId)
            ->whereNull('user_id')
            ->whereIn('session_id', $sessionValues)
            ->where(function ($query) {
                $query->whereNull('quote_token')->orWhere('quote_token', '');
            });
    }
}
