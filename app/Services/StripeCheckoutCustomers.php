<?php

namespace App\Services;

use App\Models\StripeCustomer;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Stripe\Customer;
use Stripe\PaymentMethod;

/**
 * Stripe Customers used by checkout, always in the same account context as
 * the payment (the request options of StripeConnectAccountResolver).
 *
 * - Saved cards: one persistent Customer per shopper, Stripe account context
 *   and mode (stripe_customers). A signed-in shopper of a store with saved
 *   cards enabled always pays with that Customer, so every card they save
 *   is reusable on later purchases. The link is recorded before the
 *   checkout transaction starts, so a 3D Secure step, a decline or a retry
 *   never loses it.
 * - "Create Stripe customer on every payment attempt": a new Customer for
 *   each new PaymentIntent of a guest (or of a store with saved cards off).
 *   Retries of the same attempt reuse it through the idempotency key.
 *
 * Creation requests carry only stable owner data (metadata), so a retry with
 * a changed name or email can reuse the same idempotency key; contact
 * details are set by a separate update.
 */
class StripeCheckoutCustomers
{
    /** Legacy platform mode: the platform account of STRIPE_SECRET. */
    public const PLATFORM_LEGACY = 'platform:legacy';

    /** Connect mode sandbox fallback: the platform account of STRIPE_SANDBOX_SECRET. */
    public const PLATFORM_SANDBOX_FALLBACK = 'platform:sandbox_fallback';

    /**
     * Account context of the request options: the connected account
     * (acct_...), or which platform account is charged without one. The two
     * platform contexts use different secret keys and may be different
     * Stripe accounts, so they never share Customers.
     */
    public static function accountKey(array $stripeOptions): string
    {
        $account = $stripeOptions['stripe_account'] ?? null;
        if (is_string($account) && $account !== '') {
            return $account;
        }

        return StripeConnectAccountResolver::connectEnabled()
            ? self::PLATFORM_SANDBOX_FALLBACK
            : self::PLATFORM_LEGACY;
    }

    /** Mode of the secret key the options were prepared with. */
    public static function livemode(): bool
    {
        return StripePlatformKeys::secretMatches(\Stripe\Stripe::getApiKey(), true);
    }

    public function savedCustomerId(int $storeId, int $userId, array $stripeOptions): ?string
    {
        return StripeCustomer::query()
            ->where('store_id', $storeId)
            ->where('user_id', $userId)
            ->where('account_key', self::accountKey($stripeOptions))
            ->where('livemode', self::livemode())
            ->value('stripe_customer_id');
    }

    /**
     * Shopper (users.id) a saved-cards Customer is linked to in this
     * account context, or null when it is nobody's saved-cards Customer.
     */
    public function ownerOf(int $storeId, string $customerId, array $stripeOptions): ?int
    {
        $owner = StripeCustomer::query()
            ->where('store_id', $storeId)
            ->where('account_key', self::accountKey($stripeOptions))
            ->where('livemode', self::livemode())
            ->where('stripe_customer_id', $customerId)
            ->value('user_id');

        return $owner !== null ? (int) $owner : null;
    }

    /**
     * The shopper's saved-cards Customer on this account, created once.
     * Must be called outside the checkout transaction: the link is kept
     * whatever happens to the payment.
     *
     * @param array{email?: ?string, name?: ?string} $details
     */
    public function ensureSavedCustomer(int $storeId, int $userId, array $details, array $stripeOptions): string
    {
        $existing = $this->existingSavedCustomer($storeId, $userId, $details, $stripeOptions);
        if ($existing !== null) {
            return $existing;
        }

        $accountKey = self::accountKey($stripeOptions);
        $livemode = self::livemode();
        // Stable parameters only: the same owner always sends the same
        // request, so the idempotency key can never conflict.
        $customer = Customer::create([
            'metadata' => self::savedCustomerMetadata($storeId, $userId),
        ], $this->withKey($stripeOptions, 'saved_customer_' . hash(
            'sha256',
            implode('|', [$storeId, $userId, $accountKey, $livemode ? 'live' : 'test'])
        )));

        $recorded = $this->record($storeId, $userId, $customer->id, $stripeOptions);
        if ($recorded === $customer->id) {
            $this->updateDetails($customer->id, $details, $stripeOptions);
        }

        return $recorded;
    }

