<?php

namespace App\Listeners;

use App\Mail\OrderPlacedMail;
use App\Mail\NewOrderNotificationMail;
use App\Mail\OrderStatusUpdatedMail;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Log;

/**
 * Last line of defense: an order confirmation or order status email is
 * never sent for a draft order, whatever code path, or queue, sent it.
 * Runs when the mailer is about to send (for queued mail: when the queued
 * job runs, with the order re-read from the database), and cancels the
 * message by returning false. Other mail (invoices sent on purpose, account
 * emails, shipments, admin mail) is not affected.
 */
class PreventDraftOrderEmails
{
    private const ORDER_MAILABLES = [
        OrderPlacedMail::class,
        OrderStatusUpdatedMail::class,
        NewOrderNotificationMail::class,
    ];

    public function handle(MessageSending $event): ?bool
    {
        $mailable = $event->data['__laravel_mailable'] ?? null;
        if (!in_array($mailable, self::ORDER_MAILABLES, true)) {
            return null;
        }

        $order = $event->data['order'] ?? null;
        if (!filter_var(data_get($order, 'is_draft', false), FILTER_VALIDATE_BOOLEAN)) {
            return null;
        }

        Log::info('Order email not sent: the order is a draft.', [
            'mailable' => $mailable,
            'order_id' => data_get($order, 'id'),
            'store_id' => data_get($order, 'store_id'),
        ]);

        return false;
    }
}
