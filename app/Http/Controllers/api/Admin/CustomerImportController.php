<?php

namespace App\Http\Controllers\api\Admin;

use App\Http\Controllers\Controller;
use App\Imports\CustomerMappedImport;
use App\Services\StoreImportLock;
use App\Support\CustomerImportFields;
use App\Support\ImportFilePreview;
use App\Support\ImportLimits;
use App\Support\ImportRowCounter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;

/**
 * The customer import wizard, as BigCommerce's Customers > Import:
 *
 * 1. POST /customers/import/upload: the file and the import details
 *    ("bulkEditTemplate", "overwriteExisting", headers, separator,
 *    enclosure). Returns the file's columns and a suggested field map.
 * 2. POST /customers/import/start: the confirmed field map ("Link Import
 *    Fields"). Queues the import and returns its progress key.
 * 3. GET  /customers/import/progress/{progressKey} and
 *    POST /customers/import/cancel.
 *
 * The original POST /customers/import is unchanged.
 */
class CustomerImportController extends Controller
{
    private const UPLOAD_TTL = 7200;

    private const BOOLEAN_OPTIONS = ['hasHeaders', 'bulkEditTemplate', 'overwriteExisting'];

    private const DEFAULT_OPTIONS = [
        'bulkEditTemplate'  => false,
        'overwriteExisting' => false,
    ];

    /** GET /customers/import/fields */
    public function fields(): JsonResponse
    {
        return response()->json([
            'fields'  => CustomerImportFields::catalogue(),
            'options' => self::DEFAULT_OPTIONS + ['hasHeaders' => true, 'fieldSeparator' => ',', 'fieldEnclosure' => '"'],
        ]);
    }

    /** POST /customers/import/upload (multipart): step 1. */
    public function upload(Request $request): JsonResponse
    {
        $limits = ImportLimits::for('customers');
        $this->normalizeBooleans($request);

        $validated = $request->validate([
            'file'              => ['required', 'file', 'mimes:xlsx,xls,csv,txt', $limits->fileSizeRule()],
            'hasHeaders'        => ['nullable', 'boolean'],
            'fieldSeparator'    => ['nullable', 'string', 'size:1'],
            'fieldEnclosure'    => ['nullable', 'string', 'size:1'],
            'bulkEditTemplate'  => ['nullable', 'boolean'],
            'overwriteExisting' => ['nullable', 'boolean'],
        ], [
            'file.max' => $limits->fileSizeMessage(),
        ]);

        [$storeId, $storeHash] = $this->store();
        if (!$storeId || !$storeHash) {
            return response()->json(['error' => 'Store not selected.'], 400);
        }

        $options = $this->options($validated, self::DEFAULT_OPTIONS);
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
            Log::error('Failed to read customer import file', ['error' => $e->getMessage()]);

            return response()->json(['error' => 'Unable to read the uploaded spreadsheet.'], 422);
        }

        if (($limitError = $limits->dimensionsError($dimensions)) !== null) {
            Storage::delete($storedPath);
            throw ValidationException::withMessages(['file' => [$limitError]]);
        }
        if ($dimensions['rows'] === 0 || $columns === []) {
            Storage::delete($storedPath);
            throw ValidationException::withMessages(['file' => ['The file has no customer rows.']]);
        }

        $headings = $hasHeaders ? array_column($columns, 'header') : [];
        $fieldMap = $hasHeaders
            ? CustomerImportFields::autoMap($headings, $options['bulkEditTemplate'])
            : array_fill_keys(CustomerImportFields::keys(), null);

