<?php

namespace App\Services;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\WebPage;
use Illuminate\Support\Str;

/**
 * Builds storefront URLs for products, categories and web pages from the
 * store's URL Settings (BigCommerce-style "URL Structure").
 *
 * Custom formats are stored without "%" (e.g. "/parent/categoryname/"), so the
 * known placeholder words are replaced wherever they appear as a whole word.
 * Older rows stored with "%placeholder%" keep working, including the legacy
 * "%title%" / "%id%" placeholders.
 */
class UrlFormatService
{
    /** BigCommerce placeholders per entity (replaced with or without "%"). */
    public const PLACEHOLDERS = [
        'product'  => ['productname', 'productid', 'sku', 'brandname', 'categoryname', 'parent'],
        'category' => ['categoryname', 'categoryid', 'parent'],
        'webpage'  => ['pagename', 'pageid', 'parent'],
    ];

    /** Legacy placeholders, only replaced in the "%placeholder%" form. */
    private const LEGACY_PLACEHOLDERS = [
        'product'  => ['title', 'id', 'category', 'brand'],
        'category' => ['id', 'title'],
        'webpage'  => ['title', 'id'],
    ];

    private const MAX_DEPTH = 10;

    /** Per-instance caches so bulk jobs do not re-query the same rows. */
    private array $categoryCache = [];
    private array $categoryPathCache = [];
    private array $pageCache = [];
    private array $brandCache = [];

    /**
     * "/%parent%/%categoryname%/" -> "/parent/categoryname/" (how it is saved).
     */
    public static function normalizeCustomFormat(?string $format): ?string
    {
        if ($format === null) {
            return null;
        }

        $format = trim(str_replace('%', '', $format));

        return $format === '' ? null : $format;
    }

    // ===================================================================
    // PRODUCT
    // ===================================================================

    public function productUrl(Product $product, string $formatType, ?string $customFormat = null): string
    {
        $name = $this->slug($product->name) ?: 'product-' . $product->id;

        switch ($formatType) {
            case 'seo_optimized_long':
                return '/products/' . $name . '.html';
            case 'seo_optimized_category':
                $categoryPath = $this->productCategoryPath($product);
                return $this->normalizePath('/' . ($categoryPath ?: 'uncategorized') . '/' . $name . '/');
            case 'custom':
                if (!$customFormat) {
                    return '/' . $name . '/';
                }
                // Look up category / brand only when the format actually uses them.
                $categoryPath = preg_match('/category|parent/i', $customFormat)
                    ? $this->productCategoryPath($product)
                    : '';
                $segments = $categoryPath === '' ? [] : explode('/', $categoryPath);
                $categoryName = $segments ? array_pop($segments) : '';
                $brandName = preg_match('/brand/i', $customFormat)
                    ? $this->slug($this->brandName($product))
                    : '';

                return $this->normalizePath($this->replacePlaceholders('product', $customFormat, [
                    'productname'  => $name,
                    'productid'    => (string) $product->id,
                    'sku'          => $this->slug($product->sku),
                    'brandname'    => $brandName,
                    'categoryname' => $categoryName,
                    'parent'       => implode('/', $segments),
                    // legacy
                    'title'        => $name,
                    'id'           => (string) $product->id,
                    'category'     => $categoryName,
                    'brand'        => $brandName,
                ]));
            case 'seo_optimized_short':
            default:
                return '/' . $name . '/';
        }
    }

    /** URLs the system itself would generate for the product (used to detect customized URLs). */
    public function standardProductUrls(Product $product, string $formatType, ?string $customFormat): array
    {
        return array_unique([
            $this->productUrl($product, 'seo_optimized_short'),
            $this->productUrl($product, 'seo_optimized_long'),
            $this->productUrl($product, 'seo_optimized_category'),
            $this->productUrl($product, $formatType, $customFormat),
        ]);
    }

    // ===================================================================
    // CATEGORY
    // ===================================================================

