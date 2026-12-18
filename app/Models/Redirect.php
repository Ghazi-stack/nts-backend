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
     * - If $path is a product's current URL (product_seo.product_url), there is no
     *   redirect: an old redirect starting from a URL that is live again is ignored.
     * - Otherwise active redirects are followed (A -> B -> C) until a URL that is a
     *   live product URL or has no further redirect, so the final URL is returned
     *   instead of a stale one in the middle. Loops stop safely.
     *
     * @return array{newUrl: string, entityType: ?string}|null
     */
    public static function resolveForPath($storeId, string $path): ?array
    {
        if (self::isLiveProductUrl($storeId, $path)) {
            return null;
        }

        $current = $path;
        $result = null;
        $seen = [];

        for ($hop = 0; $hop < self::MAX_HOPS; $hop++) {
            $key = rtrim($current, '/');
            if (isset($seen[$key])) {
                break; // loop
            }
            $seen[$key] = true;

            $redirect = self::where('store_id', $storeId)
                ->where('is_active', true)
                ->whereIn('old_url', self::pathVariants($current))
                ->first();

            if (!$redirect || empty($redirect->new_url)) {
                break;
            }

            $target = self::dynamicProductTarget($storeId, $redirect) ?? $redirect->new_url;

            $result = ['newUrl' => $target, 'entityType' => $redirect->entity_type];
            $current = $target;

            if (self::isLiveProductUrl($storeId, $current)) {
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

    private static function isLiveProductUrl($storeId, string $path): bool
    {
        return ProductSeo::where('store_id', $storeId)
            ->whereIn('product_url', self::pathVariants($path))
            ->exists();
    }

    /** "/a/b/" and "/a/b" are the same page; match both forms. */
    private static function pathVariants(string $path): array
    {
        $clean = rtrim($path, '/');

        return array_values(array_unique([$path, $clean, $clean . '/']));
    }
}
