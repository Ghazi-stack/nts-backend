<?php

namespace App\Observers;

use App\Models\Order;
use App\Services\OrderStatusNotificationService;

/**
 * Emails the customer whenever a saved order's status changes to a status
 * checked in Settings > Order notifications, whatever code path changed it
 * (dashboard status update, cancel, refund, Stripe webhooks, tracking import).
 *
 * The old and new status are read now, when the save happens; the email is
 * sent after the order's database transaction commits, so a rolled-back
 * change sends nothing. Outside a transaction it is sent at once.
 *
 * Mass updates (Order::where()->update()) fire no model events and are not
 * covered.
 */
class OrderStatusNotificationObserver
{
    public function __construct(private OrderStatusNotificationService $notifier)
    {
    }

    public function updated(Order $order): void
    {
        if (!$order->wasChanged('status')) {
            return;
        }

        // A draft placed by this save is a new order: the customer gets the
        // order confirmation, not a status update.
        if ($order->wasChanged('is_draft') && (bool) $order->getOriginal('is_draft')) {
            return;
        }

        $previousStatus = $order->getOriginal('status');
        $previousStatus = $previousStatus !== null ? (string) $previousStatus : null;
        $newStatus = (string) $order->status;

        $order->getConnection()->afterCommit(
            fn () => $this->notifier->sendCustomerStatusEmail($order, $previousStatus, $newStatus)
        );
    }
}
