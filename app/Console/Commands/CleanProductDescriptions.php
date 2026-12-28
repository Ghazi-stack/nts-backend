<?php

namespace App\Console\Commands;

use App\Models\ProductContent;
use App\Services\TenantCredentialResolver;
use App\Support\SafeHtml;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Descriptions saved before SafeHtml ran on every save. Lists the products
 * whose text would change; writes only with --apply.
 */
class CleanProductDescriptions extends Command
{
    protected $signature = 'products:clean-descriptions
        {--store= : Only this store hash (store-xxxxxxxxxxxx)}
        {--apply : Save the cleaned text}';

    protected $description = 'Remove scripts and event handlers from saved product descriptions and warranty texts';

    public function handle(TenantCredentialResolver $tenantResolver): int
    {
        $storeHashes = DB::connection('central')->table('stores')
            ->where('provisioning_status', 'active')->whereNotNull('store_hash')
            ->when($this->option('store'), fn ($query, $hash) => $query->where('store_hash', $hash))
            ->pluck('store_hash');
        $failed = false;

        foreach ($storeHashes as $storeHash) {
            try {
                $store = $tenantResolver->connectByStoreHash($storeHash);
                $storeId = (int) ($store->legacy_store_id ?? $store->id);
                $changed = [];
                ProductContent::query()->where('store_id', $storeId)->chunkById(200, function ($rows) use (&$changed) {
                    foreach ($rows as $row) {
                        foreach (ProductContent::RICH_TEXT as $field) {
                            $row->{$field} = SafeHtml::clean($row->{$field});
                        }
                        if ($row->isDirty()) {
                            $changed[] = $row->product_id;
                            $this->option('apply') && $row->save();
                        }
                    }
                });
                $this->info("{$storeHash}: " . count($changed) . ($this->option('apply') ? ' cleaned' : ' to clean')
                    . ($changed ? ' (products ' . implode(', ', array_slice($changed, 0, 50)) . ')' : ''));
            } catch (Throwable $e) {
                $failed = true;
                report($e);
                $this->error("{$storeHash}: failed, see the log.");
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
