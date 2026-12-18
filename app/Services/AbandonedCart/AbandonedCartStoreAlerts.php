<?php

namespace App\Services\AbandonedCart;

use App\Mail\TransactionalTemplatedMail;
use App\Models\AbandonedCartEmailLog;
use App\Models\AbandonedCartEvent;
use App\Models\StoreSetting;
use App\Support\GuestSession;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * The store alerts of Settings > Miscellaneous, as in BigCommerce:
 *
 * - Abandoned Cart Emails ("Email me when a shopper abandons their cart"):
 *   every time a cart is abandoned ("Email me every time a cart is
 *   abandoned"), or once every N abandoned carts ("Email me after N carts
 *   are abandoned"). Sent to the Administrator's Email.
 * - Converted Cart Emails ("Email me when an abandoned cart is saved and
 *   results in an order"): when a shopper sent an abandoned cart saver
 *   email places an order. Sent to "Send Emails To", else the
 *   Administrator's Email.
 *
 * A cart counts as abandoned once it has been inactive for an hour (the
 * shortest abandoned cart saver delay). Each abandonment is recorded once
 * in abandoned_cart_events. Runs with cart:send-abandoned-reminders, on the
 * connected tenant; independent of the abandoned cart saver email switch.
 */
class AbandonedCartStoreAlerts
{
    public const ABANDONED_AFTER_MINUTES = 60;
    /** Abandonments older than this when first seen are not recorded. */
    public const LOOKBACK_HOURS = 48;
    /** A saver email counts towards an order placed within this many days. */
    public const CONVERSION_DAYS = 30;
    /** At most this many single "cart abandoned" alerts per run. */
    public const MAX_ALERTS_PER_RUN = 50;

    public function __construct(private AbandonedCartEmailScheduler $scheduler) {}

    /** @return array{recorded: int, abandonedAlerts: int, converted: int} */
    public function run(int $storeId, ?Carbon $now = null): array
    {
        $now = ($now ?? now())->copy();
        $settings = $this->settings($storeId);
        $result = ['recorded' => 0, 'abandonedAlerts' => 0, 'converted' => 0];

        $result['recorded'] = $this->recordAbandonments($storeId, $now, (bool) $settings['enableAbandonedCartEmails']);

        if ($settings['enableAbandonedCartEmails']) {
            $result['abandonedAlerts'] = $this->sendAbandonedAlerts($storeId, $settings);
        }

        $result['converted'] = $this->recordConversions($storeId, $now, $settings);

        return $result;
    }

    /**
     * Records each newly abandoned cart once. With the alert off, the row is
     * marked notified so that turning it on later never sends old carts.
     */
    private function recordAbandonments(int $storeId, Carbon $now, bool $alertsOn): int
    {
        $recorded = 0;

        foreach ($this->scheduler->shoppers($storeId, $now->copy()->subHours(self::LOOKBACK_HOURS)) as $shopper) {
            $inactive = (int) floor($shopper['lastActivity']->diffInMinutes($now, false));
            if ($inactive < self::ABANDONED_AFTER_MINUTES) {
                continue;
            }

            $exists = AbandonedCartEvent::where('store_id', $storeId)
                ->where('shopper_key', $shopper['key'])
                ->where('cart_activity_at', $shopper['lastActivity'])
                ->exists();
            if ($exists) {
                continue;
            }

            $carts = $this->scheduler->cartRows($storeId, $shopper['userId'], $shopper['sessionId']);
            if ($carts->isEmpty()) {
                continue;
            }
            $context = AbandonedCartEmailContext::forCart($storeId, $carts, '', '', null, '');
            $recipient = $this->scheduler->recipient($storeId, $shopper, false);

            try {
                AbandonedCartEvent::create([
                    'store_id'         => $storeId,
                    'shopper_key'      => $shopper['key'],
                    'user_id'          => $shopper['userId'],
                    'session_id'       => $shopper['sessionId'],
                    'email'            => $recipient['email'] ?? null,
                    'cart_activity_at' => $shopper['lastActivity'],
                    'item_count'       => (int) ($context['cart']['itemCount'] ?? 0),
                    'subtotal'         => (string) ($context['cart']['subtotal'] ?? ''),
                    'notified_at'      => $alertsOn ? null : $now,
                ]);
                $recorded++;
            } catch (UniqueConstraintViolationException $e) {
                // Recorded by an overlapping run.
            }
        }

        return $recorded;
    }

    private function sendAbandonedAlerts(int $storeId, array $settings): int
    {
        $to = $this->recipient($settings['administratorEmail']);
        if ($to === null) {
            return 0;
        }

        $pending = AbandonedCartEvent::where('store_id', $storeId)
            ->whereNull('notified_at')
            ->orderBy('id');

        $sent = 0;

        if ($settings['emailEveryAbandonedCart']) {
            foreach ($pending->limit(self::MAX_ALERTS_PER_RUN)->get() as $event) {
                if ($this->claim(collect([$event]))) {
                    $this->mail($storeId, $to, 'A cart was abandoned at {store}', 'A shopper abandoned their cart.', collect([$event]));
                    $sent++;
                }
            }

            return $sent;
        }

        // "Email me after N carts are abandoned": one alert per N carts.
        $threshold = max(1, (int) $settings['abandonedCartThreshold']);
        while ($sent < self::MAX_ALERTS_PER_RUN) {
            $batch = (clone $pending)->limit($threshold)->get();
            if ($batch->count() < $threshold || !$this->claim($batch)) {
                break;
            }
            $this->mail($storeId, $to, $threshold . ' carts were abandoned at {store}', $threshold . ' shoppers abandoned their carts.', $batch);
            $sent++;
        }

        return $sent;
    }

    /**
     * An abandonment converted: a saver email was sent for it, and the
     * shopper placed an order after it (within CONVERSION_DAYS).
     */
    private function recordConversions(int $storeId, Carbon $now, array $settings): int
    {
        $abandonments = AbandonedCartEmailLog::where('store_id', $storeId)
            ->where('status', AbandonedCartEmailLog::STATUS_SENT)
            ->where('sent_at', '>=', $now->copy()->subDays(self::CONVERSION_DAYS))
            // Latest first: an order converts the shopper's latest abandonment.
            ->orderByDesc('sent_at')
            ->get()
            ->groupBy(fn ($log) => $log->shopper_key . '|' . $log->cart_activity_at?->format('Y-m-d H:i:s'));

        $converted = 0;

        foreach ($abandonments as $logs) {
            $first = $logs->first();

            $event = AbandonedCartEvent::where('store_id', $storeId)
                ->where('shopper_key', $first->shopper_key)
                ->where('cart_activity_at', $first->cart_activity_at)
                ->first();
            if ($event?->converted_at) {
                continue;
            }

            $order = DB::connection('tenant')->table('orders')
                ->where('store_id', $storeId)
                ->where('created_at', '>=', $first->sent_at)
                ->whereNull('deleted_at')
                ->where(fn ($q) => $q->where('is_draft', 0)->orWhereNull('is_draft'))
                ->when(
                    $first->user_id,
                    fn ($q) => $q->where('user_id', $first->user_id),
                    fn ($q) => $q->whereIn('session_id', GuestSession::spellings((string) $first->session_id))
                )
                ->orderBy('created_at')
                ->first(['id', 'order_number', 'total_amount', 'currency_symbol', 'created_at']);
            if (!$order) {
                continue;
            }

            // One order converts one abandonment (an earlier abandonment of
            // the same shopper does not count the same order again).
            $orderUsed = AbandonedCartEvent::where('store_id', $storeId)
                ->where('converted_order_id', $order->id)
                ->exists();
            if ($orderUsed) {
                continue;
            }

            $event ??= AbandonedCartEvent::firstOrCreate(
                ['store_id' => $storeId, 'shopper_key' => $first->shopper_key, 'cart_activity_at' => $first->cart_activity_at],
                ['user_id' => $first->user_id, 'session_id' => $first->session_id, 'email' => $first->email, 'notified_at' => $now]
            );

            // Claim it, so overlapping runs alert once.
            $claimed = AbandonedCartEvent::where('id', $event->id)->whereNull('converted_at')
                ->update(['converted_at' => $now, 'converted_order_id' => $order->id, 'updated_at' => $now]);
            if (!$claimed) {
                continue;
            }
            $converted++;

            if ($settings['enableConvertedCartEmails']) {
                $to = $this->recipient($settings['convertedCartRecipient']) ?? $this->recipient($settings['administratorEmail']);
                if ($to !== null) {
                    $event->refresh();
                    $total = trim(($order->currency_symbol ?: '$') . number_format((float) $order->total_amount, 2));
                    $this->mail(
                        $storeId,
                        $to,
                        'An abandoned cart was converted at {store}',
                        sprintf(
                            'A shopper who was sent an abandoned cart saver email placed order #%s (%s).',
                            e((string) ($order->order_number ?: $order->id)),
                            e($total)
                        ),
                        collect([$event])
                    );
                }
            }
        }

        return $converted;
    }

    /** Marks the events notified; false when another run already did. */
    private function claim(Collection $events): bool
    {
        $ids = $events->pluck('id')->all();
        $updated = AbandonedCartEvent::whereIn('id', $ids)->whereNull('notified_at')->update(['notified_at' => now()]);

        return $updated === count($ids);
    }

    private function mail(int $storeId, string $to, string $subject, string $intro, Collection $events): void
    {
        $store = AbandonedCartEmailContext::store($storeId);
        $storeName = (string) $store['name'];
        $subject = str_replace('{store}', $storeName, $subject);

        $rows = '';
        $lines = [];
        foreach ($events as $event) {
            $shopper = $event->email ?: ($event->user_id ? 'Customer #' . $event->user_id : 'Guest (no email)');
            $when = $event->cart_activity_at?->format('M j, Y g:i A') . ' UTC';
            $rows .= '<tr><td style="padding:6px 8px;border-bottom:1px solid #eee">' . e($shopper) . '</td>'
                . '<td style="padding:6px 8px;border-bottom:1px solid #eee">' . (int) $event->item_count . '</td>'
                . '<td style="padding:6px 8px;border-bottom:1px solid #eee">' . e((string) $event->subtotal) . '</td>'
                . '<td style="padding:6px 8px;border-bottom:1px solid #eee">' . e($when) . '</td></tr>';
            $lines[] = sprintf('- %s: %d item(s), %s, last active %s', $shopper, (int) $event->item_count, (string) $event->subtotal, $when);
        }

        $html = '<!DOCTYPE html><html><body style="font-family:Arial,sans-serif;color:#333;font-size:14px">'
            . '<h2 style="font-size:18px">' . e($subject) . '</h2>'
            . '<p>' . $intro . '</p>'
            . '<table cellpadding="0" cellspacing="0" style="border-collapse:collapse;width:100%;max-width:640px">'
            . '<tr style="text-align:left"><th style="padding:6px 8px">Shopper</th><th style="padding:6px 8px">Items</th>'
            . '<th style="padding:6px 8px">Subtotal</th><th style="padding:6px 8px">Last active</th></tr>'
            . $rows . '</table>'
            . '<p style="color:#777;font-size:12px">Settings &gt; Miscellaneous controls these alerts.</p>'
            . '</body></html>';
        $text = $subject . "\n\n" . html_entity_decode(strip_tags($intro), ENT_QUOTES, 'UTF-8') . "\n\n" . implode("\n", $lines);

        try {
            Mail::to($to)->send(new TransactionalTemplatedMail($subject, $html, $text, [], storeId: $storeId));
        } catch (\Throwable $e) {
            Log::warning('Abandoned cart store alert could not be sent.', ['store_id' => $storeId, 'error' => $e->getMessage()]);
        }
    }

    private function recipient(mixed $value): ?string
    {
        foreach (preg_split('/[,;\s]+/', (string) $value) ?: [] as $email) {
            if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                return $email;
            }
        }

        return null;
    }

    /** Settings > Miscellaneous values these alerts use, with BigCommerce's defaults. */
    private function settings(int $storeId): array
    {
        $misc = [];
        try {
            $value = StoreSetting::where('store_id', $storeId)->value('miscellaneous');
            $misc = is_array($value) ? $value : (json_decode((string) $value, true) ?: []);
        } catch (\Throwable $e) {
            // No settings: defaults.
        }

        $flag = fn (string $key, bool $default) => array_key_exists($key, $misc)
            ? (filter_var($misc[$key], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $default)
            : $default;

        return [
            'enableAbandonedCartEmails' => $flag('enableAbandonedCartEmails', false),
            'emailEveryAbandonedCart'   => $flag('emailEveryAbandonedCart', false),
            'abandonedCartThreshold'    => is_numeric($misc['abandonedCartThreshold'] ?? null) ? (int) $misc['abandonedCartThreshold'] : 10,
            'enableConvertedCartEmails' => $flag('enableConvertedCartEmails', false),
            'convertedCartRecipient'    => (string) ($misc['convertedCartRecipient'] ?? ''),
            'administratorEmail'        => (string) ($misc['administratorEmail'] ?? ''),
        ];
    }
}
