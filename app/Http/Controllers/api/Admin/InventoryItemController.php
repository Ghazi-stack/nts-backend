<?php

namespace App\Http\Controllers\api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductIdentifier;
use App\Models\StaffLog;
use App\Services\ProductCache;
use App\Services\ProductInventoryFields;
use App\Services\StockPolicy;
use App\Support\ApiCase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Products > Edit inventory: stock and backorder fields of several products at once. */
class InventoryItemController extends Controller
{
    private const MAX_ITEMS = 250;

    public function __construct(private StockPolicy $policy)
    {
    }

    /** GET /api/dashboard/inventory/items */
    public function index(Request $request): JsonResponse
    {
        $input = ApiCase::camelInput($request->all());
        if (is_string($input['productIds'] ?? null)) {
            $input['productIds'] = array_values(array_filter(explode(',', $input['productIds']), fn ($id) => trim($id) !== ''));
        }
        $validated = validator($input, [
            'productIds'   => 'nullable|array|max:' . self::MAX_ITEMS,
            'productIds.*' => 'integer',
            'page'         => 'nullable|integer|min:1',
            'pageSize'     => 'nullable|integer|min:1|max:' . self::MAX_ITEMS,
        ])->validate();

        $query = $this->stockRows()->with('identifiers')->where('store_id', (int) current_store_id());
        if (!empty($validated['productIds'])) {
            $query->where(fn ($match) => $match->whereIn('id', $validated['productIds'])->orWhere(fn ($variants) => $variants
                ->where('item_type', Product::ITEM_TYPE_VARIANT)->whereIn('parent_id', $validated['productIds'])));
        }

        // Variants stay with their product.
        \App\Support\CatalogFeatures::ready()
            ? $query->orderByRaw('CASE WHEN item_type = ? THEN parent_id ELSE id END DESC, id', [Product::ITEM_TYPE_VARIANT])
            : $query->orderByDesc('id');
        $products = $query->paginate((int) ($validated['pageSize'] ?? 10), ['*'], 'page', (int) ($validated['page'] ?? 1));

        return response()->json([
            'status'     => true,
            'data'       => $products->getCollection()->map(fn ($product) => $this->row($product))->values(),
            'pagination' => [
                'total'    => $products->total(),
                'page'     => $products->currentPage(),
                'pageSize' => $products->perPage(),
                'lastPage' => $products->lastPage(),
            ],
        ]);
    }

    /**
     * PUT /api/dashboard/inventory/items {"items": [{"productId", ...}]}
     * Only the fields sent change. All rows are saved, or none.
     */
    public function update(Request $request): JsonResponse
    {
        if (!StockPolicy::ready()) {
            return response()->json(['status' => false, 'message' => 'Run the tenant migrations to use backorder inventory.'], 503);
        }
        $storeId = (int) current_store_id();
        $validated = validator(ApiCase::camelInput($request->all()), [
            'items'             => 'required|array|min:1|max:' . self::MAX_ITEMS,
            'items.*.productId' => 'required|integer|distinct',
            // Added to the stock on hand; use it or onHand.
            'items.*.adjustBy'  => 'sometimes|required|integer|prohibits:items.*.onHand',
            'items.*.onHand'    => 'sometimes|required|integer|min:0',
            'items.*.lowStock'  => 'sometimes|required|integer|min:0',
            'items.*.bpn'       => 'sometimes|nullable|string|max:255',
        ] + ProductInventoryFields::rules('items.*.'))->validate();

        $connection = (new Product())->getConnection();
        $products = $connection->transaction(function () use ($validated, $storeId) {
            $ids = array_column($validated['items'], 'productId');
            sort($ids); // same lock order for every request
            $products = $this->stockRows()->where('store_id', $storeId)->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            foreach ($validated['items'] as $index => $item) {
                $product = $products->get((int) $item['productId']);
                if (!$product) {
                    throw ValidationException::withMessages(["items.$index.productId" => ['Product not found.']]);
                }
                if (!$product->track_inventory) {
                    throw ValidationException::withMessages(["items.$index.productId" => ['Turn on Track inventory for this product first.']]);
                }

                $changes = ProductInventoryFields::columns($item, $storeId, "items.$index.");
                if (array_key_exists('adjustBy', $item)) {
                    $changes['current_stock'] = (int) $product->current_stock + (int) $item['adjustBy'];
                    if ($changes['current_stock'] < 0 && (int) $item['adjustBy'] < 0) {
                        throw ValidationException::withMessages(["items.$index.adjustBy" => ['On hand cannot go below zero.']]);
                    }
                } elseif (array_key_exists('onHand', $item)) {
                    $changes['current_stock'] = (int) $item['onHand'];
                }
                if (array_key_exists('lowStock', $item)) {
                    $changes['low_stock'] = (int) $item['lowStock'];
                }
                $this->save($product, $changes, $storeId);

                if (array_key_exists('bpn', $item)) {
                    ProductIdentifier::query()->updateOrCreate(['product_id' => $product->id], ['store_id' => $storeId, 'bpn' => $item['bpn']]);
                }
            }

            // A product's own stock is the sum of its variants'.
            Product::query()->whereIn('id', $products->filter->isSellableRow()->pluck('parent_id')->unique())->get()
                ->each(fn ($parent) => app(\App\Services\Catalog\VariantCatalog::class)->refreshStock($parent));

            return $products;
        });
        ProductCache::bump($storeId);

        return response()->json([
            'status'  => true,
            'message' => 'Changes successfully saved',
            'data'    => collect($validated['items'])->map(fn ($item) => $this->row($products[(int) $item['productId']]->load('identifiers'))),
        ]);
    }

