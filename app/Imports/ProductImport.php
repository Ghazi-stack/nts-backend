<?php

namespace App\Imports;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductExtra;
use App\Models\ProductImage;
use App\Models\ProductContent;
use App\Models\ProductIdentifier;
use App\Models\ProductSeo;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Maatwebsite\Excel\Row;
use Maatwebsite\Excel\Concerns\OnEachRow;
use Maatwebsite\Excel\Concerns\WithChunkReading;
use Maatwebsite\Excel\Concerns\WithHeadingRow;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Aws\S3\Exception\S3Exception;
use App\Jobs\ProcessProductImage;
use Maatwebsite\Excel\Concerns\SkipsEmptyRows;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Events\AfterChunk;
use Maatwebsite\Excel\Events\AfterImport;
use App\Services\ProductImportLock;
use Maatwebsite\Excel\Events\ImportFailed;
use App\Jobs\Middleware\RunInTenant;
use App\Services\ProductImportRowWriter;
use App\Services\ProductLastImport;
use App\Imports\Concerns\BuffersImportProgress;
use Maatwebsite\Excel\Concerns\WithCustomCsvSettings;
use Maatwebsite\Excel\Concerns\WithStartRow;

class ProductImport implements OnEachRow, WithChunkReading, WithHeadingRow, WithStartRow, WithCustomCsvSettings, ShouldQueue, SkipsEmptyRows, WithEvents
{
    use BuffersImportProgress;

    /** Row errors kept for the progress endpoint (newest are dropped). */
    private const MAX_ERRORS = 50;

    protected $storeId;
    protected $progressKey;
    protected $filePath;
    protected $ignoredFields = [];
    /** Store whose tenant database every chunk job connects to. */
    protected ?string $storeHash = null;
    /** Canonical storage namespace, resolved from the central registry. */
    protected ?int $legacyStoreId = null;
    // Each queued Laravel Excel chunk runs in a worker with a finite timeout.
    // Keep this below the configured queue retry_after (default 3600 seconds).
    public $timeout = 3300;
    public $tries = 3;
    public $backoff = [60, 300, 900];

    // RT-08: per-import instance state. Static arrays survived across
    // queued jobs in a long-running worker (stale/foreign IDs).
    protected array $brandCache = [];
    protected array $categoryCache = [];

    protected $tmpDir;

    /**
     * Mapped import (the import wizard, POST /products/import/start): the
     * field map and options. Empty for the original header-based import.
     *
     * @var array{fieldMap?: array<string, int|array<int, int>|null>, hasHeaders?: bool, fieldSeparator?: string, fieldEnclosure?: string, overwriteExisting?: bool, ignoreBlankValues?: bool, detectCategories?: bool, categoryId?: int|null, deleteExistingImages?: bool}
     */
    protected array $options = [];

    /** Set once per import and shared by its chunk jobs (ProductLastImport). */
    protected ?string $importMark = null;

    /** Built in the worker for each chunk job; never serialized. */
    private ?ProductImportRowWriter $rowWriter = null;

    public function __construct($storeId, $progressKey, $filePath, $ignoredFields = [], ?string $storeHash = null, ?int $legacyStoreId = null, array $options = [])
    {
        $this->options       = $options;
        $this->importMark    = ProductLastImport::newMark();
        $this->storeId       = $storeId;
        $this->progressKey   = $progressKey;
        $this->filePath      = $filePath;
        $this->ignoredFields = array_map(fn ($field) => $this->normalizeKey((string) $field), $ignoredFields);
        $this->storeHash     = $storeHash;
        $this->legacyStoreId = $legacyStoreId && $legacyStoreId > 0 ? $legacyStoreId : null;

        $this->tmpDir = storage_path('app/tmp');

        if (!is_dir($this->tmpDir)) {
            mkdir($this->tmpDir, 0755, true);
        }

        // Har naye import pe cache reset
        $this->brandCache    = [];
        $this->categoryCache = [];

        \DB::connection()->disableQueryLog();
    }

    /**
     * Each queued chunk job (Maatwebsite ReadChunk) runs connected to the
     * store's tenant database. A queue worker has no tenant connection.
     */
    public function middleware(): array
    {
        return $this->storeHash ? [new RunInTenant($this->storeHash)] : [];
    }

    /**
     * The final status is set once, after the last chunk: completed,
     * completed_with_errors, failed or cancelled. Never "completed" while
     * rows failed.
     */
    public function registerEvents(): array
    {
        return [
            // Every chunk job keeps the store's import lock alive.
            AfterChunk::class => function () {
                $this->flushProgress();
                $this->refreshImportLock();
            },
            AfterImport::class => fn () => $this->finalizeProgress(),
            ImportFailed::class => fn (ImportFailed $event) => $this->markFailed($event->getException()),
        ];
    }

    /** The store's product import lock (ProductImportLock), owned by this import's progress key. */
    private function refreshImportLock(): void
    {
        if ($this->storeHash) {
            ProductImportLock::refresh($this->storeHash, $this->progressKey);
        }
    }

    private function releaseImportLock(): void
    {
        if ($this->storeHash) {
            ProductImportLock::release($this->storeHash, $this->progressKey);
        }
    }