    /**
     * The shopper's saved-cards Customer on this account if one exists
     * (never created here), with its details brought up to date from the
     * shopper's account.
     *
     * @param array{email?: ?string, name?: ?string, phone?: ?string} $details
     */
    public function existingSavedCustomer(int $storeId, int $userId, array $details, array $stripeOptions): ?string
    {
        $existing = $this->savedCustomerId($storeId, $userId, $stripeOptions);
        if ($existing !== null) {
            $this->updateDetails($existing, $details, $stripeOptions);
        }

        return $existing;
    }

    /**
     * A signed-in shopper's details for their Stripe Customer: the account's
     * own name, email and phone, falling back to the checkout form only for
     * what the account lacks.
     *
     * @return array{email: ?string, name: ?string, phone: ?string}
     */
    public static function accountDetails(object $user, array $validated): array
    {
        $clean = function (mixed $value): ?string {
            $value = is_string($value) ? trim($value) : null;

            return $value !== null && $value !== '' ? $value : null;
        };
        $formName = trim(($validated['firstName'] ?? '') . ' ' . ($validated['lastName'] ?? ''));

        return [
            'email' => $clean($user->email ?? null) ?? $clean($validated['email'] ?? null),
            'name' => $clean($user->name ?? null) ?? $clean($formName),
            'phone' => $clean($user->phone_number ?? null) ?? $clean($validated['phone'] ?? null),
        ];
    }

    /**
     * A saved-cards Customer the request refers to (a saved card's Customer,
     * or the Customer of a PaymentIntent being resumed), checked to be this
     * shopper's own. A link lost before it was recorded is restored only
     * when Stripe's own record of the Customer names this store and shopper.
     * Null when it is not theirs.
     */
    public function confirmSavedCustomer(int $storeId, int $userId, string $customerId, array $stripeOptions): ?string
    {
        $own = $this->savedCustomerId($storeId, $userId, $stripeOptions);
        if ($own !== null) {
            return hash_equals($own, $customerId) ? $own : null;
        }

        try {
            $customer = Customer::retrieve($customerId, $stripeOptions);
        } catch (\Stripe\Exception\InvalidRequestException) {
            return null;
        }

        $metadata = $customer->metadata ?? null;
        $matches = empty($customer->deleted)
            && $metadata !== null
            && ($metadata['purpose'] ?? null) === 'saved_cards'
            && (string) ($metadata['store_id'] ?? '') === (string) $storeId
            && (string) ($metadata['user_id'] ?? '') === (string) $userId;
        if (!$matches) {
            return null;
        }

        $recorded = $this->record($storeId, $userId, $customerId, $stripeOptions);
        Log::info('Saved-cards Stripe customer link restored.', [
            'store_id' => $storeId,
            'user_id' => $userId,
            'account_key' => self::accountKey($stripeOptions),
        ]);

        return hash_equals($recorded, $customerId) ? $recorded : null;
    }

    /**
     * A new Customer for one payment attempt (guests, or saved cards off).
     *
     * @param array{email?: ?string, name?: ?string, storeId: int} $details
     */
    public function createAttemptCustomer(array $details, array $stripeOptions, string $idempotencyKey): string
    {
        $customer = Customer::create([
            'metadata' => array_filter([
                'store_id' => (string) $details['storeId'],
                'purpose' => 'payment_attempt',
                'customerType' => $details['customerType'] ?? null,
            ], fn ($value) => $value !== null),
        ], $this->withKey($stripeOptions, $idempotencyKey));

        $this->updateDetails($customer->id, $details, $stripeOptions);

        return $customer->id;
    }

    /**
     * The Stripe Customer a guest's direct PaymentIntent belongs to: one
     * per store, account context, mode and checkout email, reused for that
     * email's later guest checkouts instead of a new Customer each time.
     * Only a Customer this backend created for guest checkouts of this store
     * is reused (metadata purpose guest_checkout, store_id): never a
     * signed-in shopper's saved-cards Customer, and no card is ever saved
     * on it (setup_future_usage needs a signed-in shopper). The list API
     * filters by exact, case-sensitive email and is read-after-write
     * consistent, so the email is stored lowercase. Best effort: null when
     * Stripe cannot be read or written; the payment then proceeds without a
     * Customer, as before.
     *
     * @param array{name?: ?string, phone?: ?string} $details
     */
    public function guestCustomer(int $storeId, string $email, array $details, array $stripeOptions): ?string
    {
        $email = strtolower(trim($email));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return null;
        }
        unset($stripeOptions['idempotency_key']);

