<?php

namespace App\Http\Controllers\api\Admin;

use Exception;
use App\Models\User;
use App\Models\Brand;
use App\Models\Order;
use League\Csv\Reader;
use App\Models\Product;
use App\Models\Category;
use App\Models\ProductSeo;
use Illuminate\Support\Str;
use App\Models\ProductImage;
use Illuminate\Http\Request;
use App\Exports\ProductExport;
use App\Imports\ProductImport;
use App\Models\ProductContent;
use App\Models\ProductIdentifier;
use App\Jobs\ProcessProductImport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Maatwebsite\Excel\Facades\Excel;
use Illuminate\Support\Facades\Cache;
use App\Http\Resources\ProductResource;
use App\Http\Resources\ProductListResource;
use App\Http\Resources\PopularProductResource;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use App\Models\OrderItem;
use App\Models\StaffLog;
use Carbon\Carbon;
use PhpOffice\PhpSpreadsheet\IOFactory;

class ProductController extends Controller
{
    // public function index(Request $request)
    // {
    //     try {
    //         $query = Product::with(['brand', 'categories', 'images','seo','content'])
    //             ->where('store_id', current_store_id());

    //         if ($request->has('isFeatured')) {
    //             $query->where('is_featured', $request->boolean('isFeatured'));
    //         }

    //         if ($request->has('isVisible')) {
    //             $query->where('visible_on_storefront', $request->boolean('isVisible'));
    //         }

    //         if ($request->has('outOfStock') && $request->boolean('outOfStock')) {
    //             $query->where('current_stock', '<=', 0);
    //         }

    //         if ($request->has('inventoryLow')) {
    //             $query->whereColumn('current_stock', '<=', 'low_stock');
    //         }

    //         if ($request->has('search')) {
    //             $q = $request->search;
    //             $query->where(function ($sub) use ($q) {
    //                 $sub->where('name', 'like', "%$q%")
    //                     ->orWhere('sku', 'like', "%$q%");
    //             });
    //         }

    //         if ($request->has('sortBy')) {
    //             $query->orderBy($request->sortBy, $request->get('sortOrder', 'asc'));
    //         } else {
    //             $query->orderBy('id', 'desc');
    //         }

    //         $page = (int) $request->input('page', 1);
    //         $pageSize = (int) $request->input('pageSize', 50);
    //         $products = $query->paginate($pageSize, ['*'], 'page', $page);

    //         return response()->json([
    //             'status' => true,
    //             'message' => 'Product list fetched.',
    //             'data' => ProductResource::collection($products),
    //             'pagination' => [
    //                 'total' => $products->total(),
    //                 'page' => $products->currentPage(),
    //                 'pageSize' => $products->perPage(),
    //                 'lastPage' => $products->lastPage()
    //             ]
    //         ]);
    //     } catch (Exception $e) {
    //         return response()->json(['error' => $e->getMessage()], 500);
    //     }
    // }

