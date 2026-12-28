<?php

namespace App\Http\Controllers\api\Web;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\ReturnRequest;
use App\Services\Refunds\OrderRefundService;
use App\Services\Refunds\OrderReturnService;
use App\Support\ApiCase;
use App\Support\StorefrontOrderAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Storefront returns and refunds of the signed-in shopper's own orders:
 * the return form (returnable quantities, reasons, actions), item-level
 * return requests, the shopper's returns, and an order's refunds.
 *
 * The earlier POST /web/orders/return-order (whole order) is unchanged.
 */
class StorefrontReturnController extends Controller
{
    public function __construct(
        private OrderReturnService $returns,
        private OrderRefundService $refunds,
    ) {
    }

    /** GET /web/returns — the shopper's return requests with their items. */
    public function index(Request $request): JsonResponse
    {
        $userId = $this->shopperId($request);
        $page = ReturnRequest::query()
            ->where('store_id', current_store_id())
            ->whereHas('order', fn ($q) => $q->where('user_id', $userId)->where('store_id', current_store_id()))
            ->latest('id')
            ->paginate(min(50, max(1, (int) $request->query('perPage', 20))));

        return response()->json([
            'status'  => true,
            'message' => 'Return requests retrieved.',
            'data'    => $page->getCollection()->map(fn ($r) => $this->returns->present($r, true))->values(),
            'meta'    => [
                'currentPage' => $page->currentPage(),
                'lastPage'    => $page->lastPage(),
                'total'       => $page->total(),
            ],
        ]);
    }

    /** GET /web/returns/{id} */
    public function show(Request $request, int $id): JsonResponse
    {
        $userId = $this->shopperId($request);
        $returnRequest = ReturnRequest::query()
            ->where('store_id', current_store_id())
            ->whereKey($id)
            ->whereHas('order', fn ($q) => $q->where('user_id', $userId))
            ->first();
        if (!$returnRequest) {
            return response()->json(['status' => false, 'message' => 'Return request not found.'], 404);
        }

        return response()->json([
            'status'  => true,
            'message' => 'Return request retrieved.',
            'data'    => $this->returns->present($returnRequest, true),
        ]);
    }

    /** GET /web/returns/order/{orderNumber} — the return form of an order. */
    public function returnable(Request $request, string $orderNumber): JsonResponse
    {
        $order = $this->order($request, $orderNumber);
        if (!$order) {
            return $this->orderNotFound();
        }

        return response()->json([
            'status'  => true,
            'message' => 'Returnable items retrieved.',
            'data'    => $this->returns->returnable($order),
        ]);
    }

    /**
     * POST /web/returns/order/{orderNumber}
     * {items: [{orderItemId, quantity}], reason, returnAction, comments}
     */
    public function store(Request $request, string $orderNumber): JsonResponse
    {
        $order = $this->order($request, $orderNumber);
        if (!$order) {
            return $this->orderNotFound();
        }

        $input = ApiCase::camelInput($request->all());
        $validator = validator($input, [
            'items'               => 'required|array|min:1|max:200',
            'items.*.orderItemId' => 'required|integer|min:1',
            'items.*.quantity'    => 'required|integer|min:0',
            'reason'              => 'nullable|string|max:255',
            'returnAction'        => 'nullable|string|max:255',
            'comments'            => 'nullable|string|max:255',
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }

        try {
            // As on BigCommerce: one return request per returned item line.
            $returnRequests = $this->returns->createRequestsForShopper($order, (int) $this->shopperId($request), $validator->validated());
        } catch (ValidationException $e) {
            return $this->invalid($e->errors());
        }

        $presented = array_map(fn ($r) => $this->returns->present($r, true), $returnRequests);

        return response()->json([
            'status'         => true,
            'message'        => count($presented) > 1 ? 'Return requests submitted successfully.' : 'Return request submitted successfully.',
            // data: the first request (unchanged shape for older clients).
            'data'           => $presented[0],
            'returnRequests' => $presented,
        ], 201);
    }

    /** GET /web/refunds/order/{orderNumber} — refunds of the shopper's order. */
    public function refunds(Request $request, string $orderNumber): JsonResponse
    {
        $order = $this->order($request, $orderNumber);
        if (!$order) {
            return $this->orderNotFound();
        }

        $history = $this->refunds->history($order);
        // Storefront: no staff user IDs.
        $history['refunds'] = array_map(function ($refund) {
            unset($refund['userId']);

            return $refund;
        }, $history['refunds']);

        return response()->json([
            'status'  => true,
            'message' => 'Order refunds retrieved.',
            'data'    => $history,
        ]);
    }

    /** The signed-in shopper's own placed order in this store. */
    private function order(Request $request, string $orderNumber): ?Order
    {
        $userId = $this->shopperId($request);
        if (!$userId) {
            return null;
        }

        return Order::whereOrderNumber($orderNumber)
            ->where('store_id', current_store_id())
            ->where('is_draft', 0)
            ->where('user_id', $userId)
            ->first();
    }

    private function shopperId(Request $request): int
    {
        return (int) optional(StorefrontOrderAccess::shopper($request, current_store_id()))->id;
    }

    private function orderNotFound(): JsonResponse
    {
        return response()->json(['status' => false, 'message' => 'Order not found.'], 404);
    }

    private function invalid(array $errors): JsonResponse
    {
        return response()->json([
            'status'  => false,
            'message' => collect($errors)->flatten()->first() ?? 'Validation failed.',
            'errors'  => $errors,
        ], 422);
    }
}
