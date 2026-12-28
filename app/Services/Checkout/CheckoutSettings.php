<?php

namespace App\Services\Checkout;

use App\Models\CheckoutSetting;
use App\Models\StoreSetting;
use Illuminate\Database\QueryException;

/**
 * Settings > Checkout, with the same options as BigCommerce. The defaults
 * are how checkout works for a store that never saved this page.
 */
class CheckoutSettings
{
    public const CHECKOUT_TYPES = ['optimized', 'custom'];
    public const ACCOUNT_REQUIREMENTS = ['guest_allowed', 'auto_create', 'account_required'];
    public const EXISTING_ACCOUNTS = ['allow_guest', 'prompt_sign_in', 'require_sign_in'];
    public const PRIVACY_CONSENTS = ['none', 'checkbox', 'automatic'];
    public const SHIPPING_DEFAULTS = ['cheapest_no_pickup', 'cheapest', 'most_expensive', 'none'];
    public const COUPON_FIELDS = ['link', 'always'];
    public const TERMS_TYPES = ['link', 'text'];

    public const DEFAULTS = [
        'checkoutType'                           => 'optimized',
        'customCheckoutScriptUrl'                => null,
        'customCheckoutSriHash'                  => null,
        'customCheckoutSupportsOptimizedSettings' => false,
        'customCheckoutPreloadData'              => false,
        'useCheckoutScriptForConfirmation'       => true,
        'accountRequirement'                     => 'guest_allowed',
        'existingAccounts'                       => 'allow_guest',
        'phoneValidation'                        => false,
        'recaptchaEnabled'                       => false,
        'passwordlessSignIn'                     => false,
        'guestPrivacyConsent'                    => 'none',
        'defaultShippingOption'                  => 'cheapest_no_pickup',
        'allowMultipleAddresses'                 => true,
        'addressAutocomplete'                    => false,
        'googleMapsApiKey'                       => null,
        'billingSameAsShipping'                  => true,
        'couponField'                            => 'link',
        'allowOrderComments'                     => true,
        'requireTerms'                           => false,
        'termsType'                              => 'link',
        'termsUrl'                               => null,
        'termsText'                              => null,
        'enhancedCheckout'                       => true,
        'walletButtonsAtTop'                     => true,
        'labelsInsideFields'                     => true,
        'confirmationContactEmail'               => null,
        'confirmationScriptUrl'                  => null,
        'confirmationSriHash'                    => null,
    ];

    /** @return array<string, mixed> every setting, saved or default */
    public function forStore(int $storeId): array
    {
        try {
            $saved = CheckoutSetting::query()->where('store_id', $storeId)->first()?->settings ?? [];
        } catch (QueryException $e) {
            // A tenant that has not run the migration yet checks out as before.
            if ($e->getCode() !== '42S02') {
                throw $e;
            }
            $saved = [];
        }

        return array_intersect_key($saved, self::DEFAULTS) + self::DEFAULTS;
    }

    public function save(int $storeId, array $changes): array
    {
        $settings = array_intersect_key($changes, self::DEFAULTS) + $this->forStore($storeId);
        CheckoutSetting::query()->updateOrCreate(['store_id' => $storeId], ['settings' => $settings]);

        return $settings;
    }

    /** What Settings > Security & Privacy holds for checkout. The secret key never leaves the server. */
    public function security(int $storeId): array
    {
        $saved = StoreSetting::query()->where('store_id', $storeId)->orderByDesc('id')->first()?->securityPrivacy;
        $text = fn (string $key) => is_string($saved[$key] ?? null) && trim($saved[$key]) !== '' ? trim($saved[$key]) : null;

        return [
            'recaptchaSiteKey'   => $text('recaptchaSiteKey'),
            'recaptchaSecretKey' => $text('recaptchaSecretKey'),
            'privacyPolicyUrl'   => $text('privacyPolicyUrl'),
        ];
    }
}