    public function categoryUrl(Category $category, string $formatType, ?string $customFormat = null): string
    {
        $name = $this->categorySegment($category);

        switch ($formatType) {
            case 'seo_optimized_long':
                return '/categories/' . $name . '.html';
            case 'custom':
                if (!$customFormat) {
                    return '/' . $name . '/';
                }

                return $this->normalizePath($this->replacePlaceholders('category', $customFormat, [
                    'categoryname' => $name,
                    'categoryid'   => (string) $category->id,
                    'parent'       => $this->categoryPath($category->parent_id),
                    // legacy
                    'id'           => (string) $category->id,
                    'title'        => $name,
                ]));
            case 'seo_optimized_short':
            default:
                return '/' . $name . '/';
        }
    }

    public function standardCategoryUrls(Category $category, string $formatType, ?string $customFormat): array
    {
        return array_unique([
            $this->categoryUrl($category, 'seo_optimized_short'),
            $this->categoryUrl($category, 'seo_optimized_long'),
            $this->categoryUrl($category, $formatType, $customFormat),
        ]);
    }

    // ===================================================================
    // WEB PAGE
    // ===================================================================

    public function webpageUrl(WebPage $page, string $formatType, ?string $customFormat = null): string
    {
        $name = $this->slug($page->page_name) ?: 'page-' . $page->id;

        switch ($formatType) {
            case 'seo_optimized_long':
                return '/pages/' . $name . '.html';
            case 'custom':
                if (!$customFormat) {
                    return '/' . $name . '/';
                }

                return $this->normalizePath($this->replacePlaceholders('webpage', $customFormat, [
                    'pagename' => $name,
                    'pageid'   => (string) $page->id,
                    'parent'   => $this->pageParentPath($page),
                    // legacy
                    'title'    => $name,
                    'id'       => (string) $page->id,
                ]));
            case 'seo_optimized_short':
            default:
                return '/' . $name . '/';
        }
    }

    public function standardWebpageUrls(WebPage $page, string $formatType, ?string $customFormat): array
    {
        return array_unique([
            $this->webpageUrl($page, 'seo_optimized_short'),
            $this->webpageUrl($page, 'seo_optimized_long'),
            $this->webpageUrl($page, $formatType, $customFormat),
        ]);
    }

    // ===================================================================
    // HELPERS
    // ===================================================================

    /** Compare two storefront paths ignoring leading/trailing slashes and case. */
    public static function samePath(?string $a, ?string $b): bool
    {
        return strtolower(trim((string) $a, '/')) === strtolower(trim((string) $b, '/'));
    }