    /** The mapped import of a file without a heading row starts at row 1. */
    public function startRow(): int
    {
        return $this->isMapped() && ($this->options['hasHeaders'] ?? true) === false ? 1 : 2;
    }

    /** The mapped import's field separator and enclosure (BigCommerce step 1). */
    public function getCsvSettings(): array
    {
        if (!$this->isMapped()) {
            return [];
        }

        return [
            'delimiter' => $this->options['fieldSeparator'] ?? ',',
            'enclosure' => $this->options['fieldEnclosure'] ?? '"',
        ];
    }

    public function isMapped(): bool
    {
        return isset($this->options['fieldMap']) && is_array($this->options['fieldMap']);
    }

    public function __sleep(): array
    {
        return array_values(array_diff(array_keys(get_object_vars($this)), ['rowWriter', ...self::bufferedProgressState()]));
    }

    /**
     * One row of the mapped import: matched by SKU, then name; written by
     * ProductImportRowWriter with the import's options.
     */
    protected function onMappedRow(Row $row): void
    {
        $rowIndex = $row->getIndex();

        try {
            if ($this->importCancelled()) {
                return;
            }

            // Cells by column position, as the field map refers to them.
            $cells = (new Row($row->getDelegate()))->toArray();

            $this->rowWriter ??= new ProductImportRowWriter(
                (int) $this->storeId,
                $this->legacyStoreId,
                $this->storeHash,
                $this->options,
                fn (string $path) => $this->resolveCategory($path),
                $this->importMark
            );

            // A retried chunk: this import already wrote the row.
            $result = $this->rowWriter->write($cells, $this->rowWrittenBefore($rowIndex));

            $this->bufferRow($result['outcome'], $rowIndex, $result['error'], $result['action'], $result['warnings']);
        } catch (\Throwable $e) {
            if (self::isConnectionFailure($e)) {
                throw $e;
            }

            Log::error('Import row error', [
                'row'   => $rowIndex,
                'error' => $e->getMessage(),
            ]);

            // The database message (SQL, column names) stays in the log.
            $this->bufferRow('failed', $rowIndex, 'The row could not be saved. Check its values and try again.');
        }
    }

    public function chunkSize(): int
    {
        // Mapped import: bigger chunks mean fewer jobs and fewer re-reads of
        // the file (each chunk reads the file up to its rows). 200 rows of at
        // most 120 columns stay small in memory.
        // Original import: unchanged. Safe for t3.medium + Redis + swap.
        return $this->isMapped() ? 200 : 50;
    }

