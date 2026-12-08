<?php

namespace App\Http\Controllers\api\Web;

use App\Http\Controllers\Controller;
use App\Services\StoreIdentity;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class StorefrontStoreProfileController extends Controller
{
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
