<?php

namespace App\Services\AbandonedCart;

use App\Jobs\SendAbandonedCartSaverEmailJob;
use App\Models\AbandonedCartEmailLog;
use App\Models\AbandonedCartEmailTemplate;
use App\Models\AbandonedCartGuestEmail;
use App\Models\Cart;
use App\Models\CheckoutFormData;
use App\Models\Customer;
use App\Models\User;
use App\Support\GuestSession;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Finds abandoned carts of the connected tenant store and queues the
 * abandoned cart saver email that is due for each.
 *
 * - A shopper's cart is their normal cart rows (not draft/quote carts):
 *   a logged-in customer's rows (user_id), or a guest's rows (session_id)
 *   when the guest entered an email at checkout.
 * - Its last activity is the newest updated_at of those rows; adding,
 *   changing or removing items moves it, and starts a new abandonment.
 * - An enabled template is due once the cart has been inactive for its
 *   "Send in" delay. Only the latest due template is sent, once per
 *   abandonment, and only within GRACE_HOURS of its delay, so a cart
 *   abandoned long before (or a scheduler outage) never sends a burst.
 * - Nothing is sent when the store switch is off, the shopper placed an
 *   order since, the shopper clicked a previous email's link and "Stop
 *   sending when the shopper clicks Complete Order" is on, or consent is
 *   required (Settings > Miscellaneous > Require Consent) and not given.
 */
class AbandonedCartEmailScheduler
{
    public const GRACE_HOURS = 24;

    /** Columns of the previous fixed reminders => their delay in hours. */
    private const LEGACY_COLUMNS = [
        'email_1hr_sent_at'  => 1,
        'email_24hr_sent_at' => 24,
        'email_48hr_sent_at' => 48,
    ];

    /** @var array<string, bool> */
    private array $cartColumns = [];

    public function __construct(private AbandonedCartEmailService $service) {}

    /**
     * @return array{queued: int, skipped: int}
     */
    public function queueDueEmails(string $storeHash, int $storeId, ?Carbon $now = null): array
    {
        $now = ($now ?? now())->copy();
        $result = ['queued' => 0, 'skipped' => 0];

        $setting = $this->service->settings($storeId);
        if (!$setting->enabled) {
            return $result;
        }

        $templates = $this->service->sortBySendIn(
            AbandonedCartEmailTemplate::ofStore($storeId)->where('enabled', true)->get()
        );
        if ($templates->isEmpty()) {
            return $result;
        }

        $minHours = $templates->first()->sendInHours();
        $maxHours = $templates->last()->sendInHours();
        $requireConsent = (bool) $this->service->miscellaneous($storeId, 'requireMarketingConsent', false);
        $stopOnClick = (bool) $this->service->miscellaneous($storeId, 'stopEmailOnCompleteOrder', true);

        foreach ($this->shoppers($storeId, $now->copy()->subHours($maxHours + self::GRACE_HOURS)) as $shopper) {
            $inactiveMinutes = (int) floor($shopper['lastActivity']->diffInMinutes($now, false));
            if ($inactiveMinutes < $minHours * 60) {
                continue;
            }

            $due = $this->dueTemplate($templates, $inactiveMinutes);
            if (!$due) {
                continue;
            }

            try {
                if ($this->queueFor($storeHash, $storeId, $shopper, $due, $templates, $requireConsent, $stopOnClick)) {
                    $result['queued']++;
                } else {
                    $result['skipped']++;
                }
            } catch (\Throwable $e) {
                $result['skipped']++;
                report($e);
            }
        }

        return $result;
    }

    /** The latest template whose delay has passed and is still within its grace window. */
    public function dueTemplate(Collection $templates, int $inactiveMinutes): ?AbandonedCartEmailTemplate
    {
        $due = null;

        foreach ($templates as $template) {
            if ($template->sendInHours() * 60 <= $inactiveMinutes) {
                $due = $template;
            }
        }

        if ($due && $inactiveMinutes >= ($due->sendInHours() + self::GRACE_HOURS) * 60) {
            return null;
        }

        return $due;
    }

