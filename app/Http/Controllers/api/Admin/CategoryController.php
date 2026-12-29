<?php

namespace App\Http\Controllers\api\Admin;

use App\Models\Product;
use App\Models\Category;
use Illuminate\Support\Str;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Http\Resources\ProductResource;
use App\Http\Resources\CategoryResource;
use App\Http\Resources\PopularProductResource;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;


class CategoryController extends Controller
{
    protected $visited = [];

    // public function index(Request $request)
    // {
    //     $storeId = current_store_id();

    //     if (!$storeId) {
    //         return response()->json([
    //             'status' => false,
    //             'message' => 'Missing store-id in headers.'
    //         ], 400);
    //     }

    //     $categories = Category::with(['childrenRecursive', 'products'])
    //         ->where('store_id', $storeId)
    //         ->whereNull('parent_id')
    //         ->get();

    //     $data = $categories->map(function ($category) {
    //         return $this->formatCategoryWithCounts($category);
    //     })->values(); // optional: reset keys

    //     return response()->json([
    //         'status' => true,
    //         'message' => 'Categories retrieved successfully',
    //         'data' => $data,
    //     ]);
    // }

    public function listCategory(Request $request)
    {
        $storeId = current_store_id();

        if (!$storeId) {
            return response()->json([
                'status' => false,
                'message' => 'Missing store-id in headers.'
            ], 400);
        }

        $this->visited = [];

        $categories = Category::where('store_id', $storeId)
            ->whereNull('parent_id')
            ->get();
        $this->loadCategoryTree($categories);

        $data = $categories->map(function ($category) {
            return $this->formatCategorySafe($category, false);
        })->filter()->values();

        return response()->json([
            'status' => true,
            'message' => 'Categories retrieved successfully',
            'data' => $data
        ]);
    }
    public function index(Request $request)
    {
        $storeId = current_store_id();

        if (!$storeId) {
            return response()->json([
                'status' => false,
                'message' => 'Missing store-id in headers.'
            ], 400);
        }

        $this->visited = [];

        $categories = Category::where('store_id', $storeId)
            ->whereNull('parent_id')
            ->where('is_visible', true)
            ->get();
        $this->loadCategoryTree($categories);

        $data = $categories->map(function ($category) {
            return $this->formatCategorySafe($category, true); // true = only visible
        })->filter()->values();

        return response()->json([
            'status' => true,
            'message' => 'Categories retrieved successfully',
            'data' => $data
        ]);
    }

    /**
     * Sets childrenRecursive and products_count on the whole tree with two
     * queries (all subcategories, all product counts) instead of one query
     * with a count per category for every level.
     */
    private function loadCategoryTree($roots): void
    {
        $children = Category::whereNotNull('parent_id')->orderBy('id')->get();
        $counts = Product::query()
            ->join('category_product', 'products.id', '=', 'category_product.product_id')
            ->groupBy('category_product.category_id')
            ->selectRaw('category_product.category_id AS category_id, COUNT(*) AS products_count')
            ->toBase()
            ->pluck('products_count', 'category_id');
        $byParent = $children->groupBy('parent_id');

        foreach ($roots->concat($children) as $category) {
            $category->setAttribute('products_count', (int) ($counts[$category->id] ?? 0));
            $category->setRelation('childrenRecursive', $byParent->get($category->id) ?? $children->take(0));
        }
    }

