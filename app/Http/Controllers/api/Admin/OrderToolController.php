<?php

namespace App\Http\Controllers\api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\OrderResource;
use App\Models\BillingInformation;
use App\Models\CouponCode;
use App\Models\Currency;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Models\Shipment;
use App\Services\PaymentMethodLabels;
use App\Services\PaymentSettingsService;
use App\Services\StockPolicy;
use App\Services\StripePaymentSettingsResolver;
use App\Support\ApiCase;
use App\Support\CarrierTracking;
use App\Support\ShippingMethodLabel;
use App\Support\StoreFormat;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/** Data behind the dashboard's order pages: clone, custom products, search options, tracking numbers, payment options. */
class OrderToolController extends Controller
{
    /**
     * GET /api/dashboard/orders/{orderNumber}/clone
     * What "Add order" opens with when an order is cloned. Nothing is saved:
     * the new order is placed through the usual Add order endpoints.
     */
    public function cloneData(string $orderNumber, StockPolicy $stock): JsonResponse
    {
        $storeId = (int) current_store_id();
        $order = Order::withTrashed()->with(['items.product.images', 'billingInformation', 'customer'])
            ->where('store_id', $storeId)->whereOrderNumber($orderNumber)->first();
        if (!$order) {
            return response()->json(['status' => false, 'message' => 'Order not found.'], 404);
        }

        $currency = Currency::query()->where('store_id', $storeId)->where('code', $order->currency_code)->where('enabled', true)->first();
        $items = $order->items->filter(fn ($item) => $item->product)->values();
        $shipping = $order->billingInformation;
        $customer = $order->customer;

        return response()->json(['status' => true, 'data' => [
            'sourceOrderNumber' => $order->order_number,
            'customerId'        => $customer?->id,
            'customer'          => $customer ? [
                'firstName' => $customer->first_name, 'lastName' => $customer->last_name, 'email' => $customer->email,
                'phone' => $customer->phone, 'companyName' => $customer->company_name, 'customerGroup' => $customer->customer_group,
            ] : null,
            // Null when the order's currency is no longer enabled.
            'selectedCurrency'  => $currency ? ['id' => $currency->id, 'code' => $currency->code, 'symbol' => $currency->symbol] : null,
            'billingAddress'    => OrderResource::billingAddressOf($order),
            // The shipping address (Add order sends it as billingInformation).
            'billingInformation' => $shipping ? [
                'firstName' => $shipping->first_name, 'lastName' => $shipping->last_name, 'email' => $shipping->email,
                'phone' => $shipping->phone, 'companyName' => $shipping->company_name, 'addressLine1' => $shipping->address_line_1,
                'addressLine2' => $shipping->address_line_2, 'city' => $shipping->city, 'state' => $shipping->state,
                'zip' => $shipping->zip, 'country' => $shipping->country,
            ] : null,
            'billingSame'       => (bool) $order->billing_same,
            'shippingMethod'    => ['name' => ShippingMethodLabel::for($shipping?->shipping_method, $order), 'cost' => (float) $order->shipping_cost],
            'comments'          => $order->comments,
            'staffNotes'        => $order->staff_notes,
            'products'          => $items->map(fn ($item) => [
                'productId'       => (int) $item->product_id,
                'name'            => $item->product->name,
                'sku'             => $item->product->sku,
                'quantity'        => (int) $item->quantity,
                // Catalog price now, in the store default currency.
                'catalogPrice'    => \App\Services\ProductPricing::unitPrice($item->product, (int) $item->quantity),
                // Unit price of the cloned order, in its currency.
                'originalPrice'   => (float) $item->price,
                'isCustomProduct' => $item->product->isCustomItem(),
                'image'           => $item->product->images->first()?->path,
            ]),
            // Lines whose product was deleted since.
            'unavailableProducts' => $order->items->count() - $items->count(),
            'stockWarnings'     => $stock->warnings(
                $storeId,
                $items->map(fn ($item) => ['productId' => (int) $item->product_id, 'quantity' => (int) $item->quantity])->all(),
                $items->pluck('product')->keyBy('id')
            ),
        ]]);
    }

