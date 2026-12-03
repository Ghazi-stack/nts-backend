<?php

namespace App\Http\Controllers\API\FedEx;

use App\Http\Controllers\Controller;
use App\Models\ShippingMethod;
use App\Models\ShippingZone;
use App\Support\ApiCase;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

/**
 * Dashboard shipping methods. The API uses camelCase keys (methodType,
 * displayName, flatRateAmount, ranges[].upTo, ...); legacy snake_case
 * request keys are still accepted. Columns stay snake_case.
 */
class ShippingMethodController extends Controller
{
    /** camelCase API field => shipping_methods column (methodType is create-only). */
    private const FIELDS = [
        'methodType'                   => 'method_type',
        'displayName'                  => 'display_name',
        'isActive'                     => 'is_active',
        'sortOrder'                    => 'sort_order',
        'flatRateAmount'               => 'flat_rate_amount',
        'flatRateType'                 => 'flat_rate_type',
        'weightThreshold'              => 'weight_threshold',
        'weightRateAmount'             => 'weight_rate_amount',
        'freeShippingMinOrder'         => 'free_shipping_min_order',
        'customDescription'            => 'custom_description',
        'chargeShippingBy'             => 'charge_shipping_by',
        'defaultShippingCost'          => 'default_shipping_cost',
        'rateDisplayType'              => 'rate_display_type',
        'useDiscountedSubtotal'        => 'use_discounted_subtotal',
        'excludeFixedShippingProducts' => 'exclude_fixed_shipping_products',
        'ranges'                       => 'ranges',
    ];

    public function index(int $zoneId): JsonResponse
    {
        $storeId = current_store_id();
        if (!$storeId) {
            return response()->json([
                'status' => false,
                'message' => 'Store not selected or token invalid.'
            ], 400);
        }

        $zone = ShippingZone::where('id', $zoneId)->where('store_id', $storeId)->first();
        if (!$zone) {
            return response()->json(['success' => false, 'message' => 'Shipping zone not found.'], 404);
        }

        $methods = $zone->shippingMethods()
            ->where('store_id', $storeId)
            ->with('fedexConfiguration')
            ->orderBy('sort_order')
            ->get();

        return response()->json(['success' => true, 'data' => ApiCase::toCamel($methods)]);
    }

    public function show(int $id): JsonResponse
    {
        $storeId = current_store_id();
        if (!$storeId) {
            return response()->json([
                'status' => false,
                'message' => 'Store not selected or token invalid.'
            ], 400);
        }

        $method = ShippingMethod::with('fedexConfiguration')
            ->where('id', $id)
            ->where('store_id', $storeId)
            ->first();

        if (!$method) {
            return response()->json(['success' => false, 'message' => 'Shipping method not found.'], 404);
        }
        return response()->json(['success' => true, 'data' => ApiCase::toCamel($method)]);
    }

