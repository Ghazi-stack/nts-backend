<?php

namespace App\Jobs;

use App\Services\StripeWalletEligibilityRefresher;
use Illuminate\Bus\Queueable;
use Illuminate\Foundation\Bus\Dispatchable;

/**
 * Re-checks Apple Pay / Google Pay eligibility of one currency connection
 * (StripeWalletEligibilityRefresher::refresh). Dispatched with
 * afterResponse(): it runs in the same process once the response has been
 * sent, on the tenant connection of that request, so it needs no queue
 * worker and the shopper never waits for Stripe.
 */
class RefreshStripeWalletEligibility
{
    use Dispatchable, Queueable;

    public function __construct(
        public int $storeId,
        public string $currency,
        public string $stripeAccountId,
        public string $environment,
        public bool $onlyIfStale = true
    ) {}

    /** Set once handled: terminating callbacks of a long-lived app can run again. */
    private bool $handled = false;

    public function handle(StripeWalletEligibilityRefresher $refresher): void
    {
        if ($this->handled) {
            return;
        }
        $this->handled = true;

        // Never throws: the refresher logs and keeps the last snapshot.
        $refresher->refresh($this->storeId, $this->currency, $this->stripeAccountId, $this->environment, $this->onlyIfStale);
    }
}
