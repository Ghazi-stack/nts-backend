<?php

namespace App\Services;

use App\Models\UserCartContext;

class CartContextService
{
    /**
     * Get the current quote token for the current identity.
     *
     * Logged-in user:
     *   store_id + user_id
     *
     * Guest:
     *   store_id + session_id
     */
    public function getCurrentQuoteToken(
        int $storeId,
        $user = null,
        ?string $sessionId = null
    ): ?string {
        $query = UserCartContext::query()
            ->where('store_id', $storeId);

        if ($user) {
            $query->where('user_id', $user->id);
        } else {
            if (!$sessionId) {
                return null;
            }

            // Every spelling of this guest session (quoted rows saved
            // before X-Session-ID was normalized).
            $query->whereNull('user_id')
                ->whereIn('session_id', \App\Support\GuestSession::spellings($sessionId, [$sessionId]));
        }

        return $query->value('quote_token');
    }

    /**
     * Set the current draft for the current identity.
     */
    public function setCurrentDraft(
        int $storeId,
        $user = null,
        ?string $sessionId = null,
        string $quoteToken = ''
    ): UserCartContext {
        if ($user) {
            return UserCartContext::updateOrCreate(
                [
                    'store_id' => $storeId,
                    'user_id'  => $user->id,
                ],
                [
                    'session_id' => null,
                    'quote_token' => $quoteToken,
                ]
            );
        }

        return UserCartContext::updateOrCreate(
            [
                'store_id'   => $storeId,
                'session_id' => $sessionId,
            ],
            [
                'user_id'    => null,
                'quote_token' => $quoteToken,
            ]
        );
    }

    /**
     * Switch the current identity back to the normal cart.
     */
    public function setNormalCart(
        int $storeId,
        $user = null,
        ?string $sessionId = null
    ): UserCartContext {
        if ($user) {
            return UserCartContext::updateOrCreate(
                [
                    'store_id' => $storeId,
                    'user_id'  => $user->id,
                ],
                [
                    'session_id' => null,
                    'quote_token' => null,
                ]
            );
        }

        return UserCartContext::updateOrCreate(
            [
                'store_id'   => $storeId,
                'session_id' => $sessionId,
            ],
            [
                'user_id'    => null,
                'quote_token' => null,
            ]
        );
    }

    /**
     * Delete a signed-in shopper's saved cart shipping rate
     * (cart_shipping_rates) after their order was placed.
     *
     * The saved rate only restores the shopper's selection in the storefront
     * UI. Checkout never reads it: order-calculate and place-order re-quote the
     * method sent in their own request. It is removed with the cart it was
     * saved for, so the next cart does not show a stale selection.
     *
     * $quoteToken: the draft that was checked out (only that draft's rate is
     * deleted), or null for the normal cart (only the normal cart's rate).
     * Never throws: a cleanup failure is logged and must not change the order
     * result. Returns the number of deleted rows.
     */
    public function clearSavedShippingRate(int $storeId, $user, ?string $quoteToken = null): int
    {
        if ($storeId < 1 || !$user) {
            return 0;
        }

        try {
            $query = \App\Models\CartShippingRate::query()
                ->where('store_id', $storeId)
                ->where('user_id', $user->id);

            if ($quoteToken !== null && $quoteToken !== '') {
                $query->where('quote_token', $quoteToken);
            } else {
                $query->where(function ($normalQuery) {
                    $normalQuery->whereNull('quote_token')->orWhere('quote_token', '');
                });
            }

            return $query->delete();
        } catch (\Throwable $exception) {
            \Illuminate\Support\Facades\Log::warning('Saved cart shipping rate could not be cleared after the order was placed.', [
                'store_id' => $storeId,
                'user_id' => $user->id,
                'exception_type' => get_class($exception),
                'error' => $exception->getMessage(),
            ]);

            return 0;
        }
    }

    /**
     * Check whether the current identity has an active draft.
     */
    public function isDraftActive(
        int $storeId,
        $user = null,
        ?string $sessionId = null
    ): bool {
        return !empty(
            $this->getCurrentQuoteToken(
                $storeId,
                $user,
                $sessionId
            )
        );
    }
}