    /**
     * POST /api/dashboard/orders/custom-products {"name", "sku", "price", "weight"}
     * A one-off item for a dashboard order. It is kept as a hidden product, so
     * the returned productId works everywhere a catalog product does
     * (calculate, place, edit, ship, refund); it is left out of the
     * storefront, product lists, exports and imports.
     */
    public function storeCustomProduct(Request $request): JsonResponse
    {
        $storeId = (int) current_store_id();
        $validated = validator(ApiCase::camelInput($request->all()), [
            'name'   => 'required|string|max:255',
            'sku'    => 'nullable|string|max:255',
            // Store default currency, as catalog prices.
            'price'  => 'required|numeric|min:0|max:999999999',
            'weight' => 'nullable|numeric|min:0|max:999999',
        ])->validate();

        $product = Product::create([
            'store_id'              => $storeId,
            'name'                  => $validated['name'],
            'slug'                  => 'custom-' . Str::uuid(),
            'sku'                   => $validated['sku'] ?? null,
            'price'                 => $validated['price'],
            'item_type'             => Product::ITEM_TYPE_CUSTOM,
            'product_type'          => 'physical',
            'dimensions'            => ['weight' => (float) ($validated['weight'] ?? 0), 'width' => 0, 'height' => 0, 'depth' => 0],
            'track_inventory'       => false,
            'visible_on_storefront' => false,
            'purchasability_status' => 'available',
            'allow_purchase'        => true,
            'is_featured'           => false,
        ]);

        return response()->json(['status' => true, 'message' => 'Custom product added.', 'data' => [
            'productId' => $product->id, 'name' => $product->name, 'sku' => $product->sku,
            'price' => (float) $product->price, 'weight' => (float) ($validated['weight'] ?? 0), 'isCustomProduct' => true,
        ]], 201);
    }

    /** GET /api/dashboard/orders/search-options: the values the advanced search offers. */
    public function searchOptions(): JsonResponse
    {
        $storeId = (int) current_store_id();
        $used = fn (string $column) => Order::withTrashed()->where('store_id', $storeId)->where('is_draft', 0)
            ->whereNotNull($column)->where($column, '!=', '')->distinct()->orderBy($column)->pluck($column);
        $methods = BillingInformation::query()->where('store_id', $storeId)
            ->whereNotNull('shipping_method')->where('shipping_method', '!=', '')
            ->distinct()->orderBy('shipping_method')->pluck('shipping_method');
        // Payment methods the store's orders have, by name (list-orders
        // matches a name and its code). Manual payment is always offered:
        // it is not in the payment settings.
        $labels = app(PaymentMethodLabels::class);
        $paymentMethods = BillingInformation::query()->where('store_id', $storeId)
            ->whereNotNull('payment_method')->whereNotIn('payment_method', ['', 'N/A', 'draft', 'manual_payment'])
            ->distinct()->pluck('payment_method')
            ->map(fn ($method) => trim((string) $labels->forDisplay($storeId, $method)))
            ->filter()->push('Manual payment')
            ->unique(fn ($method) => strtolower($method))->sort(SORT_NATURAL | SORT_FLAG_CASE)->values();

        return response()->json(['status' => true, 'data' => [
            'statuses'          => array_merge(OrderTrackingImportController::VALID_STATUSES, ['Incomplete', 'High Risk', 'Pre-orders', 'On Backorder', 'Archived']),
            'channels'          => $used('channel')->reject(fn ($channel) => in_array($channel, ['preorder', 'storefront'], true))
                ->map(fn ($channel) => ['value' => $channel, 'label' => Str::headline($channel)])
                ->prepend(['value' => 'storefront', 'label' => 'Storefront'])->values(),
            'shippingProviders' => $used('tracking_carrier_name'),
            'shippingMethods'   => $methods->map(fn ($method) => ['value' => $method, 'label' => ShippingMethodLabel::for($method)])->values(),
            'paymentMethods'    => $paymentMethods->map(fn ($method) => ['value' => $method, 'label' => $method]),
            'coupons'           => CouponCode::query()->where('store_id', $storeId)->orderBy('couponCode')->pluck('couponCode'),
            'dateTypes'         => [['value' => 'order-date', 'label' => 'Order date'], ['value' => 'shipped-date', 'label' => 'Ship date'], ['value' => 'both', 'label' => 'Order or ship date']],
            'deletedOrders'     => [['value' => 'ignore', 'label' => 'Do not show'], ['value' => 'only', 'label' => 'Show only deleted'], ['value' => 'with', 'label' => 'Show all']],
        ]]);
    }

