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
            app(StripeCurrencyConnectionService::class)->recordAccountStatus($storeId, $accountId, $status);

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
        $evaluation = app(StripeAccountStatusService::class)
            ->evaluate($accountStatus, strtoupper($currency));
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
        \Stripe\Stripe::setApiKey($platformSecret);
        return [
            'stripe_account' => $connection['stripeAccountId'],
        ];
    }
}
