# Stripe Connect accounts per transaction currency

## Scope

The backend stores one current Stripe Connect account and Stripe configuration for each tenant store and currency. Dashboard and storefront applications remain separate repositories. New API fields use camelCase; existing response keys and the legacy no-currency operations remain available.

## Storage

- Tenant `store_stripe_currency_connections` stores the currency, account ID, encrypted OAuth credentials, livemode, connection/configuration state, currency-specific Stripe settings, country availability, and connection timestamp. A unique `(store_id, currency)` index permits one current account per tenant currency.
- Central `stripe_currency_accounts` maps a central store registry ID and currency to each current or historical connected account. Central IDs are never copied into tenant `store_id` fields. Account IDs remain unique in the central registry and deactivated mappings remain available for old payments and webhook routing.
- `payments.stripe_account_id`, `stripe_livemode`, and `stripe_currency` snapshot the account context used to create each PaymentIntent.
- Existing `stores.stripe_account_id`, `stripe_livemode`, `stripe_connected_at`, and tenant `store_payment_methods.credentials` are retained for legacy compatibility. They are not replaced by connections for secondary currencies.

## OAuth and dashboard flow

The existing dashboard payment settings GET can take `?currency=GBP`. Its Stripe configuration, status, available countries, and connection details are resolved for GBP only. The response can include the public account ID, connection type, and livemode; encrypted OAuth credentials and tokens are never returned.

Stripe authorization initiation accepts `currency` and `environment`. The server-side one-time state stores the store hash, selected currency, and environment. The callback validates and claims that state before exchanging the code, checks the provider mode, resolves the tenant from the stored store hash, and writes credentials and settings to that currency's tenant connection. It updates the legacy central account columns only when the connected currency is the store's actual default or sole transactional currency. The callback never trusts a currency query parameter.

The currency-aware disconnect accepts `currency` and revokes only that account using the matching sandbox/live platform credentials. The legacy no-currency disconnect applies to the default currency account and clears the legacy global settings; secondary currency connections remain independent.

`PATCH /payment-settings/stripe/disable` with `currency` first disables that currency and clears its settings and country availability, so checkout fails closed. It then revokes that currency's dedicated connection through the same currency-aware disconnect, which clears the encrypted credentials, the account reference, the account status and the active central mapping. If the revoked account is also the legacy store-level account, those stored legacy credentials are cleared too. Other currencies' settings stay as they are. Shared legacy credentials are kept when the currency has no dedicated connection. If Stripe revocation fails, the request returns 422 while the currency stays disabled, and repeating the disable retries the revocation. Re-enabling requires a new OAuth connection for that currency, then configuration and enable. Historical payment snapshots are never changed.

## Storefront and transaction resolution

`StripeCurrencyConnectionResolver` is the shared account selector. Storefront discovery, Stripe settings resolution, PaymentIntent creation, capture, refund, and webhook validation use the resolved store plus transaction currency. Missing, disabled, unconfigured, disconnected, or central/tenant-mismatched currency connections fail closed; an account from another currency is not selected.

Payment creation persists the connected account, environment, and currency. Capture and refund resolve that stored snapshot instead of selecting the account currently connected to the currency. Connect webhook events are routed by the central account registry and must match the payment snapshot. Legacy payments with no snapshot can use the retained legacy account when their currency is the store default; the backfill command snapshots older payments before currency accounts are changed.

Stripe's public storefront response continues to publish only enabled payment options, not OAuth credentials or private configuration. The backend remains authoritative at checkout.

## Legacy backfill and deployment

Central and tenant databases cannot participate in one atomic migration. Apply the central migration first, then run tenant migrations using the existing `app:migrate-all-tenants` command. Review eligible legacy connections with:

```sh
php artisan stripe:backfill-currency-connections --dry-run
```

After reviewing the per-store output, run:

```sh
php artisan stripe:backfill-currency-connections
```

The command requires the tenant and central legacy account IDs and livemode to match. It associates an existing account with the store's configured default currency (or sole transactional currency), copies already-encrypted credentials without changing them, preserves that currency's saved settings, creates no secondary connections, and snapshots old Stripe payments. Stores with ambiguous currencies or inconsistent account references are skipped for manual investigation.

Do not run the backfill against production before both schema migrations are deployed. The command is repeatable; it does not replace an existing different currency account. Do not roll back the new migrations after new currency connections or payment snapshots have been created unless those records have been exported and deliberately reconciled; rollback removes those tenant and central records.

## Operational limits

- This phase supports one account per store/currency, not channel-level Stripe configurations or multiple accounts for one currency.
- Stripe's supported payment methods and wallet availability continue to follow the existing application settings and provider logic.
- The backfill skips stores with missing/ambiguous default currency and account mismatches rather than guessing. Operators must resolve those stores before enabling multi-currency Stripe checkout.
- External dashboard code is not part of this repository. It must send the selected `currency` to settings, connect, and disconnect operations to manage non-default accounts.
