<?php

namespace App\Models\Concerns;

use App\Jobs\DeleteStoreMediaObject;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;

trait QueuesStoreMediaCleanup
{
    protected static function bootQueuesStoreMediaCleanup(): void
    {
        static::updating(function (Model $model): void {
            $pending = [];
            foreach ($model->storeMediaAttributes as $attribute => $folder) {
                if ($model->isDirty($attribute)) {
                    $pending[] = [$model->getRawOriginal($attribute), $folder];
                }
            }
            $model->setRelation('_pending_store_media_cleanup', $pending);
        });

        static::updated(function (Model $model): void {
            $model->dispatchPendingStoreMediaCleanup();
        });

        static::deleting(function (Model $model): void {
            $pending = [];
            foreach ($model->storeMediaAttributes as $attribute => $folder) {
                $pending[] = [$model->getAttribute($attribute), $folder];
            }
            $model->setRelation('_pending_store_media_cleanup', $pending);
        });

        static::deleted(function (Model $model): void {
            $model->dispatchPendingStoreMediaCleanup();
        });
    }

    protected function dispatchPendingStoreMediaCleanup(): void
    {
        foreach ($this->getRelation('_pending_store_media_cleanup') ?? [] as [$stored, $folder]) {
            $this->queueStoreMediaCleanup($stored, $folder);
        }
        $this->unsetRelation('_pending_store_media_cleanup');
    }

    protected function queueStoreMediaCleanup(?string $stored, string $folder): void
    {
        if (!$stored) return;

        $legacyStoreId = function_exists('current_legacy_store_id') ? current_legacy_store_id() : null;
        $storeHash = function_exists('current_store_hash') ? current_store_hash() : null;
        if (!$legacyStoreId || !$storeHash) {
            Log::warning('Store media cleanup could not be queued without trusted tenant identity', [
                'model' => static::class,
                'model_id' => $this->getKey(),
                'attribute' => $folder,
            ]);
            return;
        }

        $key = app(\App\Services\StoreScopedMedia::class)->ownedKey($stored, $legacyStoreId);
        if (!$key || !str_contains($key, '/' . $folder . '/')) {
            // Legacy root-level keys are ambiguous across stores. Preserve them
            // for the separately approved object-copy migration.
            app(\App\Services\PersistentMedia::class)->deleteLegacyLocal($stored, $folder);
            return;
        }

        DeleteStoreMediaObject::dispatch($storeHash, $legacyStoreId, $key)->afterCommit();
    }
}
