<?php

namespace App\Http\Controllers\api\Admin;

use App\Http\Controllers\Controller;
use App\Imports\OrderTrackingMappedImport;
use App\Services\StoreImportLock;
use App\Support\ImportFilePreview;
use App\Support\ImportLimits;
use App\Support\ImportRowCounter;
use App\Support\TrackingCarriers;
use App\Support\TrackingImportFields;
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
 * The tracking-number import wizard, as BigCommerce's Orders > Tracking
 * numbers:
 *
 * 1. POST /tracking/import/upload: the file and the import details
 *    ("Update order status to", "Override existing details", headers,
 *    separator, enclosure). Returns the file's columns and a suggested map.
 * 2. POST /tracking/import/start: the linked fields ("Link import fields")
 *    and "Start import". Queues the import and returns its progress key.
 * 3. GET  /tracking/import/progress/{progressKey}: the results, and
 *    GET  /tracking/import/report/{progressKey}?type=duplicates|failures|warnings:
 *    the "More Information" lines.
 *
 * Also GET /tracking/import/fields (statuses, carriers, defaults) and
 * GET /tracking/import/template (BigCommerce's sample file).
 *
 * The original POST /tracking/import is unchanged.
 */
class OrderTrackingImportWizardController extends Controller
{
    private const UPLOAD_TTL = 7200;

    private const BOOLEAN_OPTIONS = ['hasHeaders', 'overrideExisting'];

    /** Report popups: type => [outcome, title, description]. */
    private const REPORTS = [
        'duplicates' => ['skipped', 'Duplicate Records', 'The following records were not imported because they already exist.'],
        'failures'   => ['failed', 'Invalid Records', 'The following lines were not imported because they contain invalid or missing data.'],
        'warnings'   => [null, 'Import Warnings', 'The following records were imported, however not all information was able to be imported successfully.'],
    ];

    /** GET /tracking/import/fields */
    public function fields(): JsonResponse
    {
        $limits = ImportLimits::for('tracking');

        return response()->json([
            'fields'   => TrackingImportFields::catalogue(),
            'statuses' => TrackingImportFields::statusOptions(),
            'carriers' => TrackingCarriers::catalogue(),
            'options'  => [
                'statusToSet'      => TrackingImportFields::DEFAULT_STATUS,
                'overrideExisting' => false,
                'hasHeaders'       => true,
                'fieldSeparator'   => ',',
                'fieldEnclosure'   => '"',
            ],
            'maxFileSizeKb' => $limits->maxFileSizeKb,
        ]);
    }

    /** GET /tracking/import/template: BigCommerce's tracking-number-import.csv. */
    public function template()
    {
        $csv = implode("\n", [
            'order_number,tracking_number,tracking_carrier',
            '100,1Z999AA10123456784,ups',
            '101,9400111899223857481234,usps',
            '102,123456789012,fedex',
        ]) . "\n";

        return response($csv, 200, [
            'Content-Type'        => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="tracking-number-import.csv"',
        ]);
    }

    /** POST /tracking/import/upload (multipart): step 1. */
    public function upload(Request $request): JsonResponse
    {
        $limits = ImportLimits::for('tracking');
        $this->normalizeBooleans($request);

        $validated = $request->validate([
            'file'             => ['required', 'file', 'mimes:csv,txt,xlsx,xls', $limits->fileSizeRule()],
            'statusToSet'      => ['nullable', 'string', Rule::in(array_keys(TrackingImportFields::STATUSES))],
            'overrideExisting' => ['nullable', 'boolean'],
            'hasHeaders'       => ['nullable', 'boolean'],
            'fieldSeparator'   => ['nullable', 'string', 'size:1'],
            'fieldEnclosure'   => ['nullable', 'string', 'size:1'],
        ], [
            'file.max' => $limits->fileSizeMessage(),
        ]);

        [$storeId, $storeHash] = [current_store_id(), current_store_hash()];
        if (!$storeId || !$storeHash) {
            return response()->json(['error' => 'Store not selected.'], 400);
        }

        // Left out: BigCommerce's default, "Shipped". Sent empty: "-- Do not update --".
        $statusToSet = $request->exists('statusToSet')
            ? (($validated['statusToSet'] ?? null) ?: null)
            : TrackingImportFields::DEFAULT_STATUS;
        $options = [
            'statusToSet'      => $statusToSet,
            'overrideExisting' => (bool) ($validated['overrideExisting'] ?? false),
        ];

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
            Log::error('Failed to read tracking number import file', ['error' => $e->getMessage()]);

            return response()->json(['error' => 'Unable to read the uploaded spreadsheet.'], 422);
        }

        if (($limitError = $limits->dimensionsError($dimensions)) !== null) {
            Storage::delete($storedPath);
            throw ValidationException::withMessages(['file' => [$limitError]]);
        }
        if ($dimensions['rows'] === 0 || $columns === []) {
            Storage::delete($storedPath);
            throw ValidationException::withMessages(['file' => ['The file has no tracking number rows.']]);
        }

        $fieldMap = $hasHeaders
            ? TrackingImportFields::autoMap(array_column($columns, 'header'))
            : array_fill_keys(TrackingImportFields::keys(), null);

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
            'fields'         => TrackingImportFields::catalogue(),
            'fieldMap'       => $fieldMap,
            'options'        => $options,
        ]);
    }

    /** POST /tracking/import/start (JSON): step 2 ("Link import fields") and "Start import". */
    public function start(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'importId'   => ['required', 'uuid'],
            'fieldMap'   => ['required', 'array'],
            'fieldMap.*' => ['nullable'],
        ]);

        [$storeId, $storeHash] = [current_store_id(), current_store_hash()];
        if (!$storeId || !$storeHash) {
            return response()->json(['error' => 'Store not selected.'], 400);
        }

        $uploadKey = $this->uploadKey($storeId, $validated['importId']);
        $upload = Cache::get($uploadKey);
        if (!is_array($upload) || !is_file($upload['fullPath'] ?? '')) {
            return response()->json(['error' => 'This upload has expired or was already imported. Upload the file again.'], 404);
        }

        $fieldMap = $this->fieldMap($validated['fieldMap'], count($upload['columns']));

        $progressKey = 'tracking_import_progress_s' . (int) $storeId . '_' . Str::uuid();
        if (!StoreImportLock::acquire(OrderTrackingMappedImport::LOCK_KIND, $storeHash, $progressKey)) {
            return response()->json([
                'error' => 'A tracking number import is already running for this store. Wait for it to finish, then try again.',
            ], 409);
        }

        try {
            Cache::put($progressKey, [
                'current' => 0, 'total' => $upload['totalRows'], 'imported' => 0, 'updated' => 0,
                'duplicates' => 0, 'failures' => 0, 'warnings' => 0, 'status' => 'queued',
            ], 86400);
            Cache::put($progressKey . '_cancel', false, 86400);
            Cache::put($progressKey . '_count', 0, 86400);
            Cache::put($progressKey . '_total', $upload['totalRows'], 86400);
            Cache::put($progressKey . '_meta', ['hasHeaders' => $upload['hasHeaders'], 'fileName' => $upload['fileName']], 86400);

            Excel::queueImport(
                new OrderTrackingMappedImport((int) $storeId, $progressKey, $storeHash, $upload['options'] + [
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
            StoreImportLock::release(OrderTrackingMappedImport::LOCK_KIND, $storeHash, $progressKey);
            foreach (['', '_cancel', '_count', '_total', '_meta'] as $suffix) {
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

    /** GET /tracking/import/progress/{progressKey}: the results page. */
    public function progress(string $progressKey): JsonResponse
    {
        $progress = $this->isOwnProgressKey($progressKey) ? Cache::get($progressKey) : null;
        if (!is_array($progress)) {
            return response()->json(['current' => 0, 'status' => 'unknown', 'message' => 'Progress not found.'], 404);
        }

        $progress['total'] = (int) Cache::get($progressKey . '_total', $progress['total'] ?? 0);
        foreach (['current', 'imported', 'updated', 'duplicates', 'failures', 'warnings'] as $count) {
            $progress[$count] = (int) ($progress[$count] ?? 0);
        }
        $progress['finished'] = in_array($progress['status'] ?? null, ['completed', 'completed_with_errors', 'failed', 'cancelled'], true);

        // Staff log once, when the dashboard sees the import finished (the
        // queue worker has no staff user).
        if ($progress['finished'] && Cache::add($progressKey . '_staff_logged', true, 86400)) {
            $imported = $progress['imported'];
            $notImported = $progress['duplicates'] + $progress['failures'];
            \App\Services\StoreLogService::staffAction(
                'Imported ' . $imported . ' tracking ' . ($imported === 1 ? 'number' : 'numbers')
                    . ($notImported > 0 ? ' (' . $notImported . ' ' . ($notImported === 1 ? 'line' : 'lines') . ' not imported)' : ''),
                'tracking_import',
                'Order',
                null,
                null,
                [
                    'imported' => $imported, 'updated' => $progress['updated'], 'duplicates' => $progress['duplicates'],
                    'failures' => $progress['failures'], 'warnings' => $progress['warnings'],
                    'total' => $progress['total'], 'status' => $progress['status'],
                ]
            );
        }

        return response()->json($progress);
    }

    /** GET /tracking/import/report/{progressKey}?type=duplicates|failures|warnings: "More Information". */
    public function report(Request $request, string $progressKey): JsonResponse
    {
        $validated = $request->validate([
            'type' => ['required', 'string', Rule::in(array_keys(self::REPORTS))],
        ]);
        if (!$this->isOwnProgressKey($progressKey) || !Cache::has($progressKey)) {
            return response()->json(['error' => 'Report not found.'], 404);
        }

        [$outcome, $title, $description] = self::REPORTS[$validated['type']];
        $headerRows = (Cache::get($progressKey . '_meta')['hasHeaders'] ?? true) ? 1 : 0;

        $records = [];
        if ($outcome === null) {
            foreach (Cache::get($progressKey . '_warnings', []) as $warning) {
                $records[] = [
                    'line'   => (int) $warning['row'] - $headerRows,
                    'text'   => '',
                    'reason' => (string) $warning['warning'],
                ];
            }
        } else {
            foreach (Cache::get($progressKey . '_errors', []) as $error) {
                if (($error['outcome'] ?? null) !== $outcome) {
                    continue;
                }
                $records[] = [
                    'line'           => (int) $error['row'] - $headerRows,
                    // Duplicates show the order and tracking number; invalid lines the whole line, as BigCommerce.
                    'text'           => $outcome === 'skipped'
                        ? trim(($error['orderNumber'] ?? '') . ' ' . ($error['trackingNumber'] ?? ''))
                        : (string) ($error['line'] ?? ''),
                    'reason'         => (string) ($error['error'] ?? ''),
                    'orderNumber'    => (string) ($error['orderNumber'] ?? ''),
                    'trackingNumber' => (string) ($error['trackingNumber'] ?? ''),
                ];
            }
        }

        return response()->json([
            'type'        => $validated['type'],
            'title'       => $title,
            'description' => $description,
            'records'     => $records,
        ]);
    }

    // ------------------------------------------------------------ helpers

    /**
     * The linked fields: column indexes inside the file. "Order number" and
     * "Tracking number" must be linked; one column may feed two fields, as
     * BigCommerce allows.
     *
     * @return array<string, int|null>
     */
    private function fieldMap(array $input, int $width): array
    {
        $known = array_flip(TrackingImportFields::keys());
        $errors = [];
        $map = array_fill_keys(TrackingImportFields::keys(), null);

        foreach ($input as $field => $value) {
            if (!isset($known[$field])) {
                $errors['fieldMap.' . $field][] = 'Unknown field "' . $field . '".';
                continue;
            }
            // "Ignore"
            if ($value === null || $value === '' || $value === -1 || $value === '-1') {
                continue;
            }
            if (!(is_int($value) || (is_string($value) && ctype_digit($value))) || (int) $value >= $width) {
                $errors['fieldMap.' . $field][] = 'Choose a column of the uploaded file.';
                continue;
            }
            $map[$field] = (int) $value;
        }

        // BigCommerce checks one required field at a time, Order number first.
        if ($errors === []) {
            foreach (array_keys(TrackingImportFields::REQUIRED) as $field) {
                if ($map[$field] === null) {
                    $errors['fieldMap.' . $field][] = TrackingImportFields::notLinkedMessage($field);
                    break;
                }
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $map;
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
        return preg_match('/^tracking_import_progress_s' . (int) current_store_id() . '_[0-9a-f-]{36}$/', $progressKey) === 1;
    }

    private function uploadKey($storeId, string $importId): string
    {
        return 'tracking_import_upload_s' . (int) $storeId . '_' . $importId;
    }

     private static function isOwnImportProgressKey($progressKey): bool
    {
        return is_string($progressKey)
            && preg_match('/^import_progress_s' . (int) current_store_id() . '_[0-9a-f-]{36}$/', $progressKey) === 1;
    }
        public function cancelImport(Request $request)
    {
        // progressKey (import wizard) or progress_key (original contract).
        $progressKey = $request->input('progressKey', $request->input('progress_key'));

        if (!$progressKey) {
            return response()->json(['error' => 'Progress key is required.'], 400);
        }
        if (!self::isOwnProgressKey($progressKey)) {
            return response()->json(['error' => 'Progress not found.'], 404);
        }

        // Set cancel flag
        Cache::put($progressKey . "_cancel", true, 7200);

        // Staff action log once per import (repeat cancel clicks are not logged again).
        if (Cache::add($progressKey . '_staff_cancel_logged', true, 7200)) {
            $importedSoFar = (int) Cache::get($progressKey . '_count', 0);
            \App\Services\StoreLogService::staffAction(
                'Tracking import cancelled (' . $importedSoFar . ' '
                    . ($importedSoFar === 1 ? 'tracking' : 'Tracking') . ' imported before cancel)',
                'tracking_import_cancel',
                'Tracking',
                null,
                null,
                ['imported' => $importedSoFar, 'total' => (int) Cache::get($progressKey . '_total', 0)]
            );
        }

        return response()->json([
            'status' => 'cancel_requested'
        ]);
    }

}

