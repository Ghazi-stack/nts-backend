<?php

namespace App\Http\Controllers\api\Admin;

use App\Http\Controllers\Controller;
use App\Models\StaffLog;
use App\Models\Store;
use App\Models\SystemLog;
use Illuminate\Http\Request;

class StaffLogController extends Controller
{
    public function index(Request $request)
    {
        // Actual store id lo (legacy nahi)
        $store = current_store_registry();
        $storeId = $store->id ?? current_store_id();

        if (!$storeId) {
            return response()->json([
                'status'  => false,
                'message' => 'Store not selected or token invalid.'
            ], 400);
        }

        // Access: the route's "permission:store_log" middleware (BigCommerce "Store Logs"
        // permission). The store owner passes it automatically; staff need the permission.

        // Staff logs ke liye legacy store id use karo (tenant DB mein wahi hai)
        $legacyStoreId = current_store_id();

        $query = StaffLog::where('store_id', $legacyStoreId)
            ->orderBy('id', 'desc');

        if ($search = $request->input('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('username', 'like', "%{$search}%")
                    ->orWhere('action', 'like', "%{$search}%");
            });
        }

        if ($type = $request->input('action_type')) {
            $query->where('action_type', $type);
        }

        $logs = $query->paginate($request->input('per_page', 20));

        $data = $logs->getCollection()->map(function ($log) {
            return [
                'id'          => $log->id,
                'username'    => $log->username,
                'action'      => $log->action,
                'date'        => app(\App\Services\StoreLocalization::class)->formatDateTime($log->created_at, (int) $log->store_id ?: null),
                'ip_address'  => $log->ip_address,
                'action_type' => $log->action_type,

                // Links (CTA) in the dashboard: the record the action was
                // on (e.g. CustomerMessage + its id for "message sent") and
                // the order number when the action is about an order.
                'modelType'   => $log->model_type,
                'modelId'     => $log->model_id,
                'orderNumber' => $this->logOrderNumber($log),
            ];
        });

