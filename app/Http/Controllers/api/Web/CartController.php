<?php

namespace App\Http\Controllers\api\Web;

use App\Http\Controllers\Controller;
use App\Models\Cart;
use App\Models\Product;
use App\Http\Resources\CartResource;
use App\Models\CartShippingRate;
use Illuminate\Http\Request;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;
use Exception;
use Illuminate\Support\Facades\Validator;
use App\Services\CartContextService;
use Illuminate\Support\Facades\DB;
use App\Models\Order;
use App\Models\OrderCartItemProduct;
use App\Support\GuestSession;

class CartController extends Controller
{
    protected CartContextService $cartContext;

    public function __construct(
        CartContextService $cartContext
    ) {
        $this->cartContext = $cartContext;
    }

    // ─────────────────────────────────────────────────────────────
    // Helper: user_id ya session_id resolve karna
    // Priority: Auth token FIRST → session_id second
    // Agar dono aaye → token win karta hai, session_id ignore
    // ─────────────────────────────────────────────────────────────
    private function resolveIdentity(Request $request): array
    {
        $user = auth('sanctum')->user();

        // Token hai → user_id use karo, session_id bilkul ignore
        // Token nahi → session_id use karo
        // The guest session is normalized (trimmed, surrounding quotes
        // removed) as place-order does, so new rows use one spelling.
        $sessionId = $user ? null : GuestSession::fromRequest($request);

        return [$user, $sessionId];
    }

    /**
     * Every stored spelling of the guest session: rows saved before
     * normalization hold the header exactly as it was received (often
     * wrapped in quotes) and must still be found.
     *
     * @return string[]
     */
    private function guestSessionValues(?string $sessionId): array
    {
        return GuestSession::spellings($sessionId, [request()->header('X-Session-ID')]);
    }

    // ─────────────────────────────────────────────────────────────
    // Helper: Cart query - user ya session + store ke hisaab se filter
    // ─────────────────────────────────────────────────────────────
    private function cartQuery($user, ?string $sessionId, int $storeId)
    {
        return Cart::query()
            ->where('store_id', $storeId)
            ->when($user,  fn($q) => $q->where('user_id', $user->id))
            ->when(!$user, fn($q) => $q->whereIn('session_id', $this->guestSessionValues($sessionId))->whereNull('user_id'));
    }

    /**
     * Purchasability rules shared by add-to-cart by id and by SKU: the
     * product must be available (not call for price, price above zero) and
     * allowed for purchase. Returns the error response, or null.
     */
    private function purchasabilityError(Product $product): ?\Illuminate\Http\JsonResponse
    {
        // A pre-order is bought like an available product.
        $status = strtolower((string) \App\Services\Catalog\PreOrders::status($product));
        $price  = max((float) $product->price, \App\Services\ProductPricing::basePrice($product));
        $allowPurchase = filter_var($product->allow_purchase, FILTER_VALIDATE_BOOLEAN);

        // A switched-off variant is not "call for price".
        if ($product->isSellableRow() && !$allowPurchase) {
            return response()->json([
                'status'  => false,
                'message' => 'This product is not available for purchase.',
            ], 422);
        }

        if (!in_array($status, ['available', 'preorder'], true) || $price <= 0) {
            return response()->json([
                'status'  => false,
                'message' => 'This product is call for price.',
            ], 422);
        }

        if (!$allowPurchase) {
            return response()->json([
                'status'  => false,
                'message' => 'This product is not available for purchase.',
            ], 422);
        }

        return null;
    }

    /**
     * Stock rule shared by add and update, as in BigCommerce: up to the units
     * on hand plus those available for backorder. Products whose inventory is
     * not tracked are never refused. $totalQuantity is the cart line's
     * quantity after the change.
     */
    private function stockError(Product $product, int $totalQuantity, $cartQuery = null): ?\Illuminate\Http\JsonResponse
    {
        $policy = app(\App\Services\StockPolicy::class);
        $totalQuantity += $cartQuery ? $this->unitsSharingStock($product, $cartQuery) : 0;
        if ($policy->canSell($product, $totalQuantity)) {
            return null;
        }
        $levels = $policy->levels($product);

        return response()->json([
            'status'  => false,
            'message' => "Only {$levels['availableToSell']} item(s) available in stock.",
            // New: how the available units split.
            'availableQuantity' => $levels['availableOnHand'],
            'availableQuantityForBackorder' => $levels['availableForBackorder'],
        ], 422);
    }

    /** Units in the cart's other lines that come from the same stock (another engraving, another variant of a product tracked as a whole). */
    private function unitsSharingStock(Product $product, $cartQuery): int
    {
        $familyIds = array_diff(\App\Services\Catalog\SellableItems::family((int) $product->catalog_id), [(int) $product->id]);
        if ($familyIds === []) {
            return 0;
        }
        $stockId = (int) \App\Services\Catalog\SellableItems::stockSource($product)->id;

        return (int) $cartQuery->with('product')->whereIn('product_id', $familyIds)->get()
            ->filter(fn ($item) => $item->product && (int) \App\Services\Catalog\SellableItems::stockSource($item->product)->id === $stockId)
            ->sum('quantity');
    }

    /**
     * The row to put in the cart: the product, or the variant / configured item
     * its choices give. Validation errors list what is still to be chosen.
     */
    private function chosenProduct(Product $product, array $input): Product
    {
        return \App\Support\CatalogFeatures::ready()
            ? app(\App\Services\Catalog\ProductSelections::class)->resolve($product, $input['selections'] ?? null, isset($input['variantId']) ? (int) $input['variantId'] : null)['product']
            : $product;
    }

    private function shippingExpectationMessage(iterable $cartItems, int $storeId): ?string
    {
        $policy = app(\App\Services\StockPolicy::class);
        foreach ($cartItems as $item) {
            if ($item->product && $policy->split($item->product, (int) $item->quantity)['quantityBackordered'] > 0) {
                return $policy->shippingExpectation($storeId);
            }
        }

        return null;
    }

    /**
     * Get the current draft quote token for authenticated users.
     *
     * Guests always use the normal session cart.
     */
    private function getCurrentQuoteToken(
        Request $request,
        $user,
        int $storeId
    ): ?string {
        $sessionId = $user
            ? null
            : GuestSession::fromRequest($request);

        return $this->cartContext->getCurrentQuoteToken(
            $storeId,
            $user,
            $sessionId
        );
    }

    /**
     * Apply the current cart context to a Cart query.
     *
     * Draft context:
     *   quote_token = current token
     *   isdraftcart = 1
     *
     * Normal context:
     *   quote_token = NULL/empty
     *   isdraftcart = 0/NULL
     */
    private function applyCurrentCartContext(
        $query,
        ?string $quoteToken
    ) {
        if ($quoteToken) {
            return $query
                ->where('quote_token', $quoteToken)
                ->where('isdraftcart', 1);
        }

        return $query
            ->where(function ($q) {
                $q->whereNull('quote_token')
                    ->orWhere('quote_token', '');
            })
            ->where(function ($q) {
                $q->where('isdraftcart', 0)
                    ->orWhereNull('isdraftcart');
            });
    }

