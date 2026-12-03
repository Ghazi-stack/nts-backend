<?php

namespace App\Http\Controllers\API\FedEx;

use App\Http\Controllers\Controller;
use App\Models\ShippingZone;
use App\Services\Shipping\ShippingMethodManager;
use App\Services\Shipping\ShippingZoneMatcher;
use App\Services\Shipping\ShippingZoneService;
use App\Support\ApiCase;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

/**
 * Dashboard shipping zones (BigCommerce-style: ZIP/Postcode, State/Province,
 * Country and Rest of World). Requests and responses use camelCase keys
 * (zoneType, zipCodes, isActive, matchType, locations, ...); legacy
 * snake_case request keys are still accepted by ShippingZoneService.
 */
class ShippingZoneController extends Controller
{
    public function __construct(private ShippingZoneService $zones, private ShippingMethodManager $methods)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $storeId = current_store_id();
        if (!$storeId) {
            return $this->storeMissing();
        }

        $status = $request->query('status');
        $type   = $request->query('type');

        // Zones created before default initialization get their missing defaults.
        foreach (ShippingZone::where('store_id', $storeId)->get() as $zone) {
            $this->methods->ensureDefaults($zone);
        }

        $zones = ShippingZone::where('store_id', $storeId)
            ->with(['shippingMethods.fedexConfiguration'])
            ->when($status === 'enabled', fn($q) => $q->where('is_active', true))
            ->when($status === 'disabled', fn($q) => $q->where('is_active', false))
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->filter(fn(ShippingZone $zone) => !$type || $zone->matchType() === $this->matchTypeFilter($type))
            ->values()
            ->map(fn(ShippingZone $zone) => $zone->toApiArray());

        return response()->json(['success' => true, 'data' => $zones]);
    }

    public function store(Request $request): JsonResponse
    {
        $storeId = current_store_id();
        if (!$storeId) {
            return $this->storeMissing();
        }

        $attributes = $this->zones->validatedAttributes($request->all(), $storeId);
        $attributes['store_id'] = $storeId;

        // The zone and its default methods are created together.
        $zone = \Illuminate\Support\Facades\DB::connection((new ShippingZone())->getConnectionName())->transaction(function () use ($attributes) {
            $zone = ShippingZone::create($attributes);
            $this->methods->ensureDefaults($zone);

            return $zone;
        });

        return response()->json([
            'success' => true,
            'message' => 'Shipping zone created successfully.',
            'data'    => $zone->load('shippingMethods')->toApiArray(),
        ], 201);
    }

    public function show(int $id): JsonResponse
    {
        $storeId = current_store_id();
        if (!$storeId) {
            return $this->storeMissing();
        }

        $zone = ShippingZone::where('id', $id)
            ->where('store_id', $storeId)
            ->first();

        if (!$zone) {
            return $this->notFound();
        }
        // Zones created before default initialization get their missing defaults.
        $this->methods->ensureDefaults($zone);

        return response()->json(['success' => true, 'data' => $zone->load('shippingMethods.fedexConfiguration')->toApiArray()]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $storeId = current_store_id();
        if (!$storeId) {
            return $this->storeMissing();
        }

        $zone = ShippingZone::where('id', $id)->where('store_id', $storeId)->first();
        if (!$zone) {
            return $this->notFound();
        }

        $attributes = $this->zones->validatedAttributes($request->all(), $storeId, $zone);
        $zone->update($attributes);

        return response()->json([
            'success' => true,
            'message' => 'Shipping zone updated successfully.',
            'data'    => $zone->fresh()->load('shippingMethods')->toApiArray(),
        ]);
    }

    public function destroy(int $id): JsonResponse
    {
        $storeId = current_store_id();
        if (!$storeId) {
            return $this->storeMissing();
        }

        $zone = ShippingZone::where('id', $id)->where('store_id', $storeId)->first();
        if (!$zone) {
            return $this->notFound();
        }

        // Also removes the zone's shipping methods: the tenant schema has no
        // cascading foreign key from shipping_methods to shipping_zones.
        $this->zones->delete($zone);

        return response()->json(['success' => true, 'message' => 'Shipping zone deleted successfully.']);
    }

    /** PATCH /toggle-zone/{id}: enable/disable, or set it with {"isActive": bool}. */
    public function toggle(Request $request, int $id): JsonResponse
    {
        $storeId = current_store_id();
        if (!$storeId) {
            return $this->storeMissing();
        }

        $zone = ShippingZone::where('id', $id)->where('store_id', $storeId)->first();
        if (!$zone) {
            return $this->notFound();
        }

        $request->validate(['isActive' => 'sometimes|boolean']);
        $active = $request->has('isActive') ? $request->boolean('isActive') : !$zone->is_active;
        $zone->update(['is_active' => $active]);

        return response()->json([
            'success' => true,
            'message' => $zone->is_active ? 'Shipping zone enabled.' : 'Shipping zone disabled.',
            'data'    => ['id' => $zone->id, 'isActive' => $zone->is_active],
        ]);
    }

    /**
     * GET /match-zone?countryCode=US&stateCode=CA&postalCode=90210
     * Which zone (and methods) checkout would use for an address.
     */
    public function match(Request $request, ShippingZoneMatcher $matcher): JsonResponse
    {
        $storeId = current_store_id();
        if (!$storeId) {
            return $this->storeMissing();
        }

        $validated = $request->validate([
            'countryCode' => 'required|string|size:2',
            'stateCode'   => 'nullable|string|max:10',
            'postalCode'  => 'nullable|string|max:20',
        ]);

        $zone = $matcher->match($storeId, $validated['countryCode'], $validated['stateCode'] ?? null, $validated['postalCode'] ?? null);

        if (!$zone) {
            return response()->json([
                'success' => true,
                'message' => 'No enabled shipping zone covers this address.',
                'data'    => ['zone' => null, 'methods' => [], 'shippingAvailable' => false],
            ]);
        }

        $zone->load('shippingMethods');
        $methods = $zone->activeShippingMethods()->where('store_id', $storeId)->get();

        return response()->json([
            'success' => true,
            'message' => $methods->isEmpty() ? 'The matching zone has no active shipping methods, so shipping is blocked.' : 'Matching shipping zone found.',
            'data'    => [
                'zone'              => $zone->toApiArray(),
                'methods'           => ApiCase::toCamel($methods),
                'shippingAvailable' => $methods->isNotEmpty(),
            ],
        ]);
    }

    // ------------------------------------------------------------------

    private function matchTypeFilter(string $type): string
    {
        return match (strtolower($type)) {
            'zip', 'zip_range' => ShippingZone::MATCH_ZIP,
            'state' => ShippingZone::MATCH_STATE,
            'rest_of_world', 'global' => ShippingZone::MATCH_REST_OF_WORLD,
            default => ShippingZone::MATCH_COUNTRY,
        };
    }

    private function storeMissing(): JsonResponse
    {
        return response()->json([
            'status' => false,
            'message' => 'Store not selected or token invalid.'
        ], 400);
    }

    private function notFound(): JsonResponse
    {
        return response()->json(['success' => false, 'message' => 'Shipping zone not found.'], 404);
    }
}