        return response()->json([
            'status'  => true,
            'message' => 'Staff logs fetched successfully.',
            'data'    => $data,
            'meta'    => [
                'current_page' => $logs->currentPage(),
                'last_page'    => $logs->lastPage(),
                'per_page'     => $logs->perPage(),
                'total'        => $logs->total(),
            ]
        ]);
    }

    /**
     * GET /dashboard/staff-logs/{id}
     * Detail of one staff action log entry, including what changed (old → new).
     * New API: response keys are camelCase. Access: "permission:store_log" on the route,
     * same as the list (store owner always allowed).
     */
    public function show($id)
    {
        $store   = current_store_registry();
        $storeId = $store->id ?? current_store_id();

        if (!$storeId) {
            return response()->json([
                'status'  => false,
                'message' => 'Store not selected or token invalid.',
            ], 400);
        }

        // Tenant staff logs keep the legacy store ID (same as the list).
        $log = StaffLog::where('store_id', current_store_id())->find($id);

        if (!$log) {
            return response()->json([
                'status'  => false,
                'message' => 'Log not found',
            ], 404);
        }

        $old = is_array($log->old_values) ? $log->old_values : [];
        $new = is_array($log->new_values) ? $log->new_values : [];

        // When both sides exist (edits), list only fields whose value really changed;
        // e.g. product updates store the full product before and after.
        $same = function ($a, $b) {
            $norm = fn ($v) => is_array($v) || is_object($v) ? json_encode($v) : (is_bool($v) ? ($v ? '1' : '0') : ($v === null ? null : (string) $v));
            return $norm($a) === $norm($b);
        };
        $bothSides = !empty($old) && !empty($new);

        $changes = collect(array_unique(array_merge(array_keys($old), array_keys($new))))
            ->reject(fn ($field) => in_array($field, ['updated_at', 'created_at'], true)
                || ($bothSides && $same($old[$field] ?? null, $new[$field] ?? null)))
            ->map(fn ($field) => [
                'field'    => (string) $field,
                'oldValue' => $old[$field] ?? null,
                'newValue' => $new[$field] ?? null,
            ])
            ->values()
            ->all();

        return response()->json([
            'status'  => true,
            'message' => 'Staff log fetched successfully.',
            'data'    => [
                'id'         => $log->id,
                'username'   => $log->username,
                'action'     => $log->action,
                'actionType' => $log->action_type,
                'date'       => app(\App\Services\StoreLocalization::class)->formatDateTime($log->created_at, (int) $log->store_id ?: null),
                'createdAt'  => $log->created_at?->toIso8601String(),
                'ipAddress'  => $log->ip_address,
                'modelType'  => $log->model_type,
                'modelId'    => $log->model_id,
                'orderNumber' => $this->logOrderNumber($log),
                'changes'    => $changes,
                'oldValues'  => $log->old_values,
                'newValues'  => $log->new_values,
            ],
        ]);
    }

    public function systemLogs(Request $request)
    {
        $storeId = current_store_id();
        if (!$storeId) {
            return response()->json([
                'status'  => false,
                'message' => 'Store not selected',
            ], 400);
        }

        $query = SystemLog::where('store_id', $storeId)
            ->orderBy('logged_at', 'desc')
            ->orderBy('id', 'desc');

        // Severity filter
        if ($request->filled('severity')) {
            $query->where('severity', $request->severity);
        }

        // Type filter
        if ($request->filled('type')) {
            $query->where('type', $request->type);
        }

        // Order ID filter: the order number (system_logs.order_id holds orders.id).
        if ($request->filled('order_id')) {
            $internalOrderId = \App\Models\Order::where('store_id', $storeId)
                ->whereOrderNumber($request->input('order_id'))
                ->value('id');
            $query->where('order_id', $internalOrderId ?? -1);
        }

        // Email filter
        if ($request->filled('email')) {
            $query->where('email', 'like', '%' . $request->email . '%');
        }

        // Search (summary pe)
        if ($request->filled('search')) {
            $query->where('summary', 'like', '%' . $request->search . '%');
        }

        $perPage = $request->input('per_page', 20);

        $logs = $query->select([
            'id',
            'severity',
            'type',
            'module',
            'summary',
            'logged_at',
        ])->paginate($perPage);

        return response()->json([
            'status'  => true,
            'message' => 'Logs retrieved successfully',
            'data'    => $logs,
        ]);
    }

    public function systemLogShow($id)
    {
        $storeId = current_store_id();
        if (!$storeId) {
            return response()->json(['status' => false, 'message' => 'Store not selected'], 400);
        }

        $log = SystemLog::where('store_id', $storeId)->find($id);

        if (!$log) {
            return response()->json([
                'status'  => false,
                'message' => 'Log not found',
            ], 404);
        }

        $data = [
            'id'       => $log->id,
            'severity' => $log->severity,
            'type'     => $log->type,
            'module'   => $log->module,
            'summary'  => $log->summary,
            'date'     => app(\App\Services\StoreLocalization::class)->formatDateTime($log->logged_at, (int) $log->store_id ?: null),
        ];

        // ===================== SHIPPING QUOTE =====================
        if ($log->type === 'Shipping quote') {
            $logData = $log->log_data ?? [];
            $allRates = $logData['carrier_quotes'] ?? [];

            $data['request'] = $logData['request'] ?? null;

            $moduleName = $log->module;
            $filteredRates = [];

            if ($moduleName === 'FedEx (fedex)') {
                $filteredRates = collect($allRates)->where('is_fedex', true)->values()->all();
            } else {
                $filteredRates = collect($allRates)->where('display_name', $moduleName)->values()->all();
            }

            if (empty($filteredRates) && !empty($allRates)) {
                $filteredRates = [$allRates[0]];
            }

            $data['carrier_quotes'] = collect($filteredRates)->map(function ($rate) {
                return [
                    'currency'      => $rate['currency'] ?? null,
                    'is_fedex'      => $rate['is_fedex'] ?? false,
                    'method_id'     => $rate['method_id'] ?? null,
                    'rate_type'     => $rate['rate_type'] ?? null,
                    'method_type'   => $rate['method_type'] ?? null,
                    'delivery_day'  => $rate['delivery_day'] ?? null,
                    'display_name'  => $rate['display_name'] ?? null,
                    'service_name'  => $rate['service_name'] ?? null,
                    'service_type'  => $rate['service_type'] ?? null,
                    'total_charge'  => $rate['total_charge'] ?? 0,
                    'delivery_date' => $rate['delivery_date'] ?? null,
                ];
            })->values()->all();

            $data['settings'] = [
                'deliveryServices' => $moduleName === 'FedEx (fedex)'
                    ? collect($filteredRates)->pluck('service_type')->filter()->unique()->values()->all()
                    : [],
            ];
        }

        // ===================== PAYMENT =====================
        if ($log->type === 'Payment gateway') {
            $payment = $log->log_data ?? [];

            if ($log->severity === 'success') {
                $data['detail'] = 'Transaction ID: ' . ($payment['transaction_id'] ?? '') . ', Status: ' . ($payment['status'] ?? '');
            }

            if ($log->severity === 'notice') {
                $data['detail'] = $payment['message'] ?? 'Additional payment step required';
            }

            // Failed card payment: show the decline reason.
            if ($log->severity === 'error') {
                $data['detail'] = trim(($payment['message'] ?? 'Payment failed')
                    . (!empty($payment['decline_code']) ? ' (Decline code: ' . $payment['decline_code'] . ')' : '')
                    . (!empty($payment['transaction_id']) ? ', Transaction ID: ' . $payment['transaction_id'] : ''));
            }
        }

        // ===================== EMAIL INTEGRATION =====================
        if ($log->type === 'Email integration') {
            $logData = $log->log_data ?? [];

            if (!empty($logData['has_detail'])) {
                $data['detail'] = $logData['message'] ?? null;
            }

            $data['email'] = $logData['email'] ?? $log->email;
        }

        return response()->json([
            'status' => true,
            'data'   => $data,
        ]);
    }

    /**
     * The order number a staff log entry is about (for the order link in
     * the dashboard), from the values saved with it; null when none.
     */
    private function logOrderNumber($log): ?string
    {
        foreach ([$log->new_values, $log->old_values] as $values) {
            if (is_array($values) && isset($values['order_number']) && $values['order_number'] !== '') {
                return (string) $values['order_number'];
            }
        }

        return null;
    }
}