    /**
     * When the current cart has no items left, remove the shopper's pending
     * coupon for that cart (the coupon_usages rows GET my-coupon-usage
     * returns: user_used = 0, not deleted), so a coupon applied to an
     * emptied cart is not restored for products added later.
     *
     * Soft delete (is_delete = 1), as DELETE my-coupon-usage does. Rows of
     * placed orders (user_used = 1) and other carts / drafts are untouched.
     * Never fails the cart request: an error is only reported.
     */
    private function clearPendingCouponIfCartEmpty(int $storeId, $user, ?string $sessionId, ?string $quoteToken): void
    {
        try {
            $hasItems = $this->applyCurrentCartContext(
                $this->cartQuery($user, $sessionId, $storeId),
                $quoteToken
            )->exists();

            if ($hasItems) {
                return;
            }
            // A draft of custom products only keeps its coupon and form.
            if ($this->customOnlyDraftFor($storeId, $user, $quoteToken)) {
                return;
            }

            $usages = \App\Models\CouponUsage::query()
                ->where('store_id', $storeId)
                ->where('is_delete', 0)
                ->where('user_used', 0);

            if ($quoteToken) {
                // Draft cart: only this draft's coupon.
                $usages->where('is_draft', 1)->where('draft_token', $quoteToken);
            } elseif ($user) {
                $userEmail = strtolower(trim((string) ($user->email ?? '')));
                $usages->where('is_draft', 0)->where(function ($q) use ($user, $userEmail) {
                    $q->where('user_id', $user->id);
                    if ($userEmail !== '') {
                        $q->orWhereRaw('LOWER(email) = ?', [$userEmail]);
                    }
                });
            } elseif ($sessionId) {
                $usages->where('is_draft', 0)->whereIn('session_id', $this->guestSessionValues($sessionId));
            } else {
                return;
            }

            $usages->update(['is_delete' => 1]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * When the current cart has no items left, delete the shopper's saved
     * checkout form for that cart (checkout_form_data, the row GET
     * /api/web/checkout-form/get returns), so the billing/shipping details of
     * an emptied cart are not restored for products added later.
     *
     * Same scope as the cart: the signed-in user (user_id) or the guest
     * session (every spelling), and only the current context: the open
     * draft's form (its quote_token) or the normal cart's form (no
     * quote_token). Other drafts and other shoppers are untouched.
     * Never fails the cart request: an error is only reported.
     */
    private function clearCheckoutFormIfCartEmpty(int $storeId, $user, ?string $sessionId, ?string $quoteToken): void
    {
        try {
            $hasItems = $this->applyCurrentCartContext(
                $this->cartQuery($user, $sessionId, $storeId),
                $quoteToken
            )->exists();

            if ($hasItems) {
                return;
            }
            // A draft of custom products only keeps its coupon and form.
            if ($this->customOnlyDraftFor($storeId, $user, $quoteToken)) {
                return;
            }

            $forms = \App\Models\CheckoutFormData::query()->where('store_id', $storeId);

            if ($user) {
                $forms->where('user_id', $user->id);
            } elseif ($sessionId) {
                $forms->whereNull('user_id')->whereIn('session_id', $this->guestSessionValues($sessionId));
            } else {
                return;
            }

            if ($quoteToken) {
                $forms->where('quote_token', $quoteToken);
            } else {
                $forms->where(function ($q) {
                    $q->whereNull('quote_token')->orWhere('quote_token', '');
                });
            }

            $forms->delete();
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * Synchronize the active draft order from its current cart.
     *
     * Cart is the source of truth while a draft is active.
     *
     * Synchronizes:
     * - order_items
     * - order_cart_item_products quantity
     * - order subtotal
     * - shipping cost
     * - discount
     * - manual discount
     * - total_amount
     *
     * If the draft cart becomes empty:
     * - soft-delete the draft order
     * - clear the current cart context
     *
     * Existing response structures are not changed.
     */
    /**
     * A draft's custom products (dashboard "Add a custom product"): they are
     * order items without a cart row, so a cart sync must count them itself
     * or the draft total loses them. Returns their subtotal and coupon lines
     * (product_id 0, as the order calculation passes them to coupons).
     *
     * @return array{0: float, 1: array<int, array{product_id: int, quantity: int, price: float}>}
     */
    private function customOnlyDraftFor(int $storeId, $user, ?string $quoteToken): ?Order
    {
        if (!$user || !$quoteToken) {
            return null;
        }
        try {
            $payload = app(\App\Services\DraftQuoteService::class)->decode($quoteToken);
        } catch (\Throwable $e) {
            return null;
        }
        if ((int) ($payload['store_id'] ?? 0) !== $storeId
            || (int) ($payload['user_id'] ?? 0) !== (int) $user->id
            || (int) ($payload['order_id'] ?? 0) <= 0) {
            return null;
        }
        $draft = Order::query()
            ->where('id', (int) $payload['order_id'])
            ->where('store_id', $storeId)
            ->where('user_id', $user->id)
            ->where('is_draft', 1)
            ->first();

        return $draft && app(\App\Services\CheckoutPricing::class)->isCustomOnlyDraft($draft)
            ? $draft
            : null;
    }

    private function draftCustomTotals(Order $order): array
    {
        if (!\App\Models\OrderItem::customInstalled()) {
            return [0.0, []];
        }

        $subtotal = 0.0;
        $couponItems = [];
        $items = \App\Models\OrderItem::query()
            ->where('order_id', $order->id)
            ->where('is_custom', true)
            ->get(['id', 'quantity', 'price']);
        foreach ($items as $item) {
            $price = (float) $item->price;
            $quantity = (int) $item->quantity;
            $subtotal += $price * $quantity;
            $couponItems[] = ['product_id' => 0, 'quantity' => $quantity, 'price' => $price];
        }

        return [$subtotal, $couponItems];
    }

    private function syncDraftOrderFromCart(
        int $storeId,
        $user,
        ?string $quoteToken,
        bool $resetShipping = false
    ): void {
        if (!$user || !$quoteToken) {
            return;
        }

        /*
        |--------------------------------------------------------------------------
        | Decode quote token and get order ID
        |--------------------------------------------------------------------------
        */
        try {
            $payload = app(\App\Services\DraftQuoteService::class)
                ->decode($quoteToken);
        } catch (\Throwable $e) {
            return;
        }

        $orderId = (int) ($payload['order_id'] ?? 0);

        if (!$orderId) {
            return;
        }

        /*
        |--------------------------------------------------------------------------
        | Find the draft order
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
        | Get current active cart items for THIS draft only
        |--------------------------------------------------------------------------
        */
        $cartItems = Cart::query()
            ->with('product')
            ->where('store_id', $storeId)
            ->where('user_id', $user->id)
            ->where('quote_token', $quoteToken)
            ->where('isdraftcart', 1)
            ->get();

        /*
        |--------------------------------------------------------------------------
        | If cart is empty, this draft is no longer active/reusable.
        |--------------------------------------------------------------------------
        */
        // No cart products left but the draft has custom products (dashboard
        // "Add a custom product"): the draft stays, as a draft of custom
        // products only, with the store's shipping; only its catalog lines go.
        if ($cartItems->isEmpty()) {
            [$customSubtotal, $customCouponItems] = $this->draftCustomTotals($order);
            if ($customCouponItems !== []) {
                OrderCartItemProduct::query()
                    ->where('order_id', $order->id)
                    ->delete();
                $order->items()
                    ->where(fn ($q) => $q->whereNull('is_custom')->orWhere('is_custom', false))
                    ->delete();

                // A changed custom product resets the shipping, as any cart
                // change does (the checkout quotes again, as BigCommerce).
                $shippingCost = $resetShipping ? 0.0 : (float) ($order->shipping_cost ?? 0);
                $manualDiscount = (float) ($order->manual_discount ?? 0);
                $discount = app(\App\Services\DraftCouponDiscount::class)->calculate(
                    $storeId,
                    $order->coupon_code,
                    $customCouponItems,
                    $shippingCost,
                    $manualDiscount,
                    $user
                ) ?? (float) ($order->discountAmount ?? 0);

                $order->update([
                    'shipping_cost'  => $shippingCost,
                    'discountAmount' => $discount,
                    'total_amount'   => max(0, $customSubtotal + $shippingCost - $discount - $manualDiscount),
                ]);

                return;
            }
        }

        if ($cartItems->isEmpty()) {

            /*
            * Remove bridge records first.
            */
            OrderCartItemProduct::query()
                ->where('order_id', $order->id)
                ->delete();

            /*
            * Remove order items.
            */
            $order->items()->delete();

            /*
            * Soft delete the draft order.
            */
            $order->delete();

            /*
            * Switch current context back to normal cart.
            */
            $this->cartContext->setNormalCart(
                $storeId,
                $user,
                null
            );

            return;
        }

        /*
        |--------------------------------------------------------------------------
        | Build current cart product map
        |--------------------------------------------------------------------------
        */
        $cartProductIds = $cartItems
            ->pluck('product_id')
            ->map(fn($id) => (int) $id)
            ->values();

        /*
        |--------------------------------------------------------------------------
        | Remove order items that no longer exist in cart
        |--------------------------------------------------------------------------
        */
        $order->items()
            ->whereNotIn('product_id', $cartProductIds)
            // A custom product has no cart row: it stays on the draft.
            ->when(\App\Models\OrderItem::customInstalled(), fn ($q) => $q->where(
                fn ($custom) => $custom->whereNull('is_custom')->orWhere('is_custom', false)
            ))
            ->delete();

        /*
        |--------------------------------------------------------------------------
        | Remove bridge records that no longer exist in cart
        |--------------------------------------------------------------------------
        */
        OrderCartItemProduct::query()
            ->where('order_id', $order->id)
            ->whereNotIn('cart_id', $cartItems->pluck('id'))
            ->delete();

        /*
        |--------------------------------------------------------------------------
        | Calculate current cart subtotal
        |--------------------------------------------------------------------------
        */
        $cartSubtotal = 0;
        $couponItems = [];
        $pricingQuantities = \App\Services\ProductPricing::quantities($cartItems);

        foreach ($cartItems as $cartItem) {

            $product = $cartItem->product;

            if (!$product) {
                continue;
            }

            /*
            * Draft price override has priority over product price.
            */
            $override = OrderCartItemProduct::query()
                ->where('order_id', $order->id)
                ->where('cart_id', $cartItem->id)
                ->where('product_id', $cartItem->product_id)
                ->latest('id')
                ->first();

            $quantity = (int) $cartItem->quantity;

            $price = $override
                ? (float) $override->price
                : \App\Services\ProductPricing::unitPrice($product, $pricingQuantities[(int) $cartItem->product_id] ?? $quantity);

            /*
            |--------------------------------------------------------------------------
            | Keep OrderCartItemProduct quantity synchronized
            |--------------------------------------------------------------------------
            */
            if ($override) {
                $override->update([
                    'qty' => $quantity,
                ]);
            }

            /*
            |--------------------------------------------------------------------------
            | Keep OrderItem synchronized
            |--------------------------------------------------------------------------
            */
            $orderItem = $order->items()
                ->where('product_id', $cartItem->product_id)
                ->first();

            if ($orderItem) {

                $orderItem->update([
                    'quantity' => $quantity,
                    'price'    => $price,
                ]);
            } else {

                $order->items()->create([
                    'store_id'   => $storeId,
                    'product_id' => $cartItem->product_id,
                    'quantity'   => $quantity,
                    'price'      => $price,
                ]);
            }

            $cartSubtotal += $price * $quantity;

            $couponItems[] = [
                'product_id' => (int) $cartItem->product_id,
                'quantity'   => $quantity,
                'price'      => $price,
            ];
        }

        /*
        |--------------------------------------------------------------------------
        | Shipping
        |
        | Cart changes invalidate the previous shipping rate.
        | Therefore shipping_cost should be reset until a new rate is selected.
        |--------------------------------------------------------------------------
        */
        $shippingCost = 0;

        // The draft's custom products count in its subtotal and coupon.
        [$customSubtotal, $customCouponItems] = $this->draftCustomTotals($order);
        $cartSubtotal += $customSubtotal;
        $couponItems = array_merge($couponItems, $customCouponItems);

        /*
        |--------------------------------------------------------------------------
        | Discounts
        |
        | The manual discount is kept. The coupon discount is recalculated for
        | the new cart by the coupon's type and rules: a product removed from
        | the cart no longer gets its discount, and a coupon that no longer
        | applies (its product gone, minimum not met) gives 0.
        |--------------------------------------------------------------------------
        */
        $manualDiscount = (float) ($order->manual_discount ?? 0);

        $discount = app(\App\Services\DraftCouponDiscount::class)->calculate(
            $storeId,
            $order->coupon_code,
            $couponItems,
            $shippingCost,
            $manualDiscount,
            $user
        ) ?? (float) ($order->discountAmount ?? 0);

        /*
        |--------------------------------------------------------------------------
        | Calculate new draft total
        |--------------------------------------------------------------------------
        */
        $totalAmount =
            $cartSubtotal
            + $shippingCost
            - $discount
            - $manualDiscount
            - (float) ($order->promotion_discount ?? 0);

        if ($totalAmount < 0) {
            $totalAmount = 0;
        }

        /*
        |--------------------------------------------------------------------------
        | Update draft order
        |--------------------------------------------------------------------------
        */
        $order->update([
            'shipping_cost'  => $shippingCost,
            'discountAmount' => $discount,
            'total_amount'   => $totalAmount,
        ]);
    }

    private function syncDraftShippingToOrder(
        int $storeId,
        $user,
        ?string $quoteToken,
        float $shippingCost
    ): void {
        if (!$user || !$quoteToken) {
            return;
        }

        /*
        |--------------------------------------------------------------------------
        | Decode quote token and get order ID
        |--------------------------------------------------------------------------
        */
        try {
            $payload = app(\App\Services\DraftQuoteService::class)
                ->decode($quoteToken);
        } catch (\Throwable $e) {
            return;
        }

        $orderId = (int) ($payload['order_id'] ?? 0);

        if (!$orderId) {
            return;
        }

        /*
        |--------------------------------------------------------------------------
        | Find the current draft order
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
        | Get current draft cart items
        |--------------------------------------------------------------------------
        */
        $cartItems = Cart::query()
            ->with('product')
            ->where('store_id', $storeId)
            ->where('user_id', $user->id)
            ->where('quote_token', $quoteToken)
            ->where('isdraftcart', 1)
            ->get();

        // A draft of custom products only has no cart lines: its total is
        // its custom products plus the shipping chosen.
        if ($cartItems->isEmpty() && !$this->customOnlyDraftFor($storeId, $user, $quoteToken)) {
            return;
        }

        // A multi-address draft's shipping is its consignments' (one per
        // address): a single saved rate never replaces it.
        if ($order->is_multi_address) {
            return;
        }

        /*
        |--------------------------------------------------------------------------
        | Calculate current cart subtotal
        |--------------------------------------------------------------------------
        */
        $cartSubtotal = 0;
        $couponItems = [];
        $pricingQuantities = \App\Services\ProductPricing::quantities($cartItems);

        foreach ($cartItems as $cartItem) {

            $product = $cartItem->product;

            if (!$product) {
                continue;
            }

            /*
            | Draft price override has priority over product price.
            */
            $override = OrderCartItemProduct::query()
                ->where('order_id', $order->id)
                ->where('cart_id', $cartItem->id)
                ->where('product_id', $cartItem->product_id)
                ->latest('id')
                ->first();

            $quantity = (int) $cartItem->quantity;

            $price = $override
                ? (float) $override->price
                : \App\Services\ProductPricing::unitPrice($product, $pricingQuantities[(int) $cartItem->product_id] ?? $quantity);

            $cartSubtotal += $price * $quantity;

            $couponItems[] = [
                'product_id' => (int) $cartItem->product_id,
                'quantity'   => $quantity,
                'price'      => $price,
            ];
        }

        // The draft's custom products count in its subtotal and coupon.
        [$customSubtotal, $customCouponItems] = $this->draftCustomTotals($order);
        $cartSubtotal += $customSubtotal;
        $couponItems = array_merge($couponItems, $customCouponItems);

        /*
        |--------------------------------------------------------------------------
        | Preserve existing manual discount
        |--------------------------------------------------------------------------
        */
        $manualDiscount = (float) ($order->manual_discount ?? 0);

        /*
        |--------------------------------------------------------------------------
        | Calculate new draft total
        |--------------------------------------------------------------------------
        */
        $shippingCost = max(0, $shippingCost);

        /*
        |--------------------------------------------------------------------------
        | Coupon discount for the selected shipping: recalculated by the
        | coupon's type and rules, so a shipping discount / free shipping
        | coupon applies to this shipping cost only.
        |--------------------------------------------------------------------------
        */
        $discount = app(\App\Services\DraftCouponDiscount::class)->calculate(
            $storeId,
            $order->coupon_code,
            $couponItems,
            (float) $shippingCost,
            $manualDiscount,
            $user
        ) ?? (float) ($order->discountAmount ?? 0);

        $totalAmount =
            $cartSubtotal
            + $shippingCost
            - $discount
            - $manualDiscount
            - (float) ($order->promotion_discount ?? 0);

        if ($totalAmount < 0) {
            $totalAmount = 0;
        }

        /*
        |--------------------------------------------------------------------------
        | Update draft order
        |--------------------------------------------------------------------------
        */
        $order->update([
            'shipping_cost'  => $shippingCost,
            'discountAmount' => $discount,
            'total_amount'   => $totalAmount,
        ]);
    }

    // ─────────────────────────────────────────────────────────────
    // Helper: Product ke sab relations jo ProductResource use karta hai
    // ─────────────────────────────────────────────────────────────
    private function productRelations(): array
    {
        return [
            'product',
            'product.brand',
            'product.categories.parent',
            'product.images',
            'product.content',
            'product.seo',
            'product.identifiers',
            'product.reviews.user',
        ];
    }

    // ─────────────────────────────────────────────────────────────
    // GET /web/cart/list
    // ─────────────────────────────────────────────────────────────
    // public function index(Request $request)
    // {
    //     try {
    //         $storeId = current_store_id();
    //         if (!$storeId) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Store not selected or token invalid.',
    //             ], 400);
    //         }

    //         [$user, $sessionId] = $this->resolveIdentity($request);

    //         if (!$user && !$sessionId) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'X-Session-ID header required for guest users.',
    //             ], 422);
    //         }

    //         $quoteToken = $request->input('quoteToken')
    //             ?? $request->query('quoteToken')
    //             ?? $request->header('X-Quote-Token');

    //         $query = $this->cartQuery($user, $sessionId, $storeId)
    //             ->with($this->productRelations());

    //         if ($quoteToken) {
    //             $query->where(function ($q) use ($quoteToken) {
    //                 $q->where('quote_token', $quoteToken)
    //                     ->orWhereNull('quote_token')
    //                     ->orWhere('quote_token', '');
    //             });
    //         } else {
    //             $query->where(function ($q) {
    //                 $q->whereNull('quote_token')->orWhere('quote_token', '');
    //             });
    //         }

    //         $perPage   = $request->query('perPage', 20);
    //         $cartItems = $query->paginate($perPage);

    //         $cartItems->getCollection()->transform(function ($item) {
    //             if ((int) ($item->isdraftcart ?? 0) !== 1) {
    //                 return $item;
    //             }

    //             $override = \App\Models\OrderCartItemProduct::query()
    //                 ->where('cart_id', $item->id)
    //                 ->where('product_id', $item->product_id)
    //                 ->latest('id')
    //                 ->first();

    //             if (!$override) {
    //                 return $item;
    //             }

    //             $item->quantity = $override->qty;

    //             if ($item->relationLoaded('product') && $item->product) {
    //                 $cloned = clone $item->product;
    //                 $cloned->setAttribute('price', $override->price);
    //                 $item->setRelation('product', $cloned);
    //             }

    //             return $item;
    //         });

    //         return response()->json([
    //             'status'     => true,
    //             'message'    => 'Cart items retrieved successfully',
    //             'data'       => CartResource::collection($cartItems),
    //             'pagination' => [
    //                 'total'       => $cartItems->total(),
    //                 'count'       => $cartItems->count(),
    //                 'perPage'     => $cartItems->perPage(),
    //                 'currentPage' => $cartItems->currentPage(),
    //                 'totalPages'  => $cartItems->lastPage(),
    //             ],
    //         ], 200);
    //     } catch (Exception $e) {
    //         return response()->json([
    //             'status'  => false,
    //             'message' => 'Something went wrong while retrieving the cart',
    //             'error'   => $e->getMessage(),
    //         ], 500);
    //     }
    // }

    /**
     * Custom products of the shopper's current draft (its quote token): name,
     * SKU, quantity and unit price in the draft's currency, as its staff-set
     * cart prices are shown. [] when there is no such draft or line.
     */
    private function draftCustomItems(int $storeId, $user, string $quoteToken): array
    {
        if (!\App\Models\OrderItem::customInstalled()) {
            return [];
        }
        try {
            $payload = app(\App\Services\DraftQuoteService::class)->decode($quoteToken);
        } catch (\Throwable $e) {
            return [];
        }
        if ((int) ($payload['store_id'] ?? 0) !== $storeId
            || (int) ($payload['user_id'] ?? 0) !== (int) $user->id
            || (int) ($payload['order_id'] ?? 0) <= 0) {
            return [];
        }
        $draft = \App\Models\Order::query()
            ->where('id', (int) $payload['order_id'])
            ->where('store_id', $storeId)
            ->where('user_id', $user->id)
            ->where('is_draft', 1)
            ->first();
        if (!$draft) {
            return [];
        }

        return \App\Models\OrderItem::query()
            ->where('order_id', $draft->id)
            ->where('is_custom', true)
            ->orderBy('id')
            ->get()
            ->map(fn (\App\Models\OrderItem $item) => [
                'orderItemId'  => (int) $item->id,
                'isCustom'     => true,
                'name'         => (string) $item->product_name,
                'sku'          => $item->product_sku,
                'quantity'     => (int) $item->quantity,
                'price'        => (float) $item->price,
                'lineTotal'    => round((float) $item->price * (int) $item->quantity, 6),
                'currencyCode' => $draft->currency_code,
            ])
            ->all();
    }

    /**
     * PUT /api/web/cart/update-custom-item/{orderItemId} {quantity}
     *
     * Quantity of a custom product (dashboard "Add a custom product") on the
     * signed-in shopper's open draft, as BigCommerce lets the shopper change
     * it in the cart. The draft's totals are recalculated and its shipping is
     * reset, as for any cart change, so the checkout quotes it again.
     */
    public function updateCustomItem(Request $request, $orderItemId)
    {
        try {
            $storeId = (int) current_store_id();
            if ($storeId < 1) {
                return response()->json(['status' => false, 'message' => 'Store not selected or token invalid.'], 400);
            }
            $user = auth('sanctum')->user();
            if (!$user) {
                return response()->json(['status' => false, 'message' => 'Unauthenticated.'], 401);
            }

            $validator = Validator::make(\App\Support\ApiCase::camelInput($request->all()), [
                'quantity' => 'required|integer|min:1|max:100000',
            ]);
            if ($validator->fails()) {
                return response()->json(['status' => false, 'message' => 'Validation failed.', 'errors' => $validator->errors()], 422);
            }
            $quantity = (int) $validator->validated()['quantity'];

            $quoteToken = $this->getCurrentQuoteToken($request, $user, $storeId);
            if (!$quoteToken || !\App\Models\OrderItem::customInstalled()) {
                return response()->json(['status' => false, 'message' => 'Custom product not found.'], 404);
            }
            try {
                $payload = app(\App\Services\DraftQuoteService::class)->decode($quoteToken);
            } catch (\Throwable $e) {
                return response()->json(['status' => false, 'message' => 'Custom product not found.'], 404);
            }
            if ((int) ($payload['store_id'] ?? 0) !== $storeId || (int) ($payload['user_id'] ?? 0) !== (int) $user->id) {
                return response()->json(['status' => false, 'message' => 'Custom product not found.'], 404);
            }
            $draft = Order::query()
                ->where('id', (int) ($payload['order_id'] ?? 0))
                ->where('store_id', $storeId)
                ->where('user_id', $user->id)
                ->where('is_draft', 1)
                ->first();
            $item = $draft
                ? \App\Models\OrderItem::query()
                    ->where('order_id', $draft->id)
                    ->where('id', (int) $orderItemId)
                    ->where('is_custom', true)
                    ->first()
                : null;
            if (!$item) {
                return response()->json(['status' => false, 'message' => 'Custom product not found.'], 404);
            }

            DB::transaction(function () use ($item, $quantity, $storeId, $user, $quoteToken) {
                if ((int) $item->quantity !== $quantity) {
                    $item->update(['quantity' => $quantity]);
                    $this->syncDraftOrderFromCart($storeId, $user, $quoteToken, true);
                }
            });

            $draft->refresh();

            return response()->json([
                'status'  => true,
                'message' => 'Custom product quantity updated.',
                'data'    => [
                    'draftCustomItems' => $this->draftCustomItems($storeId, $user, $quoteToken),
                    'shippingCost'     => (float) $draft->shipping_cost,
                    'totalAmount'      => (float) $draft->total_amount,
                    'currencyCode'     => $draft->currency_code,
                ],
            ]);
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'status'  => false,
                'message' => 'Failed to update the custom product.',
                'error'   => \App\Support\SafeErrorMessage::for($e),
            ], 500);
        }
    }

    public function index(Request $request)
    {
        try {
            $storeId = current_store_id();

            if (!$storeId) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Store not selected or token invalid.',
                ], 400);
            }

            [$user, $sessionId] = $this->resolveIdentity($request);

            if (!$user && !$sessionId) {
                return response()->json([
                    'status'  => false,
                    'message' => 'X-Session-ID header required for guest users.',
                ], 422);
            }

            /*
            * IMPORTANT:
            * For authenticated users, the backend determines the current
            * cart from user_cart_contexts.
            *
            * We intentionally do not depend on cartId or quoteToken from
            * the frontend here.
            */
            $quoteToken = $this->getCurrentQuoteToken(
                $request,
                $user,
                $storeId
            );

            $query = $this->cartQuery($user, $sessionId, $storeId)
                ->with($this->productRelations());

            /*
            * Apply current cart context.
            *
            * Draft:
            *   Only current draft products are returned.
            *
            * Normal:
            *   Only normal cart products are returned.
            */
            $query = $this->applyCurrentCartContext(
                $query,
                $quoteToken
            );

            $perPage   = $request->query('perPage', 20);
            $cartItems = $query->paginate($perPage);

            /*
            * Preserve existing draft price/quantity override behavior.
            */
            $cartItems->getCollection()->transform(function ($item) {

                if ((int) ($item->isdraftcart ?? 0) !== 1) {
                    return $item;
                }

                $override = \App\Models\OrderCartItemProduct::query()
                    ->where('cart_id', $item->id)
                    ->where('product_id', $item->product_id)
                    ->latest('id')
                    ->first();

                if (!$override) {
                    return $item;
                }

                $item->quantity = $override->qty;

                if (
                    $item->relationLoaded('product')
                    && $item->product
                ) {
                    $cloned = clone $item->product;

                    $cloned->setAttribute(
                        'price',
                        $override->price
                    );
                    // The quote's price is final: no sale, tier or price list.
                    $cloned->setAttribute(\App\Services\ProductPricing::QUOTED, true);

                    $item->setRelation(
                        'product',
                        $cloned
                    );
                }

                return $item;
            });

            // Bulk pricing counts a product's variants together.
            $pricingQuantities = \App\Services\ProductPricing::quantities($cartItems->getCollection());
            foreach ($cartItems as $item) {
                $item->setAttribute('pricing_quantity', $pricingQuantities[(int) $item->product_id] ?? (int) $item->quantity);
            }

            // A draft link's custom products (dashboard "Add a custom
            // product"): not cart rows, charged with the cart at checkout.
            // New key, only present when the current draft has some.
            $draftCustomItems = ($user && $quoteToken)
                ? $this->draftCustomItems((int) $storeId, $user, (string) $quoteToken)
                : [];

            /*
            * KEEP EXISTING RESPONSE STRUCTURE EXACTLY THE SAME.
            */
            return response()->json([
                'status'     => true,
                'message'    => 'Cart items retrieved successfully',
                'data'       => CartResource::collection($cartItems),
                // New: shown under Shipping when something in the cart is on
                // backorder; null otherwise or while the setting is off.
                'shippingExpectationMessage' => $this->shippingExpectationMessage($cartItems, $storeId),
                'pagination' => [
                    'total'       => $cartItems->total(),
                    'count'       => $cartItems->count(),
                    'perPage'     => $cartItems->perPage(),
                    'currentPage' => $cartItems->currentPage(),
                    'totalPages'  => $cartItems->lastPage(),
                ],
            ] + ($draftCustomItems !== [] ? ['draftCustomItems' => $draftCustomItems] : []), 200);
        } catch (Exception $e) {

            return response()->json([
                'status'  => false,
                'message' => 'Something went wrong while retrieving the cart',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    // public function storeCartBySku(Request $request)
    // {
    //     try {
    //         $storeId = current_store_id();
    //         if (!$storeId) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Store not selected or token invalid.',
    //             ], 400);
    //         }

    //         $validated = $request->validate([
    //             'sku'      => 'required|string|max:255',
    //             'quantity' => 'required|integer|min:1',
    //         ]);

    //         [$user, $sessionId] = $this->resolveIdentity($request);

    //         if (!$user && !$sessionId) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'X-Session-ID header required for guest users.',
    //             ], 422);
    //         }

    //         // SKU + storeId se product dhundho
    //         $product = Product::where('sku', $validated['sku'])
    //             ->where('store_id', $storeId)
    //             ->first();

    //         // Product nahi mila → message aayega, 200 status
    //         if (!$product) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Product not found with this SKU.',
    //             ], 404);
    //         }

    //         // Cart mein already hai?
    //         $existingCartItem = $this->cartQuery($user, $sessionId, $storeId)
    //             ->where('product_id', $product->id)
    //             ->first();

    //         if ($existingCartItem) {
    //             // Same product → quantity add karo
    //             $existingCartItem->increment('quantity', $validated['quantity']);
    //             $cartItem = $existingCartItem->fresh();
    //         } else {
    //             // Naya item
    //             $cartItem = Cart::create([
    //                 'store_id'   => $storeId,
    //                 'user_id'    => $user?->id,
    //                 'session_id' => $sessionId,
    //                 'product_id' => $product->id,
    //                 'quantity'   => $validated['quantity'],
    //             ]);
    //         }

    //         // Shipping rate clear karo
    //         CartShippingRate::where('store_id', $storeId)
    //             ->whereJsonContains('cart_ids', $cartItem->id)
    //             ->delete();

    //         return response()->json([
    //             'status'  => true,
    //             'message' => 'Item added to cart successfully',
    //             'data'    => new CartResource($cartItem->load($this->productRelations())),
    //         ], 201);
    //     } catch (ValidationException $e) {
    //         return response()->json([
    //             'status'  => false,
    //             'message' => 'Validation failed',
    //             'errors'  => $e->errors(),
    //         ], 422);
    //     } catch (Exception $e) {
    //         return response()->json([
    //             'status'  => false,
    //             'message' => 'Failed to add item to cart',
    //             'error'   => $e->getMessage(),
    //         ], 500);
    //     }
    // }

    public function storeCartBySku(Request $request)
    {
        try {
            $storeId = current_store_id();

            if (!$storeId) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Store not selected or token invalid.',
                ], 400);
            }

            $validated = $request->validate([
                'sku'      => 'required|string|max:255',
                'quantity' => 'required|integer|min:1',
                'selections' => 'nullable|array|max:70',
            ]);

            [$user, $sessionId] = $this->resolveIdentity($request);

            if (!$user && !$sessionId) {
                return response()->json([
                    'status'  => false,
                    'message' => 'X-Session-ID header required for guest users.',
                ], 422);
            }

            // A variant is found by its own SKU.
            $product = Product::withVariants()
                ->where('store_id', $storeId)
                ->where('visible_on_storefront', 1)
                ->tap(fn ($products) => \App\Services\Catalog\CategoryAccess::applyToProducts($products))
                ->where('sku', $validated['sku'])
                ->first();

            if (!$product) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Product not found with this SKU.',
                ], 404);
            }
            $product = $this->chosenProduct($product, $validated);

