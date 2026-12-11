<?php

namespace App\Http\Middleware;

use App\Services\StoreMiscellaneousSettings;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Settings > Miscellaneous > "Allow Purchasing?". When the store turned it
 * off, storefront requests that add to the cart or buy (add to cart, update
 * quantity, place order, Stripe checkout) are refused. Products are never
 * changed: the setting is read on each request. Viewing products and the
 * cart, removing items and the dashboard (staff orders) keep working.
 *
 * Fails open: if the setting cannot be read, the request continues.
 */
class EnsureStorePurchasingAllowed
{
    public function handle(Request $request, Closure $next): Response
    {
        $storeId = current_store_id();

        if ($storeId && !app(StoreMiscellaneousSettings::class)->allowsPurchasing($storeId)) {
            return response()->json([
                'status'             => false,
                'message'            => 'Purchasing is currently disabled for this store.',
                'purchasingDisabled' => true,
            ], 403);
        }

        return $next($request);
    }
}
