<?php

namespace App\Http\Controllers\api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Currency;
use App\Models\PriceList;
use App\Models\PriceListAssignment;
use App\Models\PriceListRecord;
use App\Models\Product;
use App\Services\StoreLogService;
use App\Support\ApiCase;
use App\Support\CatalogFeatures;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Products > Price lists: other prices for a customer group or for every shopper. */
class PriceListController extends Controller
{
    /** BigCommerce's fallback depth. */
    private const MAX_PRIORITY = 5;

    /** GET /api/dashboard/price-lists */
    public function index(Request $request): JsonResponse
    {
        CatalogFeatures::require();
        $lists = $this->lists()->with('assignments')->withCount('records')
            ->when(trim((string) $request->query('search')), fn ($query, $search) => $query->where('name', 'like', '%' . addcslashes($search, '%_\\') . '%'))
            ->orderBy('name')->get();

        return response()->json(['status' => true, 'data' => $lists->map(fn ($list) => $this->row($list))]);
    }

    /** GET /api/dashboard/price-lists/{id} */
    public function show(int $id): JsonResponse
    {
        CatalogFeatures::require();

        return response()->json(['status' => true, 'data' => $this->row($this->find($id))]);
    }

    /** POST /api/dashboard/price-lists, PUT /api/dashboard/price-lists/{id} {"name", "isActive", "assignments": [{"customerGroup", "priority"}]} */
    public function save(Request $request, ?int $id = null): JsonResponse
    {
        CatalogFeatures::require();
        $storeId = (int) current_store_id();
        $list = $id === null ? new PriceList(['store_id' => $storeId, 'is_active' => false]) : $this->find($id);
        $validated = validator(ApiCase::camelInput($request->all()), [
            'name'          => [$id === null ? 'required' : 'sometimes', 'required', 'string', 'max:255', Rule::unique('tenant.price_lists', 'name')->where('store_id', $storeId)->ignore($list->id)],
            'isActive'      => 'sometimes|required|boolean',
            'assignments'   => 'sometimes|array|max:100',
            // null: every shopper of the storefront.
            'assignments.*.customerGroup' => 'nullable|string|max:255',
            'assignments.*.priority'      => 'nullable|integer|between:1,' . self::MAX_PRIORITY,
        ])->validate();

        DB::connection('tenant')->transaction(function () use ($list, $validated, $storeId) {
            $list->fill(ApiCase::toColumns($validated, ['name' => 'name', 'isActive' => 'is_active']))->save();
            if (!array_key_exists('assignments', $validated)) {
                return;
            }
            $list->assignments()->delete();
            foreach ($validated['assignments'] as $index => $assignment) {
                $group = trim((string) ($assignment['customerGroup'] ?? ''));
                $priority = (int) ($assignment['priority'] ?? 1);
                $other = PriceListAssignment::query()->where(['store_id' => $storeId, 'customer_group' => $group, 'priority' => $priority])->first();
                if ($other) {
                    $name = PriceList::query()->whereKey($other->price_list_id)->value('name');
                    throw ValidationException::withMessages(["assignments.{$index}.customerGroup" => [
                        ($group === '' ? 'All shoppers' : $group) . " already uses the price list {$name}. Remove it there, or give this one a later priority.",
                    ]]);
                }
                PriceListAssignment::create(['store_id' => $storeId, 'price_list_id' => $list->id, 'customer_group' => $group, 'priority' => $priority]);
            }
        });
        StoreLogService::staffAction("Price list {$list->name} " . ($id === null ? 'created' : 'updated') . " ({$list->id})", 'price_list_update', 'PriceList', $list->id, null, $validated, $storeId);

        return response()->json(['status' => true, 'message' => 'Price list saved.', 'data' => $this->row($this->find($list->id))], $id === null ? 201 : 200);
    }

