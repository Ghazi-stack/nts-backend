<?php

namespace App\Services;

use App\Models\Category;
use App\Models\ProductSeo;
use App\Models\UrlSetting;
use App\Models\WebPage;
use Illuminate\Support\Str;

/** Web page URLs made from the store's URL Structure setting. */
class WebPageUrl
{
    /**
     * A free URL for a page: "/about-us/", then "/about-us-2/" when a page,
     * product or category already uses it.
     */
    public function generate(int|string $storeId, string $pageName, int|string|null $parentPage = null, ?int $pageId = null): string
    {
        $setting = UrlSetting::where('store_id', $storeId)->where('entity_type', 'webpage')->first();
        $url = $this->fromFormat($setting?->format_type, $setting?->custom_format, $storeId, $pageName, $parentPage, $pageId);

        $candidate = $url;
        for ($number = 2; $this->taken($storeId, $candidate, $pageId); $number++) {
            $candidate = preg_replace('#(\.[a-z0-9]+|/)?$#i', "-{$number}$1", $url, 1);
        }

        return $candidate;
    }

    public function fromFormat(?string $format, ?string $custom, int|string $storeId, string $pageName, int|string|null $parentPage, ?int $pageId): string
    {
        $slug = Str::slug($pageName) ?: 'page';

        if ($format === 'seo_optimized_long') {
            return "/pages/{$slug}.html";
        }
        if ($format !== 'custom' || empty($custom)) {
            return "/{$slug}/";
        }

        $parent = $parentPage ? WebPage::where('store_id', $storeId)->find($parentPage) : null;
        $url = str_replace(
            ['%pagename%', '%title%', '%parent%', '%id%'],
            [$slug, $slug, $parent ? Str::slug((string) $parent->page_name) : '', (string) $pageId],
            $custom
        );
        // An empty %parent% or %id% leaves "//".
        $url = preg_replace('#/{2,}#', '/', '/' . ltrim($url, '/'));

        return str_ends_with($url, '/') || str_contains($url, '.') ? $url : $url . '/';
    }

    /** The visible page of a storefront path, whatever its letter case or slashes. */
    public function find(int|string $storeId, string $path): ?WebPage
    {
        $path = trim(explode('#', explode('?', $path)[0])[0], '/ ');
        if ($path === '') {
            return null;
        }

        return WebPage::where('store_id', $storeId)->where('is_page_visible', true)
            ->whereIn('slugWithUrl', $this->variants($path))->orderBy('id')->first();
    }

    private function taken(int|string $storeId, string $url, ?int $ignorePageId): bool
    {
        $variants = $this->variants(trim($url, '/'));

        return WebPage::where('store_id', $storeId)->when($ignorePageId, fn ($query) => $query->where('id', '!=', $ignorePageId))
                ->whereIn('slugWithUrl', $variants)->exists()
            || ProductSeo::where('store_id', $storeId)->whereIn('product_url', $variants)->exists()
            || Category::where('store_id', $storeId)->whereIn('slug', $variants)->exists();
    }

    /** @return string[] */
    private function variants(string $path): array
    {
        return [$path, "/{$path}", "{$path}/", "/{$path}/"];
    }
}
