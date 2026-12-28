<?php

namespace App\Http\Controllers\api\Web;

use App\Http\Controllers\Controller;
use App\Models\CustomerMessage;
use App\Models\Order;
use App\Models\Store;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class CustomerMessageController extends Controller
{
    // ===================== CUSTOMER: Send Message =====================
    public function store(Request $request)
    {
        try {
            $user = auth('sanctum')->user();
            if (!$user) {
                return response()->json([
                    'status' => false,
                    'message' => 'User not authenticated.'
                ], 401);
            }

            $storeId = current_store_id();
            if (!$storeId) {
                return response()->json([
                    'status' => false,
                    'message' => 'Store not selected.'
                ], 400);
            }

            // order_id is the order number of a placed order.
            $validated = $request->validate([
                'order_id' => 'required',
                'subject'  => 'required|string|max:255',
                'message'  => 'required|string',
            ]);

            $order = Order::whereOrderNumber($validated['order_id'])
                ->where('store_id', $storeId)
                ->first();

            if (!$order) {
                return response()->json([
                    'status' => false,
                    'message' => 'Order not found.'
                ], 404);
            }

            $customer = $user->customer;

            $customerMessage = CustomerMessage::create([
                'store_id'     => $storeId,
                'customer_id'  => $customer ? $customer->id : null,
                'order_id'     => $order->id,
                'order_number' => $order->order_number,
                'sender_type'  => 'customer',
                'subject'      => $validated['subject'],
                'message'      => $validated['message'],
            ]);
            $this->addTimeline($order, 'message_received', 'Message received from customer', $validated['subject']);

            try {
                // The store's admin: Order Notifications email, else the
                // store profile email, else the store owner, else the
                // platform address (MAIL_FROM_SB_ADMIN).
                $adminEmail = $this->storeAdminEmail((int) $storeId);
                // No admin address at all: skip the staff copy.
                // "Order Notification" on: the admin gets that template too.
                // Off: the store's default email (Blade), so the store never
                // misses a customer's message.
                $sentFromTemplate = $adminEmail && $this->sendOrderNotification(
                    (int) $storeId,
                    $order,
                    $adminEmail,
                    $validated['subject'],
                    $validated['message'],
                    true,
                    $user->email
                );

                if ($adminEmail && !$sentFromTemplate) {
                    $customerName = trim($customer ? ($customer->first_name . ' ' . $customer->last_name) : (string) $user->name);

                    Mail::to($adminEmail)->send(new \App\Mail\CustomerMessageAdminMail(
                        app(\App\Services\StoreIdentity::class)->storeModelForStoreId((int) $storeId),
                        $customerName,
                        $user->email,
                        (string) $order->order_number,
                        $validated['subject'],
                        $validated['message'],
                        (int) $storeId
                    ));
                }
            } catch (\Exception $mailEx) {
                Log::error('CUSTOMER MESSAGE EMAIL FAILED', [
                    'error' => $mailEx->getMessage(),
                ]);
            }

            return response()->json([
                'status' => true,
                'message' => 'Message sent successfully.',
                'data' => $this->formatMessage($customerMessage),
            ], 201);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Validation failed',
                'errors' => $e->errors()
            ], 422);
        } catch (\Exception $e) {
            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    // ===================== CUSTOMER: Get My Messages (token se) =====================
    public function myMessages(Request $request)
    {
        try {
            $user = auth('sanctum')->user();
            if (!$user) {
                return response()->json([
                    'status' => false,
                    'message' => 'User not authenticated.'
                ], 401);
            }

            $storeId = current_store_id();
            $customer = $user->customer;

            if (!$customer) {
                return response()->json([
                    'status' => true,
                    'message' => 'No messages found.',
                    'data' => [],
                ]);
            }

            $customerOrderIds = Order::where('customer_id', $customer->id)
                ->where('store_id', $storeId)
                ->pluck('id');

            $messages = CustomerMessage::where('store_id', $storeId)
                ->whereIn('order_id', $customerOrderIds)
                ->orderBy('created_at', 'desc')
                ->get();

            $storeName = app(\App\Services\StoreIdentity::class)->storeForStoreId((int) $storeId)?->name ?: platform_name();

            return response()->json([
                'status' => true,
                'message' => 'Messages retrieved successfully.',
                'data' => $messages->map(function ($msg) use ($storeName) {
                    return $this->formatMessageWithSender($msg, $storeName);
                }),
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    // ===================== ADMIN: Reply to Customer =====================
    public function adminReply(Request $request)
    {
        try {
            $storeId = current_store_id();
            if (!$storeId) {
                return response()->json([
                    'status' => false,
                    'message' => 'Store not selected.'
                ], 400);
            }

            // order_id is the order number of a placed order.
            $validated = $request->validate([
                'order_id' => 'required',
                'subject'  => 'required|string|max:255',
                'message'  => 'required|string',
            ]);

            $order = Order::whereOrderNumber($validated['order_id'])
                ->where('store_id', $storeId)
                ->first();

            if (!$order) {
                return response()->json([
                    'status' => false,
                    'message' => 'Order not found.'
                ], 404);
            }

            $adminMessage = CustomerMessage::create([
                'store_id'     => $storeId,
                'customer_id'  => $order->customer_id,
                'order_id'     => $order->id,
                'order_number' => $order->order_number,
                'sender_type'  => 'admin',
                'subject'      => $validated['subject'],
                'message'      => $validated['message'],
            ]);
            $this->addTimeline($order, 'message_sent', 'Message sent to customer', $validated['subject']);

            // Staff action log, with the message and the order for the
            // dashboard's links (CTA).
            \App\Services\StoreLogService::staffAction(
                'Message sent to customer for order #' . $order->order_number . ': ' . $validated['subject'],
                'order_message',
                'CustomerMessage',
                $adminMessage->id,
                null,
                [
                    'message_id'   => $adminMessage->id,
                    'order_id'     => $order->id,
                    'order_number' => $order->order_number,
                    'subject'      => $validated['subject'],
                ],
                (int) $storeId
            );

            try {
                // The customer is emailed only when the store's "Order
                // Notification" email is on; the email is that template
                // (Settings > Transactional emails). Off: no email.
                // Customer email: the customer record, else the order's
                // billing email (guest orders).
                $customerEmail = $this->orderCustomerEmail($order);
                if ($customerEmail) {
                    $this->sendOrderNotification(
                        (int) $storeId,
                        $order,
                        $customerEmail,
                        $validated['subject'],
                        $validated['message'],
                        false
                    );
                }
            } catch (\Exception $mailEx) {
                Log::error('ADMIN REPLY EMAIL FAILED', [
                    'error' => $mailEx->getMessage(),
                ]);
            }

            return response()->json([
                'status' => true,
                'message' => 'Reply sent successfully.',
                'data' => $this->formatMessage($adminMessage),
            ], 201);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Validation failed',
                'errors' => $e->errors()
            ], 422);
        } catch (\Exception $e) {
            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    // ===================== ADMIN: Get Messages for Order =====================
    public function adminMessages(Request $request)
    {
        try {
            $storeId = current_store_id();
            if (!$storeId) {
                return response()->json([
                    'status' => false,
                    'message' => 'Store not selected.'
                ], 400);
            }

            // ?order_id= is the order number; messages reference orders.id.
            $orderNumberFilter = $request->query('order_id');
            $orderId = null;
            if ($orderNumberFilter !== null && $orderNumberFilter !== '') {
                $orderId = Order::whereOrderNumber($orderNumberFilter)
                    ->where('store_id', $storeId)
                    ->value('id') ?? -1; // unknown number: no messages
            }
            $perPage = $request->query('perPage', 20);
            $keyword = $request->query('keyword');

            $query = CustomerMessage::with(['customer', 'order']) // order relation load
                ->where('store_id', $storeId);

            if ($orderId) {
                $query->where('order_id', $orderId);
            }

            if ($keyword) {
                $query->where(function ($q) use ($keyword) {
                    $q->where('subject', 'like', "%{$keyword}%")
                        ->orWhere('message', 'like', "%{$keyword}%")
                        ->orWhere('order_number', 'like', "%{$keyword}%")
                        ->orWhereHas('customer', function ($c) use ($keyword) {
                            $c->where('first_name', 'like', "%{$keyword}%")
                                ->orWhere('last_name', 'like', "%{$keyword}%")
                                ->orWhere('email', 'like', "%{$keyword}%");
                        })
                        ->orWhereHas('order', function ($o) use ($keyword) {
                            $o->where('order_number', 'like', "%{$keyword}%");
                        });
                });
            }

            $messages = $query->orderBy('created_at', 'desc')
                ->paginate($perPage);

            $storeName = app(\App\Services\StoreIdentity::class)->storeForStoreId((int) $storeId)?->name ?: platform_name();

            $totalMessages = $messages->total();
            $unreadCount = CustomerMessage::where('store_id', $storeId)
                ->when($orderId, fn($q) => $q->where('order_id', $orderId))
                ->where('is_read', false)
                ->where('sender_type', 'customer')
                ->count();

            // Agar order_id diya gaya hai to uska order_number nikal lo (top level ke liye)
            $orderNumber = null;
            $customerEmail = null;
            $customerName = null;
            if ($orderId) {
                $filterOrder = Order::with('customer')
                    ->where('id', $orderId)
                    ->where('store_id', $storeId)
                    ->first();
                $orderNumber = $filterOrder?->order_number;

                // The order's customer, so the dashboard's "Send message"
                // form has the email even before the first message.
                if ($filterOrder) {
                    $customerEmail = $this->orderCustomerEmail($filterOrder);
                    $customerName = trim(($filterOrder->customer->first_name ?? '') . ' ' . ($filterOrder->customer->last_name ?? '')) ?: null;
                }
            }

            return response()->json([
                'status' => true,
                'message' => 'Messages retrieved successfully.',
                'totalMessages' => $totalMessages,
                'unreadCount' => $unreadCount,
                'orderNumber' => $orderNumber, // yahan aayega unreadCount ke neeche
                'customerEmail' => $customerEmail,
                'customerName' => $customerName,
                'data' => $messages->map(function ($msg) use ($storeName) {
                    return $this->formatMessageWithSender($msg, $storeName);
                }),
                'pagination' => [
                    'total'       => $messages->total(),
                    'count'       => $messages->count(),
                    'perPage'     => $messages->perPage(),
                    'currentPage' => $messages->currentPage(),
                    'totalPages'  => $messages->lastPage(),
                ],
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    // ===================== ADMIN: Show Single Message =====================
    public function showMessage($id)
    {
        try {
            $storeId = current_store_id();
            if (!$storeId) {
                return response()->json([
                    'status' => false,
                    'message' => 'Store not selected.'
                ], 400);
            }

            $message = CustomerMessage::with(['customer', 'order'])
                ->where('id', $id)
                ->where('store_id', $storeId)
                ->first();

            if (!$message) {
                return response()->json([
                    'status' => false,
                    'message' => 'Message not found.'
                ], 404);
            }

            $storeName = app(\App\Services\StoreIdentity::class)->storeForStoreId((int) $storeId)?->name ?: platform_name();

            return response()->json([
                'status' => true,
                'message' => 'Message retrieved successfully.',
                'data' => $this->formatMessageWithSender($message, $storeName),
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }
    // ===================== ADMIN: Mark as Read =====================
    public function markAsRead(Request $request)
    {
        try {
            $validated = $request->validate([
                'ids'   => 'required|array|min:1',
                'ids.*' => 'integer',
            ]);

            $storeId = current_store_id();

            CustomerMessage::whereIn('id', $validated['ids'])
                ->where('store_id', $storeId)
                ->update(['is_read' => true]);

            return response()->json([
                'status' => true,
                'message' => 'Messages marked as read.',
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    // ===================== ADMIN: Mark as Unread =====================
    public function markAsUnread(Request $request)
    {
        try {
            $validated = $request->validate([
                'ids'   => 'required|array|min:1',
                'ids.*' => 'integer',
            ]);

            $storeId = current_store_id();

            CustomerMessage::whereIn('id', $validated['ids'])
                ->where('store_id', $storeId)
                ->update(['is_read' => false]);

            return response()->json([
                'status' => true,
                'message' => 'Messages marked as unread.',
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    // ===================== ADMIN: Edit Message =====================
    public function updateMessage(Request $request, $id)
    {
        try {
            $storeId = current_store_id();
            if (!$storeId) {
                return response()->json([
                    'status' => false,
                    'message' => 'Store not selected.'
                ], 400);
            }

            $message = CustomerMessage::where('id', $id)
                ->where('store_id', $storeId)
                ->first();

            if (!$message) {
                return response()->json([
                    'status' => false,
                    'message' => 'Message not found.'
                ], 404);
            }

            $validated = $request->validate([
                'subject'     => 'nullable|string|max:255',
                'message'     => 'nullable|string',
                'is_read'     => 'nullable|boolean',
                'sender_type' => 'nullable|string|in:customer,admin',
                'order_id'    => 'nullable', // order number of a placed order
            ]);

            if (isset($validated['order_id'])) {
                $order = Order::whereOrderNumber($validated['order_id'])
                    ->where('store_id', $storeId)
                    ->first();

                if ($order) {
                    $message->order_id = $order->id;
                    $message->order_number = $order->order_number;
                }
            }

            // An empty subject or message never replaces the saved text: a
            // form that sends empty fields would otherwise blank the message.
            if (isset($validated['subject']) && trim((string) $validated['subject']) !== '') {
                $message->subject = $validated['subject'];
            }

            if (isset($validated['message']) && trim((string) $validated['message']) !== '') {
                $message->message = $validated['message'];
            }

            if (isset($validated['is_read'])) {
                $message->is_read = $validated['is_read'];
            }

            if (isset($validated['sender_type'])) {
                $message->sender_type = $validated['sender_type'];
            }

            $message->save();

            return response()->json([
                'status' => true,
                'message' => 'Message updated successfully.',
                'data' => $this->formatMessage($message),
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Validation failed',
                'errors' => $e->errors()
            ], 422);
        } catch (\Exception $e) {
            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    // ===================== ADMIN: Toggle Flag =====================
    public function toggleFlag(Request $request)
    {
        try {
            $validated = $request->validate([
                'ids'   => 'required|array|min:1',
                'ids.*' => 'integer',
                'flag'  => 'required|boolean',
            ]);

            $storeId = current_store_id();

            CustomerMessage::whereIn('id', $validated['ids'])
                ->where('store_id', $storeId)
                ->update(['is_flagged' => $validated['flag']]);

            return response()->json([
                'status' => true,
                'message' => $validated['flag'] ? 'Messages flagged.' : 'Messages unflagged.',
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    // ===================== ADMIN: Delete Messages =====================
    public function deleteMessages(Request $request)
    {
        try {
            $validated = $request->validate([
                'ids'   => 'required|array|min:1',
                'ids.*' => 'integer',
            ]);

            $storeId = current_store_id();

            CustomerMessage::whereIn('id', $validated['ids'])
                ->where('store_id', $storeId)
                ->delete();

            return response()->json([
                'status' => true,
                'message' => 'Messages deleted successfully.',
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    // ===================== HELPERS =====================

    /**
     * Sends an order message as the store's "Order Notification" email,
     * only when that email is on. Its design and phrases come from the
     * store's template; a store without a usable template gets the built-in
     * default one. Returns true when it was sent.
     *
     * $toAdmin: the customer's message to the store. The greeting is to the
     * store, "{{store}}" in the phrases is the customer's name, the button
     * opens the dashboard and Reply-To is the customer.
     */
    private function sendOrderNotification(
        int $storeId,
        Order $order,
        string $to,
        string $messageSubject,
        string $messageBody,
        bool $toAdmin,
        ?string $replyToEmail = null
    ): bool {
        $emailService = app(\App\Services\TransactionalEmailService::class);
        if (!$emailService->isEnabled($storeId, 'order_notification')) {
            return false;
        }

        $context = function () use ($storeId, $order, $messageSubject, $messageBody, $toAdmin) {
            $registry = Store::on('central')->where('legacy_store_id', $storeId)->first();
            $logoUrl = null;
            try {
                $logoUrl = \App\Models\Logo::where('store_id', $storeId)->value('logo_url');
            } catch (\Throwable $e) {
                report($e);
            }
            $base = \App\Services\TransactionalEmailContext::base($registry, $logoUrl);

            $customerFirst = $order->customer->first_name ?? null;
            $customerFull = trim(($order->customer->first_name ?? '') . ' ' . ($order->customer->last_name ?? ''));
            if ($customerFull === '') {
                $billing = is_array($order->billing_address) ? $order->billing_address : [];
                $customerFirst = trim((string) ($billing['firstName'] ?? $billing['first_name'] ?? '')) ?: null;
                $customerFull = trim($customerFirst . ' ' . ($billing['lastName'] ?? $billing['last_name'] ?? ''));
            }

            // "Reply" opens the shopper's Messages page.
            $links = [
                'account'      => \App\Services\TransactionalEmailContext::messagesUrl($base['store']['url'], $order),
                'order_status' => \App\Services\TransactionalEmailContext::orderUrl($base['store']['url'], $order),
            ];

            if ($toAdmin) {
                $dashboardUrl = rtrim(trim((string) config('app.dashboard_url', '')), '/');
                if ($dashboardUrl !== '' && !preg_match('#^https?://#i', $dashboardUrl)) {
                    $dashboardUrl = 'https://' . $dashboardUrl;
                }

                // "Hello <store>," and "<customer> has sent you a message ...".
                $recipient = \App\Services\TransactionalEmailContext::customer($base['store']['name'], null, $base['store']['name']);
                $base['store']['__toString'] = $customerFull !== '' ? $customerFull : 'A customer';
                $links = ['account' => $dashboardUrl ?: $base['store']['url'], 'order_status' => $dashboardUrl ?: $base['store']['url']];
            } else {
                $recipient = \App\Services\TransactionalEmailContext::customer($customerFirst, $order->customer->email ?? null, $customerFull);
            }

            return $base + [
                'customer'     => $recipient,
                'order'        => ['id' => (string) $order->order_number],
                'message_data' => ['subject' => $messageSubject, 'body' => $messageBody],
                'links'        => $links,
            ];
        };

        $rendered = $emailService->renderForMail($storeId, 'order_notification', $context)
            ?? $emailService->renderDefaultForMail($storeId, 'order_notification', $context);

        if (!$rendered) {
            return false;
        }

        $headers = $rendered['headers'] ?? [];
        if ($toAdmin && $replyToEmail && filter_var($replyToEmail, FILTER_VALIDATE_EMAIL)) {
            $headers['reply_to'] = $replyToEmail;
        }

        Mail::to($to)->send(new \App\Mail\TransactionalTemplatedMail(
            $rendered['subject'],
            $rendered['html'],
            $rendered['text'],
            $headers,
            storeId: $storeId
        ));

        return true;
    }

    /**
     * The order's customer email: the customer record, else the order's
     * billing email (guest orders). Null when the order has neither.
     */
    private function orderCustomerEmail(Order $order): ?string
    {
        $email = trim((string) ($order->customer?->email ?? ''));
        if ($email === '') {
            $billing = is_array($order->billing_address) ? $order->billing_address : [];
            $email = trim((string) ($billing['email'] ?? ''));
        }

        return $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
    }

    /**
     * Where a customer's message is emailed for the store's admin: the
     * Order Notifications email (Settings), else the Administrator's Email
     * (Settings > Miscellaneous), else the store profile email, else the
     * store owner's email, else the platform address (MAIL_FROM_SB_ADMIN).
     * Null when there is none.
     */
    private function storeAdminEmail(int $storeId): ?string
    {
        $candidates = [];

        try {
            $candidates[] = \App\Models\OrderNotificationSetting::where('store_id', $storeId)->value('email_address');
        } catch (\Throwable $e) {
            report($e);
        }

        // Settings > Miscellaneous > Administrator's Email: when set, the
        // store profile / owner / platform addresses are no longer used.
        $administratorEmail = app(\App\Services\StoreMiscellaneousSettings::class)->administratorEmail($storeId);
        if ($administratorEmail) {
            $candidates[] = $administratorEmail;
        }

        try {
            $store = app(\App\Services\StoreIdentity::class)->storeModelForStoreId($storeId);
            if ($store) {
                $candidates[] = $store->email ?? null;
                $candidates[] = \App\Models\CentralUser::on('central')->whereKey($store->user_id)->value('email');
            }
        } catch (\Throwable $e) {
            report($e);
        }

        $candidates[] = config('mail.admin_notification_address');

        foreach ($candidates as $email) {
            $email = trim((string) $email);
            if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                return $email;
            }
        }

        return null;
    }
    /** The message is already saved: a timeline failure must not report it as unsent. */
    private function addTimeline(Order $order, string $type, string $title, string $subject): void
    {
        try {
            \App\Models\OrderTimeline::addEvent($order->id, $order->store_id, $type, $title, ['subject' => $subject], 'message');
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Order message timeline entry failed.', ['order_id' => $order->id, 'error' => $e->getMessage()]);
        }
    }

    private function formatMessage($msg)
    {
        return [
            'id'          => $msg->id,
            // Public order id (order number); customer_messages.order_id stays internal.
            'orderId'     => $msg->order?->public_id,
            'orderNumber' => $msg->order_number,
            'senderType'  => $msg->sender_type,
            'subject'     => $msg->subject,
            'message'     => $msg->message,
            'isRead'      => $msg->is_read,
            'isFlagged' => $msg->is_flagged,
            'createdAt'   => $msg->created_at?->toDateTimeString(),
            'createdAtFormatted' => \App\Support\StoreFormat::dateTime($msg->created_at, $msg->store_id ?? null),
        ];
    }

    private function formatMessageWithSender($msg, $storeName)
    {
        $isAdmin = $msg->sender_type === 'admin';

        $senderLabel = $isAdmin
            ? $storeName . ' said'
            : 'You said';

        $from = $isAdmin
            ? $storeName
            : '[Customer]';
        $customerEmail = $msg->customer?->email
            ?? ($msg->order ? $this->orderCustomerEmail($msg->order) : null);

        return [
            'id'             => $msg->id,
            'orderId'        => $msg->order?->public_id,
            'orderNumber'    => $msg->order?->order_number ?? $msg->order_number, // order table se prefer
            'senderType'     => $msg->sender_type,
            'senderLabel'    => $senderLabel,
            'from'           => $from,
            'to'             => $isAdmin ? $customerEmail : $storeName,
            // The subject as typed.
            'subject'        => $msg->subject,
            'status'         => $isAdmin ? 'Sent' : ($msg->is_read ? 'Read' : 'Unread'),
            'message'        => $msg->message,
            'preview'        => $senderLabel . ': ' . $msg->message,
            'isRead'         => $msg->is_read,
            'isFlagged'      => $msg->is_flagged,
            'customer'       => $msg->customer ? [
                'id'        => $msg->customer->id,
                'firstName' => $msg->customer->first_name,
                'lastName'  => $msg->customer->last_name,
                'email'     => $msg->customer->email,
            ] : null,
            'createdAt'          => $msg->created_at?->toDateTimeString(),
            'createdAtFormatted' => \App\Support\StoreFormat::dateTime($msg->created_at, $msg->store_id ?? null),
        ];
    }
}
