<?php

namespace App\Services\Checkout;

use App\Mail\WelcomeLoginMail;
use App\Models\Customer;
use App\Models\User;
use App\Services\TransactionalEmailService;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

/** Applies Settings > Checkout when an order is placed. */
class CheckoutPolicy
{
    private const RECAPTCHA_URL = 'https://www.google.com/recaptcha/api/siteverify';

    public function __construct(private CheckoutSettings $settings)
    {
    }

    /**
     * Why this checkout cannot continue, as a 422 body; null when it can.
     * Runs before any payment is made.
     */
    public function orderProblem(int $storeId, bool $isGuest, array $order, array $input): ?array
    {
        $settings = $this->settings->forStore($storeId);

        if ($isGuest) {
            if ($settings['accountRequirement'] === 'account_required') {
                return $this->accountRequired();
            }
            if ($settings['existingAccounts'] === 'require_sign_in' && $this->hasAccount($storeId, $order['email'])) {
                return $this->signInRequired();
            }
            if ($settings['guestPrivacyConsent'] === 'checkbox' && !$this->accepted($input['privacyPolicyConsent'] ?? null)) {
                return $this->fieldProblem('privacyPolicyConsent', 'You must agree to the privacy policy to continue.', 'privacy_consent_required');
            }
        }
        if (!$settings['allowMultipleAddresses'] && ($order['isMultiAddress'] ?? false)) {
            return $this->fieldProblem('isMultiAddress', 'This store ships an order to one address only.', 'multiple_addresses_not_allowed');
        }
        if ($settings['phoneValidation'] && ($field = $this->invalidPhoneField($order)) !== null) {
            return $this->fieldProblem($field, 'Enter a valid phone number with the country code, for example +14155552671.', 'invalid_phone');
        }
        if ($settings['requireTerms'] && !$this->accepted($input['termsAccepted'] ?? null)) {
            return $this->fieldProblem('termsAccepted', 'You must accept the terms and conditions to place the order.', 'terms_required');
        }
        if ($settings['recaptchaEnabled'] && !$this->passesRecaptcha($storeId, $input['recaptchaToken'] ?? null)) {
            return $this->fieldProblem('recaptchaToken', 'Please complete the reCAPTCHA check and try again.', 'recaptcha_failed');
        }

        return null;
    }

    /** Wallets (Apple Pay, Google Pay, PayPal...) started by a guest: BigCommerce keeps them for signed-in customers. */
    public function walletProblem(int $storeId, bool $isGuest): ?array
    {
        if (!$isGuest) {
            return null;
        }
        $settings = $this->settings->forStore($storeId);
        if ($settings['accountRequirement'] === 'account_required') {
            return $this->accountRequired();
        }

        return $settings['existingAccounts'] === 'require_sign_in' ? $this->signInRequired() : null;
    }

    public function keepsComments(int $storeId): bool
    {
        return (bool) $this->settings->forStore($storeId)['allowOrderComments'];
    }

    public function createsAccounts(int $storeId): bool
    {
        return $this->settings->forStore($storeId)['accountRequirement'] === 'auto_create';
    }

    public function hasAccount(int $storeId, string $email): bool
    {
        return User::on('tenant')->where('store_id', $storeId)->where('userRole', 2)
            ->whereRaw('LOWER(TRIM(email)) = ?', [mb_strtolower(trim($email))])->exists();
    }

    /**
     * "Automatically create one after ordering": the guest's customer becomes
     * an account with an unknown password, and the shopper gets a link to
     * choose one. The link goes to the order's email address only.
     */
    public function createAccount(int $storeId, Customer $customer, string $email): void
    {
        try {
            if ($this->hasAccount($storeId, $email)) {
                return;
            }
            $user = User::on('tenant')->create([
                'name'        => trim("{$customer->first_name} {$customer->last_name}") ?: $email,
                'email'       => $email,
                'password'    => Hash::make(Str::random(40)),
                'customer_id' => $customer->id,
                'store_id'    => $storeId,
                'userRole'    => 2,
            ]);
            if ($customer->user_type === 'guest') {
                $customer->user_type = null;
                $customer->save();
            }
            if (app(TransactionalEmailService::class)->isEnabled($storeId, 'account_created')) {
                $link = store_frontend_url($storeId) . '/auth/reset-password?token='
                    . Password::broker()->createToken($user) . '&email=' . urlencode($email);
                Mail::to($email)->send(new WelcomeLoginMail($user->name, $email, $link, $storeId));
            }
        } catch (\Throwable $e) {
            // The order is already placed and paid.
            Log::error('Account after checkout could not be created.', ['store_id' => $storeId, 'error' => $e->getMessage()]);
        }
    }

    private function passesRecaptcha(int $storeId, mixed $token): bool
    {
        $secret = $this->settings->security($storeId)['recaptchaSecretKey'];
        if ($secret === null) {
            // The keys were removed after the option was turned on.
            Log::warning('Checkout reCAPTCHA is on but the store has no secret key.', ['store_id' => $storeId]);

            return true;
        }
        if (!is_string($token) || $token === '') {
            return false;
        }
        try {
            $answer = Http::asForm()->timeout(5)->post(self::RECAPTCHA_URL, ['secret' => $secret, 'response' => $token]);
        } catch (\Throwable $e) {
            $answer = null;
        }
        if ($answer === null || !$answer->successful()) {
            // Google cannot be reached: do not stop the store from selling.
            Log::warning('Checkout reCAPTCHA could not be verified.', ['store_id' => $storeId]);

            return true;
        }

        return $answer->json('success') === true;
    }

    private function invalidPhoneField(array $order): ?string
    {
        $phones = ['phone' => $order['phone'] ?? null, 'billingAddress.phone' => $order['billingAddress']['phone'] ?? null];
        foreach ($order['destinations'] ?? [] as $index => $destination) {
            $phones["destinations.{$index}.phone"] = $destination['phone'] ?? null;
        }
        foreach ($phones as $field => $phone) {
            if (is_string($phone) && trim($phone) !== ''
                && !preg_match('/\A\+[1-9]\d{6,14}\z/', preg_replace('/[\s().-]/', '', $phone))) {
                return $field;
            }
        }

        return null;
    }

    private function accepted(mixed $value): bool
    {
        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    private function accountRequired(): array
    {
        return ['status' => false, 'message' => 'Sign in or create an account to check out.', 'reason' => 'account_required'];
    }

    private function signInRequired(): array
    {
        return ['status' => false, 'message' => 'Sign in to check out with this email address.', 'reason' => 'sign_in_required'];
    }

    private function fieldProblem(string $field, string $message, string $reason): array
    {
        return ['status' => false, 'message' => $message, 'reason' => $reason, 'errors' => [$field => [$message]]];
    }
}
