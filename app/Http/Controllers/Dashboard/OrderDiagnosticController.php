<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class OrderDiagnosticController extends Controller
{
    public function inspect(Request $request)
    {
        // if (!config('app.order_diagnostics_enabled')) {
        //     return response()->json([
        //         'status' => false,
        //         'message' => 'Order diagnostics are disabled.',
        //     ], 404);
        // }

        $request->validate([
            'orderNumber' => ['required', 'string', 'max:100'],
        ]);

        $storeId = current_store_id();

        if (!$storeId) {
            return response()->json([
                'status' => false,
                'message' => 'Store not found or unauthorized.',
            ], 403);
        }

        try {
            // Use the same tenant connection as the Order model.
            $orderModel = new Order();
            $connection = $orderModel->getConnection();
            $connectionName = $connection->getName();
            $schema = $connection->getSchemaBuilder();

            $orderNumber = trim($request->input('orderNumber'));

            // Find the actual order using its public order number.
            $order = Order::query()
                ->where('store_id', $storeId)
                ->where('order_number', $orderNumber)
                ->first();

            if (!$order) {
                return response()->json([
                    'status' => true,
                    'message' => 'Diagnostic completed. Order not found.',
                    'data' => [
                        'orderExists' => false,
                        'requestedOrderNumber' => $orderNumber,
                        'storeId' => $storeId,
                        'tenantDatabase' => $connection->getDatabaseName(),
                    ],
                ]);
            }

            if (!$schema->hasTable('order_calculations')) {
                return response()->json([
                    'status' => true,
                    'message' => 'Order exists, but order_calculations table is missing.',
                    'data' => [
                        'orderExists' => true,
                        'order' => [
                            'id' => $order->id,
                            'orderNumber' => $order->order_number,
                            'storeId' => $order->store_id,
                            'totalAmount' => $order->total_amount,
                        ],
                        'calculationTableExists' => false,
                    ],
                ]);
            }

            $columns = $schema->getColumnListing('order_calculations');

            $query = $connection->table('order_calculations');

            if (!in_array('order_id', $columns, true)) {
                throw new \RuntimeException(
                    'order_calculations.order_id column is missing.'
                );
            }

            $query->where(function ($q) use ($order) {
                $q->where('order_id', $order->id)
                ->orWhere('order_id', $order->order_number);
            });

            if (in_array('store_id', $columns, true)) {
                $query->where('store_id', $order->store_id);
            }

            $records = $query->orderByDesc('id')->get();

            $formattedRecords = $records->map(function ($record) use ($columns, $order) {
                $record = (array) $record;

                $recordStoreId = $record['store_id'] ?? null;
                $recordOrderId = $record['order_id'] ?? null;

                return [
                    'id' => $record['id'] ?? null,
                    'orderId' => $recordOrderId,
                    'storeId' => $recordStoreId,
                    'amountDecimal' => $record['amount_decimal'] ?? null,
                    'orderIdMatchesInternalId' =>
                        (string) $recordOrderId === (string) $order->id,
                    'orderIdMatchesPublicNumber' =>
                        (string) $recordOrderId === (string) $order->order_number,
                    'storeIdMatches' =>
                        $recordStoreId !== null &&
                        (string) $recordStoreId === (string) $order->store_id,
                    'createdAt' => $record['created_at'] ?? null,
                    'updatedAt' => $record['updated_at'] ?? null,
                ];
            });

            $matchingStoreRecords = $formattedRecords
                ->filter(fn ($record) => $record['storeIdMatches'])
                ->values();

            $diagnosis = [
                'orderExists' => true,
                'calculationExists' => $records->isNotEmpty(),
                'matchingStoreCalculationExists' => $matchingStoreRecords->isNotEmpty(),
                'orderIdRelationship' => null,
                'amountDecimalIsNull' => null,
            ];

            if ($matchingStoreRecords->isNotEmpty()) {
                $latest = $matchingStoreRecords->first();

                $diagnosis['orderIdRelationship'] =
                    $latest['orderIdMatchesInternalId']
                        ? 'internal_id'
                        : ($latest['orderIdMatchesPublicNumber']
                            ? 'public_order_number'
                            : 'unknown');

                $diagnosis['amountDecimalIsNull'] =
                    $latest['amountDecimal'] === null;
            }

            Log::info('Order calculation diagnostic executed', [
                'admin_id' => auth('sanctum')->id(),
                'store_id' => $storeId,
                'order_number' => $order->order_number,
                'calculation_records_found' => $records->count(),
            ]);

            return response()->json([
                'status' => true,
                'message' => 'Order diagnostic completed.',
                'data' => [
                    'database' => [
                        'connection' => $connectionName,
                        'tenantDatabase' => $connection->getDatabaseName(),
                    ],
                    'order' => [
                        'exists' => true,
                        'id' => $order->id,
                        'orderNumber' => $order->order_number,
                        'storeId' => $order->store_id,
                        'totalAmount' => $order->total_amount,
                        'currencyCode' => $order->currency_code ?? null,
                        'isDraft' => (bool) $order->is_draft,
                    ],
                    'calculation' => [
                        'tableExists' => true,
                        'columns' => $columns,
                        'recordsFound' => $records->count(),
                        'records' => $formattedRecords,
                    ],
                    'diagnosis' => $diagnosis,
                ],
            ]);

        } catch (\Throwable $e) {
            Log::error('Order diagnostic failed', [
                'store_id' => $storeId,
                'order_number' => $request->input('orderNumber'),
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'status' => false,
                'message' => 'Unable to inspect order records.',
            ], 500);
        }
    }
}