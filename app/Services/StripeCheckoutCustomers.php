<?php

namespace App\Services;

use App\Models\StripeCustomer;
use Illuminate\Database\QueryException;
use Stripe\Customer;
use Stripe\PaymentMethod;

/**
 * Stripe Customers used by checkout, always in the same account context as
 * the payment (the request options of StripeConnectAccountResolver):
 *
 * - "Create Stripe customer on every payment attempt": a new Customer for
 *   each new PaymentIntent (retries of the same attempt reuse it through the
 *   idempotency key).
 * - Saved cards: one persistent Customer per shopper, account and mode
 *   (stripe_customers). A saved card is usable only by the shopper whose
 *   Customer it is attached to.
 */
class StripeCheckoutCustomers
{
    /** Account context of the request options: acct_... or "platform". */
    public static function accountKey(array $stripeOptions): string
    {
        $account = $stripeOptions['stripe_account'] ?? null;

        return is_string($account) && $account !== '' ? $account : 'platform';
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
     * The shopper's saved-cards Customer on this account, created once.
     * Concurrent first requests share one Customer: the Stripe call uses a
     * key stable for the owner, and the unique index keeps one mapping row.
     *
     * @param array{email?: ?string, name?: ?string} $details
     */
    public function ensureSavedCustomer(int $storeId, int $userId, array $details, array $stripeOptions): string
    {
        $existing = $this->savedCustomerId($storeId, $userId, $stripeOptions);
        if ($existing !== null) {
            return $existing;
        }

        $accountKey = self::accountKey($stripeOptions);
        $livemode = self::livemode();
        $customer = Customer::create(array_filter([
            'email' => $details['email'] ?? null,
            'name' => $details['name'] ?? null,
            'metadata' => ['store_id' => (string) $storeId, 'user_id' => (string) $userId, 'purpose' => 'saved_cards'],
        ], fn ($value) => $value !== null && $value !== ''), $this->withKey($stripeOptions, 'saved_customer_' . hash(
            'sha256',
            implode('|', [$storeId, $userId, $accountKey, $livemode ? 'live' : 'test'])
        )));

        try {
            StripeCustomer::create([
                'store_id' => $storeId,
                'user_id' => $userId,
                'account_key' => $accountKey,
                'livemode' => $livemode,
                'stripe_customer_id' => $customer->id,
            ]);
        } catch (QueryException $e) {
            // Another request recorded it first: use that one.
            $winner = $this->savedCustomerId($storeId, $userId, $stripeOptions);
            if ($winner === null) {
                throw $e;
            }

            return $winner;
        }

        return $customer->id;
    }

    /**
     * A new Customer for one payment attempt.
     *
     * @param array{email?: ?string, name?: ?string, storeId: int} $details
     */
    public function createAttemptCustomer(array $details, array $stripeOptions, string $idempotencyKey): string
    {
        $customer = Customer::create(array_filter([
            'email' => $details['email'] ?? null,
            'name' => $details['name'] ?? null,
            'metadata' => ['store_id' => (string) $details['storeId'], 'purpose' => 'payment_attempt'],
        ], fn ($value) => $value !== null && $value !== ''), $this->withKey($stripeOptions, $idempotencyKey));

        return $customer->id;
    }

    /** Customer a PaymentMethod is attached to, if any. */
    public static function customerOf(PaymentMethod $paymentMethod): ?string
    {
        $customer = $paymentMethod->customer ?? null;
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

    private function withKey(array $stripeOptions, string $idempotencyKey): array
    {
        $stripeOptions['idempotency_key'] = $idempotencyKey;

        return $stripeOptions;
    }
}
