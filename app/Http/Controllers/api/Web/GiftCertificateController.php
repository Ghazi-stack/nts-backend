<?php

namespace App\Http\Controllers\api\Web;

use App\Http\Controllers\Controller;
use App\Models\CartGiftCertificate;
use App\Models\GiftCertificate;
use App\Services\GiftCertificates\GiftCertificateService;
use App\Services\GiftCertificates\GiftCertificateTemplates;
use App\Support\ApiCase;
use App\Support\GuestSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The storefront gift certificates page: what can be bought, the cart's
 * certificates, a preview, and the balance of a code. Codes are redeemed
 * with order-calculate / place-order (giftCertificateCodes).
 */
class GiftCertificateController extends Controller
{
    public function __construct(private GiftCertificateService $service, private GiftCertificateTemplates $templates)
    {
    }

    /** GET /api/web/gift-certificates/settings?currencyCode= */
    public function settings(Request $request): JsonResponse
    {
        $storeId = (int) current_store_id();
        $currency = $this->service->currency($storeId, $request->query('currencyCode'));
        if (!$currency) {
            return response()->json(['status' => false, 'message' => 'Currency not found.'], 404);
        }

        return response()->json(['status' => true, 'data' => \App\Http\Controllers\api\Admin\GiftCertificateSettingController::row(
            $this->service->setting($storeId, $currency['code'])
        ) + [
            'templates' => array_map(fn ($template) => ['key' => $template['key'], 'name' => $template['name']], $this->templates->list($storeId)),
        ]]);
    }

    /** GET /api/web/gift-certificates/cart */
    public function cart(Request $request): JsonResponse
    {
        return $this->cartAnswer($request, 'Gift certificates retrieved.');
    }

    /** POST /api/web/gift-certificates/cart */
    public function add(Request $request): JsonResponse
    {
        [$userId, $sessionId] = $this->shopper($request);
        $columns = $this->validated($request);
        if ($this->query($request)->count() >= 50) {
            throw ValidationException::withMessages(['amount' => ['The cart cannot have more than 50 gift certificates.']]);
        }
        CartGiftCertificate::create($columns + [
            'store_id' => (int) current_store_id(), 'user_id' => $userId, 'session_id' => $userId ? null : $sessionId,
        ]);

        return $this->cartAnswer($request, 'Gift certificate added to your cart.', 201);
    }

    /** PUT /api/web/gift-certificates/cart/{id} */
    public function update(Request $request, int $id): JsonResponse
    {
        $item = $this->query($request)->find($id);
        if (!$item) {
            return $this->missing();
        }
        $item->update($this->validated($request));

        return $this->cartAnswer($request, 'Gift certificate updated.');
    }

    /** DELETE /api/web/gift-certificates/cart/{id} */
    public function remove(Request $request, int $id): JsonResponse
    {
        $item = $this->query($request)->find($id);
        if (!$item) {
            return $this->missing();
        }
        $item->delete();

        return $this->cartAnswer($request, 'Gift certificate removed.');
    }

    /** POST /api/web/gift-certificates/preview: the certificate as the recipient gets it, nothing saved. */
    public function preview(Request $request): JsonResponse
    {
        $columns = $this->validated($request);
        $storeId = (int) current_store_id();

        return response()->json(['status' => true, 'data' => ['html' => $this->templates->render(new GiftCertificate($columns + [
            'store_id' => $storeId, 'code' => 'XXXX-XXXX-XXXX-XXXX', 'balance' => $columns['amount'],
            'expires_at' => $this->service->setting($storeId, $columns['currency_code'])->expiryDate(),
        ]))]]);
    }

