<?php

namespace App\Http\Controllers\api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\OrderResource;
use App\Models\Order;
use App\Models\OrderTimeline;
use App\Services\OrderVoidService;
use App\Services\StoreLogService;
use App\Support\ApiCase;
use App\Support\OrderPaymentState;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/** Dashboard order actions: void transaction, archive and unarchive. */
class OrderActionController extends Controller
{
    /** POST /api/dashboard/orders/{orderNumber}/void */
    public function void(string $orderNumber, OrderVoidService $voids): JsonResponse
    {
        $order = Order::query()->where('store_id', current_store_id())->whereOrderNumber($orderNumber)->first();
        if (!$order) {
            return response()->json(['status' => false, 'message' => 'Order not found.'], 404);
        }

        try {
            $order = $voids->void($order);
        } catch (RuntimeException $e) {
            return response()->json(['status' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json([
            'status'  => true,
            'message' => 'The transaction has been voided and the order cancelled.',
            'data'    => [
                'orderNumber'        => $order->order_number,
                'orderStatus'        => $order->status,
                'paymentStatusLabel' => OrderPaymentState::label($order->payment->payment_status),
                'order'              => new OrderResource($order->load('items.product.images', 'billingInformation', 'payment')),
            ],
        ]);
    }

    /** POST /api/dashboard/orders/archive {"orderNumbers": ["600101", ...]} */
    public function archive(Request $request): JsonResponse
    {
        return $this->move($request, true);
    }

    /** POST /api/dashboard/orders/unarchive {"orderNumbers": ["600101", ...]} */
    public function unarchive(Request $request): JsonResponse
    {
        return $this->move($request, false);
    }

    /**
     * An archived order is a soft-deleted order (as BigCommerce's API does):
     * it leaves every list, count and report, keeps all its data and can be
     * restored.
     */
    private function move(Request $request, bool $archive): JsonResponse
    {
        $validated = validator(ApiCase::camelInput($request->all()), [
            'orderNumbers'   => 'required|array|min:1|max:250',
            'orderNumbers.*' => 'required',
        ])->validate();

        $numbers = collect($validated['orderNumbers'])
            ->map(fn ($number) => Order::normalizeOrderNumber($number))->filter()->unique()->values();

        $orders = Order::withTrashed()
            ->where('store_id', current_store_id())
            ->where('is_draft', 0)
            ->whereIn('order_number', $numbers)
            ->get();

        $changed = [];
        foreach ($orders as $order) {
            if ($order->trashed() === $archive) {
                continue; // already there
            }
            $archive ? $order->delete() : $order->restore();
            $word = $archive ? 'archived' : 'unarchived';
            OrderTimeline::addEvent($order->id, $order->store_id, 'order_' . $word, 'Order ' . $word, [], 'dot');
            StoreLogService::staffOrderAction($order, 'Order #' . StoreLogService::orderNumber($order) . ' ' . $word, $archive ? 'order_archive' : 'order_unarchive');
            $changed[] = $order->order_number;
        }

        if ($orders->isEmpty()) {
            return response()->json(['status' => false, 'message' => 'No matching orders were found.'], 404);
        }

        return response()->json([
            'status'  => true,
            'message' => count($changed) . ' order(s) ' . ($archive ? 'archived.' : 'unarchived.'),
            'data'    => [
                'orderNumbers' => $changed,
                'notFound'     => $numbers->diff($orders->pluck('order_number'))->values(),
            ],
        ]);
    }
}
