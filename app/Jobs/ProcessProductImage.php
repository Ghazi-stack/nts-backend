<?php

namespace App\Jobs;

use App\Models\ProductImage;
use Illuminate\Bus\Queueable;
use Illuminate\Support\Facades\Storage;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Str;

class ProcessProductImage implements ShouldQueue
{
    use Dispatchable, Queueable;

    public $tries = 2;
    public $timeout = 60;

    public function __construct(
        public $productId,
        public $imageValue,
        public $storeId,
        public $productName,
        public $productSlug,
        public ?int $legacyStoreId = null
    ) {}

    public function handle()
    {
        try {

            $savedPath = null;
            $uploaded = false;

            /* ==============================
               (A) URL IMAGE
            ============================== */
            if (filter_var($this->imageValue, FILTER_VALIDATE_URL)) {

                // ECOMAPI-13: SSRF-safe fetch (public hosts only, TLS
                // verified, redirects re-validated, size capped).
                $fetched = app(\App\Services\SafeImageFetcher::class)->fetch($this->imageValue, 12, 1);

                if ($fetched === null) {
                    return;
                }

                $extension = \App\Services\SafeImageFetcher::extensionFor(
                    pathinfo((string) parse_url($this->imageValue, PHP_URL_PATH), PATHINFO_EXTENSION),
                    $fetched['contentType']
                );

                $slug = Str::slug($this->productSlug ?: $this->productName);
                $slug = substr($slug, 0, 50);

                $fileName = $slug . '-' . uniqid() . '.' . $extension;

                // Store-scoped key: product IDs repeat across stores.
                if (!$this->legacyStoreId) throw new \RuntimeException('Image job requires central legacy_store_id.');
                $savedPath = app(\App\Services\StoreScopedMedia::class)->put(
                    $fetched['body'], 'product_images', $this->legacyStoreId, (int) $this->productId,
                    $fileName, ['ContentType' => $fetched['contentType'] ?: 'image/jpeg']
                );
                $uploaded = true;
            }

            /* ==============================
               (B) LOCAL IMAGE
            ============================== */
            else {

                // ECOMAPI-13: confined to public/product_images (no ../).
                $localPath = app(\App\Services\SafeImageFetcher::class)->localImagePath((string) $this->imageValue);

                if ($localPath === null) {
                    return;
                }

                $extension = strtolower(pathinfo($localPath, PATHINFO_EXTENSION));

                $slug = Str::slug($this->productSlug ?: $this->productName);
                $slug = substr($slug, 0, 50);

                $fileName = $slug . '-' . uniqid() . '.' . $extension;

                if (!$this->legacyStoreId) throw new \RuntimeException('Image job requires central legacy_store_id.');
                $savedPath = app(\App\Services\StoreScopedMedia::class)->put(
                    file_get_contents($localPath), 'product_images', $this->legacyStoreId, (int) $this->productId,
                    $fileName, ['ContentType' => mime_content_type($localPath) ?: 'image/jpeg']
                );
                $uploaded = true;
            }

            /* ==============================
               SAVE IMAGE
            ============================== */
            if ($uploaded === true) {

                ProductImage::updateOrCreate(
                    [
                        'product_id' => $this->productId,
                        'path'       => $savedPath,
                        'url'        => $savedPath,
                    ],
                    [
                        'store_id'   => $this->storeId,
                        'alt_text'   => $this->productName,
                        'is_primary' => 1,
                    ]
                );
            }

        } catch (\Throwable $e) {
            // Fail visibly: report it and let the queue retry ($tries) and
            // record the failure, instead of completing without an image.
            report($e);
            throw $e;
        }
    }
}
