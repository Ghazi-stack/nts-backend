<?php

namespace App\Http\Controllers\api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Currency;
use App\Models\GiftCertificate;
use App\Models\GiftCertificateEntry;
use App\Services\CurrencyPrecision;
use App\Support\ApiCase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Orders > Gift certificates: list, issue, edit, adjust balance, disable. */
class GiftCertificateController extends Controller
{
    private const SORTS = [
        'id' => 'id', 'code' => 'code', 'customer' => 'sender_name', 'amount' => 'amount',
        'balance' => 'balance', 'purchasedAt' => 'created_at', 'status' => 'status',
    ];

    /**
     * GET /api/dashboard/gift-certificates?keyword=&status=&page=&perPage=
     * Advanced search: idFrom, idTo, amountFrom, amountTo, balanceFrom,
     * balanceTo, purchasedFrom, purchasedTo, expiresFrom, expiresTo (store
     * days); sortBy (SORTS) and sortDirection.
     */
    public function index(Request $request): JsonResponse
    {
        $keyword = trim((string) $request->query('keyword', ''));
        $status = strtolower((string) $request->query('status', ''));
        $perPage = max(1, min((int) $request->query('perPage', 20), 100));

        $page = GiftCertificate::query()
            ->where('store_id', current_store_id())
            ->when($keyword !== '', fn ($query) => $query->where(function ($match) use ($keyword) {
                foreach (['code', 'sender_name', 'sender_email', 'recipient_name', 'recipient_email', 'order_number'] as $column) {
                    $match->orWhere($column, 'like', "%{$keyword}%");
                }
            }))
            ->when(in_array($status, ['active', 'pending'], true), fn ($query) => $query->where('status', $status)
                ->where('balance', '>', 0)
                ->where(fn ($date) => $date->whereNull('expires_at')->orWhere('expires_at', '>', now())))
            ->when($status === 'disabled', fn ($query) => $query->where('status', 'disabled'))
            ->when($status === 'expired', fn ($query) => $query->whereIn('status', ['active', 'pending'])
                ->where(fn ($expired) => $expired->where('expires_at', '<=', now())->orWhere('balance', '<=', 0)))
            ->when(true, fn ($query) => $this->applySearch($query, $request))
            ->orderBy(self::SORTS[$request->query('sortBy')] ?? 'id', $request->query('sortDirection') === 'asc' ? 'asc' : 'desc')
            ->paginate($perPage);

        return response()->json([
            'status'     => true,
            'data'       => $page->getCollection()->map(fn ($certificate) => self::row($certificate)),
            'statuses'   => GiftCertificate::STATUSES,
            'pagination' => [
                'total' => $page->total(), 'count' => $page->count(), 'perPage' => $page->perPage(),
                'currentPage' => $page->currentPage(), 'totalPages' => $page->lastPage(),
            ],
        ]);
    }

    /** GET /api/dashboard/gift-certificates/{id} */
    public function show(int $id): JsonResponse
    {
        $certificate = $this->find($id);

        return $certificate ? $this->answer($certificate) : $this->missing();
    }

    /** POST /api/dashboard/gift-certificates */
    public function store(Request $request): JsonResponse
    {
        $storeId = (int) current_store_id();
        $input = ApiCase::camelInput($request->all());
        if (is_string($input['code'] ?? null)) {
            $input['code'] = strtoupper(trim($input['code']));
        }
        $validated = validator($input, $this->details() + [
            'amount'       => 'required|numeric|gt:0|max:999999999',
            'currencyCode' => ['nullable', 'string', 'size:3', Rule::exists('tenant.currencies', 'code')->where('store_id', $storeId)->where('enabled', 1)],
            'code'         => ['nullable', 'string', 'min:4', 'max:50', 'regex:/\A[A-Z0-9-]+\z/', Rule::unique('tenant.gift_certificates', 'code')->where('store_id', $storeId)],
            'status'       => 'nullable|in:pending,active',
        ])->validate();

        $currency = strtoupper($validated['currencyCode']
            ?? Currency::query()->where('store_id', $storeId)->where('is_default', true)->value('code') ?? 'USD');
        $amount = round((float) $validated['amount'], app(CurrencyPrecision::class)->decimals($storeId, $currency));
        if ($amount <= 0) {
            throw ValidationException::withMessages(['amount' => ['The amount is too small for this currency.']]);
        }

        $certificate = DB::connection('tenant')->transaction(function () use ($validated, $storeId, $currency, $amount) {
            $certificate = GiftCertificate::create($this->columns($validated) + [
                'store_id'      => $storeId,
                'code'          => $validated['code'] ?? app(\App\Services\GiftCertificates\GiftCertificateService::class)->newCode($storeId),
                'amount'        => $amount,
                'balance'       => $amount,
                'currency_code' => $currency,
                'status'        => $validated['status'] ?? 'active',
                'created_by'    => auth('sanctum')->id(),
            ]);
            $this->entry($certificate, 'issued', $amount, null);

            return $certificate;
        });

        return $this->answer($certificate, 'Gift certificate created.', 201);
    }

