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
    public function storeFrontBaseUrl(int $storeId): string
    {
        $store = app(StoreIdentity::class)->storeForStoreId($storeId);
        $baseUrl = is_object($store) ? trim((string) ($store->base_url ?? '')) : '';

        if ($baseUrl === '') {
            // Existing default kept for stores without a configured URL.
            \Illuminate\Support\Facades\Log::warning('Draft quote URL: store has no storefront base URL; using the default.', [
                'store_id' => $storeId,
            ]);

            return 'https://staging.sparemicro.com';
        }

        return rtrim($baseUrl, '/');
    }

    public function makeDraftQuoteUrl(Order $order, $user, int $storeId): string
    {
        $baseUrl = $this->storeFrontBaseUrl($storeId);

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
