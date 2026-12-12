<?php

namespace App\Http\Controllers\API\FedEx;

use App\Http\Controllers\Controller;
use App\Models\ShippingSetting;
use App\Support\ApiCase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Store-wide shipping settings (Dashboard > Shipping): the Out of Delivery
 * Zone message shown at checkout when no shipping is available for the
 * customer's address. One message per store (stores.legacy_store_id).
 */
class ShippingSettingsController extends Controller
{
    /** GET /api/dashboard/shipping-settings/get-out-of-delivery-zone-message */
    public function showOutOfDeliveryZoneMessage(): JsonResponse
    {
        $storeId = current_store_id();
        if (!$storeId) {
            return response()->json(['status' => false, 'message' => 'Store not selected or token invalid.'], 400);
        }

        return response()->json([
            'success' => true,
            'data' => ['outOfDeliveryZoneMessage' => ShippingSetting::outOfDeliveryZoneMessage((int) $storeId)],
        ]);
    }

    /** PUT /api/dashboard/shipping-settings/update-out-of-delivery-zone-message */
    public function updateOutOfDeliveryZoneMessage(Request $request): JsonResponse
    {
        $storeId = current_store_id();
        if (!$storeId) {
            return response()->json(['status' => false, 'message' => 'Store not selected or token invalid.'], 400);
        }

        $input = ApiCase::camelInput($request->all());
        if (is_string($input['outOfDeliveryZoneMessage'] ?? null)) {
            $input['outOfDeliveryZoneMessage'] = trim($input['outOfDeliveryZoneMessage']);
        }

        $validated = validator($input, [
            'outOfDeliveryZoneMessage' => 'required|string|max:1000',
        ])->validate();

        ShippingSetting::query()->updateOrCreate(
            ['store_id' => (int) $storeId],
            ['out_of_delivery_zone_message' => $validated['outOfDeliveryZoneMessage']]
        );

        return response()->json([
            'success' => true,
            'message' => 'Out of delivery zone message saved successfully.',
            'data' => ['outOfDeliveryZoneMessage' => ShippingSetting::outOfDeliveryZoneMessage((int) $storeId)],
        ]);
    }
}
