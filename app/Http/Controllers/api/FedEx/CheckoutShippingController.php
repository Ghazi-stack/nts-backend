<?php

namespace App\Http\Controllers\API\FedEx;

use App\Http\Controllers\Controller;
use App\Services\FedEx\ShippingRateService;
use App\Services\Shipping\ShippingAddressRules;
use App\Services\Shipping\ShippingPackageBuilder;
use App\Support\ApiCase;
use App\Support\GuestSession;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use App\Models\Cart;
use Illuminate\Support\Facades\Log;

/**
 * Checkout shipping rates.
 *
 * Response contract (frontend-integrated, unchanged): snake_case keys,
 * data.rates = the ShippingRateService result (success, zone, origin,
 * rates[] with method_id, total_charge, ...), data.package = total_weight,
 * weight_unit, item_count. Validation errors are keyed in snake_case.
 *
 * Requests may use snake_case (destination.country_code, package.total_weight)
 * or camelCase (destination.countryCode, package.totalWeight); camelCase keys
 * are mapped to the snake_case ones before validation.
 */
class CheckoutShippingController extends Controller
{
    /** camelCase destination field => ShippingRateService destination key. */
    private const DESTINATION_FIELDS = [
        'countryCode' => 'country_code',
        'state'       => 'state',
        'city'        => 'city',
        'postalCode'  => 'postal_code',
    ];

    /** camelCase package field => ShippingRateService package key. */
    private const PACKAGE_FIELDS = [
        'totalWeight'  => 'total_weight',
        'weightUnit'   => 'weight_unit',
        'orderTotal'   => 'order_total',
        'itemCount'    => 'item_count',
        'packageValue' => 'package_value',
    ];

    protected ShippingRateService $shippingRateService;

    public function __construct(ShippingRateService $shippingRateService)
    {
        $this->shippingRateService = $shippingRateService;
    }

    /**
     * POST + GET /checkout/get-shipping-rates
     *
     * Customer checkout pe address enter kare → ye call hogi
     * Response mein saare shipping options aayenge with prices
     */
    // public function getRates(Request $request): JsonResponse
    // {
    //     $storeId = current_store_id();
    //     if (!$storeId) {
    //         return response()->json([
    //             'status' => false,
    //             'message' => 'Store not selected or token invalid.'
    //         ], 400);
    //     }

    //     $validated = $request->validate([
    //         'destination' => 'required|array',
    //         'destination.country_code' => 'required|string|max:5',
    //         'destination.state' => 'sometimes|string|max:5',
    //         'destination.city' => 'nullable|string|max:255',
    //         'destination.postal_code' => 'required|string|max:20',
    //         'package' => 'required|array',
    //         'package.total_weight' => 'required|numeric|min:0.01',
    //         'package.weight_unit' => 'sometimes|string|in:LB,KG',
    //         // 'package.package_length'=>'sometimes|numeric|min:0',
    //         // 'package.package_width'=>'sometimes|numeric|min:0',
    //         // 'package.package_height'=>'sometimes|numeric|min:0',
    //         // 'package.dimension_unit'=>'sometimes|string|in:IN,CM',
    //         'package.order_total' => 'sometimes|numeric|min:0',
    //         'package.item_count' => 'sometimes|integer|min:1',
    //         'package.package_value' => 'sometimes|numeric|min:0',
    //     ]);

    //     return response()->json($this->shippingRateService->getCheckoutShippingRates($validated['destination'], $validated['package'], $storeId));
    // }

    // public function getRates(Request $request)
    // {
    //     try {
    //         $storeId = current_store_id();

    //         if (!$storeId) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Store not selected or token invalid.',
    //             ], 400);
    //         }

    //         /*
    //         |--------------------------------------------------------------------------
    //         | Resolve current shopper
    //         |--------------------------------------------------------------------------
    //         | Authenticated user has priority.
    //         | Guest users use X-Session-ID.
    //         */
    //         $user = auth('sanctum')->user();
    //         $sessionId = $user ? null : $request->header('X-Session-ID');

    //         if (!$user && !$sessionId) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'X-Session-ID header required for guest users.',
    //             ], 422);
    //         }

    //         /*
    //         |--------------------------------------------------------------------------
    //         | Validate destination only
    //         |--------------------------------------------------------------------------
    //         | Frontend no longer sends package weight.
    //         */
    //         $validated = $request->validate([
    //             'destination' => 'required|array',

    //             'destination.country_code' => 'required|string|size:2',
    //             'destination.state'        => 'nullable|string|max:255',
    //             'destination.city'         => 'nullable|string|max:255',
    //             'destination.postal_code'  => 'required|string|max:50',
    //         ]);

    //         /*
    //         |--------------------------------------------------------------------------
    //         | Get current cart
    //         |--------------------------------------------------------------------------
    //         */
    //         $cartQuery = Cart::query()
    //             ->where('store_id', $storeId)
    //             ->with('product')
    //             ->when(
    //                 $user,
    //                 fn ($query) => $query->where('user_id', $user->id)
    //             )
    //             ->when(
    //                 !$user,
    //                 fn ($query) => $query
    //                     ->where('session_id', $sessionId)
    //                     ->whereNull('user_id')
    //             );

    //         $cartItems = $cartQuery->get();

    //         if ($cartItems->isEmpty()) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Cart is empty.',
    //                 'data'    => [
    //                     'rates' => [],
    //                 ],
    //             ], 422);
    //         }

    //         /*
    //         |--------------------------------------------------------------------------
    //         | Calculate total shipment weight
    //         |--------------------------------------------------------------------------
    //         |
    //         | Product weight is the authoritative weight.
    //         |
    //         | Example:
    //         |
    //         | Product weight = 4 LB
    //         | Quantity       = 2
    //         |
    //         | Total weight   = 8 LB
    //         |
    //         */
    //         $totalWeight = 0;

    //         foreach ($cartItems as $cartItem) {

    //             if (!$cartItem->product) {
    //                 continue;
    //             }

    //             $productWeight = (float) ($cartItem->product->weight ?? 0);
    //             $quantity      = (int) ($cartItem->quantity ?? 0);

    //             if ($productWeight > 0 && $quantity > 0) {
    //                 $totalWeight += $productWeight * $quantity;
    //             }
    //         }

    //         /*
    //         |--------------------------------------------------------------------------
    //         | Validate calculated weight
    //         |--------------------------------------------------------------------------
    //         */
    //         if ($totalWeight <= 0) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Unable to calculate shipping weight for the cart.',
    //                 'data'    => [
    //                     'rates' => [],
    //                 ],
    //             ], 422);
    //         }

    //         /*
    //         |--------------------------------------------------------------------------
    //         | Calculate cart total
    //         |--------------------------------------------------------------------------
    //         */
    //         $orderTotal = 0;

    //         foreach ($cartItems as $cartItem) {

    //             if (!$cartItem->product) {
    //                 continue;
    //             }

    //             $product = $cartItem->product;
    //             $quantity = (int) ($cartItem->quantity ?? 0);

    //             /*
    //             * Use sale price when available, otherwise normal price.
    //             */
    //             $unitPrice = (float) (
    //                 $product->sale_price
    //                 ?? $product->price
    //                 ?? 0
    //             );

    //             $orderTotal += $unitPrice * $quantity;
    //         }

    //         /*
    //         |--------------------------------------------------------------------------
    //         | Build server-side package
    //         |--------------------------------------------------------------------------
    //         */
    //         $packageInfo = [
    //             'total_weight'  => round($totalWeight, 2),
    //             'weight_unit'   => 'LB',
    //             'order_total'   => round($orderTotal, 2),
    //             'item_count'    => (int) $cartItems->sum('quantity'),
    //             'package_value' => round($orderTotal, 2),
    //         ];

