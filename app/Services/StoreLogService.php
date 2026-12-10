<?php

namespace App\Services;

use App\Models\Order;
use App\Models\StaffLog;
use App\Models\SystemLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Central helper for Store Logs (BigCommerce-style):
 *  - System logs  -> automated events (payment gateway, emails, ...)
 *  - Staff action logs -> actions performed by a dashboard user
 *
 * Every method is fail-safe: a logging failure is written to the Laravel log
 * and never interrupts the business flow that called it.
 */
class StoreLogService
{
    /**
     * The customer-facing order number (dynamic sequence), falling back to the
     * internal ID only when no number has been assigned (e.g. draft orders).
     */
    public static function orderNumber(?Order $order): string
    {
        if (!$order) {
            return '';
        }

        $number = $order->order_number;

        return ($number !== null && $number !== '') ? (string) $number : (string) $order->id;
    }

    /**
     * System log: Payment gateway event for an order.
     */
    public static function payment(Order $order, string $severity, string $summary, array $logData = [], array $context = []): void
    {
        self::system(array_merge([
            'store_id'    => $order->store_id,
            'order_id'    => $order->id,
            'customer_id' => $order->customer_id,
            'severity'    => $severity,
            'type'        => 'Payment gateway',
            'module'      => 'Credit Card (via Stripe)',
            'summary'     => $summary,
            'log_data'    => array_merge(['order_number' => self::orderNumber($order)], $logData),
        ], $context));
    }

    /**
     * System log (error): a card payment attempt was declined or did not succeed.
     * $order is null when the order was rolled back together with the failed payment
     * (dashboard flows); then the summary has no order number.
     */
    public static function paymentFailed(?Order $order, $storeId, string $error, array $logData = [], array $context = []): void
    {
        $number = $order ? self::orderNumber($order) : null;

        self::system(array_merge([
            'store_id'    => $order->store_id ?? $storeId,
            'order_id'    => $order->id ?? null,
            'customer_id' => $order->customer_id ?? null,
            'severity'    => 'error',
            'type'        => 'Payment gateway',
            'module'      => 'Credit Card (via Stripe)',
            'summary'     => 'Payments: Payment with Credit Card (via Stripe) did not process successfully'
                . ($number ? ' for Order ID: ' . $number : ''),
            'log_data'    => array_merge([
                'order_number' => $number,
                'status'       => 'failed',
                'message'      => $error,
            ], $logData),
        ], $context));
    }

    /**
     * Payment-failure details from a Stripe card exception (decline code, intent id ...).
     */
    public static function stripeErrorData(\Throwable $e): array
    {
        $data = [];

        if ($e instanceof \Stripe\Exception\ApiErrorException) {
            $error = $e->getError();
            $data = array_filter([
                'error_code'     => $error->code ?? $e->getStripeCode(),
                'decline_code'   => $error->decline_code ?? null,
                'transaction_id' => $error->payment_intent->id ?? null,
            ], fn ($v) => $v !== null && $v !== '');
        }

        return $data;
    }

    /**
     * Staff action log for a store user (staff account) managed in Users & permissions.
     */
    public static function staffStoreUser(int $userId, string $action, string $actionType, ?array $oldValues = null, ?array $newValues = null): void
    {
        self::staffAction($action, $actionType, 'User', $userId, $oldValues, $newValues);
    }

    /**
     * System log: order confirmation email was sent to the customer.
     */
    public static function orderEmailSent(Order $order, ?string $email, array $context = []): void
    {
        if (!$email) {
            return;
        }

        $number = self::orderNumber($order);

        self::system(array_merge([
            'store_id'    => $order->store_id,
            'order_id'    => $order->id,
            'customer_id' => $order->customer_id,
            'severity'    => 'success',
            'type'        => 'Email integration',
            'module'      => 'Order email',
            'summary'     => 'Order confirmation email for Order ID: ' . $number . ' sent to ' . $email,
            'email'       => $email,
            'log_data'    => [
                'email'        => $email,
                'order_number' => $number,
                'message'      => null,
                'has_detail'   => false,
            ],
        ], $context));
    }

