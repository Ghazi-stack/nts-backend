<?php

namespace App\Services;

use App\Models\Order;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

class DraftQuoteService
{
    /**
     * Storefront base URL of a store. $storeId is the operational store ID
     * (central stores.legacy_store_id, as current_store_id() returns), so
     * the store is resolved by legacy_store_id, never by central stores.id:
     * the two differ, and stores.id of one store can be another store's
     * legacy_store_id.
     */
    /** Previous default, kept outside production only. */
    private const NON_PRODUCTION_DEFAULT_URL = 'https://staging.sparemicro.com';

    /**
     * Storefront base URL of a store. $storeId is the operational store ID
     * (central stores.legacy_store_id, as current_store_id() returns), so
     * the store is resolved by legacy_store_id, never by central stores.id:
     * the two differ, and stores.id of one store can be another store's
     * legacy_store_id.
     *
     * When the store's own URL cannot be resolved: the configured
     * services.draft_quote.fallback_url (DRAFT_QUOTE_FALLBACK_URL); else, in
     * production, null (no link rather than one on a foreign domain); else
     * the previous staging default.
     */
    public function storeFrontBaseUrl(int $storeId): ?string
    {
        $store = app(StoreIdentity::class)->storeForStoreId($storeId);
        $baseUrl = is_object($store) ? trim((string) ($store->base_url ?? '')) : '';

        if ($baseUrl !== '') {
            return rtrim($baseUrl, '/');
        }

        $fallback = trim((string) config('services.draft_quote.fallback_url', ''));
        if ($fallback === '' && !app()->environment('production')) {
            $fallback = self::NON_PRODUCTION_DEFAULT_URL;
        }

        if ($fallback === '') {
            \Illuminate\Support\Facades\Log::error('Draft quote URL: the store\'s storefront URL could not be resolved and no fallback is configured; no link generated.', [
                'store_id' => $storeId,
            ]);

            return null;
        }

        \Illuminate\Support\Facades\Log::warning('Draft quote URL: the store\'s storefront URL could not be resolved; using the fallback URL.', [
            'store_id' => $storeId,
            'fallback' => $fallback,
        ]);

        return rtrim($fallback, '/');
    }

    /**
     * The draft's saved-quote link, or null when no storefront URL can be
     * resolved for the store (see storeFrontBaseUrl()). The token format and
     * encryption are unchanged.
     */
    public function makeDraftQuoteUrl(Order $order, $user, int $storeId): ?string
    {
        $baseUrl = $this->storeFrontBaseUrl($storeId);
        if ($baseUrl === null) {
            return null;
        }

        $payload = [
            'iss'      => $baseUrl,
            'iat'      => time(),
            'exp'      => time() + (60 * 60 * 24 * 30),
            'jti'      => (string) Str::uuid(),
            'store_id' => $storeId,
            'order_id' => $order->id,
            'user_id'  => $user?->id,
            'email'    => $user?->email ?? $order->customer?->email,
            'domain'   => [
                'cart' => [
                    'id' => (string) Str::uuid(),
                ],
            ],
        ];

        $token = rtrim(strtr(base64_encode(Crypt::encryptString(json_encode($payload))), '+/', '-_'), '=');

        return $baseUrl
            . '/cart?action=loadSavedQuote&quoteToken='
            . $token;
    }

    public function decode(string $token): array
    {
        $token = strtr($token, '-_', '+/');
        $pad   = strlen($token) % 4;
        if ($pad) {
            $token .= str_repeat('=', 4 - $pad);
        }

        $json    = Crypt::decryptString(base64_decode($token));
        $payload = json_decode($json, true);

        if (!is_array($payload) || ($payload['exp'] ?? 0) < time()) {
            throw new \RuntimeException('Quote link expired or invalid');
        }

        return $payload;
    }
}
