<?php

namespace App\Http\Controllers\api\Admin;

use App\Http\Controllers\Controller;
use App\Imports\OrderTrackingImport;
use App\Http\Resources\OrderResource;
use App\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Response;
use Maatwebsite\Excel\Facades\Excel;

class OrderTrackingImportController extends Controller
{
    public const VALID_STATUSES = [
        'Pending',
        'Awaiting Payment',
        'Awaiting Fulfillment',
        'Awaiting Shipment',
        'Awaiting Pickup',
        'Partially Shipped',
        'Completed',
        'Shipped',
        'Cancelled',
        'Declined',
        'Refunded',
        'Disputed',
        'Manual Verification Required',
        'Partially Refunded',
    ];

    // POST /api/admin/orders/tracking/import
    public function import(Request $request)
    {
        $limits = \App\Support\ImportLimits::for('tracking');
        $validated = $request->validate([
            'file'              => ['required', 'file', 'mimes:csv,txt,xlsx', $limits->fileSizeRule()],
            'statusToSet'       => 'nullable|string|in:' . implode(',', self::VALID_STATUSES),
            'overrideExisting'  => 'nullable|boolean',
            'hasHeaders'        => 'nullable|boolean',
            'separator'         => 'nullable|string',
            'enclosure'         => 'nullable|string',
        ], [
            'file.max' => $limits->fileSizeMessage(),
        ]);

        // This import loads the whole file in the request: check its rows
        // and columns first without loading it (IC-04).
        $file = $request->file('file');
        $dimensions = \App\Support\ImportRowCounter::inspectOrNull(
            $file->getRealPath(),
            $file->getClientOriginalExtension(),
            (bool) ($validated['hasHeaders'] ?? true) ? 1 : 0,
            ['delimiter' => $validated['separator'] ?? ',', 'enclosure' => $validated['enclosure'] ?? '"']
        );
        if ($dimensions !== null && ($limitError = $limits->dimensionsError($dimensions)) !== null) {
            throw \Illuminate\Validation\ValidationException::withMessages(['file' => [$limitError]]);
        }

        $import = new OrderTrackingImport(
            storeId: current_store_id(),
            statusToSet: $validated['statusToSet'] ?? null, // null = Do not update
            overrideExisting: (bool)($validated['overrideExisting'] ?? false),
            hasHeaders: (bool)($validated['hasHeaders'] ?? true),
            separator: $validated['separator'] ?? ',',
            enclosure: $validated['enclosure'] ?? '"',
        );

        Excel::import($import, $request->file('file'));

        return response()->json([
            'status'  => true,
            'message' => 'Tracking import finished.',
            'data'    => $import->summary,
        ]);
    }

    // POST /api/admin/orders/{order}/tracking  (single order update)
    public function setSingle(Request $request, $order)
    {
        // {order} is the order number of a placed order in the current store
        // (no implicit binding: that would resolve orders.id in any store).
        $order = Order::where('store_id', current_store_id())
            ->whereOrderNumber($order)
            ->first();
        abort_unless($order !== null, 404, 'Order not found.');

        $data = $request->validate([
            'trackingNumber'   => 'required|string',
            'carrierCode'      => 'nullable|string|max:50',
            'carrierName'      => 'nullable|string|max:100',
            'statusToSet'      => 'nullable|string|in:' . implode(',', self::VALID_STATUSES),
            'overrideExisting' => 'nullable|boolean',
            'shippedAt'        => 'nullable|date',
        ]);

        $override = (bool)($data['overrideExisting'] ?? true);
        if (!$override && $order->tracking_number) {
            return response()->json([
                'status'  => false,
                'message' => 'Tracking already exists; set overrideExisting=true to replace.',
            ], 409);
        }

        $order->tracking_number       = $data['trackingNumber'];
        $order->tracking_carrier_code = $data['carrierCode'] ?? $order->tracking_carrier_code;
        $order->tracking_carrier_name = $data['carrierName'] ?? $order->tracking_carrier_name;
        $order->shipped_at            = $data['shippedAt'] ?? now();

        if (!empty($data['statusToSet'])) {
            $order->status = $data['statusToSet'];
        }

        $order->save();

        return response()->json([
            'status'  => true,
            'message' => 'Tracking set.',
            'data'    => new OrderResource($order->load('items')),
        ]);
    }

    // GET /api/dashboard/orders-tracking/tracking/export
    // The store's placed orders that have a tracking number, as a CSV with
    // the import template's columns (so the file can be imported back).
    // Optional query: dateFrom, dateTo (order created date, Y-m-d).
    public function export(Request $request)
    {
        $validated = $request->validate([
            'dateFrom' => 'nullable|date',
            'dateTo'   => 'nullable|date|after_or_equal:dateFrom',
        ]);

        $storeId = current_store_id();
        abort_unless($storeId, 403, 'Store not found or unauthorized.');

        $query = Order::query()
            ->where('store_id', $storeId)
            ->where('is_draft', false)
            ->whereNotNull('tracking_number')
            ->where('tracking_number', '!=', '')
            ->when($validated['dateFrom'] ?? null, fn ($q, $from) => $q->whereDate('created_at', '>=', $from))
            ->when($validated['dateTo'] ?? null, fn ($q, $to) => $q->whereDate('created_at', '<=', $to));

        $fileName = 'tracking_export_' . now()->format('Y-m-d_His') . '.csv';

        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['orderId', 'orderNumber', 'trackingNumber', 'carrierCode', 'carrierName', 'shippedAt']);

            $query->chunkById(500, function ($orders) use ($out) {
                foreach ($orders as $order) {
                    $attributes = $order->getAttributes();
                    $shippedAt = $attributes['shipped_at'] ?? null;
                    fputcsv($out, array_map([self::class, 'csvSafe'], [
                        $order->public_id,
                        $order->order_number,
                        $attributes['tracking_number'] ?? null,
                        $attributes['tracking_carrier_code'] ?? null,
                        $attributes['tracking_carrier_name'] ?? ($attributes['shipping_provider'] ?? null),
                        $shippedAt ? \Illuminate\Support\Carbon::parse($shippedAt)->format('Y-m-d H:i:s') : null,
                    ]));
                }
            });

            fclose($out);
        }, $fileName, ['Content-Type' => 'text/csv']);
    }

    /** A CSV cell that a spreadsheet will not run as a formula. */
    private static function csvSafe(mixed $value): string
    {
        $value = (string) ($value ?? '');

        return $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)
            ? "'" . $value
            : $value;
    }

    // GET /api/admin/orders/tracking/template
    public function template()
    {
        // CamelCase headers to match the importer
        $csv = implode("\n", [
            'orderId,orderNumber,trackingNumber,carrierCode,carrierName,shippedAt',
            '109,,1Z999AA10123456784,ups,UPS,2025-08-01 14:45:00',
            ',57548,9400111899223857481234,usps,USPS,2025-08-02 10:30:00',
        ]);

        return Response::make($csv, 200, [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="tracking_template.csv"',
        ]);
    }
}
