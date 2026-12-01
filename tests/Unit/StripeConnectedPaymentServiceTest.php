<?php

namespace Tests\Unit;

use App\Services\StripeConnectAccountResolver;
use App\Services\StripeConnectedPaymentService;
use Illuminate\Http\Request;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Stripe\Stripe;
use Stripe\Util\RequestOptions;
use Tests\TestCase;

class StripeConnectedPaymentServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.stripe.connect.connect_enabled' => true]);
    }

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(null);
        Stripe::setApiKey(null);
        parent::tearDown();
    }

    public function test_payment_method_and_payment_intent_use_the_same_connected_account(): void
    {
        $this->assertSame(
            ['Stripe-Account' => 'acct_gbp'],
            RequestOptions::parse(['stripe_account' => 'acct_gbp'])->headers
        );

        $client = new FakeStripeClient([
            [json_encode(['id' => 'pm_connected', 'object' => 'payment_method', 'type' => 'card']), 200, ['content-type' => 'application/json', 'request-id' => 'req_pm']],
            [json_encode(['id' => 'pi_connected', 'object' => 'payment_intent', 'status' => 'requires_capture']), 200, ['content-type' => 'application/json', 'request-id' => 'req_pi']],
        ]);
        ApiRequestor::setHttpClient($client);
        Stripe::setApiKey('sk_test_fake');
        $payments = app(StripeConnectedPaymentService::class);
        $options = ['stripe_account' => 'acct_gbp'];

        $this->assertTrue($payments->isPaymentMethodAvailable('pm_connected', $options));
        $intent = $payments->createPaymentIntent([
            'amount' => 2500,
            'currency' => 'gbp',
            'payment_method' => 'pm_connected',
            'confirm' => true,
        ], $options);

        $this->assertSame('pi_connected', $intent->id);
        $this->assertSame(2, $client->requestCount);
        $this->assertStringContainsString('acct_gbp', implode("\n", $client->requestHeaders[0]));
        $this->assertStringContainsString('acct_gbp', implode("\n", $client->requestHeaders[1]));
    }

    public function test_payment_method_owned_by_platform_or_another_account_is_rejected(): void
    {
        $client = new FakeStripeClient([[
            json_encode([
                'error' => [
                    'type' => 'invalid_request_error',
                    'code' => 'resource_missing',
                    'message' => 'No such PaymentMethod',
                ],
            ]),
            404,
            ['content-type' => 'application/json', 'request-id' => 'req_missing'],
        ]]);
        ApiRequestor::setHttpClient($client);
        Stripe::setApiKey('sk_test_fake');

        $available = app(StripeConnectedPaymentService::class)
            ->isPaymentMethodAvailable('pm_platform_owned', ['stripe_account' => 'acct_usd']);

        $this->assertFalse($available);
        $this->assertStringContainsString('acct_usd', implode("\n", $client->headers));
    }

    public function test_payment_operations_require_a_connected_account(): void
    {
        $this->expectException(\RuntimeException::class);
        app(StripeConnectedPaymentService::class)
            ->isPaymentMethodAvailable('pm_platform_owned', []);
    }

    public function test_platform_mode_validates_and_charges_on_platform_account_without_stripe_account_header(): void
    {
        config([
            'services.stripe.connect.connect_enabled' => false,
            'services.stripe.secret' => 'sk_test_legacy_platform',
        ]);
        $client = new FakeStripeClient([
            [json_encode(['id' => 'pm_platform', 'object' => 'payment_method', 'type' => 'card']), 200, ['content-type' => 'application/json', 'request-id' => 'req_pm']],
            [json_encode(['id' => 'pi_platform', 'object' => 'payment_intent', 'status' => 'requires_capture', 'livemode' => false]), 200, ['content-type' => 'application/json', 'request-id' => 'req_pi']],
        ]);
        ApiRequestor::setHttpClient($client);

        // The resolver must not touch store/Connect state in platform mode.
        $options = app(StripeConnectAccountResolver::class)
            ->optionsForRequest(Request::create('/api/web/orders/place-order', 'POST'), true, 'USD');
        $this->assertSame([], $options);
        $this->assertSame('sk_test_legacy_platform', Stripe::getApiKey());

        $payments = app(StripeConnectedPaymentService::class);
        $this->assertTrue($payments->isPaymentMethodAvailable('pm_platform', $options));
        $intent = $payments->createPaymentIntent([
            'amount' => 2500,
            'currency' => 'usd',
            'payment_method' => 'pm_platform',
            'confirm' => true,
        ], array_merge($options, ['idempotency_key' => 'test_key']));

        $this->assertSame('pi_platform', $intent->id);
        $this->assertSame(2, $client->requestCount);
        foreach ($client->requestHeaders as $headers) {
            $this->assertStringNotContainsStringIgnoringCase('Stripe-Account', implode("\n", $headers));
            $this->assertStringContainsString('sk_test_legacy_platform', implode("\n", $headers));
        }
    }

    public function test_platform_mode_rejects_a_connected_account_context(): void
    {
        config(['services.stripe.connect.connect_enabled' => false]);
        $this->expectException(\RuntimeException::class);
        app(StripeConnectedPaymentService::class)
            ->isPaymentMethodAvailable('pm_connected', ['stripe_account' => 'acct_usd']);
    }

    public function test_connect_flag_string_false_disables_connect(): void
    {
        config(['services.stripe.connect.connect_enabled' => 'false']);
        $this->assertFalse(StripeConnectAccountResolver::connectEnabled());
        config(['services.stripe.connect.connect_enabled' => 'true']);
        $this->assertTrue(StripeConnectAccountResolver::connectEnabled());
    }
}

class FakeStripeClient implements ClientInterface
{
    public ?string $method = null;
    public ?string $url = null;
    public array $headers = [];
    public array $requestHeaders = [];
    public int $requestCount = 0;

    public function __construct(private array $responses) {}

    public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
    {
        $this->method = strtoupper($method);
        $this->url = $absUrl;
        $this->headers = $headers;
        $this->requestHeaders[] = $headers;
        $this->requestCount++;

        return array_shift($this->responses);
    }
}
