<?php

namespace App\Services\Refunds;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderRefundItem;
use App\Models\ReturnRequest;
use App\Models\ReturnRequestItem;
use App\Models\ReturnSetting;
use App\Services\TransactionalEmailContext;
use App\Services\TransactionalEmailService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * BigCommerce-style return requests (Orders > Return request).
 *
 * A shopper returns chosen quantities of the items of a shipped or completed
 * order, with a reason, a wanted action and comments (Settings > Returns).
 * The merchant moves the request through the BigCommerce statuses, keeps a
 * staff note, and issues a refund for it (the refund flow with
 * returnRequestId), which marks the returned items refunded.
 *
 * Return requests made before item lines existed have no lines and stand
 * for the whole order.
 */
class OrderReturnService
{
    public const STATUS_PENDING = 'Pending';
    public const STATUS_RECEIVED = 'Received';
    public const STATUS_AUTHORIZED = 'Return Authorized';
    public const STATUS_REPAIRED = 'Item(s) Repaired';
    public const STATUS_REFUNDED = 'Item(s) Refunded';
    public const STATUS_REJECTED = 'Request Rejected';
    public const STATUS_CANCELLED = 'Cancelled';

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_RECEIVED,
        self::STATUS_AUTHORIZED,
        self::STATUS_REPAIRED,
        self::STATUS_REFUNDED,
        self::STATUS_REJECTED,
        self::STATUS_CANCELLED,
    ];

    /** Requests in these statuses no longer hold the returned quantities. */
    private const RELEASED_STATUSES = [self::STATUS_REJECTED, self::STATUS_CANCELLED];

    /**
     * Order statuses a shopper can return items from. Same as BigCommerce,
     * which offers no return on partially shipped or (partially) refunded orders.
     */
    public const RETURNABLE_ORDER_STATUSES = ['Shipped', 'Completed'];

    /** Same defaults as ReturnSettingController::getSettings. */
    private const DEFAULT_REASONS = [
        'Received wrong product',
        'Wrong product ordered',
        'Not satisfied with the product',
        'There was a problem with the product',
    ];
    private const DEFAULT_ACTIONS = ['Repair', 'Replacement', 'Store credit'];

    // =====================================================================
    // Settings
    // =====================================================================

    public function settings(int $storeId): array
    {
        $setting = ReturnSetting::query()->where('store_id', $storeId)->first();
        if (!$setting) {
            return [
                'returnsEnabled'             => true,
                'returnInstructions'         => 'Please contact support before returning.',
                'returnReasons'              => self::DEFAULT_REASONS,
                'returnActions'              => self::DEFAULT_ACTIONS,
                'allowStoreCredits'          => true,
                'notifyNewReturn'            => true,
                'notifyCustomerConfirmation' => true,
                'notifyStatusChange'         => true,
            ];
        }

        $reasons = array_values(array_filter((array) ($setting->return_reasons ?? []), fn ($v) => is_string($v) && trim($v) !== ''));
        $actions = array_values(array_filter((array) ($setting->return_actions ?? []), fn ($v) => is_string($v) && trim($v) !== ''));
        // BigCommerce "Use default values for reasons and actions": the
        // defaults apply while it is ticked; otherwise the store's own lists.
        if ($setting->use_default_reasons_actions) {
            $reasons = self::DEFAULT_REASONS;
            $actions = self::DEFAULT_ACTIONS;
        }
        if (!$setting->allow_store_credits) {
            $actions = array_values(array_filter($actions, fn ($a) => strcasecmp($a, 'Store credit') !== 0));
        }

        return [
            'returnsEnabled'             => (bool) $setting->returns_enabled,
            'returnInstructions'         => $setting->return_instructions,
            'returnReasons'              => $reasons,
            'returnActions'              => $actions,
            'allowStoreCredits'          => (bool) $setting->allow_store_credits,
            'notifyNewReturn'            => (bool) $setting->notify_new_return,
            'notifyCustomerConfirmation' => (bool) $setting->notify_customer_confirmation,
            'notifyStatusChange'         => (bool) $setting->notify_status_change,
        ];
    }

    // =====================================================================
    // Storefront
    // =====================================================================

    /**
     * The return form of an order: its items with the quantity that can
     * still be returned, and the store's reasons, actions and instructions.
     */
    public function returnable(Order $order): array
    {
        $settings = $this->settings((int) $order->store_id);
        $quantities = $this->returnedQuantities($order);
        $order->loadMissing('items.product.images');

        $items = $order->items->map(function (OrderItem $item) use ($quantities) {
            $returned = min((int) $item->quantity, $quantities[$item->id] ?? 0);

            return [
                'orderItemId'        => (int) $item->id,
                'productId'          => $item->product_id ? (int) $item->product_id : null,
                'name'               => $item->displayName() ?: null,
                'sku'                => $item->displaySku(),
                'image'              => $this->imageOf($item),
                'imageUrl'           => $this->imageUrlOf($item),
                'unitPrice'          => $item->price !== null ? round((float) $item->price, 6) : null,
                'quantityOrdered'    => (int) $item->quantity,
                'quantityReturned'   => $returned,
                'quantityReturnable' => max(0, (int) $item->quantity - $returned),
            ];
        })->values()->all();

        $reason = $this->notReturnableReason($order, $settings, $items);

        return [
            'orderId'             => $order->public_id,
            'orderNumber'         => $order->order_number,
            'orderStatus'         => $order->status,
            'currencyCode'        => $order->currency_code,
            'currencySymbol'      => $order->currency_symbol,
            'isReturnable'        => $reason === null,
            'notReturnableReason' => $reason,
            'returnInstructions'  => $settings['returnInstructions'],
            'returnReasons'       => $settings['returnReasons'],
            'returnActions'       => $settings['returnActions'],
            'items'               => $items,
        ];
    }

    /**
     * A shopper's return of chosen items. Returns the first of the created
     * requests; see createRequestsForShopper.
     *
     * @param array{items: array<int, array{orderItemId:int, quantity:int}>, reason?: ?string, returnAction?: ?string, comments?: ?string} $input
     * @throws ValidationException
     */
    public function createForShopper(Order $order, int $userId, array $input): ReturnRequest
    {
        return $this->createRequestsForShopper($order, $userId, $input)[0];
    }

    /**
     * A shopper's return of chosen items, as on BigCommerce: one return
     * request per returned item line, each with the same reason, action and
     * comments, its own ID, status, staff note and refunds. The shopper gets
     * one confirmation and the merchant one notification for the submission.
     *
     * @param array{items: array<int, array{orderItemId:int, quantity:int}>, reason?: ?string, returnAction?: ?string, comments?: ?string} $input
     * @return list<ReturnRequest> in the order of the submitted lines
     * @throws ValidationException
     */
    public function createRequestsForShopper(Order $order, int $userId, array $input): array
    {
        $returnRequests = DB::connection('tenant')->transaction(function () use ($order, $userId, $input) {
            // Lock the order: two submissions cannot return the same units.
            $locked = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $form = $this->returnable($locked);
            if (!$form['isReturnable']) {
                throw ValidationException::withMessages(['orderId' => [$form['notReturnableReason']]]);
            }

            $reason = $this->choice($input['reason'] ?? null, $form['returnReasons'], 'reason');
            $action = $this->choice($input['returnAction'] ?? null, $form['returnActions'], 'returnAction');
            $byItem = collect($form['items'])->keyBy('orderItemId');

            $lines = [];
            foreach (array_values($input['items'] ?? []) as $index => $line) {
                $itemId = (int) ($line['orderItemId'] ?? 0);
                $quantity = (int) ($line['quantity'] ?? 0);
                $item = $byItem->get($itemId);
                if (!$item) {
                    throw ValidationException::withMessages(["items.$index.orderItemId" => ['The item is not part of this order.']]);
                }
                if ($quantity < 1) {
                    continue;
                }
                $lines[$itemId] = ($lines[$itemId] ?? 0) + $quantity;
                if ($lines[$itemId] > $item['quantityReturnable']) {
                    throw ValidationException::withMessages(["items.$index.quantity" => [
                        'Only ' . $item['quantityReturnable'] . ' of this item can be returned.',
                    ]]);
                }
            }
            if ($lines === []) {
                throw ValidationException::withMessages(['items' => ['Choose at least one item and quantity to return.']]);
            }

            $created = [];
            foreach ($lines as $itemId => $quantity) {
                $returnRequest = ReturnRequest::create([
                    'store_id'     => $locked->store_id,
                    'order_id'     => $locked->id,
                    'user_id'      => $userId,
                    'reason'       => $reason,
                    'returnAction' => $action,
                    'comments'     => $input['comments'] ?? null,
                    'status'       => self::STATUS_PENDING,
                    'is_submit'    => true,
                ]);

                ReturnRequestItem::create([
                    'return_request_id' => $returnRequest->id,
                    'store_id'          => $locked->store_id,
                    'order_item_id'     => $itemId,
                    'product_id'        => $byItem->get($itemId)['productId'],
                    'quantity'          => $quantity,
                    'refunded_quantity' => 0,
                ]);

                $created[] = $returnRequest;
            }

            return $created;
        });

        foreach ($returnRequests as $returnRequest) {
            self::recordRequested($returnRequest);
        }

        $first = $returnRequests[0];
        $settings = $this->settings((int) $order->store_id);
        if ($settings['notifyCustomerConfirmation']) {
            $this->email($first, $order, 'return_requested');
        }
        // "Send me an email when I receive a new return request".
        if ($settings['notifyNewReturn']) {
            $this->notifyMerchant($returnRequests, $order);
        }

        return array_map(
            fn (ReturnRequest $returnRequest) => $returnRequest->load('items.orderItem.product.images', 'refunds'),
            $returnRequests
        );
    }

    /** Order timeline entry of a new return request. Never fails the request. */
    public static function recordRequested(ReturnRequest $returnRequest): void
    {
        try {
            \App\Models\OrderTimeline::addEvent($returnRequest->order_id, $returnRequest->store_id, 'return_requested', 'Return #' . $returnRequest->id . ' requested by the customer', array_filter([
                'reason' => $returnRequest->reason,
                'action' => $returnRequest->returnAction,
            ]), 'dot');
        } catch (\Throwable $e) {
            report($e);
        }
    }

    // =====================================================================
    // Dashboard
    // =====================================================================

    /**
     * Change status and/or staff note. The customer is emailed on a status
     * change when Settings > Returns "notify status change" is on, unless
     * notifyCustomer is false.
     */
    public function update(ReturnRequest $returnRequest, array $input): ReturnRequest
    {
        $previous = $returnRequest->status;
        $changes = [];
        if (array_key_exists('status', $input) && $input['status'] !== null) {
            $changes['status'] = $input['status'];
        }
        if (array_key_exists('staffNotes', $input)) {
            $changes['staff_notes'] = $input['staffNotes'];
        }
        if ($changes) {
            $returnRequest->update($changes);
        }

        if (isset($changes['status']) && $changes['status'] !== $previous) {
            $this->afterStatusChange($returnRequest, $previous, $input['notifyCustomer'] ?? null);
        }

        return $returnRequest->fresh(['items.orderItem.product.images', 'refunds', 'order']);
    }

    /**
     * A refund was issued for the return: count the refunded units on its
     * lines. With $markRefunded the request also becomes "Item(s) Refunded"
     * once every line is refunded (a request without lines: on its first
     * refund); without it the status is left alone, as on BigCommerce.
     *
     * @param array<int, array{itemType:string, orderItemId:?int, quantity:?int}> $refundLines
     */
    public function applyRefund(ReturnRequest $returnRequest, array $refundLines, bool $markRefunded = false): void
    {
        $returnRequest->loadMissing('items');
        $refunded = [];
        foreach ($refundLines as $line) {
            if ($line['itemType'] === OrderRefundItem::TYPE_PRODUCT && $line['orderItemId']) {
                $refunded[$line['orderItemId']] = ($refunded[$line['orderItemId']] ?? 0) + (int) $line['quantity'];
            }
        }

        foreach ($returnRequest->items as $item) {
            $add = min($refunded[$item->order_item_id] ?? 0, $item->quantity - $item->refunded_quantity);
            if ($add > 0) {
                $item->update(['refunded_quantity' => $item->refunded_quantity + $add]);
            }
        }

        if (!$markRefunded) {
            return;
        }

        $complete = $returnRequest->items->isEmpty()
            || $returnRequest->items->every(fn (ReturnRequestItem $item) => $item->refunded_quantity >= $item->quantity);
        if ($complete && $returnRequest->status !== self::STATUS_REFUNDED) {
            $previous = $returnRequest->status;
            $returnRequest->update(['status' => self::STATUS_REFUNDED]);
            $this->afterStatusChange($returnRequest, $previous, null);
        }
    }

    /**
     * The refund request prefilled from a return (BigCommerce "Issue
     * refund"): its unrefunded quantities, capped at what the order can
     * still refund.
     */
    public function suggestedRefundItems(ReturnRequest $returnRequest): array
    {
        $returnRequest->loadMissing('items', 'order.items');
        $order = $returnRequest->order;
        // An archived order must be restored before it can be refunded.
        if (!$order || $order->trashed()) {
            return [];
        }
        $state = app(OrderRefundService::class)->state($order);

        $lines = $returnRequest->items->isEmpty()
            ? $order->items->map(fn ($item) => ['orderItemId' => $item->id, 'quantity' => (int) $item->quantity])
            : $returnRequest->items->map(fn ($item) => ['orderItemId' => $item->order_item_id, 'quantity' => $item->quantity - $item->refunded_quantity]);

        return $lines
            ->map(fn ($line) => [
                'itemType' => OrderRefundItem::TYPE_PRODUCT,
                'itemId'   => (int) $line['orderItemId'],
                'quantity' => min((int) $line['quantity'], $state['lines'][$line['orderItemId']]['quantityRefundable'] ?? 0),
            ])
            ->filter(fn ($line) => $line['quantity'] > 0)
            ->values()
            ->all();
    }

    /** One return request in the API shape (camelCase), with its lines and refunds. */
    public function present(ReturnRequest $returnRequest, bool $forStorefront = false): array
    {
        $returnRequest->loadMissing('items.orderItem.product.images', 'refunds', 'order.customer', 'order.billingInformation');
        if (!$forStorefront) {
            $returnRequest->loadMissing('items.orderItem.product.seo');
        }
        $order = $returnRequest->order;
        // The product's storefront page, for the dashboard's product link.
        $link = fn (?OrderItem $item) => $forStorefront ? [] : ['productUrl' => $this->productUrlOf($item, (int) $returnRequest->store_id)];
        $refundService = app(OrderRefundService::class);

        $lines = $returnRequest->items->isEmpty() && $order
            // Older request: the whole order.
            ? $order->loadMissing($forStorefront ? ['items.product.images'] : ['items.product.images', 'items.product.seo'])->items->map(fn (OrderItem $item) => [
                'orderItemId'      => (int) $item->id,
                'productId'        => $item->product_id ? (int) $item->product_id : null,
                'name'             => $item->displayName() ?: null,
                'sku'              => $item->displaySku(),
                'image'            => $this->imageOf($item),
                'imageUrl'         => $this->imageUrlOf($item),
                'unitPrice'        => $item->price !== null ? round((float) $item->price, 6) : null,
                'quantity'         => (int) $item->quantity,
                'refundedQuantity' => null,
            ] + $link($item))
            : $returnRequest->items->map(fn (ReturnRequestItem $item) => [
                'orderItemId'      => (int) $item->order_item_id,
                'productId'        => $item->product_id,
                'name'             => $item->orderItem?->product?->name,
                'sku'              => $item->orderItem?->product?->sku,
                'image'            => $item->orderItem ? $this->imageOf($item->orderItem) : null,
                'imageUrl'         => $item->orderItem ? $this->imageUrlOf($item->orderItem) : null,
                'unitPrice'        => $item->orderItem?->price !== null ? round((float) $item->orderItem->price, 6) : null,
                'quantity'         => (int) $item->quantity,
                'refundedQuantity' => (int) $item->refunded_quantity,
            ] + $link($item->orderItem));

        $data = [
            'id'             => $returnRequest->id,
            'orderId'        => $order?->public_id,
            'orderNumber'    => $order?->order_number,
            'orderStatus'    => $order?->status,
            'status'         => $returnRequest->status,
            'reason'         => $returnRequest->reason,
            'returnAction'   => $returnRequest->returnAction,
            'comments'       => $returnRequest->comments,
            'isWholeOrder'   => $returnRequest->items->isEmpty(),
            'currencyCode'   => $order?->currency_code,
            'currencySymbol' => $order?->currency_symbol,
            'items'          => $lines->values()->all(),
            'refunds'        => $returnRequest->refunds->map(fn ($refund) => $refundService->present($refund))->values()->all(),
            'createdAt'      => $returnRequest->created_at?->toDateTimeString(),
            'createdAtIso'   => $returnRequest->created_at?->toIso8601String(),
            'updatedAtIso'   => $returnRequest->updated_at?->toIso8601String(),
        ];

        if (!$forStorefront) {
            $billing = $order?->billingInformation;
            $data['staffNotes'] = $returnRequest->staff_notes;
            $data['orderArchived'] = (bool) $order?->trashed();
            $data['customer'] = [
                'customerId' => $order?->customer_id,
                'name'       => $order?->customer?->name
                    ?: trim(($billing?->first_name ?? '') . ' ' . ($billing?->last_name ?? '')),
                'email'      => $billing?->email ?? $order?->customer?->email,
            ];
            $data['suggestedRefundItems'] = $this->suggestedRefundItems($returnRequest);
            // Refunds use these statuses: never move "Item(s) Refunded" by hand
            // without a refund unless the money went back another way.
            $data['availableStatuses'] = self::STATUSES;
        }

        return $data;
    }

    // =====================================================================
    // Internals
    // =====================================================================

    /** order_item_id => units already in open (not rejected / cancelled) return requests. */
    private function returnedQuantities(Order $order): array
    {
        $requests = ReturnRequest::query()
            ->with('items')
            ->where('store_id', $order->store_id)
            ->where('order_id', $order->id)
            ->whereNotIn('status', self::RELEASED_STATUSES)
            ->get();

        $quantities = [];
        foreach ($requests as $request) {
            if ($request->items->isEmpty()) {
                // Older whole-order request: every unit is taken.
                foreach ($order->items as $item) {
                    $quantities[$item->id] = (int) $item->quantity;
                }
                continue;
            }
            foreach ($request->items as $item) {
                $quantities[$item->order_item_id] = ($quantities[$item->order_item_id] ?? 0) + (int) $item->quantity;
            }
        }

        return $quantities;
    }

    /**
     * Why an order cannot be returned by the store's return settings and its
     * status alone (no item quantities), or null when it can. $settings is
     * the result of settings(); fetch it once for a list of orders.
     */
    public function settingsAndStatusReason(Order $order, array $settings): ?string
    {
        if (!$settings['returnsEnabled']) {
            return 'Returns are not enabled for this store.';
        }
        if ($order->is_draft || !in_array($order->status, self::RETURNABLE_ORDER_STATUSES, true)) {
            return in_array($order->status, ['Refunded', 'Partially Refunded'], true)
                ? 'Items of a refunded order cannot be returned.'
                : 'Items can be returned once the order has shipped.';
        }

        return null;
    }

    private function notReturnableReason(Order $order, array $settings, array $items): ?string
    {
        $reason = $this->settingsAndStatusReason($order, $settings);
        if ($reason !== null) {
            return $reason;
        }
        if (collect($items)->sum('quantityReturnable') < 1) {
            return 'Every item of this order has already been returned.';
        }

        return null;
    }

    private function choice(mixed $value, array $allowed, string $field): ?string
    {
        $value = is_string($value) ? trim($value) : null;
        if ($value === null || $value === '') {
            if ($allowed !== [] && $field === 'reason') {
                throw ValidationException::withMessages([$field => ['Choose a return reason.']]);
            }

            return null;
        }
        if ($allowed !== [] && !in_array($value, $allowed, true)) {
            throw ValidationException::withMessages([$field => ['Choose one of: ' . implode(', ', $allowed) . '.']]);
        }

        return $value;
    }

    private function afterStatusChange(ReturnRequest $returnRequest, ?string $previous, mixed $notifyCustomer): void
    {
        $order = $returnRequest->order;
        if (!$order) {
            return;
        }

        try {
            \App\Models\OrderTimeline::addEvent($order->id, $order->store_id, 'return_status_changed', 'Return #' . $returnRequest->id . ' status changed', [
                'return_id'       => $returnRequest->id,
                'previous_status' => $previous,
                'new_status'      => $returnRequest->status,
            ], 'dot');
        } catch (\Throwable $e) {
            Log::warning('Unable to record return timeline.', ['return_id' => $returnRequest->id, 'error' => $e->getMessage()]);
        }

        $settings = $this->settings((int) $order->store_id);
        $notify = $notifyCustomer === null ? $settings['notifyStatusChange'] : (bool) $notifyCustomer;
        if ($notify) {
            $this->email($returnRequest, $order, 'return_status_change');
        }
    }

    /**
     * Store admin copy of a new return request: Settings > Miscellaneous
     * Administrator's Email, else MAIL_FROM_SB_ADMIN. Never blocks the request.
     * One email per submission, listing every return request it created.
     *
     * @param list<ReturnRequest> $returnRequests the requests of one submission
     */
    private function notifyMerchant(array $returnRequests, Order $order): void
    {
        try {
            $adminEmail = app(\App\Services\StoreMiscellaneousSettings::class)->adminNotificationEmail($order->store_id);
            if ($adminEmail) {
                \Illuminate\Support\Facades\Mail::to($adminEmail)
                    ->send(new \App\Mail\ReturnRequestedAdminMail($returnRequests[0], $order, (int) $order->store_id, $returnRequests));
            }
        } catch (\Throwable $e) {
            Log::error('RETURN ADMIN EMAIL FAILED', [
                'return_ids' => array_map(fn ($r) => $r->id, $returnRequests),
                'error'      => $e->getMessage(),
            ]);
        }
    }

    /** Customer email for a return (never blocks the request). */
    private function email(ReturnRequest $returnRequest, Order $order, string $key): void
    {
        try {
            $order->loadMissing('items.product.images', 'items.product.brand', 'billingInformation');
            $emailService = app(TransactionalEmailService::class);
            $storeId = (int) $order->store_id;
            $to = $order->billingInformation?->email;

            $emailService->sendTemplateOnly(
                $storeId,
                $key,
                $to,
                function () use ($emailService, $order, $returnRequest, $storeId, $to) {
                    $base = $emailService->storeContext($storeId);
                    $orderCtx = TransactionalEmailContext::order($order);

                    return $base + [
                        'customer' => TransactionalEmailContext::customer(
                            $orderCtx['billing_address']['first_name'] ?? null,
                            $orderCtx['billing_address']['email'] ?? $to,
                            null
                        ),
                        'order'  => $orderCtx,
                        'return' => TransactionalEmailContext::returnRequest($returnRequest, $order),
                        'status' => ['name' => (string) $returnRequest->status, 'message' => '', 'color' => '#777'],
                        'links'  => ['return_status' => $base['store']['url'], 'account' => $base['store']['url']],
                    ];
                },
                useDefaultWhenNotLive: true
            );
        } catch (\Throwable $e) {
            Log::warning('Unable to send return email.', ['return_id' => $returnRequest->id, 'key' => $key, 'error' => $e->getMessage()]);
        }
    }

    private function imageOf(OrderItem $item): ?string
    {
        $image = $item->product?->images?->first();

        return $image?->url ?? $image?->path ?? null;
    }

    /** Full URL of the product's primary (else first) image, or null. */
    private function imageUrlOf(OrderItem $item): ?string
    {
        return TransactionalEmailContext::productImage($item->product) ?: null;
    }

    /** Full URL of the product's storefront page, or null when it has none. */
    private function productUrlOf(?OrderItem $item, int $storeId): ?string
    {
        $path = trim((string) $item?->product?->seo?->product_url);
        if ($path === '' || preg_match('#^https?://#i', $path)) {
            return $path ?: null;
        }
        $storefront = store_frontend_url($storeId);

        return $storefront === '#' ? null : $storefront . '/' . ltrim($path, '/');
    }
}
