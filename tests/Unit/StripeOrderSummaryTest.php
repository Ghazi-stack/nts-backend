<?php

namespace Tests\Unit;

use App\Models\Currency;
use App\Services\StripeConnectedPaymentService;
use App\Services\StripeOrderSummary;
use Stripe\ApiRequestor;
use Stripe\Stripe;
use Tests\TestCase;

/**
 * The order description, metadata, shipping contact and itemized summary
 * sent to Stripe: built only from the backend's calculation, and only when
 * it adds up exactly to the amount charged.
 */
class StripeOrderSummaryTest extends TestCase
{
    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(null);
        Stripe::setApiKey(null);
        parent::tearDown();
    }

    private function currency(string $code, ?int $decimals = null): Currency
    {
        return new Currency(['code' => $code, 'decimal_places' => $decimals]);
    }

    private function items(): array
    {
        return [
            ['name' => 'Brake Pad Set', 'sku' => 'BP-1001-FRONT-AXLE', 'quantity' => 2, 'convertedPrice' => 12.5, 'lineTotal' => 25.0],
            ['name' => 'Oil Filter', 'sku' => 'OF-7', 'quantity' => 1, 'convertedPrice' => 9.99, 'lineTotal' => 9.99],
        ];
    }

    public function test_description_is_order_number_for_billing_email(): void
    {
        $this->assertSame('Order # 600106 for test@test.com', StripeOrderSummary::description('600106', 'test@test.com'));
        $this->assertSame('Order # 0108 for ada@example.test', StripeOrderSummary::description(' 0108 ', ' ada@example.test '));
        // Without an email only the order number; never without one.
        $this->assertSame('Order # 600106', StripeOrderSummary::description('600106', null));
        $this->assertSame('Order # 600106', StripeOrderSummary::description('600106', ''));
        $this->assertNull(StripeOrderSummary::description(null, 'test@test.com'));
        $this->assertNull(StripeOrderSummary::description('', 'test@test.com'));
    }

    public function test_order_and_customer_metadata_helpers_are_gone(): void
    {
        // Order, customer and store-name keys are no longer copied into
        // Stripe metadata (description and receipt fields carry them).
        foreach (['metadata', 'orderMetadata', 'channelName'] as $method) {
            $this->assertFalse(method_exists(StripeOrderSummary::class, $method), $method);
        }
    }

    public function test_lines_and_amount_details_match_the_charged_amount_exactly(): void
    {
        // 25.00 + 9.99 + 7.50 shipping - 2.49 discount = 40.00
        $lines = StripeOrderSummary::lines($this->items(), 7.5, 2.49, 4000, $this->currency('USD', 2));
        $this->assertNotNull($lines);
        $this->assertSame([1250, 999], array_column($lines['items'], 'unitAmount'));
        $this->assertSame([2500, 999], array_column($lines['items'], 'lineAmount'));
        $this->assertSame(750, $lines['shippingAmount']);
        $this->assertSame(249, $lines['discountAmount']);

        $shipping = StripeOrderSummary::shipping([
            'isMultiAddress' => false, 'firstName' => 'Ada', 'lastName' => 'Lovelace', 'phone' => '2102102100',
            'addressLine1' => '1 Main St', 'city' => 'Austin', 'state' => 'TX', 'zip' => '73301', 'country' => 'US',
        ]);
        $this->assertSame('Ada Lovelace', $shipping['name']);
        $this->assertSame('US', $shipping['address']['country']);

        $details = StripeOrderSummary::amountDetails($lines, $shipping);
        $this->assertSame([
            ['product_name' => 'Brake Pad Set', 'product_code' => 'BP-1001-FRON', 'quantity' => 2, 'unit_cost' => 1250],
            ['product_name' => 'Oil Filter', 'product_code' => 'OF-7', 'quantity' => 1, 'unit_cost' => 999],
        ], $details['line_items']);
        $this->assertSame(['amount' => 750, 'to_postal_code' => '73301'], $details['shipping']);
        $this->assertSame(249, $details['discount_amount']);
        $this->assertFalse($details['enforce_arithmetic_validation']);
        // The summary reproduces the charge.
        $sum = array_sum(array_map(fn ($l) => $l['unit_cost'] * $l['quantity'], $details['line_items']))
            + $details['shipping']['amount'] - $details['discount_amount'];
        $this->assertSame(4000, $sum);
    }

    public function test_a_summary_that_does_not_add_up_is_never_sent(): void
    {
        $usd = $this->currency('USD', 2);
        // Charged amount differs from the lines (e.g. a clamped total).
        $this->assertNull(StripeOrderSummary::lines($this->items(), 7.5, 0, 1000, $usd));
        // A unit price that cannot reproduce its line total.
        $this->assertNull(StripeOrderSummary::lines([
            ['name' => 'Bolt', 'quantity' => 3, 'convertedPrice' => 0.333, 'lineTotal' => 1.0],
        ], 0, 0, 100, $usd));
        // A line without a product name.
        $this->assertNull(StripeOrderSummary::lines([
            ['name' => '', 'quantity' => 1, 'convertedPrice' => 1, 'lineTotal' => 1],
        ], 0, 0, 100, $usd));
        $this->assertNull(StripeOrderSummary::amountDetails(null, null));
        $this->assertNull(StripeOrderSummary::checkoutSessionLineItems(null, 'USD'));
    }

    public function test_zero_decimal_currency_lines_are_in_whole_units(): void
    {
        $lines = StripeOrderSummary::lines([
            ['name' => 'Spark Plug', 'quantity' => 4, 'convertedPrice' => 750, 'lineTotal' => 3000],
        ], 500, 0, 3500, $this->currency('JPY', 0));
        $this->assertSame(750, $lines['items'][0]['unitAmount']);
        $this->assertSame(500, $lines['shippingAmount']);
    }

    public function test_checkout_session_lines_list_products_and_shipping_separately(): void
    {
        $lines = StripeOrderSummary::lines($this->items(), 7.5, 0, 4249, $this->currency('USD', 2));
        $items = StripeOrderSummary::checkoutSessionLineItems($lines, 'USD');
        $this->assertSame(['Brake Pad Set', 'Oil Filter', 'Shipping'], array_map(fn ($i) => $i['price_data']['product_data']['name'], $items));
        $this->assertSame([2, 1, 1], array_column($items, 'quantity'));
        $this->assertSame('usd', $items[0]['price_data']['currency']);
        $this->assertSame(4249, array_sum(array_map(fn ($i) => $i['price_data']['unit_amount'] * $i['quantity'], $items)));

        $this->assertSame(0, StripeOrderSummary::checkoutSessionDiscount($lines));

        // A discount cannot be a negative line: the products stay itemized
        // and the discount is the session's own (applied as a coupon).
        $discounted = StripeOrderSummary::lines($this->items(), 7.5, 2.49, 4000, $this->currency('USD', 2));
        $discountedItems = StripeOrderSummary::checkoutSessionLineItems($discounted, 'USD');
        $this->assertSame(['Brake Pad Set', 'Oil Filter', 'Shipping'], array_map(fn ($i) => $i['price_data']['product_data']['name'], $discountedItems));
        $this->assertSame(249, StripeOrderSummary::checkoutSessionDiscount($discounted));
        $this->assertSame(4000, array_sum(array_map(fn ($i) => $i['price_data']['unit_amount'] * $i['quantity'], $discountedItems)) - 249);
        $this->assertSame(0, StripeOrderSummary::checkoutSessionDiscount(null));
    }

    public function test_multi_address_orders_have_no_single_shipping_contact(): void
    {
        $this->assertNull(StripeOrderSummary::shipping(['isMultiAddress' => true, 'firstName' => 'A', 'lastName' => 'B', 'addressLine1' => 'x']));
        $this->assertNull(StripeOrderSummary::shipping(['isMultiAddress' => false, 'firstName' => 'A', 'lastName' => 'B']));
    }

    /** An account that rejects the itemized summary never blocks the payment. */
    public function test_a_rejected_summary_is_dropped_and_the_payment_is_still_created(): void
    {
        config(['services.stripe.connect.connect_enabled' => true]);
        Stripe::setApiKey('sk_test_platform');
        $client = new SequencedStripeClient([
            [json_encode(['error' => [
                'type' => 'invalid_request_error', 'message' => 'Received unknown parameter: amount_details[line_items]',
                'param' => 'amount_details[line_items]',
            ]]), 400, ['content-type' => 'application/json', 'request-id' => 'req_bad']],
            [json_encode(['id' => 'pi_ok', 'object' => 'payment_intent', 'status' => 'requires_capture']), 200, ['content-type' => 'application/json', 'request-id' => 'req_ok']],
        ]);
        ApiRequestor::setHttpClient($client);

        $intent = app(StripeConnectedPaymentService::class)->createPaymentIntent([
            'amount' => 3999, 'currency' => 'usd',
            'amount_details' => ['line_items' => [['product_name' => 'X', 'quantity' => 1, 'unit_cost' => 3999]]],
        ], ['stripe_account' => 'acct_usd', 'idempotency_key' => 'payment_abc']);

        $this->assertSame('pi_ok', $intent->id);
        $this->assertSame(2, $client->requestCount);
        $keys = array_map(function (array $headers) {
            foreach ($headers as $header) {
                if (str_starts_with(strtolower($header), 'idempotency-key:')) {
                    return trim(substr($header, strlen('idempotency-key:')));
                }
            }

            return null;
        }, $client->requestHeaders);
        $this->assertSame(['payment_abc', 'payment_abc_nosummary'], $keys);
    }

    /** Any other invalid request still fails as before. */
    public function test_other_invalid_requests_are_not_retried(): void
    {
        config(['services.stripe.connect.connect_enabled' => true]);
        Stripe::setApiKey('sk_test_platform');
        $client = new SequencedStripeClient([
            [json_encode(['error' => ['type' => 'invalid_request_error', 'message' => 'Invalid currency', 'param' => 'currency']]), 400, ['content-type' => 'application/json', 'request-id' => 'req_bad']],
        ]);
        ApiRequestor::setHttpClient($client);

        $this->expectException(\Stripe\Exception\InvalidRequestException::class);
        try {
            app(StripeConnectedPaymentService::class)->createPaymentIntent([
                'amount' => 100, 'currency' => 'xyz',
                'amount_details' => ['line_items' => [['product_name' => 'X', 'quantity' => 1, 'unit_cost' => 100]]],
            ], ['stripe_account' => 'acct_usd']);
        } finally {
            $this->assertSame(1, $client->requestCount);
        }
    }
}

/** Answers Stripe requests in order and records their headers. */
class SequencedStripeClient implements \Stripe\HttpClient\ClientInterface
{
    public array $requestHeaders = [];
    public int $requestCount = 0;

    public function __construct(private array $responses) {}

    public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
    {
        $this->requestHeaders[] = $headers;
        $this->requestCount++;

        return array_shift($this->responses);
    }
}