    /**
     * Shoppers whose cart changed since $since, with their last activity.
     *
     * @return array<string, array{key: string, userId: ?int, sessionId: ?string, lastActivity: Carbon}>
     */
    public function shoppers(int $storeId, Carbon $since): array
    {
        // Emails sent by the previous fixed 1hr / 24hr / 48hr reminders
        // (carts.email_*_sent_at), so a shopper mid-sequence at the switch
        // is not sent the same stage again.
        $legacy = '';
        foreach (self::LEGACY_COLUMNS as $column => $hours) {
            if ($this->hasCartColumn($column)) {
                $legacy .= ", MAX({$column}) AS {$column}";
            }
        }

        $rows = DB::connection('tenant')->table('carts')
            ->where('store_id', $storeId)
            ->whereNull('deleted_at')
            ->where(fn ($q) => $q->whereNull('quote_token')->orWhere('quote_token', ''))
            ->where(fn ($q) => $q->where('isdraftcart', 0)->orWhereNull('isdraftcart'))
            ->where(fn ($q) => $q->whereNotNull('user_id')->orWhereNotNull('session_id'))
            ->groupBy('user_id', 'session_id')
            ->havingRaw('MAX(updated_at) >= ?', [$since->toDateTimeString()])
            ->selectRaw('user_id, session_id, MAX(updated_at) AS last_activity' . $legacy)
            ->get();

        $shoppers = [];

        foreach ($rows as $row) {
            if ($row->user_id) {
                $key = 'user:' . $row->user_id;
                $userId = (int) $row->user_id;
                $sessionId = null;
            } else {
                $sessionId = GuestSession::normalize($row->session_id);
                if ($sessionId === null) {
                    continue;
                }
                $key = 'guest:' . $sessionId;
                $userId = null;
            }

            $activity = Carbon::parse($row->last_activity);

            // Latest legacy stage (1, 24 or 48 hours) sent for this
            // abandonment. The previous job set updated_at together with the
            // sent column, so a later cart change makes it a new abandonment.
            $legacyHours = 0;
            foreach (self::LEGACY_COLUMNS as $column => $hours) {
                $sentAt = $row->{$column} ?? null;
                if ($sentAt && Carbon::parse($sentAt)->gte($activity->copy()->subMinute())) {
                    $legacyHours = max($legacyHours, $hours);
                }
            }

            if (!isset($shoppers[$key]) || $activity->gt($shoppers[$key]['lastActivity'])) {
                $shoppers[$key] = [
                    'key'          => $key,
                    'userId'       => $userId,
                    'sessionId'    => $sessionId,
                    'lastActivity' => $activity,
                    'legacyHours'  => max($legacyHours, $shoppers[$key]['legacyHours'] ?? 0),
                ];
            } else {
                $shoppers[$key]['legacyHours'] = max($legacyHours, $shoppers[$key]['legacyHours']);
            }
        }

        return $shoppers;
    }

    private function hasCartColumn(string $column): bool
    {
        return $this->cartColumns[$column] ??= \Illuminate\Support\Facades\Schema::connection('tenant')->hasColumn('carts', $column);
    }

    private function queueFor(
        string $storeHash,
        int $storeId,
        array $shopper,
        AbandonedCartEmailTemplate $due,
        Collection $templates,
        bool $requireConsent,
        bool $stopOnClick
    ): bool {
        $activity = $shopper['lastActivity'];

        $logs = AbandonedCartEmailLog::where('store_id', $storeId)
            ->where('shopper_key', $shopper['key'])
            ->get(['template_id', 'cart_activity_at', 'clicked_at']);

        $sameAbandonment = $logs->filter(fn ($log) => $log->cart_activity_at?->equalTo($activity));

        // The previous fixed reminders already sent this stage (or a later one).
        if (($shopper['legacyHours'] ?? 0) >= $due->sendInHours()) {
            return false;
        }

        // Already sent, or a later email of this abandonment already went out.
        $hoursById = $templates->mapWithKeys(fn ($t) => [$t->id => $t->sendInHours()]);
        foreach ($sameAbandonment as $log) {
            if ($log->template_id === $due->id || ($hoursById[$log->template_id] ?? 0) > $due->sendInHours()) {
                return false;
            }
        }

        // "Stop sending when the shopper clicks the Complete Order link".
        if ($stopOnClick && $logs->contains(fn ($log) => $log->clicked_at && $log->clicked_at->gte($activity))) {
            return false;
        }

        if ($this->orderedSince($storeId, $shopper, $activity)) {
            return false;
        }

        $recipient = $this->recipient($storeId, $shopper, $requireConsent);
        if (!$recipient) {
            return false;
        }

        try {
            $log = AbandonedCartEmailLog::create([
                'store_id'         => $storeId,
                'template_id'      => $due->id,
                'shopper_key'      => $shopper['key'],
                'user_id'          => $shopper['userId'],
                'session_id'       => $shopper['sessionId'],
                'email'            => $recipient['email'],
                'cart_activity_at' => $activity,
                'status'           => AbandonedCartEmailLog::STATUS_QUEUED,
            ]);
        } catch (UniqueConstraintViolationException $e) {
            return false; // queued by an overlapping run
        }

        try {
            SendAbandonedCartSaverEmailJob::dispatch($storeHash, $storeId, $log->id);
        } catch (\Throwable $e) {
            $log->delete();
            throw $e;
        }

        Log::info('Abandoned cart saver email queued', [
            'store_id'    => $storeId,
            'template_id' => $due->id,
            'log_id'      => $log->id,
        ]);

        return true;
    }