    public function onRow(Row $row)
    {
        if ($this->isMapped()) {
            $this->onMappedRow($row);
            return;
        }

        // Log::channel('single')->error('🔥 PRODUCT IMPORT ROW HIT');
        $traceId = 'IMG-' . uniqid();

        // Log::channel('single')->info("[$traceId] onRow STARTED", [
        //     'row_index' => $row->getIndex(),
        // ]);
        $rowIndex = $row->getIndex();

        try {
            $raw  = $row->toArray();
            // Canonicalize uploaded headers and candidate aliases alike. This
            // makes Product Code/SKU, Product Code - SKU and
            // product_code_sku resolve to the same field.
            $data = [];
            foreach ($raw as $header => $value) {
                $data[$this->normalizeKey((string) $header)] = is_string($value) ? trim($value) : $value;
            }
            // ----------------------------
            // DEBUG: Log all raw + normalized headers
            // ----------------------------
            // $normalizedHeaders = [];

            // foreach ($raw as $key => $value) {
            //     $normalizedHeaders[] = [
            //         'raw_header'        => $key,
            //         'normalized_header' => $this->normalizeKey($key),
            //         'value'             => $value,
            //     ];
            // }

            // \Log::info("IMPORT HEADER DEBUG (Row {$rowIndex})", $normalizedHeaders);


            // Cancel check
            if (Cache::get($this->progressKey . "_cancel")) {
                $this->publishProgress('cancelled');
                return;
            }

            // --- Required fields: SKU + Name ---------------------------------
            $sku = $this->getField($data, [
                'product code/sku',
                'product code / sku',
                'product code sku',
                'product code',
                'sku',
                'product_code',
                'productcode',
                'distributor sku',
                'distributor_sku',
            ]);

            $sku = $this->normalizeSku($sku);

            $productName = $this->getField($data, [
                'Product Name',
                'product name',
                'name',
                'product_name',
                'productname',
            ]);

            if (!$sku || !$productName) {
                // Log::warning('Row skipped (missing sku or product name)', [
                //     'row' => $rowIndex,
                //     'sku' => $sku,
                //     'name' => $productName,
                // ]);

                $this->recordRow('skipped', $rowIndex, 'Missing SKU or product name.');
                return;
            }


            // --- Brand --------------------------------------------------------
            $brandName = $this->getField($data, ['brand name', 'brand', 'manufacturer']) ?? 'Unknown Brand';
            $brandKey  = $this->storeId . '_' . strtolower(trim($brandName));

            if (!isset($this->brandCache[$brandKey])) {

                // Pehle is store ke against dhoondo
                $brand = Brand::where('store_id', $this->storeId)
                    ->where('name', $brandName)
                    ->first();

                // Nahi mila to naya banao
                if (!$brand) {
                    try {
                        $brand = Brand::create([
                            'store_id' => $this->storeId,
                            'name'     => $brandName,
                            'slug'     => Str::slug($brandName) . '-' . $this->storeId,
                        ]);
                    } catch (\Throwable $e) {
                        // Agar unique conflict aaye to dubara try (race condition)
                        $brand = Brand::where('store_id', $this->storeId)
                            ->where('name', $brandName)
                            ->first();

                        if (!$brand) {
                            Log::error('Brand create failed', [
                                'store_id' => $this->storeId,
                                'name'     => $brandName,
                                'error'    => $e->getMessage(),
                            ]);
                            // fallback unknown brand for this store
                            $brand = Brand::firstOrCreate(
                                [
                                    'store_id' => $this->storeId,
                                    'name'     => 'Unknown Brand',
                                ],
                                [
                                    'slug' => 'unknown-brand-' . $this->storeId,
                                ]
                            );
                        }
                    }
                }

                $this->brandCache[$brandKey] = $brand->id;
            }

            $brandId = $this->brandCache[$brandKey];

            // --- Category -----------------------------------------------------
            $categoryRaw = $this->getField($data, ['category', 'gps category', 'gps_category'], 'Uncategorized');
            $categoryId  = $this->resolveCategory($categoryRaw);

            // --- Prices & dimensions ------------------------------------------
            $price         = (float)($this->getField($data, ['price', 'unit price', 'product price']) ?? 0);
            $salePrice     = (float)($this->getField($data, ['sale price', 'special price', 'discount price']) ?? 0);
            $costPrice     = (float)($this->getField($data, ['cost price', 'cost']) ?? 0);
            $fixedShipping = (float)($this->getField($data, ['fixed shipping cost', 'fixed shipping']) ?? 0);

            $weight = (float)($this->getField($data, ['weight', 'product weight', 'product_weight']) ?? 0);
            $width  = (float)($this->getField($data, ['width', 'product width', 'product_width']) ?? 0);
            $height = (float)($this->getField($data, ['height', 'product height', 'product_height']) ?? 0);
            $depth  = (float)($this->getField($data, ['depth', 'product depth', 'product_depth']) ?? 0);
            //$retailPrice = (float)($this->getField($data, ['retail price', 'msrp']) ?? 0);
            // $msrp = max(0, $retailPrice - $price); // ensures saving is not negative
            // --- Product ------------------------------------------------------
            $product = Product::updateOrCreate(
                [
                    'store_id' => $this->storeId,
                    'sku'      => $sku,
                ],
                [
                    'name'                 => $productName,
                    'slug'                 => Str::slug($productName) . '-' . Str::random(6),
                    'brand_id'             => $brandId,
                    'category_id'          => $categoryId,
                    'price'                => $price,
                    'sale_price'           => $salePrice,
                    'cost_price'           => $costPrice,
                    'fixed_shipping_cost'  => $fixedShipping,
                    // 'msrp'                 => $retailPrice,
                    'dimensions'           => json_encode([
                        'weight' => $weight,
                        'width'  => $width,
                        'height' => $height,
                        'depth'  => $depth,
                    ]),
                    'allow_purchase'       => $this->toBool($this->getField($data, ['allow purchases?', 'allow purchase', 'allow_purchase']) ?? 'Yes'),
                    'track_inventory'      => $this->toBool($this->getField($data, ['track inventory', 'track_inventory']) ?? 'No'),
                    'msrp'                 => (float)($this->getField($data, ['retail price', 'msrp']) ?? 0),
                    'condition'            => $this->getField($data, ['Product Condition', 'condition']) ?? null,
                    'custom_fields'        => $this->getField($data, ['Product Custom Fields', 'custom_fields']) ?? null,
                    'retail_price'         => (float)($this->getField($data, ['retail price', 'retail_price']) ?? 0),
                    'current_stock'        => (int)($this->getField($data, ['current stock level', 'stock', 'quantity']) ?? 0),
                    'low_stock'            => (int)($this->getField($data, ['low stock level', 'low stock']) ?? 0),
                    'item_type'            => $this->getField($data, ['item type', 'item_type']) ?? null,
                    'product_type'         => 'physical',
                    'option_set'           => $this->getField($data, ['option set', 'option_set']) ?? null,
                    'option_set_align'     => $this->getField($data, ['option set align', 'option_set_align']) ?? null,
                    'visible_on_storefront' => $this->toBool($this->getField($data, ['product visible?', 'visible']) ?? 'Yes'),
                    'free_shipping'        => $this->toBool($this->getField($data, ['free shipping', 'free_shipping']) ?? 'N'),
                    'purchasability_status' => (strtoupper($this->getField($data, ['allow purchases?', 'allow purchases']) ?? 'Y') === 'Y') ? 'available' : 'notAvailable',
                    'search_keywords'      => $this->getField($data, ['search keywords', 'keywords']) ?? null,
                ]
            );

            $product->categories()->syncWithoutDetaching([$categoryId]);

            // --- Extras -------------------------------------------------------
            ProductExtra::updateOrCreate(
                ['product_id' => $product->id, 'store_id' => $this->storeId],
                [
                    'retail_price'        => (float)($this->getField($data, ['retail price', 'retail_price']) ?? 0),
                    'distributor_name'    => $this->getField($data, ['distributor name', 'distributor_name']) ?? '',
                    'distributor_sku'     => $this->getField($data, ['distributor sku', 'distributor_sku']) ?? '',
                    'event_date_required' => $this->toBool($this->getField($data, ['event date required?']) ?? 'No'),
                    'gps_gender'          => $this->getField($data, ['gps gender', 'gps_gender']) ?? '',
                    'gps_age_group'       => $this->getField($data, ['gps age group', 'gps_age_group']) ?? '',
                    'gps_enabled'         => $this->toBool($this->getField($data, ['gps enabled', 'gps_enabled']) ?? 'No'),
                    'myob_asset_acct'     => $this->getField($data, ['myob asset acct', 'myob_asset_acct']) ?? '',
                    'myob_income_acct'    => $this->getField($data, ['myob income acct', 'myob_income_acct']) ?? '',
                    'myob_expense_acct'   => $this->getField($data, ['myob expense acct', 'myob_expense_acct']) ?? '',
                ]
            );

            // --- Content ------------------------------------------------------
            ProductContent::updateOrCreate(
                ['product_id' => $product->id, 'store_id' => $this->storeId],
                [
                    'description'       => $this->getField($data, ['product description', 'description']) ?? '',
                    'warranty'          => $this->getField($data, ['product warranty', 'warranty']) ?? '',
                    'availability_text' => $this->getField($data, ['product availability', 'availability']) ?? '',
                    'template_layout'   => 'default',
                ]
            );

            // --- Identifiers --------------------------------------------------
            ProductIdentifier::updateOrCreate(
                ['product_id' => $product->id, 'store_id' => $this->storeId],
                [
                    'mpn'  => $this->getField($data, ['gps manufacturer part number', 'mpn']) ?? '',
                    'upc'  => $this->getField($data, ['product upc/ean', 'upc']) ?? '',
                    'gtin' => $this->getField($data, ['gps global trade item number', 'gtin']) ?? '',
                    'bpn'  => $this->getField($data, ['bin picking number', 'bpn']) ?? '',
                ]
            );

            // --- SEO ----------------------------------------------------------
            $cleanName = str_replace(['.', '/', '\\', ',', '(', ')', '&', '+', '#', '@', '!', '?', ';', ':', "'", '"'], '-', $productName);
            $sluggedTitle = Str::slug($cleanName);

            $productUrl = '/' . $sluggedTitle;

            $urlSetting = \App\Models\UrlSetting::where('store_id', $this->storeId)
                ->where('entity_type', 'product')
                ->first();

            if ($urlSetting && $urlSetting->custom_format) {
                $categoryName = '';
                if ($categoryId) {
                    $category = \App\Models\Category::find($categoryId);
                    $categoryName = $category ? $category->name : '';
                }

                $placeholders = [
                    '%title%'        => $sluggedTitle,
                    '%brand%'        => Str::slug($brandName),
                    '%sku%'          => Str::slug($sku),
                    '%name%'         => $sluggedTitle,
                    '%product_name%' => $sluggedTitle,
                    '%category%'     => Str::slug($categoryName),
                    '%id%'           => $product->id,
                    '%slug%'         => $product->slug,
                    '%price%'        => $price,
                    '%mpn%'          => Str::slug($this->getField($data, ['gps manufacturer part number', 'mpn']) ?? ''),
                    '%upc%'          => Str::slug($this->getField($data, ['product upc/ean', 'upc']) ?? ''),
                ];

                $built = trim(str_replace(
                    array_keys($placeholders),
                    array_values($placeholders),
                    $urlSetting->custom_format
                ), '/');

                if ($built !== '') {
                    $productUrl = '/' . $built;
                }
            }

            ProductSeo::updateOrCreate(
                ['product_id' => $product->id, 'store_id' => $this->storeId],
                [
                    'page_title'       => $this->getField($data, ['page title', 'meta title']) ?? $productName,
                    'meta_description' => $this->getField($data, ['meta description', 'meta_description']) ?? '',
                    'meta_keywords'    => $this->getField($data, ['meta keywords', 'meta_keywords']) ?? '',
                    'product_url'      => $productUrl,
                ]
            );

            // --- Images (primary from "product image file - 1") ---------------
            // ----------------------------------------
            // IMAGE IMPORT (Product Image File - 1)
            // ----------------------------------------

            // Log::channel('single')->info("[$traceId] IMAGE SECTION ENTERED", [
            //     'available_keys' => array_keys($data),
            // ]);


            $imageKeyOptions = [
                'product image file - 1',
                'product image file 1',
                'product_image_file_1',
                'product image file-1',
                'product_image_file - 1',
            ];

            // Normalize all candidate keys
            $normalizedTargets = array_map(function ($h) {
                return $this->normalizeKey($h);
            }, $imageKeyOptions);

            foreach ($data as $rawKey => $val) {

                // Log::channel('single')->info("[$traceId] IMAGE LOOP ITERATION", [
                //     'raw_key' => $rawKey,
                //     'raw_value' => $val,
                // ]);

                if (!$val) continue;

                // Normalize the incoming CSV header
                $keyNorm = $this->normalizeKey($rawKey);

                // Process ONLY if it matches expected image headers
                if (!in_array($keyNorm, $normalizedTargets)) {
                    // Log::channel('single')->warning("[$traceId] IMAGE HEADER SKIPPED", [
                    //     'normalized_key' => $keyNorm,
                    //     'targets' => $normalizedTargets,
                    // ]);
                    continue;
                }

                $imageValue = trim($val);
                $savedPath  = null;
                $uploaded = false;

                /* =====================================================
       (A) URL IMAGE → DIRECT S3 UPLOAD
    ===================================================== */
                if (filter_var($imageValue, FILTER_VALIDATE_URL)) {

                    try {
                        // ECOMAPI-13: SSRF-safe fetch (public hosts only, TLS
                        // verified, redirects re-validated, size capped).
                        $fetched = app(\App\Services\SafeImageFetcher::class)->fetch($imageValue, 20, 2);

                        if ($fetched === null) {
                            continue;
                        }

                        // $originalName = pathinfo(
                        //     parse_url($imageValue, PHP_URL_PATH),
                        //     PATHINFO_FILENAME
                        // );

                        // $extension = pathinfo(
                        //     parse_url($imageValue, PHP_URL_PATH),
                        //     PATHINFO_EXTENSION
                        // ) ?: 'jpg';

                        // $fileName = Str::slug($originalName)
                        //     . '-' . time() . '-' . uniqid() . '.' . $extension;

                        // $savedPath = "product_images/{$product->id}/{$fileName}";

                        $extension = \App\Services\SafeImageFetcher::extensionFor(
                            pathinfo((string) parse_url($imageValue, PHP_URL_PATH), PATHINFO_EXTENSION),
                            $fetched['contentType']
                        );

                        // Store-scoped key: product IDs repeat across stores.
                        if (!$this->legacyStoreId) {
                            throw new \RuntimeException('Product image upload requires the central registry legacy_store_id.');
                        }
                        $savedPath = app(\App\Services\StoreScopedMedia::class)->put(
                            $fetched['body'],
                            'product_images',
                            $this->legacyStoreId,
                            (int) $product->id,
                            "primary.{$extension}",
                            ['ContentType' => $fetched['contentType'] ?: 'image/jpeg']
                        );
                        $uploaded  = false;

                        // Log::info("[$traceId] IMAGE SIZE", [
                        //     'bytes' => strlen($response->body()),
                        // ]);

                        // Storage::disk('s3')->put(
                        //     $savedPath,
                        //     $response->body(),
                        //     [
                        //         'visibility' => 'public',
                        //         'ContentType' => $response->header('Content-Type') ?? 'image/jpeg',
                        //     ]
                        // );

                        // $tmpDir = storage_path('app/tmp');

                        // if (!is_dir($tmpDir)) {
                        //     mkdir($tmpDir, 0755, true);
                        // }

                        // $tmpPath = $tmpDir . '/' . uniqid('img_');

                        $tmpPath = $this->tmpDir . '/' . uniqid('img_');

                        file_put_contents($tmpPath, $fetched['body']);

                        $stream = fopen($tmpPath, 'r');

                        $uploaded = true;

                        fclose($stream);


                        // Log::info("[$traceId] S3 PUT RESULT", [
                        //     'path' => $savedPath,
                        //     'result' => $uploaded,
                        //     'bucket' => config('filesystems.disks.s3.bucket'),
                        //     'region' => config('filesystems.disks.s3.region'),
                        // ]);


                        @unlink($tmpPath);
                    } catch (\Throwable $e) {
                        // Log::error("[$traceId] IMAGE UPLOAD FAILED", [
                        //     'message' => $e->getMessage(),
                        // ]);
                        continue;
                    }
                }

    //             /* =====================================================
    //    (B) LOCAL FILENAME (LEGACY) → MOVE TO S3
    // ===================================================== */ else {

    //                 // existing local image (old imports)
    //                 $localPath = public_path('product_images/' . $imageValue);

    //                 if (file_exists($localPath)) {

    //                     $extension = pathinfo($imageValue, PATHINFO_EXTENSION) ?: 'jpg';

    //                     $fileName = Str::slug(
    //                         pathinfo($imageValue, PATHINFO_FILENAME)
    //                     ) . '-' . time() . '-' . uniqid() . '.' . $extension;

    //                     $savedPath = "product_images/{$product->id}/{$fileName}";

    //                     // Log::info("[$traceId] IMAGE SIZE", [
    //                     //     'bytes' => strlen($response->body()),
    //                     // ]);

    //                     // Storage::disk('s3')->put(
    //                     //     $savedPath,
    //                     //     file_get_contents($localPath),
    //                     //     [
    //                     //         'visibility' => 'public',
    //                     //         'ContentType' => mime_content_type($localPath) ?: 'image/jpeg',
    //                     //     ]
    //                     // );

    //                     $tmpDir = storage_path('app/tmp');

    //                     if (!is_dir($tmpDir)) {
    //                         mkdir($tmpDir, 0755, true);
    //                     }

    //                     $tmpPath = $tmpDir . '/' . uniqid('img_');

    //                     file_put_contents($tmpPath, $response->body());

    //                     $uploaded = Storage::disk('s3')->put(
    //                         $savedPath,
    //                         fopen($tmpPath, 'r'),
    //                         [
    //                             'ContentType' => $response->header('Content-Type') ?? 'image/jpeg',
    //                         ]
    //                     );

    //                     // Log::info("[$traceId] S3 PUT RESULT", [
    //                     //     'path' => $savedPath,
    //                     //     'result' => $uploaded,
    //                     //     'bucket' => config('filesystems.disks.s3.bucket'),
    //                     //     'region' => config('filesystems.disks.s3.region'),
    //                     // ]);


    //                     @unlink($tmpPath);
    //                 }
    //             }

                /* =====================================================
                    (B) LOCAL FILENAME (LEGACY) → MOVE TO S3
                    ===================================================== */
                    else {

                        // ECOMAPI-13: confined to public/product_images (no ../).
                        $localPath = app(\App\Services\SafeImageFetcher::class)->localImagePath($imageValue);

                        if ($localPath !== null) {

                            $extension = strtolower(pathinfo($localPath, PATHINFO_EXTENSION));

                            /*
                            * IMPORTANT:
                            * Use a stable filename.
                            * Do NOT use time() or uniqid().
                            */
                            if (!$this->legacyStoreId) {
                                throw new \RuntimeException('Product image upload requires the central registry legacy_store_id.');
                            }

                            $tmpPath = $this->tmpDir . '/' . uniqid('img_');

                            try {

                                file_put_contents(
                                    $tmpPath,
                                    file_get_contents($localPath)
                                );

                                $stream = fopen($tmpPath, 'r');

                                $savedPath = app(\App\Services\StoreScopedMedia::class)->put(
                                    file_get_contents($localPath),
                                    'product_images',
                                    $this->legacyStoreId,
                                    (int) $product->id,
                                    "primary.{$extension}",
                                    ['ContentType' => mime_content_type($localPath) ?: 'image/jpeg']
                                );

                                $uploaded = true;
                                fclose($stream);

                                @unlink($tmpPath);

                            } catch (\Throwable $e) {

                                if (isset($stream) && is_resource($stream)) {
                                    fclose($stream);
                                }

                                @unlink($tmpPath);

                                Log::error('LOCAL IMAGE UPLOAD FAILED', [
                                    'product_id' => $product->id,
                                    'local_path' => $localPath,
                                    'error'      => $e->getMessage(),
                                ]);

                                continue;
                            }
                        }
                    }

                /* =====================================================
       (C) SAVE IMAGE RECORD (UNCHANGED LOGIC)
    ===================================================== */
                if ($uploaded === true) {

                    // ProductImage::updateOrCreate(
                    //     [
                    //         'product_id' => $product->id,
                    //         'path'       => $savedPath,
                    //         'url'       => $savedPath,
                    //     ],
                    //     [
                    //         'store_id'   => $this->storeId,
                    //         'alt_text'   => $productName,
                    //         'is_primary' => 1,
                    //     ]
                    // );

                $existingImage = ProductImage::where('product_id', $product->id)
                ->where('store_id', $this->storeId)
                ->where('is_primary', 1)
                ->first();
                if ($existingImage) {

                    $existingImage->update([
                        'path'      => $savedPath,
                        'url'       => $savedPath,
                        'alt_text'  => $productName,
                    ]);

                } else {

                    ProductImage::create([
                        'product_id' => $product->id,
                        'store_id'   => $this->storeId,
                        'path'       => $savedPath,
                        'url'        => $savedPath,
                        'alt_text'   => $productName,
                        'is_primary' => 1,
                    ]);
                }    
                }
            }

            ProductLastImport::mark($product, $this->importMark);
            $product->save();

            // --- Progress update for successful row ---------------------------
            $this->recordRow('imported', $rowIndex);
        } catch (\Throwable $e) {
            // A lost or misconfigured database connection is not a bad row:
            // every following row would fail the same way. Fail the job so
            // the import is reported as failed instead of "done".
            if (self::isConnectionFailure($e)) {
                throw $e;
            }

            // A bad row does not stop the import; it is counted as failed.
            Log::error('Import row error', [
                'row'   => $rowIndex,
                'error' => $e->getMessage(),
            ]);

            $this->recordRow('failed', $rowIndex, $e->getMessage());
        }
    }

