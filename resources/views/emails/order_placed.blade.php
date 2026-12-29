<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.0 Transitional//EN" "http://www.w3.org/TR/xhtml1/DTD/xhtml1-transitional.dtd">
<html xmlns="http://www.w3.org/1999/xhtml" lang="en" xml:lang="en">

<head>
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8">
    <meta name="viewport" content="width=device-width">

    <style type="text/css">
        @media only screen {
            html {
                background: #fff;
                min-height: 100%;
            }
        }

        body,
        table,
        tr,
        td,
        th,
        div,
        h1,
        p,
        img {
            Margin: 0;
            margin: 0;
            padding: 0;
        }

        body {
            -moz-box-sizing: border-box;
            -webkit-box-sizing: border-box;
            box-sizing: border-box;
            min-width: 100%;
            -ms-text-size-adjust: 100%;
            -webkit-text-size-adjust: 100%;
            width: 100%;
        }

        table {
            border-collapse: collapse;
            border-spacing: 0;
            width: 100%;
        }

        td,
        th {
            border-collapse: collapse;
        }

        h1,
        p,
        a,
        span,
        img {
            color: #333;
            font-family: Montserrat, -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif;
            font-size: 14px;
            font-weight: 400;
            line-height: 1.57143;
            word-wrap: break-word;
        }

        h1 {
            font-size: 28px;
            font-weight: 500;
            line-height: 1.21429;
        }

        h1:not(:last-child),
        p:not(:last-child) {
            Margin: 0 0 32px;
            margin: 0 0 32px;
        }

        a {
            color: #2199e8;
            display: inline-block;
            text-decoration: none;
        }

        strong {
            font-weight: 600;
        }

        img {
            border: none;
            display: block;
            outline: 0;
            text-align: center;
            max-width: 100%;
            max-height: 100%;
        }

        hr {
            border: none;
            border-bottom: 1px solid #d0d0d0;
        }

        .preheader {
            display: none;
            font-size: 1px;
            line-height: 1px;
            max-height: 0;
            max-width: 0;
            opacity: 0;
            overflow: hidden;
            visibility: hidden;
        }

        .body {
            background: #fff;
            height: 100%;
        }

        .body>tr>td {
            text-align: center;
        }

        .container,
        .column {
            Margin: 0 auto;
            margin: 0 auto;
            width: 544px;
        }

        .column td,
        .column th {
            text-align: left;
            vertical-align: top;
        }

        .column--md-9 {
            width: 75%;
        }

        .column--md-3 {
            width: 25%;
        }

        .expander {
            padding: 0 !important;
            visibility: hidden;
            width: 0;
        }

        .spacer--16 td {
            font-size: 16px;
            height: 16px;
            line-height: 16px;
        }

        .spacer--24 td {
            font-size: 24px;
            height: 24px;
            line-height: 24px;
        }

        .spacer--32 td {
            font-size: 32px;
            height: 32px;
            line-height: 32px;
        }

        .spacer--40 td {
            font-size: 40px;
            height: 40px;
            line-height: 40px;
        }

        .delimiter th {
            vertical-align: middle;
        }

        .delimiter__image,
        .delimiter__image-block {
            width: 48px;
        }

        .logo td {
            padding: 24px 0;
        }

        .logo a {
            color: #333;
            display: block;
            text-align: center;
        }

        .logo img {
            color: #333;
            text-decoration: none;
            margin: 0 auto;
        }

        .logo span {
            color: #333;
            font-size: 36px;
            font-weight: 600;
        }

        h2 {
            Margin: 0 0 4px;
            margin: 0 0 4px;
            color: #333;
            font-family: Montserrat, -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif;
            font-size: 21px;
            font-weight: 500;
            line-height: 1.57143;
            word-wrap: break-word;
        }

        .products {
            border-top: 1px solid #e5e5e5;
        }

        .products__item {
            border-bottom: 1px solid #e5e5e5;
        }

        .products__item th {
            padding-bottom: 16px;
            padding-top: 16px;
        }

        .products__image-container {
            height: 80px;
            width: 80px;
        }

        .products__image {
            border: 1px solid #ddd;
            border-radius: 4px;
            height: 78px;
            width: 78px;
        }

        .products__item .products__content,
        .products__item .products__quantity,
        .products__item .products__total {
            vertical-align: middle;
        }

        .products__content:not(:first-child) {
            padding-left: 24px;
        }

        .products__content {
            padding-right: 24px;
        }

        .products__content p:not(:last-child) {
            Margin: 0 0 4px;
            margin: 0 0 4px;
        }

        .products__sku,
        .products__brand,
        .products__price {
            font-size: 12px;
            line-height: 1.666667;
        }

        .products__quantity {
            width: 65px;
        }

        .products__total {
            width: 100px;
        }

        .products__total p {
            text-align: right;
        }

        .total>tr>th {
            text-align: right;
        }

        .total__content {
            width: auto;
            margin: 0 0 0 auto;
        }

        .total__name,
        .total__value {
            padding-bottom: 4px;
        }

        .total__item .total__name p {
            text-align: right;
        }

        .total__value {
            padding-left: 15px;
        }

        .total__value p {
            text-align: right;
        }

        .addresses__content {
            border-top: 1px solid #e5e5e5;
            padding-top: 12px;
            text-transform: uppercase;
        }

        .addresses__name {
            text-transform: none;
        }

        .customer-message {
            border-top: 1px solid #e5e5e5;
            padding-top: 12px;
        }

        .check {
            border: 1px solid #999;
            border-radius: 4px;
            box-sizing: border-box;
            color: #777;
            display: inline-block;
            font-weight: 600;
            padding: 4px 15px;
            text-align: center;
            white-space: nowrap;
        }

        .store p {
            Margin: 0;
            margin: 0;
        }

        .store a {
            color: #777;
            font-size: 12px;
        }

        .store-button a {
            border: 1px solid #999;
            border-radius: 4px;
            box-sizing: border-box;
            color: #777;
            padding: 3px 15px;
            text-align: center;
            white-space: nowrap;
            width: 100%;
        }

        @media only screen and (max-width: 599px) {
            img {
                height: auto !important;
                width: auto !important;
            }

            .container {
                width: 100% !important;
            }

            .column {
                box-sizing: border-box;
                height: auto !important;
                padding-left: 15px !important;
                padding-right: 15px !important;
            }

            .column--xs-12 {
                display: inline-block !important;
                width: 100% !important;
            }

            .products__content {
                padding-bottom: 0 !important;
                padding-right: 0 !important;
                width: 100% !important;
            }

            .products__quantity,
            .products__total {
                padding-top: 4px !important;
                width: 50% !important;
            }

            .store th {
                padding-bottom: 16px !important;
            }

            .store p {
                text-align: center !important;
            }

            .store-button a {
                margin-left: auto !important;
                margin-right: auto !important;
            }
        }
    </style>