    /** Rows with a stock of their own: a product tracked by variant is listed as its variants. */
    private function stockRows(): \Illuminate\Database\Eloquent\Builder
    {
        if (!\App\Support\CatalogFeatures::ready()) {
            return Product::catalog();
        }
        $byVariant = fn ($query) => $query->select('tracked.id')->from('products as tracked')
            ->where('tracked.has_options', 1)->where('tracked.track_inventory', 1)->where('tracked.inventory_tracking', 'variant');

        return Product::withVariants()->catalog()->where(fn ($rows) => $rows
            ->where(fn ($variants) => $variants->where('item_type', Product::ITEM_TYPE_VARIANT)->whereHas('variant')->whereIn('parent_id', $byVariant))
            ->orWhere(fn ($products) => $products->where(fn ($type) => $type->whereNull('item_type')->orWhere('item_type', '!=', Product::ITEM_TYPE_VARIANT))->whereNotIn('id', $byVariant)));
    }

    private function save(Product $product, array $changes, int $storeId): void
    {
        $product->fill($changes);
        $dirty = $product->getDirty();
        if ($dirty === []) {
            return;
        }
        $old = array_intersect_key($product->getOriginal(), $dirty);
        $product->save();

        StaffLog::record([
            'store_id'    => $storeId,
            'action'      => "Inventory of {$product->sku} | {$product->name} updated ({$product->id})",
            'action_type' => 'product_update',
            'model_type'  => 'Product',
            'model_id'    => $product->id,
            'old_values'  => $old,
            'new_values'  => $dirty,
            'ip_address'  => request()->ip(),
        ]);
    }

    /** Untracked products have no inventory (BigCommerce shows "—"). */
    private function row(Product $product): array
    {
        $levels = $this->policy->levels($product);
        $tracked = $levels['isTracked'];

        return [
            'productId'      => (int) $product->id,
            // Differs from productId on a variant.
            'catalogProductId' => $product->catalog_id,
            'name'           => $product->name,
            'sku'            => $product->sku,
            'trackInventory' => $tracked,
            'onHand'         => $tracked ? (int) $product->current_stock : null,
            'lowStock'       => $tracked ? (int) $product->low_stock : null,
            'bpn'            => $product->identifiers?->bpn,
            ...($tracked ? $this->policy->merchantFields($product) : [
                'safetyStock' => null, 'backorderLimit' => null, 'qtyBackordered' => null, 'backorderMessageId' => null, 'availability' => null,
            ]),
            'unlimitedBackorder' => $levels['unlimitedBackorder'],
            // null with unlimitedBackorder: unlimited
            'availableToSell'    => $levels['availableToSell'],
            'backorderMessage'   => $tracked ? $this->policy->message($product) : null,
        ];
    }
}
