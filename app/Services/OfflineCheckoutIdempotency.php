<?php

namespace App\Services;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Duplicate protection for offline storefront checkouts (cash on delivery,
 * bank deposit, ...), which have no gateway payment to deduplicate on.
 *
 * A checkout claims a row in checkout_idempotency_keys inside its own
 * transaction. The scope is the shopper plus:
 *  - the client's Idempotency-Key header (or body checkout_id): the same key
 *    always returns the same order;
 *  - without a key, the checkout content itself, for a short window only, so
 *    a double submit or network retry is caught but the same cart can be
 *    ordered again later.
 * A second request with the same scope waits on the unique index while the
 * first is in progress, then sees its committed order (or takes the claim if
 * the first failed and rolled back).
 */
class OfflineCheckoutIdempotency
{
    /** How long a checkout without Idempotency-Key counts as a retry. */
    public const FINGERPRINT_WINDOW_SECONDS = 120;

    public const KIND_CLIENT = 'client';
    public const KIND_FINGERPRINT = 'fingerprint';

    private const TABLE = 'checkout_idempotency_keys';

    /** sha256 of what was ordered: products, shipping, payment, amount, contact. */
    public static function requestHash(array $parts): string
    {
        return hash('sha256', json_encode(self::sortKeys($parts)));
    }

    /**
     * @return array{kind: string, scopeKey: string}
     */
    public function scope(Request $request, ?int $userId, string $email, ?string $sessionId, string $requestHash): array
    {
        $owner = $userId
            ? 'u' . $userId
            : 's' . (string) $sessionId . '|e' . strtolower(trim($email));
        $clientKey = trim((string) ($request->header('Idempotency-Key') ?: $request->input('checkout_id', '')));

        if ($clientKey !== '') {
            return ['kind' => self::KIND_CLIENT, 'scopeKey' => hash('sha256', 'client|' . $owner . '|' . $clientKey)];
        }

        return ['kind' => self::KIND_FINGERPRINT, 'scopeKey' => hash('sha256', 'fingerprint|' . $owner . '|' . $requestHash)];
    }

    /**
     * Scope of a dashboard order paid without a gateway (manual payment,
     * bank deposit, cash on delivery, ...): the staff user plus the
     * Idempotency-Key header, or else the order content for a short window.
     * Separate from storefront scopes (different owner prefix).
     *
     * @return array{kind: string, scopeKey: string}
     */
    public function dashboardScope(Request $request, int $staffUserId, string $requestHash): array
    {
        $owner = 'dashboard|u' . $staffUserId;
        $clientKey = trim((string) $request->header('Idempotency-Key'));

        if ($clientKey !== '') {
            return ['kind' => self::KIND_CLIENT, 'scopeKey' => hash('sha256', 'client|' . $owner . '|' . $clientKey)];
        }

        return ['kind' => self::KIND_FINGERPRINT, 'scopeKey' => hash('sha256', 'fingerprint|' . $owner . '|' . $requestHash)];
    }

    /** Forget an expired no-key claim so the same cart can be ordered again. */
    public function releaseExpired(int $storeId, array $scope): void
    {
        if ($scope['kind'] !== self::KIND_FINGERPRINT) {
            return;
        }

        DB::connection('tenant')->table(self::TABLE)
            ->where('store_id', $storeId)
            ->where('scope_key', $scope['scopeKey'])
            ->where('kind', self::KIND_FINGERPRINT)
            ->where('created_at', '<', now()->subSeconds(self::FINGERPRINT_WINDOW_SECONDS))
            ->delete();
    }

    /**
     * Take the claim inside the caller's open transaction.
     *
     * @return bool false when another checkout with this scope has already
     *              committed (read it with existing() after rolling back)
     */
    public function claim(int $storeId, array $scope, string $requestHash): bool
    {
        try {
            DB::connection('tenant')->table(self::TABLE)->insert([
                'store_id' => $storeId,
                'scope_key' => $scope['scopeKey'],
                'kind' => $scope['kind'],
                'request_hash' => $requestHash,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            return false;
        }

        return true;
    }

    /** Record the placed orders on the claim (same transaction as the orders). */
    public function complete(int $storeId, array $scope, array $orderIds, ?string $orderNumber): void
    {
        DB::connection('tenant')->table(self::TABLE)
            ->where('store_id', $storeId)
            ->where('scope_key', $scope['scopeKey'])
            ->update([
                'order_ids' => json_encode(array_values(array_map('intval', $orderIds))),
                'order_number' => $orderNumber,
                'updated_at' => now(),
            ]);
    }

    public function existing(int $storeId, array $scope): ?object
    {
        return DB::connection('tenant')->table(self::TABLE)
            ->where('store_id', $storeId)
            ->where('scope_key', $scope['scopeKey'])
            ->first();
    }

    private static function sortKeys(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (!array_is_list($value)) {
            ksort($value);
        }

        return array_map([self::class, 'sortKeys'], $value);
    }
}