            if ($error = $this->purchasabilityError($product)) {
                return $error;
            }

            $quoteToken = $this->getCurrentQuoteToken(
                $request,
                $user,
                $storeId
            );

            $existingCartItem = $this->applyCurrentCartContext(
                $this->cartQuery($user, $sessionId, $storeId),
                $quoteToken
            )
                ->where('product_id', $product->id)
                ->first();

            $quantity = (int) $validated['quantity'];

            $minQty = (int) $product->min_purchase_quantity;
            $maxQty = (int) $product->max_purchase_quantity;

            if ($minQty > 0 && $quantity < $minQty) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Minimum purchase quantity for this product is ' . $minQty . '.',
                ], 422);
            }

            if ($maxQty > 0 && $quantity > $maxQty) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Maximum purchase quantity for this product is ' . $maxQty . '.',
                ], 422);
            }

            $currentQuantity = $existingCartItem
                ? (int) $existingCartItem->quantity
                : 0;

            if ($error = $this->stockError($product, $currentQuantity + $quantity, $this->applyCurrentCartContext($this->cartQuery($user, $sessionId, $storeId), $quoteToken))) {
                return $error;
            }

            // First product of an empty cart: a coupon left over from an
            // earlier, emptied cart is not carried over.
            if (!$existingCartItem) {
                $this->clearPendingCouponIfCartEmpty($storeId, $user, $sessionId, $quoteToken);
            }

            if ($existingCartItem) {

                $existingCartItem->increment(
                    'quantity',
                    $quantity
                );

                $cartItem = $existingCartItem->fresh();
            } else {

                $cartItem = Cart::create([
                    'store_id'    => $storeId,
                    'user_id'     => $user?->id,
                    'session_id'  => $sessionId,
                    'product_id'  => $product->id,
                    'quantity'    => $quantity,
                    'quote_token' => $quoteToken,
                    'isdraftcart' => $quoteToken ? 1 : 0,
                ]);
            }

            if ($quoteToken) {

                CartShippingRate::query()
                    ->where('store_id', $storeId)
                    ->where('quote_token', $quoteToken)
                    ->delete();

                if ($user) {
                    $this->syncDraftOrderFromCart(
                        $storeId,
                        $user,
                        $quoteToken
                    );
                }
            } else {

                CartShippingRate::query()
                    ->where('store_id', $storeId)
                    ->where(function ($query) {
                        $query
                            ->whereNull('quote_token')
                            ->orWhere('quote_token', '');
                    })
                    ->whereJsonContains('cart_ids', $cartItem->id)
                    ->delete();
            }

            return response()->json([
                'status'  => true,
                'message' => 'Item added to cart successfully',
                'data'    => new CartResource(
                    $cartItem->load($this->productRelations())
                ),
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
                'message' => 'Failed to add item to cart',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    // public function clearCart(Request $request)
    // {
    //     try {
    //         $storeId = current_store_id();
    //         if (!$storeId) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Store not selected or token invalid.',
    //             ], 400);
    //         }

    //         [$user, $sessionId] = $this->resolveIdentity($request);

    //         if (!$user && !$sessionId) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'X-Session-ID header required for guest users.',
    //             ], 422);
    //         }

    //         // Pehle cart IDs collect karo
    //         $cartIds = $this->cartQuery($user, $sessionId, $storeId)
    //             ->pluck('id')
    //             ->toArray();

    //         if (empty($cartIds)) {
    //             return response()->json([
    //                 'status'  => true,
    //                 'message' => 'Cart is already empty.',
    //             ], 200);
    //         }

    //         // Sab cart items delete karo
    //         $deletedCount = $this->cartQuery($user, $sessionId, $storeId)->delete();

    //         // Shipping rates bhi clear karo
    //         foreach ($cartIds as $cartId) {
    //             CartShippingRate::where('store_id', $storeId)
    //                 ->whereJsonContains('cart_ids', $cartId)
    //                 ->delete();
    //         }

    //         return response()->json([
    //             'status'  => true,
    //             'message' => 'Cart cleared successfully.',
    //             'data'    => [
    //                 'deleted_items' => $deletedCount,
    //             ],
    //         ], 200);
    //     } catch (Exception $e) {
    //         return response()->json([
    //             'status'  => false,
    //             'message' => 'Failed to clear cart.',
    //             'error'   => $e->getMessage(),
    //         ], 500);
    //     }
    // }

    public function clearCart(Request $request)
    {
        try {
            $storeId = current_store_id();

            if (!$storeId) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Store not selected or token invalid.',
                ], 400);
            }

            [$user, $sessionId] = $this->resolveIdentity($request);

            if (!$user && !$sessionId) {
                return response()->json([
                    'status'  => false,
                    'message' => 'X-Session-ID header required for guest users.',
                ], 422);
            }

            /*
            |--------------------------------------------------------------------------
            | Get current quote context
            |--------------------------------------------------------------------------
            */
            $quoteToken = $this->getCurrentQuoteToken(
                $request,
                $user,
                $storeId
            );

            /*
            |--------------------------------------------------------------------------
            | Get items from CURRENT cart context only
            |--------------------------------------------------------------------------
            */
            $currentCartQuery = $this->applyCurrentCartContext(
                $this->cartQuery(
                    $user,
                    $sessionId,
                    $storeId
                ),
                $quoteToken
            );

            $cartItems = $currentCartQuery->get();

            if ($cartItems->isEmpty()) {
                // A coupon and checkout form left over from an earlier, emptied cart.
                $this->clearPendingCouponIfCartEmpty($storeId, $user, $sessionId, $quoteToken);
                $this->clearCheckoutFormIfCartEmpty($storeId, $user, $sessionId, $quoteToken);

                return response()->json([
                    'status'  => true,
                    'message' => 'Cart is already empty.',
                ], 200);
            }

            /*
            |--------------------------------------------------------------------------
            | Save IDs before soft deleting
            |--------------------------------------------------------------------------
            */
            $cartIds = $cartItems
                ->pluck('id')
                ->values()
                ->all();

            $deletedCount = 0;

            DB::transaction(function () use (
                $storeId,
                $user,
                $sessionId,
                $quoteToken,
                $cartItems,
                $cartIds,
                &$deletedCount
            ) {

                /*
                |--------------------------------------------------------------------------
                | Soft delete current cart items
                |--------------------------------------------------------------------------
                */
                foreach ($cartItems as $cartItem) {
                    $cartItem->delete();

                    $deletedCount++;
                }

                /*
                |--------------------------------------------------------------------------
                | Remove shipping rate for CURRENT cart context only
                |--------------------------------------------------------------------------
                */
                $shippingQuery = CartShippingRate::query()
                    ->where('store_id', $storeId);

                if ($user) {

                    $shippingQuery->where(
                        'user_id',
                        $user->id
                    );
                } else {

                    $shippingQuery
                        ->whereNull('user_id')
                        ->whereIn(
                            'session_id',
                            $this->guestSessionValues($sessionId)
                        );
                }

                if ($quoteToken) {

                    /*
                    |--------------------------------------------------------------------------
                    | Draft cart
                    |--------------------------------------------------------------------------
                    */
                    $shippingQuery->where(
                        'quote_token',
                        $quoteToken
                    );
                } else {

                    /*
                    |--------------------------------------------------------------------------
                    | Normal cart
                    |--------------------------------------------------------------------------
                    */
                    $shippingQuery
                        ->where(function ($query) {
                            $query
                                ->whereNull('quote_token')
                                ->orWhere('quote_token', '');
                        })
                        ->where(function ($query) use ($cartIds) {

                            foreach ($cartIds as $index => $cartId) {

                                if ($index === 0) {

                                    $query->whereJsonContains(
                                        'cart_ids',
                                        $cartId
                                    );
                                } else {

                                    $query->orWhereJsonContains(
                                        'cart_ids',
                                        $cartId
                                    );
                                }
                            }
                        });
                }

                $shippingQuery->delete();

                /*
                |--------------------------------------------------------------------------
                | Synchronize draft order
                |--------------------------------------------------------------------------
                |
                | At this point all active cart items belonging to the current
                | draft have been soft deleted.
                |
                | syncDraftOrderFromCart() will therefore detect an empty draft
                | and:
                |
                | 1. Remove OrderCartItemProduct bridge records.
                | 2. Remove draft order items.
                | 3. Soft-delete the draft order.
                | 4. Reset the current cart context to normal cart.
                |
                | Other draft carts remain untouched.
                |
                */
                if ($quoteToken && $user) {

                    $this->syncDraftOrderFromCart(
                        $storeId,
                        $user,
                        $quoteToken
                    );
                }
            });

            // Empty cart: its applied coupon and saved checkout form are removed too.
            $this->clearPendingCouponIfCartEmpty($storeId, $user, $sessionId, $quoteToken);
            $this->clearCheckoutFormIfCartEmpty($storeId, $user, $sessionId, $quoteToken);

            return response()->json([
                'status'  => true,
                'message' => 'Cart cleared successfully.',
                'data'    => [
                    'deletedItems'  => $deletedCount,
                ],
            ], 200);
        } catch (Exception $e) {

            return response()->json([
                'status'  => false,
                'message' => 'Failed to clear cart.',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    // ─────────────────────────────────────────────────────────────
    // POST /web/cart/add-cart
    // ─────────────────────────────────────────────────────────────
    // public function storeCart(Request $request)
    // {
    //     try {
    //         $storeId = current_store_id();

    //         if (!$storeId) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Store not selected or token invalid.',
    //             ], 400);
    //         }

    //         $validated = $request->validate([
    //             'productId' => 'required|exists:products,id',
    //             'quantity'  => 'required|integer|min:1',
    //         ]);

    //         [$user, $sessionId] = $this->resolveIdentity($request);

    //         if (!$user && !$sessionId) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'X-Session-ID header required for guest users.',
    //             ], 422);
    //         }

    //         $product = Product::find($validated['productId']);

    //         $quantity     = (int) $validated['quantity'];
    //         $minQty       = (int) $product->min_purchase_quantity;
    //         $maxQty       = (int) $product->max_purchase_quantity;
    //         $currentStock = (int) $product->current_stock;

    //         if ($minQty > 0 && $quantity < $minQty) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Minimum purchase quantity for this product is ' . $minQty . '.',
    //             ], 422);
    //         }

    //         if ($maxQty > 0 && $quantity > $maxQty) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Maximum purchase quantity for this product is ' . $maxQty . '.',
    //             ], 422);
    //         }

    //         $existingNormal = $this->cartQuery($user, $sessionId, $storeId)
    //             ->where('product_id', $validated['productId'])
    //             ->where(function ($q) {
    //                 $q->where('isdraftcart', 0)->orWhereNull('isdraftcart');
    //             })
    //             ->first();

    //         $existingDraft = $this->cartQuery($user, $sessionId, $storeId)
    //             ->where('product_id', $validated['productId'])
    //             ->where('isdraftcart', 1)
    //             ->first();

    //         $existingForStock = $existingNormal ?: null;

    //         if ($minQty == 0 && $maxQty == 0) {
    //             $totalQty = $quantity + ($existingForStock?->quantity ?? 0);

    //             if ($totalQty > $currentStock) {
    //                 return response()->json([
    //                     'status'  => false,
    //                     'message' => "Only {$currentStock} item(s) available in stock.",
    //                 ], 422);
    //             }
    //         }

    //         if ($existingNormal) {
    //             $existingNormal->increment('quantity', $quantity);
    //             $cartItem = $existingNormal->fresh();
    //         } else {
    //             $cartItem = Cart::create([
    //                 'store_id'    => $storeId,
    //                 'user_id'     => $user?->id,
    //                 'session_id'  => $sessionId,
    //                 'product_id'  => $validated['productId'],
    //                 'quantity'    => $quantity,
    //                 'isdraftcart' => 0,
    //             ]);
    //         }

    //         CartShippingRate::where('store_id', $storeId)
    //             ->whereJsonContains('cart_ids', $cartItem->id)
    //             ->delete();

    //         return response()->json([
    //             'status'  => true,
    //             'message' => 'Item added to cart successfully.',
    //             'data'    => new CartResource($cartItem->load($this->productRelations())),
    //         ], 201);
    //     } catch (ValidationException $e) {
    //         return response()->json([
    //             'status'  => false,
    //             'message' => 'Validation failed.',
    //             'errors'  => $e->errors(),
    //         ], 422);
    //     } catch (Exception $e) {
    //         return response()->json([
    //             'status'  => false,
    //             'message' => 'Failed to add item to cart.',
    //             'error'   => $e->getMessage(),
    //         ], 500);
    //     }
    // }

    public function storeCart(Request $request)
    {
        try {
            $storeId = current_store_id();

            if (!$storeId) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Store not selected or token invalid.',
                ], 400);
            }

            $validated = $request->validate([
                'productId' => 'required|exists:products,id',
                'quantity'  => 'required|integer|min:1',
                // What was chosen on a product with options (see the product options docs).
                'selections' => 'nullable|array|max:70',
                'variantId'  => 'nullable|integer',
            ]);

            [$user, $sessionId] = $this->resolveIdentity($request);

            if (!$user && !$sessionId) {
                return response()->json([
                    'status'  => false,
                    'message' => 'X-Session-ID header required for guest users.',
                ], 422);
            }

            $quoteToken = $this->getCurrentQuoteToken(
                $request,
                $user,
                $storeId
            );

            // Same lookup and rules as add-by-sku: this store's product,
            // visible on the storefront, purchasable.
            $product = Product::query()
                ->where('store_id', $storeId)
                ->where('visible_on_storefront', 1)
                ->tap(fn ($products) => \App\Services\Catalog\CategoryAccess::applyToProducts($products))
                ->find($validated['productId']);

            if (!$product) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Product not found.',
                ], 404);
            }
            $product = $this->chosenProduct($product, $validated);

            if ($error = $this->purchasabilityError($product)) {
                return $error;
            }

            $quantity     = (int) $validated['quantity'];
            $minQty       = (int) $product->min_purchase_quantity;
            $maxQty       = (int) $product->max_purchase_quantity;

            if ($minQty > 0 && $quantity < $minQty) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Minimum purchase quantity for this product is ' . $minQty . '.',
                ], 422);
            }

            if ($maxQty > 0 && $quantity > $maxQty) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Maximum purchase quantity for this product is ' . $maxQty . '.',
                ], 422);
            }

            /*
            |--------------------------------------------------------------------------
            | Find product ONLY in current cart context
            |--------------------------------------------------------------------------
            */
            $existingCartItem = $this->applyCurrentCartContext(
                $this->cartQuery(
                    $user,
                    $sessionId,
                    $storeId
                ),
                $quoteToken
            )
                ->where('product_id', $product->id)
                ->first();

            /*
            |--------------------------------------------------------------------------
            | Stock check
            |--------------------------------------------------------------------------
            */
            if ($error = $this->stockError($product, $quantity + (int) ($existingCartItem?->quantity ?? 0), $this->applyCurrentCartContext($this->cartQuery($user, $sessionId, $storeId), $quoteToken))) {
                return $error;
            }

            // First product of an empty cart: a coupon left over from an
            // earlier, emptied cart is not carried over.
            if (!$existingCartItem) {
                $this->clearPendingCouponIfCartEmpty($storeId, $user, $sessionId, $quoteToken);
            }

            /*
            |--------------------------------------------------------------------------
            | Add / update current cart
            |--------------------------------------------------------------------------
            */
            if ($existingCartItem) {
                $existingCartItem->increment(
                    'quantity',
                    $quantity
                );

                $cartItem = $existingCartItem->fresh();
            } else {
                $cartItem = Cart::create([
                    'store_id'    => $storeId,
                    'user_id'     => $user?->id,
                    'session_id'  => $sessionId,
                    'product_id'  => $product->id,
                    'quantity'    => $quantity,
                    'quote_token' => $quoteToken,
                    'isdraftcart' => $quoteToken ? 1 : 0,
                ]);
            }

            /*
            |--------------------------------------------------------------------------
            | Cart changed → invalidate shipping rate for CURRENT context only
            |--------------------------------------------------------------------------
            */
            $shippingQuery = CartShippingRate::query()
                ->where('store_id', $storeId);

            if ($user) {
                $shippingQuery->where('user_id', $user->id);
            } else {
                $shippingQuery
                    ->whereNull('user_id')
                    ->whereIn('session_id', $this->guestSessionValues($sessionId));
            }

            if ($quoteToken) {
                $shippingQuery->where('quote_token', $quoteToken);
            } else {
                $shippingQuery->where(function ($q) {
                    $q->whereNull('quote_token')
                        ->orWhere('quote_token', '');
                });
            }

            $shippingQuery->delete();

            return response()->json([
                'status'  => true,
                'message' => 'Item added to cart successfully.',
                'data'    => new CartResource(
                    $cartItem->load($this->productRelations())
                ),
            ], 201);
        } catch (ValidationException $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Validation failed.',
                'errors'  => $e->errors(),
            ], 422);
        } catch (Exception $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Failed to add item to cart.',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    // ─────────────────────────────────────────────────────────────
    // PUT /web/cart/update/{id}
    // ─────────────────────────────────────────────────────────────

    // public function updateCart(Request $request, $id)
    // {
    //     try {
    //         $storeId = current_store_id();
    //         if (!$storeId) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Store not selected or token invalid.',
    //             ], 400);
    //         }

    //         $validated = $request->validate([
    //             'quantity' => 'required|integer|min:1',
    //         ]);

    //         [$user, $sessionId] = $this->resolveIdentity($request);

    //         if (!$user && !$sessionId) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'X-Session-ID header required for guest users.',
    //             ], 422);
    //         }

    //         $cartItem = $this->cartQuery($user, $sessionId, $storeId)
    //             ->where('id', $id)
    //             ->firstOrFail();

    //         $product = Product::find($cartItem->product_id);
    //         $quantity = (int) $validated['quantity'];
    //         $minQty = (int) $product->min_purchase_quantity;
    //         $maxQty = (int) $product->max_purchase_quantity;

    //         if ($minQty > 0 && $quantity < $minQty) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Minimum purchase quantity for this product is ' . $minQty . '.',
    //             ], 422);
    //         }

    //         if ($maxQty > 0 && $quantity > $maxQty) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Maximum purchase quantity for this product is ' . $maxQty . '.',
    //             ], 422);
    //         }

    //         $cartItem->update(['quantity' => $validated['quantity']]);

    //         CartShippingRate::where('store_id', $storeId)
    //             ->whereJsonContains('cart_ids', $cartItem->id)
    //             ->delete();

    //         return response()->json([
    //             'status'  => true,
    //             'message' => 'Cart item updated successfully',
    //             'data'    => new CartResource($cartItem->load($this->productRelations())),
    //         ], 200);
    //     } catch (ModelNotFoundException $e) {
    //         return response()->json([
    //             'status'  => false,
    //             'message' => 'Cart item not found',
    //         ], 404);
    //     } catch (Exception $e) {
    //         return response()->json([
    //             'status'  => false,
    //             'message' => 'Failed to update cart item',
    //             'error'   => $e->getMessage(),
    //         ], 500);
    //     }
    // }

    // public function updateCart(Request $request, $id)
    // {
    //     try {
    //         $storeId = current_store_id();

    //         if (!$storeId) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Store not selected or token invalid.',
    //             ], 400);
    //         }

    //         $validated = $request->validate([
    //             'quantity' => 'required|integer|min:1',
    //         ]);

    //         [$user, $sessionId] = $this->resolveIdentity($request);

    //         if (!$user && !$sessionId) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'X-Session-ID header required for guest users.',
    //             ], 422);
    //         }

    //         $quoteToken = $this->getCurrentQuoteToken(
    //             $request,
    //             $user,
    //             $storeId
    //         );

    //         $cartItem = $this->applyCurrentCartContext(
    //             $this->cartQuery($user, $sessionId, $storeId),
    //             $quoteToken
    //         )
    //             ->where('id', $id)
    //             ->firstOrFail();

    //         $product = Product::find($cartItem->product_id);

    //         if (!$product) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Product not found.',
    //             ], 404);
    //         }

    //         $quantity = (int) $validated['quantity'];
    //         $minQty   = (int) $product->min_purchase_quantity;
    //         $maxQty   = (int) $product->max_purchase_quantity;

    //         if ($minQty > 0 && $quantity < $minQty) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Minimum purchase quantity for this product is ' . $minQty . '.',
    //             ], 422);
    //         }

    //         if ($maxQty > 0 && $quantity > $maxQty) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Maximum purchase quantity for this product is ' . $maxQty . '.',
    //             ], 422);
    //         }

    //         $cartItem->update([
    //             'quantity' => $quantity,
    //         ]);

    //         CartShippingRate::where('store_id', $storeId)
    //             ->whereJsonContains('cart_ids', $cartItem->id)
    //             ->delete();

    //         return response()->json([
    //             'status'  => true,
    //             'message' => 'Cart item updated successfully',
    //             'data'    => new CartResource(
    //                 $cartItem->load($this->productRelations())
    //             ),
    //         ], 200);

    //     } catch (ModelNotFoundException $e) {
    //         return response()->json([
    //             'status'  => false,
    //             'message' => 'Cart item not found',
    //         ], 404);

    //     } catch (Exception $e) {
    //         return response()->json([
    //             'status'  => false,
    //             'message' => 'Failed to update cart item',
    //             'error'   => $e->getMessage(),
    //         ], 500);
    //     }
    // }

    public function updateCart(Request $request, $id)
    {
        try {
            $storeId = current_store_id();

            if (!$storeId) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Store not selected or token invalid.',
                ], 400);
            }

            $validated = $request->validate([
                'quantity' => 'required|integer|min:1',
            ]);

            [$user, $sessionId] = $this->resolveIdentity($request);

            if (!$user && !$sessionId) {
                return response()->json([
                    'status'  => false,
                    'message' => 'X-Session-ID header required for guest users.',
                ], 422);
            }

            $quoteToken = $this->getCurrentQuoteToken(
                $request,
                $user,
                $storeId
            );

            /*
            |--------------------------------------------------------------------------
            | Find item ONLY inside current cart context
            |--------------------------------------------------------------------------
            */
            $cartItem = $this->applyCurrentCartContext(
                $this->cartQuery(
                    $user,
                    $sessionId,
                    $storeId
                ),
                $quoteToken
            )
                ->where('id', $id)
                ->firstOrFail();

            $product = Product::where('store_id', $storeId)
                ->find($cartItem->product_id);

            if (!$product) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Product not found.',
                ], 404);
            }

            $quantity = (int) $validated['quantity'];

            $minQty = (int) $product->min_purchase_quantity;
            $maxQty = (int) $product->max_purchase_quantity;

            if ($minQty > 0 && $quantity < $minQty) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Minimum purchase quantity for this product is ' . $minQty . '.',
                ], 422);
            }

            if ($maxQty > 0 && $quantity > $maxQty) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Maximum purchase quantity for this product is ' . $maxQty . '.',
                ], 422);
            }

            // Same stock rule as add-cart / add-by-sku. The quantity is set
            // (not added), so the new line quantity is checked.
            if ($error = $this->stockError($product, $quantity, $this->applyCurrentCartContext($this->cartQuery($user, $sessionId, $storeId), $quoteToken))) {
                return $error;
            }

            /*
            |--------------------------------------------------------------------------
            | Update cart + synchronize draft atomically
            |--------------------------------------------------------------------------
            */
            DB::transaction(function () use (
                $cartItem,
                $quantity,
                $storeId,
                $user,
                $sessionId,
                $quoteToken
            ) {
                $cartItem->update([
                    'quantity' => $quantity,
                ]);

                /*
                |--------------------------------------------------------------------------
                | If this is a draft, synchronize its OrderCartItemProduct quantity.
                |--------------------------------------------------------------------------
                */
                if ($quoteToken && $user) {

                    OrderCartItemProduct::query()
                        ->where('cart_id', $cartItem->id)
                        ->where('product_id', $cartItem->product_id)
                        ->update([
                            'qty' => $quantity,
                        ]);
                }

                /*
                |--------------------------------------------------------------------------
                | Quantity changed → invalidate shipping rate
                |--------------------------------------------------------------------------
                */
                $shippingQuery = CartShippingRate::query()
                    ->where('store_id', $storeId);

                if ($user) {
                    $shippingQuery->where('user_id', $user->id);
                } else {
                    $shippingQuery
                        ->whereNull('user_id')
                        ->whereIn('session_id', $this->guestSessionValues($sessionId));
                }

                if ($quoteToken) {
                    $shippingQuery->where('quote_token', $quoteToken);
                } else {
                    $shippingQuery->where(function ($q) {
                        $q->whereNull('quote_token')
                            ->orWhere('quote_token', '');
                    });
                }

                $shippingQuery->delete();

                /*
                |--------------------------------------------------------------------------
                | Synchronize draft order
                |--------------------------------------------------------------------------
                */
                if ($quoteToken && $user) {
                    $this->syncDraftOrderFromCart(
                        $storeId,
                        $user,
                        $quoteToken
                    );
                }
            });

            return response()->json([
                'status'  => true,
                'message' => 'Cart item updated successfully',
                'data'    => new CartResource(
                    $cartItem->fresh()->load($this->productRelations())
                ),
            ], 200);
        } catch (ValidationException $e) {

            // Same body as the other cart endpoints (previously a 500).
            return response()->json([
                'status'  => false,
                'message' => 'Validation failed.',
                'errors'  => $e->errors(),
            ], 422);
        } catch (ModelNotFoundException $e) {

            return response()->json([
                'status'  => false,
                'message' => 'Cart item not found',
            ], 404);
        } catch (Exception $e) {

            return response()->json([
                'status'  => false,
                'message' => 'Failed to update cart item',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    // ─────────────────────────────────────────────────────────────
    // DELETE /web/cart/delete/{id}
    // ─────────────────────────────────────────────────────────────

    // public function destroyCart(Request $request, $id)
    // {
    //     try {
    //         $storeId = current_store_id();
    //         if (!$storeId) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Store not selected or token invalid.',
    //             ], 400);
    //         }

    //         [$user, $sessionId] = $this->resolveIdentity($request);

    //         if (!$user && !$sessionId) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'X-Session-ID header required for guest users.',
    //             ], 422);
    //         }

    //         $cartItem = $this->cartQuery($user, $sessionId, $storeId)
    //             ->where('id', $id)
    //             ->firstOrFail();

    //         $cartItem->delete();

    //         // ─── Shipping Rate Cleanup ────────────────────────────────
    //         // Cart item delete hua → cart_shipping_rates mein check karo
    //         // Agar is cart ID ka record hai to delete karo
    //         // ─────────────────────────────────────────────────────────
    //         CartShippingRate::where('store_id', $storeId)
    //             ->whereJsonContains('cart_ids', $cartItem->id)
    //             ->delete();

    //         return response()->json([
    //             'status'  => true,
    //             'message' => 'Cart item removed successfully',
    //         ], 200);
    //     } catch (ModelNotFoundException $e) {
    //         return response()->json([
    //             'status'  => false,
    //             'message' => 'Cart item not found',
    //         ], 404);
    //     } catch (Exception $e) {
    //         return response()->json([
    //             'status'  => false,
    //             'message' => 'Failed to remove cart item',
    //             'error'   => $e->getMessage(),
    //         ], 500);
    //     }
    // }

    public function destroyCart(Request $request, $id)
    {
        try {
            $storeId = current_store_id();

            if (!$storeId) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Store not selected or token invalid.',
                ], 400);
            }

            [$user, $sessionId] = $this->resolveIdentity($request);

            if (!$user && !$sessionId) {
                return response()->json([
                    'status'  => false,
                    'message' => 'X-Session-ID header required for guest users.',
                ], 422);
            }

            /*
            |--------------------------------------------------------------------------
            | Get current quote context
            |--------------------------------------------------------------------------
            */
            $quoteToken = $this->getCurrentQuoteToken(
                $request,
                $user,
                $storeId
            );

            /*
            |--------------------------------------------------------------------------
            | Find item ONLY inside current cart context
            |--------------------------------------------------------------------------
            */
            $cartItem = $this->applyCurrentCartContext(
                $this->cartQuery($user, $sessionId, $storeId),
                $quoteToken
            )
                ->where('id', $id)
                ->firstOrFail();

            DB::transaction(function () use (
                $storeId,
                $user,
                $sessionId,
                $quoteToken,
                $cartItem
            ) {

                /*
                |--------------------------------------------------------------------------
                | Soft delete cart item
                |--------------------------------------------------------------------------
                */
                $cartItem->delete();

                /*
                |--------------------------------------------------------------------------
                | Remove bridge record for this cart item
                |--------------------------------------------------------------------------
                |
                | This bridge is only relevant for draft carts.
                |
                */
                if ($quoteToken && $user) {
                    OrderCartItemProduct::query()
                        ->where('cart_id', $cartItem->id)
                        ->where('product_id', $cartItem->product_id)
                        ->delete();
                }

                /*
                |--------------------------------------------------------------------------
                | Remove shipping rate belonging to THIS cart context
                |--------------------------------------------------------------------------
                */
                $shippingQuery = CartShippingRate::query()
                    ->where('store_id', $storeId);

                if ($user) {
                    $shippingQuery->where('user_id', $user->id);
                } else {
                    $shippingQuery
                        ->whereNull('user_id')
                        ->whereIn('session_id', $this->guestSessionValues($sessionId));
                }

                if ($quoteToken) {

                    $shippingQuery
                        ->where('quote_token', $quoteToken);
                } else {

                    $shippingQuery
                        ->where(function ($query) {
                            $query
                                ->whereNull('quote_token')
                                ->orWhere('quote_token', '');
                        })
                        ->whereJsonContains('cart_ids', $cartItem->id);
                }

                $shippingQuery->delete();

                /*
                |--------------------------------------------------------------------------
                | Synchronize draft order
                |--------------------------------------------------------------------------
                |
                | If this is a draft cart:
                |
                | - Recalculate order items
                | - Recalculate subtotal/total
                | - Update quantities
                | - Preserve custom draft prices
                | - If cart is now empty, soft-delete the draft order
                | - Switch current context back to normal cart
                |
                | Other drafts remain untouched.
                |
                */
                if ($quoteToken && $user) {
                    $this->syncDraftOrderFromCart(
                        $storeId,
                        $user,
                        $quoteToken
                    );
                }
            });

            // Last item removed: the cart's applied coupon and saved checkout form are removed too.
            $this->clearPendingCouponIfCartEmpty($storeId, $user, $sessionId, $quoteToken);
            $this->clearCheckoutFormIfCartEmpty($storeId, $user, $sessionId, $quoteToken);

            return response()->json([
                'status'  => true,
                'message' => 'Cart item removed successfully',
            ], 200);
        } catch (ModelNotFoundException $e) {

            return response()->json([
                'status'  => false,
                'message' => 'Cart item not found',
            ], 404);
        } catch (Exception $e) {

            return response()->json([
                'status'  => false,
                'message' => 'Failed to remove cart item',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }


    // ─────────────────────────────────────────────────────────────
    // POST /web/cart/transfer
    // Auth required - login ke baad guest cart user cart mein move
    // ─────────────────────────────────────────────────────────────
    // public function transferGuestCartToUser(Request $request)
    // {
    //     try {
    //         $storeId = current_store_id();
    //         if (!$storeId) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Store not selected or token invalid.',
    //             ], 400);
    //         }

    //         $user      = auth('sanctum')->user();
    //         $sessionId = $request->header('X-Session-ID');

    //         if (!$sessionId) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'X-Session-ID header required',
    //             ], 422);
    //         }

    //         // Guest cart items is store ke liye
    //         $guestCartItems = Cart::where('store_id', $storeId)
    //             ->where('session_id', $sessionId)
    //             ->whereNull('user_id')
    //             ->get();

    //         if ($guestCartItems->isEmpty()) {
    //             return response()->json([
    //                 'status'  => true,
    //                 'message' => 'No guest cart items to transfer',
    //             ], 200);
    //         }

    //         foreach ($guestCartItems as $guestItem) {
    //             $userItem = Cart::where('store_id', $storeId)
    //                 ->where('user_id', $user->id)
    //                 ->where('product_id', $guestItem->product_id)
    //                 ->first();

    //             if ($userItem) {
    //                 // Same product → quantity add karo
    //                 $userItem->increment('quantity', $guestItem->quantity);
    //             } else {
    //                 // User cart mein copy karo
    //                 Cart::create([
    //                     'store_id'   => $storeId,
    //                     'user_id'    => $user->id,
    //                     'session_id' => null,
    //                     'product_id' => $guestItem->product_id,
    //                     'quantity'   => $guestItem->quantity,
    //                 ]);
    //             }

    //             $guestItem->delete();
    //         }

    //         $updatedCart = Cart::with($this->productRelations())
    //             ->where('store_id', $storeId)
    //             ->where('user_id', $user->id)
    //             ->get();

    //         return response()->json([
    //             'status'  => true,
    //             'message' => 'Guest cart transferred successfully',
    //             'data'    => CartResource::collection($updatedCart),
    //         ], 200);
    //     } catch (Exception $e) {
    //         return response()->json([
    //             'status'  => false,
    //             'message' => 'Failed to transfer guest cart',
    //             'error'   => $e->getMessage(),
    //         ], 500);
    //     }
    // }

    public function transferGuestCartToUser(Request $request)
    {
        try {
            $storeId = current_store_id();

            if (!$storeId) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Store not selected or token invalid.',
                ], 400);
            }

            $user = auth('sanctum')->user();

            if (!$user) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Authentication required.',
                ], 401);
            }

            $sessionId = GuestSession::fromRequest($request);

            if (!$sessionId) {
                return response()->json([
                    'status'  => false,
                    'message' => 'X-Session-ID header required',
                ], 422);
            }

            /*
            |--------------------------------------------------------------------------
            | Get guest NORMAL cart only
            |--------------------------------------------------------------------------
            |
            | A guest should never have a draft cart because drafts require login.
            | Still, we explicitly restrict this to normal cart rows for safety.
            |--------------------------------------------------------------------------
            */
            $guestCartItems = Cart::query()
                ->where('store_id', $storeId)
                ->whereIn('session_id', $this->guestSessionValues($sessionId))
                ->whereNull('user_id')
                ->where(function ($query) {
                    $query
                        ->whereNull('quote_token')
                        ->orWhere('quote_token', '');
                })
                ->where(function ($query) {
                    $query
                        ->where('isdraftcart', 0)
                        ->orWhereNull('isdraftcart');
                })
                ->get();

            if ($guestCartItems->isEmpty()) {
                return response()->json([
                    'status'  => true,
                    'message' => 'No guest cart items to transfer',
                ], 200);
            }

            /*
            |--------------------------------------------------------------------------
            | Important:
            |
            | We do NOT care which draft is currently selected.
            | Guest cart always transfers into the user's NORMAL cart.
            |--------------------------------------------------------------------------
            */
            DB::transaction(function () use (
                $storeId,
                $user,
                $guestCartItems
            ) {
                foreach ($guestCartItems as $guestItem) {

                    /*
                    |--------------------------------------------------------------------------
                    | Find matching product ONLY in user's NORMAL cart
                    |--------------------------------------------------------------------------
                    */
                    $userItem = Cart::query()
                        ->where('store_id', $storeId)
                        ->where('user_id', $user->id)
                        ->where('product_id', $guestItem->product_id)
                        ->where(function ($query) {
                            $query
                                ->whereNull('quote_token')
                                ->orWhere('quote_token', '');
                        })
                        ->where(function ($query) {
                            $query
                                ->where('isdraftcart', 0)
                                ->orWhereNull('isdraftcart');
                        })
                        ->first();

                    if ($userItem) {

                        /*
                        |--------------------------------------------------------------------------
                        | Same product already exists in normal cart
                        |--------------------------------------------------------------------------
                        */
                        $userItem->increment(
                            'quantity',
                            $guestItem->quantity
                        );
                    } else {

                        /*
                        |--------------------------------------------------------------------------
                        | Create new NORMAL cart item
                        |--------------------------------------------------------------------------
                        */
                        Cart::create([
                            'store_id'    => $storeId,
                            'user_id'     => $user->id,
                            'session_id'  => null,
                            'product_id'  => $guestItem->product_id,
                            'quantity'    => $guestItem->quantity,
                            'quote_token' => null,
                            'isdraftcart' => 0,
                        ]);
                    }

                    /*
                    |--------------------------------------------------------------------------
                    | Remove guest item after successful transfer
                    |--------------------------------------------------------------------------
                    */
                    $guestItem->delete();
                }
            });

            /*
            |--------------------------------------------------------------------------
            | Return user's NORMAL cart only
            |--------------------------------------------------------------------------
            */
            $updatedCart = Cart::with($this->productRelations())
                ->where('store_id', $storeId)
                ->where('user_id', $user->id)
                ->where(function ($query) {
                    $query
                        ->whereNull('quote_token')
                        ->orWhere('quote_token', '');
                })
                ->where(function ($query) {
                    $query
                        ->where('isdraftcart', 0)
                        ->orWhereNull('isdraftcart');
                })
                ->get();

            return response()->json([
                'status'  => true,
                'message' => 'Guest cart transferred successfully',
                'data'    => CartResource::collection($updatedCart),
            ], 200);
        } catch (Exception $e) {

            return response()->json([
                'status'  => false,
                'message' => 'Failed to transfer guest cart',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }


    // public function saveShippingRate(Request $request)
    // {
    //     try {
    //         $storeId = current_store_id();
    //         if (!$storeId) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Store not selected or token invalid.',
    //             ], 400);
    //         }

    //         $validated = $request->validate([
    //             'cartId'             => 'required|array|min:1',
    //             'cartId.*'           => 'required|integer|exists:carts,id',
    //             'country'            => 'required|string|max:255',
    //             'state'              => 'required|string|max:255',
    //             'city'               => 'nullable|string|max:255',
    //             'zip'                => 'required|string|max:50',
    //             'rate'               => 'required|array',
    //             'rate.service_type'  => 'required|string|max:255',
    //             'rate.method_type'   => 'required|string|max:255',
    //             'rate.total_charge'  => 'required|numeric|min:0',
    //         ]);

    //         [$user, $sessionId] = $this->resolveIdentity($request);

    //         if (!$user && !$sessionId) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'X-Session-ID header required for guest users.',
    //             ], 422);
    //         }

    //         // Cart IDs validate karo - sirf us user/session ki carts
    //         $validCartCount = Cart::whereIn('id', $validated['cartId'])
    //             ->where('store_id', $storeId)
    //             ->when($user,  fn($q) => $q->where('user_id', $user->id))
    //             ->when(!$user, fn($q) => $q->where('session_id', $sessionId)->whereNull('user_id'))
    //             ->count();

    //         if ($validCartCount !== count($validated['cartId'])) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'One or more cart IDs are invalid.',
    //             ], 422);
    //         }

    //         // Save ya update karo
    //         $shippingRate = CartShippingRate::updateOrCreate(
    //             [
    //                 'store_id'   => $storeId,
    //                 'user_id'    => $user?->id,
    //                 'session_id' => $sessionId,
    //             ],
    //             [
    //                 'cart_ids'     => $validated['cartId'],
    //                 'country'      => $validated['country'],
    //                 'state'        => $validated['state'],
    //                 'city'         => $validated['city'] ?? null,
    //                 'zip'          => $validated['zip'],
    //                 'service_type' => $validated['rate']['service_type'],
    //                 'method_type'  => $validated['rate']['method_type'],
    //                 'total_charge' => $validated['rate']['total_charge'],
    //             ]
    //         );

    //         return response()->json([
    //             'status'  => true,
    //             'message' => 'Shipping rate saved successfully.',
    //             'data'    => [
    //                 'id'       => $shippingRate->id,
    //                 'storeId'  => $shippingRate->store_id,
    //                 'cartIds'  => $shippingRate->cart_ids,
    //                 'country'  => $shippingRate->country,
    //                 'state'    => $shippingRate->state,
    //                 'city'     => $shippingRate->city,
    //                 'zip'      => $shippingRate->zip,
    //                 'rate'     => [
    //                     'service_type' => $shippingRate->service_type,
    //                     'method_type'  => $shippingRate->method_type,
    //                     'total_charge' => $shippingRate->total_charge,
    //                 ],
    //             ],
    //         ], 201);
    //     } catch (ValidationException $e) {
    //         return response()->json([
    //             'status'  => false,
    //             'message' => 'Validation failed',
    //             'errors'  => $e->errors(),
    //         ], 422);
    //     } catch (\Exception $e) {
    //         return response()->json([
    //             'status'  => false,
    //             'message' => 'Failed to save shipping rate',
    //             'error'   => $e->getMessage(),
    //         ], 500);
    //     }
    // }

    public function saveShippingRate(Request $request)
    {
        try {
            $storeId = current_store_id();

            if (!$storeId) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Store not selected or token invalid.',
                ], 400);
            }

            [$user, $sessionId] = $this->resolveIdentity($request);

            if (!$user && !$sessionId) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Authentication or Session ID required.',
                ], 422);
            }

            // Older clients send only `country` as an ISO-2 code; accept it as countryCode.
            if (!$request->filled('countryCode')
                && is_string($request->input('country'))
                && preg_match('/^[A-Za-z]{2}$/', trim($request->input('country')))) {
                $request->merge(['countryCode' => strtoupper(trim($request->input('country')))]);
            }

            // The checkout rates API returns camelCase rates (methodId,
            // serviceType, methodType, totalCharge); accept those keys too.
            // An explicit snake_case value always wins (existing clients).
            $aliases = ['methodId' => 'method_id', 'serviceType' => 'service_type', 'methodType' => 'method_type', 'totalCharge' => 'total_charge'];
            $topLevel = [];
            foreach ($aliases as $camel => $snake) {
                if (!$request->has($snake) && $request->has($camel)) {
                    $topLevel[$snake] = $request->input($camel);
                }
            }
            $rate = $request->input('rate');
            if (is_array($rate)) {
                foreach ($aliases as $camel => $snake) {
                    if (!array_key_exists($snake, $rate) && array_key_exists($camel, $rate)) {
                        $rate[$snake] = $rate[$camel];
                    }
                }
                $topLevel['rate'] = $rate;
            }
            if ($topLevel !== []) {
                $request->merge($topLevel);
            }

            $validated = $request->validate([
                'cartId' => 'nullable',
                'cartIds' => 'nullable|array',

                'country' => 'nullable|string',
                'countryCode' => 'required|string|size:2',
                'state' => 'nullable|string',
                'city' => 'nullable|string',
                'zip' => 'nullable|string',

                'service_type' => 'nullable|string',
                'method_type' => 'nullable|string',
                'total_charge' => 'nullable|numeric|min:0',
                // shipping_methods.id of the chosen rate (rates' method_id).
                'method_id' => 'required_without:rate.method_id|integer|min:1',

                'rate' => 'nullable|array',
                'rate.service_type' => 'nullable|string',
                'rate.method_type' => 'nullable|string',
                'rate.total_charge' => 'nullable|numeric',
                'rate.method_id' => 'required_without:method_id|integer|min:1',
                // Currency the rate was requested and shown in (the rates
                // request's currency); top level or inside rate.
                'currency' => 'nullable|string|size:3',
                'rate.currency' => 'nullable|string|size:3',
                // Optional, for methods that use the discounted subtotal.
                'couponCode' => 'nullable|string|max:255',
            ]);

            $topCurrency = isset($validated['currency']) ? strtoupper($validated['currency']) : null;
            $rateCurrencyInput = data_get($validated, 'rate.currency');
            $rateCurrencyInput = is_string($rateCurrencyInput) ? strtoupper($rateCurrencyInput) : null;
            if ($topCurrency !== null && $rateCurrencyInput !== null && $topCurrency !== $rateCurrencyInput) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Validation failed',
                    'errors'  => ['currency' => ['The currency does not match the selected rate\'s currency.']],
                ], 422);
            }
            $displayCurrencies = app(\App\Services\Shipping\ShippingDisplayCurrency::class);
            // Without a currency: the store default (the old fallback was USD).
            $selectedCurrency = $topCurrency
                ?? $rateCurrencyInput
                ?? strtoupper((string) ($displayCurrencies->defaultCurrency($storeId)?->code ?: 'USD'));

            // The method must be one of this store's shipping methods.
            $requestedMethodId = $validated['method_id']
                ?? data_get($validated, 'rate.method_id');
            $shippingMethodId = null;
            if ($requestedMethodId !== null) {
                $shippingMethodId = \App\Models\ShippingMethod::idForStore($requestedMethodId, (int) $storeId);
                if ($shippingMethodId === null) {
                    return response()->json([
                        'status'  => false,
                        'message' => 'Validation failed',
                        'errors'  => ['method_id' => ['The selected shipping method is not available for this store.']],
                    ], 422);
                }
            }

            $serviceType = $validated['service_type']
                ?? data_get($validated, 'rate.service_type');

            $methodType = $validated['method_type']
                ?? data_get($validated, 'rate.method_type');

            /*
            |--------------------------------------------------------------------------
            | Current cart context
            |--------------------------------------------------------------------------
            */

            $quoteToken = $this->getCurrentQuoteToken(
                $request,
                $user,
                $storeId
            );

            /*
            |--------------------------------------------------------------------------
            | Resolve CURRENT cart IDs from backend context
            |--------------------------------------------------------------------------
            |
            | We do not trust cart IDs coming from frontend to determine which
            | cart/draft this shipping rate belongs to.
            |
            */

            $cartQuery = $this->applyCurrentCartContext(
                $this->cartQuery(
                    $user,
                    $sessionId,
                    $storeId
                ),
                $quoteToken
            );

            $cartIds = $cartQuery
                ->pluck('id')
                ->values()
                ->all();

            /*
            |--------------------------------------------------------------------------
            | If frontend supplied cart IDs, we don't use them to establish
            | the current cart. The current backend context remains authoritative.
            |--------------------------------------------------------------------------
            */

            $customOnlyQuoteLines = null;
            if (empty($cartIds)) {
                // A draft of custom products only: no cart lines. The store's
                // method on the draft keeps the store's shipping; another
                // method the shopper picks is quoted for the custom products
                // (no weight), as BigCommerce lets the shopper change it.
                $customOnlyDraft = $this->customOnlyDraftFor((int) $storeId, $user, $quoteToken);
                if (!$customOnlyDraft) {
                    return response()->json([
                        'status'  => false,
                        'message' => 'Cart not found.',
                    ], 404);
                }
                $pricing = app(\App\Services\CheckoutPricing::class);
                $draftCurrency = \App\Models\Currency::query()
                    ->where('store_id', $storeId)
                    ->where('code', $selectedCurrency)
                    ->first();
                $draftShipping = $draftCurrency ? $pricing->draftShipping($customOnlyDraft, [], null, $draftCurrency) : null;
                $draftRate = CartShippingRate::query()
                    ->where('store_id', $storeId)
                    ->where('user_id', $user->id)
                    ->where('quote_token', $quoteToken)
                    ->latest('id')
                    ->first();
                if ($draftRate && $draftShipping && (int) $draftShipping['methodId'] === (int) $shippingMethodId) {
                    return response()->json([
                        'status'  => true,
                        'message' => 'Shipping rate saved successfully.',
                        'data'    => $this->shippingRateData($draftRate),
                    ], 201);
                }
                $exchangeRate = (float) ($customOnlyDraft->exchange_rate ?? 0) > 0 ? (float) $customOnlyDraft->exchange_rate : 1.0;
                $customOnlyQuoteLines = \App\Models\OrderItem::query()
                    ->where('order_id', $customOnlyDraft->id)
                    ->where('is_custom', true)
                    ->get()
                    ->map(fn ($item) => [
                        'custom'     => true,
                        'name'       => (string) $item->product_name,
                        'quantity'   => (int) $item->quantity,
                        'unit_price' => max(0.0, (float) $item->price) / $exchangeRate,
                    ])
                    ->all();
            }

            $destination = [
                'country_code' => strtoupper($validated['countryCode']),
                'state' => $validated['state'] ?? null,
                'city' => $validated['city'] ?? null,
                'postal_code' => $validated['zip'] ?? null,
            ];
            $cartItemsForQuote = $customOnlyQuoteLines ?? \App\Models\Cart::query()
                ->where('store_id', $storeId)
                ->whereIn('id', $cartIds)
                ->get(['product_id', 'quantity'])
                ->map(fn ($item) => ['product_id' => (int) $item->product_id, 'quantity' => (int) $item->quantity])
                ->all();
            // Quote exactly as the rates endpoint does: a display-only
            // currency is quoted in the store default and converted for
            // display; any other currency is quoted directly.
            [$quoteCurrency, $displayCurrency, $chargeCurrency] = $displayCurrencies->resolve($storeId, $selectedCurrency);
            try {
                $matchedRate = app(\App\Services\CheckoutShippingQuoteService::class)->quote(
                    (int) $storeId,
                    $quoteCurrency,
                    $cartItemsForQuote,
                    $destination,
                    $shippingMethodId,
                    $serviceType,
                    ($customOnlyQuoteLines !== null ? 0.0 : app(\App\Services\Shipping\ShippingPackageBuilder::class)->estimateCouponItemDiscount(
                        (int) $storeId,
                        $validated['couponCode'] ?? null,
                        $cartItemsForQuote,
                        $user
                    ))
                    // The active draft's manual discount, as order placement applies it.
                    + app(\App\Services\Shipping\ShippingPackageBuilder::class)->activeDraftManualDiscount((int) $storeId, $user)
                );
            } catch (\RuntimeException $e) {
                return response()->json(['status' => false, 'message' => \App\Support\SafeErrorMessage::for($e)], 422);
            }
            $serviceType = $matchedRate['service_type'] ?? $serviceType;
            $methodType = $matchedRate['method_type'] ?? $methodType;
            // The server quote, never the submitted amount: total_charge in
            // the selected currency, chargeTotal in the charge currency.
            $quotedTotal = (float) $matchedRate['total_charge'];
            if ($displayCurrency && $chargeCurrency) {
                $matchedRate = $displayCurrencies->convertRate($matchedRate, $displayCurrency, $chargeCurrency);
            }
            $totalCharge = (float) $matchedRate['total_charge'];
            $currencyFields = [
                'currency'        => strtoupper((string) ($matchedRate['currency'] ?? $quoteCurrency)),
                'charge_total'    => $quotedTotal,
                'charge_currency' => strtoupper($chargeCurrency?->code ?? $quoteCurrency),
            ];

            /*
            |--------------------------------------------------------------------------
            | Find existing shipping rate for CURRENT context
            |--------------------------------------------------------------------------
            */

            $shippingRateQuery = CartShippingRate::query()
                ->where('store_id', $storeId);

            if ($user) {
                $shippingRateQuery->where('user_id', $user->id);
            } else {
                $shippingRateQuery
                    ->whereNull('user_id')
                    ->whereIn('session_id', $this->guestSessionValues($sessionId));
            }

            if ($quoteToken) {
                $shippingRateQuery->where('quote_token', $quoteToken);
            } else {
                $shippingRateQuery->where(function ($q) {
                    $q->whereNull('quote_token')
                        ->orWhere('quote_token', '');
                });
            }

            $shippingRate = $shippingRateQuery
                ->latest('id')
                ->first();

            /*
            |--------------------------------------------------------------------------
            | Save / Update shipping rate
            |--------------------------------------------------------------------------
            */

            $shippingData = [
                'store_id'     => $storeId,
                'user_id'      => $user?->id,
                'session_id'   => $sessionId,
                'quote_token'  => $quoteToken,
                'cart_ids'     => $cartIds,
                // A new rate replaces the previous one, method included.
                'shipping_method_id' => $shippingMethodId,
                'country'      => $validated['country'] ?? $validated['countryCode'],
                'state'        => $validated['state'] ?? null,
                'city'         => $validated['city'] ?? null,
                'zip'          => $validated['zip'] ?? null,
                'service_type' => $serviceType,
                'method_type'  => $methodType,
                'total_charge' => (float) ($totalCharge ?? 0),
            ];
            if ($this->cartShippingRateHasCurrency()) {
                $shippingData += $currencyFields;
            }
            // The quote's handling fee (included in total_charge, same
            // currency) and display setting, split as the rates list splits
            // them (ShippingRateService::responseRate).
            if ($this->cartShippingRateHasHandlingFee()) {
                $split = \App\Services\FedEx\ShippingRateService::responseRate($matchedRate);
                $shippingData += [
                    'handling_fee'                 => (float) ($split['handlingFee'] ?? 0),
                    'show_handling_fee_separately' => (bool) ($split['showHandlingFeeSeparately'] ?? false),
                ];
            }

            if ($shippingRate) {
                $shippingRate->update($shippingData);
            } else {
                $shippingRate = CartShippingRate::create($shippingData);
            }
            // Return the stored values (column precision), as the GET does.
            $shippingRate->refresh();

            if (!empty($quoteToken) && $user) {
                // The draft order is totalled in the store default currency
                // (product prices): pass the charge amount in that currency,
                // never the display amount.
                $this->syncDraftShippingToOrder(
                    $storeId,
                    $user,
                    $quoteToken,
                    $this->defaultCurrencyAmount((int) $storeId, $quotedTotal, $currencyFields['charge_currency'])
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Keep existing response structure
            |--------------------------------------------------------------------------
            */

            return response()->json([
                'status'  => true,
                'message' => 'Shipping rate saved successfully.',
                'data'    => $this->shippingRateData($shippingRate),
            ], 201);
        } catch (ValidationException $e) {

            return response()->json([
                'status'  => false,
                'message' => 'Validation failed',
                'errors'  => $e->errors(),
            ], 422);
        } catch (\Exception $e) {

            return response()->json([
                'status'  => false,
                'message' => 'Failed to save shipping rate',
                // Never return SQL to the shopper: a database error is
                // logged and replaced by a generic message.
                'error'   => \App\Support\SafeErrorMessage::for($e),
            ], 500);
        }
    }

    // ─── getShippingRate ─────────────────────────────────────────────────────────

    // public function getShippingRate(Request $request)
    // {
    //     try {
    //         $storeId = current_store_id();
    //         if (!$storeId) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Store not selected or token invalid.',
    //             ], 400);
    //         }

    //         [$user, $sessionId] = $this->resolveIdentity($request);

    //         $query = CartShippingRate::where('store_id', $storeId);

    //         if ($user) {
    //             $query->where('user_id', $user->id);
    //         } elseif ($sessionId) {
    //             $query->where('session_id', $sessionId);
    //         } else {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Authentication or Session ID required.',
    //             ], 422);
    //         }

    //         $cartIds = $request->input('cartIds', $request->query('cartIds', $request->input('cartId')));

    //         if (!is_array($cartIds)) {
    //             $cartIds = $cartIds !== null && $cartIds !== ''
    //                 ? array_filter(array_map('trim', explode(',', (string) $cartIds)))
    //                 : [];
    //         }

    //         $cartIds = array_values(array_unique(array_map('intval', $cartIds)));

    //         if (!empty($cartIds)) {
    //             $query->where(function ($q) use ($cartIds) {
    //                 foreach ($cartIds as $id) {
    //                     $q->orWhereJsonContains('cart_ids', $id)
    //                         ->orWhereJsonContains('cart_ids', (string) $id);
    //                 }
    //             });
    //         }

    //         $shippingRate = $query->latest('id')->first();

    //         if (!$shippingRate) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Shipping rate not found.',
    //             ], 404);
    //         }

    //         return response()->json([
    //             'status'  => true,
    //             'message' => 'Shipping rate fetched successfully.',
    //             'data'    => [
    //                 'id'      => $shippingRate->id,
    //                 'storeId' => $shippingRate->store_id,
    //                 'cartIds' => $shippingRate->cart_ids,
    //                 'country' => $shippingRate->country,
    //                 'state'   => $shippingRate->state,
    //                 'city'    => $shippingRate->city,
    //                 'zip'     => $shippingRate->zip,
    //                 'rate'    => [
    //                     'service_type' => $shippingRate->service_type,
    //                     'method_type'  => $shippingRate->method_type,
    //                     'total_charge' => $shippingRate->total_charge,
    //                 ],
    //             ],
    //         ], 200);
    //     } catch (\Exception $e) {
    //         return response()->json([
    //             'status'  => false,
    //             'message' => 'Failed to fetch shipping rate.',
    //             'error'   => $e->getMessage(),
    //         ], 500);
    //     }
    // }

    public function getShippingRate(Request $request)
    {
        try {
            $storeId = current_store_id();

            if (!$storeId) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Store not selected or token invalid.',
                ], 400);
            }

            [$user, $sessionId] = $this->resolveIdentity($request);

            if (!$user && !$sessionId) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Authentication or Session ID required.',
                ], 422);
            }

            /*
            |--------------------------------------------------------------------------
            | Get current draft / normal cart context
            |--------------------------------------------------------------------------
            */

            $quoteToken = $this->getCurrentQuoteToken(
                $request,
                $user,
                $storeId
            );

            /*
            |--------------------------------------------------------------------------
            | Find shipping rate belonging ONLY to current context
            |--------------------------------------------------------------------------
            */

            $query = CartShippingRate::query()
                ->where('store_id', $storeId);

            if ($user) {
                $query->where('user_id', $user->id);
            } else {
                $query
                    ->whereNull('user_id')
                    ->whereIn('session_id', $this->guestSessionValues($sessionId));
            }

            if ($quoteToken) {
                $query->where('quote_token', $quoteToken);
            } else {
                $query->where(function ($q) {
                    $q->whereNull('quote_token')
                        ->orWhere('quote_token', '');
                });
            }

            $shippingRate = $query
                ->latest('id')
                ->first();

            // No rate chosen yet: normal before checkout's shipping step.
            if (!$shippingRate) {
                return response()->json([
                    'status'  => true,
                    'message' => 'No shipping rate selected yet.',
                    'data'    => null,
                ], 200);
            }

            /*
            |--------------------------------------------------------------------------
            | Existing response structure preserved
            |--------------------------------------------------------------------------
            */

            return response()->json([
                'status'  => true,
                'message' => 'Shipping rate fetched successfully.',
                'data'    => $this->shippingRateData($shippingRate),
            ], 200);
        } catch (\Exception $e) {

            return response()->json([
                'status'  => false,
                'message' => 'Failed to fetch shipping rate.',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Saved shipping rate in the existing response shape, plus method_id:
     * the shipping_methods.id the rate was chosen from, which order-calculate
     * expects as its method_id (not this record's id). Returned both at the
     * top level and inside rate, like the rates list. Null for rates saved
     * before the method was recorded.
     */
    private function shippingRateData(CartShippingRate $shippingRate): array
    {
        $methodId = $shippingRate->shipping_method_id;

        $rate = [
            'method_id'    => $methodId,
            'service_type' => $shippingRate->service_type,
            'method_type'  => $shippingRate->method_type,
            'total_charge' => $shippingRate->total_charge,
        ];
        // Currency of total_charge and the charged amount, as in the rates
        // list. Absent for rates saved before the currency was recorded.
        if ($shippingRate->currency) {
            $rate['currency'] = $shippingRate->currency;
            $rate['chargeTotal'] = $shippingRate->charge_total;
            $rate['chargeCurrency'] = $shippingRate->charge_currency;
        }
        // camelCase aliases (CLAUDE.md); the snake_case keys above are kept
        // for existing clients.
        $rate += [
            'methodId'    => $methodId,
            'serviceType' => $shippingRate->service_type,
            'methodType'  => $shippingRate->method_type,
            'totalCharge' => $shippingRate->total_charge,
        ];
        // total_charge split into the shipping charge and the zone handling
        // fee saved with the rate, as the rates list returns them
        // (shippingCharge + handlingFee = total_charge).
        $rate += $this->shippingRateSplit($shippingRate);

        // This record only restores the shopper's selection in the UI.
        // order-calculate and place-order never read it: they re-quote the
        // methodId / serviceType / destination sent in their own request.
        return [
            'id'        => $shippingRate->id,
            'storeId'   => $shippingRate->store_id,
            'cartIds'   => $shippingRate->cart_ids,
            'method_id' => $methodId,
            'country'   => $shippingRate->country,
            'state'     => $shippingRate->state,
            'city'      => $shippingRate->city,
            'zip'       => $shippingRate->zip,
            'rate'      => $rate,
            'methodId'  => $methodId,
        ];
    }

    /**
     * shippingCharge / handlingFee / showHandlingFeeSeparately of a saved
     * rate, at the decimal places the store configured for the rate's
     * currency: the charge is the shown total minus the shown fee, so the
     * parts add up to the shown total. A rate saved without a fee (before it
     * was recorded, or none applies): fee 0, charge = total, not separate.
     */
    private function shippingRateSplit(CartShippingRate $shippingRate): array
    {
        $currency = (string) ($shippingRate->currency ?: (app(\App\Services\Shipping\ShippingDisplayCurrency::class)->defaultCurrency((int) $shippingRate->store_id)?->code ?? ''));
        $decimals = app(\App\Support\OrderMoney::class)->decimals($shippingRate->store_id, $currency);
        $total = round(max(0.0, (float) $shippingRate->total_charge), $decimals);
        $fee = round(min(max(0.0, (float) ($shippingRate->handling_fee ?? 0)), (float) $shippingRate->total_charge), $decimals);

        return [
            'shippingCharge'            => round($total - $fee, $decimals),
            'handlingFee'               => $fee,
            'showHandlingFeeSeparately' => $fee > 0 && (bool) $shippingRate->show_handling_fee_separately,
        ];
    }

    /** Whether this tenant's cart_shipping_rates has the handling fee columns (migration applied). */
    private function cartShippingRateHasHandlingFee(): bool
    {
        return \Illuminate\Support\Facades\Schema::connection('tenant')
            ->hasColumns('cart_shipping_rates', ['handling_fee', 'show_handling_fee_separately']);
    }

    /** Whether this tenant's cart_shipping_rates has the currency columns (migration applied). */
    private function cartShippingRateHasCurrency(): bool
    {
        return \Illuminate\Support\Facades\Schema::connection('tenant')
            ->hasColumns('cart_shipping_rates', ['currency', 'charge_total', 'charge_currency']);
    }

    /**
     * An amount in the store default currency: unchanged when it already is,
     * else converted with the store's saved exchange rates. Unchanged when
     * either currency is not set up for the store.
     */
    private function defaultCurrencyAmount(int $storeId, float $amount, ?string $currencyCode): float
    {
        $default = app(\App\Services\Shipping\ShippingDisplayCurrency::class)->defaultCurrency($storeId);
        if (!$default || !$currencyCode || strtoupper((string) $default->code) === strtoupper($currencyCode)) {
            return $amount;
        }

        $source = \App\Models\Currency::where('store_id', $storeId)->where('code', strtoupper($currencyCode))->first();

        return $source
            ? (float) app(\App\Services\CurrencyConverter::class)->between($amount, $source, $default)
            : $amount;
    }


    // public function removeProduct(Request $request)
    // {
    //     try {
    //         $storeId = current_store_id();

    //         if (!$storeId) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Store not selected or token invalid.',
    //             ], 400);
    //         }

    //         [$user, $sessionId] = $this->resolveIdentity($request);

    //         if (!$user && !$sessionId) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'X-Session-ID header required for guest users.',
    //             ], 422);
    //         }

    //         $validator = Validator::make($request->all(), [
    //             'product_id'   => 'nullable|integer|exists:products,id',
    //             'product_ids'  => 'nullable|array|min:1',
    //             'product_ids.*' => 'integer|exists:products,id',
    //         ]);

    //         if ($validator->fails()) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => $validator->errors()->first(),
    //             ], 422);
    //         }

    //         // Collect product IDs
    //         $productIds = [];

    //         if ($request->filled('product_id')) {
    //             $productIds[] = $request->product_id;
    //         }

    //         if ($request->filled('product_ids')) {
    //             $productIds = array_merge($productIds, $request->product_ids);
    //         }

    //         $productIds = array_unique($productIds);

    //         if (empty($productIds)) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Please provide product_id or product_ids.',
    //             ], 422);
    //         }

    //         // $deletedCount = $this->cartQuery($user, $sessionId, $storeId)
    //         //     ->whereIn('product_id', $productIds)
    //         //     ->delete();

    //         $quoteToken = $this->getCurrentQuoteToken(
    //             $request,
    //             $user,
    //             $storeId
    //         );

    //         $deletedCount = $this->applyCurrentCartContext(
    //             $this->cartQuery(
    //                 $user,
    //                 $sessionId,
    //                 $storeId
    //             ),
    //             $quoteToken
    //         )
    //             ->whereIn('product_id', $productIds)
    //             ->delete();

    //         if ($deletedCount == 0) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'No matching cart items found.',
    //             ], 404);
    //         }

    //         return response()->json([
    //             'status'        => true,
    //             'message'       => 'Cart items deleted successfully.',
    //             'deleted_count' => $deletedCount,
    //         ], 200);
    //     } catch (Exception $e) {
    //         return response()->json([
    //             'status'  => false,
    //             'message' => 'Something went wrong while deleting cart items.',
    //             'error'   => $e->getMessage(),
    //         ], 500);
    //     }
    // }

    public function removeProduct(Request $request)
    {
        try {
            $storeId = current_store_id();

            if (!$storeId) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Store not selected or token invalid.',
                ], 400);
            }

            [$user, $sessionId] = $this->resolveIdentity($request);

            if (!$user && !$sessionId) {
                return response()->json([
                    'status'  => false,
                    'message' => 'X-Session-ID header required for guest users.',
                ], 422);
            }

            $validator = Validator::make($request->all(), [
                'product_id'    => 'nullable|integer|exists:products,id',
                'product_ids'   => 'nullable|array|min:1',
                'product_ids.*' => 'integer|exists:products,id',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'status'  => false,
                    'message' => $validator->errors()->first(),
                ], 422);
            }

            /*
            |--------------------------------------------------------------------------
            | Collect product IDs
            |--------------------------------------------------------------------------
            */
            $productIds = [];

            if ($request->filled('product_id')) {
                $productIds[] = (int) $request->product_id;
            }

            if ($request->filled('product_ids')) {
                $productIds = array_merge(
                    $productIds,
                    array_map('intval', $request->product_ids)
                );
            }

            $productIds = array_unique($productIds);

            if (empty($productIds)) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Please provide product_id or product_ids.',
                ], 422);
            }

            /*
            |--------------------------------------------------------------------------
            | Resolve current cart context
            |--------------------------------------------------------------------------
            */
            $quoteToken = $this->getCurrentQuoteToken(
                $request,
                $user,
                $storeId
            );

            /*
            |--------------------------------------------------------------------------
            | Delete current-context cart items only
            |--------------------------------------------------------------------------
            |
            | For a draft:
            |   - only the currently opened draft is affected
            |
            | For a normal cart:
            |   - only the normal cart is affected
            |
            | Other drafts remain untouched.
            |
            */
            $deletedCount = DB::transaction(function () use (
                $user,
                $sessionId,
                $storeId,
                $quoteToken,
                $productIds
            ) {
                $deletedCount = $this->applyCurrentCartContext(
                    $this->cartQuery(
                        $user,
                        $sessionId,
                        $storeId
                    ),
                    $quoteToken
                )
                    ->whereIn('product_id', $productIds)
                    ->delete();

                /*
                |--------------------------------------------------------------------------
                | If the current draft has no remaining products,
                | deactivate the draft context.
                |--------------------------------------------------------------------------
                */
                if (
                    $deletedCount > 0 &&
                    $quoteToken &&
                    $user
                ) {
                    $remainingDraftItems = Cart::query()
                        ->where('store_id', $storeId)
                        ->where('user_id', $user->id)
                        ->where('quote_token', $quoteToken)
                        ->where('isdraftcart', 1)
                        ->exists();

                    if (!$remainingDraftItems) {
                        /*
                        | The draft is now empty, so switch the user
                        | back to their normal cart context.
                        */
                        // $this->cartContext->setNormalCart(
                        //     $storeId,
                        //     $user->id
                        // );

                        $sessionId = $user
                            ? null
                            : GuestSession::fromRequest($request);

                        $this->cartContext->setNormalCart(
                            $storeId,
                            $user,
                            $sessionId
                        );
                    }
                }

                return $deletedCount;
            });

            /*
            |--------------------------------------------------------------------------
            | No matching products found
            |--------------------------------------------------------------------------
            */
            if ($deletedCount == 0) {
                return response()->json([
                    'status'  => false,
                    'message' => 'No matching cart items found.',
                ], 404);
            }

            // Last items removed: the cart's saved checkout form is removed too.
            $this->clearCheckoutFormIfCartEmpty($storeId, $user, $sessionId, $quoteToken);

            /*
            |--------------------------------------------------------------------------
            | Response structure remains unchanged
            |--------------------------------------------------------------------------
            */
            return response()->json([
                'status'        => true,
                'message'       => 'Cart items deleted successfully.',
                'deletedCount'  => $deletedCount,
            ], 200);
        } catch (Exception $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Something went wrong while deleting cart items.',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    // public function removeShippingRate(Request $request)
    // {
    //     try {
    //         $storeId = current_store_id();

    //         if (!$storeId) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Store not selected or token invalid.',
    //             ], 400);
    //         }

    //         [$user, $sessionId] = $this->resolveIdentity($request);

    //         if (!$user && !$sessionId) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'X-Session-ID header required for guest users.',
    //             ], 422);
    //         }

    //         $query = CartShippingRate::where('store_id', $storeId);

    //         if ($user) {
    //             $query->where('user_id', $user->id);
    //         } else {
    //             $query->where('session_id', $sessionId);
    //         }

    //         $deletedCount = $query->delete();

    //         if ($deletedCount == 0) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'No shipping rate record found.',
    //             ], 404);
    //         }

    //         return response()->json([
    //             'status'        => true,
    //             'message'       => 'Shipping rate record deleted successfully.',
    //             'deleted_count' => $deletedCount,
    //         ], 200);
    //     } catch (Exception $e) {
    //         return response()->json([
    //             'status'  => false,
    //             'message' => 'Something went wrong while deleting shipping rate.',
    //             'error'   => $e->getMessage(),
    //         ], 500);
    //     }
    // }

    public function removeShippingRate(Request $request)
    {
        try {
            $storeId = current_store_id();

            if (!$storeId) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Store not selected or token invalid.',
                ], 400);
            }

            [$user, $sessionId] = $this->resolveIdentity($request);

            if (!$user && !$sessionId) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Authentication or Session ID required.',
                ], 422);
            }

            /*
            |--------------------------------------------------------------------------
            | Current cart context
            |--------------------------------------------------------------------------
            */

            $quoteToken = $this->getCurrentQuoteToken(
                $request,
                $user,
                $storeId
            );

            /*
            |--------------------------------------------------------------------------
            | Delete ONLY current context shipping rate
            |--------------------------------------------------------------------------
            */

            $query = CartShippingRate::query()
                ->where('store_id', $storeId);

            if ($user) {
                $query->where('user_id', $user->id);
            } else {
                $query
                    ->whereNull('user_id')
                    ->whereIn('session_id', $this->guestSessionValues($sessionId));
            }

            if ($quoteToken) {
                $query->where('quote_token', $quoteToken);
            } else {
                $query->where(function ($q) {
                    $q->whereNull('quote_token')
                        ->orWhere('quote_token', '');
                });
            }

            $query->delete();

            return response()->json([
                'status'  => true,
                'message' => 'Shipping rate removed successfully.',
            ], 200);
        } catch (\Exception $e) {

            return response()->json([
                'status'  => false,
                'message' => 'Failed to remove shipping rate.',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }
}