    private function formatCategorySafe($category, $onlyVisible = false)
    {
        if (isset($this->visited[$category->id])) {
            return null;
        }
        $this->visited[$category->id] = true;

        if ($onlyVisible && !$category->is_visible) {
            return null;
        }

        // Storefront: the shopper's customer group category access.
        if ($onlyVisible && !\App\Services\Catalog\CategoryAccess::allowsCategory((int) $category->id)) {
            return null;
        }

        $subcategories = $category->childrenRecursive
            ->map(fn($child) => $this->formatCategorySafe($child, $onlyVisible))
            ->filter()
            ->values();

        $directProducts = (int) ($category->products_count ?? 0);

        // sirf children ke products, khud ke nahi
        $inSubcategories = (int) $subcategories->sum(function ($child) {
            return (int) ($child['direct_products'] ?? 0) + (int) ($child['in_subcategories'] ?? 0);
        });

        return [
            'id' => $category->id,
            'name' => $category->name,
            'slug' => $category->slug,
            'image' => $category->image ? Storage::disk('s3')->url($category->image) : null,
            'description' => $category->description,
            'is_visible' => $category->is_visible,
            'parent_id' => $category->parent_id,
            'channel' => $category->channel,

            'seo' => [
                'page_title'       => $category->seo_home_title,
                'meta_keywords'    => $category->seo_meta_keywords,
                'meta_description' => $category->seo_meta_description,
                'search_keywords'  => $category->seo_search_keywords,
            ],

            'direct_products'  => $directProducts,
            'total_products'   => $directProducts + $inSubcategories,
            'in_subcategories' => $inSubcategories,

            'subcategories' => $subcategories,
        ];
    }

    private function formatCategoryWithCounts($category)
    {
        $directProducts = $category->products->count();
        $subProducts = $this->countProductsRecursive($category);

        return [
            'id' => $category->id,
            'name' => $category->name,
            'slug' => $category->slug,
            'description' => $category->description,
            'is_visible' => $category->is_visible,
            'channel' => $category->channel,
            'parent_id' => $category->parent_id,
            'total_products' => $directProducts + $subProducts,
            'direct_products' => $directProducts,
            'in_subcategories' => $subProducts,
            'subcategories' => $category->childrenRecursive->map(function ($child) {
                return $this->formatCategoryWithCounts($child);
            })
        ];
    }

    private function countProductsRecursive($category)
    {
        $count = 0;
        foreach ($category->childrenRecursive as $child) {
            $count += $child->products->count();
            $count += $this->countProductsRecursive($child);
        }
        return $count;
    }

    public function show($id)
    {
        $storeId = current_store_id();

        if (!$storeId) {
            return response()->json(['status' => false, 'message' => 'Missing store-id in headers.'], 400);
        }

        try {
            $category = Category::with(['childrenRecursive', 'products'])
                ->where('store_id', $storeId)
                ->findOrFail($id);
            if (!\App\Services\Catalog\CategoryAccess::allowsCategory((int) $category->id)) {
                throw new ModelNotFoundException();
            }
            $this->withoutHiddenSubcategories($category);

            return response()->json([
                'status' => true,
                'category' => new CategoryResource($category),
            ]);
        } catch (ModelNotFoundException $e) {
            return response()->json(['status' => false, 'message' => 'Category not found'], 404);
        }
    }

    public function showBySlug($slug)
    {
        $storeId = current_store_id();

        if (!$storeId) {
            return response()->json(['status' => false, 'message' => 'Missing store-id in headers.'], 400);
        }

        $category = Category::where('store_id', $storeId)
            ->where('slug', $slug)
            ->with(['childrenRecursive', 'products'])
            ->first();

        if (!$category || !\App\Services\Catalog\CategoryAccess::allowsCategory((int) $category->id)) {
            return response()->json(['status' => false, 'message' => 'Category not found'], 404);
        }
        $this->withoutHiddenSubcategories($category);

        return response()->json([
            'status' => true,
            'category' => new CategoryResource($category),
        ]);
    }

    /**
     * Storefront: subcategories outside the shopper's customer group
     * category access are left out (BigCommerce). No change on the dashboard.
     */
    private function withoutHiddenSubcategories(Category $category): void
    {
        if (!\App\Services\Catalog\CategoryAccess::isRestricted() || !$category->relationLoaded('childrenRecursive')) {
            return;
        }
        $children = $category->childrenRecursive->filter(fn ($child) => \App\Services\Catalog\CategoryAccess::allowsCategory((int) $child->id))->values();
        foreach ($children as $child) {
            $this->withoutHiddenSubcategories($child);
        }
        $category->setRelation('childrenRecursive', $children);
    }

