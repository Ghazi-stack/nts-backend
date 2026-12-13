<?php

namespace App\Http\Controllers\api\Web;

use App\Http\Controllers\Controller;
use App\Models\AbandonedCartEmailLog;
use App\Services\AbandonedCart\AbandonedCartEmailScheduler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The "Complete Your Order" link of an abandoned cart saver email:
 * {storefront}/cart/recover?token=...&couponCode=...
 *
 * The storefront page calls GET /api/web/abandoned-cart/recover?token=...
 * and then:
 * - guest cart: uses the returned sessionId as its X-Session-ID, so the
 *   guest's cart is shown again (on any device or browser);
 * - customer cart: the cart is saved on the account. When requiresLogin is
 *   true the shopper signs in (email is returned to prefill the form) and
 *   their cart is there;
 * - couponCode: applies it with the existing coupon apply endpoint.
 *
 * The click is recorded; with "Stop sending when the shopper clicks the
 * Complete Order link" (Settings > Miscellaneous) on, no further email of
 * this abandonment is sent.
 */
class AbandonedCartRecoveryController extends Controller
{
    /** Links work for 30 days after the email was sent. */
    public const LINK_DAYS = 30;

    public function __construct(private AbandonedCartEmailScheduler $scheduler) {}

    public function recover(Request $request): JsonResponse
    {
        $storeId = (int) current_store_id();
        $token = trim((string) $request->query('token', ''));

        if ($storeId < 1) {
            return response()->json(['status' => false, 'message' => 'Store not selected or token invalid.'], 400);
        }

        $log = strlen($token) >= 32 && strlen($token) <= 128
            ? AbandonedCartEmailLog::where('store_id', $storeId)
                ->where('token_hash', hash('sha256', $token))
                ->where('status', AbandonedCartEmailLog::STATUS_SENT)
                ->first()
            : null;

        if (!$log || !$log->sent_at || $log->sent_at->lt(now()->subDays(self::LINK_DAYS))) {
            return response()->json(['status' => false, 'message' => 'This link is invalid or has expired.'], 404);
        }

        if ($log->clicked_at === null) {
            $log->update(['clicked_at' => now()]);
        }

        $carts = $this->scheduler->cartRows($storeId, $log->user_id, $log->session_id);
        $isGuest = $log->user_id === null;
        $user = auth('sanctum')->user();
        $signedIn = !$isGuest && $user && (int) $user->id === (int) $log->user_id;

        return response()->json([
            'status'  => true,
            'message' => $carts->isEmpty() ? 'This cart is no longer available.' : 'Cart found.',
            'data'    => [
                'shopperType'   => $isGuest ? 'guest' : 'customer',
                'sessionId'     => $isGuest ? $log->session_id : null,
                'requiresLogin' => !$isGuest && !$signedIn,
                'email'         => $log->email,
                'couponCode'    => $log->coupon_code,
                'cartAvailable' => $carts->isNotEmpty(),
                'items'         => $carts->map(fn ($cart) => [
                    'cartId'    => $cart->id,
                    'productId' => $cart->product_id,
                    'name'      => (string) ($cart->product?->name ?? 'Product'),
                    'sku'       => (string) ($cart->product?->sku ?? ''),
                    'quantity'  => (int) $cart->quantity,
                ])->values()->all(),
            ],
        ]);
    }
}
