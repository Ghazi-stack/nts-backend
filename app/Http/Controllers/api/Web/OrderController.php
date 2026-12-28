<?php

namespace App\Http\Controllers\api\Web;

use App\Mail\WelcomeLoginMail;
use Exception;
use App\Models\Cart;
use App\Models\User;
use App\Models\Order;
use App\Models\Product;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\OrderItem;
use App\Models\OrderNote;
use Illuminate\Support\Str;
use Illuminate\Http\Request;
use App\Exports\OrdersExport;
use App\Models\ReturnRequest;
use Barryvdh\DomPDF\Facade\Pdf;
use App\Mail\PaymentInvoiceMail;
use App\Models\BillingInformation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Maatwebsite\Excel\Facades\Excel;
use App\Http\Resources\OrderResource;
use App\Http\Resources\ProductResource;
use App\Http\Resources\ProductListResource;
use App\Http\Resources\CustomerResource;
use App\Http\Resources\ShipmentResource;
use Illuminate\Support\Facades\Storage;
use App\Http\Resources\OrderNoteResource;
use App\Mail\OrderStatusUpdatedMail;
use App\Models\SavedAddress;
use App\Http\Resources\ReturnRequestResource;
use App\Mail\OrderPlacedMail;
use App\Models\CartShippingRate;
use App\Models\CheckoutFormData;
use App\Models\CouponCode;
use App\Models\CouponUsage;
use App\Models\Logo;
use App\Models\ManualDiscount;
use App\Models\OrderCartItemProduct;
use App\Models\OrderTimeline;
use App\Models\CustomerAddress;
use App\Models\Store;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Rule;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Stripe\Stripe;
use Stripe\PaymentIntent;
use App\Services\DraftQuoteService;
use App\Services\CartContextService;
use App\Services\OrderNumberGenerator;
use App\Services\StripePaymentSettingsResolver;

class OrderController extends Controller
{

    public function __construct(
        protected DraftQuoteService $draftQuote,
        protected CartContextService $cartContext
    ) {}

    public function index(Request $request)
    {
        try {
            // A saved view (order-views): its filters, unless the request
            // sends its own value for one.
            if ($request->filled('viewId') && !$request->is('api/web/*')) {
                $view = \App\Models\OrderView::query()->where('store_id', current_store_id())->find((int) $request->query('viewId'));
                if (!$view) {
                    return response()->json(['status' => false, 'message' => 'Order view not found.'], 404);
                }
                $saved = $view->filters + array_filter(['sortBy' => $view->sort_by, 'sortDirection' => $view->sort_direction]);
                $request->query->add(array_filter($saved, fn ($value, $key) => !$request->filled($key), ARRAY_FILTER_USE_BOTH));
            }

            // Up to 100 orders per page (default 20).
            $perPage    = max(1, min((int) $request->query('perPage', 20), 100));
            $keyword    = trim((string) $request->query('keyword', ''));
            $status     = $request->query('status');
            $productId  = $request->query('productId');
            $customerId = $request->query('customerId');
            $storeId    = current_store_id();

            if (!$storeId) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Store not found or unauthorized.',
                ], 403);
            }

            $query = Order::query()
                ->with([
                    'items' => function ($q) {
                        $q->select('id', 'order_id', 'product_id', 'quantity', 'price', ...\App\Services\StockPolicy::orderItemColumns(), ...\App\Support\OrderItemChoices::columns())
                            ->with([
                                'product' => function ($p) {
                                    $p->with([
                                        'images',
                                        'brand',
                                        'categories:id',
                                        // Read by OrderResource for every product
                                        // (description, seo, identifiers): loaded once
                                        // instead of three queries per product.
                                        'content',
                                        'seo',
                                        'identifiers',
                                    ]);
                                }
                            ]);
                    },
                    // CustomerResource totalOrders: counted in this query
                    // instead of one count query per order.
                    'customer' => fn ($c) => $c->withCount(['orders as total_orders' => fn ($o) => $o->where('is_draft', 0)]),
                    'billingInformation',
                    'notes:id,order_id,note',
                    'payment',
                    'shipment:id,order_id,tracking_number,tracking_carrie,date_shipped,shipping_method,shipped_by,packing_slip_note',
                    'manualDiscounts:id,order_id,discount_amount',
                    // Shipped / remaining quantities and availableActions.
                    \App\Services\OrderFulfillment::itemsReady() ? 'shipments.items' : 'shipments',
                ])
                ->withCount([
                    'messages' => function ($query) {
                        $query->where('is_read', 0)
                            ->where('sender_type', 'customer');
                    }
                ])
                ->withExists('messages')   // <-- yeh line add karo
                ->where('store_id', $storeId)
                ->where('is_draft', 0)
                // Storefront my-orders: only the signed-in shopper's orders
                // (the same action lists every order on the dashboard).
                // A token of another store's user matches nothing.
                ->when($request->is('api/web/*'), fn ($q) => $q->where('user_id', (int) optional(\App\Support\StorefrontOrderAccess::shopper($request, $storeId))->id))
                ->when($status, function ($q) use ($status) {
                    if ($status === 'High Risk') {
                        $q->whereHas('payment', function ($p) {
                            $p->where(function ($r) {
                                $r->whereIn('risk_level', ['highest', 'elevated'])
                                    ->orWhere('risk_score', '>=', 70);
                            });
                        });
                    } elseif ($status === 'Incomplete') {
                        $q->where('status', 'Pending');
                    } elseif ($status === 'Archived') {
                        $q->onlyTrashed();
                    } elseif ($status === 'Pre-orders') {
                        $q->where('channel', 'preorder');
                    } elseif ($status === 'On Backorder') {
                        // Placed with units on backorder and not completed
                        // since, as in BigCommerce (shipped orders included).
                        \App\Services\StockPolicy::ready()
                            ? $q->where('has_backorder', 1)
                            : $q->whereRaw('1 = 0');
                    } else {
                        $q->where('status', $status);
                    }
                })
                ->when($productId, function ($q) use ($productId) {
                    $q->whereHas('items', function ($item) use ($productId) {
                        $item->where('product_id', (int) $productId);
                    });
                })
                ->when($customerId, function ($q) use ($customerId) {
                    $q->where('customer_id', (int) $customerId);
                })
                ->when($keyword !== '', function ($q) use ($keyword) {
                    // The number of an order finds that order only.
                    if (ctype_digit($keyword) && (clone $q)->where('order_number', $keyword)->exists()) {
                        $q->where('order_number', $keyword);

                        return;
                    }
                    $q->where(function ($query) use ($keyword) {
                        $query->where('order_number', 'like', "%{$keyword}%")
                            // ->orWhere('order_number', 'like', "%{$keyword}%")
                            ->orWhere('status', 'like', "%{$keyword}%")
                            ->orWhere('total_amount', 'like', "%{$keyword}%");

                        if (is_numeric($keyword)) {
                            $query->orWhere('order_number', (int) $keyword)
                                ->orWhere('total_amount', $keyword);
                        }

                        $query->orWhereHas('customer', function ($c) use ($keyword) {
                            $c->where('first_name', 'like', "%{$keyword}%")
                                ->orWhere('last_name', 'like', "%{$keyword}%")
                                ->orWhereRaw("CONCAT(first_name, ' ', last_name) LIKE ?", ["%{$keyword}%"])
                                ->orWhere('email', 'like', "%{$keyword}%")
                                ->orWhere('phone', 'like', "%{$keyword}%");
                        });

                        $query->orWhereHas('billingInformation', function ($b) use ($keyword) {
                            $b->where('first_name', 'like', "%{$keyword}%")
                                ->orWhere('last_name', 'like', "%{$keyword}%")
                                ->orWhereRaw("CONCAT(first_name, ' ', last_name) LIKE ?", ["%{$keyword}%"])
                                ->orWhere('phone', 'like', "%{$keyword}%")
                                ->orWhere('email', 'like', "%{$keyword}%")
                                ->orWhere('payment_method', 'like', "%{$keyword}%")
                                ->orWhere('shipping_method', 'like', "%{$keyword}%");
                        });

                        $query->orWhereHas('items.product', function ($p) use ($keyword) {
                            $p->where('name', 'like', "%{$keyword}%")
                                ->orWhere('sku', 'like', "%{$keyword}%");
                        });
                    });
                });

            if ($request->filled('paymentMethod')) {
                // An offline method matches by its code and by its names
                // (orders store the configured name since it is displayed).
                $paymentValues = app(\App\Services\PaymentMethodLabels::class)->storedValues((int) $storeId, (string) $request->input('paymentMethod'));
                $query->whereHas('billingInformation', function ($b) use ($paymentValues) {
                    $b->whereIn('payment_method', $paymentValues);
                });
            }

            if ($request->filled('shippingProvider') && $request->input('shippingProvider') !== 'any') {
                $query->where('tracking_carrier_name', $request->input('shippingProvider'));
            }

            if ($request->filled('shippingMethod') && $request->input('shippingMethod') !== 'any') {
                $query->whereHas('billingInformation', function ($b) use ($request) {
                    $b->where('shipping_method', $request->input('shippingMethod'));
                });
            }

            if ($request->filled('channel') && $request->input('channel') !== 'any') {
                // Website orders are saved without a channel.
                $channel = (string) $request->input('channel');
                $channel === 'storefront'
                    ? $query->where(fn ($q) => $q->whereNull('channel')->orWhereIn('channel', ['', 'storefront']))
                    : $query->where('channel', $channel);
            }

            if ($request->filled('guestsWhoMayBeCustomers') && $request->input('guestsWhoMayBeCustomers') === 'true') {
                // Guest orders whose email also belongs to an account (two
                // queries: the two email columns can have different collations).
                $guestOrders = Order::query()->where('store_id', $storeId)->where('is_draft', 0)->where('user_type', 'guest');
                $guestEmails = \App\Models\BillingInformation::query()
                    ->whereIn('id', (clone $guestOrders)->select('billing_information_id'))
                    ->whereNotNull('email')->distinct()->pluck('email');
                $accountEmails = $guestEmails->chunk(1000)->flatMap(fn ($emails) => \App\Models\User::on('tenant')
                    ->where('store_id', $storeId)->whereIn('email', $emails->values())
                    ->whereNotIn('id', (clone $guestOrders)->whereNotNull('user_id')->select('user_id'))
                    ->pluck('email'));
                $query->where('user_type', 'guest')
                    ->whereHas('billingInformation', fn ($b) => $b->whereIn('email', $accountEmails->values()));
            }

            if ($request->filled('fulfillmentSource') && $request->input('fulfillmentSource') !== 'any') {
                $query->where('fulfillment_source', $request->input('fulfillmentSource'));
            }

            if ($request->filled('coupon') && $request->input('coupon') !== 'any') {
                $query->where('coupon_code', $request->input('coupon'));
            }

            if ($request->filled('guest') && $request->input('guest') === 'true') {
                // Guest orders also get a customer record: user_type tells.
                $query->where(fn ($q) => $q->whereNull('customer_id')->orWhere('user_type', 'guest'));
            }

            if (
                $request->filled('preorderYes') && $request->input('preorderYes') === 'true'
                && (!$request->filled('preorderNo') || $request->input('preorderNo') === 'false')
            ) {
                $query->where('channel', 'preorder');
            } elseif (
                $request->filled('preorderNo') && $request->input('preorderNo') === 'true'
                && (!$request->filled('preorderYes') || $request->input('preorderYes') === 'false')
            ) {
                $query->where(function ($q) {
                    $q->where('channel', '!=', 'preorder')
                        ->orWhereNull('channel');
                });
            }

            // order_number is a text column: compared as a number (as the
            // sort below does), so 999 is below 1000.
            if ($request->filled('orderIdFrom')) {
                $query->whereRaw('CAST(orders.order_number AS UNSIGNED) >= ?', [(int) $request->input('orderIdFrom')]);
            }

            if ($request->filled('orderIdTo')) {
                $query->whereRaw('CAST(orders.order_number AS UNSIGNED) <= ?', [(int) $request->input('orderIdTo')]);
            }

            if ($request->filled('orderTotalFrom')) {
                $query->where('total_amount', '>=', (float) $request->input('orderTotalFrom'));
            }

            if ($request->filled('orderTotalTo')) {
                $query->where('total_amount', '<=', (float) $request->input('orderTotalTo'));
            }

            if ($request->filled('dateRange')) {
                $dateType = $request->input('dateType', 'order-date');

                if ($dateType === 'shipped-date') {
                    $columns = ['shipped_at'];
                } elseif ($dateType === 'both') {
                    $columns = ['created_at', 'shipped_at'];
                } else {
                    $columns = ['created_at'];
                }

                $dateRange = strtolower(trim((string) $request->input('dateRange')));
                $dateRange = str_replace([' ', '-', '_'], '', $dateRange);

                $applyBetween = function ($query, $columns, $from, $to) {
                    $query->where(function ($q) use ($columns, $from, $to) {
                        foreach ($columns as $i => $col) {
                            $method = $i === 0 ? 'where' : 'orWhere';
                            $q->$method(function ($sub) use ($col, $from, $to) {
                                $sub->where($col, '>=', $from)
                                    ->where($col, '<=', $to);
                            });
                        }
                    });
                };

                $applyDay = function ($query, $columns, $day) {
                    $query->where(function ($q) use ($columns, $day) {
                        foreach ($columns as $i => $col) {
                            $method = $i === 0 ? 'where' : 'orWhere';
                            $q->$method(function ($sub) use ($col, $day) {
                                $sub->whereDate($col, $day);
                            });
                        }
                    });
                };

                // Days, months and years are the store's (localization
                // timezone); the columns are UTC, so boundaries are
                // converted before querying.
                $localization = app(\App\Services\StoreLocalization::class);
                $localNow = $localization->now((int) $storeId);
                $applyLocal = function ($from, $to) use ($applyBetween, $query, $columns, $localization) {
                    [$fromUtc, $toUtc] = $localization->utcRange($from, $to);
                    $applyBetween($query, $columns, $fromUtc, $toUtc);
                };

                if (
                    in_array($dateRange, ['custom', 'customperiod'], true)
                    && $request->filled('dateFrom')
                    && $request->filled('dateTo')
                ) {
                    $range = $localization->daysRangeUtc($request->input('dateFrom'), $request->input('dateTo'), (int) $storeId);
                    if ($range) {
                        $applyBetween($query, $columns, $range[0], $range[1]);
                    }
                } elseif ($dateRange === 'today') {
                    $applyLocal($localNow->copy()->startOfDay(), $localNow->copy()->endOfDay());
                } elseif ($dateRange === 'yesterday') {
                    $applyLocal($localNow->copy()->subDay()->startOfDay(), $localNow->copy()->subDay()->endOfDay());
                } elseif (in_array($dateRange, ['last24hours', 'last24hour'], true)) {
                    $applyLocal($localNow->copy()->subHours(24), $localNow);
                } elseif (in_array($dateRange, ['last7days', 'last7day'], true)) {
                    $applyLocal($localNow->copy()->subDays(6)->startOfDay(), $localNow);
                } elseif (in_array($dateRange, ['last30days', 'last30day'], true)) {
                    $applyLocal($localNow->copy()->subDays(29)->startOfDay(), $localNow);
                } elseif (in_array($dateRange, ['thismonth'], true)) {
                    $applyLocal($localNow->copy()->startOfMonth(), $localNow);
                } elseif (in_array($dateRange, ['thisyear'], true)) {
                    $applyLocal($localNow->copy()->startOfYear(), $localNow);
                }
            }

            if ($request->filled('deletedOrder') && $request->input('deletedOrder') !== 'ignore') {
                $deleted = $request->input('deletedOrder');
                if ($deleted === 'only') {
                    $query->onlyTrashed();
                } elseif ($deleted === 'with') {
                    $query->withTrashed();
                }
            }

            // The order id is the order number (OrderResource "id"): orders
            // are sorted by it, not by the internal orders.id.
            $sortMap = [
                'id'           => 'order_number',
                'orderid'      => 'order_number',
                'order_id'     => 'order_number',
                'ordernumber'  => 'order_number',
                'order_number' => 'order_number',
                'total'        => 'total_amount',
                'Total'        => 'total_amount',
                'total_amount' => 'total_amount',
                // sortBy is lower-cased below: "orderTotal" arrives as "ordertotal".
                'ordertotal'   => 'total_amount',
                'date'         => 'created_at',
                'Date'         => 'created_at',
                'created_at'   => 'created_at',
                'updated_at'   => 'updated_at',
                'status'       => 'status',
                'Status'       => 'status',
                'shipped_at'   => 'shipped_at',
                'customer'     => 'customer',
            ];

            $sortByInput   = strtolower((string) $request->input('sortBy', 'id'));
            $sortDirection = strtoupper((string) $request->input('sortDirection', 'DESC')) === 'ASC' ? 'ASC' : 'DESC';
            $sortColumn    = $sortMap[$sortByInput] ?? 'order_number';

            if ($sortColumn === 'customer') {
                $query->orderByRaw("
                    LOWER(TRIM(COALESCE(
                        (
                            SELECT NULLIF(TRIM(CONCAT(COALESCE(first_name, ''), ' ', COALESCE(last_name, ''))), '')
                            FROM customers
                            WHERE customers.id = orders.customer_id
                            LIMIT 1
                        ),
                        (
                            SELECT NULLIF(TRIM(CONCAT(COALESCE(first_name, ''), ' ', COALESCE(last_name, ''))), '')
                            FROM billing_information
                            WHERE billing_information.id = orders.billing_information_id
                            LIMIT 1
                        ),
                        ''
                    ))) {$sortDirection}
                ")->orderBy('orders.id', 'desc');
            } elseif ($sortColumn === 'order_number') {
                // Order numbers are digit strings that can grow in length
                // ("999", "1000"): compared as numbers, then as text (leading
                // zeros), then by the internal id for a stable page order.
                $query->orderByRaw("CAST(orders.order_number AS UNSIGNED) {$sortDirection}")
                    ->orderBy('orders.order_number', $sortDirection)
                    ->orderBy('orders.id', $sortDirection);
            } else {
                // Equal values (orders of the same second, status or total)
                // keep one order across pages.
                $query->orderBy($sortColumn, $sortDirection)
                    ->orderBy('orders.id', $sortDirection);
            }

            $orders = $query->paginate($perPage);

            $orderIds = $orders->getCollection()->pluck('id');

            $overrides = \App\Models\OrderCartItemProduct::query()
                ->whereIn('order_id', $orderIds)
                ->get()
                ->groupBy(fn($row) => $row->order_id . '-' . $row->product_id);

            $orders->getCollection()->transform(function ($order) use ($overrides) {
                foreach ($order->items as $item) {
                    $key = $order->id . '-' . $item->product_id;
                    $row = $overrides->get($key)?->last();

                    if (!$row) {
                        continue;
                    }

                    $item->quantity = $row->qty;
                    $item->price    = $row->price;

                    if ($item->relationLoaded('product') && $item->product) {
                        $cloned = clone $item->product;
                        $cloned->setAttribute('price', $row->price);
                        $item->setRelation('product', $cloned);
                    }
                }

                return $order;
            });

            // Coupon types for shippingCostAfterDiscount, in one batch.
            \App\Support\OrderCouponShipping::preloadCouponTypes($orders->getCollection(), (int) $storeId);

            // Dashboard: each order's refunds (refundedAmount, availableFunds,
            // refunds), loaded for the page at once instead of one
            // order-refunds call per order.
            if (!$request->is('api/web/*') && \App\Services\Refunds\OrderRefundService::tablesReady()) {
                $orders->getCollection()->load(['refunds.items.orderItem.product', 'refunds.payments']);
            }

            return response()->json([
                'status'     => true,
                'message'    => 'Orders retrieved successfully',
                // Storefront: without merchant-only fields.
                'data'       => $request->is('api/web/*')
                    ? \App\Http\Resources\StorefrontOrderResource::collection($orders)
                    : OrderResource::collection($orders),
                'pagination' => [
                    'total'       => $orders->total(),
                    'count'       => $orders->count(),
                    'perPage'     => $orders->perPage(),
                    'currentPage' => $orders->currentPage(),
                    'totalPages'  => $orders->lastPage(),
                ],
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Failed to retrieve orders',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    public function overview(Request $request)
    {
        try {
            $perPage = min((int) $request->query('perPage', 20), 50);
            $status  = strtolower(trim((string) $request->query('status', 'recent')));

            $storeId = current_store_id();

            if (!$storeId) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Store not found or unauthorized.',
                ], 403);
            }

            $statusMap = [
                'pending'   => ['Awaiting Payment', 'Pending', 'Awaiting Pickup', 'Awaiting Fulfillment', 'Partially Shipped', 'Awaiting Shipment'],
                'completed' => ['Shipped', 'Completed'],
                'refunded'  => ['Refunded', 'Cancelled', 'Declined', 'Disputed', 'Partially Refunded'],
            ];

            if (!in_array($status, ['recent', 'pending', 'completed', 'refunded'], true)) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Invalid status. Use recent, pending, completed or refunded.',
                ], 422);
            }

            $orders = Order::query()
                ->with([
                    'items' => function ($q) {
                        $q->select('id', 'order_id', 'product_id', 'quantity', 'price', ...\App\Services\StockPolicy::orderItemColumns(), ...\App\Support\OrderItemChoices::columns())
                            ->with([
                                'product' => function ($p) {
                                    $p->with([
                                        'images',
                                        'brand',
                                        'categories:id',
                                        'content',
                                        'seo',
                                        'identifiers',
                                    ]);
                                }
                            ]);
                    },
                    // Order counts in the same query, as in the order list.
                    'customer' => fn ($c) => $c->withCount(['orders as total_orders' => fn ($o) => $o->where('is_draft', 0)]),
                    'billingInformation',
                    'notes:id,order_id,note',
                    'payment',
                    'shipment:id,order_id,tracking_number,tracking_carrie,date_shipped,shipping_method,shipped_by,packing_slip_note',
                ])
                ->withCount('messages')
                ->where('store_id', $storeId)
                ->where('is_draft', 0)
                ->when($status !== 'recent', function ($q) use ($status, $statusMap) {
                    $q->whereIn('status', $statusMap[$status]);
                })
                ->latest('id')
                ->paginate($perPage);

            return response()->json([
                'status'  => true,
                'message' => 'Orders retrieved successfully',
                'data'    => OrderResource::collection($orders),
                'pagination' => [
                    'total'       => $orders->total(),
                    'count'       => $orders->count(),
                    'perPage'     => $orders->perPage(),
                    'currentPage' => $orders->currentPage(),
                    'totalPages'  => $orders->lastPage(),
                ],
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Failed to retrieve orders',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    // public function detail(Request $request)
    // {
    //     try {

    //         $request->validate([
    //             'orderId' => 'required|string',
    //             'email'   => 'nullable|email',
    //         ]);

    //         // Order numbers are sequential and guessable: a signed-in shopper
    //         // sees only their own orders; anyone else must also give the
    //         // email on the order (as track-order requires).
    //         $shopper = auth('sanctum')->user();
            
    //         $email = strtolower(trim((string) $request->input('email', '')));
    //         if (!$shopper && $email === '') {
    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'Order not found.',
    //             ], 404);
    //         }

    //         $storeId = current_store_id();

    //         if (!$storeId) {
    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'Store not found or unauthorized.',
    //             ], 403);
    //         }

    //         $order = Order::with([
    //             'items.product.images',
    //             'items.product.brand',
    //             'items.product.categories.parent',
    //             'items.product.content',
    //             'items.product.seo',
    //             'items.product.identifiers',
    //             'items.product.reviews.user',
    //             'customer',
    //             'billingInformation',
    //             'payment',
    //         ])
    //             ->withCount('messages')
    //             ->where('store_id', $storeId)
    //             ->where('is_draft', 0)
    //             ->where('order_number', $request->orderId)
    //             ->when($shopper, fn ($q) => $q->where('user_id', $shopper->id))
    //             ->when(!$shopper, fn ($q) => $q->whereHas('billingInformation', fn ($b) => $b->whereRaw('LOWER(email) = ?', [$email])))
    //             ->first();

    //         if (!$order) {
    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'Order not found.',
    //             ], 404);
    //         }

    //         // ===== ORDER CALCULATION MATCH =====
    //         $calculation = \App\Models\OrderCalculation::where('order_id', $request->orderId)
    //             ->where('store_id', $storeId)
    //             ->latest()
    //             ->first();
    //         // ===================================

    //         // ===== DISPLAY CURRENCY (BigCommerce display-only) =====
    //         // The order is charged/stored in currency_code. If the shopper
    //         // browsed in a display-only currency, show the same values they
    //         // saw at checkout. Legacy orders fall back to the charged currency.
    //         $chargeRate = (float) ($order->exchange_rate ?: 1);
    //         $displayCode = $order->display_currency_code ?: $order->currency_code;
    //         $displaySymbol = $order->display_currency_symbol ?: $order->currency_symbol;
    //         $displayRate = $order->display_exchange_rate !== null
    //             ? (float) $order->display_exchange_rate
    //             : $chargeRate;
    //         $isDisplayOnlyCurrency = $displayCode !== $order->currency_code;
    //         $displayRatio = ($isDisplayOnlyCurrency && $chargeRate > 0) ? $displayRate / $chargeRate : 1.0;
    //         $displayDecimals = (int) (\App\Models\Currency::where('store_id', $storeId)
    //             ->where('code', $displayCode)
    //             ->value('decimal_places') ?? 2);
    //         $toDisplay = fn($amount) => $amount === null
    //             ? null
    //             : round((float) $amount * $displayRatio, $displayDecimals);
    //         // =======================================================

    //         return response()->json([
    //             'status' => true,
    //             'message' => 'Order retrieved successfully.',
    //             'data' => [

    //                 'id' => $order->public_id,
    //                 'orderNumber' => $order->order_number,
    //                 'status' => $order->status,
    //                 'shippingCost' => $order->shipping_cost,
    //                 'staffNotes' => null, // internal merchant notes are not shown to shoppers
    //                 'trackingNumber' => $order->tracking_number,
    //                 'shippedAt' => $order->shipped_at,
    //                 'discountAmount' => $order->discountAmount,
    //                 'manualDiscount' => $order->manual_discount,
    //                 'couponCode'     => $order->coupon_code,
    //                 'totalAmount' => $order->total_amount,
    //                 'amountDecimal' => $calculation ? (float) $calculation->amount_decimal : null,  // ← yeh add kiya
    //                 'currencyCode' => $order->currency_code,
    //                 'currencySymbol' => $order->currency_symbol,
    //                 'exchangeRate' => $order->exchange_rate,
    //                 'displayCurrencyCode' => $displayCode,
    //                 'displayCurrencySymbol' => $displaySymbol,
    //                 'displayExchangeRate' => number_format($displayRate, 6, '.', ''),
    //                 'isDisplayOnlyCurrency' => $isDisplayOnlyCurrency,
    //                 'displayTotalAmount' => $toDisplay($order->total_amount),
    //                 'displayShippingCost' => $toDisplay($order->shipping_cost),
    //                 'createdAt' => $order->created_at,
    //                 'updatedAt' => $order->updated_at,

    //                 // order table ka JSON column — poora array/object yahan aayega
    //                 'billingAddress' => $order->billing_address,

    //                 'customer' => $order->customer ? [
    //                     'id' => $order->customer->id,
    //                     'storeId' => $order->customer->store_id,
    //                     'firstName' => $order->customer->first_name,
    //                     'lastName' => $order->customer->last_name,
    //                     'companyName' => $order->customer->company_name,
    //                     'email' => $order->customer->email,
    //                     'customerGroup' => $order->customer->customer_group,
    //                     'phone' => $order->customer->phone,
    //                     'storeCredit' => $order->customer->store_credit,
    //                     'receiveReviewEmails' => (bool) $order->customer->receive_review_emails,
    //                     'forcePasswordReset' => (bool) $order->customer->force_password_reset,
    //                     'taxExemptCode' => $order->customer->tax_exempt_code,
    //                     'country' => $order->customer->country,
    //                     'addressLine1' => $order->customer->address_line_1,
    //                     'addressLine2' => $order->customer->address_line_2,
    //                     'state' => $order->customer->state,
    //                     'createdAt' => $order->customer->created_at,
    //                     'updatedAt' => $order->customer->updated_at,
    //                 ] : null,

    //                 'products' => $order->items
    //                     ->filter(fn($item) => $item->product)
    //                     ->map(function ($item) use ($order, $toDisplay) {

    //                         $override = \App\Models\OrderCartItemProduct::query()
    //                             ->where('order_id', $order->id)
    //                             ->where('product_id', $item->product_id)
    //                             ->latest('id')
    //                             ->first();

    //                         $qty   = $override ? $override->qty : $item->quantity;
    //                         $price = $override ? $override->price : $item->price;

    //                         $product = (new ProductResource($item->product))->toArray(request());

    //                         $product['quantity'] = $qty;
    //                         $product['price']    = $price;
    //                         $product['displayPrice'] = $toDisplay($price);

    //                         return $product;
    //                     })->values(),

    //             ],
    //         ]);
    //     } catch (Exception $e) {

    //         return response()->json([
    //             'status' => false,
    //             'message' => 'Failed to retrieve order.',
    //             'error' => $e->getMessage(),
    //         ], 500);
    //     }
    // }


    public function detail(Request $request)
    {
        try {
            // Trim before validating: " Ada@Example.com " is a valid email.
            $request->merge([
                'orderId' => trim((string) $request->input('orderId', '')),
                'email'   => trim((string) $request->input('email', '')) ?: null,
            ]);
            $request->validate([
                'orderId' => 'required|string',
                'email'   => 'nullable|email',
            ]);

            $storeId = current_store_id();

            if (!$storeId) {
                return response()->json([
                    'status' => false,
                    'message' => 'Store not found or unauthorized.',
                ], 403);
            }

            // Signed-in shopper of THIS store, or null (no token, a
            // placeholder such as "null"/"undefined", an invalid token or a
            // token of another store's user: a guest request).
            $shopper = \App\Support\StorefrontOrderAccess::shopper($request, $storeId);

            // Same normalization as place-order (surrounding whitespace and
            // quotes); the value itself is never changed or generated here.
            $sessionId = \App\Support\GuestSession::fromRequest($request);

            // Guest email, compared case-insensitively without surrounding spaces.
            $email = strtolower((string) $request->input('email', ''));

            // Without any credential nothing can be read.
            if (!$shopper && empty($sessionId) && empty($email)) {
                return response()->json([
                    'status' => false,
                    'message' => 'Order not found.',
                ], 404);
            }

            $orderQuery = Order::with([
                'items.product.images',
                'items.product.brand',
                'items.product.categories.parent',
                'items.product.content',
                'items.product.seo',
                'items.product.identifiers',
                'items.product.reviews.user',
                'customer',
                'billingInformation',
                'payment',
            ])
                ->withCount('messages')
                ->where('store_id', $storeId)
                ->where('is_draft', 0)
                ->where('order_number', $request->orderId);

            // Authorization, always on top of store, not-draft and the exact
            // order number (unique per store), see StorefrontOrderAccess:
            // - a registered customer's order: the owner's token only (or, for
            //   a request without a token, the guest session that placed it);
            //   a billing email never opens it;
            // - a guest order: its X-Session-ID, or its billing email when the
            //   order is not linked to a registered account. These guest
            //   credentials work with or without a token.
            $order = $orderQuery->first();

            if ($order && !\App\Support\StorefrontOrderAccess::canRead($order, $request, $shopper, $email)) {
                $order = null;
            }

            if (!$order) {
                return response()->json([
                    'status' => false,
                    'message' => 'Order not found.',
                ], 404);
            }

            // ===== ORDER CALCULATION MATCH =====
            // order_calculations.order_id holds the public order number:
            // order-calculate saves the client's orderId (the number this
            // endpoint receives) and every reader looks it up by
            // order_number (showByOrderId, CustomerController).
            $calculation = \App\Models\OrderCalculation::where(
                'order_id',
                $order->order_number
            )
                ->where('store_id', $storeId)
                ->latest()
                ->first();
            // ===================================

            // ===== DISPLAY CURRENCY (BigCommerce display-only) =====
            // The order is charged/stored in currency_code. If the shopper
            // browsed in a display-only currency, show the same values they
            // saw at checkout. Legacy orders fall back to the charged currency.

            $chargeRate = (float) ($order->exchange_rate ?: 1);

            $displayCode = $order->display_currency_code ?: $order->currency_code;
            $displaySymbol = $order->display_currency_symbol ?: $order->currency_symbol;

            $displayRate = $order->display_exchange_rate !== null
                ? (float) $order->display_exchange_rate
                : $chargeRate;

            $isDisplayOnlyCurrency = $displayCode !== $order->currency_code;

            $displayRatio = ($isDisplayOnlyCurrency && $chargeRate > 0)
                ? $displayRate / $chargeRate
                : 1.0;

            $displayDecimals = app(\App\Services\CurrencyPrecision::class)->decimals($storeId, $displayCode);

            $toDisplay = fn ($amount) => $amount === null
                ? null
                : round((float) $amount * $displayRatio, $displayDecimals);

            // =======================================================

            // shippingCostAfterDiscount: shipping after a shipping coupon.
            $couponShipping = \App\Support\OrderCouponShipping::display(
                $order,
                \App\Support\OrderCouponShipping::couponType($order, (int) $storeId)
            );

            // Money values at the order currency's configured precision.
            $moneyDecimals = \App\Support\OrderMoney::decimalsFor($order);

            return response()->json([
                'status' => true,
                'message' => 'Order retrieved successfully.',
                'data' => [

                    'id' => $order->public_id,
                    'orderNumber' => $order->order_number,
                    'status' => $order->status,
                    'shippingCost' => \App\Support\OrderMoney::like($order->shipping_cost, $moneyDecimals),
                    // shippingCost split into shipping and handling fee, as OrderResource returns it.
                    ...\App\Support\OrderShippingCharges::for($order),
                    'staffNotes' => null,
                    // New: message shown when the order has units on backorder, else null.
                    'backorderShippingExpectationMessage' => $order->backorder_shipping_expectation_message,
                    'trackingNumber' => $order->tracking_number,
                    'shipments' => \App\Http\Resources\OrderResource::shipmentRows($order),
                    'shippedAt' => $order->shipped_at,
                    'discountAmount' => \App\Support\OrderMoney::like($order->discountAmount, $moneyDecimals),
                    'manualDiscount' => \App\Support\OrderMoney::like($order->manual_discount, $moneyDecimals),
                    'couponCode' => $order->coupon_code,
                    'totalAmount' => \App\Support\OrderMoney::like($order->total_amount, $moneyDecimals),
                    // The current total once staff edited the order (the
                    // checkout calculation no longer matches it).
                    'amountDecimal' => $calculation
                        ? \App\Support\OrderMoney::currentTotal($order, $calculation->amount_decimal)
                        : null,
                    'currencyCode' => $order->currency_code,
                    'currencySymbol' => $order->currency_symbol,
                    'exchangeRate' => $order->exchange_rate,
                    'displayCurrencyCode' => $displayCode,
                    'displayCurrencySymbol' => $displaySymbol,
                    'displayExchangeRate' => number_format($displayRate, 6, '.', ''),
                    'isDisplayOnlyCurrency' => $isDisplayOnlyCurrency,
                    'displayTotalAmount' => $toDisplay($order->total_amount),
                    'displayShippingCost' => $toDisplay($order->shipping_cost),
                    // New: shipping after a shipping_discount / free_shipping coupon (0 with free shipping).
                    'shippingCostAfterDiscount' => \App\Support\OrderMoney::like($couponShipping['shippingCostAfterDiscount'], $moneyDecimals),
                    // New: the applied coupon's discount type, null without a coupon.
                    'couponType' => $couponShipping['couponType'],
                    'createdAt' => $order->created_at,
                    'updatedAt' => $order->updated_at,
                    // ISO-8601 (with offset), the same keys on every order endpoint.
                    'createdAtIso' => \App\Support\StorefrontOrderAccess::iso($order->created_at),
                    'updatedAtIso' => \App\Support\StorefrontOrderAccess::iso($order->updated_at),
                    'shippedAtIso' => \App\Support\StorefrontOrderAccess::iso($order->shipped_at),

                    // Order table JSON column.
                    'billingAddress' => $order->billing_address
                        ?: $this->billingAddressSnapshot($order->billingInformation),

                    'paymentMethod' => app(\App\Services\OrderPaymentMethodDetails::class)->forOrder(
                        (int) $storeId,
                        $order->billingInformation?->payment_method,
                        $order->currency_code,
                        $order->billingInformation?->country,
                        orderPlaced: true
                    ),

                    'customer' => $order->customer ? [
                        'id' => $order->customer->id,
                        'storeId' => $order->customer->store_id,
                        'firstName' => $order->customer->first_name,
                        'lastName' => $order->customer->last_name,
                        'companyName' => $order->customer->company_name,
                        'email' => $order->customer->email,
                        'customerGroup' => $order->customer->customer_group,
                        'phone' => $order->customer->phone,
                        'storeCredit' => $order->customer->store_credit,
                        'receiveReviewEmails' => (bool) $order->customer->receive_review_emails,
                        'forcePasswordReset' => (bool) $order->customer->force_password_reset,
                        'taxExemptCode' => $order->customer->tax_exempt_code,
                        'country' => $order->customer->country,
                        'addressLine1' => $order->customer->address_line_1,
                        'addressLine2' => $order->customer->address_line_2,
                        'state' => $order->customer->state,
                        'createdAt' => $order->customer->created_at,
                        'updatedAt' => $order->customer->updated_at,
                    ] : null,

                    'products' => $order->items
                        ->filter(fn ($item) => $item->product)
                        ->map(function ($item) use ($order, $toDisplay) {

                            $override = \App\Models\OrderCartItemProduct::query()
                                ->where('order_id', $order->id)
                                ->where('product_id', $item->product_id)
                                ->latest('id')
                                ->first();

                            $qty = $override ? $override->qty : $item->quantity;
                            $price = $override ? $override->price : $item->price;

                            // Catalog fields without merchant-only data (cost price, tax setup).
                            $product = \App\Http\Resources\StorefrontOrderResource::sanitizeProduct(
                                (new ProductResource($item->product))->toArray(request())
                            );

                            $product['quantity'] = $qty;
                            $product['price'] = $price;
                            $product['displayPrice'] = $toDisplay($price);

                            // New: as when the order was placed or last edited.
                            return array_merge($product, \App\Support\OrderBackorder::line($item), \App\Support\OrderItemChoices::line($item));
                        })->values(),

                ],
            ]);

        } catch (\Illuminate\Validation\ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {

            \Illuminate\Support\Facades\Log::error('Order detail retrieval failed', [
                'orderId' => $request->input('orderId'),
                'storeId' => current_store_id(),
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'status' => false,
                'message' => 'Failed to retrieve order.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }


    public function show(Request $request, $id)
    {
        try {
            $storeId = current_store_id();

            if (!$storeId) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Store not found or unauthorized.',
                ], 403);
            }

            $isStorefront = $request->is('api/web/*');

            $orderQuery = Order::query()
                ->with([
                    'items' => function ($q) {
                        $q->select('id', 'order_id', 'product_id', 'quantity', 'price', ...\App\Services\StockPolicy::orderItemColumns(), ...\App\Support\OrderItemChoices::columns())
                            ->with([
                                'product' => function ($p) {
                                    $p->with([
                                        'images',
                                        'brand',
                                        'categories:id',
                                    ]);
                                }
                            ]);
                    },
                    'customer',
                    'billingInformation',
                    'notes:id,order_id,note',
                    'payment',
                    'shipment:id,order_id,tracking_number,tracking_carrie,date_shipped,shipping_method,shipped_by,packing_slip_note',
                    'manualDiscounts:id,order_id,discount_amount',
                    \App\Services\OrderFulfillment::itemsReady() ? 'shipments.items' : 'shipments',
                ])
                ->withCount('messages')
                ->where('store_id', $storeId);

            // Storefront (/web, auth:sanctum): always the signed-in shopper's
            // own orders in this store, whatever their role. A token of
            // another store's user matches nothing. (The former guest/session
            // branch could never run behind auth:sanctum.) Dashboard: store
            // membership + all_orders are enforced by the route middleware.
            if ($isStorefront) {
                $user = \App\Support\StorefrontOrderAccess::shopper($request, $storeId);
                $orderQuery->where('user_id', (int) optional($user)->id);
            }

            if (!$isStorefront) {
                $this->includeArchived($orderQuery);
            }

            // Shared by drafts (internal id) and placed orders (order number).
            $order = $this->findSharedOrder($request, $orderQuery, $id);
            if ($order instanceof \Illuminate\Http\JsonResponse) {
                return $order;
            }

            return response()->json([
                'status'  => true,
                'message' => 'Order detail retrieved successfully',
                // Storefront: without merchant-only fields (staff notes, IP,
                // payment internals, product cost price, ...).
                'data'    => $isStorefront
                    ? new \App\Http\Resources\StorefrontOrderResource($order)
                    : self::withCouponId((new OrderResource($order))->resolve($request), $order),
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Order not found or access denied',
            ], 404);
        } catch (\Exception $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Failed to retrieve order detail',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Dashboard order detail: adds couponId (the store's coupon with the
     * order's couponCode, null without one) right after couponCode. Other
     * keys are unchanged.
     */
    private static function withCouponId(array $data, Order $order): array
    {
        $couponId = null;
        if (!empty($order->coupon_code)) {
            $couponId = CouponCode::query()
                ->where('store_id', $order->store_id)
                ->where('couponCode', $order->coupon_code)
                ->orderByDesc('id')
                ->value('id');
        }

        $result = [];
        foreach ($data as $key => $value) {
            $result[$key] = $value;
            if ($key === 'couponCode') {
                $result['couponId'] = $couponId !== null ? (int) $couponId : null;
            }
        }
        if (!array_key_exists('couponId', $result)) {
            $result['couponId'] = $couponId !== null ? (int) $couponId : null;
        }

        return $result;
    }

   public function showByOrderId(Request $request)
    {
        try {
            $storeId = current_store_id();
            // Behind auth:sanctum: the signed-in shopper of this store (the
            // former guest/session branch could never run). A token of
            // another store's user matches nothing.
            $user = \App\Support\StorefrontOrderAccess::shopper($request, $storeId);
            // orderId (or orderNumber) is the public order number.
            $orderId = $request->input('orderId', $request->input('orderNumber'));

            $orderQuery = Order::with(['items.product.images', 'customer', 'billingInformation'])
                ->whereOrderNumber($orderId)
                ->where('store_id', $storeId)
                ->where('user_id', (int) optional($user)->id);

            $order = $orderQuery->firstOrFail();
            $customer = $order->customer;

            // ===== ORDER CALCULATION MATCH =====
            $calculation = \App\Models\OrderCalculation::where('order_id', $order->order_number)
                ->where('store_id', current_store_id())
                ->latest()
                ->first();
            // ===================================

            // Group order items by destination (if you have multiple destinations, else single)
            $shippingDestinations = $order->items
                ->groupBy(fn($item) => $item->destination_id ?? 0)
                ->map(function ($items, $key) use ($order, $customer) {
                    $billing = $order->billingInformation;
                    return [
                        "address" => [
                            "firstName" => $billing->first_name ?? null,
                            "lastName" => $billing->last_name ?? null,
                            "phone" => $billing->phone ?? null,
                            "companyName" => $billing->company_name ?? null,
                            "addressLine1" => $billing->address_line_1 ?? null,
                            "addressLine2" => $billing->address_line_2 ?? null,
                            "city" => $billing->city ?? null,
                            "state" => $billing->state ?? null,
                            "zip" => $billing->zip ?? null,
                            "country" => $billing->country ?? null,
                            "email" => $billing->email ?? $customer->email ?? null
                        ],
                        "products" => $items->map(fn($item) => [
                            'productId' => $item->product_id,
                            'quantity' => $item->quantity,
                            'price' => $item->price
                        ])->values()
                    ];
                })->values();

            // shippingCostAfterDiscount: shipping after a shipping coupon.
            $couponShipping = \App\Support\OrderCouponShipping::display(
                $order,
                \App\Support\OrderCouponShipping::couponType($order, (int) $order->store_id)
            );

            // Money values at the order currency's configured precision.
            $moneyDecimals = \App\Support\OrderMoney::decimalsFor($order);

            // Build order response
            $orderResponse = [
                // Public order id (the order number), never the internal orders.id.
                "id" => $order->public_id,
                "orderNumber" => $order->order_number,
                "status" => ucfirst($order->status),
                "shippingCost" => \App\Support\OrderMoney::like($order->shipping_cost, $moneyDecimals),
                // shippingCost split into shipping and handling fee, as OrderResource returns it.
                ...\App\Support\OrderShippingCharges::for($order),
                // New: shipping after a shipping_discount / free_shipping coupon (0 with free shipping).
                "shippingCostAfterDiscount" => \App\Support\OrderMoney::like($couponShipping['shippingCostAfterDiscount'], $moneyDecimals),
                // New: the applied coupon's discount type, null without a coupon.
                "couponType" => $couponShipping['couponType'],
                "comments" => $order->comments,
                // New: message shown when the order has units on backorder, else null.
                "backorderShippingExpectationMessage" => $order->backorder_shipping_expectation_message,
                // Merchant-only: never sent to the storefront.
                "staffNotes" => null,
                "isDraft" => $order->is_draft,
                "totalAmount" => \App\Support\OrderMoney::like($order->total_amount, $moneyDecimals),
                // The order's current total: the checkout calculation is kept
                // only while it still is that total (an order edited or
                // created by staff no longer matches it).
                "amountDecimal" => \App\Support\OrderMoney::currentTotal($order, $calculation?->amount_decimal),
                'currencyCode' => $order->currency_code,
                'currencySymbol' => $order->currency_symbol,
                'exchangeRate' => $order->exchange_rate,
                "trackingNumber" => $order->tracking_number,
                "carrierCode" => $order->shipping_provider,
                "carrierName" => $order->shipping_provider,
                "shippedAt" => $order->shipped_at,
                'discountAmount'     => \App\Support\OrderMoney::like($order->discountAmount, $moneyDecimals),
                'couponCode'         => $order->coupon_code,
                'manualDiscount' => $order->manual_discount !== null
                    ? round((float) $order->manual_discount, $moneyDecimals)
                    : 0,
                "customerId" => $customer->id ?? null,
                "customerGroup" => $customer->customer_group ?? null,
                "receiveOffers" => $customer->receive_review_emails ?? null,
                "customer" => $customer
                    ? \App\Http\Resources\StorefrontOrderResource::sanitizeCustomer((new CustomerResource($customer))->resolve($request))
                    : null,
                "createdAtIso" => \App\Support\StorefrontOrderAccess::iso($order->created_at),
                "updatedAtIso" => \App\Support\StorefrontOrderAccess::iso($order->updated_at),
                "shippedAtIso" => \App\Support\StorefrontOrderAccess::iso($order->shipped_at),
                // New: the billing address (Bill To). billingInformation is the
                // shipping address and the order's payment/shipping methods.
                "billingAddress" => \App\Http\Resources\OrderResource::billingAddressOf($order),
                "billingInformation" => [
                    "firstName" => $order->billingInformation->first_name ?? null,
                    "lastName" => $order->billingInformation->last_name ?? null,
                    "phone" => $order->billingInformation->phone ?? null,
                    "companyName" => $order->billingInformation->company_name ?? null,
                    "addressLine1" => $order->billingInformation->address_line_1 ?? null,
                    "addressLine2" => $order->billingInformation->address_line_2 ?? null,
                    "city" => $order->billingInformation->city ?? null,
                    "state" => $order->billingInformation->state ?? null,
                    "zip" => $order->billingInformation->zip ?? null,
                    "country" => $order->billingInformation->country ?? null,
                    "email" => $order->billingInformation->email ?? $customer->email ?? null,
                    "paymentMethod" => $order->billingInformation->payment_method ?? null,
                    "shippingMethod" => $order->billingInformation->shipping_method ?? null,
                    "shippingData"   => $order->billingInformation->shipping_data['display_name'] ?? null,
                ],
                "paymentMethod" => [
                    "method" => $order->billingInformation->payment_method ?? null,
                    "cardType" => $order->billingInformation->card_type ?? null,
                    "cardholderName" => $order->billingInformation->cardholder_name ?? null,
                    "creditCardNo" => $order->billingInformation->credit_card_no ?? null,
                    "ccv2Value" => $order->billingInformation->ccv2_value ?? null,
                    "expirationMonth" => $order->billingInformation->expiration_month ?? null,
                    "expirationYear" => $order->billingInformation->expiration_year ?? null,
                    "emailInvoice" => $order->billingInformation->email_invoice ?? null
                ],
                // Items whose product was deleted are skipped (they used to
                // fail the whole response); merchant-only catalog fields removed.
                "products" => $order->items
                    ->filter(fn ($item) => $item->product)
                    ->map(fn ($item) => array_merge(
                        \App\Http\Resources\StorefrontOrderResource::sanitizeProduct(
                            (new ProductListResource($item->product))->resolve($request)
                        ),
                        // New: as when the order was placed or last edited.
                        \App\Support\OrderBackorder::line($item),
                        \App\Support\OrderItemChoices::line($item)
                    ))
                    ->values(),
                "shippingDestinations" => $shippingDestinations,
                "shippingMethod" => [
                    "provider" => $order->shipping_provider,
                    "cost" => $order->shipping_cost,
                    "method" => $order->shipping_method
                ]
            ];

            return response()->json([
                'status' => true,
                'message' => 'Order detail retrieved successfully',
                'order' => [$orderResponse]
            ]);
        } catch (ModelNotFoundException $e) {
            // 404 (was 200 with status:false); same body.
            return response()->json([
                'status' => false,
                'message' => 'Order not found or access denied',
            ], 404);
        } catch (Exception $e) {
            return response()->json([
                'status' => false,
                'message' => 'Failed to retrieve order detail',
                'error' => $e->getMessage(),
            ], 500);
        }
    }


    public function myOrdersList(Request $request)
    {
        try {
            $storeId = current_store_id();

            // The signed-in shopper of this store; another store's token is
            // treated like no token.
            $user = \App\Support\StorefrontOrderAccess::shopper($request, $storeId);
            if (!$user) {
                return response()->json([
                    'status' => false,
                    'message' => 'User not authenticated.'
                ], 401);
            }

            $orders = Order::where('user_id', $user->id)
                ->where('store_id', $storeId)
                ->where('is_draft', 0)
                ->select('id', 'store_id', 'is_draft', 'order_number', 'created_at', 'total_amount', 'currency_code', 'currency_symbol')
                ->latest()
                ->get();

            // Amounts are stored in the order's own currency; format them with
            // that currency (one settings lookup per currency code).
            $formats = [];

            $orders = $orders->map(function ($order) use (&$formats) {
                    $fmtKey = $order->currency_code . '|' . $order->currency_symbol;
                    $formats[$fmtKey] ??= \App\Services\TransactionalEmailContext::currencyFormat($order);

                    return [
                        'id'           => $order->public_id,
                        'orderNumber'  => $order->order_number,
                        // Store-local date in the store's date format.
                        'createdAt'    => \App\Support\StoreFormat::date($order->created_at, $order->store_id),
                        'createdAtIso' => \App\Support\StorefrontOrderAccess::iso($order->created_at),
                        'totalAmount'  => \App\Support\OrderMoney::like($order->total_amount, \App\Support\OrderMoney::decimalsFor($order)),
                        'label'        => 'Order #' . $order->order_number . ' - Placed on ' . \App\Support\StoreFormat::date($order->created_at, $order->store_id) . ' for ' . \App\Services\TransactionalEmailContext::money($order->total_amount, $formats[$fmtKey]),
                    ];
                });

            return response()->json([
                'status' => true,
                'message' => 'Orders retrieved successfully.',
                'data' => $orders,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    // public function show(Request $request, $id)
    // {
    //     try {
    //         $user = auth('sanctum')->user();
    //         $sessionId = $request->header('X-Session-ID') ?? session()->getId();

    //         $order = Order::with(['items.product.images', 'customer', 'billingInformation'])
    //             ->where('id', $id)
    //             ->where('store_id', current_store_id());

    //         $isAdmin = $user && (int)($user->userRole ?? 0) === 1;

    //         if (!$isAdmin) {
    //             $order->when($user, fn ($q) => $q->where('user_id', $user->id))
    //                   ->when(!$user, fn ($q) => $q->where('session_id', $sessionId));
    //         }

    //         $order = $order->firstOrFail();

    //         return response()->json([
    //             'status' => true,
    //             'message' => 'Order detail retrieved successfully',
    //             'data' => new OrderResource($order),
    //         ]);
    //     } catch (ModelNotFoundException $e) {
    //         return response()->json([
    //             'status' => false,
    //             'message' => 'Order not found or access denied',
    //         ], 200);
    //     } catch (Exception $e) {
    //         return response()->json([
    //             'status' => false,
    //             'message' => 'Failed to retrieve order detail',
    //             'error' => $e->getMessage(),
    //         ], 500);
    //     }
    // }

    // public function store(Request $request)
    // {
    //     try {
    //         $validated = $request->validate([
    //             'firstName'      => 'required|string|max:255',
    //             'lastName'       => 'required|string|max:255',
    //             'companyName'    => 'nullable|string|max:255',
    //             'email'          => 'required|email',
    //             'phone'          => 'nullable|string|max:20',
    //             'addressLine1'   => 'required|string|max:255',
    //             'addressLine2'   => 'nullable|string|max:255',
    //             'city'           => 'nullable|string|max:100',
    //             'state'          => 'nullable|string|max:100',
    //             'zip'            => 'nullable|string|max:20',
    //             'country'        => 'nullable|string|max:100',
    //             'paymentMethod'  => 'required|string|max:100',
    //             'shippingMethod' => 'required|string|max:100',
    //             'shippingCost'   => 'required|numeric',
    //             'comments'       => 'nullable|string|max:1000',
    //         ]);

    //         $user = auth('sanctum')->user();
    //         $sessionId = $request->header('X-Session-ID') ?? session()->getId();

    //         $cartItems = Cart::with('product')
    //             ->when($user, fn ($q) => $q->where('user_id', $user->id))
    //             ->when(!$user, fn ($q) => $q->where('session_id', $sessionId))
    //             ->get();

    //         if ($cartItems->isEmpty()) {
    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'Cart is empty.',
    //             ], 400);
    //         }

    //         $cartTotal = $cartItems->sum(fn ($item) => optional($item->product)->price * $item->quantity);
    //         $shippingCost = $validated['shippingCost'];
    //         $totalAmount  = $cartTotal + $shippingCost;

    //         // Save billing info
    //         $billing = $this->saveBillingInformation([
    //             'first_name'      => $validated['firstName'],
    //             'last_name'       => $validated['lastName'],
    //             'company_name'    => $validated['companyName'] ?? null,
    //             'email'           => $validated['email'],
    //             'phone'           => $validated['phone'] ?? null,
    //             'address_line_1'  => $validated['addressLine1'],
    //             'address_line_2'  => $validated['addressLine2'] ?? null,
    //             'city'            => $validated['city'] ?? null,
    //             'state'           => $validated['state'] ?? null,
    //             'zip'             => $validated['zip'] ?? null,
    //             'country'         => $validated['country'] ?? null,
    //             'payment_method'  => $validated['paymentMethod'],
    //             'shipping_method' => $validated['shippingMethod'],
    //         ], $user);

    //         // Create order
    //         $order = Order::create([
    //             'store_id'               => current_store_id(),
    //             'user_id'                => $user?->id,
    //             'session_id'             => $user ? null : $sessionId,
    //             'order_number'           => 'ORD-' . strtoupper(Str::random(8)),
    //             'billing_information_id' => $billing->id,
    //             'status'                 => 'Pending',
    //             'shipping_cost'          => $shippingCost,
    //             'comments'               => $validated['comments'] ?? null,
    //             'total_amount'           => $totalAmount,
    //         ]);

    //         // Items
    //         foreach ($cartItems as $item) {
    //             if (!$item->product) continue;

    //             $order->items()->create([
    //                 'store_id'   => current_store_id(),
    //                 'product_id' => $item->product_id,
    //                 'quantity'   => $item->quantity,
    //                 'price'      => $item->product->price,
    //             ]);
    //             $product = $item->product;
    //             $product->increment('sold_count', $item->quantity);
    //         }

    //         // Clear cart
    //         Cart::when($user, fn ($q) => $q->where('user_id', $user->id))
    //             ->when(!$user, fn ($q) => $q->where('session_id', $sessionId))
    //             ->delete();

    //         return response()->json([
    //             'status'  => true,
    //             'message' => 'Order placed successfully.',
    //             'data'    => new OrderResource($order->load('items.product.images', 'billingInformation','customer')),
    //         ]);
    //     } catch (ValidationException $e) {
    //         return response()->json([
    //             'status'  => false,
    //             'message' => 'Validation failed.',
    //             'errors'  => $e->errors(),
    //         ], 422);
    //     } catch (\Exception $e) {
    //         return response()->json([
    //             'status'  => false,
    //             'message' => 'Order creation failed.',
    //             'error'   => $e->getMessage(),
    //         ], 500);
    //     }
    // }

    // public function update(Request $request, $id)
    // {
    //     try {
    //         $order = Order::with('billingInformation')
    //             ->where('id', $id)
    //             ->where('store_id', current_store_id())
    //             ->firstOrFail();

    //         // Updatable fields on orders table only
    //         $orderFields = [
    //             'shipping_cost',
    //             'total_amount',
    //             'coupon_code',
    //             'comments',
    //             'staff_notes',
    //             'status',
    //             'is_draft',
    //             'channel',
    //             'fulfillment_source',
    //             'tracking_number',
    //             'tracking_carrier_code',
    //             'tracking_carrier_name',
    //             'shipped_at',
    //         ];

    //         foreach ($orderFields as $field) {
    //             if ($request->has($field)) {
    //                 $order->{$field} = $request->input($field);
    //             }
    //         }

    //         // Updatable fields that are now in billing_information
    //         $billing = $order->billingInformation;
    //         if ($billing) {
    //             $billingMap = [
    //                 'first_name'      => ['first_name', 'firstName'],
    //                 'last_name'       => ['last_name', 'lastName'],
    //                 'company_name'    => ['company_name', 'companyName'],
    //                 'email'           => ['email'],
    //                 'phone'           => ['phone'],
    //                 'address_line_1'  => ['address_line_1', 'addressLine1'],
    //                 'address_line_2'  => ['address_line_2', 'addressLine2'],
    //                 'city'            => ['city'],
    //                 'state'           => ['state'],
    //                 'zip'             => ['zip'],
    //                 'country'         => ['country'],
    //                 'payment_method'  => ['payment_method', 'paymentMethod'],
    //                 'shipping_method' => ['shipping_method', 'shippingMethod'],
    //             ];

    //             foreach ($billingMap as $column => $aliases) {
    //                 foreach ($aliases as $key) {
    //                     if ($request->has($key)) {
    //                         $billing->{$column} = $request->input($key);
    //                         break;
    //                     }
    //                 }
    //             }

    //             $billing->save();
    //         }

    //         $order->save();

    //         return response()->json([
    //             'status'  => true,
    //             'message' => 'Order updated successfully.',
    //             'data'    => new OrderResource($order->fresh()->load('items.product.images', 'billingInformation','customer')),
    //         ]);
    //     } catch (ModelNotFoundException $e) {
    //         return response()->json([
    //             'status'  => false,
    //             'message' => 'Order not found or unauthorized.',
    //         ], 404);
    //     } catch (\Exception $e) {
    //         return response()->json([
    //             'status'  => false,
    //             'message' => 'Order update failed.',
    //             'error'   => $e->getMessage(),
    //         ], 500);
    //     }
    // }

    // public function store(Request $request)
    // {
    //     try {
    //         $validated = $request->validate([
    //             'orderId'        => 'nullable|integer|exists:orders,id',
    //             'userType'       => 'nullable|string|max:100',
    //             'deviceType'     => 'nullable|string|max:1000',
    //             'firstName'      => 'required_if:isMultiAddress,false|string|max:255',
    //             'lastName'       => 'required_if:isMultiAddress,false|string|max:255',
    //             'companyName'    => 'nullable|string|max:255',
    //             'email'          => 'required|email',
    //             'phone'          => 'nullable|string|max:20',
    //             'addressLine1'   => 'required_if:isMultiAddress,false|string|max:255',
    //             'addressLine2'   => 'nullable|string|max:255',
    //             'city'           => 'nullable|string|max:100',
    //             'state'          => 'nullable|string|max:100',
    //             'zip'            => 'nullable|string|max:20',
    //             'country'        => 'nullable|string|max:100',
    //             'newsletter'     => 'nullable|boolean',
    //             'paymentMethod'  => 'required|string|max:100',
    //             'shippingMethod' => 'nullable|string|max:100',
    //             'shippingCost'   => 'nullable|numeric',
    //             'shippingData'   => 'nullable',
    //             'comments'       => 'nullable|string|max:1000',
    //             'discountAmount' => 'nullable|numeric',
    //             'manualDiscount' => 'nullable|numeric',
    //             'paymentIntentId' => 'required|string',
    //             'coupon'         => 'nullable|array',
    //             'coupon.id'      => 'required_with:coupon|integer',
    //             'coupon.couponCode' => 'required_with:coupon|string',
    //             'isMultiAddress' => 'required|boolean',
    //             'ipAddress'      => 'nullable|string|max:45',
    //             'orderPlaceCountry' => 'nullable|string|max:45',
    //             'isSaveAddressForShipping' => 'nullable|boolean',
    //             'isSaveAddressForBilling'  => 'nullable|boolean',
    //             'billingSame'    => 'nullable|boolean',
    //             'amount'         => 'required|integer',
    //             'currency'       => 'nullable|string|size:3',
    //             'selectedCurrency' => 'required|array',
    //             'selectedCurrency.id' => 'required|integer',
    //             'selectedCurrency.exchangeRate' => 'required|numeric',

    //             'method_id'      => 'nullable|integer',
    //             'service_type'   => 'nullable|string',
    //             'destination'    => 'required_with:method_id|array',
    //             'destination.country_code' => 'required_with:destination|string|size:2',
    //             'destination.state'        => 'nullable|string|max:255',
    //             'destination.city'         => 'nullable|string|max:255',
    //             'destination.postal_code'  => 'nullable|string|max:50',

    //             'destinations'   => 'required_if:isMultiAddress,true|array|min:1',
    //             'destinations.*.firstName'      => 'required|string|max:255',
    //             'destinations.*.lastName'       => 'required|string|max:255',
    //             'destinations.*.companyName'    => 'nullable|string|max:255',
    //             'destinations.*.phone'          => 'nullable|string|max:20',
    //             'destinations.*.addressLine1'   => 'required|string|max:255',
    //             'destinations.*.addressLine2'   => 'nullable|string|max:255',
    //             'destinations.*.city'           => 'required|string|max:100',
    //             'destinations.*.state'          => 'required|string|max:100',
    //             'destinations.*.zip'            => 'required|string|max:20',
    //             'destinations.*.country'        => 'required|string|max:100',
    //             'destinations.*.shippingMethod' => 'required',
    //             'destinations.*.shippingCost'   => 'required|numeric',
    //             'destinations.*.shippingData'   => 'nullable',
    //             'destinations.*.products'       => 'required|array|min:1',
    //             'destinations.*.products.*.product_id' => 'required|integer|exists:products,id',
    //             'destinations.*.products.*.quantity'   => 'required|integer|min:1',
    //             'products'       => 'required_if:isMultiAddress,false|array|min:1',
    //             'products.*.product_id' => 'required|integer|exists:products,id',
    //             'products.*.quantity'   => 'required|integer|min:1',
    //         ]);

    //         $storeId = current_store_id();
    //         if (!$storeId) {
    //             return response()->json(['status' => false, 'message' => 'Store not selected'], 400);
    //         }

    //         // ===== CURRENCY FETCH =====
    //         $currencyId = $request->input('selectedCurrency.id');
    //         $currency = \App\Models\Currency::where('store_id', $storeId)
    //             ->where('id', $currencyId)
    //             ->where('enabled', true)
    //             ->first();

    //         if (!$currency) {
    //             return response()->json(['status' => false, 'message' => 'Currency not found'], 404);
    //         }

    //         $exchangeRate = (float) $currency->exchange_rate;
    //         $currencyCode = $currency->code;
    //         $currencySymbol = $currency->symbol;

    //         // ===== COUPON FETCH =====
    //         $discount = 0;
    //         $couponCode = null;

    //         if (!empty($validated['coupon'])) {
    //             $coupon = \App\Models\CouponCode::where('store_id', $storeId)
    //                 ->where('id', $validated['coupon']['id'])
    //                 ->where('couponCode', $validated['coupon']['couponCode'])
    //                 ->where('enabled', true)
    //                 ->first();

    //             if (!$coupon) {
    //                 return response()->json(['status' => false, 'message' => 'Invalid coupon'], 404);
    //             }

    //             $discount = (float) $coupon->discountAmount;
    //             $couponCode = $coupon->couponCode;
    //         }

    //         $manualDiscount = $validated['manualDiscount'] ?? 0;
    //         $isMulti = $validated['isMultiAddress'];
    //         $frontendAmount = (int) $request->input('amount', 0);

    //         $calculatedTotal = 0;
    //         $matchedRate = null;
    //         $shippingCost = $validated['shippingCost'] ?? 0;
    //         $shippingMethod = $validated['shippingMethod'] ?? null;
    //         $shippingDataToSave = $validated['shippingData'] ?? null;

    //         // Converted discount (coupon only)
    //         $convertedDiscount = round($discount * $exchangeRate, 6);

    //         // ===== AMOUNT VERIFICATION =====
    //         if (!$isMulti) {
    //             $totalWeight = 0;
    //             $itemCount = 0;
    //             $baseOrderTotal = 0;

    //             foreach ($validated['products'] as $item) {
    //                 $product = Product::where('store_id', $storeId)->find($item['product_id']);
    //                 if ($product) {
    //                     $convertedPrice = round($product->price * $exchangeRate, 6);
    //                     $calculatedTotal += $convertedPrice * $item['quantity'];

    //                     $salePrice = $product->getAttribute('sale_price');
    //                     $normalPrice = $product->getAttribute('price');
    //                     $unitPrice = $salePrice !== null ? (float) $salePrice : (float) ($normalPrice ?? 0);
    //                     $baseOrderTotal += $unitPrice * $item['quantity'];

    //                     $productWeight = (float) ($product->getAttribute('weight') ?? 0);
    //                     $dimensions = $product->dimensions;
    //                     if (is_string($dimensions)) {
    //                         $decoded = json_decode($dimensions, true);
    //                         $dimensions = (json_last_error() === JSON_ERROR_NONE) ? $decoded : [];
    //                     }
    //                     if (!is_array($dimensions)) $dimensions = [];
    //                     $dimensionWeight = (float) ($dimensions['weight'] ?? 0);
    //                     $weightUsed = $productWeight > 0 ? $productWeight : $dimensionWeight;
    //                     $totalWeight += $weightUsed * $item['quantity'];
    //                     $itemCount += $item['quantity'];
    //                 }
    //             }

    //             if (!empty($validated['method_id']) && !empty($validated['destination'])) {
    //                 $packageInfo = [
    //                     'total_weight'  => round($totalWeight, 2),
    //                     'weight_unit'   => 'LB',
    //                     'order_total'   => round($baseOrderTotal, 2),
    //                     'item_count'    => $itemCount,
    //                     'package_value' => 0,
    //                 ];

    //                 $shippingRateService = app(\App\Services\FedEx\ShippingRateService::class);
    //                 $ratesResponse = $shippingRateService->getCheckoutShippingRates(
    //                     $validated['destination'],
    //                     $packageInfo,
    //                     $storeId,
    //                     null,
    //                     $currency->code
    //                 );

    //                 $rates = $ratesResponse['rates'] ?? [];
    //                 foreach ($rates as $rate) {
    //                     if ((int) $rate['method_id'] === (int) $validated['method_id']) {
    //                         if (!empty($validated['service_type'])) {
    //                             if (($rate['service_type'] ?? '') === $validated['service_type']) {
    //                                 $matchedRate = $rate;
    //                                 break;
    //                             }
    //                         } else {
    //                             $matchedRate = $rate;
    //                             break;
    //                         }
    //                     }
    //                 }

    //                 if ($matchedRate) {
    //                     $shippingCost = (float) $matchedRate['total_charge'];
    //                     $shippingMethod = $matchedRate['service_type'] ?? $shippingMethod;
    //                     $shippingDataToSave = $matchedRate['display_name'] ?? $shippingMethod;
    //                 }
    //             }

    //             $calculatedTotal += $shippingCost;
    //             $calculatedTotal -= $convertedDiscount;
    //             $calculatedTotal -= round($manualDiscount * $exchangeRate, 6);
    //         } else {
    //             foreach ($validated['destinations'] as $dest) {
    //                 foreach ($dest['products'] as $item) {
    //                     $product = Product::where('store_id', $storeId)->find($item['product_id']);
    //                     if ($product) {
    //                         $convertedPrice = round($product->price * $exchangeRate, 6);
    //                         $calculatedTotal += $convertedPrice * $item['quantity'];
    //                     }
    //                 }
    //                 $calculatedTotal += ($dest['shippingCost'] ?? 0);
    //             }
    //             $calculatedTotal -= $convertedDiscount;
    //             $calculatedTotal -= round($manualDiscount * $exchangeRate, 6);
    //         }

    //         if ($calculatedTotal < 0) $calculatedTotal = 0;

    //         $calculatedCents = (int) round($calculatedTotal * 100);

    //         if (abs($calculatedCents - $frontendAmount) > 1) {
    //             return response()->json([
    //                 'status'     => false,
    //                 'message'    => 'Amount mismatch. Order cannot be placed.',
    //                 'calculated' => $calculatedCents,
    //                 'received'   => $frontendAmount,
    //             ], 422);
    //         }

    //         $totalAmountFromPayload = $frontendAmount / 100;
    //         // ===== AMOUNT VERIFICATION END =====

    //         // ===== BAQI PURA ORIGINAL FLOW =====

    //         $orderEmail = strtolower(trim($validated['email']));
    //         $currentUser = $request->user('sanctum') ?? auth('sanctum')->user();

    //         if (!$currentUser && $request->bearerToken()) {
    //             $sanctumToken = \Laravel\Sanctum\PersonalAccessToken::findToken($request->bearerToken());
    //             $currentUser = $sanctumToken?->tokenable;
    //         }

    //         $currentQuoteToken = null;
    //         $existingDraft = null;

    //         if ($currentUser) {
    //             $sessionId = null;
    //             $currentQuoteToken = $this->cartContext->getCurrentQuoteToken($storeId, $currentUser, $sessionId);

    //             if ($currentQuoteToken) {
    //                 try {
    //                     $quotePayload = $this->draftQuote->decode($currentQuoteToken);
    //                 } catch (\Exception $e) {
    //                     return response()->json(['status' => false, 'message' => 'Current draft context is invalid or expired.'], 401);
    //                 }

    //                 $tokenStoreId = (int) ($quotePayload['store_id'] ?? 0);
    //                 $tokenOrderId = (int) ($quotePayload['order_id'] ?? 0);
    //                 $tokenUserId  = (int) ($quotePayload['user_id'] ?? 0);

    //                 if ($tokenStoreId !== (int) $storeId || $tokenUserId !== (int) $currentUser->id) {
    //                     return response()->json(['status' => false, 'message' => 'Draft context does not belong to the authenticated user.'], 403);
    //                 }

    //                 if ($tokenOrderId > 0) {
    //                     $existingDraft = Order::query()
    //                         ->where('id', $tokenOrderId)
    //                         ->where('store_id', $storeId)
    //                         ->where('user_id', $currentUser->id)
    //                         ->where('is_draft', 1)
    //                         ->first();

    //                     if (!$existingDraft) {
    //                         return response()->json(['status' => false, 'message' => 'Draft order not found.'], 404);
    //                     }
    //                 }

    //                 if ($existingDraft) {
    //                     $hasActiveDraftItems = Cart::query()
    //                         ->where('store_id', $storeId)
    //                         ->where('user_id', $currentUser->id)
    //                         ->where('quote_token', $currentQuoteToken)
    //                         ->where('isdraftcart', 1)
    //                         ->exists();

    //                     if (!$hasActiveDraftItems) {
    //                         $this->cartContext->setNormalCart($storeId, $currentUser, null);
    //                         return response()->json(['status' => false, 'message' => 'Draft cart is empty.'], 404);
    //                     }
    //                 }
    //             }
    //         }

    //         $resolvePrice = function (int $productId, $fallbackPrice) use ($existingDraft) {
    //             if ($existingDraft) {
    //                 $row = \App\Models\OrderCartItemProduct::query()
    //                     ->where('order_id', $existingDraft->id)
    //                     ->where('product_id', $productId)
    //                     ->latest('id')
    //                     ->first();
    //                 if ($row) return (float) $row->price;
    //             }
    //             return (float) $fallbackPrice;
    //         };

    //         $existingPayment = Payment::where('stripe_session_id', $validated['paymentIntentId'])->first();
    //         if ($existingPayment) {
    //             if ($existingPayment->payment_status === 'completed') {
    //                 $order = Order::with('items.product.images', 'billingInformation', 'customer')->find($existingPayment->order_id);
    //                 return response()->json(['status' => true, 'message' => 'Order already placed successfully.', 'data' => new OrderResource($order)]);
    //             }
    //             return response()->json(['status' => false, 'message' => 'This payment is already being processed.'], 409);
    //         }

    //         Stripe::setApiKey(config('services.stripe.secret'));
    //         try {
    //             $stripeIntent = PaymentIntent::retrieve($validated['paymentIntentId']);
    //         } catch (\Exception $stripeException) {
    //             return response()->json(['status' => false, 'message' => 'Unable to verify payment with Stripe.'], 422);
    //         }

    //         if ($stripeIntent->status !== 'requires_capture') {
    //             return response()->json(['status' => false, 'message' => 'Payment has not been authorized.', 'payment_status' => $stripeIntent->status], 422);
    //         }

    //         $user = auth('sanctum')->user();
    //         $customer = null;
    //         $isGuest = false;

    //         if ($user) {
    //             $customer = $user->customer;
    //         } else {
    //             $user = User::where('email', $validated['email'])->where('userRole', 2)->where('store_id', $storeId)->first();
    //             if (!$user) $isGuest = true;
    //         }

    //         if ($user && !$customer) $customer = $user->customer;

    //         if (!$customer) {
    //             $primary = $validated['isMultiAddress'] ? $validated['destinations'][0] : $validated;
    //             $customer = Customer::create([
    //                 'store_id'       => $storeId,
    //                 'first_name'     => $primary['firstName'] ?? '',
    //                 'last_name'      => $primary['lastName'] ?? '',
    //                 'email'          => $validated['email'],
    //                 'phone'          => $primary['phone'] ?? null,
    //                 'company_name'   => $primary['companyName'] ?? null,
    //                 'address'        => $primary['addressLine1'] ?? '',
    //                 'address_line_2' => $primary['addressLine2'] ?? null,
    //                 'city'           => $primary['city'] ?? null,
    //                 'state'          => $primary['state'] ?? null,
    //                 'zip'            => $primary['zip'] ?? null,
    //                 'country'        => $primary['country'] ?? null,
    //                 'user_type'      => $isGuest ? 'guest' : null,
    //             ]);
    //             if ($user) {
    //                 $user->customer_id = $customer->id;
    //                 $user->save();
    //             }
    //         }

    //         $user = $currentUser;
    //         if (!$user && $request->bearerToken()) {
    //             $token = \Laravel\Sanctum\PersonalAccessToken::findToken($request->bearerToken());
    //             $user = $token?->tokenable;
    //         }

    //         $orderEmail = strtolower(trim($validated['email'] ?? ''));
    //         $sessionId  = $request->header('X-Session-ID');
    //         $userId     = $user?->id;

    //         if ($orderEmail) {
    //             CouponUsage::where('store_id', $storeId)
    //                 ->whereRaw('LOWER(email) = ?', [$orderEmail])
    //                 ->where(function ($q) use ($userId, $sessionId) {
    //                     if ($userId) $q->orWhere('user_id', $userId);
    //                     if ($sessionId) $q->orWhere('session_id', $sessionId);
    //                 })
    //                 ->update(['user_used' => 1]);
    //         }

    //         if ($isGuest) {
    //             try {
    //                 $store = Store::find($storeId);
    //                 $frontendUrl = rtrim($store?->base_url ?? '#', '/');
    //                 $registerLink = $frontendUrl . '/auth/signup';
    //                 Mail::to($validated['email'])->send(new \App\Mail\GuestAccountMail($customer->first_name, $validated['email'], $registerLink, $storeId));
    //             } catch (\Exception $mailEx) {
    //                 Log::error('GUEST ACCOUNT EMAIL FAILED', ['error' => $mailEx->getMessage(), 'email' => $validated['email']]);
    //             }
    //         }

    //         if (!$user && !$isGuest) {
    //             $user = User::where('email', $validated['email'])->first();
    //         }

    //         $orders = [];
    //         $totalOrderAmount = 0;

    //         $commonOrderFields = [
    //             'ip_address'                    => $validated['ipAddress'] ?? $request->ip(),
    //             'order_place_country'           => $validated['orderPlaceCountry'] ?? null,
    //             'is_save_address_for_shipping'  => $validated['isSaveAddressForShipping'] ?? false,
    //             'is_save_address_for_billing'   => $validated['isSaveAddressForBilling'] ?? false,
    //             'billing_same'                  => $validated['billingSame'] ?? true,
    //         ];

    //         $draftConvertFields = [
    //             'is_draft'   => 0,
    //             'isdrafturl' => null,
    //         ];

    //         if (!$isMulti) {
    //             $totalAmount = $totalAmountFromPayload;

    //             $billing = BillingInformation::create([
    //                 'store_id'        => $storeId,
    //                 'first_name'      => $validated['firstName'],
    //                 'last_name'       => $validated['lastName'],
    //                 'customer_id'     => $customer->id,
    //                 'company_name'    => $validated['companyName'] ?? null,
    //                 'email'           => $validated['email'],
    //                 'phone'           => $validated['phone'] ?? null,
    //                 'address_line_1'  => $validated['addressLine1'],
    //                 'address_line_2'  => $validated['addressLine2'] ?? null,
    //                 'city'            => $validated['city'] ?? null,
    //                 'state'           => $validated['state'] ?? null,
    //                 'zip'             => $validated['zip'] ?? null,
    //                 'country'         => $validated['country'] ?? null,
    //                 'payment_method'  => $validated['paymentMethod'],
    //                 'shipping_method' => $shippingMethod,
    //                 'shipping_data'   => $shippingDataToSave,
    //             ]);

    //             $orderPayload = array_merge([
    //                 'store_id'               => $storeId,
    //                 'user_id'                => $user?->id ?? $existingDraft?->user_id,
    //                 'customer_id'            => $customer->id,
    //                 'billing_information_id' => $billing->id,
    //                 'status'                 => 'Awaiting Payment',
    //                 'shipping_cost'          => $shippingCost,
    //                 'comments'               => $validated['comments'] ?? null,
    //                 'device_type'            => $validated['deviceType'] ?? null,
    //                 'user_type'              => $isGuest ? 'guest' : ($validated['userType'] ?? null),
    //                 'total_amount'           => $totalAmount,
    //                 'currency_code'          => $currencyCode,
    //                 'currency_symbol'        => $currencySymbol,
    //                 'exchange_rate'          => $exchangeRate,
    //                 'discountAmount'         => $convertedDiscount,   // converted coupon amount
    //                 'manualDiscount'         => $manualDiscount,
    //                 'coupon_code'            => $couponCode,
    //                 'is_multi_address'       => false,
    //                 'newsletter'             => $validated['newsletter'] ?? false,
    //             ], $commonOrderFields);

    //             if ($existingDraft) {
    //                 $existingDraft->items()->delete();
    //                 $existingDraft->update(array_merge($orderPayload, $draftConvertFields));
    //                 $order = $existingDraft->fresh();
    //             } else {
    //                 $order = Order::create(array_merge($orderPayload, ['order_number' => '']));
    //                 $order->update(['order_number' => $order->id]);
    //             }

    //             foreach ($validated['products'] as $item) {
    //                 $product = Product::find($item['product_id']);
    //                 if ($product) {
    //                     $order->items()->create([
    //                         'store_id'   => $storeId,
    //                         'product_id' => $product->id,
    //                         'quantity'   => $item['quantity'],
    //                         'price'      => $resolvePrice($product->id, $product->price) * $exchangeRate,
    //                     ]);
    //                     $product->decrement('current_stock', $item['quantity']);
    //                 }
    //             }

    //             $orders[] = $order;
    //             $totalOrderAmount = $totalAmount;
    //         } else {
    //             $destIndex = 0;
    //             foreach ($validated['destinations'] as $dest) {
    //                 $totalAmount = $totalAmountFromPayload;

    //                 $billing = BillingInformation::create([
    //                     'store_id'        => $storeId,
    //                     'first_name'      => $dest['firstName'],
    //                     'last_name'       => $dest['lastName'],
    //                     'customer_id'     => $customer->id,
    //                     'company_name'    => $dest['companyName'] ?? null,
    //                     'email'           => $validated['email'],
    //                     'phone'           => $dest['phone'] ?? null,
    //                     'address_line_1'  => $dest['addressLine1'],
    //                     'address_line_2'  => $dest['addressLine2'] ?? null,
    //                     'city'            => $dest['city'],
    //                     'state'           => $dest['state'],
    //                     'zip'             => $dest['zip'],
    //                     'country'         => $dest['country'],
    //                     'payment_method'  => $validated['paymentMethod'],
    //                     'shipping_method' => $dest['shippingMethod'],
    //                     'shipping_data'   => $dest['shippingData'] ?? null,
    //                 ]);

    //                 $orderPayload = array_merge([
    //                     'store_id'               => $storeId,
    //                     'user_id'                => $user?->id ?? $existingDraft?->user_id,
    //                     'customer_id'            => $customer->id,
    //                     'billing_information_id' => $billing->id,
    //                     'status'                 => 'Awaiting Payment',
    //                     'shipping_cost'          => $dest['shippingCost'],
    //                     'comments'               => $validated['comments'] ?? null,
    //                     'device_type'            => $validated['deviceType'] ?? null,
    //                     'user_type'              => $isGuest ? 'guest' : ($validated['userType'] ?? null),
    //                     'total_amount'           => $totalAmount,
    //                     'currency_code'          => $currencyCode,
    //                     'currency_symbol'        => $currencySymbol,
    //                     'exchange_rate'          => $exchangeRate,
    //                     'discountAmount'         => $convertedDiscount,   // converted coupon amount
    //                     'manualDiscount'         => $manualDiscount,
    //                     'coupon_code'            => $couponCode,
    //                     'is_multi_address'       => true,
    //                     'newsletter'             => $validated['newsletter'] ?? false,
    //                 ], $commonOrderFields);

    //                 if ($existingDraft && $destIndex === 0) {
    //                     $existingDraft->items()->delete();
    //                     $existingDraft->update(array_merge($orderPayload, $draftConvertFields));
    //                     $order = $existingDraft->fresh();
    //                 } else {
    //                     $order = Order::create(array_merge($orderPayload, ['order_number' => '']));
    //                     $order->update(['order_number' => $order->id]);
    //                 }

    //                 foreach ($dest['products'] as $item) {
    //                     $product = Product::find($item['product_id']);
    //                     if ($product) {
    //                         $order->items()->create([
    //                             'store_id'   => $storeId,
    //                             'product_id' => $product->id,
    //                             'quantity'   => $item['quantity'],
    //                             'price'      => $resolvePrice($product->id, $product->price) * $exchangeRate,
    //                         ]);
    //                         $product->decrement('current_stock', $item['quantity']);
    //                     }
    //                 }

    //                 $orders[] = $order;
    //                 $totalOrderAmount += $totalAmount;
    //                 $destIndex++;
    //             }
    //         }

    //         // Stripe billing details
    //         $stripeBillingDetails = null;
    //         try {
    //             \Stripe\Stripe::setApiKey(config('services.stripe.secret'));
    //             $stripeIntent = \Stripe\PaymentIntent::retrieve($validated['paymentIntentId']);
    //             if ($stripeIntent->payment_method) {
    //                 $paymentMethod = \Stripe\PaymentMethod::retrieve($stripeIntent->payment_method, [], $stripeOptions);
    //                 if ($paymentMethod->billing_details) {
    //                     $bd = $paymentMethod->billing_details;
    //                     $stripeBillingDetails = [
    //                         'name'         => $bd->name ?? null,
    //                         'email'        => $bd->email ?? null,
    //                         'phone'        => $bd->phone ?? null,
    //                         'addressLine1' => $bd->address->line1 ?? null,
    //                         'addressLine2' => $bd->address->line2 ?? null,
    //                         'city'         => $bd->address->city ?? null,
    //                         'state'        => $bd->address->state ?? null,
    //                         'zip'          => $bd->address->postal_code ?? null,
    //                         'country'      => $bd->address->country ?? null,
    //                     ];
    //                 }
    //             }
    //         } catch (\Exception $stripeEx) {
    //             Log::warning('Could not fetch Stripe billing details: ' . $stripeEx->getMessage());
    //         }

    //         if ($stripeBillingDetails) {
    //             foreach ($orders as $ord) {
    //                 $ord->update(['billing_address' => $stripeBillingDetails]);
    //             }
    //         }

    //         // Saved addresses
    //         $shippingData = null;
    //         if ($validated['isSaveAddressForShipping'] ?? false) {
    //             $shippingData = $isMulti ? $validated['destinations'][0] : [
    //                 'firstName'    => $validated['firstName'] ?? null,
    //                 'lastName'     => $validated['lastName'] ?? null,
    //                 'companyName'  => $validated['companyName'] ?? null,
    //                 'phone'        => $validated['phone'] ?? null,
    //                 'addressLine1' => $validated['addressLine1'] ?? null,
    //                 'addressLine2' => $validated['addressLine2'] ?? null,
    //                 'city'         => $validated['city'] ?? null,
    //                 'state'        => $validated['state'] ?? null,
    //                 'zip'          => $validated['zip'] ?? null,
    //                 'country'      => $validated['country'] ?? null,
    //             ];
    //         }

    //         $billingData = null;
    //         if ($validated['isSaveAddressForBilling'] ?? false) {
    //             $billingData = $stripeBillingDetails ?? [
    //                 'name'         => ($validated['firstName'] ?? '') . ' ' . ($validated['lastName'] ?? ''),
    //                 'email'        => $validated['email'] ?? null,
    //                 'phone'        => $validated['phone'] ?? null,
    //                 'addressLine1' => $validated['addressLine1'] ?? null,
    //                 'addressLine2' => $validated['addressLine2'] ?? null,
    //                 'city'         => $validated['city'] ?? null,
    //                 'state'        => $validated['state'] ?? null,
    //                 'zip'          => $validated['zip'] ?? null,
    //                 'country'      => $validated['country'] ?? null,
    //             ];
    //         }

    //         if (($shippingData || $billingData) && $user) {
    //             SavedAddress::create([
    //                 'store_id'         => $storeId,
    //                 'user_id'          => $user->id,
    //                 'order_id'         => $orders[0]->id,
    //                 'shipping_address' => $shippingData,
    //                 'billing_address'  => $billingData,
    //             ]);
    //         }

    //         // Risk data
    //         $riskData = ['risk_score' => null, 'risk_level' => 'normal'];
    //         try {
    //             \Stripe\Stripe::setApiKey(config('services.stripe.secret'));
    //             $freshIntent = \Stripe\PaymentIntent::retrieve($validated['paymentIntentId'], ['expand' => ['latest_charge', 'latest_charge.outcome', 'latest_charge.review', 'review']], $stripeOptions);
    //             if (empty($freshIntent->latest_charge)) {
    //                 usleep(800000);
    //                 $freshIntent = \Stripe\PaymentIntent::retrieve($validated['paymentIntentId'], ['expand' => ['latest_charge', 'latest_charge.outcome', 'latest_charge.review', 'review']], $stripeOptions);
    //             }
    //             $charge = null;
    //             if (!empty($freshIntent->latest_charge)) {
    //                 $charge = is_string($freshIntent->latest_charge)
    //                     ? \Stripe\Charge::retrieve($freshIntent->latest_charge, ['expand' => ['outcome', 'review']], $stripeOptions)
    //                     : $freshIntent->latest_charge;
    //             }
    //             $score = null;
    //             $level = null;
    //             if ($charge && !empty($charge->outcome)) {
    //                 $score = isset($charge->outcome->risk_score) ? (int) $charge->outcome->risk_score : null;
    //                 $level = $charge->outcome->risk_level ?? null;
    //             }
    //             $riskData = ['risk_score' => $score, 'risk_level' => $level ?: 'normal'];
    //         } catch (\Exception $e) {
    //             \Log::warning('Could not fetch Stripe risk data: ' . $e->getMessage());
    //         }

    //         Payment::create(array_merge([
    //             'order_id'          => $orders[0]->id,
    //             'stripe_session_id' => $validated['paymentIntentId'],
    //             'amount'            => $totalOrderAmount,
    //             'discountAmount'    => $convertedDiscount,
    //             'payment_status'    => 'authorized',
    //         ], $riskData));

    //         foreach ($orders as $ord) {
    //             $ord->load('billingInformation');
    //             OrderTimeline::addEvent($ord->id, $storeId, 'order_created', 'Order created', ['status' => $ord->status], 'dot');
    //             OrderTimeline::addEvent($ord->id, $storeId, 'status_changed', 'Order status changed', ['previous_status' => 'Incomplete', 'new_status' => $ord->status], 'dot');
    //             OrderTimeline::addEvent($ord->id, $storeId, 'shipping_quote', 'Shipping quote persisted', [
    //                 'shipping_cost'   => $currencySymbol . number_format($ord->shipping_cost, 2),
    //                 'shipping_method' => $ord->billingInformation->shipping_method ?? null,
    //             ], 'dot');
    //             OrderTimeline::addEvent($ord->id, $storeId, 'order_confirmed', 'Order confirmed', [], 'dot');
    //             OrderTimeline::addEvent($ord->id, $storeId, 'payment_authorized', 'Payment authorized', [
    //                 'source'         => ucwords(str_replace('_', ' ', $validated['paymentMethod'] ?? 'N/A')),
    //                 'amount'         => $currencySymbol . number_format($ord->total_amount, 2),
    //                 'payment_intent' => $validated['paymentIntentId'] ?? null,
    //             ], 'payment');
    //         }

    //         foreach ($orders as $order) {
    //             $order->load('items.product.images', 'billingInformation', 'customer');
    //         }

    //         try {
    //             foreach ($orders as $ord) {
    //                 $ord->load('items.product.images', 'items.product.brand', 'billingInformation', 'customer');
    //                 Mail::to($validated['email'])->send(new OrderPlacedMail($ord, $customer, $storeId));
    //                 $adminEmail = env('MAIL_FROM_SB_ADMIN', 'hkinza575@gmail.com');
    //                 Mail::to($adminEmail)->send(new OrderPlacedMail($ord, $customer, $storeId));
    //             }
    //         } catch (\Exception $mailError) {
    //             Log::error('ORDER EMAIL FAILED', ['error' => $mailError->getMessage()]);
    //         }

    //         // Cart clear
    //         try {
    //             $cartUser = $request->user('sanctum') ?? auth('sanctum')->user();
    //             if (!$cartUser && $request->bearerToken()) {
    //                 $token = \Laravel\Sanctum\PersonalAccessToken::findToken($request->bearerToken());
    //                 $cartUser = $token?->tokenable;
    //             }
    //             if ($cartUser) {
    //                 if ($existingDraft) {
    //                     $draftQuoteToken = $currentQuoteToken;
    //                     if ($draftQuoteToken) {
    //                         \App\Models\Cart::query()
    //                             ->where('store_id', $storeId)
    //                             ->where('user_id', $cartUser->id)
    //                             ->where('quote_token', $draftQuoteToken)
    //                             ->where('isdraftcart', 1)
    //                             ->delete();
    //                         $sessionId = $cartUser ? null : $request->header('X-Session-ID');
    //                         $this->cartContext->setNormalCart($storeId, $cartUser, $sessionId);
    //                     }
    //                 } else {
    //                     \App\Models\Cart::query()
    //                         ->where('store_id', $storeId)
    //                         ->where('user_id', $cartUser->id)
    //                         ->where(function ($q) {
    //                             $q->whereNull('quote_token')->orWhere('quote_token', '');
    //                         })
    //                         ->where(function ($q) {
    //                             $q->where('isdraftcart', 0)->orWhereNull('isdraftcart');
    //                         })
    //                         ->delete();
    //                     $sessionId = $cartUser ? null : $request->header('X-Session-ID');
    //                     $this->cartContext->setNormalCart($storeId, $cartUser, $sessionId);
    //                 }
    //             } else {
    //                 $cartSessionId = $request->header('X-Session-ID');
    //                 if (!empty($cartSessionId)) {
    //                     \App\Models\Cart::query()
    //                         ->where('store_id', $storeId)
    //                         ->where('session_id', $cartSessionId)
    //                         ->whereNull('user_id')
    //                         ->where(function ($q) {
    //                             $q->whereNull('quote_token')->orWhere('quote_token', '');
    //                         })
    //                         ->where(function ($q) {
    //                             $q->where('isdraftcart', 0)->orWhereNull('isdraftcart');
    //                         })
    //                         ->delete();
    //                 }
    //             }
    //         } catch (\Exception $cartEx) {
    //             Log::warning('CART CLEAR AFTER ORDER FAILED', [
    //                 'error' => $cartEx->getMessage(),
    //                 'store_id' => $storeId,
    //                 'order_ids' => collect($orders)->pluck('id'),
    //             ]);
    //         }

    //         // Checkout form clear
    //         try {
    //             $checkoutUser = $currentUser;
    //             $checkoutSessionId = $request->header('X-Session-ID');
    //             $checkoutQuery = CheckoutFormData::query()->where('store_id', $storeId);
    //             if ($checkoutUser) {
    //                 $checkoutQuery->where('user_id', $checkoutUser->id);
    //             } elseif (!empty($checkoutSessionId)) {
    //                 $checkoutQuery->whereNull('user_id')->where('session_id', $checkoutSessionId);
    //             } else {
    //                 $checkoutQuery = null;
    //             }
    //             if ($checkoutQuery) {
    //                 $checkoutQuery->where(function ($query) use ($existingDraft, $currentQuoteToken) {
    //                     $query->where(function ($normalQuery) {
    //                         $normalQuery->whereNull('quote_token')->orWhere('quote_token', '');
    //                     });
    //                     if ($existingDraft && $currentQuoteToken) {
    //                         $query->orWhere('quote_token', $currentQuoteToken);
    //                     }
    //                 });
    //                 $deletedCount = $checkoutQuery->delete();
    //                 Log::info('Checkout form data cleared after order placement', [
    //                     'store_id' => $storeId,
    //                     'user_id' => $checkoutUser?->id,
    //                     'session_id' => $checkoutSessionId,
    //                     'deleted_count' => $deletedCount,
    //                     'order_ids' => collect($orders)->pluck('id')->all(),
    //                 ]);
    //             }
    //         } catch (\Throwable $checkoutEx) {
    //             Log::error('Failed to clear checkout form data after order placement', [
    //                 'store_id' => $storeId,
    //                 'user_id' => $currentUser?->id,
    //                 'error' => $checkoutEx->getMessage(),
    //             ]);
    //         }

    //         return response()->json([
    //             'status'  => true,
    //             'message' => 'Order placed successfully.',
    //             'data'    => OrderResource::collection($orders),
    //         ]);
    //     } catch (\Exception $e) {
    //         return response()->json([
    //             'status'  => false,
    //             'message' => 'Order creation failed',
    //             'error'   => $e->getMessage(),
    //             'line'    => $e->getLine(),
    //             'file'    => $e->getFile(),
    //         ], 500);
    //     }
    // }

    // Old Order Function 11 November 2026
    // public function store(Request $request)
    // {
    //     try {
    //         $validated = $request->validate([
    //             'orderId'        => 'nullable|integer|exists:orders,id',
    //             'userType'       => 'nullable|string|max:100',
    //             'deviceType'     => 'nullable|string|max:1000',
    //             'firstName'      => 'required_if:isMultiAddress,false|string|max:255',
    //             'lastName'       => 'required_if:isMultiAddress,false|string|max:255',
    //             'companyName'    => 'nullable|string|max:255',
    //             'email'          => 'required|email',
    //             'phone'          => 'nullable|string|max:20',
    //             'addressLine1'   => 'required_if:isMultiAddress,false|string|max:255',
    //             'addressLine2'   => 'nullable|string|max:255',
    //             'city'           => 'nullable|string|max:100',
    //             'state'          => 'nullable|string|max:100',
    //             'zip'            => 'nullable|string|max:20',
    //             'country'        => 'nullable|string|max:100',
    //             'newsletter'     => 'nullable|boolean',
    //             'paymentMethod'  => 'required|string|max:100',
    //             'shippingMethod' => 'nullable|string|max:100',
    //             'shippingCost'   => 'nullable|numeric',
    //             'shippingData'   => 'nullable',
    //             'comments'       => 'nullable|string|max:1000',
    //             'discountAmount' => 'nullable|numeric',
    //             'manualDiscount' => 'nullable|numeric',
    //             'paymentIntentId' => 'required|string',
    //             'coupon'         => 'nullable|array',
    //             'coupon.id'      => 'required_with:coupon|integer',
    //             'coupon.couponCode' => 'required_with:coupon|string',
    //             'isMultiAddress' => 'required|boolean',
    //             'ipAddress'      => 'nullable|string|max:45',
    //             'orderPlaceCountry' => 'nullable|string|max:45',
    //             'isSaveAddressForShipping' => 'nullable|boolean',
    //             'isSaveAddressForBilling'  => 'nullable|boolean',
    //             'billingSame'    => 'nullable|boolean',
    //             'amount'         => 'required|integer',
    //             'currency'       => 'nullable|string|size:3',
    //             'selectedCurrency' => 'required|array',
    //             'selectedCurrency.id' => 'required|integer',
    //             'selectedCurrency.exchangeRate' => 'required|numeric',

    //             'method_id'      => 'nullable|integer',
    //             'service_type'   => 'nullable|string',
    //             'destination'    => 'required_with:method_id|array',
    //             'destination.country_code' => 'required_with:destination|string|size:2',
    //             'destination.state'        => 'nullable|string|max:255',
    //             'destination.city'         => 'nullable|string|max:255',
    //             'destination.postal_code'  => 'nullable|string|max:50',

    //             'destinations'   => 'required_if:isMultiAddress,true|array|min:1',
    //             'destinations.*.firstName'      => 'required|string|max:255',
    //             'destinations.*.lastName'       => 'required|string|max:255',
    //             'destinations.*.companyName'    => 'nullable|string|max:255',
    //             'destinations.*.phone'          => 'nullable|string|max:20',
    //             'destinations.*.addressLine1'   => 'required|string|max:255',
    //             'destinations.*.addressLine2'   => 'nullable|string|max:255',
    //             'destinations.*.city'           => 'required|string|max:100',
    //             'destinations.*.state'          => 'required|string|max:100',
    //             'destinations.*.zip'            => 'required|string|max:20',
    //             'destinations.*.country'        => 'required|string|max:100',
    //             'destinations.*.shippingMethod' => 'required',
    //             'destinations.*.shippingCost'   => 'required|numeric',
    //             'destinations.*.shippingData'   => 'nullable',
    //             'destinations.*.products'       => 'required|array|min:1',
    //             'destinations.*.products.*.product_id' => 'required|integer|exists:products,id',
    //             'destinations.*.products.*.quantity'   => 'required|integer|min:1',
    //             'products'       => 'required_if:isMultiAddress,false|array|min:1',
    //             'products.*.product_id' => 'required|integer|exists:products,id',
    //             'products.*.quantity'   => 'required|integer|min:1',
    //         ]);

    //         $storeId = current_store_id();
    //         if (!$storeId) {
    //             return response()->json(['status' => false, 'message' => 'Store not selected'], 400);
    //         }

    //         // ===== CURRENCY FETCH =====
    //         $currencyId = $request->input('selectedCurrency.id');
    //         $currency = \App\Models\Currency::where('store_id', $storeId)
    //             ->where('id', $currencyId)
    //             ->where('enabled', true)
    //             ->first();

    //         if (!$currency) {
    //             return response()->json(['status' => false, 'message' => 'Currency not found'], 404);
    //         }

    //         $exchangeRate = (float) $currency->exchange_rate;
    //         $currencyCode = $currency->code;
    //         $currencySymbol = $currency->symbol;

    //         // ===== COUPON FETCH =====
    //         $discount = 0;
    //         $couponCode = null;

    //         if (!empty($validated['coupon'])) {
    //             $coupon = \App\Models\CouponCode::where('store_id', $storeId)
    //                 ->where('id', $validated['coupon']['id'])
    //                 ->where('couponCode', $validated['coupon']['couponCode'])
    //                 ->where('enabled', true)
    //                 ->first();

    //             if (!$coupon) {
    //                 return response()->json(['status' => false, 'message' => 'Invalid coupon'], 404);
    //             }

    //             $discount = (float) $coupon->discountAmount;
    //             $couponCode = $coupon->couponCode;
    //         }

    //         $manualDiscount = $validated['manualDiscount'] ?? 0;
    //         $isMulti = $validated['isMultiAddress'];
    //         $frontendAmount = (int) $request->input('amount', 0);

    //         $calculatedTotal = 0;
    //         $matchedRate = null;
    //         $shippingCost = $validated['shippingCost'] ?? 0;
    //         $shippingMethod = $validated['shippingMethod'] ?? null;
    //         $shippingDataToSave = $validated['shippingData'] ?? null;
    //         $ratesResponse = null;
    //         $packageInfo = null;

    //         // Converted discount (coupon only)
    //         $convertedDiscount = round($discount * $exchangeRate, 6);

    //         // ===== AMOUNT VERIFICATION =====
    //         if (!$isMulti) {
    //             $totalWeight = 0;
    //             $itemCount = 0;
    //             $baseOrderTotal = 0;

    //             foreach ($validated['products'] as $item) {
    //                 $product = Product::where('store_id', $storeId)->find($item['product_id']);
    //                 if ($product) {
    //                     $convertedPrice = round($product->price * $exchangeRate, 6);
    //                     $calculatedTotal += $convertedPrice * $item['quantity'];

    //                     $salePrice = $product->getAttribute('sale_price');
    //                     $normalPrice = $product->getAttribute('price');
    //                     $unitPrice = $salePrice !== null ? (float) $salePrice : (float) ($normalPrice ?? 0);
    //                     $baseOrderTotal += $unitPrice * $item['quantity'];

    //                     $productWeight = (float) ($product->getAttribute('weight') ?? 0);
    //                     $dimensions = $product->dimensions;
    //                     if (is_string($dimensions)) {
    //                         $decoded = json_decode($dimensions, true);
    //                         $dimensions = (json_last_error() === JSON_ERROR_NONE) ? $decoded : [];
    //                     }
    //                     if (!is_array($dimensions)) $dimensions = [];
    //                     $dimensionWeight = (float) ($dimensions['weight'] ?? 0);
    //                     $weightUsed = $productWeight > 0 ? $productWeight : $dimensionWeight;
    //                     $totalWeight += $weightUsed * $item['quantity'];
    //                     $itemCount += $item['quantity'];
    //                 }
    //             }

    //             if (!empty($validated['method_id']) && !empty($validated['destination'])) {
    //                 $packageInfo = [
    //                     'total_weight'  => round($totalWeight, 2),
    //                     'weight_unit'   => 'LB',
    //                     'order_total'   => round($baseOrderTotal, 2),
    //                     'item_count'    => $itemCount,
    //                     'package_value' => 0,
    //                 ];

    //                 $shippingRateService = app(\App\Services\FedEx\ShippingRateService::class);
    //                 $ratesResponse = $shippingRateService->getCheckoutShippingRates(
    //                     $validated['destination'],
    //                     $packageInfo,
    //                     $storeId,
    //                     null,
    //                     $currency->code
    //                 );

    //                 $rates = $ratesResponse['rates'] ?? [];
    //                 foreach ($rates as $rate) {
    //                     if ((int) $rate['method_id'] === (int) $validated['method_id']) {
    //                         if (!empty($validated['service_type'])) {
    //                             if (($rate['service_type'] ?? '') === $validated['service_type']) {
    //                                 $matchedRate = $rate;
    //                                 break;
    //                             }
    //                         } else {
    //                             $matchedRate = $rate;
    //                             break;
    //                         }
    //                     }
    //                 }

    //                 if ($matchedRate) {
    //                     $shippingCost = (float) $matchedRate['total_charge'];
    //                     $shippingMethod = $matchedRate['service_type'] ?? $shippingMethod;
    //                     $shippingDataToSave = $matchedRate['display_name'] ?? $shippingMethod;
    //                 }
    //             }

    //             $calculatedTotal += $shippingCost;
    //             $calculatedTotal -= $convertedDiscount;
    //             $calculatedTotal -= round($manualDiscount * $exchangeRate, 6);
    //         } else {
    //             foreach ($validated['destinations'] as $dest) {
    //                 foreach ($dest['products'] as $item) {
    //                     $product = Product::where('store_id', $storeId)->find($item['product_id']);
    //                     if ($product) {
    //                         $convertedPrice = round($product->price * $exchangeRate, 6);
    //                         $calculatedTotal += $convertedPrice * $item['quantity'];
    //                     }
    //                 }
    //                 $calculatedTotal += ($dest['shippingCost'] ?? 0);
    //             }
    //             $calculatedTotal -= $convertedDiscount;
    //             $calculatedTotal -= round($manualDiscount * $exchangeRate, 6);
    //         }

    //         if ($calculatedTotal < 0) $calculatedTotal = 0;

    //         $calculatedCents = (int) round($calculatedTotal * 100);

    //         if (abs($calculatedCents - $frontendAmount) > 1) {
    //             return response()->json([
    //                 'status'     => false,
    //                 'message'    => 'Amount mismatch. Order cannot be placed.',
    //                 'calculated' => $calculatedCents,
    //                 'received'   => $frontendAmount,
    //             ], 422);
    //         }

    //         $totalAmountFromPayload = $frontendAmount / 100;
    //         // ===== AMOUNT VERIFICATION END =====

    //         // ===== BAQI PURA ORIGINAL FLOW =====

    //         $orderEmail = strtolower(trim($validated['email']));
    //         $currentUser = $request->user('sanctum') ?? auth('sanctum')->user();

    //         if (!$currentUser && $request->bearerToken()) {
    //             $sanctumToken = \Laravel\Sanctum\PersonalAccessToken::findToken($request->bearerToken());
    //             $currentUser = $sanctumToken?->tokenable;
    //         }

    //         $currentQuoteToken = null;
    //         $existingDraft = null;

    //         if ($currentUser) {
    //             $sessionId = null;
    //             $currentQuoteToken = $this->cartContext->getCurrentQuoteToken($storeId, $currentUser, $sessionId);

    //             if ($currentQuoteToken) {
    //                 try {
    //                     $quotePayload = $this->draftQuote->decode($currentQuoteToken);
    //                 } catch (\Exception $e) {
    //                     return response()->json(['status' => false, 'message' => 'Current draft context is invalid or expired.'], 401);
    //                 }

    //                 $tokenStoreId = (int) ($quotePayload['store_id'] ?? 0);
    //                 $tokenOrderId = (int) ($quotePayload['order_id'] ?? 0);
    //                 $tokenUserId  = (int) ($quotePayload['user_id'] ?? 0);

    //                 if ($tokenStoreId !== (int) $storeId || $tokenUserId !== (int) $currentUser->id) {
    //                     return response()->json(['status' => false, 'message' => 'Draft context does not belong to the authenticated user.'], 403);
    //                 }

    //                 if ($tokenOrderId > 0) {
    //                     $existingDraft = Order::query()
    //                         ->where('id', $tokenOrderId)
    //                         ->where('store_id', $storeId)
    //                         ->where('user_id', $currentUser->id)
    //                         ->where('is_draft', 1)
    //                         ->first();

    //                     if (!$existingDraft) {
    //                         return response()->json(['status' => false, 'message' => 'Draft order not found.'], 404);
    //                     }
    //                 }

    //                 if ($existingDraft) {
    //                     $hasActiveDraftItems = Cart::query()
    //                         ->where('store_id', $storeId)
    //                         ->where('user_id', $currentUser->id)
    //                         ->where('quote_token', $currentQuoteToken)
    //                         ->where('isdraftcart', 1)
    //                         ->exists();

    //                     if (!$hasActiveDraftItems) {
    //                         $this->cartContext->setNormalCart($storeId, $currentUser, null);
    //                         return response()->json(['status' => false, 'message' => 'Draft cart is empty.'], 404);
    //                     }
    //                 }
    //             }
    //         }

    //         $resolvePrice = function (int $productId, $fallbackPrice) use ($existingDraft) {
    //             if ($existingDraft) {
    //                 $row = \App\Models\OrderCartItemProduct::query()
    //                     ->where('order_id', $existingDraft->id)
    //                     ->where('product_id', $productId)
    //                     ->latest('id')
    //                     ->first();
    //                 if ($row) return (float) $row->price;
    //             }
    //             return (float) $fallbackPrice;
    //         };

    //         $existingPayment = Payment::where('stripe_session_id', $validated['paymentIntentId'])->first();
    //         if ($existingPayment) {
    //             if ($existingPayment->payment_status === 'completed') {
    //                 $order = Order::with('items.product.images', 'billingInformation', 'customer')->find($existingPayment->order_id);
    //                 return response()->json(['status' => true, 'message' => 'Order already placed successfully.', 'data' => new OrderResource($order)]);
    //             }
    //             return response()->json(['status' => false, 'message' => 'This payment is already being processed.'], 409);
    //         }

    //         Stripe::setApiKey(config('services.stripe.secret'));
    //         try {
    //             $stripeIntent = PaymentIntent::retrieve($validated['paymentIntentId']);
    //         } catch (\Exception $stripeException) {
    //             return response()->json(['status' => false, 'message' => 'Unable to verify payment with Stripe.'], 422);
    //         }

    //         if ($stripeIntent->status !== 'requires_capture') {
    //             return response()->json(['status' => false, 'message' => 'Payment has not been authorized.', 'payment_status' => $stripeIntent->status], 422);
    //         }

    //         $user = auth('sanctum')->user();
    //         $customer = null;
    //         $isGuest = false;

    //         if ($user) {
    //             $customer = $user->customer;
    //         } else {
    //             $user = User::where('email', $validated['email'])->where('userRole', 2)->where('store_id', $storeId)->first();
    //             if (!$user) $isGuest = true;
    //         }

    //         if ($user && !$customer) $customer = $user->customer;

    //         if (!$customer) {
    //             $primary = $validated['isMultiAddress'] ? $validated['destinations'][0] : $validated;
    //             $customer = Customer::create([
    //                 'store_id'       => $storeId,
    //                 'first_name'     => $primary['firstName'] ?? '',
    //                 'last_name'      => $primary['lastName'] ?? '',
    //                 'email'          => $validated['email'],
    //                 'phone'          => $primary['phone'] ?? null,
    //                 'company_name'   => $primary['companyName'] ?? null,
    //                 'address'        => $primary['addressLine1'] ?? '',
    //                 'address_line_2' => $primary['addressLine2'] ?? null,
    //                 'city'           => $primary['city'] ?? null,
    //                 'state'          => $primary['state'] ?? null,
    //                 'zip'            => $primary['zip'] ?? null,
    //                 'country'        => $primary['country'] ?? null,
    //                 'user_type'      => $isGuest ? 'guest' : null,
    //             ]);
    //             if ($user) {
    //                 $user->customer_id = $customer->id;
    //                 $user->save();
    //             }
    //         }

    //         $user = $currentUser;
    //         if (!$user && $request->bearerToken()) {
    //             $token = \Laravel\Sanctum\PersonalAccessToken::findToken($request->bearerToken());
    //             $user = $token?->tokenable;
    //         }

    //         $orderEmail = strtolower(trim($validated['email'] ?? ''));
    //         $sessionId  = $request->header('X-Session-ID');
    //         $userId     = $user?->id;

    //         if ($orderEmail) {
    //             CouponUsage::where('store_id', $storeId)
    //                 ->whereRaw('LOWER(email) = ?', [$orderEmail])
    //                 ->where(function ($q) use ($userId, $sessionId) {
    //                     if ($userId) $q->orWhere('user_id', $userId);
    //                     if ($sessionId) $q->orWhere('session_id', $sessionId);
    //                 })
    //                 ->update(['user_used' => 1]);
    //         }

    //         if ($isGuest) {
    //             try {
    //                 $store = Store::find($storeId);
    //                 $frontendUrl = rtrim($store?->base_url ?? '#', '/');
    //                 $registerLink = $frontendUrl . '/auth/signup';
    //                 Mail::to($validated['email'])->send(new \App\Mail\GuestAccountMail($customer->first_name, $validated['email'], $registerLink, $storeId));
    //             } catch (\Exception $mailEx) {
    //                 Log::error('GUEST ACCOUNT EMAIL FAILED', ['error' => $mailEx->getMessage(), 'email' => $validated['email']]);
    //             }
    //         }

    //         if (!$user && !$isGuest) {
    //             $user = User::where('email', $validated['email'])->first();
    //         }

    //         $orders = [];
    //         $totalOrderAmount = 0;

    //         $commonOrderFields = [
    //             'ip_address'                    => $validated['ipAddress'] ?? $request->ip(),
    //             'order_place_country'           => $validated['orderPlaceCountry'] ?? null,
    //             'is_save_address_for_shipping'  => $validated['isSaveAddressForShipping'] ?? false,
    //             'is_save_address_for_billing'   => $validated['isSaveAddressForBilling'] ?? false,
    //             'billing_same'                  => $validated['billingSame'] ?? true,
    //         ];

    //         $draftConvertFields = [
    //             'is_draft'   => 0,
    //             'isdrafturl' => null,
    //         ];

    //         if (!$isMulti) {
    //             $totalAmount = $totalAmountFromPayload;

    //             $billing = BillingInformation::create([
    //                 'store_id'        => $storeId,
    //                 'first_name'      => $validated['firstName'],
    //                 'last_name'       => $validated['lastName'],
    //                 'customer_id'     => $customer->id,
    //                 'company_name'    => $validated['companyName'] ?? null,
    //                 'email'           => $validated['email'],
    //                 'phone'           => $validated['phone'] ?? null,
    //                 'address_line_1'  => $validated['addressLine1'],
    //                 'address_line_2'  => $validated['addressLine2'] ?? null,
    //                 'city'            => $validated['city'] ?? null,
    //                 'state'           => $validated['state'] ?? null,
    //                 'zip'             => $validated['zip'] ?? null,
    //                 'country'         => $validated['country'] ?? null,
    //                 'payment_method'  => $validated['paymentMethod'],
    //                 'shipping_method' => $shippingMethod,
    //                 'shipping_data'   => $shippingDataToSave,
    //             ]);

    //             $orderPayload = array_merge([
    //                 'store_id'               => $storeId,
    //                 'user_id'                => $user?->id ?? $existingDraft?->user_id,
    //                 'customer_id'            => $customer->id,
    //                 'billing_information_id' => $billing->id,
    //                 'status'                 => 'Awaiting Payment',
    //                 'shipping_cost'          => $shippingCost,
    //                 'comments'               => $validated['comments'] ?? null,
    //                 'device_type'            => $validated['deviceType'] ?? null,
    //                 'user_type'              => $isGuest ? 'guest' : ($validated['userType'] ?? null),
    //                 'total_amount'           => $totalAmount,
    //                 'currency_code'          => $currencyCode,
    //                 'currency_symbol'        => $currencySymbol,
    //                 'exchange_rate'          => $exchangeRate,
    //                 'discountAmount'         => $convertedDiscount,
    //                 'manualDiscount'         => $manualDiscount,
    //                 'coupon_code'            => $couponCode,
    //                 'is_multi_address'       => false,
    //                 'newsletter'             => $validated['newsletter'] ?? false,
    //             ], $commonOrderFields);

    //             if ($existingDraft) {
    //                 $existingDraft->items()->delete();
    //                 $existingDraft->update(array_merge($orderPayload, $draftConvertFields));
    //                 $order = $existingDraft->fresh();
    //             } else {
    //                 $order = Order::create(array_merge($orderPayload, ['order_number' => '']));
    //                 $order->update(['order_number' => $order->id]);
    //             }

    //             foreach ($validated['products'] as $item) {
    //                 $product = Product::find($item['product_id']);
    //                 if ($product) {
    //                     $order->items()->create([
    //                         'store_id'   => $storeId,
    //                         'product_id' => $product->id,
    //                         'quantity'   => $item['quantity'],
    //                         'price'      => $resolvePrice($product->id, $product->price) * $exchangeRate,
    //                     ]);
    //                     $product->decrement('current_stock', $item['quantity']);
    //                 }
    //             }

    //             $orders[] = $order;
    //             $totalOrderAmount = $totalAmount;
    //         } else {
    //             $destIndex = 0;
    //             foreach ($validated['destinations'] as $dest) {
    //                 $totalAmount = $totalAmountFromPayload;

    //                 $billing = BillingInformation::create([
    //                     'store_id'        => $storeId,
    //                     'first_name'      => $dest['firstName'],
    //                     'last_name'       => $dest['lastName'],
    //                     'customer_id'     => $customer->id,
    //                     'company_name'    => $dest['companyName'] ?? null,
    //                     'email'           => $validated['email'],
    //                     'phone'           => $dest['phone'] ?? null,
    //                     'address_line_1'  => $dest['addressLine1'],
    //                     'address_line_2'  => $dest['addressLine2'] ?? null,
    //                     'city'            => $dest['city'],
    //                     'state'           => $dest['state'],
    //                     'zip'             => $dest['zip'],
    //                     'country'         => $dest['country'],
    //                     'payment_method'  => $validated['paymentMethod'],
    //                     'shipping_method' => $dest['shippingMethod'],
    //                     'shipping_data'   => $dest['shippingData'] ?? null,
    //                 ]);

    //                 $orderPayload = array_merge([
    //                     'store_id'               => $storeId,
    //                     'user_id'                => $user?->id ?? $existingDraft?->user_id,
    //                     'customer_id'            => $customer->id,
    //                     'billing_information_id' => $billing->id,
    //                     'status'                 => 'Awaiting Payment',
    //                     'shipping_cost'          => $dest['shippingCost'],
    //                     'comments'               => $validated['comments'] ?? null,
    //                     'device_type'            => $validated['deviceType'] ?? null,
    //                     'user_type'              => $isGuest ? 'guest' : ($validated['userType'] ?? null),
    //                     'total_amount'           => $totalAmount,
    //                     'currency_code'          => $currencyCode,
    //                     'currency_symbol'        => $currencySymbol,
    //                     'exchange_rate'          => $exchangeRate,
    //                     'discountAmount'         => $convertedDiscount,
    //                     'manualDiscount'         => $manualDiscount,
    //                     'coupon_code'            => $couponCode,
    //                     'is_multi_address'       => true,
    //                     'newsletter'             => $validated['newsletter'] ?? false,
    //                 ], $commonOrderFields);

    //                 if ($existingDraft && $destIndex === 0) {
    //                     $existingDraft->items()->delete();
    //                     $existingDraft->update(array_merge($orderPayload, $draftConvertFields));
    //                     $order = $existingDraft->fresh();
    //                 } else {
    //                     $order = Order::create(array_merge($orderPayload, ['order_number' => '']));
    //                     $order->update(['order_number' => $order->id]);
    //                 }

    //                 foreach ($dest['products'] as $item) {
    //                     $product = Product::find($item['product_id']);
    //                     if ($product) {
    //                         $order->items()->create([
    //                             'store_id'   => $storeId,
    //                             'product_id' => $product->id,
    //                             'quantity'   => $item['quantity'],
    //                             'price'      => $resolvePrice($product->id, $product->price) * $exchangeRate,
    //                         ]);
    //                         $product->decrement('current_stock', $item['quantity']);
    //                     }
    //                 }

    //                 $orders[] = $order;
    //                 $totalOrderAmount += $totalAmount;
    //                 $destIndex++;
    //             }
    //         }

    //         // Stripe billing details
    //         $stripeBillingDetails = null;
    //         try {
    //             \Stripe\Stripe::setApiKey(config('services.stripe.secret'));
    //             $stripeIntent = \Stripe\PaymentIntent::retrieve($validated['paymentIntentId']);
    //             if ($stripeIntent->payment_method) {
    //                 $paymentMethod = \Stripe\PaymentMethod::retrieve($stripeIntent->payment_method, [], $stripeOptions);
    //                 if ($paymentMethod->billing_details) {
    //                     $bd = $paymentMethod->billing_details;
    //                     $stripeBillingDetails = [
    //                         'name'         => $bd->name ?? null,
    //                         'email'        => $bd->email ?? null,
    //                         'phone'        => $bd->phone ?? null,
    //                         'addressLine1' => $bd->address->line1 ?? null,
    //                         'addressLine2' => $bd->address->line2 ?? null,
    //                         'city'         => $bd->address->city ?? null,
    //                         'state'        => $bd->address->state ?? null,
    //                         'zip'          => $bd->address->postal_code ?? null,
    //                         'country'      => $bd->address->country ?? null,
    //                     ];
    //                 }
    //             }
    //         } catch (\Exception $stripeEx) {
    //             Log::warning('Could not fetch Stripe billing details: ' . $stripeEx->getMessage());
    //         }

    //         if ($stripeBillingDetails) {
    //             foreach ($orders as $ord) {
    //                 $ord->update(['billing_address' => $stripeBillingDetails]);
    //             }
    //         }

    //         // Saved addresses
    //         $shippingData = null;
    //         if ($validated['isSaveAddressForShipping'] ?? false) {
    //             $shippingData = $isMulti ? $validated['destinations'][0] : [
    //                 'firstName'    => $validated['firstName'] ?? null,
    //                 'lastName'     => $validated['lastName'] ?? null,
    //                 'companyName'  => $validated['companyName'] ?? null,
    //                 'phone'        => $validated['phone'] ?? null,
    //                 'addressLine1' => $validated['addressLine1'] ?? null,
    //                 'addressLine2' => $validated['addressLine2'] ?? null,
    //                 'city'         => $validated['city'] ?? null,
    //                 'state'        => $validated['state'] ?? null,
    //                 'zip'          => $validated['zip'] ?? null,
    //                 'country'      => $validated['country'] ?? null,
    //             ];
    //         }

    //         $billingData = null;
    //         if ($validated['isSaveAddressForBilling'] ?? false) {
    //             $billingData = $stripeBillingDetails ?? [
    //                 'name'         => ($validated['firstName'] ?? '') . ' ' . ($validated['lastName'] ?? ''),
    //                 'email'        => $validated['email'] ?? null,
    //                 'phone'        => $validated['phone'] ?? null,
    //                 'addressLine1' => $validated['addressLine1'] ?? null,
    //                 'addressLine2' => $validated['addressLine2'] ?? null,
    //                 'city'         => $validated['city'] ?? null,
    //                 'state'        => $validated['state'] ?? null,
    //                 'zip'          => $validated['zip'] ?? null,
    //                 'country'      => $validated['country'] ?? null,
    //             ];
    //         }

    //         if (($shippingData || $billingData) && $user) {
    //             SavedAddress::create([
    //                 'store_id'         => $storeId,
    //                 'user_id'          => $user->id,
    //                 'order_id'         => $orders[0]->id,
    //                 'shipping_address' => $shippingData,
    //                 'billing_address'  => $billingData,
    //             ]);
    //         }

    //         // Risk data
    //         $riskData = ['risk_score' => null, 'risk_level' => 'normal'];
    //         try {
    //             \Stripe\Stripe::setApiKey(config('services.stripe.secret'));
    //             $freshIntent = \Stripe\PaymentIntent::retrieve($validated['paymentIntentId'], ['expand' => ['latest_charge', 'latest_charge.outcome', 'latest_charge.review', 'review']], $stripeOptions);
    //             if (empty($freshIntent->latest_charge)) {
    //                 usleep(800000);
    //                 $freshIntent = \Stripe\PaymentIntent::retrieve($validated['paymentIntentId'], ['expand' => ['latest_charge', 'latest_charge.outcome', 'latest_charge.review', 'review']], $stripeOptions);
    //             }
    //             $charge = null;
    //             if (!empty($freshIntent->latest_charge)) {
    //                 $charge = is_string($freshIntent->latest_charge)
    //                     ? \Stripe\Charge::retrieve($freshIntent->latest_charge, ['expand' => ['outcome', 'review']], $stripeOptions)
    //                     : $freshIntent->latest_charge;
    //             }
    //             $score = null;
    //             $level = null;
    //             if ($charge && !empty($charge->outcome)) {
    //                 $score = isset($charge->outcome->risk_score) ? (int) $charge->outcome->risk_score : null;
    //                 $level = $charge->outcome->risk_level ?? null;
    //             }
    //             $riskData = ['risk_score' => $score, 'risk_level' => $level ?: 'normal'];
    //         } catch (\Exception $e) {
    //             \Log::warning('Could not fetch Stripe risk data: ' . $e->getMessage());
    //         }

    //         Payment::create(array_merge([
    //             'order_id'          => $orders[0]->id,
    //             'stripe_session_id' => $validated['paymentIntentId'],
    //             'amount'            => $totalOrderAmount,
    //             'discountAmount'    => $convertedDiscount,
    //             'payment_status'    => 'authorized',
    //         ], $riskData));

    //         foreach ($orders as $ord) {
    //             $ord->load('billingInformation');
    //             OrderTimeline::addEvent($ord->id, $storeId, 'order_created', 'Order created', ['status' => $ord->status], 'dot');
    //             OrderTimeline::addEvent($ord->id, $storeId, 'status_changed', 'Order status changed', ['previous_status' => 'Incomplete', 'new_status' => $ord->status], 'dot');
    //             OrderTimeline::addEvent($ord->id, $storeId, 'shipping_quote', 'Shipping quote persisted', [
    //                 'shipping_cost'   => $currencySymbol . number_format($ord->shipping_cost, 2),
    //                 'shipping_method' => $ord->billingInformation->shipping_method ?? null,
    //             ], 'dot');
    //             OrderTimeline::addEvent($ord->id, $storeId, 'order_confirmed', 'Order confirmed', [], 'dot');
    //             OrderTimeline::addEvent($ord->id, $storeId, 'payment_authorized', 'Payment authorized', [
    //                 'source'         => ucwords(str_replace('_', ' ', $validated['paymentMethod'] ?? 'N/A')),
    //                 'amount'         => $currencySymbol . number_format($ord->total_amount, 2),
    //                 'payment_intent' => $validated['paymentIntentId'] ?? null,
    //             ], 'payment');
    //         }

    //         // ===================== SYSTEM LOGS START =====================
    //         try {
    //             $customerType = $isGuest ? 'guest' : 'registered';
    //             $email = $validated['email'] ?? null;
    //             $orderIdForLog = $orders[0]->id ?? null;

    //             // Shipping Quote Log — SIRF EK record per order
    //             if (!$isMulti && !empty($ratesResponse['rates'] ?? [])) {
    //                 $destination = [
    //                     'streetAddress1' => $validated['addressLine1'] ?? '',
    //                     'streetAddress2' => $validated['addressLine2'] ?? '',
    //                     'city'           => $validated['city'] ?? '',
    //                     'postcode'       => $validated['zip'] ?? '',
    //                     'stateName'      => $validated['state'] ?? '',
    //                     'stateIso2'      => $validated['state'] ?? '',
    //                     'countryIso2'    => $validated['country'] ?? 'US',
    //                     'addressType'    => 'residential',
    //                     'customAddressFields' => [],
    //                 ];

    //                 $cartItemsForLog = [];
    //                 foreach ($validated['products'] as $item) {
    //                     $product = Product::find($item['product_id']);
    //                     if ($product) {
    //                         $cartItemsForLog[] = [
    //                             'name'       => $product->name ?? '',
    //                             'sku'        => $product->sku ?? null,
    //                             'quantity'   => $item['quantity'],
    //                             'weight'     => $product->weight ?? 0,
    //                             'dimensions' => $product->dimensions,
    //                         ];
    //                     }
    //                 }

    //                 $rates = $ratesResponse['rates'];

    //                 // Module — selected rate ka
    //                 $moduleName = 'Shipping';
    //                 if ($matchedRate) {
    //                     if (!empty($matchedRate['is_fedex']) && $matchedRate['is_fedex'] === true) {
    //                         $moduleName = 'FedEx (fedex)';
    //                     } else {
    //                         $moduleName = $matchedRate['display_name'] ?? 'Shipping';
    //                     }
    //                 } elseif (!empty($rates[0])) {
    //                     $first = $rates[0];
    //                     if (!empty($first['is_fedex']) && $first['is_fedex'] === true) {
    //                         $moduleName = 'FedEx (fedex)';
    //                     } else {
    //                         $moduleName = $first['display_name'] ?? 'Shipping';
    //                     }
    //                 }

    //                 \App\Models\SystemLog::create([
    //                     'store_id'      => $storeId,
    //                     'order_id'      => $orderIdForLog,
    //                     'customer_id'   => $customer->id ?? null,
    //                     'user_id'       => $user?->id,
    //                     'severity'      => 'success',
    //                     'type'          => 'Shipping quote',
    //                     'module'        => $moduleName,
    //                     'summary'       => 'Successfully retrieved shipping quote',
    //                     'customer_type' => $customerType,
    //                     'email'         => $email,
    //                     'logged_at'     => now(),
    //                     'log_data'      => [
    //                         'request' => [
    //                             'date'        => now()->format('jS M Y @ h:i A'),
    //                             'customer'    => $customerType === 'guest' ? 'guest' : trim(($customer->first_name ?? '') . ' ' . ($customer->last_name ?? '')),
    //                             'email'       => $email,
    //                             'destination' => $destination,
    //                             'cart_items'  => $cartItemsForLog,
    //                             'weight'      => $packageInfo['total_weight'] ?? null,
    //                             'weight_unit' => 'LBS',
    //                         ],
    //                         'carrier_quotes' => $rates,
    //                         'matched_rate'   => $matchedRate,
    //                     ],
    //                 ]);
    //             }

    //             // Payment Logs (2 records)
    //             $commonPayment = [
    //                 'store_id'      => $storeId,
    //                 'order_id'      => $orderIdForLog,
    //                 'customer_id'   => $customer->id ?? null,
    //                 'user_id'       => $user?->id,
    //                 'type'          => 'Payment gateway',
    //                 'module'        => 'Credit Card (via Stripe)',
    //                 'customer_type' => $customerType,
    //                 'email'         => $email,
    //                 'logged_at'     => now(),
    //             ];

    //             \App\Models\SystemLog::create(array_merge($commonPayment, [
    //                 'severity' => 'success',
    //                 'summary'  => 'Payment with Credit Card (via Stripe) has been processed successfully for Order ID: ' . $orderIdForLog,
    //                 'log_data' => [
    //                     'transaction_id' => $validated['paymentIntentId'] ?? null,
    //                     'status'         => 'authorized',
    //                     'amount'         => $totalOrderAmount,
    //                     'currency'       => $currencyCode,
    //                     'payment_method' => $validated['paymentMethod'] ?? 'card',
    //                     'message'        => 'Payment processed successfully',
    //                 ],
    //             ]));

    //             \App\Models\SystemLog::create(array_merge($commonPayment, [
    //                 'severity' => 'notice',
    //                 'summary'  => 'Payment with Credit Card (via Stripe) is on an additional step for Order ID: ' . $orderIdForLog,
    //                 'log_data' => [
    //                     'transaction_id' => $validated['paymentIntentId'] ?? null,
    //                     'status'         => 'requires_capture',
    //                     'amount'         => $totalOrderAmount,
    //                     'currency'       => $currencyCode,
    //                     'message'        => 'Additional payment step required',
    //                     'payment_method' => $validated['paymentMethod'] ?? 'card',
    //                 ],
    //             ]));
    //         } catch (\Throwable $logEx) {
    //             \Log::warning('System log failed', ['error' => $logEx->getMessage()]);
    //         }
    //         // ===================== SYSTEM LOGS END =====================

    //         foreach ($orders as $order) {
    //             $order->load('items.product.images', 'billingInformation', 'customer');
    //         }

    //         try {
    //             foreach ($orders as $ord) {
    //                 $ord->load('items.product.images', 'items.product.brand', 'billingInformation', 'customer');
    //                 Mail::to($validated['email'])->send(new OrderPlacedMail($ord, $customer, $storeId));
    //                 $adminEmail = env('MAIL_FROM_SB_ADMIN', 'hkinza575@gmail.com');
    //                 Mail::to($adminEmail)->send(new OrderPlacedMail($ord, $customer, $storeId));
    //             }
    //         } catch (\Exception $mailError) {
    //             Log::error('ORDER EMAIL FAILED', ['error' => $mailError->getMessage()]);
    //         }

    //         // Cart clear
    //         try {
    //             $cartUser = $request->user('sanctum') ?? auth('sanctum')->user();
    //             if (!$cartUser && $request->bearerToken()) {
    //                 $token = \Laravel\Sanctum\PersonalAccessToken::findToken($request->bearerToken());
    //                 $cartUser = $token?->tokenable;
    //             }
    //             if ($cartUser) {
    //                 if ($existingDraft) {
    //                     $draftQuoteToken = $currentQuoteToken;
    //                     if ($draftQuoteToken) {
    //                         \App\Models\Cart::query()
    //                             ->where('store_id', $storeId)
    //                             ->where('user_id', $cartUser->id)
    //                             ->where('quote_token', $draftQuoteToken)
    //                             ->where('isdraftcart', 1)
    //                             ->delete();
    //                         $sessionId = $cartUser ? null : $request->header('X-Session-ID');
    //                         $this->cartContext->setNormalCart($storeId, $cartUser, $sessionId);
    //                     }
    //                 } else {
    //                     \App\Models\Cart::query()
    //                         ->where('store_id', $storeId)
    //                         ->where('user_id', $cartUser->id)
    //                         ->where(function ($q) {
    //                             $q->whereNull('quote_token')->orWhere('quote_token', '');
    //                         })
    //                         ->where(function ($q) {
    //                             $q->where('isdraftcart', 0)->orWhereNull('isdraftcart');
    //                         })
    //                         ->delete();
    //                     $sessionId = $cartUser ? null : $request->header('X-Session-ID');
    //                     $this->cartContext->setNormalCart($storeId, $cartUser, $sessionId);
    //                 }
    //             } else {
    //                 $cartSessionId = $request->header('X-Session-ID');
    //                 if (!empty($cartSessionId)) {
    //                     \App\Models\Cart::query()
    //                         ->where('store_id', $storeId)
    //                         ->where('session_id', $cartSessionId)
    //                         ->whereNull('user_id')
    //                         ->where(function ($q) {
    //                             $q->whereNull('quote_token')->orWhere('quote_token', '');
    //                         })
    //                         ->where(function ($q) {
    //                             $q->where('isdraftcart', 0)->orWhereNull('isdraftcart');
    //                         })
    //                         ->delete();
    //                 }
    //             }
    //         } catch (\Exception $cartEx) {
    //             Log::warning('CART CLEAR AFTER ORDER FAILED', [
    //                 'error' => $cartEx->getMessage(),
    //                 'store_id' => $storeId,
    //                 'order_ids' => collect($orders)->pluck('id'),
    //             ]);
    //         }

    //         // Checkout form clear
    //         try {
    //             $checkoutUser = $currentUser;
    //             $checkoutSessionId = $request->header('X-Session-ID');
    //             $checkoutQuery = CheckoutFormData::query()->where('store_id', $storeId);
    //             if ($checkoutUser) {
    //                 $checkoutQuery->where('user_id', $checkoutUser->id);
    //             } elseif (!empty($checkoutSessionId)) {
    //                 $checkoutQuery->whereNull('user_id')->where('session_id', $checkoutSessionId);
    //             } else {
    //                 $checkoutQuery = null;
    //             }
    //             if ($checkoutQuery) {
    //                 $checkoutQuery->where(function ($query) use ($existingDraft, $currentQuoteToken) {
    //                     $query->where(function ($normalQuery) {
    //                         $normalQuery->whereNull('quote_token')->orWhere('quote_token', '');
    //                     });
    //                     if ($existingDraft && $currentQuoteToken) {
    //                         $query->orWhere('quote_token', $currentQuoteToken);
    //                     }
    //                 });
    //                 $deletedCount = $checkoutQuery->delete();
    //                 Log::info('Checkout form data cleared after order placement', [
    //                     'store_id' => $storeId,
    //                     'user_id' => $checkoutUser?->id,
    //                     'session_id' => $checkoutSessionId,
    //                     'deleted_count' => $deletedCount,
    //                     'order_ids' => collect($orders)->pluck('id')->all(),
    //                 ]);
    //             }
    //         } catch (\Throwable $checkoutEx) {
    //             Log::error('Failed to clear checkout form data after order placement', [
    //                 'store_id' => $storeId,
    //                 'user_id' => $currentUser?->id,
    //                 'error' => $checkoutEx->getMessage(),
    //             ]);
    //         }

    //         return response()->json([
    //             'status'  => true,
    //             'message' => 'Order placed successfully.',
    //             'data'    => OrderResource::collection($orders),
    //         ]);
    //     } catch (\Exception $e) {
    //         return response()->json([
    //             'status'  => false,
    //             'message' => 'Order creation failed',
    //             'error'   => $e->getMessage(),
    //             'line'    => $e->getLine(),
    //             'file'    => $e->getFile(),
    //         ], 500);
    //     }
    // }

    // New Order (Number) Function 12 November 2026
    // public function store(Request $request)
    // {
    //     try {
    //         $validated = $request->validate([
    //             'orderId'        => 'nullable|integer|exists:orders,id',
    //             'userType'       => 'nullable|string|max:100',
    //             'deviceType'     => 'nullable|string|max:1000',
    //             'firstName'      => 'required_if:isMultiAddress,false|string|max:255',
    //             'lastName'       => 'required_if:isMultiAddress,false|string|max:255',
    //             'companyName'    => 'nullable|string|max:255',
    //             'email'          => 'required|email',
    //             'phone'          => 'nullable|string|max:20',
    //             'addressLine1'   => 'required_if:isMultiAddress,false|string|max:255',
    //             'addressLine2'   => 'nullable|string|max:255',
    //             'city'           => 'nullable|string|max:100',
    //             'state'          => 'nullable|string|max:100',
    //             'zip'            => 'nullable|string|max:20',
    //             'country'        => 'nullable|string|max:100',
    //             'newsletter'     => 'nullable|boolean',
    //             'paymentMethod'  => 'required|string|max:100',
    //             'shippingMethod' => 'nullable|string|max:100',
    //             'shippingCost'   => 'nullable|numeric',
    //             'shippingData'   => 'nullable',
    //             'comments'       => 'nullable|string|max:1000',
    //             'discountAmount' => 'nullable|numeric',
    //             'manualDiscount' => 'nullable|numeric',
    //             'paymentIntentId' => 'required|string',
    //             'coupon'         => 'nullable|array',
    //             'coupon.id'      => 'required_with:coupon|integer',
    //             'coupon.couponCode' => 'required_with:coupon|string',
    //             'isMultiAddress' => 'required|boolean',
    //             'ipAddress'      => 'nullable|string|max:45',
    //             'orderPlaceCountry' => 'nullable|string|max:45',
    //             'isSaveAddressForShipping' => 'nullable|boolean',
    //             'isSaveAddressForBilling'  => 'nullable|boolean',
    //             'billingSame'    => 'nullable|boolean',
    //             'amount'         => 'required|integer',
    //             'currency'       => 'nullable|string|size:3',
    //             'selectedCurrency' => 'required|array',
    //             'selectedCurrency.id' => 'required|integer',
    //             'selectedCurrency.exchangeRate' => 'required|numeric',

    //             'method_id'      => 'nullable|integer',
    //             'service_type'   => 'nullable|string',
    //             'destination'    => 'required_with:method_id|array',
    //             'destination.country_code' => 'required_with:destination|string|size:2',
    //             'destination.state'        => 'nullable|string|max:255',
    //             'destination.city'         => 'nullable|string|max:255',
    //             'destination.postal_code'  => 'nullable|string|max:50',

    //             'destinations'   => 'required_if:isMultiAddress,true|array|min:1',
    //             'destinations.*.firstName'      => 'required|string|max:255',
    //             'destinations.*.lastName'       => 'required|string|max:255',
    //             'destinations.*.companyName'    => 'nullable|string|max:255',
    //             'destinations.*.phone'          => 'nullable|string|max:20',
    //             'destinations.*.addressLine1'   => 'required|string|max:255',
    //             'destinations.*.addressLine2'   => 'nullable|string|max:255',
    //             'destinations.*.city'           => 'required|string|max:100',
    //             'destinations.*.state'          => 'required|string|max:100',
    //             'destinations.*.zip'            => 'required|string|max:20',
    //             'destinations.*.country'        => 'required|string|max:100',
    //             'destinations.*.shippingMethod' => 'required',
    //             'destinations.*.shippingCost'   => 'required|numeric',
    //             'destinations.*.shippingData'   => 'nullable',
    //             'destinations.*.products'       => 'required|array|min:1',
    //             'destinations.*.products.*.product_id' => 'required|integer|exists:products,id',
    //             'destinations.*.products.*.quantity'   => 'required|integer|min:1',
    //             'products'       => 'required_if:isMultiAddress,false|array|min:1',
    //             'products.*.product_id' => 'required|integer|exists:products,id',
    //             'products.*.quantity'   => 'required|integer|min:1',
    //         ]);

    //         $storeId = current_store_id();
    //         if (!$storeId) {
    //             return response()->json(['status' => false, 'message' => 'Store not selected'], 400);
    //         }

    //         $stripeSettings = app(StripePaymentSettingsResolver::class)
    //             ->resolve((int) $storeId);

    //         $captureMethod = $stripeSettings['active']
    //             && $stripeSettings['settings']['transactionType'] === 'authorize_capture'
    //                 ? 'automatic'
    //                 : 'manual';

    //         $expectedStripeStatus = $captureMethod === 'automatic'
    //             ? 'succeeded'
    //             : 'requires_capture';

    //         $localPaymentStatus = $captureMethod === 'automatic'
    //             ? 'completed'
    //             : 'authorized';

    //         // ===== CURRENCY FETCH =====
    //         $currencyId = $request->input('selectedCurrency.id');
    //         $currency = \App\Models\Currency::where('store_id', $storeId)
    //             ->where('id', $currencyId)
    //             ->where('enabled', true)
    //             ->first();

    //         if (!$currency) {
    //             return response()->json(['status' => false, 'message' => 'Currency not found'], 404);
    //         }

    //         $exchangeRate = (float) $currency->exchange_rate;
    //         $currencyCode = $currency->code;
    //         $currencySymbol = $currency->symbol;

    //         // ===== COUPON FETCH =====
    //         $discount = 0;
    //         $couponCode = null;

    //         if (!empty($validated['coupon'])) {
    //             $coupon = \App\Models\CouponCode::where('store_id', $storeId)
    //                 ->where('id', $validated['coupon']['id'])
    //                 ->where('couponCode', $validated['coupon']['couponCode'])
    //                 ->where('enabled', true)
    //                 ->first();

    //             if (!$coupon) {
    //                 return response()->json(['status' => false, 'message' => 'Invalid coupon'], 404);
    //             }

    //             $discount = (float) $coupon->discountAmount;
    //             $couponCode = $coupon->couponCode;
    //         }

    //         $manualDiscount = $validated['manualDiscount'] ?? 0;
    //         $isMulti = $validated['isMultiAddress'];
    //         $frontendAmount = (int) $request->input('amount', 0);

    //         $calculatedTotal = 0;
    //         $matchedRate = null;
    //         $shippingCost = $validated['shippingCost'] ?? 0;
    //         $shippingMethod = $validated['shippingMethod'] ?? null;
    //         $shippingDataToSave = $validated['shippingData'] ?? null;
    //         $ratesResponse = null;
    //         $packageInfo = null;

    //         // Converted discount (coupon only)
    //         $convertedDiscount = round($discount * $exchangeRate, 6);

    //         // ===== AMOUNT VERIFICATION =====
    //         if (!$isMulti) {
    //             $totalWeight = 0;
    //             $itemCount = 0;
    //             $baseOrderTotal = 0;

    //             foreach ($validated['products'] as $item) {
    //                 $product = Product::where('store_id', $storeId)->find($item['product_id']);
    //                 if ($product) {
    //                     $convertedPrice = round($product->price * $exchangeRate, 6);
    //                     $calculatedTotal += $convertedPrice * $item['quantity'];

    //                     $salePrice = $product->getAttribute('sale_price');
    //                     $normalPrice = $product->getAttribute('price');
    //                     $unitPrice = $salePrice !== null ? (float) $salePrice : (float) ($normalPrice ?? 0);
    //                     $baseOrderTotal += $unitPrice * $item['quantity'];

    //                     $productWeight = (float) ($product->getAttribute('weight') ?? 0);
    //                     $dimensions = $product->dimensions;
    //                     if (is_string($dimensions)) {
    //                         $decoded = json_decode($dimensions, true);
    //                         $dimensions = (json_last_error() === JSON_ERROR_NONE) ? $decoded : [];
    //                     }
    //                     if (!is_array($dimensions)) $dimensions = [];
    //                     $dimensionWeight = (float) ($dimensions['weight'] ?? 0);
    //                     $weightUsed = $productWeight > 0 ? $productWeight : $dimensionWeight;
    //                     $totalWeight += $weightUsed * $item['quantity'];
    //                     $itemCount += $item['quantity'];
    //                 }
    //             }

    //             if (!empty($validated['method_id']) && !empty($validated['destination'])) {
    //                 $packageInfo = [
    //                     'total_weight'  => round($totalWeight, 2),
    //                     'weight_unit'   => 'LB',
    //                     'order_total'   => round($baseOrderTotal, 2),
    //                     'item_count'    => $itemCount,
    //                     'package_value' => 0,
    //                 ];

    //                 $shippingRateService = app(\App\Services\FedEx\ShippingRateService::class);
    //                 $ratesResponse = $shippingRateService->getCheckoutShippingRates(
    //                     $validated['destination'],
    //                     $packageInfo,
    //                     $storeId,
    //                     null,
    //                     $currency->code
    //                 );

    //                 $rates = $ratesResponse['rates'] ?? [];
    //                 foreach ($rates as $rate) {
    //                     if ((int) $rate['method_id'] === (int) $validated['method_id']) {
    //                         if (!empty($validated['service_type'])) {
    //                             if (($rate['service_type'] ?? '') === $validated['service_type']) {
    //                                 $matchedRate = $rate;
    //                                 break;
    //                             }
    //                         } else {
    //                             $matchedRate = $rate;
    //                             break;
    //                         }
    //                     }
    //                 }

    //                 if ($matchedRate) {
    //                     $shippingCost = (float) $matchedRate['total_charge'];
    //                     $shippingMethod = $matchedRate['service_type'] ?? $shippingMethod;
    //                     $shippingDataToSave = $matchedRate['display_name'] ?? $shippingMethod;
    //                 }
    //             }

    //             $calculatedTotal += $shippingCost;
    //             $calculatedTotal -= $convertedDiscount;
    //             $calculatedTotal -= round($manualDiscount * $exchangeRate, 6);
    //         } else {
    //             foreach ($validated['destinations'] as $dest) {
    //                 foreach ($dest['products'] as $item) {
    //                     $product = Product::where('store_id', $storeId)->find($item['product_id']);
    //                     if ($product) {
    //                         $convertedPrice = round($product->price * $exchangeRate, 6);
    //                         $calculatedTotal += $convertedPrice * $item['quantity'];
    //                     }
    //                 }
    //                 $calculatedTotal += ($dest['shippingCost'] ?? 0);
    //             }
    //             $calculatedTotal -= $convertedDiscount;
    //             $calculatedTotal -= round($manualDiscount * $exchangeRate, 6);
    //         }

    //         if ($calculatedTotal < 0) $calculatedTotal = 0;

    //         $calculatedCents = (int) round($calculatedTotal * 100);

    //         if (abs($calculatedCents - $frontendAmount) > 1) {
    //             return response()->json([
    //                 'status'     => false,
    //                 'message'    => 'Amount mismatch. Order cannot be placed.',
    //                 'calculated' => $calculatedCents,
    //                 'received'   => $frontendAmount,
    //             ], 422);
    //         }

    //         $totalAmountFromPayload = $frontendAmount / 100;
    //         // ===== AMOUNT VERIFICATION END =====

    //         // ===== BAQI PURA ORIGINAL FLOW =====

    //         $orderEmail = strtolower(trim($validated['email']));
    //         $currentUser = $request->user('sanctum') ?? auth('sanctum')->user();

    //         if (!$currentUser && $request->bearerToken()) {
    //             $sanctumToken = \Laravel\Sanctum\PersonalAccessToken::findToken($request->bearerToken());
    //             $currentUser = $sanctumToken?->tokenable;
    //         }

    //         $currentQuoteToken = null;
    //         $existingDraft = null;

    //         if ($currentUser) {
    //             $sessionId = null;
    //             $currentQuoteToken = $this->cartContext->getCurrentQuoteToken($storeId, $currentUser, $sessionId);

    //             if ($currentQuoteToken) {
    //                 try {
    //                     $quotePayload = $this->draftQuote->decode($currentQuoteToken);
    //                 } catch (\Exception $e) {
    //                     return response()->json(['status' => false, 'message' => 'Current draft context is invalid or expired.'], 401);
    //                 }

    //                 $tokenStoreId = (int) ($quotePayload['store_id'] ?? 0);
    //                 $tokenOrderId = (int) ($quotePayload['order_id'] ?? 0);
    //                 $tokenUserId  = (int) ($quotePayload['user_id'] ?? 0);

    //                 if ($tokenStoreId !== (int) $storeId || $tokenUserId !== (int) $currentUser->id) {
    //                     return response()->json(['status' => false, 'message' => 'Draft context does not belong to the authenticated user.'], 403);
    //                 }

    //                 if ($tokenOrderId > 0) {
    //                     $existingDraft = Order::query()
    //                         ->where('id', $tokenOrderId)
    //                         ->where('store_id', $storeId)
    //                         ->where('user_id', $currentUser->id)
    //                         ->where('is_draft', 1)
    //                         ->first();

    //                     if (!$existingDraft) {
    //                         return response()->json(['status' => false, 'message' => 'Draft order not found.'], 404);
    //                     }
    //                 }

    //                 if ($existingDraft) {
    //                     $hasActiveDraftItems = Cart::query()
    //                         ->where('store_id', $storeId)
    //                         ->where('user_id', $currentUser->id)
    //                         ->where('quote_token', $currentQuoteToken)
    //                         ->where('isdraftcart', 1)
    //                         ->exists();

    //                     if (!$hasActiveDraftItems) {
    //                         $this->cartContext->setNormalCart($storeId, $currentUser, null);
    //                         return response()->json(['status' => false, 'message' => 'Draft cart is empty.'], 404);
    //                     }
    //                 }
    //             }
    //         }

    //         $resolvePrice = function (int $productId, $fallbackPrice) use ($existingDraft) {
    //             if ($existingDraft) {
    //                 $row = \App\Models\OrderCartItemProduct::query()
    //                     ->where('order_id', $existingDraft->id)
    //                     ->where('product_id', $productId)
    //                     ->latest('id')
    //                     ->first();
    //                 if ($row) return (float) $row->price;
    //             }
    //             return (float) $fallbackPrice;
    //         };

    //         $existingPayment = Payment::where('stripe_session_id', $validated['paymentIntentId'])->first();
    //         if ($existingPayment) {
    //             if ($existingPayment->payment_status === 'completed') {
    //                 $order = Order::with('items.product.images', 'billingInformation', 'customer')->find($existingPayment->order_id);
    //                 return response()->json(['status' => true, 'message' => 'Order already placed successfully.', 'data' => new OrderResource($order)]);
    //             }
    //             return response()->json(['status' => false, 'message' => 'This payment is already being processed.'], 409);
    //         }

    //         Stripe::setApiKey(config('services.stripe.secret'));
    //         $stripeOptions = config('services.stripe.connect_enabled', false)
    //         ? app(\App\Services\StripeConnectAccountResolver::class)->optionsForRequest($request)
    //         : [];
    //         try {
    //             $stripeIntent = PaymentIntent::retrieve($validated['paymentIntentId'], [], $stripeOptions);
    //         } catch (\Exception $stripeException) {
    //             return response()->json(['status' => false, 'message' => 'Unable to verify payment with Stripe.'], 422);
    //         }

    //         // if ($stripeIntent->status !== 'requires_capture') {
    //         //     return response()->json(['status' => false, 'message' => 'Payment has not been authorized.', 'payment_status' => $stripeIntent->status], 422);
    //         // }

    //         if ($stripeIntent->status !== $expectedStripeStatus) {
    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'Payment verification failed.',
    //                 'payment_status' => $stripeIntent->status,
    //                 'expected_status' => $expectedStripeStatus,
    //             ], 422);
    //         }

    //         $user = auth('sanctum')->user();
    //         $customer = null;
    //         $isGuest = false;

    //         if ($user) {
    //             $customer = $user->customer;
    //         } else {
    //             $user = User::where('email', $validated['email'])->where('userRole', 2)->where('store_id', $storeId)->first();
    //             if (!$user) $isGuest = true;
    //         }

    //         if ($user && !$customer) $customer = $user->customer;

    //         if (!$customer) {
    //             $primary = $validated['isMultiAddress'] ? $validated['destinations'][0] : $validated;
    //             $customer = Customer::create([
    //                 'store_id'       => $storeId,
    //                 'first_name'     => $primary['firstName'] ?? '',
    //                 'last_name'      => $primary['lastName'] ?? '',
    //                 'email'          => $validated['email'],
    //                 'phone'          => $primary['phone'] ?? null,
    //                 'company_name'   => $primary['companyName'] ?? null,
    //                 'address'        => $primary['addressLine1'] ?? '',
    //                 'address_line_2' => $primary['addressLine2'] ?? null,
    //                 'city'           => $primary['city'] ?? null,
    //                 'state'          => $primary['state'] ?? null,
    //                 'zip'            => $primary['zip'] ?? null,
    //                 'country'        => $primary['country'] ?? null,
    //                 'user_type'      => $isGuest ? 'guest' : null,
    //             ]);
    //             if ($user) {
    //                 $user->customer_id = $customer->id;
    //                 $user->save();
    //             }
    //         }

    //         $user = $currentUser;
    //         if (!$user && $request->bearerToken()) {
    //             $token = \Laravel\Sanctum\PersonalAccessToken::findToken($request->bearerToken());
    //             $user = $token?->tokenable;
    //         }

    //         $orderEmail = strtolower(trim($validated['email'] ?? ''));
    //         $sessionId  = $request->header('X-Session-ID');
    //         $userId     = $user?->id;

    //         if ($orderEmail) {
    //             CouponUsage::where('store_id', $storeId)
    //                 ->whereRaw('LOWER(email) = ?', [$orderEmail])
    //                 ->where(function ($q) use ($userId, $sessionId) {
    //                     if ($userId) $q->orWhere('user_id', $userId);
    //                     if ($sessionId) $q->orWhere('session_id', $sessionId);
    //                 })
    //                 ->update(['user_used' => 1]);
    //         }

    //         if ($isGuest) {
    //             try {
    //                 $store = Store::find($storeId);
    //                 $frontendUrl = rtrim($store?->base_url ?? '#', '/');
    //                 $registerLink = $frontendUrl . '/auth/signup';
    //                 Mail::to($validated['email'])->send(new \App\Mail\GuestAccountMail($customer->first_name, $validated['email'], $registerLink, $storeId));
    //             } catch (\Exception $mailEx) {
    //                 Log::error('GUEST ACCOUNT EMAIL FAILED', ['error' => $mailEx->getMessage(), 'email' => $validated['email']]);
    //             }
    //         }

    //         if (!$user && !$isGuest) {
    //             $user = User::where('email', $validated['email'])->first();
    //         }

    //         $orders = [];
    //         $totalOrderAmount = 0;

    //         $commonOrderFields = [
    //             'ip_address'                    => $validated['ipAddress'] ?? $request->ip(),
    //             'order_place_country'           => $validated['orderPlaceCountry'] ?? null,
    //             'is_save_address_for_shipping'  => $validated['isSaveAddressForShipping'] ?? false,
    //             'is_save_address_for_billing'   => $validated['isSaveAddressForBilling'] ?? false,
    //             'billing_same'                  => $validated['billingSame'] ?? true,
    //         ];

    //         $draftConvertFields = [
    //             'is_draft'   => 0,
    //             'isdrafturl' => null,
    //         ];

    //         if (!$isMulti) {
    //             $totalAmount = $totalAmountFromPayload;

    //             $billing = BillingInformation::create([
    //                 'store_id'        => $storeId,
    //                 'first_name'      => $validated['firstName'],
    //                 'last_name'       => $validated['lastName'],
    //                 'customer_id'     => $customer->id,
    //                 'company_name'    => $validated['companyName'] ?? null,
    //                 'email'           => $validated['email'],
    //                 'phone'           => $validated['phone'] ?? null,
    //                 'address_line_1'  => $validated['addressLine1'],
    //                 'address_line_2'  => $validated['addressLine2'] ?? null,
    //                 'city'            => $validated['city'] ?? null,
    //                 'state'           => $validated['state'] ?? null,
    //                 'zip'             => $validated['zip'] ?? null,
    //                 'country'         => $validated['country'] ?? null,
    //                 'payment_method'  => $validated['paymentMethod'],
    //                 'shipping_method' => $shippingMethod,
    //                 'shipping_data'   => $shippingDataToSave,
    //             ]);

    //             $orderPayload = array_merge([
    //                 'store_id'               => $storeId,
    //                 'user_id'                => $user?->id ?? $existingDraft?->user_id,
    //                 'customer_id'            => $customer->id,
    //                 'billing_information_id' => $billing->id,
    //                 'status'                 => 'Awaiting Payment',
    //                 'shipping_cost'          => $shippingCost,
    //                 'comments'               => $validated['comments'] ?? null,
    //                 'device_type'            => $validated['deviceType'] ?? null,
    //                 'user_type'              => $isGuest ? 'guest' : ($validated['userType'] ?? null),
    //                 'total_amount'           => $totalAmount,
    //                 'currency_code'          => $currencyCode,
    //                 'currency_symbol'        => $currencySymbol,
    //                 'exchange_rate'          => $exchangeRate,
    //                 'discountAmount'         => $convertedDiscount,
    //                 'manualDiscount'         => $manualDiscount,
    //                 'coupon_code'            => $couponCode,
    //                 'is_multi_address'       => false,
    //                 'newsletter'             => $validated['newsletter'] ?? false,
    //             ], $commonOrderFields);

    //             if ($existingDraft) {
    //                 $existingDraft->items()->delete();

    //                 // Clear any legacy ID-based number before assigning the configured sequence.
    //                 $existingDraft->update(array_merge(
    //                     $orderPayload,
    //                     $draftConvertFields,
    //                     ['order_number' => null]
    //                 ));

    //                 $order = $existingDraft->fresh();
    //             } else {
    //                 // New processed orders start without a number; the generator assigns it.
    //                 $order = Order::create(array_merge(
    //                     $orderPayload,
    //                     ['order_number' => null]
    //                 ));
    //             }

    //             app(\App\Services\OrderNumberGenerator::class)
    //                 ->assign($order, (int) $storeId);

    //             $order->refresh();

    //             foreach ($validated['products'] as $item) {
    //                 $product = Product::find($item['product_id']);
    //                 if ($product) {
    //                     $order->items()->create([
    //                         'store_id'   => $storeId,
    //                         'product_id' => $product->id,
    //                         'quantity'   => $item['quantity'],
    //                          'price'      => round($resolvePrice($product->id, $product->price) * $exchangeRate, 6), // ← 6 decimal
    //                     ]);
    //                     $product->decrement('current_stock', $item['quantity']);
    //                 }
    //             }

    //             $orders[] = $order;
    //             $totalOrderAmount = $totalAmount;
    //         } else {
    //             $destIndex = 0;
    //             foreach ($validated['destinations'] as $dest) {
    //                 $totalAmount = $totalAmountFromPayload;

    //                 $billing = BillingInformation::create([
    //                     'store_id'        => $storeId,
    //                     'first_name'      => $dest['firstName'],
    //                     'last_name'       => $dest['lastName'],
    //                     'customer_id'     => $customer->id,
    //                     'company_name'    => $dest['companyName'] ?? null,
    //                     'email'           => $validated['email'],
    //                     'phone'           => $dest['phone'] ?? null,
    //                     'address_line_1'  => $dest['addressLine1'],
    //                     'address_line_2'  => $dest['addressLine2'] ?? null,
    //                     'city'            => $dest['city'],
    //                     'state'           => $dest['state'],
    //                     'zip'             => $dest['zip'],
    //                     'country'         => $dest['country'],
    //                     'payment_method'  => $validated['paymentMethod'],
    //                     'shipping_method' => $dest['shippingMethod'],
    //                     'shipping_data'   => $dest['shippingData'] ?? null,
    //                 ]);

    //                 $orderPayload = array_merge([
    //                     'store_id'               => $storeId,
    //                     'user_id'                => $user?->id ?? $existingDraft?->user_id,
    //                     'customer_id'            => $customer->id,
    //                     'billing_information_id' => $billing->id,
    //                     'status'                 => 'Awaiting Payment',
    //                     'shipping_cost'          => $dest['shippingCost'],
    //                     'comments'               => $validated['comments'] ?? null,
    //                     'device_type'            => $validated['deviceType'] ?? null,
    //                     'user_type'              => $isGuest ? 'guest' : ($validated['userType'] ?? null),
    //                     'total_amount'           => $totalAmount,
    //                     'currency_code'          => $currencyCode,
    //                     'currency_symbol'        => $currencySymbol,
    //                     'exchange_rate'          => $exchangeRate,
    //                     'discountAmount'         => $convertedDiscount,
    //                     'manualDiscount'         => $manualDiscount,
    //                     'coupon_code'            => $couponCode,
    //                     'is_multi_address'       => true,
    //                     'newsletter'             => $validated['newsletter'] ?? false,
    //                 ], $commonOrderFields);

    //                 if ($existingDraft && $destIndex === 0) {
    //                     $existingDraft->items()->delete();

    //                     // Clear any legacy ID-based number before assigning the configured sequence.
    //                     $existingDraft->update(array_merge(
    //                         $orderPayload,
    //                         $draftConvertFields,
    //                         ['order_number' => null]
    //                     ));

    //                     $order = $existingDraft->fresh();
    //                 } else {
    //                     // Each destination creates a separate processed order.
    //                     $order = Order::create(array_merge(
    //                         $orderPayload,
    //                         ['order_number' => null]
    //                     ));
    //                 }

    //                 app(\App\Services\OrderNumberGenerator::class)
    //                     ->assign($order, (int) $storeId);

    //                 $order->refresh();

    //                 foreach ($dest['products'] as $item) {
    //                     $product = Product::find($item['product_id']);
    //                     if ($product) {
    //                         $order->items()->create([
    //                             'store_id'   => $storeId,
    //                             'product_id' => $product->id,
    //                             'quantity'   => $item['quantity'],
    //                             'price'      => round($resolvePrice($product->id, $product->price) * $exchangeRate, 6),
    //                         ]);
    //                         $product->decrement('current_stock', $item['quantity']);
    //                     }
    //                 }

    //                 $orders[] = $order;
    //                 $totalOrderAmount += $totalAmount;
    //                 $destIndex++;
    //             }
    //         }

    //         // Stripe billing details
    //         $stripeBillingDetails = null;
    //         try {
    //             \Stripe\Stripe::setApiKey(config('services.stripe.secret'));
                
    //             $stripeIntent = \Stripe\PaymentIntent::retrieve($validated['paymentIntentId'], [], $stripeOptions);
    //             if ($stripeIntent->payment_method) {
    //                 $paymentMethod = \Stripe\PaymentMethod::retrieve($stripeIntent->payment_method, [], $stripeOptions);
    //                 if ($paymentMethod->billing_details) {
    //                     $bd = $paymentMethod->billing_details;
    //                     $stripeBillingDetails = [
    //                         'name'         => $bd->name ?? null,
    //                         'email'        => $bd->email ?? null,
    //                         'phone'        => $bd->phone ?? null,
    //                         'addressLine1' => $bd->address->line1 ?? null,
    //                         'addressLine2' => $bd->address->line2 ?? null,
    //                         'city'         => $bd->address->city ?? null,
    //                         'state'        => $bd->address->state ?? null,
    //                         'zip'          => $bd->address->postal_code ?? null,
    //                         'country'      => $bd->address->country ?? null,
    //                     ];
    //                 }
    //             }
    //         } catch (\Exception $stripeEx) {
    //             Log::warning('Could not fetch Stripe billing details: ' . $stripeEx->getMessage());
    //         }

    //         if ($stripeBillingDetails) {
    //             foreach ($orders as $ord) {
    //                 $ord->update(['billing_address' => $stripeBillingDetails]);
    //             }
    //         }

    //         // Saved addresses
    //         $shippingData = null;
    //         if ($validated['isSaveAddressForShipping'] ?? false) {
    //             $shippingData = $isMulti ? $validated['destinations'][0] : [
    //                 'firstName'    => $validated['firstName'] ?? null,
    //                 'lastName'     => $validated['lastName'] ?? null,
    //                 'companyName'  => $validated['companyName'] ?? null,
    //                 'phone'        => $validated['phone'] ?? null,
    //                 'addressLine1' => $validated['addressLine1'] ?? null,
    //                 'addressLine2' => $validated['addressLine2'] ?? null,
    //                 'city'         => $validated['city'] ?? null,
    //                 'state'        => $validated['state'] ?? null,
    //                 'zip'          => $validated['zip'] ?? null,
    //                 'country'      => $validated['country'] ?? null,
    //             ];
    //         }

    //         $billingData = null;
    //         if ($validated['isSaveAddressForBilling'] ?? false) {
    //             $billingData = $stripeBillingDetails ?? [
    //                 'name'         => ($validated['firstName'] ?? '') . ' ' . ($validated['lastName'] ?? ''),
    //                 'email'        => $validated['email'] ?? null,
    //                 'phone'        => $validated['phone'] ?? null,
    //                 'addressLine1' => $validated['addressLine1'] ?? null,
    //                 'addressLine2' => $validated['addressLine2'] ?? null,
    //                 'city'         => $validated['city'] ?? null,
    //                 'state'        => $validated['state'] ?? null,
    //                 'zip'          => $validated['zip'] ?? null,
    //                 'country'      => $validated['country'] ?? null,
    //             ];
    //         }

    //         if (($shippingData || $billingData) && $user) {
    //             SavedAddress::create([
    //                 'store_id'         => $storeId,
    //                 'user_id'          => $user->id,
    //                 'order_id'         => $orders[0]->id,
    //                 'shipping_address' => $shippingData,
    //                 'billing_address'  => $billingData,
    //             ]);
    //         }

    //         // Risk data
    //         $riskData = ['risk_score' => null, 'risk_level' => 'normal'];
    //         try {
    //             \Stripe\Stripe::setApiKey(config('services.stripe.secret'));
    //             $stripeOptions = $stripeOptions ?? [];
    //             $freshIntent = \Stripe\PaymentIntent::retrieve($validated['paymentIntentId'], ['expand' => ['latest_charge', 'latest_charge.outcome', 'latest_charge.review', 'review']], $stripeOptions);
    //             if (empty($freshIntent->latest_charge)) {
    //                 usleep(800000);
    //                 $freshIntent = \Stripe\PaymentIntent::retrieve($validated['paymentIntentId'], ['expand' => ['latest_charge', 'latest_charge.outcome', 'latest_charge.review', 'review']], $stripeOptions);
    //             }
    //             $charge = null;
    //             if (!empty($freshIntent->latest_charge)) {
    //                 $charge = is_string($freshIntent->latest_charge)
    //                     ? \Stripe\Charge::retrieve($freshIntent->latest_charge, ['expand' => ['outcome', 'review']], $stripeOptions)
    //                     : $freshIntent->latest_charge;
    //             }
    //             $score = null;
    //             $level = null;
    //             if ($charge && !empty($charge->outcome)) {
    //                 $score = isset($charge->outcome->risk_score) ? (int) $charge->outcome->risk_score : null;
    //                 $level = $charge->outcome->risk_level ?? null;
    //             }
    //             $riskData = ['risk_score' => $score, 'risk_level' => $level ?: 'normal'];
    //         } catch (\Exception $e) {
    //             \Log::warning('Could not fetch Stripe risk data: ' . $e->getMessage());
    //         }

    //         Payment::create(array_merge([
    //             'order_id'          => $orders[0]->id,
    //             'stripe_session_id' => $validated['paymentIntentId'],
    //             'amount'            => $totalOrderAmount,
    //             'discountAmount'    => $convertedDiscount,
    //             // 'payment_status'    => 'authorized',
    //             'payment_status' => $localPaymentStatus,
    //         ], $riskData));

    //         foreach ($orders as $ord) {
    //             $ord->load('billingInformation');
    //             OrderTimeline::addEvent($ord->id, $storeId, 'order_created', 'Order created', ['status' => $ord->status], 'dot');
    //             OrderTimeline::addEvent($ord->id, $storeId, 'status_changed', 'Order status changed', ['previous_status' => 'Incomplete', 'new_status' => $ord->status], 'dot');
    //             OrderTimeline::addEvent($ord->id, $storeId, 'shipping_quote', 'Shipping quote persisted', [
    //                 'shipping_cost'   => $currencySymbol . number_format($ord->shipping_cost, 2),
    //                 'shipping_method' => $ord->billingInformation->shipping_method ?? null,
    //             ], 'dot');
    //             OrderTimeline::addEvent($ord->id, $storeId, 'order_confirmed', 'Order confirmed', [], 'dot');
    //             // OrderTimeline::addEvent($ord->id, $storeId, 'payment_authorized', 'Payment authorized', [
    //             $paymentEvent = $captureMethod === 'automatic' ? 'payment_completed' : 'payment_authorized';
    //             $paymentTitle = $captureMethod === 'automatic' ? 'Payment completed' : 'Payment authorized';

    //             OrderTimeline::addEvent($ord->id, $storeId, $paymentEvent, $paymentTitle, [
    //                 'source'         => ucwords(str_replace('_', ' ', $validated['paymentMethod'] ?? 'N/A')),
    //                 'amount'         => $currencySymbol . number_format($ord->total_amount, 2),
    //                 'payment_intent' => $validated['paymentIntentId'] ?? null,
    //             ], 'payment');
    //         }

    //         // ===================== SYSTEM LOGS START =====================
    //         try {
    //             $customerType = $isGuest ? 'guest' : 'registered';
    //             $email = $validated['email'] ?? null;
    //             $orderIdForLog = $orders[0]->id ?? null;

    //             // Shipping Quote Log — SIRF EK record per order
    //             if (!$isMulti && !empty($ratesResponse['rates'] ?? [])) {
    //                 $destination = [
    //                     'streetAddress1' => $validated['addressLine1'] ?? '',
    //                     'streetAddress2' => $validated['addressLine2'] ?? '',
    //                     'city'           => $validated['city'] ?? '',
    //                     'postcode'       => $validated['zip'] ?? '',
    //                     'stateName'      => $validated['state'] ?? '',
    //                     'stateIso2'      => $validated['state'] ?? '',
    //                     'countryIso2'    => $validated['country'] ?? 'US',
    //                     'addressType'    => 'residential',
    //                     'customAddressFields' => [],
    //                 ];

    //                 $cartItemsForLog = [];
    //                 foreach ($validated['products'] as $item) {
    //                     $product = Product::find($item['product_id']);
    //                     if ($product) {
    //                         $cartItemsForLog[] = [
    //                             'product_id' => $product->id,
    //                             'name'       => $product->name ?? '',
    //                             'sku'        => $product->sku ?? null,
    //                             'quantity'   => $item['quantity'],
    //                             'weight'     => $product->weight ?? 0,
    //                             'dimensions' => $product->dimensions,
    //                         ];
    //                     }
    //                 }

    //                 $rates = $ratesResponse['rates'];

    //                 // Module — selected rate ka
    //                 $moduleName = 'Shipping';
    //                 if ($matchedRate) {
    //                     if (!empty($matchedRate['is_fedex']) && $matchedRate['is_fedex'] === true) {
    //                         $moduleName = 'FedEx (fedex)';
    //                     } else {
    //                         $moduleName = $matchedRate['display_name'] ?? 'Shipping';
    //                     }
    //                 } elseif (!empty($rates[0])) {
    //                     $first = $rates[0];
    //                     if (!empty($first['is_fedex']) && $first['is_fedex'] === true) {
    //                         $moduleName = 'FedEx (fedex)';
    //                     } else {
    //                         $moduleName = $first['display_name'] ?? 'Shipping';
    //                     }
    //                 }

    //                 \App\Models\SystemLog::create([
    //                     'store_id'      => $storeId,
    //                     'order_id'      => $orderIdForLog,
    //                     'customer_id'   => $customer->id ?? null,
    //                     'user_id'       => $user?->id,
    //                     'severity'      => 'success',
    //                     'type'          => 'Shipping quote',
    //                     'module'        => $moduleName,
    //                     'summary'       => 'Successfully retrieved shipping quote',
    //                     'customer_type' => $customerType,
    //                     'email'         => $email,
    //                     'logged_at'     => now(),
    //                     'log_data'      => [
    //                         'request' => [
    //                             'date'        => now()->format('jS M Y @ h:i A'),
    //                             'customer'    => $customerType === 'guest' ? 'guest' : trim(($customer->first_name ?? '') . ' ' . ($customer->last_name ?? '')),
    //                             'email'       => $email,
    //                             'destination' => $destination,
    //                             'cart_items'  => $cartItemsForLog,
    //                             'weight'      => $packageInfo['total_weight'] ?? null,
    //                             'weight_unit' => 'LBS',
    //                         ],
    //                         'carrier_quotes' => $rates,
    //                         'matched_rate'   => $matchedRate,
    //                     ],
    //                 ]);
    //             }

    //             // Payment Logs (2 records)
    //             $commonPayment = [
    //                 'store_id'      => $storeId,
    //                 'order_id'      => $orderIdForLog,
    //                 'customer_id'   => $customer->id ?? null,
    //                 'user_id'       => $user?->id,
    //                 'type'          => 'Payment gateway',
    //                 'module'        => 'Credit Card (via Stripe)',
    //                 'customer_type' => $customerType,
    //                 'email'         => $email,
    //                 'logged_at'     => now(),
    //             ];

    //             \App\Models\SystemLog::create(array_merge($commonPayment, [
    //                 'severity' => 'success',
    //                 'summary'  => 'Payment with Credit Card (via Stripe) has been processed successfully for Order ID: ' . $orderIdForLog,
    //                 'log_data' => [
    //                     'transaction_id' => $validated['paymentIntentId'] ?? null,
    //                     'status'         => 'authorized',
    //                     'amount'         => $totalOrderAmount,
    //                     'currency'       => $currencyCode,
    //                     'payment_method' => $validated['paymentMethod'] ?? 'card',
    //                     'message'        => 'Payment processed successfully',
    //                 ],
    //             ]));

    //             \App\Models\SystemLog::create(array_merge($commonPayment, [
    //                 'severity' => 'notice',
    //                 'summary'  => 'Payment with Credit Card (via Stripe) is on an additional step for Order ID: ' . $orderIdForLog,
    //                 'log_data' => [
    //                     'transaction_id' => $validated['paymentIntentId'] ?? null,
    //                     'status'         => 'requires_capture',
    //                     'amount'         => $totalOrderAmount,
    //                     'currency'       => $currencyCode,
    //                     'message'        => 'Additional payment step required',
    //                     'payment_method' => $validated['paymentMethod'] ?? 'card',
    //                 ],
    //             ]));
    //         } catch (\Throwable $logEx) {
    //             \Log::warning('System log failed', ['error' => $logEx->getMessage()]);
    //         }
    //         // ===================== SYSTEM LOGS END =====================

    //         foreach ($orders as $order) {
    //             $order->load('items.product.images', 'billingInformation', 'customer');
    //         }

    //         try {
    //             foreach ($orders as $ord) {
    //                 $ord->load('items.product.images', 'items.product.brand', 'billingInformation', 'customer');
    //                 Mail::to($validated['email'])->send(new OrderPlacedMail($ord, $customer, $storeId));
    //                 $adminEmail = env('MAIL_FROM_SB_ADMIN', 'hkinza575@gmail.com');
    //                 Mail::to($adminEmail)->send(new OrderPlacedMail($ord, $customer, $storeId));
    //             }
    //         } catch (\Exception $mailError) {
    //             Log::error('ORDER EMAIL FAILED', ['error' => $mailError->getMessage()]);
    //         }

    //         // Cart clear
    //         try {
    //             $cartUser = $request->user('sanctum') ?? auth('sanctum')->user();
    //             if (!$cartUser && $request->bearerToken()) {
    //                 $token = \Laravel\Sanctum\PersonalAccessToken::findToken($request->bearerToken());
    //                 $cartUser = $token?->tokenable;
    //             }
    //             if ($cartUser) {
    //                 if ($existingDraft) {
    //                     $draftQuoteToken = $currentQuoteToken;
    //                     if ($draftQuoteToken) {
    //                         \App\Models\Cart::query()
    //                             ->where('store_id', $storeId)
    //                             ->where('user_id', $cartUser->id)
    //                             ->where('quote_token', $draftQuoteToken)
    //                             ->where('isdraftcart', 1)
    //                             ->delete();
    //                         $sessionId = $cartUser ? null : $request->header('X-Session-ID');
    //                         $this->cartContext->setNormalCart($storeId, $cartUser, $sessionId);
    //                     }
    //                 } else {
    //                     \App\Models\Cart::query()
    //                         ->where('store_id', $storeId)
    //                         ->where('user_id', $cartUser->id)
    //                         ->where(function ($q) {
    //                             $q->whereNull('quote_token')->orWhere('quote_token', '');
    //                         })
    //                         ->where(function ($q) {
    //                             $q->where('isdraftcart', 0)->orWhereNull('isdraftcart');
    //                         })
    //                         ->delete();
    //                     $sessionId = $cartUser ? null : $request->header('X-Session-ID');
    //                     $this->cartContext->setNormalCart($storeId, $cartUser, $sessionId);
    //                 }
    //             } else {
    //                 $cartSessionId = $request->header('X-Session-ID');
    //                 if (!empty($cartSessionId)) {
    //                     \App\Models\Cart::query()
    //                         ->where('store_id', $storeId)
    //                         ->where('session_id', $cartSessionId)
    //                         ->whereNull('user_id')
    //                         ->where(function ($q) {
    //                             $q->whereNull('quote_token')->orWhere('quote_token', '');
    //                         })
    //                         ->where(function ($q) {
    //                             $q->where('isdraftcart', 0)->orWhereNull('isdraftcart');
    //                         })
    //                         ->delete();
    //                 }
    //             }
    //         } catch (\Exception $cartEx) {
    //             Log::warning('CART CLEAR AFTER ORDER FAILED', [
    //                 'error' => $cartEx->getMessage(),
    //                 'store_id' => $storeId,
    //                 'order_ids' => collect($orders)->pluck('id'),
    //             ]);
    //         }

    //         // Checkout form clear
    //         try {
    //             $checkoutUser = $currentUser;
    //             $checkoutSessionId = $request->header('X-Session-ID');
    //             $checkoutQuery = CheckoutFormData::query()->where('store_id', $storeId);
    //             if ($checkoutUser) {
    //                 $checkoutQuery->where('user_id', $checkoutUser->id);
    //             } elseif (!empty($checkoutSessionId)) {
    //                 $checkoutQuery->whereNull('user_id')->where('session_id', $checkoutSessionId);
    //             } else {
    //                 $checkoutQuery = null;
    //             }
    //             if ($checkoutQuery) {
    //                 $checkoutQuery->where(function ($query) use ($existingDraft, $currentQuoteToken) {
    //                     $query->where(function ($normalQuery) {
    //                         $normalQuery->whereNull('quote_token')->orWhere('quote_token', '');
    //                     });
    //                     if ($existingDraft && $currentQuoteToken) {
    //                         $query->orWhere('quote_token', $currentQuoteToken);
    //                     }
    //                 });
    //                 $deletedCount = $checkoutQuery->delete();
    //                 Log::info('Checkout form data cleared after order placement', [
    //                     'store_id' => $storeId,
    //                     'user_id' => $checkoutUser?->id,
    //                     'session_id' => $checkoutSessionId,
    //                     'deleted_count' => $deletedCount,
    //                     'order_ids' => collect($orders)->pluck('id')->all(),
    //                 ]);
    //             }
    //         } catch (\Throwable $checkoutEx) {
    //             Log::error('Failed to clear checkout form data after order placement', [
    //                 'store_id' => $storeId,
    //                 'user_id' => $currentUser?->id,
    //                 'error' => $checkoutEx->getMessage(),
    //             ]);
    //         }

    //         return response()->json([
    //             'status'  => true,
    //             'message' => 'Order placed successfully.',
    //             'data'    => OrderResource::collection($orders),
    //         ]);
    //     } catch (\Exception $e) {
    //         return response()->json([
    //             'status'  => false,
    //             'message' => 'Order creation failed',
    //             'error'   => $e->getMessage(),
    //             'line'    => $e->getLine(),
    //             'file'    => $e->getFile(),
    //         ], 500);
    //     }
    // }

    /**
     * Stage of store() for Stripe Checkout Sessions: null for the
     * PaymentIntent and offline checkout (unchanged), 'quote' to validate and
     * re-price a checkout for POST web/checkout/stripe-session without
     * writing anything, 'complete' to create the order of a paid session.
     */
    private ?string $checkoutSessionStage = null;

    /** Result of the 'quote' stage. */
    private ?array $checkoutSessionQuote = null;

    /** Verified pending checkout, Stripe session, PaymentIntent and account options for the 'complete' stage. */
    private ?array $checkoutSessionContext = null;

    /**
     * POST web/checkout/stripe-session: create a Stripe Checkout Session for
     * the re-priced checkout and keep the payload until it is paid.
     */
    public function createStripeCheckoutSession(Request $request)
    {
        $request->validate([
            'currency' => 'nullable|string|size:3',
            'stripeCurrency' => 'nullable|string|size:3',
        ]);

        if ($this->offlineCheckoutMethodCode($request->input('paymentMethodCode')) !== null) {
            return response()->json([
                'status' => false,
                'message' => 'Checkout Sessions are used only for Stripe payments.',
            ], 422);
        }

        // Who starts the checkout, as place-order records it (the order itself
        // may be created later by Stripe's webhook).
        $startedFrom = \App\Support\ClientIp::forOrder(
            $request,
            is_string($request->input('ipAddress')) ? $request->input('ipAddress') : null,
            is_string($request->input('orderPlaceCountry')) ? $request->input('orderPlaceCountry') : null
        );
        $request->merge(['ipAddress' => $startedFrom['ip'], 'orderPlaceCountry' => $startedFrom['country']]);

        // Same validation, store, currency, account, shipping, coupon and
        // pricing checks as place-order; nothing is written.
        $this->checkoutSessionStage = 'quote';
        $this->checkoutSessionQuote = null;
        try {
            $response = $this->store($request);
        } finally {
            $this->checkoutSessionStage = null;
        }
        $quote = $this->checkoutSessionQuote;
        $this->checkoutSessionQuote = null;
        if ($quote === null) {
            return $response;
        }

        // The session is created in the charge currency only. A display
        // currency (e.g. PKR) is charged in the store currency (e.g. USD).
        foreach (['currency', 'stripeCurrency'] as $field) {
            $value = $request->input($field);
            if (is_string($value) && $value !== '' && strtoupper($value) !== $quote['currency']) {
                return response()->json([
                    'status' => false,
                    'message' => "{$field} {$value} does not match the charge currency {$quote['currency']}. Reload the payment methods and try again.",
                    'chargeCurrency' => $quote['currency'],
                ], 422);
            }
        }

        $storeId = (int) $quote['storeId'];
        $storeName = trim((string) (current_store_registry()->name ?? ''));
        $payload = \Illuminate\Support\Arr::except($request->all(), ['checkoutSessionId', 'paymentIntentId', 'savePaymentMethod']);

        try {
            $created = app(\App\Services\StripeCheckoutSessionService::class)->create($quote + [
                'productName' => $storeName !== '' ? "Order from {$storeName}" : 'Order',
                'returnUrl' => store_frontend_url($storeId) . '/checkout/complete?session_id={CHECKOUT_SESSION_ID}',
            ], $payload, $quote['userId'], $request->header('X-Session-ID'));
        } catch (\Throwable $sessionError) {
            // Never a 502: Cloudflare replaces an origin 502 with its own
            // "error code: 502" page, so the shopper and support would see
            // nothing. The pending checkout was already deleted by the
            // service; no order or charge exists. The reference ties the
            // response to this log entry and to Stripe's request log.
            return $this->checkoutSessionCreationFailed($sessionError, $storeId, $quote);
        }

        return response()->json([
            'status' => true,
            'message' => 'Checkout session created.',
            'data' => [
                'clientSecret' => $created['session']->client_secret,
                'sessionId' => $created['session']->id,
            ],
        ]);
    }

    /**
     * Controlled JSON for a Checkout Session Stripe did not create.
     *
     * Stripe outages, connection failures and rate limits are 503 (safe to
     * retry the same request); a request Stripe rejected (configuration,
     * parameters, keys, account permissions) or any other failure is 500
     * and needs the store's attention. Both carry a referenceId that is
     * logged with Stripe's request id and error details.
     */
    private function checkoutSessionCreationFailed(\Throwable $error, int $storeId, array $quote): \Illuminate\Http\JsonResponse
    {
        $referenceId = (string) \Illuminate\Support\Str::uuid();
        $isStripeError = $error instanceof \Stripe\Exception\ApiErrorException;
        $retryable = $error instanceof \Stripe\Exception\ApiConnectionException
            || $error instanceof \Stripe\Exception\RateLimitException
            || ($isStripeError && (int) $error->getHttpStatus() >= 500);

        Log::error('Stripe Checkout Session could not be created.', [
            'reference_id' => $referenceId,
            'store_id' => $storeId,
            'stripe_account_id' => $quote['stripeOptions']['stripe_account'] ?? null,
            'livemode' => $quote['livemode'] ?? null,
            'currency' => $quote['currency'] ?? null,
            'amount' => $quote['amount'] ?? null,
            'exception_type' => get_class($error),
            'stripe_request_id' => $isStripeError ? $error->getRequestId() : null,
            'stripe_http_status' => $isStripeError ? $error->getHttpStatus() : null,
            'stripe_error_type' => $isStripeError ? ($error->getError()->type ?? null) : null,
            'stripe_error_code' => $isStripeError ? $error->getStripeCode() : null,
            'stripe_error_param' => $isStripeError ? ($error->getError()->param ?? null) : null,
            // Stripe's message names the parameter, never a key or card data.
            'error_message' => $isStripeError ? $error->getMessage() : null,
        ]);

        return response()->json([
            'status' => false,
            'message' => $retryable
                ? 'The payment provider is temporarily unavailable. Please try again in a moment.'
                : 'The payment could not be started. Please try again later or contact the store with reference ' . $referenceId . '.',
            'reason' => 'checkout_session_failed',
            'retryable' => $retryable,
            'referenceId' => $referenceId,
            'stripeErrorCode' => $isStripeError ? $error->getStripeCode() : null,
        ], $retryable ? 503 : 500);
    }

    /**
     * GET web/checkout/stripe-session/{sessionId}: the Checkout Session's
     * state as Stripe reports it now, for the return page and support.
     *
     * Read-only: it never creates or changes an order (place-order with
     * checkoutSessionId or the webhook does). Only the shopper who started
     * the checkout can read it: the signed-in customer, or a guest with the
     * same X-Session-ID or the checkout email. Anything else is a 404.
     */
    public function showStripeCheckoutSession(Request $request, string $sessionId)
    {
        $storeId = current_store_id();
        if (!$storeId) {
            return response()->json(['status' => false, 'message' => 'Store not selected'], 400);
        }
        if (!preg_match('/\Acs_[A-Za-z0-9_]{1,250}\z/', $sessionId)) {
            return response()->json(['status' => false, 'message' => 'Checkout session not found.'], 404);
        }

        $pending = \App\Models\StripeCheckoutSession::where('store_id', $storeId)
            ->where('stripe_session_id', $sessionId)
            ->first();
        if (!$pending || !$this->ownsCheckoutSession($request, $pending, (int) $storeId)) {
            return response()->json(['status' => false, 'message' => 'Checkout session not found.'], 404);
        }

        $sessions = app(\App\Services\StripeCheckoutSessionService::class);
        $verification = null;
        if ($pending->order_id === null && $pending->status !== \App\Models\StripeCheckoutSession::FAILED) {
            try {
                $verification = $sessions->verifyPaid($pending);
            } catch (\Throwable $exception) {
                Log::warning('Stripe Checkout Session status could not be read.', [
                    'store_id' => $storeId,
                    'checkout_session_id' => $pending->stripe_session_id,
                    'exception_type' => get_class($exception),
                ]);

                return response()->json([
                    'status' => false,
                    'message' => 'The payment status could not be read from Stripe. Try again shortly.',
                    'data' => $this->checkoutSessionStatusData($pending->fresh(), null),
                ], 503);
            }

            // Same bookkeeping as completion; never an order from here.
            if ($verification['reason'] === 'session_expired') {
                $sessions->mark($pending, \App\Models\StripeCheckoutSession::EXPIRED, 'session_expired');
            } elseif ($verification['reason'] === 'awaiting_payment') {
                $sessions->mark($pending, \App\Models\StripeCheckoutSession::AWAITING_PAYMENT);
            }
        }

        return response()->json([
            'status' => true,
            'data' => $this->checkoutSessionStatusData($pending->fresh(), $verification),
        ]);
    }

    /** The shopper who started this checkout (signed-in customer, or guest by session or email). */
    private function ownsCheckoutSession(Request $request, \App\Models\StripeCheckoutSession $pending, int $storeId): bool
    {
        $user = $request->user('sanctum') ?? auth('sanctum')->user();
        if ($pending->user_id !== null) {
            return $user && (int) $user->id === (int) $pending->user_id;
        }

        $requestSession = $this->normalizeGuestSessionId($request->header('X-Session-ID'));
        if ($requestSession !== null && $requestSession === $this->normalizeGuestSessionId($pending->cart_session_id)) {
            return true;
        }

        $email = trim((string) $request->query('email', ''));
        if ($email === '') {
            return false;
        }
        $checkoutEmail = is_array($pending->payload) ? ($pending->payload['email'] ?? null) : null;
        if ($checkoutEmail === null && $pending->order_id !== null) {
            $checkoutEmail = optional(Order::with('billingInformation')->where('store_id', $storeId)->find($pending->order_id)?->billingInformation)->email;
        }

        return is_string($checkoutEmail) && strcasecmp(trim($checkoutEmail), $email) === 0;
    }

    /** camelCase status of a pending checkout, with Stripe's live state when read. */
    private function checkoutSessionStatusData(\App\Models\StripeCheckoutSession $pending, ?array $verification): array
    {
        $session = $verification['session'] ?? null;
        $intent = $verification['intent'] ?? null;
        $presentment = $session->presentment_details ?? null;
        $orderNumber = $pending->order_id !== null
            ? Order::where('store_id', $pending->store_id)->whereKey($pending->order_id)->value('order_number')
            : null;

        return [
            'sessionId' => $pending->stripe_session_id,
            // pending | awaiting_payment | completed | failed | expired
            'checkoutStatus' => $pending->status,
            'reason' => $verification['reason'] ?? $pending->failure_reason,
            // Stripe's own values, when Stripe was asked (null otherwise).
            'stripeStatus' => $session->status ?? null,
            'paymentStatus' => $session->payment_status ?? null,
            'paymentIntentStatus' => $intent->status ?? null,
            // Paid (or authorized, for authorize-only stores) and matching the checkout.
            'paid' => $pending->order_id !== null || (bool) ($verification['paid'] ?? false),
            'orderCreated' => $pending->order_id !== null,
            'orderNumber' => $orderNumber !== null ? (string) $orderNumber : null,
            'paymentIntentId' => $pending->payment_intent_id ?? ($intent->id ?? null),
            // The charge: currency and Stripe minor units of the re-priced order total.
            'currency' => $pending->currency,
            'amount' => (int) $pending->amount,
            'amountDecimal' => app(\App\Services\CurrencyConverter::class)->fromMinorUnits((int) $pending->amount, $pending->currency),
            // What the shopper paid with Adaptive Pricing (null when it was not used).
            'presentmentCurrency' => $pending->presentment_currency
                ?? (isset($presentment->presentment_currency) ? strtoupper((string) $presentment->presentment_currency) : null),
            'presentmentAmount' => $pending->presentment_amount
                ?? (isset($presentment->presentment_amount) ? (int) $presentment->presentment_amount : null),
            'captureMethod' => $pending->capture_method,
            'livemode' => (bool) $pending->livemode,
            'expiresAt' => $pending->expires_at?->toIso8601String(),
            'completedAt' => $pending->completed_at?->toIso8601String(),
            // Mismatched paid session only (else null): canceled | refunded |
            // manual_review | not_charged | pending_release | release_failed.
            'paymentReleaseStatus' => $pending->payment_release_status,
        ];
    }

    /**
     * place-order with checkoutSessionId: create the order of a paid Checkout
     * Session from its stored payload (or return it if it already exists).
     */
    private function completeStripeCheckoutSession(Request $request)
    {
        $request->validate([
            'checkoutSessionId' => 'required|string|starts_with:cs_|max:255',
            'email' => 'nullable|email',
        ]);

        $storeId = current_store_id();
        if (!$storeId) {
            return response()->json(['status' => false, 'message' => 'Store not selected'], 400);
        }

        $pending = \App\Models\StripeCheckoutSession::where('store_id', $storeId)
            ->where('stripe_session_id', $request->input('checkoutSessionId'))
            ->first();
        if (!$pending) {
            return response()->json(['status' => false, 'message' => 'Checkout session not found.'], 404);
        }

        // A paid session that did not match its checkout: the recorded
        // outcome, exactly as the first completion call returned it.
        if ($this->isSettledUnmatchedCheckout($pending)) {
            return $this->checkoutSessionUnmatchedResponse($pending);
        }

        // Failed or expired: nothing to complete (its data is already gone).
        if ($pending->order_id === null && in_array($pending->status, [\App\Models\StripeCheckoutSession::EXPIRED, \App\Models\StripeCheckoutSession::FAILED], true)) {
            return response()->json([
                'status' => false,
                'message' => 'This checkout session can no longer be completed.',
                'reason' => $pending->failure_reason ?? $pending->status,
            ], 409);
        }

        // Only the shopper who started this checkout.
        $user = $request->user('sanctum') ?? auth('sanctum')->user();
        if ($pending->user_id !== null) {
            if (!$user || (int) $user->id !== (int) $pending->user_id) {
                return response()->json(['status' => false, 'message' => 'This checkout belongs to another customer.'], 403);
            }
        } else {
            $checkoutEmail = is_array($pending->payload) ? ($pending->payload['email'] ?? null) : null;
            if ($checkoutEmail === null && $pending->order_id !== null) {
                $checkoutEmail = optional(Order::with('billingInformation')->where('store_id', $storeId)->find($pending->order_id)?->billingInformation)->email;
            }
            if (!is_string($checkoutEmail) || strcasecmp(trim($checkoutEmail), trim((string) $request->input('email'))) !== 0) {
                return response()->json(['status' => false, 'message' => 'This checkout belongs to another customer.'], 403);
            }
        }

        return $this->runCheckoutSessionCompletion($pending, $request, $user);
    }

    /**
     * checkout.session.completed / async_payment_succeeded: create the order
     * when the browser never called place-order. The tenant connection is
     * already selected by the webhook controller.
     */
    public function completeCheckoutSessionFromWebhook(\App\Models\StripeCheckoutSession $pending, object $centralStore): \Illuminate\Http\JsonResponse
    {
        $base = Request::create('/api/web/orders/place-order', 'POST');
        $base->attributes->set('resolved_store', $centralStore);
        $base->attributes->set('tenant_store', $centralStore);
        $base->attributes->set('store_hash', $centralStore->store_hash ?? null);

        $user = $pending->user_id !== null ? User::find($pending->user_id) : null;
        if ($pending->user_id !== null && !$user) {
            return response()->json(['status' => false, 'message' => 'The customer of this checkout no longer exists.'], 422);
        }
        $base->setUserResolver(fn () => $user);

        $previousConnection = DB::getDefaultConnection();
        DB::setDefaultConnection('tenant');
        try {
            return $this->runCheckoutSessionCompletion($pending, $base, $user);
        } finally {
            DB::setDefaultConnection($previousConnection);
        }
    }

    private function runCheckoutSessionCompletion(\App\Models\StripeCheckoutSession $pending, Request $base, $user): \Illuminate\Http\JsonResponse
    {
        if ($pending->order_id !== null) {
            return $this->checkoutSessionOrderResponse($pending);
        }
        if ($this->isSettledUnmatchedCheckout($pending)) {
            return $this->checkoutSessionUnmatchedResponse($pending);
        }
        if (in_array($pending->status, [\App\Models\StripeCheckoutSession::EXPIRED, \App\Models\StripeCheckoutSession::FAILED], true)) {
            return response()->json([
                'status' => false,
                'message' => 'This checkout session can no longer be completed.',
                'reason' => $pending->failure_reason ?? $pending->status,
            ], 409);
        }

        $sessions = app(\App\Services\StripeCheckoutSessionService::class);
        try {
            $verification = $sessions->verifyPaid($pending);
        } catch (\Throwable $exception) {
            Log::warning('Stripe Checkout Session could not be verified.', [
                'store_id' => $pending->store_id,
                'checkout_session_id' => $pending->stripe_session_id,
                'exception_type' => get_class($exception),
            ]);

            return response()->json([
                'status' => false,
                'message' => 'The payment could not be confirmed with Stripe. Do not pay again; the order is created as soon as Stripe confirms it.',
            ], 503);
        }

        if (!$verification['paid']) {
            $reason = $verification['reason'];
            if ($reason === 'awaiting_payment') {
                $sessions->mark($pending, \App\Models\StripeCheckoutSession::AWAITING_PAYMENT);
            } elseif ($reason === 'session_expired') {
                $sessions->mark($pending, \App\Models\StripeCheckoutSession::EXPIRED, $reason);
            } elseif (in_array($reason, ['amount_mismatch', 'session_mismatch'], true)) {
                Log::critical('Stripe Checkout Session does not match its pending checkout; no order was created.', [
                    'store_id' => $pending->store_id,
                    'checkout_session_id' => $pending->stripe_session_id,
                    'reason' => $reason,
                ]);

                // Paid but never an order: record it and release the money
                // when it provably belongs to this checkout (else manual
                // review). Locked and idempotent across place-order retries
                // and the webhook.
                $recorded = $sessions->recoverUnmatchedPayment($pending, $verification);
                if ($recorded->order_id !== null) {
                    return $this->checkoutSessionOrderResponse($recorded);
                }

                return $this->checkoutSessionUnmatchedResponse($recorded, $reason);
            }

            return response()->json([
                'status' => false,
                'message' => $reason === 'awaiting_payment'
                    ? 'The payment for this checkout is not complete yet.'
                    : 'This checkout session has not been paid.',
                'reason' => $reason,
            ], in_array($reason, ['amount_mismatch', 'session_mismatch'], true) ? 422 : 409);
        }

        $payload = $pending->payload;
        if (!is_array($payload)) {
            return response()->json(['status' => false, 'message' => 'The checkout data for this session is no longer available.'], 409);
        }

        $sessionRequest = Request::create(
            '/api/web/orders/place-order',
            'POST',
            [],
            [],
            [],
            $base->server->all(),
            json_encode($payload)
        );
        $sessionRequest->headers->replace($base->headers->all());
        $sessionRequest->headers->set('Content-Type', 'application/json');
        $sessionRequest->headers->set('Accept', 'application/json');
        if ($pending->cart_session_id !== null) {
            $sessionRequest->headers->set('X-Session-ID', $pending->cart_session_id);
        } else {
            $sessionRequest->headers->remove('X-Session-ID');
        }
        $sessionRequest->attributes->add($base->attributes->all());

        $previousRequest = app('request');
        app()->instance('request', $sessionRequest);
        // After the rebinding, which replaces the request's user resolver.
        $sessionRequest->setUserResolver(fn () => $user);
        if ($user) {
            auth('sanctum')->setUser($user);
        }

        $this->checkoutSessionStage = 'complete';
        $this->checkoutSessionContext = [
            'pending' => $pending,
            'session' => $verification['session'],
            'intent' => $verification['intent'],
            'options' => $verification['options'],
        ];
        try {
            $response = $this->store($sessionRequest);
        } finally {
            $this->checkoutSessionStage = null;
            $this->checkoutSessionContext = null;
            app()->instance('request', $previousRequest);
        }

        // A paid checkout the store rejects for good (stock, coupon limit,
        // price change, ...) never becomes an order: release the payment.
        // Server errors are left for a retry (place-order or webhook).
        $statusCode = $response->getStatusCode();
        if ($statusCode >= 400 && $statusCode < 500 && $statusCode !== 409) {
            $fresh = $pending->fresh();
            if ($fresh && $fresh->order_id === null) {
                $sessions->mark($fresh, \App\Models\StripeCheckoutSession::FAILED, 'order_rejected_' . $statusCode);
                app(\App\Services\StripeConnectedPaymentService::class)
                    ->releaseUnrecordedIntent($verification['intent'], $verification['options'], 'checkout_session_order_rejected');
            }
        }

        return $response;
    }

    /** A mismatched paid session whose payment outcome is final (released or manual review). */
    private function isSettledUnmatchedCheckout(\App\Models\StripeCheckoutSession $pending): bool
    {
        return $pending->order_id === null
            && in_array($pending->failure_reason, ['amount_mismatch', 'session_mismatch'], true)
            && in_array($pending->payment_release_status, \App\Models\StripeCheckoutSession::FINAL_RELEASE_STATUSES, true);
    }

    /**
     * 422 for a paid session that does not match its pending checkout. The
     * legacy keys are unchanged; paymentReleaseStatus says what happened to
     * the payment: canceled | refunded (released), manual_review (kept for
     * support), or not_charged | pending_release | release_failed (checked
     * again on the next call or webhook).
     */
    private function checkoutSessionUnmatchedResponse(\App\Models\StripeCheckoutSession $pending, ?string $reason = null): \Illuminate\Http\JsonResponse
    {
        return response()->json([
            'status' => false,
            'message' => 'This checkout session has not been paid.',
            'reason' => $reason ?? $pending->failure_reason,
            'paymentReleaseStatus' => $pending->payment_release_status,
        ], 422);
    }

    /** The order already created for a Checkout Session, in place-order's response shape. */
    private function checkoutSessionOrderResponse(\App\Models\StripeCheckoutSession $pending): \Illuminate\Http\JsonResponse
    {
        $orders = Order::with('items.product.images', 'billingInformation', 'customer')
            ->where('store_id', $pending->store_id)
            ->where('id', $pending->order_id)
            ->get();

        // Same camelCase body as place-order (placeOrderBody).
        return response()->json($this->placeOrderBody([
            'status' => true,
            'message' => 'Order already placed successfully.',
            'payment_intent_id' => $pending->payment_intent_id,
            'payment_status' => null,
            'capture_method' => $pending->capture_method,
            'order_number' => $orders->first()?->order_number,
        ], $orders));
    }

    private function normalizeGuestSessionId(?string $sessionId): ?string
    {
        return \App\Support\GuestSession::normalize($sessionId);
    }

    /**
     * Keep an order-scoped billing snapshot using the same public shape as
     * Stripe billing details. This is copied from the billing record created
     * for this order, never from the customer's mutable profile.
     */
    /**
     * Adds a checkout shipping address to the customer's address book
     * (customer_addresses), unless the same address is already there.
     * The duplicate check matches customer-address/store.
     */
    private function addToCustomerAddressBook(int $storeId, int $customerId, ?array $address): void
    {
        if (!$address || trim((string) ($address['addressLine1'] ?? '')) === '') {
            return;
        }

        $columns = [
            'first_name'     => $address['firstName'] ?? null,
            'last_name'      => $address['lastName'] ?? null,
            'company_name'   => $address['companyName'] ?? null,
            'phone_number'   => $address['phone'] ?? null,
            'address_line_1' => $address['addressLine1'],
            'address_line_2' => $address['addressLine2'] ?? null,
            'city'           => $address['city'] ?? null,
            'state'          => $address['state'] ?? null,
            'zip'            => $address['zip'] ?? null,
            'country'        => $address['country'] ?? null,
        ];

        $duplicateQuery = CustomerAddress::query()
            ->where('store_id', $storeId)
            ->where('customer_id', $customerId);
        foreach ($columns as $column => $value) {
            $duplicateQuery->whereRaw(
                'LOWER(TRIM(COALESCE(' . $column . ', ""))) = ?',
                [strtolower(trim((string) $value))]
            );
        }
        if ($duplicateQuery->exists()) {
            return;
        }

        CustomerAddress::create($columns + [
            'store_id'    => $storeId,
            'customer_id' => $customerId,
            'is_default'  => false,
            'type'        => 'Residential',
        ]);
    }

    private function billingAddressSnapshot(?BillingInformation $billing): ?array
    {
        if (!$billing) {
            return null;
        }

        $name = trim(implode(' ', array_filter([
            $billing->first_name,
            $billing->last_name,
        ], fn ($part) => is_string($part) && trim($part) !== '')));

        $snapshot = [
            'name'         => $name !== '' ? $name : null,
            'companyName'  => $billing->company_name,
            'email'        => $billing->email,
            'phone'        => $billing->phone,
            'addressLine1' => $billing->address_line_1,
            'addressLine2' => $billing->address_line_2,
            'city'         => $billing->city,
            'state'        => $billing->state,
            'zip'          => $billing->zip,
            'country'      => $billing->country,
        ];

        return collect($snapshot)->filter(fn ($value) => $value !== null && $value !== '')->isNotEmpty()
            ? $snapshot
            : null;
    }

   public function store(Request $request)
    {
        // Stripe Checkout Session flow: the order comes from the payload
        // stored with the paid session. Without checkoutSessionId nothing
        // changes (PaymentIntent and offline checkout).
        if ($this->checkoutSessionStage === null && $request->filled('checkoutSessionId')) {
            return $this->completeStripeCheckoutSession($request);
        }

        // A guest checkout must carry the same stable identifier used for its
        // cart. Stripe Checkout Session webhooks replay this header from the
        // tenant's pending-checkout record before calling this method.
        $currentUser = $request->user('sanctum') ?? auth('sanctum')->user();
        if (!$currentUser && $request->bearerToken()) {
            $token = \Laravel\Sanctum\PersonalAccessToken::findToken($request->bearerToken());
            $currentUser = $token?->tokenable;
        }

        // As received: the cart and checkout-form APIs store this spelling.
        $receivedSessionId = $request->header('X-Session-ID');
        $sessionId = $this->normalizeGuestSessionId($receivedSessionId);
        if (!$currentUser) {
            validator(
                ['sessionId' => $sessionId],
                ['sessionId' => ['required', 'string', 'max:255', 'regex:/\A[^\x00-\x20\x7F]+\z/D']]
            )->validate();
        }
        if ($sessionId !== null) {
            $request->headers->set('X-Session-ID', $sessionId);
        } else {
            $request->headers->remove('X-Session-ID');
        }

        $guestCustomerResolver = null;
        try {
            // Trim before validation so a storefront email with surrounding
            // whitespace follows the same identity as its normalized form.
            if (is_string($request->input('email'))) {
                $request->merge(['email' => trim($request->input('email'))]);
            }

            // Offline methods (cash on delivery, bank deposit, check, ...) have
            // no gateway payment method. Detected only from paymentMethodCode
            // against the payment catalog, never from the display label; a
            // missing or any other code keeps the Stripe flow and its
            // required paymentMethodId.
            $offlineMethodCode = $this->offlineCheckoutMethodCode($request->input('paymentMethodCode'));
            // "gift_certificate": gift certificates or promotions cover the
            // whole order, so there is nothing to charge. Checked below: the
            // total must be 0.
            $isNothingToPay = is_string($request->input('paymentMethodCode'))
                && strtolower(trim($request->input('paymentMethodCode'))) === self::NOTHING_TO_PAY_METHOD;
            if ($isNothingToPay) {
                $offlineMethodCode = self::NOTHING_TO_PAY_METHOD;
            }
            $isOfflinePayment = $offlineMethodCode !== null;
            $this->allowCertificateOnlyCart($request);
            $isCertificateOnly = $this->isCertificateOnlyCart($request);

            $validated = $request->validate([
                // Not used by the Checkout Session flow (Stripe collects it).
                'paymentMethodId' => ($isOfflinePayment || $this->checkoutSessionStage !== null) ? 'nullable|string' : 'required|string',
                'paymentMethodCode' => 'nullable|string|max:100',
                // Set when resubmitting after Stripe.js completed 3D Secure
                // (requires_action) for an intent created by this endpoint.
                'paymentIntentId' => 'nullable|string|starts_with:pi_|max:255',
                // Saved cards (signed-in shoppers, when the store enables
                // them): keep this card on the shopper's Stripe customer.
                'savePaymentMethod' => 'sometimes|boolean',
                'userType'          => 'nullable|string|max:100',
                'deviceType'        => 'nullable|string|max:1000',
                'firstName'         => 'required_if:isMultiAddress,false|string|max:255',
                'lastName'          => 'required_if:isMultiAddress,false|string|max:255',
                'companyName'       => 'nullable|string|max:255',
                'email'             => 'required|email',
                'phone'             => 'nullable|string|max:20',
                'addressLine1'      => 'required_if:isMultiAddress,false|string|max:255',
                'addressLine2'      => 'nullable|string|max:255',
                'city'              => 'nullable|string|max:100',
                'state'             => 'nullable|string|max:100',
                'zip'               => 'nullable|string|max:20',
                'country'           => 'nullable|string|max:100',
                'newsletter'        => 'nullable|boolean',
                'paymentMethod'     => 'required|string|max:100',
                'shippingMethod'    => 'nullable|string|max:100',
                'shippingCost'      => 'nullable|numeric',
                'shippingData'      => 'nullable',
                'comments'          => 'nullable|string|max:1000',
                'discountAmount'    => 'nullable|numeric',
                'manualDiscount'    => 'nullable|numeric',
                'coupon'            => 'nullable|array',
                'coupon.id'         => 'required_with:coupon|integer',
                'coupon.couponCode' => 'required_with:coupon|string',
                'isMultiAddress'    => 'required|boolean',
                'ipAddress'         => 'nullable|string|max:45',
                'orderPlaceCountry' => 'nullable|string|max:45',
                'isSaveAddressForShipping' => 'nullable|boolean',
                'isSaveAddressForBilling'  => 'nullable|boolean',
                'billingSame'       => 'nullable|boolean',
                // With billingSame false. Optional: without it the billing
                // address saved by the checkout form is used.
                'billingAddress'              => 'nullable|array',
                'billingAddress.firstName'    => 'nullable|string|max:255',
                'billingAddress.lastName'     => 'nullable|string|max:255',
                'billingAddress.companyName'  => 'nullable|string|max:255',
                'billingAddress.email'        => 'nullable|email|max:255',
                'billingAddress.phone'        => 'nullable|string|max:20',
                'billingAddress.addressLine1' => 'nullable|string|max:255',
                'billingAddress.addressLine2' => 'nullable|string|max:255',
                'billingAddress.city'         => 'nullable|string|max:100',
                'billingAddress.state'        => 'nullable|string|max:100',
                'billingAddress.zip'          => 'nullable|string|max:20',
                'billingAddress.country'      => 'nullable|string|max:100',
                'amount'            => 'required|integer',
                'currency'          => 'nullable|string|size:3',
                'selectedCurrency'  => 'required|array',
                'selectedCurrency.id' => 'required|integer',
                // Accepted for compatibility, never used: the store's own rate
                // prices the order. No longer required.
                'selectedCurrency.exchangeRate' => 'nullable|numeric',

                'method_id'         => 'nullable|integer',
                'methodId'          => 'nullable|integer|min:1',
                'service_type'      => 'nullable|string',
                'serviceType'       => 'nullable|string|max:255',
                'destination'       => 'required_with:method_id,methodId|array',
                'destination.country_code' => 'nullable|string|size:2',
                'destination.countryCode' => 'nullable|string|size:2',
                'destination.state'        => 'nullable|string|max:255',
                'destination.city'         => 'nullable|string|max:255',
                'destination.postal_code'  => 'nullable|string|max:50',
                'destination.postalCode'   => 'nullable|string|max:50',

                'destinations'      => 'required_if:isMultiAddress,true|array|min:1',
                'destinations.*.firstName'      => 'required|string|max:255',
                'destinations.*.lastName'       => 'required|string|max:255',
                'destinations.*.companyName'    => 'nullable|string|max:255',
                'destinations.*.phone'          => 'nullable|string|max:20',
                'destinations.*.addressLine1'   => 'required|string|max:255',
                'destinations.*.addressLine2'   => 'nullable|string|max:255',
                'destinations.*.city'           => 'required|string|max:100',
                'destinations.*.state'          => 'required|string|max:100',
                'destinations.*.zip'            => 'required|string|max:20',
                'destinations.*.country'        => 'required|string|max:100',
                'destinations.*.shippingMethod' => 'nullable',
                'destinations.*.shippingCost'   => 'nullable|numeric|min:0',
                'destinations.*.shippingData'   => 'nullable',
                'destinations.*.methodId'      => 'nullable|integer|min:1',
                'destinations.*.method_id'     => 'nullable|integer|min:1',
                'destinations.*.serviceType'   => 'nullable|string|max:255',
                'destinations.*.service_type'  => 'nullable|string|max:255',
                'destinations.*.destination'   => 'nullable|array',
                'destinations.*.destination.country_code' => 'nullable|string|size:2',
                'destinations.*.destination.countryCode' => 'nullable|string|size:2',
                'destinations.*.destination.state' => 'nullable|string|max:255',
                'destinations.*.destination.city' => 'nullable|string|max:255',
                'destinations.*.destination.postal_code' => 'nullable|string|max:50',
                'destinations.*.destination.postalCode' => 'nullable|string|max:50',
                'destinations.*.products'       => 'required|array|min:1',
                'destinations.*.products.*.product_id' => 'required|integer|exists:products,id',
                'destinations.*.products.*.quantity'   => 'required|integer|min:1',
                'products'          => $isCertificateOnly ? 'present|array' : 'required_if:isMultiAddress,false|array|min:1',
                'products.*.product_id' => 'required|integer|exists:products,id',
                'products.*.quantity'   => 'required|integer|min:1',
            ]);

            $orderEmail = \App\Services\GuestCheckoutCustomerResolver::normalizeEmail($validated['email']);
            $validated['email'] = $orderEmail;

            $validated['method_id'] = $validated['method_id'] ?? $validated['methodId'] ?? null;
            $validated['service_type'] = $validated['service_type'] ?? $validated['serviceType'] ?? null;
            if (isset($validated['destination']) && is_array($validated['destination'])) {
                $validated['destination'] = \App\Support\CheckoutDestination::normalize($validated['destination']);
            }
            foreach ($validated['destinations'] ?? [] as $destinationIndex => $destinationEntry) {
                if (isset($destinationEntry['destination']) && is_array($destinationEntry['destination'])) {
                    $validated['destinations'][$destinationIndex]['destination'] = \App\Support\CheckoutDestination::normalize($destinationEntry['destination']);
                }
            }

            $storeId = current_store_id();
            if (!$storeId) {
                return response()->json(['status' => false, 'message' => 'Store not selected'], 400);
            }

            // Settings > Checkout. Not repeated for a checkout that already
            // passed it: a paid Checkout Session, or a PaymentIntent (3D
            // Secure retry, wallet) that was created after this check.
            $checkoutPolicy = app(\App\Services\Checkout\CheckoutPolicy::class);
            if ($this->checkoutSessionStage !== 'complete' && ($isOfflinePayment || empty($validated['paymentIntentId']))) {
                $policyProblem = $checkoutPolicy->orderProblem((int) $storeId, !$currentUser, $validated, $request->all());
                if ($policyProblem !== null) {
                    return response()->json($policyProblem, 422);
                }
            }
            if (!empty($validated['comments']) && !$checkoutPolicy->keepsComments((int) $storeId)) {
                $validated['comments'] = null;
            }

            // ===== CURRENCY FETCH =====
            $currencyId = $request->input('selectedCurrency.id');
            $currency = \App\Models\Currency::where('store_id', $storeId)
                ->where('id', $currencyId)
                ->where('enabled', true)
                ->first();

            if (!$currency) {
                return response()->json(['status' => false, 'message' => 'Currency not found'], 404);
            }

            // Display-only currency (transacting currency = default, BigCommerce):
            // shopper saw prices in it, but the order is charged and recorded
            // in the store default currency.
            $displayCurrency = $currency;
            $displayCurrencyResult = $this->resolveChargeCurrency($storeId, $currency);
            if ($displayCurrencyResult instanceof \Illuminate\Http\JsonResponse) {
                return $displayCurrencyResult;
            }
            $currency = $displayCurrencyResult;

            // Same authoritative pricing as order-calculate: the store's own
            // rate (never selectedCurrency.exchangeRate), 1 for the default.
            $pricing = app(\App\Services\CheckoutPricing::class);
            try {
                $exchangeRate = $pricing->exchangeRate($currency);
            } catch (\InvalidArgumentException $e) {
                return response()->json(['status' => false, 'message' => 'The selected currency has no valid exchange rate.'], 422);
            }
            $currencyCode = $currency->code;
            $currencySymbol = $currency->symbol;
            $decimalPlaces = app(\App\Services\CurrencyConverter::class)->decimals($currency);
            $displayCurrencyFields = [
                'display_currency_code'   => $displayCurrency->code,
                'display_currency_symbol' => $displayCurrency->symbol,
                'display_exchange_rate'   => (float) $displayCurrency->exchange_rate,
            ];

            // Set by the Stripe flow only; offline orders never touch Stripe.
            $intent = null;
            $paymentIntentId = null;
            $captureMethod = null;
            $riskScore = null;
            $riskLevel = null;

            if ($isOfflinePayment) {
                // The merchant must offer this method for the charge currency,
                // under the same rules as the storefront payment list.
                if (!$isNothingToPay && !$this->offlineMethodAvailable((int) $storeId, $offlineMethodCode, $currency)) {
                    return response()->json([
                        'status' => false,
                        'message' => 'The selected payment method is not available for this store or currency.',
                    ], 422);
                }

                // Order status rule: only manual_payment (dashboard) creates an
                // order awaiting fulfillment; every other method, offline ones
                // included (bank deposit, check, cash on delivery, ...), creates
                // it awaiting payment. An order with nothing to pay is paid.
                $localOrderStatus = $isNothingToPay ? 'Awaiting Fulfillment' : 'Awaiting Payment';
            } else {
            $stripeSettings = app(\App\Services\StripePaymentSettingsResolver::class)
                ->resolve((int) $storeId, $currencyCode);

            // A paid Checkout Session is completed even if Stripe was
            // switched off after the shopper paid.
            if (($stripeSettings['reason'] ?? null) === 'stripe_not_enabled_or_configured'
                && $this->checkoutSessionStage !== 'complete') {
                return response()->json([
                    'status' => false,
                    'message' => 'Stripe is not enabled for this currency.',
                ], 422);
            }

            // Resolve the connected account before creating/updating any
            // customer or order records. A platform-owned PaymentMethod cannot
            // be silently reused for a direct charge on a connected account.
            // When Stripe Connect is disabled this returns platform options
            // (no Stripe-Account header) and no currency connection is used.
            $stripeConnectEnabled = \App\Services\StripeConnectAccountResolver::connectEnabled();

            // Safety net: a display-only selection was already switched to the
            // store default currency above (resolveChargeCurrency), so the
            // charge currency here is always transactional. Currency-specific
            // Stripe accounts only exist for transactional currencies.
            if ($stripeConnectEnabled && !$currency->is_transactional) {
                return response()->json([
                    'status' => false,
                    'message' => 'This currency is display-only. Select a transactional currency to check out.',
                ], 422);
            }

            try {
                // A paid Checkout Session is read and recorded on the account
                // and environment it was created on, never another one.
                $stripeOptions = $this->checkoutSessionStage === 'complete'
                    ? $this->checkoutSessionContext['options']
                    : app(\App\Services\StripeConnectAccountResolver::class)
                        ->optionsForRequest($request, true, $currencyCode);
            } catch (\App\Exceptions\StripeAccountUnavailableException $unavailable) {
                return response()->json([
                    'status' => false,
                    'message' => $unavailable->getMessage(),
                ], 422);
            }
            $stripeCurrencyConnection = $this->checkoutSessionStage === 'complete'
                ? ['livemode' => (bool) $this->checkoutSessionContext['pending']->livemode]
                : ($stripeConnectEnabled
                    ? app(\App\Services\StripeCurrencyConnectionResolver::class)
                        ->resolveForRequest($request, $currencyCode)
                    : null);

            $connectedStripe = app(\App\Services\StripeConnectedPaymentService::class);
            // Checkout Sessions: Stripe collects the payment method itself.
            $stripePaymentMethod = $this->checkoutSessionStage === null
                ? $connectedStripe->findPaymentMethod($validated['paymentMethodId'], $stripeOptions)
                : null;
            if ($this->checkoutSessionStage === null && $stripePaymentMethod === null) {
                return response()->json([
                    'status' => false,
                    'message' => $stripeConnectEnabled
                        ? 'The selected payment method is not available on this currency’s connected Stripe account. Recreate it using Stripe.js initialized with this store’s connected account for the selected currency.'
                        : 'The selected payment method is not available on the platform Stripe account. Recreate it using Stripe.js initialized with the platform publishable key without a connected account.',
                ], 422);
            }

            $captureMethod = $stripeSettings['active']
                && $stripeSettings['settings']['transactionType'] === 'authorize_capture'
                    ? 'automatic'
                    : 'manual';
            if ($this->checkoutSessionStage === 'complete') {
                // What the session was created (and paid) with.
                $captureMethod = $this->checkoutSessionContext['pending']->capture_method === 'automatic' ? 'automatic' : 'manual';
            }

            $expectedStripeStatus = $captureMethod === 'automatic'
                ? 'succeeded'
                : 'requires_capture';

            $localPaymentStatus = $captureMethod === 'automatic'
                ? 'completed'
                : 'authorized';

            // Order status rule: only manual_payment creates an order awaiting
            // fulfillment; Stripe orders are created awaiting payment, whatever
            // the capture method (the payment record keeps completed /
            // authorized, and the existing payment and webhook flows still
            // move the order on).
            $localOrderStatus = 'Awaiting Payment';

            $stripeMethodTypes = ['card'];
            if ($stripeSettings['active']) {
                $options = $stripeSettings['settings']['paymentMethods'] ?? [];
                $stripeMethodTypes = [];
                if (($options['card'] ?? false)
                    || ($options['applePay'] ?? false)
                    || ($options['googlePay'] ?? false)) {
                    $stripeMethodTypes[] = 'card';
                }
                // One Link rule for the storefront, place-order and Checkout
                // Sessions (StripePaymentSettingsResolver::linkAvailability).
                if ($stripeSettings['effective']['link'] ?? false) {
                    $stripeMethodTypes[] = 'link';
                }

                if ($stripeMethodTypes === [] && $this->checkoutSessionStage !== 'complete') {
                    return response()->json([
                        'status' => false,
                        'message' => 'No Stripe payment methods are enabled for this currency.',
                    ], 422);
                }
            }

            // The PaymentMethod's type must be one this checkout accepts
            // (Apple Pay and Google Pay PaymentMethods are cards; Link only
            // when Link is effectively on).
            $paymentMethodType = $stripePaymentMethod->type ?? null;
            if ($this->checkoutSessionStage === null && is_string($paymentMethodType) && $paymentMethodType !== ''
                && !in_array($paymentMethodType, $stripeMethodTypes, true)) {
                return response()->json([
                    'status' => false,
                    'message' => 'This payment method type is not enabled for this store\'s Stripe checkout.',
                ], 422);
            }

            // Stripe Customer for this payment (same account context).
            // Everything here runs BEFORE the checkout transaction, so the
            // shopper's saved-cards Customer link survives 3D Secure,
            // declines and retries.
            $stripeCustomers = app(\App\Services\StripeCheckoutCustomers::class);
            $savedCardsEnabled = $stripeSettings['active'] && ($stripeSettings['settings']['savedCardsEnabled'] ?? false);
            $storeShopper = auth('sanctum')->user();
            if ($storeShopper && ((int) $storeShopper->store_id !== (int) $storeId || (int) $storeShopper->userRole !== 2)) {
                $storeShopper = null;
            }
            $savedCardsShopper = $savedCardsEnabled && $storeShopper;
            $stripeCustomerId = null;
            $saveStripePaymentMethod = false;

            // Saved cards and 3D Secure resubmission belong to the
            // PaymentIntent checkout only.
            if ($this->checkoutSessionStage === null) {

            // A card saved on a Customer: only the signed-in shopper it was
            // saved for, and only while saved cards are on.
            $paymentMethodCustomer = \App\Services\StripeCheckoutCustomers::customerOf($stripePaymentMethod);
            if ($paymentMethodCustomer !== null) {
                $stripeCustomerId = $savedCardsShopper
                    ? $stripeCustomers->confirmSavedCustomer((int) $storeId, (int) $storeShopper->id, $paymentMethodCustomer, $stripeOptions)
                    : null;
                if ($stripeCustomerId === null) {
                    return response()->json([
                        'status' => false,
                        'message' => 'This saved card cannot be used for this checkout.',
                    ], 422);
                }
            }

            if (!empty($validated['savePaymentMethod'])) {
                if (!$savedCardsShopper) {
                    return response()->json([
                        'status' => false,
                        'message' => 'Saving cards is available only to signed-in customers when the store enables saved cards.',
                    ], 422);
                }
                // Already saved: nothing to save again.
                $saveStripePaymentMethod = $paymentMethodCustomer === null;
            }

            if (!empty($validated['paymentIntentId'])) {
                // 3D Secure resubmission: the intent's Customer must not be
                // another shopper's saved-cards Customer. A link lost before
                // it was recorded is restored only from Stripe's own record.
                $resumeCustomer = $connectedStripe->paymentIntentCustomer($validated['paymentIntentId'], $stripeOptions);
                if ($resumeCustomer !== null) {
                    $resumeOwner = $stripeCustomers->ownerOf((int) $storeId, $resumeCustomer, $stripeOptions);
                    if ($resumeOwner !== null && (!$storeShopper || $resumeOwner !== (int) $storeShopper->id)) {
                        return response()->json([
                            'status' => false,
                            'message' => 'This payment does not match the current checkout. Start the payment again.',
                        ], 422);
                    }
                    if ($resumeOwner === null && $savedCardsShopper) {
                        $stripeCustomers->confirmSavedCustomer((int) $storeId, (int) $storeShopper->id, $resumeCustomer, $stripeOptions);
                    }
                }
            } elseif ($savedCardsShopper && $stripeCustomerId === null) {
                // Signed-in shopper with saved cards on: their own persistent
                // Customer, described with their account details (never
                // the name typed for this order's shipping).
                $accountDetails = \App\Services\StripeCheckoutCustomers::accountDetails($storeShopper, $validated);
                if ($saveStripePaymentMethod
                    || ($stripeSettings['settings']['createCustomerOnPaymentAttempt'] ?? false)) {
                    // Saving a card needs a Customer; otherwise only when
                    // the store asks for a Customer on every payment attempt.
                    $stripeCustomerId = $stripeCustomers->ensureSavedCustomer((int) $storeId, (int) $storeShopper->id, $accountDetails, $stripeOptions);
                } else {
                    // Reuse the shopper's existing Customer, never create one.
                    $stripeCustomerId = $stripeCustomers->existingSavedCustomer((int) $storeId, (int) $storeShopper->id, $accountDetails, $stripeOptions);
                }
            }

            // A signed-in shopper's direct PaymentIntent always belongs to
            // their one Customer on this account (stripe_customers, created
            // once, details from their account), whatever the saved-cards
            // setting, so the Stripe Dashboard shows who paid. Not for a
            // 3D Secure resubmission (its intent keeps its Customer), nor
            // when the store asks for a new Customer per attempt (handled
            // when the intent is created). Recorded here, before the
            // transaction, so a decline never loses the link. Best effort.
            if ($stripeCustomerId === null && $storeShopper && empty($validated['paymentIntentId'])
                && ($savedCardsShopper || !($stripeSettings['active'] && ($stripeSettings['settings']['createCustomerOnPaymentAttempt'] ?? false)))) {
                try {
                    $stripeCustomerId = $stripeCustomers->ensureSavedCustomer(
                        (int) $storeId,
                        (int) $storeShopper->id,
                        \App\Services\StripeCheckoutCustomers::accountDetails($storeShopper, $validated),
                        $stripeOptions
                    );
                } catch (\Throwable $customerError) {
                    Log::warning('Stripe customer of a signed-in shopper could not be resolved; the payment continues without one.', [
                        'store_id' => $storeId,
                        'exception_type' => get_class($customerError),
                    ]);
                }
            }
            } // end PaymentIntent-only customer handling
            } // end Stripe-only checks

            // ===== DRAFT CONTEXT =====
            // Resolved before the amount check: a merchant-created draft is the
            // only trusted source of a manual discount (ECOMAPI-05).

            $orderEmail = \App\Services\GuestCheckoutCustomerResolver::normalizeEmail($validated['email']);
            $currentQuoteToken = null;
            $existingDraft = null;

            if ($currentUser) {
                $sessionId = null;
                $currentQuoteToken = $this->cartContext->getCurrentQuoteToken($storeId, $currentUser, $sessionId);

                if ($currentQuoteToken) {
                    try {
                        $quotePayload = $this->draftQuote->decode($currentQuoteToken);
                    } catch (\Exception $e) {
                        return response()->json(['status' => false, 'message' => 'Current draft context is invalid or expired.'], 401);
                    }

                    $tokenStoreId = (int) ($quotePayload['store_id'] ?? 0);
                    $tokenOrderId = (int) ($quotePayload['order_id'] ?? 0);
                    $tokenUserId  = (int) ($quotePayload['user_id'] ?? 0);

                    if ($tokenStoreId !== (int) $storeId || $tokenUserId !== (int) $currentUser->id) {
                        return response()->json(['status' => false, 'message' => 'Draft context does not belong to the authenticated user.'], 403);
                    }

                    if ($tokenOrderId > 0) {
                        $existingDraft = Order::query()
                            ->where('id', $tokenOrderId)
                            ->where('store_id', $storeId)
                            ->where('user_id', $currentUser->id)
                            ->where('is_draft', 1)
                            ->first();

                        if (!$existingDraft) {
                            return response()->json(['status' => false, 'message' => 'Draft order not found.'], 404);
                        }
                    }

                    if ($existingDraft) {
                        $hasActiveDraftItems = Cart::query()
                            ->where('store_id', $storeId)
                            ->where('user_id', $currentUser->id)
                            ->where('quote_token', $currentQuoteToken)
                            ->where('isdraftcart', 1)
                            ->exists();

                        if (!$hasActiveDraftItems) {
                            $this->cartContext->setNormalCart($storeId, $currentUser, null);
                            return response()->json(['status' => false, 'message' => 'Draft cart is empty.'], 404);
                        }
                    }
                }
            }

            // The draft's staff-set unit prices (dashboard "Manually set the
            // price"), saved in the draft's currency; converted to the charge
            // currency like its manual discount. Never read from the request.
            $draftPrices = $pricing->draftItemPrices($existingDraft);
            $draftLine = function (Product $product, int $quantity) use ($pricing, $currency, $existingDraft, $draftPrices): ?array {
                if (!$existingDraft || !array_key_exists((int) $product->id, $draftPrices)) {
                    return null;
                }

                return $pricing->draftLine($draftPrices[(int) $product->id], $existingDraft, $quantity, $currency);
            };
            $orderLines = $validated['isMultiAddress']
                ? collect($validated['destinations'])->flatMap(fn ($d) => $d['products'] ?? [])->all()
                : ($validated['products'] ?? []);
            if ($problem = $this->optionsProblem((int) $storeId, $orderLines, array_keys($draftPrices))) {
                return $problem;
            }
            // Units per product over all addresses: they decide the bulk pricing tier.
            $pricingQuantities = \App\Services\ProductPricing::quantities($orderLines);
            // Order item unit price in the charge currency: the draft price, else the catalog price.
            $resolvePrice = function (Product $product) use ($draftLine, $exchangeRate, $decimalPlaces, $pricingQuantities): float {
                $line = $draftLine($product, 1);

                return $line !== null
                    ? (float) $line['convertedPrice']
                    : round(\App\Services\Shipping\ShippingPackageBuilder::catalogPrice($product, $pricingQuantities[(int) $product->id] ?? 1) * $exchangeRate, $decimalPlaces);
            };

            // ===== COUPON FETCH =====
            $discount = 0;
            $couponCode = null;

            if (!empty($validated['coupon'])) {
                $coupon = \App\Models\CouponCode::where('store_id', $storeId)
                    ->where('id', $validated['coupon']['id'])
                    ->where('couponCode', $validated['coupon']['couponCode'])
                    ->where('enabled', true)
                    ->first();

                if (!$coupon) {
                    return response()->json(['status' => false, 'message' => 'Invalid coupon'], 404);
                }

                $discount = (float) $coupon->discountAmount;
                $couponCode = $coupon->couponCode;
            }

            // ECOMAPI-05: the storefront cannot set its own discount. The
            // manualDiscount request key is still accepted for compatibility
            // but ignored; only the server-side draft's manual discount counts.
            // The draft keeps it in its own currency; converted only when the
            // shopper checks out in another one (same rule as order-calculate).
            $draftManualDiscount = $pricing->draftManualDiscount($existingDraft, $currency);
            $manualDiscount = $draftManualDiscount['charge'];
            $manualDiscountBase = $draftManualDiscount['base'];
            $isMulti = $validated['isMultiAddress'];
            // The draft's own shipping while its quote is unchanged (same rule
            // as order-calculate, so the amounts agree).
            $draftShipping = !$isMulti
                ? $pricing->draftShipping($existingDraft, $validated['products'] ?? [], $validated['method_id'] ?? null, $currency)
                : null;
            $frontendAmount = (int) $request->input('amount', 0);

            // Promotions and gift certificates, as order-calculate prices them.
            $adjustments = app(\App\Services\Checkout\CheckoutAdjustments::class);
            $adjustmentInput = $adjustments->input($request);
            $giftPurchases = $adjustments->purchases($request, (int) $storeId, $currentUser?->id, $adjustmentInput['giftCertificateItemIds'], (string) $currencyCode);
            if (is_string($giftPurchases)) {
                return response()->json(['status' => false, 'message' => $giftPurchases], 422);
            }
            $draftPromotions = $existingDraft ? $adjustments->draftPromotions($existingDraft, $currency, $orderLines) : null;
            $evaluatePromotions = fn (array $lines, array $shipments) => $draftPromotions ?? $adjustments->promotions(
                (int) $storeId, $currency, (float) $exchangeRate, (int) $decimalPlaces, $lines, $shipments,
                ['codes' => $adjustmentInput['promotionCodes'], 'hasCoupon' => !empty($coupon), 'userId' => auth('sanctum')->id(), 'email' => $validated['email']]
            );

            $calculatedTotal = 0;
            $matchedRate = null;
            $shippingCost = $validated['shippingCost'] ?? 0;
            $shippingMethod = $validated['shippingMethod'] ?? null;
            $shippingDataToSave = $validated['shippingData'] ?? null;
            $ratesResponse = null;
            $packageInfo = null;

            if ($isMulti) {
                $multiPromotionBase = $evaluatePromotions(
                    $this->couponLinesFor((int) $storeId, $orderLines, (float) $exchangeRate, (int) $decimalPlaces), []
                )->itemDiscount / $exchangeRate;
                try {
                    [$validated['destinations'], $multiRates] = $this->resolveMultiDestinationQuotes(
                        (int) $storeId,
                        (string) $currencyCode,
                        $validated['destinations'],
                        $this->shippingMerchandiseDiscount(
                            $coupon ?? null,
                            $this->couponLinesFor((int) $storeId, collect($validated['destinations'])->flatMap(fn ($d) => $d['products'] ?? [])->all(), (float) $exchangeRate, (int) $decimalPlaces),
                            ['exchangeRate' => $exchangeRate, 'currencyCode' => $currencyCode, 'decimals' => $decimalPlaces, 'manualDiscount' => (float) $manualDiscount, 'userId' => auth('sanctum')->user()?->id, 'email' => $validated['email'] ?? null],
                            (float) $exchangeRate,
                            (float) $manualDiscountBase + $multiPromotionBase
                        )
                    );
                    $shippingCost = array_sum(array_map(fn ($d) => (float) $d['shippingCost'], $validated['destinations']));
                    $matchedRate = $multiRates;
                } catch (\RuntimeException $e) {
                    return response()->json(['status' => false, 'message' => \App\Support\SafeErrorMessage::for($e)], 422);
                }
            } elseif (!$isCertificateOnly && !$draftShipping && (empty($validated['method_id']) || empty($validated['destination']))) {
                return response()->json([
                    'status' => false,
                    'message' => 'A valid server-quoted shipping method and destination are required.',
                ], 422);
            }

            // Coupon discount: calculated below by CouponDiscountCalculator
            // once items and shipping are known.
            $convertedDiscount = 0;
            $couponLines = [];
            $calculationItems = [];
            $couponUser = auth('sanctum')->user();
            $couponContext = [
                'exchangeRate'       => $exchangeRate,
                'currencyCode'       => $currencyCode,
                'decimals'           => $decimalPlaces,
                'manualDiscount'     => (float) $manualDiscount,
                'userId'             => $couponUser?->id,
                'email'              => $validated['email'],
                'requireDestination' => true,
            ];

            // ===== AMOUNT VERIFICATION =====
            if (!$isMulti) {
                foreach ($validated['products'] as $item) {
                    $product = Product::where('store_id', $storeId)->find($item['product_id']);
                    if (!$product) {
                        return response()->json(['status' => false, 'message' => 'Product not found.', 'productId' => (int) $item['product_id']], 422);
                    }
                    $line = $draftLine($product, (int) $item['quantity']) ?? $pricing->line($product, (int) $item['quantity'], $currency, $pricingQuantities[(int) $product->id] ?? null);
                    $calculatedTotal += $line['lineTotal'];
                    $couponLines[] = ['product_id' => $product->id, 'quantity' => $item['quantity'], 'price' => $line['convertedPrice']];
                    $calculationItems[] = ['productId' => $product->id, 'name' => $product->name, 'sku' => $product->sku, 'basePrice' => $product->price, 'convertedPrice' => $line['convertedPrice'], 'quantity' => $item['quantity'], 'lineTotal' => $line['lineTotal']];
                }

                if ($draftShipping) {
                    // The merchant's shipping on the draft, not a new quote.
                    $shippingCost = $draftShipping['cost'];
                    $shippingMethod = $existingDraft->shipping_method ?: ($draftShipping['snapshot']['service_type'] ?? $shippingMethod);
                    $shippingDataToSave = $draftShipping['snapshot'];
                } elseif (!empty($validated['method_id']) && !empty($validated['destination'])) {
                    // Server-side package (store products, product shipping rules,
                    // merchandise discount for use_discounted_subtotal methods).
                    try {
                        $packageInfo = app(\App\Services\Shipping\ShippingPackageBuilder::class)->build(
                            (int) $storeId,
                            $validated['products'],
                            $this->shippingMerchandiseDiscount($coupon ?? null, $couponLines, $couponContext + ['countryCode' => $validated['destination']['country_code'] ?? null, 'state' => $validated['destination']['state'] ?? null, 'postalCode' => $validated['destination']['postal_code'] ?? null, 'shippingMethodId' => $validated['method_id'] ?? null], (float) $exchangeRate, (float) $manualDiscountBase + $evaluatePromotions($couponLines, [\App\Services\Checkout\CheckoutAdjustments::shipment(null, 0.0, $validated['destination'], $validated['method_id'])])->itemDiscount / $exchangeRate)
                        );
                    } catch (\RuntimeException $e) {
                        return response()->json(['status' => false, 'message' => \App\Support\SafeErrorMessage::for($e)], 422);
                    }

                    $shippingRateService = app(\App\Services\FedEx\ShippingRateService::class);
                    $ratesResponse = $shippingRateService->getCheckoutShippingRates(
                        $validated['destination'],
                        $packageInfo,
                        $storeId,
                        null,
                        $currency->code
                    );

                    $rates = $ratesResponse['rates'] ?? [];
                    foreach ($rates as $rate) {
                        if ((int) $rate['method_id'] === (int) $validated['method_id']) {
                            if (!empty($validated['service_type'])) {
                                if (($rate['service_type'] ?? '') === $validated['service_type']) {
                                    $matchedRate = $rate;
                                    break;
                                }
                            } else {
                                $matchedRate = $rate;
                                break;
                            }
                        }
                    }

                    // A shipping method the server cannot quote must not fall
                    // back to the client's shippingCost (ECOMAPI-05).
                    if (!$matchedRate) {
                        return response()->json([
                            'status'  => false,
                            'message' => 'The selected shipping method is not available for this destination.',
                        ], 422);
                    }

                    if ($matchedRate) {
                        $shippingCost = (float) $matchedRate['total_charge'];
                        $shippingMethod = $matchedRate['service_type'] ?? $shippingMethod;
                        // Keep the quoted charge and its breakdown with the order
                        // (readers show display_name, as for the plain label before).
                        $shippingDataToSave = $this->shippingRateSnapshot($matchedRate);
                    }
                }

                $calculatedTotal += $shippingCost;

                $promotions = $evaluatePromotions($couponLines, $isCertificateOnly ? [] : $this->promotionShipments($validated, (float) $shippingCost, $draftShipping['snapshot'] ?? $matchedRate));

                if (!empty($coupon)) {
                    $couponResult = app(\App\Services\CouponDiscountCalculator::class)->calculate($coupon, $this->couponItemsAfterPromotions((int) $storeId, $couponLines, $promotions), ['manualDiscount' => (float) $manualDiscount + $promotions->discount()] + $couponContext + [
                        'shippingCost'     => max(0.0, (float) $shippingCost - $promotions->shippingDiscount),
                        'handlingFee'      => $this->separateHandlingFee($draftShipping['snapshot'] ?? $matchedRate),
                        'countryCode'      => $validated['destination']['country_code'] ?? \App\Services\CouponDiscountCalculator::countryCode($validated['country'] ?? null),
                        'state'            => $validated['destination']['state'] ?? ($validated['state'] ?? null),
                        'postalCode'       => $validated['destination']['postal_code'] ?? ($validated['zip'] ?? null),
                        'shippingMethodId' => $validated['method_id'] ?? null,
                    ]);
                    if (!$couponResult['valid']) {
                        return response()->json(['status' => false, 'message' => $couponResult['message']], 422);
                    }
                    $convertedDiscount = $couponResult['discount'];
                }

                $calculatedTotal -= $promotions->discount();
                $calculatedTotal -= $convertedDiscount;
                $calculatedTotal -= $manualDiscount;   // already in the charge currency
            } else {
                $multiShipping = 0;
                // Each destination's own products + shipping, to split the
                // checkout total into per-order totals below.
                $destinationGross = [];
                $destinationItems = [];
                foreach ($validated['destinations'] as $destIndexForGross => $dest) {
                    $destinationGross[$destIndexForGross] = 0.0;
                    foreach ($dest['products'] as $item) {
                        $product = Product::where('store_id', $storeId)->find($item['product_id']);
                        if (!$product) {
                            return response()->json(['status' => false, 'message' => 'Product not found.', 'productId' => (int) $item['product_id']], 422);
                        }
                        $line = $draftLine($product, (int) $item['quantity']) ?? $pricing->line($product, (int) $item['quantity'], $currency, $pricingQuantities[(int) $product->id] ?? null);
                        $calculatedTotal += $line['lineTotal'];
                        $destinationGross[$destIndexForGross] += (float) $line['lineTotal'];
                        $couponLines[] = ['product_id' => $product->id, 'quantity' => $item['quantity'], 'price' => $line['convertedPrice']];
                        $calculationItems[] = ['productId' => $product->id, 'name' => $product->name, 'sku' => $product->sku, 'basePrice' => $product->price, 'convertedPrice' => $line['convertedPrice'], 'quantity' => $item['quantity'], 'lineTotal' => $line['lineTotal']];
                        $destinationItems[$destIndexForGross][] = end($calculationItems);
                    }
                    $calculatedTotal += ($dest['shippingCost'] ?? 0);
                    $multiShipping += (float) ($dest['shippingCost'] ?? 0);
                    $destinationGross[$destIndexForGross] += (float) ($dest['shippingCost'] ?? 0);
                }

                $promotions = $evaluatePromotions($couponLines, $this->promotionShipments($validated, 0.0, null));

                if (!empty($coupon)) {
                    // Location and shipping-method limits: every destination
                    // must be allowed (its server-resolved address and method).
                    foreach ($validated['destinations'] as $dest) {
                        $couponResult = app(\App\Services\CouponDiscountCalculator::class)->calculate($coupon, $this->couponItemsAfterPromotions((int) $storeId, $couponLines, $promotions), ['manualDiscount' => (float) $manualDiscount + $promotions->discount()] + $couponContext + $this->couponDestinationContext($dest) + [
                            'shippingCost' => max(0.0, $multiShipping - $promotions->shippingDiscount),
                            'handlingFee'  => $this->destinationsHandlingFee($validated['destinations']),
                        ]);
                        if (!$couponResult['valid']) {
                            return response()->json(['status' => false, 'message' => $couponResult['message']], 422);
                        }
                    }
                    $convertedDiscount = $couponResult['discount'];
                }

                $calculatedTotal -= $promotions->discount();
                $calculatedTotal -= $convertedDiscount;
                $calculatedTotal -= $manualDiscount;   // already in the charge currency
            }

            if ($calculatedTotal < 0) $calculatedTotal = 0;

            // Bought gift certificates (first destination of a multi-address
            // checkout), then the redeemed ones pay what is left.
            $giftPurchaseTotal = round((float) $giftPurchases->sum('amount'), 6);
            $calculatedTotal += $giftPurchaseTotal;
            if ($isMulti && $giftPurchaseTotal > 0) {
                $destinationGross[array_key_first($destinationGross)] += $giftPurchaseTotal;
            }
            $redeemableTotal = round((float) $calculatedTotal, $decimalPlaces);
            $redemption = $adjustments->redemption((int) $storeId, $adjustmentInput['giftCertificateCodes'], (string) $currencyCode, $redeemableTotal, (int) $decimalPlaces);
            if ($redemption['error'] !== null) {
                return response()->json(['status' => false, 'message' => $redemption['error'], 'reason' => 'gift_certificate_invalid', 'giftCertificateCode' => $redemption['code']], 422);
            }
            $calculatedTotal -= $redemption['total'];
            // Calculation record: the total in the currency's own precision, as order-calculate saves it.
            $calculationAmountDecimal = round($calculatedTotal, $decimalPlaces);

            // Rounded once, to the charge currency's precision; a card
            // payment is capped at the provider's minor unit (GBP configured
            // with 6 decimals is charged in pence), so the stored total
            // equals the charge. `amount` is in the provider's minor unit
            // (cents for USD, yen for JPY).
            $moneyConverter = app(\App\Services\CurrencyConverter::class);
            // The client's `amount` is compared in card precision for every
            // payment method, as order-calculate returns it.
            $calculatedCents = $moneyConverter->toMinorUnits(
                $moneyConverter->roundTo($calculatedTotal, $moneyConverter->cardDecimals($currency)),
                $currency
            );
            $calculatedTotal = (float) $moneyConverter->roundTo(
                $calculatedTotal,
                $isOfflinePayment ? $moneyConverter->decimals($currency) : $moneyConverter->cardDecimals($currency)
            );

            if (abs($calculatedCents - $frontendAmount) > 1) {
                return response()->json([
                    'status'     => false,
                    'message'    => 'Amount mismatch. Order cannot be placed.',
                    'calculated' => $calculatedCents,
                    'received'   => $frontendAmount,
                ], 422);
            }

            if ($isNothingToPay && $calculatedCents !== 0) {
                return response()->json([
                    'status'     => false,
                    'message'    => 'There is still an amount to pay. Choose a payment method for the rest.',
                    'reason'     => 'payment_required',
                    'calculated' => $calculatedCents,
                ], 422);
            }

            // Charge and record the server-calculated amount, never the
            // client's (ECOMAPI-05); the check above only rejects a client
            // that displayed a different total.
            $totalAmountFromPayload = $calculatedTotal;

            // Multi-address: one order per destination, each with its own
            // products + shipping less its share of the discounts. The
            // per-order totals add up exactly to the amount charged.
            $destinationTotals = $isMulti
                ? $this->allocateDestinationTotals(
                    $destinationGross ?? [],
                    (float) $calculatedTotal,
                    (float) $convertedDiscount,
                    (float) $manualDiscount + $promotions->discount() + $redemption['total'],
                    $isOfflinePayment ? $moneyConverter->decimals($currency) : $moneyConverter->cardDecimals($currency)
                )
                : [];
            // The combined discount above, back into its parts.
            $sharesLeft = ['manual' => (float) $manualDiscount, 'promotion' => $promotions->discount(), 'giftCertificate' => $redemption['total']];
            if ($sharesLeft['promotion'] + $sharesLeft['giftCertificate'] > 0) {
                $lastShare = array_key_last($destinationTotals);
                foreach ($destinationTotals as $shareKey => $share) {
                    $destinationTotals[$shareKey] = \App\Services\Checkout\CheckoutAdjustments::splitShare((float) $share['manual'], $sharesLeft, (int) $decimalPlaces, $shareKey === $lastShare) + $share;
                }
            }

            // What Stripe shows for this order: products, shipping and
            // discount from the calculation above, only when they add up
            // exactly to the amount charged (StripeOrderSummary).
            $stripeSummaryLines = $isOfflinePayment ? null : \App\Services\StripeOrderSummary::lines(
                array_merge($calculationItems, $giftPurchases->map(fn ($item) => [
                    'name' => 'Gift certificate for ' . $item->recipient_name, 'sku' => null, 'quantity' => 1,
                    'convertedPrice' => (float) $item->amount, 'lineTotal' => (float) $item->amount,
                ])->all()),
                (float) (!empty($validated['isMultiAddress']) ? ($multiShipping ?? 0) : ($shippingCost ?? 0)),
                (float) $convertedDiscount + (float) $manualDiscount + $promotions->discount() + $redemption['total'],
                (int) $calculatedCents,
                $currency
            );
            // ===== AMOUNT VERIFICATION END =====

            if ($this->checkoutSessionStage === 'quote') {
                // POST web/checkout/stripe-session: the re-priced checkout,
                // in the charge currency, on the resolved account. Nothing
                // has been written.
                $settingsActive = (bool) ($stripeSettings['active'] ?? false);
                $this->checkoutSessionQuote = [
                    'storeId' => (int) $storeId,
                    'amount' => $calculatedCents,
                    'currency' => strtoupper((string) $currencyCode),
                    'captureMethod' => $captureMethod,
                    'paymentMethodTypes' => $stripeMethodTypes,
                    'paymentMethodConfigurationId' => $settingsActive
                        ? ($stripeSettings['settings']['paymentMethodConfigurationId'] ?? null)
                        : null,
                    // Never together with manual capture (Stripe turns it off).
                    'adaptivePricing' => $captureMethod === 'automatic'
                        && (bool) ($stripeSettings['effective']['adaptivePricing'] ?? false),
                    'statementDescriptor' => $settingsActive ? ($stripeSettings['settings']['statementDescriptor'] ?? null) : null,
                    'createCustomer' => $settingsActive && ($stripeSettings['settings']['createCustomerOnPaymentAttempt'] ?? false),
                    // Products and shipping as separate lines, and the order
                    // discount applied to them (null: one order line, when
                    // the lines cannot reproduce the amount exactly).
                    'lineItems' => \App\Services\StripeOrderSummary::checkoutSessionLineItems($stripeSummaryLines, (string) $currencyCode),
                    'discountAmount' => \App\Services\StripeOrderSummary::checkoutSessionDiscount($stripeSummaryLines),
                    // This checkout's shipping address for the PaymentIntent
                    // (null for multi-address orders: no single address).
                    'shipping' => \App\Services\StripeOrderSummary::shipping($validated),
                    'stripeOptions' => $stripeOptions,
                    'livemode' => $stripeConnectEnabled
                        ? (bool) ($stripeCurrencyConnection['livemode'] ?? false)
                        : \App\Services\StripePlatformKeys::secretMatches(\Stripe\Stripe::getApiKey(), true),
                    'userId' => $currentUser?->id,
                ];

                return response()->json(['status' => true]);
            }

            if ($this->checkoutSessionStage === 'complete'
                && $calculatedCents !== (int) $this->checkoutSessionContext['pending']->amount) {
                return response()->json([
                    'status' => false,
                    'message' => 'The order total changed after payment. The payment is released and the order was not placed.',
                ], 422);
            }

            // Offline checkouts have no gateway payment to deduplicate on: a
            // retried or double-submitted request must return the order
            // already placed (OfflineCheckoutIdempotency).
            $offlineIdempotency = null;
            $offlineScope = null;
            $offlineRequestHash = null;
            if ($isOfflinePayment) {
                $offlineIdempotency = app(\App\Services\OfflineCheckoutIdempotency::class);
                $offlineRequestHash = \App\Services\OfflineCheckoutIdempotency::requestHash([
                    'amount' => $calculatedCents,
                    'currency' => strtoupper((string) $currencyCode),
                    'method' => $offlineMethodCode,
                    'email' => $orderEmail,
                    'coupon' => $validated['coupon']['id'] ?? null,
                    'isMultiAddress' => (bool) $isMulti,
                    'products' => $isMulti ? null : collect($validated['products'])->map(fn ($p) => [(int) $p['product_id'], (int) $p['quantity']])->all(),
                    'destinations' => $isMulti ? collect($validated['destinations'])->map(fn ($d) => [
                        'address' => [$d['addressLine1'] ?? null, $d['zip'] ?? null, $d['country'] ?? null],
                        'methodId' => $d['methodId'] ?? $d['method_id'] ?? null,
                        'products' => collect($d['products'])->map(fn ($p) => [(int) $p['product_id'], (int) $p['quantity']])->all(),
                    ])->all() : null,
                    'shipping' => $isMulti ? null : [$validated['method_id'] ?? null, $validated['service_type'] ?? null],
                    'address' => $isMulti ? null : [$validated['addressLine1'] ?? null, $validated['zip'] ?? null, $validated['country'] ?? null],
                    // Only when sent, so other checkouts keep their hash.
                ] + array_filter($adjustmentInput));
                $offlineScope = $offlineIdempotency->scope(
                    $request,
                    $currentUser?->id ? (int) $currentUser->id : null,
                    $orderEmail,
                    $request->header('X-Session-ID'),
                    $offlineRequestHash
                );
                $offlineIdempotency->releaseExpired((int) $storeId, $offlineScope);
            }

            // Every write from here until the payment is verified is atomic:
            // a declined card, 3D Secure step or any error rolls back the
            // customer, coupon usage, orders, items, stock and payment rows.
            // The finally block below rolls back if this is still open.
            DB::connection('tenant')->beginTransaction();
            $checkoutTransactionOpen = true;
            $sendGuestAccountEmail = false;

            // Waits here while a request with the same scope is in progress.
            if ($offlineScope !== null && !$offlineIdempotency->claim((int) $storeId, $offlineScope, $offlineRequestHash)) {
                DB::connection('tenant')->rollBack();
                $checkoutTransactionOpen = false;

                return $this->offlineCheckoutReplay((int) $storeId, $offlineIdempotency->existing((int) $storeId, $offlineScope), $offlineRequestHash);
            }

            // One order per Checkout Session: place-order and the webhook
            // wait for each other here; the second sees the first's order.
            $lockedCheckout = null;
            if ($this->checkoutSessionStage === 'complete') {
                $lockedCheckout = \App\Models\StripeCheckoutSession::whereKey($this->checkoutSessionContext['pending']->id)
                    ->lockForUpdate()
                    ->first();
                if (!$lockedCheckout || $lockedCheckout->order_id !== null) {
                    DB::connection('tenant')->rollBack();
                    $checkoutTransactionOpen = false;

                    return $lockedCheckout
                        ? $this->checkoutSessionOrderResponse($lockedCheckout)
                        : response()->json(['status' => false, 'message' => 'Checkout session not found.'], 404);
                }
            }

            // ECOMAPI-23: re-check the coupon's usage limits under a row
            // lock, so concurrent checkouts cannot both take its last use.
            if (!empty($coupon)) {
                $lockedCouponError = app(\App\Services\CouponDiscountCalculator::class)
                    ->lockedUsageLimitError($coupon, $couponContext);
                if ($lockedCouponError !== null) {
                    // The finally block rolls the transaction back.
                    return response()->json(['status' => false, 'message' => $lockedCouponError], 422);
                }
            }

            // The certificates' balances again, now locked until the order is
            // saved: two checkouts can never spend the same balance.
            if ($redemption['rows'] !== []) {
                $lockedRedemption = $adjustments->redemption((int) $storeId, $adjustmentInput['giftCertificateCodes'], (string) $currencyCode, $redeemableTotal, (int) $decimalPlaces, true);
                if ($lockedRedemption['error'] !== null || abs($lockedRedemption['total'] - $redemption['total']) > 0.000001) {
                    // The finally block rolls the transaction back.
                    return response()->json([
                        'status' => false,
                        'message' => $lockedRedemption['error'] ?? 'The balance of a gift certificate has changed. Review your order total and try again.',
                        'reason' => 'gift_certificate_changed',
                    ], 422);
                }
                $redemption = $lockedRedemption;
            }

            // Only a signed-in shopper's order belongs to an account. A guest
            // checkout is never attached to an existing account because its
            // email matches (anyone could type that email): it gets a guest
            // customer of this store, reused for the same email.
            $user = $currentUser;
            $customer = null;
            $isGuest = !$user;
            // The guest-account email invites a guest to sign up; not sent
            // when this store already has an account for the email.
            $guestEmailHasAccount = $isGuest && User::query()
                ->where('store_id', $storeId)
                ->where('userRole', 2)
                ->whereRaw('LOWER(TRIM(email)) = ?', [$orderEmail])
                ->exists();

            if ($user) {
                $customer = $user->customer;
                if (!$customer) {
                    $primary = $validated['isMultiAddress'] ? $validated['destinations'][0] : $validated;
                    $customer = Customer::create([
                        'store_id'       => $storeId,
                        'first_name'     => $primary['firstName'] ?? '',
                        'last_name'      => $primary['lastName'] ?? '',
                        'email'          => $validated['email'],
                        'phone'          => $primary['phone'] ?? null,
                        'company_name'   => $primary['companyName'] ?? null,
                        'address'        => $primary['addressLine1'] ?? '',
                        'address_line_2' => $primary['addressLine2'] ?? null,
                        'city'           => $primary['city'] ?? null,
                        'state'          => $primary['state'] ?? null,
                        'zip'            => $primary['zip'] ?? null,
                        'country'        => $primary['country'] ?? null,
                    ]);
                    $user->customer_id = $customer->id;
                    $user->save();
                }
            } else {
                $primary = $validated['isMultiAddress'] ? $validated['destinations'][0] : $validated;
                $guestCustomerResolver = app(\App\Services\GuestCheckoutCustomerResolver::class);
                $customer = $guestCustomerResolver->resolveOrCreate($storeId, $orderEmail, [
                    'first_name'     => $primary['firstName'] ?? '',
                    'last_name'      => $primary['lastName'] ?? '',
                    'phone'          => $primary['phone'] ?? null,
                    'company_name'   => $primary['companyName'] ?? null,
                    'address'        => $primary['addressLine1'] ?? '',
                    'address_line_2' => $primary['addressLine2'] ?? null,
                    'city'           => $primary['city'] ?? null,
                    'state'          => $primary['state'] ?? null,
                    'zip'            => $primary['zip'] ?? null,
                    'country'        => $primary['country'] ?? null,
                ]);
            }

            $user = $currentUser;
            if (!$user && $request->bearerToken()) {
                $token = \Laravel\Sanctum\PersonalAccessToken::findToken($request->bearerToken());
                $user = $token?->tokenable;
            }

            $sessionId  = $request->header('X-Session-ID');
            $userId     = $user?->id;

            if ($orderEmail) {
                // ECOMAPI-23: only the coupon used by this order is marked
                // used (previously every coupon of this shopper was), and
                // only when a coupon was applied at all.
                if (!empty($coupon)) {
                    CouponUsage::where('store_id', $storeId)
                        ->where('coupon_id', $coupon->id)
                        ->whereRaw('LOWER(email) = ?', [$orderEmail])
                        ->where(function ($q) use ($userId, $sessionId) {
                            if ($userId) $q->orWhere('user_id', $userId);
                            // Rows saved with the quoted or the normalized
                            // X-Session-ID spelling both belong to this guest.
                            $sessionValues = \App\Support\GuestSession::spellings($sessionId, [$sessionId]);
                            if ($sessionValues) $q->orWhereIn('session_id', $sessionValues);
                        })
                        ->update(['user_used' => 1]);
                }
            }

            // Sent only after the payment is verified and committed.
            // A store that creates accounts itself sends the set-password
            // email instead.
            $createAccountAfterOrder = $isGuest && !$guestEmailHasAccount && $checkoutPolicy->createsAccounts((int) $storeId);
            $sendGuestAccountEmail = $isGuest
                && !$guestEmailHasAccount
                && !$createAccountAfterOrder
                && app(\App\Services\TransactionalEmailService::class)->isEnabled($storeId, 'guest_account_created');

            $orders = [];
            $totalOrderAmount = 0;

            // Saved payment method: an offline method's configured name (not
            // its code); the shopper-facing label otherwise, as before.
            $storedPaymentMethod = $isOfflinePayment
                ? (app(\App\Services\PaymentMethodLabels::class)->offlineName((int) $storeId, $offlineMethodCode) ?? $validated['paymentMethod'])
                : $validated['paymentMethod'];

            // Recorded from the connection, not from the request body. A
            // Stripe Checkout Session completes later (also by webhook): its
            // payload holds what was recorded when the shopper started it.
            $placedFrom = $this->checkoutSessionStage === 'complete'
                ? ['ip' => $validated['ipAddress'] ?? $request->ip(), 'country' => $validated['orderPlaceCountry'] ?? null]
                : \App\Support\ClientIp::forOrder($request, $validated['ipAddress'] ?? null, $validated['orderPlaceCountry'] ?? null);

            $checkoutBilling = ($validated['billingSame'] ?? true) ? null : \App\Support\CheckoutBillingAddress::resolve(
                $validated['billingAddress'] ?? null,
                (int) $storeId,
                $currentUser?->id,
                $sessionId,
                $existingDraft && str_contains((string) $existingDraft->isdrafturl, 'quoteToken=')
                    ? \Illuminate\Support\Str::after((string) $existingDraft->isdrafturl, 'quoteToken=')
                    : null,
                $validated['email']
            );

            $commonOrderFields = [
                // Existing drafts keep their original context. New authenticated
                // orders stay unassociated with a guest session.
                'session_id'                    => $existingDraft?->session_id ?? ($currentUser ? null : $sessionId),
                'ip_address'                    => $placedFrom['ip'],
                'order_place_country'           => $placedFrom['country'],
                'is_save_address_for_shipping'  => $validated['isSaveAddressForShipping'] ?? false,
                'is_save_address_for_billing'   => $validated['isSaveAddressForBilling'] ?? false,
                'billing_same'                  => $validated['billingSame'] ?? true,
            ];

            $draftConvertFields = [
                'is_draft'   => 0,
                'isdrafturl' => null,
            ];

            if (!$isMulti) {
                $totalAmount = $totalAmountFromPayload;

                $billing = BillingInformation::create([
                    'store_id'        => $storeId,
                    'first_name'      => $validated['firstName'],
                    'last_name'       => $validated['lastName'],
                    'customer_id'     => $customer->id,
                    'company_name'    => $validated['companyName'] ?? null,
                    'email'           => $validated['email'],
                    'phone'           => $validated['phone'] ?? null,
                    'address_line_1'  => $validated['addressLine1'],
                    'address_line_2'  => $validated['addressLine2'] ?? null,
                    'city'            => $validated['city'] ?? null,
                    'state'           => $validated['state'] ?? null,
                    'zip'             => $validated['zip'] ?? null,
                    'country'         => $validated['country'] ?? null,
                    'payment_method'  => $storedPaymentMethod,
                    'shipping_method' => $shippingMethod,
                    'shipping_data'   => $shippingDataToSave,
                ]);

                $orderPayload = array_merge([
                    'store_id'               => $storeId,
                    'user_id'                => $user?->id ?? $existingDraft?->user_id,
                    'customer_id'            => $customer->id,
                    'billing_information_id' => $billing->id,
                    'billing_address'        => $checkoutBilling ?? $this->billingAddressSnapshot($billing),
                    'status'                 => $localOrderStatus,
                    'shipping_cost'          => $shippingCost,
                    'comments'               => $validated['comments'] ?? null,
                    'device_type'            => $validated['deviceType'] ?? null,
                    'user_type'              => $isGuest ? 'guest' : ($validated['userType'] ?? null),
                    'total_amount'           => $totalAmount,
                    'currency_code'          => $currencyCode,
                    'currency_symbol'        => $currencySymbol,
                    'exchange_rate'          => $exchangeRate,
                    'discountAmount'         => $convertedDiscount,
                    // The column is manual_discount (the camelCase key was
                    // never fillable, so it was silently dropped).
                    'manual_discount'        => $manualDiscount,
                    'coupon_code'            => $couponCode,
                    'is_multi_address'       => false,
                    'newsletter'             => $validated['newsletter'] ?? false,
                ], $commonOrderFields, $displayCurrencyFields, \App\Services\Checkout\CheckoutAdjustments::orderColumns($promotions->discount(), $redemption['total'], $giftPurchaseTotal, $existingDraft));

                if ($existingDraft) {
                    $existingDraft->items()->delete();
                    $existingDraft->update(array_merge(
                        $orderPayload,
                        $draftConvertFields,
                        ['order_number' => null]
                    ));
                    $order = $existingDraft->fresh();
                } else {
                    $order = Order::create(array_merge(
                        $orderPayload,
                        ['order_number' => null]
                    ));
                }

                // The order number is assigned after the payment is verified
                // (below), so the store-wide numbering lock is not held while
                // Stripe is called.
                $order->refresh();

                foreach ($validated['products'] as $item) {
                    $product = Product::where('store_id', $storeId)->find($item['product_id']);
                    if ($product) {
                        $orderItem = $order->items()->create([
                            'store_id'   => $storeId,
                            'product_id' => $product->id,
                            'quantity'   => $item['quantity'],
                            'price'      => $resolvePrice($product),
                        ]);
                        if (!$this->reserveCheckoutStock($order, $orderItem, $product)) {
                            // The finally block rolls the checkout transaction back.
                            return response()->json([
                                'status'    => false,
                                'message'   => "Insufficient stock for {$product->name}.",
                                'productId' => (int) $product->id,
                            ], 422);
                        }
                    }
                }

                $orders[] = $order;
                $totalOrderAmount = $totalAmount;
            } else {
                $destIndex = 0;
                foreach ($validated['destinations'] as $destKey => $dest) {
                    // This destination's share, not the whole checkout total.
                    $destinationShare = $destinationTotals[$destKey] ?? ['total' => $totalAmountFromPayload, 'coupon' => $convertedDiscount, 'manual' => $manualDiscount];
                    $totalAmount = $destinationShare['total'];

                    $billing = BillingInformation::create([
                        'store_id'        => $storeId,
                        'first_name'      => $dest['firstName'],
                        'last_name'       => $dest['lastName'],
                        'customer_id'     => $customer->id,
                        'company_name'    => $dest['companyName'] ?? null,
                        'email'           => $validated['email'],
                        'phone'           => $dest['phone'] ?? null,
                        'address_line_1'  => $dest['addressLine1'],
                        'address_line_2'  => $dest['addressLine2'] ?? null,
                        'city'            => $dest['city'],
                        'state'           => $dest['state'],
                        'zip'             => $dest['zip'],
                        'country'         => $dest['country'],
                        'payment_method'  => $storedPaymentMethod,
                        'shipping_method' => $dest['shippingMethod'],
                        'shipping_data'   => $dest['shippingData'] ?? null,
                    ]);

                    $orderPayload = array_merge([
                        'store_id'               => $storeId,
                        'user_id'                => $user?->id ?? $existingDraft?->user_id,
                        'customer_id'            => $customer->id,
                        'billing_information_id' => $billing->id,
                        'billing_address'        => $checkoutBilling ?? $this->billingAddressSnapshot($billing),
                        'status'                 => $localOrderStatus,
                        'shipping_cost'          => $dest['shippingCost'],
                        'comments'               => $validated['comments'] ?? null,
                        'device_type'            => $validated['deviceType'] ?? null,
                        'user_type'              => $isGuest ? 'guest' : ($validated['userType'] ?? null),
                        'total_amount'           => $totalAmount,
                        'currency_code'          => $currencyCode,
                        'currency_symbol'        => $currencySymbol,
                        'exchange_rate'          => $exchangeRate,
                        'discountAmount'         => $destinationShare['coupon'],
                        // The column is manual_discount (the camelCase key
                        // was never fillable, so it was silently dropped).
                        'manual_discount'        => $destinationShare['manual'],
                        'coupon_code'            => $couponCode,
                        'is_multi_address'       => true,
                        'newsletter'             => $validated['newsletter'] ?? false,
                    ], $commonOrderFields, $displayCurrencyFields, \App\Services\Checkout\CheckoutAdjustments::orderColumns(
                        $destinationShare['promotion'] ?? 0.0,
                        $destinationShare['giftCertificate'] ?? 0.0,
                        $destIndex === 0 ? $giftPurchaseTotal : 0.0,
                        $existingDraft
                    ));

                    if ($existingDraft && $destIndex === 0) {
                        $existingDraft->items()->delete();
                        $existingDraft->update(array_merge(
                            $orderPayload,
                            $draftConvertFields,
                            ['order_number' => null]
                        ));
                        $order = $existingDraft->fresh();
                    } else {
                        $order = Order::create(array_merge(
                            $orderPayload,
                            ['order_number' => null]
                        ));
                    }

                    // Numbered after the payment is verified (see below).
                    $order->refresh();

                    foreach ($dest['products'] as $item) {
                        $product = Product::where('store_id', $storeId)->find($item['product_id']);
                        if ($product) {
                            $orderItem = $order->items()->create([
                                'store_id'   => $storeId,
                                'product_id' => $product->id,
                                'quantity'   => $item['quantity'],
                                'price'      => $resolvePrice($product),
                            ]);
                            if (!$this->reserveCheckoutStock($order, $orderItem, $product)) {
                                // The finally block rolls the checkout transaction back.
                                return response()->json([
                                    'status'    => false,
                                    'message'   => "Insufficient stock for {$product->name}.",
                                    'productId' => (int) $product->id,
                                ], 422);
                            }
                        }
                    }

                    $orders[] = $order;
                    $totalOrderAmount += $totalAmount;
                    $destIndex++;
                }
            }

            // Gifts, promotion uses and certificate balances: all part of this
            // transaction, so a failed payment takes nothing.
            $adjustments->addFreeItems($orders[0], $promotions, fn ($giftOrder, $giftLine, $giftProduct) => $this->reserveCheckoutStock($giftOrder, $giftLine, $giftProduct));
            if ($promotionProblem = $adjustments->recordPromotions($orders[0], $promotions, $userId, $orderEmail)) {
                return response()->json(['status' => false, 'message' => $promotionProblem, 'reason' => 'promotion_unavailable'], 422);
            }
            $adjustments->giftCertificates()->redeem($redemption['rows'], $orders[0]);

            // Order number ab available hai
            $generatedOrderNumber = $orders[0]->order_number ?? null;

            // ===== CREATE PAYMENT INTENT (after order, with order_number) =====
            // Offline orders skip the whole gateway step (no Stripe call).
            if (!$isOfflinePayment) {
            if ($this->checkoutSessionStage === 'complete') {
                // Paid through the Checkout Session (verified with Stripe on
                // the session's own account before the transaction).
                $intent = $this->checkoutSessionContext['intent'];
            } elseif (!empty($validated['paymentIntentId'])) {
                // Resubmission after 3D Secure: continue the same intent on
                // the same account instead of creating a second charge.
                try {
                    $intent = $connectedStripe->resumePaymentIntent($validated['paymentIntentId'], [
                        'amount' => $calculatedCents,
                        'currency' => $currencyCode,
                        'paymentMethodId' => $validated['paymentMethodId'],
                        'storeId' => $storeId,
                    ], $stripeOptions);
                } catch (\App\Exceptions\StripePaymentIntentMismatchException $mismatch) {
                    // An express-checkout intent was already confirmed by the
                    // wallet, so a checkout that no longer matches it (cart,
                    // coupon or shipping changed) would leave the money held
                    // with no order. Release it, but only when it is provably
                    // this store's express intent, read on this checkout's
                    // account, and the caller holds its PaymentMethod.
                    // releaseUnrecordedIntent re-reads the intent's state,
                    // skips intents that already have an order and uses
                    // fixed idempotency keys, so retries never release twice.
                    $paymentReleased = false;
                    $mismatchIntent = $mismatch->intent;
                    if ($mismatchIntent
                        && (string) ($mismatchIntent->metadata['checkout_type'] ?? '') === 'express_checkout'
                        && (string) ($mismatchIntent->metadata['store_id'] ?? '') === (string) $storeId
                        && (is_string($mismatchIntent->payment_method)
                            ? $mismatchIntent->payment_method
                            : ($mismatchIntent->payment_method->id ?? null)) === $validated['paymentMethodId']) {
                        $connectedStripe->releaseUnrecordedIntent($mismatchIntent, $stripeOptions, 'express_checkout_mismatch');
                        $paymentReleased = true;
                    }

                    return response()->json(array_filter([
                        'status' => false,
                        'message' => $mismatch->getMessage(),
                        'reason' => $paymentReleased ? 'express_payment_released' : null,
                        'paymentReleased' => $paymentReleased ?: null,
                    ], fn ($value) => $value !== null), 422);
                }
            } else {
            // ECOMAPI-20 scoping for every Stripe object of this attempt.
            $stripeAttemptOwner = $user?->id ? 'u' . $user->id : 'e' . $orderEmail;
            $stripeAttemptParts = [$validated['paymentMethodId'] ?? null, $calculatedCents, strtolower((string) $currencyCode)];
            $stripeCustomerName = trim(($validated['firstName'] ?? '') . ' ' . ($validated['lastName'] ?? '')) ?: null;

            // Per-attempt Customers are for guests and stores with saved
            // cards off; a saved-cards shopper already has $stripeCustomerId.
            if ($stripeCustomerId === null
                && !$savedCardsShopper
                && $stripeSettings['active']
                && ($stripeSettings['settings']['createCustomerOnPaymentAttempt'] ?? false)) {
                // A signed-in shopper is described by their account; a guest
                // by the details entered at checkout.
                $attemptDetails = $currentUser && (int) ($currentUser->store_id ?? 0) === (int) $storeId
                    && (int) ($currentUser->userRole ?? 0) === 2
                    ? \App\Services\StripeCheckoutCustomers::accountDetails($currentUser, $validated)
                    : [
                        'email' => $validated['email'],
                        'name' => $stripeCustomerName,
                        'phone' => $validated['phone'] ?? null,
                    ];
                $stripeCustomerId = $stripeCustomers->createAttemptCustomer($attemptDetails + [
                    'storeId' => (int) $storeId,
                    'customerType' => $currentUser ? 'registered' : 'guest',
                ], $stripeOptions, $this->scopedIdempotencyKey(
                    'customer_',
                    (int) $storeId,
                    $stripeAttemptOwner,
                    $request,
                    $stripeAttemptParts
                ));
            }

            // Every direct PaymentIntent belongs to a Stripe Customer, so the
            // Stripe Dashboard shows who paid (Checkout Sessions have their
            // own). A signed-in shopper's Customer is resolved before the
            // transaction (above). A guest: one reusable Customer per
            // checkout email, never a new one for each payment (that is
            // createCustomerOnPaymentAttempt, above). Best effort: Stripe
            // failing here never blocks the payment.
            if ($stripeCustomerId === null && !($storeShopper ?? null)) {
                $stripeCustomerId = $stripeCustomers->guestCustomer((int) $storeId, (string) $orderEmail, [
                    'name' => $stripeCustomerName,
                    'phone' => $validated['phone'] ?? null,
                ], $stripeOptions);
            }

            $paymentMethodConfigurationId = $stripeSettings['active']
                ? ($stripeSettings['settings']['paymentMethodConfigurationId'] ?? null)
                : null;

            $intentParameters = array_filter([
                'amount' => $calculatedCents,
                'currency' => strtolower($currencyCode),
                'payment_method' => $validated['paymentMethodId'],
                'confirmation_method' => 'manual',
                // A Payment Method Configuration decides the methods itself
                // (Stripe rejects it together with payment_method_types).
                // Confirmation happens here, so no redirect-based methods.
                'payment_method_types' => $paymentMethodConfigurationId ? null : $stripeMethodTypes,
                'automatic_payment_methods' => $paymentMethodConfigurationId
                    ? ['enabled' => true, 'allow_redirects' => 'never']
                    : null,
                'payment_method_configuration' => $paymentMethodConfigurationId,
                'customer' => $stripeCustomerId,
                'setup_future_usage' => $saveStripePaymentMethod ? 'on_session' : null,
                'confirm' => true,
                'capture_method' => $captureMethod,
                // receipt_email is set once the order exists, together with
                // the "Order # ... for ..." description (see after commit).
                'statement_descriptor_suffix' => $stripeSettings['active']
                    ? ($stripeSettings['settings']['statementDescriptor'] ?? null)
                    : null,
                // The order's shipping contact and itemized summary
                // (products, shipping, discount) for the Stripe Dashboard.
                'shipping' => \App\Services\StripeOrderSummary::shipping($validated),
                'amount_details' => \App\Services\StripeOrderSummary::amountDetails(
                    $stripeSummaryLines,
                    \App\Services\StripeOrderSummary::shipping($validated)
                ),
            ], fn ($value) => $value !== null);

            $intent = $connectedStripe->createPaymentIntent($intentParameters + [
                // Direct PaymentIntent (no Checkout Session): its metadata is
                // the only record in Stripe of what it paid for. store_id
                // binds it to this store (3DS resubmission, webhook retry
                // guard); order_number and customer_id follow once the order
                // exists (describeStripePayment). No description (it has its
                // own field), product lists or contact details.
                'metadata' => array_filter([
                    'store_id' => (string) $storeId,
                    'currency' => strtoupper((string) $currencyCode),
                    'customer_id' => isset($storeShopper->customer_id) && $storeShopper->customer_id
                        ? (string) $storeShopper->customer_id
                        : null,
                ], fn ($value) => $value !== null),
            ], array_merge($stripeOptions, [
                // ECOMAPI-20: scoped to store + shopper; no random fallback.
                'idempotency_key' => $this->scopedIdempotencyKey(
                    'payment_',
                    (int) $storeId,
                    $stripeAttemptOwner,
                    $request,
                    $stripeAttemptParts
                ),
            ]));
            }

            // A retried request (same Idempotency-Key) or a resubmitted intent
            // that already produced an order must not create a second one.
            $alreadyRecorded = Payment::where('stripe_session_id', $intent->id)->first();
            if ($alreadyRecorded) {
                DB::connection('tenant')->rollBack();
                $checkoutTransactionOpen = false;
                $recordedOrders = Order::with('items.product.images', 'billingInformation', 'customer')
                    ->where('id', $alreadyRecorded->order_id)
                    ->where('store_id', $storeId)
                    ->get();

                // ECOMAPI-20: only the shopper who placed that order may see
                // it again (same account, or same email for a guest).
                $recordedOrder = $recordedOrders->first();
                $recordedOwnerMatches = $recordedOrder && (
                    $user?->id
                        ? (int) $recordedOrder->user_id === (int) $user->id
                        : strcasecmp((string) optional($recordedOrder->billingInformation)->email, (string) $orderEmail) === 0
                );
                if (!$recordedOwnerMatches) {
                    return response()->json([
                        'status'  => false,
                        'message' => 'This payment was already used for another order.',
                    ], 409);
                }

                return response()->json($this->placeOrderBody([
                    'status'            => true,
                    'message'           => 'Order already placed successfully.',
                    'payment_intent_id' => $intent->id,
                    'payment_status'    => $intent->status,
                    'capture_method'    => $captureMethod,
                    'order_number'      => $recordedOrders->first()?->order_number,
                ], $recordedOrders));
            }

            if (in_array($intent->status, ['requires_action', 'requires_source_action'])) {
                // Nothing is kept until the payment succeeds. After Stripe.js
                // handles the action, resubmit with paymentIntentId; the
                // order number is assigned on that final submission.
                // 200: not an error, the payment needs the shopper.
                // requiresAction/nextAction give the same structure as the
                // other place-order responses (camelCase keys only).
                return response()->json([
                    'status' => 'requires_action',
                    'requiresAction' => true,
                    'message' => 'Additional authentication is required to complete the payment.',
                    'paymentIntentClientSecret' => $intent->client_secret,
                    'paymentIntentId' => $intent->id,
                    'paymentStatus' => $intent->status,
                    'orderNumber' => null,
                    'nextAction' => [
                        'type' => 'handle_card_action',
                        'clientSecret' => $intent->client_secret,
                        'resubmitWith' => ['paymentIntentId' => $intent->id],
                    ],
                ]);
            }

            if ($intent->status !== $expectedStripeStatus) {
                // Roll back first so the failure log is kept; the orders it
                // would have referenced no longer exist.
                DB::connection('tenant')->rollBack();
                $checkoutTransactionOpen = false;
                // e.g. authorized while automatic capture was expected: do not
                // leave money held for an order that was not saved.
                $connectedStripe->releaseUnrecordedIntent($intent, $stripeOptions, 'unexpected_payment_status');
                \App\Services\StoreLogService::paymentFailed(
                    null,
                    $storeId,
                    'Payment verification failed. Stripe status: ' . $intent->status,
                    [
                        'transaction_id' => $intent->id,
                        'amount'         => $totalOrderAmount,
                        'currency'       => $currencyCode,
                        'payment_method' => $validated['paymentMethod'] ?? 'card',
                    ],
                    [
                        'user_id'       => $user?->id,
                        'customer_type' => $isGuest ? 'guest' : 'registered',
                        'email'         => $validated['email'] ?? null,
                    ]
                );

                return response()->json([
                    'status' => false,
                    'message' => 'Payment verification failed.',
                    'payment_status' => $intent->status,
                    'expected_status' => $expectedStripeStatus,
                ], 422);
            }

            $paymentIntentId = $intent->id;
            } // end Stripe payment verification

            // Payment verified (or offline): number the orders now. The numbering lock is
            // taken here and held only until the commit below, not during the
            // Stripe call. Numbers are still unique (row lock + unique index)
            // and are rolled back with the orders if anything later fails.
            foreach ($orders as $ord) {
                app(\App\Services\OrderNumberGenerator::class)->assign($ord, (int) $storeId);
                $ord->refresh();
            }
            $generatedOrderNumber = $orders[0]->order_number ?? null;
            // Bought certificates: pending until the order is paid.
            if ($giftPurchases->isNotEmpty()) {
                $adjustments->giftCertificates()->issue($orders[0], $giftPurchases);
            }

            // Stripe risk data and billing details (none for offline orders).
            $stripeBillingDetails = null;
            if (!$isOfflinePayment) {
            // Risk data
            $riskScore = null;
            $riskLevel = null;
            $charge = $intent->latest_charge
                // retrieve($id, $opts): the account context must be the
                // second argument or the read goes to the platform account.
                ? \Stripe\Charge::retrieve($intent->latest_charge, $stripeOptions)
                : null;
            if ($charge && $charge->outcome) {
                $riskScore = $charge->outcome->risk_score ?? null;
                $riskLevel = $charge->outcome->risk_level ?? null;
            }
            // ===== PAYMENT INTENT END =====

            // Stripe billing details
            $stripeBillingDetails = null;
            try {
                if ($intent->payment_method) {
                    $paymentMethod = \Stripe\PaymentMethod::retrieve($intent->payment_method, $stripeOptions);
                    if ($paymentMethod->billing_details) {
                        $bd = $paymentMethod->billing_details;
                        $stripeBillingDetails = [
                            'name'         => $bd->name ?? null,
                            'email'        => $bd->email ?? null,
                            'phone'        => $bd->phone ?? null,
                            'addressLine1' => $bd->address->line1 ?? null,
                            'addressLine2' => $bd->address->line2 ?? null,
                            'city'         => $bd->address->city ?? null,
                            'state'        => $bd->address->state ?? null,
                            'zip'          => $bd->address->postal_code ?? null,
                            'country'      => $bd->address->country ?? null,
                        ];
                    }
                }
            } catch (\Exception $stripeEx) {
                Log::warning('Could not fetch Stripe billing details: ' . $stripeEx->getMessage());
            }
            } // end Stripe risk data and billing details

            $stripeBillingDetails = array_filter(
                $stripeBillingDetails ?? [],
                fn ($value) => $value !== null && $value !== ''
            );
            if ($stripeBillingDetails) {
                foreach ($orders as $ord) {
                    // Stripe's card details are the most specific billing
                    // source when present. Keep the checkout snapshot for
                    // fields Stripe did not collect.
                    $ord->update([
                        // The address the shopper typed at checkout is never
                        // replaced by the card form's partial one.
                        'billing_address' => $checkoutBilling
                            ? $checkoutBilling + $stripeBillingDetails
                            : array_replace($ord->billing_address ?? [], $stripeBillingDetails),
                    ]);
                }
            }

            // Saved addresses
            $shippingData = null;
            if ($validated['isSaveAddressForShipping'] ?? false) {
                $shippingData = $isMulti ? $validated['destinations'][0] : [
                    'firstName'    => $validated['firstName'] ?? null,
                    'lastName'     => $validated['lastName'] ?? null,
                    'companyName'  => $validated['companyName'] ?? null,
                    'phone'        => $validated['phone'] ?? null,
                    'addressLine1' => $validated['addressLine1'] ?? null,
                    'addressLine2' => $validated['addressLine2'] ?? null,
                    'city'         => $validated['city'] ?? null,
                    'state'        => $validated['state'] ?? null,
                    'zip'          => $validated['zip'] ?? null,
                    'country'      => $validated['country'] ?? null,
                ];
            }

            $billingData = null;
            if ($validated['isSaveAddressForBilling'] ?? false) {
                $billingData = $checkoutBilling ?? ($stripeBillingDetails ?: null) ?? [
                    'name'         => ($validated['firstName'] ?? '') . ' ' . ($validated['lastName'] ?? ''),
                    'email'        => $validated['email'] ?? null,
                    'phone'        => $validated['phone'] ?? null,
                    'addressLine1' => $validated['addressLine1'] ?? null,
                    'addressLine2' => $validated['addressLine2'] ?? null,
                    'city'         => $validated['city'] ?? null,
                    'state'        => $validated['state'] ?? null,
                    'zip'          => $validated['zip'] ?? null,
                    'country'      => $validated['country'] ?? null,
                ];
            }

            if (($shippingData || $billingData) && $user) {
                SavedAddress::create([
                    'store_id'         => $storeId,
                    'user_id'          => $user->id,
                    'order_id'         => $orders[0]->id,
                    'shipping_address' => $shippingData,
                    'billing_address'  => $billingData,
                ]);
            }

            // "Save this address in my address book": the address book
            // (customer-address/list) reads customer_addresses, so a signed-in
            // shopper's shipping address is added there too. Inside the order
            // transaction: a failed order saves nothing.
            if (($validated['isSaveAddressForShipping'] ?? false) && $currentUser && $customer) {
                $addressBookEntries = $isMulti ? $validated['destinations'] : [$shippingData];
                foreach ($addressBookEntries as $addressBookEntry) {
                    $this->addToCustomerAddressBook($storeId, (int) $customer->id, $addressBookEntry);
                }
            }
            // The same for a different billing address.
            if (($validated['isSaveAddressForBilling'] ?? false) && $checkoutBilling && $currentUser && $customer) {
                $this->addToCustomerAddressBook($storeId, (int) $customer->id, $checkoutBilling);
            }

            $riskData = [
                'risk_score' => $riskScore,
                'risk_level' => $riskLevel ?: 'normal',
            ];

            // The payments table records gateway transactions (Stripe intent,
            // capture, refund). Offline orders have none until the merchant
            // records the payment, as with dashboard orders without a card.
            if (!$isOfflinePayment) {
            Payment::create(array_merge([
                'order_id'          => $orders[0]->id,
                'stripe_session_id' => $paymentIntentId,
                'amount'            => $totalOrderAmount,
                'discountAmount'    => $convertedDiscount,
                'payment_status'    => $localPaymentStatus,
                'stripe_account_id' => $stripeOptions['stripe_account'] ?? null,
                'stripe_livemode' => (bool) ($stripeCurrencyConnection['livemode'] ?? ($intent->livemode ?? false)),
                'stripe_currency' => strtoupper($currencyCode),
            ], $riskData, $this->checkoutSessionStage === 'complete' ? $this->checkoutSessionPaymentFields() : []));
            }

            if ($lockedCheckout !== null) {
                $presentment = $this->checkoutSessionPaymentFields();
                $lockedCheckout->forceFill([
                    'order_id' => $orders[0]->id,
                    'status' => \App\Models\StripeCheckoutSession::COMPLETED,
                    'failure_reason' => null,
                    'payment_intent_id' => $paymentIntentId,
                    'presentment_currency' => $presentment['presentment_currency'],
                    'presentment_amount' => $presentment['presentment_amount'],
                    'completed_at' => now(),
                    // The order now holds the checkout data.
                    'payload' => null,
                ])->save();
            }

            foreach ($orders as $ord) {
                $ord->load('billingInformation');
                \App\Models\OrderTimeline::addEvent($ord->id, $storeId, 'order_created', 'Order created', ['status' => $ord->status], 'dot');
                \App\Models\OrderTimeline::addEvent($ord->id, $storeId, 'status_changed', 'Order status changed', ['previous_status' => 'Incomplete', 'new_status' => $ord->status], 'dot');
                \App\Models\OrderTimeline::addEvent($ord->id, $storeId, 'shipping_quote', 'Shipping quote persisted', [
                    'shipping_cost'   => $currencySymbol . app(\App\Services\CurrencyPrecision::class)->number($ord->shipping_cost, $ord->store_id, $ord->currency_code),
                    'shipping_method' => $ord->billingInformation->shipping_method ?? null,
                ], 'dot');
                \App\Models\OrderTimeline::addEvent($ord->id, $storeId, 'order_confirmed', 'Order confirmed', [], 'dot');

                if ((float) $ord->gift_certificate_amount > 0) {
                    \App\Models\OrderTimeline::addEvent($ord->id, $storeId, 'gift_certificate_redeemed', 'Paid with gift certificate', [
                        'amount' => $currencySymbol . app(\App\Services\CurrencyPrecision::class)->number($ord->gift_certificate_amount, $ord->store_id, $ord->currency_code),
                        'codes'  => implode(', ', array_map(fn ($row) => $row['certificate']->code, $redemption['rows'])),
                    ], 'payment');
                }

                if ($isOfflinePayment) {
                    continue; // No payment has been taken yet.
                }

                $paymentEvent = $captureMethod === 'automatic' ? 'payment_completed' : 'payment_authorized';
                $paymentTitle = $captureMethod === 'automatic' ? 'Payment completed' : 'Payment authorized';

                \App\Models\OrderTimeline::addEvent($ord->id, $storeId, $paymentEvent, $paymentTitle, [
                    'source'         => ucwords(str_replace('_', ' ', $validated['paymentMethod'] ?? 'N/A')),
                    'amount'         => $currencySymbol . app(\App\Services\CurrencyPrecision::class)->number($ord->total_amount, $ord->store_id, $ord->currency_code),
                    'payment_intent' => $paymentIntentId,
                ], 'payment');
            }

            // Every placed order gets its order_calculations row (order number +
            // legacy store ID) in this transaction: committed with the order,
            // rolled back with a failed checkout. Same values as order-calculate.
            $calculationRecorder = app(\App\Services\OrderCalculationRecorder::class);
            $destinationKeys = $isMulti ? array_keys($validated['destinations']) : [];
            foreach ($orders as $orderIndex => $ord) {
                // Multi-address: each order's own share of the checkout.
                $destinationKey = $destinationKeys[$orderIndex] ?? null;
                $orderShare = $destinationKey !== null ? ($destinationTotals[$destinationKey] ?? null) : null;
                $calculationRecorder->recordPlacedOrder($ord, (int) $storeId, [
                    'currency_id'               => $currency->id ?? null,
                    'amount_decimal'            => $orderShare ? round((float) $orderShare['total'], $decimalPlaces) : $calculationAmountDecimal,
                    'amount_cents'              => $orderShare
                        ? $moneyConverter->toMinorUnits($moneyConverter->roundTo((float) $orderShare['total'], $moneyConverter->cardDecimals($currency)), $currency)
                        : $calculatedCents,
                    'shipping_cost'             => round((float) ($orderShare ? $ord->shipping_cost : $shippingCost), $decimalPlaces),
                    'manual_discount'           => $orderShare ? $orderShare['manual'] : $manualDiscount,
                    'converted_coupon_discount' => $orderShare ? $orderShare['coupon'] : ($convertedDiscount ?? 0),
                    'currency'                  => [
                        'id'           => $currency->id,
                        'code'         => $currency->code,
                        'name'         => $currency->name,
                        'symbol'       => $currency->symbol,
                        'exchangeRate' => number_format((float) $exchangeRate, 6, '.', ''),
                    ],
                    'coupon'                    => !empty($coupon) ? [
                        'id'             => $coupon->id,
                        'couponCode'     => $coupon->couponCode,
                        'discountAmount' => (float) $coupon->discountAmount,
                        'discountType'   => $coupon->discountType,
                    ] : null,
                    'matched_rate'              => $orderShare ? ($validated['destinations'][$destinationKey]['shippingData'] ?? $matchedRate) : $matchedRate,
                    'items'                     => $orderShare ? ($destinationItems[$destinationKey] ?? []) : $calculationItems,
                    'payload'                   => $request->all(),
                ]);
            }

            // The offline claim points at its orders, committed with them.
            if ($offlineScope !== null) {
                $offlineIdempotency->complete(
                    (int) $storeId,
                    $offlineScope,
                    collect($orders)->pluck('id')->all(),
                    $generatedOrderNumber
                );
            }

            // Payment verified and recorded: keep the orders.
            DB::connection('tenant')->commit();
            $checkoutTransactionOpen = false;

            // The intent was created before the order number existed: now
            // the payment gets its description ("Order # 600106 for
            // test@test.com") and, with sendReceiptEmail on, its receipt
            // email - after the description, so the receipt Stripe sends
            // carries it. Awaiting capture: both on the PaymentIntent
            // (Stripe sends the receipt once the payment succeeds). Already
            // captured: the receipt email (and description) on its Charge,
            // which makes Stripe send the receipt then. A receipt email
            // already on the intent is never set again. Best effort: a
            // failure here never fails the placed order.
            if (!$isOfflinePayment) {
                $this->describeStripePayment(
                    $intent,
                    (string) $paymentIntentId,
                    \App\Services\StripeOrderSummary::description(
                        (string) $generatedOrderNumber,
                        $this->orderBillingEmail($orders[0] ?? null) ?? ($validated['email'] ?? null)
                    ),
                    ($stripeSettings['active'] ?? false) && ($stripeSettings['settings']['sendReceiptEmail'] ?? false)
                        ? ($validated['email'] ?? null)
                        : null,
                    $stripeOptions,
                    // Direct and express PaymentIntents get the order's
                    // identifiers (Stripe merges metadata, so store_id and
                    // the express keys stay). Checkout Session payments keep
                    // their own storeId/pendingCheckoutId metadata unchanged.
                    $this->checkoutSessionStage === 'complete' ? null : array_filter([
                        'order_number' => (string) $generatedOrderNumber,
                        'customer_id' => isset($orders[0]) && $orders[0]->customer_id
                            ? (string) $orders[0]->customer_id
                            : null,
                    ], fn ($value) => $value !== null && $value !== '')
                );
            }

            if ($createAccountAfterOrder) {
                $checkoutPolicy->createAccount((int) $storeId, $customer, $orderEmail);
            }

            if ($sendGuestAccountEmail) {
                try {
                    $frontendUrl = store_frontend_url($storeId);
                    $registerLink = $frontendUrl . '/auth/signup';
                    Mail::to($validated['email'])->send(new \App\Mail\GuestAccountMail($customer->first_name, $validated['email'], $registerLink, $storeId));
                } catch (\Exception $mailEx) {
                    Log::error('GUEST ACCOUNT EMAIL FAILED', ['error' => $mailEx->getMessage(), 'email' => $validated['email']]);
                }
            }

            // ===================== SYSTEM LOGS START =====================
            try {
                $customerType = $isGuest ? 'guest' : 'registered';
                $email = $validated['email'] ?? null;
                $orderIdForLog = $orders[0]->id ?? null;
                // Summary must show the customer-facing order number (dynamic sequence), not the internal row ID.
                $orderNumberForLog = \App\Services\StoreLogService::orderNumber($orders[0] ?? null);

                if (!$isMulti && !empty($ratesResponse['rates'] ?? [])) {
                    $destination = [
                        'streetAddress1' => $validated['addressLine1'] ?? '',
                        'streetAddress2' => $validated['addressLine2'] ?? '',
                        'city'           => $validated['city'] ?? '',
                        'postcode'       => $validated['zip'] ?? '',
                        'stateName'      => $validated['state'] ?? '',
                        'stateIso2'      => $validated['state'] ?? '',
                        'countryIso2'    => $validated['country'] ?? 'US',
                        'addressType'    => 'residential',
                        'customAddressFields' => [],
                    ];

                    $cartItemsForLog = [];
                    foreach ($validated['products'] as $item) {
                        $product = Product::where('store_id', $storeId)->find($item['product_id']);
                        if ($product) {
                            $cartItemsForLog[] = [
                                'product_id' => $product->id,
                                'name'       => $product->name ?? '',
                                'sku'        => $product->sku ?? null,
                                'quantity'   => $item['quantity'],
                                'weight'     => $product->weight ?? 0,
                                'dimensions' => $product->dimensions,
                            ];
                        }
                    }

                    $rates = $ratesResponse['rates'];

                    $moduleName = 'Shipping';
                    if ($matchedRate) {
                        if (!empty($matchedRate['is_fedex']) && $matchedRate['is_fedex'] === true) {
                            $moduleName = 'FedEx (fedex)';
                        } else {
                            $moduleName = $matchedRate['display_name'] ?? 'Shipping';
                        }
                    } elseif (!empty($rates[0])) {
                        $first = $rates[0];
                        if (!empty($first['is_fedex']) && $first['is_fedex'] === true) {
                            $moduleName = 'FedEx (fedex)';
                        } else {
                            $moduleName = $first['display_name'] ?? 'Shipping';
                        }
                    }

                    \App\Models\SystemLog::create([
                        'store_id'      => $storeId,
                        'order_id'      => $orderIdForLog,
                        'customer_id'   => $customer->id ?? null,
                        'user_id'       => $user?->id,
                        'severity'      => 'success',
                        'type'          => 'Shipping quote',
                        'module'        => $moduleName,
                        'summary'       => 'Successfully retrieved shipping quote',
                        'customer_type' => $customerType,
                        'email'         => $email,
                        'logged_at'     => now(),
                        'log_data'      => [
                            'request' => [
                                'date'        => \App\Support\StoreFormat::dateTime(now(), (int) $storeId),
                                'customer'    => $customerType === 'guest' ? 'guest' : trim(($customer->first_name ?? '') . ' ' . ($customer->last_name ?? '')),
                                'email'       => $email,
                                'destination' => $destination,
                                'cart_items'  => $cartItemsForLog,
                                'weight'      => $packageInfo['total_weight'] ?? null,
                                // The package's own unit (store weight unit), not a fixed LBS.
                                'weight_unit' => $packageInfo['weight_unit'] ?? \App\Services\Shipping\ShippingPackageBuilder::storeWeightUnit((int) $storeId),
                            ],
                            'carrier_quotes' => $rates,
                            'matched_rate'   => $matchedRate,
                        ],
                    ]);
                }

                if (!$isOfflinePayment) {
                $commonPayment = [
                    'store_id'      => $storeId,
                    'order_id'      => $orderIdForLog,
                    'customer_id'   => $customer->id ?? null,
                    'user_id'       => $user?->id,
                    'type'          => 'Payment gateway',
                    'module'        => 'Credit Card (via Stripe)',
                    'customer_type' => $customerType,
                    'email'         => $email,
                    'logged_at'     => now(),
                ];

                \App\Models\SystemLog::create(array_merge($commonPayment, [
                    'severity' => 'success',
                    'summary'  => ($captureMethod === 'automatic'
                        ? 'Payment with Credit Card (via Stripe) has been captured successfully for Order ID: '
                        : 'Payment with Credit Card (via Stripe) has been authorized successfully for Order ID: ')
                        . $orderNumberForLog,
                    'log_data' => [
                        'order_number'   => $orderNumberForLog,
                        'transaction_id' => $paymentIntentId,
                        'status'         => $localPaymentStatus,
                        'amount'         => $totalOrderAmount,
                        'currency'       => $currencyCode,
                        'payment_method' => $validated['paymentMethod'] ?? 'card',
                        'message'        => $captureMethod === 'automatic'
                            ? 'Payment captured successfully'
                            : 'Payment authorized successfully; capture pending',
                    ],
                ]));

                if ($captureMethod === 'manual') {
                    \App\Models\SystemLog::create(array_merge($commonPayment, [
                        'severity' => 'notice',
                        'summary'  => 'Payment with Credit Card (via Stripe) is awaiting capture for Order ID: ' . $orderNumberForLog,
                        'log_data' => [
                            'order_number'   => $orderNumberForLog,
                            'transaction_id' => $paymentIntentId,
                            'status'         => 'requires_capture',
                            'amount'         => $totalOrderAmount,
                            'currency'       => $currencyCode,
                            'message'        => 'Additional payment step required',
                            'payment_method' => $validated['paymentMethod'] ?? 'card',
                        ],
                    ]));
                }
                } // end Stripe payment logs
            } catch (\Throwable $logEx) {
                \Log::warning('System log failed', ['error' => $logEx->getMessage()]);
            }
            // ===================== SYSTEM LOGS END =====================

            foreach ($orders as $order) {
                $order->load('items.product.images', 'billingInformation', 'customer');
            }

            try {
                // Customer copy follows the store's "order_email" template toggle; admin copy always sent.
                $sendCustomerOrderEmail = app(\App\Services\TransactionalEmailService::class)->isEnabled($storeId, 'order_email');

                $customerEmailSentOrderIds = [];
                foreach ($orders as $ord) {
                    $ord->load('items.product.images', 'items.product.brand', 'billingInformation', 'customer');
                    if ($sendCustomerOrderEmail) {
                        Mail::to($validated['email'])->send(new \App\Mail\OrderPlacedMail($ord, $customer, $storeId));
                        $customerEmailSentOrderIds[] = $ord->id;
                        \App\Services\StoreLogService::orderEmailSent($ord, $validated['email'], [
                            'user_id'       => $user?->id,
                            'customer_type' => $isGuest ? 'guest' : 'registered',
                        ]);
                    }
                    // Admin copy: the store's Administrator's Email (Settings > Miscellaneous),
                    // else MAIL_FROM_SB_ADMIN; skipped when neither.
                    $adminEmail = app(\App\Services\StoreMiscellaneousSettings::class)->adminNotificationEmail($storeId);
                    if ($adminEmail) {
                        Mail::to($adminEmail)->send(new \App\Mail\OrderPlacedMail($ord, $customer, $storeId));
                    }
                }
            } catch (\Exception $mailError) {
                Log::error('ORDER EMAIL FAILED', ['error' => $mailError->getMessage()]);
                // Log the failure only against the first order whose customer email was not sent.
                if (!empty($sendCustomerOrderEmail)) {
                    $failedOrder = collect($orders)->first(fn ($o) => !in_array($o->id, $customerEmailSentOrderIds ?? [], true));
                    if ($failedOrder) {
                        \App\Services\StoreLogService::orderEmailFailed($failedOrder, $validated['email'] ?? null, $mailError->getMessage(), [
                            'user_id'       => $user?->id,
                            'customer_type' => $isGuest ? 'guest' : 'registered',
                        ]);
                    }
                }
            }

            // "Forward Order Invoices" (Settings > Miscellaneous): the PDF invoice
            // of each order to the listed addresses. Never throws.
            foreach ($orders as $ord) {
                app(\App\Services\OrderInvoiceForwarder::class)->forward($ord, (int) $storeId);
            }

            // Settings > Order notifications > Email message: tell the store
            // a customer placed an order. Never fails the order.
            $orderNotifier = app(\App\Services\OrderStatusNotificationService::class);
            foreach ($orders as $ord) {
                $orderNotifier->sendNewOrderNotification($ord);
            }

            // Cart clear
            try {
                $cartUser = $request->user('sanctum') ?? auth('sanctum')->user();
                if (!$cartUser && $request->bearerToken()) {
                    $token = \Laravel\Sanctum\PersonalAccessToken::findToken($request->bearerToken());
                    $cartUser = $token?->tokenable;
                }
                if ($cartUser) {
                    if ($existingDraft) {
                        $draftQuoteToken = $currentQuoteToken;
                        if ($draftQuoteToken) {
                            Cart::query()
                                ->where('store_id', $storeId)
                                ->where('user_id', $cartUser->id)
                                ->where('quote_token', $draftQuoteToken)
                                ->where('isdraftcart', 1)
                                ->delete();
                            // The draft's saved shipping selection is spent too.
                            $this->cartContext->clearSavedShippingRate((int) $storeId, $cartUser, $draftQuoteToken);
                            $sessionId = $cartUser ? null : $request->header('X-Session-ID');
                            $this->cartContext->setNormalCart($storeId, $cartUser, $sessionId);
                        }
                    } else {
                        Cart::query()
                            ->where('store_id', $storeId)
                            ->where('user_id', $cartUser->id)
                            ->where(function ($q) {
                                $q->whereNull('quote_token')->orWhere('quote_token', '');
                            })
                            ->where(function ($q) {
                                $q->where('isdraftcart', 0)->orWhereNull('isdraftcart');
                            })
                            ->delete();
                        // The normal cart's saved shipping selection is spent too.
                        $this->cartContext->clearSavedShippingRate((int) $storeId, $cartUser, null);
                        $sessionId = $cartUser ? null : $request->header('X-Session-ID');
                        $this->cartContext->setNormalCart($storeId, $cartUser, $sessionId);
                    }
                } else {
                    // Guest: the cart, its shipping selection and the saved
                    // checkout form of the session saved on this order.
                    $orderSessionId = $orders[0]->session_id ?? null;
                    if (!$currentUser && is_string($orderSessionId) && $orderSessionId !== '') {
                        app(\App\Services\GuestCheckoutCleanupService::class)->clearGuestSession(
                            (int) $storeId,
                            $orderSessionId,
                            [$receivedSessionId],
                            // A Checkout Session order keeps items added after checkout began.
                            $this->checkoutSessionStage === 'complete' ? $this->checkoutSessionContext['pending']->created_at : null,
                            collect($orders)->pluck('id')->all()
                        );
                    }
                }
            } catch (\Throwable $cartEx) {
                Log::warning('CART CLEAR AFTER ORDER FAILED', [
                    'error' => $cartEx->getMessage(),
                    'store_id' => $storeId,
                    'order_ids' => collect($orders)->pluck('id'),
                ]);
            }

            // Checkout form clear
            try {
                $checkoutUser = $currentUser;
                $checkoutSessionId = $request->header('X-Session-ID');
                $checkoutQuery = CheckoutFormData::query()->where('store_id', $storeId);
                if ($checkoutUser) {
                    $checkoutQuery->where('user_id', $checkoutUser->id);
                } else {
                    // Guests: cleared with the guest cart above.
                    $checkoutQuery = null;
                }
                if ($checkoutQuery) {
                    $checkoutQuery->where(function ($query) use ($existingDraft, $currentQuoteToken) {
                        $query->where(function ($normalQuery) {
                            $normalQuery->whereNull('quote_token')->orWhere('quote_token', '');
                        });
                        if ($existingDraft && $currentQuoteToken) {
                            $query->orWhere('quote_token', $currentQuoteToken);
                        }
                    });
                    $deletedCount = $checkoutQuery->delete();
                    Log::info('Checkout form data cleared after order placement', [
                        'store_id' => $storeId,
                        'user_id' => $checkoutUser?->id,
                        'session_id' => $checkoutSessionId,
                        'deleted_count' => $deletedCount,
                        'order_ids' => collect($orders)->pluck('id')->all(),
                    ]);
                }
            } catch (\Throwable $checkoutEx) {
                Log::error('Failed to clear checkout form data after order placement', [
                    'store_id' => $storeId,
                    'user_id' => $currentUser?->id,
                    'error' => $checkoutEx->getMessage(),
                ]);
            }

            return response()->json($this->placeOrderBody([
                'status'            => true,
                'message'           => 'Order placed successfully.',
                // Same keys for every order; null for offline payments.
                'payment_intent_id' => $paymentIntentId,
                'payment_status'    => $intent?->status,
                'capture_method'    => $captureMethod,
                // Stripe's fraud data is for the merchant only: the keys are
                // kept for compatibility but never filled for the shopper.
                'risk_score'        => null,
                'risk_level'        => null,
                'order_number'      => $generatedOrderNumber,
            ], $orders));
        } catch (\Exception $e) {
            // Undo uncommitted checkout writes before logging, so the log
            // survives and never points at rolled-back orders.
            $ordersRolledBack = false;
            if (!empty($checkoutTransactionOpen)) {
                DB::connection('tenant')->rollBack();
                $checkoutTransactionOpen = false;
                $ordersRolledBack = true;
            }

            // Stripe may have authorized or charged before the failure; the
            // orders no longer exist, so release that money.
            // A paid Checkout Session is not released on a server error: the
            // webhook (or a retried place-order) still creates its order.
            if ($ordersRolledBack && isset($intent) && $intent instanceof \Stripe\PaymentIntent && isset($stripeOptions)
                && $this->checkoutSessionStage !== 'complete') {
                app(\App\Services\StripeConnectedPaymentService::class)
                    ->releaseUnrecordedIntent($intent, $stripeOptions, 'checkout_failed');
            }

            // Declined / failed card payment -> System log error (response unchanged).
            if ($e instanceof \Stripe\Exception\CardException) {
                \App\Services\StoreLogService::paymentFailed(
                    $ordersRolledBack ? null : ($orders[0] ?? null),
                    $storeId ?? null,
                    $e->getError()->message ?? $e->getMessage(),
                    array_merge(\App\Services\StoreLogService::stripeErrorData($e), [
                        'amount'         => $totalOrderAmount ?? null,
                        'currency'       => $currencyCode ?? null,
                        'payment_method' => $validated['paymentMethod'] ?? 'card',
                    ]),
                    [
                        'user_id'       => isset($user) ? $user?->id : null,
                        'customer_type' => !empty($isGuest) ? 'guest' : 'registered',
                        'email'         => $validated['email'] ?? null,
                    ]
                );
            }

            // Invalid request: 422 with the field errors (previously a
            // generic 500). Nothing was written: validation runs before the
            // checkout transaction.
            if ($e instanceof \Illuminate\Validation\ValidationException) {
                return response()->json([
                    'status'  => false,
                    'message' => $e->getMessage(),
                    'errors'  => $e->errors(),
                ], 422);
            }

            // The same Idempotency-Key is still being processed by another
            // request (Stripe answers 409 idempotency_key_in_use).
            if ($e instanceof \Stripe\Exception\IdempotencyException) {
                return response()->json([
                    'status'  => false,
                    'message' => 'This checkout is already being processed. Wait a moment and retry with the same Idempotency-Key.',
                    'reason'  => 'checkout_in_progress',
                ], 409);
            }

            // Declined card: 402 with Stripe's shopper-facing decline text,
            // which is safe to show (previously 500). Anything else is
            // reported and kept generic.
            if ($e instanceof \Stripe\Exception\CardException) {
                return response()->json(array_merge([
                    'status'  => false,
                    'message' => 'Order creation failed',
                    'reason'  => 'payment_declined',
                ], array_filter([
                    'error'        => $e->getError()->message ?? 'Your card was declined.',
                    'code'         => $e->getError()->code ?? null,
                    'declineCode'  => $e->getError()->decline_code ?? null,
                ], fn ($value) => $value !== null)), 402);
            }

            return response()->json(array_merge([
                'status'  => false,
                'message' => 'Order creation failed',
            ], $this->orderFailureDetails($e)), 500);
        } finally {
            // Any exit before the payment was verified (early return,
            // requires_action, Error) discards the uncommitted checkout.
            if (!empty($checkoutTransactionOpen)) {
                DB::connection('tenant')->rollBack();
            }
            // Keep the guest email lock through the transaction boundary so
            // another worker cannot miss this transaction's uncommitted row.
            $guestCustomerResolver?->releaseLocks();
        }
    }

    /**
     * A place-order success body with camelCase keys for the order and
     * payment fields (the callers' snake_case names are replaced, not
     * duplicated) and the orders. Every placed order of the checkout is in
     * data (one per destination for multi-address checkouts).
     */
    private function placeOrderBody(array $body, $orders): array
    {
        $orders = collect($orders);
        $camel = $body;
        unset($camel['order_number'], $camel['payment_intent_id'], $camel['payment_status'], $camel['capture_method']);

        return array_merge($camel, [
            'requiresAction'   => false,
            'orderNumber'      => $body['order_number'] ?? null,
            'orderNumbers'     => $orders->pluck('order_number')->filter()->values()->all(),
            'paymentIntentId'  => $body['payment_intent_id'] ?? null,
            'paymentStatus'    => $body['payment_status'] ?? null,
            'captureMethod'    => $body['capture_method'] ?? null,
            'data'             => \App\Http\Resources\StorefrontOrderResource::collection($orders),
        ]);
    }

    /**
     * Split a multi-address checkout into per-order amounts.
     *
     * $gross holds each destination's products + shipping. Coupon and manual
     * discounts are shared in proportion to it; rounding differences go to
     * the last destination, so the order totals add up exactly to $total
     * (the amount charged) and the shares to the discounts.
     *
     * @return array<int|string, array{total: float, coupon: float, manual: float}>
     */
    private function allocateDestinationTotals(array $gross, float $total, float $coupon, float $manual, int $decimals): array
    {
        if ($gross === []) {
            return [];
        }

        $keys = array_keys($gross);
        $lastKey = end($keys);
        $grossSum = array_sum($gross);
        $round = fn (float $value) => round($value, $decimals);

        // Discounts larger than the goods (total clamped to 0): every order
        // is free and absorbs its own gross as discount.
        if ($total <= 0) {
            $result = [];
            foreach ($gross as $key => $amount) {
                $couponShare = min((float) $amount, $round($coupon * ($grossSum > 0 ? $amount / $grossSum : 0)));
                $result[$key] = ['total' => 0.0, 'coupon' => $couponShare, 'manual' => $round(max(0, (float) $amount - $couponShare))];
            }

            return $result;
        }

        $result = [];
        $couponLeft = $round($coupon);
        $manualLeft = $round($manual);
        $totalLeft = $round($total);
        foreach ($gross as $key => $amount) {
            if ($key === $lastKey) {
                $result[$key] = ['total' => $round($totalLeft), 'coupon' => $round($couponLeft), 'manual' => $round($manualLeft)];
                break;
            }
            $weight = $grossSum > 0 ? (float) $amount / $grossSum : 1 / count($gross);
            $couponShare = $round($coupon * $weight);
            $manualShare = $round($manual * $weight);
            $orderTotal = $round(max(0, (float) $amount - $couponShare - $manualShare));
            $result[$key] = ['total' => $orderTotal, 'coupon' => $couponShare, 'manual' => $manualShare];
            $couponLeft -= $couponShare;
            $manualLeft -= $manualShare;
            $totalLeft -= $orderTotal;
        }

        return $result;
    }

    /**
     * The answer to a repeated offline checkout: the order the first request
     * placed, or 409 when the Idempotency-Key was used for another checkout.
     */
    private function offlineCheckoutReplay(int $storeId, ?object $claim, string $requestHash): \Illuminate\Http\JsonResponse
    {
        if ($claim === null) {
            // The first request failed and rolled back while this one waited.
            return response()->json([
                'status'  => false,
                'message' => 'This checkout is already being processed. Wait a moment and retry with the same Idempotency-Key.',
                'reason'  => 'checkout_in_progress',
            ], 409);
        }

        if ($claim->kind === \App\Services\OfflineCheckoutIdempotency::KIND_CLIENT && !hash_equals((string) $claim->request_hash, $requestHash)) {
            return response()->json([
                'status'  => false,
                'message' => 'This Idempotency-Key was already used for a different checkout. Use a new key for a new checkout.',
                'reason'  => 'idempotency_key_reused',
            ], 409);
        }

        $orderIds = json_decode((string) $claim->order_ids, true) ?: [];
        $orders = Order::with('items.product.images', 'billingInformation', 'customer')
            ->where('store_id', $storeId)
            ->whereIn('id', $orderIds)
            ->orderBy('id')
            ->get();
        if ($orders->isEmpty()) {
            return response()->json([
                'status'  => false,
                'message' => 'This checkout is already being processed. Wait a moment and retry with the same Idempotency-Key.',
                'reason'  => 'checkout_in_progress',
            ], 409);
        }

        return response()->json($this->placeOrderBody([
            'status'            => true,
            'message'           => 'Order already placed successfully.',
            'payment_intent_id' => null,
            'payment_status'    => null,
            'capture_method'    => null,
            'risk_score'        => null,
            'risk_level'        => null,
            'order_number'      => $orders->first()->order_number,
        ], $orders));
    }

    /** Checkout Session ID and what the shopper actually paid (Adaptive Pricing), for the payments row. */
    /** The order's billing email (billing_address.email), if any. */
    private function orderBillingEmail(?Order $order): ?string
    {
        $billing = $order?->billing_address;
        $email = is_array($billing) ? trim((string) ($billing['email'] ?? '')) : '';

        return $email !== '' ? $email : null;
    }

    /**
     * Description and receipt email of a placed order's Stripe payment (see
     * the call in store()). Never throws.
     */
    /**
     * @param array<string, string>|null $metadata order identifiers merged
     *        into the PaymentIntent's metadata (null: none, e.g. Checkout
     *        Session payments)
     */
    private function describeStripePayment(object $intent, string $paymentIntentId, ?string $description, ?string $receiptEmail, array $stripeOptions, ?array $metadata = null): void
    {
        $receiptEmail = is_string($receiptEmail) && trim($receiptEmail) !== '' && empty($intent->receipt_email)
            ? trim($receiptEmail)
            : null;
        $captured = ($intent->status ?? null) === 'succeeded';

        try {
            $update = array_filter([
                'description' => $description,
                'receipt_email' => $captured ? null : $receiptEmail,
                'metadata' => $metadata ?: null,
            ], fn ($value) => $value !== null);
            if ($update !== []) {
                \Stripe\PaymentIntent::update($paymentIntentId, $update, $stripeOptions);
            }
        } catch (\Throwable $exception) {
            Log::warning('Could not set the Stripe payment description.', [
                'payment_intent_id' => $paymentIntentId,
                'exception_type' => get_class($exception),
            ]);
        }

        $chargeId = $intent->latest_charge ?? null;
        $chargeId = is_object($chargeId) ? ($chargeId->id ?? null) : $chargeId;
        if ($captured && $receiptEmail !== null && is_string($chargeId) && $chargeId !== '') {
            try {
                \Stripe\Charge::update($chargeId, array_filter([
                    'receipt_email' => $receiptEmail,
                    'description' => $description,
                ], fn ($value) => $value !== null), $stripeOptions);
            } catch (\Throwable $exception) {
                Log::warning('Could not set the Stripe receipt email.', [
                    'payment_intent_id' => $paymentIntentId,
                    'exception_type' => get_class($exception),
                ]);
            }
        }
    }

    /**
     * Dashboard (admin) orders paid by card: once committed, each order's
     * own PaymentIntent (its payments row) gets the order's identifiers in
     * its metadata (Stripe merges metadata; store_id, currency and
     * customer_id set at creation stay). Best effort: a failure is logged
     * and never fails the placed order.
     *
     * @param iterable<Order> $orders
     */
    /** Timeline events of a new customer's welcome email held by a draft. */
    private const WELCOME_EMAIL_HELD = 'welcome_email_held';
    private const WELCOME_EMAIL_SENT = 'welcome_email_sent';

    /**
     * The welcome email of an account created from the dashboard: a link
     * to set a password (follows the store's "account_created" template
     * toggle). A mail failure is logged and never fails the order.
     */
    private function sendWelcomeLoginEmail(int $storeId, User $storeUser, string $email): bool
    {
        if (!app(\App\Services\TransactionalEmailService::class)->isEnabled($storeId, 'account_created')) {
            return false;
        }
        try {
            $frontendUrl = store_frontend_url($storeId);
            $resetToken = \Illuminate\Support\Facades\Password::broker()->createToken($storeUser);
            $resetLink = $frontendUrl . '/auth/reset-password?token=' . $resetToken . '&email=' . urlencode($email);

            Mail::to($email)->send(new \App\Mail\WelcomeLoginMail($storeUser->name, $email, $resetLink, $storeId));

            return true;
        } catch (\Exception $mailEx) {
            \Log::error('NEW CUSTOMER WELCOME LOGIN EMAIL FAILED', [
                'error' => $mailEx->getMessage(),
                'email' => $email,
            ]);

            return false;
        }
    }

    /**
     * A draft created together with a new customer held their welcome
     * email; placing it sends that email, once per customer (a new-customer
     * request with several destinations creates several drafts).
     */
    private function sendHeldWelcomeEmail(Order $order, Customer $customer, int $storeId): void
    {
        try {
            $held = OrderTimeline::where('order_id', $order->id)->where('store_id', $storeId)
                ->where('event_type', self::WELCOME_EMAIL_HELD)->exists();
            if (!$held) {
                return;
            }
            $customerOrderIds = Order::where('store_id', $storeId)->where('customer_id', $customer->id)->pluck('id');
            if (OrderTimeline::where('store_id', $storeId)->whereIn('order_id', $customerOrderIds)
                ->where('event_type', self::WELCOME_EMAIL_SENT)->exists()) {
                return;
            }
            $storeUser = User::on('tenant')->where('store_id', $storeId)->where('customer_id', $customer->id)->first();
            $email = $storeUser->email ?? $customer->email;
            if (!$storeUser || !$email) {
                return;
            }
            if ($this->sendWelcomeLoginEmail($storeId, $storeUser, $email)) {
                OrderTimeline::addEvent($order->id, $storeId, self::WELCOME_EMAIL_SENT, 'Welcome email sent', [], 'dot');
            }
        } catch (\Throwable $e) {
            Log::warning('Held welcome email could not be sent.', ['order_id' => $order->id, 'error' => $e->getMessage()]);
        }
    }

    private function tagDashboardIntents(iterable $orders, array $stripeOptions): void
    {
        foreach ($orders as $order) {
            $intentId = Payment::where('order_id', $order->id)->value('stripe_session_id');
            if (!is_string($intentId) || !str_starts_with($intentId, 'pi_') || empty($order->order_number)) {
                continue;
            }
            try {
                \Stripe\PaymentIntent::update($intentId, ['metadata' => array_filter([
                    'order_number' => (string) $order->order_number,
                    'customer_id' => $order->customer_id ? (string) $order->customer_id : null,
                ], fn ($value) => $value !== null)], $stripeOptions);
            } catch (\Throwable $exception) {
                Log::warning('Could not set the Stripe payment metadata of a dashboard order.', [
                    'payment_intent_id' => $intentId,
                    'exception_type' => get_class($exception),
                ]);
            }
        }
    }

    private function checkoutSessionPaymentFields(): array
    {
        $session = $this->checkoutSessionContext['session'] ?? null;
        $presentment = $session->presentment_details ?? null;

        return [
            'stripe_checkout_session_id' => $session->id ?? null,
            'presentment_currency' => isset($presentment->presentment_currency)
                ? strtoupper((string) $presentment->presentment_currency)
                : (isset($session->currency) ? strtoupper((string) $session->currency) : null),
            'presentment_amount' => isset($presentment->presentment_amount)
                ? (int) $presentment->presentment_amount
                : (isset($session->amount_total) ? (int) $session->amount_total : null),
        ];
    }

    /**
     * Archived (soft deleted) placed orders can still be opened and printed
     * on the dashboard; deleted drafts cannot.
     */
    private function includeArchived($query)
    {
        return $query->withTrashed()
            ->where(fn ($q) => $q->whereNull('orders.deleted_at')->orWhere('orders.is_draft', 0));
    }

    /**
     * Order for an endpoint shared by drafts and placed orders. The optional
     * ?isDraft=1|0 query parameter selects the lookup (draft: internal id;
     * placed: order number). Without it the identifier is a placed order
     * number. Throws ModelNotFoundException when nothing matches; returns a
     * 422 response for an invalid hint.
     *
     * @return Order|\Illuminate\Http\JsonResponse
     */
    private function findSharedOrder(Request $request, $query, $identifier)
    {
        try {
            $hint = Order::draftHint($request->query('isDraft'));
        } catch (\InvalidArgumentException $e) {
            return response()->json(['status' => false, 'message' => $e->getMessage()], 422);
        }

        try {
            return Order::findByPublicIdOrFail($query, $identifier, $hint);
        } catch (\App\Exceptions\AmbiguousOrderIdentifierException $e) {
            return response()->json(['status' => false, 'message' => $e->getMessage()], 409);
        }
    }

    /**
     * The paymentMethodCode when it names an offline method in the payment
     * catalog (config/payment_methods.php), otherwise null. Online methods,
     * wallets, unknown codes and a missing code are not offline.
     */
    private function offlineCheckoutMethodCode(mixed $paymentMethodCode): ?string
    {
        if (!is_string($paymentMethodCode)) {
            return null;
        }

        $code = strtolower(trim($paymentMethodCode));
        if ($code === '') {
            return null;
        }

        $catalog = app(\App\Services\PaymentSettingsService::class)->getCatalogMethod($code);

        return ($catalog['category'] ?? null) === 'offline' ? $code : null;
    }

    /**
     * Whether the store offers this offline method when charging in this
     * currency, under the storefront payment-list rules
     * (StorefrontPaymentMethodController::checkoutPaymentMethods): enabled,
     * configured and accepting the currency; for an additional transactional
     * currency, configured specifically for it. No Stripe check is involved.
     */
    private function offlineMethodAvailable(int $storeId, string $methodCode, \App\Models\Currency $chargeCurrency): bool
    {
        $paymentSettings = app(\App\Services\PaymentSettingsService::class);
        $currencyCode = strtoupper((string) $chargeCurrency->code);

        return $paymentSettings->getStorefrontMethods($storeId, $currencyCode)
            ->contains(fn (\App\Models\StorePaymentMethod $method) => $method->method_code === $methodCode
                && ($chargeCurrency->is_default
                    || $paymentSettings->getEffectiveSettings($method, $currencyCode)['isCurrencySpecific']));
    }

    /** paymentMethodCode of an order fully paid by gift certificates or promotions. */
    public const NOTHING_TO_PAY_METHOD = 'gift_certificate';

    /** Dashboard shipping option "Custom": a staff-entered name and cost. */
    public const DASHBOARD_SHIPPING_CUSTOM = 'custom';
    /** Dashboard shipping option "None": the order uses no shipping method. */
    public const DASHBOARD_SHIPPING_NONE = 'none';
    /** billing_information.shipping_data label of a "None" order. */
    public const DASHBOARD_SHIPPING_NONE_LABEL = 'No Shipping Method';

    /**
     * The dashboard shipping option that is not a configured shipping
     * method, from shippingMethod.method (or shippingMethod.type):
     *  - "custom": staff-entered shippingMethod.name and shippingMethod.cost
     *    (order currency, 0 or more, required), saved with the order and
     *    never looked up in the shipping methods;
     *  - "none": no shipping method and no shipping cost.
     * Null for anything else (a configured method keeps its existing flow).
     *
     * @return array{type: string, name: string, cost: float}|\Illuminate\Http\JsonResponse|null
     */
    private function dashboardShippingOption(mixed $shippingMethod)
    {
        if (!is_array($shippingMethod)) {
            return null;
        }
        $type = $shippingMethod['method'] ?? $shippingMethod['type'] ?? null;
        $type = is_string($type) ? strtolower(trim($type)) : '';

        if ($type === self::DASHBOARD_SHIPPING_NONE) {
            return ['type' => self::DASHBOARD_SHIPPING_NONE, 'name' => self::DASHBOARD_SHIPPING_NONE_LABEL, 'cost' => 0.0];
        }
        if ($type !== self::DASHBOARD_SHIPPING_CUSTOM) {
            return null;
        }

        $cost = $shippingMethod['cost'] ?? null;
        if (!is_numeric($cost) || (float) $cost < 0) {
            $message = 'A custom shipping cost of 0 or more is required.';

            return response()->json([
                'status'  => false,
                'message' => $message,
                'errors'  => ['shippingMethod.cost' => [$message]],
            ], 422);
        }

        // The staff-entered method name; "Custom" when none was entered.
        $name = 'Custom';
        foreach (['name', 'displayName', 'display_name', 'data', 'provider'] as $key) {
            $value = $shippingMethod[$key] ?? null;
            if (is_string($value) && trim($value) !== '' && strtolower(trim($value)) !== self::DASHBOARD_SHIPPING_CUSTOM) {
                $name = mb_substr(trim($value), 0, 255);
                break;
            }
        }

        return ['type' => self::DASHBOARD_SHIPPING_CUSTOM, 'name' => $name, 'cost' => (float) $cost];
    }

    /** billing_information.shipping_data of a custom or "None" dashboard shipping option. */
    private static function dashboardShippingOptionData(array $option, float $cost): array
    {
        return [
            'display_name' => $option['name'],
            'label'        => $option['name'],
            'data'         => $option['name'],
            'method_type'  => $option['type'],
            'total_charge' => $cost,
        ];
    }

    /** Dashboard "Manual payment": recorded by staff, no payment gateway. */
    public const DASHBOARD_MANUAL_PAYMENT = 'manual_payment';

    /** Whether a dashboard order's paymentMethod.method is Manual payment. */
    private static function isDashboardManualPayment(string $rawMethod): bool
    {
        return in_array(strtolower(trim($rawMethod)), [self::DASHBOARD_MANUAL_PAYMENT, 'manual payment'], true);
    }

    /**
     * The offline catalog method (bank_deposit, cash_on_delivery, ...) a
     * dashboard order names: by method code, catalog name or the store's
     * display name (the label the dashboard lists). Null otherwise.
     */
    private function dashboardOfflineMethodCode(int $storeId, string $rawMethod): ?string
    {
        $normalized = strtolower(trim($rawMethod));
        if ($normalized === '') {
            return null;
        }
        if ($code = $this->offlineCheckoutMethodCode($normalized)) {
            return $code;
        }

        $settings = app(\App\Services\PaymentSettingsService::class);
        foreach ($settings->getMethods($storeId) as $method) {
            $catalog = $settings->getCatalogMethod($method->method_code) ?? [];
            if (($catalog['category'] ?? null) !== 'offline') {
                continue;
            }
            foreach ([$method->display_name, $catalog['displayName'] ?? null] as $label) {
                if (is_string($label) && strtolower(trim($label)) === $normalized) {
                    return $method->method_code;
                }
            }
        }

        return null;
    }

    /**
     * Checks the payment method of a placed (non-draft) dashboard order
     * against the store's payment settings for the charge currency, with
     * the storefront's rules:
     *  - Stripe (card): refused when Stripe is switched off or not set up for
     *    the currency (StripePaymentSettingsResolver, as place-order); the
     *    Stripe account itself is resolved later by the card flow;
     *  - offline methods: enabled, configured and offered for the currency
     *    (offlineMethodAvailable, as place-order);
     *  - manual_payment: always available to staff (no gateway).
     * Other methods (wallets, PayPal, unknown names) cannot be taken from
     * the dashboard.
     *
     * @return array{kind: string, code: string}|\Illuminate\Http\JsonResponse
     *         kind: card | manual | offline
     */
    private function dashboardPaymentChoice(int $storeId, string $rawMethod, bool $isCard, ?\App\Models\Currency $currency, string $currencyCode)
    {
        $currencyCode = strtoupper(trim($currencyCode));

        if ($isCard) {
            $stripeSettings = app(\App\Services\StripePaymentSettingsResolver::class)->resolve($storeId, $currencyCode);
            if (($stripeSettings['reason'] ?? null) === 'stripe_not_enabled_or_configured') {
                return response()->json([
                    'status'  => false,
                    'message' => 'Stripe is not enabled for this currency.',
                ], 422);
            }

            return ['kind' => 'card', 'code' => 'stripe'];
        }

        if (self::isDashboardManualPayment($rawMethod)) {
            return ['kind' => 'manual', 'code' => self::DASHBOARD_MANUAL_PAYMENT];
        }

        $offlineCode = $this->dashboardOfflineMethodCode($storeId, $rawMethod);
        if ($offlineCode !== null) {
            // The charge currency as a store currency (selected currency,
            // else the code sent, else the store default).
            $chargeCurrency = $currency
                ?? \App\Models\Currency::where('store_id', $storeId)->where('code', $currencyCode)->first()
                ?? \App\Models\Currency::where('store_id', $storeId)->where('is_default', true)->first()
                ?? (new \App\Models\Currency())->forceFill(['code' => $currencyCode, 'is_default' => true]);

            if (!$this->offlineMethodAvailable($storeId, $offlineCode, $chargeCurrency)) {
                return response()->json([
                    'status'  => false,
                    'message' => 'The selected payment method is not available for this store or currency.',
                ], 422);
            }

            return ['kind' => 'offline', 'code' => $offlineCode];
        }

        return response()->json([
            'status'  => false,
            'message' => 'The selected payment method is not available for dashboard orders.',
        ], 422);
    }

    /**
     * The answer to a repeated dashboard order paid without a gateway: the
     * order(s) the first request placed, in the endpoint's existing response
     * shape (existing-customer: one OrderResource; new-customer: a
     * collection). Nothing is created and no email is sent again. 409 while
     * the first request is still running, or when the Idempotency-Key was
     * used for a different order.
     */
    private function dashboardOrderReplay(int $storeId, ?object $claim, string $requestHash, bool $collection): \Illuminate\Http\JsonResponse
    {
        $inProgress = response()->json([
            'status'  => false,
            'message' => 'This order is already being processed. Wait a moment and retry with the same Idempotency-Key.',
            'reason'  => 'order_in_progress',
        ], 409);

        if ($claim === null) {
            return $inProgress;
        }
        if ($claim->kind === \App\Services\OfflineCheckoutIdempotency::KIND_CLIENT && !hash_equals((string) $claim->request_hash, $requestHash)) {
            return response()->json([
                'status'  => false,
                'message' => 'This Idempotency-Key was already used for a different order. Use a new key for a new order.',
                'reason'  => 'idempotency_key_reused',
            ], 409);
        }

        $orderIds = json_decode((string) $claim->order_ids, true) ?: [];
        $orders = Order::with('items.product.images', 'billingInformation', 'customer')
            ->where('store_id', $storeId)
            ->whereIn('id', $orderIds)
            ->orderBy('id')
            ->get();
        if ($orders->isEmpty()) {
            return $inProgress;
        }

        return response()->json([
            'status'  => true,
            'message' => 'Order already placed successfully.',
            'data'    => $collection ? OrderResource::collection($orders) : new OrderResource($orders->first()),
        ]);
    }

    /**
     * The manual payment of a placed dashboard order: recorded as completed
     * (no gateway, no PaymentIntent), with the staff description when one
     * was given (null otherwise), a timeline event and a store log.
     */
    private function recordDashboardManualPayment(Order $order, int $storeId, float $amount, $discountAmount, ?string $description, string $currencySymbol, array $logContext): Payment
    {
        $description = $description !== null && trim($description) !== '' ? trim($description) : null;

        $payment = Payment::create([
            'order_id'          => $order->id,
            'stripe_session_id' => null,
            'payment_method'    => self::DASHBOARD_MANUAL_PAYMENT,
            'description'       => $description,
            'amount'            => $amount,
            'discountAmount'    => $discountAmount ?? 0,
            'payment_status'    => 'completed',
        ]);

        OrderTimeline::addEvent($order->id, $storeId, 'payment_received', 'Manual payment recorded', array_filter([
            'source'      => 'Manual payment',
            'amount'      => $currencySymbol . app(\App\Services\CurrencyPrecision::class)->number($order->total_amount, $order->store_id, $order->currency_code),
            'description' => $description,
        ], fn ($value) => $value !== null), 'payment');

        \App\Services\StoreLogService::payment(
            $order,
            'success',
            'Manual payment has been recorded for Order ID: ' . \App\Services\StoreLogService::orderNumber($order),
            [
                'status'         => 'completed',
                'amount'         => $amount,
                'currency'       => $order->currency_code,
                'payment_method' => self::DASHBOARD_MANUAL_PAYMENT,
                'channel'        => 'admin-panel',
                'message'        => $description ?? 'Manual payment recorded',
            ],
            // Not a card payment: the log module names the manual payment.
            array_merge($logContext, ['module' => 'Manual payment'])
        );

        return $payment;
    }


    /**
     * Cart lines for CouponDiscountCalculator: product id, quantity and unit
     * price in the order currency. Accepts the shapes used in this controller
     * (productId/convertedPrice, product_id/price).
     */
    /**
     * BigCommerce "Transacting currency": a currency with is_transactional =
     * false is display-only, so the order is charged in the store default
     * currency. Returns the currency to charge in, or an error response
     * when the store has no enabled default currency.
     */
    private function resolveChargeCurrency($storeId, \App\Models\Currency $selected)
    {
        // Price list prices in the charge currency are used without conversion.
        if ($selected->is_default || $selected->is_transactional) {
            \App\Services\Catalog\PriceContext::useCurrency($selected->code);

            return $selected;
        }

        $default = \App\Models\Currency::where('store_id', $storeId)
            ->where('is_default', true)
            ->where('enabled', true)
            ->first();

        if (!$default) {
            return response()->json([
                'status'  => false,
                'message' => 'Store default currency is not configured.',
            ], 422);
        }
        \App\Services\Catalog\PriceContext::useCurrency($default->code);

        return $default;
    }

    /** A product with options (or a required modifier) is ordered through the choices made on it. */
    private function optionsProblem(int $storeId, array $lines, array $exceptIds = []): ?\Illuminate\Http\JsonResponse
    {
        $ids = array_diff(array_map(fn ($line) => (int) ($line['product_id'] ?? $line['productId'] ?? 0), $lines), $exceptIds);
        $problem = \App\Services\Catalog\SellableItems::orderProblem($storeId, $ids);

        return $problem ? response()->json(['status' => false] + $problem, 422) : null;
    }

    /** A cart with gift certificates only: no products and no shipping. */
    private function isCertificateOnlyCart(Request $request): bool
    {
        return !$request->boolean('isMultiAddress') && empty($request->input('products'))
            && !empty($request->input('giftCertificateItemIds') ?? $request->input('gift_certificate_item_ids'));
    }

    /** Lets a certificate-only checkout leave products and shipping out. */
    private function allowCertificateOnlyCart(Request $request, bool $isDashboard = false): void
    {
        if (!$isDashboard && $this->isCertificateOnlyCart($request)) {
            foreach (['method_id', 'methodId', 'service_type', 'serviceType', 'destination'] as $key) {
                $request->request->remove($key);
                $request->json()->remove($key);
            }
            $request->merge(['products' => [], 'shippingCost' => 0]);
        }
    }

    /**
     * The checkout's shipments for promotions: none before an address and a
     * method are chosen; cost null for an address without a method.
     */
    private function promotionShipments(array $validated, float $shippingCost, mixed $rate): array
    {
        if (!empty($validated['isMultiAddress'])) {
            return array_values(array_map(fn ($dest) => \App\Services\Checkout\CheckoutAdjustments::shipment(
                (float) ($dest['shippingCost'] ?? 0),
                $this->separateHandlingFee($dest['shippingData'] ?? null),
                (is_array($dest['destination'] ?? null) ? $dest['destination'] : []) + ['country_code' => $dest['countryCode'] ?? $dest['country'] ?? null, 'state' => $dest['state'] ?? null, 'postal_code' => $dest['zip'] ?? null],
                $dest['methodId'] ?? $dest['method_id'] ?? null
            ), $validated['destinations'] ?? []));
        }
        $hasRate = is_array($rate) && $rate !== [];
        if (empty($validated['destination']) && !$hasRate && $shippingCost <= 0) {
            return [];
        }

        return [\App\Services\Checkout\CheckoutAdjustments::shipment(
            $hasRate || $shippingCost > 0 ? $shippingCost : null,
            $this->separateHandlingFee($hasRate ? $rate : null),
            is_array($validated['destination'] ?? null) ? $validated['destination'] : [],
            $validated['method_id'] ?? null
        )];
    }

    /**
     * Automatic promotions of a dashboard order (none for an order without a
     * store currency). Manual discounts are additional, as in BigCommerce.
     */
    private function dashboardPromotions(int $storeId, ?\App\Models\Currency $currency, float $exchangeRate, array $products, array $shipments, array $options): \App\Services\Promotions\PromotionResult
    {
        if (!$currency) {
            return new \App\Services\Promotions\PromotionResult();
        }
        $decimals = app(\App\Services\CurrencyConverter::class)->decimals($currency);

        return app(\App\Services\Checkout\CheckoutAdjustments::class)->promotions(
            $storeId, $currency, $exchangeRate, $decimals,
            $this->markCustomPrices($storeId, $this->couponItems($products), $exchangeRate, $decimals),
            $shipments, $options
        );
    }

    /**
     * Lines whose staff price differs from the catalog price: promotions skip
     * them unless the store allows it (promotion settings).
     */
    private function markCustomPrices(int $storeId, array $lines, float $exchangeRate, int $decimals): array
    {
        $catalogPrices = collect($this->couponLinesFor($storeId, $lines, $exchangeRate, $decimals))->pluck('price', 'product_id');

        return array_map(fn ($line) => $line + [
            'custom' => abs((float) $line['price'] - (float) ($catalogPrices[$line['product_id']] ?? $line['price'])) > 0.004,
        ], $lines);
    }

    /**
     * Coupon lines once the promotions are applied. With "calculate
     * cumulatively" (promotion settings) the coupon works on the discounted
     * prices, otherwise on the original ones.
     */
    private function couponItemsAfterPromotions(int $storeId, array $lines, \App\Services\Promotions\PromotionResult $promotions): array
    {
        $items = $this->couponItems($lines);
        if (array_sum($promotions->lineDiscounts) <= 0) {
            return $items;
        }
        $settings = \App\Models\PromotionSetting::query()->where('store_id', $storeId)->first();
        if (!$settings || !$settings->calculate_cumulatively || $settings->calculate_independently) {
            return $items;
        }
        foreach ($items as $index => $item) {
            if ($item['quantity'] > 0) {
                $items[$index]['price'] = max(0.0, $item['price'] - ($promotions->lineDiscounts[$index] ?? 0) / $item['quantity']);
            }
        }

        return $items;
    }

    private function couponItems(array $lines): array
    {
        return array_map(fn($line) => [
            'product_id' => (int) ($line['product_id'] ?? $line['productId'] ?? 0),
            'quantity'   => (int) ($line['quantity'] ?? 0),
            'price'      => (float) ($line['convertedPrice'] ?? $line['price'] ?? 0),
        ], $lines);
    }

    /**
     * Manual discount of the authenticated shopper's current draft order
     * (merchant-created quote), or 0. Never read from the request.
     */
    /**
     * Ties the draft's coupon to its quote, so the draft link shows it on the
     * storefront (my-coupon-usage reads the row by draft_token): the
     * customer's pending dashboard row for that coupon, else a new one. A
     * draft without a coupon gets none (another pending row is never taken).
     */
    private function linkDraftCouponUsage(int $storeId, ?string $couponCode, ?CouponCode $coupon, string $email, ?int $userId, string $quoteToken): void
    {
        if (empty($couponCode)) {
            return;
        }

        $usage = CouponUsage::query()
            ->where('store_id', $storeId)
            ->where('coupon_code', $couponCode)
            ->where('is_draft', 1)
            ->where('is_delete', 0)
            ->where('user_used', 0)
            ->whereNull('draft_token')
            ->when($email !== '', fn ($q) => $q->whereRaw('LOWER(email) = ?', [$email]))
            ->orderBy('id', 'desc')
            ->first();

        if ($usage) {
            $usage->update(['user_id' => $userId, 'draft_token' => $quoteToken]);
            return;
        }

        $coupon ??= CouponCode::where('store_id', $storeId)->where('couponCode', $couponCode)->first();
        if (!$coupon) {
            return;
        }

        CouponUsage::create([
            'store_id'        => $storeId,
            'user_id'         => $userId,
            'session_id'      => null,
            'coupon_id'       => $coupon->id,
            'coupon_code'     => $coupon->couponCode,
            'discount_amount' => $coupon->discountAmount,
            'user_used'       => 0,
            'email'           => $email !== '' ? $email : null,
            'is_draft'        => 1,
            'draft_token'     => $quoteToken,
        ]);
    }

    private function trustedDraftManualDiscount(int $storeId, $user): float
    {
        $draft = $this->trustedDraft($storeId, $user);

        return $draft ? (float) ($draft->manual_discount ?? 0) : 0.0;
    }

    /**
     * The authenticated shopper's current draft order (merchant-created
     * quote), or null. Never read from the request.
     */
    private function trustedDraft(int $storeId, $user): ?Order
    {
        if (!$user) {
            return null;
        }

        try {
            $sessionId = null;
            $quoteToken = $this->cartContext->getCurrentQuoteToken($storeId, $user, $sessionId);
            if (!$quoteToken) {
                return null;
            }

            $payload = $this->draftQuote->decode($quoteToken);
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

            return $draft;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** Messages for destinations whose ZIP code does not belong to their state. */
    private function addressWarnings(array $validated): array
    {
        $destinations = $validated['isMultiAddress']
            ? array_map(fn ($entry) => $entry['destination'] ?? [], $validated['destinations'] ?? [])
            : [$validated['destination'] ?? []];

        return array_values(array_filter(array_map(fn ($address) => \App\Support\UsZipState::warning(
            $address['country_code'] ?? null,
            $address['state'] ?? null,
            $address['postal_code'] ?? null
        ), $destinations)));
    }

    /**
     * ECOMAPI-08: take stock for one order line, on hand first and then on
     * backorder up to the product's backorder limit. The product row is
     * locked, so two concurrent checkouts cannot both take the last unit.
     * Untracked products keep the previous unconditional decrement.
     */
    private function reserveCheckoutStock(Order $order, OrderItem $item, Product $product): bool
    {
        return app(\App\Services\InventoryStock::class)->reserveLine($order, $item, $product);
    }

    /**
     * Snapshot of the server-quoted rate kept in billing_information.shipping_data,
     * so the order keeps the charge, handling fee and breakdown it was placed
     * with even if shipping settings change later. Same keys as the rate (and
     * as multi-destination orders, which store the whole rate); the label keys
     * display_name / label / data are what existing readers show.
     */
    private function shippingRateSnapshot(array $rate, array $labels = []): array
    {
        $name = $rate['display_name'] ?? $rate['service_type'] ?? null;

        return array_merge(
            ['display_name' => $name, 'label' => $name, 'data' => $name],
            array_filter($labels, fn ($value) => $value !== null && $value !== ''),
            array_intersect_key($rate, array_flip([
                'method_id', 'method_type', 'service_type', 'is_fedex', 'currency',
                'transit_days', 'delivery_date', 'total_charge', 'shipping_charge',
                'handling_fee', 'show_handling_fee_separately', 'breakdown',
            ])),
            ['quoted_at' => now()->toIso8601String()]
        );
    }

    /**
     * The handling fee the shopper sees as its own line: kept by shipping
     * coupons (BigCommerce: free shipping removes shipping, not handling).
     * A fee included in the shipping price is part of that price.
     */
    private function separateHandlingFee(mixed $rate, ?Order $order = null): float
    {
        if (is_array($rate)) {
            return !empty($rate['show_handling_fee_separately']) ? max(0.0, (float) ($rate['handling_fee'] ?? 0)) : 0.0;
        }
        $charges = $order ? \App\Support\OrderShippingCharges::for($order) : null;

        return !empty($charges['showHandlingFeeSeparately']) ? (float) $charges['handlingFee'] : 0.0;
    }

    private function destinationsHandlingFee(array $destinations): float
    {
        return array_sum(array_map(fn ($dest) => $this->separateHandlingFee($dest['shippingData'] ?? null), $destinations));
    }

   /** Resolve every multi-destination quote from active server-side rates. */
    /**
     * Merchandise discount (base currency) that shipping methods with
     * use_discounted_subtotal evaluate: the coupon's item discount (never its
     * shipping discount, which depends on the quote) plus the manual
     * discount. An invalid coupon adds nothing here; the order's own coupon
     * validation still rejects it afterwards.
     */
    /**
     * Coupon location / shipping-method context of one multi-address
     * destination: its server-resolved address (destination.country_code)
     * and method (methodId) after resolveMultiDestinationQuotes, else the
     * row's own country / state / zip.
     */
    private function couponDestinationContext(array $dest): array
    {
        $to = is_array($dest['destination'] ?? null) ? $dest['destination'] : [];

        return [
            'countryCode'      => \App\Services\CouponDiscountCalculator::countryCode($to['country_code'] ?? $to['countryCode'] ?? null)
                ?? \App\Services\CouponDiscountCalculator::countryCode($dest['countryCode'] ?? $dest['country'] ?? null),
            'state'            => ($to['state'] ?? null) ?: ($dest['state'] ?? null),
            'postalCode'       => ($to['postal_code'] ?? $to['postalCode'] ?? null) ?: ($dest['zip'] ?? null),
            'shippingMethodId' => $dest['methodId'] ?? $dest['method_id'] ?? null,
        ];
    }

    private function shippingMerchandiseDiscount($coupon, array $couponLines, array $context, float $exchangeRate, float $manualDiscountBase): float
    {
        $discount = max(0.0, $manualDiscountBase);
        if ($coupon instanceof \App\Models\CouponCode && $couponLines !== []) {
            $result = app(\App\Services\CouponDiscountCalculator::class)
                ->calculate($coupon, $couponLines, array_merge($context, ['shippingCost' => 0.0]));
            if ($result['valid']) {
                $discount += (float) $result['itemDiscount'] / ($exchangeRate > 0 ? $exchangeRate : 1.0);
            }
        }

        // Base (store default) currency amount.
        return round($discount, app(\App\Services\CurrencyPrecision::class)->defaultDecimals(current_store_id()));
    }

    /** Coupon lines (order-currency catalog unit prices) for this store's products. */
    private function couponLinesFor(int $storeId, array $products, float $exchangeRate, int $decimals, ?\Illuminate\Support\Collection $catalog = null): array
    {
        $quantities = \App\Services\ProductPricing::quantities($products);
        $lines = [];
        foreach ($products as $item) {
            $productId = (int) ($item['product_id'] ?? $item['productId'] ?? 0);
            $product = $catalog !== null
                ? $catalog->get($productId)
                : Product::where('store_id', $storeId)->find($productId);
            if ($product) {
                $lines[] = [
                    'product_id' => $product->id,
                    'quantity'   => (int) ($item['quantity'] ?? 0),
                    'price'      => round(\App\Services\Shipping\ShippingPackageBuilder::catalogPrice($product, $quantities[$productId] ?? 1) * $exchangeRate, $decimals),
                ];
            }
        }

        return $lines;
    }

   /**
    * $merchandiseDiscount (base currency) is split across the destinations
    * in proportion to their merchandise subtotals.
    */
   private function resolveMultiDestinationQuotes(int $storeId, string $currency, array $destinations, float $merchandiseDiscount = 0.0, bool $onlySelectedMethods = false): array
   {
       $resolved = [];
       $rates = [];
       $quoteService = app(\App\Services\CheckoutShippingQuoteService::class);

       $subtotals = [];
       if ($merchandiseDiscount > 0) {
           $builder = app(\App\Services\Shipping\ShippingPackageBuilder::class);
           foreach ($destinations as $index => $row) {
               try {
                   $subtotals[$index] = (float) $builder->build($storeId, $row['products'] ?? [])['order_total'];
               } catch (\RuntimeException) {
                   $subtotals[$index] = 0.0;
               }
           }
       }
       $allSubtotals = array_sum($subtotals);

       // One quote scope: store shipping settings are read once for all destinations.
       $quoteService->withinQuote(function () use ($destinations, $quoteService, $storeId, $currency, $allSubtotals, $merchandiseDiscount, $subtotals, $onlySelectedMethods, &$resolved, &$rates) {
           foreach ($destinations as $destinationIndex => $destinationRow) {
               $shippingData = $destinationRow['shippingData'] ?? [];
               if (!is_array($shippingData)) $shippingData = [];
               $to = $destinationRow['destination']
                   ?? data_get($shippingData, 'destination')
                   ?? [
                       'country_code' => $destinationRow['countryCode'] ?? (strlen((string) ($destinationRow['country'] ?? '')) === 2 ? $destinationRow['country'] : null),
                       'state' => $destinationRow['state'] ?? null,
                       'city' => $destinationRow['city'] ?? null,
                       'postal_code' => $destinationRow['zip'] ?? null,
                   ];
               if (!is_array($to)) $to = [];

               $methodId = $destinationRow['methodId']
                   ?? $destinationRow['method_id']
                   ?? data_get($shippingData, 'methodId')
                   ?? data_get($shippingData, 'method_id')
                   ?? (is_numeric($destinationRow['shippingMethod'] ?? null) ? $destinationRow['shippingMethod'] : null);
               $serviceType = $destinationRow['serviceType']
                   ?? $destinationRow['service_type']
                   ?? data_get($shippingData, 'serviceType')
                   ?? data_get($shippingData, 'service_type');

               try {
                   $rate = $quoteService->quote(
                       $storeId,
                       $currency,
                       $destinationRow['products'] ?? [],
                       $to,
                       $methodId,
                       is_string($serviceType) ? $serviceType : null,
                       $allSubtotals > 0 ? round($merchandiseDiscount * ($subtotals[$destinationIndex] ?? 0) / $allSubtotals, app(\App\Services\CurrencyPrecision::class)->defaultDecimals($storeId)) : 0.0,
                       $onlySelectedMethods
                   );
               } catch (\RuntimeException $e) {
                   if (\App\Support\SafeErrorMessage::isInternal($e)) {
                       throw $e;
                   }
                   throw new \RuntimeException('Destination ' . ($destinationIndex + 1) . ': ' . $e->getMessage());
               }

               $destinationRow['destination'] = $to;
               $destinationRow['methodId'] = (int) $rate['method_id'];
               $destinationRow['serviceType'] = $rate['service_type'] ?? null;
               $destinationRow['shippingMethod'] = $rate['display_name'] ?? $rate['service_type'] ?? 'Shipping';
               $destinationRow['shippingCost'] = (float) $rate['total_charge'];
               $destinationRow['shippingData'] = $rate;
               $resolved[] = $destinationRow;
               $rates[] = $rate;
           }
       });

       return [$resolved, $rates];
   }

   /**
    * POST /api/web/orders/order-calculate: the authoritative storefront total.
    * A client manualDiscount is ignored (ECOMAPI-05); only the signed-in
    * shopper's current draft (cart context) supplies one. "type" is accepted
    * and ignored: dashboard order creation has its own endpoint,
    * calculateDashboardOrder().
    */
   public function calculate(Request $request)
    {
        return $this->calculateOrder($request, false);
    }

    /**
     * POST /api/dashboard/orders/order-calculate: the total for dashboard order
     * creation. The same calculation as the storefront endpoint (calculateOrder),
     * plus the dashboard parts below.
     *
     * The Bearer token must be a valid dashboard (central) login of the store
     * owner or of a member with add_order (DashboardStaffAuthorizer), checked
     * on every request; anything else is 401/403. The manual discount then
     * comes from the server:
    *  - "orderId": an existing draft of this store (its saved discount; a
    *    manualDiscount or sessionToken in the request is ignored);
    *  - "manualDiscount" without "sessionToken": starts a session
    *    (pending_manual_discounts) with that discount; the server-generated
    *    sessionToken is returned once;
    *  - "sessionToken" without "manualDiscount": that session's saved
    *    discount (ordinary recalculation);
    *  - "sessionToken" with "manualDiscount": replaces the session's saved
    *    discount (explicit update), only once the session is verified.
    * No other field selects the mode. Only "sessionToken" is read
    * ("session_token" is not part of the API).
    * Products, quantities, shipping, coupon and currency always come from the
    * request, as for the storefront.
    * Staff-set unit prices: products.*.price (and
    * destinations.*.products.*.price), in the charge currency, from
    * "Customize > Manually set the price for this item". A line without a
    * price uses the catalog price.
    */
    public function calculateDashboardOrder(Request $request)
    {
        return $this->calculateOrder($request, true);
    }

    /**
     * The order-calculate calculation, shared so both endpoints price orders
     * the same way. $isDashboard: the dashboard endpoint (staff check, manual
     * discount session or draft orderId, staff-set prices); false: storefront.
     */
    private function calculateOrder(Request $request, bool $isDashboard)
    {
        $timer = new \App\Support\StageTimer();
        try {
            $this->allowCertificateOnlyCart($request, $isDashboard);
            $validated = $request->validate([
                'shippingCost'     => 'nullable|numeric',
                'discountAmount'   => 'nullable|numeric',
                'manualDiscount'   => 'nullable|numeric',
                'isMultiAddress'   => 'required|boolean',
                'selectedCurrency' => 'required|array',
                'selectedCurrency.id' => 'required|integer',
                // Accepted for compatibility, never used (store rate).
                'selectedCurrency.exchangeRate' => 'nullable|numeric',
                'coupon'           => 'nullable|array',
                'coupon.id'        => 'required_with:coupon|integer',
                'coupon.couponCode' => 'required_with:coupon|string',

                'method_id'        => 'nullable|integer',
                'methodId'         => 'nullable|integer|min:1',
                'service_type'     => 'nullable|string',
                'serviceType'      => 'nullable|string|max:255',
                'destination'      => 'required_with:method_id,methodId|array',
                'destination.country_code' => 'nullable|string|size:2',
                'destination.countryCode' => 'nullable|string|size:2',
                'destination.state'        => 'nullable|string|max:255',
                'destination.city'         => 'nullable|string|max:255',
                'destination.postal_code'  => 'nullable|string|max:50',
                'destination.postalCode'   => 'nullable|string|max:50',

                // Same destination fields as place-order, so both quote the
                // same shipping (they were dropped by validation before).
                'destinations'     => 'required_if:isMultiAddress,true|array|min:1',
                'destinations.*.country' => 'nullable|string|max:100',
                'destinations.*.state'   => 'nullable|string|max:100',
                'destinations.*.city'    => 'nullable|string|max:100',
                'destinations.*.zip'     => 'nullable|string|max:20',
                'destinations.*.destination.countryCode' => 'nullable|string|size:2',
                'destinations.*.destination.state' => 'nullable|string|max:255',
                'destinations.*.destination.city' => 'nullable|string|max:255',
                'destinations.*.destination.postal_code' => 'nullable|string|max:50',
                'destinations.*.destination.postalCode' => 'nullable|string|max:50',
                'destinations.*.shippingCost'   => 'nullable|numeric|min:0',
                'destinations.*.shippingMethod' => 'nullable',
                'destinations.*.shippingData' => 'nullable',
                'destinations.*.methodId' => 'nullable|integer|min:1',
                'destinations.*.method_id' => 'nullable|integer|min:1',
                'destinations.*.serviceType' => 'nullable|string|max:255',
                'destinations.*.service_type' => 'nullable|string|max:255',
                'destinations.*.destination' => 'nullable|array',
                'destinations.*.destination.country_code' => 'nullable|string|size:2',
                'destinations.*.products'       => 'required|array|min:1',
                'destinations.*.products.*.product_id' => 'required|integer|exists:products,id',
                'destinations.*.products.*.quantity'   => 'required|integer|min:1',
                'products'         => $this->isCertificateOnlyCart($request) ? 'present|array' : 'required_if:isMultiAddress,false|array|min:1',
                'products.*.product_id' => 'required|integer|exists:products,id',
                'products.*.quantity'   => 'required|integer|min:1',

                // Optional orderId: a draft's ID or a placed order's number,
                // which may have leading zeros ("0004").
                'orderId'          => ['nullable', 'regex:/\A\d{1,20}\z/'],

                // "type": accepted for compatibility, ignored (the endpoint decides).
                'type'             => 'nullable|string|max:20',
                'sessionToken'     => 'nullable|string|max:128',
            ]);

            $validated['method_id'] = $validated['method_id'] ?? $validated['methodId'] ?? null;
            $validated['service_type'] = $validated['service_type'] ?? $validated['serviceType'] ?? null;
            if (isset($validated['destination']) && is_array($validated['destination'])) {
                $validated['destination'] = \App\Support\CheckoutDestination::normalize($validated['destination']);
            }
            foreach ($validated['destinations'] ?? [] as $destinationIndex => $destinationEntry) {
                if (isset($destinationEntry['destination']) && is_array($destinationEntry['destination'])) {
                    $validated['destinations'][$destinationIndex]['destination'] = \App\Support\CheckoutDestination::normalize($destinationEntry['destination']);
                }
            }

            $storeId = current_store_id();
            if (!$storeId) {
                return response()->json(['status' => false, 'message' => 'Store not selected'], 400);
            }

            // Dashboard endpoint: authenticated and authorized on every call.
            // The storefront endpoint never enters this mode, whatever "type" says.
            $staffUser = null;
            $sessionMode = null;
            $sessionToken = '';
            if ($isDashboard) {
                $staff = app(\App\Services\Auth\DashboardStaffAuthorizer::class)->authorize($request, 'add_order');
                if ($staff['status'] === \App\Services\Auth\DashboardStaffAuthorizer::NOT_STAFF) {
                    return response()->json(['status' => false, 'message' => 'Dashboard authentication is required.'], 401);
                }
                if ($staff['status'] !== \App\Services\Auth\DashboardStaffAuthorizer::AUTHORIZED) {
                    return response()->json(['status' => false, 'message' => 'You do not have permission to create orders in this store.'], 403);
                }
                $staffUser = $staff['user'];
                $sessionToken = trim((string) ($validated['sessionToken'] ?? ''));
                $hasOrderId = trim((string) ($validated['orderId'] ?? '')) !== '';
                $hasManualDiscount = isset($validated['manualDiscount']);

                // The mode follows from the fields sent (an existing draft's
                // orderId takes precedence and needs no session):
                //   manualDiscount only           -> start a session
                //   sessionToken only             -> recalculate with it
                //   sessionToken + manualDiscount -> update its discount
                if ($hasOrderId) {
                    $sessionMode = 'calculate';
                } elseif ($sessionToken === '') {
                    if (!$hasManualDiscount) {
                        return response()->json([
                            'status' => false,
                            'message' => 'sessionToken, manualDiscount or orderId is required.',
                            'errors' => ['sessionToken' => ['sessionToken, manualDiscount or orderId is required.']],
                        ], 422);
                    }
                    $sessionMode = 'start_session';
                } else {
                    $sessionMode = $hasManualDiscount ? 'update_discount' : 'calculate';
                }
                if (!$hasOrderId && $hasManualDiscount && (float) $validated['manualDiscount'] < 0) {
                    return response()->json([
                        'status' => false,
                        'message' => 'The manualDiscount must be 0 or more.',
                        'errors' => ['manualDiscount' => ['The manualDiscount must be 0 or more.']],
                    ], 422);
                }
            }

            // Staff-set unit prices (dashboard "Customize" > "Manually set the
            // price for this item"), in the charge currency, as the dashboard
            // order endpoints store them. Only on the dashboard endpoint, after
            // the staff check above; the storefront endpoint never reads them.
            if ($isDashboard && $staffUser) {
                $customPrices = $request->validate([
                    'products.*.price'                => 'nullable|numeric|min:0',
                    'destinations.*.products.*.price' => 'nullable|numeric|min:0',
                ]);
                foreach ($customPrices['products'] ?? [] as $lineIndex => $priceLine) {
                    if (isset($priceLine['price'], $validated['products'][$lineIndex])) {
                        $validated['products'][$lineIndex]['price'] = (float) $priceLine['price'];
                    }
                }
                foreach ($customPrices['destinations'] ?? [] as $destinationIndex => $priceDestination) {
                    foreach ($priceDestination['products'] ?? [] as $lineIndex => $priceLine) {
                        if (isset($priceLine['price'], $validated['destinations'][$destinationIndex]['products'][$lineIndex])) {
                            $validated['destinations'][$destinationIndex]['products'][$lineIndex]['price'] = (float) $priceLine['price'];
                        }
                    }
                }
            }

            // Dashboard "Custom" (staff name and cost) or "None" shipping
            // (single address), as the dashboard order endpoints charge it: no
            // configured method is quoted. Never on the storefront endpoint.
            $dashboardShippingOption = null;
            if ($isDashboard && $staffUser && !$validated['isMultiAddress']) {
                $dashboardShippingOption = $this->dashboardShippingOption($request->input('shippingMethod'));
                if ($dashboardShippingOption instanceof \Illuminate\Http\JsonResponse) {
                    return $dashboardShippingOption;
                }
                if ($dashboardShippingOption) {
                    $validated['method_id'] = null;
                    $validated['service_type'] = null;
                    $validated['shippingCost'] = 0;
                }
            }

            $timer->mark('validate');

            // Every requested product of this store, loaded once and reused
            // for prices, coupon lines and items (was one query per line).
            $requestedLines = $validated['isMultiAddress']
                ? collect($validated['destinations'] ?? [])->flatMap(fn ($d) => $d['products'] ?? [])->all()
                : ($validated['products'] ?? []);
            $catalog = Product::where('store_id', $storeId)
                ->whereIn('id', array_values(array_unique(array_map(fn ($line) => (int) $line['product_id'], $requestedLines))))
                ->get()
                ->keyBy('id');
            // A quote's own lines are kept as the merchant made them.
            $draftLineIds = $isDashboard ? [] : array_keys(app(\App\Services\CheckoutPricing::class)->draftItemPrices($this->trustedDraft((int) $storeId, auth('sanctum')->user())));
            if ($problem = $this->optionsProblem((int) $storeId, $requestedLines, $draftLineIds)) {
                return $problem;
            }
            if ($isDashboard) {
                // Price lists follow the customer the order is for.
                \App\Services\Catalog\PriceContext::forCustomer($request->filled('customerId')
                    ? Customer::where('store_id', $storeId)->find((int) $request->input('customerId'))
                    : new Customer(['customer_group' => is_string($request->input('customerGroup')) ? $request->input('customerGroup') : null]));
            }

            // ===== CURRENCY FETCH =====
            $currencyId = $request->input('selectedCurrency.id');
            $currency = \App\Models\Currency::where('store_id', $storeId)
                ->where('id', $currencyId)
                ->where('enabled', true)
                ->first();

            if (!$currency) {
                return response()->json(['status' => false, 'message' => 'Currency not found'], 404);
            }

            // Display-only currency → totals are calculated (and later charged)
            // in the store default currency. `currency` in the response is the
            // charge currency; `displayCurrency` is what the shopper selected.
            $displayCurrency = $currency;
            $chargeCurrency = $this->resolveChargeCurrency($storeId, $currency);
            if ($chargeCurrency instanceof \Illuminate\Http\JsonResponse) {
                return $chargeCurrency;
            }
            $currency = $chargeCurrency;

            // Authoritative rate from the store's currency settings (never
            // selectedCurrency.exchangeRate from the request); the default
            // currency is always 1, and a missing rate is an error, not 0.
            $pricing = app(\App\Services\CheckoutPricing::class);
            try {
                $exchangeRate = $pricing->exchangeRate($currency);
            } catch (\InvalidArgumentException $e) {
                return response()->json(['status' => false, 'message' => 'The selected currency has no valid exchange rate.'], 422);
            }
            $decimalPlaces = app(\App\Services\CurrencyConverter::class)->decimals($currency);

            $currencyData = [
                'id'           => $currency->id,
                'code'         => $currency->code,
                'name'         => $currency->name,
                'symbol'       => $currency->symbol,
                'exchangeRate' => number_format($exchangeRate, 6, '.', ''),
            ];
            $displayCurrencyData = [
                'id'           => $displayCurrency->id,
                'code'         => $displayCurrency->code,
                'name'         => $displayCurrency->name,
                'symbol'       => $displayCurrency->symbol,
                'exchangeRate' => number_format((float) $displayCurrency->exchange_rate, 6, '.', ''),
            ];
            $isDisplayOnlyCurrency = $displayCurrency->id !== $currency->id;

            // Promotions and gift certificates (new optional keys promotionCodes,
            // giftCertificateCodes, giftCertificateItemIds; see CheckoutAdjustments).
            $adjustments = app(\App\Services\Checkout\CheckoutAdjustments::class);
            $adjustmentInput = $adjustments->input($request);
            $giftPurchases = collect();
            if (!$isDashboard) {
                $giftPurchases = $adjustments->purchases($request, (int) $storeId, auth('sanctum')->id(), $adjustmentInput['giftCertificateItemIds'], (string) $currency->code);
                if (is_string($giftPurchases)) {
                    return response()->json(['status' => false, 'message' => $giftPurchases], 422);
                }
            }

            // ===== COUPON FETCH =====
            $discount = 0;
            $couponData = null;

            if (!empty($validated['coupon'])) {
                $couponId = $validated['coupon']['id'];
                $couponCode = $validated['coupon']['couponCode'];

                $coupon = \App\Models\CouponCode::where('store_id', $storeId)
                    ->where('id', $couponId)
                    ->where('couponCode', $couponCode)
                    ->where('enabled', true)
                    ->first();

                if (!$coupon) {
                    return response()->json(['status' => false, 'message' => 'Invalid coupon'], 404);
                }

                $discount = (float) $coupon->discountAmount;
                $couponData = [
                    'id'             => $coupon->id,
                    'couponCode'     => $coupon->couponCode,
                    'discountAmount' => $discount,
                    'discountType'   => $coupon->discountType,
                ];
            }

            // Coupon discount is calculated by CouponDiscountCalculator once the
            // items and shipping are known (see $couponResult below).
            $coupon = $coupon ?? null;
            $isMulti        = $validated['isMultiAddress'];

            // ECOMAPI-05: a client manualDiscount is never trusted. The discount
            // comes from a record saved on the server (see the docblock).
            $staffDraft = null;
            $storefrontDraft = null;
            $discountSession = null;
            $capManualDiscount = false;
            $requestedOrderId = trim((string) ($validated['orderId'] ?? ''));
            if ($staffUser && $requestedOrderId !== '') {
                // An existing draft of this store (stores.legacy_store_id),
                // on the tenant connection of the resolved X-Store-Hash.
                $staffDraft = Order::query()
                    ->where('store_id', $storeId)
                    ->where('is_draft', 1)
                    ->where('id', (int) $requestedOrderId)
                    ->first();
                if (!$staffDraft) {
                    return response()->json(['status' => false, 'message' => 'Draft order not found.'], 404);
                }
                if ($staffDraft->customer_id && !$request->filled('customerId')) {
                    \App\Services\Catalog\PriceContext::forCustomer(Customer::where('store_id', $storeId)->find($staffDraft->customer_id));
                }
                // The draft's customer is the coupon user, as when that
                // customer places the draft (never the staff account).
                $couponUser = $staffDraft->user_id
                    ? \App\Models\User::query()->where('store_id', $storeId)->find($staffDraft->user_id)
                    : null;
                $draftManualDiscount = $pricing->draftManualDiscount($staffDraft, $currency);
            } elseif ($staffUser) {
                // Before the draft exists: a manual discount session.
                $couponUser = null;
                $capManualDiscount = true;
                if ($sessionMode !== 'start_session') {
                    $discountSession = \App\Models\PendingManualDiscount::findForStaff($sessionToken, (int) $storeId, (int) $staffUser->id);
                    if (!$discountSession) {
                        return response()->json(['status' => false, 'message' => 'Manual discount session not found.'], 404);
                    }
                    if ($discountSession->isExpired()) {
                        return response()->json(['status' => false, 'message' => 'The manual discount session has expired. Start a new one.'], 410);
                    }
                }
                if (in_array($sessionMode, ['start_session', 'update_discount'], true)) {
                    // The amount sent now, in this request's charge currency.
                    $draftManualDiscount = $pricing->savedManualDiscount(
                        (float) $validated['manualDiscount'],
                        (string) $currency->code,
                        (float) app(\App\Services\CurrencyConverter::class)->rate($currency),
                        (int) $storeId,
                        $currency
                    );
                    $sessionDiscount = [
                        'discount_amount' => $draftManualDiscount['charge'],
                        'currency_code'   => strtoupper((string) $currency->code),
                        'exchange_rate'   => (float) app(\App\Services\CurrencyConverter::class)->rate($currency),
                    ];
                } else {
                    // Ordinary recalculation: the saved discount only.
                    $draftManualDiscount = $pricing->savedManualDiscount(
                        (float) $discountSession->discount_amount,
                        $discountSession->currency_code,
                        (float) $discountSession->exchange_rate,
                        (int) $storeId,
                        $currency
                    );
                }
            } else {
                $couponUser = auth('sanctum')->user();
                $storefrontDraft = $this->trustedDraft((int) $storeId, $couponUser);
                $draftManualDiscount = $pricing->draftManualDiscount($storefrontDraft, $currency);
            }

            // Unit price of a line: the staff price sent to the dashboard
            // endpoint; on the storefront, the staff-set price saved on the
            // shopper's own draft (server-side, as its manual discount);
            // otherwise the catalog price. A storefront request price is never read.
            $storefrontDraftPrices = $pricing->draftItemPrices($storefrontDraft);
            // Units per product over all addresses: they decide the bulk pricing tier.
            $pricingQuantities = \App\Services\ProductPricing::quantities($requestedLines);
            $pricedLine = function (array $item, Product $product) use ($pricing, $currency, $storefrontDraft, $storefrontDraftPrices, $pricingQuantities): array {
                if (isset($item['price'])) {
                    return $pricing->customLine((float) $item['price'], (int) $item['quantity'], $currency);
                }
                if ($storefrontDraft && array_key_exists((int) $product->id, $storefrontDraftPrices)) {
                    return $pricing->draftLine($storefrontDraftPrices[(int) $product->id], $storefrontDraft, (int) $item['quantity'], $currency);
                }

                return $pricing->line($product, (int) $item['quantity'], $currency, $pricingQuantities[(int) $product->id] ?? null);
            };

            // Saved in its own currency: converted to the charge currency (and
            // to base for shipping conditions) as place-order does.
            $manualDiscount     = $draftManualDiscount['charge'];
            $manualDiscountBase = $draftManualDiscount['base'];

            // A shopper's draft keeps the merchant's shipping, as its prices,
            // until the quote's lines or shipping method change (then quoted).
            $draftShipping = (!$isMulti && $storefrontDraft)
                ? $pricing->draftShipping($storefrontDraft, $validated['products'] ?? [], $validated['method_id'] ?? null, $currency)
                : null;
            $timer->mark('currencyCouponDiscount');

            // Automatic promotions come before the coupon and the manual
            // discount. A draft keeps the promotions it was quoted with.
            $promotionDraft = $staffDraft ?? $storefrontDraft;
            $promotions = $promotionDraft ? $adjustments->draftPromotions($promotionDraft, $currency, $requestedLines) : null;
            $evaluatePromotions = function (array $lines, array $shipments) use ($promotions, $adjustments, $storeId, $currency, $exchangeRate, $decimalPlaces, $adjustmentInput, $coupon, $couponUser, $isDashboard) {
                return $promotions ?? $adjustments->promotions((int) $storeId, $currency, (float) $exchangeRate, (int) $decimalPlaces,
                    $isDashboard ? $this->markCustomPrices((int) $storeId, $lines, (float) $exchangeRate, (int) $decimalPlaces) : $lines,
                    $shipments,
                    ['codes' => $adjustmentInput['promotionCodes'], 'hasCoupon' => (bool) $coupon, 'userId' => $couponUser?->id, 'email' => $couponUser?->email]
                );
            };

            $calculatedTotal = 0;
            $items = [];
            $matchedRate = null;
            $shippingCost = $validated['shippingCost'] ?? 0;

            if ($isMulti) {
                // What the promotions take off the merchandise, for shipping
                // methods priced on the discounted subtotal.
                $multiPromotionBase = $evaluatePromotions(
                    $this->couponLinesFor((int) $storeId, $requestedLines, (float) $exchangeRate, (int) $decimalPlaces, $catalog), []
                )->itemDiscount / $exchangeRate;
                try {
                    [$validated['destinations'], $multiRates] = $this->resolveMultiDestinationQuotes(
                        (int) $storeId,
                        (string) $currency->code,
                        $validated['destinations'],
                        $this->shippingMerchandiseDiscount(
                            $coupon ?? null,
                            $this->couponLinesFor((int) $storeId, collect($validated['destinations'])->flatMap(fn ($d) => $d['products'] ?? [])->all(), (float) $exchangeRate, (int) $decimalPlaces, $catalog),
                            ['exchangeRate' => $exchangeRate, 'currencyCode' => $currency->code, 'decimals' => $decimalPlaces, 'manualDiscount' => (float) $manualDiscount, 'userId' => $couponUser?->id, 'email' => $couponUser?->email],
                            (float) $exchangeRate,
                            (float) $manualDiscountBase + $multiPromotionBase
                        ),
                        true
                    );
                    $shippingCost = array_sum(array_map(fn ($d) => (float) $d['shippingCost'], $validated['destinations']));
                    $matchedRate = $multiRates;
                } catch (\RuntimeException $e) {
                    return response()->json(['status' => false, 'message' => \App\Support\SafeErrorMessage::for($e)], 422);
                }
            } elseif ($draftShipping) {
                // The draft's shipping (charge currency), not a new quote.
                $shippingCost = $draftShipping['cost'];
                $matchedRate = $draftShipping['snapshot'];
            } elseif (!empty($validated['method_id']) && !empty($validated['destination'])) {
                // Pre-selection previews may have zero shipping. Non-zero
                // amounts and final order placement always need a verified
                // rate, so the client never supplies an authoritative fee.
                $shippingCost = 0;
            } elseif (!empty($validated['method_id'])) {
                // A method needs an address to be quoted.
                return response()->json([
                    'status' => false,
                    'message' => 'Both a shipping method and destination are required to quote shipping.',
                ], 422);
            } elseif ((float) ($validated['shippingCost'] ?? 0) !== 0.0) {
                // A destination without a method (address entered, no
                // shipping method chosen yet) is calculated below with
                // shipping 0, like no shipping at all. A non-zero shipping
                // cost still needs a server-quoted method. place-order keeps
                // requiring both, so an order is never placed without one.
                return response()->json([
                    'status' => false,
                    'message' => 'A server-quoted shipping method and destination are required for non-zero shipping.',
                ], 422);
            } else {
                $shippingCost = 0;
            }
            if ($dashboardShippingOption) {
                // Custom: the staff-entered cost, in the charge currency; None: 0.
                $shippingCost = round($dashboardShippingOption['cost'], $decimalPlaces);
            }

            // ===== SINGLE ADDRESS =====
            if (!$isMulti) {
                // Product subtotal from this store's catalog prices only; it
                // never depends on a shipping match.
                foreach ($validated['products'] as $item) {
                    $product = $catalog->get((int) $item['product_id']);
                    if (!$product) {
                        return response()->json(['status' => false, 'message' => 'Product not found.', 'productId' => (int) $item['product_id']], 422);
                    }
                    $line = $pricedLine($item, $product);
                    $calculatedTotal += $line['lineTotal'];

                    $items[] = [
                        'productId'      => $product->id,
                        'name'           => $product->name,
                        'sku'            => $product->sku,
                        'basePrice'      => $product->price,
                        'convertedPrice' => $line['convertedPrice'],
                        'quantity'       => $item['quantity'],
                        'lineTotal'      => $line['lineTotal'],
                    ];
                }

                // ===== METHOD_ID MATCHING =====
                if (!$draftShipping && !empty($validated['method_id']) && !empty($validated['destination'])) {

                    // Server-side package (store products, product shipping rules,
                    // merchandise discount for use_discounted_subtotal methods).
                    try {
                        // Dashboard lines: an optional staff `price` moves the
                        // price-based shipping conditions, as in get-shipping-rates
                        // and order creation (storefront lines never have one).
                        $packageInfo = app(\App\Services\Shipping\ShippingPackageBuilder::class)->build(
                            (int) $storeId,
                            \App\Services\Shipping\ShippingPackageBuilder::dashboardLines($validated['products'], (float) $exchangeRate),
                            $this->shippingMerchandiseDiscount($coupon ?? null, $this->couponItems($items), ['exchangeRate' => $exchangeRate, 'currencyCode' => $currency->code, 'decimals' => $decimalPlaces, 'manualDiscount' => $manualDiscount, 'userId' => $couponUser?->id, 'email' => $couponUser?->email, 'countryCode' => $validated['destination']['country_code'] ?? null, 'state' => $validated['destination']['state'] ?? null, 'postalCode' => $validated['destination']['postal_code'] ?? null, 'shippingMethodId' => $validated['method_id'] ?? null], (float) $exchangeRate, (float) $manualDiscountBase + $evaluatePromotions($this->couponItems($items), [\App\Services\Checkout\CheckoutAdjustments::shipment(null, 0.0, $validated['destination'], $validated['method_id'])])->itemDiscount / $exchangeRate)
                        );
                    } catch (\RuntimeException $e) {
                        return response()->json(['status' => false, 'message' => \App\Support\SafeErrorMessage::for($e)], 422);
                    }

                    $shippingRateService = app(\App\Services\FedEx\ShippingRateService::class);

                    $timer->mark('productsPackage');
                    $ratesResponse = $shippingRateService->getCheckoutShippingRates(
                        $validated['destination'],
                        $packageInfo,
                        $storeId,
                        null,
                        $currency->code,
                        (int) $validated['method_id'],
                        !empty($validated['service_type']) ? (string) $validated['service_type'] : null
                    );
                    $timer->mark('shippingRates');

                    $rates = $ratesResponse['rates'] ?? [];

                    foreach ($rates as $rate) {
                        if ((int) $rate['method_id'] === (int) $validated['method_id']) {
                            if (!empty($validated['service_type'])) {
                                if (($rate['service_type'] ?? '') === $validated['service_type']) {
                                    $matchedRate = $rate;
                                    break;
                                }
                            } else {
                                $matchedRate = $rate;
                                break;
                            }
                        }
                    }

                    if (!$matchedRate) {
                        return response()->json([
                            'status' => false,
                            'message' => ($ratesResponse['code'] ?? null) === 'SHIPPING_CURRENCY_CONVERSION_FAILED'
                                ? 'Shipping rates could not be converted to the selected currency.'
                                : 'The selected shipping method is not available for this destination.',
                        ], 422);
                    }

                    if ($matchedRate) {
                        $shippingCost = (float) $matchedRate['total_charge'];
                    }
                }

                // ShippingCost already in selected currency → directly add
                $calculatedTotal += $shippingCost;

                $promotions = $evaluatePromotions($this->couponItems($items), $this->promotionShipments($validated, $shippingCost, $matchedRate));

                $convertedCouponDiscount = 0;
                if ($coupon) {
                    $couponResult = app(\App\Services\CouponDiscountCalculator::class)->calculate($coupon, $this->couponItemsAfterPromotions((int) $storeId, $items, $promotions), [
                        'shippingCost'     => max(0.0, $shippingCost - $promotions->shippingDiscount),
                        'handlingFee'      => $this->separateHandlingFee($matchedRate ?? null),
                        'exchangeRate'     => $exchangeRate,
                        'currencyCode'     => $currency->code,
                        'decimals'         => $decimalPlaces,
                        'manualDiscount'   => $manualDiscount + $promotions->discount(),
                        'userId'           => $couponUser?->id,
                        'email'            => $couponUser?->email,
                        'countryCode'      => $validated['destination']['country_code'] ?? null,
                        'state'            => $validated['destination']['state'] ?? null,
                        'postalCode'       => $validated['destination']['postal_code'] ?? null,
                        'shippingMethodId' => $validated['method_id'] ?? null,
                    ]);
                    if (!$couponResult['valid']) {
                        return response()->json(['status' => false, 'message' => $couponResult['message']], 422);
                    }
                    $convertedCouponDiscount = $couponResult['discount'];
                }
                if ($capManualDiscount) {
                    $manualDiscount = $this->capDashboardManualDiscount($manualDiscount, $items, $coupon ? $couponResult : null, (int) $decimalPlaces, $promotions->itemDiscount);
                }
                $calculatedTotal -= $promotions->discount();
                $calculatedTotal -= $convertedCouponDiscount;
                $calculatedTotal -= $manualDiscount;   // already in the charge currency

            } else {
                foreach ($validated['destinations'] as $dest) {
                    foreach ($dest['products'] as $item) {
                        $product = $catalog->get((int) $item['product_id']);
                        if (!$product) {
                            return response()->json(['status' => false, 'message' => 'Product not found.', 'productId' => (int) $item['product_id']], 422);
                        }
                        $line = $pricedLine($item, $product);
                        $calculatedTotal += $line['lineTotal'];

                        $items[] = [
                            'productId'      => $product->id,
                            'name'           => $product->name,
                            'sku'            => $product->sku,
                            'basePrice'      => $product->price,
                            'convertedPrice' => $line['convertedPrice'],
                            'quantity'       => $item['quantity'],
                            'lineTotal'      => $line['lineTotal'],
                        ];
                    }

                    $calculatedTotal += ($dest['shippingCost'] ?? 0);
                }

                $promotions = $evaluatePromotions($this->couponItems($items), $this->promotionShipments($validated, 0.0, null));

                $convertedCouponDiscount = 0;
                if ($coupon) {
                    // Location and shipping-method limits: every destination
                    // must be allowed (its server-resolved address and method).
                    foreach ($validated['destinations'] as $dest) {
                        $couponResult = app(\App\Services\CouponDiscountCalculator::class)->calculate($coupon, $this->couponItemsAfterPromotions((int) $storeId, $items, $promotions), $this->couponDestinationContext($dest) + [
                            'shippingCost'   => max(0.0, array_sum(array_map(fn($d) => (float) ($d['shippingCost'] ?? 0), $validated['destinations'])) - $promotions->shippingDiscount),
                            'handlingFee'    => $this->destinationsHandlingFee($validated['destinations']),
                            'exchangeRate'   => $exchangeRate,
                            'currencyCode'   => $currency->code,
                            'decimals'       => $decimalPlaces,
                            'manualDiscount' => $manualDiscount + $promotions->discount(),
                            'userId'         => $couponUser?->id,
                            'email'          => $couponUser?->email,
                        ]);
                        if (!$couponResult['valid']) {
                            return response()->json(['status' => false, 'message' => $couponResult['message']], 422);
                        }
                    }
                    $convertedCouponDiscount = $couponResult['discount'];
                }
                if ($capManualDiscount) {
                    $manualDiscount = $this->capDashboardManualDiscount($manualDiscount, $items, $coupon ? $couponResult : null, (int) $decimalPlaces, $promotions->itemDiscount);
                }
                $calculatedTotal -= $promotions->discount();
                $calculatedTotal -= $convertedCouponDiscount;
                $calculatedTotal -= $manualDiscount;   // already in the charge currency
            }
            $timer->mark('totals');

            if ($calculatedTotal < 0) {
                $calculatedTotal = 0;
            }

            // Bought gift certificates are never discounted; redeemed ones pay
            // what is left (their balance is only taken by place-order).
            $calculatedTotal += (float) $giftPurchases->sum('amount');
            $redemption = $adjustments->redemption((int) $storeId, $isDashboard ? [] : $adjustmentInput['giftCertificateCodes'], (string) $currency->code, round((float) $calculatedTotal, $decimalPlaces), (int) $decimalPlaces);
            if ($redemption['error'] !== null) {
                return response()->json(['status' => false, 'message' => $redemption['error'], 'reason' => 'gift_certificate_invalid', 'giftCertificateCode' => $redemption['code']], 422);
            }
            $calculatedTotal -= $redemption['total'];

            // Provider minor units (cents for USD, yen for JPY) of the total
            // in card precision: the `amount` place-order compares.
            $moneyConverter = app(\App\Services\CurrencyConverter::class);
            $amountInCents = $moneyConverter->toMinorUnits(
                $moneyConverter->roundTo($calculatedTotal, $moneyConverter->cardDecimals($currency)),
                $currency
            );

            // ===== ORDER CALCULATION SAVE (only when orderId present) =====
            // A placed order already has its row from place-order; another
            // one would duplicate it. Drafts keep a new row per calculation.
            $calculationOrderId = trim((string) $request->input('orderId'));
            $placedOrderRecorded = $calculationOrderId !== ''
                && Order::where('store_id', $storeId)->where('is_draft', 0)->where('order_number', $calculationOrderId)->exists()
                && \App\Services\OrderCalculationRecorder::forOrderNumber($calculationOrderId, (int) $storeId)->exists();
            // Only for an order of this store that belongs to the signed-in
            // caller: a draft (internal ID) or a placed order (order number).
            // Anyone else's orderId is ignored (no row written).
            $calculationRecorded = false;
            if ($calculationOrderId !== '' && !$placedOrderRecorded
                && ($staffDraft !== null || $this->callerOwnsCalculationOrder($request, (int) $storeId, $calculationOrderId))) {
                $calculationRecorded = true;
                \App\Models\OrderCalculation::create([
                    'order_id'                    => $request->input('orderId'),
                    'store_id'                    => $storeId,
                    'currency_id'                 => $currency->id ?? null,
                    'amount_decimal'              => round($calculatedTotal, $decimalPlaces),
                    'amount_cents'                => $amountInCents,
                    'shipping_cost'               => round($shippingCost, $decimalPlaces),
                    'manual_discount'             => $manualDiscount,
                    'converted_coupon_discount'   => $convertedCouponDiscount ?? 0,
                    'currency'                    => $currencyData,
                    'coupon'                      => $couponData,
                    'matched_rate'                => $matchedRate,
                    'items'                       => $items,
                    'payload'                     => $request->all(),
                ]);
            }
            // ==============================================================

            // Dashboard session: created or updated only once the calculation
            // succeeded; every use extends it.
            $dashboardSession = [];
            if ($staffUser && $staffDraft === null) {
                $expiresAt = now()->addMinutes(\App\Models\PendingManualDiscount::ttlMinutes());
                if ($sessionMode === 'start_session') {
                    \App\Models\PendingManualDiscount::pruneExpiredFor((int) $storeId, (int) $staffUser->id);
                    [$newSessionToken, $newTokenHash] = \App\Models\PendingManualDiscount::newToken();
                    \App\Models\PendingManualDiscount::query()->create($sessionDiscount + [
                        'token_hash'    => $newTokenHash,
                        'store_id'      => (int) $storeId,
                        'staff_user_id' => (int) $staffUser->id,
                        'expires_at'    => $expiresAt,
                    ]);
                    $dashboardSession['sessionToken'] = $newSessionToken;
                } else {
                    $discountSession->forceFill(
                        ($sessionMode === 'update_discount' ? $sessionDiscount : []) + ['expires_at' => $expiresAt]
                    )->save();
                }
                $dashboardSession['sessionExpiresAt'] = $expiresAt->toIso8601String();
            }

            // Same conversion as order-detail: charged amount × (display rate ÷ charge rate).
            $displayRatio = ($isDisplayOnlyCurrency && $exchangeRate > 0)
                ? (float) $displayCurrency->exchange_rate / $exchangeRate
                : 1.0;
            $displayDecimals = app(\App\Services\CurrencyConverter::class)->decimals($displayCurrency);
            $timer->mark('record');

            // New key shippingCostAfterDiscount (charge currency): the shipping
            // after a shipping_discount / free_shipping coupon (0 with free
            // shipping); shippingCost otherwise. Existing keys are unchanged.
            $couponApplied          = !empty($coupon) && isset($couponResult) && !empty($couponResult['valid']);
            $couponShippingDiscount = $couponApplied ? (float) ($couponResult['shippingDiscount'] ?? 0) : 0.0;
            $shippingCostAfterDiscount = round(max(0.0, round($shippingCost, $decimalPlaces) - $couponShippingDiscount - $promotions->shippingDiscount), $decimalPlaces);

            return response()->json([
                'status' => true,
                'data'   => [
                    'amount'                  => $amountInCents,
                    'amountDecimal'           => round($calculatedTotal, $decimalPlaces),
                    'currency'                => $currencyData,
                    'displayCurrency'         => $displayCurrencyData,
                    'isDisplayOnlyCurrency'   => $isDisplayOnlyCurrency,
                    'displayAmountDecimal'    => round(round($calculatedTotal, $decimalPlaces) * $displayRatio, $displayDecimals),
                    'displayShippingCost'     => round(round($shippingCost, $decimalPlaces) * $displayRatio, $displayDecimals),
                    'coupon'                  => $couponData,
                    'manualDiscount'          => $manualDiscount,
                    'convertedCouponDiscount' => $convertedCouponDiscount ?? 0,
                    'shippingCost'            => round($shippingCost, $decimalPlaces),
                    'shippingCostAfterDiscount' => $shippingCostAfterDiscount,
                    // New: the applied coupon's discount type (same as coupon.discountType), null without one.
                    'couponType'              => $couponData['discountType'] ?? null,
                    // Established response shape; the full rate is kept in order_calculations.
                    'matchedRate'             => \App\Services\FedEx\ShippingRateService::responseRate($matchedRate),
                    'items'                   => $items,
                    // Whether orderId led to an order_calculations row.
                    'calculationRecorded'     => $calculationRecorded,
                    // New: products asked for beyond their tracked stock
                    // (isBlocking: the order would be refused), and addresses
                    // whose ZIP code is in another state. Never an error here.
                    'stockWarnings'           => app(\App\Services\StockPolicy::class)->warnings((int) $storeId, $items, $catalog),
                    // New: each line's units ready to ship and on backorder
                    // (the first address gets the units on hand), and the
                    // message for orders with units on backorder.
                    'stockPositions'          => $stockPositions = app(\App\Services\StockPolicy::class)->positions($items, $catalog),
                    'shippingExpectationMessage' => collect($stockPositions)->sum('quantityBackordered') > 0
                        ? app(\App\Services\StockPolicy::class)->shippingExpectation((int) $storeId)
                        : null,
                    'addressWarnings'         => $this->addressWarnings($validated),
                    // New: automatic promotions and gift certificates included in amount.
                ] + \App\Services\Checkout\CheckoutAdjustments::promotionPayload($promotions)
                  + \App\Services\Checkout\CheckoutAdjustments::giftCertificatePayload($redemption, $giftPurchases)
                  + $dashboardSession,
            ])->header('Server-Timing', $timer->header());
        } catch (\Illuminate\Validation\ValidationException $e) {
            // Invalid input (unknown product, bad quantity, missing currency)
            // is a 422 with its errors, not a server failure.
            return response()->json([
                'status'  => false,
                'message' => $e->getMessage(),
                'errors'  => $e->errors(),
            ], 422);
        } catch (\Exception $e) {
            // Logged, never returned: exception text can carry SQL and
            // internal details.
            Log::error('Order calculation failed', [
                'store_id' => current_store_id(),
                'error' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return response()->json(array_merge([
                'status'  => false,
                'message' => 'Calculation failed',
            ], $this->orderFailureDetails($e)), 500);
        }
    }

    /**
     * orderId on order-calculate names an order of the signed-in caller in
     * this store: a draft by internal ID, or a placed order by number.
     */
    /**
     * A dashboard manual discount as the dashboard order endpoints store it:
     * at most the merchandise left after the coupon's item discount, at the
     * order's line precision.
     */
    private function capDashboardManualDiscount(float $manualDiscount, array $items, ?array $couponResult, int $decimals, float $promotionItemDiscount = 0.0): float
    {
        $merchandise = array_sum(array_map(fn ($item) => (float) $item['lineTotal'], $items)) - $promotionItemDiscount;
        $eligible = max(0.0, $merchandise - (float) ($couponResult['itemDiscount'] ?? 0));

        return round(min(max(0.0, $manualDiscount), $eligible), $decimals);
    }

    /**
     * A claimed manual discount session's amount in this order's currency.
     */
    private function sessionManualDiscount(?\App\Models\PendingManualDiscount $session, int $storeId, ?\App\Models\Currency $currency, string $currencyCode, float $exchangeRate): float
    {
        if (!$session || (float) $session->discount_amount <= 0) {
            return 0.0;
        }
        if ($currency) {
            return app(\App\Services\CheckoutPricing::class)->savedManualDiscount(
                (float) $session->discount_amount,
                $session->currency_code,
                (float) $session->exchange_rate,
                $storeId,
                $currency
            )['charge'];
        }
        // Legacy request without selectedCurrency.id.
        if (strtoupper((string) $session->currency_code) === strtoupper($currencyCode) || (float) $session->exchange_rate <= 0) {
            return (float) $session->discount_amount;
        }

        return round((float) $session->discount_amount * $exchangeRate / (float) $session->exchange_rate, 6);
    }

    /**
     * Runs a dashboard order save with its manual discount session
     * (sessionToken), checked for this store and the
     * signed-in staff member:
     *  - without a sessionToken, the order has no manual discount (a
     *    manualDiscount in the request is never used);
     *  - the session is claimed first, so a concurrent submission with the
     *    same session gets 409 instead of a second discounted draft;
     *  - only after a successful save is the session deleted; on any failure
     *    the claim is released and the session kept for a retry.
     */
    private function withManualDiscountSession(Request $request, callable $save)
    {
        $token = $request->input('sessionToken');
        $token = is_scalar($token) ? trim((string) $token) : '';
        if ($token === '') {
            return $save(null);
        }

        $storeId = (int) current_store_id();
        $staff = auth('sanctum')->user();
        $session = $staff instanceof \App\Models\CentralUser
            ? \App\Models\PendingManualDiscount::findForStaff($token, $storeId, (int) $staff->id)
            : null;
        if (!$session) {
            return response()->json(['status' => false, 'message' => 'Manual discount session not found.'], 422);
        }
        if ($session->isExpired()) {
            return response()->json(['status' => false, 'message' => 'The manual discount session has expired. Start a new one.'], 410);
        }

        $claimed = \App\Models\PendingManualDiscount::query()
            ->whereKey($session->id)
            ->where(function ($query) {
                $query->whereNull('claimed_at')
                    ->orWhere('claimed_at', '<', now()->subSeconds(\App\Models\PendingManualDiscount::CLAIM_SECONDS));
            })
            ->update(['claimed_at' => now()]);
        if ($claimed !== 1) {
            return response()->json(['status' => false, 'message' => 'This manual discount session is already being used to create an order.'], 409);
        }

        $saved = false;
        try {
            $response = $save($session->fresh());
            $saved = $response instanceof \Illuminate\Http\JsonResponse
                && $response->getStatusCode() < 300
                && (($response->getData(true)['status'] ?? false) === true);

            return $response;
        } finally {
            try {
                $remaining = \App\Models\PendingManualDiscount::query()->whereKey($session->id);
                $saved ? $remaining->delete() : $remaining->update(['claimed_at' => null]);
            } catch (\Throwable $e) {
                Log::warning('Manual discount session was not finalized', ['id' => $session->id, 'saved' => $saved, 'error' => $e->getMessage()]);
            }
        }
    }

    private function callerOwnsCalculationOrder(Request $request, int $storeId, string $orderId): bool
    {
        $caller = $request->user('sanctum');
        if (!$caller && $request->bearerToken()) {
            $caller = \Laravel\Sanctum\PersonalAccessToken::findToken($request->bearerToken())?->tokenable;
        }
        if (!$caller) {
            return false;
        }

        return Order::query()
            ->where('store_id', $storeId)
            ->where('user_id', $caller->id)
            ->where(function ($query) use ($orderId) {
                $query->where(fn ($draft) => $draft->where('is_draft', 1)->where('id', ctype_digit($orderId) ? (int) $orderId : 0))
                    ->orWhere(fn ($placed) => $placed->where('is_draft', 0)->where('order_number', $orderId));
            })
            ->exists();
    }

    // public function getCustomerOrderDiscounts(Request $request)
    // {
    //     try {
    //         $storeId = current_store_id();
    //         if (!$storeId) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Store not selected',
    //             ], 400);
    //         }

    //         $customerId = null;
    //         $orderId    = null;

    //         $quoteToken = $request->input('quoteToken') ?? $request->query('quoteToken');

    //         if ($quoteToken) {
    //             try {
    //                 $payload    = $this->draftQuote->decode($quoteToken);
    //                 $customerId = $payload['customer_id'] ?? null;
    //                 $orderId    = $payload['order_id'] ?? null;
    //                 $userId     = $payload['user_id'] ?? null;
    //             } catch (\Exception $e) {
    //                 return response()->json([
    //                     'status'  => false,
    //                     'message' => 'Invalid or expired token',
    //                 ], 401);
    //             }
    //         }

    //         if (!$customerId) {
    //             $user = auth('sanctum')->user();
    //             $customerId = $user?->customer_id;
    //         }

    //         if (!$customerId && !empty($userId)) {
    //             $tokenUser = User::where('store_id', $storeId)->where('id', $userId)->first();
    //             $customerId = $tokenUser?->customer_id;
    //         }

    //         $query = Order::query()->where('store_id', $storeId);

    //         if ($orderId) {
    //             $query->where('id', $orderId)->where('is_draft', 1);
    //         } elseif ($customerId) {
    //             $query->where('customer_id', $customerId)->latest('id');
    //         } else {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'customer_id not found in token',
    //             ], 404);
    //         }

    //         $order = $query->first();

    //         if (!$order) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Order not found',
    //             ], 404);
    //         }

    //         $data = [
    //             'customerId'     => $order->customer_id,
    //             'couponCode'     => $order->coupon_code,
    //             'discountAmount' => round((float) ($order->discountAmount ?? 0), 2),
    //             'manualDiscount' => round((float) ($order->manual_discount ?? 0), 2),
    //         ];

    //         if ((int) $order->is_draft === 1) {
    //             $data['orderId'] = $order->id;
    //         }

    //         return response()->json([
    //             'status'  => true,
    //             'message' => 'Discounts retrieved successfully',
    //             'data'    => $data,
    //         ]);
    //     } catch (\Exception $e) {
    //         return response()->json([
    //             'status'  => false,
    //             'message' => 'Failed to retrieve discounts',
    //             'error'   => $e->getMessage(),
    //         ], 500);
    //     }
    // }

    public function getCustomerOrderDiscounts(Request $request)
    {
        try {
            $storeId = current_store_id();

            if (!$storeId) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Store not selected',
                ], 400);
            }

            $user = auth('sanctum')->user();

            if (!$user) {
                return response()->json([
                    'status'  => false,
                    'message' => 'User not authenticated.',
                ], 401);
            }

            /*
            |--------------------------------------------------------------------------
            | Get currently active draft from user cart context
            |--------------------------------------------------------------------------
            */
            // $quoteToken = $this->cartContext->getCurrentQuoteToken(
            //     $storeId,
            //     $user->id
            // );

            $sessionId = $user
                ? null
                : $request->header('X-Session-ID');

            $quoteToken = $this->cartContext->getCurrentQuoteToken(
                $storeId,
                $user,
                $sessionId
            );

            /*
            |--------------------------------------------------------------------------
            | Normal cart
            |--------------------------------------------------------------------------
            |
            | No active draft means there is no draft-specific coupon/discount.
            |
            */
            if (!$quoteToken) {
                return response()->json([
                    'status'  => true,
                    'message' => 'Discounts retrieved successfully',
                    'data'    => [
                        'customerId'     => $user->customer_id,
                        'couponCode'     => null,
                        'discountAmount' => 0,
                        'manualDiscount' => 0,
                    ],
                ]);
            }

            /*
            |--------------------------------------------------------------------------
            | Decode current draft token
            |--------------------------------------------------------------------------
            */
            try {
                $payload = $this->draftQuote->decode($quoteToken);
            } catch (\Exception $e) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Invalid or expired token',
                ], 401);
            }

            /*
            |--------------------------------------------------------------------------
            | Validate token ownership
            |--------------------------------------------------------------------------
            */
            if (
                (int) ($payload['store_id'] ?? 0) !== (int) $storeId ||
                (int) ($payload['user_id'] ?? 0) !== (int) $user->id
            ) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Unauthorized draft access.',
                ], 403);
            }

            $orderId = $payload['order_id'] ?? null;

            if (!$orderId) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Draft order not found in token.',
                ], 404);
            }

            /*
            |--------------------------------------------------------------------------
            | Get the currently active draft order
            |--------------------------------------------------------------------------
            */
            $order = Order::query()
                ->where('id', $orderId)
                ->where('store_id', $storeId)
                ->where('user_id', $user->id)
                ->where('is_draft', 1)
                ->first();

            if (!$order) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Order not found',
                ], 404);
            }

            /*
            |--------------------------------------------------------------------------
            | Return current draft discount state
            |--------------------------------------------------------------------------
            */
            $data = [
                'customerId'     => $order->customer_id,
                'couponCode'     => $order->coupon_code,
                'discountAmount' => app(\App\Services\CurrencyPrecision::class)->round($order->discountAmount ?? 0, $order->store_id, $order->currency_code),
                'manualDiscount' => app(\App\Services\CurrencyPrecision::class)->round($order->manual_discount ?? 0, $order->store_id, $order->currency_code),
                // A draft (always is_draft = 1 here): drafts have no order
                // number and are addressed by their internal id.
                'orderId'        => $order->public_id,
                'isDraft'        => true,
            ];

            return response()->json([
                'status'  => true,
                'message' => 'Discounts retrieved successfully',
                'data'    => $data,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Failed to retrieve discounts',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    // User ke saved addresses get karo
    public function getSavedAddress(Request $request)
    {
        try {
            $user = auth('sanctum')->user();
            if (!$user) {
                return response()->json([
                    'status' => false,
                    'message' => 'User not authenticated.'
                ], 401);
            }

            $storeId = current_store_id();

            $addresses = SavedAddress::where('user_id', $user->id)
                ->where('store_id', $storeId)
                ->orderBy('created_at', 'desc')
                ->get();

            return response()->json([
                'status' => true,
                'message' => 'Saved addresses retrieved successfully.',
                'data' => $addresses->map(function ($addr) {
                    return [
                        'id'              => $addr->id,
                        'orderId'         => $addr->order_id,
                        'shippingAddress' => $addr->shipping_address,
                        'billingAddress'  => $addr->billing_address,
                        'createdAt'       => $addr->created_at?->toDateTimeString(),
                    ];
                }),
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    // Saved address delete karo
    public function destroySavedAddress($id)
    {
        try {
            $user = auth('sanctum')->user();
            if (!$user) {
                return response()->json([
                    'status' => false,
                    'message' => 'User not authenticated.'
                ], 401);
            }

            $storeId = current_store_id();

            $address = SavedAddress::where('id', $id)
                ->where('user_id', $user->id)
                ->where('store_id', $storeId)
                ->first();

            if (!$address) {
                return response()->json([
                    'status' => false,
                    'message' => 'Address not found.'
                ], 404);
            }

            $address->delete();

            return response()->json([
                'status' => true,
                'message' => 'Address deleted successfully.',
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }
    /**
     * Update an existing order
     */
    public function update(Request $request, $id)
    {
        try {
            $order = Order::with('billingInformation')
                ->where('id', $id)
                ->where('store_id', current_store_id())
                ->firstOrFail();

            // Step 1: Update order fields
            $orderFields = [
                'shipping_cost',
                'total_amount',
                'coupon_code',
                'comments',
                'staff_notes',
                'status',
                'is_draft',
                'channel',
                'fulfillment_source',
                'tracking_number',
                'tracking_carrier_code',
                'tracking_carrier_name',
                'shipped_at',
            ];

            foreach ($orderFields as $field) {
                if ($request->has($field)) {
                    $order->{$field} = $request->input($field);
                }
            }

            // Step 2: Update billing information
            $billing = $order->billingInformation;
            if ($billing) {
                $billingMap = [
                    'first_name'      => ['first_name', 'firstName'],
                    'last_name'       => ['last_name', 'lastName'],
                    'company_name'    => ['company_name', 'companyName'],
                    'email'           => ['email'],
                    'phone'           => ['phone'],
                    'address_line_1'  => ['address_line_1', 'addressLine1'],
                    'address_line_2'  => ['address_line_2', 'addressLine2'],
                    'city'            => ['city'],
                    'state'           => ['state'],
                    'zip'             => ['zip'],
                    'country'         => ['country'],
                    'payment_method'  => ['payment_method', 'paymentMethod'],
                    'shipping_method' => ['shipping_method', 'shippingMethod'],
                ];

                foreach ($billingMap as $column => $aliases) {
                    foreach ($aliases as $key) {
                        if ($request->has($key)) {
                            $billing->{$column} = $request->input($key);
                            break;
                        }
                    }
                }

                $billing->save();
            }

            $order->save();

            return response()->json([
                'status'  => true,
                'message' => 'Order updated successfully.',
                'data'    => new OrderResource($order->fresh()->load('items.product.images', 'billingInformation', 'customer')),
            ]);
        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Order not found or unauthorized.',
            ], 404);
        } catch (\Exception $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Order update failed.',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    public function getCustomerWithOrders(Request $request, $customerId)
    {
        try {
            $storeId = current_store_id();
            if (!$storeId) {
                return response()->json([
                    'status' => false,
                    'message' => 'Store not selected or token invalid.'
                ], 400);
            }

            $customer = Customer::where('id', $customerId)
                ->where('store_id', $storeId)
                ->first();

            if (!$customer) {
                return response()->json([
                    'status' => false,
                    'message' => 'Customer not found.'
                ], 404);
            }

            $orders = Order::with(['items.product.images', 'customer', 'billingInformation', 'notes', 'payment'])
                ->where('customer_id', $customerId)
                ->where('store_id', $storeId)
                ->where('is_draft', 0)
                ->latest()
                ->get();

            $currentOrders = $orders->filter(function ($order) {
                return !in_array($order->status, ['Completed', 'Cancelled', 'Refunded', 'Declined']);
            })->values();

            $pastOrders = $orders->filter(function ($order) {
                return in_array($order->status, ['Completed', 'Cancelled', 'Refunded', 'Declined']);
            })->values();

            return response()->json([
                'status' => true,
                'message' => 'Customer details retrieved successfully.',
                'data' => [
                    'customer' => [
                        'id'                   => $customer->id,
                        'firstName'            => $customer->first_name,
                        'lastName'             => $customer->last_name,
                        'email'                => $customer->email,
                        'phone'                => $customer->phone,
                        'companyName'          => $customer->company_name,
                        'address'              => $customer->address,
                        'addressLine2'         => $customer->address_line_2,
                        'city'                 => $customer->city,
                        'state'                => $customer->state,
                        'zip'                  => $customer->zip,
                        'country'              => $customer->country,
                        'customerGroup'        => $customer->customer_group ?? null,
                        'storeCredit'          => $customer->store_credit ?? 0,
                        'totalOrders'          => $orders->count(),
                        'joinDate'             => \App\Support\StoreFormat::date($customer->created_at, $customer->store_id ?? null),
                        'receiveReviewEmails'  => $customer->receive_review_emails ?? false,
                    ],
                    'currentOrders' => OrderResource::collection($currentOrders),
                    'pastOrders'    => OrderResource::collection($pastOrders),
                ]
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => false,
                'message' => 'Failed to retrieve customer details.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function updateOrderStatus(Request $request, $id)
    {
        $request->validate(['status' => 'required|string']);

        try {
            // {id} is the order number (placed orders only).
            $order = Order::whereOrderNumber($id)
                ->where('store_id', current_store_id())
                ->firstOrFail();

            $previousStatus = $order->status;
            $newStatus = $request->input('status');
            $order->status = $newStatus;
            $order->save();

            $storeId = current_store_id();

            // ===================== TIMELINE: STATUS CHANGED =====================
            if ($previousStatus !== $newStatus) {
                OrderTimeline::addEvent($order->id, $storeId, 'status_changed', 'Order status changed', [
                    'previous_status' => $previousStatus,
                    'new_status'      => $newStatus,
                ], 'dot');
                if ($newStatus === 'Cancelled') {
                    app(\App\Services\OrderStockReturn::class)->onCancelled($order);
                }
            }

            // ===================== STAFF LOG: STATUS CHANGED =====================
            if ($previousStatus !== $newStatus) {
                \App\Services\StoreLogService::staffOrderAction(
                    $order,
                    'Order #' . \App\Services\StoreLogService::orderNumber($order) . ' status changed from "' . $previousStatus . '" to "' . $newStatus . '"',
                    'order_status_change',
                    ['status' => $previousStatus],
                    ['status' => $newStatus]
                );
            }

            // // ===================== STRIPE CAPTURE =====================
            // if ($newStatus === 'Awaiting Fulfillment') {
            //     $payment = Payment::where('order_id', $order->id)->first();

            //     if ($payment && $payment->stripe_session_id && $payment->payment_status === 'authorized') {
            //         try {
            //             \Stripe\Stripe::setApiKey(config('services.stripe.secret'));
            //             $intent = \Stripe\PaymentIntent::retrieve($payment->stripe_session_id);

            //             if ($intent->status === 'requires_capture') {
            //                 $intent->capture();
            //                 $payment->update(['payment_status' => 'completed']);

            //                 OrderTimeline::addEvent($order->id, $storeId, 'payment_captured', 'Capture request successfully processed for the order #' . $order->order_number, [
            //                     'source'         => 'Credit Card (via Stripe)',
            //                     'payment_intent' => $payment->stripe_session_id,
            //                     'amount'         => '$' . number_format($payment->amount, 2),
            //                 ], 'payment');
            //             }
            //         } catch (\Exception $captureError) {
            //             \Log::error('STRIPE CAPTURE FAILED', [
            //                 'order_id'       => $order->id,
            //                 'payment_intent' => $payment->stripe_session_id,
            //                 'error'          => $captureError->getMessage(),
            //             ]);
            //         }
            //     }
            // }

            // // ===================== STRIPE CANCEL/REFUND =====================
            // if ($newStatus === 'Cancelled') {
            //     $payment = Payment::where('order_id', $order->id)->first();

            //     if ($payment && $payment->stripe_session_id) {
            //         try {
            //             \Stripe\Stripe::setApiKey(config('services.stripe.secret'));
            //             $intent = \Stripe\PaymentIntent::retrieve($payment->stripe_session_id);

            //             if ($intent->status === 'requires_capture') {
            //                 $intent->cancel();
            //                 $payment->update(['payment_status' => 'cancelled']);

            //                 OrderTimeline::addEvent($order->id, $storeId, 'payment_cancelled', 'Payment cancelled for order #' . $order->order_number, [
            //                     'payment_intent' => $payment->stripe_session_id,
            //                 ], 'payment');
            //             } elseif ($intent->status === 'succeeded') {
            //                 \Stripe\Refund::create([
            //                     'payment_intent' => $payment->stripe_session_id,
            //                 ]);
            //                 $payment->update(['payment_status' => 'refunded']);

            //                 OrderTimeline::addEvent($order->id, $storeId, 'payment_refunded', 'Payment refunded for order #' . $order->order_number, [
            //                     'payment_intent' => $payment->stripe_session_id,
            //                     'amount'         => '$' . number_format($payment->amount, 2),
            //                 ], 'payment');
            //             }
            //         } catch (\Exception $stripeError) {
            //             \Log::error('STRIPE CANCEL/REFUND FAILED', [
            //                 'order_id' => $order->id,
            //                 'payment_intent' => $payment->stripe_session_id,
            //                 'error' => $stripeError->getMessage(),
            //             ]);
            //         }
            //     }
            // }

            // ===================== SEND STATUS UPDATE EMAIL =====================
            // A store that saved Settings > Order notifications: sent by
            // OrderStatusNotificationObserver for the checked statuses, on
            // every status-change path. A store that never saved them keeps
            // the earlier behaviour: emailed from here, for the legacy list.
            $statusNotifier = app(\App\Services\OrderStatusNotificationService::class);
            // (An unchanged status, e.g. already set by the shipment, is not emailed again.)
            if ($previousStatus !== $newStatus && !$statusNotifier->hasSettings($storeId)) {
                $statusNotifier->sendCustomerStatusEmail($order, $previousStatus, (string) $newStatus, true);
            }

            return response()->json([
                'status'  => true,
                'message' => 'Order status updated.',
                'data'    => new OrderResource($order->load('items.product.images', 'billingInformation')),
            ]);
        } catch (ModelNotFoundException $e) {
            return response()->json(['status' => false, 'message' => 'Order not found'], 404);
        }
    }

    // public function exportToExcel(Request $request)
    // {
    //     try {
    //         $storeId = current_store_id();

    //         if (!$storeId) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Store not selected or token invalid.'
    //             ], 400);
    //         }

    //         // Optional: order_ids array se specific orders export karo
    //         $orderIds = $request->input('order_ids', []);

    //         $query = Order::where('store_id', $storeId)
    //             ->where('is_draft', 0);

    //         if (!empty($orderIds) && is_array($orderIds)) {
    //             $orderIds = array_filter(array_map('intval', $orderIds));
    //             $query->whereIn('id', $orderIds);
    //         }

    //         $total = $query->count();

    //         if ($total === 0) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => empty($orderIds)
    //                     ? 'No orders found for this store to export.'
    //                     : 'No orders found for the given IDs.'
    //             ], 404);
    //         }

    //         Log::info('Tenant export callback started', [
    //             'default_connection' => DB::getDefaultConnection(),
    //             'tenant_config_host' => config('database.connections.tenant.host'),
    //             'tenant_config_hosts' => config('database.connections.tenant.hosts'),
    //             'tenant_database' => config('database.connections.tenant.database'),
    //             'tenant_connection_database' => DB::connection('tenant')->getDatabaseName(),
    //         ]);
    //         return response()->streamDownload(function () use ($storeId, $orderIds) {
    //             set_time_limit(0);
    //             ini_set('memory_limit', '512M');
    //             \DB::disableQueryLog();

    //             $exporter = new OrdersExport($storeId);
    //             $handle   = fopen('php://output', 'w');

    //             fputcsv($handle, $exporter->headings());

    //             $exportQuery = Order::query()
    //                 ->with([
    //                     'items.product',
    //                     'customer',
    //                     'store',
    //                     'billingInformation',
    //                     'notes:id,order_id,note',
    //                     'payment',
    //                     'shipment:id,order_id,tracking_number,tracking_carrie,date_shipped,shipping_method,shipped_by,packing_slip_note',
    //                     'manualDiscounts:id,order_id,discount_amount',
    //                 ])
    //                 ->where('store_id', $storeId)
    //                 ->where('is_draft', 0)
    //                 ->orderBy('id');

    //             // Sirf selected IDs pe filter
    //             if (!empty($orderIds) && is_array($orderIds)) {
    //                 $exportQuery->whereIn('id', $orderIds);
    //             }

    //             $exportQuery->chunkById(500, function ($orders) use ($handle, $exporter) {
    //                 foreach ($orders as $order) {
    //                     fputcsv($handle, $exporter->map($order));
    //                 }

    //                 unset($orders);

    //                 if (ob_get_level() > 0) {
    //                     ob_flush();
    //                 }
    //                 flush();
    //             });

    //             fclose($handle);
    //         }, 'orders.csv', [
    //             'Content-Type'        => 'text/csv',
    //             'Cache-Control'       => 'no-store, no-cache',
    //             'Content-Disposition' => 'attachment; filename="orders.csv"',
    //             'total-rows'               => $total,
    //             'Access-Control-Expose-Headers' => 'total',
    //         ]);
    //     } catch (\Exception $e) {
    //         return response()->json([
    //             'status'  => false,
    //             'message' => 'Failed to export orders: ' . $e->getMessage()
    //         ], 500);
    //     }
    // }

    public function exportToExcel(Request $request)
    {
        // XML, a custom template, chosen columns or an export kept on the
        // server; the plain CSV download below is unchanged.
        if ($request->filled('format') || $request->filled('templateId') || $request->filled('columns') || $request->boolean('saveToServer')) {
            return app(\App\Http\Controllers\api\Admin\OrderExportController::class)->export($request, app(\App\Services\OrderExportWriter::class));
        }

        $filePath = null;
        $handle = null;

        try {
            $storeId = current_store_id();

            if (!$storeId) {
                return response()->json([
                    'status' => false,
                    'message' => 'Store not selected or token invalid.',
                ], 400);
            }

            $orderIds = $request->input('order_ids', []);

            if (!is_array($orderIds)) {
                return response()->json([
                    'status' => false,
                    'message' => 'order_ids must be an array.',
                ], 422);
            }

            // order_ids holds order numbers (the public order id).
            $orderIds = array_values(array_unique(
                array_filter(
                    array_map([Order::class, 'normalizeOrderNumber'], $orderIds),
                    fn($number) => $number !== null
                )
            ));

            $query = Order::where('store_id', $storeId)
                ->where('is_draft', 0);

            if (!empty($orderIds)) {
                $query->whereIn('order_number', $orderIds);
            }

            $total = $query->count();

            if ($total === 0) {
                return response()->json([
                    'status' => false,
                    'message' => empty($orderIds)
                        ? 'No orders found for this store to export.'
                        : 'No orders found for the given IDs.',
                ], 404);
            }

            set_time_limit(0);
            ini_set('memory_limit', '512M');
            \DB::disableQueryLog();

            // Create a temporary CSV file on disk.
            $filePath = tempnam(sys_get_temp_dir(), 'orders_export_');

            if ($filePath === false) {
                throw new \RuntimeException(
                    'Unable to create temporary export file.'
                );
            }

            $handle = fopen($filePath, 'wb');

            if ($handle === false) {
                throw new \RuntimeException(
                    'Unable to open temporary export file.'
                );
            }

            $exporter = new \App\Exports\OrdersExport($storeId);

            fputcsv($handle, $exporter->headings());

            $exportQuery = Order::query()
                ->with([
                    'items.product',
                    'customer',
                    'store',
                    'billingInformation',
                    'notes:id,order_id,note',
                    'payment',
                    'shipment:id,order_id,tracking_number,tracking_carrie,date_shipped,shipping_method,shipped_by,packing_slip_note',
                    'manualDiscounts:id,order_id,discount_amount',
                    \App\Services\OrderFulfillment::itemsReady() ? 'shipments.items' : 'shipments',
                ])
                ->where('store_id', $storeId)
                ->where('is_draft', 0)
                ->orderBy('id');

            if (!empty($orderIds)) {
                $exportQuery->whereIn('order_number', $orderIds);
            }

            // All database queries run before the controller returns.
            $exportQuery->chunkById(500, function ($orders) use (
                $handle,
                $exporter
            ) {
                foreach ($orders as $order) {
                    fputcsv($handle, $exporter->map($order));
                }

                unset($orders);
            });

            fclose($handle);
            $handle = null;

            // Staff action log (BigCommerce: "Export data downloaded for Orders").
            \App\Services\StoreLogService::staffAction(
                'Export data downloaded for Orders',
                'order_export',
                'Order',
                null,
                null,
                ['exported' => $total, 'selectedOnly' => !empty($orderIds)]
            );

            // The tenant database is no longer needed to send the file.
            return response()
                ->download($filePath, 'orders.csv', [
                    'Content-Type' => 'text/csv; charset=UTF-8',
                    'Cache-Control' => 'no-store, no-cache, must-revalidate',
                    'Pragma' => 'no-cache',
                    'X-Total-Rows' => (string) $total,
                    'Access-Control-Expose-Headers' => 'X-Total-Rows',
                ])
                ->deleteFileAfterSend(true);
        } catch (\Throwable $e) {
            if (is_resource($handle)) {
                fclose($handle);
            }

            if ($filePath !== null && is_file($filePath)) {
                @unlink($filePath);
            }

            \Log::error('Order CSV export failed', [
                'store_id' => $storeId ?? null,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            report($e);

            return response()->json([
                'status' => false,
                'message' => 'Failed to export orders.',
            ], 500);
        }
    }

    public function listDraftOrders(Request $request)
    {
        $orders = Order::with(['billingInformation'])
            ->where('store_id', current_store_id())
            ->where('is_draft', true)
            ->latest()
            ->paginate(20);

        return response()->json([
            'status'  => true,
            'message' => 'Draft orders retrieved.',
            'data'    => OrderResource::collection($orders),
        ]);
    }

    // public function createDraftOrder(Request $request)
    // {
    //     $validated = $request->validate([
    //         'channel' => 'required|string|max:255',
    //     ]);

    //     $user = auth('sanctum')->user();

    //     $order = Order::create([
    //         'store_id'     => current_store_id(),
    //         'user_id'      => $user?->id,
    //         'session_id'   => $user ? null : session()->getId(),
    //         'order_number' => '',
    //         'status'       => 'Draft',
    //         'is_draft'     => true,
    //         'channel'      => $validated['channel'],
    //     ]);
    //     $order->update([
    //         'order_number' => $order->id,
    //     ]);

    //     return response()->json([
    //         'status'  => true,
    //         'message' => 'Draft order created.',
    //         'data'    => new OrderResource($order),
    //     ]);
    // }


    public function createDraftOrder(Request $request)
    {
        $validated = $request->validate([
            'channel' => 'required|string|max:255',
        ]);

        $storeId = current_store_id();

        if (!$storeId) {
            return response()->json([
                'status' => false,
                'message' => 'Store not selected.',
            ], 400);
        }

        $user = auth('sanctum')->user();

        $order = Order::create([
            'store_id'     => $storeId,
            'user_id'      => $user?->id,
            'session_id'   => $user ? null : session()->getId(),
            'order_number' => null,
            'status'       => 'Draft',
            'is_draft'     => true,
            'channel'      => $validated['channel'],
        ]);

        return response()->json([
            'status'  => true,
            'message' => 'Draft order created.',
            'data'    => new OrderResource($order),
        ]);
    }


    public function deleteDraftOrder($id)
    {
        // Storefront route: only the signed-in shopper's own draft.
        $order = Order::where('store_id', current_store_id())
            ->where('is_draft', true)
            ->where('user_id', (int) optional(auth('sanctum')->user())->id)
            ->findOrFail($id);

        $order->delete();

        return response()->json([
            'status'  => true,
            'message' => 'Draft order deleted.'
        ]);
    }

    /**
     * DELETE /api/dashboard/orders/drafts/{id}: staff delete a draft order of
     * this store, by its draft id (the "id" list-drafts returns). Placed
     * orders are never touched (404).
     *
     * The draft is soft deleted, as the storefront delete does; its items,
     * staff-set prices and history stay with it. Its quote is closed so no
     * shopper is left on it: the quote's draft cart rows, saved checkout form
     * and shipping selection, its pending coupon reservation, and any shopper
     * cart context still on the quote (back to the normal cart). The shopper's
     * normal cart is not touched.
     */
    public function destroyDashboardDraft($id)
    {
        $storeId = current_store_id();
        if (!$storeId) {
            return response()->json(['status' => false, 'message' => 'Store not selected'], 400);
        }

        $draft = Order::query()
            ->where('store_id', $storeId)
            ->whereDraftId($id)
            ->first();
        if (!$draft) {
            return response()->json(['status' => false, 'message' => 'Draft order not found.'], 404);
        }

        // The quote token, read from the quote URL as the draft save wrote it.
        $quoteUrl = (string) ($draft->isdrafturl ?? '');
        $quoteToken = str_contains($quoteUrl, 'quoteToken=')
            ? substr($quoteUrl, strpos($quoteUrl, 'quoteToken=') + 11)
            : '';

        try {
            DB::transaction(function () use ($draft, $storeId, $quoteToken) {
                if ($quoteToken !== '') {
                    \App\Models\Cart::query()
                        ->where('store_id', $storeId)
                        ->where('quote_token', $quoteToken)
                        ->where('isdraftcart', 1)
                        ->delete();
                    CheckoutFormData::query()
                        ->where('store_id', $storeId)
                        ->where('quote_token', $quoteToken)
                        ->delete();
                    CartShippingRate::query()
                        ->where('store_id', $storeId)
                        ->where('quote_token', $quoteToken)
                        ->delete();
                    // Pending (unused) coupon of this draft only, soft deleted
                    // as the cart's coupon cleanup does.
                    CouponUsage::query()
                        ->where('store_id', $storeId)
                        ->where('is_draft', 1)
                        ->where('draft_token', $quoteToken)
                        ->where('user_used', 0)
                        ->where('is_delete', 0)
                        ->update(['is_delete' => 1]);
                    \App\Models\UserCartContext::query()
                        ->where('store_id', $storeId)
                        ->where('quote_token', $quoteToken)
                        ->update(['quote_token' => null]);
                }

                $draft->delete();
            });
        } catch (\Throwable $e) {
            Log::error('Dashboard draft delete failed', [
                'store_id' => $storeId,
                'draft_id' => $draft->id,
                'error'    => $e->getMessage(),
            ]);

            return response()->json(['status' => false, 'message' => 'Draft order could not be deleted.'], 500);
        }

        return response()->json([
            'status'  => true,
            'message' => 'Draft order deleted.',
            'data'    => ['id' => (int) $draft->id],
        ]);
    }

    public function submitReturnRequest(Request $request)
    {
        $user = auth('sanctum')->user();

        // orderId is the order number of a placed order.
        $request->validate([
            'orderId'       => 'required',
            'reason'        => 'nullable|string|max:500',
            'returnAction'  => 'nullable|string|max:500',
            'comments'      => 'nullable|string|max:500',
            'isSubmit'      => 'nullable|boolean',
        ]);

        // Only the signed-in shopper's own order in this store (a token of
        // another store's user matches nothing).
        $order = Order::whereOrderNumber($request->input('orderId'))
            ->where('store_id', current_store_id())
            ->where('user_id', (int) optional(\App\Support\StorefrontOrderAccess::shopper($request, current_store_id()))->id)
            ->first();

        if (!$order) {
            return response()->json([
                'status' => false,
                'message' => 'Order not found.'
            ], 404);
        }

        // One return request per order (return_requests.order_id is orders.id).
        if (ReturnRequest::where('order_id', $order->id)->exists()) {
            return response()->json([
                'status'  => false,
                'message' => 'The order id has already been taken.',
                'errors'  => ['orderId' => ['The order id has already been taken.']],
            ], 422);
        }

        $returnRequest = ReturnRequest::create([
            'store_id'     => current_store_id(),
            'order_id'     => $order->id,
            'user_id'      => $user->id,
            'reason'       => $request->reason,
            'returnAction' => $request->returnAction,
            'comments'     => $request->comments,
            'status'       => 'Pending',
            'is_submit'    => $request->isSubmit ?? false,
        ]);
        \App\Services\Refunds\OrderReturnService::recordRequested($returnRequest);

        // "Return Requested" confirmation to the customer when the store's
        // template is enabled. Uses the store's template when it is live,
        // otherwise the built-in default. Never blocks the request.
        $emailService = app(\App\Services\TransactionalEmailService::class);
        $order->loadMissing('items.product.images', 'items.product.brand', 'billingInformation');
        $emailService->sendTemplateOnly(
            current_store_id(),
            'return_requested',
            $order->billingInformation->email ?? $user->email ?? null,
            function () use ($emailService, $order, $returnRequest, $user) {
                $base = $emailService->storeContext(current_store_id());
                $orderCtx = \App\Services\TransactionalEmailContext::order($order);

                return $base + [
                    'customer' => \App\Services\TransactionalEmailContext::customer(
                        $orderCtx['billing_address']['first_name'] ?? null,
                        $orderCtx['billing_address']['email'] ?? $user->email ?? null,
                        $user->name ?? null
                    ),
                    'order'    => $orderCtx,
                    'return'   => \App\Services\TransactionalEmailContext::returnRequest($returnRequest, $order),
                    'status'   => ['name' => (string) $returnRequest->status, 'message' => '', 'color' => '#777'],
                    'links'    => ['return_status' => $base['store']['url'], 'account' => $base['store']['url']],
                ];
            },
            useDefaultWhenNotLive: true
        );

        return response()->json([
            'status'  => true,
            'message' => 'Return request submitted successfully.',
            'data'    => $this->storefrontReturnRequest($returnRequest, $request),
        ]);
    }

    /**
     * ReturnRequestResource for the storefront: merchant-only product fields
     * removed, plus camelCase isSubmit and ISO-8601 createdAtIso (additive).
     */
    private function storefrontReturnRequest(ReturnRequest $returnRequest, Request $request): array
    {
        $data = (new ReturnRequestResource($returnRequest))->resolve($request);

        $products = $data['product'] ?? [];
        if ($products instanceof \Illuminate\Support\Collection) {
            $products = $products->all();
        }
        if (is_array($products)) {
            $data['product'] = array_map(function ($product) use ($request) {
                if ($product instanceof \Illuminate\Http\Resources\Json\JsonResource) {
                    $product = $product->resolve($request);
                }

                return \App\Http\Resources\StorefrontOrderResource::sanitizeProduct($product);
            }, array_values($products));
        }
        $data['isSubmit'] = (bool) ($data['is_submit'] ?? false);
        unset($data['is_submit']); // camelCase only (isSubmit)
        $data['createdAtIso'] = \App\Support\StorefrontOrderAccess::iso($returnRequest->created_at);

        return $data;
    }


    public function listReturnRequestsForAdmin(Request $request)
    {
        $requests = ReturnRequest::with([
            'order.items.product.images',
            'user',
            'order.customer',
        ])
            ->where('store_id', current_store_id())   // filter by storeId from header
            ->latest()
            ->paginate(20);

        return response()->json([
            'status' => true,
            'data'   => ReturnRequestResource::collection($requests),
        ]);
    }

    public function listReturnRequestsForCustomer(Request $request)
    {
        $storeId = current_store_id();
        // The signed-in shopper of this store (another store's token matches nothing).
        $userId = (int) optional(\App\Support\StorefrontOrderAccess::shopper($request, $storeId))->id;

        $requests = ReturnRequest::with([
            'order.items.product.images',
            'user',
            'order.customer',
        ])
            ->where('store_id', $storeId)
            ->whereHas('order', function ($q) use ($userId, $storeId) {
                $q->where('user_id', $userId)->where('store_id', $storeId);
            })
            ->latest()
            ->paginate(20);

        return response()->json([
            'status' => true,
            'data'   => $requests->getCollection()
                ->map(fn ($returnRequest) => $this->storefrontReturnRequest($returnRequest, $request))
                ->values(),
        ]);
    }

    public function cancelOrder(Request $request, $id)
    {
        try {
            $user = auth('sanctum')->user();

            $cancelableStatuses = [
                'Pending',
                'Awaiting Payment',
                'Awaiting Fulfillment',
                'Manual Verification Required',
            ];

            $order = Order::where('id', $id)
                ->where('store_id', current_store_id())
                ->where('user_id', $user->id)
                ->whereIn('status', $cancelableStatuses)
                ->firstOrFail();

            $order->status = 'Cancelled';
            $order->save();
            app(\App\Services\OrderStockReturn::class)->onCancelled($order);

            return response()->json([
                'status'  => true,
                'message' => 'Order cancelled successfully.',
                'data'    => new OrderResource($order->load('items.product.images', 'billingInformation')),
            ]);
        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Order not found or cannot be cancelled.',
            ], 404);
        } catch (\Exception $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Something went wrong.',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    public function trackOrder(Request $request)
    {
        try {
            // Trim before validating: " Ada@Example.com " is a valid email.
            foreach (['orderNumber', 'email'] as $key) {
                if (is_string($request->input($key))) {
                    $request->merge([$key => trim($request->input($key))]);
                }
            }
            $validated = $request->validate([
                'orderNumber' => 'required|string|max:255',
                'email'       => 'required|email',
            ]);

            $storeId = current_store_id();

            // Store + placed order (not draft) + exact order number, then the
            // billing email (trimmed, case-insensitive). The email opens only
            // a genuine guest order; a registered customer's order also needs
            // the owner's token (or, without a token, the guest session that
            // placed it): see StorefrontOrderAccess.
            $order = Order::with(['items.product.images', 'billingInformation'])
                ->whereOrderNumber($validated['orderNumber'])
                ->where('store_id', $storeId)
                ->first();

            $shopper = \App\Support\StorefrontOrderAccess::shopper($request, $storeId);
            if (
                !$order
                || !\App\Support\StorefrontOrderAccess::billingEmailMatches($order, $validated['email'])
                || !\App\Support\StorefrontOrderAccess::canRead($order, $request, $shopper, $validated['email'])
            ) {
                throw (new ModelNotFoundException())->setModel(Order::class);
            }

            $productNames = $order->items->map(fn($item) => optional($item->product)->name)->filter()->values();

            return response()->json([
                'status'  => true,
                'message' => 'Order found successfully.',
                'data'    => [
                    'status'   => $order->status,
                    'products' => $productNames
                ]
            ]);
        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Order not found with provided details.',
            ], 404);
        } catch (ValidationException $e) {
            // 422 with the field errors (was a generic 500), JSON whatever
            // the Accept header.
            return response()->json([
                'status'  => false,
                'message' => $e->getMessage(),
                'errors'  => $e->errors(),
            ], 422);
        } catch (\Exception $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Something went wrong.',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    public function addOrderNote(Request $request, $orderId)
    {
        $user = auth('sanctum')->user();

        $request->validate([
            'note' => 'required|string|max:1000',
        ]);

        // Order number, or a draft's internal id (?isDraft=1|0 selects).
        // From the storefront only the shopper's own orders in this store can
        // get notes (a token of another store's user matches nothing).
        $isStorefront = $request->is('api/web/*');
        $orderQuery = Order::where('store_id', current_store_id())
            ->when($isStorefront, fn ($q) => $q->where(
                'user_id',
                (int) optional(\App\Support\StorefrontOrderAccess::shopper($request, current_store_id()))->id
            ));
        try {
            $order = $this->findSharedOrder($request, $orderQuery, $orderId);
        } catch (ModelNotFoundException $e) {
            if (!$isStorefront) {
                throw $e;
            }

            return response()->json(['status' => false, 'message' => 'Order not found.'], 404);
        }
        if ($order instanceof \Illuminate\Http\JsonResponse) {
            return $order;
        }

        $note = OrderNote::create([
            'order_id' => $order->id,
            'user_id'  => $user->id,
            'note'     => $request->note,
        ]);

        $data = (new OrderNoteResource($note))->resolve($request);
        // Additive: camelCase ISO-8601 timestamp next to created_at.
        $data['createdAtIso'] = \App\Support\StorefrontOrderAccess::iso($note->created_at);

        return response()->json([
            'status'  => true,
            'message' => 'Note added successfully.',
            'data'    => $data,
        ]);
    }

    public function getOrderNotes(Request $request, $orderId)
    {
        // Order number, or a draft's internal id (?isDraft=1|0 selects).
        $order = $this->findSharedOrder($request, Order::where('store_id', current_store_id()), $orderId);
        if ($order instanceof \Illuminate\Http\JsonResponse) {
            return $order;
        }

        $notes = $order->notes()->with('user')->latest()->get();

        return response()->json([
            'status' => true,
            'data'   => OrderNoteResource::collection($notes),
        ]);
    }

    // public function storeFromDashboard(Request $request)
    // {
    //     $storeId = current_store_id();

    //     $validated = $request->validate([
    //         // Existing customer
    //         'customerId' => 'nullable|exists:customers,id',

    //         // New customer (if no customerId)
    //         'email'         => 'required_without:customerId|email|unique:customers,email',
    //         'password'      => 'nullable|string|min:6|confirmed',
    //         'firstName'     => 'required_without:customerId|string|max:255',
    //         'lastName'      => 'required_without:customerId|string|max:255',
    //         'phone'         => 'nullable|string|max:20',
    //         'companyName'   => 'nullable|string|max:255',
    //         'customerGroup' => 'nullable|string|max:255',
    //         'receiveOffers' => 'nullable|boolean',

    //         // Nested Billing Information
    //         'billingInformation' => 'array',
    //         'billingInformation.firstName'      => 'nullable|string|max:255',
    //         'billingInformation.lastName'       => 'nullable|string|max:255',
    //         // 'billingInformation.email'          => 'required|email',
    //         'billingInformation.phone'          => 'nullable|string|max:20',
    //         'billingInformation.companyName'    => 'nullable|string|max:255',
    //         'billingInformation.addressLine1'   => 'nullable|string|max:255',
    //         'billingInformation.addressLine2'   => 'nullable|string|max:255',
    //         'billingInformation.city'           => 'nullable|string|max:100',
    //         'billingInformation.state'          => 'nullable|string|max:100',
    //         'billingInformation.zip'            => 'nullable|string|max:20',
    //         'billingInformation.country'        => 'nullable|string|max:100',
    //         'billingInformation.paymentMethod'  => 'nullable|string|max:100',
    //         'billingInformation.shippingMethod' => 'nullable|string|max:100',

    //         // Order Info
    //         'comments'   => 'nullable|string|max:1000',
    //         'staffNotes' => 'nullable|string|max:1000',

    //         // Product List
    //         'products'               => 'required|array|min:1',
    //         'products.*.productId'   => 'required|exists:products,id',
    //         'products.*.quantity'    => 'required|integer|min:1',
    //     ]);

    //     try {
    //         DB::beginTransaction();
    //         $user = auth('sanctum')->user();

    //         // Step 1: Find or create customer
    //         if (!empty($validated['customerId'])) {
    //             $customer = Customer::where('store_id', $storeId)->findOrFail($validated['customerId']);
    //         } else {
    //             $customer = Customer::create([
    //                 'store_id'              => $storeId,
    //                 'email'                 => $validated['email'],
    //                 'first_name'            => $validated['firstName'],
    //                 'last_name'             => $validated['lastName'],
    //                 'company_name'          => $validated['companyName'] ?? null,
    //                 'phone'                 => $validated['phone'] ?? null,
    //                 'customer_group'        => $validated['customerGroup'] ?? null,
    //                 'receive_review_emails' => $validated['receiveOffers'] ?? false,
    //                 'force_password_reset'  => true,
    //                 'country'               => $validated['billingInformation']['country'] ?? null,
    //                 'state'                 => $validated['billingInformation']['state'] ?? null,
    //             ]);

    //             if (!empty($validated['password'])) {
    //                 User::create([
    //                     'name'        => $validated['firstName'] . ' ' . $validated['lastName'],
    //                     'email'       => $validated['email'],
    //                     'password'    => Hash::make($validated['password']),
    //                     'customer_id' => $customer->id,
    //                     'store_id'    => $storeId,
    //                 ]);

    //             }
    //         }

    //         // Step 2: Save billing information
    //         $b = $validated['billingInformation'] ?? [];
    //         $billing = $this->saveBillingInformation([
    //             'store_id'         => $storeId,
    //             'customer_id'      => $customer?->id,
    //             'user_id'          => $user?->id,
    //             'first_name'       => $b['firstName'] ?? $validated['firstName'],
    //             'last_name'        => $b['lastName'] ?? $validated['lastName'],
    //             'company_name'     => $b['companyName'] ?? null,
    //             // 'email'            => $b['email'],
    //             'phone'            => $b['phone'] ?? null,
    //             'address_line_1'   => $b['addressLine1'] ?? null,
    //             'address_line_2'   => $b['addressLine2'] ?? null,
    //             'city'             => $b['city'] ?? null,
    //             'state'            => $b['state'] ?? null,
    //             'zip'              => $b['zip'] ?? null,
    //             'country'          => $b['country'] ?? null,
    //             'payment_method'   => $b['paymentMethod'],
    //             'shipping_method'  => $b['shippingMethod'],
    //         ], $user, $customer);

    //         // Step 3: Create the order
    //         $order = Order::create([
    //             'store_id'               => $storeId,
    //             'customer_id'            => $customer->id,
    //             'user_id'                => $user->id,
    //             'billing_information_id' => $billing->id,
    //             'order_number'           => 'ORD-' . strtoupper(Str::random(8)),
    //             'status'                 => 'pending',
    //             'is_draft'               => false,
    //             'channel'                => 'admin-panel',
    //             'shipping_cost'          => 0,
    //             'total_amount'           => 0,
    //             'comments'               => $validated['comments'] ?? null,
    //             'staff_notes'            => $validated['staffNotes'] ?? null,
    //         ]);

    //         // Step 4: Add order items & total
    //         $total = 0;
    //         foreach ($validated['products'] as $item) {
    //             $product   = Product::where('store_id', $storeId)->findOrFail($item['productId']);
    //             $qty       = $item['quantity'];
    //             $lineTotal = $product->price * $qty;

    //             OrderItem::create([
    //                 'order_id'   => $order->id,
    //                 'product_id' => $product->id,
    //                 'quantity'   => $qty,
    //                 'price'      => $product->price,
    //                 'total'      => $lineTotal,
    //                 'store_id'   => $storeId,
    //             ]);

    //             $total += $lineTotal;
    //             $product->increment('sold_count', $qty);
    //         }

    //         // Step 5: Finalize order total
    //         $order->update(['total_amount' => $total]);

    //         DB::commit();

    //         return response()->json([
    //             'status'   => true,
    //             'message'  => 'Order placed successfully.',
    //             'customer' => new CustomerResource($customer),
    //             'order'    => new OrderResource($order->load('items.product.images', 'billingInformation')),
    //         ]);
    //     } catch (ModelNotFoundException $e) {
    //         DB::rollBack();
    //         return response()->json([
    //             'status'  => false,
    //             'message' => 'Order failed.',
    //             'error'   => 'One or more selected products could not be found.',
    //         ], 200);
    //     } catch (\Exception $e) {
    //         DB::rollBack();
    //         return response()->json([
    //             'status'  => false,
    //             'message' => 'Order failed.',
    //             'error'   => $e->getMessage(),
    //         ], 500);
    //     }
    // }

    //  public function storeFromDashboard(Request $request)
    // {
    //     $storeId = current_store_id();

    //     $validated = $request->validate([
    //         'customerId' => 'required|exists:customers,id',
    //         'customerGroup' => 'nullable|string|max:255',
    //         'receiveOffers' => 'nullable|boolean',
    //         'comments'      => 'nullable|string|max:1000',
    //         'staffNotes'    => 'nullable|string|max:1000',
    //         'billingInformation' => 'required|array',
    //         'billingInformation.firstName' => 'nullable|string|max:255',
    //         'billingInformation.lastName'  => 'nullable|string|max:255',
    //         'billingInformation.phone'     => 'nullable|string|max:20',
    //         'billingInformation.companyName' => 'nullable|string|max:255',
    //         'billingInformation.addressLine1' => 'nullable|string|max:255',
    //         'billingInformation.addressLine2' => 'nullable|string|max:255',
    //         'billingInformation.city'         => 'nullable|string|max:100',
    //         'billingInformation.state'        => 'nullable|string|max:100',
    //         'billingInformation.zip'          => 'nullable|string|max:20',
    //         'billingInformation.country'      => 'nullable|string|max:100',
    //         'billingInformation.email'        => 'nullable|email',
    //         'billingInformation.paymentMethod' => 'nullable|string',
    //         'billingInformation.shippingMethod' => 'nullable|string',
    //         'paymentMethod' => 'nullable|array',
    //         'paymentMethod.method' => 'nullable|string',
    //         'paymentMethod.cardType' => 'nullable|string',
    //         'paymentMethod.cardholderName' => 'nullable|string',
    //         'paymentMethod.creditCardNo' => 'nullable|string',
    //         'paymentMethod.ccv2Value' => 'nullable|string',
    //         'paymentMethod.expirationMonth' => 'nullable|string',
    //         'paymentMethod.expirationYear' => 'nullable|string',
    //         'paymentMethod.emailInvoice' => 'nullable|boolean',
    //         'products' => 'required|array|min:1',
    //         'products.*.productId' => 'required|exists:products,id',
    //         'products.*.quantity' => 'required|integer|min:1',
    //         'shippingDestinations' => 'nullable|array',
    //         'shippingDestinations.*.address' => 'required|array',
    //         'shippingDestinations.*.products' => 'required|array',
    //         'shippingMethod' => 'nullable|array',
    //         'shippingMethod.provider' => 'nullable|string',
    //         'shippingMethod.cost' => 'nullable|string',
    //         'shippingMethod.method' => 'nullable|string',
    //     ]);

    //     try {
    //         DB::beginTransaction();
    //         $user = auth('sanctum')->user();
    //         $customer = Customer::where('store_id', $storeId)->findOrFail($validated['customerId']);

    //         // Update customer preferences
    //         $customer->update([
    //             'customer_group'        => $validated['customerGroup'] ?? $customer->customer_group,
    //             'receive_review_emails' => $validated['receiveOffers'] ?? $customer->receive_review_emails,
    //         ]);

    //         // Prepare shipping destinations (one per product if not provided)
    //         $shippingDestinations = $validated['shippingDestinations'] ?? collect($validated['products'])->map(function($product, $index) use ($validated) {
    //             return [
    //                 'address' => array_merge($validated['billingInformation'], [
    //                     'lastName' => $validated['billingInformation']['lastName'] . ($index + 1)
    //                 ]),
    //                 'products' => [$product]
    //             ];
    //         })->toArray();

    //         $orders = [];

    //         foreach ($shippingDestinations as $destination) {
    //             $address  = $destination['address'];
    //             $products = $destination['products'];

    //             // Save billing/shipping info per destination
    //             $billing = $this->saveBillingInformation([
    //                 'store_id'        => $storeId,
    //                 'customer_id'     => $customer->id,
    //                 'user_id'         => $user?->id,
    //                 'first_name'      => $address['firstName'] ?? null,
    //                 'last_name'       => $address['lastName'] ?? null,
    //                 'company_name'    => $address['companyName'] ?? null,
    //                 'email'           => $address['email'] ?? null,
    //                 'phone'           => $address['phone'] ?? null,
    //                 'address_line_1'  => $address['addressLine1'] ?? null,
    //                 'address_line_2'  => $address['addressLine2'] ?? null,
    //                 'city'            => $address['city'] ?? null,
    //                 'state'           => $address['state'] ?? null,
    //                 'zip'             => $address['zip'] ?? null,
    //                 'country'         => $address['country'] ?? null,
    //                 'payment_method'  => $validated['paymentMethod']['method'] ?? null,
    //                 'shipping_method' => $address['shippingMethod'] ?? null,
    //             ], $user, $customer);

    //             // Create order per shipping destination with total_amount = 0
    //             $order = Order::create([
    //                 'store_id'               => $storeId,
    //                 'customer_id'            => $customer->id,
    //                 'user_id'                => $user->id,
    //                 'billing_information_id' => $billing->id,
    //                 'order_number'           => 'ORD-' . strtoupper(Str::random(8)),
    //                 'status'                 => 'pending',
    //                 'is_draft'               => false,
    //                 'channel'                => 'admin-panel',
    //                 'shipping_cost'          => (float)($validated['shippingMethod']['cost'] ?? 0),
    //                 'shipping_provider'      => $validated['shippingMethod']['provider'] ?? null,
    //                 'shipping_method'        => $validated['shippingMethod']['method'] ?? null,
    //                 'comments'               => $validated['comments'] ?? null,
    //                 'staff_notes'            => $validated['staffNotes'] ?? null,
    //                 'total_amount'           => 0,
    //             ]);

    //             // Add products
    //             $total = 0;
    //             foreach ($products as $item) {
    //                 $product = Product::where('store_id', $storeId)->findOrFail($item['productId']);
    //                 $qty = $item['quantity'];
    //                 $lineTotal = $product->price * $qty;

    //                 OrderItem::create([
    //                     'order_id'   => $order->id,
    //                     'product_id' => $product->id,
    //                     'quantity'   => $qty,
    //                     'price'      => $product->price,
    //                     'total'      => $lineTotal,
    //                     'store_id'   => $storeId,
    //                 ]);

    //                 $product->increment('sold_count', $qty);
    //                 $total += $lineTotal;
    //             }

    //             $order->update(['total_amount' => $total]);
    //             $orders[] = ['order' => $order, 'destination' => $destination];
    //         }

    //         DB::commit();

    //         // Build response matching payload + full order details
    //         $ordersResponse = [];
    //         foreach ($orders as $entry) {
    //             $order = $entry['order'];
    //             $destination = $entry['destination'];

    //             $ordersResponse[] = [
    //                 "id" => $order->id,
    //                 "orderNumber" => $order->order_number,
    //                 "status" => ucfirst($order->status),
    //                 "shippingCost" => $order->shipping_cost,
    //                 "comments" => $order->comments,
    //                 "staffNotes" => $order->staff_notes,
    //                 "isDraft" => $order->is_draft,
    //                 "totalAmount" => $order->total_amount, // ✅ exact DB value
    //                 "trackingNumber" => $order->tracking_number,
    //                 "carrierCode" => $order->shipping_provider,
    //                 "carrierName" => $order->shipping_provider,
    //                 "shippedAt" => $order->shipped_at,
    //                 "customerId" => $customer->id,
    //                 "customerGroup" => $customer->customer_group,
    //                 "receiveOffers" => $customer->receive_review_emails,
    //                 "customer" => new CustomerResource($customer),
    //                 "billingInformation" => [
    //                     "firstName" => $destination['address']['firstName'] ?? null,
    //                     "lastName" => $destination['address']['lastName'] ?? null,
    //                     "phone" => $destination['address']['phone'] ?? null,
    //                     "companyName" => $destination['address']['companyName'] ?? null,
    //                     "addressLine1" => $destination['address']['addressLine1'] ?? null,
    //                     "addressLine2" => $destination['address']['addressLine2'] ?? null,
    //                     "city" => $destination['address']['city'] ?? null,
    //                     "state" => $destination['address']['state'] ?? null,
    //                     "zip" => $destination['address']['zip'] ?? null,
    //                     "country" => $destination['address']['country'] ?? null,
    //                     "email" => $destination['address']['email'] ?? $customer->email ?? null,
    //                     "paymentMethod" => $order->billingInformation->payment_method ?? null,
    //                     "shippingMethod" => $order->billingInformation->shipping_method ?? null
    //                 ],
    //                 "paymentMethod" => [
    //                     "method" => $validated['paymentMethod']['method'] ?? null,
    //                     "cardType" => $validated['paymentMethod']['cardType'] ?? null,
    //                     "cardholderName" => $validated['paymentMethod']['cardholderName'] ?? null,
    //                     "creditCardNo" => $validated['paymentMethod']['creditCardNo'] ?? null,
    //                     "ccv2Value" => $validated['paymentMethod']['ccv2Value'] ?? null,
    //                     "expirationMonth" => $validated['paymentMethod']['expirationMonth'] ?? null,
    //                     "expirationYear" => $validated['paymentMethod']['expirationYear'] ?? null,
    //                     "emailInvoice" => $validated['paymentMethod']['emailInvoice'] ?? null
    //                 ],
    //                  // ✅ Full product details
    //                 "products" => collect($destination['products'])->map(function($item) use ($storeId) {
    //                     $product = Product::where('store_id', $storeId)->find($item['productId']);
    //                     return $product 
    //                         ? (new ProductResource($product))->additional([
    //                             'quantity' => $item['quantity'],
    //                             'price' => $product->price,
    //                         ])
    //                         : null;
    //                 })->filter()->values(),
    //                 "shippingDestinations" => [
    //                     [
    //                         "address" => $destination['address'],
    //                         "products" => $destination['products']
    //                     ]
    //                 ],
    //                 "shippingMethod" => [
    //                     "provider" => $order->shipping_provider,
    //                     "cost" => $order->shipping_cost,
    //                     "method" => $order->shipping_method
    //                 ]
    //             ];
    //         }

    //         return response()->json([
    //             'status' => true,
    //             'message' => 'Orders placed successfully.',
    //             'orders' => $ordersResponse
    //         ]);

    //     } catch (ModelNotFoundException $e) {
    //         DB::rollBack();
    //         return response()->json([
    //             'status'  => false,
    //             'message' => 'Order failed.',
    //             'error'   => 'One or more selected products could not be found.',
    //         ], 200);
    //     } catch (\Exception $e) {
    //         DB::rollBack();
    //         return response()->json([
    //             'status'  => false,
    //             'message' => 'Order failed.',
    //             'error'   => $e->getMessage(),
    //         ], 500);
    //     }
    // }


    public function storeFromDashboard(Request $request)
    {
        $destinations = $request->input('shippingDestinations');
        if (is_array($destinations) && count($destinations) > 1) {
            return $this->withManualDiscountSession($request, fn (?\App\Models\PendingManualDiscount $discountSession) => $this->storeDashboardDestinations($request, $discountSession));
        }

        return $this->withManualDiscountSession($request, fn (?\App\Models\PendingManualDiscount $discountSession) => $this->storeFromDashboardOrder($request, $discountSession));
    }

    /**
     * "New multiple address": one Add order request shipped to several
     * addresses. As everywhere in this application, each address becomes its
     * own order (own shipping, shipments and status); all are created or none.
     * Each shippingDestinations entry: address, products and, optionally, its
     * own shippingMethod, methodId, serviceType and destination.
     */
    private function storeDashboardDestinations(Request $request, ?\App\Models\PendingManualDiscount $discountSession)
    {
        $refuse = fn (string $field, string $message) => response()->json([
            'status' => false, 'message' => $message, 'errors' => [$field => [$message]],
        ], 422);

        $check = validator($request->all(), [
            'shippingDestinations'                         => 'required|array|max:50',
            'shippingDestinations.*.address'               => 'required|array',
            'shippingDestinations.*.address.addressLine1'  => 'required|string|max:255',
            'shippingDestinations.*.address.city'          => 'required|string|max:255',
            'shippingDestinations.*.address.country'       => 'required|string|max:255',
            'shippingDestinations.*.products'              => 'required|array|min:1',
            'shippingDestinations.*.products.*.productId'  => 'required|integer',
            'shippingDestinations.*.products.*.quantity'   => 'required|integer|min:1',
            'products'                                     => 'nullable|array',
        ]);
        if ($check->fails()) {
            return response()->json(['status' => false, 'message' => $check->errors()->first(), 'errors' => $check->errors()], 422);
        }
        if ($request->boolean('isDraft')) {
            return $refuse('shippingDestinations', 'A draft order can only ship to one address.');
        }
        $method = strtolower(trim((string) $request->input('paymentMethod.method')));
        if (!self::isDashboardManualPayment($method) && $this->dashboardOfflineMethodCode((int) current_store_id(), $method) === null) {
            return $refuse('paymentMethod.method', 'An order shipped to several addresses takes a manual or offline payment. Card payments need one order per address.');
        }
        if ($request->filled('coupon.id')) {
            $type = CouponCode::query()->where('store_id', current_store_id())->whereKey($request->input('coupon.id'))->value('discountType');
            if (in_array($type, ['per_total_discount', 'shipping_discount'], true)) {
                return $refuse('coupon', 'A fixed amount coupon cannot be used on an order shipped to several addresses.');
            }
        }

        // Every unit of the order goes to exactly one address.
        $destinations = array_values($request->input('shippingDestinations'));
        $lines = collect($request->input('products', []))->keyBy(fn ($line) => (int) ($line['productId'] ?? $line['product_id'] ?? 0));
        if ($lines->isNotEmpty()) {
            $assigned = collect($destinations)->flatMap(fn ($destination) => $destination['products'])
                ->groupBy(fn ($line) => (int) $line['productId'])->map(fn ($group) => (int) $group->sum('quantity'));
            $ordered = collect($request->input('products'))->groupBy(fn ($line) => (int) ($line['productId'] ?? $line['product_id'] ?? 0))->map(fn ($group) => (int) $group->sum('quantity'));
            if ($assigned->sortKeys()->all() != $ordered->sortKeys()->all()) {
                return $refuse('shippingDestinations', 'The quantities of the addresses do not add up to the ordered products.');
            }
        }

        \App\Services\Catalog\PriceContext::forCustomer(Customer::where('store_id', current_store_id())->find((int) $request->input('customerId')));
        // The manual discount is shared by merchandise value, so the order as
        // a whole gets it once.
        $pricingQuantities = \App\Services\ProductPricing::quantities(collect($destinations)->flatMap(fn ($d) => $d['products']));
        $catalog = Product::where('store_id', current_store_id())->whereIn('id', collect($destinations)->flatMap(fn ($d) => array_column($d['products'], 'productId')))->get()
            ->mapWithKeys(fn ($product) => [$product->id => \App\Services\ProductPricing::unitPrice($product, $pricingQuantities[(int) $product->id] ?? 1)]);
        foreach ($destinations as $index => $destination) {
            foreach ($destination['products'] as $lineIndex => $line) {
                $price = $line['price'] ?? $lines->get((int) $line['productId'])['price'] ?? null;
                if ($price !== null) {
                    $destinations[$index]['products'][$lineIndex]['price'] = $price;
                }
                $destinations[$index]['value'] = ($destinations[$index]['value'] ?? 0)
                    + (float) ($price ?? $catalog[$line['productId']] ?? 0) * (int) $line['quantity'];
            }
        }
        $orderValue = array_sum(array_column($destinations, 'value'));
        $discountLeft = $discountSession ? (float) $discountSession->discount_amount : 0.0;

        $emailInvoice = (bool) ($request->input('paymentMethod.emailInvoice') ?? $request->input('emailInvoice') ?? true);
        $requestKey = trim((string) $request->header('Idempotency-Key')) ?: \App\Services\OfflineCheckoutIdempotency::requestHash($request->except(['sessionToken']));
        $lastOrderId = (int) Order::withTrashed()->max('id');
        $orders = [];

        DB::beginTransaction();
        try {
            foreach ($destinations as $index => $destination) {
                $part = null;
                if ($discountSession) {
                    $share = $index === count($destinations) - 1 || $orderValue <= 0
                        ? $discountLeft
                        : round((float) $discountSession->discount_amount * $destination['value'] / $orderValue, 2);
                    $share = min($share, $discountLeft);
                    $discountLeft = round($discountLeft - $share, 6);
                    $part = clone $discountSession; // never saved
                    $part->discount_amount = $share;
                }

                $input = array_merge($request->except(['shippingDestinations', 'sessionToken', 'amount']), array_filter([
                    'products'           => $destination['products'],
                    'billingInformation' => $destination['address'],
                    'shippingMethod'     => $destination['shippingMethod'] ?? null,
                    'methodId'           => $destination['methodId'] ?? null,
                    'serviceType'        => $destination['serviceType'] ?? null,
                    'destination'        => $destination['destination'] ?? null,
                ], fn ($value) => $value !== null));
                // Confirmations are sent once every order is saved.
                $input['paymentMethod']['emailInvoice'] = false;

                $sub = $request->duplicate([], $input);
                $sub->headers->replace($request->headers->all());
                $sub->headers->set('Content-Type', 'application/json');
                $sub->setJson(new \Symfony\Component\HttpFoundation\InputBag($input));
                $sub->headers->set('Idempotency-Key', $requestKey . ':' . $index);

                $response = $this->storeFromDashboardOrder($sub, $part);
                $data = $response->getData(true);
                if ($response->getStatusCode() >= 300 || ($data['status'] ?? false) !== true) {
                    DB::rollBack();
                    $data['message'] = 'Address ' . ($index + 1) . ': ' . ($data['message'] ?? 'The order could not be placed.');

                    return response()->json($data, max(400, $response->getStatusCode()));
                }
                $orders[] = Order::where('store_id', current_store_id())->whereOrderNumber($data['data']['orderNumber'])->firstOrFail();
            }

            $numbers = array_map(fn ($order) => $order->order_number, $orders);
            $new = array_filter($orders, fn ($order) => $order->id > $lastOrderId);
            foreach ($new as $order) {
                $order->update(['email_invoice' => $emailInvoice]);
                OrderTimeline::addEvent($order->id, $order->store_id, 'multi_address', 'Part of an order shipped to several addresses', [
                    'orders' => implode(', ', array_map(fn ($number) => '#' . $number, $numbers)),
                ], 'dot');
            }
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Multiple address order failed', ['store_id' => current_store_id(), 'error' => $e->getMessage()]);

            return response()->json(['status' => false, 'message' => 'Order creation failed.'], 500);
        }

        foreach ($orders as $order) {
            $order->load('items.product.images', 'items.product.brand', 'billingInformation', 'customer');
        }
        foreach ($emailInvoice ? $new : [] as $order) {
            app(\App\Services\DashboardOrderEmail::class)->sendOrderPlaced(
                $order,
                $order->customer,
                (int) $order->store_id,
                $order->billing_address['email'] ?? $order->customer?->email,
                ['user_id' => auth('sanctum')->id(), 'customer_type' => 'registered', 'email' => $order->customer?->email],
                'DASHBOARD ORDER EMAIL FAILED'
            );
        }

        return response()->json([
            'status'  => true,
            'message' => 'Order placed successfully.',
            // The first order, as a single address answers, and all of them.
            'data'    => new OrderResource($orders[0]),
            'orders'  => OrderResource::collection(collect($orders)),
        ]);
    }

    private function storeFromDashboardOrder(Request $request, ?\App\Models\PendingManualDiscount $discountSession)
    {
        $storeId = current_store_id();
        if (!$storeId) {
            return response()->json(['status' => false, 'message' => 'Store not selected'], 400);
        }

        try {
            $validated = $request->validate([
                'customerId'   => 'required|exists:customers,id',
                'customerGroup' => 'nullable|string|max:255',
                // Resubmission after 3D Secure for a requires_action response.
                'paymentIntentId' => 'nullable|string|starts_with:pi_|max:255',
                'isDraft'      => 'nullable|boolean',
                'deviceType'   => 'nullable|string|max:1000',
                'comments'     => 'nullable|string|max:1000',
                'staffNotes'   => 'nullable|string|max:1000',
                'billingSame'  => 'nullable|boolean',
                'isSaveAddressForBilling'  => 'nullable|boolean',
                'isSaveAddressForShipping' => 'nullable|boolean',
                'newsletter'   => 'nullable|boolean',
                'receiveOffers' => 'nullable|boolean',
                'userType'     => 'nullable|string|max:50',
                'coupon'       => 'nullable|array',
                'coupon.id'    => 'required_with:coupon|integer',
                'coupon.couponCode' => 'required_with:coupon|string',
                'couponCode'   => 'nullable|string|max:255',
                'discountAmount' => 'nullable|numeric',
                'manualDiscount' => 'nullable|numeric|min:0',
                'amount'       => 'nullable|integer',
                'ipAddress'    => 'nullable|string|max:45',
                'orderPlaceCountry' => 'nullable|string|max:45',
                'emailInvoice' => 'nullable|boolean',

                'selectedCurrency' => 'nullable|array',
                'selectedCurrency.id' => 'nullable|integer',
                'selectedCurrency.code' => 'nullable|string|size:3',
                'selectedCurrency.symbol' => 'nullable|string|max:10',
                'selectedCurrency.exchangeRate' => 'nullable|numeric',

                'method_id'    => 'nullable|integer',
                'methodId'     => 'nullable|integer|min:1',
                'service_type' => 'nullable|string',
                'serviceType'  => 'nullable|string|max:255',
                'destination'  => 'nullable|array',
                'destination.country_code' => 'nullable|string|size:2',
                'destination.countryCode'  => 'nullable|string|size:2',
                'destination.state'        => 'nullable|string',
                'destination.city'         => 'nullable|string',
                'destination.postal_code'  => 'nullable|string',
                'destination.postalCode'   => 'nullable|string|max:50',

                'billingAddress' => 'nullable|array',
                'billingAddress.firstName'    => 'nullable|string',
                'billingAddress.lastName'     => 'nullable|string',
                'billingAddress.name'         => 'nullable|string',
                'billingAddress.email'        => 'nullable|email',
                'billingAddress.phone'        => 'nullable|string',
                'billingAddress.companyName'  => 'nullable|string',
                'billingAddress.addressLine1' => 'nullable|string',
                'billingAddress.addressLine2' => 'nullable|string',
                'billingAddress.city'         => 'nullable|string',
                'billingAddress.state'        => 'nullable|string',
                'billingAddress.zip'          => 'nullable|string',
                'billingAddress.country'      => 'nullable|string',
                'billingAddress.saveToAddressBook' => 'nullable|boolean',

                'billingInformation' => 'nullable|array',
                'billingInformation.firstName'    => 'nullable|string',
                'billingInformation.lastName'     => 'nullable|string',
                'billingInformation.email'        => 'nullable|email',
                'billingInformation.phone'        => 'nullable|string',
                'billingInformation.companyName'  => 'nullable|string',
                'billingInformation.addressLine1' => 'nullable|string',
                'billingInformation.addressLine2' => 'nullable|string',
                'billingInformation.city'         => 'nullable|string',
                'billingInformation.state'        => 'nullable|string',
                'billingInformation.zip'          => 'nullable|string',
                'billingInformation.country'      => 'nullable|string',
                'billingInformation.saveToAddressBook' => 'nullable|boolean',

                'paymentMethod' => 'required_unless:isDraft,true,1|array',
                'paymentMethod.method'           => 'required_unless:isDraft,true,1|string',
                'paymentMethod.paymentMethodId'  => 'nullable|string',
                'paymentMethod.cardholderName'   => 'nullable|string',
                'paymentMethod.creditCardNo'     => 'nullable|string',
                'paymentMethod.ccv2Value'        => 'nullable|string',
                'paymentMethod.expirationMonth'  => 'nullable|string',
                'paymentMethod.expirationYear'   => 'nullable|string',
                'paymentMethod.cardType'         => 'nullable|string',
                'paymentMethod.emailInvoice'     => 'nullable|boolean',
                // Manual payment: optional staff description.
                'paymentMethod.description'      => 'nullable|string|max:1000',

                'products'              => 'required|array|min:1',
                'products.*.productId'  => 'required_without:products.*.product_id|integer|exists:products,id',
                'products.*.product_id' => 'required_without:products.*.productId|integer|exists:products,id',
                'products.*.quantity'   => 'required|integer|min:1',
                'products.*.price'      => 'nullable|numeric|min:0',

                'shippingDestinations'  => 'nullable|array',
                'shippingMethod'        => 'nullable|array',
                'shippingMethod.provider' => 'nullable|string',
                'shippingMethod.method'   => 'nullable',
                'shippingMethod.cost'     => 'nullable',
                'shippingMethod.data'     => 'nullable',
                // Custom shipping (shippingMethod.method "custom"): the
                // staff-entered method name.
                'shippingMethod.name'     => 'nullable|string|max:255',
                'shippingMethod.type'     => 'nullable|string|max:50',
            ]);

            // Same shipping inputs as order-calculate: methodId / serviceType
            // and a camelCase destination (countryCode, postalCode) are
            // accepted next to the snake_case keys and normalized, so the
            // order quotes the same server rate the calculation did (without
            // this a camelCase request was quoted with no shipping).
            $validated['method_id'] = $validated['method_id'] ?? $validated['methodId'] ?? null;
            $validated['service_type'] = $validated['service_type'] ?? $validated['serviceType'] ?? null;
            if (isset($validated['destination']) && is_array($validated['destination'])) {
                $validated['destination'] = \App\Support\CheckoutDestination::normalize($validated['destination']);
            }

            // "Custom" (staff name and cost) or "None" shipping: no
            // configured method is quoted.
            $shippingOption = $this->dashboardShippingOption($validated['shippingMethod'] ?? null);
            if ($shippingOption instanceof \Illuminate\Http\JsonResponse) {
                return $shippingOption;
            }

            $isDraft = (bool) ($validated['isDraft'] ?? false);
            $rawMethod = strtolower((string) ($validated['paymentMethod']['method'] ?? ''));
            $isCard = in_array($rawMethod, [
                'stripe',
                'credit_card',
                'card',
                'credit card',
                'credit card (via stripe)',
            ], true);

            $paymentMethodId = $validated['paymentMethod']['paymentMethodId'] ?? null;
            // Connect mode: the card must be created on the currency's account,
            // which is only known once the currency is resolved below.
            $createServerPaymentMethod = false;

            if (!$isDraft && $isCard && empty($paymentMethodId)) {
                $cardErrors = $this->validateStripeCard($validated['paymentMethod']);
                if (!empty($cardErrors)) {
                    return response()->json([
                        'status'  => false,
                        'message' => collect($cardErrors)->flatten()->first(),
                        'errors'  => $cardErrors,
                    ], 422);
                }

                $createServerPaymentMethod = \App\Services\StripeConnectAccountResolver::connectEnabled();
            }

            if (!$isDraft && $isCard && empty($paymentMethodId) && !$createServerPaymentMethod) {
                $stripeResult = $this->createStripePaymentMethod($validated['paymentMethod']);
                if (!$stripeResult['ok']) {
                    return response()->json([
                        'status'  => false,
                        'message' => $stripeResult['message'],
                        'errors'  => $stripeResult['errors'] ?? null,
                    ], 422);
                }
                $paymentMethodId = $stripeResult['payment_method_id'];
            }

            $validated['paymentMethod']['paymentMethodId'] = $paymentMethodId;
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'status'  => false,
                'message' => collect($e->errors())->flatten()->first(),
                'errors'  => $e->errors(),
            ], 422);
        }

        try {
            DB::beginTransaction();

            $user = auth('sanctum')->user();

            // Currency
            $currencyId = $request->input('selectedCurrency.id');
            if ($currencyId) {
                $currency = \App\Models\Currency::where('store_id', $storeId)
                    ->where('id', $currencyId)
                    ->where('enabled', true)
                    ->first();
                if (!$currency) {
                    DB::rollBack();
                    return response()->json(['status' => false, 'message' => 'Currency not found'], 404);
                }
                // A placed order is priced as order-calculate prices it: a
                // display-only selection is charged in the store default
                // currency, at the store's authoritative rate (the default
                // currency is always 1). Drafts are unchanged.
                if (!$isDraft) {
                    $chargeCurrency = $this->resolveChargeCurrency($storeId, $currency);
                    if ($chargeCurrency instanceof \Illuminate\Http\JsonResponse) {
                        DB::rollBack();
                        return $chargeCurrency;
                    }
                    $currency = $chargeCurrency;
                    try {
                        $exchangeRate = (float) app(\App\Services\CurrencyConverter::class)->rate($currency);
                    } catch (\InvalidArgumentException $invalidRate) {
                        DB::rollBack();
                        return response()->json(['status' => false, 'message' => 'The selected currency has no valid exchange rate.'], 422);
                    }
                } else {
                    $exchangeRate = (float) $currency->exchange_rate;
                }
                $currencyCode   = $currency->code;
                $currencySymbol = $currency->symbol;
            } else {
                $currencyCode   = strtoupper($request->input('selectedCurrency.code', 'USD'));
                $currencySymbol = $request->input('selectedCurrency.symbol', '$');
                $exchangeRate   = (float) $request->input('selectedCurrency.exchangeRate', 1);
            }
            // Coupon currency check: only a currency the request names; else
            // the store default currency (CouponDiscountCalculator).
            $couponCurrencyCode = ($currencyId || $request->filled('selectedCurrency.code')) ? $currencyCode : null;

            // Payment method of a placed order: offered by this store for
            // this currency (drafts take no payment and are not checked).
            $paymentChoice = null;
            if (!$isDraft) {
                $paymentChoice = $this->dashboardPaymentChoice((int) $storeId, (string) ($validated['paymentMethod']['method'] ?? ''), $isCard, $currency ?? null, (string) $currencyCode);
                if ($paymentChoice instanceof \Illuminate\Http\JsonResponse) {
                    DB::rollBack();
                    return $paymentChoice;
                }
            }
            // The resolved payment method code (never its label): only
            // manual_payment creates an order awaiting fulfillment.
            $isManualPayment = ($paymentChoice['code'] ?? null) === self::DASHBOARD_MANUAL_PAYMENT;
            $isOfflinePayment = ($paymentChoice['kind'] ?? null) === 'offline';
            // paymentMethod.emailInvoice (the payment step), else the
            // top-level emailInvoice, else on.
            $emailInvoice = (bool) ($validated['paymentMethod']['emailInvoice'] ?? $validated['emailInvoice'] ?? true);

            // Coupon
            $discount = 0;
            $couponCode = $validated['couponCode'] ?? null;
            if (!empty($validated['coupon'])) {
                $coupon = \App\Models\CouponCode::where('store_id', $storeId)
                    ->where('id', $validated['coupon']['id'])
                    ->where('couponCode', $validated['coupon']['couponCode'])
                    ->where('enabled', true)
                    ->first();
                if (!$coupon) {
                    DB::rollBack();
                    return response()->json(['status' => false, 'message' => 'Invalid coupon'], 404);
                }
                $discount = (float) $coupon->discountAmount;
                $couponCode = $coupon->couponCode;
            } else {
                $discount = (float) ($validated['discountAmount'] ?? 0);
            }

            $convertedDiscount = round($discount * $exchangeRate, 6);
            // The manual discount of the claimed session (order-calculate
            // type "dashboard"), in this order's currency. A manualDiscount
            // in the request is not used.
            $manualDiscount = $this->sessionManualDiscount($discountSession, (int) $storeId, $currency ?? null, (string) $currencyCode, (float) $exchangeRate);
            $convertedManualDiscount = $manualDiscount;

            $customer = Customer::where('store_id', $storeId)->findOrFail($validated['customerId']);
            \App\Services\Catalog\PriceContext::forCustomer($customer);
            if ($problem = $this->optionsProblem((int) $storeId, $validated['products'])) {
                return $problem;
            }
            $customerUser = $customer->user;

            if (!$customerUser) {
                DB::rollBack();
                return response()->json(['status' => false, 'message' => 'Selected customer is not associated with a user account.'], 422);
            }

            // The group chosen on Add order (saved with the order, or not at all).
            if (!empty($validated['customerGroup']) && $validated['customerGroup'] !== $customer->customer_group) {
                $customer->update(['customer_group' => $validated['customerGroup']]);
            }

            $formAddress  = $validated['billingAddress'] ?? [];
            $billingInput = $validated['billingInformation'] ?? [];

            $shippingInfo = [
                'firstName'    => $billingInput['firstName'] ?? $formAddress['firstName'] ?? $customer->first_name ?? null,
                'lastName'     => $billingInput['lastName'] ?? $formAddress['lastName'] ?? $customer->last_name ?? null,
                'email'        => $billingInput['email'] ?? $formAddress['email'] ?? $customer->email ?? null,
                'phone'        => $billingInput['phone'] ?? $formAddress['phone'] ?? $customer->phone ?? null,
                'companyName'  => $billingInput['companyName'] ?? $formAddress['companyName'] ?? $customer->company_name ?? null,
                'addressLine1' => $billingInput['addressLine1'] ?? $customer->address ?? $customer->address_line_1 ?? null,
                'addressLine2' => $billingInput['addressLine2'] ?? $customer->address_line_2 ?? null,
                'city'         => $billingInput['city'] ?? $customer->city ?? null,
                'state'        => $billingInput['state'] ?? $customer->state ?? null,
                'zip'          => $billingInput['zip'] ?? $customer->zip ?? null,
                'country'      => $billingInput['country'] ?? $customer->country ?? null,
            ];

            $billingInfo = [
                'firstName'    => $formAddress['firstName'] ?? $customer->first_name ?? null,
                'lastName'     => $formAddress['lastName'] ?? $customer->last_name ?? null,
                'name'         => $formAddress['name'] ?? null,
                'email'        => $formAddress['email'] ?? $customer->email ?? null,
                'phone'        => $formAddress['phone'] ?? $customer->phone ?? null,
                'companyName'  => $formAddress['companyName'] ?? $customer->company_name ?? null,
                'addressLine1' => $formAddress['addressLine1'] ?? null,
                'addressLine2' => $formAddress['addressLine2'] ?? null,
                'city'         => $formAddress['city'] ?? null,
                'state'        => $formAddress['state'] ?? null,
                'zip'          => $formAddress['zip'] ?? null,
                'country'      => $formAddress['country'] ?? null,
            ];

            $comments     = $validated['comments'] ?? $billingInput['comments'] ?? null;
            $staffNotes   = $validated['staffNotes'] ?? $billingInput['staffNotes'] ?? null;
            $saveBilling  = (bool) ($validated['isSaveAddressForBilling'] ?? $formAddress['saveToAddressBook'] ?? false);
            $saveShipping = (bool) ($validated['isSaveAddressForShipping'] ?? $billingInput['saveToAddressBook'] ?? false);

            // Precision of the order currency (this store's setting for the code).
            $lineDecimals = app(\App\Services\CurrencyPrecision::class)->decimals($storeId, $currencyCode);
            $pricingQuantities = \App\Services\ProductPricing::quantities($validated['products']);
            $products = collect($validated['products'])->map(function ($item) use ($storeId, $exchangeRate, $lineDecimals, $pricingQuantities) {
                $productId = $item['product_id'] ?? $item['productId'];
                $hasPrice  = array_key_exists('price', $item) && $item['price'] !== null && $item['price'] !== '';
                if ($hasPrice) {
                    // Staff-set price, at the order currency's precision (as order-calculate prices it).
                    $price = round((float) $item['price'], $lineDecimals);
                } else {
                    $basePrice = \App\Services\ProductPricing::unitPrice(Product::where('store_id', $storeId)->findOrFail($productId), $pricingQuantities[(int) $productId] ?? 1);
                    $price = round($basePrice * $exchangeRate, $lineDecimals);
                }
                return [
                    'product_id' => $productId,
                    'quantity'   => (int) $item['quantity'],
                    'price'      => $price,
                ];
            })->all();

            $cartTotal = 0;
            foreach ($products as $item) {
                Product::where('store_id', $storeId)->findOrFail($item['product_id']);
                $cartTotal += $item['price'] * $item['quantity'];
            }

            // Automatic promotions, as order-calculate applies them.
            $promotionOptions = ['hasCoupon' => !empty($validated['coupon']) && !empty($coupon), 'userId' => $customerUser->id, 'email' => $customer->email];
            $promotionBase = $this->dashboardPromotions((int) $storeId, $currency ?? null, (float) $exchangeRate, $products, [], $promotionOptions)->itemDiscount / ((float) $exchangeRate ?: 1.0);

            // Shipping match
            $shippingMethod = $validated['shippingMethod'] ?? $request->input('shippingMethod', []);
            $shippingCost = 0;
            $shippingProvider = null;
            $shippingData = null;

            if (!$shippingOption && !empty($validated['method_id']) && !empty($validated['destination'])) {
                // Server-side package with the product shipping rules, priced as
                // order-calculate and get-shipping-rates price it (an optional
                // staff `price`, else the catalog price). The merchandise discount
                // is the coupon item discount plus the manual discount (order currency).
                try {
                    $packageInfo = app(\App\Services\Shipping\ShippingPackageBuilder::class)->build(
                        (int) $storeId,
                        \App\Services\Shipping\ShippingPackageBuilder::dashboardLines($validated['products'], (float) $exchangeRate),
                        $this->shippingMerchandiseDiscount(
                            $coupon ?? null,
                            $this->couponItems($products),
                            ['exchangeRate' => $exchangeRate, 'currencyCode' => $couponCurrencyCode, 'manualDiscount' => (float) $manualDiscount, 'userId' => $customerUser->id, 'countryCode' => $validated['destination']['country_code'] ?? null, 'state' => $validated['destination']['state'] ?? null, 'postalCode' => $validated['destination']['postal_code'] ?? null, 'shippingMethodId' => $validated['method_id'] ?? null],
                            (float) $exchangeRate,
                            (float) $manualDiscount / ((float) $exchangeRate > 0 ? (float) $exchangeRate : 1.0) + $promotionBase
                        ),
                        true
                    );
                } catch (\RuntimeException $e) {
                    DB::rollBack();
                    return response()->json(['status' => false, 'message' => $e->getMessage()], 422);
                }
                $shippingRateService = app(\App\Services\FedEx\ShippingRateService::class);
                $ratesResponse = $shippingRateService->getCheckoutShippingRates(
                    $validated['destination'],
                    $packageInfo,
                    $storeId,
                    null,
                    $currencyCode,
                    // Only the selected method (and FedEx service), as
                    // order-calculate quotes it: another method's failure
                    // can never remove this one's rate.
                    (int) $validated['method_id'],
                    !empty($validated['service_type']) ? (string) $validated['service_type'] : null
                );
                $rates = $ratesResponse['rates'] ?? [];
                $matchedRate = null;
                foreach ($rates as $rate) {
                    if ((int) $rate['method_id'] === (int) $validated['method_id']) {
                        if (empty($validated['service_type']) || ($rate['service_type'] ?? '') === $validated['service_type']) {
                            $matchedRate = $rate;
                            break;
                        }
                    }
                }
                if ($matchedRate) {
                    $shippingCost = (float) $matchedRate['total_charge'];
                    $shippingProvider = $matchedRate['service_type'] ?? null;
                    $shippingData = $matchedRate['display_name'] ?? $shippingProvider;
                } elseif (!$isDraft) {
                    // A placed order is never charged without its selected
                    // shipping (as order-calculate refuses it); a missing rate
                    // used to become shipping 0 and an amount mismatch.
                    DB::rollBack();
                    return response()->json([
                        'status'  => false,
                        'message' => ($ratesResponse['code'] ?? null) === 'SHIPPING_CURRENCY_CONVERSION_FAILED'
                            ? 'Shipping rates could not be converted to the selected currency.'
                            : 'The selected shipping method is not available for this destination.',
                    ], 422);
                }
            }

            // Custom shipping: the staff-entered cost (once, in the order
            // currency); None: no shipping. The client's shippingMethod cost is
            // otherwise used only when no server rate was matched; a matched
            // free (0) quote is kept.
            if ($shippingOption) {
                $shippingCost = round($shippingOption['cost'], $lineDecimals);
                $shippingProvider = $shippingOption['type'];
                $shippingData = $shippingOption['name'];
            } elseif (empty($matchedRate) && $shippingCost == 0) {
                $shippingCost = (float) ($shippingMethod['cost'] ?? $shippingMethod['total_charge'] ?? 0);
                $shippingProvider = $shippingMethod['provider'] ?? $shippingMethod['method'] ?? $shippingMethod['display_name'] ?? null;
                $shippingData = $shippingMethod['data'] ?? $shippingMethod['display_name'] ?? $shippingMethod['method'] ?? $shippingProvider;
            }

            $promotions = $this->dashboardPromotions((int) $storeId, $currency ?? null, (float) $exchangeRate, $products, $this->promotionShipments(
                ['method_id' => $validated['method_id'] ?? null, 'destination' => ($validated['destination'] ?? null) ?: array_filter(['country_code' => \App\Services\CouponDiscountCalculator::countryCode($shippingInfo['country'] ?? null), 'state' => $shippingInfo['state'] ?? null, 'postal_code' => $shippingInfo['zip'] ?? null])],
                (float) $shippingCost, $shippingOption ? null : ($matchedRate ?? null)
            ), $promotionOptions);

            // Coupon: discount only on the coupon's products/categories, by its type.
            if (!empty($validated['coupon']) && !empty($coupon)) {
                $couponResult = app(\App\Services\CouponDiscountCalculator::class)->calculate($coupon, $this->couponItemsAfterPromotions((int) $storeId, $products, $promotions), [
                    'shippingCost'     => max(0.0, (float) $shippingCost - $promotions->shippingDiscount),
                    'handlingFee'      => $this->separateHandlingFee($shippingOption ? null : ($matchedRate ?? null)),
                    'exchangeRate'     => $exchangeRate,
                    'currencyCode'     => $couponCurrencyCode,
                    'manualDiscount'   => $manualDiscount + $promotions->discount(),
                    'userId'           => $customerUser->id,
                    'email'            => $billingInfo['email'] ?? $customer->email,
                    'countryCode'      => $validated['destination']['country_code'] ?? \App\Services\CouponDiscountCalculator::countryCode($shippingInfo['country'] ?? null),
                    'state'            => $validated['destination']['state'] ?? ($shippingInfo['state'] ?? null),
                    'postalCode'       => $validated['destination']['postal_code'] ?? ($shippingInfo['zip'] ?? null),
                    'shippingMethodId' => $validated['method_id'] ?? null,
                ]);
                if (!$couponResult['valid']) {
                    DB::rollBack();
                    return response()->json(['status' => false, 'message' => $couponResult['message']], 422);
                }
                $convertedDiscount = $couponResult['discount'];
            }

            // The manual discount never exceeds the merchandise left after the
            // coupon's item discount (as the order-calculate preview caps it).
            $appliedManualDiscount = round(min(max(0.0, (float) $manualDiscount), max(0.0, $cartTotal - $promotions->itemDiscount - (float) (isset($couponResult) ? ($couponResult['itemDiscount'] ?? 0) : 0))), $lineDecimals);
            $totalAmount = $cartTotal + $shippingCost - $promotions->discount() - $convertedDiscount - $appliedManualDiscount;
            if ($totalAmount < 0) $totalAmount = 0;
            // Order currency precision; a card charge is capped at the
            // provider's minor unit so the stored total equals the charge.
            $cardDecimals = min($lineDecimals, \App\Services\CurrencyConverter::providerExponent($currencyCode));
            $totalAmount = round($totalAmount, $isCard && !$isDraft ? $cardDecimals : $lineDecimals);

            // Amount verification (provider minor units: cents, yen, ...)
            $frontendAmount = (int) $request->input('amount', 0);
            if ($frontendAmount > 0) {
                $calculatedCents = app(\App\Services\CurrencyConverter::class)->toMinorUnits(round($totalAmount, $cardDecimals), $currencyCode);
                if (abs($calculatedCents - $frontendAmount) > 1) {
                    DB::rollBack();
                    return response()->json([
                        'status'     => false,
                        'message'    => 'Amount mismatch. Order cannot be placed.',
                        'calculated' => $calculatedCents,
                        'received'   => $frontendAmount,
                    ], 422);
                }
            }

            $displayPaymentMethod = $isCard ? 'Credit Card (Via Stripe)' : ($isManualPayment ? 'Manual payment' : ($validated['paymentMethod']['method'] ?? 'N/A'));
            if ($isOfflinePayment) {
                // The store's configured name of the offline method, not its code.
                $displayPaymentMethod = app(\App\Services\PaymentMethodLabels::class)->offlineName((int) $storeId, $paymentChoice['code']) ?? $displayPaymentMethod;
            }

            // A placed order paid without a gateway (manual, bank deposit,
            // cash on delivery, ...) has no PaymentIntent to deduplicate on:
            // a retried or double-submitted request returns the order already
            // placed (and sends no second invoice). Card orders are
            // deduplicated by their PaymentIntent below.
            $offlineIdempotency = null;
            $offlineScope = null;
            $offlineRequestHash = null;
            if (!$isDraft && !$isCard && $user) {
                $offlineIdempotency = app(\App\Services\OfflineCheckoutIdempotency::class);
                $offlineRequestHash = \App\Services\OfflineCheckoutIdempotency::requestHash([
                    'endpoint' => 'existing-customer',
                    'customerId' => (int) $customer->id,
                    'amount' => round((float) $totalAmount, $lineDecimals),
                    'currency' => strtoupper((string) $currencyCode),
                    'method' => $paymentChoice['code'] ?? null,
                    'products' => collect($validated['products'])->map(fn ($p) => [(int) ($p['productId'] ?? $p['product_id'] ?? 0), (int) $p['quantity'], $p['price'] ?? null])->all(),
                    'shipping' => [$validated['method_id'] ?? null, $validated['service_type'] ?? null],
                ]);
                $offlineScope = $offlineIdempotency->dashboardScope($request, (int) $user->id, $offlineRequestHash);
                $offlineIdempotency->releaseExpired((int) $storeId, $offlineScope);
                if (!$offlineIdempotency->claim((int) $storeId, $offlineScope, $offlineRequestHash)) {
                    DB::rollBack();
                    return $this->dashboardOrderReplay((int) $storeId, $offlineIdempotency->existing((int) $storeId, $offlineScope), $offlineRequestHash, false);
                }
            }

            $intent = null;
            $riskData = ['risk_score' => null, 'risk_level' => null];

            if (!$isDraft && ($paymentMethodId || $createServerPaymentMethod)) {
                try {
                    $stripeOptions = app(\App\Services\StripeConnectAccountResolver::class)
                        ->optionsForRequest($request, true, $currencyCode);
                } catch (\App\Exceptions\StripeAccountUnavailableException $unavailable) {
                    DB::rollBack();
                    return response()->json(['status' => false, 'message' => $unavailable->getMessage()], 422);
                }
                $stripeCurrencyConnection = \App\Services\StripeConnectAccountResolver::connectEnabled()
                    ? app(\App\Services\StripeCurrencyConnectionResolver::class)
                        ->resolveForRequest($request, $currencyCode)
                    : null;

                if ($createServerPaymentMethod) {
                    $stripeResult = $this->createStripePaymentMethod($validated['paymentMethod'], $stripeOptions);
                    if (!$stripeResult['ok']) {
                        DB::rollBack();
                        return response()->json([
                            'status'  => false,
                            'message' => $stripeResult['message'],
                            'errors'  => $stripeResult['errors'] ?? null,
                        ], 422);
                    }
                    $paymentMethodId = $stripeResult['payment_method_id'];
                }

                try {
                    $intent = $this->createOrResumeDashboardIntent($request, [
                        'amount'               => app(\App\Services\CurrencyConverter::class)->toMinorUnits($totalAmount, $currencyCode),
                        'currency'             => strtolower($currencyCode),
                        'payment_method'       => $paymentMethodId,
                        'confirmation_method'  => 'manual',
                        'payment_method_types' => ['card'],
                        'confirm'              => true,
                        'capture_method'       => 'manual',
                        // order_number follows after the commit
                        // (tagDashboardIntents).
                        'metadata'             => [
                            'store_id' => (string) $storeId,
                            'currency' => strtoupper((string) $currencyCode),
                            'customer_id' => (string) $customer->id,
                        ],
                    ], $stripeOptions, 'dashboard_payment_');
                } catch (\App\Exceptions\StripePaymentIntentMismatchException $mismatch) {
                    DB::rollBack();
                    return response()->json(['status' => false, 'message' => $mismatch->getMessage()], 422);
                }

                if (in_array($intent->status, ['requires_action', 'requires_source_action'])) {
                    // Nothing is kept. After Stripe.js completes the action,
                    // resubmit the same request with paymentIntentId and
                    // paymentMethod.paymentMethodId set to these values.
                    DB::rollBack();
                    return response()->json([
                        'status' => 'requires_action',
                        'payment_intent_client_secret' => $intent->client_secret,
                        'payment_intent_id' => $intent->id,
                        'payment_method_id' => $paymentMethodId,
                    ]);
                }

                // A retry of a request whose order was already saved.
                $alreadyRecorded = Payment::where('stripe_session_id', $intent->id)->first();
                if ($this->isRecordedDashboardPayment($alreadyRecorded)) {
                    DB::rollBack();
                    $order = Order::with('items.product.images', 'billingInformation', 'customer')->where('store_id', $storeId)->find($alreadyRecorded->order_id);
                    return response()->json(['status' => true, 'message' => 'Order already placed successfully.', 'data' => new OrderResource($order)]);
                }
                if ($intent->status !== 'requires_capture') {
                    DB::rollBack();
                    // Order was rolled back, so the log has no order number.
                    \App\Services\StoreLogService::paymentFailed(
                        null,
                        $storeId,
                        'Payment authorization failed. Status: ' . $intent->status,
                        ['transaction_id' => $intent->id, 'amount' => $totalAmount, 'currency' => $currencyCode, 'payment_method' => 'card', 'channel' => 'admin-panel'],
                        ['user_id' => $user?->id, 'customer_id' => $customer->id ?? null, 'email' => $customer->email ?? null]
                    );
                    return response()->json(['status' => false, 'message' => 'Payment authorization failed. Status: ' . $intent->status], 400);
                }

                $existingPayment = Payment::where('stripe_session_id', $intent->id)->first();
                if ($existingPayment) {
                    DB::rollBack();
                    if ($existingPayment->payment_status === 'completed') {
                        $order = Order::with('items.product.images', 'billingInformation', 'customer')->find($existingPayment->order_id);
                        return response()->json(['status' => true, 'message' => 'Order already placed successfully.', 'data' => new OrderResource($order)]);
                    }
                    return response()->json(['status' => false, 'message' => 'This payment is already being processed.'], 409);
                }

                try {
                    // retrieve(['id' => ..., 'expand' => ...], $opts): the
                    // account context must be the second argument.
                    $expandedIntent = ['id' => $intent->id, 'expand' => ['latest_charge', 'latest_charge.outcome', 'latest_charge.review', 'review']];
                    $freshIntent = \Stripe\PaymentIntent::retrieve($expandedIntent, $stripeOptions);
                    if (empty($freshIntent->latest_charge)) {
                        usleep(800000);
                        $freshIntent = \Stripe\PaymentIntent::retrieve($expandedIntent, $stripeOptions);
                    }
                    $charge = null;
                    if (!empty($freshIntent->latest_charge)) {
                        $charge = is_string($freshIntent->latest_charge)
                            ? \Stripe\Charge::retrieve(['id' => $freshIntent->latest_charge, 'expand' => ['outcome', 'review']], $stripeOptions)
                            : $freshIntent->latest_charge;
                    }
                    $score = null;
                    $level = null;
                    if ($charge && !empty($charge->outcome)) {
                        $score = isset($charge->outcome->risk_score) ? (int) $charge->outcome->risk_score : null;
                        $level = $charge->outcome->risk_level ?? null;
                    }
                    $riskData = ['risk_score' => $score, 'risk_level' => $level ?: 'normal'];
                } catch (\Exception $e) {
                    \Log::warning('Dashboard order: could not fetch Stripe risk data: ' . $e->getMessage());
                    $riskData = ['risk_score' => null, 'risk_level' => 'normal'];
                }
            }

            $billing = BillingInformation::create([
                'store_id'        => $storeId,
                'customer_id'     => $customer->id,
                'user_id'         => $customerUser?->id,
                'first_name'      => $shippingInfo['firstName'],
                'last_name'       => $shippingInfo['lastName'],
                'email'           => $shippingInfo['email'] ?? $customer->email,
                'phone'           => $shippingInfo['phone'],
                'company_name'    => $shippingInfo['companyName'],
                'address_line_1'  => $shippingInfo['addressLine1'],
                'address_line_2'  => $shippingInfo['addressLine2'],
                'city'            => $shippingInfo['city'],
                'state'           => $shippingInfo['state'],
                'zip'             => $shippingInfo['zip'],
                'country'         => $shippingInfo['country'],
                'payment_method'  => $displayPaymentMethod,
                'shipping_method' => $shippingProvider,
                'shipping_data'   => $shippingOption
                    ? self::dashboardShippingOptionData($shippingOption, (float) $shippingCost)
                    : (!empty($matchedRate)
                    ? $this->shippingRateSnapshot($matchedRate, [
                        'display_name' => $shippingMethod['display_name'] ?? $shippingData,
                        'label'        => $shippingData,
                        'data'         => $shippingMethod['data'] ?? $shippingData,
                    ])
                    : [
                        'display_name' => $shippingMethod['display_name'] ?? $shippingData,
                        'label'        => $shippingData,
                        'data'         => $shippingMethod['data'] ?? $shippingData,
                    ]),
            ]);

            $addressName = $billingInfo['name'] ?? trim(($billingInfo['firstName'] ?? '') . ' ' . ($billingInfo['lastName'] ?? ''));
            $billingAddressJson = [
                'name'         => $addressName ?: null,
                'firstName'    => $billingInfo['firstName'],
                'lastName'     => $billingInfo['lastName'],
                'companyName'  => $billingInfo['companyName'],
                'email'        => $billingInfo['email'] ?? $customer->email,
                'phone'        => $billingInfo['phone'],
                'addressLine1' => $billingInfo['addressLine1'],
                'addressLine2' => $billingInfo['addressLine2'],
                'city'         => $billingInfo['city'],
                'state'        => $billingInfo['state'],
                'zip'          => $billingInfo['zip'],
                'country'      => $billingInfo['country'],
            ];

            $order = Order::create([
                'store_id'                     => $storeId,
                'customer_id'                  => $customer->id,
                'user_id'                      => $customerUser?->id,
                'billing_information_id'       => $billing->id,
                // NULL until OrderNumberGenerator assigns it; an empty string
                // collides with orders_store_order_number_unique.
                'order_number'                 => null,
                // Only manual_payment (taken by staff: paid) awaits fulfillment;
                // every other method, offline ones included, awaits payment.
                'status'                       => ($isManualPayment && !$isDraft) ? 'Awaiting Fulfillment' : 'Awaiting Payment',
                'is_draft'                     => $isDraft,
                'isdrafturl'                   => null,
                'device_type'                  => $validated['deviceType'] ?? 'desktop',
                'channel'                      => 'admin-panel',
                'ip_address'                   => $validated['ipAddress'] ?? null,
                'order_place_country'          => $validated['orderPlaceCountry'] ?? null,
                // Drafts keep their existing value (read when the draft is placed).
                'email_invoice'                => $isDraft ? ($validated['emailInvoice'] ?? true) : $emailInvoice,
                'billing_same'                 => $validated['billingSame'] ?? true,
                'is_save_address_for_billing'  => $saveBilling,
                'is_save_address_for_shipping' => $saveShipping,
                'newsletter'                   => $validated['newsletter'] ?? $validated['receiveOffers'] ?? false,
                'shipping_cost'                => $shippingCost,
                'comments'                     => $comments,
                'staff_notes'                  => $staffNotes,
                'total_amount'                 => $totalAmount,
                'currency_code'                => $currencyCode,
                'currency_symbol'              => $currencySymbol,
                'exchange_rate'                => $exchangeRate,
                'discountAmount'               => $convertedDiscount,
                'manual_discount'              => $appliedManualDiscount,
                'coupon_code'                  => $couponCode,
                'is_multi_address'             => false,
                'user_type'                    => $validated['userType'] ?? null,
                'billing_address'              => $billingAddressJson,
            ] + \App\Services\Checkout\CheckoutAdjustments::orderColumns($promotions->discount()));

            // Draft orders must not consume the configured order-number sequence.
            if (!$isDraft) {
                app(\App\Services\OrderNumberGenerator::class)
                    ->assign($order, (int) $storeId);
                $order->refresh();
            }

            if ($saveBilling || $saveShipping) {
                $shippingAddressJson = [
                    'name'         => trim(($shippingInfo['firstName'] ?? '') . ' ' . ($shippingInfo['lastName'] ?? '')) ?: null,
                    'firstName'    => $shippingInfo['firstName'] ?? null,
                    'lastName'     => $shippingInfo['lastName'] ?? null,
                    'companyName'  => $shippingInfo['companyName'] ?? null,
                    'email'        => $shippingInfo['email'] ?? $customer->email,
                    'phone'        => $shippingInfo['phone'] ?? null,
                    'addressLine1' => $shippingInfo['addressLine1'] ?? null,
                    'addressLine2' => $shippingInfo['addressLine2'] ?? null,
                    'city'         => $shippingInfo['city'] ?? null,
                    'state'        => $shippingInfo['state'] ?? null,
                    'zip'          => $shippingInfo['zip'] ?? null,
                    'country'      => $shippingInfo['country'] ?? null,
                ];
                SavedAddress::create([
                    'store_id'          => $storeId,
                    'user_id'           => $customerUser->id,
                    'order_id'          => $order->id,
                    'billing_address'   => $saveBilling ? $billingAddressJson : null,
                    'shipping_address'  => $saveShipping ? $shippingAddressJson : null,
                ]);

                // The customer's address book (customer-address/store rules:
                // an identical address is not saved twice). Billing and
                // shipping follow their own flags.
                $addressBook = app(\App\Services\CustomerAddressBook::class);
                if ($saveBilling) {
                    $addressBook->saveFromOrder((int) $storeId, (int) $customer->id, $billingInfo);
                }
                if ($saveShipping) {
                    $addressBook->saveFromOrder((int) $storeId, (int) $customer->id, $shippingInfo);
                }
            }

            foreach ($products as $item) {
                $product = Product::where('store_id', $storeId)->findOrFail($item['product_id']);
                $orderItem = $order->items()->create([
                    'store_id'   => $storeId,
                    'product_id' => $product->id,
                    'quantity'   => $item['quantity'],
                    'price'      => $item['price'],
                ]);
                if (!$isDraft && !$this->reserveCheckoutStock($order, $orderItem, $product)) {
                    // ECOMAPI-08: tracked inventory cannot go negative.
                    DB::rollBack();
                    return response()->json([
                        'status'    => false,
                        'message'   => "Insufficient stock for {$product->name}.",
                        'productId' => (int) $product->id,
                    ], 422);
                }
            }

            $adjustments = app(\App\Services\Checkout\CheckoutAdjustments::class);
            $adjustments->addFreeItems($order, $promotions, fn ($giftOrder, $giftLine, $giftProduct) => $this->reserveCheckoutStock($giftOrder, $giftLine, $giftProduct));
            if ($promotionProblem = $adjustments->recordPromotions($order, $promotions, $customerUser->id, $customer->email)) {
                DB::rollBack();
                return response()->json(['status' => false, 'message' => $promotionProblem, 'reason' => 'promotion_unavailable'], 422);
            }

            // Draft block (original same rakha hai)
            if ($isDraft) {
                $cartUser = $customer->user;
                $formUserId = $cartUser?->id ?? null;
                $quoteUrl = $this->draftQuote->makeDraftQuoteUrl($order->fresh('customer'), $cartUser, $storeId);
                $order->update(['isdrafturl' => $quoteUrl]);
                $quoteToken = null;
                if ($quoteUrl && str_contains($quoteUrl, 'quoteToken=')) {
                    $quoteToken = substr($quoteUrl, strpos($quoteUrl, 'quoteToken=') + 11);
                }
                if ($quoteToken) {
                    $couponEmail = strtolower(trim($formAddress['email'] ?? $billingInfo['email'] ?? $shippingInfo['email'] ?? $customer->email ?? ''));
                    $this->linkDraftCouponUsage((int) $storeId, $couponCode, $coupon ?? null, $couponEmail, $formUserId, $quoteToken);
                }
                if ($cartUser) {
                    foreach ($validated['products'] as $raw) {
                        $productId = $raw['product_id'] ?? $raw['productId'];
                        $qty = (int) $raw['quantity'];
                        $hasPrice = array_key_exists('price', $raw) && $raw['price'] !== null && $raw['price'] !== '';
                        $cartRow = Cart::create([
                            'store_id' => $storeId,
                            'user_id' => $cartUser->id,
                            'product_id' => $productId,
                            'quantity' => $qty,
                            'isdraftcart' => 1,
                            'quote_token' => $quoteToken,
                        ]);
                        if ($hasPrice) {
                            OrderCartItemProduct::create([
                                'order_id' => $order->id,
                                'user_id' => $formUserId,
                                'product_id' => $productId,
                                'cart_id' => $cartRow->id,
                                'price' => round((float) $raw['price'], $lineDecimals),
                                'qty' => $qty,
                            ]);
                        }
                    }
                }
                $billingFormData = [
                    'billingFirstName' => $formAddress['firstName'] ?? null,
                    'billingLastName' => $formAddress['lastName'] ?? null,
                    'billingPhone' => $formAddress['phone'] ?? null,
                    'billingCompany' => $formAddress['companyName'] ?? null,
                    'billingAddress1' => $formAddress['addressLine1'] ?? null,
                    'billingAddress2' => $formAddress['addressLine2'] ?? null,
                    'billingCity' => $formAddress['city'] ?? null,
                    'billingState' => $formAddress['state'] ?? null,
                    'billingZip' => $formAddress['zip'] ?? null,
                    'billingCountry' => $formAddress['country'] ?? null,
                ];
                $shippingFormData = [
                    'firstName' => $billingInput['firstName'] ?? $shippingInfo['firstName'] ?? null,
                    'lastName' => $billingInput['lastName'] ?? $shippingInfo['lastName'] ?? null,
                    'email' => $billingInput['email'] ?? $shippingInfo['email'] ?? null,
                    'phone' => $billingInput['phone'] ?? $shippingInfo['phone'] ?? null,
                    'company' => $billingInput['companyName'] ?? $shippingInfo['companyName'] ?? null,
                    'address1' => $billingInput['addressLine1'] ?? $shippingInfo['addressLine1'] ?? null,
                    'address2' => $billingInput['addressLine2'] ?? $shippingInfo['addressLine2'] ?? null,
                    'city' => $billingInput['city'] ?? $shippingInfo['city'] ?? null,
                    'state' => $billingInput['state'] ?? $shippingInfo['state'] ?? null,
                    'zip' => $billingInput['zip'] ?? $shippingInfo['zip'] ?? null,
                    'country' => $billingInput['country'] ?? $shippingInfo['country'] ?? null,
                    'shippingMethod' => $shippingMethod['method'] ?? $shippingMethod['data'] ?? $shippingMethod['provider'] ?? '',
                ];
                CheckoutFormData::create([
                    'store_id' => $storeId,
                    'user_id' => $formUserId,
                    'session_id' => null,
                    'quote_token' => $quoteToken,
                    'billing_form_data' => $billingFormData,
                    'shipping_form_data' => $shippingFormData,
                ]);
                $cartIds = [];
                if ($cartUser) {
                    $cartIds = Cart::where('store_id', $storeId)->where('user_id', $cartUser->id)->where('quote_token', $quoteToken)->pluck('id')->values()->all();
                }
                CartShippingRate::create([
                    'store_id' => $storeId,
                    'user_id' => $formUserId,
                    'session_id' => null,
                    'quote_token' => $quoteToken,
                    'cart_ids' => $cartIds,
                    // The selected shipping method (order-calculate's method_id).
                    'shipping_method_id' => \App\Models\ShippingMethod::idForStore(
                        $validated['method_id'] ?? $shippingMethod['method_id'] ?? null,
                        (int) $storeId
                    ),
                    'country' => $shippingFormData['country'] ?? null,
                    'state' => $shippingFormData['state'] ?? null,
                    'city' => $shippingFormData['city'] ?? null,
                    'zip' => $shippingFormData['zip'] ?? null,
                    'service_type' => $shippingMethod['service_type'] ?? $shippingMethod['method'] ?? 'custom',
                    'method_type' => $shippingMethod['method_type'] ?? $shippingMethod['method'] ?? $shippingProvider ?? 'custom',
                    'total_charge' => (float) ($shippingMethod['total_charge'] ?? $shippingMethod['cost'] ?? $shippingCost ?? 0),
                ]);
            }

            if ($intent) {
                Payment::create(array_merge([
                    'order_id'          => $order->id,
                    'store_id'          => $storeId,
                    'stripe_session_id' => $intent->id,
                    'amount'            => $totalAmount,
                    'discountAmount'    => $convertedDiscount,
                    'payment_status'    => 'authorized',
                    'stripe_account_id' => $stripeOptions['stripe_account'] ?? null,
                    'stripe_livemode' => (bool) ($stripeCurrencyConnection['livemode'] ?? ($intent->livemode ?? false)),
                    'stripe_currency' => strtoupper($currencyCode),
                ], $riskData));
            }

            foreach ($products as $item) {
                ManualDiscount::create([
                    'store_id'        => $storeId ?: null,
                    'user_id'         => $customerUser->id,
                    'customer_id'     => $customer->id,
                    'order_id'        => $order->id,
                    'product_id'      => $item['product_id'] ?? null,
                    'discount_amount' => $manualDiscount,
                    'total_amount'    => $totalAmount,
                ]);
            }

            $order->load('billingInformation');
            OrderTimeline::addEvent($order->id, $storeId, 'order_created', 'Order created', ['status' => $order->status], 'dot');
            OrderTimeline::addEvent($order->id, $storeId, 'status_changed', 'Order status changed', ['previous_status' => 'Incomplete', 'new_status' => $order->status], 'dot');
            OrderTimeline::addEvent($order->id, $storeId, 'shipping_quote', 'Shipping quote persisted', [
                'shipping_cost'   => $currencySymbol . app(\App\Services\CurrencyPrecision::class)->number($order->shipping_cost, $order->store_id, $order->currency_code),
                'shipping_method' => $order->billingInformation->shipping_method ?? $shippingProvider,
            ], 'dot');
            OrderTimeline::addEvent($order->id, $storeId, 'order_confirmed', 'Order confirmed', [], 'dot');
            if ($intent) {
                OrderTimeline::addEvent($order->id, $storeId, 'payment_authorized', 'Payment authorized', [
                    'source'         => $displayPaymentMethod,
                    'amount'         => $currencySymbol . app(\App\Services\CurrencyPrecision::class)->number($order->total_amount, $order->store_id, $order->currency_code),
                    'payment_intent' => $intent->id,
                ], 'payment');
            }
            if ($isManualPayment && !$isDraft) {
                $this->recordDashboardManualPayment(
                    $order,
                    (int) $storeId,
                    (float) $totalAmount,
                    $convertedDiscount,
                    $validated['paymentMethod']['description'] ?? null,
                    (string) $currencySymbol,
                    ['user_id' => $user?->id, 'customer_type' => 'registered', 'email' => $billingAddressJson['email'] ?? $customer->email]
                );
            }

            // ===================== STORE LOGS (manual order from dashboard) =====================
            $logEmail   = $billingAddressJson['email'] ?? $customer->email;
            $logContext = ['user_id' => $user?->id, 'customer_type' => 'registered', 'email' => $logEmail];
            if ($intent) {
                \App\Services\StoreLogService::payment(
                    $order,
                    'success',
                    'Payment with Credit Card (via Stripe) has been authorized successfully for Order ID: ' . \App\Services\StoreLogService::orderNumber($order),
                    [
                        'transaction_id' => $intent->id,
                        'status'         => 'authorized',
                        'amount'         => $totalAmount,
                        'currency'       => $currencyCode,
                        'payment_method' => 'card',
                        'channel'        => 'admin-panel',
                        'message'        => 'Payment authorized successfully; capture pending',
                    ],
                    $logContext
                );
                \App\Services\StoreLogService::payment(
                    $order,
                    'notice',
                    'Payment with Credit Card (via Stripe) is awaiting capture for Order ID: ' . \App\Services\StoreLogService::orderNumber($order),
                    [
                        'transaction_id' => $intent->id,
                        'status'         => 'requires_capture',
                        'amount'         => $totalAmount,
                        'currency'       => $currencyCode,
                        'payment_method' => 'card',
                        'channel'        => 'admin-panel',
                        'message'        => 'Additional payment step required',
                    ],
                    $logContext
                );
            }
            \App\Services\StoreLogService::staffOrderCreated(
                $order,
                trim(($customer->first_name ?? '') . ' ' . ($customer->last_name ?? '')) ?: $customer->email,
                $displayPaymentMethod
            );
            // ===================== STORE LOGS END =====================

            $order->load('items.product.images', 'items.product.brand', 'billingInformation', 'customer');
            // A draft is not a placed order: no confirmation until it is placed.
            if ($emailInvoice && !$isDraft) {
                app(\App\Services\DashboardOrderEmail::class)->sendOrderPlaced(
                    $order,
                    $customer,
                    (int) $storeId,
                    $billingAddressJson['email'] ?? $customer->email,
                    $logContext,
                    'DASHBOARD ORDER EMAIL FAILED'
                );
            }

            // The no-gateway claim points at the order, committed with it.
            if ($offlineScope !== null) {
                $offlineIdempotency->complete((int) $storeId, $offlineScope, [$order->id], $order->order_number);
            }

            DB::commit();
            $order->refresh();
            if ($intent !== null && isset($stripeOptions)) {
                $this->tagDashboardIntents([$order], $stripeOptions);
            }
            return response()->json([
                'status'  => true,
                'message' => 'Order placed successfully.',
                'data'    => new OrderResource($order),
            ]);
        } catch (\Stripe\Exception\CardException $e) {
            DB::rollBack();
            // Written after the rollback so the error log is kept; the order itself was not saved.
            \App\Services\StoreLogService::paymentFailed(
                null,
                $storeId,
                $e->getError()->message ?? $e->getMessage(),
                array_merge(\App\Services\StoreLogService::stripeErrorData($e), [
                    'amount'         => $totalAmount ?? null,
                    'currency'       => $currencyCode ?? null,
                    'payment_method' => 'card',
                    'channel'        => 'admin-panel',
                ]),
                [
                    'user_id'     => auth('sanctum')->id(),
                    'customer_id' => isset($customer) ? ($customer->id ?? null) : null,
                    'email'       => isset($customer) ? ($customer->email ?? null) : null,
                ]
            );
            return response()->json(['status' => false, 'message' => $e->getError()->message], 402);
        } catch (\Exception $e) {
            DB::rollBack();
            // The payment may already be authorized; the order was not saved.
            if (isset($intent) && $intent instanceof \Stripe\PaymentIntent && isset($stripeOptions)) {
                app(\App\Services\StripeConnectedPaymentService::class)
                    ->releaseUnrecordedIntent($intent, $stripeOptions, 'order_creation_failed');
            }
            $details = $this->orderFailureDetails($e);
            return response()->json(array_merge([
                'status'  => false,
                'message' => config('app.debug') ? $e->getMessage() : 'Order creation failed.',
            ], array_diff_key($details, ['error' => true])), 500);
        }
    }

    // public function loadSavedQuote(Request $request)
    // {
    //     try {
    //         $token = $request->input('quoteToken') ?? $request->query('quoteToken');

    //         if (!$token) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'quoteToken is required',
    //             ], 422);
    //         }

    //         try {
    //             $payload = $this->draftQuote->decode($token);
    //         } catch (\Exception $e) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Invalid or expired quote token',
    //             ], 401);
    //         }

    //         $storeId = (int) ($payload['store_id'] ?? 0);
    //         $orderId = (int) ($payload['order_id'] ?? 0);
    //         $userId  = (int) ($payload['user_id'] ?? 0);
    //         $email   = $payload['email'] ?? null;

    //         $order = Order::query()
    //             ->with([
    //                 'items.product.images',
    //                 'items.product.brand',
    //                 'customer',
    //                 'billingInformation',
    //                 'notes:id,order_id,note',
    //                 'payment',
    //                 'shipment',
    //                 'manualDiscounts:id,order_id,discount_amount',
    //             ])
    //             ->withCount('messages')
    //             ->where('id', $orderId)
    //             ->where('store_id', $storeId)
    //             ->where('is_draft', 1)
    //             ->first();

    //         if (!$order) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Draft order not found',
    //             ], 404);
    //         }

    //         $user = null;

    //         if ($userId) {
    //             $user = User::where('store_id', $storeId)->where('id', $userId)->first();
    //         }

    //         if (!$user && $email) {
    //             $user = User::where('store_id', $storeId)->where('email', $email)->first();
    //         }

    //         if (!$user && $order->customer_id) {
    //             $user = User::where('store_id', $storeId)
    //                 ->where('customer_id', $order->customer_id)
    //                 ->first();
    //         }

    //         $headerUser = auth('sanctum')->user();

    //         if (!$headerUser || !$user || (int) $headerUser->id !== (int) $user->id) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'User not found',
    //             ], 403);
    //         }

    //         $alreadyLoggedIn = true;
    //         $authToken = null;

    //         $data = (new OrderResource($order))->resolve();
    //         unset($data['products']);

    //         $billingPm = $data['billingInformation']['paymentMethod']
    //             ?? $data['billingInformation']['payment_method']
    //             ?? null;

    //         $hasPayment = !empty($data['payment'])
    //             || (!empty($billingPm) && strtolower((string) $billingPm) !== 'n/a');

    //         $data['paymentMethod'] = $hasPayment
    //             ? [
    //                 'method'          => $billingPm ?: 'Credit Card (Via Stripe)',
    //                 'paymentStatus'   => $data['payment']['payment_status'] ?? null,
    //                 'paymentIntentId' => $data['payment']['payment_intent_id'] ?? null,
    //                 'amount'          => $data['payment']['amount'] ?? null,
    //                 'riskLevel'       => $data['payment']['risk_level'] ?? null,
    //             ]
    //             : ['method' => 'draft'];

    //         $data['isDraft']    = true;
    //         $data['isDraftUrl'] = $order->isdrafturl;

    //         $savedShipping = $order->billingInformation->shipping_data ?? [];
    //         if (is_string($savedShipping)) {
    //             $savedShipping = json_decode($savedShipping, true) ?: [];
    //         }

    //         $rate = \App\Models\CartShippingRate::query()
    //             ->where('store_id', $storeId)
    //             ->where('user_id', $user->id)
    //             ->latest('id')
    //             ->first();

    //         $displayName = $savedShipping['display_name']
    //             ?? $savedShipping['label']
    //             ?? $order->billingInformation->shipping_method
    //             ?? null;

    //         $data['shippingMethod'] = [
    //             'method_id'     => $savedShipping['method_id'] ?? $order->shipping_method ?? null,
    //             'method_type'   => $savedShipping['method_type'] ?? $rate?->method_type ?? null,
    //             'display_name'  => $displayName,
    //             'total_charge'  => $savedShipping['total_charge'] ?? $rate?->total_charge ?? $order->shipping_cost,
    //             'currency'      => $savedShipping['currency'] ?? 'USD',
    //             'transit_days'  => $savedShipping['transit_days'] ?? null,
    //             'delivery_date' => $savedShipping['delivery_date'] ?? null,
    //             'service_type'  => $savedShipping['service_type'] ?? $rate?->service_type ?? null,
    //             'is_fedex'      => $savedShipping['is_fedex']
    //                 ?? str_contains(strtolower((string) $displayName), 'fedex'),
    //             'provider'      => $savedShipping['provider']
    //                 ?? $order->shipping_provider
    //                 ?? $displayName,
    //             'method'        => $savedShipping['method']
    //                 ?? $savedShipping['data']
    //                 ?? $displayName,
    //             'cost'          => $savedShipping['cost'] ?? $order->shipping_cost,
    //             'data'          => $savedShipping['data'] ?? $savedShipping['label'] ?? $displayName,
    //         ];

    //         return response()->json([
    //             'status'  => true,
    //             'message' => 'Saved quote loaded',
    //             'alreadyLoggedIn' => $alreadyLoggedIn,
    //             'token'   => $authToken,
    //             'user'    => [
    //                 'id'    => $user->id,
    //                 'email' => $user->email,
    //                 'name'  => $user->name,
    //             ],
    //             'data'    => $data,
    //         ]);
    //     } catch (\Exception $e) {
    //         return response()->json([
    //             'status'  => false,
    //             'message' => 'Failed to load saved quote',
    //             'error'   => $e->getMessage(),
    //         ], 500);
    //     }
    // }

    public function loadSavedQuote(Request $request)
    {
        try {
            $token = $request->input('quoteToken')
                ?? $request->query('quoteToken');

            if (!$token) {
                return response()->json([
                    'status'  => false,
                    'message' => 'quoteToken is required',
                ], 422);
            }

            /*
            |--------------------------------------------------------------------------
            | Decode quote token
            |--------------------------------------------------------------------------
            */
            try {
                $payload = $this->draftQuote->decode($token);
            } catch (\Exception $e) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Invalid or expired quote token',
                ], 401);
            }

            $storeId = (int) ($payload['store_id'] ?? 0);
            $orderId = (int) ($payload['order_id'] ?? 0);
            $userId  = (int) ($payload['user_id'] ?? 0);
            $email   = $payload['email'] ?? null;

            if (!$storeId || !$orderId) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Invalid quote token',
                ], 401);
            }

            // The quote must be for the store this request resolved from
            // X-Store-Hash, never another store's draft.
            if ($storeId !== (int) current_store_id()) {
                return response()->json([
                    'status'  => false,
                    'message' => 'This quote belongs to another store.',
                ], 403);
            }

            /*
            |--------------------------------------------------------------------------
            | Find draft order
            |--------------------------------------------------------------------------
            */
            $order = Order::query()
                ->with([
                    'items.product.images',
                    'items.product.brand',
                    'customer',
                    'billingInformation',
                    'notes:id,order_id,note',
                    'payment',
                    'shipment',
                    'manualDiscounts:id,order_id,discount_amount',
                ])
                ->withCount('messages')
                ->where('id', $orderId)
                ->where('store_id', $storeId)
                ->where('is_draft', 1)
                ->first();

            if (!$order) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Draft order not found',
                ], 404);
            }

            /*
            |--------------------------------------------------------------------------
            | Resolve draft owner
            |--------------------------------------------------------------------------
            */
            $user = null;

            if ($userId) {
                $user = User::query()
                    ->where('store_id', $storeId)
                    ->where('id', $userId)
                    ->first();
            }

            if (!$user && $email) {
                $user = User::query()
                    ->where('store_id', $storeId)
                    ->where('email', $email)
                    ->first();
            }

            if (!$user && $order->customer_id) {
                $user = User::query()
                    ->where('store_id', $storeId)
                    ->where('customer_id', $order->customer_id)
                    ->first();
            }

            /*
            |--------------------------------------------------------------------------
            | Verify authenticated user
            |--------------------------------------------------------------------------
            */
            $headerUser = auth('sanctum')->user();

            if (
                !$headerUser ||
                !$user ||
                (int) $headerUser->id !== (int) $user->id
            ) {
                return response()->json([
                    'status'  => false,
                    'message' => 'User not found',
                ], 403);
            }

            /*
            |--------------------------------------------------------------------------
            | Make sure this draft still has active cart items.
            |
            | Cart has no relationship with OrderCartItemProduct, so we use
            | quote_token directly.
            |--------------------------------------------------------------------------
            */
            $draftCartExists = \App\Models\Cart::query()
                ->where('store_id', $storeId)
                ->where('user_id', $user->id)
                ->where('quote_token', $token)
                ->where('isdraftcart', 1)
                ->exists();

            if (!$draftCartExists) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Draft cart is no longer available',
                ], 404);
            }

            /*
            |--------------------------------------------------------------------------
            | Switch current cart context
            |
            | Transaction:
            |
            | 1. Soft-delete current normal cart.
            | 2. Make this draft the current cart.
            |
            | Other draft carts are NOT touched.
            |--------------------------------------------------------------------------
            */
            DB::transaction(function () use (
                $storeId,
                $user,
                $token
            ) {
                /*
                * Soft-delete only the user's normal cart.
                */
                \App\Models\Cart::query()
                    ->where('store_id', $storeId)
                    ->where('user_id', $user->id)
                    ->where(function ($q) {
                        $q->whereNull('quote_token')
                            ->orWhere('quote_token', '');
                    })
                    ->where(function ($q) {
                        $q->where('isdraftcart', 0)
                            ->orWhereNull('isdraftcart');
                    })
                    ->delete();

                /*
                * Make this draft the current cart.
                */
                // $this->cartContext->setCurrentDraft(
                //     $storeId,
                //     $user->id,
                //     $token
                // );

                $this->cartContext->setCurrentDraft(
                    $storeId,
                    $user,
                    null,
                    $token
                );
            });

            /*
            |--------------------------------------------------------------------------
            | Existing response preparation
            |--------------------------------------------------------------------------
            */
            $alreadyLoggedIn = true;
            $authToken = null;

            // The shopper reads this quote: no staff notes, IP address or
            // payment internals (paymentMethod.paymentIntentId / riskLevel
            // stay in the shape, as null).
            $data = (new \App\Http\Resources\StorefrontOrderResource($order))->resolve();

            unset($data['products']);

            $billingPm = $data['billingInformation']['paymentMethod']
                ?? $data['billingInformation']['payment_method']
                ?? null;

            $hasPayment = !empty($data['payment'])
                || (
                    !empty($billingPm)
                    && strtolower((string) $billingPm) !== 'n/a'
                );

            $data['paymentMethod'] = $hasPayment
                ? [
                    'method'          => $billingPm ?: 'Credit Card (Via Stripe)',
                    'paymentStatus'   => $data['payment']['paymentStatus'] ?? null,
                    'paymentIntentId' => $data['payment']['payment_intent_id'] ?? null,
                    'amount'          => $data['payment']['amount'] ?? null,
                    'riskLevel'       => $data['payment']['risk_level'] ?? null,
                ]
                : [
                    'method' => 'draft',
                ];

            $data['isDraft']    = true;
            $data['isDraftUrl'] = $order->isdrafturl;

            /*
            |--------------------------------------------------------------------------
            | Shipping
            |--------------------------------------------------------------------------
            */
            $savedShipping = $order->billingInformation->shipping_data ?? [];

            if (is_string($savedShipping)) {
                $savedShipping = json_decode($savedShipping, true) ?: [];
            }

            /*
            * IMPORTANT:
            * Get the shipping rate for THIS draft only.
            */
            $rate = \App\Models\CartShippingRate::query()
                ->where('store_id', $storeId)
                ->where('user_id', $user->id)
                ->where('quote_token', $token)
                ->latest('id')
                ->first();

            $displayName = $savedShipping['display_name']
                ?? $savedShipping['label']
                ?? $order->billingInformation->shipping_method
                ?? null;

            $data['shippingMethod'] = [
                'method_id'     => $savedShipping['method_id']
                    ?? $order->shipping_method
                    ?? null,

                'method_type'   => $savedShipping['method_type']
                    ?? $rate?->method_type
                    ?? null,

                'display_name'  => $displayName,

                'total_charge'  => $savedShipping['total_charge']
                    ?? $rate?->total_charge
                    ?? $order->shipping_cost,

                // The currency of the total_charge above: the saved rate's
                // when the amount comes from it.
                'currency'      => $savedShipping['currency']
                    ?? (isset($savedShipping['total_charge']) ? null : $rate?->currency)
                    ?? 'USD',

                'transit_days'  => $savedShipping['transit_days']
                    ?? null,

                'delivery_date' => $savedShipping['delivery_date']
                    ?? null,

                'service_type'  => $savedShipping['service_type']
                    ?? $rate?->service_type
                    ?? null,

                'is_fedex'      => $savedShipping['is_fedex']
                    ?? str_contains(
                        strtolower((string) $displayName),
                        'fedex'
                    ),

                'provider'      => $savedShipping['provider']
                    ?? $order->shipping_provider
                    ?? $displayName,

                'method'        => $savedShipping['method']
                    ?? $savedShipping['data']
                    ?? $displayName,

                'cost'          => $savedShipping['cost']
                    ?? $order->shipping_cost,

                'data'          => $savedShipping['data']
                    ?? $savedShipping['label']
                    ?? $displayName,
            ];

            /*
            |--------------------------------------------------------------------------
            | Checkout form data
            |--------------------------------------------------------------------------
            |
            | Load checkout information belonging ONLY to this draft.
            | Never use the latest checkout record globally because another
            | draft may have different billing/shipping information.
            |
            */
            $checkoutFormData = CheckoutFormData::query()
                ->where('store_id', $storeId)
                ->where('user_id', $user->id)
                ->where('quote_token', $token)
                ->latest('id')
                ->first();

            if ($checkoutFormData) {

                $billingFormData = $checkoutFormData->billing_form_data ?? [];

                if (is_string($billingFormData)) {
                    $billingFormData = json_decode($billingFormData, true) ?: [];
                }

                $shippingFormData = $checkoutFormData->shipping_form_data ?? [];

                if (is_string($shippingFormData)) {
                    $shippingFormData = json_decode($shippingFormData, true) ?: [];
                }

                /*
                |--------------------------------------------------------------------------
                | Restore billing information
                |--------------------------------------------------------------------------
                */
                $data['billingFormData'] = $billingFormData;

                /*
                |--------------------------------------------------------------------------
                | Restore shipping information
                |--------------------------------------------------------------------------
                */
                $data['shippingFormData'] = $shippingFormData;
            }

            /*
            |--------------------------------------------------------------------------
            | Existing response - DO NOT CHANGE
            |--------------------------------------------------------------------------
            */
            return response()->json([
                'status'  => true,
                'message' => 'Saved quote loaded',
                'alreadyLoggedIn' => $alreadyLoggedIn,
                'token'   => $authToken,
                'user'    => [
                    'id'    => $user->id,
                    'email' => $user->email,
                    'name'  => $user->name,
                ],
                'data'    => $data,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Failed to load saved quote',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    private function validateStripeCard(array $pm): array
    {
        $errors = [];

        $number = preg_replace('/\s+/', '', (string) ($pm['creditCardNo'] ?? ''));
        $cvc    = preg_replace('/\s+/', '', (string) ($pm['ccv2Value'] ?? ''));
        $name   = trim((string) ($pm['cardholderName'] ?? ''));
        $month  = $this->parseExpiryMonth($pm['expirationMonth'] ?? null);
        $year   = $this->parseExpiryYear($pm['expirationYear'] ?? null);

        if ($name === '' || !preg_match("/^[a-zA-Z][a-zA-Z\s\.'\-]{1,79}$/", $name) || preg_match('/\d/', $name)) {
            $errors['paymentMethod.cardholderName'][] = 'Cardholder name is invalid.';
        }

        if (!preg_match('/^[0-9]{13,19}$/', $number) || !$this->isValidLuhn($number)) {
            $errors['paymentMethod.creditCardNo'][] = 'Your card number is invalid.';
        } else {
            $brand = $this->detectCardBrand($number);

            $validLengths = [
                'visa'       => [13, 16, 19],
                'mastercard' => [16],
                'amex'       => [15],
                'discover'   => [16, 19],
                'diners'     => [14, 16],
                'jcb'        => [16],
                'unionpay'   => [16, 17, 18, 19],
            ];

            if (!$brand) {
                $errors['paymentMethod.creditCardNo'][] = 'Your card brand is not supported.';
            } elseif (!in_array(strlen($number), $validLengths[$brand], true)) {
                $errors['paymentMethod.creditCardNo'][] = 'Your card number is invalid.';
            }

            $cvcLen = $brand === 'amex' ? 4 : 3;
            if (!preg_match('/^[0-9]+$/', $cvc) || strlen($cvc) !== $cvcLen) {
                $errors['paymentMethod.ccv2Value'][] = $brand === 'amex'
                    ? 'Amex CVC must be 4 digits.'
                    : 'CVC must be 3 digits.';
            }
        }

        if (!$month) {
            $errors['paymentMethod.expirationMonth'][] = 'Your card\'s expiration month is invalid.';
        }

        if (!$year) {
            $errors['paymentMethod.expirationYear'][] = 'Your card\'s expiration year is invalid.';
        }

        if ($month && $year) {
            $exp = \Carbon\Carbon::create($year, $month, 1)->endOfMonth();
            if ($exp->lt(now())) {
                $errors['paymentMethod.expirationYear'][] = 'Your card has expired.';
            }
        }

        return $errors;
    }

    /**
     * Build a PaymentMethod server-side (test card tokens only).
     *
     * $stripeOptions is the resolved account context. When given, the
     * PaymentMethod is created on that same account (the resolver already
     * set the matching API key), so it can be used by the PaymentIntent.
     * Without it, the legacy platform account is used, as before.
     */
    private function createStripePaymentMethod(array $pm, ?array $stripeOptions = null): array
    {
        if ($stripeOptions === null) {
            \Stripe\Stripe::setApiKey(config('services.stripe.secret'));
        }
        $stripeOptions ??= [];

        if (!empty($pm['paymentMethodId'])) {
            return [
                'ok'                => true,
                'payment_method_id' => $pm['paymentMethodId'],
                'message'           => null,
                'errors'            => [],
            ];
        }

        $token = $pm['stripeToken'] ?? $this->mapTestCardToStripeToken($pm['creditCardNo'] ?? '');

        if (!$token) {
            $msg = 'Raw card numbers cannot be sent to Stripe from the server. Use test card 4242424242424242 or send paymentMethodId from Stripe.js.';
            return [
                'ok'                => false,
                'payment_method_id' => null,
                'message'           => $msg,
                'errors'            => ['paymentMethod.creditCardNo' => [$msg]],
            ];
        }

        try {
            $paymentMethod = \Stripe\PaymentMethod::create([
                'type' => 'card',
                'card' => [
                    'token' => $token,
                ],
                'billing_details' => [
                    'name' => $pm['cardholderName'] ?? null,
                ],
            ], $stripeOptions);

            return [
                'ok'                => true,
                'payment_method_id' => $paymentMethod->id,
                'message'           => null,
                'errors'            => [],
            ];
        } catch (\Stripe\Exception\CardException $e) {
            $code = $e->getError()->code ?? '';
            $msg  = $e->getError()->message ?? 'Your card was declined.';

            $field = match ($code) {
                'invalid_number', 'incorrect_number' => 'paymentMethod.creditCardNo',
                'invalid_cvc', 'incorrect_cvc'       => 'paymentMethod.ccv2Value',
                'invalid_expiry_month'               => 'paymentMethod.expirationMonth',
                'invalid_expiry_year', 'expired_card' => 'paymentMethod.expirationYear',
                default                              => 'paymentMethod.creditCardNo',
            };

            return [
                'ok'                => false,
                'payment_method_id' => null,
                'message'           => $msg,
                'errors'            => [$field => [$msg]],
            ];
        } catch (\Stripe\Exception\ApiErrorException $e) {
            return [
                'ok'                => false,
                'payment_method_id' => null,
                'message'           => $e->getMessage(),
                'errors'            => ['paymentMethod' => [$e->getMessage()]],
            ];
        }
    }

    /**
     * Dashboard manual orders: create the PaymentIntent on the resolved
     * account, or continue the one from a previous requires_action response
     * (request field paymentIntentId) after the card holder completed 3D
     * Secure. Throws StripePaymentIntentMismatchException with a message that
     * is safe to show when the PaymentMethod or intent belongs elsewhere.
     */
    private function createOrResumeDashboardIntent(
        Request $request,
        array $createParameters,
        array $stripeOptions,
        string $idempotencyPrefix
    ): \Stripe\PaymentIntent {
        $payments = app(\App\Services\StripeConnectedPaymentService::class);
        $resumeIntentId = $request->input('paymentIntentId');

        if (is_string($resumeIntentId) && $resumeIntentId !== '') {
            return $payments->resumePaymentIntent($resumeIntentId, [
                'amount' => $createParameters['amount'],
                'currency' => $createParameters['currency'],
                'paymentMethodId' => $createParameters['payment_method'],
                'storeId' => $createParameters['metadata']['store_id'],
            ], $stripeOptions);
        }

        if (!$payments->isPaymentMethodAvailable($createParameters['payment_method'], $stripeOptions)) {
            throw new \App\Exceptions\StripePaymentIntentMismatchException(
                \App\Services\StripeConnectAccountResolver::connectEnabled()
                    ? 'The card was not created for the Stripe account of this currency. Re-enter the card for the selected currency.'
                    : 'The card was not created for the platform Stripe account. Re-enter the card.'
            );
        }

        return $payments->createPaymentIntent($createParameters, array_merge($stripeOptions, [
            // ECOMAPI-20: scoped to store + staff user; no random fallback.
            'idempotency_key' => $this->scopedIdempotencyKey(
                $idempotencyPrefix,
                (int) ($createParameters['metadata']['store_id'] ?? current_store_id()),
                's' . (string) optional(auth('sanctum')->user())->id,
                $request,
                [
                    $createParameters['payment_method'] ?? null,
                    $createParameters['amount'] ?? null,
                    strtolower((string) ($createParameters['currency'] ?? '')),
                    $createParameters['customer'] ?? null,
                ]
            ),
        ]));
    }

    /**
     * Error details for an unexpected order failure. The exception is always
     * reported to the log; message, file and line are only returned to the
     * client when APP_DEBUG is enabled (never in production).
     */
    private function orderFailureDetails(\Throwable $e): array
    {
        report($e);

        if (!config('app.debug')) {
            return ['error' => 'An unexpected error occurred. Please try again or contact support.'];
        }

        return [
            'error' => $e->getMessage(),
            'line'  => $e->getLine(),
            'file'  => $e->getFile(),
        ];
    }

    /**
     * Release authorizations created in a request whose orders were rolled
     * back. Intents already referenced by a saved payment are left alone.
     */
    private function releaseDashboardIntents(array $intents, ?array $stripeOptions, string $reason): void
    {
        if ($stripeOptions === null) {
            return;
        }

        $payments = app(\App\Services\StripeConnectedPaymentService::class);
        foreach ($intents as $intent) {
            if ($intent instanceof \Stripe\PaymentIntent) {
                $payments->releaseUnrecordedIntent($intent, $stripeOptions, $reason);
            }
        }
    }

    /**
     * Payment authorized (or captured) and recorded: the order exists.
     */
    private function isRecordedDashboardPayment(?Payment $payment): bool
    {
        return $payment !== null
            && in_array($payment->payment_status, ['authorized', 'completed'], true);
    }

    private function mapTestCardToStripeToken(?string $cardNumber): ?string
    {
        $num = preg_replace('/\s+/', '', (string) $cardNumber);

        $map = [
            '4242424242424242' => 'tok_visa',
            '4000056655665556' => 'tok_visa_debit',
            '5555555555554444' => 'tok_mastercard',
            '2223003122003222' => 'tok_mastercard',
            '378282246310005'  => 'tok_amex',
            '6011111111111117' => 'tok_discover',
            '4000000000000002' => 'tok_chargeDeclined',
            '4000000000009995' => 'tok_chargeDeclinedInsufficientFunds',
            '4000000000009987' => 'tok_chargeDeclinedLostCard',
            '4000000000009979' => 'tok_chargeDeclinedStolenCard',
            '4000000000000069' => 'tok_chargeDeclinedExpiredCard',
            '4000000000000127' => 'tok_chargeDeclinedIncorrectCvc',
            '4000000000000119' => 'tok_chargeDeclinedProcessingError',
            '4000000000003220' => 'tok_threeDSecure2Required',
            '4000002500003155' => 'tok_threeDSecure2Required',

            // Radar / risk
            '4000000000009235' => 'tok_riskLevelElevated',
            '4000000000004954' => 'tok_riskLevelHighest',
            '4100000000000019' => 'tok_radarBlock',
        ];

        return $map[$num] ?? null;
    }

    private function detectCardBrand(string $number): ?string
    {
        $patterns = [
            'amex'       => '/^3[47]/',
            'diners'     => '/^3(0[0-5]|[68])/',
            'visa'       => '/^4/',
            'mastercard' => '/^(5[1-5]|2[2-7])/',
            'discover'   => '/^(6011|65|64[4-9]|622)/',
            'jcb'        => '/^35/',
            'unionpay'   => '/^62/',
        ];

        foreach ($patterns as $brand => $regex) {
            if (preg_match($regex, $number)) {
                return $brand;
            }
        }

        return null;
    }

    private function parseExpiryMonth($month): ?int
    {
        if ($month === null || $month === '') {
            return null;
        }

        $map = [
            'jan' => 1,
            'january' => 1,
            'feb' => 2,
            'february' => 2,
            'mar' => 3,
            'march' => 3,
            'apr' => 4,
            'april' => 4,
            'may' => 5,
            'jun' => 6,
            'june' => 6,
            'jul' => 7,
            'july' => 7,
            'aug' => 8,
            'august' => 8,
            'sep' => 9,
            'september' => 9,
            'oct' => 10,
            'october' => 10,
            'nov' => 11,
            'november' => 11,
            'dec' => 12,
            'december' => 12,
        ];

        $key = strtolower(trim((string) $month));
        $num = $map[$key] ?? (int) $month;

        return ($num >= 1 && $num <= 12) ? $num : null;
    }

    private function parseExpiryYear($year): ?int
    {
        if ($year === null || $year === '') {
            return null;
        }

        $year = (int) $year;

        if ($year < 100) {
            $year += 2000;
        }

        return ($year >= 2000 && $year <= 2100) ? $year : null;
    }

    private function isValidLuhn(string $number): bool
    {
        $sum = 0;
        $alt = false;

        for ($i = strlen($number) - 1; $i >= 0; $i--) {
            $n = (int) $number[$i];
            if ($alt) {
                $n *= 2;
                if ($n > 9) {
                    $n -= 9;
                }
            }
            $sum += $n;
            $alt = !$alt;
        }

        return $sum % 10 === 0;
    }

    // getDraftOrders Api

    public function getDraftOrders(Request $request)
    {
        try {
            $storeId = current_store_id();

            if (!$storeId) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Store not selected or token invalid.',
                ], 400);
            }

            if (!$request->boolean('isDraft')) {
                return response()->json([
                    'status'  => false,
                    'message' => 'isDraft must be true',
                ], 400);
            }

            $store = app(\App\Services\StoreIdentity::class)->storeModelForStoreId((int) $storeId); // by stores.legacy_store_id

            $channelName = $store?->name;

            $orders = Order::query()
                ->with([
                    'items' => function ($q) {
                        $q->select('id', 'order_id', 'product_id', 'quantity', 'price', ...\App\Services\StockPolicy::orderItemColumns(), ...\App\Support\OrderItemChoices::columns())
                            ->with([
                                'product' => function ($p) {
                                    $p->with([
                                        'images',
                                        'brand',
                                        'categories:id',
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
                ])
                ->withCount('messages')
                ->where('store_id', $storeId)
                ->where('is_draft', 1)
                ->latest('id')
                ->get();

            $data = collect(OrderResource::collection($orders)->resolve())
                ->map(function (array $item) use ($channelName) {
                    $billingPm = $item['billingInformation']['paymentMethod']
                        ?? $item['billingInformation']['payment_method']
                        ?? null;

                    $hasPayment = !empty($item['payment']) || (!empty($billingPm) && strtolower((string) $billingPm) !== 'n/a');

                    if ($hasPayment) {
                        $item['paymentMethod'] = [
                            'method'          => $billingPm ?: 'Credit Card (Via Stripe)',
                            'paymentStatus'   => $item['payment']['payment_status'] ?? null,
                            'paymentIntentId' => $item['payment']['payment_intent_id'] ?? $item['payment']['stripe_session_id'] ?? null,
                            'amount'          => $item['payment']['amount'] ?? null,
                            'riskLevel'       => $item['payment']['risk_level'] ?? null,
                        ];
                    } else {
                        $item['paymentMethod'] = [
                            'method' => 'draft',
                        ];
                    }

                    $item['isDraft'] = true;
                    $item['shippingMethod'] = $item['shippingMethod'] ?? [
                        'provider' => $item['carrierName'] ?? null,
                        'method'   => $item['carrierCode'] ?? null,
                        'cost'     => (string) ($item['shippingCost'] ?? '0.00'),
                    ];

                    // Add channel name
                    $item['channelName'] = $channelName;

                    return $item;
                })
                ->values();

            return response()->json([
                'status'  => true,
                'message' => 'Draft orders retrieved successfully',
                'data'    => $data,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Something went wrong',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    // public function deleteDraftOrder(Request $request, $id)
    // {
    //     try {
    //         $storeId = current_store_id();

    //         if (!$storeId) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Store not selected or token invalid.',
    //             ], 400);
    //         }

    //         $order = Order::query()
    //             ->where('store_id', $storeId)
    //             ->where('is_draft', 1)
    //             ->find($id);

    //         if (!$order) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Draft order not found.',
    //             ], 404);
    //         }

    //         $order->delete(); // SoftDeletes — row delete nahi hoti, deleted_at set hota hai

    //         return response()->json([
    //             'status'  => true,
    //             'message' => 'Draft order deleted successfully',
    //         ]);
    //     } catch (\Exception $e) {
    //         return response()->json([
    //             'status'  => false,
    //             'message' => 'Something went wrong',
    //             'error'   => $e->getMessage(),
    //         ], 500);
    //     }
    // }


    public function updateFromDashboard(Request $request, $orderId)
    {
        $storeId = current_store_id();
        if (!$storeId) {
            return response()->json(['status' => false, 'message' => 'Store not selected'], 400);
        }

        $validated = $request->validate([
            'customerId'     => 'nullable|exists:customers,id',
            'customerGroup'  => 'nullable|string|max:255',
            'receiveOffers'  => 'nullable|boolean',
            'comments'       => 'nullable|string|max:1000',
            'staffNotes'     => 'nullable|string|max:1000',
            'staff_notes'    => 'nullable|string|max:1000',
            'isDraft'        => 'nullable|boolean',
            'billingSame'    => 'nullable|boolean',
            'newsletter'     => 'nullable|boolean',
            'couponCode'     => 'nullable|string|max:255',
            'discountAmount' => 'nullable|numeric',
            'deviceType'     => 'nullable|string|max:1000',
            'userType'       => 'nullable|string|max:50',
            'emailInvoice'   => 'nullable|boolean',

            'billingAddress' => 'nullable|array',
            'billingInformation' => 'nullable|array',
            'paymentMethod' => 'nullable|array',

            'products' => 'nullable|array|min:1',
            'products.*.productId'  => 'required_without:products.*.product_id|exists:products,id',
            'products.*.product_id' => 'required_without:products.*.productId|exists:products,id',
            'products.*.quantity'   => 'required_with:products|integer|min:1',
            'products.*.price'      => 'nullable|numeric|min:0',

            'shippingDestinations' => 'nullable|array',
            'shippingMethod' => 'nullable|array',
            'shippingMethod.name' => 'nullable|string|max:255',
            'shippingMethod.type' => 'nullable|string|max:50',

            // Recalculation as in add order (all optional; see
            // docs/order-edit-frontend-integration.md).
            'coupon'            => 'nullable|array',
            'coupon.id'         => 'required_with:coupon|integer',
            'coupon.couponCode' => 'required_with:coupon|string',
            'manualDiscount'    => 'nullable|numeric|min:0',
            'methodId'          => 'nullable|integer|min:1',
            'method_id'         => 'nullable|integer|min:1',
            'serviceType'       => 'nullable|string|max:255',
            'service_type'      => 'nullable|string|max:255',
            'destination'       => 'nullable|array',
            'destination.country_code' => 'nullable|string|size:2',
            'destination.countryCode'  => 'nullable|string|size:2',
            'destination.state'        => 'nullable|string|max:255',
            'destination.city'         => 'nullable|string|max:255',
            'destination.postal_code'  => 'nullable|string|max:50',
            'destination.postalCode'   => 'nullable|string|max:50',
            'preview'           => 'nullable|boolean',
        ]);
        // validated() keeps only the ruled keys (name, type); the method, its cost
        // and its data are read below, as add order reads them.
        if (isset($validated['shippingMethod'])) {
            $validated['shippingMethod'] = $request->input('shippingMethod');
        }

        // Shipping inputs as add order / order-calculate take them.
        $quoteMethodId    = $validated['methodId'] ?? $validated['method_id'] ?? null;
        $quoteServiceType = $validated['serviceType'] ?? $validated['service_type'] ?? null;
        $quoteDestination = isset($validated['destination']) && is_array($validated['destination'])
            ? \App\Support\CheckoutDestination::normalize($validated['destination'])
            : null;
        // "Custom" (staff name and cost) or "None" shipping.
        $shippingOption = $this->dashboardShippingOption($validated['shippingMethod'] ?? null);
        if ($shippingOption instanceof \Illuminate\Http\JsonResponse) {
            return $shippingOption;
        }
        $isPreview = (bool) ($validated['preview'] ?? false);

        try {
            DB::beginTransaction();

            $user  = auth('sanctum')->user();
            // Order number, or a draft's internal id. The lookup hint is the
            // ?isDraft=1|0 query parameter; the body field isDraft keeps its
            // meaning (the draft state to save, e.g. false to place a draft).
            $order = $this->findSharedOrder($request, Order::where('store_id', $storeId), $orderId);
            if ($order instanceof \Illuminate\Http\JsonResponse) {
                DB::rollBack();
                return $order;
            }

            // Snapshot for the staff action log (order edit).
            $logOrderBefore = $order->getAttributes();
            $logItemsBefore = $order->items()->get(['product_id', 'quantity', 'price'])
                ->map(fn ($i) => $i->product_id . 'x' . $i->quantity . '@' . (float) $i->price)
                ->sort()->values()->implode(',');

            $wasDraft = (bool) $order->is_draft;
            $isDraft  = $request->exists('isDraft') ? (bool) $validated['isDraft'] : $wasDraft;

            // Amounts stay in the currency the order was placed in.
            $orderExchangeRate = (float) ($order->exchange_rate ?: 1) ?: 1.0;
            $orderCurrencyCode = strtoupper((string) ($order->currency_code ?: 'USD'));
            $lineDecimals      = app(\App\Services\CurrencyPrecision::class)->decimals($storeId, $orderCurrencyCode);

            $customerId = $validated['customerId'] ?? $order->customer_id;
            $customer   = Customer::where('store_id', $storeId)->findOrFail($customerId);
            \App\Services\Catalog\PriceContext::forCustomer($customer);
            \App\Services\Catalog\PriceContext::useCurrency($orderCurrencyCode);
            // Lines already on the order are kept as they are.
            if ($problem = $this->optionsProblem((int) $storeId, $validated['products'] ?? [], $order->items()->pluck('product_id')->map(fn ($id) => (int) $id)->all())) {
                return $problem;
            }

            if ($request->exists('customerGroup') || $request->exists('receiveOffers')) {
                $customer->update([
                    'customer_group'        => $validated['customerGroup'] ?? $customer->customer_group,
                    'receive_review_emails' => $validated['receiveOffers'] ?? $customer->receive_review_emails,
                ]);
            }

            $formAddress  = $validated['billingAddress'] ?? [];
            $billingInput = $validated['billingInformation'] ?? [];
            $shippingMethod = $validated['shippingMethod'] ?? $request->input('shippingMethod', []);

            $shippingCost = isset($shippingMethod['cost']) || isset($shippingMethod['total_charge'])
                ? (float) ($shippingMethod['cost'] ?? $shippingMethod['total_charge'])
                : (float) $order->shipping_cost;

            $shippingProvider = $shippingMethod['provider']
                ?? $shippingMethod['method']
                ?? $order->shipping_provider;

            $shippingMethodId = is_numeric($shippingMethod['method'] ?? null)
                ? (int) $shippingMethod['method']
                : $order->shipping_method;

            if ($request->exists('billingInformation') && $order->billingInformation) {
                $billing = $order->billingInformation;
                $billing->update([
                    'first_name'      => $billingInput['firstName'] ?? $billing->first_name,
                    'last_name'       => $billingInput['lastName'] ?? $billing->last_name,
                    'company_name'    => $billingInput['companyName'] ?? $billing->company_name,
                    'email'           => $billingInput['email'] ?? $billing->email,
                    'phone'           => $billingInput['phone'] ?? $billing->phone,
                    'address_line_1'  => $billingInput['addressLine1'] ?? $billing->address_line_1,
                    'address_line_2'  => $billingInput['addressLine2'] ?? $billing->address_line_2,
                    'city'            => $billingInput['city'] ?? $billing->city,
                    'state'           => $billingInput['state'] ?? $billing->state,
                    'zip'             => $billingInput['zip'] ?? $billing->zip,
                    'country'         => $billingInput['country'] ?? $billing->country,
                    'payment_method'  => $validated['paymentMethod']['method']
                        ?? $billingInput['paymentMethod']
                        ?? $billing->payment_method,
                    'shipping_method' => $shippingProvider ?? $billingInput['shippingMethod'] ?? $billing->shipping_method,
                    'shipping_data'   => $shippingMethod['data'] ?? $billing->shipping_data,
                ]);
            }

            if (!empty($formAddress)) {
                $old = $order->billing_address ?? [];
                if (is_string($old)) {
                    $old = json_decode($old, true) ?? [];
                }
                $first = $formAddress['firstName'] ?? ($old['firstName'] ?? null);
                $last  = $formAddress['lastName'] ?? ($old['lastName'] ?? null);

                $order->update([
                    'billing_address' => array_merge($old, [
                        'name'         => $formAddress['name'] ?? (trim(($first ?? '') . ' ' . ($last ?? '')) ?: ($old['name'] ?? null)),
                        'firstName'    => $first,
                        'lastName'     => $last,
                        'companyName'  => $formAddress['companyName'] ?? ($old['companyName'] ?? null),
                        'email'        => $formAddress['email'] ?? ($old['email'] ?? null),
                        'phone'        => $formAddress['phone'] ?? ($old['phone'] ?? null),
                        'addressLine1' => $formAddress['addressLine1'] ?? ($old['addressLine1'] ?? null),
                        'addressLine2' => $formAddress['addressLine2'] ?? ($old['addressLine2'] ?? null),
                        'city'         => $formAddress['city'] ?? ($old['city'] ?? null),
                        'state'        => $formAddress['state'] ?? ($old['state'] ?? null),
                        'zip'          => $formAddress['zip'] ?? ($old['zip'] ?? null),
                        'country'      => $formAddress['country'] ?? ($old['country'] ?? null),
                    ]),
                ]);
            }

            $products = [];
            $itemsTotal = (float) $order->items()->sum(\DB::raw('price * quantity'));

            if (!empty($validated['products'])) {
                // Quantities and unit prices before the edit: a line sent
                // without a price keeps the price the order was placed with.
                $backorders  = \App\Services\StockPolicy::ready();
                $oldItems    = $order->items()->get(['product_id', 'quantity', 'price', ...($backorders ? ['quantity_backordered'] : [])]);
                $oldBackordered = $oldItems->groupBy('product_id')->map(fn ($rows) => (int) $rows->sum('quantity_backordered'));
                $newItems    = [];
                $oldQuantity = $oldItems->groupBy('product_id')->map(fn ($rows) => (int) $rows->sum('quantity'));
                $oldPrice    = $oldItems->keyBy('product_id')->map(fn ($row) => (float) $row->price);
                // What was chosen and promised when it was ordered stays on the line.
                $oldChoices  = \App\Support\CatalogFeatures::ready()
                    ? $order->items()->get()->keyBy('product_id')->map(fn ($row) => $row->only(\App\Support\OrderItemChoices::columns()))
                    : collect();

                $order->items()->delete();
                $itemsTotal = 0;

                // A placed order holds its stock (reserved at checkout);
                // a draft holds none. Only the difference is applied.
                $holdsStock  = !$wasDraft && !$isDraft;
                $newQuantity = [];
                $editedQuantities = \App\Services\ProductPricing::quantities($validated['products']);

                foreach ($validated['products'] as $item) {
                    $productId = $item['productId'] ?? $item['product_id'];
                    $product   = Product::where('store_id', $storeId)->findOrFail($productId);
                    $qty       = (int) $item['quantity'];
                    $price     = isset($item['price'])
                        ? round((float) $item['price'], $lineDecimals)
                        : ($oldPrice[$product->id] ?? round(
                            \App\Services\Shipping\ShippingPackageBuilder::catalogPrice($product, $editedQuantities[(int) $product->id] ?? $qty) * $orderExchangeRate,
                            $lineDecimals
                        ));
                    $newQuantity[$product->id] = ($newQuantity[$product->id] ?? 0) + $qty;

                    $newItems[$product->id][] = OrderItem::create([
                        'order_id'   => $order->id,
                        'product_id' => $product->id,
                        'quantity'   => $qty,
                        'price'      => $price,
                        'total'      => $price * $qty,
                        'store_id'   => $storeId,
                    ] + ($oldChoices[$product->id] ?? []));

                    $itemsTotal += $price * $qty;
                    $products[] = [
                        'product_id' => $product->id,
                        'quantity'   => $qty,
                        'price'      => $price,
                    ];
                }

                if ($holdsStock) {
                    $stock = app(\App\Services\InventoryStock::class);
                    $stockProductIds = array_unique(array_merge(
                        array_keys($newQuantity),
                        $oldQuantity->keys()->map(fn ($id) => (int) $id)->all()
                    ));
                    foreach ($stockProductIds as $stockProductId) {
                        $held = (int) ($oldQuantity[$stockProductId] ?? 0);
                        $wanted = $newQuantity[$stockProductId] ?? 0;
                        $heldBackordered = (int) ($oldBackordered[$stockProductId] ?? 0);
                        if ($held === $wanted && $heldBackordered === 0) {
                            continue;
                        }
                        $stockProduct = Product::where('store_id', $storeId)->find($stockProductId);
                        if (!$stockProduct) {
                            continue;
                        }
                        // Removed or reduced lines return their stock, units
                        // on backorder first.
                        $backordered = $stock->change($stockProduct, $held, $heldBackordered, $wanted);
                        if ($backordered === null) {
                            DB::rollBack();
                            return response()->json([
                                'status'    => false,
                                'message'   => "Insufficient stock for {$stockProduct->name}.",
                                'productId' => (int) $stockProduct->id,
                            ], 422);
                        }
                        $stock->recordLines(collect($newItems[$stockProductId] ?? []), $stockProduct, $backordered);
                    }
                    $stock->refreshOrder($order);
                }
            } else {
                $products = $order->items->map(fn($i) => [
                    'product_id' => $i->product_id,
                    'quantity'   => $i->quantity,
                    'price'      => $i->price,
                ])->all();
            }

            // ===================== RECALCULATION (as add order) =====================
            $productsEdited = !empty($validated['products']);
            $orderBilling   = $order->billingInformation()->first();
            $savedRate      = $orderBilling?->shipping_data;
            if (is_string($savedRate)) {
                $savedRate = json_decode($savedRate, true);
            }
            $savedRate = is_array($savedRate) ? $savedRate : [];

            $manualDiscount = $request->exists('manualDiscount')
                ? round((float) ($validated['manualDiscount'] ?? 0), $lineDecimals)
                : (float) ($order->manual_discount ?? 0);

            // Coupon: `coupon` applies (or replaces) one, validated as add
            // order does; `coupon: null` removes it. When products or
            // shipping change, the order's own coupon is recalculated.
            // couponCode / discountAmount without `coupon` keep their old
            // meaning (stored as sent).
            $originalCouponCode = $order->coupon_code;
            $couponMode  = 'keep';
            $couponModel = null;
            if ($request->exists('coupon')) {
                if (empty($validated['coupon'])) {
                    $couponMode = 'remove';
                } else {
                    $couponModel = \App\Models\CouponCode::where('store_id', $storeId)
                        ->where('id', $validated['coupon']['id'])
                        ->where('couponCode', $validated['coupon']['couponCode'])
                        ->where('enabled', true)
                        ->first();
                    if (!$couponModel) {
                        DB::rollBack();
                        return response()->json(['status' => false, 'message' => 'Invalid coupon'], 404);
                    }
                    $couponMode = 'apply';
                }
            } elseif ($request->exists('couponCode') || $request->exists('discountAmount')) {
                $couponMode = 'legacy';
            }

            // Shipping: "custom" / "none", a server quote for methodId +
            // destination (as add order), or the cost sent (as before).
            $shippingEdited   = false;
            $shippingSnapshot = null;
            if ($shippingOption) {
                $shippingCost     = round($shippingOption['cost'], $lineDecimals);
                $shippingProvider = $shippingOption['type'];
                $shippingSnapshot = self::dashboardShippingOptionData($shippingOption, (float) $shippingCost);
                $shippingEdited   = true;
            } elseif ($quoteMethodId && !empty($quoteDestination)) {
                $quoteCoupon = $couponModel
                    ?? ($couponMode === 'keep' && $originalCouponCode
                        ? \App\Models\CouponCode::where('store_id', $storeId)->where('couponCode', $originalCouponCode)->where('enabled', true)->first()
                        : null);
                try {
                    $packageInfo = app(\App\Services\Shipping\ShippingPackageBuilder::class)->build(
                        (int) $storeId,
                        \App\Services\Shipping\ShippingPackageBuilder::dashboardLines($products, $orderExchangeRate),
                        $this->shippingMerchandiseDiscount(
                            $quoteCoupon,
                            $this->couponItems($products),
                            ['exchangeRate' => $orderExchangeRate, 'currencyCode' => $orderCurrencyCode, 'manualDiscount' => $manualDiscount, 'userId' => $customer->user_id, 'countryCode' => $quoteDestination['country_code'] ?? null, 'state' => $quoteDestination['state'] ?? null, 'postalCode' => $quoteDestination['postal_code'] ?? null, 'shippingMethodId' => $quoteMethodId],
                            $orderExchangeRate,
                            $manualDiscount / $orderExchangeRate
                        ),
                        true
                    );
                } catch (\RuntimeException $e) {
                    DB::rollBack();
                    return response()->json(['status' => false, 'message' => $e->getMessage()], 422);
                }
                $ratesResponse = app(\App\Services\FedEx\ShippingRateService::class)->getCheckoutShippingRates(
                    $quoteDestination,
                    $packageInfo,
                    $storeId,
                    null,
                    $orderCurrencyCode,
                    (int) $quoteMethodId,
                    !empty($quoteServiceType) ? (string) $quoteServiceType : null
                );
                $matchedRate = null;
                foreach ($ratesResponse['rates'] ?? [] as $rate) {
                    if ((int) ($rate['method_id'] ?? 0) === (int) $quoteMethodId
                        && (empty($quoteServiceType) || ($rate['service_type'] ?? '') === $quoteServiceType)) {
                        $matchedRate = $rate;
                        break;
                    }
                }
                if (!$matchedRate) {
                    DB::rollBack();
                    return response()->json([
                        'status'  => false,
                        'message' => ($ratesResponse['code'] ?? null) === 'SHIPPING_CURRENCY_CONVERSION_FAILED'
                            ? 'Shipping rates could not be converted to the selected currency.'
                            : 'The selected shipping method is not available for this destination.',
                    ], 422);
                }
                $shippingCost     = (float) $matchedRate['total_charge'];
                $shippingProvider = $matchedRate['service_type'] ?? $shippingProvider;
                $shippingMethodId = (int) $quoteMethodId;
                $rateName         = $matchedRate['display_name'] ?? $shippingProvider;
                $shippingSnapshot = $this->shippingRateSnapshot($matchedRate, [
                    'display_name' => $rateName,
                    'label'        => $rateName,
                    'data'         => $rateName,
                ]);
                $shippingEdited   = true;
            } elseif (isset($shippingMethod['cost']) || isset($shippingMethod['total_charge'])) {
                $shippingEdited = true;
            }

            // The order's own coupon is recalculated when products or shipping change.
            if ($couponMode === 'keep' && ($productsEdited || $shippingEdited) && $originalCouponCode) {
                $couponModel = \App\Models\CouponCode::where('store_id', $storeId)
                    ->where('couponCode', $originalCouponCode)
                    ->where('enabled', true)
                    ->first();
                if ($couponModel) {
                    $couponMode = 'reapply';
                }
            }

            $discount = $couponMode === 'legacy' && $request->exists('discountAmount')
                ? (float) $validated['discountAmount']
                : (float) ($order->discountAmount ?? 0);
            $couponCodeToSave = $couponMode === 'legacy' && $request->exists('couponCode')
                ? ($validated['couponCode'] ?? null)
                : $originalCouponCode;
            $couponItemDiscount = $discount;
            $couponWarning = null;

            if ($couponMode === 'remove') {
                $discount = 0.0;
                $couponItemDiscount = 0.0;
                $couponCodeToSave = null;
            } elseif ($couponMode === 'apply' || $couponMode === 'reapply') {
                // This order's own use of the coupon must not count against
                // its usage limits: it is cleared inside this transaction.
                if ($originalCouponCode !== null) {
                    $order->coupon_code = null;
                    $order->saveQuietly();
                }
                $shippingTo = $orderBilling;
                $couponResult = app(\App\Services\CouponDiscountCalculator::class)->calculate($couponModel, $this->couponItems($products), [
                    'shippingCost'     => (float) $shippingCost,
                    'handlingFee'      => $shippingEdited
                        ? $this->separateHandlingFee($matchedRate ?? null)
                        : $this->separateHandlingFee(null, $order),
                    'exchangeRate'     => $orderExchangeRate,
                    'currencyCode'     => $orderCurrencyCode,
                    'manualDiscount'   => $manualDiscount,
                    'userId'           => $customer->user_id,
                    'email'            => data_get($order->billing_address, 'email') ?? $shippingTo?->email ?? $customer->email,
                    'countryCode'      => $quoteDestination['country_code'] ?? \App\Services\CouponDiscountCalculator::countryCode($shippingTo?->country),
                    'state'            => $quoteDestination['state'] ?? $shippingTo?->state,
                    'postalCode'       => $quoteDestination['postal_code'] ?? $shippingTo?->zip,
                    'shippingMethodId' => $quoteMethodId ?? ($savedRate['method_id'] ?? null),
                ]);
                if ($couponResult['valid']) {
                    $discount = (float) $couponResult['discount'];
                    $couponItemDiscount = (float) $couponResult['itemDiscount'];
                    $couponCodeToSave = $couponModel->couponCode;
                } elseif ($couponMode === 'apply') {
                    DB::rollBack();
                    return response()->json(['status' => false, 'message' => $couponResult['message']], 422);
                } else {
                    // The order's coupon no longer applies (expired, minimum
                    // not met, ...): its discount is kept as placed.
                    $couponWarning = $couponResult['message'];
                }
            }

            $staffNotes = $validated['staffNotes'] ?? $validated['staff_notes'] ?? $order->staff_notes;

            // The total is recalculated only when an amount was edited
            // (products, shipping, coupon / discount or manual discount); any
            // other edit keeps the total the order was placed with. Same
            // formula as add order: items + shipping - coupon discount -
            // manual discount (at most the items after the coupon), never < 0.
            $amountsEdited = $productsEdited || $shippingEdited
                || $couponMode !== 'keep'
                || $request->exists('manualDiscount');
            $appliedManualDiscount = $amountsEdited
                ? round(min(max(0.0, $manualDiscount), max(0.0, $itemsTotal - $couponItemDiscount)), $lineDecimals)
                : (float) ($order->manual_discount ?? 0);
            $totalAmount = $amountsEdited
                ? max(0, round($itemsTotal + $shippingCost - $discount - $appliedManualDiscount
                    // Kept as placed: promotions, redeemed and bought gift certificates.
                    - (float) $order->promotion_discount - (float) $order->gift_certificate_amount + (float) $order->gift_certificate_purchases, $lineDecimals))
                : (float) $order->total_amount;

            if ($shippingSnapshot !== null && $orderBilling) {
                $orderBilling->update([
                    'shipping_method' => $shippingProvider,
                    'shipping_data'   => $shippingSnapshot,
                ]);
            }

            $order->update([
                'customer_id'       => $customer->id,
                'comments'          => $request->exists('comments') ? ($validated['comments'] ?? null) : $order->comments,
                'staff_notes'       => ($request->exists('staffNotes') || $request->exists('staff_notes'))
                    ? $staffNotes
                    : $order->staff_notes,
                'billing_same'      => $request->exists('billingSame') ? $validated['billingSame'] : $order->billing_same,
                'newsletter'        => $request->exists('newsletter') ? $validated['newsletter'] : $order->newsletter,
                'device_type'       => $validated['deviceType'] ?? $order->device_type,
                'user_type'         => $validated['userType'] ?? $order->user_type,
                'coupon_code'       => $couponCodeToSave,
                'discountAmount'    => $discount,
                'manual_discount'   => $appliedManualDiscount,
                'shipping_cost'     => $shippingCost,
                'shipping_provider' => $shippingProvider,
                'shipping_method'   => $shippingMethodId,
                'total_amount'      => $totalAmount,
                'is_draft'          => $isDraft,
                'isdrafturl'        => $isDraft ? $order->isdrafturl : null,
            ]);

            // preview: the recalculated amounts, nothing saved (as
            // order-calculate is to add order).
            if ($isPreview) {
                DB::rollBack();
                return response()->json([
                    'status'  => true,
                    'message' => 'Order edit preview. Nothing was saved.',
                    'data'    => [
                        'currencyCode'   => $orderCurrencyCode,
                        'currencySymbol' => $order->currency_symbol,
                        'products'       => array_map(fn ($line) => [
                            'productId' => (int) $line['product_id'],
                            'quantity'  => (int) $line['quantity'],
                            'price'     => (float) $line['price'],
                            'lineTotal' => round((float) $line['price'] * (int) $line['quantity'], $lineDecimals),
                        ], $products),
                        'subtotal'       => round($itemsTotal, $lineDecimals),
                        'shippingCost'   => round((float) $shippingCost, $lineDecimals),
                        'shippingMethod' => $shippingSnapshot['display_name'] ?? $shippingProvider,
                        'couponCode'     => $couponCodeToSave,
                        'discountAmount' => round($discount, $lineDecimals),
                        'manualDiscount' => $appliedManualDiscount,
                        'totalAmount'    => round((float) $totalAmount, $lineDecimals),
                        'previousTotal'  => round((float) ($logOrderBefore['total_amount'] ?? 0), $lineDecimals),
                        'couponWarning'  => $couponWarning,
                    ],
                ]);
            }

            // A draft placed from the dashboard becomes a placed order and is
            // identified by its order number from now on, as orders created
            // by storeFromDashboard are. Existing numbers are never changed.
            if ($wasDraft && !$isDraft) {
                app(\App\Services\OrderNumberGenerator::class)->assign($order, (int) $storeId);
            }

            if ($isDraft) {
                // The storefront user linked to this customer lives in the
                // tenant users table. On dashboard routes User defaults to
                // the central connection (no store_id column), so use the
                // tenant relationship, as storeFromDashboard does, and keep
                // the store check.
                $cartUser = $customer->user;
                if ($cartUser && (int) $cartUser->store_id !== (int) $storeId) {
                    $cartUser = null;
                }

                if (!$cartUser && !empty($customer->user_id)) {
                    $cartUser = User::on('tenant')
                        ->where('store_id', $storeId)
                        ->where('id', $customer->user_id)
                        ->first();
                }

                if (empty($order->isdrafturl) || !$wasDraft) {
                    $quoteUrl = $this->draftQuote->makeDraftQuoteUrl(
                        $order->fresh('customer'),
                        $cartUser ?? null,
                        $storeId
                    );
                    $order->update(['isdrafturl' => $quoteUrl]);
                }

                // This draft's quote token, read from its quote URL as the
                // draft save writes it: its cart rows, saved shipping and
                // checkout form belong to it (never the shopper's normal cart).
                $draftUrl = (string) ($order->isdrafturl ?? '');
                $quoteToken = str_contains($draftUrl, 'quoteToken=')
                    ? substr($draftUrl, strpos($draftUrl, 'quoteToken=') + 11)
                    : null;

                if ($cartUser && $quoteToken && !empty($validated['products'])) {
                    // Products sent with a staff-set price ("Manually set the price").
                    $sentPrice = [];
                    foreach ($validated['products'] as $raw) {
                        if (isset($raw['price'])) {
                            $sentPrice[(int) ($raw['productId'] ?? $raw['product_id'])] = true;
                        }
                    }

                    $keptCartIds = [];
                    foreach ($products as $item) {
                        $draftCart = Cart::where('store_id', $storeId)
                            ->where('user_id', $cartUser->id)
                            ->where('quote_token', $quoteToken)
                            ->where('isdraftcart', 1)
                            ->where('product_id', $item['product_id'])
                            ->first();

                        if ($draftCart) {
                            $draftCart->update(['quantity' => $item['quantity']]);
                        } else {
                            $draftCart = Cart::create([
                                'store_id'    => $storeId,
                                'user_id'     => $cartUser->id,
                                'product_id'  => $item['product_id'],
                                'quantity'    => $item['quantity'],
                                'isdraftcart' => 1,
                                'quote_token' => $quoteToken,
                            ]);
                        }
                        $keptCartIds[] = $draftCart->id;

                        // The draft's staff-set price, as the draft save keeps it
                        // (the storefront prices the quote from it).
                        $override = OrderCartItemProduct::query()
                            ->where('order_id', $order->id)
                            ->where('product_id', $item['product_id'])
                            ->latest('id')
                            ->first();
                        if (isset($sentPrice[(int) $item['product_id']])) {
                            OrderCartItemProduct::create([
                                'order_id'   => $order->id,
                                'user_id'    => $cartUser->id,
                                'product_id' => $item['product_id'],
                                'cart_id'    => $draftCart->id,
                                'price'      => $item['price'],
                                'qty'        => $item['quantity'],
                            ]);
                        } elseif ($override) {
                            $override->update(['cart_id' => $draftCart->id, 'qty' => $item['quantity']]);
                        }
                    }

                    // Products removed from the draft leave its cart.
                    $removedCarts = Cart::where('store_id', $storeId)
                        ->where('user_id', $cartUser->id)
                        ->where('quote_token', $quoteToken)
                        ->where('isdraftcart', 1)
                        ->whereNotIn('id', $keptCartIds);
                    OrderCartItemProduct::query()
                        ->where('order_id', $order->id)
                        ->whereIn('cart_id', (clone $removedCarts)->pluck('id'))
                        ->delete();
                    $removedCarts->delete();
                }

                if ($request->exists('billingAddress') || $request->exists('billingInformation') || $request->exists('shippingMethod')) {
                    $sessionId  = $request->header('X-Session-ID') ?? session()->getId();
                    $formUserId = $cartUser?->id ?? $customer->user_id ?? $user?->id;

                    CheckoutFormData::create([
                        'store_id'           => $storeId,
                        'user_id'            => $formUserId,
                        'session_id'         => $sessionId,
                        'quote_token'        => $quoteToken ?? null,
                        'billing_form_data'  => $formAddress,
                        'shipping_form_data' => $billingInput,
                    ]);

                    $cartIds = [];
                    if ($cartUser && $quoteToken) {
                        // This draft's cart rows only.
                        $cartIds = Cart::where('store_id', $storeId)
                            ->where('user_id', $cartUser->id)
                            ->where('quote_token', $quoteToken)
                            ->where('isdraftcart', 1)
                            ->pluck('id')
                            ->values()
                            ->all();
                    }

                    CartShippingRate::create([
                        'store_id'     => $storeId,
                        'user_id'      => $formUserId,
                        'session_id'   => $sessionId,
                        'quote_token' => $quoteToken ?? null,
                        'cart_ids'     => $cartIds,
                        // The selected shipping method (order-calculate's method_id).
                        'shipping_method_id' => \App\Models\ShippingMethod::idForStore(
                            $shippingMethod['method_id'] ?? $shippingMethodId,
                            (int) $storeId
                        ),
                        'country'      => $billingInput['country'] ?? null,
                        'state'        => $billingInput['state'] ?? null,
                        'city'         => $billingInput['city'] ?? null,
                        'zip'          => $billingInput['zip'] ?? null,
                        'service_type' => $shippingMethod['service_type'] ?? $shippingMethod['method'] ?? 'custom',
                        'method_type'  => $shippingMethod['method_type'] ?? $shippingMethod['method'] ?? $shippingProvider ?? 'custom',
                        'total_charge' => (float) ($shippingMethod['total_charge'] ?? $shippingMethod['cost'] ?? $shippingCost),
                    ]);
                }
            }

            DB::commit();

            // The full order, as show-order returns it.
            $order->refresh()->load([
                'items.product.images', 'items.product.brand', 'items.product.categories:id',
                'billingInformation', 'customer',
                'notes:id,order_id,note',
                'payment',
                'shipment:id,order_id,tracking_number,tracking_carrie,date_shipped,shipping_method,shipped_by,packing_slip_note',
                'manualDiscounts:id,order_id,discount_amount',
            ])->loadCount('messages');

            // ===================== STAFF LOG: ORDER EDITED =====================
            try {
                $logFields = [
                    'customer_id', 'comments', 'staff_notes', 'billing_same', 'newsletter', 'device_type',
                    'user_type', 'coupon_code', 'discountAmount', 'manual_discount', 'shipping_cost', 'shipping_provider',
                    'shipping_method', 'total_amount', 'is_draft', 'billing_address',
                ];
                $logChanges = \App\Services\StoreLogService::diff(
                    array_intersect_key($logOrderBefore, array_flip($logFields)),
                    array_intersect_key($order->getAttributes(), array_flip($logFields))
                );
                $logItemsAfter = $order->items
                    ->map(fn ($i) => $i->product_id . 'x' . $i->quantity . '@' . (float) $i->price)
                    ->sort()->values()->implode(',');
                if ($logItemsAfter !== $logItemsBefore) {
                    $logChanges['items'] = ['old' => $logItemsBefore, 'new' => $logItemsAfter];
                }
                if ($request->exists('billingInformation')) {
                    $logChanges['shipping_address'] = ['old' => null, 'new' => 'updated'];
                }

                if (!empty($logChanges)) {
                    \App\Services\StoreLogService::staffOrderAction(
                        $order,
                        ((bool) $order->is_draft ? 'Draft order #' : 'Order #') . \App\Services\StoreLogService::orderNumber($order)
                            . ' edited | Changes: ' . implode(', ', array_keys($logChanges)),
                        'order_update',
                        array_map(fn ($c) => $c['old'], $logChanges),
                        array_map(fn ($c) => $c['new'], $logChanges)
                    );
                    if (!$order->is_draft && !$wasDraft) {
                        $labels = [
                            'comments' => 'Order comments', 'staff_notes' => 'Staff notes', 'coupon_code' => 'Coupon',
                            'discountAmount' => 'Coupon discount', 'manual_discount' => 'Discount', 'shipping_cost' => 'Shipping cost',
                            'shipping_method' => 'Shipping method', 'total_amount' => 'Total', 'billing_address' => 'Billing address',
                            'shipping_address' => 'Shipping address', 'items' => 'Items', 'customer_id' => 'Customer',
                        ];
                        $changed = array_values(array_intersect_key($labels, $logChanges));
                        $money = fn ($value) => ($order->currency_symbol ?: '') . app(\App\Services\CurrencyPrecision::class)
                            ->number((string) $value, $order->store_id, $order->currency_code);
                        OrderTimeline::addEvent($order->id, $order->store_id, 'order_updated', 'Order edited', array_filter([
                            'changes'        => implode(', ', $changed),
                            'previous_total' => isset($logChanges['total_amount']) ? $money($logChanges['total_amount']['old'] ?? 0) : null,
                            'new_total'      => isset($logChanges['total_amount']) ? $money($order->total_amount) : null,
                        ]) + self::timelineStaff(), 'dot');
                    }
                }
            } catch (\Throwable $logEx) {
                Log::warning('Order edit staff log failed', ['error' => $logEx->getMessage()]);
            }

            // A draft placed from the dashboard is now a placed order: send
            // its confirmation, as an order placed from the dashboard gets,
            // unless "email invoice" is off. Saving a draft sends nothing.
            if ($wasDraft && !$isDraft) {
                $emailInvoice = $request->exists('emailInvoice')
                    ? (bool) ($validated['emailInvoice'] ?? true)
                    : ($order->email_invoice ?? true);
                if ($emailInvoice) {
                    app(\App\Services\DashboardOrderEmail::class)->sendOrderPlaced(
                        $order,
                        $order->customer ?? $customer,
                        (int) $storeId,
                        data_get($order->billing_address, 'email') ?? $customer->email,
                        ['user_id' => $user?->id, 'customer_type' => 'registered', 'email' => data_get($order->billing_address, 'email') ?? $customer->email],
                        'DASHBOARD DRAFT PLACED EMAIL FAILED'
                    );
                }
                $this->sendHeldWelcomeEmail($order, $customer, (int) $storeId);
            } elseif (!$isDraft && !$wasDraft && $request->boolean('emailInvoice')) {
                // "Email invoice to customer" ticked on Edit order: the
                // updated invoice. A mail failure never fails the edit
                // (resendInvoice logs it).
                $this->resendInvoice($order->order_number);
            }

            return response()->json([
                'status'  => true,
                'message' => 'Order updated successfully.',
                'data'    => new OrderResource($order),
            ] + ($couponWarning !== null ? ['couponWarning' => $couponWarning] : []));
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'status'  => false,
                'message' => 'Order update failed.',
            ], 500);
        }
    }


    // public function storeNewCustomerOrder(Request $request)
    // {
    //     $storeId = current_store_id();
    //     if (!$storeId) {
    //         return response()->json(['status' => false, 'message' => 'Store not selected'], 400);
    //     }

    //     try {
    //         $validated = $request->validate([
    //             'email'          => 'required|email|unique:customers,email',
    //             'password'       => 'required|string|min:6|confirmed',
    //             'firstName'      => 'required|string|max:255',
    //             'lastName'       => 'required|string|max:255',
    //             'companyName'    => 'nullable|string|max:255',
    //             'phone'          => 'nullable|string|max:20',
    //             'receiveOffers'  => 'nullable|boolean',
    //             'customerGroup'  => 'nullable|string|max:255',
    //             'comments'       => 'nullable|string|max:1000',
    //             'staffNotes'     => 'nullable|string|max:1000',
    //             'isDraft'        => 'nullable|boolean',
    //             'deviceType'     => 'nullable|string|max:255',
    //             'userType'       => 'nullable|string|max:50',
    //             'couponCode'     => 'nullable|string|max:255',
    //             'discountAmount' => 'nullable|numeric',
    //             'manualDiscount' => 'nullable|numeric|min:0',
    //             'ipAddress'      => 'nullable|string|max:45',
    //             'orderPlaceCountry' => 'nullable|string|max:45',
    //             'billingSame'    => 'nullable|boolean',
    //             'isSaveAddressForBilling'  => 'nullable|boolean',
    //             'isSaveAddressForShipping' => 'nullable|boolean',
    //             'newsletter'     => 'nullable|boolean',
    //             'emailInvoice' => 'nullable|boolean',

    //             'billingAddress' => 'nullable|array',
    //             'billingAddress.firstName'    => 'nullable|string|max:255',
    //             'billingAddress.lastName'     => 'nullable|string|max:255',
    //             'billingAddress.name'         => 'nullable|string',
    //             'billingAddress.email'        => 'nullable|email',
    //             'billingAddress.phone'        => 'nullable|string|max:20',
    //             'billingAddress.companyName'  => 'nullable|string|max:255',
    //             'billingAddress.addressLine1' => 'nullable|string|max:255',
    //             'billingAddress.addressLine2' => 'nullable|string|max:255',
    //             'billingAddress.city'         => 'nullable|string|max:100',
    //             'billingAddress.state'        => 'nullable|string|max:100',
    //             'billingAddress.zip'          => 'nullable|string|max:20',
    //             'billingAddress.country'      => 'nullable|string|max:100',
    //             'billingAddress.saveToAddressBook' => 'nullable|boolean',

    //             'billingInformation' => 'required|array',
    //             'billingInformation.firstName'     => 'nullable|string|max:255',
    //             'billingInformation.lastName'      => 'nullable|string|max:255',
    //             'billingInformation.phone'         => 'nullable|string|max:20',
    //             'billingInformation.companyName'   => 'nullable|string|max:255',
    //             'billingInformation.addressLine1'  => 'nullable|string|max:255',
    //             'billingInformation.addressLine2'  => 'nullable|string|max:255',
    //             'billingInformation.city'          => 'nullable|string|max:100',
    //             'billingInformation.state'         => 'nullable|string|max:100',
    //             'billingInformation.zip'           => 'nullable|string|max:20',
    //             'billingInformation.country'       => 'nullable|string|max:100',
    //             'billingInformation.email'         => 'nullable|email',
    //             'billingInformation.paymentMethod' => 'nullable|string',
    //             'billingInformation.shippingMethod' => 'nullable|string',
    //             'billingInformation.saveToAddressBook' => 'nullable|boolean',

    //             'paymentMethod'                      => 'required_unless:isDraft,true,1|array',
    //             'paymentMethod.method'               => 'required_unless:isDraft,true,1|string',
    //             'paymentMethod.paymentMethodId'      => 'nullable|string',
    //             'paymentMethod.emailInvoice'         => 'nullable|boolean',
    //             'paymentMethod.cardholderName'       => 'nullable|string',
    //             'paymentMethod.creditCardNo'         => 'nullable|string',
    //             'paymentMethod.ccv2Value'            => 'nullable|string',
    //             'paymentMethod.expirationMonth'      => 'nullable|string',
    //             'paymentMethod.expirationYear'       => 'nullable|string',
    //             'paymentMethod.cardType'             => 'nullable|string',

    //             'products'              => 'required|array|min:1',
    //             'products.*.productId'  => 'required_without:products.*.product_id|integer|exists:products,id',
    //             'products.*.product_id' => 'required_without:products.*.productId|integer|exists:products,id',
    //             'products.*.quantity'   => 'required|integer|min:1',
    //             'products.*.price'      => 'nullable|numeric|min:0',

    //             'shippingDestinations'            => 'nullable|array',
    //             'shippingDestinations.*.address'  => 'required|array',
    //             'shippingDestinations.*.products' => 'required|array',

    //             'shippingMethod'          => 'nullable|array',
    //             'shippingMethod.provider' => 'nullable|string',
    //             'shippingMethod.cost'     => 'nullable',
    //             'shippingMethod.method'   => 'nullable',
    //             'shippingMethod.data'     => 'nullable|string',
    //         ]);

    //         $isDraft = (bool) ($validated['isDraft'] ?? false);
    //         $rawMethod = strtolower((string) ($validated['paymentMethod']['method'] ?? ''));
    //         $isCard = in_array($rawMethod, [
    //             'stripe',
    //             'credit_card',
    //             'card',
    //             'credit card',
    //             'credit card (via stripe)',
    //         ], true);

    //         $paymentMethodId = $validated['paymentMethod']['paymentMethodId'] ?? null;

    //         if (!$isDraft && $isCard && empty($paymentMethodId)) {
    //             $cardErrors = $this->validateStripeCard($validated['paymentMethod']);
    //             if (!empty($cardErrors)) {
    //                 return response()->json([
    //                     'status'  => false,
    //                     'message' => collect($cardErrors)->flatten()->first(),
    //                     'errors'  => $cardErrors,
    //                 ], 422);
    //             }

    //             $stripeResult = $this->createStripePaymentMethod($validated['paymentMethod']);
    //             if (!$stripeResult['ok']) {
    //                 return response()->json([
    //                     'status'  => false,
    //                     'message' => $stripeResult['message'],
    //                     'errors'  => $stripeResult['errors'] ?? null,
    //                 ], 422);
    //             }
    //             $paymentMethodId = $stripeResult['payment_method_id'];
    //         }

    //         $validated['paymentMethod']['paymentMethodId'] = $paymentMethodId;
    //     } catch (\Illuminate\Validation\ValidationException $e) {
    //         return response()->json([
    //             'status'  => false,
    //             'message' => collect($e->errors())->flatten()->first(),
    //             'errors'  => $e->errors(),
    //         ], 422);
    //     }

    //     try {
    //         DB::beginTransaction();

    //         $user = auth('sanctum')->user();

    //         $customer = Customer::create([
    //             'store_id'              => $storeId,
    //             'first_name'            => $validated['firstName'],
    //             'last_name'             => $validated['lastName'],
    //             'company_name'          => $validated['companyName'] ?? null,
    //             'phone'                 => $validated['phone'] ?? null,
    //             'email'                 => $validated['email'],
    //             'password'              => bcrypt($validated['password']),
    //             'customer_group'        => $validated['customerGroup'] ?? null,
    //             'receive_review_emails' => $validated['receiveOffers'] ?? true,
    //         ]);

    //         $storeUser = User::where('email', $validated['email'])
    //             ->where('store_id', $storeId)
    //             ->first();

    //         if (!$storeUser) {
    //             $storeUser = User::create([
    //                 'store_id'    => $storeId,
    //                 'name'        => trim($validated['firstName'] . ' ' . $validated['lastName']),
    //                 'email'       => $validated['email'],
    //                 'password'    => bcrypt($validated['password']),
    //                 'userRole'    => 2,
    //                 'customer_id' => $customer->id,
    //             ]);
    //         } else {
    //             $storeUser->customer_id = $customer->id;
    //             $storeUser->save();
    //         }

    //         if (\Illuminate\Support\Facades\Schema::hasColumn($customer->getTable(), 'user_id')) {
    //             $customer->user_id = $storeUser->id;
    //             $customer->save();
    //         }

    //         try {
    //             $store = Store::find($storeId);
    //             $frontendUrl = rtrim($store?->base_url ?? '#', '/');

    //             $resetToken = \Illuminate\Support\Facades\Password::broker()->createToken($storeUser);
    //             $resetLink  = $frontendUrl . '/auth/reset-password?token=' . $resetToken
    //                 . '&email=' . urlencode($validated['email']);

    //             Mail::to($validated['email'])->send(
    //                 new \App\Mail\WelcomeLoginMail(
    //                     $storeUser->name,
    //                     $validated['email'],
    //                     $resetLink,
    //                     $storeId
    //                 )
    //             );
    //         } catch (\Exception $mailEx) {
    //             \Log::error('NEW CUSTOMER WELCOME LOGIN EMAIL FAILED', [
    //                 'error' => $mailEx->getMessage(),
    //                 'email' => $validated['email'],
    //             ]);
    //         }

    //         $formAddress  = $validated['billingAddress'] ?? [];
    //         $billingInput = $validated['billingInformation'] ?? [];

    //         $shippingMethod   = $request->input('shippingMethod', $validated['shippingMethod'] ?? []);
    //         $shippingMethodId = is_numeric($shippingMethod['method'] ?? null)
    //             ? (int) $shippingMethod['method']
    //             : null;
    //         $shippingCost     = (float) (
    //             $shippingMethod['cost']
    //             ?? $shippingMethod['total_charge']
    //             ?? $request->input('shippingMethod.cost')
    //             ?? $request->input('shippingMethod.total_charge')
    //             ?? 0
    //         );
    //         $shippingProvider = $shippingMethod['provider']
    //             ?? $shippingMethod['method']
    //             ?? $shippingMethod['display_name']
    //             ?? null;
    //         $shippingData     = $shippingMethod['data']
    //             ?? $shippingMethod['display_name']
    //             ?? $shippingMethod['method']
    //             ?? $billingInput['shippingMethod']
    //             ?? $shippingProvider;

    //         $discount       = (float) ($validated['discountAmount'] ?? 0);
    //         $manualDiscount = (float) ($validated['manualDiscount'] ?? $request->input('manualDiscount', 0));

    //         $mapProducts = function ($items) use ($storeId) {
    //             return collect($items)->map(function ($item) use ($storeId) {
    //                 $productId = $item['product_id'] ?? $item['productId'];
    //                 $hasPrice  = array_key_exists('price', $item) && $item['price'] !== null && $item['price'] !== '';

    //                 $price = $hasPrice
    //                     ? (float) $item['price']
    //                     : (float) Product::where('store_id', $storeId)->findOrFail($productId)->price;

    //                 return [
    //                     'product_id' => $productId,
    //                     'quantity'   => (int) $item['quantity'],
    //                     'price'      => $price,
    //                 ];
    //             })->all();
    //         };

    //         $shippingDestinations = $validated['shippingDestinations'] ?? [];
    //         if (empty($shippingDestinations)) {
    //             $shippingDestinations = [[
    //                 'address'    => $billingInput,
    //                 'products'   => $validated['products'],
    //                 'staffNotes' => '',
    //             ]];
    //         }

    //         $displayPaymentMethod = $isCard
    //             ? 'Credit Card (Via Stripe)'
    //             : ($validated['paymentMethod']['method'] ?? 'N/A');

    //         $orders = [];
    //         $requiresAction = null;

    //         foreach ($shippingDestinations as $destination) {
    //             $shippingAddress = $destination['address'] ?? $billingInput;
    //             $products        = $mapProducts($destination['products'] ?? $validated['products']);

    //             $cartTotal = 0;
    //             foreach ($products as $item) {
    //                 Product::where('store_id', $storeId)->findOrFail($item['product_id']);
    //                 $cartTotal += $item['price'] * $item['quantity'];
    //             }

    //             $totalAmount = $cartTotal + $shippingCost - $discount - $manualDiscount;
    //             if ($totalAmount < 0) {
    //                 $totalAmount = 0;
    //             }

    //             $shippingLabel = $shippingMethod['display_name']
    //                 ?? $shippingMethod['data']
    //                 ?? $shippingMethod['method']
    //                 ?? $shippingProvider;

    //             $billing = BillingInformation::create([
    //                 'store_id'        => $storeId,
    //                 'customer_id'     => $customer->id,
    //                 'user_id'         => $user?->id,
    //                 'first_name'      => $shippingAddress['firstName'] ?? $validated['firstName'] ?? null,
    //                 'last_name'       => $shippingAddress['lastName'] ?? $validated['lastName'] ?? null,
    //                 'company_name'    => $shippingAddress['companyName'] ?? $validated['companyName'] ?? null,
    //                 'email'           => $shippingAddress['email'] ?? $validated['email'] ?? $customer->email,
    //                 'phone'           => $shippingAddress['phone'] ?? $validated['phone'] ?? null,
    //                 'address_line_1'  => $shippingAddress['addressLine1'] ?? null,
    //                 'address_line_2'  => $shippingAddress['addressLine2'] ?? null,
    //                 'city'            => $shippingAddress['city'] ?? null,
    //                 'state'           => $shippingAddress['state'] ?? null,
    //                 'zip'             => $shippingAddress['zip'] ?? null,
    //                 'country'         => $shippingAddress['country'] ?? null,
    //                 'payment_method'  => $displayPaymentMethod,
    //                 'shipping_method' => $shippingProvider ?? $shippingAddress['shippingMethod'] ?? null,
    //                 'shipping_data'   => [
    //                     'display_name' => $shippingLabel,
    //                     'label'        => $shippingLabel,
    //                     'data'         => $shippingMethod['data'] ?? $shippingLabel,
    //                 ],
    //             ]);

    //             $billFirst = $formAddress['firstName'] ?? $validated['firstName'] ?? $customer->first_name;
    //             $billLast  = $formAddress['lastName'] ?? $validated['lastName'] ?? $customer->last_name;

    //             $billingAddressJson = [
    //                 'name'         => $formAddress['name'] ?? (trim(($billFirst ?? '') . ' ' . ($billLast ?? '')) ?: null),
    //                 'firstName'    => $billFirst,
    //                 'lastName'     => $billLast,
    //                 'companyName'  => $formAddress['companyName'] ?? $validated['companyName'] ?? $customer->company_name,
    //                 'email'        => $formAddress['email'] ?? $validated['email'] ?? $customer->email,
    //                 'phone'        => $formAddress['phone'] ?? $validated['phone'] ?? $customer->phone,
    //                 'addressLine1' => $formAddress['addressLine1'] ?? null,
    //                 'addressLine2' => $formAddress['addressLine2'] ?? null,
    //                 'city'         => $formAddress['city'] ?? null,
    //                 'state'        => $formAddress['state'] ?? null,
    //                 'zip'          => $formAddress['zip'] ?? null,
    //                 'country'      => $formAddress['country'] ?? null,
    //             ];

    //             $intent   = null;
    //             $riskData = [
    //                 'risk_score' => null,
    //                 'risk_level' => null,
    //             ];

    //             if (!$isDraft && $paymentMethodId) {
    //                 \Stripe\Stripe::setApiKey(config('services.stripe.secret'));

    //                 $intent = \Stripe\PaymentIntent::create([
    //                     'amount'               => (int) round($totalAmount * 100),
    //                     'currency'             => 'usd',
    //                     'payment_method'       => $paymentMethodId,
    //                     'confirmation_method'  => 'manual',
    //                     'payment_method_types' => ['card'],
    //                     'confirm'              => true,
    //                     'capture_method'       => 'manual',
    //                     'metadata'             => [
    //                         'user_id'  => $user?->id,
    //                         'channel'  => 'admin-panel',
    //                         'store_id' => $storeId,
    //                         'products' => json_encode($products),
    //                     ],
    //                 ], [
    //                     'idempotency_key' => uniqid('dashboard_new_customer_payment_', true),
    //                 ]);

    //                 if (in_array($intent->status, ['requires_action', 'requires_source_action'])) {
    //                     $requiresAction = $intent->client_secret;
    //                 } elseif ($intent->status !== 'requires_capture') {
    //                     DB::rollBack();
    //                     return response()->json([
    //                         'status'  => false,
    //                         'message' => 'Payment authorization failed. Status: ' . $intent->status,
    //                     ], 400);
    //                 } else {
    //                     $existingPayment = Payment::where('stripe_session_id', $intent->id)->first();
    //                     if ($existingPayment) {
    //                         DB::rollBack();
    //                         if ($existingPayment->payment_status === 'completed') {
    //                             $existingOrder = Order::with('items.product.images', 'billingInformation', 'customer')
    //                                 ->find($existingPayment->order_id);

    //                             return response()->json([
    //                                 'status'  => true,
    //                                 'message' => 'Order already placed successfully.',
    //                                 'data'    => new OrderResource($existingOrder),
    //                             ]);
    //                         }

    //                         return response()->json([
    //                             'status'  => false,
    //                             'message' => 'This payment is already being processed.',
    //                         ], 409);
    //                     }

    //                     try {
    //                         $freshIntent = \Stripe\PaymentIntent::retrieve(
    //                             $intent->id,
    //                             ['expand' => ['latest_charge', 'latest_charge.outcome', 'latest_charge.review', 'review']]
    //                         );

    //                         if (empty($freshIntent->latest_charge)) {
    //                             usleep(800000);
    //                             $freshIntent = \Stripe\PaymentIntent::retrieve(
    //                                 $intent->id,
    //                                 ['expand' => ['latest_charge', 'latest_charge.outcome', 'latest_charge.review', 'review']]
    //                             );
    //                         }

    //                         $charge = null;
    //                         if (!empty($freshIntent->latest_charge)) {
    //                             $charge = is_string($freshIntent->latest_charge)
    //                                 ? \Stripe\Charge::retrieve($freshIntent->latest_charge, ['expand' => ['outcome', 'review']])
    //                                 : $freshIntent->latest_charge;
    //                         }

    //                         $score = null;
    //                         $level = null;

    //                         if ($charge && !empty($charge->outcome)) {
    //                             $score = isset($charge->outcome->risk_score)
    //                                 ? (int) $charge->outcome->risk_score
    //                                 : null;
    //                             $level = $charge->outcome->risk_level ?? null;
    //                         }

    //                         $riskData = [
    //                             'risk_score' => $score,
    //                             'risk_level' => $level ?: 'normal',
    //                         ];
    //                     } catch (\Exception $e) {
    //                         \Log::warning('New customer order: could not fetch Stripe risk data: ' . $e->getMessage());
    //                         $riskData = [
    //                             'risk_score' => null,
    //                             'risk_level' => 'normal',
    //                         ];
    //                     }
    //                 }
    //             }

    //             $order = Order::create([
    //                 'store_id'                     => $storeId,
    //                 'customer_id'                  => $customer->id,
    //                 'user_id'                      => $user?->id,
    //                 'billing_information_id'       => $billing->id,
    //                 'order_number'                 => '',
    //                 'status'                       => 'Awaiting Payment',
    //                 'is_draft'                     => $isDraft,
    //                 'isdrafturl'                   => null,
    //                 'device_type'                  => $validated['deviceType'] ?? null,
    //                 'channel'                      => 'admin-panel',
    //                 'ip_address'                   => $validated['ipAddress'] ?? null,
    //                 'order_place_country'          => $validated['orderPlaceCountry'] ?? null,
    //                 'email_invoice'                => $validated['emailInvoice'] ?? true,
    //                 'billing_same'                 => $validated['billingSame'] ?? empty($validated['shippingDestinations']),
    //                 'is_save_address_for_billing'  => (bool) ($formAddress['saveToAddressBook'] ?? $validated['isSaveAddressForBilling'] ?? false),
    //                 'is_save_address_for_shipping' => (bool) ($billingInput['saveToAddressBook'] ?? $validated['isSaveAddressForShipping'] ?? false),
    //                 'newsletter'                   => $validated['newsletter'] ?? $validated['receiveOffers'] ?? false,
    //                 'shipping_cost'                => $shippingCost,
    //                 'shipping_provider'            => $shippingProvider,
    //                 'shipping_method'              => $shippingMethodId,
    //                 'comments'                     => $validated['comments'] ?? null,
    //                 'staff_notes'                  => $validated['staffNotes'] ?? $destination['staffNotes'] ?? null,
    //                 'total_amount'                 => $totalAmount,
    //                 'discountAmount'               => $discount,
    //                 'manual_discount'              => $manualDiscount,
    //                 'coupon_code'                  => $validated['couponCode'] ?? null,
    //                 'user_type'                    => $validated['userType'] ?? null,
    //                 'billing_address'              => $billingAddressJson,
    //             ]);

    //             $order->update(['order_number' => $order->id]);

    //             $saveBilling  = (bool) ($formAddress['saveToAddressBook'] ?? $validated['isSaveAddressForBilling'] ?? false);
    //             $saveShipping = (bool) ($billingInput['saveToAddressBook'] ?? $validated['isSaveAddressForShipping'] ?? false);

    //             if ($saveBilling || $saveShipping) {
    //                 $shippingAddressJson = [
    //                     'name'         => trim(($shippingAddress['firstName'] ?? '') . ' ' . ($shippingAddress['lastName'] ?? '')) ?: null,
    //                     'firstName'    => $shippingAddress['firstName'] ?? $validated['firstName'] ?? null,
    //                     'lastName'     => $shippingAddress['lastName'] ?? $validated['lastName'] ?? null,
    //                     'companyName'  => $shippingAddress['companyName'] ?? $validated['companyName'] ?? null,
    //                     'email'        => $shippingAddress['email'] ?? $validated['email'] ?? $customer->email,
    //                     'phone'        => $shippingAddress['phone'] ?? $validated['phone'] ?? null,
    //                     'addressLine1' => $shippingAddress['addressLine1'] ?? null,
    //                     'addressLine2' => $shippingAddress['addressLine2'] ?? null,
    //                     'city'         => $shippingAddress['city'] ?? null,
    //                     'state'        => $shippingAddress['state'] ?? null,
    //                     'zip'          => $shippingAddress['zip'] ?? null,
    //                     'country'      => $shippingAddress['country'] ?? null,
    //                 ];

    //                 SavedAddress::create([
    //                     'store_id'         => $storeId,
    //                     'user_id'          => $user?->id,
    //                     'order_id'         => $order->id,
    //                     'billing_address'  => $saveBilling ? $billingAddressJson : null,
    //                     'shipping_address' => $saveShipping ? $shippingAddressJson : null,
    //                 ]);
    //             }

    //             foreach ($products as $item) {
    //                 $product = Product::where('store_id', $storeId)->findOrFail($item['product_id']);
    //                 OrderItem::create([
    //                     'order_id'   => $order->id,
    //                     'product_id' => $product->id,
    //                     'quantity'   => $item['quantity'],
    //                     'price'      => $item['price'],
    //                     'total'      => $item['price'] * $item['quantity'],
    //                     'store_id'   => $storeId,
    //                 ]);

    //                 if (!$isDraft) {
    //                     $product->increment('sold_count', $item['quantity']);
    //                     $product->decrement('current_stock', $item['quantity']);
    //                 }
    //             }

    //             if ($isDraft) {
    //                 $formUserId = $storeUser?->id ?? $customer->user_id ?? $user?->id;

    //                 $quoteUrl = $this->draftQuote->makeDraftQuoteUrl(
    //                     $order->fresh('customer'),
    //                     $storeUser ?? null,
    //                     $storeId
    //                 );

    //                 $order->update([
    //                     'isdrafturl' => $quoteUrl,
    //                 ]);

    //                 $quoteToken = null;
    //                 if ($quoteUrl && str_contains($quoteUrl, 'quoteToken=')) {
    //                     $quoteToken = substr($quoteUrl, strpos($quoteUrl, 'quoteToken=') + 11);
    //                 }

    //                 if (!empty($storeUser?->id)) {
    //                     foreach ($validated['products'] as $raw) {
    //                         $productId = $raw['product_id'] ?? $raw['productId'];
    //                         $qty       = (int) $raw['quantity'];
    //                         $hasPrice  = array_key_exists('price', $raw) && $raw['price'] !== null && $raw['price'] !== '';

    //                         $cartRow = Cart::create([
    //                             'store_id'    => $storeId,
    //                             'user_id'     => $storeUser->id,
    //                             'product_id'  => $productId,
    //                             'quantity'    => $qty,
    //                             'isdraftcart' => 1,
    //                             'quote_token' => $quoteToken,
    //                         ]);

    //                         if ($hasPrice) {
    //                             OrderCartItemProduct::create([
    //                                 'order_id'   => $order->id,
    //                                 'user_id'    => $formUserId,
    //                                 'product_id' => $productId,
    //                                 'cart_id'    => $cartRow->id,
    //                                 'price'      => (float) $raw['price'],
    //                                 'qty'        => $qty,
    //                             ]);
    //                         }
    //                     }
    //                 }

    //                 $sessionId = $request->header('X-Session-ID') ?? session()->getId();

    //                 CheckoutFormData::updateOrCreate(
    //                 [
    //                     'store_id'   => $storeId,
    //                     'user_id'    => $formUserId,
    //                     'quote_token' => $quoteToken ?? null,
    //                 ],
    //                 [
    //                     'session_id' => $sessionId,

    //                     /*
    //                     |--------------------------------------------------------------------------
    //                     | Store frontend shipping structure exactly
    //                     |--------------------------------------------------------------------------
    //                     */
    //                     'shipping_form_data' => [
    //                         'email' => $billingInput['email']
    //                             ?? $validated['email']
    //                             ?? '',

    //                         'firstName' => $billingInput['firstName']
    //                             ?? $validated['firstName']
    //                             ?? '',

    //                         'lastName' => $billingInput['lastName']
    //                             ?? $validated['lastName']
    //                             ?? '',

    //                         'company' => $billingInput['company']
    //                             ?? $billingInput['companyName']
    //                             ?? $validated['company']
    //                             ?? $validated['companyName']
    //                             ?? '',

    //                         'phone' => $billingInput['phone']
    //                             ?? $validated['phone']
    //                             ?? '',

    //                         'address1' => $billingInput['address1']
    //                             ?? $billingInput['addressLine1']
    //                             ?? $validated['address1']
    //                             ?? $validated['addressLine1']
    //                             ?? '',

    //                         'address2' => $billingInput['address2']
    //                             ?? $billingInput['addressLine2']
    //                             ?? $validated['address2']
    //                             ?? $validated['addressLine2']
    //                             ?? '',

    //                         'city' => $billingInput['city']
    //                             ?? $validated['city']
    //                             ?? '',

    //                         'country' => $billingInput['country']
    //                             ?? $validated['country']
    //                             ?? '',

    //                         'state' => $billingInput['state']
    //                             ?? $validated['state']
    //                             ?? '',

    //                         'zip' => $billingInput['zip']
    //                             ?? $validated['zip']
    //                             ?? '',

    //                         'newsletter' => $validated['newsletter']
    //                             ?? $validated['receiveOffers']
    //                             ?? false,

    //                         'shippingMethod' => $billingInput['shippingMethod']
    //                             ?? $validated['shippingMethod']
    //                             ?? '',

    //                         'billingSame' => $validated['billingSame']
    //                             ?? true,

    //                         'orderComment' => $validated['orderComment']
    //                             ?? $validated['comments']
    //                             ?? '',
    //                     ],

    //                     /*
    //                     |--------------------------------------------------------------------------
    //                     | Store frontend billing structure exactly
    //                     |--------------------------------------------------------------------------
    //                     */
    //                     'billing_form_data' => [
    //                         'billingFirstName' => $formAddress['firstName']
    //                             ?? $validated['firstName']
    //                             ?? '',

    //                         'billingLastName' => $formAddress['lastName']
    //                             ?? $validated['lastName']
    //                             ?? '',

    //                         'billingCompany' => $formAddress['company']
    //                             ?? $formAddress['companyName']
    //                             ?? $validated['company']
    //                             ?? $validated['companyName']
    //                             ?? '',

    //                         'billingPhone' => $formAddress['phone']
    //                             ?? $validated['phone']
    //                             ?? '',

    //                         'billingAddress1' => $formAddress['address1']
    //                             ?? $formAddress['addressLine1']
    //                             ?? $validated['address1']
    //                             ?? $validated['addressLine1']
    //                             ?? '',

    //                         'billingAddress2' => $formAddress['address2']
    //                             ?? $formAddress['addressLine2']
    //                             ?? $validated['address2']
    //                             ?? $validated['addressLine2']
    //                             ?? '',

    //                         'billingCity' => $formAddress['city']
    //                             ?? $validated['city']
    //                             ?? '',

    //                         'billingCountry' => $formAddress['country']
    //                             ?? $validated['country']
    //                             ?? '',

    //                         'billingState' => $formAddress['state']
    //                             ?? $validated['state']
    //                             ?? '',

    //                         'billingZip' => $formAddress['zip']
    //                             ?? $validated['zip']
    //                             ?? '',
    //                     ],
    //                 ]
    //             );

    //                 $cartIds = [];
    //                 if (!empty($storeUser?->id)) {
    //                     $cartIds = Cart::where('store_id', $storeId)
    //                         ->where('user_id', $storeUser->id)
    //                         ->where('quote_token', $quoteToken)
    //                         ->pluck('id')
    //                         ->values()
    //                         ->all();
    //                 }

    //                 CartShippingRate::create([
    //                     'store_id'     => $storeId,
    //                     'user_id'      => $formUserId,
    //                     'session_id'   => $sessionId,
    //                     'quote_token' => $quoteToken,
    //                     'cart_ids'     => $cartIds,
    //                     'country'      => $shippingAddress['country'] ?? $billingInput['country'] ?? null,
    //                     'state'        => $shippingAddress['state'] ?? $billingInput['state'] ?? null,
    //                     'city'         => $shippingAddress['city'] ?? $billingInput['city'] ?? null,
    //                     'zip'          => $shippingAddress['zip'] ?? $billingInput['zip'] ?? null,
    //                     'service_type' => $shippingMethod['service_type'] ?? $shippingMethod['method'] ?? 'custom',
    //                     'method_type'  => $shippingMethod['method_type'] ?? $shippingMethod['method'] ?? $shippingProvider ?? 'custom',
    //                     'total_charge' => (float) (
    //                         $shippingMethod['total_charge']
    //                         ?? $shippingMethod['cost']
    //                         ?? $shippingCost
    //                         ?? 0
    //                     ),
    //                 ]);
    //             }

    //             if ($intent && ($intent->status ?? null) === 'requires_capture') {
    //                 Payment::create(array_merge([
    //                     'order_id'          => $order->id,
    //                     'store_id'          => $storeId,
    //                     'stripe_session_id' => $intent->id,
    //                     'amount'            => $totalAmount,
    //                     'discountAmount'    => $discount,
    //                     'payment_status'    => 'authorized',
    //                 ], $riskData));
    //             }

    //             foreach ($products as $item) {
    //                 ManualDiscount::create([
    //                     'store_id'        => $storeId ?: null,
    //                     'user_id'         => $user?->id ?? null,
    //                     'customer_id'     => $customer->id ?? null,
    //                     'order_id'        => $order->id,
    //                     'product_id'      => $item['product_id'] ?? null,
    //                     'discount_amount' => $manualDiscount,
    //                     'total_amount'    => $totalAmount,
    //                 ]);
    //             }

    //             $order->load('billingInformation');

    //             OrderTimeline::addEvent($order->id, $storeId, 'order_created', 'Order created', [
    //                 'status' => $order->status,
    //             ], 'dot');
    //             OrderTimeline::addEvent($order->id, $storeId, 'status_changed', 'Order status changed', [
    //                 'previous_status' => 'Incomplete',
    //                 'new_status'      => $order->status,
    //             ], 'dot');
    //             OrderTimeline::addEvent($order->id, $storeId, 'shipping_quote', 'Shipping quote persisted', [
    //                 'shipping_cost'   => '$' . number_format((float) $order->shipping_cost, 2),
    //                 'shipping_method' => $order->billingInformation->shipping_method ?? $shippingProvider,
    //             ], 'dot');
    //             OrderTimeline::addEvent($order->id, $storeId, 'order_confirmed', 'Order confirmed', [], 'dot');

    //             if ($intent) {
    //                 OrderTimeline::addEvent($order->id, $storeId, 'payment_authorized', 'Payment authorized', [
    //                     'source'         => $displayPaymentMethod,
    //                     'amount'         => '$' . number_format((float) $order->total_amount, 2),
    //                     'payment_intent' => $intent->id,
    //                 ], 'payment');
    //             }

    //             $order->load('items.product.images', 'items.product.brand', 'billingInformation', 'customer');

    //             $emailInvoice = (bool) ($validated['emailInvoice'] ?? true);

    //             if ($emailInvoice) {
    //                 try {
    //                     $email = $billingAddressJson['email'] ?? $customer->email;
    //                     if ($email) {
    //                         Mail::to($email)->send(new OrderPlacedMail($order, $customer, $storeId));
    //                     }
    //                     $adminEmail = env('MAIL_FROM_SB_ADMIN', 'info@serverblink.uk');
    //                     Mail::to($adminEmail)->send(new OrderPlacedMail($order, $customer, $storeId));
    //                 } catch (\Exception $mailError) {
    //                     \Log::error('NEW CUSTOMER ORDER EMAIL FAILED', [
    //                         'error' => $mailError->getMessage(),
    //                     ]);
    //                 }
    //             }

    //             $orders[] = $order;
    //         }

    //         foreach ($orders as $ord) {
    //             $ord->refresh();
    //         }
    //         DB::commit();

    //         if ($requiresAction) {
    //             return response()->json([
    //                 'status'                       => 'requires_action',
    //                 'payment_intent_client_secret' => $requiresAction,
    //                 'data'                         => OrderResource::collection($orders),
    //             ]);
    //         }

    //         return response()->json([
    //             'status'  => true,
    //             'message' => 'New customer created and orders placed successfully.',
    //             'data'    => OrderResource::collection($orders),
    //         ]);
    //     } catch (\Stripe\Exception\CardException $e) {
    //         DB::rollBack();
    //         return response()->json([
    //             'status'  => false,
    //             'message' => $e->getError()->message,
    //         ], 402);
    //     } catch (\Exception $e) {
    //         DB::rollBack();
    //         return response()->json([
    //             'status'  => false,
    //             'message' => 'Order creation failed.',
    //             'error'   => $e->getMessage(),
    //             'line'    => $e->getLine(),
    //             'file'    => $e->getFile(),
    //         ], 500);
    //     }
    // }

    public function storeNewCustomerOrder(Request $request)
    {
        return $this->withManualDiscountSession($request, fn (?\App\Models\PendingManualDiscount $discountSession) => $this->storeNewCustomerDashboardOrder($request, $discountSession));
    }

    private function storeNewCustomerDashboardOrder(Request $request, ?\App\Models\PendingManualDiscount $discountSession)
    {
        $storeId = current_store_id();

        if (!$storeId) {
            return response()->json([
                'status'  => false,
                'message' => 'Store not selected'
            ], 400);
        }

        try {
            $validated = $request->validate([
                'email'          => ['required', 'email', Rule::unique(Customer::class, 'email')],
                // Optional, as in BigCommerce: without one the customer sets
                // it from the welcome email or "Forgot password".
                'password'       => 'nullable|string|min:6|confirmed',
                // Resubmission after 3D Secure for a requires_action response.
                'paymentIntentId' => 'nullable|string|starts_with:pi_|max:255',
                'firstName'      => 'required|string|max:255',
                'lastName'       => 'required|string|max:255',
                'companyName'    => 'nullable|string|max:255',
                'phone'          => 'nullable|string|max:20',
                'receiveOffers'  => 'nullable|boolean',
                'customerGroup'  => 'nullable|string|max:255',
                'comments'       => 'nullable|string|max:1000',
                'staffNotes'     => 'nullable|string|max:1000',
                'isDraft'        => 'nullable|boolean',
                'deviceType'     => 'nullable|string|max:255',
                'userType'       => 'nullable|string|max:50',
                'couponCode'     => 'nullable|string|max:255',
                'discountAmount' => 'nullable|numeric',
                'manualDiscount' => 'nullable|numeric|min:0',
                'amount'         => 'nullable|integer',
                'ipAddress'      => 'nullable|string|max:45',
                'orderPlaceCountry' => 'nullable|string|max:45',
                'billingSame'    => 'nullable|boolean',
                'isSaveAddressForBilling'  => 'nullable|boolean',
                'isSaveAddressForShipping' => 'nullable|boolean',
                'newsletter'     => 'nullable|boolean',
                'emailInvoice'   => 'nullable|boolean',

                'selectedCurrency' => 'nullable|array',
                'selectedCurrency.id' => 'nullable|integer',
                'selectedCurrency.exchangeRate' => 'nullable|numeric',

                'method_id'    => 'nullable|integer',
                'methodId'     => 'nullable|integer|min:1',
                'service_type' => 'nullable|string',
                'serviceType'  => 'nullable|string|max:255',
                'destination'  => 'nullable|array',
                'destination.country_code' => 'nullable|string|size:2',
                'destination.countryCode'  => 'nullable|string|size:2',
                'destination.state'        => 'nullable|string',
                'destination.city'         => 'nullable|string',
                'destination.postal_code'  => 'nullable|string',
                'destination.postalCode'   => 'nullable|string|max:50',

                'coupon'       => 'nullable|array',
                'coupon.id'    => 'required_with:coupon|integer',
                'coupon.couponCode' => 'required_with:coupon|string',

                'billingAddress' => 'nullable|array',
                'billingAddress.firstName'    => 'nullable|string|max:255',
                'billingAddress.lastName'     => 'nullable|string|max:255',
                'billingAddress.name'         => 'nullable|string',
                'billingAddress.email'        => 'nullable|email',
                'billingAddress.phone'        => 'nullable|string|max:20',
                'billingAddress.companyName'  => 'nullable|string|max:255',
                'billingAddress.addressLine1' => 'nullable|string|max:255',
                'billingAddress.addressLine2' => 'nullable|string|max:255',
                'billingAddress.city'         => 'nullable|string|max:100',
                'billingAddress.state'        => 'nullable|string|max:100',
                'billingAddress.zip'          => 'nullable|string|max:20',
                'billingAddress.country'      => 'nullable|string|max:100',
                'billingAddress.saveToAddressBook' => 'nullable|boolean',

                'billingInformation' => 'required|array',
                'billingInformation.firstName'     => 'nullable|string|max:255',
                'billingInformation.lastName'      => 'nullable|string|max:255',
                'billingInformation.phone'         => 'nullable|string|max:20',
                'billingInformation.companyName'   => 'nullable|string|max:255',
                'billingInformation.addressLine1'  => 'nullable|string|max:255',
                'billingInformation.addressLine2'  => 'nullable|string|max:255',
                'billingInformation.city'          => 'nullable|string|max:100',
                'billingInformation.state'         => 'nullable|string|max:100',
                'billingInformation.zip'           => 'nullable|string|max:20',
                'billingInformation.country'       => 'nullable|string|max:100',
                'billingInformation.email'         => 'nullable|email',
                'billingInformation.paymentMethod' => 'nullable|string',
                'billingInformation.shippingMethod' => 'nullable|string',
                'billingInformation.saveToAddressBook' => 'nullable|boolean',

                'paymentMethod'                      => 'required_unless:isDraft,true,1|array',
                'paymentMethod.method'               => 'required_unless:isDraft,true,1|string',
                'paymentMethod.paymentMethodId'      => 'nullable|string',
                'paymentMethod.emailInvoice'         => 'nullable|boolean',
                // Manual payment: optional staff description.
                'paymentMethod.description'          => 'nullable|string|max:1000',
                'paymentMethod.cardholderName'       => 'nullable|string',
                'paymentMethod.creditCardNo'         => 'nullable|string',
                'paymentMethod.ccv2Value'            => 'nullable|string',
                'paymentMethod.expirationMonth'      => 'nullable|string',
                'paymentMethod.expirationYear'       => 'nullable|string',
                'paymentMethod.cardType'             => 'nullable|string',

                'products'              => 'required|array|min:1',
                'products.*.productId'  => 'required_without:products.*.product_id|integer|exists:products,id',
                'products.*.product_id' => 'required_without:products.*.productId|integer|exists:products,id',
                'products.*.quantity'   => 'required|integer|min:1',
                'products.*.price'      => 'nullable|numeric|min:0',

                'shippingDestinations'            => 'nullable|array',
                'shippingDestinations.*.address'  => 'required|array',
                'shippingDestinations.*.products' => 'required|array',

                'shippingMethod'          => 'nullable|array',
                'shippingMethod.provider' => 'nullable|string',
                'shippingMethod.cost'     => 'nullable',
                'shippingMethod.method'   => 'nullable',
                'shippingMethod.data'     => 'nullable|string',
                // Custom shipping (shippingMethod.method "custom"): the
                // staff-entered method name.
                'shippingMethod.name'     => 'nullable|string|max:255',
                'shippingMethod.type'     => 'nullable|string|max:50',
            ]);

            // Same shipping inputs as order-calculate: methodId / serviceType
            // and a camelCase destination (countryCode, postalCode) are
            // accepted next to the snake_case keys and normalized, so the
            // order quotes the same server rate the calculation did (without
            // this a camelCase request was quoted with no shipping).
            $validated['method_id'] = $validated['method_id'] ?? $validated['methodId'] ?? null;
            $validated['service_type'] = $validated['service_type'] ?? $validated['serviceType'] ?? null;
            if (isset($validated['destination']) && is_array($validated['destination'])) {
                $validated['destination'] = \App\Support\CheckoutDestination::normalize($validated['destination']);
            }

            // "Custom" (staff name and cost) or "None" shipping: no
            // configured method is quoted.
            $shippingOption = $this->dashboardShippingOption($validated['shippingMethod'] ?? null);
            if ($shippingOption instanceof \Illuminate\Http\JsonResponse) {
                return $shippingOption;
            }

            $isDraft = (bool) ($validated['isDraft'] ?? false);

            $rawMethod = strtolower((string) ($validated['paymentMethod']['method'] ?? ''));

            $isCard = in_array($rawMethod, [
                'stripe',
                'credit_card',
                'card',
                'credit card',
                'credit card (via stripe)',
            ], true);

            $paymentMethodId = $validated['paymentMethod']['paymentMethodId'] ?? null;
            // Connect mode: the card must be created on the currency's account,
            // which is only known once the currency is resolved below.
            $createServerPaymentMethod = false;

            if (!$isDraft && $isCard && empty($paymentMethodId)) {
                $cardErrors = $this->validateStripeCard($validated['paymentMethod']);

                if (!empty($cardErrors)) {
                    return response()->json([
                        'status'  => false,
                        'message' => collect($cardErrors)->flatten()->first(),
                        'errors'  => $cardErrors,
                    ], 422);
                }

                $createServerPaymentMethod = \App\Services\StripeConnectAccountResolver::connectEnabled();
            }

            if (!$isDraft && $isCard && empty($paymentMethodId) && !$createServerPaymentMethod) {
                $stripeResult = $this->createStripePaymentMethod($validated['paymentMethod']);

                if (!$stripeResult['ok']) {
                    return response()->json([
                        'status'  => false,
                        'message' => $stripeResult['message'],
                        'errors'  => $stripeResult['errors'] ?? null,
                    ], 422);
                }

                $paymentMethodId = $stripeResult['payment_method_id'];
            }

            $validated['paymentMethod']['paymentMethodId'] = $paymentMethodId;
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'status'  => false,
                'message' => collect($e->errors())->flatten()->first(),
                'errors'  => $e->errors(),
            ], 422);
        }

        try {
            DB::beginTransaction();

            $user = auth('sanctum')->user();

            // ===== CURRENCY FROM DB =====
            $currencyId = $request->input('selectedCurrency.id');
            if ($currencyId) {
                $currency = \App\Models\Currency::where('store_id', $storeId)
                    ->where('id', $currencyId)
                    ->where('enabled', true)
                    ->first();

                if (!$currency) {
                    DB::rollBack();
                    return response()->json(['status' => false, 'message' => 'Currency not found'], 404);
                }
                // A placed order is priced as order-calculate prices it: a
                // display-only selection is charged in the store default
                // currency, at the store's authoritative rate (the default
                // currency is always 1). Drafts are unchanged.
                if (!$isDraft) {
                    $chargeCurrency = $this->resolveChargeCurrency($storeId, $currency);
                    if ($chargeCurrency instanceof \Illuminate\Http\JsonResponse) {
                        DB::rollBack();
                        return $chargeCurrency;
                    }
                    $currency = $chargeCurrency;
                    try {
                        $exchangeRate = (float) app(\App\Services\CurrencyConverter::class)->rate($currency);
                    } catch (\InvalidArgumentException $invalidRate) {
                        DB::rollBack();
                        return response()->json(['status' => false, 'message' => 'The selected currency has no valid exchange rate.'], 422);
                    }
                } else {
                    $exchangeRate = (float) $currency->exchange_rate;
                }
                $currencyCode   = $currency->code;
                $currencySymbol = $currency->symbol;
            } else {
                $exchangeRate   = 1;
                $currencyCode   = 'USD';
                $currencySymbol = '$';
            }
            // Coupon currency check: the selected currency; without one, the
            // store default currency (CouponDiscountCalculator).
            $couponCurrencyCode = $currencyId ? $currencyCode : null;

            // Payment method of placed orders: offered by this store for
            // this currency (drafts take no payment and are not checked).
            $paymentChoice = null;
            if (!$isDraft) {
                $paymentChoice = $this->dashboardPaymentChoice((int) $storeId, (string) ($validated['paymentMethod']['method'] ?? ''), $isCard, $currency ?? null, (string) $currencyCode);
                if ($paymentChoice instanceof \Illuminate\Http\JsonResponse) {
                    DB::rollBack();
                    return $paymentChoice;
                }
            }
            // The resolved payment method code (never its label): only
            // manual_payment creates an order awaiting fulfillment.
            $isManualPayment = ($paymentChoice['code'] ?? null) === self::DASHBOARD_MANUAL_PAYMENT;
            $isOfflinePayment = ($paymentChoice['kind'] ?? null) === 'offline';
            // paymentMethod.emailInvoice (the payment step), else the
            // top-level emailInvoice, else on.
            $emailInvoice = (bool) ($validated['paymentMethod']['emailInvoice'] ?? $validated['emailInvoice'] ?? true);

            // Placed orders paid without a gateway (manual, bank deposit,
            // cash on delivery, ...) have no PaymentIntent to deduplicate on:
            // a retried or double-submitted request returns the orders
            // already placed (no second customer, invoice or welcome email).
            $offlineIdempotency = null;
            $offlineScope = null;
            $offlineRequestHash = null;
            if (!$isDraft && !$isCard && $user) {
                $offlineIdempotency = app(\App\Services\OfflineCheckoutIdempotency::class);
                $offlineRequestHash = \App\Services\OfflineCheckoutIdempotency::requestHash([
                    'endpoint' => 'new-customer',
                    'email' => strtolower(trim((string) $request->input('email', ''))),
                    'currency' => strtoupper((string) $currencyCode),
                    'method' => $paymentChoice['code'] ?? null,
                    'products' => collect($validated['products'])->map(fn ($p) => [(int) ($p['productId'] ?? $p['product_id'] ?? 0), (int) $p['quantity'], $p['price'] ?? null])->all(),
                    'destinations' => $request->input('shippingDestinations'),
                    'shipping' => [$validated['method_id'] ?? null, $validated['service_type'] ?? null],
                    'coupon' => $validated['coupon']['id'] ?? null,
                    'amount' => $request->input('amount'),
                ]);
                $offlineScope = $offlineIdempotency->dashboardScope($request, (int) $user->id, $offlineRequestHash);
                $offlineIdempotency->releaseExpired((int) $storeId, $offlineScope);
                if (!$offlineIdempotency->claim((int) $storeId, $offlineScope, $offlineRequestHash)) {
                    DB::rollBack();
                    return $this->dashboardOrderReplay((int) $storeId, $offlineIdempotency->existing((int) $storeId, $offlineScope), $offlineRequestHash, true);
                }
            }

            // ===== COUPON =====
            $discount = 0;
            $couponCode = $validated['couponCode'] ?? null;

            if (!empty($validated['coupon'])) {
                $coupon = \App\Models\CouponCode::where('store_id', $storeId)
                    ->where('id', $validated['coupon']['id'])
                    ->where('couponCode', $validated['coupon']['couponCode'])
                    ->where('enabled', true)
                    ->first();

                if (!$coupon) {
                    DB::rollBack();
                    return response()->json(['status' => false, 'message' => 'Invalid coupon'], 404);
                }
                $discount = (float) $coupon->discountAmount;
                $couponCode = $coupon->couponCode;
            } else {
                $discount = (float) ($validated['discountAmount'] ?? 0);
            }

            $convertedDiscount = round($discount * $exchangeRate, 6);
            // The manual discount of the claimed session (order-calculate
            // type "dashboard"), in this order's currency. A manualDiscount
            // in the request is not used.
            $manualDiscount = $this->sessionManualDiscount($discountSession, (int) $storeId, $currency ?? null, (string) $currencyCode, (float) $exchangeRate);

            if ($problem = $this->optionsProblem((int) $storeId, $validated['products'])) {
                return $problem;
            }
            \App\Services\Catalog\PriceContext::forCustomer(new Customer(['customer_group' => $validated['customerGroup'] ?? null]));

            // ===== CREATE CUSTOMER =====
            $passwordHash = bcrypt(($validated['password'] ?? null) ?: \Illuminate\Support\Str::random(40));
            $customer = Customer::create([
                'store_id'              => $storeId,
                'first_name'            => $validated['firstName'],
                'last_name'             => $validated['lastName'],
                'company_name'          => $validated['companyName'] ?? null,
                'phone'                 => $validated['phone'] ?? null,
                'email'                 => $validated['email'],
                'password'              => $passwordHash,
                'customer_group'        => $validated['customerGroup'] ?? null,
                'receive_review_emails' => $validated['receiveOffers'] ?? true,
            ]);

            // ===== CREATE / RESOLVE USER =====
            // Dashboard authentication is central, but this account belongs to
            // the tenant customer domain. Pin every lookup/write to tenant so
            // User::getConnectionName() cannot route it to central by URL path.
            $tenantUsers = User::on('tenant');
            $storeUser = (clone $tenantUsers)->where('email', $validated['email'])
                ->where('store_id', $storeId)
                ->first();

            if (!$storeUser) {
                $storeUser = (clone $tenantUsers)->create([
                    'store_id'    => $storeId,
                    'name'        => trim($validated['firstName'] . ' ' . $validated['lastName']),
                    'email'       => $validated['email'],
                    'password'    => $passwordHash,
                    'userRole'    => 2,
                    'customer_id' => $customer->id,
                ]);
            } else {
                $storeUser->customer_id = $customer->id;
                $storeUser->save();
            }

            if (\Illuminate\Support\Facades\Schema::hasColumn($customer->getTable(), 'user_id')) {
                $customer->user_id = $storeUser->id;
                $customer->save();
            }

            // ===== WELCOME EMAIL =====
            // Follows the store's "account_created" template toggle. Sent only
            // after the orders and payments are committed: a declined card or
            // a 3D Secure step rolls the new customer back.
            $sendWelcomeEmail = function () use ($storeId, $storeUser, $validated) {
                $this->sendWelcomeLoginEmail((int) $storeId, $storeUser, $validated['email']);
            };

            $formAddress  = $validated['billingAddress'] ?? [];
            $billingInput = $validated['billingInformation'] ?? [];
            // Billing same as shipping: without a street of its own, the order's
            // billing address is the entered address.
            if (trim((string) ($formAddress['addressLine1'] ?? '')) === '') {
                $formAddress = array_filter($formAddress, fn ($value) => $value !== null && $value !== '')
                    + array_intersect_key($billingInput, array_flip([
                        'firstName', 'lastName', 'companyName', 'email', 'phone',
                        'addressLine1', 'addressLine2', 'city', 'state', 'zip', 'country',
                    ]));
            }

            // ===== SHIPPING RATE MATCH =====
            $shippingMethod = $request->input('shippingMethod', $validated['shippingMethod'] ?? []);
            $shippingCost = 0;
            $shippingProvider = null;
            $shippingData = null;

            if (!$shippingOption && !empty($validated['method_id']) && !empty($validated['destination'])) {
                // Server-side package with the product shipping rules, priced as
                // order-calculate and get-shipping-rates price it (an optional
                // staff `price`, else the catalog price). The merchandise discount
                // is the coupon item discount plus the manual discount (order currency).
                try {
                    $packageInfo = app(\App\Services\Shipping\ShippingPackageBuilder::class)->build(
                        (int) $storeId,
                        \App\Services\Shipping\ShippingPackageBuilder::dashboardLines($validated['products'], (float) $exchangeRate),
                        $this->shippingMerchandiseDiscount(
                            $coupon ?? null,
                            $this->couponLinesFor((int) $storeId, $validated['products'], (float) $exchangeRate, 2),
                            ['exchangeRate' => $exchangeRate, 'currencyCode' => $couponCurrencyCode, 'manualDiscount' => (float) $manualDiscount, 'userId' => null, 'countryCode' => $validated['destination']['country_code'] ?? null, 'state' => $validated['destination']['state'] ?? null, 'postalCode' => $validated['destination']['postal_code'] ?? null, 'shippingMethodId' => $validated['method_id'] ?? null],
                            (float) $exchangeRate,
                            (float) $manualDiscount / ((float) $exchangeRate > 0 ? (float) $exchangeRate : 1.0) + $this->dashboardPromotions((int) $storeId, $currency ?? null, (float) $exchangeRate, $this->couponLinesFor((int) $storeId, $validated['products'], (float) $exchangeRate, 2), [], ['hasCoupon' => !empty($coupon), 'email' => $validated['email']])->itemDiscount / ((float) $exchangeRate ?: 1.0)
                        ),
                        true
                    );
                } catch (\RuntimeException $e) {
                    DB::rollBack();
                    return response()->json(['status' => false, 'message' => $e->getMessage()], 422);
                }

                $shippingRateService = app(\App\Services\FedEx\ShippingRateService::class);
                $ratesResponse = $shippingRateService->getCheckoutShippingRates(
                    $validated['destination'],
                    $packageInfo,
                    $storeId,
                    null,
                    $currencyCode,
                    // Only the selected method (and FedEx service), as
                    // order-calculate quotes it: another method's failure
                    // can never remove this one's rate.
                    (int) $validated['method_id'],
                    !empty($validated['service_type']) ? (string) $validated['service_type'] : null
                );

                $rates = $ratesResponse['rates'] ?? [];
                $matchedRate = null;
                foreach ($rates as $rate) {
                    if ((int) $rate['method_id'] === (int) $validated['method_id']) {
                        if (empty($validated['service_type']) || ($rate['service_type'] ?? '') === $validated['service_type']) {
                            $matchedRate = $rate;
                            break;
                        }
                    }
                }

                if ($matchedRate) {
                    $shippingCost = (float) $matchedRate['total_charge'];
                    $shippingProvider = $matchedRate['service_type'] ?? null;
                    $shippingData = $matchedRate['display_name'] ?? $shippingProvider;
                } elseif (!$isDraft) {
                    // A placed order is never charged without its selected
                    // shipping (as order-calculate refuses it); a missing rate
                    // used to become shipping 0 and an amount mismatch.
                    DB::rollBack();
                    return response()->json([
                        'status'  => false,
                        'message' => ($ratesResponse['code'] ?? null) === 'SHIPPING_CURRENCY_CONVERSION_FAILED'
                            ? 'Shipping rates could not be converted to the selected currency.'
                            : 'The selected shipping method is not available for this destination.',
                    ], 422);
                }
            }

            // Custom shipping: the staff-entered cost (once, in the order
            // currency); None: no shipping. Otherwise the old shippingMethod
            // is the fallback, only when no server rate was matched; a matched
            // free (0) quote is kept.
            if ($shippingOption) {
                $shippingCost = round($shippingOption['cost'], app(\App\Services\CurrencyPrecision::class)->decimals($storeId, $currencyCode));
                $shippingProvider = $shippingOption['type'];
                $shippingData = $shippingOption['name'];
            } elseif (empty($matchedRate) && $shippingCost == 0) {
                $shippingCost = (float) (
                    $shippingMethod['cost']
                    ?? $shippingMethod['total_charge']
                    ?? $request->input('shippingMethod.cost')
                    ?? $request->input('shippingMethod.total_charge')
                    ?? 0
                );
                $shippingProvider = $shippingMethod['provider']
                    ?? $shippingMethod['method']
                    ?? $shippingMethod['display_name']
                    ?? null;
                $shippingData = $shippingMethod['data']
                    ?? $shippingMethod['display_name']
                    ?? $shippingMethod['method']
                    ?? $billingInput['shippingMethod']
                    ?? $shippingProvider;
            }

            $shippingMethodId = is_numeric($shippingMethod['method'] ?? null) ? (int) $shippingMethod['method'] : null;

            $lineDecimals = app(\App\Services\CurrencyPrecision::class)->decimals($storeId, $currencyCode);
            $mapProducts = function ($items) use ($storeId, $exchangeRate, $lineDecimals) {
                $pricingQuantities = \App\Services\ProductPricing::quantities($items);
                return collect($items)->map(function ($item) use ($storeId, $exchangeRate, $lineDecimals, $pricingQuantities) {
                    $productId = $item['product_id'] ?? $item['productId'];
                    $hasPrice = array_key_exists('price', $item) && $item['price'] !== null && $item['price'] !== '';

                    if ($hasPrice) {
                        // Staff-set price, at the order currency's precision (as order-calculate prices it).
                        $price = round((float) $item['price'], $lineDecimals);
                    } else {
                        $basePrice = \App\Services\ProductPricing::unitPrice(Product::where('store_id', $storeId)->findOrFail($productId), $pricingQuantities[(int) $productId] ?? 1);
                        $price = round($basePrice * $exchangeRate, $lineDecimals);
                    }

                    return [
                        'product_id' => $productId,
                        'quantity'   => (int) $item['quantity'],
                        'price'      => $price,
                    ];
                })->all();
            };

            $shippingDestinations = $validated['shippingDestinations'] ?? [];

            if (empty($shippingDestinations)) {
                $shippingDestinations = [[
                    'address'    => $billingInput,
                    'products'   => $validated['products'],
                    'staffNotes' => '',
                ]];
            }

            $displayPaymentMethod = $isCard
                ? 'Credit Card (Via Stripe)'
                : ($isManualPayment ? 'Manual payment' : ($validated['paymentMethod']['method'] ?? 'N/A'));
            if ($isOfflinePayment) {
                // The store's configured name of the offline method, not its code.
                $displayPaymentMethod = app(\App\Services\PaymentMethodLabels::class)->offlineName((int) $storeId, $paymentChoice['code']) ?? $displayPaymentMethod;
            }

            $orders = [];
            $requiresAction = null;
            // Intents authorized earlier in this request; released if a later
            // step fails and the orders are rolled back.
            $pendingIntents = [];
            $stripeOptions = null;
            $destinationIndex = -1;

            // Coupon rules checked once for the whole order (all destinations)
            // before any order or payment is created.
            $couponContext = fn($address) => [
                'shippingCost'     => (float) $shippingCost,
                'handlingFee'      => $this->separateHandlingFee($matchedRate ?? null),
                'exchangeRate'     => $exchangeRate,
                'currencyCode'     => $couponCurrencyCode,
                'manualDiscount'   => $manualDiscount,
                'userId'           => $storeUser->id ?? null,
                'email'            => $validated['email'],
                'countryCode'      => $validated['destination']['country_code'] ?? \App\Services\CouponDiscountCalculator::countryCode($address['country'] ?? null),
                'state'            => $validated['destination']['state'] ?? ($address['state'] ?? null),
                'postalCode'       => $validated['destination']['postal_code'] ?? ($address['zip'] ?? null),
                'shippingMethodId' => $validated['method_id'] ?? $shippingMethodId,
            ];

            if (!empty($validated['coupon']) && !empty($coupon)) {
                $allCouponItems = [];
                foreach ($shippingDestinations as $destination) {
                    $allCouponItems = array_merge($allCouponItems, $this->couponItems($mapProducts($destination['products'] ?? $validated['products'])));
                }
                foreach ($shippingDestinations as $destination) {
                    $couponCheck = app(\App\Services\CouponDiscountCalculator::class)->calculate($coupon, $allCouponItems, $couponContext($destination['address'] ?? $billingInput));
                    if (!$couponCheck['valid']) {
                        DB::rollBack();
                        return response()->json(['status' => false, 'message' => $couponCheck['message']], 422);
                    }
                }
            }

            foreach ($shippingDestinations as $destination) {
                $shippingAddress = $destination['address'] ?? $billingInput;
                $products = $mapProducts($destination['products'] ?? $validated['products']);

                $cartTotal = 0;
                foreach ($products as $item) {
                    Product::where('store_id', $storeId)->findOrFail($item['product_id']);
                    $cartTotal += $item['price'] * $item['quantity'];
                }

                $promotions = $this->dashboardPromotions((int) $storeId, $currency ?? null, (float) $exchangeRate, $products, $this->promotionShipments(
                    ['method_id' => $validated['method_id'] ?? $shippingMethodId, 'destination' => ($validated['destination'] ?? null) ?: array_filter(['country_code' => \App\Services\CouponDiscountCalculator::countryCode($shippingAddress['country'] ?? null), 'state' => $shippingAddress['state'] ?? null, 'postal_code' => $shippingAddress['zip'] ?? null])],
                    (float) $shippingCost, $matchedRate ?? null
                ), ['hasCoupon' => !empty($validated['coupon']) && !empty($coupon), 'userId' => $storeUser->id ?? null, 'email' => $validated['email']]);

                // Coupon: discount only on the coupon's products/categories in this
                // destination (validated for the whole order before this loop).
                if (!empty($validated['coupon']) && !empty($coupon)) {
                    $couponResult = app(\App\Services\CouponDiscountCalculator::class)->calculate($coupon, $this->couponItemsAfterPromotions((int) $storeId, $products, $promotions), ['manualDiscount' => $manualDiscount + $promotions->discount(), 'shippingCost' => max(0.0, (float) $shippingCost - $promotions->shippingDiscount)] + $couponContext($shippingAddress));
                    $convertedDiscount = $couponResult['valid'] ? $couponResult['discount'] : 0;
                }

                // The manual discount never exceeds this order's merchandise left
                // after the coupon's item discount (as the order-calculate preview caps it).
                $appliedManualDiscount = round(min(max(0.0, (float) $manualDiscount), max(0.0, $cartTotal - $promotions->itemDiscount - (float) (isset($couponResult) ? ($couponResult['itemDiscount'] ?? 0) : 0))), $lineDecimals);
                $totalAmount = $cartTotal + $shippingCost - $promotions->discount() - $convertedDiscount - $appliedManualDiscount;
                if ($totalAmount < 0) {
                    $totalAmount = 0;
                }
                // Order currency precision; a card charge is capped at the
                // provider's minor unit so the stored total equals the charge.
                $cardDecimals = min($lineDecimals, \App\Services\CurrencyConverter::providerExponent($currencyCode));
                $totalAmount = round($totalAmount, $isCard && !$isDraft ? $cardDecimals : $lineDecimals);

                // ===== AMOUNT VERIFICATION =====
                $frontendAmount = (int) $request->input('amount', 0);
                if ($frontendAmount > 0) {
                    $calculatedCents = app(\App\Services\CurrencyConverter::class)->toMinorUnits(round($totalAmount, $cardDecimals), $currencyCode);
                    if (abs($calculatedCents - $frontendAmount) > 1) {
                        DB::rollBack();
                        return response()->json([
                            'status'     => false,
                            'message'    => 'Amount mismatch. Order cannot be placed.',
                            'calculated' => $calculatedCents,
                            'received'   => $frontendAmount,
                        ], 422);
                    }
                }

                $shippingLabel = $shippingOption
                    ? $shippingOption['name']
                    : ($shippingMethod['display_name']
                    ?? $shippingMethod['data']
                    // shippingMethod.method may be only the rate's id.
                    ?? $matchedRate['display_name']
                    ?? $shippingMethod['method']
                    ?? $shippingProvider);

                $billing = BillingInformation::create([
                    'store_id'        => $storeId,
                    'customer_id'     => $customer->id,
                    'user_id'         => $storeUser->id,
                    'first_name'      => $shippingAddress['firstName'] ?? $validated['firstName'] ?? null,
                    'last_name'       => $shippingAddress['lastName'] ?? $validated['lastName'] ?? null,
                    'company_name'    => $shippingAddress['companyName'] ?? $validated['companyName'] ?? null,
                    'email'           => $shippingAddress['email'] ?? $validated['email'] ?? $customer->email,
                    'phone'           => $shippingAddress['phone'] ?? $validated['phone'] ?? null,
                    'address_line_1'  => $shippingAddress['addressLine1'] ?? null,
                    'address_line_2'  => $shippingAddress['addressLine2'] ?? null,
                    'city'            => $shippingAddress['city'] ?? null,
                    'state'           => $shippingAddress['state'] ?? null,
                    'zip'             => $shippingAddress['zip'] ?? null,
                    'country'         => $shippingAddress['country'] ?? null,
                    'payment_method'  => $displayPaymentMethod,
                    'shipping_method' => $shippingProvider ?? $shippingAddress['shippingMethod'] ?? null,
                    'shipping_data'   => $shippingOption
                        ? self::dashboardShippingOptionData($shippingOption, (float) $shippingCost)
                        : (!empty($matchedRate)
                        ? $this->shippingRateSnapshot($matchedRate, [
                            'display_name' => $shippingLabel,
                            'label'        => $shippingLabel,
                            'data'         => $shippingMethod['data'] ?? $shippingLabel,
                        ])
                        : [
                            'display_name' => $shippingLabel,
                            'label'        => $shippingLabel,
                            'data'         => $shippingMethod['data'] ?? $shippingLabel,
                        ]),
                ]);

                $billFirst = $formAddress['firstName'] ?? $validated['firstName'] ?? $customer->first_name;
                $billLast  = $formAddress['lastName'] ?? $validated['lastName'] ?? $customer->last_name;

                $billingAddressJson = [
                    'name'         => $formAddress['name'] ?? (trim(($billFirst ?? '') . ' ' . ($billLast ?? '')) ?: null),
                    'firstName'    => $billFirst,
                    'lastName'     => $billLast,
                    'companyName'  => $formAddress['companyName'] ?? $validated['companyName'] ?? $customer->company_name,
                    'email'        => $formAddress['email'] ?? $validated['email'] ?? $customer->email,
                    'phone'        => $formAddress['phone'] ?? $validated['phone'] ?? $customer->phone,
                    'addressLine1' => $formAddress['addressLine1'] ?? null,
                    'addressLine2' => $formAddress['addressLine2'] ?? null,
                    'city'         => $formAddress['city'] ?? null,
                    'state'        => $formAddress['state'] ?? null,
                    'zip'          => $formAddress['zip'] ?? null,
                    'country'      => $formAddress['country'] ?? null,
                ];

                $intent = null;
                $riskData = [
                    'risk_score' => null,
                    'risk_level' => null,
                ];

                $destinationIndex++;

                if (!$isDraft && ($paymentMethodId || $createServerPaymentMethod)) {
                    if ($stripeOptions === null) {
                        try {
                            $stripeOptions = app(\App\Services\StripeConnectAccountResolver::class)
                                ->optionsForRequest($request, true, $currencyCode);
                        } catch (\App\Exceptions\StripeAccountUnavailableException $unavailable) {
                            DB::rollBack();
                            return response()->json(['status' => false, 'message' => $unavailable->getMessage()], 422);
                        }
                    }
                    $stripeCurrencyConnection = \App\Services\StripeConnectAccountResolver::connectEnabled()
                        ? app(\App\Services\StripeCurrencyConnectionResolver::class)
                            ->resolveForRequest($request, $currencyCode)
                        : null;

                    if ($createServerPaymentMethod) {
                        // One PaymentMethod on the currency's account, reused
                        // for every destination of this request.
                        $stripeResult = $this->createStripePaymentMethod($validated['paymentMethod'], $stripeOptions);
                        if (!$stripeResult['ok']) {
                            DB::rollBack();
                            return response()->json([
                                'status'  => false,
                                'message' => $stripeResult['message'],
                                'errors'  => $stripeResult['errors'] ?? null,
                            ], 422);
                        }
                        $paymentMethodId = $stripeResult['payment_method_id'];
                        $createServerPaymentMethod = false;
                    }

                    if ($request->filled('paymentIntentId') && count($shippingDestinations) !== 1) {
                        DB::rollBack();
                        return response()->json([
                            'status'  => false,
                            'message' => 'Resuming a 3D Secure payment is only supported for single-destination orders.',
                        ], 422);
                    }

                    try {
                        $intent = $this->createOrResumeDashboardIntent($request, [
                            'amount'               => app(\App\Services\CurrencyConverter::class)->toMinorUnits($totalAmount, $currencyCode),
                            'currency'             => strtolower($currencyCode),
                            'payment_method'       => $paymentMethodId,
                            'confirmation_method'  => 'manual',
                            'payment_method_types' => ['card'],
                            'confirm'              => true,
                            'capture_method'       => 'manual',
                            // order_number follows after the commit
                            // (tagDashboardIntents).
                            'metadata'             => [
                                'store_id' => (string) $storeId,
                                'currency' => strtoupper((string) $currencyCode),
                                'customer_id' => (string) $customer->id,
                            ],
                        // One key per destination: each destination is its own intent.
                        ], $stripeOptions, 'dashboard_new_customer_payment_' . $destinationIndex . '_');
                    } catch (\App\Exceptions\StripePaymentIntentMismatchException $mismatch) {
                        DB::rollBack();
                        $this->releaseDashboardIntents($pendingIntents, $stripeOptions, 'payment_method_mismatch');
                        return response()->json(['status' => false, 'message' => $mismatch->getMessage()], 422);
                    }

                    if (in_array($intent->status, ['requires_action', 'requires_source_action'])) {
                        // Nothing is kept until every payment is authorized.
                        DB::rollBack();

                        if (count($shippingDestinations) !== 1) {
                            $this->releaseDashboardIntents([...$pendingIntents, $intent], $stripeOptions, 'multi_destination_requires_action');
                            return response()->json([
                                'status'  => false,
                                'message' => 'This card requires authentication (3D Secure), which is not supported for multi-destination orders. Create one order per destination or use another card.',
                            ], 422);
                        }

                        return response()->json([
                            'status'                       => 'requires_action',
                            'payment_intent_client_secret' => $intent->client_secret,
                            'payment_intent_id'            => $intent->id,
                            'payment_method_id'            => $paymentMethodId,
                            'data'                         => [],
                        ]);
                    } elseif ($intent->status !== 'requires_capture') {
                        DB::rollBack();
                        $this->releaseDashboardIntents($pendingIntents, $stripeOptions, 'later_destination_failed');
                        // New customer and order were rolled back: log by email only.
                        \App\Services\StoreLogService::paymentFailed(
                            null,
                            $storeId,
                            'Payment authorization failed. Status: ' . $intent->status,
                            ['transaction_id' => $intent->id, 'amount' => $totalAmount, 'currency' => $currencyCode, 'payment_method' => 'card', 'channel' => 'admin-panel'],
                            ['user_id' => auth('sanctum')->id(), 'email' => $customer->email ?? null]
                        );
                        return response()->json([
                            'status'  => false,
                            'message' => 'Payment authorization failed. Status: ' . $intent->status,
                        ], 400);
                    } else {
                        $existingPayment = Payment::where('stripe_session_id', $intent->id)->first();

                        if ($existingPayment) {
                            DB::rollBack();

                            if ($this->isRecordedDashboardPayment($existingPayment)) {
                                $existingOrder = Order::with('items.product.images', 'billingInformation', 'customer')
                                    ->where('store_id', $storeId)
                                    ->find($existingPayment->order_id);

                                return response()->json([
                                    'status'  => true,
                                    'message' => 'Payment already processed.',
                                    'data'    => new OrderResource($existingOrder),
                                ]);
                            }

                            return response()->json([
                                'status'  => false,
                                'message' => 'Payment has already been processed.',
                            ], 409);
                        }

                        $pendingIntents[] = $intent;
                    }
                }

                $orderPayload = [
                    'store_id'                     => $storeId,
                    'customer_id'                  => $customer->id,
                    'user_id'                      => $storeUser->id,
                    'billing_information_id'       => $billing->id,
                    // Only manual_payment (taken by staff: paid) awaits
                    // fulfillment; every other method awaits payment.
                    'status'                       => $isDraft ? 'Incomplete' : ($isManualPayment ? 'Awaiting Fulfillment' : 'Awaiting Payment'),
                    'is_draft'                     => $isDraft,
                    'isdrafturl'                   => null,
                    'device_type'                  => $validated['deviceType'] ?? null,
                    'channel'                      => 'admin-panel',
                    'ip_address'                   => $validated['ipAddress'] ?? null,
                    'order_place_country'          => $validated['orderPlaceCountry'] ?? null,
                    // Drafts keep their existing value (read when the draft is placed).
                    'email_invoice'                => $isDraft ? ($validated['emailInvoice'] ?? true) : $emailInvoice,
                    'billing_same'                 => $validated['billingSame'] ?? empty($validated['shippingDestinations']),
                    'is_save_address_for_billing'  => (bool) ($formAddress['saveToAddressBook'] ?? $validated['isSaveAddressForBilling'] ?? false),
                    'is_save_address_for_shipping' => (bool) ($billingInput['saveToAddressBook'] ?? $validated['isSaveAddressForShipping'] ?? false),
                    'newsletter'                   => $validated['newsletter'] ?? $validated['receiveOffers'] ?? false,
                    'shipping_cost'                => $shippingCost,
                    'shipping_provider'            => $shippingProvider,
                    'shipping_method'              => $shippingMethodId,
                    'comments'                     => $validated['comments'] ?? null,
                    'staff_notes'                  => $validated['staffNotes'] ?? $destination['staffNotes'] ?? null,
                    'total_amount'                 => $totalAmount,
                    'currency_code'                => $currencyCode,
                    'currency_symbol'              => $currencySymbol,
                    'exchange_rate'                => $exchangeRate,
                    'discountAmount'               => $convertedDiscount,
                    'manual_discount'              => $appliedManualDiscount,
                    'coupon_code'                  => $couponCode,
                    'user_type'                    => $validated['userType'] ?? null,
                    'billing_address'              => $billingAddressJson,
                ];

                // Draft orders must not consume the configured order-number sequence.
                $order = Order::create(array_merge($orderPayload, ['order_number' => null], \App\Services\Checkout\CheckoutAdjustments::orderColumns($promotions->discount())));
                if (!$isDraft) {
                    app(\App\Services\OrderNumberGenerator::class)
                        ->assign($order, (int) $storeId);
                    $order->refresh();
                }

                // ===== ADDRESS BOOK (original logic kept) =====
                $saveBilling = (bool) ($formAddress['saveToAddressBook'] ?? $validated['isSaveAddressForBilling'] ?? false);
                $saveShipping = (bool) ($billingInput['saveToAddressBook'] ?? $validated['isSaveAddressForShipping'] ?? false);

                $shippingAddressForBook = [
                    'firstName'    => $shippingAddress['firstName'] ?? $validated['firstName'] ?? $customer->first_name,
                    'lastName'     => $shippingAddress['lastName'] ?? $validated['lastName'] ?? $customer->last_name,
                    'companyName'  => $shippingAddress['companyName'] ?? $validated['companyName'] ?? $customer->company_name,
                    'email'        => $shippingAddress['email'] ?? $validated['email'] ?? $customer->email,
                    'phone'        => $shippingAddress['phone'] ?? $validated['phone'] ?? $customer->phone,
                    'addressLine1' => $shippingAddress['addressLine1'] ?? null,
                    'addressLine2' => $shippingAddress['addressLine2'] ?? null,
                    'city'         => $shippingAddress['city'] ?? null,
                    'state'        => $shippingAddress['state'] ?? null,
                    'zip'          => $shippingAddress['zip'] ?? null,
                    'country'      => $shippingAddress['country'] ?? null,
                ];

                $billingBookAddress = [
                    'firstName'    => $formAddress['firstName'] ?? $validated['firstName'] ?? $customer->first_name,
                    'lastName'     => $formAddress['lastName'] ?? $validated['lastName'] ?? $customer->last_name,
                    'companyName'  => $formAddress['companyName'] ?? $validated['companyName'] ?? $customer->company_name,
                    'phone'        => $formAddress['phone'] ?? $validated['phone'] ?? $customer->phone,
                    'addressLine1' => $formAddress['addressLine1'] ?? null,
                    'addressLine2' => $formAddress['addressLine2'] ?? null,
                    'city'         => $formAddress['city'] ?? null,
                    'state'        => $formAddress['state'] ?? null,
                    'zip'          => $formAddress['zip'] ?? null,
                    'country'      => $formAddress['country'] ?? null,
                ];

                // The customer's address book, with the customer-address/store
                // rules (CustomerAddressBook): an identical address is never
                // saved twice, so billing and shipping with the same address
                // make one entry. Billing and shipping follow their own flags.
                $addressBook = app(\App\Services\CustomerAddressBook::class);
                if ($saveBilling) {
                    $addressBook->saveFromOrder((int) $storeId, (int) $customer->id, $billingBookAddress);
                }
                if ($saveShipping) {
                    $addressBook->saveFromOrder((int) $storeId, (int) $customer->id, $shippingAddressForBook);
                }

                if ($saveBilling || $saveShipping) {
                    $shippingAddressJson = [
                        'name'         => trim(($shippingAddress['firstName'] ?? '') . ' ' . ($shippingAddress['lastName'] ?? '')) ?: null,
                        'firstName'    => $shippingAddress['firstName'] ?? $validated['firstName'] ?? null,
                        'lastName'     => $shippingAddress['lastName'] ?? $validated['lastName'] ?? null,
                        'companyName'  => $shippingAddress['companyName'] ?? $validated['companyName'] ?? null,
                        'email'        => $shippingAddress['email'] ?? $validated['email'] ?? $customer->email,
                        'phone'        => $shippingAddress['phone'] ?? $validated['phone'] ?? null,
                        'addressLine1' => $shippingAddress['addressLine1'] ?? null,
                        'addressLine2' => $shippingAddress['addressLine2'] ?? null,
                        'city'         => $shippingAddress['city'] ?? null,
                        'state'        => $shippingAddress['state'] ?? null,
                        'zip'          => $shippingAddress['zip'] ?? null,
                        'country'      => $shippingAddress['country'] ?? null,
                    ];

                    SavedAddress::create([
                        'store_id'         => $storeId,
                        'user_id'          => $storeUser->id,
                        'order_id'         => $order->id,
                        'billing_address'  => $saveBilling ? $billingAddressJson : null,
                        'shipping_address' => $saveShipping ? $shippingAddressJson : null,
                    ]);
                }

                $adjustments = app(\App\Services\Checkout\CheckoutAdjustments::class);
                $adjustments->addFreeItems($order, $promotions, fn ($giftOrder, $giftLine, $giftProduct) => $this->reserveCheckoutStock($giftOrder, $giftLine, $giftProduct));
                if ($promotionProblem = $adjustments->recordPromotions($order, $promotions, $storeUser->id ?? null, $validated['email'])) {
                    DB::rollBack();
                    return response()->json(['status' => false, 'message' => $promotionProblem, 'reason' => 'promotion_unavailable'], 422);
                }

                // ===== ORDER ITEMS =====
                foreach ($products as $item) {
                    $product = Product::where('store_id', $storeId)->findOrFail($item['product_id']);

                    $orderItem = OrderItem::create([
                        'order_id'   => $order->id,
                        'product_id' => $product->id,
                        'quantity'   => $item['quantity'],
                        'price'      => $item['price'],
                        'total'      => $item['price'] * $item['quantity'],
                        'store_id'   => $storeId,
                    ]);

                    if (!$isDraft) {
                        // ECOMAPI-08: tracked inventory cannot go negative.
                        if (!$this->reserveCheckoutStock($order, $orderItem, $product)) {
                            DB::rollBack();
                            return response()->json([
                                'status'    => false,
                                'message'   => "Insufficient stock for {$product->name}.",
                                'productId' => (int) $product->id,
                            ], 422);
                        }
                        $product->increment('sold_count', $item['quantity']);
                    }
                }

                // ===== DRAFT LOGIC (original kept) =====
                if ($isDraft) {
                    $formUserId = $storeUser?->id ?? $customer->user_id ?? $user?->id;

                    $quoteUrl = $this->draftQuote->makeDraftQuoteUrl(
                        $order->fresh('customer'),
                        $storeUser ?? null,
                        $storeId
                    );

                    $order->update(['isdrafturl' => $quoteUrl]);

                    $quoteToken = null;
                    if ($quoteUrl && str_contains($quoteUrl, 'quoteToken=')) {
                        $quoteToken = substr($quoteUrl, strpos($quoteUrl, 'quoteToken=') + 11);
                    }

                    if ($quoteToken) {
                        $couponEmail = strtolower(trim(
                            $formAddress['email'] ?? $billingInput['email'] ?? $validated['email'] ?? $customer->email ?? ''
                        ));

                        $this->linkDraftCouponUsage((int) $storeId, $couponCode, $coupon ?? null, $couponEmail, $formUserId, $quoteToken);
                    }

                    if (!empty($storeUser?->id)) {
                        foreach ($validated['products'] as $raw) {
                            $productId = $raw['product_id'] ?? $raw['productId'];
                            $qty = (int) $raw['quantity'];
                            $hasPrice = array_key_exists('price', $raw) && $raw['price'] !== null && $raw['price'] !== '';

                            $cartRow = Cart::create([
                                'store_id'    => $storeId,
                                'user_id'     => $storeUser->id,
                                'product_id'  => $productId,
                                'quantity'    => $qty,
                                'isdraftcart' => 1,
                                'quote_token' => $quoteToken,
                            ]);

                            if ($hasPrice) {
                                OrderCartItemProduct::create([
                                    'order_id'   => $order->id,
                                    'user_id'    => $formUserId,
                                    'product_id' => $productId,
                                    'cart_id'    => $cartRow->id,
                                    'price'      => round((float) $raw['price'], $lineDecimals),
                                    'qty'        => $qty,
                                ]);
                            }
                        }
                    }

                    $sessionId = $request->header('X-Session-ID') ?? session()->getId();

                    CheckoutFormData::updateOrCreate(
                        [
                            'store_id'    => $storeId,
                            'user_id'     => $formUserId,
                            'quote_token' => $quoteToken ?? null,
                        ],
                        [
                            'session_id' => $sessionId,
                            'shipping_form_data' => [
                                'email'          => $billingInput['email'] ?? $validated['email'] ?? '',
                                'firstName'      => $billingInput['firstName'] ?? $validated['firstName'] ?? '',
                                'lastName'       => $billingInput['lastName'] ?? $validated['lastName'] ?? '',
                                'company'        => $billingInput['company'] ?? $billingInput['companyName'] ?? $validated['company'] ?? $validated['companyName'] ?? '',
                                'phone'          => $billingInput['phone'] ?? $validated['phone'] ?? '',
                                'address1'       => $billingInput['address1'] ?? $billingInput['addressLine1'] ?? $validated['address1'] ?? $validated['addressLine1'] ?? '',
                                'address2'       => $billingInput['address2'] ?? $billingInput['addressLine2'] ?? $validated['address2'] ?? $validated['addressLine2'] ?? '',
                                'city'           => $billingInput['city'] ?? $validated['city'] ?? '',
                                'country'        => $billingInput['country'] ?? $validated['country'] ?? '',
                                'state'          => $billingInput['state'] ?? $validated['state'] ?? '',
                                'zip'            => $billingInput['zip'] ?? $validated['zip'] ?? '',
                                'newsletter'     => $validated['newsletter'] ?? $validated['receiveOffers'] ?? false,
                                'shippingMethod' => $shippingMethod['method'] ?? $shippingMethod['data'] ?? $shippingMethod['provider'] ?? '',
                                'billingSame'    => $validated['billingSame'] ?? true,
                                'orderComment'   => $validated['orderComment'] ?? $validated['comments'] ?? '',
                            ],
                            'billing_form_data' => [
                                'billingFirstName' => $formAddress['firstName'] ?? $validated['firstName'] ?? '',
                                'billingLastName'  => $formAddress['lastName'] ?? $validated['lastName'] ?? '',
                                'billingCompany'   => $formAddress['company'] ?? $formAddress['companyName'] ?? $validated['company'] ?? $validated['companyName'] ?? '',
                                'billingPhone'     => $formAddress['phone'] ?? $validated['phone'] ?? '',
                                'billingAddress1'  => $formAddress['address1'] ?? $formAddress['addressLine1'] ?? $validated['address1'] ?? $validated['addressLine1'] ?? '',
                                'billingAddress2'  => $formAddress['address2'] ?? $formAddress['addressLine2'] ?? $validated['address2'] ?? $validated['addressLine2'] ?? '',
                                'billingCity'      => $formAddress['city'] ?? $validated['city'] ?? '',
                                'billingCountry'   => $formAddress['country'] ?? $validated['country'] ?? '',
                                'billingState'     => $formAddress['state'] ?? $validated['state'] ?? '',
                                'billingZip'       => $formAddress['zip'] ?? $validated['zip'] ?? '',
                            ],
                        ]
                    );

                    $cartIds = [];
                    if (!empty($storeUser?->id)) {
                        $cartIds = Cart::where('store_id', $storeId)
                            ->where('user_id', $storeUser->id)
                            ->where('quote_token', $quoteToken)
                            ->pluck('id')
                            ->values()
                            ->all();
                    }

                    CartShippingRate::create([
                        'store_id'     => $storeId,
                        'user_id'      => $formUserId,
                        'session_id'   => $sessionId,
                        'quote_token'  => $quoteToken,
                        'cart_ids'     => $cartIds,
                        // The selected shipping method (order-calculate's method_id).
                        'shipping_method_id' => \App\Models\ShippingMethod::idForStore(
                            $validated['method_id'] ?? $shippingMethod['method_id'] ?? $shippingMethodId,
                            (int) $storeId
                        ),
                        'country'      => $shippingAddress['country'] ?? $billingInput['country'] ?? null,
                        'state'        => $shippingAddress['state'] ?? $billingInput['state'] ?? null,
                        'city'         => $shippingAddress['city'] ?? $billingInput['city'] ?? null,
                        'zip'          => $shippingAddress['zip'] ?? $billingInput['zip'] ?? null,
                        'service_type' => $shippingMethod['service_type'] ?? $shippingMethod['method'] ?? 'custom',
                        'method_type'  => $shippingMethod['method_type'] ?? $shippingMethod['method'] ?? $shippingProvider ?? 'custom',
                        'total_charge' => (float) ($shippingMethod['total_charge'] ?? $shippingMethod['cost'] ?? $shippingCost ?? 0),
                    ]);
                }

                // ===== PAYMENT =====
                if ($intent && ($intent->status ?? null) === 'requires_capture') {
                    Payment::create([
                        'order_id'          => $order->id,
                        'store_id'          => $storeId,
                        'stripe_session_id' => $intent->id,
                        'amount'            => $totalAmount,
                        'discountAmount'    => $convertedDiscount,
                        'payment_status'    => 'authorized',
                        'stripe_account_id' => $stripeOptions['stripe_account'] ?? null,
                        'stripe_livemode' => (bool) ($stripeCurrencyConnection['livemode'] ?? ($intent->livemode ?? false)),
                        'stripe_currency' => strtoupper($currencyCode),
                        'risk_score'        => $riskData['risk_score'],
                        'risk_level'        => $riskData['risk_level'],
                    ]);
                }

                // ===== MANUAL DISCOUNT (original value saved) =====
                foreach ($products as $item) {
                    ManualDiscount::create([
                        'store_id'        => $storeId ?: null,
                        'user_id'         => $storeUser->id,
                        'customer_id'     => $customer->id,
                        'order_id'        => $order->id,
                        'product_id'      => $item['product_id'] ?? null,
                        'discount_amount' => $manualDiscount,
                        'total_amount'    => $totalAmount,
                    ]);
                }

                // ===== TIMELINE =====
                $order->load('billingInformation');

                OrderTimeline::addEvent($order->id, $storeId, 'order_created', 'Order created', ['status' => $order->status], 'dot');
                if ($isDraft) {
                    // The new customer's welcome email is sent when this
                    // draft is placed (updateFromDashboard), not now.
                    OrderTimeline::addEvent($order->id, $storeId, self::WELCOME_EMAIL_HELD, 'Welcome email held until the order is placed', [], 'dot');
                }
                OrderTimeline::addEvent($order->id, $storeId, 'status_changed', 'Order status changed', [
                    'previous_status' => 'Incomplete',
                    'new_status'      => $order->status,
                ], 'dot');
                OrderTimeline::addEvent($order->id, $storeId, 'shipping_quote', 'Shipping quote persisted', [
                    'shipping_cost'   => $currencySymbol . app(\App\Services\CurrencyPrecision::class)->number($order->shipping_cost, $order->store_id, $order->currency_code),
                    'shipping_method' => $order->billingInformation->shipping_method ?? $shippingProvider,
                ], 'dot');
                OrderTimeline::addEvent($order->id, $storeId, 'order_confirmed', 'Order confirmed', [], 'dot');

                if ($intent) {
                    OrderTimeline::addEvent($order->id, $storeId, 'payment_authorized', 'Payment authorized', [
                        'source'         => $displayPaymentMethod,
                        'amount'         => $currencySymbol . app(\App\Services\CurrencyPrecision::class)->number($order->total_amount, $order->store_id, $order->currency_code),
                        'payment_intent' => $intent->id,
                    ], 'payment');
                }
                if ($isManualPayment && !$isDraft) {
                    $this->recordDashboardManualPayment(
                        $order,
                        (int) $storeId,
                        (float) $totalAmount,
                        $convertedDiscount,
                        $validated['paymentMethod']['description'] ?? null,
                        (string) $currencySymbol,
                        ['user_id' => $user?->id, 'customer_type' => 'registered', 'email' => $billingAddressJson['email'] ?? $customer->email]
                    );
                }

                // ===== STORE LOGS (manual order from dashboard) =====
                $logEmail   = $billingAddressJson['email'] ?? $customer->email;
                $logContext = ['user_id' => $user?->id, 'customer_type' => 'registered', 'email' => $logEmail];
                if ($intent && ($intent->status ?? null) === 'requires_capture') {
                    \App\Services\StoreLogService::payment(
                        $order,
                        'success',
                        'Payment with Credit Card (via Stripe) has been authorized successfully for Order ID: ' . \App\Services\StoreLogService::orderNumber($order),
                        [
                            'transaction_id' => $intent->id,
                            'status'         => 'authorized',
                            'amount'         => $totalAmount,
                            'currency'       => $currencyCode,
                            'payment_method' => 'card',
                            'channel'        => 'admin-panel',
                            'message'        => 'Payment authorized successfully; capture pending',
                        ],
                        $logContext
                    );
                    \App\Services\StoreLogService::payment(
                        $order,
                        'notice',
                        'Payment with Credit Card (via Stripe) is awaiting capture for Order ID: ' . \App\Services\StoreLogService::orderNumber($order),
                        [
                            'transaction_id' => $intent->id,
                            'status'         => 'requires_capture',
                            'amount'         => $totalAmount,
                            'currency'       => $currencyCode,
                            'payment_method' => 'card',
                            'channel'        => 'admin-panel',
                            'message'        => 'Additional payment step required',
                        ],
                        $logContext
                    );
                }
                \App\Services\StoreLogService::staffOrderCreated(
                    $order,
                    trim(($customer->first_name ?? '') . ' ' . ($customer->last_name ?? '')) ?: $customer->email,
                    $displayPaymentMethod ?? null
                );
                // ===== STORE LOGS END =====

                $order->load('items.product.images', 'items.product.brand', 'billingInformation', 'customer');

                // ===== EMAIL =====

                // A draft is not a placed order: no confirmation until it is placed.
                if ($emailInvoice && !$isDraft) {
                    app(\App\Services\DashboardOrderEmail::class)->sendOrderPlaced(
                        $order,
                        $customer,
                        (int) $storeId,
                        $billingAddressJson['email'] ?? $customer->email,
                        $logContext,
                        'NEW CUSTOMER ORDER EMAIL FAILED'
                    );
                }

                $orders[] = $order;
            }

            foreach ($orders as $ord) {
                $ord->refresh();
            }

            // The no-gateway claim points at the orders, committed with them.
            if ($offlineScope !== null) {
                $offlineIdempotency->complete((int) $storeId, $offlineScope, collect($orders)->pluck('id')->all(), $orders[0]->order_number ?? null);
            }

            DB::commit();

            if (isset($stripeOptions) && $pendingIntents !== []) {
                $this->tagDashboardIntents($orders, $stripeOptions);
            }

            // Creating a draft sends the customer nothing: no welcome email
            // for an account made only to hold a draft.
            if (!$isDraft) {
                $sendWelcomeEmail();
            }

            if ($requiresAction) {
                return response()->json([
                    'status'                       => 'requires_action',
                    'payment_intent_client_secret' => $requiresAction,
                    'data'                         => OrderResource::collection($orders),
                ]);
            }

            return response()->json([
                'status'  => true,
                'message' => 'New customer created and orders placed successfully.',
                'data'    => OrderResource::collection($orders),
            ]);
        } catch (\Stripe\Exception\CardException $e) {
            DB::rollBack();
            // Earlier destinations may already be authorized: release them.
            $this->releaseDashboardIntents($pendingIntents ?? [], $stripeOptions ?? null, 'card_declined');
            // New customer and order were rolled back: log by email only.
            \App\Services\StoreLogService::paymentFailed(
                null,
                $storeId,
                $e->getError()->message ?? $e->getMessage(),
                array_merge(\App\Services\StoreLogService::stripeErrorData($e), [
                    'amount'         => $totalAmount ?? null,
                    'currency'       => $currencyCode ?? null,
                    'payment_method' => 'card',
                    'channel'        => 'admin-panel',
                ]),
                [
                    'user_id' => auth('sanctum')->id(),
                    'email'   => isset($customer) ? ($customer->email ?? null) : ($request->input('email') ?? null),
                ]
            );
            return response()->json([
                'status'  => false,
                'message' => $e->getError()->message,
            ], 402);
        } catch (\Exception $e) {
            DB::rollBack();
            $this->releaseDashboardIntents($pendingIntents ?? [], $stripeOptions ?? null, 'order_creation_failed');
            return response()->json(array_merge([
                'status'  => false,
                'message' => 'Order creation failed.',
            ], $this->orderFailureDetails($e)), 500);
        }
    }

    // public function updateFromDashboard(Request $request, $id)
    // {
    //     $storeId = current_store_id();

    //     $validated = $request->validate([
    //         'customerId' => 'required|exists:customers,id',

    //         // Optional updates to customer
    //         'email'         => 'nullable|email',
    //         'password'      => 'nullable|string|min:6|confirmed',
    //         'firstName'     => 'nullable|string|max:255',
    //         'lastName'      => 'nullable|string|max:255',
    //         'phone'         => 'nullable|string|max:20',
    //         'companyName'   => 'nullable|string|max:255',
    //         'customerGroup' => 'nullable|string|max:255',
    //         'receiveOffers' => 'nullable|boolean',

    //         // Billing
    //         'billingInformation' => 'required|array',
    //         'billingInformation.firstName'      => 'nullable|string|max:255',
    //         'billingInformation.lastName'       => 'nullable|string|max:255',
    //         'billingInformation.phone'          => 'nullable|string|max:20',
    //         'billingInformation.companyName'    => 'nullable|string|max:255',
    //         'billingInformation.addressLine1'   => 'nullable|string|max:255',
    //         'billingInformation.addressLine2'   => 'nullable|string|max:255',
    //         'billingInformation.city'           => 'nullable|string|max:100',
    //         'billingInformation.state'          => 'nullable|string|max:100',
    //         'billingInformation.zip'            => 'nullable|string|max:20',
    //         'billingInformation.country'        => 'nullable|string|max:100',
    //         'billingInformation.paymentMethod'  => 'nullable|string|max:100',
    //         'billingInformation.shippingMethod' => 'nullable|string|max:100',

    //         // Notes
    //         'comments'   => 'nullable|string|max:1000',
    //         'staffNotes' => 'nullable|string|max:1000',

    //         // Products
    //         'products'               => 'required|array|min:1',
    //         'products.*.productId'   => 'required|exists:products,id',
    //         'products.*.quantity'    => 'required|integer|min:1',
    //     ]);

    //     try {
    //         DB::beginTransaction();
    //         $user = auth('sanctum')->user();

    //         // 1. Load order
    //         $order = Order::where('store_id', $storeId)
    //                       ->with(['billingInformation', 'items'])
    //                       ->findOrFail($id);

    //         // 2. Load customer
    //         $customer = Customer::where('store_id', $storeId)
    //                             ->findOrFail($validated['customerId']);

    //         // 3. Optional customer update
    //         $customer->update(array_filter([
    //             'first_name'            => $validated['firstName'] ?? null,
    //             'last_name'             => $validated['lastName'] ?? null,
    //             'company_name'          => $validated['companyName'] ?? null,
    //             'phone'                 => $validated['phone'] ?? null,
    //             'customer_group'        => $validated['customerGroup'] ?? null,
    //             'receive_review_emails' => $validated['receiveOffers'] ?? null,
    //             'country'               => $validated['billingInformation']['country'] ?? null,
    //             'state'                 => $validated['billingInformation']['state'] ?? null,
    //         ]));

    //         // 4. Update billing info
    //         $b = $validated['billingInformation'];
    //         $billing = $order->billingInformation;

    //         $billing->update([
    //             'first_name'       => $b['firstName'] ?? $billing->first_name,
    //             'last_name'        => $b['lastName'] ?? $billing->last_name,
    //             'company_name'     => $b['companyName'] ?? null,
    //             'phone'            => $b['phone'] ?? null,
    //             'address_line_1'   => $b['addressLine1'] ?? null,
    //             'address_line_2'   => $b['addressLine2'] ?? null,
    //             'city'             => $b['city'] ?? null,
    //             'state'            => $b['state'] ?? null,
    //             'zip'              => $b['zip'] ?? null,
    //             'country'          => $b['country'] ?? null,
    //             'payment_method'   => $b['paymentMethod'] ?? null,
    //             'shipping_method'  => $b['shippingMethod'] ?? null,
    //             'user_id'          => $user?->id,
    //             'customer_id'      => $customer->id,
    //         ]);

    //         \Log::info('Billing updated:', $billing->toArray());

    //         // 5. Update order
    //         $order->update([
    //             'customer_id'            => $customer->id,
    //             'billing_information_id' => $billing->id,
    //             'comments'               => $validated['comments'] ?? null,
    //             'staff_notes'            => $validated['staffNotes'] ?? null,
    //         ]);

    //         // 6. Delete old items
    //         $order->items()->delete();

    //         // 7. Insert new items
    //         $total = 0;
    //         foreach ($validated['products'] as $item) {
    //             $product = Product::where('store_id', $storeId)->findOrFail($item['productId']);
    //             $qty = $item['quantity'];
    //             $lineTotal = $product->price * $qty;

    //             OrderItem::create([
    //                 'order_id'   => $order->id,
    //                 'product_id' => $product->id,
    //                 'quantity'   => $qty,
    //                 'price'      => $product->price,
    //                 'total'      => $lineTotal,
    //                 'store_id'   => $storeId,
    //             ]);

    //             $total += $lineTotal;
    //         }

    //         // 8. Update total
    //         $order->update(['total_amount' => $total]);

    //         DB::commit();

    //         // ✅ 9. Reload fresh order with full relationships (this fixes your stale data issue)
    //         $order = Order::with([
    //             'billingInformation',
    //             'items.product.images',
    //             'customer'
    //         ])->findOrFail($order->id);

    //         return response()->json([
    //             'status'   => true,
    //             'message'  => 'Order updated successfully.',
    //             'customer' => new CustomerResource($customer),
    //             'order'    => new OrderResource($order),
    //         ]);

    //     } catch (ModelNotFoundException $e) {
    //         DB::rollBack();
    //         return response()->json([
    //             'status'  => false,
    //             'message' => 'Update failed.',
    //             'error'   => 'Record not found.',
    //         ], 404);
    //     } catch (\Exception $e) {
    //         DB::rollBack();
    //         return response()->json([
    //             'status'  => false,
    //             'message' => 'Update failed.',
    //             'error'   => $e->getMessage(),
    //         ], 500);
    //     }
    // }


    // public function advancedOrderSearch(Request $request)
    // {
    //     try {
    //         $storeId = current_store_id();

    //         if (!$storeId) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Store not selected or token invalid.',
    //             ], 400);
    //         }

    //         $query = Order::with([
    //             'items.product.images',
    //             'billingInformation',
    //             'customer'
    //         ])->where('store_id', $storeId);

    //         // ✅ If 'keywords' is filled, ONLY apply keyword-based filters
    //         if ($request->filled('keywords')) {
    //             $keywords = $request->input('keywords');

    //             $query->where(function ($q) use ($keywords) {
    //                 if (is_numeric($keywords)) {
    //                     $q->orWhere('id', $keywords);
    //                 }

    //                 $q->orWhere('status', 'like', "%{$keywords}%")
    //                   ->orWhere('total_amount', 'like', "%{$keywords}%")
    //                   ->orWhereHas('customer', function ($c) use ($keywords) {
    //                       $c->whereRaw("CONCAT(first_name, ' ', last_name) LIKE ?", ["%{$keywords}%"])
    //                         ->orWhere('first_name', 'like', "%{$keywords}%")
    //                         ->orWhere('last_name', 'like', "%{$keywords}%")
    //                         ->orWhere('email', 'like', "%{$keywords}%")
    //                         ->orWhere('phone', 'like', "%{$keywords}%");
    //                   })
    //                   ->orWhereHas('billingInformation', function ($b) use ($keywords) {
    //                       $b->where('first_name', 'like', "%{$keywords}%")
    //                         ->orWhere('last_name', 'like', "%{$keywords}%")
    //                         ->orWhere('phone', 'like', "%{$keywords}%")
    //                         ->orWhere('payment_method', 'like', "%{$keywords}%")
    //                         ->orWhere('shipping_method', 'like', "%{$keywords}%");
    //                   });
    //             });
    //         } else {
    //             $query->where(function ($q) use ($request) {
    //                 if ($request->filled('status')) {
    //                     $q->where('status', $request->input('status'));
    //                 }

    //                 if ($request->filled('paymentMethod')) {
    //                     $q->whereHas('billingInformation', function ($b) use ($request) {
    //                         $b->where('payment_method', $request->input('paymentMethod'));
    //                     });
    //                 }

    //                 if ($request->filled('shippingMethod')) {
    //                     $q->whereHas('billingInformation', function ($b) use ($request) {
    //                         $b->where('shipping_method', $request->input('shippingMethod'));
    //                     });
    //                 }

    //                 if ($request->filled('shippingProvider') && $request->input('shippingProvider') !== 'any') {
    //                     $q->where('tracking_carrier_name', $request->input('shippingProvider'));
    //                 }

    //                 if ($request->filled('coupon') && $request->input('coupon') !== 'any') {
    //                     $q->where('coupon_code', $request->input('coupon'));
    //                 }

    //                 if ($request->filled('fulfillmentSource') && $request->input('fulfillmentSource') !== 'any') {
    //                     $q->where('fulfillment_source', $request->input('fulfillmentSource'));
    //                 }

    //                 if ($request->filled('guest')) {
    //                     $q->whereNull('user_id');
    //                 }

    //                 if ($request->filled('preorderYes')) {
    //                     $q->where('channel', 'preorder');
    //                 }

    //                 if ($request->filled('orderIdFrom')) {
    //                     $q->where('id', '>=', $request->input('orderIdFrom'));
    //                 }

    //                 if ($request->filled('orderIdTo')) {
    //                     $q->where('id', '<=', $request->input('orderIdTo'));
    //                 }

    //                 if ($request->filled('orderTotalFrom')) {
    //                     $q->where('total_amount', '>=', $request->input('orderTotalFrom'));
    //                 }

    //                 if ($request->filled('orderTotalTo')) {
    //                     $q->where('total_amount', '<=', $request->input('orderTotalTo'));
    //                 }

    //                 if ($request->filled('dateRange') && $request->filled('dateType')) {
    //                     $column = match ($request->input('dateType')) {
    //                         'order-date'   => 'created_at',
    //                         'shipped-date' => 'shipped_at',
    //                         default        => 'created_at'
    //                     };

    //                     switch ($request->input('dateRange')) {
    //                         case 'Yesterday':
    //                             $q->whereDate($column, today()->subDay());
    //                             break;
    //                         case 'Today':
    //                             $q->whereDate($column, today());
    //                             break;
    //                         case 'Last7Days':
    //                             $q->whereDate($column, '>=', now()->subDays(7));
    //                             break;
    //                         case 'Last30Days':
    //                             $q->whereDate($column, '>=', now()->subDays(30));
    //                             break;
    //                     }
    //                 }
    //             });
    //         }

    //         $query->orderBy(
    //             $request->input('sortBy', 'id'),
    //             $request->input('sortDirection', 'asc')
    //         );

    //         $perPage = $request->input('perPage', 20);
    //         $orders = $query->paginate($perPage);

    //         return response()->json([
    //             'status'     => true,
    //             'message'    => 'Filtered orders fetched.',
    //             'data'       => OrderResource::collection($orders),
    //             'pagination' => [
    //                 'total'        => $orders->total(),
    //                 'count'        => $orders->count(),
    //                 'perPage'      => $orders->perPage(),
    //                 'currentPage'  => $orders->currentPage(),
    //                 'totalPages'   => $orders->lastPage(),
    //             ]
    //         ]);
    //     } catch (\Exception $e) {
    //         return response()->json([
    //             'status'  => false,
    //             'message' => 'Failed to fetch orders.',
    //             'error'   => $e->getMessage(),
    //         ], 500);
    //     }
    // }

    public function advancedOrderSearch(Request $request)
    {
        try {
            $storeId = current_store_id();

            if (!$storeId) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Store not selected or token invalid.',
                ], 400);
            }

            $query = Order::with([
                'items.product.images',
                'billingInformation',
                'customer'
            ])->where('store_id', $storeId);

            // ✅ Keyword search
            if ($request->filled('keywords')) {
                $keywords = trim($request->input('keywords'));

                $customerIds = \App\Models\Customer::where('store_id', $storeId)
                    ->where(function ($c) use ($keywords) {
                        $c->whereRaw("CONCAT(first_name, ' ', last_name) LIKE ?", ["%{$keywords}%"])
                            ->orWhere('first_name', 'like', "%{$keywords}%")
                            ->orWhere('last_name', 'like', "%{$keywords}%");
                    })->pluck('id');

                $billingIds = \App\Models\BillingInformation::where('store_id', $storeId)
                    ->where(function ($b) use ($keywords) {
                        $b->where('first_name', 'like', "%{$keywords}%")
                            ->orWhere('last_name', 'like', "%{$keywords}%")
                            ->orWhereRaw("CONCAT(first_name, ' ', last_name) LIKE ?", ["%{$keywords}%"])
                            ->orWhere('payment_method', 'like', "%{$keywords}%")
                            ->orWhere('shipping_method', 'like', "%{$keywords}%");
                    })->pluck('id');

                $query->where(function ($q) use ($keywords, $customerIds, $billingIds) {
                    $q->where('order_number', 'like', "%{$keywords}%")
                        ->orWhere('status', 'like', "%{$keywords}%");

                    if (is_numeric($keywords)) {
                        $q->orWhere('id', $keywords)
                            ->orWhere('total_amount', $keywords);
                    }

                    if ($customerIds->isNotEmpty()) {
                        $q->orWhereIn('customer_id', $customerIds);
                    }

                    if ($billingIds->isNotEmpty()) {
                        $q->orWhereIn('billing_information_id', $billingIds);
                    }

                    $q->orWhereHas('items.product', function ($p) use ($keywords) {
                        $p->where('name', 'like', "%{$keywords}%")
                            ->orWhere('sku', 'like', "%{$keywords}%");
                    });
                });
            }

            // ✅ Status filter
            if ($request->filled('status')) {
                $query->where('status', $request->input('status'));
            }

            // ✅ Payment Method
            if ($request->filled('paymentMethod')) {
                // An offline method matches by its code and by its names
                // (orders store the configured name since it is displayed).
                $paymentValues = app(\App\Services\PaymentMethodLabels::class)->storedValues((int) $storeId, (string) $request->input('paymentMethod'));
                $query->whereHas('billingInformation', function ($b) use ($paymentValues) {
                    $b->whereIn('payment_method', $paymentValues);
                });
            }

            // ✅ Shipping Provider
            if ($request->filled('shippingProvider') && $request->input('shippingProvider') !== 'any') {
                $query->where('tracking_carrier_name', $request->input('shippingProvider'));
            }

            // ✅ Shipping Method
            if ($request->filled('shippingMethod') && $request->input('shippingMethod') !== 'any') {
                $query->whereHas('billingInformation', function ($b) use ($request) {
                    $b->where('shipping_method', $request->input('shippingMethod'));
                });
            }

            // ✅ Fulfillment Source
            if ($request->filled('fulfillmentSource') && $request->input('fulfillmentSource') !== 'any') {
                $query->where('fulfillment_source', $request->input('fulfillmentSource'));
            }

            // ✅ Coupon Code
            if ($request->filled('coupon') && $request->input('coupon') !== 'any') {
                $query->where('coupon_code', $request->input('coupon'));
            }

            // ✅ Guest orders
            if ($request->filled('guest') && $request->input('guest') === 'true') {
                // Guest orders also get a customer record: user_type tells.
                $query->where(fn ($q) => $q->whereNull('customer_id')->orWhere('user_type', 'guest'));
            }

            // ✅ Preorder filters
            if (
                $request->filled('preorderYes') && $request->input('preorderYes') === 'true'
                && (!$request->filled('preorderNo') || $request->input('preorderNo') === 'false')
            ) {
                $query->where('channel', 'preorder');
            } elseif (
                $request->filled('preorderNo') && $request->input('preorderNo') === 'true'
                && (!$request->filled('preorderYes') || $request->input('preorderYes') === 'false')
            ) {
                $query->where(function ($q) {
                    $q->where('channel', '!=', 'preorder')
                        ->orWhereNull('channel');
                });
            }

            // ✅ Order ID Range
            if ($request->filled('orderIdFrom')) {
                $query->whereRaw('CAST(orders.order_number AS UNSIGNED) >= ?', [(int) $request->input('orderIdFrom')]);
            }

            if ($request->filled('orderIdTo')) {
                $query->whereRaw('CAST(orders.order_number AS UNSIGNED) <= ?', [(int) $request->input('orderIdTo')]);
            }

            // ✅ Order Total Range
            if ($request->filled('orderTotalFrom')) {
                $query->where('total_amount', '>=', (float) $request->input('orderTotalFrom'));
            }

            if ($request->filled('orderTotalTo')) {
                $query->where('total_amount', '<=', (float) $request->input('orderTotalTo'));
            }

            // ✅ Date Range filter
            if ($request->filled('dateRange')) {
                $dateType = $request->input('dateType', 'order-date');

                // Determine column based on date type
                if ($dateType === 'shipped-date') {
                    $columns = ['shipped_at'];
                } elseif ($dateType === 'both') {
                    $columns = ['created_at', 'shipped_at'];
                } else {
                    $columns = ['created_at'];
                }

                $dateRange = $request->input('dateRange');

                // Store-local days (localization timezone), as UTC ranges.
                $localization = app(\App\Services\StoreLocalization::class);
                $localStoreId = $localization->currentStoreId();
                $localNow = $localization->now($localStoreId);
                $range = null;
                if ($dateRange === 'custom' && $request->filled('dateFrom') && $request->filled('dateTo')) {
                    $range = $localization->daysRangeUtc($request->input('dateFrom'), $request->input('dateTo'), $localStoreId);
                } else {
                    $starts = [
                        'Yesterday'  => $localNow->copy()->subDay()->startOfDay(),
                        'Today'      => $localNow->copy()->startOfDay(),
                        'Last7Days'  => $localNow->copy()->subDays(7)->startOfDay(),
                        'Last30Days' => $localNow->copy()->subDays(30)->startOfDay(),
                        'Last90Days' => $localNow->copy()->subDays(90)->startOfDay(),
                        'Last365Days' => $localNow->copy()->subDays(365)->startOfDay(),
                    ];
                    if (isset($starts[$dateRange])) {
                        $end = in_array($dateRange, ['Yesterday', 'Today'], true)
                            ? $starts[$dateRange]->copy()->endOfDay()
                            : $localNow->copy()->endOfDay();
                        $range = $localization->utcRange($starts[$dateRange], $end);
                    }
                }

                if ($range) {
                    $query->where(function ($q) use ($columns, $range) {
                        foreach ($columns as $i => $col) {
                            $method = $i === 0 ? 'where' : 'orWhere';
                            $q->$method(function ($sub) use ($col, $range) {
                                $sub->where($col, '>=', $range[0])->where($col, '<=', $range[1]);
                            });
                        }
                    });
                }
            }

            // ✅ Deleted orders
            if ($request->filled('deletedOrder') && $request->input('deletedOrder') !== 'ignore') {
                $deleted = $request->input('deletedOrder');
                if ($deleted === 'only') {
                    $query->onlyTrashed();
                } elseif ($deleted === 'with') {
                    $query->withTrashed();
                }
            }

            // ✅ Sorting
            $sortBy = $request->input('sortBy', 'id');
            $sortDirection = $request->input('sortDirection', 'DESC');

            $allowedSorts = ['id', 'order_number', 'total_amount', 'created_at', 'updated_at', 'status', 'shipped_at'];
            if (!in_array($sortBy, $allowedSorts)) {
                $sortBy = 'id';
            }

            $query->orderBy($sortBy, $sortDirection);

            // ✅ Pagination
            $perPage = (int) $request->input('perPage', 20);
            $orders = $query->paginate($perPage);

            return response()->json([
                'status'     => true,
                'message'    => 'Filtered orders fetched.',
                'data'       => OrderResource::collection($orders),
                'pagination' => [
                    'total'        => $orders->total(),
                    'count'        => $orders->count(),
                    'perPage'      => $orders->perPage(),
                    'currentPage'  => $orders->currentPage(),
                    'totalPages'   => $orders->lastPage(),
                ]
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Failed to fetch orders.',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }


    public function downloadInvoice($ids)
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

        $store = app(\App\Services\StoreIdentity::class)->storeModelForStoreId((int) $storeId); // by stores.legacy_store_id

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
                    $mime = $mimeTypes[$extension] ?? 'image/png';
                    $logoBase64 = 'data:' . $mime . ';base64,' . base64_encode($logoContent);
                }
            } catch (\Exception $e) {
                \Log::warning('Invoice logo fetch failed: ' . $e->getMessage());
            }
        }

        $orders = $this->includeArchived(Order::with(['items.product.images', 'billingInformation', 'customer', 'payment']))
            ->where('store_id', $storeId)
            ->where('is_draft', false)
            ->whereIn('order_number', $idList)
            ->get()
            // Pages in the order requested (the dashboard list's order).
            ->sortBy(fn ($order) => array_search((string) $order->order_number, array_map('strval', $idList), true))
            ->values();

        if ($orders->isEmpty()) {
            abort(404);
        }

        $pdf = Pdf::loadView('pdf.invoice', [
            'orders'     => $orders,
            'order'      => $orders->first(),
            'logoBase64' => $logoBase64,
            'store'      => $store,
        ]);

        if ($orders->count() === 1) {
            return $pdf->download('invoice-' . $orders->first()->order_number . '.pdf');
        }

        return $pdf->download('invoices-' . now()->format('Ymd-His') . '.pdf');
    }

    public function downloadCustomerInvoice(Request $request, $ids)
    {
        $storeId = current_store_id();
        // A customer of THIS store (another store's token is no identity).
        $user = $request->user() ? \App\Support\StorefrontOrderAccess::shopper($request, $storeId) : null;

        if (!$user || (int) $user->userRole !== 2) {
            return response()->json([
                'status'  => false,
                'message' => 'Unauthorized. Customer access only.',
            ], 403);
        }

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

        $store = app(\App\Services\StoreIdentity::class)->storeModelForStoreId((int) $storeId); // by stores.legacy_store_id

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
                    $mime = $mimeTypes[$extension] ?? 'image/png';
                    $logoBase64 = 'data:' . $mime . ';base64,' . base64_encode($logoContent);
                }
            } catch (\Exception $e) {
                \Log::warning('Invoice logo fetch failed: ' . $e->getMessage());
            }
        }

        $orders = Order::with(['items.product.images', 'billingInformation', 'customer', 'payment'])
            ->where('store_id', $storeId)
            ->where('is_draft', false)
            ->whereIn('order_number', $idList)
            ->where('user_id', $user->id)
            ->get();

        if ($orders->isEmpty()) {
            return response()->json([
                'status'  => false,
                'message' => 'Invoice not found.',
            ], 404);
        }

        $pdf = Pdf::loadView('pdf.invoice', [
            'orders'     => $orders,
            'order'      => $orders->first(),
            'logoBase64' => $logoBase64,
            'store'      => $store,
        ]);

        if ($orders->count() === 1) {
            return $pdf->download('invoice-' . $orders->first()->order_number . '.pdf');
        }

        return $pdf->download('invoices-' . now()->format('Ymd-His') . '.pdf');
    }

    public function sendPaymentInvoice($orderId)
    {
        $storeId = current_store_id();

        // {id} is the order number (placed orders only).
        $order = Order::with(['items.product.images', 'billingInformation', 'customer', 'payment'])
            ->where('store_id', $storeId)
            ->whereOrderNumber($orderId)
            ->firstOrFail();

        $store = app(\App\Services\StoreIdentity::class)->storeModelForStoreId((int) $storeId); // by stores.legacy_store_id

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
                    $mime = $mimeTypes[$extension] ?? 'image/png';
                    $logoBase64 = 'data:' . $mime . ';base64,' . base64_encode($logoContent);
                }
            } catch (\Exception $e) {
                \Log::warning('Invoice logo fetch failed: ' . $e->getMessage());
            }
        }

        $pdf = Pdf::loadView('pdf.invoice', [
            'order'      => $order,
            'logoBase64' => $logoBase64,
            'store'      => $store,
        ]);

        // Use billing email
        $email = optional($order->billingInformation)->email;
        if ($email) {
            try {
                Mail::to($email)->send(new PaymentInvoiceMail($order, $pdf, $logoBase64, $storeId));
            } catch (\Throwable $mailError) {
                \App\Services\StoreLogService::orderEmail($order, 'Payment invoice email', $email, $mailError->getMessage(), ['user_id' => auth('sanctum')->id()]);
                throw $mailError; // preserve existing behaviour (request still fails as before)
            }
            \App\Services\StoreLogService::orderEmail($order, 'Payment invoice email', $email, null, ['user_id' => auth('sanctum')->id()]);
            \App\Services\StoreLogService::staffOrderAction($order, 'Payment invoice for order #' . \App\Services\StoreLogService::orderNumber($order) . ' emailed to ' . $email, 'order_invoice_email');
            OrderTimeline::addEvent($order->id, $storeId, 'invoice_sent', 'Invoice sent to customer', ['email' => $email] + self::timelineStaff(), 'email');
        }

        return response()->json(['message' => 'Invoice email sent successfully']);
    }
    public function resendInvoice($id)
    {
        try {
            $storeId = current_store_id();

            // {id} is the order number (placed orders only).
            $order = Order::with(['items.product.images', 'billingInformation'])
                ->where('store_id', $storeId)
                ->whereOrderNumber($id)
                ->firstOrFail();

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
                        $mime = $mimeTypes[$extension] ?? 'image/png';
                        $logoBase64 = 'data:' . $mime . ';base64,' . base64_encode($logoContent);
                    }
                } catch (\Exception $e) {
                    \Log::warning('Invoice logo fetch failed: ' . $e->getMessage());
                }
            }

            $pdf = Pdf::loadView('pdf.invoice', [
                'order'      => $order,
                'logoBase64' => $logoBase64,
                'store'      => app(\App\Services\StoreIdentity::class)->storeModelForStoreId((int) $storeId),
            ]);

            $email = optional($order->billingInformation)->email;
            if ($email) {
                try {
                    Mail::to($email)->send(new PaymentInvoiceMail($order, $pdf, $logoBase64, $storeId));
                } catch (\Throwable $mailError) {
                    \App\Services\StoreLogService::orderEmail($order, 'Invoice email', $email, $mailError->getMessage(), ['user_id' => auth('sanctum')->id()]);
                    throw $mailError; // handled by the existing catch below
                }
                \App\Services\StoreLogService::orderEmail($order, 'Invoice email', $email, null, ['user_id' => auth('sanctum')->id()]);
                \App\Services\StoreLogService::staffOrderAction($order, 'Invoice for order #' . \App\Services\StoreLogService::orderNumber($order) . ' resent to ' . $email, 'order_invoice_email');
                OrderTimeline::addEvent($order->id, $storeId, 'invoice_sent', 'Invoice resent to customer', ['email' => $email] + self::timelineStaff(), 'email');
            }

            return response()->json([
                'status'  => true,
                'message' => 'Invoice resent to ' . ($email ?? 'N/A'),
            ]);
        } catch (\Exception $e) {
            Log::error('Failed to resend invoice: ' . $e->getMessage(), [
                'order_id'  => $id,
                'exception' => $e,
            ]);

            return response()->json([
                'status'  => false,
                'message' => 'Failed to resend invoice. Please try again later.',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    /** Who did it, for a timeline event of the signed-in staff user. */
    private static function timelineStaff(): array
    {
        $staff = auth('sanctum')->user();
        $name = $staff ? (trim((string) $staff->name) ?: $staff->email) : null;

        return $name ? ['staff' => $name] : [];
    }

    public function getOrderTimeline(Request $request, $id)
    {
        try {
            $storeId = current_store_id();

            // Order number, or a draft's internal id (?isDraft=1|0 selects).
            $order = $this->findSharedOrder($request, $this->includeArchived(Order::where('store_id', $storeId)), $id);
            if ($order instanceof \Illuminate\Http\JsonResponse) {
                return $order;
            }

            // order_timelines.order_id is the internal orders.id.
            $timelines = OrderTimeline::where('order_id', $order->id)
                ->where('store_id', $storeId)
                ->orderBy('created_at', 'asc')
                ->orderBy('id', 'asc')
                ->get()
                ->map(function ($event) use ($storeId, $order) {
                    // Empty values are not shown, shipping codes by their
                    // name (events saved before also).
                    $details = $event->details;
                    if (is_array($details)) {
                        $details = array_filter($details, fn ($value) => $value !== null && $value !== '');
                        if (isset($details['shipping_method'])) {
                            $details['shipping_method'] = \App\Support\ShippingMethodLabel::for($details['shipping_method'], $order);
                        }
                    }

                    return [
                        'id'         => $event->id,
                        'eventType'  => $event->event_type,
                        'title'      => $event->title,
                        'details'    => $details,
                        'icon'       => $event->icon,
                        // Store timezone; date in the store's date format.
                        'date'       => \App\Support\StoreFormat::date($event->created_at, $storeId),
                        'time'       => \App\Support\StoreFormat::local($event->created_at, 'g:i A', $storeId),
                        'dateTimeFormatted' => \App\Support\StoreFormat::dateTime($event->created_at, $storeId),
                        'created_at' => $event->created_at,
                    ];
                });

            return response()->json([
                'status' => true,
                'data'   => [
                    'order_id'     => $order->public_id,
                    'order_number' => $order->order_number,
                    'timeline'     => $timelines,
                ],
            ]);
        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Order not found for this store.',
            ], 404);
        } catch (\Exception $e) {
            Log::error('Error fetching order timeline', [
                'order_id' => $id,
                'error'    => $e->getMessage(),
            ]);

            return response()->json([
                'status'  => false,
                'message' => 'An unexpected error occurred.',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    public function refund($id)
    {
        try {
            // {id} is the order number (placed orders only). The Stripe
            // idempotency key below keeps using the internal orders.id.
            $order = Order::whereOrderNumber($id)
                ->where('store_id', current_store_id())
                ->firstOrFail();

            if (in_array($order->status, ['Refunded', 'Cancelled'])) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Order already refunded or cancelled.',
                ], 400);
            }

            $payment = $order->payment()->whereNotNull('stripe_session_id')->first();
            if ($payment && empty($payment->stripe_account_id) && !\App\Services\StripeConnectAccountResolver::connectEnabled()) {
                // Legacy platform-level payment: refund on the platform
                // account without a connected-account context.
                app(\App\Services\StripeConnectAccountResolver::class)->platformOptions();
                $this->refundOrVoidStripePayment($payment, $order, []);
            } elseif ($payment && \App\Services\StripeConnectAccountResolver::isSandboxPlatformPayment($payment)) {
                // Created by the sandbox platform fallback: refund on the same
                // platform TEST account, without a connected-account context.
                app(\App\Services\StripeConnectAccountResolver::class)->sandboxPlatformOptions();
                $this->refundOrVoidStripePayment($payment, $order, []);
            } elseif ($payment) {
                $connection = app(\App\Services\StripeCurrencyConnectionResolver::class)->resolveForPayment($payment);
                if (!$connection) {
                    return response()->json(['status' => false, 'message' => 'Original Stripe account could not be resolved.'], 422);
                }
                $platformSecret = config("services.stripe.connect.{$connection['environment']}.secret");
                if (!$platformSecret) {
                    return response()->json(['status' => false, 'message' => 'Stripe platform configuration is unavailable.'], 422);
                }
                \Stripe\Stripe::setApiKey($platformSecret);
                $this->refundOrVoidStripePayment($payment, $order, ['stripe_account' => $connection['stripeAccountId']]);
            }

            $previousStatus = $order->status;
            $order->status = 'Refunded';
            $order->save();

            // ===================== STAFF LOG: REFUND =====================
            \App\Services\StoreLogService::staffOrderAction(
                $order,
                'Order #' . \App\Services\StoreLogService::orderNumber($order) . ' refunded | Amount: '
                    . ($order->currency_symbol ?: '$') . app(\App\Services\CurrencyPrecision::class)->number($order->total_amount, $order->store_id, $order->currency_code)
                    . ' | Status changed from "' . $previousStatus . '" to "Refunded"',
                'order_refund',
                ['status' => $previousStatus],
                ['status' => 'Refunded', 'total_amount' => $order->total_amount]
            );

            return response()->json([
                'status'  => true,
                'message' => 'Order refunded successfully.',
                'data'    => new OrderResource($order->load('items.product.images', 'billingInformation')),
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Refund failed.',
                'error'   => $e->getMessage()
            ], 500);
        }
    }

    /**
     * ECOMAPI-20: Stripe idempotency key scoped to the store and the actor,
     * so two shoppers (or staff users) sending the same client key never
     * share a PaymentIntent. Without a client key the key is derived from the
     * request itself (single-use PaymentMethod, amount, currency), so a
     * network retry of the same checkout is still recognised.
     */
    private function scopedIdempotencyKey(string $prefix, int $storeId, string $owner, Request $request, array $fallbackParts): string
    {
        $clientKey = (string) ($request->header('Idempotency-Key') ?: $request->input('checkout_id', ''));

        return $prefix . 's' . $storeId . '_' . hash('sha256', json_encode([
            'owner' => $owner,
            'client' => $clientKey !== '' ? $clientKey : null,
            'request' => $clientKey !== '' ? null : $fallbackParts,
        ]));
    }

    /**
     * Refunds a captured Stripe payment, or (ECOMAPI-19) cancels the
     * authorization of a payment that was never captured: Stripe cannot
     * refund an uncaptured PaymentIntent, and cancelling releases the hold.
     * $accountOptions carries the connected account, if any.
     */
    private function refundOrVoidStripePayment(Payment $payment, Order $order, array $accountOptions): void
    {
        if ($payment->payment_status === 'authorized') {
            $intent = \Stripe\PaymentIntent::retrieve($payment->stripe_session_id, $accountOptions ?: null);

            if ($intent->status === 'requires_capture') {
                $intent->cancel([], $accountOptions + ['idempotency_key' => 'order_void_' . $order->id]);
                $payment->update(['payment_status' => 'cancelled']);

                return;
            }
        }

        \Stripe\Refund::create(
            ['payment_intent' => $payment->stripe_session_id],
            $accountOptions + ['idempotency_key' => 'order_refund_' . $order->id]
        );
        $payment->update(['payment_status' => 'refunded']);
    }

    private function saveBillingInformation(array $data, $user = null, $customer = null)
    {
        return BillingInformation::create([
            'store_id'        => current_store_id(),
            'customer_id'     => $customer?->id,
            'user_id'         => $user?->id,
            'first_name'      => $data['first_name'],
            'last_name'       => $data['last_name'],
            'company_name'    => $data['company_name'] ?? null,
            'email'           => $data['email'] ?? null,
            'phone'           => $data['phone'] ?? null,
            'address_line_1'  => $data['address_line_1'],
            'address_line_2'  => $data['address_line_2'] ?? null,
            'city'            => $data['city'] ?? null,
            'state'           => $data['state'] ?? null,
            'zip'             => $data['zip'] ?? null,
            'country'         => $data['country'] ?? null,
            'payment_method'  => $data['payment_method'],
            'shipping_method' => $data['shipping_method'],
        ]);
    }

    public function getCustomerByOrder(Request $request, $orderId)
    {
        try {
            $storeId = current_store_id();
            if (!$storeId) {
                return response()->json([
                    'status' => false,
                    'message' => 'Store not selected.'
                ], 400);
            }

            // Order number, or a draft's internal id (?isDraft=1|0 selects).
            try {
                $order = $this->findSharedOrder($request, Order::where('store_id', $storeId), $orderId);
            } catch (ModelNotFoundException $e) {
                $order = null;
            }
            if ($order instanceof \Illuminate\Http\JsonResponse) {
                return $order;
            }

            if (!$order) {
                return response()->json([
                    'status' => false,
                    'message' => 'Order not found.'
                ], 404);
            }

            $customer = Customer::where('id', $order->customer_id)
                ->where('store_id', $storeId)
                ->first();

            if (!$customer) {
                return response()->json([
                    'status' => false,
                    'message' => 'Customer not found.'
                ], 404);
            }

            return response()->json([
                'status' => true,
                'message' => 'Customer retrieved successfully.',
                'data' => new CustomerResource($customer),
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    private function getCurrentDraftOrder(
        Request $request,
        int $storeId,
        $user
    ): ?Order {
        if (!$user) {
            return null;
        }

        $sessionId = $user
            ? null
            : $request->header('X-Session-ID');

        $quoteToken = $this->cartContext->getCurrentQuoteToken(
            $storeId,
            $user,
            $sessionId
        );

        if (!$quoteToken) {
            return null;
        }

        try {
            $payload = $this->draftQuote->decode($quoteToken);
        } catch (\Throwable $e) {
            return null;
        }

        if (
            (int) ($payload['store_id'] ?? 0) !== $storeId ||
            (int) ($payload['user_id'] ?? 0) !== (int) $user->id
        ) {
            return null;
        }

        return Order::query()
            ->where('id', $payload['order_id'] ?? 0)
            ->where('store_id', $storeId)
            ->where('user_id', $user->id)
            ->where('is_draft', 1)
            ->first();
    }

    public function getCurrentCartDiscounts(Request $request)
    {
        $storeId = (int) $request->store_id;
        $user = auth('sanctum')->user();

        if (!$user) {
            return response()->json([
                'status' => false,
                'message' => 'Authentication required.',
            ], 401);
        }

        $draftOrder = $this->getCurrentDraftOrder(
            $request,
            $storeId,
            $user
        );

        if ($draftOrder) {
            return response()->json([
                'status' => true,
                'data' => [
                    'couponCode'     => $draftOrder->coupon_code,
                    'discountAmount' => (float) ($draftOrder->discountAmount ?? 0),
                    'manualDiscount' => (float) ($draftOrder->manualDiscount ?? 0),
                ],
            ]);
        }

        return response()->json([
            'status' => true,
            'data' => [
                'couponCode'     => null,
                'discountAmount' => 0,
                'manualDiscount' => 0,
            ],
        ]);
    }
}
