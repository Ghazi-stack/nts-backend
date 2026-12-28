<?php

namespace App\Http\Controllers\api\Web;

use App\Http\Controllers\Controller;
use App\Services\Checkout\CheckoutPolicy;
use App\Services\Checkout\CheckoutSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** What the storefront checkout needs from Settings > Checkout. */
class StorefrontCheckoutSettingController extends Controller
{
    public function __construct(private CheckoutSettings $settings)
    {
    }

    /** GET /api/web/checkout/settings */
    public function show(): JsonResponse
    {
        $storeId = (int) current_store_id();
        if ($storeId <= 0) {
            return response()->json(['status' => false, 'message' => 'Store not found.'], 404);
        }
        $settings = $this->settings->forStore($storeId);
        $security = $this->settings->security($storeId);

        return response()->json(['status' => true, 'data' => [
            'confirmationContactEmail' => $settings['confirmationContactEmail'] ?: current_store_registry()?->email,
            'googleMapsApiKey'         => $settings['addressAutocomplete'] ? $settings['googleMapsApiKey'] : null,
        ] + $settings + [
            'recaptchaSiteKey' => $settings['recaptchaEnabled'] ? $security['recaptchaSiteKey'] : null,
            'privacyPolicyUrl' => $security['privacyPolicyUrl'],
        ]]);
    }

    /**
     * POST /api/web/checkout/customer-check {email}: what checkout does after
     * a guest types an email. Says nothing about accounts unless the store
     * asks existing customers to sign in.
     */
    public function customerCheck(Request $request, CheckoutPolicy $policy): JsonResponse
    {
        $validated = $request->validate(['email' => 'required|email|max:255']);
        $storeId = (int) current_store_id();
        if ($storeId <= 0) {
            return response()->json(['status' => false, 'message' => 'Store not found.'], 404);
        }
        $settings = $this->settings->forStore($storeId);
        $action = match (true) {
            $settings['accountRequirement'] === 'account_required' => 'require_sign_in',
            $settings['existingAccounts'] === 'allow_guest'        => 'continue',
            !$policy->hasAccount($storeId, $validated['email'])    => 'continue',
            default                                                => $settings['existingAccounts'],
        };

        return response()->json(['status' => true, 'data' => [
            'action'             => $action,
            'passwordlessSignIn' => $action !== 'continue' && $settings['passwordlessSignIn'],
        ]]);
    }
}
