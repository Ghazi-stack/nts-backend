<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use App\Http\Resources\BillingInformationResource;
use App\Http\Resources\CustomerResource;
use App\Http\Resources\ShippingDestinationResource;
use App\Http\Resources\ProductImageResource;
use App\Http\Resources\BrandResource;

class OrderResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        // Money values at the order currency's configured precision (values
        // keep their type: decimal strings stay strings, numbers numbers).
        $decimals = \App\Support\OrderMoney::decimalsFor($this->resource);

        // Shipped / remaining quantities, where the endpoint loaded the
        // order's shipments and items (order list and detail).
        $fulfillment = !$this->is_draft && $this->resource->relationLoaded('shipments') && $this->resource->relationLoaded('items')
            ? app(\App\Services\OrderFulfillment::class)->progress($this->resource)
            : null;
        $refundedUnits = $this->resource->relationLoaded('items')
            ? \App\Support\OrderBackorder::refundedUnits($this->resource)
            : [];

        return [
            // Public order identifier: the order number for placed orders,
            // the internal id for drafts (they have no number yet).
            'id'             => $this->public_id,
            'orderNumber'    => $this->order_number,
            'status'         => $this->status,
            // New: archived orders are only listed with status=Archived.
            'isArchived'     => !$this->is_draft && $this->deleted_at !== null,
            ...($fulfillment === null ? [] : $this->fulfillmentFields($fulfillment)),
            'shippingCost'       => \App\Support\OrderMoney::like($this->shipping_cost, $decimals),
            // New: shippingCost split into the shipping charge and the
            // handling fee saved with the order's shipping rate
            // (shippingCharge + handlingFee = shippingCost), and whether the
            // zone shows the fee separately. Orders without a saved fee: fee 0.
            ...\App\Support\OrderShippingCharges::for($this->resource),
            // New: shipping after a shipping_discount / free_shipping coupon
            // (placed orders; the stored shipping otherwise).
            'shippingCostAfterDiscount' => \App\Support\OrderMoney::like(\App\Support\OrderCouponShipping::afterDiscountFor($this->resource), $decimals),
            // New: the applied coupon's discount type (e.g. shipping_discount), null without a coupon.
            'couponType'         => \App\Support\OrderCouponShipping::couponTypeFor($this->resource),
            // New: zone of the saved shipping rate, null when unknown.
            'shippingZoneName'   => \App\Support\OrderShippingZone::nameFor($this->resource),
            // New: message shown when the order has units on backorder, else null.
            'backorderShippingExpectationMessage' => $this->backorder_shipping_expectation_message,
            'comments'           => $this->comments,
            'staffNotes'         => $this->staff_notes,
            'isDraft'            => (bool) $this->is_draft,
            'isDraftUrl'         => $this->isdrafturl,
            'deviceType'         => $this->device_type,
            'userType'           => $this->user_type,
            'emailInvoice'       => $this->email_invoice,
            'totalAmount'        => \App\Support\OrderMoney::like($this->total_amount, $decimals),
            'currencyCode'       => $this->currency_code,
            'currencySymbol'     => $this->currency_symbol,
            'exchangeRate'       => $this->exchange_rate,
            // Currency the shopper saw prices in (differs from currencyCode
            // when a display-only currency was charged in the default currency).
            'displayCurrencyCode'   => $this->display_currency_code ?? $this->currency_code,
            'displayCurrencySymbol' => $this->display_currency_symbol ?? $this->currency_symbol,
            'displayExchangeRate'   => $this->display_exchange_rate ?? $this->exchange_rate,
            'discountAmount'     => \App\Support\OrderMoney::like($this->discountAmount, $decimals),
            'couponCode'         => $this->coupon_code,
            'manualDiscount' => $this->manual_discount !== null
                ? round((float) $this->manual_discount, $decimals)
                : 0,
            // New: automatic promotions, and gift certificates used / bought.
            ...\App\Support\OrderAdjustments::for($this->resource, $decimals),
            'newsletter'         => $this->newsletter,
            'ipAddress'          => $this->ip_address,
            'orderPlaceCountry'  => $this->order_place_country,
            'isSaveAddressForShipping' => (bool) $this->is_save_address_for_shipping,
            'isSaveAddressForBilling' => (bool) $this->is_save_address_for_billing,
            'billingSame'        => (bool) $this->billing_same,
            'isMessage'    => $this->messages_exists ? 1 : 0,
            'messageCount' => $this->messages_count ?? 0,
            'shipmentId'     => $this->shipment?->id ?? null,
            'trackingNumber' => $this->shipment?->tracking_number ?? $this->tracking_number,
            'carrierCode'    => $this->shipment?->tracking_carrie ?? $this->tracking_carrier_code,
            'carrierName'    => $this->shipment?->tracking_carrie ?? $this->tracking_carrier_name,
            'shippedAt'      => $this->shipment?->date_shipped
                ? (optional($this->shipment->date_shipped)->toDateTimeString()
                    ?? $this->shipment->date_shipped)
                : $this->shipped_at?->toDateTimeString(),

            // New: refundedAmount, availableFunds and refunds (as GET
            // order-refunds/{orderNumber}), where the endpoint loaded them.
            ...(!$this->is_draft && $this->resource->relationLoaded('refunds')
                ? app(\App\Services\Refunds\OrderRefundService::class)->summaryFromLoaded($this->resource, $decimals)
                : []),

            // New: fraud check of the order's payment ("not_checked" without one).
            ...($this->resource->relationLoaded('payment') ? \App\Support\FraudStatus::for($this->payment) : []),

            'payment' => $this->whenLoaded('payment', function () {
                return [
                    'id'                 => $this->payment->id,
                    'payment_intent_id'  => $this->payment->stripe_session_id,
                    'payment_status'     => $this->payment->payment_status,
                    // New: the status as shown to people (Authorized, Captured, Void, ...).
                    'paymentStatusLabel' => \App\Support\OrderPaymentState::label($this->payment->payment_status),
                    'amount'             => $this->payment->amount,
                    'discountAmount'     => $this->payment->discountAmount,
                    'risk_score'         => $this->payment->risk_score,
                    'risk_level'         => $this->payment->risk_level,
                    // New: fraudStatus, fraudStatusLabel, isHighRisk.
                    ...\App\Support\FraudStatus::for($this->payment),
                    // New: method code of a non-gateway payment
                    // (manual_payment) and its staff description; null for
                    // Stripe payments.
                    'paymentMethod'      => $this->payment->payment_method,
                    'description'        => $this->payment->description,
                ];
            }),

            'billingInformation' => $this->billingInformation
                ? new BillingInformationResource($this->billingInformation)
                : null,

            'billingAddress' => $this->resolveBillingAddress(),


            'notes' => $this->whenLoaded('notes', function () {
                return $this->notes->pluck('note');
            }),

            // ====================== OPTIMIZED PRODUCTS (NO ProductResource) ======================
            'products' => $this->whenLoaded('items', function () use ($request, $fulfillment, $refundedUnits) {
                return $this->items
                    ->filter(fn($item) => $item->product)
                    ->map(function ($item) use ($request, $fulfillment, $refundedUnits) {
                        $product = $item->product;

                        $price = $product->price ?? 0;
                        $msrp  = $product->msrp ?? 0;
                        // Catalog prices: the store default currency's precision.
                        $retailPrice = ($msrp > $price) ? round($msrp - $price, self::defaultDecimals($request, $product->store_id)) : 0;

                        $dimensions = [];
                        if (is_array($product->dimensions)) {
                            $dimensions = $product->dimensions;
                        } elseif ($product->dimensions) {
                            $decoded = json_decode($product->dimensions, true);
                            if (is_array($decoded)) {
                                $dimensions = $decoded;
                            }
                        }

                        return [
                            'id' => $product->id,
                            'name' => $product->name,
                            'slug' => $product->page_slug,
                            'sku' => $product->sku,
                            'price' => $price,
                            'retailPrice' => $retailPrice,
                            'msrp' => $msrp,
                            'bestSelling' => $product->sold_count,
                            'condition' => $product->condition,
                            'faq' => $product->faq,
                            'costPrice' => $product->cost_price,
                            'salePrice' => $product->sale_price,
                            'fixedShippingCost' => $product->fixed_shipping_cost,
                            'productType' => $product->product_type,
                            'optionSet' => $product->option_set,
                            'optionSetAlign' => $product->option_set_align,
                            'allowPurchase' => $product->allow_purchase,
                            'stopProcessingRules' => $product->stop_processing_rules,
                            'taxClass' => $product->tax_class,
                            'taxProviderCode' => $product->tax_provider_code,
                            'brandId' => (int) $product->brand_id,
                            'categoryIds' => $product->relationLoaded('categories')
                                ? $product->categories->pluck('id')->map(fn($id) => (int)$id)
                                : [],
                            'brand' => $product->relationLoaded('brand') && $product->brand
                                ? new BrandResource($product->brand)
                                : null,

                            // 'dimensions' => [
                            //     'weight' => $dimensions['weight'] ?? 0,
                            //     'width'  => $dimensions['width'] ?? 0,
                            //     'height' => $dimensions['height'] ?? 0,
                            //     'depth'  => $dimensions['depth'] ?? 0,
                            // ],

                            'quantity' => $item->quantity,          // order item quantity
                            // New: units of this product shipped and left to ship.
                            ...($fulfillment === null ? [] : [
                                'quantityShipped'   => $fulfillment['shipped'][(int) $item->product_id] ?? 0,
                                'quantityRemaining' => $fulfillment['remaining'][(int) $item->product_id] ?? 0,
                            ]),
                            // New: as when the order was placed or last edited.
                            ...\App\Support\OrderBackorder::line($item, $refundedUnits),
                            // New: chosen options and pre-order details, as ordered.
                            ...\App\Support\OrderItemChoices::line($item),
                            'price' => $item->price,                // order item price (override)

                            'trackInventory' => $product->track_inventory,
                            'currentStock' => $product->current_stock,
                            'callPricing' => $product->call_pricing,
                            'lowStock' => $product->low_stock,
                            'isFeatured' => $product->is_featured,
                            'isVisible' => $product->visible_on_storefront,
                            'showCondition' => $product->show_condition,
                            'freeShipping' => $product->free_shipping,
                            'sortOrder' => $product->sort_order,
                            'searchKeywords' => $product->search_keywords,

                            // 'objectType' => $product->object_type,
                            // 'useProductName' => (bool) $product->use_product_name,
                            // 'graphDescription' => (bool) $product->graph_description,
                            // 'useThumbnail' => (bool) $product->use_thumbnail,
                            // 'dontUse' => (bool) $product->dont_use,
                            // 'manageCustoms' => (bool) $product->manage_customs,
                            // 'commodityDescription' => $product->commodity_description,
                            // 'countryOfOrigin' => $product->country_of_origin,
                            // 'hsCodes' => $product->hs_codes ?? [],

                            // 'customFields' => collect($product->custom_fields ?? [])->mapWithKeys(function ($value, $key) {
                            //     return [trim($key, "\"") => is_string($value) ? trim($value, "\"") : $value];
                            // }),

                            'storeId' => $product->store_id,
                            'createdAt' => $product->created_at,
                            'updatedAt' => $product->updated_at,

                            'image' => $product->relationLoaded('images')
                                ? ProductImageResource::collection($product->images)
                                : [],

                            'description' => optional($product->content)->description,
                            'warranty' => optional($product->content)->warranty,
                            'availabilityText' => optional($product->content)->availability_text,
                            'templateLayout' => optional($product->content)->template_layout,
                            'pageTitle' => optional($product->seo)->page_title,
                            'productUrl' => optional($product->seo)->product_url,
                            'metaDescription' => optional($product->seo)->meta_description,
                            'mpn' => optional($product->identifiers)->mpn,
                            'upc' => optional($product->identifiers)->upc,
                            'gtin' => optional($product->identifiers)->gtin,
                            'bpn' => optional($product->identifiers)->bpn,

                            // categoryHierarchy intentionally removed for performance
                            // 'categoryHierarchy' => null,

                            // 'purchasabilityStatus' => $product->purchasability_status,
                            // 'minPurchaseQuantity' => $product->min_purchase_quantity,
                            // 'maxPurchaseQuantity' => $product->max_purchase_quantity,
                            // 'relatedProductsEnabled' => $product->related_products_enabled,
                            // 'taxCode' => $product->tax_code,
                            // 'discountType' => $product->discount_type,
                            // 'bulkPricingTiers' => $product->bulk_pricing_tiers ?? [],
                            // schema intentionally removed (very heavy)
                        ];
                    })->values();
            }),

            'customer' => $this->whenLoaded('customer', function () {
                return $this->customer ? new CustomerResource($this->customer) : null;
            }),

            'shippingDestinations' => ShippingDestinationResource::collection($this->whenLoaded('shippingDestinations')),

            'createdAt' => $this->created_at?->toDateTimeString(),
            'updatedAt' => $this->updated_at?->toDateTimeString(),
            // ISO-8601 (with offset), the same keys on every order endpoint.
            'createdAtIso' => \App\Support\StorefrontOrderAccess::iso($this->created_at),
            'updatedAtIso' => \App\Support\StorefrontOrderAccess::iso($this->updated_at),
            'shippedAtIso' => \App\Support\StorefrontOrderAccess::iso(
                $this->shipment?->date_shipped ?: $this->shipped_at
            ),
            // Store timezone and date formats (localization settings).
            'createdAtFormatted' => $this->storeLocalization()->formatDateTime($this->created_at, $this->storeIdForDates()),
            'updatedAtFormatted' => $this->storeLocalization()->formatDateTime($this->updated_at, $this->storeIdForDates()),
            // The shipment's ship date is a calendar date (never shifted);
            // otherwise the order's shipped timestamp.
            'shippedAtFormatted' => $this->shipment?->date_shipped
                ? $this->storeLocalization()->formatCalendarDate($this->shipment->date_shipped, $this->storeIdForDates())
                : $this->storeLocalization()->formatDateTime($this->shipped_at, $this->storeIdForDates()),
        ];
    }

    /** The order's shipments with their tracking, oldest first. */
    public static function shipmentRows($order): array
    {
        return $order->shipments->sortBy('id')->map(fn ($shipment) => [
            'id'                   => $shipment->id,
            'dateShipped'          => $shipment->date_shipped,
            'dateShippedFormatted' => \App\Support\StoreFormat::calendarDate($shipment->date_shipped, $shipment->store_id),
            'trackingNumber'       => $shipment->tracking_number,
            'trackingCarrier'      => $shipment->tracking_carrie,
            'trackingUrl'          => \App\Support\CarrierTracking::url($shipment->tracking_carrie, $shipment->shipping_method, $shipment->tracking_number),
            'shippingMethodName'   => \App\Support\ShippingMethodLabel::for($shipment->shipping_method, $order),
        ])->values()->all();
    }

    /**
     * Shipments of the order and the actions it allows now (BigCommerce order
     * "Actions" menu). Permissions are still checked by each endpoint.
     */
    private function fulfillmentFields(array $progress): array
    {
        $openAuthorization = \App\Support\OrderPaymentState::isOpenAuthorization($this->resource);
        $archived = $this->deleted_at !== null;

        return [
            'totalQuantity'     => $progress['totalOrdered'],
            'quantityShipped'   => $progress['totalShipped'],
            'quantityRemaining' => $progress['totalRemaining'],
            'isFullyShipped'    => $progress['totalOrdered'] > 0 && $progress['totalRemaining'] === 0,
            'shipments'         => self::shipmentRows($this->resource),
            'availableActions'  => [
                'shipItems'       => app(\App\Services\OrderFulfillment::class)->canShip($this->resource, $progress),
                'viewShipments'   => $progress['hasShipment'],
                'captureFunds'    => $openAuthorization && !$archived,
                'voidTransaction' => $openAuthorization && !$archived,
                'archive'         => !$archived,
                'unarchive'       => $archived,
            ],
        ];
    }

    /**
     * The store default currency's decimals, looked up once per request and
     * store (an order list renders many products of the same store).
     */
    private static function defaultDecimals(Request $request, $storeId): int
    {
        $memo = $request->attributes->get('orderResource.defaultDecimals', []);
        $key = (string) $storeId;
        if (!array_key_exists($key, $memo)) {
            $memo[$key] = app(\App\Services\CurrencyPrecision::class)->defaultDecimals($storeId);
            $request->attributes->set('orderResource.defaultDecimals', $memo);
        }

        return $memo[$key];
    }

    private function storeLocalization(): \App\Services\StoreLocalization
    {
        return app(\App\Services\StoreLocalization::class);
    }

    private function storeIdForDates(): ?int
    {
        $storeId = $this->store_id ?? current_store_id();

        return is_numeric($storeId) && (int) $storeId > 0 ? (int) $storeId : null;
    }

    /** The order's billing address (what "billingAddress" returns). */
    public static function billingAddressOf(\App\Models\Order $order): ?array
    {
        return (new self($order))->resolveBillingAddress();
    }

    protected function resolveBillingAddress(): ?array
    {
        $saved = $this->billing_address;
        if (is_string($saved)) {
            $saved = json_decode($saved, true);
        }
        $saved = collect(is_array($saved) ? $saved : [])->filter(fn($v) => $v !== null && $v !== '');
        // Saved without a street (billing same as shipping): the rest comes
        // from the order's address below.
        if ($saved->isNotEmpty() && ($saved->has('addressLine1') || $saved->has('address_line_1') || !$this->billingInformation)) {
            return $this->mapBillingAddress($saved->all());
        }
        $info = $this->billingInformation;
        if (!$info) {
            return null;
        }
        return $this->mapBillingAddress($saved->all() + [
            'firstName'    => $info->first_name,
            'lastName'     => $info->last_name,
            'companyName'  => $info->company_name,
            'email'        => $info->email,
            'phone'        => $info->phone,
            'addressLine1' => $info->address_line_1,
            'addressLine2' => $info->address_line_2,
            'city'         => $info->city,
            'state'        => $info->state,
            'zip'          => $info->zip,
            'country'      => $info->country,
        ]);
    }

    protected function mapBillingAddress($address): array
    {
        $first = data_get($address, 'first_name', data_get($address, 'firstName'));
        $last  = data_get($address, 'last_name', data_get($address, 'lastName'));
        $name  = data_get($address, 'name') ?: trim(($first ?? '') . ' ' . ($last ?? ''));

        return [
            'name'         => $name ?: null,
            'firstName'    => $first,
            'lastName'     => $last,
            'companyName'  => data_get($address, 'company_name', data_get($address, 'companyName')),
            'email'        => data_get($address, 'email'),
            'phone'        => data_get($address, 'phone'),
            'addressLine1' => data_get($address, 'address_line_1', data_get($address, 'addressLine1')),
            'addressLine2' => data_get($address, 'address_line_2', data_get($address, 'addressLine2')),
            'city'         => data_get($address, 'city'),
            'state'        => data_get($address, 'state'),
            'zip'          => data_get($address, 'zip'),
            'country'      => data_get($address, 'country'),
        ];
    }
}
