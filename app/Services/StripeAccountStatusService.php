<?php

namespace App\Services;

use RuntimeException;
use Stripe\StripeClient;

/**
 * Reads a connected account's real capabilities from Stripe and decides
 * whether it can take payments in a given currency. Being connected is not
 * enough: the account must have charges enabled, card payments active and
 * its country must support the presentment currency.
 */
class StripeAccountStatusService
{
    /**
     * @param  array{storeId: int, currency: string}|null  $walletContext  when given,
     *         Apple Pay / Google Pay eligibility for the store's storefront domain is
     *         read as well (StripeWalletEligibilityService) and kept under `wallets`.
     */
    public function fetch(string $accountId, string $environment, ?array $walletContext = null): array
    {
        $secret = config("services.stripe.connect.{$environment}.secret");
        if (!is_string($secret) || $secret === '') {
            throw new RuntimeException("Stripe {$environment} API secret is not configured.");
        }

        $client = new StripeClient($secret);
        $account = $client->accounts->retrieve($accountId);

        $status = $this->fromAccountObject($account, $this->supportedCurrencies($client, $account->country ?? null));

        if ($walletContext !== null) {
            $status['wallets'] = app(StripeWalletEligibilityService::class)->fetch(
                $client,
                $accountId,
                StripeWalletEligibilityService::storefrontDomain((int) $walletContext['storeId']),
                StripeWalletEligibilityService::paymentMethodConfigurationFor((int) $walletContext['storeId'], (string) $walletContext['currency'])
            );
        }

        return $status;
    }

    /**
     * Build the status snapshot from an Account object (API response or
     * account.updated webhook payload). Supported currencies are reused when
     * the caller already knows them for the same country.
     */
    public function fromAccountObject(object $account, ?array $supportedCurrencies): array
    {
        $cardPayments = $account->capabilities->card_payments ?? null;
        $linkPayments = $account->capabilities->link_payments ?? null;
        $requirements = $account->requirements ?? null;

        return [
            'accountId' => $account->id ?? null,
            'type' => isset($account->type) ? (string) $account->type : null,
            'chargesEnabled' => (bool) ($account->charges_enabled ?? false),
            'payoutsEnabled' => (bool) ($account->payouts_enabled ?? false),
            'detailsSubmitted' => (bool) ($account->details_submitted ?? false),
            'cardPayments' => is_string($cardPayments) ? $cardPayments : null,
            // Stripe Link on this account (null when Stripe reports no
            // link_payments capability).
            'linkPayments' => is_string($linkPayments) ? $linkPayments : null,
            'country' => isset($account->country) ? strtoupper((string) $account->country) : null,
            'defaultCurrency' => isset($account->default_currency) ? strtoupper((string) $account->default_currency) : null,
            'supportedCurrencies' => $supportedCurrencies,
            // Why Stripe has charges disabled: requirement field names only.
            'requirements' => [
                'disabledReason' => isset($requirements->disabled_reason) ? (string) $requirements->disabled_reason : null,
                'currentlyDue' => $this->fieldList($requirements->currently_due ?? null),
                'pastDue' => $this->fieldList($requirements->past_due ?? null),
                'pendingVerification' => $this->fieldList($requirements->pending_verification ?? null),
                'eventuallyDue' => $this->fieldList($requirements->eventually_due ?? null),
            ],
            'verifiedAt' => now()->toIso8601String(),
        ];
    }

    private function fieldList(mixed $fields): array
    {
        if (is_object($fields) && method_exists($fields, 'toArray')) {
            $fields = $fields->toArray();
        }

        return is_array($fields) ? array_values(array_map('strval', $fields)) : [];
    }

    public function supportedCurrencies(StripeClient $client, ?string $country): ?array
    {
        if (!$country) {
            return null;
        }

        $spec = $client->countrySpecs->retrieve(strtoupper($country));
        $currencies = $spec->supported_payment_currencies ?? null;

        return is_array($currencies)
            ? array_values(array_map(fn ($code) => strtoupper((string) $code), $currencies))
            : null;
    }

    /**
     * @return array{available: bool, reason: ?string, verified: bool}
     */
    public function evaluate(?array $status, string $currency): array
    {
        // No capability record (connected before tracking, or Stripe could not
        // be read at connect time): never assume the account can charge.
        // Run stripe:refresh-account-status or POST refresh-status.
        if (!$status) {
            return ['available' => false, 'reason' => 'account_unverified', 'verified' => false];
        }

        if (empty($status['chargesEnabled'])) {
            return ['available' => false, 'reason' => 'charges_disabled', 'verified' => true];
        }

        if (($status['cardPayments'] ?? null) !== null && $status['cardPayments'] !== 'active') {
            return ['available' => false, 'reason' => 'card_payments_inactive', 'verified' => true];
        }

        $supported = $status['supportedCurrencies'] ?? null;
        if (is_array($supported) && !in_array(strtoupper($currency), $supported, true)) {
            return ['available' => false, 'reason' => 'currency_not_supported', 'verified' => true];
        }

        return ['available' => true, 'reason' => null, 'verified' => true];
    }

    public static function reasonMessage(?string $reason, string $currency): string
    {
        return match ($reason) {
            'charges_disabled' => "The Stripe account connected for {$currency} cannot accept charges yet. Complete the account setup in Stripe.",
            'card_payments_inactive' => "Card payments are not active on the Stripe account connected for {$currency}.",
            'currency_not_supported' => "The Stripe account connected for {$currency} does not support charging in {$currency}.",
            'account_unverified' => "The Stripe account connected for {$currency} has not been verified yet. Refresh its status in payment settings.",
            default => "Stripe is not available for {$currency}.",
        };
    }
}
