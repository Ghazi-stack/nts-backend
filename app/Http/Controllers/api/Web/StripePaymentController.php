<?php

namespace App\Http\Controllers\api\Web;

use Stripe\Stripe;
use Stripe\Webhook;
use Stripe\PaymentIntent;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use App\Http\Controllers\Controller;
use App\Models\OrderTimeline;
use App\Services\StripeConnectAccountResolver;
use Illuminate\Support\Facades\Log;
use App\Models\StorePaymentMethod;
use App\Services\StripePaymentSettingsResolver;
use App\Models\StoreStripeWebhookEndpoint;
use App\Services\TenantCredentialResolver;

class StripePaymentController extends Controller
{

    // private function connectedStripeOptions(Request $request): array
    // {
    //     // Temporarily use the original platform Stripe account.
    //     if (!config('services.stripe.connect_enabled', false)) {
    //         return [];
    //     }

    //     // Use Stripe Connect when explicitly enabled.
    //     return app(StripeConnectAccountResolver::class)->optionsForRequest($request);
    // }

    
    
    private function connectedStripeOptions(Request $request, ?string $currency = null, ?Payment $payment = null): array
    {
        // Legacy platform mode. Payments already snapshotted to a connected
        // account keep using that account so they can still be captured.
        if (!StripeConnectAccountResolver::connectEnabled() && (!$payment || empty($payment->stripe_account_id))) {
            return app(StripeConnectAccountResolver::class)->platformOptions();
        }

        if ($payment && StripeConnectAccountResolver::isSandboxPlatformPayment($payment)) {
            // Created by the sandbox platform fallback: same account for capture.
            return app(StripeConnectAccountResolver::class)->sandboxPlatformOptions();
        }

        if ($payment) {
            $connection = app(\App\Services\StripeCurrencyConnectionResolver::class)->resolveForPayment($payment);
            if (!$connection) throw new \RuntimeException('Stripe account snapshot is unavailable for payment.');
            $environment = $connection['environment'];
            $options = ['stripe_account' => $connection['stripeAccountId']];
        } else {
            if (!$currency) throw new \RuntimeException('Transaction currency is required for Stripe Connect.');
            $options = app(StripeConnectAccountResolver::class)->optionsForRequest($request, true, $currency);
            $connection = app(\App\Services\StripeCurrencyConnectionResolver::class)->resolveForRequest($request, $currency);
            if (!$connection) throw new \RuntimeException('Stripe currency connection is unavailable.');
            $environment = $connection['environment'];
        }
        $secret = config("services.stripe.connect.{$environment}.secret");
        if (!$secret) throw new \RuntimeException("Stripe {$environment} API secret is not configured.");
        Stripe::setApiKey($secret);
        return $options;
    }


    /**
     * Get the Stripe capture method configured for this store.
     *
     * authorize_capture = automatic capture
     * authorize_only    = manual capture
     *
     * Existing stores without a saved transaction setting
     * retain the previous manual-capture behavior.
     */
    private function stripeCaptureMethodForStore(
        int $storeId,
        ?string $currency = null
    ): string
    {
        $resolved = app(StripePaymentSettingsResolver::class)
            ->resolve($storeId, $currency);

        if (!$resolved['active']) {
            return 'manual';
        }

        return $resolved['settings']['transactionType'] === 'authorize_capture'
            ? 'automatic'
            : 'manual';
    }

    /**
     * 💳 Pay - Authorize only (hold), do NOT capture yet
     * Guest ya logged-in user dono use kar sakte hain (token optional)
     */
    // public function pay(Request $request)
    // {
    //     $validated = $request->validate([
    //         'payment_method_id' => 'required|string',
    //         'amount'            => 'required|integer',

    //         'orderId'           => 'required|integer|exists:orders,id',

    //         'selectedCurrency' => 'required|array',
    //         'selectedCurrency.id' => 'required|integer',
    //         'selectedCurrency.exchangeRate' => 'required|numeric',

    //         'coupon'           => 'nullable|array',
    //         'coupon.id'        => 'required_with:coupon|integer',
    //         'coupon.couponCode' => 'required_with:coupon|string',

    //         'method_id'        => 'nullable|integer',
    //         'service_type'     => 'nullable|string',
    //         'destination'      => 'required_with:method_id|array',
    //         'destination.country_code' => 'required_with:destination|string|size:2',
    //         'destination.state'        => 'nullable|string|max:255',
    //         'destination.city'         => 'nullable|string|max:255',
    //         'destination.postal_code'  => 'nullable|string|max:50',

    //         'products'         => 'required|array|min:1',
    //         'products.*.product_id' => 'required|integer|exists:products,id',
    //         'products.*.quantity'   => 'required|integer|min:1',

    //         'manualDiscount'   => 'nullable|numeric',
    //         'shippingCost'     => 'nullable|numeric',
    //     ]);

    //     $user = auth('sanctum')->user();
    //     $storeId = current_store_id();

    //     $dynamicStripeSettings = app(StripePaymentSettingsResolver::class)
    //         ->resolve((int) $storeId);

    //     $transactionType = $dynamicStripeSettings['active']
    //         ? $dynamicStripeSettings['settings']['transactionType']
    //         : 'authorize_only';

    //     $captureMethod = $transactionType === 'authorize_capture'
    //         ? 'automatic'
    //         : 'manual';

    //     if (!$storeId) {
    //         return response()->json(['status' => false, 'message' => 'Store not selected'], 400);
    //     }

    //     // ===== CURRENCY =====
    //     $currencyId = $request->input('selectedCurrency.id');
    //     $currency = \App\Models\Currency::where('store_id', $storeId)
    //         ->where('id', $currencyId)
    //         ->where('enabled', true)
    //         ->first();

    //     if (!$currency) {
    //         return response()->json(['status' => false, 'message' => 'Currency not found'], 404);
    //     }

    //     $exchangeRate = (float) $currency->exchange_rate;
    //     $currencyCode = strtolower($currency->code);

    //     // ===== COUPON =====
    //     $discount = 0;
    //     if (!empty($validated['coupon'])) {
    //         $coupon = \App\Models\CouponCode::where('store_id', $storeId)
    //             ->where('id', $validated['coupon']['id'])
    //             ->where('couponCode', $validated['coupon']['couponCode'])
    //             ->where('enabled', true)
    //             ->first();

    //         if (!$coupon) {
    //             return response()->json(['status' => false, 'message' => 'Invalid coupon'], 404);
    //         }
    //         $discount = (float) $coupon->discountAmount;
    //     }

    //     $manualDiscount = $validated['manualDiscount'] ?? 0;
    //     $calculatedTotal = 0;
    //     $shippingCost = $validated['shippingCost'] ?? 0;
    //     $matchedRate = null;

    //     // ===== PRODUCTS CALCULATION =====
    //     $totalWeight = 0;
    //     $itemCount = 0;
    //     $baseOrderTotal = 0;

    //     foreach ($validated['products'] as $item) {
    //         $product = Product::where('store_id', $storeId)->find($item['product_id']);
    //         if ($product) {
    //             $convertedPrice = round($product->price * $exchangeRate, 6);
    //             $lineTotal = round($convertedPrice * $item['quantity'], 6);
    //             $calculatedTotal += $lineTotal;

    //             $salePrice = $product->getAttribute('sale_price');
    //             $normalPrice = $product->getAttribute('price');
    //             $unitPrice = $salePrice !== null ? (float) $salePrice : (float) ($normalPrice ?? 0);
    //             $baseOrderTotal += $unitPrice * $item['quantity'];

    //             $productWeight = (float) ($product->getAttribute('weight') ?? 0);
    //             $dimensions = $product->dimensions;

    //             if (is_string($dimensions)) {
    //                 $decoded = json_decode($dimensions, true);
    //                 $dimensions = (json_last_error() === JSON_ERROR_NONE) ? $decoded : [];
    //             }
    //             if (!is_array($dimensions)) $dimensions = [];

    //             $dimensionWeight = (float) ($dimensions['weight'] ?? 0);
    //             $weightUsed = $productWeight > 0 ? $productWeight : $dimensionWeight;

    //             $totalWeight += $weightUsed * $item['quantity'];
    //             $itemCount += $item['quantity'];
    //         }
    //     }

    //     // ===== SHIPPING RATE MATCHING =====
    //     if (!empty($validated['method_id']) && !empty($validated['destination'])) {
    //         $packageInfo = [
    //             'total_weight'  => round($totalWeight, 2),
    //             'weight_unit'   => 'LB',
    //             'order_total'   => round($baseOrderTotal, 2),
    //             'item_count'    => $itemCount,
    //             'package_value' => 0,
    //         ];

    //         $shippingRateService = app(\App\Services\FedEx\ShippingRateService::class);

    //         $ratesResponse = $shippingRateService->getCheckoutShippingRates(
    //             $validated['destination'],
    //             $packageInfo,
    //             $storeId,
    //             null,
    //             $currency->code
    //         );

    //         $rates = $ratesResponse['rates'] ?? [];

    //         foreach ($rates as $rate) {
    //             if ((int) $rate['method_id'] === (int) $validated['method_id']) {
    //                 if (!empty($validated['service_type'])) {
    //                     if (($rate['service_type'] ?? '') === $validated['service_type']) {
    //                         $matchedRate = $rate;
    //                         break;
    //                     }
    //                 } else {
    //                     $matchedRate = $rate;
    //                     break;
    //                 }
    //             }
    //         }

    //         if ($matchedRate) {
    //             $shippingCost = (float) $matchedRate['total_charge'];
    //         }
    //     }

    //     // ===== FINAL TOTAL =====
    //     $calculatedTotal += $shippingCost;
    //     $convertedCouponDiscount = round($discount * $exchangeRate, 6);
    //     $calculatedTotal -= $convertedCouponDiscount;
    //     $calculatedTotal -= $manualDiscount;

