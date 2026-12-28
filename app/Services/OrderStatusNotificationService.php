<?php

namespace App\Services;

use App\Mail\NewOrderNotificationMail;
use App\Mail\OrderStatusUpdatedMail;
use App\Models\Order;
use App\Models\OrderNotificationSetting;
use App\Models\OrderTimeline;
use App\Models\Shipment;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Settings > Order notifications, as in BigCommerce:
 *
 * - Order status (notify_on_statuses): the customer is emailed when their
 *   order's status changes to a checked status.
 * - Email message (email_enabled + email_address): the store is emailed
 *   when a customer places an order.
 *
 * Nothing here throws: a mail failure never fails the order or its status
 * change.
 */
class OrderStatusNotificationService
{
    /**
     * Statuses emailed to customers by a store that never saved its
     * settings: the list hard-coded before the settings were connected,
     * used only by the dashboard status update, as before.
     */
    public const LEGACY_CUSTOMER_STATUSES = [
        'Awaiting Fulfillment',
        'Awaiting Shipment',
        'Awaiting Pickup',
        'Partially Shipped',
        'Shipped',
        'Completed',
        'Refunded',
    ];

    /**
     * The valid addresses in a comma-separated list ("a@x.com, b@y.com"),
     * without duplicates.
     *
     * @return array<int, string>
     */
    public static function emailList(?string $value): array
    {
        $emails = [];
        foreach (explode(',', (string) $value) as $address) {
            $address = trim($address);
            if ($address !== '' && filter_var($address, FILTER_VALIDATE_EMAIL)) {
                $emails[strtolower($address)] ??= $address;
            }
        }

        return array_values($emails);
    }

    public function hasSettings($storeId): bool
    {
        return OrderNotificationSetting::where('store_id', $storeId)->exists();
    }

    /**
     * The statuses checked in the store's settings, or null when the store
     * never saved its settings.
     *
     * @return array<int, string>|null
     */
    public function customerStatuses($storeId): ?array
    {
        $setting = OrderNotificationSetting::where('store_id', $storeId)->first();

        if (!$setting) {
            return null;
        }

        return array_values(array_filter((array) ($setting->notify_on_statuses ?? []), 'is_string'));
    }

    /**
     * A store that never saved Settings > Order notifications gets no email
     * from the observer: sent here after a status change made by the server.
     */
    public function sendLegacyStatusEmail(Order $order, ?string $previousStatus): void
    {
        if ((string) $order->status !== (string) $previousStatus && !$this->hasSettings($order->store_id)) {
            $this->sendCustomerStatusEmail($order, $previousStatus, (string) $order->status, true);
        }
    }

    /**
     * Emails the customer that their order's status changed.
     *
     * - A store that saved its settings: sent when the status changed to a
     *   checked status, from any status-change path (the observer).
     * - $legacy (dashboard status update of a store without settings): the
     *   behaviour from before the settings were connected, unchanged:
     *   LEGACY_CUSTOMER_STATUSES, sent even if the status was saved again.
     *
     * The customer copy also needs the store's template on ("Order Status
     * Update", or "Order ready for pickup" for Awaiting Pickup). The admin
     * copy (MAIL_FROM_SB_ADMIN) is sent whenever the status qualifies.
     *
     * @return bool true when the customer was emailed
     */
    public function sendCustomerStatusEmail(Order $order, ?string $previousStatus, ?string $newStatus = null, bool $legacy = false): bool
    {
        $newStatus = (string) ($newStatus ?? $order->status);
        $storeId = $order->store_id;
        $customerEmail = null;
        $sendCustomerCopy = false;
        $customerCopySent = false;

        try {
            if ($order->is_draft || empty($order->order_number) || $newStatus === '') {
                return false;
            }

            if ($legacy) {
                $statuses = self::LEGACY_CUSTOMER_STATUSES;
            } else {
                if ($newStatus === $previousStatus) {
                    return false;
                }
                $statuses = $this->customerStatuses($storeId);
                if ($statuses === null) {
                    return false; // No settings saved: unchanged behaviour, nothing sent here.
                }
            }

            if (!in_array($newStatus, $statuses, true)) {
                return false;
            }

            $order->loadMissing('billingInformation', 'customer');

            $customerEmail = $order->billingInformation->email
                ?? $order->customer->email
                ?? null;
            if (!$customerEmail) {
                return false;
            }

            $shipment = null;
            if ($newStatus === 'Shipped') {
                $shipment = Shipment::where('order_id', $order->id)
                    ->where('store_id', $storeId)
                    ->latest()
                    ->first();
            }

            $sendCustomerCopy = app(TransactionalEmailService::class)
                ->isEnabled($storeId, OrderStatusUpdatedMail::templateKeyFor($newStatus));

            if ($sendCustomerCopy) {
                Mail::to($customerEmail)->send(new OrderStatusUpdatedMail($order, $newStatus, $storeId, $shipment));
                $customerCopySent = true;
                StoreLogService::orderEmail($order, 'Order status update email (' . $newStatus . ')', $customerEmail, null, [
                    'user_id' => auth('sanctum')->id(),
                ]);
            }

            // Admin copy: the store's Administrator's Email, else MAIL_FROM_SB_ADMIN; skipped when neither.
            $adminEmail = app(StoreMiscellaneousSettings::class)->adminNotificationEmail($storeId);
            if ($adminEmail) {
                Mail::to($adminEmail)->send(new OrderStatusUpdatedMail($order, $newStatus, $storeId, $shipment));
            }

            if ($customerCopySent) {
                OrderTimeline::addEvent($order->id, $storeId, 'email_sent', 'Status update email sent', [
                    'email'  => $customerEmail,
                    'status' => $newStatus,
                ], 'email');
            }

            return $customerCopySent;
        } catch (\Throwable $e) {
            Log::error('ORDER STATUS EMAIL FAILED', [
                'error'  => $e->getMessage(),
                'order'  => $order->order_number,
                'status' => $newStatus,
                'email'  => $customerEmail,
            ]);
            if ($sendCustomerCopy && !$customerCopySent) {
                try {
                    StoreLogService::orderEmail($order, 'Order status update email (' . $newStatus . ')', $customerEmail, $e->getMessage(), [
                        'user_id' => auth('sanctum')->id(),
                    ]);
                } catch (\Throwable $logError) {
                    Log::warning('Order status email failure log failed', ['error' => $logError->getMessage()]);
                }
            }

            return $customerCopySent;
        }
    }

    /**
     * Emails the store's notification address that a customer placed an
     * order, when "Email message" is on in the store's settings.
     *
     * @return bool true when the store was emailed
     */
    public function sendNewOrderNotification(Order $order): bool
    {
        try {
            if ($order->is_draft || empty($order->order_number)) {
                return false;
            }

            $setting = OrderNotificationSetting::where('store_id', $order->store_id)->first();
            if (!$setting || !$setting->email_enabled) {
                return false;
            }

            $recipients = self::emailList($setting->email_address);
            if ($recipients === []) {
                return false;
            }

            Mail::to($recipients)->send(new NewOrderNotificationMail($order));

            OrderTimeline::addEvent($order->id, $order->store_id, 'email_sent', 'New order notification sent to the store', [
                'email' => implode(', ', $recipients),
            ], 'email');

            return true;
        } catch (\Throwable $e) {
            Log::error('NEW ORDER NOTIFICATION FAILED', [
                'error'    => $e->getMessage(),
                'order_id' => $order->id,
                'store_id' => $order->store_id,
            ]);

            return false;
        }
    }
}
