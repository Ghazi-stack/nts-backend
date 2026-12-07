<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Models\StorePaymentMethod;
use RuntimeException;

class StripeConnectAccountResolver
{
    /**
     * Whether per-store Stripe Connect accounts are active
     * (STRIPE_CONNECT_ENABLED). When disabled, every Stripe call uses the
     * legacy platform-level account and must not send a Stripe-Account header.
     */
    public static function connectEnabled(): bool
    {
        return filter_var(
            config('services.stripe.connect.connect_enabled', false),
            FILTER_VALIDATE_BOOLEAN
        );
    }

    /**
     * Configure the legacy platform-level Stripe account (STRIPE_SECRET)
     * and return request options without a connected-account context.
     */
    public function platformOptions(): array
    {
        $platformSecret = config('services.stripe.secret');
        if (!is_string($platformSecret) || $platformSecret === '') {
            throw new RuntimeException('Stripe platform API secret is not configured.');
        }

        \Stripe\Stripe::setApiKey($platformSecret);

        return [];
    }

    /**
     * Whether a currency connection can take payments: only when Stripe
     * reports the connected account can charge in the currency (charges
     * enabled, card payments active, currency supported), in test and live
     * mode alike.
     *
     * There is no platform fallback: a connected account that cannot charge
     * makes Stripe unavailable for the currency. Payments are never created
     * on the platform account instead of the configured connected account.
     * platformFallback is kept in the result for compatibility and is always
     * false.
     *
     * @return array{available: bool, reason: ?string, platformFallback: bool}
     */
    public static function chargeability(?array $accountStatus, ?bool $livemode, string $currency): array
    {
        $evaluation = app(StripeAccountStatusService::class)->evaluate($accountStatus, strtoupper($currency));

        return [
            'available' => $evaluation['available'],
            'reason' => $evaluation['available'] ? null : $evaluation['reason'],
            'platformFallback' => false,
        ];
    }

    /**
     * Verified TEST-account states that still count as a successful,
     * configured connection: Stripe read the account, but has not enabled it
     * for charges yet (e.g. a new test account).
     */
    private const TEST_ACTIVATION_REASONS = ['charges_disabled', 'card_payments_inactive'];

    /**
     * Whether a connection is enabled and configured on connect, on a status
     * refresh and when its settings are saved. Separate from chargeability():
     * taking a payment always needs chargeability() (optionsForRequest), and
     * nothing ever falls back to the platform account.
     *
     * - The account can charge in the currency: ready (test and live).
     * - TEST connection whose account Stripe verified but has not enabled
     *   for charges yet: ready, as before the platform fallback was removed.
     *   Checkout stays unavailable with that reason until Stripe enables the
     *   account (account.updated / refresh-status update the stored status).
     * - Account not verified (status could not be read), currency not
     *   supported, or a LIVE account that cannot charge: not ready.
     *
     * @return array{ready: bool, reason: ?string}
     */
    public static function activationReadiness(?array $accountStatus, ?bool $livemode, string $currency): array
    {
        $evaluation = self::chargeability($accountStatus, $livemode, $currency);
        if ($evaluation['available']) {
            return ['ready' => true, 'reason' => null];
        }

        return [
            'ready' => $livemode === false && in_array($evaluation['reason'], self::TEST_ACTIVATION_REASONS, true),
            'reason' => $evaluation['reason'],
        ];
    }

    /**
     * A connected currency waiting for activation whose account status was
     * never recorded (Stripe could not be read during OAuth): read it once
     * (throttled, read-only) so the connection activates when the account
     * is valid. Does nothing for enabled, user-disabled or verified
     * connections, and never changes anything when Stripe cannot be read.
     *
     * @return bool true when a status was read and recorded (the caller
     *              should reload the Stripe payment method).
     */
    public function verifyAwaitingActivation(int $storeId, string $currency): bool
    {
        if (!self::connectEnabled()) {
            return false;
        }

        try {
            $currency = strtoupper(trim($currency));
            $connection = \App\Models\StoreStripeCurrencyConnection::forStore($storeId)->forCurrency($currency)->first();
            if (!$connection || !$connection->is_connected || $connection->is_enabled
                || !empty($connection->account_status) || empty($connection->stripe_account_id)
                || $connection->livemode === null) {
                return false;
            }
            $method = StorePaymentMethod::forStore($storeId)->where('method_code', 'stripe')->first();
            $lifecycle = $method?->configuration['stripeLifecycle'][$currency] ?? null;
            if (!is_array($lifecycle) || empty($lifecycle['activationPending']) || !empty($lifecycle['disabledByUser'])) {
                return false;
            }
        } catch (\Throwable $e) {
            return false;
        }

        // Records the status and runs syncActivation() for this account.
        return null !== $this->verifyUnrecordedStatus([
            'storeId' => $storeId,
            'currency' => $currency,
            'stripeAccountId' => (string) $connection->stripe_account_id,
            'environment' => $connection->livemode ? 'live' : 'sandbox',
        ]);
    }

