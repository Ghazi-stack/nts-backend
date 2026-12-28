<?php

namespace App\Http\Controllers\api\Admin;

use App\Http\Controllers\Controller;
use App\Models\OrderView;
use App\Support\ApiCase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Saved order list views (BigCommerce "Custom views"): list-orders?viewId={id}. */
class OrderViewController extends Controller
{
    /** The list-orders filters a view can hold. */
    public const FILTERS = [
        'keyword', 'status', 'productId', 'customerId', 'paymentMethod', 'shippingProvider', 'shippingMethod',
        'fulfillmentSource', 'coupon', 'guest', 'guestsWhoMayBeCustomers', 'channel', 'preorderYes', 'preorderNo',
        'orderIdFrom', 'orderIdTo', 'orderTotalFrom', 'orderTotalTo', 'dateRange', 'dateType', 'dateFrom', 'dateTo',
        'deletedOrder',
    ];

    public function index(): JsonResponse
    {
        $views = OrderView::query()->where('store_id', current_store_id())->orderBy('name')->get();

        return response()->json(['status' => true, 'data' => $views->map($this->row(...)), 'filters' => self::FILTERS]);
    }

    public function store(Request $request): JsonResponse
    {
        return $this->save($request, new OrderView(['store_id' => current_store_id(), 'created_by' => auth('sanctum')->id()]), 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $view = OrderView::query()->where('store_id', current_store_id())->find($id);

        return $view ? $this->save($request, $view, 200) : $this->missing();
    }

    public function destroy(int $id): JsonResponse
    {
        return OrderView::query()->where('store_id', current_store_id())->whereKey($id)->delete()
            ? response()->json(['status' => true, 'message' => 'Order view deleted.'])
            : $this->missing();
    }

    private function save(Request $request, OrderView $view, int $code): JsonResponse
    {
        $validated = validator(ApiCase::camelInput($request->all()), [
            'name'          => ['required', 'string', 'max:100', Rule::unique('tenant.order_views', 'name')->where('store_id', $view->store_id)->ignore($view->id)],
            'filters'       => ['required', 'array:' . implode(',', self::FILTERS), 'min:1'],
            'filters.*'     => ['nullable', fn ($attribute, $value, $fail) => is_scalar($value) || $value === null ? null : $fail('Each filter must be a single value.')],
            'sortBy'        => 'nullable|string|max:50',
            'sortDirection' => 'nullable|in:ASC,DESC,asc,desc',
        ])->validate();

        // list-orders reads true / false as text, as a query string sends them.
        $filters = array_map(
            fn ($value) => is_bool($value) ? ($value ? 'true' : 'false') : (string) $value,
            array_filter($validated['filters'], fn ($value) => $value !== null && $value !== '')
        );
        if ($filters === []) {
            throw \Illuminate\Validation\ValidationException::withMessages(['filters' => ['Choose at least one filter.']]);
        }

        $view->fill([
            'name'           => $validated['name'],
            'filters'        => $filters,
            'sort_by'        => $validated['sortBy'] ?? null,
            'sort_direction' => isset($validated['sortDirection']) ? strtoupper($validated['sortDirection']) : null,
        ])->save();

        return response()->json(['status' => true, 'message' => 'Order view saved.', 'data' => $this->row($view)], $code);
    }

    private function row(OrderView $view): array
    {
        return [
            'id' => $view->id, 'name' => $view->name, 'filters' => $view->filters,
            'sortBy' => $view->sort_by, 'sortDirection' => $view->sort_direction,
        ];
    }

    private function missing(): JsonResponse
    {
        return response()->json(['status' => false, 'message' => 'Order view not found.'], 404);
    }
}