</head>

<body>
    <span class="preheader"></span>

    @php
    $orderData = is_array($order) ? (object) $order : $order;
    // Order currency: its symbol, separators and decimal places.
    $moneyFmt = \App\Services\TransactionalEmailContext::currencyFormat($orderData);
    $orderNumber = $orderData->order_number ?? $orderData->orderNumber ?? 'N/A';
    $totalAmount = $orderData->total_amount ?? $orderData->totalAmount ?? 0;
    $shippingCost = $orderData->shipping_cost ?? $orderData->shippingCost ?? 0;
    $discountAmt = $orderData->discountAmount ?? 0;
    // Shipping coupon (shipping_discount / free_shipping): shipping after it.
    $shippingCouponPart = \App\Support\OrderCouponShipping::shippingPartFor($order);
    // The handling fee saved with the order's rate (part of the shipping and
    // the total): its own line only when the zone shows it separately.
    $shippingSplit = \App\Support\OrderShippingCharges::for($order);
    $showHandlingFee = !empty($shippingSplit['showHandlingFeeSeparately']);
    // Automatic promotions are part of the Discount line.
    $manualDiscount = (float) ($orderData->manual_discount ?? $orderData->manualDiscount ?? 0) + (float) ($orderData->promotion_discount ?? 0);
    $orderStatus = $orderData->status ?? 'Pending';
    $orderComments = $orderData->comments ?? null;
    $items = $orderData->items ?? collect([]);
    $billing = $orderData->billingInformation ?? $orderData->billing_information ?? null;
    // Multi-address order: one block per consignment (shipping address).
    $consignments = \App\Http\Resources\OrderResource::consignmentsFor($order);
    @endphp

    <table class="body">
        <tr>
            <td>
                <table class="spacer spacer--16">
                    <tr>
                        <td>&nbsp;</td>
                    </tr>
                </table>

                <!-- Logo + Delimiter -->
                <table class="container">
                    <tr>
                        <td>
                            <table class="row">
                                <tr>
                                    <th class="column">
                                        <table class="logo">
                                            <tr>
                                                <th style="text-align: center;">
                                                    <a href="{{ $storePath }}" target="_blank">
                                                        @if($logoUrl)
                                                        <img src="{{ $logoUrl }}" alt="{{ $store?->name ?: platform_name() }} Logo" width="300" height="150" style="display: block; margin: 0 auto; max-width: 300px; max-height: 150px; width: auto; height: auto;">
                                                        @else
                                                        <span>{{ $store?->name ?: platform_name() }}</span>
                                                        @endif
                                                    </a>
                                                </th>
                                                <th class="expander"></th>
                                            </tr>
                                        </table>
                                    </th>
                                </tr>
                            </table>

                            <table class="row">
                                <tr>
                                    <th class="column">
                                        <table>
                                            <tr>
                                                <th>
                                                    <table class="delimiter">
                                                        <tr>
                                                            <th>
                                                                <hr>
                                                            </th>
                                                            <th class="delimiter__image-block">
                                                                <img src="https://cdn11.bigcommerce.com/s-4jpol1blth/img/emails/cart.png" alt="Cart" class="delimiter__image">
                                                            </th>
                                                            <th>
                                                                <hr>
                                                            </th>
                                                        </tr>
                                                    </table>
                                                </th>
                                                <th class="expander"></th>
                                            </tr>
                                        </table>
                                    </th>
                                </tr>
                            </table>
                        </td>
                    </tr>
                </table>

                <table class="spacer spacer--40">
                    <tr>
                        <td>&nbsp;</td>
                    </tr>
                </table>

                <!-- Main Content -->
                <table class="container">
                    <tr>
                        <td>
                            <!-- Title -->
                            <table class="row">
                                <tr>
                                    <th class="column">
                                        <table>
                                            <tr>
                                                <th>
                                                    <h1>Thanks for your order</h1>
                                                </th>
                                                <th class="expander"></th>
                                            </tr>
                                        </table>
                                    </th>
                                </tr>
                            </table>

                            <table class="spacer spacer--32">
                                <tr>
                                    <td>&nbsp;</td>
                                </tr>
                            </table>

                            <!-- Products -->
                            <table class="row">
                                <tr>
                                    <th class="column">
                                        <table>
                                            <tr>
                                                <th>
                                                    <h2>Order #{{ $orderNumber }}</h2>

                                                    <table class="products">
                                                        @foreach($items as $item)
                                                        @php
                                                        $product = $item->product ?? null;
                                                        $primaryImage = null;
                                                        if ($product && $product->images) {
                                                        $primaryImage = $product->images->where('is_primary', 1)->first() ?? $product->images->first();
                                                        }
                                                        $imageUrl = $primaryImage ? ($primaryImage->path ?? $primaryImage->url ?? null) : null;
                                                        if ($imageUrl && !str_starts_with($imageUrl, 'http')) {
                                                        $imageUrl = 'https://aws-backend-assets.s3.us-east-2.amazonaws.com/' . $imageUrl;
                                                        }
                                                        @endphp
                                                        <tr class="products__item">
                                                            @if($imageUrl)
                                                            <th class="products__image-container">
                                                                <img src="{{ $imageUrl }}" class="products__image" alt="{{ $product->name ?? '' }}">
                                                            </th>
                                                            @endif

                                                            <th class="products__content">
                                                                <p><strong>{{ $product->name ?? (($item->product_name ?? null) ?: 'Product') }}</strong></p>

                                                                @if($product && $product->sku)
                                                                <p class="products__sku">{{ $product->sku }}</p>
                                                                @elseif(!$product && !empty($item->product_sku))
                                                                <p class="products__sku">{{ $item->product_sku }}</p>
                                                                @endif

                                                                @if($product && $product->brand)
                                                                <p class="products__brand">Brand: {{ $product->brand->name ?? '' }}</p>
                                                                @endif

                                                                <p class="products__price">{{ \App\Services\TransactionalEmailContext::money($item->price, $moneyFmt) }}</p>
                                                            </th>

                                                            <th class="products__quantity">
                                                                <p>Qty: {{ $item->quantity }}</p>
                                                                @if((int) $item->quantity_backordered > 0)
                                                                @if($item->quantity > $item->quantity_backordered)
                                                                <p>{{ $item->quantity - $item->quantity_backordered }} ready to ship</p>
                                                                @endif
                                                                <p>{{ $item->quantity_backordered }} will be backordered</p>
                                                                @if($item->backorder_message)
                                                                <p>{{ $item->backorder_message }}</p>
                                                                @endif
                                                                @endif
                                                            </th>

                                                            <th class="products__total">
                                                                <p><strong>{{ \App\Services\TransactionalEmailContext::money($item->price * $item->quantity, $moneyFmt) }}</strong></p>
                                                            </th>
                                                        </tr>
                                                        @endforeach
                                                    </table>
                                                </th>
                                                <th class="expander"></th>
                                            </tr>
                                        </table>
                                    </th>
                                </tr>
                            </table>

                            <table class="spacer spacer--16">
                                <tr>
                                    <td>&nbsp;</td>
                                </tr>
                            </table>

                            <!-- Totals -->
                            <table class="row">
                                <tr>
                                    <th class="column">
                                        <table>
                                            <tr>
                                                <th>
                                                    <table class="total">
                                                        <tr>
                                                            <th>
                                                                <table class="total__content">
                                                                    @if($shippingCost > 0 && $showHandlingFee)
                                                                    <tr class="total__item">
                                                                        <th class="total__name">
                                                                            <p>Shipping:</p>
                                                                        </th>
                                                                        <th class="total__value">
                                                                            <p><strong>{{ \App\Services\TransactionalEmailContext::money($shippingSplit['shippingCharge'], $moneyFmt) }}</strong></p>
                                                                        </th>
                                                                    </tr>
                                                                    <tr class="total__item">
                                                                        <th class="total__name">
                                                                            <p>Handling fee:</p>
                                                                        </th>
                                                                        <th class="total__value">
                                                                            <p><strong>{{ \App\Services\TransactionalEmailContext::money($shippingSplit['handlingFee'], $moneyFmt) }}</strong></p>
                                                                        </th>
                                                                    </tr>
                                                                    @elseif($shippingCost > 0)
                                                                    <tr class="total__item">
                                                                        <th class="total__name">
                                                                            <p>Shipping:</p>
                                                                        </th>
                                                                        <th class="total__value">
                                                                            <p><strong>{{ \App\Services\TransactionalEmailContext::money($shippingCost, $moneyFmt) }}</strong></p>
                                                                        </th>
                                                                    </tr>
                                                                    @endif

                                                                    @if($shippingCouponPart > 0)
                                                                    <tr class="total__item">
                                                                        <th class="total__name">
                                                                            <p>Shipping After Discount:</p>
                                                                        </th>
                                                                        <th class="total__value">
                                                                            <p><strong>{{ \App\Services\TransactionalEmailContext::money(max(0, (float) $shippingCost - $shippingCouponPart), $moneyFmt) }}</strong></p>
                                                                        </th>
                                                                    </tr>
                                                                    @endif

                                                                    @if($discountAmt > 0)
                                                                    <tr class="total__item">
                                                                        <th class="total__name">
                                                                            <p>Coupon{{ !empty($orderData->coupon_code) ? ' (' . $orderData->coupon_code . ')' : '' }}:</p>
                                                                        </th>
                                                                        <th class="total__value">
                                                                            <p><strong>-{{ \App\Services\TransactionalEmailContext::money($discountAmt, $moneyFmt) }}</strong></p>
                                                                        </th>
                                                                    </tr>
                                                                    @endif

                                                                    @if($manualDiscount > 0)
                                                                    <tr class="total__item">
                                                                        <th class="total__name">
                                                                            <p>Discount:</p>
                                                                        </th>
                                                                        <th class="total__value">
                                                                            <p><strong>-{{ \App\Services\TransactionalEmailContext::money((float) $manualDiscount, $moneyFmt) }}</strong></p>
                                                                        </th>
                                                                    </tr>
                                                                    @endif

                                                                    @if((float) ($orderData->gift_certificate_purchases ?? 0) > 0)
                                                                    <tr class="total__item">
                                                                        <th class="total__name">
                                                                            <p>Gift certificates bought:</p>
                                                                        </th>
                                                                        <th class="total__value">
                                                                            <p><strong>{{ \App\Services\TransactionalEmailContext::money((float) $orderData->gift_certificate_purchases, $moneyFmt) }}</strong></p>
                                                                        </th>
                                                                    </tr>
                                                                    @endif

                                                                    @if((float) ($orderData->gift_certificate_amount ?? 0) > 0)
                                                                    <tr class="total__item">
                                                                        <th class="total__name">
                                                                            <p>Paid with gift certificate:</p>
                                                                        </th>
                                                                        <th class="total__value">
                                                                            <p><strong>-{{ \App\Services\TransactionalEmailContext::money((float) $orderData->gift_certificate_amount, $moneyFmt) }}</strong></p>
                                                                        </th>
                                                                    </tr>
                                                                    @endif

                                                                    @if((float) ($orderData->store_credit_amount ?? 0) > 0)
                                                                    <tr class="total__item">
                                                                        <th class="total__name">
                                                                            <p>Store credit:</p>
                                                                        </th>
                                                                        <th class="total__value">
                                                                            <p><strong>-{{ \App\Services\TransactionalEmailContext::money((float) $orderData->store_credit_amount, $moneyFmt) }}</strong></p>
                                                                        </th>
                                                                    </tr>
                                                                    @endif

                                                                    <tr class="total__item">
                                                                        <th class="total__name">
                                                                            <p>Total:</p>
                                                                        </th>
                                                                        <th class="total__value">
                                                                            <p><strong>{{ \App\Services\TransactionalEmailContext::money($totalAmount, $moneyFmt) }}</strong></p>
                                                                        </th>
                                                                    </tr>

                                                                    @if($billing && $billing->payment_method)
                                                                    <tr class="total__item">
                                                                        <th class="total__name">
                                                                            <p>Payment method:</p>
                                                                        </th>
                                                                        <th class="total__value">
                                                                            <p><strong>{{ ucfirst(str_replace('_', ' ', $billing->payment_method)) }}</strong></p>
                                                                        </th>
                                                                    </tr>
                                                                    @endif

                                                                    @php
                                                                    $shippingData = $billing->shipping_data ?? null;

                                                                    if (is_string($shippingData)) {
                                                                    $shippingData = json_decode($shippingData, true);
                                                                    }

                                                                    $shippingMethodDisplay = $shippingData['display_name']
                                                                    ?? $billing->shipping_method
                                                                    ?? null;
                                                                    @endphp

                                                                    @if($shippingMethodDisplay)
                                                                    <tr class="total__item">
                                                                        <th class="total__name">
                                                                            <p>Shipping method:</p>
                                                                        </th>
                                                                        <th class="total__value">
                                                                            <p><strong>{{ $shippingMethodDisplay }}</strong></p>
                                                                        </th>
                                                                    </tr>
                                                                    @endif

                                                                    @php $paymentNotes = \App\Support\OrderPaymentEmailNotes::html($order); @endphp
                                                                    @if($paymentNotes !== '')
                                                                    <tr class="total__item">
                                                                        <th colspan="2" style="text-align: left;">{!! $paymentNotes !!}</th>
                                                                    </tr>
                                                                    @endif
                                                                </table>
                                                            </th>
                                                        </tr>
                                                    </table>
                                                </th>
                                                <th class="expander"></th>
                                            </tr>
                                        </table>
                                    </th>
                                </tr>
                            </table>

                            <table class="spacer spacer--32">
                                <tr>
                                    <td>&nbsp;</td>
                                </tr>
                            </table>

                            <!-- Shipping and Billing Address -->
                            @php
                            $shippingAddress = $billing ? \App\Services\TransactionalEmailContext::address($billing) : null;
                            $billingAddress = \App\Services\TransactionalEmailContext::billingAddress($order) ?? $shippingAddress;
                            @endphp
                            @foreach(['Shipping Address' => $shippingAddress, 'Billing Address' => $billingAddress] as $addressTitle => $address)
                            @if($address)
                            <table class="row">
                                <tr>
                                    <th class="column">
                                        <table>
                                            <tr>
                                                <th>
                                                    <h2>{{ $addressTitle }}</h2>
                                                    <div class="addresses__content">
                                                        <strong class="addresses__name">{{ $address['full_name'] }}</strong>
                                                        @foreach(['company', 'address_line_1', 'address_line_2', 'city_line', 'country', 'phone'] as $addressPart)
                                                        @if($address[$addressPart] !== '')
                                                        <br>{{ $address[$addressPart] }}
                                                        @endif
                                                        @endforeach
                                                    </div>
                                                </th>
                                                <th class="expander"></th>
                                            </tr>
                                        </table>
                                    </th>
                                </tr>
                            </table>
                            @endif
                            @endforeach

                            @include('emails.partials.consignments', ['consignments' => $consignments, 'moneyFmt' => $moneyFmt])

                            <!-- Order Comments -->
                            @if($orderComments)
                            <table class="spacer spacer--32">
                                <tr>
                                    <td>&nbsp;</td>
                                </tr>
                            </table>

                            <table class="row">
                                <tr>
                                    <th class="column">
                                        <table>
                                            <tr>
                                                <th>
                                                    <h2>Order comments</h2>
                                                    <p class="customer-message">{{ $orderComments }}</p>
                                                </th>
                                                <th class="expander"></th>
                                            </tr>
                                        </table>
                                    </th>
                                </tr>
                            </table>
                            @endif

                            <!-- Check Order Status -->
                            <table class="spacer spacer--16">
                                <tr>
                                    <td>&nbsp;</td>
                                </tr>
                            </table>

                            <table class="row">
                                <tr>
                                    <th class="column">
                                        <table>
                                            <tr>
                                                <th>
                                                    <a href="{{ \App\Services\TransactionalEmailContext::orderUrl($storePath, $order) }}" class="check">Check order status</a>
                                                </th>
                                                <th class="expander"></th>
                                            </tr>
                                        </table>
                                    </th>
                                </tr>
                            </table>
                        </td>
                    </tr>
                </table>

                <table class="spacer spacer--40">
                    <tr>
                        <td>&nbsp;</td>
                    </tr>
                </table>

                <!-- Footer -->
                <table class="container">
                    <tr>
                        <td>
                            <table class="row">
                                <tr>
                                    <th class="column">
                                        <table>
                                            <tr>
                                                <th>
                                                    <table class="delimiter">
                                                        <tr>
                                                            <th>
                                                                <hr>
                                                            </th>
                                                            <th class="delimiter__image-block">
                                                                <img src="https://cdn11.bigcommerce.com/s-4jpol1blth/img/emails/shop.png" alt="Shop" class="delimiter__image">
                                                            </th>
                                                            <th>
                                                                <hr>
                                                            </th>
                                                        </tr>
                                                    </table>
                                                </th>
                                                <th class="expander"></th>
                                            </tr>
                                        </table>
                                    </th>
                                </tr>
                            </table>

                            <table class="spacer spacer--24">
                                <tr>
                                    <td>&nbsp;</td>
                                </tr>
                            </table>

                            <table class="row">
                                <tr>
                                    <th class="column column--md-9 column--xs-12">
                                        <table class="store">
                                            <tr>
                                                <th>
                                                    <p><strong>{{ $store?->name ?: platform_name() }}</strong></p>
                                                    <p><a href="{{ $storePath }}" target="_blank">{{ str_replace(['https://', 'http://'], '', $storePath) }}</a></p>
                                                </th>
                                                <th class="expander"></th>
                                            </tr>
                                        </table>
                                    </th>

                                    <th class="column column--md-3 column--xs-12">
                                        <table class="store-button">
                                            <tr>
                                                <th>
                                                    <a href="{{ $storePath }}"><strong>Go shopping</strong></a>
                                                </th>
                                                <th class="expander"></th>
                                            </tr>
                                        </table>
                                    </th>
                                </tr>
                            </table>
                        </td>
                    </tr>
                </table>

                <table class="spacer spacer--16">
                    <tr>
                        <td>&nbsp;</td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>

</html>