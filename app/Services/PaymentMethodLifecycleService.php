<?php

namespace App\Services;

use App\Models\StorePaymentMethod;
use App\Models\StorePaymentMethodProvider;
use App\Models\StoreStripeCurrencyConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * One disable lifecycle for every payment method.
 *
 * An explicit disable removes the method's active configuration and
 * credentials so nothing stale can be offered or reused. The method can
 * then be configured again from scratch (PaymentSettingsService save rules).
 *
 * - Scope: with a currency, only that currency; without one, the whole
 *   method. Store IDs are tenant store IDs (stores.legacy_store_id).
 * - Provider handlers: Stripe (connections + OAuth credentials), wallets
 *   (provider selections) and the default handler (offline methods, PayPal
 *   and other providers: configuration + credentials).
 * - Never touched: orders, payments and their account snapshots, refunds,
 *   webhook event history.
 * - Retryable: provider revocation runs before local records are removed
 *   for each step, so a failed Stripe call leaves the method disabled and a
 *   repeated disable finishes the cleanup.
 */
class PaymentMethodLifecycleService
{
    private const WALLETS = ['apple_pay', 'google_pay'];

    public function __construct(
        private PaymentSettingsService $paymentSettings,
        private StripeCurrencyConnectionService $stripeConnections,
        private StripeCurrencyConnectionResolver $stripeResolver
    ) {}

    public function disable(int $storeId, string $methodCode, ?string $currency = null): StorePaymentMethod
    {
        $currency = $currency !== null ? strtoupper(trim($currency)) : null;
        $method = StorePaymentMethod::forStore($storeId)->where('method_code', $methodCode)->first();
        if (!$method) {
            throw new RuntimeException('Payment method not found.');
        }

        $result = match (true) {
            $methodCode === 'stripe' => $this->disableStripe($storeId, $currency),
            in_array($methodCode, self::WALLETS, true) => $this->disableWallet($storeId, $methodCode, $currency),
            default => $this->disableDefault($storeId, $methodCode, $currency),
        };

        Log::info('Payment method disabled.', [
            'store_id' => $storeId,
            'method_code' => $methodCode,
            'currency' => $currency,
        ]);

        return $result;
    }

    /**
     * Offline methods, PayPal and other providers. One currency: that
     * currency's settings are cleared (store-level credentials stay with
     * the other currencies). Whole method: configuration and credentials.
     */
    private function disableDefault(int $storeId, string $methodCode, ?string $currency): StorePaymentMethod
    {
        return $currency !== null
            ? $this->paymentSettings->disableCurrency($storeId, $methodCode, $currency)
            : $this->paymentSettings->disableMethod($storeId, $methodCode);
    }

    /** Wallets: the method's own settings plus its provider selections. */
    private function disableWallet(int $storeId, string $methodCode, ?string $currency): StorePaymentMethod
    {
        $method = $this->disableDefault($storeId, $methodCode, $currency);

        if ($currency === null) {
            StorePaymentMethodProvider::forStore($storeId)
                ->where('method_code', $methodCode)
                ->update(['is_enabled' => false, 'configuration' => null]);
        }

        return $method;
    }

    /**
     * Stripe. One currency: its settings, its connection (tenant row and
     * central record, revoked at Stripe) and, for the currency the
     * store-level OAuth credentials serve, those credentials. Whole method:
     * every currency connection, the store-level account, all settings, and
     * the wallets' Stripe provider selections.
     */
    private function disableStripe(int $storeId, ?string $currency): StorePaymentMethod
    {
        if ($currency !== null) {
            $method = $this->paymentSettings->disableCurrency($storeId, 'stripe', $currency);

            // The default currency can still resolve through legacy store-level
            // credentials even when a stale or inactive currency row existed.
            // Always clear that fallback after disabling the default currency;
            // this is idempotent when disconnect() already removed it.
            if ($this->stripeResolver->defaultCurrency($storeId) === $currency) {
                $this->stripeConnections->revokeStoreLevelAccount($storeId);
            }

            return $method->fresh();
        }

        foreach (StoreStripeCurrencyConnection::forStore($storeId)->pluck('currency') as $connectionCurrency) {
            $this->stripeConnections->disconnect($storeId, (string) $connectionCurrency);
        }
        $this->stripeConnections->revokeStoreLevelAccount($storeId);

        // Any central record left for this store (e.g. a half-finished
        // earlier cleanup) is closed too.
        DB::connection('central')->table('stripe_currency_accounts')->where('store_id', $storeId)->delete();

        // Clears configuration, credentials and flags, and the wallets'
        // Stripe provider selections.
        $this->paymentSettings->disconnectStripeAccount($storeId);

        return StorePaymentMethod::forStore($storeId)->where('method_code', 'stripe')->firstOrFail();
    }
}
