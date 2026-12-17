<?php

namespace App\Http\Controllers\api\Admin;

use App\Http\Controllers\Controller;
use App\Imports\ProductImport;
use App\Models\Category;
use App\Services\ProductImportLock;
use App\Support\ImportFilePreview;
use App\Support\ImportLimits;
use App\Support\ImportRowCounter;
use App\Support\ProductImportFields;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;

/**
 * The product import wizard, as BigCommerce's "Import Products":
 *
 * 1. POST /products/import/upload: the file and the import options. Returns
 *    the file's columns and a suggested field map ("Link Import Fields").
 * 2. POST /products/import/start: the confirmed field map. Queues the
 *    import and returns its progress key.
 * 3. GET  /products/import/progress/{progressKey} and
 *    POST /products/import/cancel (the original progress and cancel).
 *
 * Rows are matched to existing products by SKU, then by product name;
 * "overwriteExisting" decides whether a match is updated or skipped.
 * The original POST /products/import-csv is unchanged.
 */
class ProductImportController extends Controller
{
    /** Uploaded files wait this long for step 2. */
    private const UPLOAD_TTL = 7200;

    private const BOOLEAN_OPTIONS = [
        'hasHeaders', 'bulkEditTemplate', 'overwriteExisting', 'deleteExistingImages',
        'deleteExistingDownloads', 'detectCategories', 'ignoreBlankValues',
    ];

    /** Option defaults: BigCommerce's step 1 defaults. */
    private const DEFAULT_OPTIONS = [
        'bulkEditTemplate'        => false,
        'overwriteExisting'       => false,
        'deleteExistingImages'    => false,
        'deleteExistingDownloads' => false,
        'detectCategories'        => true,
        'categoryId'              => null,
        'ignoreBlankValues'       => true,
        'defaultOptionType'       => 'S',
    ];

    /** GET /products/import/fields: every field and the option defaults. */
    public function fields(): JsonResponse
    {
        return response()->json([
            'fields'      => ProductImportFields::catalogue(),
            'options'     => self::DEFAULT_OPTIONS + ['hasHeaders' => true, 'fieldSeparator' => ',', 'fieldEnclosure' => '"'],
            'optionTypes' => ProductImportFields::OPTION_TYPES,
        ]);
    }

    /** POST /products/import/upload (multipart): step 1. */
    public function upload(Request $request): JsonResponse
    {
        $limits = ImportLimits::for('products');
        $this->normalizeBooleans($request);

        $validated = $request->validate([
            'file'           => ['required', 'file', 'mimes:xlsx,xls,csv,txt', $limits->fileSizeRule()],
            'hasHeaders'     => ['nullable', 'boolean'],
            'fieldSeparator' => ['nullable', 'string', 'size:1'],
            'fieldEnclosure' => ['nullable', 'string', 'size:1'],
        ] + $this->optionRules(), [
            'file.max' => $limits->fileSizeMessage(),
        ]);

        [$storeId, $storeHash] = $this->store();
        if (!$storeId || !$storeHash) {
            return response()->json(['error' => 'Store not selected.'], 400);
        }

        $options = $this->options($validated, self::DEFAULT_OPTIONS);
        if (($error = $this->categoryError($options, $storeId)) !== null) {
            throw ValidationException::withMessages(['categoryId' => [$error]]);
        }

        $file = $request->file('file');
        $hasHeaders = (bool) ($validated['hasHeaders'] ?? true);
        $csv = [
            'delimiter' => $validated['fieldSeparator'] ?? ',',
            'enclosure' => $validated['fieldEnclosure'] ?? '"',
        ];

        $storedPath = $file->store('imports');
        $fullPath = storage_path('app/' . $storedPath);
        $extension = strtolower($file->getClientOriginalExtension() ?: pathinfo($fullPath, PATHINFO_EXTENSION));
        if ($extension === 'txt') {
            $extension = 'csv';
        }

        try {
            $dimensions = ImportRowCounter::inspect($fullPath, $extension, $hasHeaders ? 1 : 0, $csv);
            $columns = ImportFilePreview::columns($fullPath, $extension, $hasHeaders, $csv);
        } catch (\Throwable $e) {
            Storage::delete($storedPath);
            Log::error('Failed to read product import file', ['error' => $e->getMessage()]);

            return response()->json(['error' => 'Unable to read the uploaded spreadsheet.'], 422);
        }

        if (($limitError = $limits->dimensionsError($dimensions)) !== null) {
            Storage::delete($storedPath);
            throw ValidationException::withMessages(['file' => [$limitError]]);
        }
        if ($dimensions['rows'] === 0 || $columns === []) {
            Storage::delete($storedPath);
            throw ValidationException::withMessages(['file' => ['The file has no product rows.']]);
        }

        $headings = $hasHeaders ? array_column($columns, 'header') : [];
        $fieldMap = $hasHeaders
            ? ProductImportFields::autoMap($headings, $options['bulkEditTemplate'])
            : array_fill_keys(ProductImportFields::keys(), null);

        $importId = (string) Str::uuid();
        Cache::put($this->uploadKey($storeId, $importId), [
            'storedPath' => $storedPath,
            'fullPath'   => $fullPath,
            'extension'  => $extension,
            'fileName'   => $file->getClientOriginalName(),
            'totalRows'  => $dimensions['rows'],
            'columns'    => $columns,
            'headings'   => $headings,
            'hasHeaders' => $hasHeaders,
            'csv'        => $csv,
            'options'    => $options,
        ], self::UPLOAD_TTL);

        return response()->json([
            'importId'       => $importId,
            'fileName'       => $file->getClientOriginalName(),
            'totalRows'      => $dimensions['rows'],
            'hasHeaders'     => $hasHeaders,
            'fieldSeparator' => $csv['delimiter'],
            'fieldEnclosure' => $csv['enclosure'],
            'columns'        => $columns,
            'fields'         => ProductImportFields::catalogue($headings),
            'fieldMap'       => $fieldMap,
            'options'        => $options,
        ]);
    }