    /** PATCH /api/dashboard/gift-certificates/{id}: details, status or balance. */
    public function update(Request $request, int $id): JsonResponse
    {
        $validated = validator(ApiCase::camelInput($request->all()), $this->details() + [
            'status'  => 'sometimes|in:pending,active,disabled',
            'balance' => 'sometimes|numeric|min:0',
            'note'    => 'nullable|string|max:255',
        ])->validate();

        return DB::connection('tenant')->transaction(function () use ($validated, $id) {
            $certificate = GiftCertificate::query()->where('store_id', current_store_id())->lockForUpdate()->find($id);
            if (!$certificate) {
                return $this->missing();
            }

            $certificate->fill($this->columns($validated));
            $previousStatus = $certificate->status;
            if (isset($validated['status'])) {
                $certificate->status = $validated['status'];
            }
            $change = 0.0;
            if (isset($validated['balance'])) {
                $balance = round((float) $validated['balance'], app(CurrencyPrecision::class)->decimals($certificate->store_id, $certificate->currency_code));
                if ($balance > (float) $certificate->amount) {
                    throw ValidationException::withMessages(['balance' => ['The balance cannot be more than the certificate amount.']]);
                }
                $change = $balance - (float) $certificate->balance;
                $certificate->balance = $balance;
            }
            $certificate->save();

            if ($previousStatus !== $certificate->status) {
                $this->entry($certificate, 'status_' . $certificate->status, 0, $validated['note'] ?? null);
            }
            if (abs($change) > 0.0000001) {
                $this->entry($certificate, 'adjusted', $change, $validated['note'] ?? null);
            }

            return $this->answer($certificate, 'Gift certificate updated.');
        });
    }

    /** DELETE /api/dashboard/gift-certificates/{id}: only one that was never used. */
    public function destroy(int $id): JsonResponse
    {
        $certificate = $this->find($id);
        if (!$certificate) {
            return $this->missing();
        }
        if ((float) $certificate->balance !== (float) $certificate->amount) {
            return response()->json(['status' => false, 'message' => 'A used gift certificate cannot be deleted. Disable it instead.'], 409);
        }
        DB::connection('tenant')->transaction(function () use ($certificate) {
            $certificate->entries()->delete();
            $certificate->delete();
        });

        return response()->json(['status' => true, 'message' => 'Gift certificate deleted.']);
    }

    /** POST /api/dashboard/gift-certificates/{id}/resend: to the original recipient only. */
    public function resend(int $id): JsonResponse
    {
        $certificate = $this->find($id);
        if (!$certificate) {
            return $this->missing();
        }
        if ($certificate->currentStatus() !== 'active') {
            return response()->json(['status' => false, 'message' => 'Only an active gift certificate can be sent.'], 409);
        }
        if (!$certificate->recipient_email) {
            return response()->json(['status' => false, 'message' => 'This gift certificate has no recipient email.'], 422);
        }
        if (!app(\App\Services\GiftCertificates\GiftCertificateService::class)->email($certificate)) {
            return response()->json(['status' => false, 'message' => 'The gift certificate could not be sent. Try again later.'], 502);
        }
        $this->entry($certificate, 'resent', 0, null);

        return $this->answer($certificate->refresh(), 'Gift certificate sent to ' . $certificate->recipient_email . '.');
    }

    /** DELETE /api/dashboard/gift-certificates/bulk {ids}: used certificates are kept and reported. */
    public function bulkDestroy(Request $request): JsonResponse
    {
        $validated = $request->validate(['ids' => 'required|array|min:1|max:200', 'ids.*' => 'integer|distinct']);
        $deleted = $kept = [];
        foreach ($validated['ids'] as $id) {
            $this->destroy((int) $id)->status() === 200 ? $deleted[] = (int) $id : $kept[] = (int) $id;
        }

        return response()->json([
            'status'  => $deleted !== [],
            'message' => count($deleted) . ' gift certificate(s) deleted.' . ($kept !== [] ? ' Used or unknown certificates were not deleted.' : ''),
            'data'    => ['deletedIds' => $deleted, 'keptIds' => $kept],
        ], $deleted !== [] ? 200 : 409);
    }