    //         /*
    //         |--------------------------------------------------------------------------
    //         | Get shipping rates
    //         |--------------------------------------------------------------------------
    //         */
    //         $rates = $this->shippingRateService->getCheckoutShippingRates(
    //             $validated['destination'],
    //             $packageInfo,
    //             $storeId
    //         );

    //         return response()->json([
    //             'status' => true,
    //             'message' => 'Shipping rates retrieved successfully.',
    //             'data' => [
    //                 'rates' => $rates,
    //                 'package' => [
    //                     'total_weight' => $packageInfo['total_weight'],
    //                     'weight_unit'  => $packageInfo['weight_unit'],
    //                     'item_count'   => $packageInfo['item_count'],
    //                 ],
    //             ],
    //         ], 200);

    //     } catch (\Illuminate\Validation\ValidationException $e) {

    //         return response()->json([
    //             'status'  => false,
    //             'message' => 'Validation failed.',
    //             'errors'  => $e->errors(),
    //         ], 422);

    //     } catch (\Throwable $e) {

    //         \Illuminate\Support\Facades\Log::error(
    //             'Checkout shipping rates failed',
    //             [
    //                 'store_id' => $storeId ?? null,
    //                 'error'    => $e->getMessage(),
    //                 'file'     => $e->getFile(),
    //                 'line'     => $e->getLine(),
    //             ]
    //         );

    //         return response()->json([
    //             'status'  => false,
    //             'message' => 'Failed to retrieve shipping rates.',
    //             'error'   => $e->getMessage(),
    //         ], 500);
    //     }
    // }

    // public function getRates(Request $request)
    // {
    //     try {
    //         /*
    //         |--------------------------------------------------------------------------
    //         | Store
    //         |--------------------------------------------------------------------------
    //         */
    //         $storeId = current_store_id();

    //         if (!$storeId) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Store not selected or token invalid.',
    //             ], 400);
    //         }

    //         /*
    //         |--------------------------------------------------------------------------
    //         | Resolve current shopper
    //         |--------------------------------------------------------------------------
    //         |
    //         | Logged-in customer:
    //         |     use Sanctum user_id
    //         |
    //         | Guest:
    //         |     use X-Session-ID
    //         |
    //         */
    //         $user = auth('sanctum')->user();

    //         $sessionId = $user
    //             ? null
    //             : $request->header('X-Session-ID');

    //         Log::info('Shipping rate request started', [
    //             'store_id'    => $storeId,
    //             'user_id'     => $user?->id,
    //             'session_id'  => $sessionId,
    //             'has_user'    => (bool) $user,
    //             'has_session' => !empty($sessionId),
    //             'request_data' => $request->except([
    //                 'password',
    //                 'token',
    //             ]),
    //         ]);

    //         if (!$user && !$sessionId) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'X-Session-ID header required for guest users.',
    //             ], 422);
    //         }

    //         /*
    //         |--------------------------------------------------------------------------
    //         | Validate destination
    //         |--------------------------------------------------------------------------
    //         |
    //         | IMPORTANT:
    //         | Frontend does NOT need to send weight anymore.
    //         |
    //         */
    //         $validated = $request->validate([
    //             'destination' => 'required|array',
    //             'destination.country_code' => 'required|string|size:2',
    //             'destination.state'        => 'nullable|string|max:255',
    //             'destination.city'         => 'nullable|string|max:255',
    //             'destination.postal_code'  => 'required|string|max:50',

    //             'package' => 'nullable|array',
    //             'package.total_weight'  => 'nullable|numeric|min:0.01',
    //             'package.weight_unit'   => 'nullable|string|max:10',
    //             'package.order_total'   => 'nullable|numeric|min:0',
    //             'package.item_count'    => 'nullable|integer|min:1',
    //             'package.package_value' => 'nullable|numeric|min:0',
    //         ]);

    //         $destination = $validated['destination'];

    //         $packageFromRequest = $validated['package'] ?? null;

    //         $hasPackageFromRequest = is_array($packageFromRequest)
    //             && !empty($packageFromRequest['total_weight'])
    //             && !empty($packageFromRequest['item_count']);

    //         // Log::info('Shipping destination validated', [
    //         //     'store_id'    => $storeId,
    //         //     'destination' => $destination,
    //         // ]);

    //         /*
    //         |--------------------------------------------------------------------------
    //         | Load current cart
    //         |--------------------------------------------------------------------------
    //         */
    //         $cartQuery = Cart::query()
    //             ->where('store_id', $storeId)
    //             ->with('product');

    //         if ($user) {
    //             $cartQuery->where('user_id', $user->id);
    //         } else {
    //             $cartQuery
    //                 ->where('session_id', $sessionId)
    //                 ->whereNull('user_id');
    //         }

    //         $cartItems = $cartQuery->get();

    //         /*
    //         |--------------------------------------------------------------------------
    //         | Log cart information
    //         |--------------------------------------------------------------------------
    //         */
    //         Log::info('Shipping cart loaded', [
    //             'store_id'       => $storeId,
    //             'user_id'        => $user?->id,
    //             'session_id'     => $sessionId,
    //             'cart_item_count' => $cartItems->count(),
    //             'cart_items'     => $cartItems->map(function ($cartItem) {
    //                 return [
    //                     'cart_id'           => $cartItem->id,
    //                     'product_id'        => $cartItem->product_id,
    //                     'quantity'          => $cartItem->quantity,
    //                     'product_exists'    => (bool) $cartItem->product,
    //                     'product_weight'    => $cartItem->product
    //                         ? $cartItem->product->getAttribute('weight')
    //                         : null,
    //                     'product_dimensions' => $cartItem->product
    //                         ? $cartItem->product->dimensions
    //                         : null,
    //                 ];
    //             })->values()->toArray(),
    //         ]);

    //         if ($cartItems->isEmpty()) {
    //             Log::warning('Shipping calculation failed: cart is empty', [
    //                 'store_id'   => $storeId,
    //                 'user_id'    => $user?->id,
    //                 'session_id' => $sessionId,
    //             ]);

    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Cart is empty.',
    //                 'data'    => [
    //                     'rates' => [],
    //                 ],
    //             ], 422);
    //         }

    //         /*
    //         |--------------------------------------------------------------------------
    //         | Calculate shipment weight
    //         |--------------------------------------------------------------------------
    //         |
    //         | Primary source:
    //         |     products.weight
    //         |
    //         | Fallback:
    //         |     dimensions.weight
    //         |
    //         | Example:
    //         |
    //         | Product weight = 4 LB
    //         | Quantity       = 2
    //         | Total          = 8 LB
    //         |
    //         */
    //         $totalWeight = 0;
    //         $itemCount = 0;

    //         foreach ($cartItems as $cartItem) {

    //             $product = $cartItem->product;

    //             if (!$product) {
    //                 Log::warning('Shipping cart item has no product', [
    //                     'cart_id'    => $cartItem->id,
    //                     'product_id' => $cartItem->product_id,
    //                 ]);

    //                 continue;
    //             }

    //             $quantity = (int) $cartItem->quantity;

    //             if ($quantity <= 0) {
    //                 Log::warning('Shipping cart item has invalid quantity', [
    //                     'cart_id'  => $cartItem->id,
    //                     'quantity' => $cartItem->quantity,
    //                 ]);

    //                 continue;
    //             }

    //             /*
    //             |--------------------------------------------------------------------------
    //             | Primary weight source: products.weight
    //             |--------------------------------------------------------------------------
    //             */
    //             $productWeight = (float) (
    //                 $product->getAttribute('weight') ?? 0
    //             );

    //             /*
    //             |--------------------------------------------------------------------------
    //             | Fallback: dimensions.weight
    //             |--------------------------------------------------------------------------
    //             |
    //             | Your current dimensions JSON looks like:
    //             |
    //             | {
    //             |     "weight": 4,
    //             |     "width": 0,
    //             |     "height": 0,
    //             |     "depth": 0
    //             | }
    //             |
    //             */
    //             $dimensions = $product->dimensions;