        try {
            $existing = Customer::all(['email' => $email, 'limit' => 20], $stripeOptions);
            foreach ($existing->data ?? [] as $customer) {
                $metadata = $customer->metadata ?? null;
                if (($metadata['purpose'] ?? null) === 'guest_checkout'
                    && (string) ($metadata['store_id'] ?? '') === (string) $storeId
                    && empty($customer->deleted)) {
                    $this->updateDetails($customer->id, ['email' => null] + $details, $stripeOptions);

                    return $customer->id;
                }
            }

            // Concurrent first checkouts of one email get the same Customer
            // (Stripe keeps an idempotency key for 24 hours).
            $customer = Customer::create([
                'email' => $email,
                'metadata' => ['store_id' => (string) $storeId, 'purpose' => 'guest_checkout'],
            ], $this->withKey($stripeOptions, 'guest_customer_' . hash(
                'sha256',
                implode('|', [$storeId, self::accountKey($stripeOptions), self::livemode() ? 'live' : 'test', $email])
            )));
            $this->updateDetails($customer->id, ['email' => null] + $details, $stripeOptions);

            return $customer->id;
        } catch (\Throwable $e) {
            Log::warning('Stripe guest customer could not be resolved; the payment continues without one.', [
                'store_id' => $storeId,
                'account_key' => self::accountKey($stripeOptions),
                'exception_type' => get_class($e),
            ]);

            return null;
        }
    }

    /** Customer a PaymentMethod (or PaymentIntent) is attached to, if any. */
    public static function customerOf(object $stripeObject): ?string
    {
        $customer = $stripeObject->customer ?? null;
        if (is_string($customer)) {
            return $customer !== '' ? $customer : null;
        }

        return is_object($customer) && is_string($customer->id ?? null) ? $customer->id : null;
    }

    /**
     * Card payment methods saved on the shopper's Customer, safe to show.
     *
     * @return array<int, array<string, mixed>>
     */
    public function savedCards(string $customerId, array $stripeOptions): array
    {
        $cards = Customer::allPaymentMethods($customerId, ['type' => 'card', 'limit' => 100], $stripeOptions);

        $result = [];
        foreach ($cards->data ?? [] as $paymentMethod) {
            $card = $paymentMethod->card ?? null;
            $result[] = [
                'id' => $paymentMethod->id,
                'brand' => $card->brand ?? null,
                'last4' => $card->last4 ?? null,
                'expMonth' => isset($card->exp_month) ? (int) $card->exp_month : null,
                'expYear' => isset($card->exp_year) ? (int) $card->exp_year : null,
                'wallet' => $card->wallet->type ?? null,
            ];
        }

        return $result;
    }

    public static function savedCustomerMetadata(int $storeId, int $userId): array
    {
        return ['store_id' => (string) $storeId, 'user_id' => (string) $userId, 'purpose' => 'saved_cards'];
    }

    /**
     * Records the link and returns the Customer linked to this owner: the
     * given one, or the one another request recorded first.
     */
    private function record(int $storeId, int $userId, string $customerId, array $stripeOptions): string
    {
        try {
            StripeCustomer::create([
                'store_id' => $storeId,
                'user_id' => $userId,
                'account_key' => self::accountKey($stripeOptions),
                'livemode' => self::livemode(),
                'stripe_customer_id' => $customerId,
            ]);
        } catch (QueryException $e) {
            // Unique keys: this owner already has a Customer here (a
            // concurrent request won), or the Customer is someone else's.
            $winner = $this->savedCustomerId($storeId, $userId, $stripeOptions);
            if ($winner === null) {
                throw $e;
            }

            return $winner;
        }

        return $customerId;
    }

    /** Contact details, set separately from creation. Never fails checkout. */
    private function updateDetails(string $customerId, array $details, array $stripeOptions): void
    {
        $update = array_filter([
            'email' => $details['email'] ?? null,
            'name' => $details['name'] ?? null,
            'phone' => $details['phone'] ?? null,
        ], fn ($value) => is_string($value) && $value !== '');
        if ($update === []) {
            return;
        }

        unset($stripeOptions['idempotency_key']);
        try {
            Customer::update($customerId, $update, $stripeOptions);
        } catch (\Throwable $e) {
            Log::warning('Stripe customer details could not be updated.', [
                'account_key' => self::accountKey($stripeOptions),
                'exception_type' => get_class($e),
            ]);
        }
    }

    private function withKey(array $stripeOptions, string $idempotencyKey): array
    {
        $stripeOptions['idempotency_key'] = $idempotencyKey;

        return $stripeOptions;
    }
}
