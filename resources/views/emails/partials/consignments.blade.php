{{--
    Multi-address order: one block per consignment (shipping address).
    Expects $consignments (OrderResource::consignmentsFor) and $moneyFmt
    (TransactionalEmailContext::currencyFormat). Renders nothing for
    single-address orders ($consignments is []).
--}}
                            <!-- Shipping addresses (multi-address order: one consignment per address) -->
                            @foreach($consignments as $consignment)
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
                                                    <h2>Shipping Address {{ $consignment['sequence'] }} of {{ count($consignments) }}</h2>
                                                    <div class="addresses__content">
                                                        @php $shipTo = $consignment['shippingAddress']; @endphp
                                                        <strong class="addresses__name">{{ $shipTo['firstName'] }} {{ $shipTo['lastName'] }}</strong>
                                                        @if($shipTo['companyName'])
                                                        <br>{{ $shipTo['companyName'] }}
                                                        @endif
                                                        <br>{{ $shipTo['addressLine1'] }}
                                                        @if($shipTo['addressLine2'])
                                                        <br>{{ $shipTo['addressLine2'] }}
                                                        @endif
                                                        <br>{{ $shipTo['city'] }}, {{ $shipTo['state'] }} {{ $shipTo['zip'] }}
                                                        <br>{{ $shipTo['country'] }}
                                                        @if($shipTo['phone'])
                                                        <br>{{ $shipTo['phone'] }}
                                                        @endif
                                                        <br><br>
                                                        @if($consignment['shippingMethod'])
                                                        Shipping method: <strong>{{ $consignment['shippingMethod'] }}</strong><br>
                                                        @endif
                                                        Shipping: <strong>{{ \App\Services\TransactionalEmailContext::money($consignment['shippingCost'], $moneyFmt) }}</strong>
                                                        @foreach($consignment['items'] as $consignmentItem)
                                                        <br>{{ $consignmentItem['quantity'] }} x {{ $consignmentItem['name'] ?? ('Product #' . $consignmentItem['productId']) }}
                                                        @endforeach
                                                    </div>
                                                </th>
                                                <th class="expander"></th>
                                            </tr>
                                        </table>
                                    </th>
                                </tr>
                            </table>
                            @endforeach