    /** GET /api/dashboard/orders/customer-groups: for the Add order "Customer group" select. */
    public function customerGroups(): JsonResponse
    {
        $storeId = current_store_id();
        $groups = Customer::query()->where('store_id', $storeId)
            ->whereNotNull('customer_group')->where('customer_group', '!=', '')
            ->distinct()->orderBy('customer_group')->pluck('customer_group');
        // Groups of Customers > Customer Groups too, also those without customers yet.
        if (\App\Services\Customers\CustomerGroups::installed()) {
            $known = $groups->map(fn ($group) => mb_strtolower(trim($group)))->all();
            $extra = \App\Models\CustomerGroup::query()->where('store_id', $storeId)->orderBy('name')->pluck('name')
                ->reject(fn ($name) => in_array(mb_strtolower(trim($name)), $known, true));
            $groups = $groups->concat($extra)->sortBy(fn ($group) => mb_strtolower($group))->values();
        }

        return response()->json(['status' => true, 'data' => $groups->map(fn ($group) => ['value' => $group, 'label' => Str::headline($group)])->values()]);
    }

    /**
     * GET /api/dashboard/orders/payment-options?currencyCode=INR
     * The payment methods Add order can offer in a currency, and why the
     * others cannot be used (same rules as placing the order).
     */
    public function paymentOptions(Request $request, PaymentSettingsService $settings): JsonResponse
    {
        $storeId = (int) current_store_id();
        $selected = Currency::query()->where('store_id', $storeId)->where('enabled', true)
            ->when(
                $request->filled('currencyCode'),
                fn ($query) => $query->where('code', strtoupper((string) $request->query('currencyCode'))),
                fn ($query) => $query->where('is_default', true)
            )->first();
        if (!$selected) {
            return response()->json(['status' => false, 'message' => 'Currency not found'], 404);
        }
        // A display-only currency is charged in the store default currency.
        $charge = $selected->is_transactional || $selected->is_default
            ? $selected
            : (Currency::query()->where('store_id', $storeId)->where('is_default', true)->first() ?? $selected);
        $code = strtoupper((string) $charge->code);

        $option = fn (string $methodCode, string $name, ?string $reason) => [
            'methodCode' => $methodCode, 'displayName' => $name, 'isAvailable' => $reason === null, 'unavailableReason' => $reason,
        ];

        $stripe = app(StripePaymentSettingsResolver::class)->resolve($storeId, $code);
        $options = [$option('stripe', 'Credit Card (Via Stripe)', ($stripe['reason'] ?? null) === 'stripe_not_enabled_or_configured'
            ? "Stripe is not set up for {$code}. Set it up for this currency in the payment settings." : null)];

        $offered = $settings->getStorefrontMethods($storeId, $code)->pluck('method_code')->all();
        foreach ($settings->getMethods($storeId) as $method) {
            $catalog = $settings->getCatalogMethod($method->method_code) ?? [];
            if (($catalog['category'] ?? null) !== 'offline' || $settings->isExcludedMethod($method->method_code)) {
                continue;
            }
            $name = $method->display_name ?: ($catalog['displayName'] ?? $method->method_code);
            $usable = in_array($method->method_code, $offered, true)
                && ($charge->is_default || $settings->getEffectiveSettings($method, $code)['isCurrencySpecific']);
            $options[] = $option($method->method_code, $name, match (true) {
                $usable => null,
                !$method->is_enabled => "{$name} is switched off in the payment settings.",
                default => "{$name} is not set up for {$code}. Set it up for this currency in the payment settings.",
            });
        }
        $options[] = $option('manual_payment', 'Manual payment', null);
        $options[] = $option('draft', 'Create draft order', null);

        return response()->json(['status' => true, 'data' => [
            'currencyCode' => strtoupper((string) $selected->code), 'chargeCurrencyCode' => $code, 'paymentMethods' => $options,
        ]]);
    }

