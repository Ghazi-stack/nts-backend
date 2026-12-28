<?php

namespace App\Http\Controllers\API\FedEx;

use App\Http\Controllers\Controller;
use App\Models\StoreShippingAddress;
use App\Support\ApiCase;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

/**
 * Store shipping origin (pickup) address. The API uses camelCase keys
 * (addressLine1, postalCode, countryCode, stateCode, ...); legacy
 * snake_case request keys are still accepted. Columns stay snake_case.
 */
class StoreShippingAddressController extends Controller
{
    /** camelCase API field => store_shipping_address column. */
    private const FIELDS = [
        'addressLine1' => 'address_line_1',
        'addressLine2' => 'address_line_2',
        'city'         => 'city',
        'postalCode'   => 'postal_code',
        'country'      => 'country',
        'countryCode'  => 'country_code',
        'state'        => 'state',
        'stateCode'    => 'state_code',
        'phoneNumber'  => 'phone_number',
    ];

    /**
     * GET /store-shipping-address/get-address
     *
     * Current pickup/origin address return karti hai
     * Screenshot 1 jaisa — address card dikhega with Edit button
     */
    public function index(): JsonResponse
    {
        $storeId = current_store_id();
        if (!$storeId) {
            return response()->json([
                'status' => false,
                'message' => 'Store not selected or token invalid.'
            ], 400);
        }

        $address = StoreShippingAddress::getActive($storeId);

        return response()->json([
            'success' => true,
            'data'    => ApiCase::toCamel($address),
        ]);
    }

    /**
     * POST /store-shipping-address/save-address
     *
     * Pickup address create ya update karti hai
     * Screenshot 2 jaisa — "Configure shipping address" modal ka Submit button
     *
     * Sirf ek address per store — agar pehle se hai to update, nahi hai to create
     */
    public function store(Request $request): JsonResponse
    {
        $storeId = current_store_id();
        if (!$storeId) {
            return response()->json([
                'status' => false,
                'message' => 'Store not selected or token invalid.'
            ], 400);
        }

        $validated = validator(ApiCase::camelInput($request->all()), [
            'addressLine1' => 'required|string|max:255',
            'addressLine2' => 'sometimes|nullable|string|max:255',
            'city'         => 'required|string|max:255',
            'postalCode'   => 'required|string|max:20',
            'country'      => 'sometimes|string|max:255',
            'countryCode'  => 'sometimes|string|max:5',
            'state'        => 'sometimes|nullable|string|max:255',
            'stateCode'    => 'sometimes|nullable|string|max:5',
            'phoneNumber'  => 'sometimes|nullable|string|max:20',
        ])->validate();
        $validated = ApiCase::toColumns($validated, self::FIELDS);

        // Map country name to code if not provided
        if (!empty($validated['country']) && empty($validated['country_code'])) {
            $validated['country_code'] = $this->mapCountryCode($validated['country']);
        }

        // Map state name to code if not provided
        if (!empty($validated['state']) && empty($validated['state_code'])) {
            $validated['state_code'] = $this->mapStateCode($validated['state']);
        }

        // Sirf ek address per store — update or create
        $address = StoreShippingAddress::where('store_id', $storeId)->first();

        if ($address) {
            $address->update($validated);
            $message = 'Shipping address updated successfully.';
        } else {
            $validated['store_id']  = $storeId;
            $validated['is_active'] = true;
            $address = StoreShippingAddress::create($validated);
            $message = 'Shipping address created successfully.';
        }

        return response()->json([
            'success' => true,
            'message' => $message,
            'data'    => ApiCase::toCamel($address->fresh()),
        ]);
    }

    /**
     * ISO code of a country name. An unknown name is an error: guessing "US"
     * quoted shipping from the wrong country.
     */
    private function mapCountryCode(string $country): string
    {
        $country = trim($country);
        $aliases = ['usa' => 'US', 'united states of america' => 'US', 'uk' => 'GB', 'great britain' => 'GB'];
        if (isset($aliases[mb_strtolower($country)])) {
            return $aliases[mb_strtolower($country)];
        }
        foreach (app(\App\Services\Shipping\CountryStateProvider::class)->countries() as $option) {
            if (in_array(mb_strtolower($country), [mb_strtolower($option['label']), mb_strtolower($option['value'])], true)) {
                return $option['value'];
            }
        }

        throw \Illuminate\Validation\ValidationException::withMessages([
            'country' => ['Select a valid country, or send its two-letter countryCode.'],
        ]);
    }

    /**
     * Map US state names to codes
     */
    private function mapStateCode(string $state): string
    {
        $map = [
            'Alabama' => 'AL',
            'Alaska' => 'AK',
            'Arizona' => 'AZ',
            'Arkansas' => 'AR',
            'California' => 'CA',
            'Colorado' => 'CO',
            'Connecticut' => 'CT',
            'Delaware' => 'DE',
            'Florida' => 'FL',
            'Georgia' => 'GA',
            'Hawaii' => 'HI',
            'Idaho' => 'ID',
            'Illinois' => 'IL',
            'Indiana' => 'IN',
            'Iowa' => 'IA',
            'Kansas' => 'KS',
            'Kentucky' => 'KY',
            'Louisiana' => 'LA',
            'Maine' => 'ME',
            'Maryland' => 'MD',
            'Massachusetts' => 'MA',
            'Michigan' => 'MI',
            'Minnesota' => 'MN',
            'Mississippi' => 'MS',
            'Missouri' => 'MO',
            'Montana' => 'MT',
            'Nebraska' => 'NE',
            'Nevada' => 'NV',
            'New Hampshire' => 'NH',
            'New Jersey' => 'NJ',
            'New Mexico' => 'NM',
            'New York' => 'NY',
            'North Carolina' => 'NC',
            'North Dakota' => 'ND',
            'Ohio' => 'OH',
            'Oklahoma' => 'OK',
            'Oregon' => 'OR',
            'Pennsylvania' => 'PA',
            'Rhode Island' => 'RI',
            'South Carolina' => 'SC',
            'South Dakota' => 'SD',
            'Tennessee' => 'TN',
            'Texas' => 'TX',
            'Utah' => 'UT',
            'Vermont' => 'VT',
            'Virginia' => 'VA',
            'Washington' => 'WA',
            'West Virginia' => 'WV',
            'Wisconsin' => 'WI',
            'Wyoming' => 'WY',
        ];

        return $map[$state] ?? $state;
    }
}