    /**
     * Count one processed row by outcome (imported, skipped, failed) and
     * publish progress. The status stays "processing" until
     * finalizeProgress() runs after the last chunk.
     */
    private function recordRow(string $outcome, int $rowIndex, ?string $error = null, ?string $action = null, array $warnings = []): void
    {
        $rowKey = $this->progressKey . '_row_outcome_' . $rowIndex;
        Cache::lock($this->progressKey . '_progress_lock', 10)->block(5, function () use ($rowKey, $outcome, $action) {
            // Mapped import: imported rows split into created and updated. A
            // retried row keeps the action it had the first time.
            $actionKey = $rowKey . '_action';
            $previousAction = Cache::get($actionKey);
            if ($outcome !== 'imported' && $previousAction !== null) {
                Cache::decrement($this->progressKey . '_' . $previousAction);
                Cache::forget($actionKey);
            } elseif ($outcome === 'imported' && $action !== null && $previousAction === null) {
                Cache::put($actionKey, $action, 86400);
                Cache::increment($this->progressKey . '_' . $action);
            }

            $previousOutcome = Cache::get($rowKey);
            if ($previousOutcome === $outcome) {
                return;
            }

            if ($previousOutcome !== null) {
                Cache::decrement($this->progressKey . '_' . $previousOutcome);
            } else {
                Cache::increment($this->progressKey . '_count');
            }
            Cache::put($rowKey, $outcome, 86400);
            Cache::increment($this->progressKey . '_' . $outcome);
        });

        if ($error !== null && $outcome !== 'imported') {
            $errors = collect(Cache::get($this->progressKey . '_errors', []))
                ->reject(fn ($item) => (int) ($item['row'] ?? 0) === $rowIndex)
                ->take(self::MAX_ERRORS - 1)
                ->push(['row' => $rowIndex, 'outcome' => $outcome, 'error' => Str::limit($error, 200)])
                ->values()->all();
            Cache::put($this->progressKey . '_errors', $errors, 86400);
        } elseif ($outcome === 'imported') {
            Cache::put($this->progressKey . '_errors', collect(Cache::get($this->progressKey . '_errors', []))
                ->reject(fn ($item) => (int) ($item['row'] ?? 0) === $rowIndex)
                ->values()->all(), 86400);
        }

        if ($warnings !== []) {
            $kept = collect(Cache::get($this->progressKey . '_warnings', []))
                ->reject(fn ($item) => (int) ($item['row'] ?? 0) === $rowIndex);
            foreach ($warnings as $warning) {
                $kept->push(['row' => $rowIndex, 'warning' => Str::limit($warning, 200)]);
            }
            Cache::put($this->progressKey . '_warnings', $kept->take(self::MAX_ERRORS)->values()->all(), 86400);
        }

        $this->publishProgress(Cache::get($this->progressKey . "_cancel") ? 'cancelled' : 'processing');
    }

