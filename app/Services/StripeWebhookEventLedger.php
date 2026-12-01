<?php

namespace App\Services;

use App\Models\StripeWebhookEvent;
use Illuminate\Database\QueryException;

/**
 * At-most-once application of Stripe webhook events per tenant store.
 *
 * claim() returns:
 *  - 'claimed'    : this request owns the event and must process it;
 *  - 'duplicate'  : the event was already processed (respond 2xx);
 *  - 'in_progress': another delivery is processing it (respond non-2xx so
 *                   Stripe retries later).
 * A failed processing attempt must call release() so Stripe can redeliver.
 */
class StripeWebhookEventLedger
{
    public const CLAIMED = 'claimed';
    public const DUPLICATE = 'duplicate';
    public const IN_PROGRESS = 'in_progress';

    public function claim(int $storeId, object $event, string $source): string
    {
        try {
            StripeWebhookEvent::create([
                'store_id' => $storeId,
                'event_id' => (string) $event->id,
                'event_type' => (string) ($event->type ?? 'unknown'),
                'stripe_account_id' => $event->account ?? null,
                'livemode' => (bool) ($event->livemode ?? false),
                'source' => $source,
            ]);

            return self::CLAIMED;
        } catch (QueryException $exception) {
            $existing = StripeWebhookEvent::where('store_id', $storeId)
                ->where('event_id', (string) $event->id)
                ->first();

            if (!$existing) {
                throw $exception;
            }

            return $existing->processed_at !== null
                ? self::DUPLICATE
                : self::IN_PROGRESS;
        }
    }

    public function markProcessed(int $storeId, string $eventId): void
    {
        StripeWebhookEvent::where('store_id', $storeId)
            ->where('event_id', $eventId)
            ->update(['processed_at' => now(), 'updated_at' => now()]);
    }

    public function release(int $storeId, string $eventId): void
    {
        StripeWebhookEvent::where('store_id', $storeId)
            ->where('event_id', $eventId)
            ->whereNull('processed_at')
            ->delete();
    }
}