    /**
     * System log: order confirmation email could not be sent.
     */
    public static function orderEmailFailed(Order $order, ?string $email, string $error, array $context = []): void
    {
        $number = self::orderNumber($order);

        self::system(array_merge([
            'store_id'    => $order->store_id,
            'order_id'    => $order->id,
            'customer_id' => $order->customer_id,
            'severity'    => 'error',
            'type'        => 'Email integration',
            'module'      => 'Order email',
            'summary'     => 'Failed to send order confirmation email for Order ID: ' . $number
                . ($email ? ' to ' . $email : ''),
            'email'       => $email,
            'log_data'    => [
                'email'        => $email,
                'order_number' => $number,
                'message'      => $error,
                'has_detail'   => true,
            ],
        ], $context));
    }

    /**
     * Staff action log: a dashboard user created an order (or draft order).
     */
    public static function staffOrderCreated(Order $order, ?string $customerName = null, ?string $paymentMethod = null): void
    {
        $isDraft = (bool) $order->is_draft;
        $number  = self::orderNumber($order);
        $symbol  = $order->currency_symbol ?: '$';

        $action = $isDraft
            ? 'Draft order #' . $number . ' created'
            : 'Order #' . $number . ' created';

        if ($customerName) {
            $action .= ' for ' . $customerName;
        }

        $action .= ' | Total: ' . $symbol . app(\App\Services\CurrencyPrecision::class)->number($order->total_amount, $order->store_id, $order->currency_code);

        if ($paymentMethod && !$isDraft) {
            $action .= ' | Payment: ' . $paymentMethod;
        }

        self::staff([
            'store_id'    => $order->store_id,
            'action'      => $action,
            'action_type' => $isDraft ? 'draft_order_create' : 'order_create',
            'model_type'  => 'Order',
            'model_id'    => $order->id,
            'new_values'  => [
                'order_number' => $number,
                'status'       => $order->status,
                'total_amount' => $order->total_amount,
                'customer_id'  => $order->customer_id,
                'channel'      => $order->channel,
            ],
        ]);
    }

    /**
     * Staff action log: a dashboard user captured an authorized payment.
     */
    public static function staffPaymentCaptured(Order $order, float $amount, ?string $previousStatus = null): void
    {
        $number = self::orderNumber($order);
        $symbol = $order->currency_symbol ?: '$';

        self::staff([
            'store_id'    => $order->store_id,
            'action'      => 'Payment of ' . $symbol . app(\App\Services\CurrencyPrecision::class)->number($amount, $order->store_id, $order->currency_code)
                . ' captured for order #' . $number,
            'action_type' => 'payment_capture',
            'model_type'  => 'Order',
            'model_id'    => $order->id,
            'old_values'  => ['status' => $previousStatus, 'payment_status' => 'authorized'],
            'new_values'  => ['status' => $order->status, 'payment_status' => 'completed'],
        ]);
    }

    /**
     * System log: any customer-facing order email (status update, shipment, invoice ...).
     *
     * @param string $emailName e.g. "Order status update email", "Shipment email", "Invoice email"
     */
    public static function orderEmail(Order $order, string $emailName, ?string $email, ?string $error = null, array $context = []): void
    {
        if (!$email && $error === null) {
            return;
        }

        $number = self::orderNumber($order);
        $failed = $error !== null;

        self::system(array_merge([
            'store_id'    => $order->store_id,
            'order_id'    => $order->id,
            'customer_id' => $order->customer_id,
            'severity'    => $failed ? 'error' : 'success',
            'type'        => 'Email integration',
            'module'      => $emailName,
            'summary'     => $failed
                ? 'Failed to send ' . lcfirst($emailName) . ' for Order ID: ' . $number . ($email ? ' to ' . $email : '')
                : ucfirst($emailName) . ' for Order ID: ' . $number . ' sent to ' . $email,
            'email'       => $email,
            'log_data'    => [
                'email'        => $email,
                'order_number' => $number,
                'message'      => $error,
                'has_detail'   => $failed,
            ],
        ], $context));
    }

    /**
     * Staff action log for an order (status change, edit, refund, shipment ...).
     */
    public static function staffOrderAction(Order $order, string $action, string $actionType, ?array $oldValues = null, ?array $newValues = null): void
    {
        self::staff([
            'store_id'    => $order->store_id,
            'action'      => $action,
            'action_type' => $actionType,
            'model_type'  => 'Order',
            'model_id'    => $order->id,
            'old_values'  => $oldValues,
            'new_values'  => $newValues,
        ]);
    }

    /**
     * Generic staff action log (products, customers, settings ...).
     */
    public static function staffAction(string $action, string $actionType, ?string $modelType = null, $modelId = null, ?array $oldValues = null, ?array $newValues = null, ?int $storeId = null): void
    {
        self::staff(array_filter([
            'store_id'    => $storeId,
            'action'      => $action,
            'action_type' => $actionType,
            'model_type'  => $modelType,
            'model_id'    => $modelId,
            'old_values'  => $oldValues,
            'new_values'  => $newValues,
        ], fn ($v) => $v !== null));
    }

