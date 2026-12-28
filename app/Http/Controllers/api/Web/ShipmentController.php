<?php

namespace App\Http\Controllers\api\Web;

use App\Models\Order;
use App\Models\Shipment;
use Illuminate\Support\Str;
use Illuminate\Http\Request;
use App\Events\ShipmentCreated;
use App\Exports\ShipmentExport;
use Barryvdh\DomPDF\Facade\Pdf;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Cache;
use App\Models\Logo;
use App\Http\Resources\ShipmentResource;
use Illuminate\Support\Facades\Mail;
use App\Mail\ShipmentTrackingMail;
use App\Models\OrderTimeline;
use App\Models\Store;
use App\Services\OrderFulfillment;
use App\Support\ShippingMethodLabel;
use Illuminate\Support\Facades\DB;

class ShipmentController extends Controller
{
    public function index(Request $request)
    {
        $storeId = current_store_id();

        $keyword = $request->input('keyword', $request->input('searchKeywords'));
        if ($keyword === 0 || $keyword === '0') {
            $keyword = null;
        }
        $keyword = is_string($keyword) ? trim($keyword) : $keyword;

        $query = Shipment::with([
            ...$this->shipmentItemsRelation(),
            'order' => function ($q) {
                $q->with([
                    'items' => function ($item) {
                        $item->select('id', 'order_id', 'product_id', 'quantity', 'price', ...\App\Services\StockPolicy::orderItemColumns(), ...\App\Support\OrderItemChoices::columns())
                            ->with([
                                'product' => function ($p) {
                                    $p->with([
                                        'images',
                                        'brand',
                                        'categories:id',
                                        'seo',
                                    ]);
                                },
                            ]);
                    },
                    'customer',
                    'billingInformation',
                    'notes:id,order_id,note',
                    'payment',
                    'shipment:id,order_id,tracking_number,tracking_carrie,date_shipped,shipping_method,shipped_by,packing_slip_note',
                    'manualDiscounts:id,order_id,discount_amount',
                ])->withCount('messages');
            },
        ])
            ->where('store_id', $storeId);

        // Storefront: only shipments of the signed-in shopper's own orders
        // in this store (the same action lists every shipment on the
        // dashboard). A token of another store's user matches nothing.
        $isStorefront = $request->is('api/web/*');
        if ($isStorefront) {
            $shopperId = (int) optional(\App\Support\StorefrontOrderAccess::shopper($request, $storeId))->id;
            $query->whereHas('order', fn ($order) => $order
                ->where('user_id', $shopperId)
                ->where('store_id', $storeId));
        }

        if ($keyword !== null && $keyword !== '') {
            $query->where(function ($q) use ($keyword) {
                // Orders are matched by order number only, never orders.id
                // (an order number can equal another order's internal id).
                if (is_numeric($keyword)) {
                    $q->where('id', $keyword)
                        ->orWhere('tracking_number', $keyword)
                        ->orWhereHas('order', function ($order) use ($keyword) {
                            $order->where('order_number', (string) $keyword);
                        });
                } else {
                    $q->where('shipped_by', 'like', "%{$keyword}%")
                        ->orWhere('shipped_to', 'like', "%{$keyword}%")
                        ->orWhere('tracking_number', 'like', "%{$keyword}%")
                        ->orWhere('shipping_method', 'like', "%{$keyword}%")
                        ->orWhereHas('order', function ($order) use ($keyword) {
                            $order->where('order_number', 'like', "%{$keyword}%");
                        });
                }
            });
        }

        if ($request->filled('shipmentIdFrom') && $request->shipmentIdFrom != 0) {
            $query->where('id', '>=', $request->shipmentIdFrom);
        }

        if ($request->filled('shipmentIdTo') && $request->shipmentIdTo != 0) {
            $query->where('id', '<=', $request->shipmentIdTo);
        }

        // orderIdFrom / orderIdTo: an order-number range.
        $this->whereOrderNumberRange($query, $request->input('orderIdFrom'), $request->input('orderIdTo'));

        if ($request->filled('shippingDate')) {
            $query->whereDate('date_shipped', $request->shippingDate);
        }

        if ($request->filled('orderDate')) {
            $query->whereHas('order', function ($q) use ($request) {
                // A store-local day (localization timezone) of the UTC order timestamp.
                $range = app(\App\Services\StoreLocalization::class)->dayRangeUtc($request->orderDate, app(\App\Services\StoreLocalization::class)->currentStoreId());
                $range ? $q->whereBetween('created_at', $range) : $q->whereRaw('1 = 0');
            });
        }

        $sortMap = [
            'id'           => 'id',
            'orderid'      => 'order_number',
            'order_id'     => 'order_number',
            'order_number' => 'order_number',
            'total'        => 'total',
            'total_amount' => 'total',
            'ordertotal'   => 'total',
            'date'         => 'date',
            'created_at'   => 'date',
            'updated_at'   => 'updated_at',
            'status'       => 'status',
            'shipped_at'   => 'date_shipped',
            'date_shipped' => 'date_shipped',
            'customer'     => 'customer',
            'messages'     => 'messages',
        ];

        $sortByInput   = strtolower((string) $request->input('sortBy', $request->input('sortField', 'id')));
        $sortDirection = strtoupper((string) $request->input('sortDirection', $request->input('sortOrder', 'DESC')));
        $sortDirection = $sortDirection === 'ASC' ? 'ASC' : 'DESC';
        $sortColumn    = $sortMap[$sortByInput] ?? 'id';

        if ($sortColumn === 'customer') {
            $query->orderByRaw("
            LOWER(TRIM(COALESCE(
                (
                    SELECT TRIM(CONCAT(COALESCE(first_name, ''), ' ', COALESCE(last_name, '')))
                    FROM customers
                    INNER JOIN orders ON orders.customer_id = customers.id
                    WHERE orders.id = shipments.order_id
                    LIMIT 1
                ),
                (
                    SELECT TRIM(CONCAT(COALESCE(first_name, ''), ' ', COALESCE(last_name, '')))
                    FROM billing_information
                    INNER JOIN orders ON orders.billing_information_id = billing_information.id
                    WHERE orders.id = shipments.order_id
                    LIMIT 1
                ),
                shipped_to,
                ''
            ))) {$sortDirection}
        ")->orderBy('shipments.id', 'desc');
        } elseif ($sortColumn === 'status') {
            $query->orderByRaw("
            (
                SELECT status
                FROM orders
                WHERE orders.id = shipments.order_id
                LIMIT 1
            ) {$sortDirection}
        ")->orderBy('shipments.id', 'desc');
        } elseif ($sortColumn === 'total') {
            $query->orderByRaw("
            (
                SELECT total_amount
                FROM orders
                WHERE orders.id = shipments.order_id
                LIMIT 1
            ) {$sortDirection}
        ")->orderBy('shipments.id', 'desc');
        } elseif ($sortColumn === 'messages') {
            $query->orderByRaw("
            (
                SELECT COUNT(*)
                FROM messages
                WHERE messages.order_id = shipments.order_id
            ) {$sortDirection}
        ")->orderBy('shipments.id', 'desc');
        } elseif ($sortColumn === 'date') {
            $query->orderByRaw("
            (
                SELECT created_at
                FROM orders
                WHERE orders.id = shipments.order_id
                LIMIT 1
            ) {$sortDirection}
        ")->orderBy('shipments.id', 'desc');
        } elseif ($sortColumn === 'order_number') {
            // Numeric order of the public order number.
            $query->orderByRaw("
            (
                SELECT CAST(order_number AS DECIMAL(30,0))
                FROM orders
                WHERE orders.id = shipments.order_id
                LIMIT 1
            ) {$sortDirection}
        ")->orderBy('shipments.id', 'desc');
        } elseif ($sortColumn === 'updated_at') {
            $query->orderBy('shipments.updated_at', $sortDirection)
                ->orderBy('shipments.id', 'desc');
        } else {
            $query->orderBy('shipments.' . $sortColumn, $sortDirection);
        }

        $shipments = $query->paginate($request->get('pageSize', 20));

        return response()->json([
            'status'  => true,
            'message' => 'Shipments fetched successfully.',
            'data'    => $isStorefront
                ? \App\Http\Resources\StorefrontShipmentResource::collection($shipments)
                : ShipmentResource::collection($shipments),
            'pagination' => [
                'total'    => $shipments->total(),
                'page'     => $shipments->currentPage(),
                'pageSize' => $shipments->perPage(),
                'lastPage' => $shipments->lastPage(),
            ],
        ]);
    }

    /**
     * Show a single shipment with order and product details.
     */
    public function show($id)
    {
        $storeId = current_store_id();

        $shipment = Shipment::with(['order.items.product'])
            ->where('store_id', $storeId)
            ->findOrFail($id);

        return response()->json([
            'status' => true,
            'message' => 'Shipment details fetched.',
            'data' => new ShipmentResource($shipment)
        ]);
    }


    public function getShipmentByOrderId(Request $request)
    {
        $storeId = current_store_id();

        // order_id is the order number (placed orders).
        $request->validate([
            'order_id' => 'required',
        ]);

        $order = Order::where('store_id', $storeId)
            ->whereOrderNumber($request->input('order_id'))
            ->first();

        $shipment = $order ? Shipment::with([
            'order.items.product.seo'
        ])
            ->where('store_id', $storeId)
            ->where('order_id', $order->id)
            ->first() : null;

        if (!$shipment) {
            return response()->json([
                'status' => false,
                'message' => 'Shipment not found against this order id.',
            ], 404);
        }

        return response()->json([
            'status' => true,
            'message' => 'Shipment details fetched.',
            'data' => new ShipmentResource($shipment),
            // New: every shipment of the order (an order can ship in parts);
            // "data" stays the first one.
            'shipments' => ShipmentResource::collection(
                Shipment::with(['order.items.product.seo', ...$this->shipmentItemsRelation()])
                    ->where('store_id', $storeId)
                    ->where('order_id', $order->id)
                    ->orderBy('id')
                    ->get()
            ),
        ]);
    }

    /** Eager load of shipment_items where this tenant has the table. */
    private function shipmentItemsRelation(): array
    {
        return OrderFulfillment::itemsReady() ? ['items'] : [];
    }

    /**
     * Create a shipment for an order: the sent product quantities, or all
     * that is left when none are sent. An order can have several shipments
     * until every unit is shipped (then 409, as before).
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            // The order number of a placed order.
            'orderId' => 'required',
            'shippedTo' => 'nullable|string|max:255',
            'shippingMethod' => 'nullable|string|max:255',
            'trackingCarrier' => 'nullable|string|max:255',
            'shippedBy' => 'nullable|string|max:255',
            'packingSlipNotes' => 'nullable|string|max:255',
            'dateShipped' => 'nullable|date',
            'trackingId' => 'nullable|string|max:255',
            // Quantities in this shipment (quantity 0: not in it).
            'products' => 'nullable|array',
            'products.*.productId' => 'required|integer',
            'products.*.quantity' => 'required|integer|min:0',
            // "Update status and notify customer": true sets Partially
            // Shipped / Shipped, false also skips the shipment email.
            'updateStatusAndNotify' => 'nullable|boolean',
        ]);

        $storeId = current_store_id();
        $fulfillment = app(OrderFulfillment::class);
        $localization = app(\App\Services\StoreLocalization::class);

        // Unknown order: 404 before anything is locked.
        $orderId = Order::where('store_id', $storeId)
            ->whereOrderNumber($validated['orderId'])
            ->firstOrFail()->id;

        [$order, $shipment, $quantities, $previousStatus] = DB::connection('tenant')->transaction(function () use ($validated, $storeId, $orderId, $fulfillment, $localization) {
            // Locked, so two requests cannot ship the same units.
            $order = Order::with('customer')->whereKey($orderId)->lockForUpdate()->firstOrFail();
            $progress = $fulfillment->progress($order);
            if ($progress['hasShipment'] && $progress['totalRemaining'] === 0) {
                return [$order, null, [], null];
            }

            $quantities = $fulfillment->quantitiesToShip($order, $validated['products'] ?? null);
            if (!OrderFulfillment::itemsReady() && array_sum($quantities) < $progress['totalOrdered']) {
                abort(503, 'Partial shipments need the shipment_items tenant migration.');
            }
            $dateShipped = $validated['dateShipped'] ?? $localization->today($storeId);

            $shipment = Shipment::create([
                'order_id'          => $order->id,
                'store_id'          => $storeId,
                'shipped_to'        => ($validated['shippedTo'] ?? null)
                    ?: trim(optional($order->customer)->first_name . ' ' . optional($order->customer)->last_name)
                    ?: trim(optional($order->billingInformation)->first_name . ' ' . optional($order->billingInformation)->last_name)
                    ?: 'Unknown',
                'date_shipped'      => $dateShipped,
                'shipping_method'   => $validated['shippingMethod'] ?? null,
                'tracking_carrie'   => $validated['trackingCarrier'] ?? null,
                'shipped_by'        => $validated['shippedBy'] ?? null,
                'packing_slip_note' => $validated['packingSlipNotes'] ?? null,
                'tracking_number'   => $validated['trackingId'] ?? null,
            ]);
            $fulfillment->saveItems($shipment, $quantities);

            $previousStatus = $order->status;
            $order->tracking_number = ($validated['trackingId'] ?? null) ?: $order->tracking_number;
            // Start of the ship date in the store's timezone (the order list's shipped-date filter).
            $order->shipped_at = $localization->dayRangeUtc($dateShipped, $storeId)[0] ?? now();
            if (!empty($validated['updateStatusAndNotify'])) {
                $order->status = array_sum($quantities) < $progress['totalRemaining']
                    ? OrderFulfillment::STATUS_PARTIALLY_SHIPPED
                    : OrderFulfillment::STATUS_SHIPPED;
            }
            $order->save(); // a changed status emails the customer (OrderStatusNotificationObserver)
            $order->unsetRelation('shipments');

            return [$order, $shipment, $quantities, $previousStatus];
        });

        if (!$shipment) {
            return response()->json([
                'status' => false,
                'message' => 'Shipment already exists for this order.',
                'data' => new ShipmentResource($order->shipments()->orderBy('id')->first())
            ], 409); // Conflict
        }

        $shipment->setRelation('order', $order);
        $items = $order->items()->with('product:id,name')->get()->unique('product_id')
            ->filter(fn ($item) => isset($quantities[$item->product_id]))
            ->map(fn ($item) => $quantities[$item->product_id] . ' x ' . ($item->product->name ?? 'Product #' . $item->product_id))
            ->implode(', ');

        // ===================== TIMELINE: SHIPMENT CREATED =====================
        OrderTimeline::addEvent($order->id, $storeId, 'shipment_created', 'Shipment created', array_filter([
            'items'             => $items,
            'tracking_number'   => $shipment->tracking_number,
            'shipping_method'   => ShippingMethodLabel::for($shipment->shipping_method, $order),
            'shipped_by'        => $shipment->shipped_by,
            'packing_slip_note' => $shipment->packing_slip_note,
            'shipped_to'        => $shipment->shipped_to,
            'date_shipped'      => $shipment->date_shipped,
        ], fn ($value) => $value !== null && $value !== ''), 'shipping');

        if ($order->status !== $previousStatus) {
            OrderTimeline::addEvent($order->id, $storeId, 'status_changed', 'Order status changed', [
                'previous_status' => $previousStatus,
                'new_status'      => $order->status,
            ], 'dot');
            app(\App\Services\OrderStatusNotificationService::class)->sendLegacyStatusEmail($order, $previousStatus);
        }

        // ===================== STAFF LOG: SHIPMENT CREATED =====================
        \App\Services\StoreLogService::staffOrderAction(
            $order,
            'Shipment created for order #' . \App\Services\StoreLogService::orderNumber($order)
                . ($shipment->tracking_number ? ' | Tracking: ' . $shipment->tracking_number : '')
                . ($shipment->shipping_method ? ' | Method: ' . $shipment->shipping_method : ''),
            'shipment_create',
            null,
            [
                'shipment_id'     => $shipment->id,
                'tracking_number' => $shipment->tracking_number,
                'shipping_method' => $shipment->shipping_method,
                'shipped_to'      => $shipment->shipped_to,
                'date_shipped'    => $shipment->date_shipped,
            ]
        );

        if ($validated['updateStatusAndNotify'] ?? true) {
            event(new ShipmentCreated($shipment));
        }

        $emailStatus = Cache::pull('shipment_email_status_' . $shipment->store_id . '_' . $shipment->id);

        return response()->json([
            'status' => true,
            'message' => 'Shipment created successfully.',
            'data' => new ShipmentResource($shipment),
            'orderStatus' => $order->status,
            'isFullyShipped' => $fulfillment->progress($order)['totalRemaining'] === 0,
        ], 201);
    }


    /**
     * Update shipment details.
     */
    public function update(Request $request, $id)
    {
        $storeId = current_store_id();

        $shipment = Shipment::where('store_id', $storeId)->findOrFail($id);
        $logShipmentBefore = $shipment->getAttributes();

        $validated = $request->validate([
            'shippedTo'         => 'nullable|string|max:255',
            'dateShipped'       => 'nullable|date',
            'shippingMethod'    => 'nullable|string|max:255',
            'trackingCarrier'   => 'nullable|string|max:255',
            'shippedBy'         => 'nullable|string|max:255',
            'packingSlipNotes'  => 'nullable|string|max:1000',
            'trackingId'        => 'required|string|max:255',
            // false: save the new tracking number without emailing the customer.
            'notifyCustomer'    => 'sometimes|boolean',
        ]);
        $notifyCustomer = (bool) ($validated['notifyCustomer'] ?? true);

        $shipment->update([
            'shipped_to'           => $validated['shippedTo'] ?? $shipment->shipped_to,
            'date_shipped'         => $validated['dateShipped'] ?? $shipment->date_shipped,
            'shipping_method'      => $validated['shippingMethod'] ?? $shipment->shipping_method,
            // The column is shipments.tracking_carrie (tenant schema); the
            // former 'tracking_carrier' key was dropped by $fillable.
            'tracking_carrie'      => $validated['trackingCarrier'] ?? $shipment->tracking_carrie,
            'shipped_by'           => $validated['shippedBy'] ?? $shipment->shipped_by,
            'packing_slip_note'    => $validated['packingSlipNotes'] ?? $shipment->packing_slip_note,
            'tracking_number'      => $validated['trackingId'],
        ]);
        // Only a new tracking number or carrier is news to the customer.
        $trackingChanged = $shipment->wasChanged(['tracking_number', 'tracking_carrie']);

        // ===================== TIMELINE =====================
        OrderTimeline::addEvent(
            $shipment->order_id,
            $storeId,
            $trackingChanged ? 'tracking_updated' : 'shipment_updated',
            $trackingChanged ? 'Tracking information updated' : 'Shipment updated',
            array_filter([
                'tracking_number'    => $shipment->tracking_number,
                'tracking_carrier'   => $shipment->tracking_carrie,
                'shipped_by'         => $shipment->shipped_by,
                'packing_slip_notes' => $shipment->packing_slip_note,
                'shipping_method'    => ShippingMethodLabel::for($shipment->shipping_method, $shipment->order),
                'shipped_to'         => $shipment->shipped_to,
            ], fn ($value) => $value !== null && $value !== ''),
            'shipping'
        );

        // ===================== EMAIL =====================
        try {
            $order = Order::with('customer')
                ->where('store_id', $storeId)
                ->find($shipment->order_id);

            // ===================== STAFF LOG: SHIPMENT UPDATED =====================
            if ($order) {
                $logChanges = \App\Services\StoreLogService::diff($logShipmentBefore, $shipment->getAttributes());
                \App\Services\StoreLogService::staffOrderAction(
                    $order,
                    'Shipment updated for order #' . \App\Services\StoreLogService::orderNumber($order)
                        . ' | Tracking: ' . $shipment->tracking_number
                        . (!empty($logChanges) ? ' | Changes: ' . implode(', ', array_keys($logChanges)) : ''),
                    'shipment_update',
                    array_map(fn ($c) => $c['old'], $logChanges) ?: null,
                    array_map(fn ($c) => $c['new'], $logChanges) ?: null
                );
            }

            if ($notifyCustomer && $trackingChanged && $order && $order->customer && !empty($order->customer->email)) {
                Mail::to($order->customer->email)
                    ->send(new ShipmentTrackingMail($order, $shipment));
                \App\Services\StoreLogService::orderEmail($order, 'Shipment tracking email', $order->customer->email, null, ['user_id' => auth('sanctum')->id()]);
            }
        } catch (\Exception $e) {
            \Log::error('Shipment Tracking Email Failed', [
                'shipment_id' => $shipment->id,
                'order_id'    => $shipment->order_id,
                'error'       => $e->getMessage(),
            ]);
            if (!empty($order) && $order->customer && !empty($order->customer->email)) {
                \App\Services\StoreLogService::orderEmail($order, 'Shipment tracking email', $order->customer->email, $e->getMessage(), ['user_id' => auth('sanctum')->id()]);
            }
        }

        return response()->json([
            'status'  => true,
            'message' => 'Shipment updated.',
            'data'    => new ShipmentResource($shipment)
        ]);
    }

    /**
     * Delete a shipment.
     */
    public function destroy(Request $request)
    {
        $storeId = current_store_id();

        $validated = $request->validate([
            'ids' => 'required|array|min:1',
            'ids.*' => 'integer|exists:shipments,id'
        ]);

        // Captured before delete, for the staff action log.
        $logShipments = Shipment::with('order')
            ->where('store_id', $storeId)
            ->whereIn('id', $validated['ids'])
            ->get();

        $deleted = Shipment::where('store_id', $storeId)
            ->whereIn('id', $validated['ids'])
            ->delete();

        // Their units can be shipped again.
        if (OrderFulfillment::itemsReady()) {
            \App\Models\ShipmentItem::where('store_id', $storeId)
                ->whereIn('shipment_id', $logShipments->pluck('id'))
                ->delete();
        }

        // An order left without shipments has no ship date.
        \App\Models\Order::where('store_id', $storeId)
            ->whereIn('id', $logShipments->pluck('order_id')->unique())
            ->whereNotIn('id', Shipment::where('store_id', $storeId)->select('order_id'))
            ->update(['shipped_at' => null]);

        // ===================== STAFF LOG: SHIPMENT DELETED =====================
        foreach ($logShipments as $logShipment) {
            if ($logShipment->order) {
                \App\Services\StoreLogService::staffOrderAction(
                    $logShipment->order,
                    'Shipment deleted for order #' . \App\Services\StoreLogService::orderNumber($logShipment->order)
                        . ($logShipment->tracking_number ? ' | Tracking: ' . $logShipment->tracking_number : ''),
                    'shipment_delete',
                    ['shipment_id' => $logShipment->id, 'tracking_number' => $logShipment->tracking_number],
                    null
                );
            }
        }

        return response()->json([
            'status' => true,
            'message' => "$deleted shipment(s) deleted successfully."
        ]);
    }

    /**
     * Download PDF packing slip.
     */


    public function printPackingSlip($ids)
    {
        $storeId = current_store_id();

        // {ids}: comma-separated order numbers (placed orders).
        $idList = array_values(array_unique(array_filter(
            array_map([Order::class, 'normalizeOrderNumber'], explode(',', (string) $ids)),
            fn ($number) => $number !== null
        )));

        if (empty($idList)) {
            return response()->json([
                'status'  => false,
                'message' => 'Please provide at least one order id.',
            ], 422);
        }

        $orders = Order::with(['items.product.identifiers', 'billingInformation', 'shipments'])
            ->where('store_id', $storeId)
            ->where('is_draft', false)
            ->whereIn('order_number', $idList)
            ->latest()
            ->get()
            ->unique('id')
            // Pages in the order requested (the dashboard list's order).
            ->sortBy(fn ($order) => array_search((string) $order->order_number, array_map('strval', $idList), true))
            ->values();

        if ($orders->isEmpty()) {
            return response()->json([
                'status'  => false,
                'message' => 'No order found.',
            ], 404);
        }

        // ?shipmentId=: the slip of one shipment, with only its items.
        $shipmentId = (int) request()->query('shipmentId');
        if ($shipmentId > 0) {
            $orders = $orders->filter(fn ($order) => $order->shipments->contains('id', $shipmentId))->values();
            if ($orders->isEmpty()) {
                return response()->json(['status' => false, 'message' => 'Shipment not found.'], 404);
            }
            $orders->each(fn ($order) => $order->setRelation('shipments', $order->shipments->where('id', $shipmentId)));
        }

        // Shipment ho to latest use karo, na ho to order se temporary shipment object
        // taake existing packing-slip view break na ho
        $shipments = $orders->map(function ($order) {
            $shipment = $order->shipments->sortByDesc('id')->first();

            if ($shipment) {
                $shipment->setRelation('order', $order);
                return $shipment;
            }

            $temp = new Shipment();
            $temp->id = $order->id;
            $temp->order_id = $order->id;
            $temp->store_id = $order->store_id;
            $temp->setRelation('order', $order);

            return $temp;
        })->values();

        // $storeId is the operational store ID (stores.legacy_store_id).
        $store = app(\App\Services\StoreIdentity::class)->storeModelForStoreId((int) $storeId);

        // Dynamic logo from Logo table
        $logo = Logo::where('store_id', $storeId)->first();
        $logoBase64 = null;

        if ($logo && $logo->logo_url) {
            try {
                $logoContent = file_get_contents($logo->logo_url);

                if ($logoContent) {
                    $extension = pathinfo(parse_url($logo->logo_url, PHP_URL_PATH), PATHINFO_EXTENSION) ?: 'png';

                    $mimeTypes = [
                        'png'  => 'image/png',
                        'jpg'  => 'image/jpeg',
                        'jpeg' => 'image/jpeg',
                        'webp' => 'image/webp',
                        'svg'  => 'image/svg+xml',
                    ];

                    $mime = $mimeTypes[strtolower($extension)] ?? 'image/png';

                    $logoBase64 = 'data:' . $mime . ';base64,' . base64_encode($logoContent);
                }
            } catch (\Exception $e) {
                \Log::warning('Packing Slip logo fetch failed: ' . $e->getMessage());
            }
        }

        $pdf = Pdf::loadView('pdf.packing-slip', [
            'shipments'  => $shipments,
            'shipment'   => $shipments->first(),
            'order'      => $shipments->first()->order,
            'logoBase64' => $logoBase64,
            'store'      => $store,
            'onlyShipment' => $shipmentId > 0,
        ]);

        if ($shipments->count() === 1) {
            // Named after the order number (the order may have no shipment).
            return $pdf->download('packing-slip-' . $shipments->first()->order->order_number . '.pdf');
        }

        return $pdf->download('packing-slips-' . now()->format('Ymd-His') . '.pdf');
    }


    public function exportCSV()
    {
        try {
            $storeId = current_store_id();

            if (!$storeId) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Store not selected or token invalid.'
                ], 400);
            }

            $total = Shipment::where('store_id', $storeId)->count();

            if ($total === 0) {
                return response()->json([
                    'status'  => false,
                    'message' => 'No shipments found to export.'
                ], 404);
            }

            return response()->streamDownload(function () use ($storeId) {
                set_time_limit(0);
                ini_set('memory_limit', '512M');
                \DB::disableQueryLog();

                $exporter = new ShipmentExport();
                $handle   = fopen('php://output', 'w');

                fputcsv($handle, $exporter->headings());

                Shipment::query()
                    ->with([
                        'order.billingInformation',
                        'order.items.product:id,name,sku',
                        ...$this->shipmentItemsRelation(),
                    ])
                    ->where('store_id', $storeId)
                    ->orderBy('id')
                    ->chunkById(200, function ($shipments) use ($handle, $exporter) {
                        foreach ($shipments as $shipment) {
                            fputcsv($handle, $exporter->map($shipment));
                        }

                        unset($shipments);

                        if (ob_get_level() > 0) {
                            ob_flush();
                        }
                        flush();
                    });

                fclose($handle);
            }, 'shipments.csv', [
                'Content-Type'        => 'text/csv',
                'total-rows'               => $total,
                'Access-Control-Expose-Headers' => 'total-rows',
            ]);
        } catch (\Throwable $e) {
            \Log::error('Shipment Export Error: ' . $e->getMessage(), [
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return response()->json([
                'status'  => false,
                'message' => 'Export failed: ' . $e->getMessage(),
            ], 500);
        }
    }
    /**
     * Generate tracking number.
     */
    // private function generateTrackingNumber()
    // {
    //     return 'TRK-' . strtoupper(Str::random(10));
    // }

    public function advancedSearch(Request $request)
    {
        $storeId = current_store_id();

        $keyword = $request->input('keyword', $request->input('searchKeywords'));

        // UI default "0" ko empty treat karo
        if ($keyword === 0 || $keyword === '0') {
            $keyword = null;
        }

        $query = Shipment::with(['order.items.product', ...$this->shipmentItemsRelation()])
            ->where('store_id', $storeId)
            ->where(function ($mainQuery) use ($request, $keyword) {
                $filtersApplied = false;

                // Shipper name, Shipment ID, Tracking number
                if ($keyword !== null && $keyword !== '') {
                    $filtersApplied = true;

                    $mainQuery->where(function ($q) use ($keyword) {
                        if (is_numeric($keyword)) {
                            // Orders by order number only, never orders.id.
                            $q->where('id', $keyword)
                                ->orWhere('tracking_number', $keyword)
                                ->orWhereHas('order', fn ($order) => $order->where('order_number', (string) $keyword));
                        } else {
                            $q->where('shipped_by', 'like', "%{$keyword}%")
                                ->orWhere('shipped_to', 'like', "%{$keyword}%")
                                ->orWhere('tracking_number', 'like', "%{$keyword}%")
                                ->orWhere('tracking_carrie', 'like', "%{$keyword}%")
                                ->orWhere('shipping_method', 'like', "%{$keyword}%");
                        }
                    });
                }

                // Shipment ID Range
                if ($request->filled('shipmentIdFrom') && $request->shipmentIdFrom != 0) {
                    $filtersApplied = true;
                    $mainQuery->where('id', '>=', $request->shipmentIdFrom);
                }

                if ($request->filled('shipmentIdTo') && $request->shipmentIdTo != 0) {
                    $filtersApplied = true;
                    $mainQuery->where('id', '<=', $request->shipmentIdTo);
                }

                // Order ID range: an order-number range.
                if ($this->whereOrderNumberRange($mainQuery, $request->input('orderIdFrom'), $request->input('orderIdTo'))) {
                    $filtersApplied = true;
                }

                // Shipping Date
                if ($request->filled('shippingDate')) {
                    $filtersApplied = true;
                    $mainQuery->whereDate('date_shipped', $request->shippingDate);
                }

                // Order Date
                if ($request->filled('orderDate')) {
                    $filtersApplied = true;
                    $mainQuery->whereHas('order', function ($q) use ($request) {
                        // A store-local day (localization timezone) of the UTC order timestamp.
                $range = app(\App\Services\StoreLocalization::class)->dayRangeUtc($request->orderDate, app(\App\Services\StoreLocalization::class)->currentStoreId());
                $range ? $q->whereBetween('created_at', $range) : $q->whereRaw('1 = 0');
                    });
                }

                if (!$filtersApplied) {
                    $mainQuery->whereRaw('0 = 1');
                }
            });

        $sortField = $request->get('sortField', $request->get('sortBy', 'id'));
        $sortDirection = $request->get('sortDirection', $request->get('sortOrder', 'asc'));
        $query->orderBy($sortField, $sortDirection);

        $shipments = $query->paginate($request->get('pageSize', 20));

        return response()->json([
            'status' => true,
            'message' => 'Advanced search results.',
            'data' => ShipmentResource::collection($shipments),
            'pagination' => [
                'total' => $shipments->total(),
                'page' => $shipments->currentPage(),
                'pageSize' => $shipments->perPage(),
                'lastPage' => $shipments->lastPage()
            ]
        ]);
    }

    /**
     * Shipments whose order number lies in [from, to] (numeric comparison;
     * order numbers are digit strings). 0 or empty means "no bound", as
     * the UI sends. Returns whether a bound was applied.
     */
    private function whereOrderNumberRange($query, $from, $to): bool
    {
        $bound = fn ($value) => (is_numeric($value) && (float) $value != 0) ? (string) $value : null;
        $from = $bound($from);
        $to = $bound($to);
        if ($from === null && $to === null) {
            return false;
        }

        $query->whereHas('order', function ($order) use ($from, $to) {
            $order->where('is_draft', false);
            if ($from !== null) {
                $order->whereRaw('CAST(order_number AS DECIMAL(30,0)) >= ?', [$from]);
            }
            if ($to !== null) {
                $order->whereRaw('CAST(order_number AS DECIMAL(30,0)) <= ?', [$to]);
            }
        });

        return true;
    }
}
