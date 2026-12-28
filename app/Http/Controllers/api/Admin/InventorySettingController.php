<?php

namespace App\Http\Controllers\api\Admin;

use Illuminate\Http\Request;
use App\Models\InventorySetting;
use App\Models\Product;
use App\Services\ProductCache;
use App\Services\StockPolicy;
use App\Http\Resources\InventorySettingResource;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class InventorySettingController extends Controller
{
    // BigCommerce's limits.
    private const MAX_MESSAGES = 10;
    private const MAX_MESSAGE_LENGTH = 50;
    private const MAX_EXPECTATION_LENGTH = 200;

    // Exact values from screenshots
    private array $productNoLonger = [
        'Hide the product',
        'Hide the product, but leave the product page accessible',
        'Redirect to category page',
        'Do nothing',
    ];

    private array $optionNoLongerSold = [
        'Hide the option',
        'Mark the option as out of stock',
        'Do nothing',
    ];

    private array $updateStockLevels = [
        'When an order is placed',
        'When order status is changed to "completed" or "shipped"',
    ];

    private array $stockLevelDisplay = [
        'Show stock levels',
        'Only show stock levels when stock is low',
        'Don’t show stock levels',
    ];

    public function getSettings()
    {
        try {
            $storeId = current_store_id();
            if (!$storeId) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Store not selected or token invalid.',
                ], 400);
            }

            $setting = InventorySetting::where('store_id', $storeId)->first();

            return response()->json([
                'status'  => true,
                'message' => 'Inventory settings retrieved successfully',
                'data'    => $setting ? new InventorySettingResource($setting) : null,
                'options' => [
                    'productNoLongerSold' => $this->productNoLonger,
                    'optionNoLongerSold'  => $this->optionNoLongerSold,
                    'updateStockLevels'   => $this->updateStockLevels,
                    'stockLevelDisplay'   => $this->stockLevelDisplay,
                ],
            ], 200);
        } catch (\Exception $e) {
            Log::error('Error fetching inventory settings: ' . $e->getMessage());
            return response()->json([
                'status'  => false,
                'message' => 'Failed to retrieve inventory settings',
            ], 500);
        }
    }

    public function saveSettings(Request $request)
    {
        try {
            $storeId = current_store_id();
            if (!$storeId) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Store not selected or token invalid.',
                ], 400);
            }

            $request->validate([
                'productNoLongerSold'             => ['nullable', Rule::in($this->productNoLonger)],
                'optionNoLongerSold'              => ['nullable', Rule::in($this->optionNoLongerSold)],
                'updateStockLevels'               => ['nullable', Rule::in($this->updateStockLevels)],
                'autoAdjustStockOnRefundCancel'   => 'nullable|boolean',

                'stockLevelDisplay'               => ['nullable', Rule::in($this->stockLevelDisplay)],
                'outOfStockMessage'               => 'nullable|string|max:255',
                'showOosOnListing'                => 'nullable|boolean',

                'showQuantityOnBackorder'         => 'nullable|boolean',
                'showBackorderMessage'            => 'nullable|boolean',
                'showPreOrderInventory'           => 'nullable|boolean',
                'backorderMessages'               => 'nullable|array|max:' . self::MAX_MESSAGES,
                'backorderMessages.*.id'          => 'nullable|integer|min:1',
                'backorderMessages.*.name'        => 'required_with:backorderMessages|string|max:255',
                'backorderMessages.*.message'     => 'nullable|string|max:' . self::MAX_MESSAGE_LENGTH,
                'backorderMessages.*.isDefault'   => 'nullable|boolean',

                'showQuantityOnHand'              => 'nullable|boolean',
                'showBackorderAvailabilityPrompt' => 'nullable|boolean',
                'moreAvailableForBackorder'       => 'nullable|string|max:' . self::MAX_MESSAGE_LENGTH,
                'showShippingExpectation'         => 'nullable|boolean',
                'shippingExpectationMessage'      => 'nullable|string|max:' . self::MAX_EXPECTATION_LENGTH,

                'lowStockEmail'                   => 'nullable|email|max:255',
                'outOfStockEmail'                 => 'nullable|email|max:255',
            ]);

            $data = [
                'product_no_longer_sold'                => $request->productNoLongerSold,
                'option_no_longer_sold'                 => $request->optionNoLongerSold,
                'update_stock_levels'                   => $request->updateStockLevels,
                'stock_level_display'                   => $request->stockLevelDisplay,
                'out_of_stock_message'                  => $request->outOfStockMessage,
                'more_available_for_backorder'          => $request->moreAvailableForBackorder,
                'shipping_expectation_message'          => $request->shippingExpectationMessage,
                'low_stock_email'                       => $request->lowStockEmail,
                'out_of_stock_email'                    => $request->outOfStockEmail,
            ];

            // Only when sent: a client that does not know a setting keeps it.
            $switches = [
                'autoAdjustStockOnRefundCancel' => 'auto_adjust_stock_on_refund_cancel',
                'showOosOnListing' => 'show_oos_on_listing',
                'showQuantityOnBackorder' => 'show_quantity_on_backorder',
                'showBackorderMessage' => 'show_backorder_message',
                'showQuantityOnHand' => 'show_quantity_on_hand',
                'showBackorderAvailabilityPrompt' => 'show_backorder_availability_prompt',
                'showShippingExpectation' => 'show_shipping_expectation',
            ];
            if (\Illuminate\Support\Facades\Schema::connection('tenant')->hasColumn('inventory_settings', 'show_pre_order_inventory')) {
                $switches['showPreOrderInventory'] = 'show_pre_order_inventory';
            }
            foreach ($switches as $key => $column) {
                if ($request->has($key)) {
                    $data[$column] = $request->boolean($key);
                }
            }

            // Remove nulls so only sent fields are updated
            $data = array_filter($data, fn($v) => !is_null($v));

            $existing = InventorySetting::where('store_id', $storeId)->first();
            $removedMessageIds = [];
            if ($request->has('backorderMessages')) {
                [$data['backorder_messages'], $removedMessageIds] = $this->backorderMessages(
                    $existing?->backorder_messages ?? [],
                    array_values($request->input('backorderMessages') ?? [])
                );
            }

            $setting = InventorySetting::updateOrCreate(
                ['store_id' => $storeId],
                $data
            );
            // Products using a deleted message go back to the default one.
            if ($removedMessageIds !== [] && StockPolicy::ready()) {
                Product::query()->where('store_id', $storeId)->whereIn('backorder_message_id', $removedMessageIds)
                    ->update(['backorder_message_id' => null]);
            }
            // Product responses carry the backorder message.
            ProductCache::bump($storeId);

            return response()->json([
                'status'  => true,
                'message' => $setting->wasRecentlyCreated
                    ? 'Inventory settings created successfully'
                    : 'Inventory settings updated successfully',
                'data'    => new InventorySettingResource($setting),
            ], $setting->wasRecentlyCreated ? 201 : 200);
        } catch (ValidationException $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Validation failed',
                'errors'  => $e->errors(),
            ], 422);
        } catch (\Exception $e) {
            Log::error('Error saving inventory settings: ' . $e->getMessage());
            return response()->json([
                'status'  => false,
                'message' => 'Failed to save inventory settings',
            ], 500);
        }
    }

    /**
     * GET /api/dashboard/inventory/backorder-messages
     * Options of the backorder message dropdown in Edit inventory. The
     * settings themselves need the settings permission; this does not.
     */
    public function listBackorderMessages()
    {
        $setting = InventorySetting::query()->where('store_id', (int) current_store_id())->first();

        return response()->json(['status' => true, 'data' => array_values($setting?->backorder_messages ?? [])]);
    }

    /**
     * POST /api/dashboard/inventory/backorder-messages {"name", "message"}
     * "Add new message" of the product's backorder message window.
     */
    public function storeBackorderMessage(Request $request)
    {
        $storeId = current_store_id();
        if (!$storeId) {
            return response()->json(['status' => false, 'message' => 'Store not selected or token invalid.'], 400);
        }
        $validated = $request->validate([
            'name'      => 'required|string|max:255',
            'message'   => 'required|string|max:' . self::MAX_MESSAGE_LENGTH,
        ]);

        $setting = InventorySetting::firstOrNew(['store_id' => $storeId]);
        $current = $setting->backorder_messages ?? [];
        if (count($current) >= self::MAX_MESSAGES) {
            throw ValidationException::withMessages(['name' => ['You can create up to ' . self::MAX_MESSAGES . ' backorder messages.']]);
        }
        [$messages] = $this->backorderMessages($current, [...$current, $validated]);
        $setting->backorder_messages = $messages;
        $setting->save();
        ProductCache::bump($storeId);

        return response()->json(['status' => true, 'message' => 'Backorder message added.', 'data' => end($messages)], 201);
    }

    /**
     * The list to store: ids stay with their message (products refer to
     * them), new messages get the next free id, and exactly one is the
     * default. The default cannot be deleted without choosing another one.
     *
     * @return array{0: array<int, array>, 1: array<int, int>} messages, ids removed
     */
    private function backorderMessages(array $current, array $sent): array
    {
        $currentIds = array_map(fn ($row) => (int) ($row['id'] ?? 0), $current);
        $nextId = max([0, ...$currentIds]) + 1;

        $messages = [];
        $used = [];
        $hasDefault = false;
        foreach ($sent as $row) {
            $id = (int) ($row['id'] ?? 0);
            if (!in_array($id, $currentIds, true) || $id <= 0 || in_array($id, $used, true)) {
                $id = $nextId++;
            }
            $used[] = $id;
            $isDefault = !$hasDefault && filter_var($row['isDefault'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $hasDefault = $hasDefault || $isDefault;
            $messages[] = ['id' => $id, 'name' => $row['name'], 'message' => $row['message'] ?? null, 'isDefault' => $isDefault];
        }

        if (!$hasDefault) {
            $previous = (int) (collect($current)->first(fn ($row) => !empty($row['isDefault']))['id'] ?? 0);
            if ($previous > 0 && !in_array($previous, $used, true)) {
                throw ValidationException::withMessages([
                    'backorderMessages' => ['The default backorder message cannot be deleted. Choose another default first.'],
                ]);
            }
            foreach ($messages as $index => $row) {
                if ($previous > 0 ? $row['id'] === $previous : $index === 0) {
                    $messages[$index]['isDefault'] = true;
                }
            }
        }

        return [$messages, array_values(array_diff($currentIds, $used))];
    }
}
