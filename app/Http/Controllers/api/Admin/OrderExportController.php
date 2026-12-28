<?php

namespace App\Http\Controllers\api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderExportFile;
use App\Models\OrderExportTemplate;
use App\Services\OrderExportWriter;
use App\Services\StoreLogService;
use App\Support\ApiCase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Order export: CSV / XML, custom templates and exports kept on the server. */
class OrderExportController extends Controller
{
    /** Private disk: exports hold customer data and are only served by download(). */
    private const DISK = 'local';

    /** GET /api/dashboard/order-exports/options */
    public function options(): JsonResponse
    {
        $storeId = (int) current_store_id();

        return response()->json(['status' => true, 'data' => [
            'formats'   => OrderExportWriter::FORMATS,
            'columns'   => collect(OrderExportWriter::columns($storeId))->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values(),
            'templates' => OrderExportTemplate::query()->where('store_id', $storeId)->orderBy('name')->get()->map($this->templateRow(...)),
        ]]);
    }

    /** POST /api/dashboard/order-exports/templates, PUT .../templates/{id} */
    public function saveTemplate(Request $request, ?int $id = null): JsonResponse
    {
        $storeId = (int) current_store_id();
        $template = $id === null
            ? new OrderExportTemplate(['store_id' => $storeId, 'created_by' => auth('sanctum')->id()])
            : OrderExportTemplate::query()->where('store_id', $storeId)->find($id);
        if (!$template) {
            return response()->json(['status' => false, 'message' => 'Export template not found.'], 404);
        }

        $validated = validator(ApiCase::camelInput($request->all()), [
            'name'      => ['required', 'string', 'max:100', Rule::unique('tenant.order_export_templates', 'name')->where('store_id', $storeId)->ignore($template->id)],
            'format'    => ['nullable', Rule::in(OrderExportWriter::FORMATS)],
            'columns'   => 'required|array|min:1',
            'columns.*' => ['required', 'string', 'distinct', Rule::in(array_keys(OrderExportWriter::columns($storeId)))],
        ])->validate();

        $template->fill([
            'name'    => $validated['name'],
            'format'  => $validated['format'] ?? $template->format ?? 'csv',
            'columns' => array_values($validated['columns']),
        ])->save();

        return response()->json(['status' => true, 'message' => 'Export template saved.', 'data' => $this->templateRow($template)], $id === null ? 201 : 200);
    }

    /** DELETE /api/dashboard/order-exports/templates/{id} */
    public function deleteTemplate(int $id): JsonResponse
    {
        $deleted = OrderExportTemplate::query()->where('store_id', current_store_id())->whereKey($id)->delete();

        return $deleted
            ? response()->json(['status' => true, 'message' => 'Export template deleted.'])
            : response()->json(['status' => false, 'message' => 'Export template not found.'], 404);
    }

    /**
     * POST /api/dashboard/order-exports (also GET orders/export-orders with
     * format, templateId, columns or saveToServer).
     * Returns the file, or its record when saveToServer is true.
     */
    public function export(Request $request, OrderExportWriter $writer)
    {
        $storeId = (int) current_store_id();
        $input = ApiCase::camelInput($request->all());
        // order_ids is the existing name of this list (order numbers).
        $input['orderNumbers'] ??= $input['orderIds'] ?? [];
        if (isset($input['saveToServer'])) {
            $input['saveToServer'] = filter_var($input['saveToServer'], FILTER_VALIDATE_BOOLEAN);
        }
        $validated = validator($input, [
            'format'         => ['nullable', Rule::in(OrderExportWriter::FORMATS)],
            'templateId'     => 'nullable|integer',
            'columns'        => 'nullable|array',
            'columns.*'      => ['string', Rule::in(array_keys(OrderExportWriter::columns($storeId)))],
            'orderNumbers'   => 'nullable|array',
            'orderNumbers.*' => 'required',
            'saveToServer'   => 'nullable|boolean',
        ])->validate();

        $template = null;
        if (!empty($validated['templateId'])) {
            $template = OrderExportTemplate::query()->where('store_id', $storeId)->find($validated['templateId']);
            if (!$template) {
                return response()->json(['status' => false, 'message' => 'Export template not found.'], 404);
            }
        }

        $numbers = collect($validated['orderNumbers'] ?? [])
            ->map(fn ($number) => Order::normalizeOrderNumber($number))->filter()->unique()->values()->all();
        if ($numbers === [] && !empty($validated['orderNumbers'])) {
            return response()->json(['status' => false, 'message' => 'No orders found for the given IDs.'], 404);
        }

        $format = $validated['format'] ?? $template?->format ?? 'csv';
        $file = $writer->write($storeId, $format, $numbers, ($validated['columns'] ?? null) ?: $template?->columns);
        if ($file['rowCount'] === 0) {
            @unlink($file['path']);

            return response()->json(['status' => false, 'message' => 'No orders found to export.'], 404);
        }

        StoreLogService::staffAction('Export data downloaded for Orders', 'order_export', 'Order', null, null, [
            'exported' => $file['rowCount'], 'format' => $format, 'selectedOnly' => $numbers !== [],
        ]);

        $fileName = 'orders-' . now()->format('Y-m-d-His') . '.' . $format;
        if ($validated['saveToServer'] ?? false) {
            return $this->keep($storeId, $file, $format, $fileName, $template);
        }

        return response()->download($file['path'], $fileName, [
            'Content-Type'  => self::contentType($format),
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
            'X-Total-Rows'  => (string) $file['rowCount'],
            'Access-Control-Expose-Headers' => 'X-Total-Rows, Content-Disposition',
        ])->deleteFileAfterSend(true);
    }

