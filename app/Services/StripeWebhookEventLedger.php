<?php

namespace App\Services;

use App\Models\StripeWebhookEvent;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * At-most-once application of Stripe webhook events per tenant store.
 *
 * claim() returns:
 *  - 'claimed'    : this request owns the event and must process it;
 *  - 'duplicate'  : the event was already processed (respond 2xx);
 *  - 'in_progress': another delivery is processing it (respond non-2xx so
 *                   Stripe retries later).
 * A failed processing attempt must call release() so Stripe can redeliver.
 * MySQL deliveries hold a connection-scoped advisory lock while processing.
 * A crashed connection releases that lock, allowing the next delivery to
 * fence and recover the unprocessed row without taking over a live handler.
 * Other drivers retain the time-based stale-claim fallback.
 */
class StripeWebhookEventLedger
{
    public const CLAIMED = 'claimed';
    public const DUPLICATE = 'duplicate';
    public const IN_PROGRESS = 'in_progress';

    /** Fallback lease for non-MySQL test/development drivers. */
    public const STALE_CLAIM_MINUTES = 60;

    /** @var array<string, string> claim token owned by this request instance */
    private array $claimTokens = [];

    /** @var array<string, string> MySQL advisory locks held through processing */
    private array $processingLocks = [];

    /** Prevent MySQL's re-entrant GET_LOCK behavior across service instances in one PHP process. */
    private static array $localProcessingLocks = [];

    public function claim(int $storeId, object $event, string $source): string
    {
        $key = $this->key($storeId, (string) $event->id);
        if (!$this->acquireProcessingLock($key)) {
            return self::IN_PROGRESS;
        }
        $token = (string) Str::uuid();
        try {
            StripeWebhookEvent::create([
                'store_id' => $storeId,
                'event_id' => (string) $event->id,
                'event_type' => (string) ($event->type ?? 'unknown'),
                'stripe_account_id' => $event->account ?? null,
                'livemode' => (bool) ($event->livemode ?? false),
                'source' => $source,
                'claim_token' => $token,
            ]);

            $this->claimTokens[$key] = $token;
            return self::CLAIMED;
        } catch (QueryException $exception) {
            $existing = StripeWebhookEvent::where('store_id', $storeId)
                ->where('event_id', (string) $event->id)
                ->first();

            if (!$existing) {
                $this->releaseProcessingLock($key);
                throw $exception;
            }

            if ($existing->processed_at !== null) {
                $this->releaseProcessingLock($key);
                return self::DUPLICATE;
            }

            // A long-expired claim is recoverable. The random fencing token
            // ensures the previous handler can no longer mark or release the
            // recovered claim after ownership changes.
            $stale = $existing->updated_at === null
                || $existing->updated_at->lte(now()->subMinutes(self::STALE_CLAIM_MINUTES));

            if ($stale) {
                $takenOver = StripeWebhookEvent::where('id', $existing->id)
                    ->whereNull('processed_at')
                    ->where(function ($query) use ($existing) {
                        $existing->updated_at === null
                            ? $query->whereNull('updated_at')
                            : $query->where('updated_at', $existing->getRawOriginal('updated_at'));
                    })
                ->update(['claim_token' => $token, 'updated_at' => now()]);

                if ($takenOver === 1) {
                    $this->claimTokens[$key] = $token;
                    return self::CLAIMED;
                }
            }

            $this->releaseProcessingLock($key);
            return self::IN_PROGRESS;
        } catch (\Throwable $exception) {
            $this->releaseProcessingLock($key);
            throw $exception;
        }
    }

    public function ownsClaim(int $storeId, string $eventId): bool
    {
        $token = $this->claimTokens[$this->key($storeId, $eventId)] ?? null;
        return $token !== null && StripeWebhookEvent::where('store_id', $storeId)
            ->where('event_id', $eventId)
            ->where('claim_token', $token)
            ->whereNull('processed_at')
            ->exists();
    }

    public function markProcessed(int $storeId, string $eventId): bool
    {
        $token = $this->claimTokens[$this->key($storeId, $eventId)] ?? null;
        if ($token === null) {
            return false;
        }

        $updated = StripeWebhookEvent::where('store_id', $storeId)
            ->where('event_id', $eventId)
            ->where('claim_token', $token)
            ->whereNull('processed_at')
            ->update(['processed_at' => now(), 'updated_at' => now()]);
        unset($this->claimTokens[$this->key($storeId, $eventId)]);
        $this->releaseProcessingLock($this->key($storeId, $eventId));
        return $updated === 1;
    }

    public function release(int $storeId, string $eventId): bool
    {
        $token = $this->claimTokens[$this->key($storeId, $eventId)] ?? null;
        if ($token === null) {
            return false;
        }

        $deleted = StripeWebhookEvent::where('store_id', $storeId)
            ->where('event_id', $eventId)
            ->where('claim_token', $token)
            ->whereNull('processed_at')
            ->delete();
        unset($this->claimTokens[$this->key($storeId, $eventId)]);
        $this->releaseProcessingLock($this->key($storeId, $eventId));
        return $deleted === 1;
    }

    private function acquireProcessingLock(string $key): bool
    {
        if (DB::connection('tenant')->getDriverName() !== 'mysql') {
            return true;
        }

        if (isset(self::$localProcessingLocks[$key])) {
            return false;
        }

        $lockName = 'stripe-webhook:' . substr(hash('sha256', $key), 0, 48);
        $result = DB::connection('tenant')->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$lockName]);
        if ((int) ($result->acquired ?? 0) !== 1) {
            return false;
        }

        $this->processingLocks[$key] = $lockName;
        self::$localProcessingLocks[$key] = true;
        return true;
    }

    private function releaseProcessingLock(string $key): void
    {
        $lockName = $this->processingLocks[$key] ?? null;
        unset($this->processingLocks[$key]);
        unset(self::$localProcessingLocks[$key]);
        if ($lockName === null || DB::connection('tenant')->getDriverName() !== 'mysql') {
            return;
        }

        try {
            DB::connection('tenant')->selectOne('SELECT RELEASE_LOCK(?) AS released', [$lockName]);
        } catch (\Throwable $exception) {
            Log::warning('Stripe webhook processing lock release failed; connection teardown will release it.', [
                'exception' => get_class($exception),
            ]);
        }
    }

    private function key(int $storeId, string $eventId): string
    {
        return $storeId . ':' . $eventId;
    }
}
