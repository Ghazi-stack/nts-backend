<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use App\Models\Product;
use App\Models\ProductSeo;
use App\Models\Redirect;
use App\Models\Category;
use Illuminate\Support\Str;

class BulkCreateProductRedirects implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $timeout = 3300;
    public $tries = 3;
    public $backoff = [60, 300, 900];

    protected $storeId;
    protected $progressKey;
    protected $setting;
    /** Store whose tenant database the job runs against (its registry credentials). */
    protected $storeHash;
    protected $domain;
    protected $redirectType;
    /** true = also update URLs the merchant customized; false = only non-customized URLs. */
    protected $updateAll;

    public function __construct($storeId, $progressKey, $setting, $storeHash = null, $domain = null, $redirectType = 'dynamic', $updateAll = true)
    {
        $this->storeId = $storeId;
        $this->progressKey = $progressKey;
        $this->setting = (object) $setting;
        $this->storeHash = $storeHash;
        $this->domain = $domain;
        $this->redirectType = $redirectType;
        $this->updateAll = (bool) $updateAll;
    }

    /**
     * Runs connected to the store's tenant database with that store's own
     * registry credentials (not the shared login), restored afterwards.
     */
    public function middleware(): array
    {
        if (!$this->storeHash) {
            throw new \RuntimeException('Redirect job has no store context.');
        }

        return [new \App\Jobs\Middleware\RunInTenant($this->storeHash)];
    }

    /** The job stopped: progress shows failed, not processing forever. */
    public function failed(\Throwable $e): void
    {
        $previous = Cache::get($this->progressKey, []);
        Cache::put($this->progressKey, [
            'current' => $previous['current'] ?? 0,
            'total'   => $previous['total'] ?? 0,
            'created' => $previous['created'] ?? 0,
            'status'  => 'failed',
        ], 7200);
    }

    public function handle()
    {
        // Connected to the store's tenant database by middleware() below.

        $created = 0;
        $processed = 0;
        $progressKey = $this->progressKey;
        $total = Cache::get($progressKey)['total'] ?? 0;

        Cache::put($progressKey, [
            'current' => 0,
            'total'   => $total,
            'created' => 0,
            'status'  => 'processing',
        ], 7200);

        Product::on('tenant')
            ->where('store_id', $this->storeId)
            ->orderBy('id')
            ->chunkById(100, function ($products) use (&$created, &$processed, $total, $progressKey) {
                foreach ($products as $product) {
                    // Cancel check
                    if (Cache::get($progressKey . '_cancel')) {
                        Cache::put($progressKey, [
                            'current' => $processed,
                            'total'   => $total,
                            'created' => $created,
                            'status'  => 'cancelled',
                        ], 7200);
                        return false; // Stop chunking
                    }

                    $seo = ProductSeo::on('tenant')
                        ->where('product_id', $product->id)
                        ->where('store_id', $this->storeId)
                        ->first();

                    if (!$seo || empty($seo->product_url)) {
                        $processed++;
                        continue;
                    }

                    $oldUrl = $seo->product_url;

                    // "Update URLs only for products with URLs that I haven't customized"
                    if (!$this->updateAll && $this->isCustomized($product, $oldUrl)) {
                        $processed++;
                        continue;
                    }

                    $newUrl = $this->generateProductUrl($product);

                    if (rtrim($oldUrl, '/') === rtrim($newUrl, '/')) {
                        $processed++;
                        continue;
                    }

                    // 1. Redirect save
                    Redirect::on('tenant')->updateOrCreate(
                        ['store_id' => $this->storeId, 'old_url' => $oldUrl],
                        [
                            'product_id'    => $product->id,
                            'entity_id'     => $product->id,
                            'entity_type'   => 'product',
                            'redirect_type' => $this->redirectType,
                            'domain'        => $this->domain,
                            'new_url'       => $newUrl,
                            'is_active'     => true,
                        ]
                    );

                    // 2. ProductSeo update
                    $seo->update([
                        'product_url' => $newUrl,
                    ]);

                    // 3. Keep older redirects working:
                    //    - redirects that pointed at the old URL now point at the new one (A -> B becomes A -> C);
                    //    - a redirect starting from the new URL is stale (that URL is live again), so turn it off.
                    $oldVariants = [rtrim($oldUrl, '/'), rtrim($oldUrl, '/') . '/'];
                    $newVariants = [rtrim($newUrl, '/'), rtrim($newUrl, '/') . '/'];

                    Redirect::on('tenant')
                        ->where('store_id', $this->storeId)
                        ->whereIn('new_url', $oldVariants)
                        ->update(['new_url' => $newUrl]);

                    Redirect::on('tenant')
                        ->where('store_id', $this->storeId)
                        ->whereIn('old_url', $newVariants)
                        ->update(['is_active' => false]);

                    $created++;
                    $processed++;
                }

                Cache::put($progressKey, [
                    'current' => $processed,
                    'total'   => $total,
                    'created' => $created,
                    'status'  => 'processing',
                ], 7200);

                return true;
            });

        // Final status (agar cancel nahi hua)
        if (!Cache::get($progressKey . '_cancel')) {
            Cache::put($progressKey, [
                'current' => $processed,
                'total'   => $total,
                'created' => $created,
                'status'  => 'completed',
            ], 7200);
        }
    }

    /**
     * A URL is "customized" when none of the store's URL formats would generate it
     * (Short, Long, Category, or the currently saved format).
     */
    private function isCustomized($product, string $url): bool
    {
        $generated = [
            $this->generateProductUrl($product, 'seo_optimized_short'),
            $this->generateProductUrl($product, 'seo_optimized_long'),
            $this->generateProductUrl($product, 'seo_optimized_category'),
            $this->generateProductUrl($product),
        ];

        foreach ($generated as $candidate) {
            if (rtrim($url, '/') === rtrim($candidate, '/')) {
                return false;
            }
        }

        return true;
    }

    private function generateProductUrl($product, ?string $format = null): string
    {
        $format = $format ?? $this->setting->format_type;
        $custom = $this->setting->custom_format;
        $productName = Str::slug($product->name ?? '');
        $sku = $product->sku ?? '';

        // First category lo
        $categorySlug = '';

        $categoryProduct = DB::connection('tenant')
            ->table('category_product')
            ->where('product_id', $product->id)
            ->orderBy('id', 'asc')
            ->first();

        if ($categoryProduct && $categoryProduct->category_id) {
            $category = Category::on('tenant')->find($categoryProduct->category_id);
            if ($category) {
                // Category name se slug banao (slug nahi, kyunki slug full path ho sakta hai)
                $categorySlug = Str::slug($category->name ?? '');
            }
        } elseif ($product->category_id) {
            $category = Category::on('tenant')->find($product->category_id);
            if ($category) {
                $categorySlug = Str::slug($category->name ?? '');
            }
        }

        switch ($format) {
            case 'seo_optimized_short':
                return '/' . $productName . '/';

            case 'seo_optimized_long':
                return '/products/' . $productName . '.html';

            case 'seo_optimized_category':
                if ($categorySlug) {
                    return '/' . $categorySlug . '/' . $productName . '/';
                }
                return '/' . $productName . '/';

            case 'custom':
                if (empty($custom)) return '/' . $productName . '/';

                $url = str_replace(
                    ['%productname%', '%sku%', '%id%', '%category%', '%categoryname%', '%parent%'],
                    [$productName, $sku, $product->id, $categorySlug, $categorySlug, $categorySlug],
                    $custom
                );

                if (!str_starts_with($url, '/')) $url = '/' . $url;
                if (!str_ends_with($url, '/') && !str_contains($url, '.')) $url .= '/';
                return $url;

            default:
                return '/' . $productName . '/';
        }
    }
}
