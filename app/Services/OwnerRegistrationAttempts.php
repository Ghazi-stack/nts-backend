<?php

namespace App\Services;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * Idempotency for owner registration (POST /api/dashboard/user/register,
 * userRole 1).
 *
 * A registration attempt is identified by the client's idempotency key. The
 * row is claimed with an insert on a unique index, committed on its own
 * (outside the registration transaction), so of two simultaneous requests
 * exactly one runs the registration. The other gets the saved result once
 * it is finished, or "still processing" until then.
 *
 * Without a key nothing here is used and registration works as before.
 */
class OwnerRegistrationAttempts
{
    public const TABLE = 'owner_registration_attempts';

    public const PROCESSING = 'processing';
    public const COMPLETED = 'completed';
    public const FAILED = 'failed';

    /** Keys the client may send: UUIDs and similar opaque tokens. */
    public const KEY_PATTERN = '/^[A-Za-z0-9._:-]{8,100}$/';

    /**
     * A "processing" attempt older than this is treated as abandoned (the
     * request died) and may be claimed again. Longer than any provisioning.
     */
    public const STALE_AFTER_MINUTES = 30;

    /** Response keys never saved (a replay issues a new token). */
    private const NOT_SAVED = ['token', 'expireAt'];

    /** False until the central migration has created the table. */
    public function available(): bool
    {
        return \Illuminate\Support\Facades\Schema::connection('central')->hasTable(self::TABLE);
    }

    public static function fingerprint(array $details): string
    {
        return hash('sha256', json_encode([
            'email'     => strtolower(trim((string) ($details['email'] ?? ''))),
            'userRole'  => (int) ($details['userRole'] ?? 0),
            'storeName' => trim((string) ($details['storeName'] ?? '')),
            'baseUrl'   => trim((string) ($details['base_url'] ?? '')),
        ]));
    }

    /**
     * Claims the attempt for this request.
     *
     * @return array{state: 'claimed'|'completed'|'processing'|'mismatch', attempt: ?object}
     *   claimed: this request runs the registration;
     *   completed: replay the saved result;
     *   processing: another request is running it;
     *   mismatch: the key belongs to a different registration.
     */
    public function claim(string $key, string $fingerprint): array
    {
        $central = DB::connection('central');
        $now = now();

        $inserted = $central->table(self::TABLE)->insertOrIgnore([
            'idempotency_key'     => $key,
            'request_fingerprint' => $fingerprint,
            'status'              => self::PROCESSING,
            'created_at'          => $now,
            'updated_at'          => $now,
        ]);

        if ($inserted === 1) {
            return ['state' => 'claimed', 'attempt' => $this->find($key)];
        }

        $attempt = $this->find($key);

        if (!$attempt) {
            // Inserted and removed in between: not expected; let the client retry.
            return ['state' => 'processing', 'attempt' => null];
        }

        if (!hash_equals($attempt->request_fingerprint, $fingerprint)) {
            return ['state' => 'mismatch', 'attempt' => $attempt];
        }

        if ($attempt->status === self::COMPLETED) {
            return ['state' => 'completed', 'attempt' => $attempt];
        }

        // A failed (or abandoned) attempt may run again: one request wins the
        // conditional update, any other one sees "processing".
        $reclaimed = $central->table(self::TABLE)
            ->where('id', $attempt->id)
            ->where(function ($query) {
                $query->where('status', self::FAILED)
                    ->orWhere(function ($query) {
                        $query->where('status', self::PROCESSING)
                            ->where('updated_at', '<', now()->subMinutes(self::STALE_AFTER_MINUTES));
                    });
            })
            ->update(['status' => self::PROCESSING, 'updated_at' => $now]);

        if ($reclaimed === 1) {
            return ['state' => 'claimed', 'attempt' => $this->find($key)];
        }

        return ['state' => 'processing', 'attempt' => $attempt];
    }

    /**
     * Records the outcome of a claimed attempt and returns the response
     * unchanged. 2xx: completed (result saved without the token); anything
     * else: failed, so the client can retry with the same key.
     */
    public function finish(?object $attempt, JsonResponse $response, ?int $userId = null, ?int $legacyStoreId = null): JsonResponse
    {
        if (!$attempt) {
            return $response;
        }

        $successful = $response->getStatusCode() >= 200 && $response->getStatusCode() < 300;
        $body = $successful
            ? array_diff_key((array) $response->getData(true), array_flip(self::NOT_SAVED))
            : null;

        DB::connection('central')->table(self::TABLE)
            ->where('id', $attempt->id)
            ->update([
                'status'          => $successful ? self::COMPLETED : self::FAILED,
                'user_id'         => $successful ? $userId : null,
                'legacy_store_id' => $successful ? $legacyStoreId : null,
                'response_status' => $response->getStatusCode(),
                'response_body'   => $body === null ? null : json_encode($body),
                'updated_at'      => now(),
            ]);

        return $response;
    }

    /** The saved result of a completed attempt, without token fields. */
    public function savedResponse(object $attempt): array
    {
        return (array) json_decode((string) $attempt->response_body, true);
    }

    private function find(string $key): ?object
    {
        return DB::connection('central')->table(self::TABLE)
            ->where('idempotency_key', $key)
            ->first();
    }
}
