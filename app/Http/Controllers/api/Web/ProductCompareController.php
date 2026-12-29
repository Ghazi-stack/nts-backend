<?php

namespace App\Http\Controllers\api\Web;

use App\Http\Controllers\Controller;
use App\Http\Resources\ProductListResource;
use App\Models\Product;
use App\Services\Catalog\SellableItems;
use App\Support\StoreDisplay;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Side-by-side product comparison, like BigCommerce /compare/1/2/3.
 * Works while Settings > Display > Enable Product Comparisons is on.
 */
class ProductCompareController extends Controller
{
    private const MAX_PRODUCTS = 20;

    public function index(Request $request): JsonResponse
    {
        $storeId = current_store_id();
        if (!StoreDisplay::enabled($storeId, 'enableProductComparisons')) {
            return response()->json(['status' => false, 'message' => 'Product comparisons are not enabled for this store.'], 403);
        }

        $ids = $request->query('ids', '');
        $ids = array_slice(array_values(array_unique(array_filter(array_map('intval', is_array($ids) ? $ids : preg_split('#[,/]#', (string) $ids))))), 0, self::MAX_PRODUCTS);
        if ($ids === []) {
            return response()->json(['status' => false, 'message' => 'Choose the products to compare.', 'errors' => ['ids' => ['Choose the products to compare.']]], 422);
        }

        $roots = SellableItems::roots($ids);
        $ids = array_values(array_unique(array_map(fn ($id) => $roots[$id] ?? $id, $ids)));
        $showRating = StoreDisplay::enabled($storeId, 'showProductRating', true);
        $products = Product::where('store_id', $storeId)->where('visible_on_storefront', 1)->whereIn('id', $ids)
            ->tap(fn ($products) => \App\Services\Catalog\CategoryAccess::applyToProducts($products))
            ->with(['brand', 'images', 'seo', 'content', 'categories'])
            ->withCount('reviews')->withAvg('reviews', 'rating')
            ->get()->sortBy(fn ($product) => array_search((int) $product->id, $ids, true))->values();

        return response()->json([
            'status' => true,
            'message' => 'Products retrieved successfully',
            'data' => [
                'count' => $products->count(),
                'showRating' => $showRating,
                'products' => $products->map(fn ($product) => (new ProductListResource($product))->resolve($request) + [
                    'summary' => $this->summary($product->content?->description),
                    'availabilityText' => $product->content?->availability_text,
                    'averageRating' => $showRating ? round((float) $product->reviews_avg_rating, 1) : null,
                    'reviewCount' => $showRating ? (int) $product->reviews_count : null,
                    'customFields' => (object) collect($product->custom_fields ?? [])->mapWithKeys(fn ($value, $key) => [
                        trim((string) $key, '"') => is_string($value) ? trim($value, '"') : $value,
                    ])->all(),
                ])->values(),
            ],
        ]);
    }

    private function summary(?string $html): string
    {
        $text = html_entity_decode(strip_tags(str_replace('<', ' <', (string) $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return Str::limit(trim((string) preg_replace('/[\s\x{A0}]+/u', ' ', $text)), 250);
    }
}
