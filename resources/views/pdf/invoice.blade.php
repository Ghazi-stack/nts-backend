<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <title>Invoice - {{ $order->order_number }}</title>
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: 'Segoe UI', Arial, sans-serif;
            font-size: 11px;
            color: #333;
            padding: 30px;
            background-color: #fff;
        }

        .invoice-wrap {
            page-break-after: always;
        }

        .invoice-wrap:last-child {
            page-break-after: auto;
        }

        .logo-section {
            text-align: left;
            margin-bottom: 5px;
            padding-bottom: 8px;
            border-bottom: 3px solid #000;
        }

        .logo-section img {
            max-height: 55px;
            max-width: 250px;
        }

        .logo-section .store-name {
            font-size: 28px;
            font-weight: bold;
            color: #000;
        }

        .invoice-bar {
            background-color: #e8e8e8;
            padding: 6px 10px;
            margin-bottom: 12px;
            font-size: 13px;
            font-weight: bold;
            color: #000;
        }

        .store-address {
            margin-bottom: 15px;
            font-size: 11px;
            line-height: 1.5;
        }

        .store-address strong {
            font-size: 11px;
        }

        .two-column {
            width: 100%;
            margin-bottom: 15px;
        }

        .two-column td {
            width: 50%;
            vertical-align: top;
            padding: 0;
        }

        .two-column td:first-child {
            padding-right: 15px;
        }

        .two-column td:last-child {
            padding-left: 15px;
        }

        .section-title {
            font-size: 13px;
            font-weight: bold;
            text-decoration: underline;
            margin-bottom: 6px;
        }

        .address-block {
            font-size: 11px;
            line-height: 1.6;
        }

        .order-info {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 18px;
        }

        .order-info td {
            padding: 5px 8px;
            border: 1px solid #ccc;
            font-size: 11px;
            width: 25%;
        }

        .order-info td strong {
            font-size: 11px;
        }

        .items-title {
            font-size: 14px;
            font-weight: bold;
            margin-bottom: 6px;
        }

        .items-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 5px;
        }

        .items-table th {
            border-bottom: 2px solid #000;
            padding: 6px 8px;
            text-align: left;
            font-size: 11px;
            font-weight: bold;
        }

        .items-table td {
            padding: 8px 8px;
            font-size: 11px;
            vertical-align: top;
            border-bottom: 1px solid #eee;
        }

        .items-table .text-right {
            text-align: right;
        }

        .items-table .text-center {
            text-align: center;
        }

        .totals-section {
            width: 100%;
            margin-top: 5px;
            border-top: 1px solid #ccc;
        }

        .totals-section td {
            padding: 4px 8px;
            font-size: 11px;
        }

        .totals-section .label {
            text-align: right;
            width: 80%;
        }

        .totals-section .value {
            text-align: right;
            width: 20%;
        }

        .totals-section .grand-total td {
            font-weight: bold;
            font-size: 12px;
            border-top: 1px solid #000;
            padding-top: 6px;
        }
    </style>
</head>

