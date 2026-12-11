<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderTimeline;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Settings > Miscellaneous > Product Review Emails.
 *
 * "Send emails to customers asking them to review products they have
 * purchased, N days after the order is marked as Shipped or Completed."
 * The email is the store's "Product Review Request" transactional email
 * (Marketing > Transactional emails); turning that template off stops it.
 *
 * - Sent once per order. The order timeline gets a "review_request_sent"
 *   event, which is also what prevents a second email (no schema change).
 * - Guest orders only when "send product review emails to guest customers"
 *   is on. Customers whose "receive review emails" flag is off are skipped.
 * - Only orders that reached Shipped/Completed between N and N + WINDOW_DAYS
 *   days ago are emailed, so turning the feature on never emails a store's
 *   whole order history, and a scheduler outage of up to WINDOW_DAYS days
 *   is caught up.
 */
class ProductReviewRequestService
{
    public const TEMPLATE_KEY = 'product_review_request';
    public const SENT_EVENT = 'review_request_sent';
    public const FULFILLED_STATUSES = ['Shipped', 'Completed'];
    public const WINDOW_DAYS = 3;

    public function __construct(
        private readonly StoreMiscellaneousSettings $settings,
        private readonly TransactionalEmailService $emails
    ) {
    }

    /**
     * Sends every review request that is due for one store (tenant
     * connection already set to that store's database).
     *
     * @return array{sent: int, skipped: int, failed: int, enabled: bool}
     */
    public function sendDueForStore(int $storeId, ?CarbonInterface $now = null): array
    {
        $result = ['sent' => 0, 'skipped' => 0, 'failed' => 0, 'enabled' => false];

        $this->settings->forget($storeId);
        $days = $this->settings->reviewEmailDays($storeId);

        if ($days === null || !$this->emails->isEnabled($storeId, self::TEMPLATE_KEY)) {
            return $result;
        }

        $result['enabled'] = true;
        $now = $now ? Carbon::instance($now) : now();
        $dueBefore = $now->copy()->subDays($days);
        $dueAfter = $dueBefore->copy()->subDays(self::WINDOW_DAYS);
        $includeGuests = $this->settings->sendsReviewEmailsToGuests($storeId);
        $storeUrl = $this->storeUrl($storeId);

        Order::query()
            ->where('store_id', $storeId)
            ->where('is_draft', 0)
            ->whereIn('status', self::FULFILLED_STATUSES)
            // A status change always touches updated_at, so this is a
            // superset of the orders fulfilled inside the window.
            ->where('updated_at', '>=', $dueAfter)
            ->whereDoesntHave('timelines', fn ($query) => $query->where('event_type', self::SENT_EVENT))
            ->with(['items.product.images', 'items.product.seo', 'billingInformation', 'customer'])
            ->chunkById(100, function ($orders) use ($storeId, $dueAfter, $dueBefore, $includeGuests, $storeUrl, &$result) {
                foreach ($orders as $order) {
                    $outcome = $this->sendForOrder($order, $storeId, $dueAfter, $dueBefore, $includeGuests, $storeUrl);
                    $result[$outcome]++;
                }
            });

        return $result;
    }

    /**
     * @return string 'sent', 'skipped' or 'failed'
     */
    private function sendForOrder(
        Order $order,
        int $storeId,
        CarbonInterface $dueAfter,
        CarbonInterface $dueBefore,
        bool $includeGuests,
        string $storeUrl
    ): string {
        $fulfilledAt = $this->fulfilledAt($order);

        if (!$fulfilledAt || $fulfilledAt->lt($dueAfter) || $fulfilledAt->gt($dueBefore)) {
            return 'skipped';
        }

        if ($this->isGuestOrder($order) && !$includeGuests) {
            return 'skipped';
        }

        if ($order->customer && $order->customer->receive_review_emails === false) {
            return 'skipped';
        }

        if ($order->items->isEmpty()) {
            return 'skipped';
        }

        $email = $this->recipient($order);
        if (!$email) {
            return 'skipped';
        }

        $sent = $this->emails->sendTemplateOnly(
            $storeId,
            self::TEMPLATE_KEY,
            $email,
            fn () => $this->context($order, $storeId, $storeUrl),
            true
        );

        if (!$sent) {
            // Not marked: tried again on the next run while still due.
            return 'failed';
        }

        try {
            OrderTimeline::addEvent($order->id, $storeId, self::SENT_EVENT, 'Product review request email sent', [
                'email' => $email,
            ], 'email');
        } catch (\Throwable $e) {
            Log::error('Product review request sent but not recorded', [
                'store_id' => $storeId,
                'order_id' => $order->id,
                'error'    => $e->getMessage(),
            ]);
        }

        return 'sent';
    }

    /**
     * When the order first became Shipped or Completed: the first such
     * status change on its timeline, else shipped_at, else its last update.
     */
    public function fulfilledAt(Order $order): ?Carbon
    {
        $changedAt = OrderTimeline::where('order_id', $order->id)
            ->where('event_type', 'status_changed')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get(['details', 'created_at'])
            ->first(fn ($event) => in_array((string) data_get($event->details, 'new_status'), self::FULFILLED_STATUSES, true))
            ?->created_at;

        $value = $changedAt ?? $order->shipped_at ?? $order->updated_at;

        return $value ? Carbon::parse($value) : null;
    }

    public function isGuestOrder(Order $order): bool
    {
        return strtolower((string) $order->user_type) === 'guest'
            || (empty($order->user_id) && empty($order->customer_id));
    }

    private function recipient(Order $order): ?string
    {
        foreach ([
            $order->billingInformation?->email,
            $order->customer?->email,
            $order->email,
        ] as $email) {
            $email = StoreMiscellaneousSettings::validEmail($email);
            if ($email) {
                return $email;
            }
        }

        return null;
    }

    /**
     * Template data: the store, the order with a "review_url" on each item,
     * and the customer.
     */
    public function context(Order $order, int $storeId, string $storeUrl): array
    {
        $orderCtx = TransactionalEmailContext::order($order);

        foreach ($order->items->values() as $index => $item) {
            if (isset($orderCtx['items'][$index])) {
                $orderCtx['items'][$index]['review_url'] = $this->reviewUrl($storeUrl, $item->product);
            }
        }

        $billing = $order->billingInformation;

        return $this->emails->storeContext($storeId) + [
            'order'    => $orderCtx,
            'customer' => TransactionalEmailContext::customer(
                $billing?->first_name ?? $order->customer?->first_name,
                $billing?->email ?? $order->customer?->email ?? $order->email,
                trim(($billing?->first_name ?? '') . ' ' . ($billing?->last_name ?? '')) ?: null
            ),
            'links'    => ['account' => $storeUrl],
        ];
    }

    /** The product's storefront page, else the store's home page. */
    private function reviewUrl(string $storeUrl, $product): string
    {
        $path = trim((string) data_get($product, 'seo.product_url', ''));

        if ($path === '') {
            return $storeUrl;
        }

        if (preg_match('#^https?://#i', $path)) {
            return $path;
        }

        return rtrim($storeUrl, '/') . '/' . ltrim($path, '/');
    }

    private function storeUrl(int $storeId): string
    {
        $url = store_frontend_url($storeId);

        return $url === '#' ? '' : $url;
    }
}