    /** GET /api/dashboard/orders/tracking-numbers?keyword=&carrier=&page=&perPage= */
    public function trackingNumbers(Request $request): JsonResponse
    {
        $page = $this->trackingQuery($request)->paginate(max(1, min((int) $request->query('perPage', 20), 100)));

        return response()->json([
            'status'     => true,
            'data'       => $page->getCollection()->map(fn ($shipment) => $this->trackingRow($shipment))->values(),
            'pagination' => [
                'total' => $page->total(), 'count' => $page->count(), 'perPage' => $page->perPage(),
                'currentPage' => $page->currentPage(), 'totalPages' => $page->lastPage(),
            ],
        ]);
    }

    /** GET /api/dashboard/orders-tracking/tracking/export: CSV with the columns the import reads. */
    public function exportTracking(Request $request)
    {
        $handle = fopen('php://temp', 'w+b');
        fputcsv($handle, ['orderId', 'orderNumber', 'trackingNumber', 'carrierCode', 'carrierName', 'shippedAt']);
        foreach ($this->trackingQuery($request)->limit(50000)->get() as $shipment) {
            $row = $this->trackingRow($shipment);
            fputcsv($handle, ['', $row['orderNumber'], $row['trackingNumber'], $row['carrier'], $row['carrier'], $row['dateShipped']]);
        }
        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);

        return response($csv, 200, [
            'Content-Type'        => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="tracking-numbers.csv"',
        ]);
    }

    private function trackingQuery(Request $request)
    {
        $keyword = trim((string) $request->query('keyword', ''));

        return Shipment::query()
            ->with(['order.customer', 'order.billingInformation'])
            ->where('store_id', current_store_id())
            ->whereNotNull('tracking_number')->where('tracking_number', '!=', '')
            ->whereHas('order', fn ($order) => $order->where('store_id', current_store_id()))
            ->when($request->filled('carrier'), fn ($query) => $query->where('tracking_carrie', $request->query('carrier')))
            ->when($keyword !== '', fn ($query) => $query->where(fn ($match) => $match
                ->where('tracking_number', 'like', "%{$keyword}%")
                ->orWhereHas('order', fn ($order) => $order->where('order_number', 'like', "%{$keyword}%"))
                ->orWhereHas('order.customer', fn ($customer) => $customer->where(fn ($name) => $name->where('email', 'like', "%{$keyword}%")
                    ->orWhere('first_name', 'like', "%{$keyword}%")->orWhere('last_name', 'like', "%{$keyword}%")))))
            ->orderByDesc('id');
    }

    private function trackingRow(Shipment $shipment): array
    {
        $order = $shipment->order;
        $person = $order->customer ?? $order->billingInformation;

        return [
            'shipmentId'           => $shipment->id,
            'orderNumber'          => $order->order_number,
            'orderStatus'          => $order->status,
            'customerName'         => trim(($person?->first_name ?? '') . ' ' . ($person?->last_name ?? '')),
            'trackingNumber'       => $shipment->tracking_number,
            'carrier'              => $shipment->tracking_carrie,
            'shippingMethodName'   => ShippingMethodLabel::for($shipment->shipping_method, $order),
            'trackingUrl'          => CarrierTracking::url($shipment->tracking_carrie, $shipment->shipping_method, $shipment->tracking_number),
            'dateShipped'          => $shipment->date_shipped,
            'dateShippedFormatted' => StoreFormat::calendarDate($shipment->date_shipped, $shipment->store_id),
        ];
    }
}