    //             if (is_string($dimensions)) {
    //                 $decodedDimensions = json_decode($dimensions, true);

    //                 if (json_last_error() === JSON_ERROR_NONE) {
    //                     $dimensions = $decodedDimensions;
    //                 } else {
    //                     $dimensions = [];
    //                 }
    //             }

    //             if (!is_array($dimensions)) {
    //                 $dimensions = [];
    //             }

    //             $dimensionWeight = (float) (
    //                 $dimensions['weight'] ?? 0
    //             );

    //             /*
    //             |--------------------------------------------------------------------------
    //             | If products.weight is empty, use dimensions.weight
    //             |--------------------------------------------------------------------------
    //             */
    //             $weightUsed = $productWeight;

    //             if ($weightUsed <= 0 && $dimensionWeight > 0) {
    //                 $weightUsed = $dimensionWeight;
    //             }

    //             /*
    //             |--------------------------------------------------------------------------
    //             | Add item weight × quantity
    //             |--------------------------------------------------------------------------
    //             */
    //             $itemTotalWeight = $weightUsed * $quantity;

    //             $totalWeight += $itemTotalWeight;
    //             $itemCount += $quantity;

    //             /*
    //             |--------------------------------------------------------------------------
    //             | Detailed per-item log
    //             |--------------------------------------------------------------------------
    //             */
    //             Log::info('Shipping item weight calculated', [
    //                 'cart_id'            => $cartItem->id,
    //                 'product_id'         => $cartItem->product_id,
    //                 'quantity'           => $quantity,
    //                 'products_weight'    => $productWeight,
    //                 'dimensions_weight'  => $dimensionWeight,
    //                 'weight_used'        => $weightUsed,
    //                 'item_total_weight'  => $itemTotalWeight,
    //                 'running_total_weight' => $totalWeight,
    //             ]);
    //         }

    //         /*
    //         |--------------------------------------------------------------------------
    //         | Final weight validation
    //         |--------------------------------------------------------------------------
    //         */
    //         if ($itemCount <= 0) {
    //             Log::warning('Shipping calculation failed: no valid cart items', [
    //                 'store_id' => $storeId,
    //             ]);

    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Cart does not contain any valid items.',
    //                 'data'    => [
    //                     'rates' => [],
    //                 ],
    //             ], 422);
    //         }

    //         if ($totalWeight <= 0) {

    //             Log::error('Shipping calculation failed: total weight is zero', [
    //                 'store_id'      => $storeId,
    //                 'user_id'       => $user?->id,
    //                 'session_id'    => $sessionId,
    //                 'item_count'    => $itemCount,
    //                 'total_weight'  => $totalWeight,
    //             ]);

    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Unable to calculate shipping weight for the cart.',
    //                 'data'    => [
    //                     'rates' => [],
    //                 ],
    //             ], 422);
    //         }

    //         /*
    //         |--------------------------------------------------------------------------
    //         | Calculate order total
    //         |--------------------------------------------------------------------------
    //         */
    //         $orderTotal = 0;

    //         foreach ($cartItems as $cartItem) {

    //             $product = $cartItem->product;

    //             if (!$product) {
    //                 continue;
    //             }

    //             $quantity = (int) $cartItem->quantity;

    //             if ($quantity <= 0) {
    //                 continue;
    //             }

    //             /*
    //             | Use sale price when available, otherwise normal price.
    //             */
    //             $salePrice = $product->getAttribute('sale_price');
    //             $normalPrice = $product->getAttribute('price');

    //             $unitPrice = $salePrice !== null
    //                 ? (float) $salePrice
    //                 : (float) ($normalPrice ?? 0);

    //             $orderTotal += $unitPrice * $quantity;
    //         }

    //         /*
    //         |--------------------------------------------------------------------------
    //         | Build server-side package
    //         |--------------------------------------------------------------------------
    //         */
    //         $packageInfo = [
    //             'total_weight'  => round($totalWeight, 2),
    //             'weight_unit'   => 'LB',
    //             'order_total'   => round($orderTotal, 2),
    //             'item_count'    => $itemCount,
    //             'package_value' => round($orderTotal, 2),
    //         ];

    //         /*
    //         |--------------------------------------------------------------------------
    //         | Log final package
    //         |--------------------------------------------------------------------------
    //         */
    //         Log::info('Shipping package calculated successfully', [
    //             'store_id'      => $storeId,
    //             'user_id'       => $user?->id,
    //             'session_id'    => $sessionId,
    //             'total_weight'  => $packageInfo['total_weight'],
    //             'weight_unit'   => $packageInfo['weight_unit'],
    //             'item_count'    => $packageInfo['item_count'],
    //             'order_total'   => $packageInfo['order_total'],
    //             'package_value' => $packageInfo['package_value'],
    //             'destination'   => $destination,
    //         ]);

    //         /*
    //         |--------------------------------------------------------------------------
    //         | Get shipping rates
    //         |--------------------------------------------------------------------------
    //         */
    //         $rates = $this->shippingRateService->getCheckoutShippingRates(
    //             $destination,
    //             $packageInfo,
    //             $storeId
    //         );

    //         /*
    //         |--------------------------------------------------------------------------
    //         | Log returned rates
    //         |--------------------------------------------------------------------------
    //         */
    //         Log::info('Shipping rates retrieved', [
    //             'store_id'     => $storeId,
    //             'total_weight' => $packageInfo['total_weight'],
    //             'rate_count'   => is_array($rates) ? count($rates) : 0,
    //             'rates'        => $rates,
    //         ]);

    //         /*
    //         |--------------------------------------------------------------------------
    //         | Response
    //         |--------------------------------------------------------------------------
    //         */
    //         return response()->json([
    //             'status'  => true,
    //             'message' => 'Shipping rates retrieved successfully.',
    //             'data'    => [
    //                 'rates' => $rates,

    //                 /*
    //                 | This is useful during testing.
    //                 | Once everything works, we can remove this if desired.
    //                 */
    //                 'package' => [
    //                     'total_weight' => $packageInfo['total_weight'],
    //                     'weight_unit'  => $packageInfo['weight_unit'],
    //                     'item_count'   => $packageInfo['item_count'],
    //                 ],
    //             ],
    //         ], 200);

    //     } catch (\Illuminate\Validation\ValidationException $e) {

    //         Log::warning('Shipping rate validation failed', [
    //             'errors' => $e->errors(),
    //         ]);

    //         return response()->json([
    //             'status'  => false,
    //             'message' => 'Validation failed.',
    //             'errors'  => $e->errors(),
    //         ], 422);

    //     } catch (\Throwable $e) {

    //         Log::error('Checkout shipping rates failed', [
    //             'store_id' => $storeId ?? null,
    //             'error'    => $e->getMessage(),
    //             'file'     => $e->getFile(),
    //             'line'     => $e->getLine(),
    //             'trace'    => $e->getTraceAsString(),
    //         ]);

    //         return response()->json([
    //             'status'  => false,
    //             'message' => 'Failed to retrieve shipping rates.',
    //             'error'   => $e->getMessage(),
    //         ], 500);
    //     }
    // }