    public function storeCategory(Request $request)
    {
        $storeId = current_store_id();

        if (!$storeId) {
            return response()->json(['status' => false, 'message' => 'Missing store-id in headers.'], 400);
        }

        $request->validate([
            'name'        => 'required|string|max:255',
            'description' => 'nullable|string',
            'parentId'    => 'nullable|exists:categories,id',
            'isVisible'   => 'nullable|boolean',
            'channel'     => 'required|string|max:255',
        ]);

        $slug = Str::slug($request->name);

        if (Category::where('slug', $slug)->where('store_id', $storeId)->exists()) {
            return response()->json(['status' => false, 'message' => 'Slug already exists.'], 422);
        }

        $category = Category::create([
            'name' => $request->name,
            'slug' => $slug,
            'description' => $request->description,
            'parent_id' => $request->parentId,
            'is_visible' => $request->boolean('isVisible', true),
            'store_id' => $storeId,
            'channel' => $request->channel,
        ]);

        return response()->json([
            'status' => true,
            'message' => 'Category created successfully',
            'category' => new CategoryResource($category->load(['childrenRecursive', 'products'])),
        ], 201);
    }

    /** 422 when the parent is another store's category, the category itself or one below it. */
    private function parentError(Category $category, mixed $parentId): ?\Illuminate\Http\JsonResponse
    {
        $parentId = (int) $parentId;
        if ($parentId < 1 || $parentId === (int) $category->parent_id) {
            return null;
        }
        $message = null;
        $seen = [];
        for ($current = $parentId; $current && !isset($seen[$current]); $current = (int) $parent->parent_id) {
            $seen[$current] = true;
            $parent = Category::where('store_id', $category->store_id)->find($current);
            if (!$parent) {
                $message = $current === $parentId ? 'The parent category was not found.' : null;
                break;
            }
            if ($current === (int) $category->id) {
                $message = 'A category cannot be placed under itself or one of its subcategories.';
                break;
            }
        }

        return $message === null ? null : response()->json([
            'status' => false, 'message' => $message, 'errors' => ['parentId' => [$message]],
        ], 422);
    }

    public function updateSingleCategory(Request $request, $id)
    {
        $storeId = current_store_id();

        if (!$storeId) {
            return response()->json(['status' => false, 'message' => 'Missing store-id in headers.'], 400);
        }

        try {
            $category = Category::where('store_id', $storeId)->findOrFail($id);

            $request->validate([
                // 'name' => [
                //     'required',
                //     'string',
                //     'max:255',
                //     Rule::unique('categories', 'name')
                //         ->ignore($category->id)  // ✅ $id instead of route $id
                //         ->where(fn($query) => $query->where('store_id', $storeId)), // ✅ closure fix
                // ],
                'name' => 'nullable|string',
                'description' => 'nullable|string',
                'parentId' => 'nullable|exists:categories,id',
                'isVisible' => 'nullable|boolean',
                'channel' => 'nullable|string|max:255',
            ]);

            // $slug = Str::slug($request->name);

            // if (Category::where('slug', $slug)
            //     ->where('id', '!=', $category->id) // ✅ use $category->id
            //     ->where('store_id', $storeId)
            //     ->exists()
            // ) {
            //     return response()->json(['status' => false, 'message' => 'Slug already exists.'], 422);
            // }

            // Only the sent fields change: the visibility switch sends the name
            // and isVisible, and must not move the category to the top level.
            $changes = ['is_visible' => $request->boolean('isVisible', (bool) $category->is_visible)];
            if ($request->filled('name')) {
                $changes['name'] = $request->name;
            }
            foreach (['description' => 'description', 'parentId' => 'parent_id', 'channel' => 'channel'] as $field => $column) {
                if ($request->exists($field)) {
                    $changes[$column] = $request->input($field);
                }
            }
            if ($error = $this->parentError($category, $changes['parent_id'] ?? null)) {
                return $error;
            }
            $category->update($changes);

            return response()->json([
                'status' => true,
                'message' => 'Category updated successfully',
                'category' => new CategoryResource($category->load(['childrenRecursive', 'products'])),
            ]);
        } catch (ModelNotFoundException $e) {
            return response()->json(['status' => false, 'message' => 'Category not found'], 404);
        }
    }

