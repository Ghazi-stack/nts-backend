<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Redirect extends Model
{
    protected $connection = 'tenant';

    protected $fillable = [
        'store_id',
        'product_id',
        'entity_id',
        'entity_type',
        'redirect_type',
        'domain',
        'old_url',
        'new_url',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    /** How many redirects in a row are followed (A -> B -> C ...) before stopping. */
    private const MAX_HOPS = 10;

    /**
     * Where the storefront should send a visitor who opens $path.
     *
     * - If $path is the current URL of a product, a visible category or a visible
     *   web page, there is no redirect: an old redirect starting from a URL that is
     *   live again is ignored.
     * - Otherwise active redirects are followed (A -> B -> C) until a live URL or
     *   one without a further redirect, so the final URL is returned instead of a
     *   stale one in the middle.
     * - A chain that comes back to a URL it already visited has no destination:
     *   null, never a URL that sends the browser round the loop again.
     *
     * @return array{newUrl: string, entityType: ?string}|null
     */
    public static function resolveForPath($storeId, string $path): ?array
    {
        if (self::isLiveUrl($storeId, $path)) {
            return null;
        }

        $current = $path;
        $result = null;
        $seen = [];

        for ($hop = 0; $hop < self::MAX_HOPS; $hop++) {
            $key = rtrim($current, '/');
            if (isset($seen[$key])) {
                return null; // loop
            }
            $seen[$key] = true;

            $redirect = self::where('store_id', $storeId)
                ->where('is_active', true)
                ->whereIn('old_url', self::pathVariants($current))
                ->first();

            if (!$redirect || empty($redirect->new_url)) {
                $movedTo = self::movedProductUrl($storeId, $current);
                if ($movedTo !== null) {
                    $result = ['newUrl' => $movedTo, 'entityType' => 'product'];
                }
                break;
            }

            $target = self::dynamicProductTarget($storeId, $redirect) ?? $redirect->new_url;

            $result = ['newUrl' => $target, 'entityType' => $redirect->entity_type];
            $current = $target;

            if (self::isLiveUrl($storeId, $current)) {
                break;
            }
        }

        return $result;
    }

    /**
     * A dynamic redirect to a product always follows that product's current URL,
     * so it keeps working after the product URL changes. Null when not a dynamic
     * product redirect or the product has no URL (then the stored new_url is used).
     */
    private static function dynamicProductTarget($storeId, self $redirect): ?string
    {
        if ($redirect->redirect_type !== 'dynamic' || $redirect->entity_type !== 'product') {
            return null;
        }

        $productId = $redirect->entity_id ?: $redirect->product_id;
        if (!$productId) {
            return null;
        }

        $currentUrl = ProductSeo::where('store_id', $storeId)
            ->where('product_id', $productId)
            ->value('product_url');

        return empty($currentUrl) ? null : '/' . ltrim($currentUrl, '/');
    }

    /**
     * $path was a product's URL once: a dynamic redirect was saved to it and the
     * product has moved since. Null when nothing pointed there.
     */
    private static function movedProductUrl($storeId, string $path): ?string
    {
        if (trim($path, '/') === '') {
            return null;
        }
        $redirect = self::where('store_id', $storeId)->where('is_active', true)
            ->where('redirect_type', 'dynamic')->where('entity_type', 'product')
            ->whereIn('new_url', self::pathVariants($path))->orderByDesc('id')->first();
        $currentUrl = $redirect ? self::dynamicProductTarget($storeId, $redirect) : null;

        return $currentUrl !== null && !in_array($currentUrl, self::pathVariants($path), true) ? $currentUrl : null;
    }

    /** The current URL of a product, a visible category or a visible web page. */
    private static function isLiveUrl($storeId, string $path): bool
    {
        $variants = self::pathVariants($path);
        $slugs = array_values(array_unique(array_merge($variants, array_map(fn ($variant) => ltrim($variant, '/'), $variants))));
        if (trim($path, '/') === '') {
            return false;
        }

        return ProductSeo::where('store_id', $storeId)->whereIn('product_url', $variants)->exists()
            || Category::where('store_id', $storeId)->where('is_visible', true)->whereIn('slug', $slugs)->exists()
            || WebPage::where('store_id', $storeId)->where('is_page_visible', true)
                ->where(fn ($query) => $query->whereIn('slugWithUrl', $slugs)->orWhereIn('page_url', $slugs))->exists();
    }

    /**
     * Why a redirect from $oldUrl to $newUrl cannot be saved: it points to
     * itself, or the active redirects behind $newUrl lead back to $oldUrl.
     * Null when it is fine. $ignoreId is the redirect being edited.
     */
    public static function loopError($storeId, string $oldUrl, ?string $newUrl, ?int $ignoreId = null): ?string
    {
        $normalize = function (string $url): string {
            $path = explode('#', explode('?', trim($url))[0])[0];

            return mb_strtolower('/' . trim($path, '/'));
        };
        $start = $normalize($oldUrl);
        $current = trim((string) $newUrl);
        if ($current === '') {
            return null;
        }
        if ($normalize($current) === $start) {
            return 'A redirect cannot point to its own Old URL.';
        }

        $seen = [];
        while (!isset($seen[$normalize($current)])) {
            $seen[$normalize($current)] = true;
            $next = self::where('store_id', $storeId)
                ->where('is_active', true)
                ->when($ignoreId, fn ($query) => $query->where('id', '!=', $ignoreId))
                ->whereIn('old_url', self::pathVariants($current))
                ->first();
            if (!$next || empty($next->new_url)) {
                return null;
            }
            $current = self::dynamicProductTarget($storeId, $next) ?? (string) $next->new_url;
            if ($normalize($current) === $start) {
                return 'This redirect would create a loop: the New URL already redirects back to the Old URL.';
            }
        }

        return null;
    }

    /**
     * "Redirect old URL" of a product: visitors of $oldUrl go to the product's
     * current URL, whatever it becomes later. The redirect that started from
     * the product's new URL, if any, is no longer needed.
     */
    public static function fromOldProductUrl($storeId, int $productId, ?string $oldUrl, ?string $newUrl, ?string $domain = null): ?self
    {
        $old = '/' . ltrim(trim((string) $oldUrl), '/');
        $new = '/' . ltrim(trim((string) $newUrl), '/');
        if ($old === '/' || $new === '/' || mb_strtolower(rtrim($old, '/')) === mb_strtolower(rtrim($new, '/'))) {
            return null;
        }

        // Back to an earlier URL: its own redirect would only loop.
        self::where('store_id', $storeId)->where('entity_type', 'product')->where('entity_id', $productId)
            ->whereIn('old_url', self::pathVariants($new))->delete();

        $redirect = self::where('store_id', $storeId)->whereIn('old_url', self::pathVariants($old))->first()
            ?? new self(['store_id' => $storeId, 'old_url' => $old]);
        $redirect->fill([
            'product_id' => $productId, 'entity_id' => $productId, 'entity_type' => 'product',
            'redirect_type' => 'dynamic', 'domain' => $domain ?? $redirect->domain, 'new_url' => $new, 'is_active' => true,
        ])->save();

        return $redirect;
    }

    /** "/a/b/" and "/a/b" are the same page; match both forms. */
    private static function pathVariants(string $path): array
    {
        $clean = rtrim($path, '/');

        return array_values(array_unique([$path, $clean, $clean . '/']));
    }
}
