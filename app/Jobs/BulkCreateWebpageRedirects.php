<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use App\Models\WebPage;
use App\Models\Redirect;
use App\Services\UrlFormatService;

class BulkCreateWebpageRedirects implements ShouldQueue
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

        WebPage::on('tenant')
            ->where('store_id', $this->storeId)
            ->orderBy('id')
            ->chunkById(100, function ($pages) use (&$created, &$updated, &$skipped, &$processed, $progressKey, $progress, $urls, $formatType, $customFormat) {
                foreach ($pages as $page) {
                    // Cancel check
                    if (Cache::get($progressKey . '_cancel')) {
                        $progress('cancelled');
                        return false;
                    }

                    $processed++;

                    $oldUrl = !empty($page->slugWithUrl)
                        ? '/' . ltrim($page->slugWithUrl, '/')
                        : null;

                    // "Only URLs I haven't customized": leave URLs that no standard format produces.
                    if ($oldUrl && !$this->updateAll
                        && !UrlFormatService::inPaths($oldUrl, $urls->standardWebpageUrls($page, $formatType, $customFormat))) {
                        $skipped++;
                        continue;
                    }

                    $newUrl = $urls->webpageUrl($page, $formatType, $customFormat);

                    if ($oldUrl && UrlFormatService::samePath($oldUrl, $newUrl)) {
                        continue;
                    }

                    // Two pages must not share a URL.
                    $newUrl = UrlFormatService::makeUnique($newUrl, function ($candidate) use ($page) {
                        return WebPage::on('tenant')
                            ->where('store_id', $this->storeId)
                            ->where('id', '!=', $page->id)
                            ->whereIn('slugWithUrl', [$candidate, rtrim($candidate, '/'), ltrim($candidate, '/')])
                            ->exists();
                    });

                    if ($oldUrl && UrlFormatService::samePath($oldUrl, $newUrl)) {
                        continue;
                    }

                    if ($oldUrl && $this->createRedirects) {
                        $this->saveRedirect($page->id, $oldUrl, $newUrl);
                        $created++;
                    }

                    // The new URL is live again, so a redirect away from it would loop.
                    Redirect::on('tenant')
                        ->where('store_id', $this->storeId)
                        ->where('old_url', $newUrl)
                        ->delete();

                    $page->update(['slugWithUrl' => $newUrl]);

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

    private function saveRedirect($pageId, string $oldUrl, string $newUrl): void
    {
        Redirect::on('tenant')->updateOrCreate(
            ['store_id' => $this->storeId, 'old_url' => $oldUrl],
            [
                'product_id'    => null,
                'entity_id'     => $pageId,
                'entity_type'   => 'webpage',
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