    private function publishProgress(string $status, ?string $message = null): void
    {
        $progress = [
            'current'  => (int) Cache::get($this->progressKey . "_count", 0),
            'total'    => (int) Cache::get($this->progressKey . "_total", 0),
            'imported' => (int) Cache::get($this->progressKey . '_imported', 0),
            'skipped'  => (int) Cache::get($this->progressKey . '_skipped', 0),
            'failed'   => (int) Cache::get($this->progressKey . '_failed', 0),
            'created'  => (int) Cache::get($this->progressKey . '_created', 0),
            'updated'  => (int) Cache::get($this->progressKey . '_updated', 0),
            'status'   => $status,
        ];
        if ($message !== null) {
            $progress['message'] = $message;
        }

        Cache::put($this->progressKey, $progress, 86400);
    }

    /** After the last chunk: the outcome reflects every row. */
    public function finalizeProgress(): void
    {
        try {
            $this->flushProgress();
            $this->publishFinalProgress();
        } finally {
            // Every chunk has run: the store can start another import.
            $this->releaseImportLock();
        }
    }

    private function publishFinalProgress(): void
    {
        if (Cache::get($this->progressKey . "_cancel")) {
            $this->publishProgress('cancelled');

            return;
        }

        $imported = (int) Cache::get($this->progressKey . '_imported', 0);
        $failed   = (int) Cache::get($this->progressKey . '_failed', 0);
        $skipped  = (int) Cache::get($this->progressKey . '_skipped', 0);

        // Import wizard: "failed" only when every row failed. Skipped rows
        // (existing products without Overwrite, variant rows) are a finished
        // import, as BigCommerce reports them: "0 imported, 10 skipped".
        // The original import keeps its rule unchanged.
        $allFailed = $this->isMapped()
            ? $imported === 0 && $skipped === 0 && $failed > 0
            : $imported === 0 && ($failed > 0 || $skipped > 0);

        $status = match (true) {
            $allFailed                  => 'failed',
            $failed > 0 || $skipped > 0 => 'completed_with_errors',
            default                     => 'completed',
        };

        $this->publishProgress($status);
    }