    //     if ($calculatedTotal < 0) {
    //         $calculatedTotal = 0;
    //     }

    //     // Order ID from payload only
    //     $orderId = $validated['orderId'] ?? null;

    //     Stripe::setApiKey(config('services.stripe.secret'));
    //     $stripeOptions = $this->connectedStripeOptions($request);

    //     try {
    //         DB::beginTransaction();

    //         $intent = PaymentIntent::create([
    //             'amount' => $request->amount,
    //             'currency' => $currencyCode,
    //             'payment_method' => $request->payment_method_id,
    //             'confirmation_method' => 'manual',
    //             'payment_method_types' => ['card'],
    //             'confirm' => true,
    //             'capture_method' => $captureMethod,
    //             'metadata' => [
    //                 'user_id'     => $user?->id,
    //                 'order_number'=> $orderId,   // ← jo payload se aaya wahi
    //                 'products'    => json_encode($validated['products']),
    //                 'currency_id' => $currency->id,
    //                 'coupon_id'   => $validated['coupon']['id'] ?? null,
    //             ],
    //         ], array_merge($stripeOptions, [
    //             'idempotency_key' => 'payment_' . (string) ($request->header('Idempotency-Key') ?: ($request->input('checkout_id') ?: Str::uuid()))
    //         ]));

    //         if (in_array($intent->status, ['requires_action', 'requires_source_action'])) {
    //             DB::commit();
    //             return response()->json([
    //                 'status' => 'requires_action',
    //                 'payment_intent_client_secret' => $intent->client_secret
    //             ]);
    //         }

    //         $expectedStatus = $captureMethod === 'automatic'
    //             ? 'succeeded'
    //             : 'requires_capture';

    //         if ($intent->status !== $expectedStatus) {
    //             DB::rollBack();
    //             return response()->json([
    //                 'status' => 'error',
    //                 'message' => 'Payment processing failed. Status: ' . $intent->status,
    //             ], 400);
    //         }

    //         $riskScore = null;
    //         $riskLevel = null;

    //         $charge = $intent->latest_charge
    //             ? \Stripe\Charge::retrieve($intent->latest_charge, [], $stripeOptions)
    //             : null;

    //         if ($charge && $charge->outcome) {
    //             $riskScore = $charge->outcome->risk_score ?? null;
    //             $riskLevel = $charge->outcome->risk_level ?? null;
    //         }

    //         DB::commit();

    //         return response()->json([
    //             'status' => $captureMethod === 'automatic' ? 'completed' : 'authorized',
    //             'message' => $captureMethod === 'automatic'
    //                 ? 'Payment completed successfully.'
    //                 : 'Payment authorized (on hold). Capture pending.',
    //             'amount'             => $intent->amount,
    //             'payment_intent_id'  => $intent->id,
    //             'payment_status'     => $intent->status,
    //             'capture_method'     => $captureMethod,
    //             'risk_score'         => $riskScore,
    //             'risk_level'         => $riskLevel,
    //             'order_number'        => $orderId,
    //         ]);
    //     } catch (\Stripe\Exception\CardException $e) {
    //         DB::rollBack();
    //         return response()->json([
    //             'status' => 'error',
    //             'message' => $e->getError()->message
    //         ], 402);
    //     } catch (\Exception $e) {
    //         DB::rollBack();
    //         return response()->json([
    //             'status' => 'error',
    //             'message' => $e->getMessage()
    //         ], 500);
    //     }
    // }

    /**
     * 💰 Capture - Actually charge the held payment
     * ADMIN ONLY - route middleware se protect hoga
     */
    // public function capturePayment(Request $request)
    // {
    //     $request->validate([
    //         'payment_intent_id'  => 'nullable',
    //         'payment_intent_ids' => 'nullable|array',
    //         'amount_to_capture'  => 'nullable|integer',
    //     ]);

    //     $intentIds = [];

    //     if ($request->filled('payment_intent_id')) {
    //         $single = $request->input('payment_intent_id');
    //         $intentIds = is_array($single) ? $single : [$single];
    //     }

    //     if ($request->filled('payment_intent_ids') && is_array($request->payment_intent_ids)) {
    //         $intentIds = array_merge($intentIds, $request->payment_intent_ids);
    //     }

    //     $intentIds = array_values(array_unique(array_filter(array_map('trim', $intentIds))));

    //     if (empty($intentIds)) {
    //         return response()->json([
    //             'status'  => false,
    //             'message' => 'Please provide payment_intent_id.',
    //         ], 422);
    //     }

    //     Stripe::setApiKey(config('services.stripe.secret'));
    //     $stripeOptions = $this->connectedStripeOptions($request);

    //     $results      = [];
    //     $successCount = 0;
    //     $failedCount  = 0;

    //     foreach ($intentIds as $intentId) {
    //         try {
    //             $payment = Payment::where('stripe_session_id', $intentId)->first();

    //             if (!$payment) {
    //                 $failedCount++;
    //                 $results[] = [
    //                     'payment_intent_id' => $intentId,
    //                     'status'            => false,
    //                     'message'           => 'Payment record not found.',
    //                 ];
    //                 continue;
    //             }

    //             if ($payment->payment_status === 'completed') {
    //                 $failedCount++;
    //                 $results[] = [
    //                     'payment_intent_id' => $intentId,
    //                     'order_id'          => $payment->order_id,
    //                     'status'            => false,
    //                     'message'           => 'Payment already captured.',
    //                 ];
    //                 continue;
    //             }

    //             $intent = PaymentIntent::retrieve($intentId, [], $stripeOptions);

    //             if ($intent->status !== 'requires_capture') {
    //                 $failedCount++;
    //                 $results[] = [
    //                     'payment_intent_id' => $intentId,
    //                     'order_id'          => $payment->order_id,
    //                     'status'            => false,
    //                     'message'           => 'Payment cannot be captured. Current status: ' . $intent->status,
    //                 ];
    //                 continue;
    //             }

    //             $captureParams = [];
    //             if (count($intentIds) === 1 && $request->has('amount_to_capture') && $request->amount_to_capture > 0) {
    //                 $captureParams['amount_to_capture'] = $request->amount_to_capture;
    //             }

    //             $captured = $intent->capture($captureParams, $stripeOptions);

    //             $payment->update([
    //                 'payment_status' => 'completed',
    //             ]);


    //             $storeId = current_store_id();
    //             event(new \App\Events\RealtimeStatsUpdated((int) $storeId));

    //             OrderTimeline::addEvent($payment->order_id, $storeId, 'payment_captured', 'Capture request successfully processed for the order #' . ($payment->order->order_number ?? $payment->order_id), [
    //                 'source'         => 'Credit Card (via Stripe)',
    //                 'payment_intent' => $intentId,
    //                 'amount'         => '$' . number_format($captured->amount_received / 100, 2),
    //             ], 'payment');

    //             $order = $payment->order;
    //             if ($order) {
    //                 $previousStatus = $order->status;
    //                 $order->update(['status' => 'Awaiting Fulfillment']);

    //                 OrderTimeline::addEvent($order->id, $storeId, 'status_changed', 'Order status changed', [
    //                     'previous_status' => $previousStatus,
    //                     'new_status'      => 'Awaiting Fulfillment',
    //                 ], 'dot');
    //             }

    //             $successCount++;
    //             $results[] = [
    //                 'payment_intent_id' => $intentId,
    //                 'order_id'          => $payment->order_id,
    //                 'status'            => true,
    //                 'message'           => 'Payment captured successfully.',
    //                 'amount_captured'   => $captured->amount_received,
    //                 'payment_status'    => $captured->status,
    //             ];
    //         } catch (\Stripe\Exception\CardException $e) {
    //             $failedCount++;
    //             $results[] = [
    //                 'payment_intent_id' => $intentId,
    //                 'status'            => false,
    //                 'message'           => $e->getError()->message,
    //             ];
    //         } catch (\Exception $e) {
    //             $failedCount++;
    //             $results[] = [
    //                 'payment_intent_id' => $intentId,
    //                 'status'            => false,
    //                 'message'           => $e->getMessage(),
    //             ];
    //         }
    //     }

    //     $isSingle = count($intentIds) === 1;
    //     $first    = $results[0];

    //     if ($isSingle) {
    //         return response()->json([
    //             'status'          => $first['status'],
    //             'message'         => $first['message'],
    //             'amount_captured' => $first['amount_captured'] ?? null,
    //             'payment_status'  => $first['payment_status'] ?? null,
    //             'order_id'        => $first['order_id'] ?? null,
    //         ], $first['status'] ? 200 : 400);
    //     }

    //     return response()->json([
    //         'status'         => $failedCount === 0,
    //         'message'        => $successCount . ' captured, ' . $failedCount . ' failed.',
    //         'success_count'  => $successCount,
    //         'failed_count'   => $failedCount,
    //         'data'           => $results,
    //     ]);
    // }



    /**
     * System log (error) for a failed capture from the dashboard. Fail-safe.
     */
    private function logCaptureFailed(string $intentId, string $error, \Throwable $e): void
    {
        try {
            $payment = Payment::where('stripe_session_id', $intentId)->first();
            $order   = $payment?->order;

            \App\Services\StoreLogService::paymentFailed(
                $order,
                app(\App\Services\StoreIdentity::class)->storeIdForRequest(request()),
                'Payment capture failed: ' . $error,
                array_merge(['transaction_id' => $intentId], \App\Services\StoreLogService::stripeErrorData($e), [
                    'payment_method' => 'card',
                ]),
                [
                    'user_id' => auth('sanctum')->id(),
                    'email'   => $order ? ($order->billing_address['email'] ?? null) : null,
                ]
            );
        } catch (\Throwable $logEx) {
            \Illuminate\Support\Facades\Log::warning('Capture failure store log failed', ['error' => $logEx->getMessage()]);
        }
    }

