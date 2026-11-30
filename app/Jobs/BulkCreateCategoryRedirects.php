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
use App\Services\UrlFormatService;
use Illuminate\Support\Str;

class BulkCreateCategoryRedirects implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $timeout = 3600;
    public $tries = 1;

    protected $storeId;
    protected $progressKey;
    protected $setting;
    protected $tenantDatabase;
    protected $domain;
    protected $redirectType;

    /** true = also overwrite URLs the merchant customized. */
    protected $updateAll;
    /** false = update URLs without creating redirects for the old ones. */
    protected $createRedirects;

    public function __construct($storeId, $progressKey, $setting, $tenantDatabase = null, $domain = null, $redirectType = 'dynamic', $updateAll = true, $createRedirects = true)
    {
        $this->storeId = $storeId;
        $this->progressKey = $progressKey;
        $this->setting = (object) $setting;
        $this->tenantDatabase = $tenantDatabase;
        $this->domain = $domain;
        $this->redirectType = $redirectType;
        $this->updateAll = (bool) $updateAll;
        $this->createRedirects = (bool) $createRedirects;
    }

    public function handle()
    {
        if ($this->tenantDatabase) {
            config(['database.connections.tenant.database' => $this->tenantDatabase]);
            DB::purge('tenant');
            DB::reconnect('tenant');
        }

        $created = 0;   // redirects created
        $updated = 0;   // URLs changed
        $skipped = 0;   // customized URLs left alone (updateAll = false)
        $processed = 0;
        $progressKey = $this->progressKey;
        $total = Cache::get($progressKey)['total'] ?? 0;
        $urls = new UrlFormatService();
        $formatType = $this->setting->format_type;
        $customFormat = $this->setting->custom_format ?? null;

        $progress = function (string $status) use (&$processed, &$created, &$updated, &$skipped, $total, $progressKey) {
            Cache::put($progressKey, [
                'current' => $processed,
                'total'   => $total,
                'created' => $created,
                'updated' => $updated,
                'skipped' => $skipped,
                'status'  => $status,
            ], 7200);
        };

        $progress('processing');

        Category::on('tenant')
            ->where('store_id', $this->storeId)
            ->orderBy('id')
            ->chunkById(100, function ($categories) use (&$created, &$updated, &$skipped, &$processed, $progressKey, $progress, $urls, $formatType, $customFormat) {
                foreach ($categories as $category) {
                    // Cancel check
                    if (Cache::get($progressKey . '_cancel')) {
                        $progress('cancelled');
                        return false;
                    }

                    $processed++;

                    // Same as before: current URL is "/{slug}/" and the new URL is saved back into `slug`.
                    $oldSlug = $category->slug ?? Str::slug($category->name);
                    $oldUrl = '/' . trim($oldSlug, '/') . '/';

                    // "Only URLs I haven't customized": leave URLs that no standard format produces.
                    if (!$this->updateAll
                        && !UrlFormatService::inPaths($oldUrl, $urls->standardCategoryUrls($category, $formatType, $customFormat))) {
                        $skipped++;
                        continue;
                    }

                    $newUrl = $urls->categoryUrl($category, $formatType, $customFormat);

                    if (UrlFormatService::samePath($oldUrl, $newUrl)) {
                        continue;
                    }

                    // 1. Redirect save (only when "Create redirects" is checked)
                    if ($this->createRedirects) {
                        $this->saveRedirect($category->id, $oldUrl, $newUrl);
                        $created++;
                    }

                    // 2. Category slug update
                    $category->update([
                        'slug' => trim($newUrl, '/'),
                    ]);

                    $updated++;
                }

                $progress('processing');

                return true;
            });

        // Final status
        if (!Cache::get($progressKey . '_cancel')) {
            $progress('completed');
        }
    }

    private function saveRedirect($categoryId, string $oldUrl, string $newUrl): void
    {
        Redirect::on('tenant')->updateOrCreate(
            ['store_id' => $this->storeId, 'old_url' => $oldUrl],
            [
                'product_id'    => null,
                'entity_id'     => $categoryId,
                'entity_type'   => 'category',
                'redirect_type' => $this->redirectType,
                'domain'        => $this->domain,
                'new_url'       => $newUrl,
                'is_active'     => true,
            ]
        );

        // Older redirects that pointed at the old URL now point straight at the new one (no chains).
        Redirect::on('tenant')
            ->where('store_id', $this->storeId)
            ->where('new_url', $oldUrl)
            ->update(['new_url' => $newUrl]);
    }
}