    /** The import stopped (a chunk job threw). */
    public function markFailed(\Throwable $e): void
    {
        try {
            report($e);
            $this->publishProgress('failed', 'The import stopped because of an unexpected error. No further rows were processed.');
        } finally {
            // A chunk failed for good and the rest of the chain will not run.
            $this->releaseImportLock();
        }
    }

    /**
     * Errors that come from the database connection itself (no database
     * selected, access denied, server gone), as opposed to a bad row.
     */
    public static function isConnectionFailure(\Throwable $e): bool
    {
        $previous = $e;
        while ($previous !== null) {
            if ($previous instanceof \PDOException || $previous instanceof \Illuminate\Database\QueryException) {
                $sqlState = (string) ($previous->errorInfo[0] ?? $previous->getCode());
                $driverCode = (int) ($previous->errorInfo[1] ?? 0);
                if (str_starts_with($sqlState, '08')
                    || in_array($driverCode, [1044, 1045, 1046, 1049, 2002, 2003, 2006, 2013], true)
                    || preg_match('/No database selected|Access denied for user|server has gone away/i', $previous->getMessage())) {
                    return true;
                }
            }
            $previous = $previous->getPrevious();
        }

        return false;
    }

    /**
     * Try a list of possible header keys and return the first non-empty value.
     */
    private function getField(array $data, array $possibleKeys, $default = null)
    {
        foreach ($possibleKeys as $k) {
            $kNorm = $this->normalizeKey($k);

            // Skip ignored fields
            if (in_array($kNorm, $this->ignoredFields, true)) {
                return null;
            }

            if (array_key_exists($kNorm, $data) && $data[$kNorm] !== null && $data[$kNorm] !== '') {
                return $data[$kNorm];
            }

            // Fallback: snake-like variants
            $kRaw = str_replace([' ', '/', '-'], '_', strtolower(trim($k)));
            if (array_key_exists($kRaw, $data) && $data[$kRaw] !== null && $data[$kRaw] !== '') {
                return $data[$kRaw];
            }
        }

        return $default;
    }