    public function getRates(Request $request)
    {
        try {
            /*
            |--------------------------------------------------------------------------
            | Store
            |--------------------------------------------------------------------------
            */
            $storeId = current_store_id();

            if (!$storeId) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Store not selected or token invalid.',
                ], 400);
            }

            /*
            |--------------------------------------------------------------------------
            | Resolve current shopper
            |--------------------------------------------------------------------------
            |
            | Website:
            |   Logged-in customer -> Sanctum user_id
            |   Guest             -> X-Session-ID
            |
            | Dashboard:
            |   package is supplied in the request, so a customer/session cart
            |   is NOT required.
            |
            */
            $user = auth('sanctum')->user();

            // Normalized as the Cart API stores it (trimmed, quotes removed).
            $sessionId = $user
                ? null
                : GuestSession::fromRequest($request);

            /*
            |--------------------------------------------------------------------------
            | Validate request
            |--------------------------------------------------------------------------
            */
            $validated = validator($this->storefrontRateProducts($request, $this->legacyRateInput($request->all())), [
                'destination' => 'required|array',

                'destination.country_code' => 'required|string|size:2',
                'destination.state'        => 'nullable|string|max:255',
                'destination.city'         => 'nullable|string|max:255',
                'destination.postal_code'  => 'nullable|string|max:50',
                'currency' => 'nullable|string|size:3',
                // Optional (request only): lets methods that use the discounted
                // subtotal see the coupon's item discount in this estimate.
                'couponCode' => 'nullable|string|max:255',

                /*
                * Dashboard can provide the already-prepared package.
                *
                * Website does not need to send this.
                */
                'package' => 'nullable|array',
                'package.total_weight'  => 'nullable|numeric|min:0.01',
                'package.weight_unit'   => 'nullable|string|max:10',
                'package.order_total'   => 'nullable|numeric|min:0',
                'package.item_count'    => 'nullable|integer|min:1',
                'package.package_value' => 'nullable|numeric|min:0',

                'sessionToken'          => 'nullable|string|max:128',
            ] + ($request->is('api/dashboard/*')
                /*
                * Dashboard: the order's products, required, in the
                * order-calculate format (product_id, quantity and an optional
                * staff-set price in the charge currency). The package is built
                * on the server exactly as for the storefront cart, order-calculate
                * and order placement; a browser-calculated package is not used.
                */
                ? [
                    'products'              => 'required|array|min:1',
                    // Must be one of this store's products: checked by the
                    // package builder below (422), on the store's tenant data.
                    // A custom product line ({custom: true, name, sku?, price,
                    // quantity}, as order-calculate takes it) has no product_id.
                    'products.*.product_id' => 'exclude_if:products.*.custom,true|required|integer|min:1',
                    'products.*.quantity'   => 'required|integer|min:1',
                    'products.*.price'      => 'required_if:products.*.custom,true|nullable|numeric|min:0',
                    'products.*.custom'     => 'sometimes|boolean',
                    'products.*.name'       => 'exclude_unless:products.*.custom,true|required|string|max:255',
                    'products.*.sku'        => 'exclude_unless:products.*.custom,true|nullable|string|max:255',
                ]
                /*
                * Website (optional, multi-address checkout): one destination's
                * cart products. Only these cart lines are quoted, as
                * order-calculate quotes each destination (BigCommerce quotes
                * every consignment for its own items). Without it the whole
                * cart is quoted, as before.
                */
                : [
                    'products'             => 'sometimes|array|min:1',
                    'products.*.productId' => 'required|integer|min:1',
                    'products.*.quantity'  => 'required|integer|min:1',
                ]))->validate();

            // The address fields the country needs (BigCommerce): always the
            // country; the state/province only where the country requires it;
            // the postal code wherever the country has postal codes. Checked
            // before any shipping calculation (cart, package, zones or carrier).
            $incompleteDestination = $this->incompleteDestinationResponse($validated['destination']);
            if ($incompleteDestination !== null) {
                return $incompleteDestination;
            }

            $destination = array_intersect_key($validated['destination'], array_flip(self::DESTINATION_FIELDS));
            // Without a currency: the store's enabled default currency, as
            // shipping-by-rate and payment-methods do (USD only when the store
            // has none).
            $currency = strtoupper($validated['currency'] ?? $this->defaultCurrencyCode($storeId));

            // Display-only currency (BigCommerce): rates are quoted in the
            // store default (charge) currency, then shown in the selected
            // currency with the store's saved rate. This keeps the checkout
            // shipping equal to what order-calculate charges.
            [$rateCurrency, $displayCurrency, $chargeCurrency] = $this->resolveShippingCurrencies($storeId, $currency);
            // Order-total conditions use the prices order placement uses.
            \App\Services\Catalog\PriceContext::useCurrency(is_string($rateCurrency) ? $rateCurrency : $rateCurrency?->code);
            if ($request->is('api/dashboard/*') && $request->filled('customerId')) {
                \App\Services\Catalog\PriceContext::forCustomer(\App\Models\Customer::where('store_id', $storeId)->find((int) $request->input('customerId')));
            }

            /*
            |--------------------------------------------------------------------------
            | Determine package source
            |--------------------------------------------------------------------------
            |
            | Dashboard:
            |   package.total_weight + package.item_count are supplied.
            |
            | Website:
            |   package is not supplied, so calculate everything from cart.
            |
            */
            $packageFromRequest = isset($validated['package']) && is_array($validated['package'])
                ? array_intersect_key($validated['package'], array_flip(self::PACKAGE_FIELDS))
                : null;

            $hasPackageFromRequest = is_array($packageFromRequest)
                && isset($packageFromRequest['total_weight'])
                && (float) $packageFromRequest['total_weight'] > 0
                && isset($packageFromRequest['item_count'])
                && (int) $packageFromRequest['item_count'] > 0;

            /*
            |--------------------------------------------------------------------------
            | Log request
            |--------------------------------------------------------------------------
            */
            Log::info('Shipping rate request started', [
                'store_id'       => $storeId,
                'user_id'        => $user?->id,
                'session_id'     => $sessionId,
                'has_user'       => (bool) $user,
                'has_session'    => !empty($sessionId),
                'package_source' => $hasPackageFromRequest
                    ? 'request'
                    : 'cart',
                'destination'     => $destination,
                'package'        => $packageFromRequest,
            ]);

            /*
            |--------------------------------------------------------------------------
            | Package supplied by Dashboard
            |--------------------------------------------------------------------------
            |
            | If the dashboard already calculated the package, use it directly.
            |
            | This avoids trying to find a customer/session cart.
            |
            */
            // Dashboard with products: the server-side package of the
            // storefront and order placement (store products, product
            // shipping rules, discounts), so the rates are those
            // order-calculate and order creation charge.
            $dashboardLines = $this->dashboardProductLines($request, $validated, (int) $storeId, (string) $rateCurrency);

            if ($dashboardLines !== null) {
                $packageBuilder = app(ShippingPackageBuilder::class);
                try {
                    $packageInfo = $packageBuilder->build(
                        (int) $storeId,
                        $dashboardLines,
                        $packageBuilder->estimateCouponItemDiscount((int) $storeId, $validated['couponCode'] ?? null, $dashboardLines, null)
                            + $this->dashboardSessionDiscountBase((int) $storeId, $validated['sessionToken'] ?? null, $user, $currency)
                    );
                } catch (\RuntimeException $e) {
                    return response()->json([
                        'status'  => false,
                        'message' => $e->getMessage(),
                        'data'    => ['rates' => []],
                    ], 422);
                }
            } elseif ($hasPackageFromRequest) {

                $packageInfo = [
                    'total_weight'  => round(
                        (float) $packageFromRequest['total_weight'],
                        2
                    ),

                    // A package without its own unit is in the store's
                    // weight unit (localization settings), not always LB.
                    'weight_unit'   => strtoupper(
                        $packageFromRequest['weight_unit']
                            ?? \App\Services\Shipping\ShippingPackageBuilder::storeWeightUnit((int) $storeId)
                    ),

                    'order_total'   => round(
                        (float) ($packageFromRequest['order_total'] ?? 0),
                        2
                    ),

                    'item_count'    => (int) $packageFromRequest['item_count'],

                    'package_value' => round(
                        (float) (
                            $packageFromRequest['package_value']
                            ?? $packageFromRequest['order_total']
                            ?? 0
                        ),
                        2
                    ),
                ];

                Log::info('Using shipping package supplied by dashboard', [
                    'store_id' => $storeId,
                    'package'  => $packageInfo,
                ]);

            } else {

                /*
                |--------------------------------------------------------------------------
                | Website requires customer/session identity
                |--------------------------------------------------------------------------
                */
                if (!$user && !$sessionId) {
                    return response()->json([
                        'status'  => false,
                        'message' => 'X-Session-ID header required for guest users.',
                    ], 422);
                }

                /*
                |--------------------------------------------------------------------------
                | Load current website cart
                |--------------------------------------------------------------------------
                */
                $cartQuery = Cart::query()
                    ->where('store_id', $storeId)
                    ->with('product');

                if ($user) {

                    /*
                    * Logged-in website customer.
                    */
                    $cartQuery->where('user_id', $user->id);

                } else {

                    /*
                    * Guest website customer.
                    */
                    $cartQuery
                        ->whereIn('session_id', GuestSession::spellings($sessionId, [$request->header('X-Session-ID')]))
                        ->whereNull('user_id');
                }

                // Only the current cart (active draft quote, else the normal
                // cart), as the Cart API and order placement use it.
                $cartPackageBuilder = app(ShippingPackageBuilder::class);
                $cartPackageBuilder->applyCurrentCartContext(
                    $cartQuery,
                    $cartPackageBuilder->currentQuoteToken((int) $storeId, $user, $sessionId)
                );

                $cartItems = $cartQuery->get();

                // Multi-address checkout: only this destination's cart lines.
                if (!empty($validated['products']) && $cartItems->isNotEmpty()) {
                    $cartItems = $this->destinationCartItems($cartItems, $validated['products']);
                    if ($cartItems->isEmpty()) {
                        return response()->json([
                            'status'  => false,
                            'message' => 'The selected products are not in the cart.',
                            'data'    => ['rates' => []],
                        ], 422);
                    }
                }

                /*
                |--------------------------------------------------------------------------
                | Log cart information
                |--------------------------------------------------------------------------
                */
                Log::info('Shipping cart loaded', [
                    'store_id'        => $storeId,
                    'user_id'         => $user?->id,
                    'session_id'      => $sessionId,
                    'cart_item_count' => $cartItems->count(),
                    'cart_items'      => $cartItems->map(function ($cartItem) {
                        return [
                            'cart_id'        => $cartItem->id,
                            'product_id'     => $cartItem->product_id,
                            'quantity'       => $cartItem->quantity,
                            'product_exists' => (bool) $cartItem->product,

                            'product_weight' => $cartItem->product
                                ? $cartItem->product->getAttribute('weight')
                                : null,

                            'product_dimensions' => $cartItem->product
                                ? $cartItem->product->dimensions
                                : null,
                        ];
                    })->values()->toArray(),
                ]);

                /*
                |--------------------------------------------------------------------------
                | Empty cart
                |--------------------------------------------------------------------------
                */
                // A draft of custom products only (dashboard "Add a custom
                // product"): no cart lines, and its shipping is the one the
                // store set on the draft, returned as the only rate (kept by
                // order-calculate and place-order, as BigCommerce keeps a
                // draft order's shipping).
                if ($cartItems->isEmpty() && $user) {
                    $draftRateResponse = $this->customOnlyDraftRateResponse((int) $storeId, $user, (string) $rateCurrency, $displayCurrency, $chargeCurrency, $destination);
                    if ($draftRateResponse !== null) {
                        return $draftRateResponse;
                    }
                }

                if ($cartItems->isEmpty()) {

                    Log::warning(
                        'Shipping calculation failed: cart is empty',
                        [
                            'store_id'   => $storeId,
                            'user_id'    => $user?->id,
                            'session_id' => $sessionId,
                        ]
                    );

                    return response()->json([
                        'status'  => false,
                        'message' => 'Cart is empty.',
                        'data'    => [
                            'rates' => [],
                        ],
                    ], 422);
                }

                /*
                |--------------------------------------------------------------------------
                | Calculate shipment weight
                |--------------------------------------------------------------------------
                |
                | Primary:
                |   products.weight
                |
                | Fallback:
                |   dimensions.weight
                |
                */
                $totalWeight = 0;
                $itemCount = 0;

                foreach ($cartItems as $cartItem) {

                    $product = $cartItem->product;

                    /*
                    * Product no longer exists.
                    */
                    if (!$product) {

                        Log::warning(
                            'Shipping cart item has no product',
                            [
                                'cart_id'    => $cartItem->id,
                                'product_id' => $cartItem->product_id,
                            ]
                        );

                        continue;
                    }

                    $quantity = (int) $cartItem->quantity;

                    /*
                    * Invalid quantity.
                    */
                    if ($quantity <= 0) {

                        Log::warning(
                            'Shipping cart item has invalid quantity',
                            [
                                'cart_id'  => $cartItem->id,
                                'quantity' => $cartItem->quantity,
                            ]
                        );

                        continue;
                    }

                    /*
                    |--------------------------------------------------------------------------
                    | Primary weight source: products.weight
                    |--------------------------------------------------------------------------
                    */
                    $productWeight = (float) (
                        $product->getAttribute('weight') ?? 0
                    );

                    /*
                    |--------------------------------------------------------------------------
                    | Fallback: dimensions.weight
                    |--------------------------------------------------------------------------
                    */
                    $dimensions = $product->dimensions;

                    if (is_string($dimensions)) {

                        $decodedDimensions = json_decode(
                            $dimensions,
                            true
                        );

                        if (json_last_error() === JSON_ERROR_NONE) {
                            $dimensions = $decodedDimensions;
                        } else {
                            $dimensions = [];
                        }
                    }

                    if (!is_array($dimensions)) {
                        $dimensions = [];
                    }

                    $dimensionWeight = (float) (
                        $dimensions['weight'] ?? 0
                    );

                    /*
                    |--------------------------------------------------------------------------
                    | Select weight
                    |--------------------------------------------------------------------------
                    */
                    $weightUsed = $productWeight;

                    if ($weightUsed <= 0 && $dimensionWeight > 0) {
                        $weightUsed = $dimensionWeight;
                    }

                    /*
                    |--------------------------------------------------------------------------
                    | Add item weight × quantity
                    |--------------------------------------------------------------------------
                    */
                    $itemTotalWeight = $weightUsed * $quantity;

                    $totalWeight += $itemTotalWeight;
                    $itemCount += $quantity;
                }

                /*
                |--------------------------------------------------------------------------
                | Validate item count
                |--------------------------------------------------------------------------
                */
                if ($itemCount <= 0) {

                    Log::warning(
                        'Shipping calculation failed: no valid cart items',
                        [
                            'store_id' => $storeId,
                        ]
                    );

                    return response()->json([
                        'status'  => false,
                        'message' => 'Cart does not contain any valid items.',
                        'data'    => [
                            'rates' => [],
                        ],
                    ], 422);
                }

                /*
                |--------------------------------------------------------------------------
                | Validate total weight
                |--------------------------------------------------------------------------
                */
                if ($totalWeight <= 0) {

                    Log::error(
                        'Shipping calculation failed: total weight is zero',
                        [
                            'store_id'     => $storeId,
                            'user_id'      => $user?->id,
                            'session_id'   => $sessionId,
                            'item_count'  => $itemCount,
                            'total_weight' => $totalWeight,
                        ]
                    );

                    return response()->json([
                        'status'  => false,
                        'message' => 'Unable to calculate shipping weight for the cart.',
                        'data'    => [
                            'rates' => [],
                        ],
                    ], 422);
                }

                /*
                |--------------------------------------------------------------------------
                | Calculate order total
                |--------------------------------------------------------------------------
                */
                $orderTotal = 0;

                foreach ($cartItems as $cartItem) {

                    $product = $cartItem->product;

                    if (!$product) {
                        continue;
                    }

                    $quantity = (int) $cartItem->quantity;

                    if ($quantity <= 0) {
                        continue;
                    }

                    // Same catalog price rule as order placement (a 0 sale
                    // price means no sale price).
                    $unitPrice = ShippingPackageBuilder::catalogPrice($product, $quantity);

                    $orderTotal += $unitPrice * $quantity;
                }

                /*
                |--------------------------------------------------------------------------
                | Build server-side package
                |--------------------------------------------------------------------------
                */
                // Same package as order placement: this store's products, the
                // product shipping rules and, with couponCode, the coupon's
                // item discount for discounted-subtotal methods.
                $packageLines = $cartItems
                    ->filter(fn ($cartItem) => $cartItem->product && (int) $cartItem->quantity > 0)
                    ->map(fn ($cartItem) => ['product_id' => (int) $cartItem->product_id, 'quantity' => (int) $cartItem->quantity])
                    ->values()
                    ->all();
                $packageBuilder = app(ShippingPackageBuilder::class);
                try {
                    $packageInfo = $packageBuilder->build(
                        (int) $storeId,
                        $packageLines,
                        $packageBuilder->estimateCouponItemDiscount((int) $storeId, $validated['couponCode'] ?? null, $packageLines, $user)
                            + $packageBuilder->activeDraftManualDiscount((int) $storeId, $user)
                    );
                } catch (\RuntimeException $e) {
                    return response()->json([
                        'status'  => false,
                        'message' => $e->getMessage(),
                        'data'    => ['rates' => []],
                    ], 422);
                }
            }

            /*
            |--------------------------------------------------------------------------
            | Final package validation
            |--------------------------------------------------------------------------
            */
            // Dashboard order of custom products only: no weight, as in
            // BigCommerce and as order-calculate quotes it. Flat, free and
            // price-based methods still quote; weight-based and carrier
            // methods return no rate for it.
            $customOnlyPackage = $dashboardLines !== null
                && $dashboardLines !== []
                && count(array_filter($dashboardLines, static fn ($line) => !empty($line['custom']))) === count($dashboardLines);

            if (
                !$customOnlyPackage
                && (empty($packageInfo['total_weight'])
                || $packageInfo['total_weight'] <= 0)
            ) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Unable to calculate shipping weight.',
                    'data'    => [
                        'rates' => [],
                    ],
                ], 422);
            }

            if (
                empty($packageInfo['item_count'])
                || $packageInfo['item_count'] <= 0
            ) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Unable to calculate shipping item count.',
                    'data'    => [
                        'rates' => [],
                    ],
                ], 422);
            }

            /*
            |--------------------------------------------------------------------------
            | Log final package
            |--------------------------------------------------------------------------
            */
            Log::info('Shipping package calculated successfully', [
                'store_id'      => $storeId,
                'user_id'       => $user?->id,
                'session_id'    => $sessionId,
                'package_source' => $hasPackageFromRequest
                    ? 'dashboard'
                    : 'website_cart',
                'total_weight'  => $packageInfo['total_weight'],
                'weight_unit'   => $packageInfo['weight_unit'],
                'item_count'    => $packageInfo['item_count'],
                'order_total'  => $packageInfo['order_total'],
                'package_value' => $packageInfo['package_value'],
                'destination'  => $destination,
            ]);

            /*
            |--------------------------------------------------------------------------
            | Get shipping rates
            |--------------------------------------------------------------------------
            */
            $rates = $this->shippingRateService->getCheckoutShippingRates(
                $destination,
                $packageInfo,
                $storeId,
                null,
                $rateCurrency
            );

            if ($displayCurrency && $chargeCurrency) {
                $rates = $this->convertRatesForDisplay($rates, $displayCurrency, $chargeCurrency);
            }

            /*
            |--------------------------------------------------------------------------
            | Log returned rates
            |--------------------------------------------------------------------------
            */
            Log::info('Shipping rates retrieved', [
                'store_id'     => $storeId,
                'total_weight' => $packageInfo['total_weight'],
                'rate_count'   => is_array($rates) ? count($rates) : 0,
                'rates'        => $rates,
            ]);

            /*
            |--------------------------------------------------------------------------
            | No eligible zone / method
            |--------------------------------------------------------------------------
            |
            | NO_SHIPPING_ZONE       no enabled zone covers the address
            | SHIPPING_NOT_AVAILABLE the matching zone has no active methods (blocked)
            | NO_ELIGIBLE_RATES      the zone's methods returned no rate for this order
            |
            | Same data shape as the success response, with status false.
            |
            */
            if (is_array($rates) && ($rates['success'] ?? true) === false) {
                $errorCode = $rates['code'] ?? 'NO_ELIGIBLE_RATES';

                // Out of delivery zone: no zone covers the address, or only
                // Rest of the World does and it has no method / rate for this
                // order. The store's saved message is returned (additive keys;
                // the error code is unchanged).
                $outOfDeliveryZone = $errorCode === 'NO_SHIPPING_ZONE'
                    || (in_array($errorCode, ['SHIPPING_NOT_AVAILABLE', 'NO_ELIGIBLE_RATES'], true)
                        && ($rates['zone']['type'] ?? null) === \App\Models\ShippingZone::MATCH_REST_OF_WORLD);
                $outOfDeliveryZoneMessage = $outOfDeliveryZone
                    ? \App\Models\ShippingSetting::outOfDeliveryZoneMessage((int) $storeId)
                    : null;

                $body = [
                    'status'    => false,
                    'message'   => $outOfDeliveryZoneMessage ?? $rates['error'] ?? 'No shipping methods are available for this address.',
                    'errorCode' => $errorCode,
                    'data'      => [
                        'rates' => $this->legacyRatesResponse($rates),

                        'package' => self::packageResponse($packageInfo),
                    ],
                ];
                if ($outOfDeliveryZone) {
                    $body['outOfDeliveryZone'] = true;
                    $body['outOfDeliveryZoneMessage'] = $outOfDeliveryZoneMessage;
                }

                return response()->json($body, 422);
            }

            /*
            |--------------------------------------------------------------------------
            | Response
            |--------------------------------------------------------------------------
            |
            | Same structure as before, with camelCase keys.
            |
            */
            return response()->json([
                'status'  => true,
                'message' => 'Shipping rates retrieved successfully.',
                'data'    => [
                    'rates' => $this->legacyRatesResponse($rates),

                    'package' => self::packageResponse($packageInfo),
                ],
            ], 200);

        } catch (\Illuminate\Validation\ValidationException $e) {

            Log::warning('Shipping rate validation failed', [
                'errors' => $e->errors(),
            ]);

            return response()->json([
                'status'  => false,
                'message' => 'Validation failed.',
                'errors'  => $e->errors(),
            ], 422);

        } catch (\Throwable $e) {

            Log::error('Checkout shipping rates failed', [
                'store_id' => $storeId ?? null,
                'error'    => $e->getMessage(),
                'file'     => $e->getFile(),
                'line'     => $e->getLine(),
                'trace'    => $e->getTraceAsString(),
            ]);

            return response()->json([
                'status'  => false,
                'message' => 'Failed to retrieve shipping rates.',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Request keys for validation: camelCase destination / package keys are
     * copied to their snake_case names (the validated contract) unless the
     * snake_case key is already sent.
     */
    /**
     * 422 when the destination lacks a field its country needs, else null
     * (blank counts as missing). As BigCommerce checkout:
     *  - state/province: only for countries that require one
     *    (ShippingAddressRules::STATE_REQUIRED_COUNTRIES, e.g. US, CA, AU);
     *  - postal code: for every country that has postal codes (not, e.g.,
     *    Hong Kong or the United Arab Emirates).
     * Same shape as the endpoint's validation failures (status false,
     * message, errors keyed in snake_case), with the shopper-facing message
     * naming the missing field(s) and errorCode SHIPPING_DESTINATION_INCOMPLETE.
     * A missing country is rejected earlier by the destination.country_code rule.
     */
    private function incompleteDestinationResponse(array $destination): ?JsonResponse
    {
        $country = (string) ($destination['country_code'] ?? '');
        $missing = [];
        if (ShippingAddressRules::requiresState($country) && trim((string) ($destination['state'] ?? '')) === '') {
            $missing['destination.state'] = 'state/province';
        }
        if (ShippingAddressRules::hasPostalCodes($country) && trim((string) ($destination['postal_code'] ?? '')) === '') {
            $missing['destination.postal_code'] = 'postal code';
        }
        if ($missing === []) {
            return null;
        }

        $prefix = 'There was a problem retrieving your shipping quote. Please enter a valid ';
        $errors = array_map(fn (string $field) => [$prefix . $field . '.'], $missing);

        return response()->json([
            'status'    => false,
            'message'   => $prefix . implode(' and ', $missing) . '.',
            'errorCode' => 'SHIPPING_DESTINATION_INCOMPLETE',
            'errors'    => $errors,
        ], 422);
    }

    /**
     * Website request only: products[].product_id is also accepted as
     * productId (the order-calculate destination format). The dashboard
     * products keep their own product_id rules.
     */
    private function storefrontRateProducts(Request $request, array $input): array
    {
        if ($request->is('api/dashboard/*') || !isset($input['products']) || !is_array($input['products'])) {
            return $input;
        }
        foreach ($input['products'] as $index => $line) {
            if (is_array($line) && !array_key_exists('productId', $line) && array_key_exists('product_id', $line)) {
                $input['products'][$index]['productId'] = $line['product_id'];
            }
        }

        return $input;
    }

    /**
     * The cart lines of one destination: each requested product's quantity,
     * taken from this cart's lines of that product (never more than the cart
     * holds). Products not in the cart are left out. The cart rows are not
     * changed; copies carry the destination quantity.
     */
    private function destinationCartItems($cartItems, array $products)
    {
        $wanted = [];
        foreach ($products as $line) {
            $productId = (int) ($line['productId'] ?? 0);
            $wanted[$productId] = ($wanted[$productId] ?? 0) + (int) ($line['quantity'] ?? 0);
        }

        $result = collect();
        foreach ($cartItems as $cartItem) {
            $productId = (int) $cartItem->product_id;
            $remaining = $wanted[$productId] ?? 0;
            if ($remaining <= 0) {
                continue;
            }
            $take = min($remaining, (int) $cartItem->quantity);
            if ($take <= 0) {
                continue;
            }
            $copy = clone $cartItem;
            $copy->quantity = $take;
            $result->push($copy);
            $wanted[$productId] = $remaining - $take;
        }

        return $result;
    }

    private function legacyRateInput(array $input): array
    {
        foreach (['destination' => self::DESTINATION_FIELDS, 'package' => self::PACKAGE_FIELDS] as $group => $fields) {
            if (!isset($input[$group]) || !is_array($input[$group])) {
                continue;
            }
            foreach ($fields as $camel => $snake) {
                if (array_key_exists($camel, $input[$group]) && !array_key_exists($snake, $input[$group])) {
                    $input[$group][$snake] = $input[$group][$camel];
                }
                if ($camel !== $snake) {
                    unset($input[$group][$camel]);
                }
            }
        }
        if (!array_key_exists('couponCode', $input) && array_key_exists('coupon_code', $input)) {
            $input['couponCode'] = $input['coupon_code'];
        }

        return $input;
    }

    /**
     * data.rates in the established response shape of get-shipping-rates
     * (/api/web/checkout/get-shipping-rates and
     * /api/dashboard/checkout/get-shipping-rates): the service's snake_case
     * keys without the record-only ones
     * (shipping_charge, handling_fee, show_handling_fee_separately,
     * breakdown, decimals), the camelCase shippingCharge / handlingFee /
     * showHandlingFeeSeparately split, and a camelCase alias next to every
     * snake_case key (withCamelAliases). The amounts are the same as in the
     * camelCase response (ShippingRateService::responseRate()).
     */
    private function legacyRatesResponse(mixed $rates): mixed
    {
        if (!is_array($rates) || !isset($rates['rates']) || !is_array($rates['rates'])) {
            return $rates;
        }
        $rates['rates'] = array_map(static function ($rate) {
            if (!is_array($rate)) {
                return $rate;
            }
            $legacy = array_diff_key($rate, array_flip(ShippingRateService::RECORD_ONLY_KEYS));
            if (array_key_exists('total_charge', $rate)) {
                $split = ShippingRateService::responseRate($rate);
                $legacy['shippingCharge'] = $split['shippingCharge'];
                $legacy['handlingFee'] = $split['handlingFee'];
                $legacy['showHandlingFeeSeparately'] = $split['showHandlingFeeSeparately'];
            }

            return $legacy;
        }, $rates['rates']);

        return self::withCamelAliases($rates);
    }

    /**
     * The response with a camelCase alias next to every snake_case key, at
     * any depth (total_charge → totalCharge, method_id → methodId,
     * zone.type stays). Used only for the get-shipping-rates responses.
     * Values are never changed.
     */
    private static function withCamelAliases(mixed $data): mixed
    {
        if (!is_array($data)) {
            return $data;
        }

        $result = [];
        foreach ($data as $key => $value) {
            $result[$key] = self::withCamelAliases($value);
        }
        foreach ($data as $key => $value) {
            if (!is_string($key)) {
                continue;
            }
            $camelKey = ApiCase::camelKey($key);
            if ($camelKey !== $key && !array_key_exists($camelKey, $result)) {
                $result[$camelKey] = $result[$key];
            }
        }

        return $result;
    }

    /** data.package in the established snake_case shape, with camelCase aliases. */
    private static function packageResponse(array $packageInfo): array
    {
        return self::withCamelAliases([
            'total_weight' => $packageInfo['total_weight'],
            'weight_unit'  => $packageInfo['weight_unit'],
            'item_count'   => $packageInfo['item_count'],
        ]);
    }

    /**
     * The dashboard request's products as package lines, as order-calculate
     * and order creation build them (ShippingPackageBuilder::dashboardLines:
     * an optional staff `price`, in the charge currency, moves the
     * price-based shipping conditions). Null on the storefront endpoint,
     * which always quotes its cart.
     */
    private function dashboardProductLines(Request $request, array $validated, int $storeId, string $chargeCurrencyCode): ?array
    {
        if (!$request->is('api/dashboard/*') || empty($validated['products'])) {
            return null;
        }

        // The charge currency's store rate (the default currency is 1), as
        // order-calculate converts a staff price.
        // A currency lookup never blocks shipping rates (as
        // ShippingDisplayCurrency): without one, the price is used as is.
        $chargeRate = 1.0;
        try {
            $chargeCurrency = \App\Models\Currency::where('store_id', $storeId)->where('code', strtoupper($chargeCurrencyCode))->first();
            if ($chargeCurrency) {
                $chargeRate = (float) app(\App\Services\CurrencyConverter::class)->rate($chargeCurrency);
            }
        } catch (\Throwable $e) {
            Log::warning('Dashboard shipping estimate: charge currency rate unavailable.', ['store_id' => $storeId, 'currency' => $chargeCurrencyCode, 'error' => $e->getMessage()]);
            $chargeRate = 1.0;
        }

        return ShippingPackageBuilder::dashboardLines($validated['products'], $chargeRate);
    }

    /**
     * The staff's manual discount session (order-calculate's sessionToken)
     * in the store default currency, as the shipping package needs it for
     * methods that use the discounted subtotal. 0 without a valid session:
     * an estimate never fails on it.
     */
    private function dashboardSessionDiscountBase(int $storeId, ?string $sessionToken, ?object $staffUser, string $currencyCode): float
    {
        if (!$sessionToken || !$staffUser) {
            return 0.0;
        }

        try {
            $session = \App\Models\PendingManualDiscount::findForStaff($sessionToken, $storeId, (int) $staffUser->id);
            $currency = \App\Models\Currency::where('store_id', $storeId)->where('code', strtoupper($currencyCode))->first();
            if (!$session || $session->isExpired() || !$currency) {
                return 0.0;
            }

            return (float) app(\App\Services\CheckoutPricing::class)->savedManualDiscount(
                (float) $session->discount_amount,
                $session->currency_code,
                (float) $session->exchange_rate,
                $storeId,
                $currency
            )['base'];
        } catch (\Throwable $e) {
            Log::warning('Dashboard shipping estimate: manual discount session not applied.', ['store_id' => $storeId, 'error' => $e->getMessage()]);

            return 0.0;
        }
    }

    /** The store's enabled default currency code; USD when the store has none. */
    private function defaultCurrencyCode($storeId): string
    {
        try {
            $default = app(\App\Services\Shipping\ShippingDisplayCurrency::class)->defaultCurrency($storeId);
        } catch (\Throwable $e) {
            // A currency lookup must never block shipping rates.
            Log::warning('Default currency lookup failed for shipping rates', ['store_id' => $storeId, 'error' => $e->getMessage()]);
            $default = null;
        }

        return strtoupper((string) ($default?->code ?: 'USD'));
    }

    /**
     * BigCommerce display-only currencies are charged in the store default.
     * Returns [currency to quote rates in, display Currency|null, charge Currency|null].
     * Display/charge are only set when the requested currency is display-only.
     */
    /**
     * The get-shipping-rates response for the signed-in shopper's draft of
     * custom products only: the draft's own shipping as the only rate, in
     * the same response shape. Null for any other cart, or when the draft
     * has no shipping set (then the usual "Cart is empty." answer stays).
     */
    private function customOnlyDraftRateResponse(int $storeId, object $user, string $rateCurrency, $displayCurrency, $chargeCurrency, array $destination = []): ?\Illuminate\Http\JsonResponse
    {
        $quoteToken = app(ShippingPackageBuilder::class)->currentQuoteToken($storeId, $user, null);
        if (!$quoteToken) {
            return null;
        }
        try {
            $payload = app(\App\Services\DraftQuoteService::class)->decode($quoteToken);
        } catch (\Throwable $e) {
            return null;
        }
        if ((int) ($payload['store_id'] ?? 0) !== $storeId || (int) ($payload['user_id'] ?? 0) !== (int) $user->id) {
            return null;
        }
        $draft = \App\Models\Order::query()
            ->where('id', (int) ($payload['order_id'] ?? 0))
            ->where('store_id', $storeId)
            ->where('user_id', $user->id)
            ->where('is_draft', 1)
            ->first();
        $pricing = app(\App\Services\CheckoutPricing::class);
        if (!$pricing->isCustomOnlyDraft($draft)) {
            return null;
        }
        $currency = \App\Models\Currency::query()
            ->where('store_id', $storeId)
            ->where('code', $rateCurrency)
            ->first();
        $draftShipping = $currency ? $pricing->draftShipping($draft, [], null, $currency) : null;

        $itemCount = (int) \App\Models\OrderItem::query()
            ->where('order_id', $draft->id)
            ->where('is_custom', true)
            ->sum('quantity');
        $packageInfo = [
            'total_weight' => 0,
            'weight_unit'  => ShippingPackageBuilder::storeWeightUnit($storeId),
            'item_count'   => $itemCount,
        ];

        // Every method the store offers for these custom products (no
        // weight), as BigCommerce lists them for such a draft; the store's
        // own shipping on the draft is pre-selected, not the only choice.
        $rates = null;
        if ($currency && $destination !== []) {
            try {
                $draftRate = (float) ($draft->exchange_rate ?? 0) > 0 ? (float) $draft->exchange_rate : 1.0;
                $lines = \App\Models\OrderItem::query()
                    ->where('order_id', $draft->id)
                    ->where('is_custom', true)
                    ->get()
                    ->map(fn ($item) => [
                        'custom'     => true,
                        'name'       => (string) $item->product_name,
                        'quantity'   => (int) $item->quantity,
                        // Draft currency to the store default currency.
                        'unit_price' => max(0.0, (float) $item->price) / $draftRate,
                    ])
                    ->all();
                $package = app(ShippingPackageBuilder::class)->build($storeId, $lines, (float) $pricing->draftManualDiscount($draft, $currency)['base']);
                $quoted = $this->shippingRateService->getCheckoutShippingRates($destination, $package, $storeId, null, $rateCurrency);
                if (is_array($quoted) && ($quoted['success'] ?? true) !== false && !empty($quoted['rates'])) {
                    $rates = $quoted;
                    $packageInfo = $package;
                }
            } catch (\Throwable $e) {
                Log::warning('Custom-only draft shipping quote failed.', ['store_id' => $storeId, 'order_id' => $draft->id, 'error' => $e->getMessage()]);
                $rates = null;
            }
        }

        if ($rates === null) {
            if (!$draftShipping) {
                return null;
            }
            // No quote: the store's shipping on the draft only (as before).
            $rates = ['success' => true, 'rates' => [$draftShipping['snapshot']]];
        } elseif ($draftShipping) {
            // The store's method keeps the store's charge on the draft.
            $found = false;
            foreach ($rates['rates'] as $index => $rate) {
                if ((int) ($rate['method_id'] ?? 0) === (int) $draftShipping['methodId']) {
                    $rates['rates'][$index] = array_merge($rate, $draftShipping['snapshot']);
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                array_unshift($rates['rates'], $draftShipping['snapshot']);
            }
        }

        if ($displayCurrency && $chargeCurrency) {
            $rates = $this->convertRatesForDisplay($rates, $displayCurrency, $chargeCurrency);
        }

        return response()->json([
            'status'  => true,
            'message' => 'Shipping rates retrieved successfully.',
            'data'    => [
                'rates'   => $this->legacyRatesResponse($rates),
                'package' => self::packageResponse($packageInfo),
                // New: a draft of custom products only. Every quoted method
                // is offered; draftMethodId (the store's method on the draft,
                // null once the draft changed) is the one to pre-select.
                'isDraftShipping' => true,
                'draftMethodId'   => $draftShipping ? (int) $draftShipping['methodId'] : null,
            ],
        ], 200);
    }

    private function resolveShippingCurrencies($storeId, string $currency): array
    {
        return app(\App\Services\Shipping\ShippingDisplayCurrency::class)->resolve($storeId, $currency);
    }

    /**
     * Convert charge-currency rates to the display currency with the store's
     * saved rate (same rate the order and order-detail use). The charged
     * amount stays available in chargeTotal / chargeCurrency. The saved cart
     * rate applies the same conversion (ShippingDisplayCurrency).
     */
    private function convertRatesForDisplay($rates, \App\Models\Currency $display, \App\Models\Currency $charge)
    {
        if (!is_array($rates) || empty($rates['rates']) || !is_array($rates['rates'])) {
            return $rates;
        }

        $converter = app(\App\Services\Shipping\ShippingDisplayCurrency::class);
        $rates['rates'] = array_map(
            fn ($rate) => is_array($rate) ? $converter->convertRate($rate, $display, $charge) : $rate,
            $rates['rates']
        );

        $rates['isDisplayOnlyCurrency'] = true;
        $rates['chargeCurrency'] = $charge->code;

        return $rates;
    }
}
