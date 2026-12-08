<?php

namespace App\Http\Controllers\api\Web;

use App\Http\Controllers\Controller;
use App\Services\StoreIdentity;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class StorefrontStoreProfileController extends Controller
{
    public function update(Request $request, StoreIdentity $storeIdentity)
    {
        $store = $storeIdentity->storeForRequest($request);
        if (!$store || empty($store->store_hash)) {
            return response()->json([
                'status' => false,
                'message' => 'Store not found.',
            ], 404);
        }

        $validated = $request->validate([
            'name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'storeAddress' => ['sometimes', 'nullable', 'array'],
            'storeAddressFull' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'addressType' => ['sometimes', 'nullable', 'string', 'max:255'],
            'email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:50'],
        ]);

        $columnMap = [
            'name' => 'name',
            'storeAddress' => 'store_address',
            'storeAddressFull' => 'store_address_full',
            'addressType' => 'address_type',
            'email' => 'email',
            'phone' => 'phone',
        ];
        $updates = [];
        foreach ($columnMap as $requestKey => $column) {
            if (array_key_exists($requestKey, $validated)) {
                $value = $validated[$requestKey];
                $updates[$column] = $requestKey === 'storeAddress' && $value !== null
                    ? json_encode($value, JSON_THROW_ON_ERROR)
                    : $value;
            }
        }

        if ($updates !== []) {
            DB::connection('central')->table('stores')
                ->where('store_hash', $store->store_hash)
                ->where('provisioning_status', 'active')
                ->update($updates);
        }

        $profile = DB::connection('central')->table('stores')
            ->where('store_hash', $store->store_hash)
            ->where('provisioning_status', 'active')
            ->first([
                'name',
                'store_address',
                'store_address_full',
                'address_type',
                'email',
                'phone',
            ]);

        if (!$profile) {
            return response()->json([
                'status' => false,
                'message' => 'Store not found.',
            ], 404);
        }

        $storeAddress = $profile->store_address;
        if (is_string($storeAddress)) {
            $decodedAddress = json_decode($storeAddress, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                $storeAddress = $decodedAddress;
            }
        }

        return response()->json([
            'status' => true,
            'message' => 'Store profile updated successfully.',
            'data' => [
                'name' => $profile->name,
                'storeAddress' => $storeAddress,
                'storeAddressFull' => $profile->store_address_full,
                'addressType' => $profile->address_type,
                'email' => $profile->email,
                'phone' => $profile->phone,
            ],
        ]);
    }

    public function show(Request $request, StoreIdentity $storeIdentity)
    {
        $store = $storeIdentity->storeForRequest($request);
        if (!$store || empty($store->store_hash)) {
            return response()->json([
                'status' => false,
                'message' => 'Store not found.',
            ], 404);
        }

        $profile = DB::connection('central')->table('stores')
            ->where('store_hash', $store->store_hash)
            ->first([
                'name',
                'store_address',
                'store_address_full',
                'address_type',
                'email',
                'phone',
            ]);

        if (!$profile) {
            return response()->json([
                'status' => false,
                'message' => 'Store not found.',
            ], 404);
        }

        $storeAddress = $profile->store_address;
        if (is_string($storeAddress)) {
            $decodedAddress = json_decode($storeAddress, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                $storeAddress = $decodedAddress;
            }
        }

        return response()->json([
            'status' => true,
            'message' => 'Store profile retrieved successfully.',
            'data' => [
                'name' => $profile->name,
                'storeAddress' => $storeAddress,
                'storeAddressFull' => $profile->store_address_full,
                'addressType' => $profile->address_type,
                'email' => $profile->email,
                'phone' => $profile->phone,
            ],
        ]);
    }
}