    /**
     * Request options for an EXISTING payment that the former sandbox
     * platform fallback created on the platform's TEST account. Capture and
     * refund must reach the account that holds that payment. Never used to
     * create or look up a new payment.
     */
    public function sandboxPlatformOptions(): array
    {
        $secret = config('services.stripe.connect.sandbox.secret');
        if (!is_string($secret) || !StripePlatformKeys::secretMatches($secret, false)) {
            throw new RuntimeException('The Stripe sandbox platform secret is not configured.');
        }
        \Stripe\Stripe::setApiKey($secret);

        return [];
    }

    /**
     * A Connect-mode payment created by the former sandbox platform
     * fallback: no connected account in its snapshot and recorded as a test
     * payment. Capture and refund must use the platform test account too.
     */
    public static function isSandboxPlatformPayment(\App\Models\Payment $payment): bool
    {
        return self::connectEnabled()
            && empty($payment->stripe_account_id)
            && $payment->stripe_livemode === false
            && !empty($payment->stripe_currency);
    }

    /**
     * A connection saved without a capability snapshot (Stripe could not be
     * read at OAuth time, or it predates capability tracking) is treated as
     * unverified and never offered. Read it from Stripe once, the same
     * read-only call stripe:refresh-account-status and the account.updated
     * webhook make, and record it so later requests use the stored snapshot.
     * Attempts are throttled per account; on failure it stays unverified.
     */
    private function verifyUnrecordedStatus(array $connection): ?array
    {
        $accountId = (string) ($connection['stripeAccountId'] ?? '');
        $storeId = (int) ($connection['storeId'] ?? 0);
        $environment = (string) ($connection['environment'] ?? '');
        if ($accountId === '' || $storeId < 1 || !in_array($environment, ['sandbox', 'live'], true)) {
            return null;
        }

        $throttleKey = 'stripe_account_status_check:' . $storeId . ':' . hash('sha256', $accountId);
        if (!\Illuminate\Support\Facades\Cache::add($throttleKey, true, now()->addMinutes(5))) {
            return null;
        }

        try {
            $status = app(StripeAccountStatusService::class)->fetch($accountId, $environment);
            app(StripeCurrencyConnectionService::class)->recordAccountStatus($storeId, $accountId, $status, $environment === 'live');

            return $status;
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Stripe account status could not be verified.', [
                'store_id' => $storeId,
                'currency' => $connection['currency'] ?? null,
                'environment' => $environment,
                'exception_type' => get_class($e),
            ]);

            return null;
        }
    }

    public function optionsForRequest(
        Request $request,
        bool $requireEnabled = true,
        ?string $currency = null
    ): array {
        if (!self::connectEnabled()) {
            return $this->platformOptions();
        }

        $store = $request->attributes->get('resolved_store')
            ?? $request->attributes->get('tenant_store');

        if (!$store || empty($store->store_hash)) {
            throw new RuntimeException('Store context is missing.');
        }

        if (!$currency) {
            $tenantStoreId = app(StoreIdentity::class)->storeIdForRequest($request);
            $currency = $tenantStoreId !== null
                ? app(StripeCurrencyConnectionResolver::class)->defaultCurrency($tenantStoreId)
                : null;
        }
        if (!$currency) throw new RuntimeException('Transaction currency is required to resolve Stripe Connect.');
        $connection = app(StripeCurrencyConnectionResolver::class)
            ->resolveForRequest($request, $currency);
        if (!$connection || empty($connection['isConnected']) || empty($connection['isConfigured']) || ($requireEnabled && empty($connection['isEnabled']))) {
            throw new \App\Exceptions\StripeAccountUnavailableException(
                'Stripe is not connected and enabled for this currency.',
                'not_connected'
            );
        }
        $accountStatus = $connection['accountStatus'] ?? null;
        if (!$accountStatus) {
            $accountStatus = $this->verifyUnrecordedStatus($connection);
        }
        $evaluation = self::chargeability($accountStatus, isset($connection['livemode']) ? (bool) $connection['livemode'] : null, $currency);
        if (!$evaluation['available']) {
            throw new \App\Exceptions\StripeAccountUnavailableException(
                StripeAccountStatusService::reasonMessage($evaluation['reason'], strtoupper($currency)),
                $evaluation['reason']
            );
        }
        $environment = $connection['environment'];
        $platformSecret = config("services.stripe.connect.{$environment}.secret");
        if (!$platformSecret) {
            throw new RuntimeException("Stripe {$environment} API secret is not configured.");
        }
        // A live connection is never charged with a test secret (or the
        // reverse): the payment would be created in the wrong environment.
        if (!StripePlatformKeys::secretMatches($platformSecret, $environment === 'live')) {
            throw new \App\Exceptions\StripeAccountUnavailableException(
                'Stripe is not available for this currency.',
                StripePlatformKeys::MISMATCH
            );
        }
        \Stripe\Stripe::setApiKey($platformSecret);
        return [
            'stripe_account' => $connection['stripeAccountId'],
        ];
    }
}
