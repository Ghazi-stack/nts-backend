<?php

namespace App\Services;

use App\Mail\OrderPlacedMail;
use App\Models\Order;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * The order confirmation of an order created or placed from the dashboard
 * (existing customer, new customer, a draft placed by editing it).
 *
 * A draft is never confirmed: a draft order is not a placed order, so
 * nothing is sent for it (neither the customer copy nor the admin copy).
 * It is sent once the draft is placed. PreventDraftOrderEmails backs this
 * up for every other sender, queued mail included.
 */
class DashboardOrderEmail
{
    /**
     * Sends the customer copy (when the store's "order_email" template is
     * on) and the admin copy (when an admin address is configured). A mail
     * failure is logged and never fails the order.
     */
    public function sendOrderPlaced(
        Order $order,
        $customer,
        int $storeId,
        ?string $customerEmail,
        array $logContext,
        string $failureLabel
    ): void {
        if ($order->is_draft) {
            return;
        }

        $customerEmailState = null; // null = not attempted, 'attempt' = sending, 'sent' = delivered to mailer
        try {
            if ($customerEmail && app(TransactionalEmailService::class)->isEnabled($storeId, 'order_email')) {
                $customerEmailState = 'attempt';
                Mail::to($customerEmail)->send(new OrderPlacedMail($order, $customer, $storeId));
                $customerEmailState = 'sent';
                StoreLogService::orderEmailSent($order, $customerEmail, $logContext);
            }
            // Admin copy: the store's Administrator's Email (Settings > Miscellaneous),
            // else MAIL_FROM_SB_ADMIN; skipped when neither.
            $adminEmail = app(StoreMiscellaneousSettings::class)->adminNotificationEmail($storeId);
            if ($adminEmail) {
                Mail::to($adminEmail)->send(new OrderPlacedMail($order, $customer, $storeId));
            }
        } catch (\Exception $mailError) {
            Log::error($failureLabel, ['error' => $mailError->getMessage()]);
            if ($customerEmailState === 'attempt') {
                StoreLogService::orderEmailFailed($order, $customerEmail, $mailError->getMessage(), $logContext);
            }
        }

        // "Forward Order Invoices" (Settings > Miscellaneous): the PDF invoice. Never throws.
        app(OrderInvoiceForwarder::class)->forwardAfterResponse($order, $storeId);
    }
}