    /** GET /api/dashboard/order-exports: the exports kept on the server. */
    public function index(): JsonResponse
    {
        $files = OrderExportFile::query()->where('store_id', current_store_id())->orderByDesc('id')->limit(100)->get();

        return response()->json(['status' => true, 'data' => $files->map($this->fileRow(...))]);
    }

    /** GET /api/dashboard/order-exports/{id}/download */
    public function download(int $id)
    {
        $file = OrderExportFile::query()->where('store_id', current_store_id())->find($id);
        if (!$file || !Storage::disk(self::DISK)->exists($file->path)) {
            return response()->json(['status' => false, 'message' => 'Export file not found.'], 404);
        }

        return Storage::disk(self::DISK)->download($file->path, $file->file_name, [
            'Content-Type' => self::contentType($file->format), 'Cache-Control' => 'no-store',
        ]);
    }

    /** DELETE /api/dashboard/order-exports/{id} */
    public function destroy(int $id): JsonResponse
    {
        $file = OrderExportFile::query()->where('store_id', current_store_id())->find($id);
        if (!$file) {
            return response()->json(['status' => false, 'message' => 'Export file not found.'], 404);
        }
        Storage::disk(self::DISK)->delete($file->path);
        $file->delete();

        return response()->json(['status' => true, 'message' => 'Export file deleted.']);
    }

    private function keep(int $storeId, array $file, string $format, string $fileName, ?OrderExportTemplate $template): JsonResponse
    {
        $path = "order-exports/{$storeId}/" . Str::uuid() . '.' . $format;
        $stream = fopen($file['path'], 'rb');
        try {
            $stored = Storage::disk(self::DISK)->writeStream($path, $stream);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
            $size = (int) @filesize($file['path']);
            @unlink($file['path']);
        }
        if ($stored === false) {
            return response()->json(['status' => false, 'message' => 'The export could not be saved.'], 500);
        }

        $record = OrderExportFile::create([
            'store_id' => $storeId, 'file_name' => $fileName, 'format' => $format, 'path' => $path, 'file_size' => $size,
            'row_count' => $file['rowCount'], 'template_name' => $template?->name, 'created_by' => auth('sanctum')->id(),
        ]);

        return response()->json(['status' => true, 'message' => 'Export saved.', 'data' => $this->fileRow($record)], 201);
    }

    private static function contentType(string $format): string
    {
        return $format === 'xml' ? 'application/xml; charset=UTF-8' : 'text/csv; charset=UTF-8';
    }

    private function templateRow(OrderExportTemplate $template): array
    {
        return ['id' => $template->id, 'name' => $template->name, 'format' => $template->format, 'columns' => $template->columns];
    }

    private function fileRow(OrderExportFile $file): array
    {
        return [
            'id' => $file->id, 'fileName' => $file->file_name, 'format' => $file->format, 'fileSize' => (int) $file->file_size,
            'rowCount' => (int) $file->row_count, 'templateName' => $file->template_name, 'createdAt' => $file->created_at?->toIso8601String(),
        ];
    }
}
