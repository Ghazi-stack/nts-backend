<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use App\Models\Category;
use App\Models\Redirect;
use Illuminate\Support\Str;

class BulkCreateCategoryRedirects implements ShouldQueue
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

        Category::on('tenant')
            ->where('store_id', $this->storeId)
            ->orderBy('id')
            ->chunkById(100, function ($categories) use (&$created, &$processed, $total, $progressKey) {
                foreach ($categories as $category) {
                    // Cancel check
                    if (Cache::get($progressKey . '_cancel')) {
                        Cache::put($progressKey, [
                            'current' => $processed,
                            'total'   => $total,
                            'created' => $created,
                            'status'  => 'cancelled',
                        ], 7200);
                        return false;
                    }

                    $oldSlug = $category->slug ?? Str::slug($category->name);
                    $oldUrl = '/' . $oldSlug . '/';

                    // "Update URLs only for categories with URLs that I haven't customized"
                    if (!$this->updateAll && $this->isCustomized($category, $oldUrl)) {
                        $processed++;
                        continue;
                    }

                    $newUrl = $this->generateCategoryUrl($category);

                    if (rtrim($oldUrl, '/') === rtrim($newUrl, '/')) {
                        $processed++;
                        continue;
                    }

                    // 1. Redirect save
                    Redirect::on('tenant')->updateOrCreate(
                        ['store_id' => $this->storeId, 'old_url' => $oldUrl],
                        [
                            'product_id'    => null,
                            'entity_id'     => $category->id,
                            'entity_type'   => 'category',
                            'redirect_type' => $this->redirectType,
                            'domain'        => $this->domain,
                            'new_url'       => $newUrl,
                            'is_active'     => true,
                        ]
                    );

                    // 2. Category slug update
                    $newSlug = trim($newUrl, '/');
                    $category->update([
                        'slug' => $newSlug,
                    ]);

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

        // Final status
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
     * (Short, Long, or the currently saved format).
     */
    private function isCustomized($category, string $url): bool
    {
        $generated = [
            $this->generateCategoryUrl($category, 'seo_optimized_short'),
            $this->generateCategoryUrl($category, 'seo_optimized_long'),
            $this->generateCategoryUrl($category),
        ];

        foreach ($generated as $candidate) {
            if (rtrim($url, '/') === rtrim($candidate, '/')) {
                return false;
            }
        }

        return true;
    }

    private function generateCategoryUrl($category, ?string $format = null): string
    {
        $format = $format ?? $this->setting->format_type;
        $custom = $this->setting->custom_format;

        // Category name se slug (slug nahi, kyunki full path ho sakta hai)
        $categoryName = Str::slug($category->name ?? '');

        // Parent category
        $parentName = '';
        if ($category->parent_id) {
            $parent = Category::on('tenant')->find($category->parent_id);
            if ($parent) {
                $parentName = Str::slug($parent->name ?? '');
            }
        }

        switch ($format) {
            case 'seo_optimized_short':
                return '/' . $categoryName . '/';

            case 'seo_optimized_long':
                return '/categories/' . $categoryName . '.html';

            case 'custom':
                if (empty($custom)) return '/' . $categoryName . '/';

                $url = str_replace(
                    ['%categoryname%', '%parent%', '%id%'],
                    [$categoryName, $parentName, $category->id],
                    $custom
                );

                if (!str_starts_with($url, '/')) $url = '/' . $url;
                if (!str_ends_with($url, '/') && !str_contains($url, '.')) $url .= '/';
                return $url;

            default:
                return '/' . $categoryName . '/';
        }
    }
}
