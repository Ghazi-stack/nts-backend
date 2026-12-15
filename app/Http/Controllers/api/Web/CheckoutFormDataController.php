<?php

namespace App\Http\Controllers\Api\Web;

use App\Http\Controllers\Controller;
use App\Models\Cart;
use App\Models\CheckoutFormData;
use App\Services\CartContextService;
use App\Support\ApiCase;
use App\Support\GuestSession;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class CheckoutFormDataController extends Controller
{
    protected CartContextService $cartContext;

    public function __construct(CartContextService $cartContext)
    {
        $this->cartContext = $cartContext;
    }

    /**
     * Save Checkout Form
     */
    public function store(Request $request)
    {
        $storeId = current_store_id();

        if (!$storeId) {
            return response()->json([
                'status' => false,
                'message' => 'Store not selected or token invalid.'
            ], 400);
        }

        $validator = Validator::make($request->all(), [
            'billingFormData' => 'nullable|array',
            'shippingFormData' => 'nullable|array',
        ]);

        if ($validator->fails()) {
            // Same body as the cart endpoints (status + message + errors).
            return response()->json([
                'status' => false,
                'message' => 'Validation failed.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $validated = $validator->validated();

        $user = auth('sanctum')->user();

        /*
        |--------------------------------------------------------------------------
        | Session ID from header (normalized: trimmed, surrounding quotes removed)
        |--------------------------------------------------------------------------
        */
        $sessionId = GuestSession::fromRequest($request);

        /*
        |--------------------------------------------------------------------------
        | Guest user must send session ID
        |--------------------------------------------------------------------------
        */
        if (!$user && !$sessionId) {
            return response()->json([
                'status' => false,
                'message' => 'Session ID is required for guest user.'
            ], 422);
        }

        /*
        |--------------------------------------------------------------------------
        | Get current draft/cart context
        |--------------------------------------------------------------------------
        |
        | If a draft is currently open, this returns its quote token.
        |
        */
        $quoteToken = $this->cartContext->getCurrentQuoteToken(
            $storeId,
            $user,
            $user ? null : $sessionId
        );

        /*
        |--------------------------------------------------------------------------
        | Build lookup conditions
        |--------------------------------------------------------------------------
        */
        $conditions = [
            'store_id' => $storeId,
        ];

        if ($user) {

            $conditions['user_id'] = $user->id;

            /*
            |--------------------------------------------------------------------------
            | Draft checkout
            |--------------------------------------------------------------------------
            */
            if ($quoteToken) {
                $conditions['quote_token'] = $quoteToken;
            } else {

                /*
                |--------------------------------------------------------------------------
                | Normal cart checkout
                |--------------------------------------------------------------------------
                |
                | quote_token must be NULL for normal checkout.
                |
                */
                $conditions['quote_token'] = null;
            }

        } else {

            /*
            |--------------------------------------------------------------------------
            | Guest checkout
            |--------------------------------------------------------------------------
            */
            $conditions['session_id'] = $sessionId;

            if ($quoteToken) {
                $conditions['quote_token'] = $quoteToken;
            } else {
                $conditions['quote_token'] = null;
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Save checkout form
        |--------------------------------------------------------------------------
        */
        $values = [
            'user_id' => $user?->id,
            'session_id' => $user ? null : $sessionId,
            'quote_token' => $quoteToken,

            'billing_form_data' =>
                $validated['billingFormData'] ?? null,

            'shipping_form_data' =>
                $validated['shippingFormData'] ?? null,
        ];

        // Upsert. A guest row saved before the session was normalized (for
        // example with quotes) is found by any spelling of the same session
        // and updated to the normalized value.
        $lookupConditions = $conditions;
        unset($lookupConditions['session_id']);
        $checkout = CheckoutFormData::query()
            ->where($lookupConditions)
            ->when(!$user, fn ($query) => $query->whereIn(
                'session_id',
                GuestSession::spellings($sessionId, [$request->header('X-Session-ID')])
            ))
            ->first();

        if ($checkout) {
            $checkout->update($values);
        } else {
            $checkout = CheckoutFormData::create($conditions + $values);
        }

        return response()->json([
            'status' => true,
            'message' => 'Checkout form saved successfully.',
            'data' => $this->formResponse($checkout, true)
        ]);
    }

    /**
     * The saved form. The saved form JSON is returned exactly as it was sent
     * (its own keys are not converted).
     *
     * camelCase top-level keys only (billingFormData, shippingFormData,
     * sessionId, quoteToken, ...), except with $legacyKeys (POST
     * /api/web/checkout-form/save): its established response, the model
     * columns (snake_case) plus a camelCase alias of each top-level key.
     */
    private function formResponse(?CheckoutFormData $checkout, bool $legacyKeys = false): ?array
    {
        if (!$checkout) {
            return null;
        }

        if ($legacyKeys) {
            $data = $checkout->toArray();
            foreach ($data as $key => $value) {
                $camelKey = ApiCase::camelKey((string) $key);
                if ($camelKey !== $key && !array_key_exists($camelKey, $data)) {
                    $data[$camelKey] = $value;
                }
            }

            return $data;
        }

        $data = [];
        foreach ($checkout->toArray() as $key => $value) {
            $data[ApiCase::camelKey((string) $key)] = $value;
        }

        return $data;
    }

    /**
     * Whether the shopper's current cart has no items: the same cart
     * GET /api/web/cart lists (CartController::cartQuery +
     * applyCurrentCartContext). Draft: that draft's items; normal cart:
     * non-draft items. Soft-deleted items do not count.
     *
     * On an error it answers false, so the saved form is kept and returned
     * as before.
     */
    private function currentCartIsEmpty(int $storeId, $user, ?string $sessionId, ?string $quoteToken, Request $request): bool
    {
        try {
            $cartQuery = Cart::query()->where('store_id', $storeId);

            if ($user) {
                $cartQuery->where('user_id', $user->id);
            } else {
                $cartQuery
                    ->whereNull('user_id')
                    ->whereIn('session_id', GuestSession::spellings($sessionId, [$request->header('X-Session-ID')]));
            }

            if ($quoteToken) {
                $cartQuery
                    ->where('quote_token', $quoteToken)
                    ->where('isdraftcart', 1);
            } else {
                $cartQuery
                    ->where(function ($query) {
                        $query->whereNull('quote_token')->orWhere('quote_token', '');
                    })
                    ->where(function ($query) {
                        $query->where('isdraftcart', 0)->orWhereNull('isdraftcart');
                    });
            }

            return !$cartQuery->exists();
        } catch (\Throwable $exception) {
            report($exception);

            return false;
        }
    }

    /**
     * Get Checkout Form
     */
    public function index(Request $request)
    {
        $storeId = current_store_id();

        if (!$storeId) {
            return response()->json([
                'status' => false,
                'message' => 'Store not selected or token invalid.'
            ], 400);
        }

        $sessionId = GuestSession::fromRequest($request);
        $user = auth('sanctum')->user();

        /*
        |--------------------------------------------------------------------------
        | Validate identity
        |--------------------------------------------------------------------------
        */
        if (!$user && !$sessionId) {
            return response()->json([
                'status' => false,
                'message' => 'Authorization token or sessionId is required.'
            ], 422);
        }

        /*
        |--------------------------------------------------------------------------
        | Get current quote context
        |--------------------------------------------------------------------------
        |
        | If the customer opened a draft, this gives us that draft's
        | quote token.
        |
        */
        $quoteToken = $this->cartContext->getCurrentQuoteToken(
            $storeId,
            $user,
            $user ? null : $sessionId
        );

        /*
        |--------------------------------------------------------------------------
        | Get checkout form for CURRENT context
        |--------------------------------------------------------------------------
        */
        $checkoutQuery = CheckoutFormData::query()
            ->where('store_id', $storeId);

        if ($user) {

            $checkoutQuery->where(
                'user_id',
                $user->id
            );

        } else {

            // Every spelling of this guest session (rows saved before the
            // session was normalized hold the header exactly as received).
            $checkoutQuery
                ->whereNull('user_id')
                ->whereIn(
                    'session_id',
                    GuestSession::spellings($sessionId, [$request->header('X-Session-ID')])
                );
        }

        /*
        |--------------------------------------------------------------------------
        | Draft checkout
        |--------------------------------------------------------------------------
        |
        | The currently opened draft has its own checkout form data.
        |
        */
        if ($quoteToken) {

            $checkoutQuery->where(
                'quote_token',
                $quoteToken
            );

        } else {

            /*
            |--------------------------------------------------------------------------
            | Normal checkout
            |--------------------------------------------------------------------------
            |
            | Do NOT return a previous draft's billing/shipping information.
            |
            */
            $checkoutQuery->where(function ($query) {
                $query
                    ->whereNull('quote_token')
                    ->orWhere('quote_token', '');
            });
        }

        $checkout = (clone $checkoutQuery)
            ->latest('id')
            ->first();

        /*
        |--------------------------------------------------------------------------
        | Cart emptied
        |--------------------------------------------------------------------------
        |
        | When the current cart (normal cart or the open draft) has no items
        | left, its saved billing/shipping form is removed too, so it is not
        | restored for products added later.
        |
        */
        if ($checkout && $this->currentCartIsEmpty($storeId, $user, $sessionId, $quoteToken, $request)) {
            $checkoutQuery->delete();

            $checkout = null;
        }

        /*
        |--------------------------------------------------------------------------
        | Check if expired (24 hours)
        |--------------------------------------------------------------------------
        */
        if (
            $checkout &&
            $checkout->updated_at &&
            $checkout->updated_at->diffInHours(now()) >= 24
        ) {
            $checkout->delete();

            $checkout = null;
        }

        return response()->json([
            'status' => true,
            'data' => $this->formResponse($checkout)
        ]);
    }
}