    /**
     * Order status email after a capture moved the order to Awaiting
     * Fulfillment: the same email, template toggle, admin copy, timeline
     * entry and store log as a manual status change
     * (OrderController status update). A mail failure is logged and never
     * fails the capture, which Stripe has already completed.
     */
    private function sendCaptureStatusEmail(Order $order, int $storeId): void
    {
        $newStatus = 'Awaiting Fulfillment';
        $customerEmail = null;
        $sendCustomerEmail = false;
        $customerEmailSent = false;

        try {
            $order->load('billingInformation', 'customer');

            $customerEmail = $order->billingInformation->email
                ?? $order->customer->email
                ?? null;

            if (!$customerEmail) {
                return;
            }

            // Customer copy follows the store's "Order Status Update" toggle; admin copy always sent.
            $sendCustomerEmail = app(\App\Services\TransactionalEmailService::class)
                ->isEnabled($storeId, \App\Mail\OrderStatusUpdatedMail::templateKeyFor($newStatus));

            if ($sendCustomerEmail) {
                \Illuminate\Support\Facades\Mail::to($customerEmail)
                    ->send(new \App\Mail\OrderStatusUpdatedMail($order, $newStatus, $storeId));
                $customerEmailSent = true;

                \App\Services\StoreLogService::orderEmail($order, 'Order status update email (' . $newStatus . ')', $customerEmail, null, [
                    'user_id' => auth('sanctum')->id(),
                ]);
            }

            // Admin copy: the store's Administrator's Email, else MAIL_FROM_SB_ADMIN; skipped when neither.
            $adminEmail = app(\App\Services\StoreMiscellaneousSettings::class)->adminNotificationEmail($storeId);
            if ($adminEmail) {
                \Illuminate\Support\Facades\Mail::to($adminEmail)
                    ->send(new \App\Mail\OrderStatusUpdatedMail($order, $newStatus, $storeId));
            }

            if ($sendCustomerEmail) {
                OrderTimeline::addEvent($order->id, $storeId, 'email_sent', 'Status update email sent', [
                    'email'  => $customerEmail,
                    'status' => $newStatus,
                ], 'email');
            }
        } catch (\Throwable $mailError) {
            Log::error('ORDER STATUS EMAIL FAILED', [
                'error'  => $mailError->getMessage(),
                'order'  => $order->order_number,
                'status' => $newStatus,
                'email'  => $customerEmail,
                'source' => 'payment_capture',
            ]);

            if ($sendCustomerEmail && !$customerEmailSent) {
                try {
                    \App\Services\StoreLogService::orderEmail($order, 'Order status update email (' . $newStatus . ')', $customerEmail, $mailError->getMessage(), [
                        'user_id' => auth('sanctum')->id(),
                    ]);
                } catch (\Throwable $logError) {
                    Log::warning('Capture status email store log failed', ['error' => $logError->getMessage()]);
                }
            }
        }
    }

    public function capturePayment(Request $request)
    {
        $request->validate([
            'payment_intent_id'  => 'nullable',
            'payment_intent_ids' => 'nullable|array',
            'amount_to_capture'  => 'nullable|integer|min:1',
        ]);

        $intentIds = [];

        if ($request->filled('payment_intent_id')) {
            $single = $request->input('payment_intent_id');
            $intentIds = is_array($single) ? $single : [$single];
        }

        if ($request->filled('payment_intent_ids') && is_array($request->payment_intent_ids)) {
            $intentIds = array_merge($intentIds, $request->payment_intent_ids);
        }

        $intentIds = array_values(array_unique(array_filter(
            array_map('trim', $intentIds)
        )));

        if (empty($intentIds)) {
            return response()->json([
                'status'  => false,
                'message' => 'Please provide payment_intent_id.',
            ], 422);
        }

        $results = [];
        $successCount = 0;
        $failedCount = 0;

        foreach ($intentIds as $intentId) {
            // Store logs: true once Stripe confirms the capture (failures after that are not payment failures).
            $captureSucceeded = false;

            try {
                // Only this store's payments can be captured (no IDOR on
                // another store's intent id).
                $payment = Payment::where(
                    'stripe_session_id',
                    $intentId
                )->whereHas('order', fn ($query) => $query->where('store_id', current_store_id()))
                    ->first();

                if (!$payment) {
                    $failedCount++;

                    $results[] = [
                        'payment_intent_id' => $intentId,
                        'status' => false,
                        'message' => 'Payment record not found.',
                    ];

                    continue;
                }

                $stripeOptions = $this->connectedStripeOptions($request, null, $payment);

                if ($payment->payment_status === 'completed') {
                    $failedCount++;

                    $results[] = [
                        'payment_intent_id' => $intentId,
                        // Public order id (order number); payments.order_id stays internal.
                        'order_id' => $payment->order?->public_id,
                        'status' => false,
                        'message' => 'Payment already captured.',
                    ];

                    continue;
                }

                // ECOMAPI-14: a refunded or cancelled payment cannot be captured.
                if (!\App\Services\StripeWebhookPaymentGuard::paymentIsOpen($payment)) {
                    $failedCount++;

                    $results[] = [
                        'payment_intent_id' => $intentId,
                        'order_id' => $payment->order?->public_id,
                        'status' => false,
                        'message' => 'Payment cannot be captured. Current status: ' . $payment->payment_status,
                    ];

                    continue;
                }

                // retrieve($id, $opts): the account context must be the
                // second argument or the read goes to the platform account.
                $intent = PaymentIntent::retrieve(
                    $intentId,
                    $stripeOptions
                );

                if ($intent->status !== 'requires_capture') {
                    $failedCount++;

                    $results[] = [
                        'payment_intent_id' => $intentId,
                        'order_id' => $payment->order?->public_id,
                        'status' => false,
                        'message' => 'Payment cannot be captured. Current status: ' . $intent->status,
                    ];

                    continue;
                }

                $captureParams = [];

                if (
                    count($intentIds) === 1 &&
                    $request->has('amount_to_capture') &&
                    $request->amount_to_capture > 0
                ) {
                    $captureParams['amount_to_capture'] =
                        (int) $request->amount_to_capture;
                }

                $captured = $intent->capture(
                    $captureParams,
                    $stripeOptions
                );

                if ($captured->status !== 'succeeded') {
                    throw new \RuntimeException(
                        'Stripe capture did not complete. Status: ' . $captured->status
                    );
                }

                $captureSucceeded = true;

                $payment->update([
                    'payment_status' => 'completed',
                ]);

                $order = $payment->order;
                $storeId = $order?->store_id;

                if ($storeId) {
                    event(new \App\Events\RealtimeStatsUpdated((int) $storeId));
                }

                if ($order) {
                    $previousStatus = $order->status;

                    if ($previousStatus !== 'Awaiting Fulfillment') {
                        $order->update([
                            'status' => 'Awaiting Fulfillment',
                        ]);

                        OrderTimeline::addEvent(
                            $order->id,
                            $storeId,
                            'payment_captured',
                            'Payment captured successfully for order #' . (
                                $order->order_number ?? $order->id
                            ),
                            [
                                'source' => 'Credit Card (via Stripe)',
                                'payment_intent' => $intentId,
                                'amount' => app(\App\Services\CurrencyPrecision::class)->format(
                                    app(\App\Services\CurrencyConverter::class)->fromMinorUnits($captured->amount_received ?? 0, (string) ($captured->currency ?? $order->currency_code)),
                                    $storeId,
                                    strtoupper((string) ($captured->currency ?? $order->currency_code))
                                ),
                            ],
                            'payment'
                        );

                        OrderTimeline::addEvent(
                            $order->id,
                            $storeId,
                            'status_changed',
                            'Order status changed',
                            [
                                'previous_status' => $previousStatus,
                                'new_status' => 'Awaiting Fulfillment',
                            ],
                            'dot'
                        );

                        // Same customer email as a manual change to Awaiting Fulfillment.
                        // A store with saved Order notifications settings already got it
                        // from OrderStatusNotificationObserver (if that status is on).
                        if (!app(\App\Services\OrderStatusNotificationService::class)->hasSettings($storeId)) {
                            $this->sendCaptureStatusEmail($order, (int) $storeId);
                        }
                    }

                    // ===================== STORE LOGS (payment captured from dashboard) =====================
                    try {
                        $capturedAmount = (float) app(\App\Services\CurrencyConverter::class)->fromMinorUnits($captured->amount_received ?? 0, (string) ($captured->currency ?? $order->currency_code));
                        \App\Services\StoreLogService::payment(
                            $order,
                            'success',
                            'Payment with Credit Card (via Stripe) has been captured successfully for Order ID: '
                                . \App\Services\StoreLogService::orderNumber($order),
                            [
                                'transaction_id' => $intentId,
                                'status'         => 'completed',
                                'amount'         => $capturedAmount,
                                'currency'       => strtoupper((string) ($captured->currency ?? $order->currency_code ?? '')),
                                'payment_method' => 'card',
                                'message'        => 'Payment captured successfully',
                            ],
                            [
                                'user_id' => auth('sanctum')->id(),
                                'email'   => $order->billing_address['email'] ?? null,
                            ]
                        );
                        \App\Services\StoreLogService::staffPaymentCaptured($order, (float) $capturedAmount, $previousStatus);
                    } catch (\Throwable $logEx) {
                        \Illuminate\Support\Facades\Log::warning('Capture store log failed', ['error' => $logEx->getMessage()]);
                    }
                    // ===================== STORE LOGS END =====================
                }

                $successCount++;

                $results[] = [
                    'payment_intent_id' => $intentId,
                    'order_id' => $payment->order?->public_id,
                    'status' => true,
                    'message' => 'Payment captured successfully.',
                    'amount_captured' => $captured->amount_received,
                    'payment_status' => $captured->status,
                ];
            } catch (\Stripe\Exception\CardException $e) {
                $failedCount++;

                $this->logCaptureFailed($intentId, $e->getError()->message ?? $e->getMessage(), $e);

                $results[] = [
                    'payment_intent_id' => $intentId,
                    'status' => false,
                    'message' => $e->getError()->message,
                ];
            } catch (\Throwable $e) {
                $failedCount++;

                \Log::error('Stripe payment capture failed.', [
                    'payment_intent_id' => $intentId,
                    'error' => $e->getMessage(),
                ]);

                // Only Stripe / capture-status failures; DB errors after a successful capture are not payment failures.
                if (!$captureSucceeded && ($e instanceof \Stripe\Exception\ApiErrorException || $e instanceof \RuntimeException)) {
                    $this->logCaptureFailed($intentId, $e->getMessage(), $e);
                }

                $results[] = [
                    'payment_intent_id' => $intentId,
                    'status' => false,
                    'message' => 'Payment capture failed. Please check the payment status before retrying.',
                ];
            }
        }

        $isSingle = count($intentIds) === 1;
        $first = $results[0];

        if ($isSingle) {
            return response()->json([
                'status' => $first['status'],
                'message' => $first['message'],
                'amount_captured' => $first['amount_captured'] ?? null,
                'payment_status' => $first['payment_status'] ?? null,
                'order_id' => $first['order_id'] ?? null,
            ], $first['status'] ? 200 : 400);
        }

        return response()->json([
            'status' => $failedCount === 0,
            'message' => $successCount . ' captured, ' . $failedCount . ' failed.',
            'success_count' => $successCount,
            'failed_count' => $failedCount,
            'data' => $results,
        ]);
    }