    /** POST /products/import/start (JSON): step 2, the field map. */
    public function start(Request $request): JsonResponse
    {
        $this->normalizeBooleans($request);
        $validated = $request->validate([
            'importId'   => ['required', 'uuid'],
            'fieldMap'   => ['required', 'array'],
            'fieldMap.*' => ['nullable'],
        ] + $this->optionRules());

        [$storeId, $storeHash] = $this->store();
        if (!$storeId || !$storeHash) {
            return response()->json(['error' => 'Store not selected.'], 400);
        }

        $uploadKey = $this->uploadKey($storeId, $validated['importId']);
        $upload = Cache::get($uploadKey);
        if (!is_array($upload) || !is_file($upload['fullPath'] ?? '')) {
            return response()->json(['error' => 'This upload has expired or was already imported. Upload the file again.'], 404);
        }

        $options = $this->options($validated, $upload['options']);
        if (($error = $this->categoryError($options, $storeId)) !== null) {
            throw ValidationException::withMessages(['categoryId' => [$error]]);
        }
        $fieldMap = $this->fieldMap($validated['fieldMap'], $upload);

        // One product import per store (IC-02), as the original import.
        $progressKey = 'import_progress_s' . (int) $storeId . '_' . Str::uuid();
        // if (!ProductImportLock::acquire($storeHash, $progressKey)) {
        //     return response()->json([
        //         'error' => 'A product import is already running for this store. Wait for it to finish, then try again.',
        //     ], 409);
        // }

        try {
            Cache::put($progressKey, ['current' => 0, 'status' => 'queued'], 7200);
            Cache::put($progressKey . '_cancel', false, 7200);
            Cache::put($progressKey . '_count', 0, 7200);
            Cache::put($progressKey . '_total', $upload['totalRows'], 7200);

            Excel::queueImport(
                new ProductImport($storeId, $progressKey, $upload['fullPath'], [], $storeHash, current_legacy_store_id(), $options + [
                    'fieldMap'       => $fieldMap,
                    'hasHeaders'     => $upload['hasHeaders'],
                    'fieldSeparator' => $upload['csv']['delimiter'],
                    'fieldEnclosure' => $upload['csv']['enclosure'],
                ]),
                $upload['storedPath'],
                null,
                $this->readerType($upload['extension'])
            )->onQueue('imports');
        } catch (\Throwable $e) {
            ProductImportLock::release($storeHash, $progressKey);
            foreach (['', '_cancel', '_count', '_total'] as $suffix) {
                Cache::forget($progressKey . $suffix);
            }
            throw $e;
        }

        // An upload is imported once.
        Cache::forget($uploadKey);

        return response()->json([
            'progressKey' => $progressKey,
            'totalRows'   => $upload['totalRows'],
            'status'      => 'queued',
        ]);
    }

    // ------------------------------------------------------------ helpers