<body>

    @php
    $invoiceList = (isset($orders) && count($orders)) ? $orders : collect([$order]);
    @endphp

    @foreach ($invoiceList as $order)

    <div class="invoice-wrap">

        {{-- Logo --}}
        <div class="logo-section">
            @if($logoBase64)
            <img src="{{ $logoBase64 }}" alt="{{ $store?->name ?? 'Store' }} Logo">
            @else
            <span class="store-name">{{ $store?->name ?? 'Store' }}</span>
            @endif
        </div>

        {{-- Invoice Title Bar --}}
        <div class="invoice-bar">
            {{ $store?->name ?? 'Store' }} invoice for order #{{ $order->order_number }}
        </div>

        {{-- Store Address --}}
        @php
        $storeAddress = $store->store_address ?? [];
        @endphp

        @if(!empty($storeAddress))
        <div class="store-address">
            <strong>Address:</strong><br>
            @if(!empty($storeAddress['line1'])){{ $storeAddress['line1'] }}<br>@endif
            @if(!empty($storeAddress['line2'])){{ $storeAddress['line2'] }}<br>@endif
            {{ $storeAddress['city'] ?? '' }}{{ !empty($storeAddress['state']) ? ', ' . $storeAddress['state'] : '' }} {{ $storeAddress['zip'] ?? '' }}
        </div>
        @endif

        {{-- Billing & Shipping Side by Side --}}
        @php
        $billing = $order->billing_address ?? [];
        // Saved without a street (billing same as shipping): the shipping address.
        if (trim((string) ($billing['addressLine1'] ?? '')) === '' && $order->billingInformation) {
            $info = $order->billingInformation;
            $billing = [
                'name'         => ($billing['name'] ?? null) ?: trim($info->first_name . ' ' . $info->last_name),
                'companyName'  => $billing['companyName'] ?? $billing['company'] ?? $info->company_name,
                'addressLine1' => $info->address_line_1,
                'addressLine2' => $info->address_line_2,
                'city'         => $info->city,
                'state'        => $info->state,
                'zip'          => $info->zip,
                'country'      => $info->country,
                'phone'        => ($billing['phone'] ?? null) ?: $info->phone,
                'email'        => ($billing['email'] ?? null) ?: $info->email,
            ];
        }
        $shipping = $order->billingInformation;
        // Multi-address order: one block per consignment (shipping address).
        $invoiceConsignments = (!empty($order->is_multi_address) && \App\Models\OrderConsignment::installed())
            ? $order->consignments
            : collect();

        $rawPayment = $shipping->payment_method ?? 'N/A';
        $paymentLabels = [
        'credit_card' => 'Credit Card',
        'stripe_card' => 'Credit Card (Stripe)',
        'paypal_express' => 'PayPal Express',
        'cash_on_delivery' => 'Cash on Delivery',
        'bank_transfer' => 'Bank Transfer',
        'cod' => 'Cash on Delivery',
        'stripe' => 'Stripe',
        ];
        $paymentMethod = $paymentLabels[$rawPayment] ?? ucwords(str_replace('_', ' ', $rawPayment));
        @endphp

        @php
        // The order currency's decimal_places for this store (provider
        // minor unit when the store has not configured the code).
        $decimalPlaces = app(\App\Services\CurrencyPrecision::class)->decimals($order->store_id, $order->currency_code ?: 'USD');
        @endphp
        <table class="two-column">
            <tr>
                <td>
                    <div class="section-title">Billing Details</div>
                    <div class="address-block">
                        @if(!empty($billing))
                        <strong>{{ $billing['name'] ?? '' }}</strong><br>
                        @if(!empty($billing['companyName'] ?? $billing['company'] ?? null)){{ $billing['companyName'] ?? $billing['company'] }}<br>@endif
                        {{ $billing['addressLine1'] ?? '' }}<br>
                        @if(!empty($billing['addressLine2'])){{ $billing['addressLine2'] }}<br>@endif
                        {{ $billing['city'] ?? '' }}{{ !empty($billing['state']) ? ', ' . $billing['state'] : '' }} {{ $billing['zip'] ?? '' }}<br>
                        {{ $billing['country'] ?? '' }}<br><br>
                        @if(!empty($billing['phone']))Phone: {{ $billing['phone'] }}<br>@endif
                        @if(!empty($billing['email']))Email: {{ $billing['email'] }}@endif
                        @else
                        <strong>{{ $shipping->first_name ?? '' }} {{ $shipping->last_name ?? '' }}</strong><br>
                        @if($shipping?->company_name){{ $shipping->company_name }}<br>@endif
                        {{ $shipping->address_line_1 ?? '' }}<br>
                        @if($shipping?->address_line_2){{ $shipping->address_line_2 }}<br>@endif
                        {{ $shipping->city ?? '' }}{{ $shipping?->state ? ', ' . $shipping->state : '' }} {{ $shipping->zip ?? '' }}<br>
                        {{ $shipping->country ?? '' }}<br><br>
                        @if($shipping?->phone)Phone: {{ $shipping->phone }}<br>@endif
                        @if($shipping?->email)Email: {{ $shipping->email }}@endif
                        @endif
                    </div>
                </td>
                <td>
                    <div class="section-title">Shipping Details</div>
                    <div class="address-block">
                        @if($invoiceConsignments->isNotEmpty())
                        <strong>Multiple addresses ({{ $invoiceConsignments->count() }})</strong><br>
                        See the items for each address below.
                        @else
                        <strong>{{ $shipping->first_name ?? '' }} {{ $shipping->last_name ?? '' }}</strong><br>
                        @if($shipping?->company_name){{ $shipping->company_name }}<br>@endif
                        {{ $shipping->address_line_1 ?? '' }}<br>
                        @if($shipping?->address_line_2){{ $shipping->address_line_2 }}<br>@endif
                        {{ $shipping->city ?? '' }}{{ $shipping?->state ? ', ' . $shipping->state : '' }} {{ $shipping->zip ?? '' }}<br>
                        {{ $shipping->country ?? '' }}<br><br>
                        @if($shipping?->phone)Phone: {{ $shipping->phone }}<br>@endif
                        @if($shipping?->email)Email: {{ $shipping->email }}@endif
                        @endif
                    </div>
                </td>
            </tr>
        </table>

        {{-- Order Info --}}
        <table class="order-info">
            <tr>
                <td><strong>Order:</strong></td>
                <td>#{{ $order->order_number }}</td>
                <td><strong>Order Date:</strong></td>
                <td>{{ \App\Support\StoreFormat::date($order->created_at, $order->store_id) }}</td>
            </tr>
            <tr>
                <td><strong>Payment Method:</strong></td>
                <td>{{ $paymentMethod }} ({{ $order->currency_symbol ?? '$' }}{{ number_format($order->total_amount, $decimalPlaces) }})</td>
                <td><strong>Shipping Method:</strong></td>
                @php
                $shippingData = $shipping->shipping_data ?? null;

                if (is_string($shippingData)) {
                $shippingData = json_decode($shippingData, true);
                }

                $shippingMethodDisplay = $shippingData['display_name']
                ?? \App\Support\ShippingMethodLabel::for($shipping->shipping_method ?? null, $order)
                ?? 'N/A';
                if ($invoiceConsignments->isNotEmpty()) {
                $shippingMethodDisplay = 'Per address (see below)';
                }
                @endphp

                <td>{{ $shippingMethodDisplay }}</td>
            </tr>
        </table>

        {{-- Order Items: one table, or one table per consignment --}}
        @php
        $itemGroups = $invoiceConsignments->isNotEmpty()
            ? $invoiceConsignments->map(fn ($c) => ['consignment' => $c, 'items' => $order->items->where('consignment_id', $c->id)])
            : collect([['consignment' => null, 'items' => $order->items]]);
        $subtotal = 0;
        @endphp
        @foreach ($itemGroups as $itemGroup)
        @php $groupConsignment = $itemGroup['consignment']; @endphp
        @if($groupConsignment)
        <div class="items-title">Shipping address {{ $groupConsignment->sequence }} of {{ $invoiceConsignments->count() }}</div>
        <div class="address-block" style="margin-bottom: 6px;">
            <strong>{{ $groupConsignment->first_name }} {{ $groupConsignment->last_name }}</strong><br>
            @if($groupConsignment->company_name){{ $groupConsignment->company_name }}<br>@endif
            {{ $groupConsignment->address_line_1 }}<br>
            @if($groupConsignment->address_line_2){{ $groupConsignment->address_line_2 }}<br>@endif
            {{ $groupConsignment->city }}{{ $groupConsignment->state ? ', ' . $groupConsignment->state : '' }} {{ $groupConsignment->zip }}<br>
            {{ $groupConsignment->country }}<br>
            Shipping: {{ $groupConsignment->shipping_method ?: 'N/A' }}
            ({{ $order->currency_symbol ?? '$' }}{{ number_format((float) $groupConsignment->shipping_cost, $decimalPlaces) }} {{ $order->currency_code ?? 'USD' }})
        </div>
        @else
        <div class="items-title">Order Items</div>
        @endif

        <table class="items-table">
            <thead>
                <tr>
                    <th class="text-center" style="width: 35px;">Qty</th>
                    <th style="width: 90px;">Code/SKU</th>
                    <th>Product Name</th>
                    <th class="text-right" style="width: 95px;">Price</th>
                    <th class="text-right" style="width: 95px;">Total</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($itemGroup['items'] as $item)
                @php
                $lineTotal = $item->price * $item->quantity;
                $subtotal += $lineTotal;
                @endphp
                <tr>
                    <td class="text-center">{{ $item->quantity }}</td>
                    <td>{{ $item->product->sku ?? (($item->product_sku ?? null) ?: 'N/A') }}</td>
                    <td>{{ $item->product->name ?? (($item->product_name ?? null) ?: 'N/A') }}</td>
                    <td class="text-right">{{ $order->currency_symbol ?? '$' }}{{ number_format($item->price, $decimalPlaces) }} {{ $order->currency_code ?? 'USD' }}</td>
                    <td class="text-right">{{ $order->currency_symbol ?? '$' }}{{ number_format($lineTotal, $decimalPlaces) }} {{ $order->currency_code ?? 'USD' }}</td>
                </tr>
                @endforeach
            </tbody>
        </table>
        @endforeach

        {{-- Totals --}}
        <table class="totals-section">
            <tr>
                <td class="label">Subtotal:</td>
                <td class="value">{{ $order->currency_symbol ?? '$' }}{{ number_format($subtotal, $decimalPlaces) }} {{ $order->currency_code ?? 'USD' }}</td>
            </tr>
            {{-- The handling fee is part of the shipping (and of the total): as its own line only when the zone shows it separately. --}}
            @php $shippingSplit = \App\Support\OrderShippingCharges::for($order); @endphp
            @if(!empty($shippingSplit['showHandlingFeeSeparately']))
            <tr>
                <td class="label">Shipping:</td>
                <td class="value">{{ $order->currency_symbol ?? '$' }}{{ number_format($shippingSplit['shippingCharge'] ?? 0, $decimalPlaces) }} {{ $order->currency_code ?? 'USD' }}</td>
            </tr>
            <tr>
                <td class="label">Handling Fee:</td>
                <td class="value">{{ $order->currency_symbol ?? '$' }}{{ number_format($shippingSplit['handlingFee'] ?? 0, $decimalPlaces) }} {{ $order->currency_code ?? 'USD' }}</td>
            </tr>
            @else
            <tr>
                <td class="label">Shipping:</td>
                <td class="value">{{ $order->currency_symbol ?? '$' }}{{ number_format($order->shipping_cost ?? 0, $decimalPlaces) }} {{ $order->currency_code ?? 'USD' }}</td>
            </tr>
            @endif
            @php $shippingCouponPart = \App\Support\OrderCouponShipping::shippingPartFor($order); @endphp
            @if($shippingCouponPart > 0)
            <tr>
                <td class="label">Shipping After Discount:</td>
                <td class="value">{{ $order->currency_symbol ?? '$' }}{{ number_format(max(0, (float) ($order->shipping_cost ?? 0) - $shippingCouponPart), $decimalPlaces) }} {{ $order->currency_code ?? 'USD' }}</td>
            </tr>
            @endif
            @if((float) ($order->discountAmount ?? 0) > 0)
            <tr>
                <td class="label">Coupon{{ $order->coupon_code ? ' (' . $order->coupon_code . ')' : '' }}:</td>
                <td class="value">-{{ $order->currency_symbol ?? '$' }}{{ number_format((float) $order->discountAmount, $decimalPlaces) }} {{ $order->currency_code ?? 'USD' }}</td>
            </tr>
            @endif

            @if((float) ($order->manual_discount ?? 0) > 0)
            <tr>
                <td class="label">Manual Discount:</td>
                <td class="value">-{{ $order->currency_symbol ?? '$' }}{{ number_format((float) $order->manual_discount, $decimalPlaces) }} {{ $order->currency_code ?? 'USD' }}</td>
            </tr>
            @endif
            @if((float) ($order->promotion_discount ?? 0) > 0)
            <tr>
                <td class="label">Promotions:</td>
                <td class="value">-{{ $order->currency_symbol ?? '$' }}{{ number_format((float) $order->promotion_discount, $decimalPlaces) }} {{ $order->currency_code ?? 'USD' }}</td>
            </tr>
            @endif
            @if((float) ($order->gift_certificate_purchases ?? 0) > 0)
            <tr>
                <td class="label">Gift Certificates Bought:</td>
                <td class="value">{{ $order->currency_symbol ?? '$' }}{{ number_format((float) $order->gift_certificate_purchases, $decimalPlaces) }} {{ $order->currency_code ?? 'USD' }}</td>
            </tr>
            @endif
            @if((float) ($order->gift_certificate_amount ?? 0) > 0)
            <tr>
                <td class="label">Paid With Gift Certificate:</td>
                <td class="value">-{{ $order->currency_symbol ?? '$' }}{{ number_format((float) $order->gift_certificate_amount, $decimalPlaces) }} {{ $order->currency_code ?? 'USD' }}</td>
            </tr>
            @endif
            @if((float) ($order->store_credit_amount ?? 0) > 0)
            <tr>
                <td class="label">Store Credit:</td>
                <td class="value">-{{ $order->currency_symbol ?? '$' }}{{ number_format((float) $order->store_credit_amount, $decimalPlaces) }} {{ $order->currency_code ?? 'USD' }}</td>
            </tr>
            @endif
            <tr>
                <td class="label">Tax:</td>
                <td class="value">{{ $order->currency_symbol ?? '$' }}{{ number_format(0, $decimalPlaces) }} {{ $order->currency_code ?? 'USD' }}</td>
            </tr>
            <tr class="grand-total">
                <td class="label">Grand total:</td>
                <td class="value">{{ $order->currency_symbol ?? '$' }}{{ number_format($order->total_amount ?? 0, $decimalPlaces) }} {{ $order->currency_code ?? 'USD' }}</td>
            </tr>
        </table>

        @if(trim((string) $order->comments) !== '')
        <div class="items-title">Order Comments</div>
        <div style="white-space: pre-line;">{{ $order->comments }}</div>
        @endif

    </div>

    @endforeach

</body>

</html>