    /**
     * 📩 Stripe Webhook to update order/payment status
     */
    // public function handleWebhook(Request $request)
    // {
    //     $payload = @file_get_contents('php://input');
    //     $sig_header = $_SERVER['HTTP_STRIPE_SIGNATURE'] ?? null;
    //     $endpoint_secret = env('STRIPE_WEBHOOK_SECRET');

    //     try {
    //         $event = Webhook::constructEvent(
    //             $payload,
    //             $sig_header,
    //             $endpoint_secret
    //         );
    //     } catch (\Exception $e) {
    //         \Log::error('Stripe webhook verification failed:', ['error' => $e->getMessage()]);
    //         return response()->json(['error' => $e->getMessage()], 400);
    //     }

    //     if ($event->type === 'payment_intent.succeeded') {
    //         $intent = $event->data->object;

    //         $payment = Payment::where('stripe_session_id', $intent->id)->first();
    //         if ($payment) {
    //             $payment->update(['payment_status' => 'completed']);

    //             $order = $payment->order;
    //             if ($order) {
    //                 $order->update(['status' => 'Awaiting Fulfillment']);
    //             }
    //         }
    //     }

    //     if ($event->type === 'payment_intent.canceled') {
    //         $intent = $event->data->object;

    //         $payment = Payment::where('stripe_session_id', $intent->id)->first();
    //         if ($payment && $payment->payment_status === 'authorized') {
    //             $payment->update(['payment_status' => 'expired']);

    //             $order = $payment->order;
    //             if ($order) {
    //                 $order->update(['status' => 'Payment Expired']);
    //             }
    //         }
    //     }

    //     return response()->json(['status' => 'success']);
    // }

    // public function handleWebhook(Request $request)
    // {
    //     $payload = $request->getContent();

    //     $sigHeader = $request->header('Stripe-Signature');

    //     $endpointSecret = config('services.stripe.webhook_secret')
    //         ?? env('STRIPE_WEBHOOK_SECRET');

    //     try {

    //         $event = Webhook::constructEvent(
    //             $payload,
    //             $sigHeader,
    //             $endpointSecret
    //         );
    //     } catch (\UnexpectedValueException $e) {

    //         \Log::error('Stripe webhook invalid payload', [
    //             'error' => $e->getMessage(),
    //         ]);

    //         return response()->json([
    //             'error' => 'Invalid payload',
    //         ], 400);
    //     } catch (\Stripe\Exception\SignatureVerificationException $e) {

    //         \Log::error('Stripe webhook signature verification failed', [
    //             'error' => $e->getMessage(),
    //         ]);

    //         return response()->json([
    //             'error' => 'Invalid signature',
    //         ], 400);
    //     }

    //     try {

    //         /*
    //         |--------------------------------------------------------------------------
    //         | PAYMENT AUTHORIZED
    //         |--------------------------------------------------------------------------
    //         |
    //         | Manual capture PaymentIntent becomes capturable.
    //         |
    //         */

    //         if ($event->type === 'payment_intent.amount_capturable_updated') {

    //             $intent = $event->data->object;

    //             $payment = Payment::where(
    //                 'stripe_session_id',
    //                 $intent->id
    //             )->first();

    //             if ($payment) {

    //                 $payment->update([
    //                     'payment_status' => 'authorized',
    //                 ]);

    //                 \Log::info(
    //                     'Stripe Payment authorized',
    //                     [
    //                         'payment_intent_id' => $intent->id,
    //                         'order_id' => $payment->order_id,
    //                     ]
    //                 );
    //             }
    //         }


    //         /*
    //         |--------------------------------------------------------------------------
    //         | PAYMENT CAPTURED
    //         |--------------------------------------------------------------------------
    //         */ elseif ($event->type === 'payment_intent.succeeded') {

    //             $intent = $event->data->object;

    //             $payment = Payment::where(
    //                 'stripe_session_id',
    //                 $intent->id
    //             )->first();

    //             if ($payment) {

    //                 /*
    //                 |--------------------------------------------------------------------------
    //                 | Idempotency protection
    //                 |--------------------------------------------------------------------------
    //                 */

    //                 if ($payment->payment_status !== 'completed') {

    //                     $payment->update([
    //                         'payment_status' => 'completed',
    //                     ]);

    //                     $order = $payment->order;

    //                     if ($order) {

    //                         $previousStatus = $order->status;

    //                         $order->update([
    //                             'status' => 'Awaiting Fulfillment',
    //                         ]);

    //                         /*
    //                         |--------------------------------------------------------------------------
    //                         | Timeline
    //                         |--------------------------------------------------------------------------
    //                         */

    //                         try {

    //                             $storeId = current_store_id();

    //                             OrderTimeline::addEvent(
    //                                 $order->id,
    //                                 $storeId,
    //                                 'payment_captured',
    //                                 'Payment captured successfully.',
    //                                 [
    //                                     'source' => 'Express Checkout via Stripe',
    //                                     'payment_intent' => $intent->id,
    //                                     'amount' => '$' . number_format(
    //                                         ($intent->amount_received ?? $intent->amount) / 100,
    //                                         2
    //                                     ),
    //                                 ],
    //                                 'payment'
    //                             );

    //                             OrderTimeline::addEvent(
    //                                 $order->id,
    //                                 $storeId,
    //                                 'status_changed',
    //                                 'Order status changed',
    //                                 [
    //                                     'previous_status' => $previousStatus,
    //                                     'new_status' => 'Awaiting Fulfillment',
    //                                 ],
    //                                 'dot'
    //                             );
    //                         } catch (\Throwable $timelineException) {

    //                             \Log::warning(
    //                                 'Unable to create Express Checkout order timeline',
    //                                 [
    //                                     'error' => $timelineException->getMessage(),
    //                                 ]
    //                             );
    //                         }
    //                     }
    //                 }
    //             }
    //         }


    //         /*
    //         |--------------------------------------------------------------------------
    //         | PAYMENT CANCELED
    //         |--------------------------------------------------------------------------
    //         */ elseif ($event->type === 'payment_intent.canceled') {

    //             $intent = $event->data->object;

    //             $payment = Payment::where(
    //                 'stripe_session_id',
    //                 $intent->id
    //             )->first();

    //             if ($payment) {

    //                 if (
    //                     in_array(
    //                         $payment->payment_status,
    //                         ['pending', 'authorized']
    //                     )
    //                 ) {

    //                     $payment->update([
    //                         'payment_status' => 'expired',
    //                     ]);

    //                     $order = $payment->order;

    //                     if ($order) {

    //                         $order->update([
    //                             'status' => 'Payment Expired',
    //                         ]);
    //                     }
    //                 }
    //             }
    //         }


    //         /*
    //         |--------------------------------------------------------------------------
    //         | PAYMENT FAILED
    //         |--------------------------------------------------------------------------
    //         */ elseif ($event->type === 'payment_intent.payment_failed') {

    //             $intent = $event->data->object;

    //             $payment = Payment::where(
    //                 'stripe_session_id',
    //                 $intent->id
    //             )->first();

    //             if ($payment) {

    //                 $payment->update([
    //                     'payment_status' => 'failed',
    //                 ]);

    //                 $order = $payment->order;

    //                 if ($order) {

    //                     $order->update([
    //                         'status' => 'Payment Failed',
    //                     ]);
    //                 }
    //             }
    //         }
    //     } catch (\Throwable $e) {

    //         \Log::error(
    //             'Stripe webhook processing error',
    //             [
    //                 'event_type' => $event->type ?? null,
    //                 'error' => $e->getMessage(),
    //                 'trace' => $e->getTraceAsString(),
    //             ]
    //         );

    //         /*
    //         |--------------------------------------------------------------------------
    //         | Return 200 only if you intentionally don't want Stripe retrying.
    //         |
    //         | For critical processing errors, returning 500 lets Stripe retry.
    //         |--------------------------------------------------------------------------
    //         */

    //         return response()->json([
    //             'error' => 'Webhook processing failed',
    //         ], 500);
    //     }

    //     return response()->json([
    //         'status' => 'success',
    //     ]);
    // }