    public function updateCategoryExtras(Request $request, $id)
    {
        $storeId = current_store_id();
        if (!$storeId) {
            return response()->json(['status' => false, 'message' => 'Missing store-id in headers.'], 400);
        }

        try {
            $category = Category::where('store_id', $storeId)->findOrFail($id);

            // simple validation only (no unique rules)
            $request->validate([
                'name'                => 'nullable|string|max:255',
                'slug'                => 'nullable|string|max:255',
                'description'         => 'nullable|string',
                'parentId'            => 'nullable|integer',
                'isVisible'           => 'nullable|boolean',
                'channel'             => 'nullable|string|max:100',

                'templateLayout'      => 'nullable|string|max:100',
                'sortOrder'           => 'nullable|integer',
                'defaultProductSort'  => 'nullable|string|max:100',

                'seoHomeTitle'        => 'nullable|string|max:70',
                'seoMetakeywords'     => 'nullable|string|max:255',
                'seoMetaDescription'  => 'nullable|string|max:160',
                'seoSearchKeywords'   => 'nullable|string|max:255',

                'image'               => 'nullable|image|mimes:jpg,jpeg,png,webp|max:4096',
            ]);

            // figure out slug (preserve slash)
            $finalSlug = $category->slug;
            if ($request->filled('slug')) {
                $finalSlug = trim($request->slug, '/');
            } elseif ($request->filled('name')) {
                $finalSlug = Str::slug($request->name);
            }

            // payload: only set fields that were sent
            $data = [];

            if ($request->filled('name'))               $data['name'] = $request->name;
            if ($finalSlug !== $category->slug)         $data['slug'] = $finalSlug;

            if ($request->exists('description'))        $data['description'] = $request->description;
            if ($request->exists('parentId'))           $data['parent_id'] = $request->parentId;
            if ($error = $this->parentError($category, $data['parent_id'] ?? null)) {
                return $error;
            }
            if ($request->filled('isVisible'))          $data['is_visible'] = $request->boolean('isVisible');
            if ($request->exists('channel'))            $data['channel'] = $request->channel;

            if ($request->exists('templateLayout'))     $data['template_layout'] = $request->templateLayout;
            if ($request->exists('sortOrder'))          $data['sort_order'] = $request->sortOrder;
            if ($request->exists('defaultProductSort')) $data['default_product_sort'] = $request->defaultProductSort;

            if ($request->exists('seoHomeTitle'))       $data['seo_home_title'] = $request->seoHomeTitle;
            if ($request->exists('seoMetakeywords'))    $data['seo_meta_keywords'] = $request->seoMetakeywords;
            if ($request->exists('seoMetaDescription')) $data['seo_meta_description'] = $request->seoMetaDescription;
            if ($request->exists('seoSearchKeywords'))  $data['seo_search_keywords'] = $request->seoSearchKeywords;

            // image (S3)
            if ($request->hasFile('image')) {
                $file = $request->file('image');

                $name = Str::slug(
                    pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME)
                );
                $extension = $file->getClientOriginalExtension();
                $fileName = time() . '_' . $name . '.' . $extension;

                $legacyStoreId = current_legacy_store_id();
                if (!$legacyStoreId) return response()->json(['status' => false, 'message' => 'Store storage identity is unavailable.'], 422);
                $path = app(\App\Services\StoreScopedMedia::class)->putFile(
                    $file, 'category_images', $legacyStoreId, (int) $category->id
                );

                $data['image'] = $path;
            }

            if (!empty($data)) {
                $category->update($data);
            }

            return response()->json([
                'status'   => true,
                'message'  => 'Category updated successfully',
                'category' => new CategoryResource(
                    $category->fresh()->load(['childrenRecursive', 'products'])
                ),
            ]);
        } catch (ModelNotFoundException $e) {
            return response()->json(['status' => false, 'message' => 'Category not found'], 404);
        }
    }

    public function updateBulkCategory(Request $request)
    {
        $storeId = current_store_id();

        if (!$storeId) {
            return response()->json(['status' => false, 'message' => 'Missing store-id in headers.'], 400);
        }

        $request->validate([
            'categories' => 'required|array|min:1',
            'categories.*.id' => 'required|exists:categories,id',
            'categories.*.name' => 'required|string|max:255',
            'categories.*.description' => 'nullable|string',
            'categories.*.parentId' => 'nullable|exists:categories,id',
            'categories.*.isVisible' => 'nullable|boolean',
            'categories.*.channel' => 'nullable|string|max:255',
        ]);

        $updated = [];

        foreach ($request->categories as $data) {
            // The dashboard list sends the row as it received it (parent_id).
            if (!array_key_exists('parentId', $data) && array_key_exists('parent_id', $data)) {
                $data['parentId'] = $data['parent_id'];
            }
            try {
                $category = Category::where('store_id', $storeId)->findOrFail($data['id']);

                // $slug = Str::slug($data['name']);

                // if (Category::where('slug', $slug)
                //     ->where('id', '!=', $data['id'])
                //     ->where('store_id', $storeId)
                //     ->exists()) {
                //     return response()->json([
                //         'status' => false,
                //         'message' => "Slug already exists for: {$data['name']}"
                //     ], 422);
                // }

                // Only the sent fields change (see updateSingleCategory).
                $parentId = array_key_exists('parentId', $data) ? ($data['parentId'] ?: null) : $category->parent_id;
                if ($error = $this->parentError($category, $parentId)) {
                    return $error;
                }
                $category->update([
                    'name' => $data['name'],
                    // 'slug' => $slug,
                    'description' => array_key_exists('description', $data) ? $data['description'] : $category->description,
                    'parent_id' => $parentId,
                    'is_visible' => isset($data['isVisible']) ? (bool)$data['isVisible'] : $category->is_visible,
                    'channel' => $data['channel'] ?? $category->channel,
                ]);

                $updated[] = new CategoryResource($category->load(['childrenRecursive', 'products']));
            } catch (ModelNotFoundException $e) {
                return response()->json(['status' => false, 'message' => "Category not found: ID {$data['id']}"], 404);
            }
        }

        return response()->json([
            'status' => true,
            'message' => 'Bulk categories updated successfully',
            'categories' => $updated,
        ]);
    }


    public function destroyCategory(Request $request)
    {
        $storeId = current_store_id();

        if (!$storeId) {
            return response()->json([
                'status' => false,
                'message' => 'Missing store-id in headers.'
            ], 400);
        }

        $request->validate([
            'ids' => 'required|array',
        ]);

        $deleted = [];
        $notFound = [];

        foreach ($request->ids as $id) {
            $category = Category::where('store_id', $storeId)->find($id);

            if ($category) {

                // 1. products table mein category_id null kar do
                \DB::table('products')
                    ->where('category_id', $id)
                    ->update(['category_id' => null]);

                // 2. category_product pivot table se related records delete kar do
                \DB::table('category_product')
                    ->where('category_id', $id)
                    ->delete();

                // 3. Category delete kar do
                $category->delete();

                $deleted[] = $id;
            } else {
                $notFound[] = $id;
            }
        }

        return response()->json([
            'status' => true,
            'message' => 'Delete process completed.',
            'deletedIds' => $deleted,
            'notFoundIds' => $notFound,
        ]);
    }

    // public function filter(Request $request)
    // {
    //     try {
    //         $storeId = current_store_id();

    //         if (!$storeId) {
    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'Missing store-id in headers.',
    //             ], 400);
    //         }

    //         $query = Product::query()
    //             ->where('store_id', $storeId)
    //             ->with(['brand', 'categories', 'images', 'content', 'seo']);

    //         // ✅ Filters
    //         // if ($request->filled('categoryId')) {
    //         //     $query->where('category_id', $request->categoryId);
    //         // }

    //         if ($request->filled('categoryIds')) {
    //             $categoryIds = explode(',', $request->categoryIds); // support multiple IDs
    //             $query->whereHas('categories', function ($q) use ($categoryIds) {
    //                 $q->whereIn('categories.id', $categoryIds);
    //             });
    //         }

    //         if ($request->filled('brandId')) {
    //             $query->where('brand_id', $request->brandId);
    //         }

    //         if ($request->filled('minPrice')) {
    //             $query->where('price', '>=', $request->minPrice);
    //         }

    //         if ($request->filled('maxPrice')) {
    //             $query->where('price', '<=', $request->maxPrice);
    //         }

    //         // ✅ Sorting
    //         if ($request->filled('sortBy')) {
    //             switch ($request->sortBy) {
    //                 case 'priceLowToHigh':
    //                     $query->orderBy('price', 'asc');
    //                     break;
    //                 case 'priceHighToLow':
    //                     $query->orderBy('price', 'desc');
    //                     break;
    //                 case 'latest':
    //                     $query->orderBy('created_at', 'desc');
    //                     break;
    //                 case 'bestSelling':
    //                     $query->where('sold_count','>',0)
    //                         ->orderBy('sold_count','desc');
    //                     break;
    //                 default:
    //                     $query->orderBy('id', 'desc');
    //             }
    //         } else {
    //             $query->orderBy('id', 'desc');
    //         }

    //         // ✅ Pagination
    //         $page = (int) $request->input('page', 1);
    //         $pageSize = (int) $request->input('pageSize', 12);
    //         $products = $query->paginate($pageSize, ['*'], 'page', $page);

    //         // ✅ Clean response with ProductResource + Pagination Meta
    //         return response()->json([
    //             'status' => true,
    //             'message' => 'Filtered products retrieved successfully',
    //             'data' => ProductResource::collection($products),
    //             'pagination' => [
    //                 'total' => $products->total(),
    //                 'page' => $products->currentPage(),
    //                 'pageSize' => $products->perPage(),
    //                 'lastPage' => $products->lastPage()
    //             ]
    //         ]);
    //     } catch (Exception $e) {
    //         return response()->json([
    //             'status' => false,
    //             'message' => 'Something went wrong.',
    //             'error' => $e->getMessage()
    //         ], 500);
    //     }
    // }

    //     public function filter(Request $request)
    // {
    //     try {
    //         $storeId = current_store_id();

    //         if (!$storeId) {
    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'Missing store-id in headers.',
    //             ], 400);
    //         }

    //         $query = Product::query()
    //             ->where('store_id', $storeId)
    //             ->with(['brand', 'categories', 'images', 'content', 'seo']);

    //         // ✅ CATEGORY FILTER
    //         if ($request->filled('categoryIds')) {
    //             $categoryIds = explode(',', $request->categoryIds);

    //             $allCategoryIds = [];
    //             foreach ($categoryIds as $catId) {
    //                 $allCategoryIds[] = (int)$catId; // include main/parent category

    //                 // Fetch children recursively
    //                 $category = Category::with('childrenRecursive')->find($catId);
    //                 if ($category) {
    //                     $allCategoryIds = array_merge($allCategoryIds, $this->getAllChildCategoryIds($category));
    //                 }
    //             }

    //             $query->whereHas('categories', function ($q) use ($allCategoryIds) {
    //                 $q->whereIn('categories.id', $allCategoryIds);
    //             });
    //         }

    //         // ✅ BRAND FILTER
    //         if ($request->filled('brandId')) {
    //             $query->where('brand_id', $request->brandId);
    //         }

    //         // ✅ PRICE FILTERS
    //         if ($request->filled('minPrice')) {
    //             $query->where('price', '>=', $request->minPrice);
    //         }
    //         if ($request->filled('maxPrice')) {
    //             $query->where('price', '<=', $request->maxPrice);
    //         }

    //         // ✅ SORTING
    //         if ($request->filled('sortBy')) {
    //             switch ($request->sortBy) {
    //                 case 'priceLowToHigh': $query->orderBy('price','asc'); break;
    //                 case 'priceHighToLow': $query->orderBy('price','desc'); break;
    //                 case 'latest': $query->orderBy('created_at','desc'); break;
    //                 case 'bestSelling':
    //                     $query->where('sold_count','>',0)->orderBy('sold_count','desc');
    //                     break;
    //                 default: $query->orderBy('id','desc');
    //             }
    //         } else {
    //             $query->orderBy('id','desc');
    //         }

    //         // ✅ PAGINATION
    //         $page = (int) $request->input('page', 1);
    //         $pageSize = (int) $request->input('pageSize', 12);
    //         $products = $query->paginate($pageSize, ['*'], 'page', $page);

    //         return response()->json([
    //             'status' => true,
    //             'message' => 'Filtered products retrieved successfully',
    //             'data' => ProductResource::collection($products),
    //             'pagination' => [
    //                 'total' => $products->total(),
    //                 'page' => $products->currentPage(),
    //                 'pageSize' => $products->perPage(),
    //                 'lastPage' => $products->lastPage()
    //             ]
    //         ]);

    //     } catch (\Exception $e) {
    //         return response()->json([
    //             'status' => false,
    //             'message' => 'Something went wrong.',
    //             'error' => $e->getMessage()
    //         ], 500);
    //     }
    // }

    // public function filter(Request $request)
    // {
    //     try {
    //         $storeId = current_store_id();

    //         if (!$storeId) {
    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'Missing store-id in headers.',
    //             ], 400);
    //         }

    //         $query = Product::query()
    //             ->where('store_id', $storeId)
    //             ->with([
    //                 'brand:id,name', 
    //                 'categories:id,name', 
    //                 'images:id,product_id,path,is_primary', 
    //             ]);

    //         // ✅ CATEGORY FILTER
    //         if ($request->filled('categoryIds')) {
    //             $categoryIds = explode(',', $request->categoryIds);

    //             $allCategoryIds = [];
    //             foreach ($categoryIds as $catId) {
    //                 $allCategoryIds[] = (int)$catId; // include main/parent category

    //                 // Fetch children recursively
    //                 $category = Category::with('childrenRecursive')->find($catId);
    //                 if ($category) {
    //                     $allCategoryIds = array_merge($allCategoryIds, $this->getAllChildCategoryIds($category));
    //                 }
    //             }

    //             $query->whereHas('categories', function ($q) use ($allCategoryIds) {
    //                 $q->whereIn('categories.id', $allCategoryIds);
    //             });
    //         }

    //         // ✅ BRAND FILTER
    //         if ($request->filled('brandId')) {
    //             $query->where('brand_id', $request->brandId);
    //         }

    //         // ✅ PRICE FILTERS
    //         if ($request->filled('minPrice')) {
    //             $query->where('price', '>=', $request->minPrice);
    //         }
    //         if ($request->filled('maxPrice')) {
    //             $query->where('price', '<=', $request->maxPrice);
    //         }

    //         // ✅ SORTING
    //         if ($request->filled('sortBy')) {
    //             switch ($request->sortBy) {
    //                 case 'priceLowToHigh': $query->orderBy('price','asc'); break;
    //                 case 'priceHighToLow': $query->orderBy('price','desc'); break;
    //                 case 'latest': $query->orderBy('created_at','desc'); break;
    //                 case 'bestSelling':
    //                     $query->where('sold_count','>',0)->orderBy('sold_count','desc');
    //                     break;
    //                 default: $query->orderBy('id','desc');
    //             }
    //         } else {
    //             $query->orderBy('id','desc');
    //         }

    //          // ✅ LIMIT TOTAL PRODUCTS
    //         $maxProducts = 10000;
    //         $query->limit($maxProducts);

    //         // ✅ PAGINATION
    //         $page = (int) $request->input('page', 1);
    //         $pageSize = (int) $request->input('pageSize', 12);
    //         $products = $query->paginate($pageSize, ['*'], 'page', $page);

    //         return response()->json([
    //             'status' => true,
    //             'message' => 'Filtered products retrieved successfully',
    //             'data' =>PopularProductResource::collection($products),
    //             'pagination' => [
    //                 'total' => $products->total(),
    //                 'page' => $products->currentPage(),
    //                 'pageSize' => $products->perPage(),
    //                 'lastPage' => $products->lastPage()
    //             ]
    //         ]);

    //     } catch (\Exception $e) {
    //         return response()->json([
    //             'status' => false,
    //             'message' => 'Something went wrong.',
    //             'error' => $e->getMessage()
    //         ], 500);
    //     }
    // }

    public function filter(Request $request)
    {
        try {
            $storeId = current_store_id();

            if (!$storeId) {
                return response()->json([
                    'status' => false,
                    'message' => 'Missing store-id in headers.',
                ], 400);
            }

            $query = Product::query()
                ->where('store_id', $storeId)
                ->where('visible_on_storefront', 1)
                ->tap(fn ($products) => \App\Services\Catalog\CategoryAccess::applyToProducts($products))
                ->with([
                    'brand:id,name',
                    'categories:id,name',
                    'images:id,product_id,path,is_primary',
                    'seo:product_id,product_url,page_title,meta_description',
                    'content:id,product_id,availability_text'
                ]);

            if ($request->filled('categoryIds')) {
                $categoryIds = explode(',', $request->categoryIds);
                $allCategoryIds = [];

                foreach ($categoryIds as $catId) {
                    $allCategoryIds[] = (int) $catId;

                    $category = Category::with('childrenRecursive')->find($catId);
                    if ($category) {
                        $allCategoryIds = array_merge($allCategoryIds, $this->getAllChildCategoryIds($category));
                    }
                }

                // Only the categories of the shopper's customer group category access.
                $allowedIds = \App\Services\Catalog\CategoryAccess::allowedCategoryIds();
                if ($allowedIds !== null) {
                    $allCategoryIds = array_values(array_intersect($allCategoryIds, $allowedIds));
                }

                $query->whereHas('categories', function ($q) use ($allCategoryIds) {
                    $q->whereIn('categories.id', $allCategoryIds);
                });
            }

            if ($request->filled('brandId')) {
                $query->where('brand_id', $request->brandId);
            }

            if ($request->filled('minPrice')) {
                $query->where('price', '>=', $request->minPrice);
            }
            if ($request->filled('maxPrice')) {
                $query->where('price', '<=', $request->maxPrice);
            }

            if ($request->filled('sortBy')) {
                $sortBy = strtolower(trim($request->sortBy));
                $sortBy = str_replace(['_', '-', ':', '+'], ' ', $sortBy);
                $sortBy = preg_replace('/\s+/', ' ', $sortBy);

                switch ($sortBy) {
                    case 'a to z':
                    case 'atoz':
                    case 'name asc':
                        $query->orderBy('name', 'asc');
                        break;

                    case 'z to a':
                    case 'ztoa':
                    case 'name desc':
                        $query->orderBy('name', 'desc');
                        break;

                    case 'featured items':
                    case 'featured item':
                    case 'featured':
                    case 'is featured':
                        $query->where('is_featured', 1)->orderBy('id', 'desc');
                        break;

                    case 'newest items':
                    case 'newest item':
                    case 'newest':
                    case 'latest':
                        $query->orderBy('created_at', 'desc');
                        break;

                    case 'price ascending':
                    case 'price low to high':
                    case 'pricelowtohigh':
                        $query->orderBy('price', 'asc');
                        break;

                    case 'price descending':
                    case 'price high to low':
                    case 'pricehightolow':
                        $query->orderBy('price', 'desc');
                        break;

                    case 'best selling':
                    case 'bestselling':
                        $query->orderByRaw(
                            '(SELECT search_count FROM product_searches WHERE product_searches.product_id = products.id AND product_searches.store_id = ?) DESC',
                            [$storeId]
                        )->orderByDesc('id');
                        break;

                    default:
                        $query->orderBy('id', 'desc');
                }
            } else {
                $query->orderBy('id', 'desc');
            }

            $maxProducts = 10000;
            $query->take($maxProducts);

            $page = (int) $request->input('page', 1);
            $pageSize = (int) $request->input('pageSize', 12);

            $products = $query->paginate($pageSize, ['*'], 'page', $page);

            return response()->json([
                'status' => true,
                'message' => 'Filtered products retrieved successfully',
                'data' => PopularProductResource::collection($products),
                'pagination' => [
                    'total' => min($products->total(), $maxProducts),
                    'page' => $products->currentPage(),
                    'pageSize' => $products->perPage(),
                    'lastPage' => ceil(min($products->total(), $maxProducts) / $products->perPage())
                ]
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => false,
                'message' => 'Something went wrong.',
                'error' => $e->getMessage()
            ], 500);
        }
    }



    // Recursive helper function
    private function getAllChildCategoryIds($category)
    {
        $ids = [];
        foreach ($category->childrenRecursive as $child) {
            $ids[] = $child->id;
            $ids = array_merge($ids, $this->getAllChildCategoryIds($child));
        }
        return $ids;
    }
}
