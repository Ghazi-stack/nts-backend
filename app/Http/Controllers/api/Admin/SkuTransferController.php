<?php

namespace App\Http\Controllers\api\Admin;

use App\Http\Controllers\Controller;
use App\Services\Catalog\SkuTransfer;
use App\Services\StoreLogService;
use App\Support\CatalogFeatures;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Products > Export SKUs and Import SKUs. */
class SkuTransferController extends Controller
{
    public function __construct(private SkuTransfer $transfer)
    {
    }

    /** GET /api/dashboard/products/skus/export?productIds=1,2 : the CSV itself */
    public function export(Request $request)
    {
        CatalogFeatures::require();
        $storeId = (int) current_store_id();
        $productIds = array_values(array_filter(array_map('intval', is_array($request->input('productIds')) ? $request->input('productIds') : explode(',', (string) $request->input('productIds')))));
        // Written before the response: the tenant connection is reset after it.
        $path = tempnam(sys_get_temp_dir(), 'skus');
        $stream = fopen($path, 'w');
        $count = $this->transfer->export($storeId, $stream, $productIds);
        fclose($stream);
        StoreLogService::staffAction("Export data downloaded for SKUs ({$count})", 'product_export', 'Product', null, null, ['exported' => $count], $storeId);

        return response()->download($path, 'skus-' . now()->format('Y-m-d') . '.csv', ['Content-Type' => 'text/csv; charset=UTF-8'])->deleteFileAfterSend();
    }

    /** POST /api/dashboard/products/skus/import (multipart: file) */
    public function import(Request $request): JsonResponse
    {
        CatalogFeatures::require();
        $request->validate(['file' => 'required|file|mimes:csv,txt|max:10240']);
        $result = $this->transfer->import((int) current_store_id(), $request->file('file')->getRealPath());
        StoreLogService::staffAction("SKUs imported ({$result['updated']} updated)", 'product_import', 'Product', null, null, ['updated' => $result['updated'], 'skipped' => $result['skipped']], (int) current_store_id());

        return response()->json(['status' => true, 'message' => "{$result['updated']} variants updated, {$result['skipped']} skipped.", 'data' => $result]);
    }
}
