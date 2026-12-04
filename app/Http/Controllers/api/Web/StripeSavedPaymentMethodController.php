<?php

namespace App\Http\Controllers\api\Web;

use App\Exceptions\StripeAccountUnavailableException;
use App\Http\Controllers\Controller;
use App\Services\StripeCheckoutCustomers;
use App\Services\StripeConnectAccountResolver;
use App\Services\StripeConnectedPaymentService;
use App\Services\StripeCurrencyConnectionResolver;
use App\Services\StripePaymentSettingsResolver;
use App\Services\StoreIdentity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * A signed-in shopper's saved Stripe cards for one currency (each currency
 * may be charged on a different Stripe account, so its saved cards differ).
 * Only cards attached to the shopper's own Stripe Customer are listed or
 * removed. Card details are limited to brand, last 4 digits and expiry.
 */
class StripeSavedPaymentMethodController extends Controller
{
    public function __construct(
        private StripeCheckoutCustomers $customers,
        private StripeConnectAccountResolver $accounts,
        private StripePaymentSettingsResolver $settings
    ) {}

    public function index(Request $request): JsonResponse
    {
        $context = $this->context($request);
        if ($context instanceof JsonResponse) {
            return $context;
        }
        [$storeId, $shopper, $currency, $options, $enabled] = $context;

        $customerId = $enabled ? $this->customers->savedCustomerId($storeId, (int) $shopper->id, $options) : null;

        try {
            $cards = $customerId !== null ? $this->customers->savedCards($customerId, $options) : [];
        } catch (Throwable $e) {
            Log::warning('Saved Stripe cards could not be listed.', [
                'store_id' => $storeId,
                'currency' => $currency,
                'exception_type' => get_class($e),
            ]);

            return response()->json(['status' => false, 'message' => 'Saved cards could not be loaded. Try again.'], 502);
        }

        return response()->json([
            'status' => true,
            'message' => 'Saved cards retrieved successfully.',
            'data' => [
                'currency' => $currency,
                'savedCardsEnabled' => $enabled,
                'paymentMethods' => $cards,
            ],
        ]);
    }

    public function destroy(Request $request, string $paymentMethodId): JsonResponse
    {
        if (preg_match('/^pm_[A-Za-z0-9]+$/', $paymentMethodId) !== 1) {
            return response()->json(['status' => false, 'message' => 'Saved card not found.'], 404);
        }

        $context = $this->context($request);
        if ($context instanceof JsonResponse) {
            return $context;
        }
        [$storeId, $shopper, $currency, $options] = $context;

        // Removing stays possible after the store turns saved cards off.
        $customerId = $this->customers->savedCustomerId($storeId, (int) $shopper->id, $options);

        try {
            $paymentMethod = $customerId !== null
                ? app(StripeConnectedPaymentService::class)->findPaymentMethod($paymentMethodId, $options)
                : null;
            $owner = $paymentMethod ? StripeCheckoutCustomers::customerOf($paymentMethod) : null;
            if ($owner === null || !hash_equals($customerId, $owner)) {
                return response()->json(['status' => false, 'message' => 'Saved card not found.'], 404);
            }

            $paymentMethod->detach(null, $options);
        } catch (Throwable $e) {
            Log::warning('Saved Stripe card could not be removed.', [
                'store_id' => $storeId,
                'currency' => $currency,
                'exception_type' => get_class($e),
            ]);

            return response()->json(['status' => false, 'message' => 'The saved card could not be removed. Try again.'], 502);
        }

        return response()->json(['status' => true, 'message' => 'Saved card removed successfully.']);
    }

    /**
     * [storeId, shopper, currency, stripe options, saved cards enabled], or
     * the error response.
     */
    private function context(Request $request): array|JsonResponse
    {
        $validator = Validator::make($request->query(), [
            'currency' => ['nullable', 'string', 'size:3', 'alpha'],
        ]);
        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => 'Validation failed.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $storeId = (int) app(StoreIdentity::class)->storeIdForRequest($request);
        if ($storeId < 1) {
            return response()->json(['status' => false, 'message' => 'Store not selected.'], 400);
        }

        // Only this store's own customer accounts have saved cards.
        $shopper = $request->user();
        if (!$shopper || (int) $shopper->store_id !== $storeId || (int) $shopper->userRole !== 2) {
            return response()->json(['status' => false, 'message' => 'Sign in as a customer of this store.'], 403);
        }

        $currency = $request->query('currency');
        $currency = $currency !== null
            ? strtoupper(trim($currency))
            : app(StripeCurrencyConnectionResolver::class)->defaultCurrency($storeId);
        if ($currency === null) {
            return response()->json(['status' => false, 'message' => 'Select a currency.'], 422);
        }

        $resolved = $this->settings->resolve($storeId, $currency);
        $enabled = (bool) (($resolved['active'] ?? false) && ($resolved['settings']['savedCardsEnabled'] ?? false));

        try {
            $options = $this->accounts->optionsForRequest($request, true, $currency);
        } catch (StripeAccountUnavailableException $e) {
            return response()->json(['status' => false, 'message' => $e->getMessage()], 422);
        } catch (Throwable $e) {
            report($e);

            return response()->json(['status' => false, 'message' => 'Stripe is not available for this currency.'], 422);
        }

        return [$storeId, $shopper, $currency, $options, $enabled];
    }
}
