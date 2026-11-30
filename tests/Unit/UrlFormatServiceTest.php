<?php

namespace Tests\Unit;

use App\Models\Category;
use App\Models\WebPage;
use App\Services\UrlFormatService;
use PHPUnit\Framework\TestCase;

/**
 * Pure URL-building checks (no database: entities have no parent / category).
 */
class UrlFormatServiceTest extends TestCase
{
    private function category(array $attrs): Category
    {
        $c = new Category();
        $c->forceFill($attrs + ['id' => 7, 'parent_id' => null]);
        return $c;
    }

    private function page(array $attrs): WebPage
    {
        $p = new WebPage();
        $p->forceFill($attrs + ['id' => 3, 'store_id' => 1, 'parent_page' => null]);
        return $p;
    }

    public function test_custom_format_is_saved_without_percent_signs(): void
    {
        $this->assertSame('/parent/categoryname/', UrlFormatService::normalizeCustomFormat('/%parent%/%categoryname%/'));
        $this->assertSame('/hello/pagename/parent', UrlFormatService::normalizeCustomFormat('/hello/%pagename%/%parent%'));
        $this->assertNull(UrlFormatService::normalizeCustomFormat('  '));
        $this->assertNull(UrlFormatService::normalizeCustomFormat(null));
    }

    public function test_category_formats(): void
    {
        $svc = new UrlFormatService();
        $cat = $this->category(['name' => 'Apple iPod', 'slug' => 'apple-ipod']);

        $this->assertSame('/apple-ipod/', $svc->categoryUrl($cat, 'seo_optimized_short'));
        $this->assertSame('/categories/apple-ipod.html', $svc->categoryUrl($cat, 'seo_optimized_long'));
        // Saved (no %) and legacy (%) formats give the same result; empty parent collapses.
        $this->assertSame('/apple-ipod/', $svc->categoryUrl($cat, 'custom', '/parent/categoryname/'));
        $this->assertSame('/apple-ipod/', $svc->categoryUrl($cat, 'custom', '/%parent%/%categoryname%/'));
        $this->assertSame('/shop/7-apple-ipod.html', $svc->categoryUrl($cat, 'custom', '/shop/categoryid-categoryname.html'));
    }

    public function test_corrupted_slug_falls_back_to_name(): void
    {
        $svc = new UrlFormatService();
        $cat = $this->category(['name' => 'Apple iPod', 'slug' => 'categories/apple-ipod.html']);

        $this->assertSame('/categories/apple-ipod.html', $svc->categoryUrl($cat, 'seo_optimized_long'));
    }

    public function test_product_custom_format_with_name_and_sku(): void
    {
        $svc = new UrlFormatService();
        $product = new \App\Models\Product();
        $product->forceFill(['id' => 42, 'name' => 'iPod Nano', 'sku' => 'IPN-001', 'brand_id' => null]);

        // Payload "/%productname%/%sku%/" is saved as "/productname/sku/".
        $saved = UrlFormatService::normalizeCustomFormat('/%productname%/%sku%/');
        $this->assertSame('/productname/sku/', $saved);
        $this->assertSame('/ipod-nano/ipn-001/', $svc->productUrl($product, 'custom', $saved));
        $this->assertSame('/ipod-nano/ipn-001/', $svc->productUrl($product, 'custom', '/%productname%/%sku%/'));
        $this->assertSame('/shop/42-ipod-nano.html', $svc->productUrl($product, 'custom', '/shop/productid-productname.html'));
        $this->assertSame('/ipod-nano/', $svc->productUrl($product, 'seo_optimized_short'));
        $this->assertSame('/products/ipod-nano.html', $svc->productUrl($product, 'seo_optimized_long'));
    }

    public function test_webpage_formats(): void
    {
        $svc = new UrlFormatService();
        $page = $this->page(['page_name' => 'About Us']);

        $this->assertSame('/about-us/', $svc->webpageUrl($page, 'seo_optimized_short'));
        $this->assertSame('/pages/about-us.html', $svc->webpageUrl($page, 'seo_optimized_long'));
        $this->assertSame('/hello/about-us/', $svc->webpageUrl($page, 'custom', '/hello/pagename/parent'));
        $this->assertSame('/hello/about-us/', $svc->webpageUrl($page, 'custom', '/hello/%pagename%/%parent%'));
        $this->assertSame('/about-us/', $svc->webpageUrl($page, 'custom', '/%title%/'));
    }

    public function test_replaced_values_are_not_replaced_again(): void
    {
        $svc = new UrlFormatService();
        $page = $this->page(['page_name' => 'Parent Guide']);

        $this->assertSame('/parent-guide/', $svc->webpageUrl($page, 'custom', '/pagename/'));
    }

    public function test_customized_detection_and_uniqueness(): void
    {
        $svc = new UrlFormatService();
        $cat = $this->category(['name' => 'Apple iPod', 'slug' => 'apple-ipod']);
        $standard = $svc->standardCategoryUrls($cat, 'custom', '/parent/categoryname/');

        $this->assertTrue(UrlFormatService::inPaths('/categories/apple-ipod.html', $standard));
        $this->assertTrue(UrlFormatService::inPaths('apple-ipod', $standard));
        $this->assertFalse(UrlFormatService::inPaths('/my-special-ipods/', $standard));

        $taken = ['/apple-ipod/', '/apple-ipod-2/'];
        $this->assertSame('/apple-ipod-3/', UrlFormatService::makeUnique('/apple-ipod/', fn ($u) => in_array($u, $taken)));
        $this->assertSame('/p/x-2.html', UrlFormatService::makeUnique('/p/x.html', fn ($u) => $u === '/p/x.html'));
    }
}