    private function orderedSince(int $storeId, array $shopper, Carbon $activity): bool
    {
        $query = DB::connection('tenant')->table('orders')
            ->where('store_id', $storeId)
            ->where('created_at', '>=', $activity)
            ->where(fn ($q) => $q->where('is_draft', 0)->orWhereNull('is_draft'));

        if ($shopper['userId']) {
            $query->where('user_id', $shopper['userId']);
        } else {
            $query->whereIn('session_id', GuestSession::spellings($shopper['sessionId']));
        }

        return $query->exists();
    }

    /** @return array{email: string, name: string}|null */
    public function recipient(int $storeId, array $shopper, bool $requireConsent): ?array
    {
        if ($shopper['userId']) {
            $user = User::on('tenant')->find($shopper['userId']);
            $email = trim((string) ($user?->email ?? ''));

            if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                return null;
            }

            if ($requireConsent) {
                $consent = $user->customer_id
                    ? Customer::where('id', $user->customer_id)->value('receive_review_emails')
                    : Customer::where('store_id', $storeId)->where('email', $email)->value('receive_review_emails');

                if (!$consent) {
                    return null;
                }
            }

            return ['email' => $email, 'name' => (string) ($user->name ?? '')];
        }

        $guest = AbandonedCartGuestEmail::where('store_id', $storeId)
            ->where('session_id', $shopper['sessionId'])
            ->first();

        if (!$guest || !filter_var($guest->email, FILTER_VALIDATE_EMAIL)) {
            return null;
        }

        if ($requireConsent && !$guest->marketing_consent) {
            return null;
        }

        return ['email' => $guest->email, 'name' => $this->guestName($storeId, (string) $shopper['sessionId'])];
    }

    /**
     * The first name a guest typed at checkout, while the checkout form is
     * still kept (24 hours); '' when it is gone, and the email greets
     * them without a name.
     */
    private function guestName(int $storeId, string $sessionId): string
    {
        try {
            $form = CheckoutFormData::where('store_id', $storeId)
                ->where('session_id', $sessionId)
                ->whereNull('user_id')
                ->latest('updated_at')
                ->first();
            $name = $form?->shipping_form_data['firstName'] ?? $form?->billing_form_data['billingFirstName'] ?? '';

            return is_string($name) ? trim(mb_substr($name, 0, 100)) : '';
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * The shopper's current normal cart rows.
     *
     * @return Collection<int, Cart>
     */
    public function cartRows(int $storeId, ?int $userId, ?string $sessionId): Collection
    {
        return Cart::with(['product.images'])
            ->where('store_id', $storeId)
            ->where(fn ($q) => $q->whereNull('quote_token')->orWhere('quote_token', ''))
            ->where(fn ($q) => $q->where('isdraftcart', 0)->orWhereNull('isdraftcart'))
            ->when(
                $userId,
                fn ($q) => $q->where('user_id', $userId),
                fn ($q) => $q->whereNull('user_id')->whereIn('session_id', GuestSession::spellings($sessionId))
            )
            ->orderBy('id')
            ->get();
    }
}