    public function index(Request $request)
    {
        try {
            $storeId = current_store_id();

            if (!$storeId) {
                return response()->json(['error' => 'Store not selected.'], 400);
            }

            $query = Product::with([
                'brand:id,name',
                'categories:id,name',
                'images:id,product_id,path,is_primary',
                'seo',
            ])
                ->select([
                    'id',
                    'name',
                    'slug',
                    'sku',
                    'price',
                    'msrp',
                    'brand_id',
                    'current_stock',
                    'product_type',
                    ...\App\Services\StockPolicy::productColumns(),
                    ...\App\Support\CatalogFeatures::productColumns(),
                    'is_featured',
                    'sale_price',
                    'discount_type',
                    'bulk_pricing_tiers',
                    'call_Pricing_Label',
                    'call_Pricing_Phone',
                    'cost_price',
                    'free_shipping',
                    'fixed_shipping_cost',
                    'track_inventory',
                    'low_stock',
                    'allow_purchase',
                    'visible_on_storefront',
                    'min_purchase_quantity',
                    'max_purchase_quantity',
                    'purchasability_status',
                    'is_redirect',
                    'is_duplicate',
                    'parent_id',
                    'store_id',
                    // Read by ProductListResource (dimensions, quantity,
                    // callPricing): without them the list showed 0 / null.
                    'dimensions',
                    'quantity',
                    'call_pricing',
                ])
                ->catalog()
                ->where('store_id', $storeId);

            if ($request->has('isFeatured')) {
                $query->where('is_featured', $request->boolean('isFeatured'));
            }

            if ($request->has('freeShipping') && !in_array($request->freeShipping, ['no_preference', 'No Preference', ''], true)) {
                $isFree = $request->boolean('freeShipping');
                $query->where(function ($q) use ($isFree) {
                    $q->where('free_shipping', $isFree);
                });
            }

            if ($request->has('outOfStock') && $request->boolean('outOfStock')) {
                $query->where('current_stock', '<=', 0);
            }

            if ($request->has('inventoryLow') && $request->boolean('inventoryLow')) {
                $query->whereColumn('current_stock', '<=', 'low_stock')
                    ->where('current_stock', '>', 0);
            }

            // BigCommerce's "Last imported" view.
            if ($request->boolean('lastImported')) {
                \App\Services\ProductLastImport::filter($query, (int) $storeId);
            }

            if ($request->filled('search')) {
                $q = $request->search;
                $query->where(function ($sub) use ($q) {
                    $sub->where('name', 'like', "%{$q}%")
                        ->orWhere('sku', 'like', "%{$q}%")
                        ->orHasVariantSku((string) $q);
                });
            }

            if ($request->filled('searchKeywords')) {
                $keywords = $request->searchKeywords;
                $query->where(function ($q) use ($keywords) {
                    $q->where('name', 'like', "%{$keywords}%")
                        ->orWhere('sku', 'like', "%{$keywords}%")
                        ->orWhere('search_keywords', 'like', "%{$keywords}%")
                        ->orWhereHas('brand', function ($brandQuery) use ($keywords) {
                            $brandQuery->where('name', 'like', "%{$keywords}%");
                        });
                });
            }

            if ($request->filled('brandId')) {
                $query->where('brand_id', $request->brandId);
            }

            if ($request->filled('categoryIds')) {
                $categoryIds = is_array($request->categoryIds)
                    ? $request->categoryIds
                    : [$request->categoryIds];

                $query->whereHas('categories', function ($q) use ($categoryIds) {
                    $q->whereIn('categories.id', $categoryIds);
                });
            }

            if ($request->filled('priceMin')) {
                $query->where('price', '>=', $request->priceMin);
            }

            if ($request->filled('priceMax')) {
                $query->where('price', '<=', $request->priceMax);
            }

            if ($request->filled('soldMin')) {
                $query->where('sold_count', '>=', $request->soldMin);
            }

            if ($request->filled('soldMax')) {
                $query->where('sold_count', '<=', $request->soldMax);
            }

            if ($request->filled('inventoryMin')) {
                $query->where('current_stock', '>=', $request->inventoryMin);
            }

            if ($request->filled('inventoryMax')) {
                $query->where('current_stock', '<=', $request->inventoryMax);
            }

            if ($request->filled('isVisible')) {
                $query->where('visible_on_storefront', $request->boolean('isVisible'));
            }

            // Storefront: the shopper's customer group category access.
            \App\Services\Catalog\CategoryAccess::applyToProducts($query);

            // backorderLimitMin/Max, qtyBackorderedMin/Max, availableToSellMin/Max.
            \App\Services\ProductInventoryFields::filter($query, $request);

            $sortMap = [
                'id'            => 'id',
                'name'          => 'name',
                'sku'           => 'sku',
                'stock'         => 'current_stock',
                'currentstock'  => 'current_stock',
                'current_stock' => 'current_stock',
                'price'         => 'price',
                'visibility'    => 'visible_on_storefront',
                'visible'       => 'visible_on_storefront',
            ];

            $sortByInput = strtolower((string) $request->input('sortBy', 'id'));
            $sortOrder   = strtolower((string) $request->input('sortOrder', $request->input('sortDirection', 'desc')));
            $sortOrder   = $sortOrder === 'asc' ? 'asc' : 'desc';
            $sortColumn  = $sortMap[$sortByInput] ?? 'id';

            if (\App\Services\ProductInventoryFields::sort($query, $sortByInput, $sortOrder)) {
                $query->orderBy('id', 'desc');
            } elseif ($sortColumn === 'name' || $sortColumn === 'sku') {
                $query->orderByRaw("LOWER({$sortColumn}) {$sortOrder}")
                    ->orderBy('id', 'desc');
            } else {
                $query->orderBy($sortColumn, $sortOrder)
                    ->orderBy('id', 'desc');
            }

            $page     = (int) $request->input('page', 1);
            $pageSize = (int) $request->input('pageSize', 20);
            $products = $query->paginate($pageSize, ['*'], 'page', $page);

            return response()->json([
                'status'     => true,
                'message'    => 'Product list fetched.',
                'data'       => ProductListResource::collection($products),
                'pagination' => [
                    'total'    => $products->total(),
                    'page'     => $products->currentPage(),
                    'pageSize' => $products->perPage(),
                    'lastPage' => $products->lastPage(),
                ],
            ]);
        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    public function purchasableProducts(Request $request)
    {
        try {
            $storeId = current_store_id();

            if (!$storeId) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Store not selected or token invalid.',
                ], 400);
            }

            $query = Product::catalog()->with([
                'brand:id,name',
                'categories:id,name',
                'images:id,product_id,path,is_primary',
                'seo',
            ])
                ->select([
                    'id',
                    'name',
                    'slug',
                    'sku',
                    'price',
                    'msrp',
                    'brand_id',
                    'current_stock',
                    'product_type',
                    ...\App\Services\StockPolicy::productColumns(),
                    ...\App\Support\CatalogFeatures::productColumns(),
                    'is_featured',
                    'sale_price',
                    'discount_type',
                    'bulk_pricing_tiers',
                    'call_Pricing_Label',
                    'call_Pricing_Phone',
                    'cost_price',
                    'free_shipping',
                    'track_inventory',
                    'low_stock',
                    'allow_purchase',
                    'visible_on_storefront',
                    'min_purchase_quantity',
                    'max_purchase_quantity',
                    'is_redirect',
                    'is_duplicate',
                    'parent_id',
                    'store_id',
                ])
                ->where('store_id', $storeId)
                ->where('allow_purchase', 1);

            if ($request->filled('search')) {
                $q = $request->search;
                $query->where(function ($sub) use ($q) {
                    $sub->where('name', 'like', "%{$q}%")
                        ->orWhere('sku', 'like', "%{$q}%");
                });
            }

            if ($request->filled('sortBy')) {
                $query->orderBy($request->sortBy, $request->get('sortOrder', 'asc'));
            } else {
                $query->orderBy('id', 'desc');
            }

            $page     = (int) $request->input('page', 1);
            $pageSize = (int) $request->input('pageSize', 20);

            $products = $query->paginate($pageSize, ['*'], 'page', $page);

            return response()->json([
                'status'     => true,
                'message'    => 'Product list fetched.',
                'data'       => ProductListResource::collection($products),
                'pagination' => [
                    'total'    => $products->total(),
                    'page'     => $products->currentPage(),
                    'pageSize' => $products->perPage(),
                    'lastPage' => $products->lastPage(),
                ],
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => false,
                'error'  => $e->getMessage(),
            ], 500);
        }
    }
    public function filterProducts(Request $request)
    {
        try {
            $storeId = current_store_id();

            if (!$storeId) {
                return response()->json(['status' => false, 'message' => 'Store not selected or token invalid.'], 400);
            }

            $hasCategory = $request->has('isCategory') && !empty($request->isCategory);
            $hasSku      = $request->has('isSku') && !empty($request->isSku);
            $hasName     = $request->has('isName') && !empty($request->isName);
            $hasTitle    = $request->has('isTitle') && !empty($request->isTitle);

            if (!$hasCategory && !$hasSku && !$hasName && !$hasTitle) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Please provide at least one filter: isCategory, isSku, isName or isTitle.'
                ], 422);
            }

            $categoryIds = [];

            $baseQuery = Product::catalog()->with([
                'brand:id,name',
                'categories:id,name',
                'images:id,product_id,path,is_primary',
                // ProductListResource reads pageTitle / productUrl /
                // metaDescription for every product: loaded with the list
                // instead of one query per product.
                'seo:id,product_id,page_title,product_url,meta_description',
            ])
                ->select([
                    'id',
                    'name',
                    'slug',
                    'sku',
                    'price',
                    'quantity',
                    'msrp',
                    'brand_id',
                    'category_id',
                    'current_stock',
                    'product_type',
                    ...\App\Services\StockPolicy::productColumns(),
                    ...\App\Support\CatalogFeatures::productColumns(),
                    'is_featured',
                    'dimensions',
                    'sale_price',
                    'discount_type',
                    'bulk_pricing_tiers',
                    'call_Pricing_Label',
                    'call_Pricing_Phone',
                    'cost_price',
                    'free_shipping',
                    'track_inventory',
                    'low_stock',
                    'allow_purchase',
                    'call_pricing',
                    'visible_on_storefront',
                    'min_purchase_quantity',
                    'max_purchase_quantity',
                    'is_redirect',
                    'is_duplicate',
                    'parent_id',
                    'store_id',
                ])
                ->where('store_id', $storeId)
                ->where('allow_purchase', 1)
                ->where('current_stock', '>', 0);

            if ($hasCategory) {
                $categoryIds = array_filter(array_map('intval', explode(',', $request->isCategory)));

                if (empty($categoryIds)) {
                    return response()->json([
                        'status'  => false,
                        'message' => 'Invalid category IDs provided.'
                    ], 422);
                }
            }

            $buckets = [];

            if ($hasCategory) {
                $buckets['Category'] = (clone $baseQuery)
                    ->whereIn('category_id', $categoryIds)
                    ->orderBy('id', 'desc')
                    ->get();
            }

            if ($hasSku) {
                $buckets['SKU'] = (clone $baseQuery)
                    ->where('sku', $request->isSku)
                    ->orderBy('id', 'desc')
                    ->get();
            }

            if ($hasName) {
                $name = trim($request->isName);
                $buckets['Name'] = (clone $baseQuery)
                    ->where('name', 'like', '%' . $name . '%')
                    ->orderBy('id', 'desc')
                    ->get();
            }

            if ($hasTitle) {
                $title = trim($request->isTitle);
                $buckets['Title'] = (clone $baseQuery)
                    ->where(function ($q) use ($title) {
                        $q->where('name', 'like', '%' . $title . '%')
                            ->orWhereHas('seo', function ($seo) use ($title) {
                                $seo->where('page_title', 'like', '%' . $title . '%');
                            });
                    })
                    ->orderBy('id', 'desc')
                    ->get();
            }

            $merged  = collect();
            $found   = [];
            $missing = [];

            foreach ($buckets as $label => $items) {
                if ($items->isNotEmpty()) {
                    $found[] = $label;
                    $merged  = $merged->merge($items);
                } else {
                    $missing[] = $label;
                }
            }

            $merged = $merged->unique('id')->values();

            if ($merged->isEmpty()) {
                $labels = implode(' and ', $missing);
                return response()->json([
                    'status'  => false,
                    'message' => 'No product found against this ' . $labels . '.',
                    'data'    => []
                ], 404);
            }

            $message = 'Filtered products fetched successfully.';

            if (!empty($missing) && !empty($found)) {
                $message = 'Products fetched from ' . implode(', ', $found)
                    . '. No product found against this ' . implode(', ', $missing) . '.';
            }

            return response()->json([
                'status'  => true,
                'message' => $message,
                'data'    => ProductListResource::collection($merged),
            ]);
        } catch (\Exception $e) {
            return response()->json(['status' => false, 'error' => $e->getMessage()], 500);
        }
    }

    public function show($id)
    {
        try {
            $product = Product::with(['brand', 'categories', 'images', 'content', 'seo', 'identifiers'])
                ->where('store_id', current_store_id())
                ->findOrFail($id);

            return response()->json([
                'status' => true,
                'message' => 'Product fetched successfully.',
                'data' => (new ProductResource($product))->withOptions()
            ]);
        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Product not found.'
            ], 200);
        } catch (Exception $e) {
            return response()->json([
                'status' => false,
                'message' => 'Something went wrong.',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    public function showProduct($sku, Request $request)
    {
        $storeId = current_store_id();
        if (!$storeId) {
            return response()->json([
                'status' => false,
                'message' => 'Store not selected.'
            ], 400);
        }

        $cacheKey = \App\Services\ProductCache::key($storeId, "product_detail_store_{$storeId}_sku_" . md5($sku));

        try {

            // -------------------------
            // STEP 1: Product + LIGHT relations
            // -------------------------
            $product = Cache::remember($cacheKey, 600, function () use ($sku, $storeId) {
                return Product::where('sku', $sku)
                    ->where('store_id', $storeId)
                    ->where('visible_on_storefront', 1)
                    ->with([
                        'brand:id,name,logo',
                        'images:id,product_id,path,is_primary',
                        'content',
                        'identifiers',
                        'seo'
                    ])
                    ->first();
            });

            // A product outside the shopper's customer group category access
            // is not found, as on BigCommerce.
            if (!$product || !\App\Services\Catalog\CategoryAccess::allowsProduct((int) $product->id)) {
                return response()->json([
                    'status' => false,
                    'error' => 'Product not found',
                    'sku' => $sku
                ], 404);
            }

            // -------------------------
            // STEP 1.5: Visible check
            // -------------------------
            if (!$product->visible_on_storefront) {
                return response()->json([
                    'status' => false,
                    'message' => 'Product is disabled.'
                ], 403);
            }

            // -------------------------
            // STEP 2: Heavy relations (categories + reviews)
            // -------------------------
            // $categories = Cache::remember("product_categories_{$product->id}", 3600, function () use ($product) {
            //     // **LIMIT recursion** to 2 levels only (fast)
            //     return $product->categories()->with('parent.parent')->get();
            // });

            $reviews = Cache::remember(\App\Services\ProductCache::key($product->store_id, "product_reviews_store_{$product->store_id}_{$product->id}"), 300, function () use ($product) {
                // **LIMIT reviews** to 10 (fast)
                return $product->reviews()
                    ->with('user:id,name')
                    ->latest()
                    ->limit(10)
                    ->get();
            });

            // $product->setRelation('categories', $categories);
            $product->setRelation('reviews', $reviews);

            return response()->json([
                'status' => true,
                'message' => 'Product Retrieved',
                'data' => (new ProductResource($product))->withOptions()
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => false,
                'error' => 'Something went wrong',
                'debug' => $e->getMessage()
            ], 500);
        }
    }

    public function showProductsByIds(Request $request, $id = null)
    {
        $storeId = current_store_id();
        if (!$storeId) {
            return response()->json([
                'status'  => false,
                'message' => 'Store not selected.'
            ], 400);
        }

        $ids = $request->get('ids', []);

        if (is_string($ids)) {
            $ids = explode(',', $ids);
        }

        $ids = array_values(array_filter(array_map('intval', (array) $ids)));

        // naya viewed product first pe
        if ($id) {
            $id  = (int) $id;
            $ids = array_values(array_filter($ids, fn($x) => $x !== $id));
            array_unshift($ids, $id);
        }

        // duplicate hatao, sirf last 5 (newest first)
        $ids = array_values(array_unique($ids));
        $ids = array_slice($ids, 0, 5);

        if (empty($ids)) {
            return response()->json([
                'status'  => false,
                'message' => 'Product id required.'
            ], 422);
        }

        $products = Product::whereIn('id', $ids)
            ->where('store_id', $storeId)
            ->where('visible_on_storefront', 1)
            ->tap(fn ($products) => \App\Services\Catalog\CategoryAccess::applyToProducts($products))
            ->with([
                'brand:id,name,logo',
                'images:id,product_id,path,is_primary',
                'content',
                'identifiers',
                'seo'
            ])
            ->orderByRaw('FIELD(id, ' . implode(',', $ids) . ')')
            ->get();

        if ($products->isEmpty()) {
            return response()->json([
                'status' => false,
                'error'  => 'Product not found'
            ], 404);
        }

        return response()->json([
            'status'  => true,
            'message' => 'Product Retrieved',
            'data'    => ProductResource::collection($products)
        ]);
    }
    public function showProductByUrl($slug, Request $request)
    {
        $storeId = current_store_id();
        if (!$storeId) {
            return response()->json(['status' => false, 'message' => 'Store not selected.'], 400);
        }

        $slug = trim($slug, '/');
        $slugWithSlash = $slug . '/';

        $cacheKey = \App\Services\ProductCache::key($storeId, "product_by_url_store_{$storeId}_slug_" . md5($slug));

        try {
            $product = Cache::remember($cacheKey, 5, function () use ($slug, $slugWithSlash, $storeId) {

                // === Fastest First Try: Direct SKU ===
                $product = Product::where('store_id', $storeId)
                    ->where('visible_on_storefront', 1)
                    ->where('sku', $slug)
                    ->with([
                        'brand:id,name,logo',
                        'images:id,product_id,path,is_primary',
                        'content',
                        'identifiers',
                        'seo'
                    ])
                    ->first();

                // === Agar SKU se na mila to Slug try karo ===
                if (!$product) {
                    $product = Product::where('store_id', $storeId)
                        ->where('visible_on_storefront', 1)
                        ->where(function ($q) use ($slug, $slugWithSlash) {
                            $q->where('slug', $slug)
                                ->orWhere('slug', $slugWithSlash)
                                ->orWhereHas('seo', function ($sq) use ($slug, $slugWithSlash) {
                                    $sq->where('product_url', $slug)
                                        ->orWhere('product_url', '/' . $slug)
                                        ->orWhere('product_url', $slugWithSlash)
                                        ->orWhere('product_url', '/' . $slugWithSlash);
                                });
                        })
                        ->with([
                            'brand:id,name,logo',
                            'images:id,product_id,path,is_primary',
                            'content',
                            'identifiers',
                            'seo'
                        ])
                        ->first();
                }

                return $product;
            });

            if (!$product || !\App\Services\Catalog\CategoryAccess::allowsProduct((int) $product->id)) {
                return response()->json([
                    'status' => false,
                    'error'  => 'Product not found',
                    'slug'   => $slug
                ], 404);
            }

            if (!$product->visible_on_storefront) {
                return response()->json([
                    'status' => false,
                    'message' => 'Product is disabled.'
                ], 403);
            }

            $reviews = Cache::remember(\App\Services\ProductCache::key($product->store_id, "product_reviews_store_{$product->store_id}_{$product->id}"), 5, function () use ($product) {
                return $product->reviews()
                    ->with('user:id,name')
                    ->latest()
                    ->limit(10)
                    ->get();
            });

            $product->setRelation('reviews', $reviews);

            return response()->json([
                'status'  => true,
                'message' => 'Product Retrieved',
                'data'    => (new ProductResource($product))->withOptions()
            ]);
        } catch (\Exception $e) {
            Log::error('Product show by URL error: ' . $e->getMessage());

            return response()->json([
                'status' => false,
                'error'  => 'Something went wrong'
            ], 500);
        }
    }

    public function addProduct(Request $request)
    {
        $uploadedMediaKeys = [];
        try {
            $storeId = current_store_id();
            if (!$storeId) {
                return response()->json(['error' => 'Store not selected or token invalid.'], 400);
            }
            $legacyStoreId = current_legacy_store_id();
            if (!$legacyStoreId) return response()->json(['error' => 'Store storage identity is unavailable.'], 422);

            $validated = $request->validate([
                'name' => 'required|string|max:255',
                'sku' => ['required', 'string', 'max:255', $this->uniqueSku((int) $storeId)],
                'brandId' => 'nullable|string',
                'categoryIds' => 'nullable|array',
                'categoryIds.*' => 'nullable|integer',
                'condition' => 'nullable|string',
                'faq' => 'nullable|string',
                'price' => 'required|numeric',
                'quantity' => 'nullable|integer',
                'msrp' => 'nullable|numeric',
                'costPrice' => 'nullable|numeric',
                'salePrice' => 'nullable|numeric',

                'dimensions' => 'nullable|array',
                'dimensions.weight' => 'required|numeric',
                'dimensions.width' => 'nullable|numeric',
                'dimensions.height' => 'nullable|numeric',
                'dimensions.depth' => 'nullable|numeric',

                'trackInventory' => 'nullable|boolean',
                'currentStock' => 'nullable|integer',
                'lowStock' => 'nullable|integer',

                'isFeatured' => 'nullable|boolean',
                'showCondition' => 'nullable|boolean',
                'freeShipping' => 'nullable|boolean',
                'sortOrder' => 'nullable|integer',
                'searchKeywords' => 'nullable|string',
                'isVisible' => 'nullable|boolean',
                'customFields' => 'nullable|array',

                // ✅ IMAGE FILES
                'image' => 'nullable|array',
                'image.*.file' => 'nullable|file|mimes:jpg,jpeg,png,webp|max:5120',
                'image.*.url' => 'nullable|url',
                'image.*.description' => 'nullable|string|max:255',
                'image.*.isPrimary' => 'nullable|boolean',

                'description' => 'nullable|string',
                'warranty' => 'nullable|string',
                'availabilityText' => 'nullable|string',
                'templateLayout' => 'nullable|string',

                'mpn' => 'nullable|string',
                'upc' => 'nullable|string',
                'gtin' => 'nullable|string',
                'bpn' => 'nullable|string',

                'pageTitle' => 'nullable|string',
                'productUrl' => ['required', 'string', $this->uniqueProductUrl((int) $storeId)],
                'metaDescription' => 'nullable|string',

                'purchasabilityStatus' => 'nullable|string',
                'minPurchaseQuantity' => 'nullable|integer',
                'maxPurchaseQuantity' => 'nullable|integer',

                'relatedProducts' => 'nullable|boolean',
                'fixedShippingCost' => 'nullable|numeric',

                'productType' => 'nullable|string',
                'optionSet' => 'nullable|string',
                'optionSetAlign' => 'nullable|string',

                'allowPurchase' => 'nullable|boolean',
                'stopProcessingRules' => 'nullable|boolean',

                'taxClass' => 'nullable|string',
                'taxProviderCode' => 'nullable|string',

                'taxCode' => 'nullable|string|max:255',
                'discountType' => 'nullable|string|max:255',
                'bulkPricingTiers' => 'nullable|array',

                'objectType' => 'nullable|string',
                'useProductName' => 'nullable|boolean',
                'graphDescription' => 'nullable|boolean',
                'useThumbnail' => 'nullable|boolean',
                'dontUse' => 'nullable|boolean',
                'manageCustoms' => 'nullable|boolean',

                'callForPricing'       => 'nullable|boolean',
                'callForPricingLabel' => 'nullable|string|max:255',
                'callForPricingPhone' => 'nullable|string|max:255',

                'commodityDescription' => 'nullable|string',
                'countryOfOrigin' => 'nullable|string',

                'hsCodes' => 'nullable|array',
                'hsCodes.*.country' => 'nullable|string',
                'hsCodes.*.code' => 'nullable|string',
                'isRedirect' => 'nullable|boolean',
                'parentId' => 'nullable|integer',
            ] + $this->catalogFeatureRules((int) $storeId, isset($product) ? $product : null));

            // ---------------- PRODUCT ----------------
            $product = Product::create([
                'store_id' => $storeId,
                'name' => $validated['name'],
                'slug' => Str::slug($validated['name']) . '-' . uniqid(),
                'sku' => $validated['sku'] ?? null,
                'price' => $validated['price'],
                'quantity' => $validated['quantity'] ?? null,
                'msrp' => $validated['msrp'] ?? null,
                'cost_price' => $validated['costPrice'] ?? null,
                'sale_price' => $validated['salePrice'] ?? null,
                'brand_id' => $validated['brandId'] ?? null,
                'condition' => $validated['condition'] ?? null,
                'faq' => $validated['faq'] ?? null,
                'dimensions' => $validated['dimensions'] ?? null,
                'track_inventory' => $validated['trackInventory'] ?? false,
                'current_stock' => $validated['currentStock'] ?? 0,
                'low_stock' => $validated['lowStock'] ?? 0,
                'is_featured' => $validated['isFeatured'] ?? false,
                'show_condition' => $validated['showCondition'] ?? false,
                'free_shipping' => $validated['freeShipping'] ?? false,
                'sort_order' => $validated['sortOrder'] ?? 0,
                'search_keywords' => $validated['searchKeywords'] ?? null,
                'visible_on_storefront' => $validated['isVisible'] ?? true,
                'custom_fields' => $validated['customFields'] ?? [],
                'purchasability_status' => $validated['purchasabilityStatus'] ?? null,
                'min_purchase_quantity' => $validated['minPurchaseQuantity'] ?? null,
                'max_purchase_quantity' => $validated['maxPurchaseQuantity'] ?? null,
                'related_products_enabled' => $validated['relatedProducts'] ?? false,
                'fixed_shipping_cost' => $validated['fixedShippingCost'] ?? 0,
                'product_type' => $validated['productType'] ?? null,
                'option_set' => $validated['optionSet'] ?? null,
                'option_set_align' => $validated['optionSetAlign'] ?? null,
                'allow_purchase' => $this->allowPurchase($validated, null),
                'stop_processing_rules' => $validated['stopProcessingRules'] ?? false,
                'tax_class' => $validated['taxClass'] ?? null,
                'tax_provider_code' => $validated['taxProviderCode'] ?? null,
                'tax_code' => $validated['taxCode'] ?? null,
                'discount_type' => $validated['discountType'] ?? null,
                'bulk_pricing_tiers' => $validated['bulkPricingTiers'] ?? [],
                'object_type' => $validated['objectType'] ?? null,
                'use_product_name' => $validated['useProductName'] ?? false,
                'graph_description' => $validated['graphDescription'] ?? false,
                'use_thumbnail' => $validated['useThumbnail'] ?? false,
                'dont_use' => $validated['dontUse'] ?? false,
                'manage_customs' => $validated['manageCustoms'] ?? false,
                'call_pricing' => $validated['callForPricing'] ?? false,
                'call_Pricing_Label' => $validated['callForPricingLabel'] ?? null,
                'call_Pricing_Phone' => $validated['callForPricingPhone'] ?? null,
                'commodity_description' => $validated['commodityDescription'] ?? null,
                'country_of_origin' => $validated['countryOfOrigin'] ?? null,
                'hs_codes' => $validated['hsCodes'] ?? [],
                'is_duplicate' => false,
                'is_redirect' => $validated['isRedirect'] ?? false,
                'parent_id' => $validated['parentId'] ?? null,
            ] + $this->catalogFeatureColumns($validated));
            if (!empty($validated['parentId'])) {
                Product::where('store_id', $storeId)
                    ->where('id', $validated['parentId'])
                    ->update(['is_duplicate' => true]);
            }

            $categoryIds = collect($validated['categoryIds'] ?? [])
                ->filter()
                ->map(fn($id) => (int) $id)
                ->unique()
                ->values();

            $validCategoryIds = $categoryIds->isEmpty()
                ? []
                : \App\Models\Category::whereIn('id', $categoryIds)->pluck('id')->all();

            $product->categories()->sync($validCategoryIds);

            $hasPrimary = false;

            // ---------------- IMAGES ----------------
            if (!empty($validated['image'])) {

                foreach ($validated['image'] as $img) {

                    $path = null;

                    // ✅ FILE IMAGE
                    if (!empty($img['file']) && $img['file'] instanceof \Illuminate\Http\UploadedFile) {

                        $file = $img['file'];

                        $name = Str::slug(
                            pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME)
                        );

                        // Extension from the validated content, not the client filename.
                        $extension = \App\Services\SafeImageFetcher::extensionFor($file->extension(), (string) $file->getMimeType());
                        $fileName = $name . '.' . $extension;

                        $legacyStoreId = current_legacy_store_id();
                        if (!$legacyStoreId) {
                            return response()->json(['status' => false, 'message' => 'Store storage identity is unavailable.'], 422);
                        }
                        $path = app(\App\Services\StoreScopedMedia::class)->putFile(
                            $file,
                            'product_images',
                            $legacyStoreId,
                            (int) $product->id
                        );
                        $uploadedMediaKeys[] = $path;
                    }

                    // ✅ URL IMAGE
                    elseif (!empty($img['url'])) {

                        // ECOMAPI-13: SSRF-safe fetch (public hosts only).
                        $fetched = app(\App\Services\SafeImageFetcher::class)->fetch((string) $img['url'], 10);
                        if ($fetched === null) continue;

                        $originalName = pathinfo(
                            (string) parse_url($img['url'], PHP_URL_PATH),
                            PATHINFO_FILENAME
                        );

                        $extension = \App\Services\SafeImageFetcher::extensionFor(
                            pathinfo((string) parse_url($img['url'], PHP_URL_PATH), PATHINFO_EXTENSION),
                            $fetched['contentType']
                        );

                        $fileName = (Str::slug($originalName) ?: 'image') . '.' . $extension;

                        // Store-scoped key: product IDs repeat across stores.
                        $legacyStoreId = current_legacy_store_id();
                        if (!$legacyStoreId) {
                            return response()->json(['status' => false, 'message' => 'Store storage identity is unavailable.'], 422);
                        }
                        $path = app(\App\Services\StoreScopedMedia::class)->put(
                            $fetched['body'], 'product_images', $legacyStoreId, (int) $product->id,
                            $fileName, ['ContentType' => $fetched['contentType']]
                        );
                        $uploadedMediaKeys[] = $path;
                    }

                    if (!$path) continue;

                    ProductImage::create([
                        'store_id'   => $storeId,
                        'product_id' => $product->id,
                        'path'       => $path,
                        'is_primary' => !empty($img['isPrimary']) ? 1 : 0,
                        'alt_text'   => $img['description'] ?? $validated['name'] ?? null,
                    ]);
                }
            }

            $this->ensureThumbnail($product);

            // A duplicate starts with the options of the product it was made from.
            if (!empty($validated['parentId']) && \App\Support\CatalogFeatures::ready()) {
                $source = Product::catalogRows()->where('store_id', $storeId)->find($validated['parentId']);
                if ($source) {
                    app(\App\Services\Catalog\VariantCatalog::class)->copy($source, $product);
                }
            }

            // ---------------- CONTENT ----------------
            ProductContent::create([
                'store_id' => $storeId,
                'product_id' => $product->id,
                'description' => $validated['description'] ?? null,
                'warranty' => $validated['warranty'] ?? null,
                'availability_text' => $validated['availabilityText'] ?? null,
                'template_layout' => $validated['templateLayout'] ?? null,
            ]);

            // ---------------- IDENTIFIERS ----------------
            ProductIdentifier::create([
                'store_id' => $storeId,
                'product_id' => $product->id,
                'mpn' => $validated['mpn'] ?? null,
                'upc' => $validated['upc'] ?? null,
                'gtin' => $validated['gtin'] ?? null,
                'bpn' => $validated['bpn'] ?? null,
            ]);

            // ---------------- SEO ----------------
            ProductSeo::create([
                'store_id' => $storeId,
                'product_id' => $product->id,
                'page_title' => $validated['pageTitle'] ?? null,
                'product_url' => $validated['productUrl'] ?? null,
                'meta_description' => $validated['metaDescription'] ?? null,
            ]);

            // ===================== STAFF LOG: PRODUCT CREATED =====================
            \App\Services\StoreLogService::staffAction(
                "Product {$product->sku} | {$product->name} created ({$product->id}, {$product->sku} | {$product->name})",
                'product_create',
                'Product',
                $product->id,
                null,
                [
                    'name'          => $product->name,
                    'sku'           => $product->sku,
                    'price'         => $product->price,
                    'current_stock' => $product->current_stock,
                ],
                (int) $storeId
            );

            return response()->json([
                'status' => true,
                'message' => 'Product created successfully',
                'data' => new ProductResource(
                    $product->load([
                        'brand',
                        'categories',
                        'images',
                        'content',
                        'identifiers',
                        'seo'
                    ])
                )
            ], 201);
        } catch (ValidationException $e) {
            $this->queueUnpersistedMediaCleanup($uploadedMediaKeys);
            return response()->json(['errors' => $e->errors()], 422);
        } catch (\Exception $e) {
            $this->queueUnpersistedMediaCleanup($uploadedMediaKeys);
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }


    public function updateSingleProduct(Request $request, $id)
    {
        try {
            $storeId = current_store_id();
            if (!$storeId) {
                return response()->json(['error' => 'Store not selected or token invalid.'], 400);
            }

            $product = Product::catalogRows()->where('store_id', $storeId)->findOrFail($id);

            // ===================== ORIGINAL DATA (for Staff Log) =====================
            $original = $product->getAttributes();
            $originalName = $product->name;
            $originalSku  = $product->sku;

            $validated = $request->validate([
                'name' => 'nullable|string|max:255',
                'sku' => ['nullable', 'string', 'max:255', $this->uniqueSku((int) $storeId, $product)],
                'brandId' => 'nullable|string',
                // 'brandId' => 'nullable|exists:brands,id',
                'categoryIds' => 'nullable|array',
                'categoryIds.*' => 'exists:categories,id',
                'condition' => 'nullable|string',
                'faq' => 'nullable|string',
                'price' => 'nullable',
                'quantity' => 'nullable',
                'msrp' => 'nullable|numeric',
                'costPrice' => 'nullable',
                'salePrice' => 'nullable',
                'dimensions' => 'nullable|array',
                'dimensions.weight' => 'nullable|numeric',
                'dimensions.width' => 'nullable|numeric',
                'dimensions.height' => 'nullable|numeric',
                'dimensions.depth' => 'nullable|numeric',
                'trackInventory' => 'nullable|boolean',
                'currentStock' => 'nullable|integer',
                'lowStock' => 'nullable|integer',
                'isFeatured' => 'nullable|boolean',
                'showCondition' => 'nullable|boolean',
                'freeShipping' => 'nullable|boolean',
                'sortOrder' => 'nullable|integer',
                'searchKeywords' => 'nullable|string',
                'isVisible' => 'nullable|boolean',
                'customFields' => 'nullable|array',
                'image' => 'nullable|array',
                'image.*' => 'nullable',
                'image.*.file' => ['nullable', $this->productImageFile()],
                'description' => 'nullable|string',
                'warranty' => 'nullable|string',
                'availabilityText' => 'nullable|string',
                'templateLayout' => 'nullable|string',
                'mpn' => 'nullable|string',
                'upc' => 'nullable|string',
                'gtin' => 'nullable|string',
                'bpn' => 'nullable|string',
                'pageTitle' => 'nullable|string',
                'productUrl' => ['nullable', 'string', $this->uniqueProductUrl((int) $storeId, $product)],
                'metaDescription' => 'nullable|string',
                'purchasabilityStatus' => 'nullable|string',
                'minPurchaseQuantity' => 'nullable|integer',
                'maxPurchaseQuantity' => 'nullable|integer',
                'relatedProducts' => 'nullable|boolean',
                'fixedShippingCost' => 'nullable|numeric',
                'productType' => 'nullable|string',
                'optionSet' => 'nullable|string',
                'optionSetAlign' => 'nullable|string',
                'allowPurchase' => 'nullable|boolean',
                'stopProcessingRules' => 'nullable|boolean',
                'taxClass' => 'nullable|string',
                'taxProviderCode' => 'nullable|string',
                'taxCode' => 'nullable|string|max:255',
                'discountType' => 'nullable|string|max:255',
                'bulkPricingTiers' => 'nullable|array',

                'objectType' => 'nullable|string',
                'useProductName' => 'nullable|boolean',
                'graphDescription' => 'nullable|boolean',
                'useThumbnail' => 'nullable|boolean',
                'dontUse' => 'nullable|boolean',
                'manageCustoms' => 'nullable|boolean',

                'callForPricing' => 'nullable|boolean',
                'callForPricingLabel' => 'nullable|string|max:255',
                'callForPricingPhone' => 'nullable|string|max:255',

                'commodityDescription' => 'nullable|string',
                'countryOfOrigin' => 'nullable|string',

                'hsCodes' => 'nullable|array',
                'hsCodes.*.country' => 'nullable|string',
                'hsCodes.*.code' => 'nullable|string',
                'isRedirect' => 'nullable|boolean',
                'parentId' => 'nullable|integer',
            ] + $this->catalogFeatureRules((int) $storeId, isset($product) ? $product : null));

            $product->update([
                'name' => $validated['name'] ?? $product->name,
                'slug' => Str::slug($validated['name'] ?? $product->name) . '-' . uniqid(),
                'sku' => $validated['sku'] ?? $product->sku,
                'price' => $validated['price'] ?? $product->price ?? 0,
                'quantity' => $validated['quantity'] ?? $product->quantity ?? null,
                'msrp' => $validated['msrp'] ?? null,
                'cost_price' => $validated['costPrice'] ?? null,
                'sale_price' => $validated['salePrice'] ?? null,
                // Not sent: the brand is kept. Sent empty: it is removed.
                'brand_id' => array_key_exists('brandId', $validated) ? $validated['brandId'] : $product->brand_id,
                'category_id' => $validated['categoryIds'][0] ?? null,
                'condition' => $validated['condition'] ?? null,
                'faq' => $validated['faq'] ?? null,
                'dimensions' => $validated['dimensions'] ?? [],
                'track_inventory' => $validated['trackInventory'] ?? false,
                'current_stock' => $validated['currentStock'] ?? 0,
                'low_stock' => $validated['lowStock'] ?? 0,
                'is_featured' => $validated['isFeatured'] ?? false,
                'show_condition' => $validated['showCondition'] ?? false,
                'free_shipping' => $validated['freeShipping'] ?? false,
                'sort_order' => $validated['sortOrder'] ?? 0,
                'search_keywords' => $validated['searchKeywords'] ?? null,
                'visible_on_storefront' => $validated['isVisible'] ?? true,
                'custom_fields' => $validated['customFields'] ?? [],
                'purchasability_status' => $validated['purchasabilityStatus'] ?? null,
                'min_purchase_quantity' => $validated['minPurchaseQuantity'] ?? null,
                'max_purchase_quantity' => $validated['maxPurchaseQuantity'] ?? null,
                'related_products_enabled' => $validated['relatedProducts'] ?? false,
                'fixed_shipping_cost' => $validated['fixedShippingCost'] ?? 0,
                'product_type' => $validated['productType'] ?? '',
                'option_set' => $validated['optionSet'] ?? '',
                'option_set_align' => $validated['optionSetAlign'] ?? '',
                'allow_purchase' => $this->allowPurchase($validated, $product),
                'stop_processing_rules' => $validated['stopProcessingRules'] ?? false,
                'tax_class' => $validated['taxClass'] ?? '',
                'tax_provider_code' => $validated['taxProviderCode'] ?? '',
                'tax_code' => $validated['taxCode'] ?? null,
                'discount_type' => $validated['discountType'] ?? null,
                'bulk_pricing_tiers' => $validated['bulkPricingTiers'] ?? [],

                'object_type' => $validated['objectType'] ?? null,
                'use_product_name' => $validated['useProductName'] ?? false,
                'graph_description' => $validated['graphDescription'] ?? false,
                'use_thumbnail' => $validated['useThumbnail'] ?? false,
                'dont_use' => $validated['dontUse'] ?? false,
                'manage_customs' => $validated['manageCustoms'] ?? false,

                'call_pricing' => $validated['callForPricing'] ?? false,
                'call_Pricing_Label' => $validated['callForPricingLabel'] ?? null,
                'call_Pricing_Phone' => $validated['callForPricingPhone'] ?? null,

                'commodity_description' => $validated['commodityDescription'] ?? null,
                'country_of_origin' => $validated['countryOfOrigin'] ?? null,

                'hs_codes' => $validated['hsCodes'] ?? [],
                'is_redirect' => $validated['isRedirect'] ?? false,
                'parent_id' => array_key_exists('parentId', $validated)
                    ? ($validated['parentId'] ? (int) $validated['parentId'] : null)
                    : $product->parent_id,
            ] + $this->catalogFeatureColumns($validated));

            if (array_key_exists('parentId', $validated)) {
                $oldParentId = $original['parent_id'] ?? null;
                $newParentId = $validated['parentId'] ? (int) $validated['parentId'] : null;

                if ($newParentId) {
                    Product::where('store_id', $storeId)
                        ->where('id', $newParentId)
                        ->update(['is_duplicate' => true]);
                }

                if ($oldParentId && (int) $oldParentId !== (int) $newParentId) {
                    $stillHasChildren = Product::where('store_id', $storeId)
                        ->where('parent_id', $oldParentId)
                        ->exists();

                    if (!$stillHasChildren) {
                        Product::where('store_id', $storeId)
                            ->where('id', $oldParentId)
                            ->update(['is_duplicate' => false]);
                    }
                }
            }
            // Sync many-to-many categories
            $product->categories()->sync($validated['categoryIds'] ?? []);

            // // Remove old images only if new ones are provided
            // if (!empty($validated['image'])) {
            //     foreach ($product->images as $oldImage) {
            //         $imagePath = public_path($oldImage->path);
            //         if (file_exists($imagePath)) {
            //             @unlink($imagePath);
            //         }
            //         $oldImage->delete();
            //     }
            // }

            // // Process new images
            // $images = [];

            // if (!empty($validated['image'])) {
            //     foreach ($validated['image'] as $img) {
            //         // Handle string input as URL
            //         if (is_string($img)) {
            //             $img = ['url' => $img];
            //         }

            //         if (is_array($img)) {
            //             $imageEntry = [
            //                 'type' => null,
            //                 'value' => null,
            //                 'is_primary' => $img['isThumbnail'] ?? false,
            //                 'alt_text' => $img['alt_text'] ?? $validated['name'] ?? null,
            //                 'description' => $img['description'] ?? null,
            //             ];

            //             // Handle URL input
            //             if (!empty($img['url']) && is_string($img['url'])) {
            //                 $imageEntry['type'] = 'url';
            //                 $imageEntry['value'] = $img['url'];
            //                 $images[] = $imageEntry;
            //             }

            //             // Handle uploaded file
            //             if (
            //                 isset($img['file']) &&
            //                 $img['file'] instanceof \Illuminate\Http\UploadedFile
            //             ) {
            //                 $imageEntry['type'] = 'file';
            //                 $imageEntry['value'] = $img['file'];
            //                 $images[] = $imageEntry;
            //             }
            //         }
            //     }
            // }

            // foreach ($images as $index => $img) {
            //     $path = null;

            //     if ($img['type'] === 'url') {
            //         $url = $img['value'];

            //         if (!filter_var($url, FILTER_VALIDATE_URL)) {
            //             continue;
            //         }

            //         $parsedUrl = parse_url($url);
            //         $host = $parsedUrl['host'] ?? '';

            //         // Check if it's a self-hosted image already in product_images/
            //         if (Str::contains($url, url('/product_images'))) {
            //             $path = str_replace(url('/'), '', $url);
            //             $path = ltrim($path, '/');
            //         }
            //         // If internal copy from same host
            //         elseif (Str::contains($host, 'ecom.brokercell.com')) {
            //             $relativePath = $parsedUrl['path'] ?? null;
            //             $sourcePath = public_path($relativePath);

            //             if (file_exists($sourcePath)) {
            //                 $extension = pathinfo($sourcePath, PATHINFO_EXTENSION);
            //                 $imageName = time() . '_' . $index . '.' . $extension;
            //                 $destinationPath = public_path('product_images/' . $imageName);
            //                 copy($sourcePath, $destinationPath);
            //                 $path = 'product_images/' . $imageName;
            //             } else {
            //                 continue;
            //             }
            //         }
            //         // External image (e.g., ubuy URL)
            //         else {
            //             try {
            //                 $response = Http::timeout(5)->get($url);
            //                 if ($response->ok()) {
            //                     $imageContent = $response->body();

            //                     $directory = public_path('product_images');
            //                     if (!file_exists($directory)) {
            //                         mkdir($directory, 0755, true);
            //                     }

            //                     $extension = pathinfo(parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION);
            //                     $extension = in_array(strtolower($extension), ['jpg', 'jpeg', 'png', 'gif', 'webp']) ? $extension : 'jpg';

            //                     $imageName = time() . '_' . $index . '.' . $extension;
            //                     $filePath = public_path('product_images/' . $imageName);
            //                     file_put_contents($filePath, $imageContent);
            //                     $path = 'product_images/' . $imageName;
            //                 }
            //             } catch (\Exception $e) {
            //                 continue;
            //             }
            //         }
            //     } elseif ($img['type'] === 'file') {
            //         $file = $img['value'];
            //         $imageName = time() . '_' . $index . '.' . $file->getClientOriginalExtension();
            //         $file->move(public_path('product_images'), $imageName);
            //         $path = "product_images/{$imageName}";
            //     }

            //     if (!$path) continue;

            //     ProductImage::create([
            //         'store_id' => $storeId,
            //         'product_id' => $product->id,
            //         'path' => $path,
            //         'is_primary' => $img['is_primary'] ?? ($index === 0),
            //         'alt_text' => $img['alt_text'] ?? null,
            //         'description' => $img['description'] ?? null,
            //     ]);
            // }

            // If images are sent → delete old + re-add (same behavior as add)
            if (!empty($validated['image'])) {

                // Add new images using SAME logic as add
                $this->processImagesFromAdd(
                    $product,
                    $validated['image'],
                    $storeId,
                    $validated['name'] ?? $product->name
                );
            }
            $this->ensureThumbnail($product);

            // Update content
            $product->content()->updateOrCreate(
                ['store_id' => $storeId, 'product_id' => $product->id],
                [
                    'description' => $validated['description'] ?? null,
                    'warranty' => $validated['warranty'] ?? null,
                    'availability_text' => $validated['availabilityText'] ?? null,
                    'template_layout' => $validated['templateLayout'] ?? null,
                ]
            );

            // Update identifiers: one that is not sent keeps its value.
            $product->identifiers()->updateOrCreate(
                ['store_id' => $storeId, 'product_id' => $product->id],
                \Illuminate\Support\Arr::only($validated, ['mpn', 'upc', 'gtin', 'bpn'])
            );

            // Update SEO
            $oldProductUrl = $product->seo()->value('product_url');
            $product->seo()->updateOrCreate(
                ['store_id' => $storeId, 'product_id' => $product->id],
                [
                    'page_title' => $validated['pageTitle'] ?? null,
                    'product_url' => $validated['productUrl'] ?? null,
                    'meta_description' => $validated['metaDescription'] ?? null,
                ]
            );
            if (!empty($validated['isRedirect'])) {
                \App\Models\Redirect::fromOldProductUrl($storeId, (int) $product->id, $oldProductUrl, $validated['productUrl'] ?? null, $this->storefrontUrl());
            }

            // ===================== STAFF LOG: PRODUCT UPDATE =====================
            $product->refresh(); // latest data lo

            $changes = [];
            $trackedFields = [
                'name'                    => 'Name',
                'sku'                     => 'SKU',
                'price'                   => 'Price',
                'sale_price'              => 'Sale Price',
                'cost_price'              => 'Cost Price',
                'quantity'                => 'Quantity',
                'current_stock'           => 'Current Stock',
                'low_stock'               => 'Low Stock',
                'is_featured'             => 'Featured',
                'visible_on_storefront'   => 'Visible',
                'condition'               => 'Condition',
                'msrp'                    => 'MSRP',
                'brand_id'                => 'Brand',
                'track_inventory'         => 'Track Inventory',
                'show_condition'          => 'Show Condition',
                'free_shipping'           => 'Free Shipping',
                'sort_order'              => 'Sort Order',
                'search_keywords'         => 'Search Keywords',
                'purchasability_status'   => 'Purchasability',
                'min_purchase_quantity'   => 'Min Purchase Qty',
                'max_purchase_quantity'   => 'Max Purchase Qty',
                'fixed_shipping_cost'     => 'Fixed Shipping Cost',
                'product_type'            => 'Product Type',
                'tax_class'               => 'Tax Class',
                'tax_code'                => 'Tax Code',
                'discount_type'           => 'Discount Type',
                'call_pricing'            => 'Call For Pricing',
                'call_Pricing_Label'      => 'Call For Pricing Label',
                'call_Pricing_Phone'      => 'Call For Pricing Phone',
            ];

            foreach ($trackedFields as $column => $label) {
                $old = $original[$column] ?? null;
                $new = $product->$column;

                // Normalize boolean / null comparison
                if ($old != $new) {
                    $oldDisplay = is_bool($old) ? ($old ? 'Yes' : 'No') : ($old ?? 'N/A');
                    $newDisplay = is_bool($new) ? ($new ? 'Yes' : 'No') : ($new ?? 'N/A');
                    $changes[] = "{$label}: {$oldDisplay} → {$newDisplay}";
                }
            }

            $actionText = "Product {$product->sku} | {$product->name} updated ({$product->id}, {$product->sku} | {$product->name})";

            if (!empty($changes)) {
                $actionText .= ' | Changes: ' . implode(', ', $changes);
            }

            \App\Models\StaffLog::record([
                'store_id'    => $storeId,
                'action'      => $actionText,
                'action_type' => 'product_update',
                'model_type'  => 'Product',
                'model_id'    => $product->id,
                'old_values'  => $original,
                'new_values'  => $product->getAttributes(),
                'ip_address'  => $request->ip(),
            ]);

            return response()->json([
                'status' => true,
                'message' => 'Product updated successfully.',
                'data' => new ProductResource($product->load([
                    'brand',
                    'categories',
                    'images',
                    'content',
                    'identifiers',
                    'seo'
                ]))
            ], 200);
        } catch (ValidationException $e) {
            return response()->json(['errors' => $e->errors()], 422);
        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }



    public function updateProduct(Request $request)
    {
        $uploadedMediaKeys = [];
        try {
            $storeId = current_store_id();
            if (!$storeId) {
                return response()->json(['error' => 'Store not selected or token invalid.'], 400);
            }
            $legacyStoreId = current_legacy_store_id();
            if (!$legacyStoreId) return response()->json(['error' => 'Store storage identity is unavailable.'], 422);

            $data = $request->validate([
                'products' => 'required|array|min:1',
                'products.*.id' => 'required',
                'products.*.fields' => 'required|array',
                // Bulk edit saves the values it shows, so a name, SKU or price
                // that was emptied is an error, not "keep the old value".
                'products.*.fields.name' => 'sometimes|required|string|max:255',
                'products.*.fields.sku' => 'sometimes|nullable|string|max:255',
                'products.*.fields.price' => 'sometimes|required|numeric|min:0',
                'products.*.fields.msrp' => 'sometimes|nullable|numeric|min:0',
                'products.*.fields.costPrice' => 'sometimes|nullable|numeric|min:0',
                'products.*.fields.salePrice' => 'sometimes|nullable|numeric|min:0',
                'products.*.fields.fixedShippingCost' => 'sometimes|nullable|numeric|min:0',
                'products.*.fields.currentStock' => 'sometimes|nullable|integer',
                'products.*.fields.lowStock' => 'sometimes|nullable|integer|min:0',
            ] + $this->catalogFeatureRules((int) $storeId, null, 'products.*.fields.'), [], [
                'products.*.fields.name' => 'product name',
                'products.*.fields.price' => 'price',
                'products.*.fields.msrp' => 'MSRP',
                'products.*.fields.costPrice' => 'cost price',
                'products.*.fields.salePrice' => 'sale price',
                'products.*.fields.currentStock' => 'stock',
                'products.*.fields.lowStock' => 'low stock',
            ]);
            // validate() returns only fields that have a rule: take all of them.
            $data['products'] = $request->all()['products'];
            // Everything is checked before the first product is saved.
            $this->validateBulkUrls($data['products'], (int) $storeId);

            $updatedProducts = [];

            foreach ($data['products'] as $item) {
                $fields = $item['fields'];
                $productIds = is_array($item['id']) ? $item['id'] : [$item['id']];

                foreach ($productIds as $productId) {
                    if (!is_numeric($productId)) {
                        continue;
                    }

                    $product = Product::catalogRows()->where('store_id', $storeId)->findOrFail($productId);

                    // ===================== ORIGINAL DATA (for Staff Log) =====================
                    $original = $product->getAttributes();

                    // ✅ Main product fields
                    $product->fill([
                        'name' => $fields['name'] ?? $product->name,
                        'slug' => isset($fields['name']) ? Str::slug($fields['name']) . '-' . uniqid() : $product->slug,
                        'sku' => $fields['sku'] ?? $product->sku,
                        'brand_id' => $fields['brandId'] ?? $product->brand_id,
                        'category_id' => (!empty($fields['categoryIds']) && is_array($fields['categoryIds']))
                            ? (int) $fields['categoryIds'][0]
                            : ($product->category_id),
                        'condition' => $fields['condition'] ?? $product->condition,
                        'faq' => $fields['faq'] ?? $product->faq,
                        'price' => $fields['price'] ?? $product->price,
                        'quantity' => $fields['quantity'] ?? $product->quantity,
                        'msrp' => $fields['msrp'] ?? $product->msrp,
                        'cost_price' => $fields['costPrice'] ?? $product->cost_price,
                        // Emptied in the sheet: the sale ends.
                        'sale_price' => array_key_exists('salePrice', $fields) ? $fields['salePrice'] : $product->sale_price,
                        'dimensions' => $fields['dimensions'] ?? $product->dimensions,
                        'track_inventory' => $fields['trackInventory'] ?? $product->track_inventory,
                        'current_stock' => $fields['currentStock'] ?? $product->current_stock,
                        'low_stock' => $fields['lowStock'] ?? $product->low_stock,
                        'is_featured' => $fields['isFeatured'] ?? $product->is_featured,
                        'show_condition' => $fields['showCondition'] ?? $product->show_condition,
                        'free_shipping' => $fields['freeShipping'] ?? $product->free_shipping,
                        'sort_order' => $fields['sortOrder'] ?? $product->sort_order,
                        'search_keywords' => $fields['searchKeywords'] ?? $product->search_keywords,
                        'visible_on_storefront' => $fields['isVisible'] ?? $product->visible_on_storefront,
                        'custom_fields' => $fields['customFields'] ?? $product->custom_fields,
                        'purchasability_status' => $fields['purchasabilityStatus'] ?? $product->purchasability_status,
                        'min_purchase_quantity' => $fields['minPurchaseQuantity'] ?? $product->min_purchase_quantity,
                        'max_purchase_quantity' => $fields['maxPurchaseQuantity'] ?? $product->max_purchase_quantity,
                        'related_products_enabled' => $fields['relatedProducts'] ?? $product->related_products_enabled,
                        'fixed_shipping_cost' => $fields['fixedShippingCost'] ?? $product->fixed_shipping_cost,
                        'product_type' => $fields['productType'] ?? $product->product_type,
                        'option_set' => $fields['optionSet'] ?? $product->option_set,
                        'option_set_align' => $fields['optionSetAlign'] ?? $product->option_set_align,
                        'allow_purchase' => array_key_exists('allowPurchase', $fields) || array_key_exists('purchasabilityStatus', $fields)
                            ? $this->allowPurchase($fields, $product) : $product->allow_purchase,
                        'stop_processing_rules' => $fields['stopProcessingRules'] ?? $product->stop_processing_rules,
                        'tax_class' => $fields['taxClass'] ?? $product->tax_class,
                        'tax_provider_code' => $fields['taxProviderCode'] ?? $product->tax_provider_code,
                        'tax_code' => $fields['taxCode'] ?? $product->tax_code,
                        'call_Pricing_Label' => $fields['callForPricingLabel'] ?? $product->call_Pricing_Label,
                        'call_Pricing_Phone' => $fields['callForPricingPhone'] ?? $product->call_Pricing_Phone,
                        'discount_type' => $fields['discountType'] ?? $product->discount_type,
                        'bulk_pricing_tiers' => $fields['bulkPricingTiers'] ?? $product->bulk_pricing_tiers,
                        'is_redirect' => $fields['isRedirect'] ?? $product->is_redirect,
                        'parent_id' => array_key_exists('parentId', $fields)
                            ? ($fields['parentId'] ? (int) $fields['parentId'] : null)
                            : $product->parent_id,
                    ] + $this->catalogFeatureColumns($fields))->save();

                    if (array_key_exists('parentId', $fields)) {
                        $oldParentId = $original['parent_id'] ?? null;
                        $newParentId = $fields['parentId'] ? (int) $fields['parentId'] : null;

                        if ($newParentId) {
                            Product::where('store_id', $storeId)
                                ->where('id', $newParentId)
                                ->update(['is_duplicate' => true]);
                        }

                        if ($oldParentId && (int) $oldParentId !== (int) $newParentId) {
                            $stillHasChildren = Product::where('store_id', $storeId)
                                ->where('parent_id', $oldParentId)
                                ->exists();

                            if (!$stillHasChildren) {
                                Product::where('store_id', $storeId)
                                    ->where('id', $oldParentId)
                                    ->update(['is_duplicate' => false]);
                            }
                        }
                    }

                    // ✅ Sync Categories
                    if (!empty($fields['categoryIds']) && is_array($fields['categoryIds'])) {
                        $categoryIds = array_map(fn($id) => (int)$id, $fields['categoryIds']);
                        $product->categories()->sync($categoryIds);
                    }

                    // ✅ Update Content (description, warranty, etc.)
                    if (isset($fields['description']) || isset($fields['warranty']) || isset($fields['availabilityText']) || isset($fields['templateLayout'])) {
                        $content = $product->content ?: new ProductContent([
                            'store_id' => $storeId,
                            'product_id' => $product->id,
                        ]);

                        $content->fill([
                            'description' => $fields['description'] ?? $content->description,
                            'warranty' => $fields['warranty'] ?? $content->warranty,
                            'availability_text' => $fields['availabilityText'] ?? $content->availability_text,
                            'template_layout' => $fields['templateLayout'] ?? $content->template_layout,
                        ])->save();
                    }

                    // ✅ Update Identifiers (MPN, UPC, GTIN, BPN)
                    if (isset($fields['mpn']) || isset($fields['upc']) || isset($fields['gtin']) || isset($fields['bpn'])) {
                        $identifiers = $product->identifiers ?: new ProductIdentifier([
                            'store_id' => $storeId,
                            'product_id' => $product->id,
                        ]);

                        $identifiers->fill([
                            'mpn' => $fields['mpn'] ?? $identifiers->mpn,
                            'upc' => $fields['upc'] ?? $identifiers->upc,
                            'gtin' => $fields['gtin'] ?? $identifiers->gtin,
                            'bpn' => $fields['bpn'] ?? $identifiers->bpn,
                        ])->save();
                    }

                    // ✅ Update SEO (meta, page title, product URL)
                    if (isset($fields['pageTitle']) || isset($fields['productUrl']) || isset($fields['metaDescription'])) {
                        $seo = $product->seo ?: new ProductSeo([
                            'store_id' => $storeId,
                            'product_id' => $product->id,
                        ]);

                        $oldProductUrl = $seo->product_url;
                        $seo->fill([
                            'page_title' => $fields['pageTitle'] ?? $seo->page_title,
                            'product_url' => $fields['productUrl'] ?? $seo->product_url,
                            'meta_description' => $fields['metaDescription'] ?? $seo->meta_description,
                        ])->save();
                        if (!empty($fields['isRedirect'])) {
                            \App\Models\Redirect::fromOldProductUrl($storeId, (int) $product->id, $oldProductUrl, $seo->product_url, $this->storefrontUrl());
                        }
                    }

                    // if (
                    //     array_key_exists('image', $fields) ||
                    //     array_key_exists('image_url', $fields)
                    // ) {

                    //     $existingPaths = $product->images->pluck('path')->toArray();
                    //     $keepPaths = [];
                    //     $hasPrimary = false;

                    //     // ---------------- FILES (WIN OVER URL) ----------------
                    //     if (!empty($fields['image']) && is_array($fields['image'])) {

                    //         foreach ($fields['image'] as $img) {

                    //             $path = null;

                    //             // EXISTING IMAGE (KEEP)
                    //             if (!empty($img['path']) && in_array($img['path'], $existingPaths)) {
                    //                 $path = $img['path'];
                    //             }

                    //             // NEW FILE
                    //             elseif (
                    //                 isset($img['file']) &&
                    //                 $img['file'] instanceof \Illuminate\Http\UploadedFile
                    //             ) {

                    //                 $name = Str::slug(
                    //                     pathinfo($img['file']->getClientOriginalName(), PATHINFO_FILENAME)
                    //                 );
                    //                 $ext = $img['file']->getClientOriginalExtension();
                    //                 $fileName = $name . '.' . $ext;

                    //                 $path = Storage::disk('s3')->putFileAs(
                    //                     "product_images/{$product->id}",
                    //                     $img['file'],
                    //                     $fileName
                    //                 );
                    //             }

                    //             if (!$path) continue;

                    //             $keepPaths[] = $path;

                    //             $product->images()->firstOrCreate(
                    //                 ['path' => $path],
                    //                 [
                    //                     'store_id'   => $storeId,
                    //                     'is_primary' => $hasPrimary ? 0 : 1,
                    //                     'alt_text'   => $img['alt_text'] ?? $product->name,
                    //                     'description' => $img['description'] ?? null,
                    //                 ]
                    //             );

                    //             $hasPrimary = true;
                    //         }
                    //     }

                    //     // ---------------- URLS (ONLY IF NO FILES) ----------------
                    //     elseif (!empty($fields['image_url']) && is_array($fields['image_url'])) {

                    //         foreach ($fields['image_url'] as $url) {

                    //             $path = null;

                    //             // EXISTING IMAGE (KEEP)
                    //             $parsedPath = ltrim(parse_url($url, PHP_URL_PATH), '/');
                    //             if (in_array($parsedPath, $existingPaths)) {
                    //                 $path = $parsedPath;
                    //             }

                    //             // NEW URL → DOWNLOAD → UPLOAD
                    //             else {
                    //                 try {
                    //                     $response = Http::timeout(8)->get($url);
                    //                     if (!$response->ok()) continue;

                    //                     $name = Str::slug(
                    //                         pathinfo(parse_url($url, PHP_URL_PATH), PATHINFO_FILENAME)
                    //                     );
                    //                     $ext = pathinfo(parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION) ?: 'jpg';

                    //                     $fileName = $name . '.' . $ext;
                    //                     $path = "product_images/{$product->id}/{$fileName}";

                    //                     Storage::disk('s3')->put($path, $response->body());
                    //                 } catch (\Exception $e) {
                    //                     continue;
                    //                 }
                    //             }

                    //             if (!$path) continue;

                    //             $keepPaths[] = $path;

                    //             $product->images()->firstOrCreate(
                    //                 ['path' => $path],
                    //                 [
                    //                     'store_id'   => $storeId,
                    //                     'is_primary' => $hasPrimary ? 0 : 1,
                    //                     'alt_text'   => $product->name,
                    //                 ]
                    //             );

                    //             $hasPrimary = true;
                    //         }
                    //     }

                    //     // ---------------- DELETE REMOVED IMAGES ----------------
                    //     $toDelete = array_diff($existingPaths, $keepPaths);

                    //     foreach ($toDelete as $oldPath) {
                    //         Storage::disk('s3')->delete($oldPath);
                    //         $product->images()->where('path', $oldPath)->delete();
                    //     }
                    // }

                    if (!empty($fields['image'])) {

                        // add new images (same as add)
                        $this->processImagesFromAdd(
                            $product,
                            $fields['image'],
                            $storeId,
                            $fields['name'] ?? $product->name
                        );
                    }

                    // ===================== STAFF LOG: PRODUCT UPDATE =====================
                    $product->refresh();

                    $changes = [];
                    $trackedFields = [
                        'name'                    => 'Name',
                        'sku'                     => 'SKU',
                        'price'                   => 'Price',
                        'sale_price'              => 'Sale Price',
                        'cost_price'              => 'Cost Price',
                        'quantity'                => 'Quantity',
                        'current_stock'           => 'Current Stock',
                        'low_stock'               => 'Low Stock',
                        'is_featured'             => 'Featured',
                        'visible_on_storefront'   => 'Visible',
                        'condition'               => 'Condition',
                        'msrp'                    => 'MSRP',
                        'brand_id'                => 'Brand',
                        'track_inventory'         => 'Track Inventory',
                        'show_condition'          => 'Show Condition',
                        'free_shipping'           => 'Free Shipping',
                        'sort_order'              => 'Sort Order',
                        'search_keywords'         => 'Search Keywords',
                        'purchasability_status'   => 'Purchasability',
                        'min_purchase_quantity'   => 'Min Purchase Qty',
                        'max_purchase_quantity'   => 'Max Purchase Qty',
                        'fixed_shipping_cost'     => 'Fixed Shipping Cost',
                        'product_type'            => 'Product Type',
                        'tax_class'               => 'Tax Class',
                        'tax_code'                => 'Tax Code',
                        'discount_type'           => 'Discount Type',
                    ];

                    foreach ($trackedFields as $column => $label) {
                        $old = $original[$column] ?? null;
                        $new = $product->$column;

                        if ($old != $new) {
                            $oldDisplay = is_bool($old) ? ($old ? 'Yes' : 'No') : ($old ?? 'N/A');
                            $newDisplay = is_bool($new) ? ($new ? 'Yes' : 'No') : ($new ?? 'N/A');
                            $changes[] = "{$label}: {$oldDisplay} → {$newDisplay}";
                        }
                    }

                    $actionText = "Product {$product->sku} | {$product->name} updated ({$product->id}, {$product->sku} | {$product->name})";

                    if (!empty($changes)) {
                        $actionText .= ' | Changes: ' . implode(', ', $changes);
                    }

                    \App\Models\StaffLog::record([
                        'store_id'    => $storeId,
                        'action'      => $actionText,
                        'action_type' => 'product_update',
                        'model_type'  => 'Product',
                        'model_id'    => $product->id,
                        'old_values'  => $original,
                        'new_values'  => $product->getAttributes(),
                        'ip_address'  => $request->ip(),
                    ]);

                    // ✅ Add to response
                    $updatedProducts[] = new ProductResource($product->load([
                        'categories',
                        'content',
                        'seo',
                        'identifiers',
                        'images'
                    ]));
                } // inner foreach end
            }     // outer foreach end

            return response()->json([
                'status' => true,
                'message' => 'Products updated successfully.',
                'data' => $updatedProducts,
            ]);
        } catch (ValidationException $e) {
            $this->queueUnpersistedMediaCleanup($uploadedMediaKeys);
            return response()->json(['errors' => $e->errors()], 422);
        } catch (\Exception $e) {
            $this->queueUnpersistedMediaCleanup($uploadedMediaKeys);
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }
    public function searchProduct(Request $request)
    {
        try {
            $storeId = current_store_id();
            if (!$storeId) {
                return response()->json(['error' => 'Store not selected or token invalid.'], 400);
            }

            $request->validate([
                'query' => 'required|string|min:1'
            ]);

            $queryStr = $request->input('query');
            $page = (int) $request->input('page', 1);
            $pageSize = (int) $request->input('pageSize', 50);

            // Cache key with query + page
            $cacheKey = \App\Services\ProductCache::key($storeId, "product_search_store_{$storeId}_query_" . md5($queryStr) . "_page_{$page}_size_{$pageSize}_v2" . \App\Services\Catalog\CategoryAccess::cacheSuffix());

            // Cache results for 30 seconds
            $products = Cache::remember($cacheKey, 30, function () use ($queryStr, $storeId, $page, $pageSize) {

                // Escape special LIKE characters to prevent SQL issues
                $escapedQuery = str_replace(['%', '_'], ['\\%', '\\_'], $queryStr);
                $likeQuery = "%{$escapedQuery}%";
                $startsWithQuery = "{$escapedQuery}%";

                // Step 1: Get matching category IDs separately (faster than orWhereHas subquery)
                $matchingCategoryIds = Category::where('store_id', $storeId)
                    ->where('name', 'like', $likeQuery)
                    ->pluck('id');

                // Step 2: Get matching brand IDs separately
                $matchingBrandIds = Brand::where('store_id', $storeId)
                    ->where('name', 'like', $likeQuery)
                    ->pluck('id');

                $query = Product::where('store_id', $storeId)
                    ->where('visible_on_storefront', 1)
                    ->tap(fn ($products) => \App\Services\Catalog\CategoryAccess::applyToProducts($products))
                    ->where(function ($q) use ($likeQuery, $matchingCategoryIds, $matchingBrandIds) {
                        $q->where('name', 'like', $likeQuery)
                            ->orWhere('sku', 'like', $likeQuery)
                            ->orWhere('slug', 'like', $likeQuery)
                            ->orWhere('search_keywords', 'like', $likeQuery);

                        // Use whereIn instead of orWhereHas (avoids correlated subquery)
                        if ($matchingBrandIds->isNotEmpty()) {
                            $q->orWhereIn('brand_id', $matchingBrandIds);
                        }

                        if ($matchingCategoryIds->isNotEmpty()) {
                            $q->orWhereHas('categories', fn($q2) => $q2->whereIn('categories.id', $matchingCategoryIds));
                        }
                    })
                    ->select('id', 'name', 'sku', 'price', 'msrp', 'slug', 'brand_id', 'store_id', 'purchasability_status', 'item_type', 'parent_id', 'sale_price', 'discount_type', 'bulk_pricing_tiers', ...\App\Support\CatalogFeatures::productColumns())
                    ->with([
                        'categories:id,name',
                        'images:id,product_id,path,is_primary',
                        'brand:id,name,logo'
                    ])
                    ->orderByRaw("
                    CASE
                        WHEN name = ? THEN 0
                        WHEN name LIKE ? THEN 1
                        WHEN name LIKE ? THEN 2
                        ELSE 3
                    END
                ", [$queryStr, $startsWithQuery, $likeQuery])
                    ->orderBy('name', 'asc');

                return $query->paginate($pageSize, ['*'], 'page', $page);
            });

            // Search counts are written now, on the tenant connection. An
            // after-response callback runs once the tenant middleware has
            // reset the connection, so it wrote to the old shared database.
            if ($products->isNotEmpty()) {
                $productIds = array_values(array_unique(array_map('intval', $products->pluck('id')->toArray())));

                try {
                    $placeholders = implode(',', array_fill(0, count($productIds), '(?, ?, 1, NOW(), NOW())'));
                    $bindings = [];
                    foreach ($productIds as $productId) {
                        $bindings[] = $productId;
                        $bindings[] = (int) $storeId;
                    }

                    DB::connection('tenant')->statement("
                    INSERT INTO product_searches (product_id, store_id, search_count, created_at, updated_at)
                    VALUES {$placeholders}
                    ON DUPLICATE KEY UPDATE
                        search_count = search_count + 1,
                        updated_at = NOW()
                ", $bindings);
                } catch (\Throwable $countError) {
                    // Counting must never break search results.
                    report($countError);
                }
            }

            return response()->json([
                'status'  => true,
                'message' => 'Products retrieved successfully.',
                'data'    => ProductResource::collection($products)
            ]);
        } catch (ValidationException $e) {
            return response()->json(['errors' => $e->errors()], 422);
        } catch (Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }



    public function newProducts()
    {
        try {
            $storeId = current_store_id();
            if (!$storeId) {
                return response()->json(['error' => 'Store not selected.'], 400);
            }

            $products = Product::where('store_id', $storeId)
                ->latest()
                ->with(['categories', 'brand'])
                ->take(10)
                ->get();

            return response()->json([
                'status' => true,
                'message' => 'New products retrieved successfully.',
                'data' => ProductResource::collection($products)
            ]);
        } catch (Exception $e) {
            return response()->json(['error' => 'Failed to load new products.'], 500);
        }
    }


    public function featuredProducts()
    {
        try {
            $storeId = current_store_id();
            if (!$storeId) {
                return response()->json(['error' => 'Store not selected.'], 400);
            }

            $products = Product::where('store_id', $storeId)
                ->where('visible_on_storefront', 1)
                ->tap(fn ($products) => \App\Services\Catalog\CategoryAccess::applyToProducts($products))
                ->where('is_featured', true)
                ->with([
                    'categories',
                    'brand',
                    'images',
                    'reviews.user',
                    'content',
                    'identifiers',
                    'seo'
                ])
                ->latest()
                ->take(10)
                ->get();

            return response()->json([
                'status' => true,
                'message' => 'Featured products retrieved successfully.',
                'data' => ProductResource::collection($products)
            ]);
        } catch (Exception $e) {
            return response()->json(['error' => 'Failed to load featured products.'], 500);
        }
    }

    public function relatedProducts(Request $request)
    {
        try {
            $storeId = current_store_id();

            if (!$storeId) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Store not selected.',
                ], 400);
            }

            $validated = $request->validate([
                'brandId'    => 'nullable|integer|exists:brands,id',
                'categoryId' => 'nullable|integer|exists:categories,id',
                // The product being viewed: its own list is shown when it has one.
                'productId'  => 'nullable|integer',
            ]);

            $brandId    = $validated['brandId'] ?? null;
            $categoryId = $validated['categoryId'] ?? null;
            $viewed = !empty($validated['productId']) ? Product::where('store_id', $storeId)->find($validated['productId']) : null;
            $usesOwnList = $viewed && !$viewed->related_products_enabled && \App\Support\CatalogFeatures::ready();
            if ($viewed && !$usesOwnList && !$brandId && !$categoryId) {
                $brandId = $viewed->brand_id;
                $categoryId = $viewed->categories()->value('categories.id');
            }

            if (!$viewed && !$brandId && !$categoryId) {
                return response()->json([
                    'status'  => false,
                    'message' => 'brandId or categoryId is required.',
                ], 422);
            }

            $baseQuery = Product::where('store_id', $storeId)
                ->where('visible_on_storefront', 1)
                ->tap(fn ($products) => \App\Services\Catalog\CategoryAccess::applyToProducts($products))
                ->with([
                    'categories',
                    'brand',
                    'images',
                    'reviews.user',
                    'content',
                    'identifiers',
                    'seo',
                ])
                ->latest();

            $products = collect();
            if ($viewed) {
                $baseQuery->whereKeyNot($viewed->id);
            }
            if ($usesOwnList) {
                // Chosen by the merchant, in that order; none chosen: none shown.
                $ids = array_map('intval', $viewed->related_product_ids ?? []);
                $chosen = $ids === [] ? collect() : (clone $baseQuery)->whereIn('id', $ids)->get()->sortBy(fn ($product) => array_search((int) $product->id, $ids, true))->values();

                return response()->json([
                    'status'  => true,
                    'message' => 'Related products retrieved successfully.',
                    'data'    => ProductResource::collection($chosen),
                ]);
            }

            if ($brandId) {
                $products = (clone $baseQuery)
                    ->where('brand_id', $brandId)
                    ->take(6)
                    ->get();
            }

            if ($products->isEmpty() && $categoryId) {
                $products = (clone $baseQuery)
                    ->whereHas('categories', function ($q) use ($categoryId) {
                        $q->where('categories.id', $categoryId);
                    })
                    ->take(6)
                    ->get();
            }

            return response()->json([
                'status'  => true,
                'message' => 'Related products retrieved successfully.',
                'data'    => ProductResource::collection($products),
            ]);
        } catch (ValidationException $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Validation failed.',
                'errors'  => $e->errors(),
            ], 422);
        } catch (Exception $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Failed to load related products.',
            ], 500);
        }
    }

    public function productsByBrand(Request $request)
    {
        try {
            $storeId = current_store_id();
            if (!$storeId) {
                return response()->json([
                    'status' => false,
                    'message' => 'Store not selected.'
                ], 400);
            }

            $request->validate([
                'brand_id' => 'required|integer'
            ]);

            $brandId = $request->brand_id;

            $cacheKey = \App\Services\ProductCache::key($storeId, "brand_products_full_store_{$storeId}_brand_{$brandId}" . \App\Services\Catalog\CategoryAccess::cacheSuffix());

            $products = Cache::remember($cacheKey, 300, function () use ($storeId, $brandId) {

                // 🔥 STEP 1: PRODUCTS (LIGHT)
                $products = Product::where('store_id', $storeId)
                    ->where('brand_id', $brandId)
                    ->tap(fn ($products) => \App\Services\Catalog\CategoryAccess::applyToProducts($products))
                    ->select('id') // ONLY ID FIRST
                    ->orderByDesc('id')
                    ->limit(10)
                    ->get();

                $productIds = $products->pluck('id');

                // 🔥 STEP 2: LOAD ALL RELATIONS OPTIMIZED
                return Product::whereIn('id', $productIds)
                    ->with([
                        'categories:id,name,parent_id',
                        'categories.parent:id,name,parent_id',

                        'brand:id,name,logo',

                        'images:id,product_id,path,is_primary',

                        'reviews' => function ($q) {
                            $q->select('id', 'product_id', 'user_id', 'rating', 'comment', 'created_at')
                                ->latest()
                                ->limit(10);
                        },
                        'reviews.user:id,name',

                        'content:product_id,description,warranty',

                        'identifiers:product_id,mpn,upc,gtin',

                        'seo:product_id,product_url,page_title,meta_description'
                    ])
                    ->get();
            });

            return response()->json([
                'status' => true,
                'message' => 'Brand products retrieved successfully.',
                'data' => ProductResource::collection($products)
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => false,
                'error' => 'Something went wrong',
                'debug' => $e->getMessage()
            ], 500);
        }
    }


    // public function popularProducts(Request $request)
    // {
    //     $storeId = current_store_id();
    //     if (!$storeId) {
    //         return response()->json(['status' => false, 'message' => 'Store not selected.'], 400);
    //     }

    //     $limit = (int) $request->input('limit', 10);

    //     $popularProducts = Product::where('store_id', $storeId)
    //         ->whereHas('searchStats') 
    //        ->with([
    //             'categories',
    //             'brand',
    //             'images',
    //             'reviews.user',
    //             'content',
    //             'identifiers',
    //             'seo'
    //         ])
    //         ->withCount(['searchStats as search_count' => function($q) use ($storeId){
    //             $q->where('store_id', $storeId);
    //         }])
    //         ->orderByDesc('search_count')
    //         ->take($limit)
    //         ->get();

    //     return response()->json([
    //         'status' => true,
    //         'message' => 'Popular products retrieved.',
    //         'data' => ProductResource::collection($popularProducts)
    //     ]);
    // }


    // public function popularProducts(Request $request)
    // {
    //     $storeId = current_store_id();
    //     if (!$storeId) {
    //         return response()->json([
    //             'status' => false,
    //             'message' => 'Store not selected.'
    //         ], 400);
    //     }

    //     $limit = (int) $request->input('limit', 10);

    //     $products = Product::where('store_id', $storeId)
    //         ->with([
    //             'categories',
    //             'brand',
    //             'images',
    //             'reviews.user',
    //             'content',
    //             'identifiers',
    //             'seo'
    //         ])
    //         ->withCount(['searchStats as search_count' => function ($q) use ($storeId) {
    //             $q->where('store_id', $storeId);
    //         }])
    //         ->orderByDesc('search_count')   // Popular products first
    //         ->orderByDesc('created_at')     // If search_count same, newest first
    //         ->take($limit)
    //         ->get();

    //     return response()->json([
    //         'status' => true,
    //         'message' => 'Popular and recent products retrieved.',
    //         'data' => ProductListResource::collection($products)
    //     ]);
    // }

    // last code
    // public function popularProducts(Request $request)
    // {
    //     $storeId = current_store_id();
    //     if (!$storeId) {
    //         return response()->json([
    //             'status' => false,
    //             'message' => 'Store not selected.'
    //         ], 400);
    //     }

    //     $limit = (int) $request->input('limit', 10);

    //     // STEP 1: Get top product IDs only (FAST)
    //     $productIds = Product::where('store_id', $storeId)
    //         ->withCount(['searchStats as search_count' => function ($q) use ($storeId) {
    //             $q->where('store_id', $storeId);
    //         }])
    //         ->orderByDesc('search_count')
    //         ->orderByDesc('created_at')
    //         ->limit($limit)
    //         ->pluck('id');

    //     // STEP 2: Load only required fields + relationships
    //     $products = Product::whereIn('id', $productIds)
    //         ->with([
    //             'brand:id,name',
    //             'categories:id,name',
    //             'images:id,product_id,path,is_primary'
    //         ])
    //         ->get();


    //     return response()->json([
    //         'status' => true,
    //         'message' => 'Popular and recent products retrieved.',
    //         'data' => PopularProductResource::collection($products)
    //     ]);
    // }

    public function popularProducts(Request $request)
    {
        $storeId = current_store_id();
        if (!$storeId) {
            return response()->json([
                'status' => false,
                'message' => 'Store not selected.'
            ], 400);
        }

        $limit = (int) $request->input('limit', 10);

        // STEP 1: Get popular product IDs from product_searches (FAST)
        $productIds = DB::table('product_searches')
            ->where('store_id', $storeId)
            ->orderByDesc('search_count')
            ->limit($limit)
            ->pluck('product_id');

        // If popular products exist
        if ($productIds->isNotEmpty()) {
            $products = Product::whereIn('id', $productIds)
                ->where('visible_on_storefront', 1)
                ->tap(fn ($products) => \App\Services\Catalog\CategoryAccess::applyToProducts($products))
                ->with([
                    'categories',
                    'brand',
                    'images',
                    'reviews.user',
                    'content',
                    'identifiers',
                    'seo'
                ])
                ->get();
        } else {
            // Fallback to latest products
            $products = Product::where('store_id', $storeId)
                ->where('visible_on_storefront', 1)
                ->tap(fn ($products) => \App\Services\Catalog\CategoryAccess::applyToProducts($products))
                ->with([
                    'categories',
                    'brand',
                    'images',
                    'reviews.user',
                    'content',
                    'identifiers',
                    'seo'
                ])
                ->latest()
                ->limit($limit)
                ->get();
        }

        return response()->json([
            'status' => true,
            'message' => 'Popular products retrieved.',
            'data' => ProductResource::collection($products)
        ]);
    }


    //last 7 days order products get
    // public function lastWeekOrderedProducts()
    // {
    //     try {
    //         $storeId = current_store_id();

    //         if (!$storeId) {
    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'Store not selected'
    //             ], 400);
    //         }

    //         // 🔹 Last 7 days orders
    //         $orderIds = Order::where('store_id', $storeId)
    //             ->whereBetween('created_at', [
    //                 Carbon::now()->subWeek(),
    //                 Carbon::now()
    //             ])
    //             ->pluck('id');

    //         if ($orderIds->isEmpty()) {
    //             return response()->json([
    //                 'status' => true,
    //                 'message' => 'No orders found for last week',
    //                 'data' => []
    //             ]);
    //         }

    //         // 🔹 Order items → product IDs
    //         $productIds = OrderItem::whereIn('order_id', $orderIds)
    //             ->pluck('product_id')
    //             ->unique();

    //         // 🔹 Products (same as featuredProducts)
    //         $products = Product::where('store_id', $storeId)
    //             ->whereIn('id', $productIds)
    //             ->with([
    //                 'categories',
    //                 'brand',
    //                 'images',
    //                 'reviews.user',
    //                 'content',
    //                 'identifiers',
    //                 'seo'
    //             ])
    //             ->latest()
    //             ->get();

    //         return response()->json([
    //             'status' => true,
    //             'message' => 'Last week ordered products retrieved successfully',
    //             'data' => ProductResource::collection($products)
    //         ]);
    //     } catch (\Exception $e) {
    //         return response()->json([
    //             'status' => false,
    //             'message' => 'Something went wrong',
    //             'error' => $e->getMessage()
    //         ], 500);
    //     }
    // }

    public function lastWeekOrderedProducts()
    {
        try {
            $storeId = current_store_id();

            if (!$storeId) {
                return response()->json([
                    'status' => false,
                    'message' => 'Store not selected'
                ], 400);
            }

            // Last 7 days orders
            $orderIds = Order::where('store_id', $storeId)
                ->whereBetween('created_at', [
                    Carbon::now()->subWeek(),
                    Carbon::now()
                ])
                ->pluck('id');

            $productsQuery = Product::where('store_id', $storeId)
                ->tap(fn ($products) => \App\Services\Catalog\CategoryAccess::applyToProducts($products))
                ->with([
                    'brand:id,name',
                    'categories:id,name',
                    'images' => function ($q) {
                        $q->select('id', 'product_id', 'path')
                            ->where('is_primary', 1);
                    },
                    // Read by ProductResource: loaded together, not per product.
                    // (Loading identifiers here would add fields to the response.)
                    'content',
                    'seo',
                    'reviews.user',
                ]);

            if ($orderIds->isNotEmpty()) {
                $productIds = collect(\App\Services\Catalog\SellableItems::roots(OrderItem::whereIn('order_id', $orderIds)
                    ->pluck('product_id')->all()))
                    ->unique()->values();

                if ($productIds->isNotEmpty()) {
                    $products = $productsQuery
                        ->whereIn('id', $productIds)
                        ->latest()
                        ->get();
                } else {
                    $products = $productsQuery
                        ->inRandomOrder()
                        ->limit(10)
                        ->get();
                }
            } else {
                $products = $productsQuery
                    ->inRandomOrder()
                    ->limit(10)
                    ->get();
            }

            return response()->json([
                'status' => true,
                'message' => 'Products retrieved successfully',
                'data' => ProductResource::collection($products)
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => false,
                'message' => 'Something went wrong',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    //last 7 days products get

    // public function lastWeekProducts()
    // {
    //     try {
    //         $storeId = current_store_id();

    //         if (!$storeId) {
    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'Store not selected'
    //             ], 400);
    //         }

    //         $cacheKey = "last_week_products_store_{$storeId}";

    //         $products = Cache::remember($cacheKey, 300, function () use ($storeId) {

    //             // 🔥 STEP 1: FAST PRODUCT IDS
    //             $productIds = Product::where('store_id', $storeId)
    //                 ->where('created_at', '>=', Carbon::now()->subWeek())
    //                 ->orderByDesc('id')
    //                 ->pluck('id');

    //             if ($productIds->isEmpty()) {
    //                 return collect();
    //             }

    //             // 🔥 STEP 2: LOAD FULL DATA (OPTIMIZED)
    //             return Product::whereIn('id', $productIds)
    //                 ->with([
    //                     // categories (LIMIT recursion)
    //                     'categories:id,name,parent_id',
    //                     'categories.parent:id,name,parent_id',

    //                     // brand
    //                     'brand:id,name,logo',

    //                     // images
    //                     'images:id,product_id,path,is_primary',

    //                     // reviews (LIMITED)
    //                     'reviews' => function ($q) {
    //                         $q->select(
    //                             'id',
    //                             'product_id',
    //                             'user_id',
    //                             'rating',
    //                             'comment',
    //                             'created_at'
    //                         )
    //                             ->latest()
    //                             ->limit(10);
    //                     },
    //                     'reviews.user:id,name',

    //                     // content
    //                     'content:product_id,description,warranty',

    //                     // identifiers
    //                     'identifiers:product_id,mpn,upc,gtin',

    //                     // seo
    //                     'seo:product_id,page_title,meta_description'
    //                 ])
    //                 ->orderByDesc('id')
    //                 ->get();
    //         });

    //         return response()->json([
    //             'status' => true,
    //             'message' => 'Last week products retrieved successfully',
    //             'data' => ProductResource::collection($products)
    //         ]);
    //     } catch (\Exception $e) {
    //         return response()->json([
    //             'status' => false,
    //             'message' => 'Something went wrong',
    //             'error' => $e->getMessage()
    //         ], 500);
    //     }
    // }


    public function lastWeekProducts()
    {
        try {
            $storeId = current_store_id();
            if (!$storeId) {
                return response()->json([
                    'status' => false,
                    'message' => 'Store not selected'
                ], 400);
            }

            $page    = request()->get('page', 1);
            $perPage = request()->get('per_page', 20); // default 20, max 100
            $perPage = min((int) $perPage, 100);

            $cacheKey = \App\Services\ProductCache::key($storeId, "last_week_products_store_{$storeId}_page_{$page}_per_{$perPage}" . \App\Services\Catalog\CategoryAccess::cacheSuffix());

            $products = Cache::remember($cacheKey, 10, function () use ($storeId, $perPage) {
                return Product::where('store_id', $storeId)->where('visible_on_storefront', 1)
                    ->tap(fn ($products) => \App\Services\Catalog\CategoryAccess::applyToProducts($products))
                    ->where(function ($q) {
                        $q->where('created_at', '>=', Carbon::now()->subWeek())
                            ->orWhere('updated_at', '>=', Carbon::now()->subWeek());
                    })
                    ->with([
                        'categories:id,name,parent_id',
                        'categories.parent:id,name,parent_id',
                        'brand:id,name,logo',
                        'images:id,product_id,path,is_primary',
                        'reviews' => function ($q) {
                            $q->select(
                                'id',
                                'product_id',
                                'user_id',
                                'rating',
                                'comment',
                                'created_at'
                            )
                                ->latest()
                                ->limit(10);
                        },
                        'reviews.user:id,name',
                        'content:product_id,description,warranty',
                        'identifiers:product_id,mpn,upc,gtin',
                        'seo:product_id,product_url,page_title,meta_description'
                    ])
                    ->orderByDesc('updated_at')
                    ->paginate($perPage);
            });

            return response()->json([
                'status'  => true,
                'message' => 'Last week products retrieved successfully',
                'data'    => ProductResource::collection($products->items()),
                'pagination' => [
                    'current_page' => $products->currentPage(),
                    'per_page'     => $products->perPage(),
                    'total'        => $products->total(),
                    'last_page'    => $products->lastPage(),
                    'has_more'     => $products->hasMorePages(),
                ]
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Something went wrong',
                'error'   => $e->getMessage()
            ], 500);
        }
    }


    // public function searchAdvanced(Request $request)
    // {
    //     try {
    //         $storeId = current_store_id();
    //         if (!$storeId) {
    //             return response()->json(['error' => 'Store not selected.'], 400);
    //         }

    //         $query = Product::with(['brand', 'categories', 'images'])
    //             ->where('store_id', $storeId);

    //         // 🔍 Search by name, SKU, keywords + brand name
    //         if ($request->filled('searchKeywords')) {
    //             $keywords = $request->searchKeywords;
    //             $query->where(function ($q) use ($keywords) {
    //                 $q->where('name', 'like', "%{$keywords}%")
    //                     ->orWhere('sku', 'like', "%{$keywords}%")
    //                     ->orWhere('search_keywords', 'like', "%{$keywords}%")
    //                     ->orWhereHas('brand', function ($brandQuery) use ($keywords) {
    //                         $brandQuery->where('name', 'like', "%{$keywords}%");
    //                     });
    //             });
    //         }

    //         // 🔍 Filter by brand
    //         if ($request->filled('brandId')) {
    //             $query->where('brand_id', $request->brandId);
    //         }

    //         // 🔍 Filter by categories (multiple IDs allowed)
    //         if ($request->filled('categoryIds')) {
    //             $categoryIds = is_array($request->categoryIds)
    //                 ? $request->categoryIds
    //                 : [$request->categoryIds];

    //             $query->whereHas('categories', function ($q) use ($categoryIds) {
    //                 $q->whereIn('categories.id', $categoryIds);
    //             });
    //         }

    //         // 🔍 Filter by price range
    //         if ($request->filled('priceMin')) {
    //             $query->where('price', '>=', $request->priceMin);
    //         }

    //         if ($request->filled('priceMax')) {
    //             $query->where('price', '<=', $request->priceMax);
    //         }

    //         // 🔍 Quantity Sold: From / To
    //         if ($request->filled('soldMin')) {
    //             $query->where('sold_count', '>=', $request->soldMin);
    //         }

    //         if ($request->filled('soldMax')) {
    //             $query->where('sold_count', '<=', $request->soldMax);
    //         }

    //         // 🔍 Inventory Level: From / To
    //         if ($request->filled('inventoryMin')) {
    //             $query->where('current_stock', '>=', $request->inventoryMin);
    //         }

    //         if ($request->filled('inventoryMax')) {
    //             $query->where('current_stock', '<=', $request->inventoryMax);
    //         }

    //         // 🔍 Filter by visibility
    //         if ($request->filled('isVisible')) {
    //             $query->where('visible_on_storefront', $request->boolean('isVisible'));
    //         }

    //         // 🔍 Filter by featured
    //         if ($request->filled('isFeatured')) {
    //             $query->where('is_featured', $request->boolean('isFeatured'));
    //         }

    //         // 🔍 Free Shipping (No Preference = field mat bhejo / empty)
    //         if ($request->filled('freeShipping') && !in_array($request->freeShipping, ['no_preference', 'No Preference', ''], true)) {
    //             $isFree = $request->boolean('freeShipping');

    //             $query->where(function ($q) use ($isFree) {
    //                 $q->where('free_shipping', $isFree)
    //                     ->orWhere('show_shipping', $isFree);
    //             });
    //         }

    //         // 🔁 Sorting
    //         $sortBy = $request->get('sortBy', 'id');
    //         $sortOrder = $request->get('sortOrder', 'asc');
    //         $query->orderBy($sortBy, $sortOrder);

    //         // ✅ Pagination
    //         $page = (int) $request->input('page', 1);
    //         $pageSize = (int) $request->input('pageSize', 50);
    //         $products = $query->paginate($pageSize, ['*'], 'page', $page);

    //         return response()->json([
    //             'status' => true,
    //             'message' => 'Advanced product search result.',
    //             'data' => ProductResource::collection($products),
    //             'pagination' => [
    //                 'total' => $products->total(),
    //                 'page' => $products->currentPage(),
    //                 'pageSize' => $products->perPage(),
    //                 'lastPage' => $products->lastPage()
    //             ]
    //         ]);
    //     } catch (\Exception $e) {
    //         return response()->json(['error' => $e->getMessage()], 500);
    //     }
    // }



    private function getCategoryCounts($storeId)
    {
        $categories = Category::with([
            'childrenRecursive',
            'products' => fn($q) => $q->where('store_id', $storeId)
        ])
            ->whereNull('parent_id')
            ->get();

        return $categories->map(function ($category) use ($storeId) {
            return $this->formatCategoryWithCounts($category, $storeId);
        });
    }

    private function formatCategoryWithCounts($category, $storeId)
    {
        $totalProducts = $category->products->count();

        foreach ($category->childrenRecursive as $child) {
            $totalProducts += $this->countProductsRecursive($child, $storeId);
        }

        return [
            'id' => $category->id,
            'name' => $category->name,
            'total_products' => $totalProducts,
            'subcategories' => $category->childrenRecursive->map(function ($sub) use ($storeId) {
                return $this->formatCategoryWithCounts($sub, $storeId);
            })
        ];
    }

    private function countProductsRecursive($category, $storeId)
    {
        $count = $category->products->where('store_id', $storeId)->count();

        foreach ($category->childrenRecursive as $child) {
            $count += $this->countProductsRecursive($child, $storeId);
        }

        return $count;
    }


    /**
     * Staff action log entry for a deleted product.
     */
    private function queueUnpersistedMediaCleanup(array $keys): void
    {
        $legacyStoreId = current_legacy_store_id();
        $storeHash = current_store_hash();
        if (!$legacyStoreId || !$storeHash) return;

        foreach (array_unique($keys) as $key) {
            \App\Jobs\DeleteStoreMediaObject::dispatch($storeHash, $legacyStoreId, $key)->afterCommit();
        }
    }

    /**
     * Deletes one product with its SEO row and (Product::deleted) its image
     * rows in a single tenant transaction. Cleanup of the image objects in
     * S3 is queued only after this transaction commits; on failure nothing
     * is deleted from the database or from S3.
     */
    private function deleteProductRecords(Product $product, $storeId): void
    {
        DB::connection($product->getConnectionName())->transaction(function () use ($product, $storeId) {
            ProductSeo::where('store_id', $storeId)
                ->where('product_id', $product->id)
                ->delete();

            $product->delete();
        });
    }

    private function logProductDeleted(Product $product, int $storeId): void
    {
        \App\Services\StoreLogService::staffAction(
            "Product {$product->sku} | {$product->name} deleted ({$product->id}, {$product->sku} | {$product->name})",
            'product_delete',
            'Product',
            $product->id,
            ['name' => $product->name, 'sku' => $product->sku, 'price' => $product->price],
            null,
            $storeId
        );
    }

    public function destroyProduct(Request $request, $id = null)
    {
        try {
            $storeId = current_store_id();

            if (!$storeId) {
                return response()->json([
                    'status' => false,
                    'message' => 'Store not selected or session/token is missing.'
                ], 400);
            }

            // 🔹 SINGLE DELETE
            if ($id) {
                $product = Product::catalogRows()->where('store_id', $storeId)->find($id);

                if (!$product) {
                    return response()->json([
                        'status' => false,
                        'message' => "Product ID $id not found in store_id $storeId."
                    ], 404);
                }

                $this->deleteProductRecords($product, $storeId);

                $this->logProductDeleted($product, (int) $storeId);

                return response()->json([
                    'status' => true,
                    'message' => 'Product deleted successfully.',
                    'deletedIds' => [$id]
                ]);
            }

            // 🔹 BULK DELETE
            $request->validate([
                'ids' => 'required|array|min:1',
                'ids.*' => 'integer'
            ]);

            $deleted = [];
            $failed = [];

            foreach ($request->ids as $prodId) {
                $product = Product::catalogRows()->where('store_id', $storeId)->find($prodId);

                if (!$product) {
                    $failed[] = [
                        'id' => $prodId,
                        'error' => "Product ID $prodId not found in store_id $storeId."
                    ];
                    continue;
                }

                try {
                    $this->deleteProductRecords($product, $storeId);
                    $deleted[] = $prodId;

                    $this->logProductDeleted($product, (int) $storeId);
                } catch (Exception $e) {
                    $failed[] = [
                        'id' => $prodId,
                        'error' => $e->getMessage()
                    ];
                }
            }

            return response()->json([
                'status' => true,
                'message' => 'Delete process completed.',
                'deletedIds' => $deleted,
                'failed' => $failed
            ]);
        } catch (Exception $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unexpected error: ' . $e->getMessage()
            ], 500);
        }
    }


    //   public function importCSV(Request $request)
    // {
    //     $request->validate([
    //         'file' => 'required|file|mimes:xlsx,xls,csv',
    //         'ignored_fields' => 'nullable|array', // optional array from frontend
    //         'ignored_fields.*' => 'string',
    //     ]);

    //     $file = $request->file('file');
    //     $ignoredFields = $request->input('ignored_fields', []); // dynamically from frontend

    //     $storeId = current_store_id(); // your helper to get current store
    //     if (!$storeId) {
    //         return response()->json(['error' => 'Store not selected.'], 400);
    //     }

    //     // Save the uploaded file permanently
    //     $storedFilePath = $file->store('imports'); // e.g., imports/file.xlsx

    //     // Unique progress key
    //     $progressKey = 'import_progress_s' . (int) $storeId . '_' . Str::uuid(); // bound to this store

    //     // Initialize progress tracking
    //     Cache::put($progressKey, [
    //         'current' => 0,
    //         'status'  => 'queued',
    //     ], 7200); // 2 hours

    //     Cache::put($progressKey . "_cancel", false, 7200);
    //     Cache::put($progressKey . "_count", 0, 7200);

    //     // Queue the import and pass ignored fields
    //     Excel::queueImport(
    //         new ProductImport(
    //             $storeId,
    //             $progressKey,
    //             storage_path('app/' . $storedFilePath),
    //             $ignoredFields // <- dynamic ignored fields
    //         ),
    //         $storedFilePath
    //     );

    //     return response()->json([
    //         'success' => true,
    //         'progress_key' => $progressKey
    //     ]);
    // }

    public function importCSV(Request $request)
    {
        $limits = \App\Support\ImportLimits::for('products');

        $request->validate([
            'file' => ['required', 'file', 'mimes:xlsx,xls,csv', $limits->fileSizeRule()],
            'ignored_fields' => 'nullable|array', // optional array from frontend
            'ignored_fields.*' => 'string',
        ], [
            'file.max' => $limits->fileSizeMessage(),
        ]);

        $file = $request->file('file');
        $ignoredFields = $request->input('ignored_fields', []);

        $storeId = current_store_id(); // your helper to get current store
        // The queued chunk jobs reconnect to this store's tenant database by
        // its hash (set by the store.hash / tenant.dashboard middleware).
        $storeHash = current_store_hash();
        if (!$storeId || !$storeHash) {
            return response()->json(['error' => 'Store not selected.'], 400);
        }

        // Unique progress key
        $progressKey = 'import_progress_s' . (int) $storeId . '_' . Str::uuid(); // bound to this store

        // One product import per store (IC-02): the progress key owns the
        // store's lock until the last queued chunk finishes or fails.
        if (!\App\Services\ProductImportLock::acquire($storeHash, $progressKey)) {
            return response()->json([
                'error' => 'A product import is already running for this store. Wait for it to finish, then try again.',
            ], 409);
        }

        $storedFilePath = null;
        // Until the import is queued, any way out of this request frees the
        // lock and removes what it created.
        $abandon = function () use ($storeHash, $progressKey, &$storedFilePath): void {
            \App\Services\ProductImportLock::release($storeHash, $progressKey);
            foreach (['', '_cancel', '_count', '_total'] as $suffix) {
                Cache::forget($progressKey . $suffix);
            }
            if ($storedFilePath !== null) {
                \Illuminate\Support\Facades\Storage::delete($storedFilePath);
            }
        };

        try {
            return $this->queueProductImport($file, $ignoredFields, $storeId, $storeHash, $progressKey, $limits, $storedFilePath, $abandon);
        } catch (\Throwable $e) {
            $abandon();
            throw $e;
        }
    }

    /**
     * importCSV() after the store's import lock is held: count, check the
     * limits, queue. Returns the response; $abandon undoes the upload when
     * the import is not queued.
     */
    private function queueProductImport($file, array $ignoredFields, $storeId, string $storeHash, string $progressKey, \App\Support\ImportLimits $limits, ?string &$storedFilePath, callable $abandon)
    {
        // Save the uploaded file permanently
        $storedFilePath = $file->store('imports'); // e.g., imports/file.xlsx
        $fullPath = storage_path('app/' . $storedFilePath);

        // Initialize progress tracking
        Cache::put($progressKey, [
            'current' => 0,
            'status'  => 'queued',
        ], 7200); // 2 hours

        Cache::put($progressKey . "_cancel", false, 7200);
        Cache::put($progressKey . "_count", 0, 7200);

        // --- Calculate total rows once (before queuing) ---
        // $totalRows = 0;
        // $extension = strtolower($file->getClientOriginalExtension());

        // if ($extension === 'xlsx') {
        //     if (class_exists(\ZipArchive::class)) {
        //         $zip = new \ZipArchive;
        //         if ($zip->open($fullPath) === true) {
        //             $xml = $zip->getFromName('xl/worksheets/sheet1.xml');
        //             if ($xml !== false) {
        //                 preg_match_all('/<row r="(\d+)"/', $xml, $matches);
        //                 $totalRows = count($matches[1]) - 1; // subtract header row
        //             }
        //         }
        //     }
        // } elseif ($extension === 'csv' || $extension === 'xls') {
        //     // For CSV/XLS, use a lightweight approach
        //     $fileHandle = fopen($fullPath, 'r');
        //     if ($fileHandle) {
        //         $totalRows = 0;
        //         while (($line = fgetcsv($fileHandle)) !== false) {
        //             $totalRows++;
        //         }
        //         $totalRows = max(0, $totalRows - 1); // subtract header
        //         fclose($fileHandle);
        //     }
        // }

        // Cache::put($progressKey . "_total", $totalRows, 7200);

        // --- Calculate total non-empty rows before queuing ---
        // Streams the file (IC-01: loading the whole workbook here needed
        // over 1.8 GB for 20,003 x 55 cells). Counts exactly the rows the
        // import will process: every sheet, blank rows skipped as
        // SkipsEmptyRows skips them. The same pass gives the widest column
        // for the limits below.
        $totalRows = 0;

        try {
            $dimensions = \App\Support\ImportRowCounter::inspect(
                $fullPath,
                pathinfo($fullPath, PATHINFO_EXTENSION)
            );
            $totalRows = $dimensions['rows'];
        } catch (\Throwable $e) {
            Log::error('Failed to count import rows', [
                'file' => $fullPath,
                'error' => $e->getMessage(),
            ]);
            $abandon();

            return response()->json([
                'error' => 'Unable to read the uploaded spreadsheet.',
            ], 422);
        }

        // IC-04: too many rows or columns for one import.
        if (($limitError = $limits->dimensionsError($dimensions)) !== null) {
            // importCSV() abandons the upload when this propagates.
            throw \Illuminate\Validation\ValidationException::withMessages(['file' => [$limitError]]);
        }

        Cache::put($progressKey . '_total', $totalRows, 7200);

        // Queue the import and pass ignored fields. Laravel Excel pushes one
        // job carrying the whole chain of chunk jobs, so the import is either
        // queued in full or not at all (then the caller releases the lock).
        Excel::queueImport(
            new ProductImport(
                $storeId,
                $progressKey,
                $fullPath,
                $ignoredFields,
                $storeHash,
                current_legacy_store_id()
            ),
            $storedFilePath
        )->onQueue('imports');

        // $ignoredJson = json_encode($ignoredFields);

        // $command = sprintf(
        //     'php %s import:products %d %s %s %s > /dev/null 2>&1 &',
        //     base_path('artisan'),
        //     $storeId,
        //     escapeshellarg($progressKey),
        //     escapeshellarg($fullPath),
        //     escapeshellarg($ignoredJson)
        // );

        // exec($command);

        return response()->json([
            'success' => true,
            'progress_key' => $progressKey
        ]);
    }

    /**
     * Get the current import progress
     */
    /**
     * Import progress keys carry the store that started the import; another
     * store's admin cannot read or cancel it, even holding the key.
     */
    private static function isOwnImportProgressKey($progressKey): bool
    {
        return is_string($progressKey)
            && preg_match('/^import_progress_s' . (int) current_store_id() . '_[0-9a-f-]{36}$/', $progressKey) === 1;
    }

    public function importProgress($progressKey)
    {
        if (!self::isOwnImportProgressKey($progressKey)) {
            return response()->json(['current' => 0, 'status' => 'unknown', 'message' => 'Progress not found.'], 404);
        }

        $progress = Cache::get($progressKey, [
            'current' => 0,
            'status' => 'unknown',
        ]);

        // Add total from cache (calculated in background)
        $progress['total'] = Cache::get($progressKey . "_total", 0);

        // Row outcomes: current = rows processed; imported / skipped /
        // failed split it. status ends as completed, completed_with_errors,
        // failed or cancelled; never "completed" while rows failed.
        // created / updated split imported for the import wizard
        // (POST /products/import/start); the original import leaves them 0.
        foreach (['imported', 'skipped', 'failed', 'created', 'updated'] as $outcome) {
            $progress[$outcome] = (int) ($progress[$outcome] ?? Cache::get($progressKey . '_' . $outcome, 0));
        }
        $progress['errors'] = Cache::get($progressKey . '_errors', []);
        $progress['warnings'] = Cache::get($progressKey . '_warnings', []);

        // Staff action log once per import, when the dashboard sees it finished
        // (the import runs in a queue worker without the staff user / tenant context).
        if (in_array($progress['status'] ?? null, ['completed', 'completed_with_errors', 'failed'], true)
            && Cache::add($progressKey . '_staff_logged', true, 7200)) {
            $imported = (int) $progress['imported'];
            $failed = (int) $progress['failed'] + (int) $progress['skipped'];
            \App\Services\StoreLogService::staffAction(
                'Imported ' . $imported . ' ' . ($imported === 1 ? 'product' : 'products')
                    . ($failed > 0 ? ' (' . $failed . ' ' . ($failed === 1 ? 'row' : 'rows') . ' not imported)' : ''),
                'product_import',
                'Product',
                null,
                null,
                ['imported' => $imported, 'failed' => (int) $progress['failed'], 'skipped' => (int) $progress['skipped'], 'total' => (int) $progress['total'], 'status' => $progress['status']]
            );
        }

        return response()->json($progress);
    }

    /**
     * Cancel an ongoing import
     */
    public function cancelImport(Request $request)
    {
        // progressKey (import wizard) or progress_key (original contract).
        $progressKey = $request->input('progressKey', $request->input('progress_key'));

        if (!$progressKey) {
            return response()->json(['error' => 'Progress key is required.'], 400);
        }
        if (!self::isOwnImportProgressKey($progressKey)) {
            return response()->json(['error' => 'Progress not found.'], 404);
        }

        // Set cancel flag
        Cache::put($progressKey . "_cancel", true, 7200);

        // Staff action log once per import (repeat cancel clicks are not logged again).
        if (Cache::add($progressKey . '_staff_cancel_logged', true, 7200)) {
            $importedSoFar = (int) Cache::get($progressKey . '_count', 0);
            \App\Services\StoreLogService::staffAction(
                'Product import cancelled (' . $importedSoFar . ' '
                    . ($importedSoFar === 1 ? 'product' : 'products') . ' imported before cancel)',
                'product_import_cancel',
                'Product',
                null,
                null,
                ['imported' => $importedSoFar, 'total' => (int) Cache::get($progressKey . '_total', 0)]
            );
        }

        return response()->json([
            'status' => 'cancel_requested'
        ]);
    }





    /**
     * Parse custom fields for ProductImport
     */
    private function parseCustomFields($fieldString)
    {
        if (!$fieldString) return [];

        // Try JSON first
        $decoded = json_decode($fieldString, true);
        if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
            return collect($decoded)->mapWithKeys(function ($value, $key) {
                return [
                    trim(str_replace('"', '', $key)) => trim(str_replace('"', '', $value))
                ];
            })->toArray();
        }

        // Fallback to key=value;key2=value2 format
        $fields = [];
        $pairs = explode(';', $fieldString);
        foreach ($pairs as $pair) {
            if (strpos($pair, '=') !== false) {
                [$key, $value] = explode('=', trim($pair), 2);
                $fields[trim($key)] = trim($value);
            }
        }
        return $fields;
    }
    // public function exportCSV(Request $request)
    // {
    //     try {
    //         $storeId = current_store_id();

    //         if (!$storeId) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Store not selected or token invalid.'
    //             ], 400);
    //         }

    //         // Optional: product_ids array se specific products export karo
    //         $productIds = $request->input('product_ids', []); // array of IDs

    //         $query = Product::where('store_id', $storeId);

    //         if (!empty($productIds) && is_array($productIds)) {
    //             $productIds = array_filter(array_map('intval', $productIds)); // clean IDs
    //             $query->whereIn('id', $productIds);
    //         }

    //         $total = $query->count();

    //         if ($total === 0) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => empty($productIds)
    //                     ? 'No products found to export.'
    //                     : 'No products found for the given IDs.'
    //             ], 404);
    //         }

    //         return response()->streamDownload(function () use ($storeId, $productIds) {
    //             set_time_limit(0);
    //             ini_set('memory_limit', '512M');
    //             \DB::disableQueryLog();

    //             $exporter = new \App\Exports\ProductExport($storeId);
    //             $handle   = fopen('php://output', 'w');

    //             fputcsv($handle, $exporter->headings());

    //             $exportQuery = Product::query()
    //                 ->select([
    //                     'id',
    //                     'store_id',
    //                     'brand_id',
    //                     'name',
    //                     'sku',
    //                     'price',
    //                     'cost_price',
    //                     'sale_price',
    //                     'fixed_shipping_cost',
    //                     'free_shipping',
    //                     'allow_purchase',
    //                     'visible_on_storefront',
    //                     'track_inventory',
    //                     'current_stock',
    //                     'low_stock',
    //                     'product_type',
    //                     'item_type',
    //                     'condition',
    //                     'tax_class',
    //                     'tax_provider_code',
    //                     'dimensions',
    //                     'custom_fields',
    //                     'created_at',
    //                     'updated_at',
    //                 ])
    //                 ->with([
    //                     'brand:id,name',
    //                     'categories:id,name,parent_id',
    //                     'categories.parent:id,name,parent_id',
    //                     'content:id,product_id,description,warranty,availability_text',
    //                     'seo:id,product_id,page_title,product_url,meta_description,meta_keywords,redirect_old_url',
    //                     'images:id,product_id,path,url,is_primary',
    //                 ])
    //                 ->where('store_id', $storeId)
    //                 ->orderBy('id');

    //             // Sirf selected IDs pe filter
    //             if (!empty($productIds) && is_array($productIds)) {
    //                 $exportQuery->whereIn('id', $productIds);
    //             }

    //             $exportQuery->chunkById(100, function ($products) use ($handle, $exporter) {
    //                 foreach ($products as $product) {
    //                     fputcsv($handle, $exporter->map($product));
    //                 }

    //                 unset($products);

    //                 if (ob_get_level() > 0) {
    //                     ob_flush();
    //                 }
    //                 flush();
    //             });

    //             fclose($handle);
    //         }, 'products.csv', [
    //             'Content-Type' => 'text/csv',
    //             'total-rows' => $total,
    //             'Access-Control-Expose-Headers' => 'total-rows',
    //         ]);
    //     } catch (\Throwable $e) {
    //         \Log::error('Export CSV Error: ' . $e->getMessage(), [
    //             'file' => $e->getFile(),
    //             'line' => $e->getLine(),
    //         ]);

    //         return response()->json([
    //             'status'  => false,
    //             'message' => 'Export failed: ' . $e->getMessage(),
    //             'line'    => $e->getLine(),
    //             'file'    => $e->getFile(),
    //         ], 500);
    //     }
    // }

    public function exportCSV(Request $request)
    {
        $storeId = null;
        $productIds = [];
        $filePath = null;
        $handle = null;

        try {
            $storeId = current_store_id();

            if (!$storeId) {
                return response()->json([
                    'status' => false,
                    'message' => 'Store not selected or token invalid.',
                ], 400);
            }

            $productIds = $request->input('product_ids', []);

            if (!is_array($productIds)) {
                return response()->json([
                    'status' => false,
                    'message' => 'product_ids must be an array.',
                ], 422);
            }

            $productIds = array_values(array_unique(
                array_filter(
                    array_map('intval', $productIds),
                    fn($id) => $id > 0
                )
            ));

            $query = Product::catalog()->where('store_id', $storeId);

            if (!empty($productIds)) {
                $query->whereIn('id', $productIds);
            }

            $total = $query->count();

            if ($total === 0) {
                return response()->json([
                    'status' => false,
                    'message' => empty($productIds)
                        ? 'No products found to export.'
                        : 'No products found for the given IDs.',
                ], 404);
            }

            set_time_limit(0);
            ini_set('memory_limit', '512M');
            \DB::disableQueryLog();

            // Generate the CSV while the tenant connection is active.
            $filePath = tempnam(sys_get_temp_dir(), 'products_export_');

            if ($filePath === false) {
                throw new \RuntimeException(
                    'Unable to create temporary export file.'
                );
            }

            $handle = fopen($filePath, 'wb');

            if ($handle === false) {
                throw new \RuntimeException(
                    'Unable to open temporary export file.'
                );
            }

            $exporter = new \App\Exports\ProductExport($storeId);

            fputcsv($handle, $exporter->headings());

            $exportQuery = Product::catalog()
                ->select([
                    'id',
                    'store_id',
                    'brand_id',
                    'name',
                    'sku',
                    'price',
                    'cost_price',
                    'sale_price',
                    'fixed_shipping_cost',
                    'free_shipping',
                    'allow_purchase',
                    'visible_on_storefront',
                    'track_inventory',
                    'current_stock',
                    ...\App\Services\StockPolicy::productColumns(),
                    ...\App\Support\CatalogFeatures::productColumns(),
                    'low_stock',
                    'product_type',
                    'item_type',
                    'condition',
                    'tax_class',
                    'tax_provider_code',
                    'dimensions',
                    'custom_fields',
                    'created_at',
                    'updated_at',
                ])
                ->with([
                    'brand:id,name',
                    'categories:id,name,parent_id',
                    'categories.parent:id,name,parent_id',
                    'content:id,product_id,description,warranty,availability_text',
                    'seo:id,product_id,page_title,product_url,meta_description,meta_keywords,redirect_old_url',
                    'images:id,product_id,path,url,is_primary',
                ])
                ->where('store_id', $storeId)
                ->orderBy('id');

            if (!empty($productIds)) {
                $exportQuery->whereIn('id', $productIds);
            }

            $exportQuery->chunkById(100, function ($products) use (
                $handle,
                $exporter
            ) {
                foreach ($products as $product) {
                    fputcsv($handle, \App\Support\CsvSafe::row($exporter->map($product)));
                }

                unset($products);
            });

            if (!fclose($handle)) {
                $handle = null;

                throw new \RuntimeException(
                    'Unable to finish writing the CSV file.'
                );
            }

            $handle = null;

            // Staff action log (BigCommerce: "Export data downloaded for Products").
            \App\Services\StoreLogService::staffAction(
                'Export data downloaded for Products',
                'product_export',
                'Product',
                null,
                null,
                ['exported' => $total, 'selectedOnly' => !empty($productIds)]
            );

            // All database queries have finished before this response returns.
            return response()
                ->download($filePath, 'products.csv', [
                    'Content-Type' => 'text/csv; charset=UTF-8',
                    'Cache-Control' => 'no-store, no-cache, must-revalidate',
                    'Pragma' => 'no-cache',
                    'X-Total-Rows' => (string) $total,
                    'Access-Control-Expose-Headers' => 'X-Total-Rows',
                ])
                ->deleteFileAfterSend(true);
        } catch (\Throwable $e) {
            if (is_resource($handle)) {
                fclose($handle);
            }

            if (is_string($filePath) && is_file($filePath)) {
                @unlink($filePath);
            }

            \Log::error('Product CSV export failed', [
                'store_id' => $storeId,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            report($e);

            return response()->json([
                'status' => false,
                'message' => 'Failed to export products.',
            ], 500);
        }
    }

    public function destroyProductCategories(Request $request)
    {
        try {
            $storeId = current_store_id();

            if (!$storeId) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Store not found or unauthorized.',
                ], 403);
            }

            $request->validate([
                'productIds'    => 'required|array|min:1',
                'productIds.*'  => 'integer',
                'categoryIds'   => 'required|array|min:1',
                'categoryIds.*' => 'integer',
            ]);

            $productIds  = array_values(array_unique(array_filter($request->productIds)));
            $categoryIds = $request->categoryIds;

            $products = Product::where('store_id', $storeId)
                ->whereIn('id', $productIds)
                ->get();

            if ($products->isEmpty()) {
                return response()->json([
                    'status'  => false,
                    'message' => "Product ID categories not found in store_id {$storeId}.",
                ], 404);
            }

            $toDetachAll = [];

            foreach ($products as $product) {
                $attachedIds = $product->categories()->pluck('categories.id')->toArray();
                $toDetach    = array_values(array_intersect($attachedIds, $categoryIds));

                if (empty($toDetach)) {
                    continue;
                }

                $product->categories()->detach($toDetach);
                $toDetachAll = array_merge($toDetachAll, $toDetach);

                if (!empty($product->category_id) && in_array((int) $product->category_id, $toDetach, true)) {
                    $newPrimary = $product->categories()->pluck('categories.id')->first();
                    $product->update(['category_id' => $newPrimary]);
                }
            }

            $toDetachAll = array_values(array_unique($toDetachAll));

            if (empty($toDetachAll)) {
                return response()->json([
                    'status'  => false,
                    'message' => 'No matching categories to detach.',
                ], 422);
            }

            return response()->json([
                'status'     => true,
                'message'    => 'Categories detached from product.',
                'deletedIds' => $toDetachAll,
                'data'       => new ProductResource(
                    $products->first()->fresh(['categories', 'brand', 'images', 'content', 'seo'])
                ),
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json(['errors' => $e->errors()], 422);
        } catch (\Exception $e) {
            return response()->json([
                'status'  => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    /** The storefront address of the requesting store, saved on its redirects. */
    private function storefrontUrl(): ?string
    {
        $url = rtrim(trim((string) optional(current_store_registry())->base_url), '/');

        return $url === '' ? null : (preg_match('#^https?://#i', $url) ? $url : 'https://' . $url);
    }

    /**
     * "This product cannot be purchased" always turns purchases off. Otherwise
     * the sent value counts; without one, making the product available again
     * turns purchases on and any other save keeps the current value.
     */
    private function allowPurchase(array $data, ?Product $product): bool
    {
        $status = strtolower((string) (array_key_exists('purchasabilityStatus', $data)
            ? $data['purchasabilityStatus']
            : $product?->purchasability_status));
        if ($status === 'notavailable') {
            return false;
        }
        if (isset($data['allowPurchase'])) {
            return filter_var($data['allowPurchase'], FILTER_VALIDATE_BOOLEAN);
        }
        if (!$product || strtolower((string) $product->purchasability_status) === 'notavailable') {
            return true;
        }

        return (bool) ($product->allow_purchase ?? true);
    }

    /** A SKU belongs to one product or variant of the store. */
    private function uniqueSku(int $storeId, ?Product $product = null): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail) use ($storeId, $product): void {
            $isTaken = Product::withVariants()->where('store_id', $storeId)->where('sku', $value)
                ->when($product, fn ($query) => $query->whereKeyNot($product->id))
                ->where(fn ($match) => $match->whereNull('item_type')->orWhere('item_type', '!=', Product::ITEM_TYPE_CUSTOM)
                )
                ->get(['id', 'item_type', 'allow_purchase', 'visible_on_storefront'])
                // A variant kept only for its old orders frees its SKU.
                ->contains(fn ($row) => $row->item_type !== Product::ITEM_TYPE_VARIANT || $row->variant()->exists());
            if ($isTaken) {
                $fail('The sku has already been taken.');
            }
        };
    }

    /** Manual related products and pre-order fields. */
    private function catalogFeatureRules(int $storeId, ?Product $product = null, string $prefix = ''): array
    {
        return [
            // Shown when "relatedProducts" (find them automatically) is off, in this order.
            $prefix . 'relatedProductIds'   => 'sometimes|nullable|array|max:100',
            $prefix . 'relatedProductIds.*' => ['integer', function (string $attribute, mixed $value, \Closure $fail) use ($storeId, $product): void {
                if (($product && (int) $value === (int) $product->id) || !Product::catalog()->catalogRows()->where('store_id', $storeId)->whereKey($value)->exists()) {
                    $fail('A related product must be another product of this store.');
                }
            }],
            $prefix . 'releaseDate'             => 'sometimes|nullable|date_format:Y-m-d',
            $prefix . 'preOrderMessage'         => 'sometimes|nullable|string|max:255',
            $prefix . 'removePreOrderOnRelease' => 'sometimes|nullable|boolean',
        ];
    }

    /** Only the fields sent, and only once the tenant has their columns. */
    private function catalogFeatureColumns(array $fields): array
    {
        if (!\App\Support\CatalogFeatures::ready()) {
            return [];
        }
        $columns = \App\Support\ApiCase::toColumns($fields, [
            'relatedProductIds' => 'related_product_ids', 'releaseDate' => 'release_date',
            'preOrderMessage' => 'pre_order_message', 'removePreOrderOnRelease' => 'remove_pre_order_on_release',
        ]);
        if (isset($columns['related_product_ids'])) {
            $columns['related_product_ids'] = array_values(array_unique(array_map('intval', $columns['related_product_ids'])));
        }
        if (array_key_exists('remove_pre_order_on_release', $columns)) {
            $columns['remove_pre_order_on_release'] = (bool) $columns['remove_pre_order_on_release'];
        }

        return $columns;
    }

    /** "/a", "a" and "/a/" are the same product URL. */
    private static function productUrlVariants(string $url): array
    {
        $path = trim($url, '/');

        return ['/' . $path, '/' . $path . '/', $path, $path . '/'];
    }

    /** Another product of the store already uses the URL. The product's own, unchanged URL is never refused. */
    private function uniqueProductUrl(int $storeId, ?Product $product = null): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail) use ($storeId, $product) {
            $variants = self::productUrlVariants((string) $value);
            if (trim((string) $value, '/') === '' || ($product && in_array((string) $product->seo?->product_url, $variants, true))) {
                return;
            }
            $used = ProductSeo::where('store_id', $storeId)->whereIn('product_url', $variants)
                ->when($product, fn ($query) => $query->where('product_id', '!=', $product->id))->exists();
            if ($used) {
                $fail('Another product already uses this URL.');
            }
        };
    }

    /** Bulk edit: URLs already used by a product outside the request, or twice inside it. */
    private function validateBulkUrls(array $products, int $storeId): void
    {
        $errors = [];
        $seen = [];
        foreach ($products as $index => $item) {
            $url = $item['fields']['productUrl'] ?? null;
            if (!is_string($url) || trim($url, '/') === '') {
                continue;
            }
            $ids = array_map('intval', (array) $item['id']);
            $key = mb_strtolower(trim($url, '/'));
            $current = Product::with('seo')->where('store_id', $storeId)->find($ids[0] ?? 0);
            $message = null;
            $this->uniqueProductUrl($storeId, $current)('productUrl', $url, function (string $error) use (&$message) {
                $message = $error;
            });
            if ($message === null && (isset($seen[$key]) || count($ids) > 1)) {
                $message = 'Another product already uses this URL.';
            }
            $seen[$key] = true;
            if ($message !== null) {
                $errors["products.{$index}.fields.productUrl"] = [$message];
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** An uploaded product image, checked by its content: an SVG renamed to .png is refused. */
    private function productImageFile(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail) {
            if ($value instanceof \Illuminate\Http\UploadedFile
                && validator(['file' => $value], ['file' => 'file|mimes:jpg,jpeg,png,webp,gif|max:5120'])->fails()) {
                $fail('Product images must be JPG, PNG, WEBP or GIF files of at most 5 MB.');
            }
        };
    }

    /** A product with images always has exactly one thumbnail: the first image when none was chosen. */
    private function ensureThumbnail(Product $product): void
    {
        $images = $product->images()->orderBy('id')->get(['id', 'is_primary']);
        $primary = $images->where('is_primary', 1);
        if ($images->isEmpty() || $primary->count() === 1) {
            return;
        }
        $thumbnail = $primary->first() ?? $images->first();
        ProductImage::where('product_id', $product->id)->update(['is_primary' => 0]);
        ProductImage::where('id', $thumbnail->id)->update(['is_primary' => 1]);
    }

    private function processImagesFromAdd($product, $images, $storeId, $productName = null)
    {
        if (empty($images)) return;

        $existingImages = $product->images;
        $existingPaths = $existingImages->pluck('path')->toArray();

        $keepPaths = [];

        foreach ($images as $img) {

            $path = null;

            // ---------------- ✅ EXISTING IMAGE (IMPORTANT FIX)
            if (!empty($img['url'])) {

                $parsedPath = ltrim(parse_url($img['url'], PHP_URL_PATH), '/');

                if (in_array($parsedPath, $existingPaths)) {
                    $path = $parsedPath; // keep existing
                }
            }

            // ---------------- ✅ FILE IMAGE
            if (!$path && !empty($img['file']) && $img['file'] instanceof \Illuminate\Http\UploadedFile) {

                $file = $img['file'];

                $name = Str::slug(
                    pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME)
                );

                // Extension from the validated content, not the client filename.
                $extension = \App\Services\SafeImageFetcher::extensionFor($file->extension(), (string) $file->getMimeType());
                $fileName = $name . '-' . time() . '.' . $extension;

                $legacyStoreId = current_legacy_store_id();
                if (!$legacyStoreId) {
                    return response()->json(['status' => false, 'message' => 'Store storage identity is unavailable.'], 422);
                }
                $path = app(\App\Services\StoreScopedMedia::class)->putFile(
                    $file, 'product_images', $legacyStoreId, (int) $product->id
                );
                $uploadedMediaKeys[] = $path;
            }

            // ---------------- ✅ NEW URL (download only if NOT existing)
            elseif (!$path && !empty($img['url'])) {

                try {
                    // ECOMAPI-13: SSRF-safe fetch (public hosts only).
                    $fetched = app(\App\Services\SafeImageFetcher::class)->fetch((string) $img['url'], 10);
                    if ($fetched === null) continue;

                    $originalName = pathinfo(
                        (string) parse_url($img['url'], PHP_URL_PATH),
                        PATHINFO_FILENAME
                    );

                    $extension = \App\Services\SafeImageFetcher::extensionFor(
                        pathinfo((string) parse_url($img['url'], PHP_URL_PATH), PATHINFO_EXTENSION),
                        $fetched['contentType']
                    );

                    $fileName = (Str::slug($originalName) ?: 'image') . '-' . time() . '.' . $extension;

                    // Store-scoped key: product IDs repeat across stores.
                    $legacyStoreId = current_legacy_store_id();
                    if (!$legacyStoreId) {
                        return response()->json(['status' => false, 'message' => 'Store storage identity is unavailable.'], 422);
                    }
                    $path = app(\App\Services\StoreScopedMedia::class)->put(
                        $fetched['body'], 'product_images', $legacyStoreId, (int) $product->id,
                        $fileName, ['ContentType' => $fetched['contentType']]
                    );
                    $uploadedMediaKeys[] = $path;
                } catch (\Exception $e) {
                    continue;
                }
            }

            if (!$path) continue;

            $keepPaths[] = $path;

            ProductImage::updateOrCreate(
                [
                    'product_id' => $product->id,
                    'path' => $path
                ],
                [
                    'store_id'   => $storeId,
                    'is_primary' => !empty($img['isPrimary']) ? 1 : 0,
                    'alt_text'   => $img['description'] ?? $productName ?? null,
                ]
            );
        }

        // ---------------- ❌ DELETE ONLY REMOVED IMAGES
        $toDelete = array_diff($existingPaths, $keepPaths);

        foreach ($toDelete as $oldPath) {
            foreach ($product->images()->where('path', $oldPath)->get() as $oldImage) {
                $oldImage->delete();
            }
        }
    }
}