    public static function inPaths(?string $path, array $paths): bool
    {
        foreach ($paths as $candidate) {
            if (self::samePath($path, $candidate)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns $url, or "$url-2", "$url-3"... (suffix before trailing slash / extension)
     * until $isTaken returns false.
     */
    public static function makeUnique(string $url, callable $isTaken): string
    {
        if (!$isTaken($url)) {
            return $url;
        }

        $trailing = str_ends_with($url, '/') ? '/' : '';
        $base = rtrim($url, '/');
        $ext = '';
        $lastSegment = basename($base);
        if (preg_match('/(\.[a-z0-9]+)$/i', $lastSegment, $m)) {
            $ext = $m[1];
            $base = substr($base, 0, -strlen($ext));
        }

        for ($i = 2; $i < 1000; $i++) {
            $candidate = $base . '-' . $i . $ext . $trailing;
            if (!$isTaken($candidate)) {
                return $candidate;
            }
        }

        return $base . '-' . Str::lower(Str::random(6)) . $ext . $trailing;
    }

    /**
     * Single pass so a replaced value (e.g. a product called "Parent Guide")
     * is never scanned again for placeholders.
     */
    private function replacePlaceholders(string $entity, string $format, array $values): string
    {
        $bc = array_map('preg_quote', self::PLACEHOLDERS[$entity]);
        $all = array_map('preg_quote', array_merge(self::PLACEHOLDERS[$entity], self::LEGACY_PLACEHOLDERS[$entity]));

        // Longest first so e.g. "categoryname" wins over "category".
        usort($bc, fn ($a, $b) => strlen($b) <=> strlen($a));
        usort($all, fn ($a, $b) => strlen($b) <=> strlen($a));

        $pattern = '/%(' . implode('|', $all) . ')%'
            . '|(?<![A-Za-z0-9_])(' . implode('|', $bc) . ')(?![A-Za-z0-9_])/i';

        return preg_replace_callback($pattern, function ($m) use ($values) {
            $key = strtolower(($m[1] ?? '') !== '' ? $m[1] : ($m[2] ?? ''));

            return $values[$key] ?? $m[0];
        }, $format);
    }

    /** Leading "/", no double slashes, trailing "/" unless the last segment has an extension. */
    private function normalizePath(string $url): string
    {
        $url = '/' . trim(preg_replace('#/+#', '/', $url), '/');

        if ($url === '/') {
            return $url;
        }

        if (!preg_match('/\.[a-z0-9]+$/i', basename($url))) {
            $url .= '/';
        }

        return $url;
    }

    private function slug(?string $value): string
    {
        return Str::slug((string) $value);
    }

    /** Category URL segment: its slug when it is a plain slug, else slug of the name. */
    private function categorySegment(Category $category): string
    {
        $slug = (string) $category->slug;

        if ($slug !== '' && !str_contains($slug, '/') && !str_contains($slug, '.')) {
            return $this->slug($slug) ?: $this->slug($category->name);
        }

        return $this->slug($category->name) ?: 'category-' . $category->id;
    }

    private function findCategory($id): ?Category
    {
        if (!$id) {
            return null;
        }

        if (!array_key_exists($id, $this->categoryCache)) {
            $this->categoryCache[$id] = Category::find($id);
        }

        return $this->categoryCache[$id];
    }

    /** "grandparent/parent/category" for the given category id ('' when none). */
    private function categoryPath($categoryId): string
    {
        if (!$categoryId) {
            return '';
        }

        if (isset($this->categoryPathCache[$categoryId])) {
            return $this->categoryPathCache[$categoryId];
        }

        $segments = [];
        $seen = [];
        $current = $this->findCategory($categoryId);

        while ($current && count($segments) < self::MAX_DEPTH && !isset($seen[$current->id])) {
            $seen[$current->id] = true;
            array_unshift($segments, $this->categorySegment($current));
            $current = $this->findCategory($current->parent_id);
        }

        return $this->categoryPathCache[$categoryId] = implode('/', $segments);
    }

    private function productCategoryPath(Product $product): string
    {
        $categoryId = $product->category_id;

        if (!$categoryId) {
            $categoryId = $product->categories()->orderBy('categories.id')->value('categories.id');
        }

        return $this->categoryPath($categoryId);
    }

    private function brandName(Product $product): string
    {
        if (!$product->brand_id) {
            return '';
        }

        if (!array_key_exists($product->brand_id, $this->brandCache)) {
            $this->brandCache[$product->brand_id] = Brand::where('id', $product->brand_id)->value('name') ?? '';
        }

        return $this->brandCache[$product->brand_id];
    }

    /**
     * Parent pages path. `parent_page` holds the parent page id (or a page name
     * for older rows); unknown values are ignored.
     */
    private function pageParentPath(WebPage $page): string
    {
        $segments = [];
        $seen = [$page->id => true];
        $parentRef = $page->parent_page;

        while ($parentRef !== null && $parentRef !== '' && $parentRef !== '0' && count($segments) < self::MAX_DEPTH) {
            $parent = $this->findPage($page->store_id, $parentRef);

            if (!$parent || isset($seen[$parent->id])) {
                break;
            }

            $seen[$parent->id] = true;
            array_unshift($segments, $this->slug($parent->page_name) ?: 'page-' . $parent->id);
            $parentRef = $parent->parent_page;
        }

        return implode('/', $segments);
    }

    private function findPage($storeId, $ref): ?WebPage
    {
        $key = $storeId . ':' . $ref;

        if (!array_key_exists($key, $this->pageCache)) {
            $query = WebPage::where('store_id', $storeId);
            $this->pageCache[$key] = is_numeric($ref)
                ? $query->where('id', (int) $ref)->first()
                : $query->where('page_name', $ref)->first();
        }

        return $this->pageCache[$key];
    }
}
