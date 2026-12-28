<?php

namespace App\Http\Controllers\api\Web;

use App\Http\Controllers\Controller;
use App\Services\Shipping\CountryStateProvider;
use App\Services\Shipping\ShippingAddressRules;
use App\Services\Shipping\ShippingCountryListService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Throwable;

/** Country and state/province dropdowns of the storefront shipping address. */
class StorefrontShippingLocationController extends Controller
{
    /** GET /api/web/shipping/countries */
    public function countries(ShippingCountryListService $countryList): JsonResponse
    {
        $storeId = (int) current_store_id();
        if ($storeId < 1) {
            return response()->json(['success' => false, 'message' => 'Store not selected or token invalid.'], 400);
        }

        try {
            $countries = $countryList->forStore($storeId);
        } catch (Throwable $e) {
            report($e);

            return response()->json(['success' => false, 'message' => 'Shipping countries could not be retrieved.'], 500);
        }

        return response()->json([
            'success' => true,
            'message' => 'Shipping countries retrieved successfully.',
            'data' => $countries,
        ]);
    }

    /**
     * GET /api/web/shipping/states?country=US
     *
     * data: the country's states/provinces (unchanged). requiresState and
     * hasPostalCodes tell the form which fields the country needs, as
     * BigCommerce checkout: the state is required only when requiresState
     * is true (optional otherwise, even when the country has states); the
     * postal code is shown and required only when hasPostalCodes is true.
     */
    public function states(Request $request, CountryStateProvider $provider): JsonResponse
    {
        $country = $request->query('country');
        $country = is_string($country) ? strtoupper(trim($country)) : $country;

        $validator = Validator::make(['country' => $country], [
            'country' => ['required', 'string', 'regex:/\A[A-Z]{2}\z/'],
        ], ['country.regex' => 'The country must be a 2-letter ISO country code.']);
        if ($validator->fails()) {
            return $this->invalidCountry($validator->errors()->toArray());
        }

        try {
            $states = $provider->states($country);
        } catch (Throwable $e) {
            report($e);

            return response()->json(['success' => false, 'message' => 'States could not be retrieved.'], 500);
        }

        if ($states === null) {
            return $this->invalidCountry(['country' => ['The selected country is invalid.']]);
        }

        return response()->json([
            'success' => true,
            'message' => 'States retrieved successfully.',
            'data' => $states,
        ] + ShippingAddressRules::forCountry($country))
            // Reference data, the same for every store: the browser reuses it
            // instead of asking again on every checkout render.
            ->header('Cache-Control', 'private, max-age=3600');
    }

    private function invalidCountry(array $errors): JsonResponse
    {
        return response()->json(['success' => false, 'message' => 'Validation failed.', 'errors' => $errors], 422);
    }
}
