<?php

namespace App\Http\Controllers\api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\ProductFilter;
use App\Services\Catalog\StorefrontFilters;
use App\Services\StoreLogService;
use App\Support\ApiCase;
use App\Support\CatalogFeatures;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Products > Filtering. */
class StorefrontFilterController extends Controller
{
    public function __construct(private StorefrontFilters $filters)
    {
    }

    /** GET /api/dashboard/product-filters?categoryId= */
    public function show(Request $request): JsonResponse
    {
        CatalogFeatures::require();

        return $this->respond($this->categoryId($request->validate(['categoryId' => 'nullable|integer'])['categoryId'] ?? null));
    }

    /**
     * PUT /api/dashboard/product-filters {"isEnabled", "categoryId", "filters": [...]}
     * filters is the whole list, in the order shoppers see it. With categoryId
     * it is that category's own list; without, the storefront's.
     */
    public function update(Request $request): JsonResponse
    {
        CatalogFeatures::require();
        $storeId = (int) current_store_id();
        $validated = validator(ApiCase::camelInput($request->all()), [
            'isEnabled'                  => 'sometimes|required|boolean',
            'categoryId'                 => 'nullable|integer',
            'filters'                    => 'sometimes|required|array|min:1|max:1000',
            'filters.*.type'             => ['required', Rule::in([...array_keys(StorefrontFilters::SYSTEM), StorefrontFilters::OPTION, StorefrontFilters::CUSTOM_FIELD])],
            'filters.*.sourceName'       => 'nullable|string|max:255',
            'filters.*.displayName'      => 'required|string|max:255',
            'filters.*.isVisible'        => 'required|boolean',
            'filters.*.sortBy'           => ['nullable', Rule::in(StorefrontFilters::SORTS)],
            'filters.*.itemsToShow'      => ['nullable', 'integer', Rule::in([5, 10, 15])],
            'filters.*.showProductCount' => 'nullable|boolean',
            'filters.*.isCollapsed'      => 'nullable|boolean',
            'filters.*.settings'         => 'nullable|array',
            'filters.*.settings.*'       => 'boolean',
        ])->validate();
        $categoryId = $this->categoryId($validated['categoryId'] ?? null);
        $filters = $validated['filters'] ?? null;
        if ($filters !== null && count(array_filter($filters, fn ($filter) => filter_var($filter['isVisible'], FILTER_VALIDATE_BOOLEAN))) > StorefrontFilters::MAX_VISIBLE) {
            throw ValidationException::withMessages(['filters' => ['Up to ' . StorefrontFilters::MAX_VISIBLE . ' filters can be visible.']]);
        }

        DB::connection('tenant')->transaction(function () use ($validated, $filters, $categoryId, $storeId) {
            if (array_key_exists('isEnabled', $validated)) {
                DB::connection('tenant')->table('product_filter_settings')->updateOrInsert(['store_id' => $storeId], ['is_enabled' => $validated['isEnabled'], 'updated_at' => now()]);
            }
            if ($filters !== null) {
                $this->save($filters, $categoryId, $storeId);
            }
        });
        StoreLogService::staffAction('Product filtering updated', 'product_filter_update', 'ProductFilter', null, null, ['isEnabled' => $validated['isEnabled'] ?? null, 'categoryId' => $categoryId], $storeId);

        return $this->respond($categoryId, 'Filtering saved.');
    }

    /** DELETE /api/dashboard/product-filters/categories/{categoryId}: use the storefront's filters again. */
    public function reset(int $categoryId): JsonResponse
    {
        CatalogFeatures::require();
        ProductFilter::query()->where('store_id', current_store_id())->where('category_id', $this->categoryId($categoryId))->delete();

        return $this->respond($categoryId, 'The category uses the storefront filters again.');
    }

    private function save(array $filters, ?int $categoryId, int $storeId): void
    {
        // Rows are kept, not replaced: their id is part of storefront URLs.
        $rows = ProductFilter::query()->where('store_id', $storeId)->where('category_id', $categoryId)->get()
            ->keyBy(fn ($row) => $row->type . '|' . mb_strtolower((string) $row->source_name));
        $seen = [];
        foreach (array_values($filters) as $index => $filter) {
            $isSystem = isset(StorefrontFilters::SYSTEM[$filter['type']]);
            $source = $isSystem ? null : trim((string) ($filter['sourceName'] ?? ''));
            if ($source === '') {
                throw ValidationException::withMessages(["filters.{$index}.sourceName" => ['Name the option or custom field.']]);
            }
            $key = $filter['type'] . '|' . mb_strtolower((string) $source);
            if (isset($seen[$key])) {
                throw ValidationException::withMessages(["filters.{$index}" => ['This filter is in the list twice.']]);
            }
            $seen[$key] = true;
            ($rows->get($key) ?? new ProductFilter(['store_id' => $storeId, 'category_id' => $categoryId, 'type' => $filter['type'], 'source_name' => $source]))->fill([
                'name' => $filter['displayName'], 'is_visible' => $filter['isVisible'], 'sort_order' => $index,
                'sort_by' => $filter['sortBy'] ?? 'alphabetical', 'items_to_show' => $filter['itemsToShow'] ?? 10,
                'show_product_count' => $filter['showProductCount'] ?? true, 'is_collapsed' => $filter['isCollapsed'] ?? false,
                'settings' => $filter['type'] === 'other' ? array_intersect_key($filter['settings'] ?? [], StorefrontFilters::OTHER) : null,
            ])->save();
        }
        $rows->reject(fn ($row, $key) => isset($seen[$key]) || !(isset(StorefrontFilters::SYSTEM[$row->type]) || $row->source_name !== null))->each->delete();
    }

    private function categoryId(?int $categoryId): ?int
    {
        if ($categoryId !== null && !Category::query()->where('store_id', current_store_id())->whereKey($categoryId)->exists()) {
            abort(response()->json(['status' => false, 'message' => 'Category not found.'], 404));
        }

        return $categoryId;
    }

    private function respond(?int $categoryId, string $message = 'Filters retrieved.'): JsonResponse
    {
        $storeId = (int) current_store_id();

        return response()->json(['status' => true, 'message' => $message, 'data' => [
            'isEnabled'      => $this->filters->isEnabled($storeId),
            'categoryId'     => $categoryId,
            // The category has no filters of its own: these are the storefront's.
            'isInherited'    => $categoryId !== null && !$this->filters->hasOwn($storeId, $categoryId),
            'maxVisible'     => StorefrontFilters::MAX_VISIBLE,
            'categoriesWithOwnFilters' => ProductFilter::query()->where('store_id', $storeId)->whereNotNull('category_id')->distinct()->pluck('category_id'),
            'filters'        => $this->filters->definitions($storeId, $categoryId, true)->map(fn ($filter) => [
                'id'               => $filter->id,
                'type'             => $filter->type,
                'sourceName'       => $filter->source_name,
                'displayName'      => $filter->name,
                'isVisible'        => $filter->is_visible,
                'sortBy'           => $filter->sort_by,
                'itemsToShow'      => $filter->items_to_show,
                'showProductCount' => $filter->show_product_count,
                'isCollapsed'      => $filter->is_collapsed,
                'settings'         => $filter->type === 'other' ? array_map(fn ($choice) => (bool) ($filter->settings[$choice] ?? true), array_combine(array_keys(StorefrontFilters::OTHER), array_keys(StorefrontFilters::OTHER))) : null,
            ]),
        ]]);
    }
}
