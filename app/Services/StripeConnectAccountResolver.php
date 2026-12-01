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
            $centralStore = DB::connection('central')->table('stores')->where('store_hash', $store->store_hash)->first();
            $tenantStoreId = (int) ($centralStore->legacy_store_id ?? $centralStore->id ?? 0);
            $currency = app(StripeCurrencyConnectionResolver::class)->defaultCurrency($tenantStoreId);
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
        $evaluation = app(StripeAccountStatusService::class)
            ->evaluate($connection['accountStatus'] ?? null, strtoupper($currency));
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
