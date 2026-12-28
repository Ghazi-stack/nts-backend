<?php

namespace App\Http\Controllers\api\Web;

use App\Http\Controllers\Controller;
use App\Services\StockPolicy;
use Illuminate\Http\JsonResponse;

/** GET /api/web/inventory/settings: how the storefront shows stock and backorders. */
class StorefrontInventorySettingController extends Controller
{
    public function show(StockPolicy $policy): JsonResponse
    {
        $storeId = (int) current_store_id();
        if ($storeId <= 0) {
            return response()->json(['status' => false, 'message' => 'Store not found.'], 404);
        }
        // The merchant's alert emails and message list are not for shoppers.
        $setting = $policy->settings($storeId);

        return response()->json([
            'status' => true,
            'data'   => [
                'stockLevelDisplay'               => $setting?->stock_level_display,
                'outOfStockMessage'               => $setting?->out_of_stock_message,
                'showOosOnListing'                => (bool) $setting?->show_oos_on_listing,
                'showPreOrderInventory'           => (bool) $setting?->show_pre_order_inventory,
                'showQuantityOnHand'              => (bool) $setting?->show_quantity_on_hand,
                'showQuantityOnBackorder'         => (bool) $setting?->show_quantity_on_backorder,
                'showBackorderMessage'            => (bool) $setting?->show_backorder_message,
                'showBackorderAvailabilityPrompt' => (bool) $setting?->show_backorder_availability_prompt,
                'backorderAvailabilityPrompt'     => $setting?->more_available_for_backorder ?: StockPolicy::DEFAULT_AVAILABILITY_PROMPT,
                'showShippingExpectation'         => (bool) $setting?->show_shipping_expectation,
                'shippingExpectationMessage'      => $setting?->shipping_expectation_message ?: StockPolicy::DEFAULT_SHIPPING_EXPECTATION,
            ],
        ]);
    }
}
