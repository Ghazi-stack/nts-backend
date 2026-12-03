<?php

namespace App\Jobs;

use App\Jobs\Middleware\RunInTenant;
use App\Models\Store;
use App\Services\StoreScopedMedia;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class DeleteStoreMediaObject implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;
    public int $timeout = 60;
    public array $backoff = [30, 120, 600, 1800];

    /**
     * Extra log context (e.g. product_id, source). A plain property with a
     * default, so jobs already queued before it existed still unserialize.
     *
     * @var array<string, scalar|null>
     */
    public array $logContext = [];

    public function __construct(
        public string $storeHash,
        public int $legacyStoreId,
        public string $key,
    ) {
        $this->onQueue('imports');
    }

    /** Adds log context (product id, source, ...); never credentials. */
    public function withLogContext(array $context): static
    {
        $this->logContext = array_filter($context, fn ($value) => is_scalar($value) || $value === null);

        return $this;
    }

    public function middleware(): array
    {
        return [new RunInTenant($this->storeHash)];
    }

    public function handle(StoreScopedMedia $media): void
    {
        $registeredLegacyId = Store::on('central')
            ->where('store_hash', $this->storeHash)
            ->value('legacy_store_id');
        if ((int) $registeredLegacyId !== $this->legacyStoreId) {
            throw new RuntimeException('Media cleanup store identity no longer matches the central registry.');
        }

        $ownedKey = $media->ownedKey($this->key, $this->legacyStoreId);
        if ($ownedKey !== $this->key) {
            Log::warning('Skipped deletion of unscoped or foreign media object', $this->logContext + [
                'store_hash' => $this->storeHash,
                'legacy_store_id' => $this->legacyStoreId,
                'key_hash' => substr(hash('sha256', $this->key), 0, 12),
            ]);
            return;
        }

        if ($this->isReferenced($ownedKey, $media->url($ownedKey))) {
            return;
        }

        try {
            $disk = Storage::disk(StoreScopedMedia::DISK);
            if ($disk->exists($ownedKey) && !$disk->delete($ownedKey)) {
                throw new RuntimeException('S3 did not confirm media object deletion.');
            }
        } catch (Throwable $e) {
            Log::error('Store media cleanup failed and may be retried', $this->logContext + [
                'store_hash' => $this->storeHash,
                'legacy_store_id' => $this->legacyStoreId,
                'key' => $ownedKey,
                'exception' => get_class($e),
                'message' => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    public function failed(Throwable $exception): void
    {
        Log::critical('Store media cleanup exhausted its retries', $this->logContext + [
            'store_hash' => $this->storeHash,
            'legacy_store_id' => $this->legacyStoreId,
            'key' => $this->key,
            'exception' => get_class($exception),
            'message' => $exception->getMessage(),
        ]);
    }

    private function isReferenced(string $key, string $url): bool
    {
        $references = [
            'product_images' => ['path', 'url'],
            'brands' => ['logo'],
            'categories' => ['image'],
            'logos' => ['logo_url', 'favicon_url'],
            'carousels' => ['image_url'],
            'blog_posts' => ['thumbnail_image'],
        ];

        foreach ($references as $table => $columns) {
            if (!Schema::connection('tenant')->hasTable($table)) continue;
            foreach ($columns as $column) {
                if (!Schema::connection('tenant')->hasColumn($table, $column)) continue;
                if (DB::connection('tenant')->table($table)->where(function ($query) use ($column, $key, $url) {
                    $query->where($column, $key)->orWhere($column, $url);
                })->exists()) {
                    return true;
                }
            }
        }

        return false;
    }
}
