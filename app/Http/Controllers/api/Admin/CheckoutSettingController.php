<?php

namespace App\Http\Controllers\api\Admin;

use App\Http\Controllers\Controller;
use App\Services\Checkout\CheckoutSettings;
use App\Support\ApiCase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Settings > Checkout. */
class CheckoutSettingController extends Controller
{
    private const SRI_HASH = 'regex:/\Asha(256|384|512)-[A-Za-z0-9+\/]+={0,2}\z/';

    public function __construct(private CheckoutSettings $settings)
    {
    }

    /** GET /api/dashboard/settings/checkout */
    public function show(): JsonResponse
    {
        return $this->answer($this->settings->forStore((int) current_store_id()), 'Checkout settings retrieved.');
    }

    /** PUT /api/dashboard/settings/checkout: a setting that is not sent keeps its value. */
    public function update(Request $request): JsonResponse
    {
        $storeId = (int) current_store_id();
        $url = ['sometimes', 'nullable', 'string', 'max:2048', 'url:https'];
        $hash = ['sometimes', 'nullable', 'string', 'max:255', self::SRI_HASH];
        $rules = [
            'checkoutType'             => ['sometimes', Rule::in(CheckoutSettings::CHECKOUT_TYPES)],
            'customCheckoutScriptUrl'  => $url,
            'customCheckoutSriHash'    => $hash,
            'accountRequirement'       => ['sometimes', Rule::in(CheckoutSettings::ACCOUNT_REQUIREMENTS)],
            'existingAccounts'         => ['sometimes', Rule::in(CheckoutSettings::EXISTING_ACCOUNTS)],
            'guestPrivacyConsent'      => ['sometimes', Rule::in(CheckoutSettings::PRIVACY_CONSENTS)],
            'defaultShippingOption'    => ['sometimes', Rule::in(CheckoutSettings::SHIPPING_DEFAULTS)],
            'couponField'              => ['sometimes', Rule::in(CheckoutSettings::COUPON_FIELDS)],
            'googleMapsApiKey'         => ['sometimes', 'nullable', 'string', 'max:255'],
            'termsType'                => ['sometimes', Rule::in(CheckoutSettings::TERMS_TYPES)],
            'termsUrl'                 => $url,
            'termsText'                => ['sometimes', 'nullable', 'string', 'max:65000'],
            'confirmationContactEmail' => ['sometimes', 'nullable', 'email', 'max:255'],
            'confirmationScriptUrl'    => $url,
            'confirmationSriHash'      => $hash,
        ];
        $switches = array_keys(array_filter(CheckoutSettings::DEFAULTS, 'is_bool'));
        $changes = validator(
            ApiCase::camelInput($request->all()),
            $rules + array_fill_keys($switches, ['sometimes', 'required', 'boolean'])
        )->validate();
        foreach ($switches as $switch) {
            if (array_key_exists($switch, $changes)) {
                $changes[$switch] = (bool) $changes[$switch];
            }
        }

        $this->checkRequiredTogether($changes + $this->settings->forStore($storeId), $storeId);

        return $this->answer($this->settings->save($storeId, $changes), 'Checkout settings saved.');
    }

    private function checkRequiredTogether(array $settings, int $storeId): void
    {
        $security = $this->settings->security($storeId);
        $errors = array_filter([
            'customCheckoutScriptUrl' => $settings['checkoutType'] === 'custom' && !$settings['customCheckoutScriptUrl']
                ? 'Enter the script URL of the custom checkout.' : null,
            'googleMapsApiKey' => $settings['addressAutocomplete'] && !$settings['googleMapsApiKey']
                ? 'Enter a Google Maps API key to use address autocomplete.' : null,
            'termsUrl' => $settings['requireTerms'] && $settings['termsType'] === 'link' && !$settings['termsUrl']
                ? 'Enter the link to your terms and conditions page.' : null,
            'termsText' => $settings['requireTerms'] && $settings['termsType'] === 'text' && !$settings['termsText']
                ? 'Enter your terms and conditions.' : null,
            'recaptchaEnabled' => $settings['recaptchaEnabled'] && (!$security['recaptchaSiteKey'] || !$security['recaptchaSecretKey'])
                ? 'Add your reCAPTCHA site key and secret key in Security & Privacy first.' : null,
            'guestPrivacyConsent' => $settings['guestPrivacyConsent'] !== 'none' && !$security['privacyPolicyUrl']
                ? 'Add your privacy policy URL in Security & Privacy first.' : null,
        ]);
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function answer(array $settings, string $message): JsonResponse
    {
        $security = $this->settings->security((int) current_store_id());

        return response()->json(['status' => true, 'message' => $message, 'data' => $settings + [
            'storeEmail'          => current_store_registry()?->email,
            'recaptchaConfigured' => $security['recaptchaSiteKey'] !== null && $security['recaptchaSecretKey'] !== null,
            'privacyPolicyUrl'    => $security['privacyPolicyUrl'],
        ]]);
    }
}
