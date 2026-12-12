<?php

namespace App\Http\Controllers\API\FedEx;

use App\Http\Controllers\Controller;
use App\Models\ShippingMethod;
use App\Models\ShippingZone;
use App\Services\Shipping\ShippingMethodManager;
use App\Services\Shipping\ShippingMethodRuleException;
use App\Support\ApiCase;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;

/**
 * Dashboard shipping methods. The API uses camelCase keys (methodType,
 * displayName, flatRateAmount, ranges[].upTo, ...); legacy snake_case
 * request keys are still accepted. Columns stay snake_case.
 *
 * Zone rules (ShippingMethodManager): every zone has its default methods
 * (created on zone creation, or when an older zone's methods are listed),
 * one free shipping method per zone, duplication of flat rate /
 * ship-by-weight / pickup methods only, and deletion only while another
 * method of the same type remains. Rule violations return
 * {"success": false, "message": ...} with status 422.
 */
class ShippingMethodController extends Controller
{
    public function __construct(private ShippingMethodManager $manager)
    {
    }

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
        'handlingFeeAmount'            => 'handling_fee_amount',
        'handlingFeeAmountType'        => 'handling_fee_amount_type',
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

        // Zones created before default initialization get their missing defaults.
        $this->manager->ensureDefaults($zone);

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

        $validated = validator($this->methodInput($request), [
            'methodType' => 'required|string|in:free_shipping,flat_rate,flat_rate_weight,fedex_realtime,custom_label,pickup_in_store',
            'displayName' => 'required|string|max:255',
        ] + $this->sharedRules())->validate();

        $this->validateMethodHandlingFee($validated, $validated['methodType']);
        $this->validateRanges($validated);

        try {
            $method = $this->manager->create($zone, $this->columns($validated));
        } catch (ShippingMethodRuleException $e) {
            return $this->ruleError($e);
        }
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

        $validated = validator($this->methodInput($request), [
            'displayName' => 'sometimes|string|max:255',
        ] + $this->sharedRules())->validate();

        $this->validateMethodHandlingFee($validated, $method->method_type);
        $this->validateRanges($validated);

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
        try {
            $this->manager->delete($method);
        } catch (ShippingMethodRuleException $e) {
            return $this->ruleError($e);
        }
        return response()->json(['success' => true, 'message' => 'Shipping method deleted successfully.']);
    }

    /**
     * POST /duplicate-method/{id}: independent copy of a flat rate,
     * ship-by-weight or pickup-in-store method in the same zone.
     */
    public function duplicate(int $id): JsonResponse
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

        try {
            $copy = $this->manager->duplicate($method);
        } catch (ShippingMethodRuleException $e) {
            return $this->ruleError($e);
        }
        return response()->json(['success' => true, 'message' => 'Shipping method duplicated successfully.', 'data' => ApiCase::toCamel($copy->load('fedexConfiguration'))], 201);
    }

    private function ruleError(ShippingMethodRuleException $e): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $e->getMessage()], $e->status());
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
    /**
     * Request input in camelCase. "excludeFixedShippingProductsFromFreeShipping"
     * is accepted as another name for "excludeFixedShippingProducts" (the
     * stored setting and the response key are unchanged).
     */
    private function methodInput(Request $request): array
    {
        $input = ApiCase::camelInput($request->all());
        if (!array_key_exists('excludeFixedShippingProducts', $input)
            && array_key_exists('excludeFixedShippingProductsFromFreeShipping', $input)) {
            $input['excludeFixedShippingProducts'] = $input['excludeFixedShippingProductsFromFreeShipping'];
        }
        unset($input['excludeFixedShippingProductsFromFreeShipping']);

        return $input;
    }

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
            'handlingFeeAmount' => 'sometimes|nullable|numeric|min:0',
            'handlingFeeAmountType' => 'sometimes|nullable|string|in:fixed,percentage',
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

    /**
     * Estimated Freight Cost ranges: Up To >= From and no overlaps (touching
     * ranges are allowed; the shared limit belongs to the lower range).
     * Numbers, minimums and required fields are checked by sharedRules().
     */
    private function validateRanges(array $validated): void
    {
        if (!is_array($validated['ranges'] ?? null)) {
            return;
        }
        $errors = ShippingMethod::rangeErrors($validated['ranges']);
        if ($errors !== []) {
            throw ValidationException::withMessages(array_map(fn (string $message) => [$message], $errors));
        }
    }

    private function validateMethodHandlingFee(array &$validated, string $methodType): void
    {
        if ($methodType === 'pickup_in_store') {
            if (($validated['handlingFeeAmountType'] ?? null) === 'percentage') {
                throw ValidationException::withMessages([
                    'handlingFeeAmountType' => ['Pickup handling fees must be a fixed amount.'],
                ]);
            }
            if (array_key_exists('handlingFeeAmount', $validated) || array_key_exists('handlingFeeAmountType', $validated)) {
                $validated['handlingFeeAmountType'] = 'fixed';
            }
        }
    }
}
