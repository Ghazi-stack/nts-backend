<?php

namespace App\Http\Controllers\api\Web;

use App\Http\Controllers\Controller;
use App\Http\Resources\ProductListResource;
use App\Models\CustomerWishlist;
use App\Models\CustomerWishlistItem;
use App\Models\Product;
use App\Services\Catalog\SellableItems;
use App\Support\ApiCase;
use App\Support\StoreDisplay;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

/**
 * Wish lists like BigCommerce: a customer has several named lists; a shared
 * one opens for anyone with its link, a private one only for its owner.
 * Works while Settings > Display > Enable Wishlist is on.
 */
class CustomerWishlistController extends Controller
{
    private const DEFAULT_NAME = 'My Wish List';

    public function index(Request $request): JsonResponse
    {
        $this->requireEnabled();
        $wishlists = $this->owned($request)->withCount('visibleItems')->orderBy('id')->paginate($this->perPage($request));

        // The product page marks the lists that already hold its product.
        $productId = $this->catalogId((int) $request->query('productId'));
        $holding = $productId
            ? CustomerWishlistItem::whereIn('wishlist_id', $wishlists->pluck('id'))->where('product_id', $productId)->pluck('wishlist_id')->all()
            : [];

        return response()->json([
            'status' => true,
            'message' => 'Wish lists retrieved successfully',
            'data' => $wishlists->map(fn ($wishlist) => $this->summary($wishlist)
                + ($productId ? ['containsProduct' => in_array($wishlist->id, $holding, true)] : []))->values(),
            'pagination' => $this->pagination($wishlists),
        ]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $this->requireEnabled();

        return $this->details($request, $this->ownedOrFail($request, $id), 'Wish list retrieved successfully');
    }

    /** Anyone with the link of a shared list; a private or unknown one is not found. */
    public function shared(Request $request, string $token): JsonResponse
    {
        $this->requireEnabled();
        $wishlist = CustomerWishlist::where('store_id', current_store_id())
            ->where('is_public', true)->where('share_token', $token)->first();

        return $wishlist
            ? $this->details($request, $wishlist, 'Wish list retrieved successfully', false)
            : $this->fail('Wish list not found.', 404);
    }

    public function store(Request $request): JsonResponse
    {
        $this->requireEnabled();
        $data = $this->validated($request, [
            'name' => 'required|string|max:255',
            'isPublic' => 'nullable|boolean',
            'productId' => 'nullable|integer',
        ]);
        $productId = empty($data['productId']) ? null : $this->visibleProductId((int) $data['productId']);

        $wishlist = $this->create($request, trim($data['name']), (bool) ($data['isPublic'] ?? false));
        if ($productId) {
            $wishlist->items()->firstOrCreate(['product_id' => $productId]);
        }

        return $this->saved($wishlist, 'Wish list created successfully', 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $this->requireEnabled();
        $wishlist = $this->ownedOrFail($request, $id);
        $data = $this->validated($request, [
            'name' => 'sometimes|required|string|max:255',
            'isPublic' => 'sometimes|required|boolean',
        ]);
        $wishlist->update(ApiCase::toColumns($data, ['name' => 'name', 'isPublic' => 'is_public']));

        return $this->saved($wishlist, 'Wish list updated successfully');
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $this->requireEnabled();
        $this->ownedOrFail($request, $id)->delete();

        return response()->json(['status' => true, 'message' => 'Wish list deleted successfully']);
    }

    public function destroyAll(Request $request): JsonResponse
    {
        $this->requireEnabled();
        $deleted = $this->owned($request)->delete();

        return response()->json(['status' => true, 'message' => 'All wish lists deleted successfully', 'deleted' => $deleted]);
    }

    /** Without wishlistId: the customer's first list, made when there is none. */
    public function addItem(Request $request): JsonResponse
    {
        $this->requireEnabled();
        $data = $this->validated($request, [
            'productId' => 'required|integer',
            'wishlistId' => 'nullable|integer',
        ]);
        $productId = $this->visibleProductId((int) $data['productId']);
        $wishlist = !empty($data['wishlistId'])
            ? $this->ownedOrFail($request, (int) $data['wishlistId'])
            : ($this->owned($request)->orderBy('id')->first() ?? $this->create($request, self::DEFAULT_NAME, false));

        $item = $wishlist->items()->firstOrCreate(['product_id' => $productId]);

        return response()->json([
            'status' => true,
            'message' => $item->wasRecentlyCreated ? 'Product added to your wish list' : 'Product is already in this wish list',
            'data' => ['itemId' => $item->id, 'productId' => $productId, 'wishlist' => $this->summary($wishlist->loadCount('visibleItems'))],
        ], $item->wasRecentlyCreated ? 201 : 200);
    }

    public function removeItem(Request $request, int $id, int $itemId): JsonResponse
    {
        $this->requireEnabled();
        if (!$this->ownedOrFail($request, $id)->items()->whereKey($itemId)->delete()) {
            return $this->fail('Wish list item not found.', 404);
        }

        return response()->json(['status' => true, 'message' => 'Product removed from your wish list']);
    }

    private function details(Request $request, CustomerWishlist $wishlist, string $message, bool $owner = true): JsonResponse
    {
        $items = $wishlist->visibleItems()
            ->with(['product' => fn ($query) => $query->with(['brand', 'images', 'seo', 'categories'])])
            ->orderByDesc('id')->paginate($this->perPage($request));
        $summary = $this->summary($wishlist->loadCount('visibleItems'));

        return response()->json([
            'status' => true,
            'message' => $message,
            'data' => ($owner ? $summary : ['name' => $summary['name'], 'itemCount' => $summary['itemCount']]) + [
                'canEdit' => $owner,
                'items' => $items->map(fn ($item) => [
                    'itemId' => $item->id,
                    'addedAt' => $item->created_at,
                    'product' => (new ProductListResource($item->product))->resolve($request),
                ])->values(),
            ],
            'pagination' => $this->pagination($items),
        ]);
    }

    private function summary(CustomerWishlist $wishlist): array
    {
        $storefront = rtrim((string) optional(request()->attributes->get('resolved_store'))->base_url, '/');
        if ($storefront !== '' && !preg_match('#^https?://#i', $storefront)) {
            $storefront = 'https://' . $storefront;
        }

        return [
            'id' => $wishlist->id,
            'name' => $wishlist->name,
            'isPublic' => (bool) $wishlist->is_public,
            'itemCount' => (int) $wishlist->visible_items_count,
            // Only a shared list has a link to give away.
            'shareToken' => $wishlist->is_public ? $wishlist->share_token : null,
            'shareUrl' => $wishlist->is_public ? "{$storefront}/wishlist/{$wishlist->share_token}" : null,
            'createdAt' => $wishlist->created_at,
            'updatedAt' => $wishlist->updated_at,
        ];
    }

    private function saved(CustomerWishlist $wishlist, string $message, int $status = 200): JsonResponse
    {
        return response()->json(['status' => true, 'message' => $message, 'data' => $this->summary($wishlist->loadCount('visibleItems'))], $status);
    }

    private function create(Request $request, string $name, bool $isPublic): CustomerWishlist
    {
        return CustomerWishlist::create([
            'store_id' => current_store_id(), 'user_id' => $request->user()->id, 'name' => $name, 'is_public' => $isPublic,
        ]);
    }

    private function owned(Request $request)
    {
        return CustomerWishlist::where('store_id', current_store_id())->where('user_id', $request->user()->id);
    }

    private function ownedOrFail(Request $request, int $id): CustomerWishlist
    {
        return $this->owned($request)->find($id) ?? abort($this->fail('Wish list not found.', 404));
    }

    private function catalogId(int $productId): ?int
    {
        return $productId > 0 ? (SellableItems::roots([$productId])[$productId] ?? $productId) : null;
    }

    private function visibleProductId(int $productId): int
    {
        $catalogId = $this->catalogId($productId);
        $exists = $catalogId && Product::where('store_id', current_store_id())->where('visible_on_storefront', 1)->whereKey($catalogId)
            ->tap(fn ($products) => \App\Services\Catalog\CategoryAccess::applyToProducts($products))->exists();

        return $exists ? $catalogId : abort($this->fail('Product not found.', 404));
    }

    private function validated(Request $request, array $rules): array
    {
        $validator = Validator::make(ApiCase::camelInput($request->all()), $rules);
        if ($validator->fails()) {
            abort(response()->json(['status' => false, 'message' => $validator->errors()->first(), 'errors' => $validator->errors()], 422));
        }

        return $validator->validated();
    }

    private function requireEnabled(): void
    {
        if (!StoreDisplay::enabled(current_store_id(), 'enableWishlist')) {
            abort($this->fail('Wish lists are not enabled for this store.', 403));
        }
        if (!Schema::connection('tenant')->hasTable('customer_wishlist_items')) {
            abort($this->fail('Run the tenant migrations to use wish lists.', 503));
        }
    }

    private function fail(string $message, int $status): JsonResponse
    {
        return response()->json(['status' => false, 'message' => $message], $status);
    }

    private function perPage(Request $request): int
    {
        return min(100, max(1, (int) $request->query('perPage', 20)));
    }

    private function pagination($page): array
    {
        return [
            'total' => $page->total(), 'count' => $page->count(), 'perPage' => $page->perPage(),
            'currentPage' => $page->currentPage(), 'totalPages' => $page->lastPage(),
        ];
    }
}