    private function applySearch($query, Request $request)
    {
        foreach (['id' => 'id', 'amount' => 'amount', 'balance' => 'balance'] as $key => $column) {
            foreach (['From' => '>=', 'To' => '<='] as $side => $operator) {
                if (is_numeric($request->query($key . $side))) {
                    $query->where($column, $operator, (float) $request->query($key . $side));
                }
            }
        }
        $localization = app(\App\Services\StoreLocalization::class);
        foreach (['purchased' => 'created_at', 'expires' => 'expires_at'] as $key => $column) {
            foreach (['From' => ['>=', 0], 'To' => ['<=', 1]] as $side => [$operator, $edge]) {
                if ($request->filled($key . $side) && ($range = $localization->dayRangeUtc($request->query($key . $side), (int) current_store_id()))) {
                    $query->where($column, $operator, $range[$edge]);
                }
            }
        }

        return $query;
    }

    private function details(): array
    {
        return [
            'senderName'     => 'nullable|string|max:255',
            'senderEmail'    => 'nullable|email|max:255',
            'recipientName'  => 'nullable|string|max:255',
            'recipientEmail' => 'nullable|email|max:255',
            'message'        => 'nullable|string|max:1000',
            'template'       => ['nullable', Rule::in(\App\Services\GiftCertificates\GiftCertificateTemplates::keys())],
            'expiresAt'      => 'nullable|date|after:now',
        ];
    }

    private function columns(array $validated): array
    {
        $columns = ApiCase::toColumns($validated, [
            'senderName' => 'sender_name', 'senderEmail' => 'sender_email', 'recipientName' => 'recipient_name',
            'recipientEmail' => 'recipient_email', 'message' => 'message', 'template' => 'template', 'expiresAt' => 'expires_at',
        ]);
        if (!empty($columns['expires_at'])) {
            $columns['expires_at'] = \Carbon\Carbon::parse($columns['expires_at'])->utc();
        }

        return $columns;
    }

    private function entry(GiftCertificate $certificate, string $event, float $amount, ?string $note): void
    {
        GiftCertificateEntry::create([
            'store_id' => $certificate->store_id, 'gift_certificate_id' => $certificate->id, 'event' => $event,
            'amount' => $amount, 'balance_after' => $certificate->balance, 'note' => $note, 'created_by' => auth('sanctum')->id(),
        ]);
    }

    private function find(int $id): ?GiftCertificate
    {
        return GiftCertificate::query()->where('store_id', current_store_id())->find($id);
    }

    private function answer(GiftCertificate $certificate, string $message = 'Gift certificate retrieved.', int $code = 200): JsonResponse
    {
        $certificate->load('entries.order.customer');

        return response()->json(['status' => true, 'message' => $message, 'data' => self::row($certificate) + [
            'history' => $certificate->entries->map(fn ($entry) => [
                'event' => $entry->event, 'amount' => (float) $entry->amount, 'balanceAfter' => (float) $entry->balance_after,
                'note' => $entry->note, 'createdAt' => $entry->created_at?->toIso8601String(),
                // New: the order that bought or used the certificate.
                'orderNumber' => $entry->order?->order_number,
                'customerName' => $entry->order ? (trim(($entry->order->customer?->first_name ?? '') . ' ' . ($entry->order->customer?->last_name ?? '')) ?: null) : null,
            ]),
        ]], $code);
    }

    private function missing(): JsonResponse
    {
        return response()->json(['status' => false, 'message' => 'Gift certificate not found.'], 404);
    }

    private static function row(GiftCertificate $certificate): array
    {
        return [
            'id'             => $certificate->id,
            'code'           => $certificate->code,
            'amount'         => (float) $certificate->amount,
            'balance'        => (float) $certificate->balance,
            'currencyCode'   => $certificate->currency_code,
            'status'         => $certificate->currentStatus(),
            'senderName'     => $certificate->sender_name,
            'senderEmail'    => $certificate->sender_email,
            'recipientName'  => $certificate->recipient_name,
            'recipientEmail' => $certificate->recipient_email,
            'message'        => $certificate->message,
            'template'       => $certificate->template,
            'emailedAt'      => $certificate->emailed_at?->toIso8601String(),
            'orderNumber'    => $certificate->order_number,
            'expiresAt'      => $certificate->expires_at?->toIso8601String(),
            'createdAt'      => $certificate->created_at?->toIso8601String(),
        ];
    }
}
