<?php

namespace App\Console\Commands;

use App\Services\ProductMediaCleanup;
use App\Services\TenantCredentialResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * product_images rows whose product no longer exists (left by product
 * deletions before images were removed with their product) keep their S3
 * objects "referenced" forever. This removes those rows and queues the same
 * verified cleanup job product deletion uses.
 *
 * Dry run by default: it only reports. --execute removes the orphan rows
 * (per store, in one transaction) and queues cleanup after commit.
 */
class CleanupOrphanProductImages extends Command
{
    protected $signature = 'products:cleanup-orphan-images
                            {--store-hash= : Process only the specified store}
                            {--execute : Remove orphan rows and queue S3 cleanup (default: report only)}';

    protected $description = 'Report (or, with --execute, remove) product image rows of deleted products and queue cleanup of their store-owned S3 objects';

    public function handle(TenantCredentialResolver $tenantResolver, ProductMediaCleanup $cleanup): int
    {
        $execute = (bool) $this->option('execute');
        $this->info($execute ? 'Removing orphan product images...' : 'Dry run: reporting orphan product images (use --execute to remove them).');

        $query = DB::connection('central')->table('stores')->where('provisioning_status', 'active');
        if ($storeHash = $this->option('store-hash')) {
            $query->where('store_hash', $storeHash);
        }

        $rows = [];
        $failed = 0;

        $query->chunkById(100, function ($stores) use ($tenantResolver, $cleanup, $execute, &$rows, &$failed) {
            foreach ($stores as $store) {
                try {
                    $tenantStore = $tenantResolver->connectByStoreHash($store->store_hash);
                    $legacyStoreId = (int) ($tenantStore->legacy_store_id ?? 0);
                    if ($legacyStoreId <= 0) {
                        throw new \RuntimeException('The store has no store ID (legacy_store_id).');
                    }

                    [$orphans, $queued] = $this->processStore($cleanup, $legacyStoreId, (string) $store->store_hash, $execute);
                    $rows[] = [$store->store_hash, $orphans, $execute ? $queued : '-'];
                } catch (Throwable $e) {
                    $failed++;
                    $rows[] = [$store->store_hash, 'FAILED', $e->getMessage()];
                    report($e);
                } finally {
                    try {
                        $tenantResolver->disconnect();
                    } catch (Throwable $disconnectException) {
                        report($disconnectException);
                    }
                }
            }
        }, 'id');

        $this->table(['Store', 'Orphan image rows', 'Cleanup jobs queued'], $rows);

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /** @return array{0: int, 1: int} [orphan rows, jobs queued] */
    private function processStore(ProductMediaCleanup $cleanup, int $legacyStoreId, string $storeHash, bool $execute): array
    {
        $tenant = DB::connection('tenant');
        $orphanQuery = fn () => $tenant->table('product_images')
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('products')->whereColumn('products.id', 'product_images.product_id'));

        $count = $orphanQuery()->count();
        if (!$execute || $count === 0) {
            return [$count, 0];
        }

        $queued = 0;
        $orphanQuery()->orderBy('id')->chunkById(500, function ($images) use ($tenant, $cleanup, $legacyStoreId, $storeHash, &$queued) {
            $tenant->transaction(function () use ($tenant, $images, $cleanup, $legacyStoreId, $storeHash, &$queued) {
                $tenant->table('product_images')->whereIn('id', $images->pluck('id'))->delete();
                foreach ($images->groupBy('product_id') as $productId => $productImages) {
                    $values = $productImages->flatMap(fn ($image) => [$image->path, $image->url])->all();
                    $queued += $cleanup->queue($values, $legacyStoreId, $storeHash, [
                        'product_id' => (int) $productId,
                        'source' => 'orphan_cleanup',
                    ]);
                }
            });
        });

        return [$count, $queued];
    }
}
