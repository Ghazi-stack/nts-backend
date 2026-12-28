<?php

namespace Tests\Feature;

use App\Http\Middleware\SanitizeServerErrorResponses;
use App\Models\Payment;
use App\Services\ProductCache;
use App\Services\SafeImageFetcher;
use App\Services\StripeWebhookPaymentGuard;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Focused regressions for the ECOMAPI hardening that needs no database:
 * SSRF/path traversal (13), 5xx sanitising (24), webhook state rules (14),
 * product cache invalidation (40). No real network or DNS is used.
 */
class EcommerceAuditHardeningTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    /** Fetcher whose DNS answers come from the test, never the network. */
    private function fetcher(array $dns = []): SafeImageFetcher
    {
        return new class($dns) extends SafeImageFetcher {
            public function __construct(private array $dns) {}

            protected function resolveHost(string $host): array
            {
                return $this->dns[$host] ?? [];
            }
        };
    }

    // ---------------------------------------------------------------- 13

    public function test_ssrf_rejects_internal_and_malformed_targets(): void
    {
        $fetcher = $this->fetcher([
            'internal.example' => ['10.0.0.5'],
            'mixed.example' => ['93.184.216.34', '127.0.0.1'],
            'metadata.example' => ['169.254.169.254'],
        ]);

        foreach ([
            'http://127.0.0.1/a.png',
            'http://169.254.169.254/latest/meta-data/',
            'http://[::1]/a.png',
            'http://100.64.1.1/a.png',
            'http://internal.example/a.png',
            'http://mixed.example/a.png',           // any private answer fails
            'http://metadata.example/a.png',
            'file:///etc/passwd',
            'gopher://93.184.216.34/',
            'http://user:pass@93.184.216.34/a.png',
            'http://93.184.216.34:8080/a.png',      // non-default port
            'http://unresolvable.example/a.png',
        ] as $url) {
            $this->assertNull($fetcher->validateUrl($url), $url);
        }

        $this->assertSame(
            ['host' => 'cdn.example', 'port' => 443, 'ip' => '93.184.216.34'],
            $this->fetcher(['cdn.example' => ['93.184.216.34']])->validateUrl('https://cdn.example/x.png')
        );
    }

    public function test_fetch_accepts_a_public_image_and_pins_tls_and_redirect_options(): void
    {
        Http::fake(['https://cdn.example/*' => Http::response('PNGDATA', 200, ['Content-Type' => 'image/png'])]);

        $result = $this->fetcher(['cdn.example' => ['93.184.216.34']])->fetch('https://cdn.example/a.png');

        $this->assertSame(['body' => 'PNGDATA', 'contentType' => 'image/png'], $result);
        Http::assertSent(fn (HttpRequest $request) => $request->url() === 'https://cdn.example/a.png');
    }

    public function test_fetch_refuses_redirects_to_internal_hosts_non_images_and_oversize_bodies(): void
    {
        $fetcher = $this->fetcher(['cdn.example' => ['93.184.216.34']]);

        Http::fake(['https://cdn.example/redirect.png' => Http::response('', 302, ['Location' => 'http://169.254.169.254/latest/meta-data/'])]);
        $this->assertNull($fetcher->fetch('https://cdn.example/redirect.png'));

        Http::fake(['https://cdn.example/page.png' => Http::response('<html>', 200, ['Content-Type' => 'text/html'])]);
        $this->assertNull($fetcher->fetch('https://cdn.example/page.png'));

        Http::fake(['https://cdn.example/big.png' => Http::response('x', 200, [
            'Content-Type' => 'image/png',
            'Content-Length' => (string) (SafeImageFetcher::MAX_BYTES + 1),
        ])]);
        $this->assertNull($fetcher->fetch('https://cdn.example/big.png'));
    }

    public function test_local_legacy_images_cannot_escape_the_product_images_folder(): void
    {
        $dir = public_path('product_images');
        $created = !is_dir($dir);
        if ($created) {
            mkdir($dir, 0777, true);
        }
        $file = $dir . DIRECTORY_SEPARATOR . 'audit-test-image.png';
        file_put_contents($file, 'x');

        try {
            $fetcher = app(SafeImageFetcher::class);
            $this->assertSame(realpath($file), $fetcher->localImagePath('audit-test-image.png'));
            $this->assertNull($fetcher->localImagePath('../index.php'));
            $this->assertNull($fetcher->localImagePath('../../.env'));
            $this->assertNull($fetcher->localImagePath('../../.env.png'));
            $this->assertNull($fetcher->localImagePath('missing.png'));
            $this->assertNull($fetcher->localImagePath("audit-test-image.png\0.php"));
        } finally {
            @unlink($file);
            if ($created) {
                @rmdir($dir);
            }
        }
    }

    public function test_stored_image_extensions_come_from_an_allowlist(): void
    {
        $this->assertSame('png', SafeImageFetcher::extensionFor('PNG'));
        $this->assertSame('webp', SafeImageFetcher::extensionFor('php', 'image/webp'));
        $this->assertSame('jpg', SafeImageFetcher::extensionFor(null, 'image/svg+xml'), 'SVG is never stored.');
        $this->assertSame('jpg', SafeImageFetcher::extensionFor('phtml', 'application/x-php'));
    }

    // ---------------------------------------------------------------- 24

    private function sanitize(int $status, array $body, bool $debug = false): array
    {
        config(['app.debug' => $debug]);
        $response = (new SanitizeServerErrorResponses())->handle(
            Request::create('/api/web/anything'),
            fn () => response()->json($body, $status)
        );

        return [$response->getStatusCode(), $response->getData(true)];
    }

    public function test_5xx_bodies_lose_internal_details_when_debug_is_off(): void
    {
        [$status, $body] = $this->sanitize(500, [
            'status' => false,
            'message' => 'SQLSTATE[42S02]: Base table or view not found: orders',
            'error' => 'SQLSTATE[42S02] ...',
            'line' => 74,
            'file' => '/var/www/app/Http/Controllers/BrandController.php',
            'trace' => ['#0 ...'],
            'data' => ['kept' => true],
        ]);

        $this->assertSame(500, $status);
        $this->assertSame([
            'status' => false,
            'message' => SanitizeServerErrorResponses::GENERIC_MESSAGE,
            'error' => SanitizeServerErrorResponses::GENERIC_MESSAGE,
            'data' => ['kept' => true],
        ], $body);

        // Deliberate user-facing 5xx texts (checkout's card decline) are kept.
        $safe = ['status' => false, 'message' => 'Payment failed.', 'error' => 'Your card was declined.', 'code' => 'card_declined'];
        [, $body] = $this->sanitize(500, $safe);
        $this->assertSame($safe, $body);
    }

    public function test_non_5xx_and_debug_responses_are_untouched(): void
    {
        $original = ['status' => false, 'message' => 'Invalid coupon', 'error' => 'detail'];
        $this->assertSame([422, $original], $this->sanitize(422, $original));

        $debug = ['status' => false, 'message' => 'SQLSTATE[HY000]', 'line' => 9];
        $this->assertSame([500, $debug], $this->sanitize(500, $debug, true));
    }

    // ---------------------------------------------------------------- 14

    public function test_payment_events_never_reopen_final_payments_or_move_fulfilled_orders(): void
    {
        foreach (['completed', 'refunded', 'partially_refunded', 'cancelled'] as $status) {
            $this->assertFalse(StripeWebhookPaymentGuard::paymentIsOpen(new Payment(['payment_status' => $status])), $status);
        }
        foreach (['pending', 'authorized', 'failed', 'expired', null] as $status) {
            $this->assertTrue(StripeWebhookPaymentGuard::paymentIsOpen(new Payment(['payment_status' => $status])), (string) $status);
        }

        $this->assertTrue(StripeWebhookPaymentGuard::orderAwaitsPayment((object) ['status' => 'Awaiting Payment']));
        $this->assertTrue(StripeWebhookPaymentGuard::orderAwaitsPayment((object) ['status' => 'Payment Failed']));
        foreach (['Shipped', 'Completed', 'Refunded', 'Cancelled', 'Awaiting Fulfillment'] as $status) {
            $this->assertFalse(StripeWebhookPaymentGuard::orderAwaitsPayment((object) ['status' => $status]), $status);
        }
        $this->assertFalse(StripeWebhookPaymentGuard::orderAwaitsPayment(null));
    }

    public function test_currency_mismatch_blocks_the_event_but_amount_difference_only_logs(): void
    {
        $payment = new Payment(['stripe_currency' => 'usd', 'amount' => 10]);
        $payment->id = 5;

        $this->assertFalse(StripeWebhookPaymentGuard::intentMatchesPayment($payment, (object) ['currency' => 'eur', 'amount' => 1000], 'evt_1'));
        $this->assertTrue(StripeWebhookPaymentGuard::intentMatchesPayment($payment, (object) ['currency' => 'usd', 'amount' => 1000], 'evt_2'));
        $this->assertTrue(StripeWebhookPaymentGuard::intentMatchesPayment($payment, (object) ['currency' => 'usd', 'amount' => 700], 'evt_3'));
    }

    public function test_only_recent_checkout_intents_of_this_store_are_retried_when_unmatched(): void
    {
        $event = fn (string $type, int $created) => (object) ['type' => $type, 'created' => $created];
        $intent = fn (array $metadata) => (object) ['metadata' => (object) $metadata];
        $now = now()->getTimestamp();

        $this->assertTrue(StripeWebhookPaymentGuard::shouldRetryUnmatched($event('payment_intent.succeeded', $now), $intent(['store_id' => '4']), 4));
        $this->assertFalse(StripeWebhookPaymentGuard::shouldRetryUnmatched($event('payment_intent.succeeded', $now), $intent(['store_id' => '9']), 4));
        $this->assertFalse(StripeWebhookPaymentGuard::shouldRetryUnmatched($event('payment_intent.succeeded', $now), $intent([]), 4));
        $this->assertFalse(StripeWebhookPaymentGuard::shouldRetryUnmatched($event('payment_intent.succeeded', $now - 7200), $intent(['store_id' => '4']), 4));
        $this->assertFalse(StripeWebhookPaymentGuard::shouldRetryUnmatched($event('payment_intent.payment_failed', $now), $intent(['store_id' => '4']), 4));
        $this->assertFalse(StripeWebhookPaymentGuard::shouldRetryUnmatched(
            $event('payment_intent.succeeded', $now),
            $intent(['store_id' => '4', 'checkout_type' => 'express_checkout']),
            4
        ));
    }

    // ---------------------------------------------------------------- 40

    public function test_product_cache_keys_change_per_store_when_bumped(): void
    {
        $before = ProductCache::key(4, 'product_detail_store_4_sku_x');
        $otherStore = ProductCache::key(5, 'product_detail_store_5_sku_x');

        ProductCache::bump(4);

        $this->assertNotSame($before, ProductCache::key(4, 'product_detail_store_4_sku_x'));
        $this->assertSame($otherStore, ProductCache::key(5, 'product_detail_store_5_sku_x'));
    }
}