    public function handleWebhook(
        Request $request,
        string $storeHash,
        string $environment
    ) {
        $resolver = app(TenantCredentialResolver::class);
        $endpoint = null;
        $store = null;

        if (!in_array($environment, ['test', 'live'], true)) {
            return response()->json([
                'error' => 'Invalid webhook environment.',
            ], 400);
        }

        $payload = $request->getContent();
        $sigHeader = $request->header('Stripe-Signature');

        if (empty($sigHeader)) {
            return response()->json([
                'error' => 'Missing Stripe signature.',
            ], 400);
        }

        try {
            // Resolve the tenant using the store hash.
            $store = $resolver->connectByStoreHash($storeHash);
            $storeId = app(\App\Services\StoreIdentity::class)->storeId($store);
            if ($storeId === null) {
                throw new \RuntimeException('The store has no store ID (legacy_store_id).');
            }

            // Find this store's webhook configuration.
            $endpoint = StoreStripeWebhookEndpoint::forStore($storeId)
                ->forEnvironment($environment)
                ->first();

            if ($endpoint && !$endpoint->is_enabled) {
                return response()->json([
                    'error' => 'This webhook endpoint is disabled.',
                ], 403);
            }
            
            // Prefer the store-specific signing secret.
            $endpointSecret = $endpoint?->signing_secret;

            // Fall back to the matching platform environment secret.
            if (empty($endpointSecret)) {
                $stripeEnvironment = $environment === 'live'
                    ? 'live'
                    : 'sandbox';

                $endpointSecret = config(
                    "services.stripe.connect.{$stripeEnvironment}.webhook_secret"
                );

                // Backward compatibility for existing Sandbox webhooks.
                if (
                    empty($endpointSecret) &&
                    $stripeEnvironment === 'sandbox'
                ) {
                    $endpointSecret = config('services.stripe.webhook_secret');
                }
            }


            if (empty($endpointSecret)) {
                Log::error('Stripe webhook signing secret is not configured.', [
                    'store_id' => $storeId,
                    'environment' => $environment,
                ]);

                return response()->json([
                    'error' => 'Webhook signing secret is not configured.',
                ], 500);
            }

            // Verify Stripe signature.
            try {
                $event = Webhook::constructEvent(
                    $payload,
                    $sigHeader,
                    $endpointSecret
                );
            } catch (\UnexpectedValueException $e) {
                Log::warning('Stripe webhook invalid payload.', [
                    'store_id' => $storeId,
                    'error' => $e->getMessage(),
                ]);

                return response()->json([
                    'error' => 'Invalid payload.',
                ], 400);
            } catch (\Stripe\Exception\SignatureVerificationException $e) {
                Log::warning('Stripe webhook signature verification failed.', [
                    'store_id' => $storeId,
                    'environment' => $environment,
                ]);

                return response()->json([
                    'error' => 'Invalid signature.',
                ], 400);
            }

            // The first event signed with the store's own secret proves the
            // secret saved in the dashboard matches the endpoint in Stripe.
            if ($endpoint && !$endpoint->is_verified && !empty($endpoint->signing_secret)) {
                $endpoint->forceFill(['is_verified' => true])->save();
            }

            // Prevent test events from being processed by live endpoints
            // and live events from being processed by test endpoints.
            $eventIsLive = (bool) ($event->livemode ?? false);

            if (
                ($environment === 'live' && !$eventIsLive) ||
                ($environment === 'test' && $eventIsLive)
            ) {
                Log::warning('Stripe webhook environment mismatch.', [
                    'store_id' => $storeId,
                    'environment' => $environment,
                    'event_livemode' => $eventIsLive,
                ]);

                return response()->json([
                    'error' => 'Webhook environment mismatch.',
                ], 400);
            }

            // Storefront Checkout Sessions created on the platform account
            // (Stripe Connect disabled). Sessions of connected accounts
            // arrive through the Connect webhook instead.
            if (\App\Services\StripeCheckoutSessionWebhook::handles($event)) {
                $ledger = app(\App\Services\StripeWebhookEventLedger::class);
                $claim = $ledger->claim($storeId, $event, 'platform');
                if ($claim === \App\Services\StripeWebhookEventLedger::DUPLICATE) {
                    return response()->json(['status' => 'success', 'message' => 'Event already processed.']);
                }
                if ($claim === \App\Services\StripeWebhookEventLedger::IN_PROGRESS) {
                    return response()->json(['error' => 'Event is being processed.'], 409);
                }
                $claimedEventId = (string) $event->id;

                $outcome = app(\App\Services\StripeCheckoutSessionWebhook::class)
                    ->handle($event, $storeId, $store, isset($event->account) ? (string) $event->account : null);

                if (!$ledger->markProcessed($storeId, $claimedEventId)) {
                    return response()->json(['error' => 'Event claim ownership was lost.'], 409);
                }
                $claimedEventId = null;

                return response()->json(['status' => 'success', 'message' => 'Checkout Session event: ' . $outcome . '.']);
            }

            $intent = $event->data->object ?? null;

            // Charge events (e.g. charge.refunded) reference their intent.
            $paymentIntentId = ($intent->object ?? null) === 'charge'
                ? ($intent->payment_intent ?? null)
                : ($intent->id ?? null);

            if (!is_string($paymentIntentId) || !str_starts_with($paymentIntentId, 'pi_')) {
                return response()->json([
                    'status' => 'success',
                    'message' => 'Event does not contain a PaymentIntent.',
                ]);
            }

            $payment = Payment::where(
                'stripe_session_id',
                $paymentIntentId
            )->first();

            // The payment must belong to an order of this store.
            if ($payment && $payment->order && (int) $payment->order->store_id !== (int) $storeId) {
                Log::warning('Stripe webhook payment belongs to another store.', [
                    'store_id' => $storeId,
                    'payment_id' => $payment->id,
                ]);
                $payment = null;
            }

            if (!$payment) {
                Log::warning('Stripe webhook payment record not found.', [
                    'store_id' => $storeId,
                    'payment_intent_id' => $paymentIntentId,
                    'event_type' => $event->type,
                ]);

                // Success events can arrive before checkout commits its
                // payment row, so ask Stripe to retry those. Failure or
                // cancellation of an intent whose checkout was rolled back
                // (declines, abandoned 3D Secure, released holds) has no
                // payment row by design and is acknowledged.
                // ECOMAPI-14: only this store's own recent checkout intents
                // are retried; other events are acknowledged, otherwise
                // Stripe redelivers them for days (retry storm).
                if (\App\Services\StripeWebhookPaymentGuard::shouldRetryUnmatched($event, $intent, (int) $storeId)) {
                    return response()->json([
                        'error' => 'Payment record not found yet.',
                    ], 500);
                }

                return response()->json([
                    'status' => 'success',
                    'message' => 'No matching payment for this event.',
                ]);
            }

            $eventAccount = $event->account ?? null;
            if ($eventAccount) {
                try {
                    $paymentConnection = app(\App\Services\StripeCurrencyConnectionResolver::class)->resolveForPayment($payment);
                } catch (\Throwable) {
                    $paymentConnection = null;
                }
                if (!$paymentConnection || !hash_equals((string) $paymentConnection['stripeAccountId'], (string) $eventAccount)) {
                    Log::warning('Stripe webhook account does not match payment snapshot.', [
                        'store_id' => $storeId,
                        'payment_id' => $payment->id,
                    ]);
                    return response()->json(['error' => 'Payment account mismatch.'], 400);
                }
            }
            if ($payment->stripe_livemode !== null && (bool) $payment->stripe_livemode !== $eventIsLive) {
                return response()->json(['error' => 'Payment environment mismatch.'], 400);
            }

            $order = $payment->order;
            $orderStoreId = (int) ($order?->store_id ?? $storeId);

            // Apply each Stripe event at most once (Stripe redelivers).
            $ledger = app(\App\Services\StripeWebhookEventLedger::class);
            $claim = $ledger->claim($storeId, $event, 'platform');
            if ($claim === \App\Services\StripeWebhookEventLedger::DUPLICATE) {
                return response()->json(['status' => 'success', 'message' => 'Event already processed.']);
            }
            if ($claim === \App\Services\StripeWebhookEventLedger::IN_PROGRESS) {
                return response()->json(['error' => 'Event is being processed.'], 409);
            }
            $claimedEventId = (string) $event->id;
            if (!$ledger->ownsClaim($storeId, $claimedEventId)) {
                return response()->json(['error' => 'Event claim ownership was lost.'], 409);
            }

            // ECOMAPI-14: never apply an intent in a different currency.
            $intentMatches = ($intent->object ?? null) !== 'payment_intent'
                || \App\Services\StripeWebhookPaymentGuard::intentMatchesPayment($payment, $intent, $claimedEventId);

            switch ($intentMatches ? $event->type : 'ignored') {
                case 'charge.refunded':
                    app(\App\Services\StripeRefundWebhookRecorder::class)
                        ->record($payment, $intent, $orderStoreId);

                    break;

                case 'payment_intent.amount_capturable_updated':

                    if (\App\Services\StripeWebhookPaymentGuard::paymentIsOpen($payment)) {
                        $payment->update([
                            'payment_status' => 'authorized',
                        ]);
                    }

                    Log::info('Stripe payment authorized.', [
                        'payment_intent_id' => $intent->id,
                        'order_id' => $payment->order_id,
                        'store_id' => $orderStoreId,
                    ]);

                    break;

                case 'payment_intent.succeeded':

                    // ECOMAPI-14: a late or replayed success must not reopen
                    // a refunded/cancelled payment or move a shipped order.
                    if (\App\Services\StripeWebhookPaymentGuard::paymentIsOpen($payment)) {
                        $payment->update([
                            'payment_status' => 'completed',
                        ]);
                    }

                    if ($order) {
                        $previousStatus = $order->status;

                        if ($previousStatus !== 'Awaiting Fulfillment' && \App\Services\StripeWebhookPaymentGuard::orderAwaitsPayment($order)) {
                            $order->update([
                                'status' => 'Awaiting Fulfillment',
                            ]);

                            try {
                                OrderTimeline::addEvent(
                                    $order->id,
                                    $orderStoreId,
                                    'payment_completed',
                                    'Payment completed successfully.',
                                    [
                                        'source' => 'Stripe',
                                        'payment_intent' => $intent->id,
                                        'amount' => app(\App\Services\CurrencyPrecision::class)->format(
                                            app(\App\Services\CurrencyConverter::class)->fromMinorUnits($intent->amount_received ?? $intent->amount ?? 0, (string) ($intent->currency ?? $order->currency_code)),
                                            $orderStoreId,
                                            strtoupper((string) ($intent->currency ?? $order->currency_code))
                                        ),
                                    ],
                                    'payment'
                                );

                                OrderTimeline::addEvent(
                                    $order->id,
                                    $orderStoreId,
                                    'status_changed',
                                    'Order status changed',
                                    [
                                        'previous_status' => $previousStatus,
                                        'new_status' => 'Awaiting Fulfillment',
                                    ],
                                    'dot'
                                );
                            } catch (\Throwable $timelineException) {
                                Log::warning(
                                    'Unable to create Stripe payment timeline.',
                                    [
                                        'order_id' => $order->id,
                                        'error' => $timelineException->getMessage(),
                                    ]
                                );
                            }
                        }
                    }

                    Log::info('Stripe payment completed.', [
                        'payment_intent_id' => $intent->id,
                        'order_id' => $payment->order_id,
                        'store_id' => $orderStoreId,
                    ]);

                    break;

                case 'payment_intent.canceled':

                    if (in_array(
                        $payment->payment_status,
                        ['pending', 'authorized'],
                        true
                    )) {
                        $payment->update([
                            'payment_status' => 'expired',
                        ]);

                        if (\App\Services\StripeWebhookPaymentGuard::orderAwaitsPayment($order)) {
                            $order->update([
                                'status' => 'Payment Expired',
                            ]);
                        }
                    }

                    break;

                case 'payment_intent.payment_failed':

                    if (\App\Services\StripeWebhookPaymentGuard::paymentIsOpen($payment)) {
                        $alreadyFailed = $payment->payment_status === 'failed';

                        $payment->update([
                            'payment_status' => 'failed',
                        ]);

                        if (\App\Services\StripeWebhookPaymentGuard::orderAwaitsPayment($order)) {
                            $order->update([
                                'status' => 'Payment Failed',
                            ]);
                        }

                        // System log once (Stripe may retry the same event).
                        if (!$alreadyFailed) {
                            \App\Services\StoreLogService::paymentFailed(
                                $order,
                                // Without an order, use the tenant (legacy) store id like other system logs.
                                (int) (!empty($store->legacy_store_id) ? $store->legacy_store_id : $orderStoreId),
                                $intent->last_payment_error->message ?? 'Payment failed (Stripe webhook)',
                                array_filter([
                                    'transaction_id' => $intent->id,
                                    'error_code'     => $intent->last_payment_error->code ?? null,
                                    'decline_code'   => $intent->last_payment_error->decline_code ?? null,
                                    'amount'         => isset($intent->amount) ? (float) app(\App\Services\CurrencyConverter::class)->fromMinorUnits($intent->amount, (string) ($intent->currency ?? '')) : null,
                                    'currency'       => isset($intent->currency) ? strtoupper($intent->currency) : null,
                                    'payment_method' => 'card',
                                    'source'         => 'webhook',
                                ], fn ($v) => $v !== null),
                                ['email' => $order ? ($order->billing_address['email'] ?? null) : null]
                            );
                        }
                    }

                    break;
            }

            if (!$ledger->markProcessed($storeId, $claimedEventId)) {
                return response()->json(['error' => 'Event claim ownership was lost.'], 409);
            }
            $claimedEventId = null;

            // Record the latest successfully processed event.
            if ($endpoint) {
                $endpoint->update([
                    'last_event_at' => now(),
                    'last_event_type' => $event->type,
                    'last_event_status' => 'processed',
                    'last_error' => null,
                ]);
            }

            return response()->json([
                'status' => 'success',
            ]);
        } catch (\Throwable $e) {
            Log::error('Stripe webhook processing failed.', [
                'store_hash' => $storeHash,
                'environment' => $environment,
                'event_type' => $event->type ?? null,
                'error' => $e->getMessage(),
            ]);

            // Let Stripe redeliver an event whose processing failed.
            if (!empty($claimedEventId) && isset($storeId)) {
                try {
                    ($ledger ?? app(\App\Services\StripeWebhookEventLedger::class))->release($storeId, $claimedEventId);
                } catch (\Throwable $releaseError) {
                    // The event stays claimed: Stripe's redeliveries are then
                    // refused as in progress. Make it visible for follow-up.
                    report($releaseError);
                    Log::critical('Stripe webhook claim could not be released; redeliveries of this event are refused until the claim goes stale.', [
                        'store_id' => $storeId,
                        'event_id' => $claimedEventId,
                    ]);
                }
            }

            if ($endpoint) {
                try {
                    $endpoint->update([
                        'last_event_at' => now(),
                        'last_event_type' => $event->type ?? null,
                        'last_event_status' => 'failed',
                        'last_error' => $e->getMessage(),
                    ]);
                } catch (\Throwable $trackingException) {
                    Log::warning('Unable to update webhook tracking.', [
                        'error' => $trackingException->getMessage(),
                    ]);
                }
            }

            return response()->json([
                'error' => 'Webhook processing failed.',
            ], 500);
        } finally {
            $resolver->disconnect();
        }
    }


