<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Models\StorePaymentMethod;
use RuntimeException;

class StripeConnectAccountResolver
{
    public function optionsForRequest(
        Request $request,
        bool $requireEnabled = true,
        ?string $currency = null
    ): array {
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
            throw new RuntimeException('Stripe is not connected and enabled for this currency.');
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