    /**
     * Staff action log for an edit: stores only the fields that changed (old → new).
     * Long text fields (HTML bodies) are not copied into the log, only marked as changed.
     * Returns the diff so the caller can add a status log (enabled, published ...).
     */
    public static function staffModelChange(string $action, string $actionType, string $modelType, $modelId, array $before, array $after, array $longFields = [], array $ignore = ['updated_at', 'created_at']): array
    {
        $changes = self::diff($before, $after, $ignore);
        $oldValues = [];
        $newValues = [];

        foreach ($changes as $field => $change) {
            if (in_array($field, $longFields, true)) {
                $oldValues[$field] = '(previous content)';
                $newValues[$field] = '(content changed)';
                continue;
            }

            $oldValues[$field] = $change['old'];
            $newValues[$field] = $change['new'];
        }

        self::staffAction($action, $actionType, $modelType, $modelId, $oldValues ?: null, $newValues ?: null);

        return $changes;
    }

    /**
     * Returns only the keys whose values changed between two attribute snapshots.
     * Timestamps are ignored. Result: ['field' => ['old' => .., 'new' => ..]]
     */
    public static function diff(array $old, array $new, array $ignore = ['updated_at', 'created_at']): array
    {
        $changes = [];

        foreach ($new as $key => $value) {
            if (in_array($key, $ignore, true)) {
                continue;
            }

            $before = $old[$key] ?? null;

            if (self::normalize($before) !== self::normalize($value)) {
                $changes[$key] = ['old' => $before, 'new' => $value];
            }
        }

        return $changes;
    }

    /**
     * Staff login: written into the staff log of every store the user can access,
     * because login happens before a store is selected.
     */
    public static function staffLogin(int $userId, ?string $email, ?string $ip): void
    {
        try {
            $central = DB::connection('central');

            $storeIds = array_unique(array_map('intval', array_merge(
                $central->table('stores')->where('user_id', $userId)->pluck('id')->all(),
                $central->table('store_user')->where('user_id', $userId)->pluck('store_id')->all(),
                $central->table('user_permissions')->where('user_id', $userId)->distinct()->pluck('store_id')->all()
            )));

            if (empty($storeIds)) {
                return;
            }

            $stores = $central->table('stores')
                ->whereIn('id', $storeIds)
                ->where('provisioning_status', 'active')
                ->get();
        } catch (\Throwable $e) {
            Log::warning('Staff login log: store lookup failed', ['error' => $e->getMessage()]);
            return;
        }

        $manager        = app(TenantDatabaseManager::class);
        $previousConfig = config('database.connections.tenant');

        foreach ($stores as $store) {
            try {
                $manager->connectForStore($store);

                StaffLog::create([
                    'store_id'    => !empty($store->legacy_store_id) ? $store->legacy_store_id : $store->id,
                    'user_id'     => $userId,
                    'username'    => $email,
                    'action'      => '(Successfully logged in)',
                    'ip_address'  => $ip,
                    'action_type' => 'login',
                ]);
            } catch (\Throwable $e) {
                Log::warning('Staff login log failed', ['store_id' => $store->id ?? null, 'error' => $e->getMessage()]);
            }
        }

        // Restore whatever tenant connection state existed before (normally none on login).
        config(['database.connections.tenant' => $previousConfig]);
        DB::purge('tenant');
    }

    private static function normalize($value)
    {
        if (is_array($value) || is_object($value)) {
            return json_encode($value);
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        return $value === null ? null : (string) $value;
    }

    private static function system(array $attributes): void
    {
        try {
            SystemLog::create(array_merge([
                'logged_at' => now(),
            ], $attributes));
        } catch (\Throwable $e) {
            Log::warning('System log failed', ['error' => $e->getMessage()]);
        }
    }

    private static function staff(array $attributes): void
    {
        try {
            // Storefront customers (userRole 2) are not staff; their actions never go to the staff log.
            $user = auth('sanctum')->user();
            if ($user && (int) ($user->userRole ?? 0) === 2) {
                return;
            }

            StaffLog::record($attributes);
        } catch (\Throwable $e) {
            Log::warning('Staff log failed', ['error' => $e->getMessage()]);
        }
    }
}
