<?php

namespace App\Http\Controllers\api\Admin;

use App\Http\Controllers\Controller;
use App\Models\OrderRefund;
use App\Models\ReturnRequest;
use App\Models\ReturnRequestItem;
use App\Services\Refunds\OrderReturnService;
use App\Support\ApiCase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Dashboard return requests (BigCommerce Orders > Return request): list
 * with filters, detail, status / staff note update, delete selected.
 * "Issue refund" uses /dashboard/order-refunds/{orderNumber} with
 * returnRequestId and the detail's suggestedRefundItems.
 */
class OrderReturnController extends Controller
{
    public function __construct(private OrderReturnService $returns)
    {
    }

    /**
     * GET /dashboard/return-requests — BigCommerce "View Return Requests"
     * with its Advanced Search: keyword, status, returnIdFrom/returnIdTo,
     * dateRange (today, yesterday, last24Hours, last7Days, last30Days,
     * thisMonth, thisYear, custom + dateFrom/dateTo), sortBy (id, customer,
     * date, status) and sortDirection (asc, desc), page, perPage.
     */
    public function index(Request $request): JsonResponse
    {
        $input = ApiCase::camelInput($request->query());
        $validator = validator($input, [
            'status'  => ['nullable', 'string', Rule::in(OrderReturnService::STATUSES)],
            'keyword' => 'nullable|string|max:255',
            'perPage' => 'nullable|integer|min:1|max:100',
            'returnIdFrom'  => 'nullable|integer|min:1',
            'returnIdTo'    => 'nullable|integer|min:1',
            'dateRange'     => 'nullable|string|in:today,yesterday,last24Hours,last7Days,last30Days,thisMonth,thisYear,custom',
            'dateFrom'      => 'nullable|date',
            'dateTo'        => 'nullable|date',
            'sortBy'        => 'nullable|string|in:id,customer,date,status',
            'sortDirection' => 'nullable|string|in:asc,desc',
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }

        $storeId = current_store_id();
        $keyword = trim((string) ($input['keyword'] ?? ''));

        $page = ReturnRequest::query()
            ->with($this->relations())
            ->where('store_id', $storeId)
            ->when($input['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->when($keyword !== '', function ($q) use ($keyword) {
                $like = '%' . addcslashes($keyword, '%_\\') . '%';
                $q->where(function ($w) use ($keyword, $like) {
                    // "25", or as the dashboard shows it: "RET-025".
                    if (preg_match('/^(?:RET-?)?(\d+)$/i', $keyword, $returnId)) {
                        $w->orWhere('id', (int) $returnId[1]);
                    }
                    $w->orWhereHas('order', fn ($o) => $o->withTrashed()->where(fn ($match) => $match
                        ->where('order_number', 'like', $like)
                        ->orWhereHas('billingInformation', fn ($b) => $b->where(fn ($n) => $n
                            ->where('email', 'like', $like)
                            ->orWhere('first_name', 'like', $like)
                            ->orWhere('last_name', 'like', $like)))
                        ->orWhereHas('customer', fn ($c) => $c->where('name', 'like', $like))));
                });
            })
            ->when($input['returnIdFrom'] ?? null, fn ($q, $from) => $q->where('id', '>=', (int) $from))
            ->when($input['returnIdTo'] ?? null, fn ($q, $to) => $q->where('id', '<=', (int) $to))
            ->when($this->dateWindow($input), fn ($q, $window) => $q->whereBetween('created_at', $window))
            ->tap(fn ($q) => $this->sort($q, $input['sortBy'] ?? 'id', $input['sortDirection'] ?? 'desc'))
            ->paginate((int) ($input['perPage'] ?? 20));

        return response()->json([
            'status'  => true,
            'message' => 'Return requests retrieved.',
            'data'    => $page->getCollection()->map(fn ($r) => $this->returns->present($r))->values(),
            'meta'    => [
                'currentPage' => $page->currentPage(),
                'lastPage'    => $page->lastPage(),
                'perPage'     => $page->perPage(),
                'total'       => $page->total(),
                'statuses'    => OrderReturnService::STATUSES,
            ],
        ]);
    }

    /** GET /dashboard/return-requests/statuses */
    public function statuses(): JsonResponse
    {
        return response()->json([
            'status'  => true,
            'message' => 'Return statuses retrieved.',
            'data'    => OrderReturnService::STATUSES,
        ]);
    }

    /** GET /dashboard/return-requests/{id} */
    public function show(int $id): JsonResponse
    {
        $returnRequest = $this->find($id);
        if (!$returnRequest) {
            return $this->notFound();
        }

        return response()->json([
            'status'  => true,
            'message' => 'Return request retrieved.',
            'data'    => $this->returns->present($returnRequest),
        ]);
    }

    /** PATCH /dashboard/return-requests/{id} {status?, staffNotes?, notifyCustomer?} */
    public function update(Request $request, int $id): JsonResponse
    {
        $returnRequest = $this->find($id);
        if (!$returnRequest) {
            return $this->notFound();
        }

        $input = ApiCase::camelInput($request->all());
        $validator = validator($input, [
            'status'         => ['nullable', 'string', Rule::in(OrderReturnService::STATUSES)],
            'staffNotes'     => 'nullable|string|max:5000',
            'notifyCustomer' => 'nullable|boolean',
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }
        $validated = $validator->validated();
        if (!array_key_exists('status', $validated) && !array_key_exists('staffNotes', $validated)) {
            return $this->invalid(['status' => ['Send a status or staffNotes.']]);
        }
        if (array_key_exists('notifyCustomer', $validated) && $validated['notifyCustomer'] !== null) {
            $validated['notifyCustomer'] = filter_var($validated['notifyCustomer'], FILTER_VALIDATE_BOOLEAN);
        }

        $updated = $this->returns->update($returnRequest, $validated);

        return response()->json([
            'status'  => true,
            'message' => 'Return request updated.',
            'data'    => $this->returns->present($this->find($id) ?? $updated),
        ]);
    }

    /** DELETE /dashboard/return-requests {ids: [..]} — BigCommerce "Delete Selected". */
    public function destroy(Request $request): JsonResponse
    {
        $validator = validator($request->all(), [
            'ids'   => 'required|array|min:1|max:200',
            'ids.*' => 'integer|min:1',
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }

        $storeId = current_store_id();
        $ids = ReturnRequest::query()
            ->where('store_id', $storeId)
            ->whereIn('id', $request->input('ids'))
            ->pluck('id');

        DB::connection('tenant')->transaction(function () use ($ids, $storeId) {
            ReturnRequestItem::query()->where('store_id', $storeId)->whereIn('return_request_id', $ids)->delete();
            // Refunds stay (money was returned); they only lose the link.
            OrderRefund::query()->where('store_id', $storeId)->whereIn('return_request_id', $ids)->update(['return_request_id' => null]);
            ReturnRequest::query()->where('store_id', $storeId)->whereIn('id', $ids)->delete();
        });

        return response()->json([
            'status'  => true,
            'message' => $ids->count() . ' return request(s) deleted.',
            'data'    => ['deletedIds' => $ids->values()],
        ]);
    }

    /** [from, to] of a BigCommerce date range preset, or null. */
    private function dateWindow(array $input): ?array
    {
        $now = now();

        return match ($input['dateRange'] ?? null) {
            'today'       => [$now->copy()->startOfDay(), $now->copy()->endOfDay()],
            'yesterday'   => [$now->copy()->subDay()->startOfDay(), $now->copy()->subDay()->endOfDay()],
            'last24Hours' => [$now->copy()->subDay(), $now],
            'last7Days'   => [$now->copy()->subDays(7)->startOfDay(), $now],
            'last30Days'  => [$now->copy()->subDays(30)->startOfDay(), $now],
            'thisMonth'   => [$now->copy()->startOfMonth(), $now],
            'thisYear'    => [$now->copy()->startOfYear(), $now],
            'custom'      => [
                \Illuminate\Support\Carbon::parse($input['dateFrom'] ?? '1970-01-01')->startOfDay(),
                \Illuminate\Support\Carbon::parse($input['dateTo'] ?? $now)->endOfDay(),
            ],
            default       => null,
        };
    }

    private function sort($query, string $sortBy, string $direction): void
    {
        match ($sortBy) {
            'date'     => $query->orderBy('created_at', $direction)->orderBy('id', $direction),
            'status'   => $query->orderBy('status', $direction)->orderBy('id', 'desc'),
            // $direction is validated (asc|desc).
            'customer' => $query->orderByRaw(
                "(SELECT CONCAT(COALESCE(b.first_name, ''), ' ', COALESCE(b.last_name, ''))"
                . ' FROM orders o JOIN billing_information b ON b.id = o.billing_information_id'
                . ' WHERE o.id = return_requests.order_id LIMIT 1) ' . ($direction === 'asc' ? 'asc' : 'desc')
            )->orderBy('id', 'desc'),
            default    => $query->orderBy('id', $direction),
        };
    }

    private function find(int $id): ?ReturnRequest
    {
        return ReturnRequest::query()
            ->with($this->relations())
            ->where('store_id', current_store_id())
            ->whereKey($id)
            ->first();
    }

    /**
     * An archived order is soft deleted. Its return request stays in the list,
     * so it must still show the order number and the customer.
     */
    private function relations(): array
    {
        return [
            'items.orderItem.product.images',
            'items.orderItem.product.seo',
            'refunds',
            'order' => fn ($order) => $order->withTrashed(),
            'order.customer',
            'order.billingInformation',
        ];
    }

    private function notFound(): JsonResponse
    {
        return response()->json(['status' => false, 'message' => 'Return request not found.'], 404);
    }

    private function invalid(array $errors): JsonResponse
    {
        return response()->json([
            'status'  => false,
            'message' => collect($errors)->flatten()->first() ?? 'Validation failed.',
            'errors'  => $errors,
        ], 422);
    }
}