    // Wallet Payment Functions

    /**
     * Create PaymentIntent for Express Checkout wallets.
     *
     * Supports:
     * - Apple Pay
     * - Google Pay
     * - Link
     * - PayPal
     * - Klarna
     * - Amazon Pay
     * - Other Stripe-supported Express Checkout methods
     */
    public function createExpressCheckoutIntent(Request $request)
    {
        // The signed-in shopper's draft (merchant quote): priced exactly as
        // place-order prices it. A draft of custom products only sends no
        // products (they come from the draft).
        $expressDraft = $this->expressCheckoutDraft($request);
        $validated = $request->validate([
            'products' => $this->expressProductsRule($expressDraft),
            'coupon' => 'nullable|array',
            'coupon.id' => 'required_with:coupon|integer',
            'coupon.couponCode' => 'required_with:coupon|string',

            'products.*.product_id' => [
                'required',
                'integer',
                'exists:products,id',
            ],

            'products.*.quantity' => [
                'required',
                'integer',
                'min:1',
            ],

            'shippingCost' => 'nullable|numeric|min:0',
            'methodId' => 'required|integer|min:1',
            'serviceType' => 'nullable|string|max:255',
            'destination' => 'required|array',
            'destination.country_code' => 'nullable|string|size:2',
            'destination.countryCode' => 'nullable|string|size:2',
            'destination.state' => 'nullable|string|max:255',
            'destination.city' => 'nullable|string|max:255',
            'destination.postal_code' => 'nullable|string|max:50',

            'discountAmount' => 'nullable|numeric|min:0',

            'manualDiscount' => 'nullable|numeric|min:0',

            'currency' => 'nullable|string|size:3',

            'isMultiAddress' => 'nullable|boolean',

            'destinations' => 'nullable|array',
        ]);

        try {

            // Store ID = stores.legacy_store_id of the X-Store-Hash store.
            $storeId = app(\App\Services\StoreIdentity::class)->storeIdForRequest($request);

            if (!$storeId) {
                return response()->json([
                    'status' => false,
                    'message' => 'Store not selected.',
                ], 400);
            }

            if (($validated['isMultiAddress'] ?? false) === true) {
                return response()->json(['status' => false, 'message' => 'Express checkout does not support multi-destination orders.'], 422);
            }

            // Settings > Checkout: wallets may be for signed-in customers only.
            $walletProblem = app(\App\Services\Checkout\CheckoutPolicy::class)
                ->walletProblem((int) $storeId, auth('sanctum')->user() === null);
            if ($walletProblem !== null) {
                return response()->json($walletProblem, 422);
            }

            // Same currency and pricing as place-order (expressCheckoutQuote),
            // so place-order can verify and record this intent.
            $quote = $this->expressCheckoutQuote((int) $storeId, $validated, $expressDraft, $request);
            if ($quote instanceof \Illuminate\Http\JsonResponse) {
                return $quote;
            }
            $paymentCurrency = $quote['currencyCode'];
            $shippingCost = $quote['shippingCost'];
            $totalAmount = $quote['totalAmount'];
            $stripeAmount = $quote['stripeAmount'];
            // ECOMAPI-05: client discounts are never applied (see the quote).
            $discountAmount = 0.0;
            $manualDiscount = 0.0;

            /*
            |--------------------------------------------------------------------------
            | Stripe
            |--------------------------------------------------------------------------
            */

            $stripeOptions = $this->connectedStripeOptions($request, $paymentCurrency);

            /*
            |--------------------------------------------------------------------------
            | PaymentIntent
            |--------------------------------------------------------------------------
            |
            | automatic_payment_methods allows Stripe to determine which
            | payment methods can be used.
            |
            | Express Checkout will then display the eligible wallet(s).
            |
            */

            $stripeSettings = app(StripePaymentSettingsResolver::class)
                ->resolve($storeId, $paymentCurrency);

            if (($stripeSettings['reason'] ?? null) === 'stripe_not_enabled_or_configured') {
                return response()->json([
                    'status' => false,
                    'message' => 'Stripe is not enabled for this currency.',
                ], 422);
            }

            $paymentIntentParameters = [
                'amount' => $stripeAmount,

                // The charge currency resolved by the quote (store default
                // when none is sent), never a hard-coded USD.
                'currency' => strtolower($paymentCurrency),

                /*
                * Capture behavior comes from this store's Stripe settings.
                *
                * authorize_capture = automatic
                * authorize_only    = manual
                */
                'capture_method' => $this->stripeCaptureMethodForStore(
                    $storeId,
                    $paymentCurrency
                ),

                'metadata' => [
                    'store_id' => (string) $storeId,
                    'checkout_type' => 'express_checkout',
                    'currency' => strtolower($paymentCurrency),
                ],
            ];

            if ($stripeSettings['active']) {
                $configuredOptions = $stripeSettings['settings']['paymentMethods'] ?? [];
                $paymentMethodTypes = [];
                if (($configuredOptions['card'] ?? false)
                    || ($configuredOptions['applePay'] ?? false)
                    || ($configuredOptions['googlePay'] ?? false)) {
                    $paymentMethodTypes[] = 'card';
                }
                // Same Link rule as the storefront and place-order
                // (StripePaymentSettingsResolver::linkAvailability).
                if ($stripeSettings['effective']['link'] ?? false) {
                    $paymentMethodTypes[] = 'link';
                }

                if ($paymentMethodTypes === []) {
                    return response()->json([
                        'status' => false,
                        'message' => 'No Stripe payment methods are enabled for this currency.',
                    ], 422);
                }

                $paymentMethodConfigurationId = $stripeSettings['settings']['paymentMethodConfigurationId'] ?? null;
                if ($paymentMethodConfigurationId) {
                    // The configuration decides the methods (Stripe rejects
                    // it together with payment_method_types).
                    $paymentIntentParameters['automatic_payment_methods'] = ['enabled' => true];
                    $paymentIntentParameters['payment_method_configuration'] = $paymentMethodConfigurationId;
                } else {
                    $paymentIntentParameters['payment_method_types'] = $paymentMethodTypes;
                }
                if (!empty($stripeSettings['settings']['statementDescriptor'])) {
                    $paymentIntentParameters['statement_descriptor_suffix'] =
                        $stripeSettings['settings']['statementDescriptor'];
                }
            } else {
                $paymentIntentParameters['automatic_payment_methods'] = [
                    'enabled' => true,
                ];
            }

            $intent = PaymentIntent::create($paymentIntentParameters, array_merge($stripeOptions, [
                /*
                 * Prevent accidental duplicate PaymentIntents.
                 *
                 * Ideally replace this with a stable cart/session key.
                 */
                // Scoped to the shopper's own request key. A key built only
                // from the cart contents made two shoppers with identical
                // carts receive the same PaymentIntent and client_secret.
                'idempotency_key' =>
                'express_checkout_' .
                    $storeId . '_' .
                    sha1(json_encode([
                        'client_key' => (string) ($request->header('Idempotency-Key') ?: Str::uuid()),
                        // ECOMAPI-20: never shared between shoppers.
                        'owner' => (string) (optional(auth('sanctum')->user())->id ?? ('session:' . $request->header('X-Session-ID', ''))),
                        'products' => $validated['products'],
                        'shipping' => $shippingCost,
                        'discount' => $discountAmount,
                        'manual_discount' => $manualDiscount,
                        'currency' => $paymentCurrency ?? null,
                    ])),
            ]));

            return response()->json([
                'status' => true,

                'message' =>
                'Express Checkout PaymentIntent created.',

                'data' => [
                    'payment_intent_id' => $intent->id,

                    'client_secret' => $intent->client_secret,

                    'amount' => $totalAmount,

                    'amount_cents' => $stripeAmount,

                    'currency' => $intent->currency,

                    'status' => $intent->status,

                    'capture_method' => $intent->capture_method,
                ],
            ]);
        } catch (\Stripe\Exception\ApiErrorException $e) {

            Log::error(
                'Stripe Express Checkout PaymentIntent Error',
                [
                    'error' => $e->getMessage(),
                ]
            );

            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
            ], 500);
        } catch (\Throwable $e) {

            Log::error(
                'Express Checkout Intent Error',
                [
                    'error' => $e->getMessage(),
                    'trace' => $e->getTraceAsString(),
                ]
            );

            return response()->json([
                'status' => false,
                'message' => 'Unable to create payment.',
            ], 500);
        }
    }

    /**
     * Server price of an express checkout, identical to place-order's
     * single-destination total so place-order (paymentIntentId) can verify
     * the intent: the charge currency (the requested store currency, or the
     * store default when none is sent), products at catalog price converted
     * with CheckoutPricing, and the shipping rate re-quoted in that
     * currency. Coupons and client discounts are not applied.
     *
     * @return array{currency: \App\Models\Currency, currencyCode: string, shippingCost: float, totalAmount: float, stripeAmount: int}|\Illuminate\Http\JsonResponse
     */
    private function expressCheckoutQuote(int $storeId, array $validated, ?Order $draft = null, ?Request $request = null)
    {
        $requested = isset($validated['currency']) && is_string($validated['currency']) && $validated['currency'] !== ''
            ? strtoupper($validated['currency'])
            : null;
        $currency = \App\Models\Currency::where('store_id', $storeId)
            ->where('enabled', true)
            ->when($requested !== null,
                fn ($query) => $query->where('code', $requested),
                fn ($query) => $query->where('is_default', true))
            ->first();
        if (!$currency) {
            return $requested !== null
                ? response()->json(['status' => false, 'message' => 'Currency not found'], 404)
                : response()->json(['status' => false, 'message' => 'Store default currency is not configured.'], 422);
        }
        if (!$currency->is_default && !$currency->is_transactional) {
            // place-order charges a display-only currency in the default
            // currency; the wallet sheet must show the charged currency.
            $default = \App\Models\Currency::where('store_id', $storeId)->where('enabled', true)->where('is_default', true)->first();

            return response()->json(array_filter([
                'status' => false,
                'message' => 'This currency is display-only. Use the charge currency for express checkout.',
                'chargeCurrency' => $default ? strtoupper((string) $default->code) : null,
            ], fn ($value) => $value !== null), 422);
        }
        $currencyCode = strtoupper((string) $currency->code);

        // A shopper's draft: the draft's prices, custom products, shipping,
        // manual discount and coupon, from the same calculation place-order
        // verifies (order-calculate). Without a draft, unchanged below.
        if ($draft && $request) {
            return $this->expressDraftQuote($validated, $currency, $request);
        }

        $pricing = app(\App\Services\CheckoutPricing::class);
        $productTotal = 0.0;
        $promotionLines = [];
        $pricingQuantities = \App\Services\ProductPricing::quantities($validated['products']);
        \App\Services\Catalog\PriceContext::useCurrency($currencyCode);
        try {
            foreach ($validated['products'] as $item) {
                $product = Product::where('store_id', $storeId)->find($item['product_id']);
                if (!$product) {
                    return response()->json([
                        'status' => false,
                        'message' => 'Product not found.',
                        'product_id' => $item['product_id'],
                    ], 404);
                }
                if (!app(\App\Services\StockPolicy::class)->canSell($product, (int) $item['quantity'])) {
                    return response()->json([
                        'status' => false,
                        'message' => "Insufficient stock for {$product->name}.",
                    ], 422);
                }
                // Same line rounding and accumulation as place-order.
                $line = $pricing->line($product, (int) $item['quantity'], $currency, $pricingQuantities[(int) $product->id] ?? null);
                $productTotal += $line['lineTotal'];
                $promotionLines[] = ['product_id' => (int) $product->id, 'quantity' => (int) $item['quantity'], 'price' => (float) $line['convertedPrice']];
            }
        } catch (\InvalidArgumentException $e) {
            return response()->json(['status' => false, 'message' => 'The selected currency has no valid exchange rate.'], 422);
        }

        // Automatic promotions, as place-order applies them.
        $converter = app(\App\Services\CurrencyConverter::class);
        $exchangeRate = (float) $pricing->exchangeRate($currency) ?: 1.0;
        $destination = \App\Support\CheckoutDestination::normalize($validated['destination']);
        $promotions = fn (?float $cost, float $handlingFee) => app(\App\Services\Checkout\CheckoutAdjustments::class)->promotions(
            $storeId, $currency, $exchangeRate, $converter->decimals($currency), $promotionLines,
            [\App\Services\Checkout\CheckoutAdjustments::shipment($cost, $handlingFee, $destination, $validated['methodId'])],
            ['userId' => auth('sanctum')->id(), 'email' => auth('sanctum')->user()?->email]
        );

        try {
            $shippingRate = app(\App\Services\CheckoutShippingQuoteService::class)->quote(
                $storeId,
                $currencyCode,
                $validated['products'],
                $validated['destination'],
                $validated['methodId'],
                $validated['serviceType'] ?? null,
                round($promotions(null, 0.0)->itemDiscount / $exchangeRate, app(\App\Services\CurrencyPrecision::class)->defaultDecimals($storeId))
            );
        } catch (\RuntimeException $e) {
            return response()->json(['status' => false, 'message' => \App\Support\SafeErrorMessage::for($e)], 422);
        }
        $shippingCost = (float) $shippingRate['total_charge'];

        // Rounded as place-order rounds a card total (amount = charge).
        $handlingFee = !empty($shippingRate['show_handling_fee_separately']) ? (float) ($shippingRate['handling_fee'] ?? 0) : 0.0;
        $total = max($productTotal + $shippingCost - $promotions($shippingCost, $handlingFee)->discount(), 0);
        $cardDecimals = $converter->cardDecimals($currency);
        $stripeAmount = $converter->toMinorUnits($converter->roundTo($total, $cardDecimals), $currency);
        if ($stripeAmount <= 0) {
            return response()->json([
                'status' => false,
                'message' => 'Payment amount must be greater than zero.',
            ], 422);
        }

        return [
            'currency' => $currency,
            'currencyCode' => $currencyCode,
            'shippingCost' => $shippingCost,
            'totalAmount' => (float) $converter->roundTo($total, $cardDecimals),
            'stripeAmount' => $stripeAmount,
        ];
    }

    /**
     * The signed-in shopper's current draft (merchant quote), or null.
     */
    private function expressCheckoutDraft(Request $request): ?Order
    {
        $storeId = (int) app(\App\Services\StoreIdentity::class)->storeIdForRequest($request);

        return app(\App\Services\CheckoutPricing::class)->currentDraftFor($storeId, auth('sanctum')->user());
    }

    /** Products are optional only for a draft of custom products only. */
    private function expressProductsRule(?Order $draft): string
    {
        return app(\App\Services\CheckoutPricing::class)->isCustomOnlyDraft($draft)
            ? 'nullable|array'
            : 'required|array|min:1';
    }

    /**
     * Express checkout price of a draft: the storefront order-calculate of
     * the same lines, shipping and coupon, so place-order (paymentIntentId)
     * charges the same amount. Same return shape as expressCheckoutQuote.
     *
     * @return array{currency: \App\Models\Currency, currencyCode: string, shippingCost: float, totalAmount: float, stripeAmount: int}|\Illuminate\Http\JsonResponse
     */
    private function expressDraftQuote(array $validated, \App\Models\Currency $currency, Request $request)
    {
        $payload = [
            'isMultiAddress'   => false,
            'selectedCurrency' => ['id' => (int) $currency->id],
            'products'         => array_values($validated['products'] ?? []),
            'method_id'        => (int) $validated['methodId'],
            'service_type'     => $validated['serviceType'] ?? null,
            'destination'      => $validated['destination'],
        ];
        if (!empty($validated['coupon'])) {
            $payload['coupon'] = $validated['coupon'];
        }

        $calculateRequest = Request::create('/api/web/orders/order-calculate', 'POST', [], [], [], [], json_encode($payload));
        $calculateRequest->headers->replace($request->headers->all());
        $calculateRequest->headers->set('Content-Type', 'application/json');
        $calculateRequest->headers->set('Accept', 'application/json');
        $calculateRequest->setUserResolver($request->getUserResolver());

        try {
            $response = app(OrderController::class)->calculate($calculateRequest);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json(['status' => false, 'message' => 'Validation failed', 'errors' => $e->errors()], 422);
        }
        $body = $response instanceof \Illuminate\Http\JsonResponse ? $response->getData(true) : null;
        if (!is_array($body) || empty($body['status']) || !isset($body['data']['amount'])) {
            return response()->json([
                'status'  => false,
                'message' => is_array($body) ? ($body['message'] ?? 'Unable to price this checkout.') : 'Unable to price this checkout.',
            ], $response instanceof \Illuminate\Http\JsonResponse && $response->getStatusCode() >= 400 ? $response->getStatusCode() : 422);
        }

        $converter = app(\App\Services\CurrencyConverter::class);
        $stripeAmount = (int) $body['data']['amount'];
        if ($stripeAmount <= 0) {
            return response()->json([
                'status' => false,
                'message' => 'Payment amount must be greater than zero.',
            ], 422);
        }

        return [
            'currency'     => $currency,
            'currencyCode' => strtoupper((string) $currency->code),
            'shippingCost' => (float) ($body['data']['shippingCost'] ?? 0),
            'totalAmount'  => (float) $converter->roundTo((float) $body['data']['amountDecimal'], $converter->cardDecimals($currency)),
            'stripeAmount' => $stripeAmount,
        ];
    }

    /**
     * Update Express Checkout PaymentIntent after
     * customer selects a shipping rate.
     */
    public function updateExpressCheckoutIntent(Request $request)
    {
        $expressDraft = $this->expressCheckoutDraft($request);
        $validated = $request->validate([
            // paymentIntentId (camelCase) or the original payment_intent_id.
            'paymentIntentId' => 'required_without:payment_intent_id|nullable|string|starts_with:pi_|max:255',
            'payment_intent_id' => 'required_without:paymentIntentId|nullable|string|starts_with:pi_|max:255',

            'products' => $this->expressProductsRule($expressDraft),
            'coupon' => 'nullable|array',
            'coupon.id' => 'required_with:coupon|integer',
            'coupon.couponCode' => 'required_with:coupon|string',

            'products.*.product_id' => [
                'required',
                'integer',
                'exists:products,id',
            ],

            'products.*.quantity' => [
                'required',
                'integer',
                'min:1',
            ],

            // Kept as a backward-compatible input key; the server resolves
            // the selected shipping rate and does not trust this amount.
            'shippingCost' => 'nullable|numeric|min:0',
            'methodId' => 'required|integer|min:1',
            'serviceType' => 'nullable|string|max:255',
            'destination' => 'required|array',
            'destination.country_code' => 'nullable|string|size:2',
            'destination.countryCode' => 'nullable|string|size:2',
            'destination.state' => 'nullable|string|max:255',
            'destination.city' => 'nullable|string|max:255',
            'destination.postal_code' => 'nullable|string|max:50',

            'discountAmount' => 'nullable|numeric|min:0',

            'manualDiscount' => 'nullable|numeric|min:0',

            'currency' => 'nullable|string|size:3',
        ]);

        try {
            // Store ID = stores.legacy_store_id of the X-Store-Hash store.
            $storeId = app(\App\Services\StoreIdentity::class)->storeIdForRequest($request);

            if (!$storeId) {
                return response()->json([
                    'status' => false,
                    'message' => 'Store not selected.',
                ], 400);
            }

            $paymentIntentId = (string) ($validated['paymentIntentId'] ?? $validated['payment_intent_id']);

            // Charge currency, products and shipping priced exactly as at
            // create-intent and place-order. Client amounts are ignored.
            $quote = $this->expressCheckoutQuote((int) $storeId, $validated, $expressDraft, $request);
            if ($quote instanceof \Illuminate\Http\JsonResponse) {
                return $quote;
            }
            $paymentCurrency = $quote['currencyCode'];
            $stripeOptions = $this->connectedStripeOptions($request, $paymentCurrency);

            /*
            |--------------------------------------------------------------------------
            | Retrieve PaymentIntent
            |--------------------------------------------------------------------------
            */

            // retrieve($id, $opts) on the charge currency's account: an
            // intent of another account or environment is not found.
            try {
                $intent = PaymentIntent::retrieve($paymentIntentId, $stripeOptions);
            } catch (\Stripe\Exception\InvalidRequestException $e) {
                if (($e->getError()->code ?? null) === 'resource_missing') {
                    return response()->json(['status' => false, 'message' => 'Invalid payment intent.'], 403);
                }

                throw $e;
            }

            /*
            |--------------------------------------------------------------------------
            | Make sure this is our Express Checkout intent
            |--------------------------------------------------------------------------
            */

            // The intent must have been created by this store's express
            // checkout; an intent without store metadata is not ours.
            if (
                (string) ($intent->metadata->store_id ?? '') !== (string) $storeId
                || (string) ($intent->metadata->checkout_type ?? '') !== 'express_checkout'
            ) {
                return response()->json([
                    'status' => false,
                    'message' => 'Invalid payment intent.',
                ], 403);
            }

            if (strtoupper((string) ($intent->currency ?? '')) !== $paymentCurrency
                || (!empty($intent->metadata->currency)
                    && strtoupper((string) $intent->metadata->currency) !== $paymentCurrency)) {
                return response()->json(['status' => false, 'message' => 'PaymentIntent currency does not match the requested currency.'], 422);
            }

            if (
                !in_array(
                    $intent->status,
                    [
                        'requires_payment_method',
                        'requires_confirmation',
                    ],
                    true
                )
            ) {
                return response()->json([
                    'status' => false,
                    'message' => 'PaymentIntent can no longer be updated.',
                    'payment_status' => $intent->status,
                ], 422);
            }

            $shippingCost = $quote['shippingCost'];
            $totalAmount = $quote['totalAmount'];
            $stripeAmount = $quote['stripeAmount'];

            /*
            |--------------------------------------------------------------------------
            | Update PaymentIntent
            |--------------------------------------------------------------------------
            */

            // update() is static in stripe-php: update($id, $params, $opts).
            // Calling it on the instance passed the params as the ID, so the
            // amount was never updated (500). Same account as the retrieve.
            $updatedIntent = PaymentIntent::update($intent->id, [
                'amount' => $stripeAmount,
                // The keys the express checks read; nothing else.
                'metadata' => [
                    'store_id' => (string) $storeId,
                    'checkout_type' => 'express_checkout',
                    'currency' => strtolower($paymentCurrency),
                ],
            ], $stripeOptions);

            return response()->json([
                'status' => true,
                'message' => 'Express Checkout PaymentIntent updated.',
                'data' => [
                    // camelCase only (no snake_case duplicates).
                    'paymentIntentId' => $updatedIntent->id,
                    'amount' => $totalAmount,
                    'amountCents' => $stripeAmount,
                    'currency' => $updatedIntent->currency,
                    'status' => $updatedIntent->status,
                ],
            ]);
        } catch (\Stripe\Exception\ApiErrorException $e) {

            \Log::error(
                'Express Checkout PaymentIntent update failed',
                [
                    'error' => $e->getMessage(),
                ]
            );

            return response()->json([
                'status' => false,
                'message' => 'Unable to update payment amount.',
            ], 422);
        } catch (\Throwable $e) {

            \Log::error(
                'Express Checkout update error',
                [
                    'error' => $e->getMessage(),
                ]
            );

            return response()->json([
                'status' => false,
                'message' => 'Unable to update Express Checkout.',
            ], 500);
        }
    }
}