    /** DELETE /api/dashboard/price-lists/{id} */
    public function destroy(int $id): JsonResponse
    {
        CatalogFeatures::require();
        $list = $this->find($id);
        $list->delete();
        StoreLogService::staffAction("Price list {$list->name} deleted ({$id})", 'price_list_delete', 'PriceList', $id, ['name' => $list->name], null, (int) current_store_id());

        return response()->json(['status' => true, 'message' => 'Price list deleted.']);
    }

    /** GET /api/dashboard/price-lists/{id}/records?search=&currencyCode=&onlyPriced=1&page=&pageSize= : products and variants with their list and catalog prices */
    public function records(Request $request, int $id): JsonResponse
    {
        CatalogFeatures::require();
        $list = $this->find($id);
        $validated = $request->validate([
            'search' => 'nullable|string|max:255', 'currencyCode' => 'nullable|string|size:3', 'onlyPriced' => 'nullable|boolean',
            'page' => 'nullable|integer|min:1', 'pageSize' => 'nullable|integer|min:1|max:250',
        ]);
        $currency = $this->currency($validated['currencyCode'] ?? null);
        $prices = PriceListRecord::query()->where('price_list_id', $list->id)->where('currency_code', $currency);
        $search = addcslashes(trim((string) ($validated['search'] ?? '')), '%_\\');
        $products = Product::withVariants()->where('store_id', $list->store_id)
            ->where(fn ($match) => $match->whereNull('item_type')->orWhere('item_type', '!=', Product::ITEM_TYPE_CUSTOM))
            // A variant kept only for its old orders has no price to set.
            ->where(fn ($match) => $match->whereNull('item_type')->orWhere('item_type', '!=', Product::ITEM_TYPE_VARIANT)->orWhereHas('variant'))
            ->when($search !== '', fn ($query) => $query->where(fn ($match) => $match->where('name', 'like', "%{$search}%")->orWhere('sku', 'like', "%{$search}%")))
            ->when($request->boolean('onlyPriced'), fn ($query) => $query->whereIn('products.id', (clone $prices)->select('product_id')))
            ->orderByRaw("CASE WHEN item_type = ? THEN parent_id ELSE id END DESC, id", [Product::ITEM_TYPE_VARIANT])
            ->paginate((int) ($validated['pageSize'] ?? 25));
        $records = $prices->whereIn('product_id', $products->pluck('id'))->get()->keyBy('product_id');

        return response()->json(['status' => true, 'data' => $products->getCollection()->map(fn ($product) => [
            'productId'        => (int) $product->id,
            'catalogProductId' => $product->catalog_id,
            'isVariant'        => $product->isSellableRow(),
            'name'             => $product->name,
            'sku'              => $product->sku,
            // Store default currency.
            'catalogPrice'     => (float) $product->price,
            'catalogSalePrice' => $product->sale_price === null ? null : (float) $product->sale_price,
            'currencyCode'     => $currency,
            'record'           => $this->record($records->get($product->id)),
        ])->values(), 'pagination' => ['total' => $products->total(), 'page' => $products->currentPage(), 'pageSize' => $products->perPage(), 'lastPage' => $products->lastPage()]]);
    }