    /** POST /api/web/gift-certificates/check-balance {code} (throttled: codes cannot be guessed). */
    public function checkBalance(Request $request): JsonResponse
    {
        $validated = $request->validate(['code' => 'required|string|max:50']);
        $certificate = $this->service->find((int) current_store_id(), $validated['code']);
        if (!$certificate) {
            return response()->json(['status' => false, 'message' => GiftCertificateService::MSG_INVALID], 404);
        }
        $problem = $this->service->problem($certificate);

        return response()->json(['status' => true, 'message' => $problem ?? 'Gift certificate found.', 'data' => [
            'code'         => $certificate->code,
            'balance'      => (float) $certificate->balance,
            'amount'       => (float) $certificate->amount,
            'currencyCode' => $certificate->currency_code,
            'status'       => $certificate->currentStatus(),
            'isUsable'     => $problem === null,
            'expiresAt'    => $certificate->expires_at?->toIso8601String(),
        ]]);
    }

    private function validated(Request $request): array
    {
        $storeId = (int) current_store_id();
        $input = ApiCase::camelInput($request->all());
        $currency = $this->service->currency($storeId, is_string($input['currencyCode'] ?? null) ? $input['currencyCode'] : null);
        if (!$currency) {
            throw ValidationException::withMessages(['currencyCode' => ['This currency is not available in the store.']]);
        }
        $setting = $this->service->setting($storeId, $currency['code']);
        if (!$setting->is_enabled) {
            throw ValidationException::withMessages(['amount' => ['Gift certificates are not available in this store.']]);
        }

        $validated = validator($input, [
            'amount'         => 'required|numeric|gt:0',
            'senderName'     => 'required|string|max:255',
            'senderEmail'    => 'required|email|max:255',
            'recipientName'  => 'required|string|max:255',
            'recipientEmail' => 'required|email|max:255',
            'message'        => 'nullable|string|max:200',
            'template'       => ['required', Rule::in(GiftCertificateTemplates::keys())],
        ])->validate();
        $validated['amount'] = round((float) $validated['amount'], $currency['decimals']);
        if (!$setting->allows($validated['amount'])) {
            throw ValidationException::withMessages(['amount' => [$setting->value_mode === 'range'
                ? 'The amount must be between ' . (float) $setting->minimum_value . ' and ' . (float) $setting->maximum_value . '.'
                : 'Choose one of the available amounts.']]);
        }

        return ApiCase::toColumns($validated, [
            'amount' => 'amount', 'senderName' => 'sender_name', 'senderEmail' => 'sender_email',
            'recipientName' => 'recipient_name', 'recipientEmail' => 'recipient_email', 'message' => 'message', 'template' => 'template',
        ]) + ['currency_code' => $currency['code']];
    }

    /** @return array{0: ?int, 1: ?string} */
    private function shopper(Request $request): array
    {
        $userId = auth('sanctum')->id();
        $sessionId = GuestSession::fromRequest($request);
        if (!$userId && $sessionId === null) {
            throw ValidationException::withMessages(['sessionId' => ['X-Session-ID header required for guest users.']]);
        }

        return [$userId ? (int) $userId : null, $sessionId];
    }

    private function query(Request $request)
    {
        [$userId] = $this->shopper($request);

        return $this->service->cartQuery((int) current_store_id(), $userId, GuestSession::lookupValuesFromRequest($request));
    }

    private function cartAnswer(Request $request, string $message, int $code = 200): JsonResponse
    {
        $items = $this->query($request)->get();

        return response()->json(['status' => true, 'message' => $message, 'data' => [
            'items' => $items->map(fn ($item) => [
                'id' => $item->id, 'amount' => (float) $item->amount, 'currencyCode' => $item->currency_code,
                'senderName' => $item->sender_name, 'senderEmail' => $item->sender_email,
                'recipientName' => $item->recipient_name, 'recipientEmail' => $item->recipient_email,
                'message' => $item->message, 'template' => $item->template,
            ])->values(),
            'total' => round((float) $items->sum('amount'), 6),
        ]], $code);
    }

    private function missing(): JsonResponse
    {
        return response()->json(['status' => false, 'message' => 'Gift certificate not found in your cart.'], 404);
    }
}