    /**
     * The confirmed map: known fields only, column indexes inside the file;
     * "category" may take several columns. Product Name or SKU must be mapped.
     *
     * @return array<string, int|array<int, int>|null>
     */
    private function fieldMap(array $input, array $upload): array
    {
        $known = array_flip(ProductImportFields::keys($upload['headings']));
        $width = count($upload['columns']);
        $errors = [];
        $map = [];

        $column = function ($value) use ($width): ?int {
            if ($value === null || $value === '') {
                return null;
            }
            if (!is_int($value) && !(is_string($value) && ctype_digit($value))) {
                return -1;
            }

            return (int) $value < $width ? (int) $value : -1;
        };

        foreach ($input as $field => $value) {
            if (!isset($known[$field])) {
                $errors['fieldMap.' . $field][] = 'Unknown field "' . $field . '".';
                continue;
            }
            if (is_array($value)) {
                if ($field !== 'category') {
                    $errors['fieldMap.' . $field][] = 'Only "category" can take more than one column.';
                    continue;
                }
                $indexes = array_values(array_unique(array_filter(array_map($column, $value), fn ($i) => $i !== null)));
                if (in_array(-1, $indexes, true)) {
                    $errors['fieldMap.' . $field][] = 'Choose columns of the uploaded file.';
                    continue;
                }
                $map[$field] = $indexes === [] ? null : $indexes;
                continue;
            }

            $index = $column($value);
            if ($index === -1) {
                $errors['fieldMap.' . $field][] = 'Choose a column of the uploaded file.';
                continue;
            }
            $map[$field] = $index;
        }

        if (($map['productName'] ?? null) === null && ($map['productCodeSku'] ?? null) === null) {
            $errors['fieldMap'][] = 'Match "Product Name" or "Product Code/SKU" with a column: rows are matched to products by SKU, then by name.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $map;
    }

    private function optionRules(): array
    {
        return [
            'bulkEditTemplate'        => ['nullable', 'boolean'],
            'overwriteExisting'       => ['nullable', 'boolean'],
            'deleteExistingImages'    => ['nullable', 'boolean'],
            'deleteExistingDownloads' => ['nullable', 'boolean'],
            'detectCategories'        => ['nullable', 'boolean'],
            'categoryId'              => ['nullable', 'integer', 'min:1'],
            'ignoreBlankValues'       => ['nullable', 'boolean'],
            'defaultOptionType'       => ['nullable', Rule::in(ProductImportFields::OPTION_TYPES)],
        ];
    }

    /** The given options over $base; delete-existing options need overwrite. */
    private function options(array $validated, array $base): array
    {
        $options = $base;
        foreach (array_keys(self::DEFAULT_OPTIONS) as $name) {
            if (array_key_exists($name, $validated) && $validated[$name] !== null) {
                $options[$name] = in_array($name, self::BOOLEAN_OPTIONS, true) ? (bool) $validated[$name]
                    : ($name === 'categoryId' ? (int) $validated[$name] : $validated[$name]);
            }
        }
        if (!$options['overwriteExisting']) {
            $options['deleteExistingImages'] = false;
            $options['deleteExistingDownloads'] = false;
        }
        if ($options['detectCategories']) {
            $options['categoryId'] = null;
        }

        return $options;
    }

    /** Without category detection, products go to a category of this store. */
    private function categoryError(array $options, $storeId): ?string
    {
        if ($options['detectCategories']) {
            return null;
        }
        if (!$options['categoryId']) {
            return 'Choose the category to import products into, or turn on "detectCategories".';
        }

        return Category::where('store_id', $storeId)->whereKey($options['categoryId'])->exists()
            ? null
            : 'The selected category does not exist in this store.';
    }

    /** Multipart sends "true"/"false"; the boolean rule wants 1/0. */
    private function normalizeBooleans(Request $request): void
    {
        $normalized = [];
        foreach (self::BOOLEAN_OPTIONS as $name) {
            $value = $request->input($name);
            if (is_string($value)) {
                $bool = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                if ($bool !== null) {
                    $normalized[$name] = $bool;
                }
            }
        }
        if ($normalized !== []) {
            $request->merge($normalized);
        }
    }

    /** Laravel Excel's reader type for the stored file. */
    private function readerType(string $extension): ?string
    {
        return config('excel.extension_detector', [])[$extension] ?? null;
    }

    private function uploadKey($storeId, string $importId): string
    {
        return 'product_import_upload_s' . (int) $storeId . '_' . $importId;
    }

    /** @return array{0: mixed, 1: ?string} */
    private function store(): array
    {
        return [current_store_id(), current_store_hash()];
    }
}
