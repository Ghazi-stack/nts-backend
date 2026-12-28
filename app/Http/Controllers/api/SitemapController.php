<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\Category;
use App\Models\Brand;
use App\Models\Store;
use App\Models\WebPage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class SitemapController extends Controller
{
    private const ITEMS_PER_PAGE = 10000;
    private const CACHE_TTL = 3600;

    private function siteUrl(): string
    {
        $storeId = $this->getStoreId();

        // $storeId is the operational store ID (stores.legacy_store_id).
        $store = app(\App\Services\StoreIdentity::class)->storeForStoreId($storeId);

        if (!$store || empty($store->base_url)) {
            throw new \Exception('Store URL not found.');
        }

        return rtrim($store->base_url, '/');
    }

    // ===================== MAIN ENTRY POINT =====================
    public function index(Request $request)
    {
        $type = $request->query('type');
        $page = max(1, (int) $request->query('page', 1));

        if (!$type) {
            return $this->sitemapIndex($request);
        }

        switch ($type) {
            case 'pages':
                return $this->pagesXml($request);
            case 'products':
                return $this->productsXml($request, $page);
            case 'categories':
                return $this->categoriesXml($request, $page);
            case 'brands':
                return $this->brandsXml($request, $page);
            default:
                return $this->sitemapIndex($request);
        }
    }

    // ===================== SITEMAP INDEX =====================
    private function sitemapIndex(Request $request)
    {
        try {
            $storeId = $this->getStoreId();
            if (!$storeId) {
                return $this->xmlError('Store not selected.');
            }

            $siteUrl = $this->siteUrl();

            $cacheKey = "xmlsitemap_index_store_{$storeId}";

            $xml = Cache::remember($cacheKey, self::CACHE_TTL, function () use ($storeId, $siteUrl) {

                $totalProducts = Product::where('store_id', $storeId)
                    ->where('visible_on_storefront', 1)
                    ->count();

                $totalProductPages = (int) ceil($totalProducts / self::ITEMS_PER_PAGE);

                // Get latest updated_at for each type
                $latestPageDate = WebPage::where('store_id', $storeId)->max('updated_at');
                $latestBrandDate = Brand::where('store_id', $storeId)->max('updated_at');
                $latestCategoryDate = Category::where('store_id', $storeId)->max('updated_at');
                $latestProductDate = Product::where('store_id', $storeId)
                    ->where('visible_on_storefront', 1)
                    ->max('updated_at');

                $sitemaps = '';

                // Pages
                $pageLastmod = $latestPageDate ? \Carbon\Carbon::parse($latestPageDate)->toW3cString() : '';
                $pageLastmodTag = $pageLastmod ? "\n    <lastmod>{$pageLastmod}</lastmod>" : '';
                $sitemaps .= "  <sitemap>\n    <loc>{$siteUrl}/xmlsitemap?type=pages&amp;page=1</loc>{$pageLastmodTag}\n  </sitemap>\n";

                // Brands
                $brandLastmod = $latestBrandDate ? \Carbon\Carbon::parse($latestBrandDate)->toW3cString() : '';
                $brandLastmodTag = $brandLastmod ? "\n    <lastmod>{$brandLastmod}</lastmod>" : '';
                $sitemaps .= "  <sitemap>\n    <loc>{$siteUrl}/xmlsitemap?type=brands&amp;page=1</loc>{$brandLastmodTag}\n  </sitemap>\n";

                // Categories
                $categoryLastmod = $latestCategoryDate ? \Carbon\Carbon::parse($latestCategoryDate)->toW3cString() : '';
                $categoryLastmodTag = $categoryLastmod ? "\n    <lastmod>{$categoryLastmod}</lastmod>" : '';
                $sitemaps .= "  <sitemap>\n    <loc>{$siteUrl}/xmlsitemap?type=categories&amp;page=1</loc>{$categoryLastmodTag}\n  </sitemap>\n";

                // Products with pagination
                $productLastmod = $latestProductDate ? \Carbon\Carbon::parse($latestProductDate)->toW3cString() : '';
                $productLastmodTag = $productLastmod ? "\n    <lastmod>{$productLastmod}</lastmod>" : '';
                for ($i = 1; $i <= $totalProductPages; $i++) {
                    $sitemaps .= "  <sitemap>\n    <loc>{$siteUrl}/xmlsitemap?type=products&amp;page={$i}</loc>{$productLastmodTag}\n  </sitemap>\n";
                }

                return '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
                    . '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n"
                    . $sitemaps
                    . '</sitemapindex>';
            });

            return $this->xmlResponse($xml);
        } catch (\Exception $e) {
            Log::error('Sitemap index error: ' . $e->getMessage());
            return $this->xmlError($e->getMessage());
        }
    }

    // ===================== PAGES XML =====================
    public function pagesXml(Request $request)
    {
        try {
            $storeId = $this->getStoreId();
            if (!$storeId) {
                return $this->xmlError('Store not selected.');
            }

            $siteUrl = $this->siteUrl();
            $cacheKey = "xmlsitemap_pages_store_{$storeId}";

            $xml = Cache::remember($cacheKey, self::CACHE_TTL, function () use ($storeId, $siteUrl) {

                $urls = '';

                // Homepage
                $urls .= "  <url>\n    <loc>{$siteUrl}/</loc>\n  </url>\n";

                // Dynamic pages from WebPage table
                $pages = WebPage::where('store_id', $storeId)
                    ->where('is_page_visible', true)
                    ->where('restrict_to_customers_only', false)
                    // A Link page is another site's URL.
                    ->where(fn ($query) => $query->whereNull('link')->orWhere('link', ''))
                    ->select('slugWithUrl', 'page_url', 'created_at', 'updated_at')
                    ->orderBy('id')
                    ->get();

                foreach ($pages as $page) {
                    $pageUrl = trim((string) ($page->slugWithUrl ?: $page->page_url), '/');
                    if ($pageUrl) {
                        $pageLoc = htmlspecialchars($pageUrl, ENT_XML1) . (str_contains(basename($pageUrl), '.') ? '' : '/');
                        $lastmod = ($page->updated_at ?? $page->created_at)?->toW3cString();
                        $lastmodTag = $lastmod ? "\n    <lastmod>{$lastmod}</lastmod>" : '';
                        $urls .= "  <url>\n    <loc>{$siteUrl}/{$pageLoc}</loc>{$lastmodTag}\n  </url>\n";
                    }
                }

                return '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
                    . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n"
                    . $urls
                    . '</urlset>';
            });

            return $this->xmlResponse($xml);
        } catch (\Exception $e) {
            Log::error('Sitemap pages error: ' . $e->getMessage());
            return $this->xmlError($e->getMessage());
        }
    }

    // ===================== PRODUCTS XML =====================
    public function productsXml(Request $request, $page = 1)
    {
        $page = (int) $page;

        try {
            $storeId = $this->getStoreId();
            if (!$storeId) {
                return $this->xmlError('Store not selected.');
            }

            $siteUrl = $this->siteUrl();
            $cacheKey = "xmlsitemap_products_store_{$storeId}_page_{$page}";

            $xml = Cache::remember($cacheKey, self::CACHE_TTL, function () use ($storeId, $page, $siteUrl) {

                $products = Product::where('store_id', $storeId)
                    ->where('visible_on_storefront', 1)
                    ->select('sku', 'name', 'slug', 'created_at', 'updated_at')
                    ->orderBy('id')
                    ->offset(($page - 1) * self::ITEMS_PER_PAGE)
                    ->limit(self::ITEMS_PER_PAGE)
                    ->get();

                $urls = '';
                foreach ($products as $product) {
                    $productUrl = $this->buildProductUrl($product, $storeId, $siteUrl);
                    $lastmod = ($product->updated_at ?? $product->created_at)?->toW3cString();
                    $lastmodTag = $lastmod ? "\n    <lastmod>{$lastmod}</lastmod>" : '';
                    $urls .= "  <url>\n    <loc>{$productUrl}</loc>{$lastmodTag}\n  </url>\n";
                }

                return '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
                    . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n"
                    . $urls
                    . '</urlset>';
            });

            return $this->xmlResponse($xml);
        } catch (\Exception $e) {
            Log::error('Sitemap products error: ' . $e->getMessage());
            return $this->xmlError($e->getMessage());
        }
    }

    // ===================== CATEGORIES XML =====================
    public function categoriesXml(Request $request, $page = 1)
    {
        $page = (int) $page;

        try {
            $storeId = $this->getStoreId();
            if (!$storeId) return $this->xmlError('Store not selected.');

            $siteUrl = $this->siteUrl();
            $cacheKey = "xmlsitemap_categories_store_{$storeId}_page_{$page}";

            $xml = Cache::remember($cacheKey, self::CACHE_TTL, function () use ($storeId, $page, $siteUrl) {

                $categories = Category::where('store_id', $storeId)
                    ->select('id', 'slug', 'parent_id', 'created_at', 'updated_at')
                    ->orderBy('id')
                    ->offset(($page - 1) * self::ITEMS_PER_PAGE)
                    ->limit(self::ITEMS_PER_PAGE)
                    ->get();

                $categoryMap = $categories->keyBy('id');
                $urls = '';

                foreach ($categories as $cat) {
                    $fullSlug = $this->buildCategoryPath($cat, $categoryMap);
                    $lastmod = ($cat->updated_at ?? $cat->created_at)?->toW3cString();
                    $lastmodTag = $lastmod ? "\n    <lastmod>{$lastmod}</lastmod>" : '';
                    $urls .= "  <url>\n    <loc>{$siteUrl}/category/{$fullSlug}/</loc>{$lastmodTag}\n  </url>\n";
                }

                return '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
                    . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n"
                    . $urls
                    . '</urlset>';
            });

            return $this->xmlResponse($xml);
        } catch (\Exception $e) {
            Log::error('Sitemap categories error: ' . $e->getMessage());
            return $this->xmlError($e->getMessage());
        }
    }

    // ===================== BRANDS XML =====================
    public function brandsXml(Request $request, $page = 1)
    {
        $page = (int) $page;

        try {
            $storeId = $this->getStoreId();
            if (!$storeId) return $this->xmlError('Store not selected.');

            $siteUrl = $this->siteUrl();
            $cacheKey = "xmlsitemap_brands_store_{$storeId}_page_{$page}";

            $xml = Cache::remember($cacheKey, self::CACHE_TTL, function () use ($storeId, $page, $siteUrl) {

                $brands = Brand::where('store_id', $storeId)
                    ->select('name', 'created_at', 'updated_at')
                    ->orderBy('name')
                    ->offset(($page - 1) * self::ITEMS_PER_PAGE)
                    ->limit(self::ITEMS_PER_PAGE)
                    ->get()
                    ->unique('name');

                $urls = '';
                foreach ($brands as $brand) {
                    $slug = Str::slug($brand->name);
                    if ($slug) {
                        $lastmod = ($brand->updated_at ?? $brand->created_at)?->toW3cString();
                        $lastmodTag = $lastmod ? "\n    <lastmod>{$lastmod}</lastmod>" : '';
                        $urls .= "  <url>\n    <loc>{$siteUrl}/brand/{$slug}/</loc>{$lastmodTag}\n  </url>\n";
                    }
                }

                return '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
                    . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n"
                    . $urls
                    . '</urlset>';
            });

            return $this->xmlResponse($xml);
        } catch (\Exception $e) {
            Log::error('Sitemap brands error: ' . $e->getMessage());
            return $this->xmlError($e->getMessage());
        }
    }

    // ===================== CLEAR CACHE =====================
    public function clearCache(Request $request)
    {
        try {
            $storeId = $this->getStoreId();

            Cache::forget("xmlsitemap_index_store_{$storeId}");
            Cache::forget("xmlsitemap_pages_store_{$storeId}");
            Cache::forget("xmlsitemap_categories_store_{$storeId}");
            Cache::forget("xmlsitemap_brands_store_{$storeId}");

            for ($i = 1; $i <= 300; $i++) {
                Cache::forget("xmlsitemap_products_store_{$storeId}_page_{$i}");
            }

            return response()->json(['status' => true, 'message' => 'Sitemap cache cleared successfully.']);
        } catch (\Exception $e) {
            return response()->json(['status' => false, 'message' => 'Failed to clear cache.'], 500);
        }
    }

    // ===================== HELPERS =====================
    private function buildProductUrl($product, int $storeId, string $siteUrl): string
    {
        if ($storeId == 10) {
            $slug = $product->slug ?? Str::slug($product->name ?? $product->sku);
            return "{$siteUrl}/{$slug}/";
        } else {
            return "{$siteUrl}/{$product->sku}/";
        }
    }

    private function xmlResponse(string $xml)
    {
        return response($xml, 200, [
            'Content-Type' => 'text/xml; charset=UTF-8',
            'Cache-Control' => 'public, max-age=3600',
        ]);
    }

    private function xmlError(string $message = '')
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<!-- Error: ' . htmlspecialchars($message) . ' -->\n'
            . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"></urlset>';

        return response($xml, 200, ['Content-Type' => 'text/xml; charset=UTF-8']);
    }

    private function getStoreId(): int
    {
        if (function_exists('current_store_id')) {
            $id = current_store_id();
            if ($id) return $id;
        }

        return (int) request()->header('store-id')
            ?: (int) request()->query('store_id')
            ?: 10;
    }

    private function buildCategoryPath($category, $categoryMap, $depth = 0): string
    {
        if ($depth > 5) return $category->slug;

        if ($category->parent_id && isset($categoryMap[$category->parent_id])) {
            $parentPath = $this->buildCategoryPath($categoryMap[$category->parent_id], $categoryMap, $depth + 1);
            return $parentPath . '/' . $category->slug;
        }

        return $category->slug;
    }
}
