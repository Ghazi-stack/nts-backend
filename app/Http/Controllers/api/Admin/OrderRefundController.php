<?php

namespace App\Http\Controllers\api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\Refunds\OrderRefundService;
use App\Services\Refunds\RefundDeclinedException;
use App\Support\ApiCase;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Dashboard refunds (BigCommerce Orders > Refund): refundable state,
 * quote, create, and history of an order. {orderNumber} is the order number
 * of a placed order. See docs/refunds-returns-frontend-integration.md.
 */
class OrderRefundController extends Controller
{
    public function __construct(private OrderRefundService $refunds)
    {
    }

    /** GET /dashboard/order-refunds/{orderNumber} — refund history. */
    public function index(string $orderNumber): JsonResponse
    {
        return $this->handle(fn () => [
            'message' => 'Order refunds retrieved.',
            'data'    => $this->refunds->history($this->order($orderNumber)),
        ]);
    }

    /** GET /dashboard/order-refunds/{orderNumber}/refundable — the refund page. */
    public function refundable(string $orderNumber): JsonResponse
    {
        return $this->handle(fn () => [
            'message' => 'Refundable items retrieved.',
            'data'    => $this->refunds->refundable($this->order($orderNumber)),
        ]);
    }

    /** POST /dashboard/order-refunds/{orderNumber}/quote — price a refund. */
    public function quote(Request $request, string $orderNumber): JsonResponse
    {
        return $this->handle(function () use ($request, $orderNumber) {
            $input = $this->validated($request, false);

            return [
                'message' => 'Refund quote calculated.',
                'data'    => $this->refunds->quote($this->order($orderNumber), $input),
            ];
        });
    }

    /** POST /dashboard/order-refunds/{orderNumber} — make the refund. */
    public function store(Request $request, string $orderNumber): JsonResponse
    {
        return $this->handle(function () use ($request, $orderNumber) {
            $input = $this->validated($request, true);
            $order = $this->order($orderNumber);
            $refund = $this->refunds->create($order, $input, auth()->id());
            $history = $this->refunds->history($order);

            return [
                'message' => 'Refund issued successfully.',
                'data'    => [
                    'refund'         => $this->refunds->present($refund),
                    'orderStatus'    => $order->status,
                    'refundedAmount' => $history['refundedAmount'],
                    'availableFunds' => $history['availableFunds'],
                ],
                'httpStatus' => 201,
            ];
        });
    }

    private function order(string $orderNumber): Order
    {
        return Order::whereOrderNumber($orderNumber)
            ->where('store_id', current_store_id())
            ->where('is_draft', 0)
            ->firstOrFail();
    }

    /**
     * camelCase contract; BigCommerce-style snake_case keys (item_type,
     * item_id, provider_id, merchant_calculated_override ...) are accepted.
     */
    private function validated(Request $request, bool $withPayments): array
    {
        $input = ApiCase::camelInput($request->all());

        // orderLevelAmount: shortcut for one ORDER item.
        if (isset($input['orderLevelAmount']) && $input['orderLevelAmount'] !== '') {
            $input['items'] = array_merge($input['items'] ?? [], [[
                'itemType' => 'ORDER',
                'amount'   => $input['orderLevelAmount'],
            ]]);
        }

        $rules = [
            'items'                              => 'nullable|array|max:500',
            'items.*.itemType'                   => 'required|string|in:PRODUCT,SHIPPING,HANDLING,ORDER,product,shipping,handling,order',
            'items.*.itemId'                     => 'nullable|integer|min:1',
            'items.*.quantity'                   => 'nullable|integer|min:0',
            'items.*.amount'                     => 'nullable|numeric|min:0',
            'allRemaining'                       => 'nullable|boolean',
            'orderLevelAmount'                   => 'nullable|numeric|min:0',
            'merchantCalculatedOverride'         => 'nullable|array',
            'merchantCalculatedOverride.totalAmount' => 'nullable|numeric|min:0',
            'reason'                             => 'nullable|string|max:1000',
            'returnToStock'                      => 'nullable|boolean',
            'returnRequestId'                    => 'nullable|integer|min:1',
            'markReturnRefunded'                 => 'nullable|boolean',
        ];
        if ($withPayments) {
            $rules += [
                'payments'              => 'required|array|min:1|max:4',
                'payments.*.providerId' => 'required|string|in:stripe,storecredit,custom,offline',
                'payments.*.amount'     => 'required|numeric|gt:0',
                'payments.*.offline'    => 'nullable|boolean',
            ];
        }

        $validated = validator($input, $rules)->validate();
        if (empty($validated['items']) && empty($validated['allRemaining'])) {
            throw ValidationException::withMessages(['items' => ['Choose items, shipping, handling, an order level amount, or allRemaining.']]);
        }
        foreach (['allRemaining', 'returnToStock', 'markReturnRefunded'] as $flag) {
            if (array_key_exists($flag, $validated) && $validated[$flag] !== null) {
                $validated[$flag] = filter_var($validated[$flag], FILTER_VALIDATE_BOOLEAN);
            }
        }
        foreach ($validated['payments'] ?? [] as $i => $payment) {
            $validated['payments'][$i]['offline'] = filter_var($payment['offline'] ?? false, FILTER_VALIDATE_BOOLEAN);
        }

        return $validated;
    }

    private function handle(callable $callback): JsonResponse
    {
        try {
            $result = $callback();
            $status = $result['httpStatus'] ?? 200;

            return response()->json([
                'status'  => true,
                'message' => $result['message'],
                'data'    => $result['data'],
            ], $status);
        } catch (ModelNotFoundException) {
            return response()->json(['status' => false, 'message' => 'Order not found for this store.'], 404);
        } catch (ValidationException $e) {
            return response()->json([
                'status'  => false,
                'message' => collect($e->errors())->flatten()->first() ?? 'Validation failed.',
                'errors'  => $e->errors(),
            ], 422);
        } catch (RefundDeclinedException $e) {
            return response()->json([
                'status'          => false,
                'message'         => 'The payment provider declined the refund. Nothing was refunded.',
                'declinedMessage' => $e->getMessage(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error('Order refund request failed.', ['store_id' => current_store_id(), 'error' => $e->getMessage()]);

            return response()->json([
                'status'  => false,
                'message' => 'Refund failed.',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }
}