        $importId = (string) Str::uuid();
        Cache::put($this->uploadKey($storeId, $importId), [
            'storedPath' => $storedPath,
            'fullPath'   => $fullPath,
            'extension'  => $extension,
            'fileName'   => $file->getClientOriginalName(),
            'totalRows'  => $dimensions['rows'],
            'columns'    => $columns,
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
            'fields'         => CustomerImportFields::catalogue(),
            'fieldMap'       => $fieldMap,
            'options'        => $options,
        ]);
    }

    /** POST /customers/import/start (JSON): step 2, the field map. */
    public function start(Request $request): JsonResponse
    {
        $this->normalizeBooleans($request);
        $validated = $request->validate([
            'importId'          => ['required', 'uuid'],
            'fieldMap'          => ['required', 'array'],
            'fieldMap.*'        => ['nullable'],
            'bulkEditTemplate'  => ['nullable', 'boolean'],
            'overwriteExisting' => ['nullable', 'boolean'],
        ]);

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
        $fieldMap = $this->fieldMap($validated['fieldMap'], count($upload['columns']), $options);

        $progressKey = 'customer_import_progress_s' . (int) $storeId . '_' . Str::uuid();
        if (!StoreImportLock::acquire(CustomerMappedImport::LOCK_KIND, $storeHash, $progressKey)) {
            return response()->json([
                'error' => 'A customer import is already running for this store. Wait for it to finish, then try again.',
            ], 409);
        }

        try {
            Cache::put($progressKey, ['current' => 0, 'total' => $upload['totalRows'], 'status' => 'queued'], 86400);
            Cache::put($progressKey . '_cancel', false, 86400);
            Cache::put($progressKey . '_count', 0, 86400);
            Cache::put($progressKey . '_total', $upload['totalRows'], 86400);

            Excel::queueImport(
                new CustomerMappedImport((int) $storeId, $progressKey, $storeHash, $options + [
                    'fieldMap'       => $fieldMap,
                    'hasHeaders'     => $upload['hasHeaders'],
                    'fieldSeparator' => $upload['csv']['delimiter'],
                    'fieldEnclosure' => $upload['csv']['enclosure'],
                ]),
                $upload['storedPath'],
                null,
                config('excel.extension_detector', [])[$upload['extension']] ?? null
            )->onQueue('imports');
        } catch (\Throwable $e) {
            StoreImportLock::release(CustomerMappedImport::LOCK_KIND, $storeHash, $progressKey);
            foreach (['', '_cancel', '_count', '_total'] as $suffix) {
                Cache::forget($progressKey . $suffix);
            }
            throw $e;
        }

        Cache::forget($uploadKey);

        return response()->json([
            'progressKey' => $progressKey,
            'totalRows'   => $upload['totalRows'],
            'status'      => 'queued',
        ]);
    }

    /** GET /customers/import/progress/{progressKey} */
    public function progress(string $progressKey): JsonResponse
    {
        if (!$this->isOwnProgressKey($progressKey)) {
            return response()->json(['current' => 0, 'status' => 'unknown', 'message' => 'Progress not found.'], 404);
        }

        $progress = Cache::get($progressKey);
        if (!is_array($progress)) {
            return response()->json(['current' => 0, 'status' => 'unknown', 'message' => 'Progress not found.'], 404);
        }

        $progress['total'] = (int) Cache::get($progressKey . '_total', $progress['total'] ?? 0);
        foreach (['imported', 'skipped', 'failed', 'created', 'updated'] as $outcome) {
            $progress[$outcome] = (int) ($progress[$outcome] ?? 0);
        }
        $progress['errors'] = Cache::get($progressKey . '_errors', []);
        $progress['warnings'] = Cache::get($progressKey . '_warnings', []);

        // Staff log once, when the dashboard sees the import finished (the
        // queue worker has no staff user).
        if (in_array($progress['status'] ?? null, ['completed', 'completed_with_errors', 'failed'], true)
            && Cache::add($progressKey . '_staff_logged', true, 86400)) {
            $imported = (int) $progress['imported'];
            $notImported = (int) $progress['failed'] + (int) $progress['skipped'];
            \App\Services\StoreLogService::staffAction(
                'Imported ' . $imported . ' ' . ($imported === 1 ? 'customer' : 'customers')
                    . ($notImported > 0 ? ' (' . $notImported . ' ' . ($notImported === 1 ? 'row' : 'rows') . ' not imported)' : ''),
                'customer_import',
                'Customer',
                null,
                null,
                [
                    'created' => (int) $progress['created'], 'updated' => (int) $progress['updated'],
                    'failed' => (int) $progress['failed'], 'skipped' => (int) $progress['skipped'],
                    'total' => (int) $progress['total'], 'status' => $progress['status'],
                ]
            );
        }

        return response()->json($progress);
    }

    /** POST /customers/import/cancel */
    public function cancel(Request $request): JsonResponse
    {
        $progressKey = $request->input('progressKey');
        if (!is_string($progressKey) || $progressKey === '') {
            throw ValidationException::withMessages(['progressKey' => ['The progress key is required.']]);
        }
        if (!$this->isOwnProgressKey($progressKey) || !Cache::has($progressKey)) {
            return response()->json(['error' => 'Progress not found.'], 404);
        }

        Cache::put($progressKey . '_cancel', true, 86400);

        if (Cache::add($progressKey . '_staff_cancel_logged', true, 86400)) {
            $processed = (int) Cache::get($progressKey . '_count', 0);
            \App\Services\StoreLogService::staffAction(
                'Customer import cancelled (' . $processed . ' ' . ($processed === 1 ? 'row' : 'rows') . ' processed before cancel)',
                'customer_import_cancel',
                'Customer',
                null,
                null,
                ['processed' => $processed, 'total' => (int) Cache::get($progressKey . '_total', 0)]
            );
        }

        return response()->json(['status' => 'cancelRequested']);
    }

    // ------------------------------------------------------------ helpers

    /**
     * The confirmed map: known fields only, column indexes inside the file.
     * "Email Address" must be mapped, or "Customer ID" with the Bulk Edit
     * template.
     *
     * @return array<string, int|null>
     */
    private function fieldMap(array $input, int $width, array $options): array
    {
        $known = array_flip(CustomerImportFields::keys());
        $errors = [];
        $map = array_fill_keys(CustomerImportFields::keys(), null);

        foreach ($input as $field => $value) {
            if (!isset($known[$field])) {
                $errors['fieldMap.' . $field][] = 'Unknown field "' . $field . '".';
                continue;
            }
            if ($value === null || $value === '') {
                continue;
            }
            if (!(is_int($value) || (is_string($value) && ctype_digit($value))) || (int) $value >= $width) {
                $errors['fieldMap.' . $field][] = 'Choose a column of the uploaded file.';
                continue;
            }
            $map[$field] = (int) $value;
        }

        $canMatchById = $options['bulkEditTemplate'] && $map['customerId'] !== null;
        if ($map['email'] === null && !$canMatchById) {
            $errors['fieldMap'][] = 'Match "Email Address" with a column: customers are matched by email address'
                . ' (or by "Customer ID" with the Bulk Edit template).';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $map;
    }

    private function options(array $validated, array $base): array
    {
        $options = $base;
        foreach (array_keys(self::DEFAULT_OPTIONS) as $name) {
            if (array_key_exists($name, $validated) && $validated[$name] !== null) {
                $options[$name] = (bool) $validated[$name];
            }
        }

        return $options;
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

    private function isOwnProgressKey(string $progressKey): bool
    {
        return preg_match('/^customer_import_progress_s' . (int) current_store_id() . '_[0-9a-f-]{36}$/', $progressKey) === 1;
    }

    private function uploadKey($storeId, string $importId): string
    {
        return 'customer_import_upload_s' . (int) $storeId . '_' . $importId;
    }

    /** @return array{0: mixed, 1: ?string} */
    private function store(): array
    {
        return [current_store_id(), current_store_hash()];
    }
}
