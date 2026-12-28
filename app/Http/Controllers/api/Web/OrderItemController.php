<?php

namespace App\Http\Controllers\api\Web;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use App\Http\Resources\OrderItemResource;

class OrderItemController extends Controller
{
      public function index(Request $request, $orderId)
    {
        // {orderId}: order number, or a draft's internal id (?isDraft=1|0).
        $order = $this->resolveOrder($request, $orderId);
        if ($order instanceof \Illuminate\Http\JsonResponse) {
            return $order;
        }

        $items = OrderItem::with('product')
            ->where('order_id', $order->id)
            ->get();

        return response()->json([
            'status' => true,
            'data' => OrderItemResource::collection($items)
        ]);
    }

    public function store(Request $request, $orderId)
    {
        $request->validate([
            'product_id' => 'required|exists:products,id',
            'quantity'   => 'required|integer|min:1',
        ]);

        // {orderId}: order number, or a draft's internal id (?isDraft=1|0).
        $order = $this->resolveOrder($request, $orderId);
        if ($order instanceof \Illuminate\Http\JsonResponse) {
            return $order;
        }

        $product = Product::where('store_id', current_store_id())->findOrFail($request->product_id);

        $item = $order->getConnection()->transaction(function () use ($request, $order, $product) {
            $item = OrderItem::create([
                'store_id'   => current_store_id(),
                'order_id'   => $order->id,
                'product_id' => $product->id,
                'quantity'   => $request->quantity,
                'price'      => \App\Services\ProductPricing::unitPrice($product, (int) $request->quantity),
            ]);
            $this->moveStock($order, $item, 0, (int) $item->quantity);
            $this->recalculateOrderTotal($order->id);

            return $item;
        });

        return response()->json([
            'status' => true,
            'message' => 'Item added to order.',
            'data' => new OrderItemResource($item->load('product')),
        ]);
    }

    public function update(Request $request, $id)
    {
        $request->validate([
            'quantity' => 'nullable|integer|min:1',
            'price'    => 'nullable|numeric|min:0'
        ]);

        $item = OrderItem::where('store_id', current_store_id())->findOrFail($id);
        $held = (int) $item->quantity;

        if ($request->filled('quantity')) {
            $item->quantity = $request->quantity;
        }

        if ($request->has('price')) {
            $item->price = $request->price;
        }

        $item->getConnection()->transaction(function () use ($item, $held) {
            $item->save();
            $this->moveStock(Order::find($item->order_id), $item, $held, (int) $item->quantity);
            $this->recalculateOrderTotal($item->order_id);
        });

        return response()->json([
            'status' => true,
            'message' => 'Order item updated.',
            'data' => new OrderItemResource($item->load('product')),
        ]);
    }

    public function destroy($id)
    {
        $item = OrderItem::where('store_id', current_store_id())->findOrFail($id);
        $orderId = $item->order_id;
        $item->getConnection()->transaction(function () use ($item, $orderId) {
            $order = Order::find($orderId);
            $this->moveStock($order, $item, (int) $item->quantity, 0);
            $item->delete();
            if ($order) {
                app(\App\Services\InventoryStock::class)->refreshOrder($order);
            }
            $this->recalculateOrderTotal($orderId);
        });

        return response()->json([
            'status' => true,
            'message' => 'Item deleted from order.',
        ]);
    }

    /**
     * Order in the current store from its public id. Without isDraft=1,
     * the identifier is treated as a placed order number.
     *
     * @return Order|\Illuminate\Http\JsonResponse
     */
    private function resolveOrder(Request $request, $identifier)
    {
        try {
            return Order::findByPublicIdOrFail(
                Order::where('store_id', current_store_id()),
                $identifier,
                Order::draftHint($request->query('isDraft'))
            );
        } catch (\InvalidArgumentException $e) {
            return response()->json(['status' => false, 'message' => $e->getMessage()], 422);
        } catch (\App\Exceptions\AmbiguousOrderIdentifierException $e) {
            return response()->json(['status' => false, 'message' => $e->getMessage()], 409);
        } catch (ModelNotFoundException $e) {
            return response()->json(['status' => false, 'message' => 'Order not found.'], 404);
        }
    }

    /**
     * A placed order holds the stock of its lines; a draft or a cancelled
     * order holds none. Units on backorder are returned first.
     *
     * @throws \Illuminate\Validation\ValidationException when there is not enough stock
     */
    private function moveStock(?Order $order, OrderItem $item, int $held, int $wanted): void
    {
        if (!$order || $order->is_draft || $held === $wanted || strtolower((string) $order->status) === 'cancelled') {
            return;
        }
        $product = Product::where('store_id', $order->store_id)->find($item->product_id);
        if (!$product) {
            return;
        }
        $stock = app(\App\Services\InventoryStock::class);
        $backordered = $stock->change($product, $held, (int) $item->quantity_backordered, $wanted);
        if ($backordered === null) {
            throw \Illuminate\Validation\ValidationException::withMessages(['quantity' => ["Insufficient stock for {$product->name}."]]);
        }
        $stock->recordLines(collect([$item]), $product, $backordered);
        $stock->refreshOrder($order);
    }

    // $orderId: internal orders.id.
    protected function recalculateOrderTotal($orderId)
    {
        $order = Order::find($orderId);
        $itemsTotal = OrderItem::where('order_id', $orderId)
            ->sum(\DB::raw('price * quantity'));

        $order->total_amount = $itemsTotal + ($order->shipping_cost ?? 0);
        $order->save();
    }

    /**
     * Storefront: the line items of one of the signed-in shopper's orders.
     *
     * {orderId} is the public order id: the order number of a placed order
     * (?isDraft=1 for a draft's internal id). An omitted isDraft parameter
     * always means a placed order number.
     */
    public function webIndex(Request $request, $orderId)
    {
        $storeId = current_store_id();
        $user = \App\Support\StorefrontOrderAccess::shopper($request, $storeId);

        $owned = fn () => Order::query()
            ->where('store_id', $storeId)
            ->where('user_id', (int) optional($user)->id);

        try {
            $isDraft = Order::draftHint($request->query('isDraft'));
        } catch (\InvalidArgumentException $e) {
            return response()->json(['status' => false, 'message' => $e->getMessage()], 422);
        }

        $order = null;
        if ($user) {
            if ($isDraft === true) {
                $order = $owned()->whereDraftId($orderId)->first();
            } else {
                $order = $owned()->whereOrderNumber($orderId)->first();
            }
        }

        if (!$order) {
            return response()->json([
                'status' => false,
                'message' => 'Order not found or access denied.'
            ], 404);
        }

        $items = $order->items()->with('product')->get();

        $data = $items->map(function ($item) use ($request) {
            $row = (new OrderItemResource($item))->resolve($request);
            $row['productId'] = $row['product_id'] ?? $item->product_id;
            unset($row['product_id']); // camelCase only (productId)
            if (!$item->product) {
                // Product deleted since the order was placed.
                $row['product'] = null;
            } elseif (isset($row['product'])) {
                $product = $row['product'] instanceof \Illuminate\Http\Resources\Json\JsonResource
                    ? $row['product']->resolve($request)
                    : $row['product'];
                $row['product'] = \App\Http\Resources\StorefrontOrderResource::sanitizeProduct($product);
            }

            return $row;
        })->values();

        return response()->json([
            'status'      => true,
            'orderId'     => $order->public_id,
            'orderNumber' => $order->order_number,
            'isDraft'     => (bool) $order->is_draft,
            'data'        => $data,
        ]);
    }
}