    private function normalizeKey(string $key): string
    {
        $k = trim($key);
        $k = preg_replace('/[\x00-\x1F\x7F\xA0\x{200B}-\x{200D}\x{FEFF}]/u', '', $k);
        $k = str_replace(['\\', '/', '_', '-'], ' ', $k);
        $k = preg_replace('/[^\pL\pN ]/u', ' ', $k);
        $k = preg_replace('/\s+/', ' ', $k);
        return mb_strtolower($k);
    }

    private function resolveCategory($path)
    {
        $segments = array_map('trim', explode('/', (string) $path));
        $parent   = null;

        foreach ($segments as $segment) {
            if ($segment === '') {
                continue;
            }

            $slug = Str::slug($segment);
            $key  = $this->storeId . '_' . ($parent ?: 0) . '_' . $slug;

            if (!isset($this->categoryCache[$key])) {

                // Pehle is store + parent ke against dhoondo
                $category = Category::where('store_id', $this->storeId)
                    ->where('slug', $slug)
                    ->where(function ($q) use ($parent) {
                        if ($parent) {
                            $q->where('parent_id', $parent);
                        } else {
                            $q->whereNull('parent_id')->orWhere('parent_id', 0);
                        }
                    })
                    ->first();

                // Nahi mila to naya banao
                if (!$category) {
                    try {
                        $category = Category::create([
                            'store_id'  => $this->storeId,
                            'name'      => $segment,
                            'slug'      => $slug,
                            'parent_id' => $parent,
                        ]);
                    } catch (\Throwable $e) {
                        $category = Category::where('store_id', $this->storeId)
                            ->where('slug', $slug)
                            ->where(function ($q) use ($parent) {
                                if ($parent) {
                                    $q->where('parent_id', $parent);
                                } else {
                                    $q->whereNull('parent_id')->orWhere('parent_id', 0);
                                }
                            })
                            ->first();

                        if (!$category) {
                            Log::error('Category create failed', [
                                'store_id' => $this->storeId,
                                'name'     => $segment,
                                'slug'     => $slug,
                                'parent'   => $parent,
                                'error'    => $e->getMessage(),
                            ]);

                            // fallback
                            $category = Category::firstOrCreate(
                                [
                                    'store_id'  => $this->storeId,
                                    'slug'      => 'uncategorized-' . $this->storeId,
                                    'parent_id' => null,
                                ],
                                [
                                    'name' => 'Uncategorized',
                                ]
                            );
                        }
                    }
                }

                $this->categoryCache[$key] = $category->id;
            }

            $parent = $this->categoryCache[$key];
        }

        // Agar bilkul empty path aaya
        if (!$parent) {
            $fallbackKey = $this->storeId . '_0_uncategorized';
            if (!isset($this->categoryCache[$fallbackKey])) {
                $cat = Category::firstOrCreate(
                    [
                        'store_id'  => $this->storeId,
                        'slug'      => 'uncategorized-' . $this->storeId,
                        'parent_id' => null,
                    ],
                    [
                        'name' => 'Uncategorized',
                    ]
                );
                $this->categoryCache[$fallbackKey] = $cat->id;
            }
            $parent = $this->categoryCache[$fallbackKey];
        }

        return $parent;
    }

    private function normalizeSku($sku): ?string
    {
        if ($sku === null) {
            return null;
        }

        $sku = (string) $sku;

        // Remove invisible / special whitespace characters
        $sku = preg_replace('/[\x00-\x1F\x7F\xA0\x{200B}-\x{200D}\x{FEFF}]/u', '', $sku);

        // Trim normal whitespace
        $sku = trim($sku);

        // Make SKU comparison case-insensitive
        $sku = strtoupper($sku);

        return $sku !== '' ? $sku : null;
    }

    private function toBool($val)
    {
        return in_array(strtolower(trim((string) $val)), ['yes', 'y', '1', 'true'], true);
    }
}