    public function store(Request $request, int $zoneId): JsonResponse
    {
        $storeId = current_store_id();
        if (!$storeId) {
            return response()->json([
                'status' => false,
                'message' => 'Store not selected or token invalid.'
            ], 400);
        }

        $zone = ShippingZone::where('id', $zoneId)->where('store_id', $storeId)->first();
        if (!$zone) {
            return response()->json(['success' => false, 'message' => 'Shipping zone not found.'], 404);
        }

        $validated = validator(ApiCase::camelInput($request->all()), [
            'methodType' => 'required|string|in:free_shipping,flat_rate,flat_rate_weight,fedex_realtime,custom_label',
            'displayName' => 'required|string|max:255',
        ] + $this->sharedRules())->validate();

        $attributes = $this->columns($validated);
        $attributes['shipping_zone_id'] = $zone->id;
        $attributes['store_id'] = $storeId;
        $method = ShippingMethod::create($attributes);
        return response()->json(['success' => true, 'message' => 'Shipping method added successfully.', 'data' => ApiCase::toCamel($method)], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $storeId = current_store_id();
        if (!$storeId) {
            return response()->json([
                'status' => false,
                'message' => 'Store not selected or token invalid.'
            ], 400);
        }

        $method = ShippingMethod::where('id', $id)->where('store_id', $storeId)->first();
        if (!$method) {
            return response()->json(['success' => false, 'message' => 'Shipping method not found.'], 404);
        }

        $validated = validator(ApiCase::camelInput($request->all()), [
            'displayName' => 'sometimes|string|max:255',
        ] + $this->sharedRules())->validate();

        // methodType cannot be changed after creation (unchanged behaviour).
        unset($validated['methodType']);
        $method->update($this->columns($validated));
        return response()->json(['success' => true, 'message' => 'Shipping method updated successfully.', 'data' => ApiCase::toCamel($method->load('fedexConfiguration'))]);
    }

    public function destroy(int $id): JsonResponse
    {
        $storeId = current_store_id();
        if (!$storeId) {
            return response()->json([
                'status' => false,
                'message' => 'Store not selected or token invalid.'
            ], 400);
        }

        $method = ShippingMethod::where('id', $id)->where('store_id', $storeId)->first();
        if (!$method) {
            return response()->json(['success' => false, 'message' => 'Shipping method not found.'], 404);
        }
        $method->delete();
        return response()->json(['success' => true, 'message' => 'Shipping method deleted successfully.']);
    }

    public function toggle(int $id): JsonResponse
    {
        $storeId = current_store_id();
        if (!$storeId) {
            return response()->json([
                'status' => false,
                'message' => 'Store not selected or token invalid.'
            ], 400);
        }

        $method = ShippingMethod::where('id', $id)->where('store_id', $storeId)->first();
        if (!$method) {
            return response()->json(['success' => false, 'message' => 'Shipping method not found.'], 404);
        }
        $method->update(['is_active' => !$method->is_active]);
        return response()->json(['success' => true, 'message' => $method->is_active ? 'Shipping method enabled.' : 'Shipping method disabled.', 'data' => ['id' => $method->id, 'isActive' => $method->is_active]]);
    }

    /** Rules shared by create and update (camelCase keys). */
    private function sharedRules(): array
    {
        return [
            'isActive' => 'sometimes|boolean',
            'sortOrder' => 'sometimes|integer',
            'flatRateAmount' => 'sometimes|nullable|numeric|min:0',
            'flatRateType' => 'sometimes|nullable|string|in:per_order,per_item',
            'weightThreshold' => 'sometimes|nullable|numeric|min:0',
            'weightRateAmount' => 'sometimes|nullable|numeric|min:0',
            'freeShippingMinOrder' => 'sometimes|nullable|numeric|min:0',
            'customDescription' => 'sometimes|nullable|string|max:1000',
            // Ship by weight / order total config
            'chargeShippingBy' => 'sometimes|nullable|string|in:by_weight,by_order_total',
            'defaultShippingCost' => 'sometimes|nullable|numeric|min:0',
            'rateDisplayType' => 'sometimes|nullable|string|in:fixed,percentage',
            'useDiscountedSubtotal' => 'sometimes|boolean',
            'excludeFixedShippingProducts' => 'sometimes|boolean',
            // Ranges array
            'ranges' => 'sometimes|nullable|array',
            'ranges.*.from' => 'required_with:ranges|numeric|min:0',
            'ranges.*.upTo' => 'required_with:ranges|numeric|min:0',
            'ranges.*.cost' => 'required_with:ranges|numeric|min:0',
        ];
    }

    /**
     * Validated camelCase fields => shipping_methods columns. Ranges keep
     * their stored JSON shape {from, up_to, cost}, which
     * ShippingMethod::calculateStaticRate() reads.
     */
    private function columns(array $validated): array
    {
        $columns = ApiCase::toColumns($validated, self::FIELDS);

        if (is_array($columns['ranges'] ?? null)) {
            $columns['ranges'] = array_map(fn(array $range) => [
                'from'  => $range['from'],
                'up_to' => $range['upTo'],
                'cost'  => $range['cost'],
            ], $columns['ranges']);
        }

        return $columns;
    }
}