    /**
     * PUT /api/dashboard/price-lists/{id}/records {"records": [{"productId", "currencyCode",
     * "price", "salePrice", "msrp", "discountType", "bulkPricingTiers": [{"minQty", "price"}]}]}
     * productId: a product, or a variant's productId. A null price removes the record: the catalog price counts again.
     */
    public function saveRecords(Request $request, int $id): JsonResponse
    {
        CatalogFeatures::require();
        $list = $this->find($id);
        $validated = validator(ApiCase::camelInput($request->all()), [
            'records'                => 'required|array|min:1|max:1000',
            'records.*.productId'    => 'required|integer',
            'records.*.currencyCode' => 'nullable|string|size:3',
            'records.*.price'        => 'present|nullable|numeric|min:0|max:999999999',
            'records.*.salePrice'    => 'nullable|numeric|min:0|max:999999999',
            'records.*.msrp'         => 'nullable|numeric|min:0|max:999999999',
            'records.*.discountType' => ['nullable', Rule::in(['percent', 'fixed', 'off-unit'])],
            'records.*.bulkPricingTiers'          => 'nullable|array|max:50',
            'records.*.bulkPricingTiers.*.minQty' => 'required|integer|min:1',
            'records.*.bulkPricingTiers.*.price'  => 'required|numeric|min:0',
        ])->validate();

        $ids = array_map('intval', array_column($validated['records'], 'productId'));
        $known = Product::query()->where('store_id', $list->store_id)->whereIn('id', $ids)->get(['id', 'item_type'])
            ->reject(fn ($product) => in_array($product->item_type, [Product::ITEM_TYPE_CUSTOM, Product::ITEM_TYPE_CONFIGURED], true))->pluck('id')->flip();
        $saved = 0;
        $removed = 0;
        DB::connection('tenant')->transaction(function () use ($validated, $known, $list, &$saved, &$removed) {
            foreach ($validated['records'] as $index => $input) {
                if (!$known->has((int) $input['productId'])) {
                    throw ValidationException::withMessages(["records.{$index}.productId" => ['Product not found.']]);
                }
                $key = ['price_list_id' => $list->id, 'product_id' => (int) $input['productId'], 'currency_code' => $this->currency($input['currencyCode'] ?? null, "records.{$index}.currencyCode")];
                if ($input['price'] === null) {
                    $removed += PriceListRecord::query()->where($key)->delete();
                    continue;
                }
                PriceListRecord::query()->updateOrCreate($key, [
                    'price' => $input['price'], 'sale_price' => $input['salePrice'] ?? null, 'msrp' => $input['msrp'] ?? null,
                    'discount_type' => empty($input['bulkPricingTiers']) ? null : ($input['discountType'] ?? 'percent'),
                    'bulk_pricing_tiers' => $input['bulkPricingTiers'] ?? null,
                ]);
                $saved++;
            }
        });

        return response()->json(['status' => true, 'message' => "{$saved} prices saved, {$removed} removed.", 'data' => ['saved' => $saved, 'removed' => $removed]]);
    }

    private function lists()
    {
        return PriceList::query()->where('store_id', current_store_id());
    }

    private function find(int $id): PriceList
    {
        return $this->lists()->with('assignments')->withCount('records')->find($id)
            ?? abort(response()->json(['status' => false, 'message' => 'Price list not found.'], 404));
    }

    private function currency(?string $code, string $errorKey = 'currencyCode'): string
    {
        $currencies = Currency::query()->where('store_id', current_store_id());
        if ($code === null) {
            return strtoupper((string) ((clone $currencies)->where('is_default', true)->value('code') ?: 'USD'));
        }
        // A display-only currency is never charged, so it has no prices of its own.
        $isUsable = $currencies->where('code', strtoupper($code))->where(fn ($match) => $match->where('is_default', true)->orWhere('is_transactional', true))->exists();

        return $isUsable ? strtoupper($code) : throw ValidationException::withMessages([$errorKey => ['Choose a currency the store charges in.']]);
    }

    private function row(PriceList $list): array
    {
        return [
            'id'          => (int) $list->id,
            'name'        => $list->name,
            'isActive'    => (bool) $list->is_active,
            'recordCount' => (int) $list->records_count,
            'assignments' => $list->assignments->map(fn ($assignment) => [
                'customerGroup' => $assignment->customer_group === '' ? null : $assignment->customer_group,
                'priority'      => $assignment->priority,
            ])->values(),
            'createdAt'   => $list->created_at,
            'updatedAt'   => $list->updated_at,
        ];
    }

    private function record(?PriceListRecord $record): ?array
    {
        return $record ? [
            'price' => $record->price, 'salePrice' => $record->sale_price, 'msrp' => $record->msrp,
            'discountType' => $record->discount_type, 'bulkPricingTiers' => $record->bulk_pricing_tiers ?? [],
        ] : null;
    }
}
