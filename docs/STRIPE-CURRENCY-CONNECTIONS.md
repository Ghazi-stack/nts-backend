# Stripe Connect accounts per transaction currency

## Scope

The backend stores one current Stripe Connect account and Stripe configuration for each tenant store and currency. Dashboard and storefront applications remain separate repositories. New API fields use camelCase; existing response keys and the legacy no-currency operations remain available.

## Storage

- Tenant `store_stripe_currency_connections` stores the currency, account ID, encrypted OAuth credentials, livemode, connection/configuration state, currency-specific Stripe settings, country availability, and connection timestamp. A unique `(store_id, currency)` index permits one current account per tenant currency.
- Central `stripe_currency_accounts` maps a store ID (`legacy_store_id`) and currency to its one connected account. It holds one record per `(store_id, currency)`; migration `2026_12_02_000002` adds that unique index, after `stripe:repair-currency-connections` has resolved older duplicate rows. An account ID belongs to one store currency.
- Reconnecting a currency (another account, or the same account in the other environment) updates its existing tenant and central records; it never inserts a second one.
- Disconnecting, disabling or Stripe revoking access deletes the currency's tenant connection and central record, and marks that currency's Stripe settings disabled and unconfigured. Reconnecting starts a new, unconfigured connection. Payments keep their own account snapshot, so capture and refund of older payments resolve from it (unless the account now belongs to another store). Orders, refunds and webhook event records are not touched.
- `payments.stripe_account_id`, `stripe_livemode`, and `stripe_currency` snapshot the account context used to create each PaymentIntent.
- Existing `stores.stripe_account_id`, `stripe_livemode`, `stripe_connected_at`, and tenant `store_payment_methods.credentials` are retained for legacy compatibility. They are not replaced by connections for secondary currencies.

## Store identifiers

- A store is identified by its `store_hash` (the `X-Store-Hash` header). Its **store ID** is `stores.legacy_store_id`, resolved by `App\Services\StoreIdentity`.
- Every payment and Stripe record uses the store ID as `store_id`. In the tenant database that covers `store_payment_methods`, `store_payment_method_providers`, `store_stripe_currency_connections`, `store_stripe_webhook_endpoints`, `stripe_webhook_events`, `currencies`, `orders` and `payments` (via `orders`). In the central database it is `stripe_currency_accounts`, whose foreign key references `stores.legacy_store_id`.
- Central `stores.id` is an internal primary key. It is never used as a store ID and there is no fallback to it: a store without a `legacy_store_id` has no payment identity, so Stripe and payment-settings requests for it fail closed (400, or no Stripe). Provisioning refuses such a store before creating its database.
- A store ID resolves to its store by `legacy_store_id` (unique) only. When a tenant database is connected, the store must own it, so overlapping primary keys and store IDs can never select another store.
- Payment and Stripe controllers, services, webhooks and commands take the store ID from `StoreIdentity`, not from `current_store_id()` (which other modules still use and which accepts a `storeId` header as a last resort).
- Commands select a store with `--store-hash`. `stripe:refresh-account-status --store=<stores.id>` was replaced by `--store-hash`.
- Migration `2026_12_02_000001` re-keys existing `stripe_currency_accounts` rows from `stores.id` to `legacy_store_id`. It keeps the original keys in `stripe_currency_accounts_store_key_backup`, is safe to repeat, and refuses if any row belongs to a store without a `legacy_store_id`. `down()` restores `stores.id` keys and the original foreign key.
- `php artisan stripe:repair-store-ids [--store-hash=HASH] [--apply]` reports tenant payment and Stripe rows whose `store_id` is not the store ID. It is a dry run unless `--apply` is given. It re-keys only rows saved with the store's `stores.id` (the known wrong value), and only when no row with the same unique key exists under the store ID. Everything else is reported for manual review; nothing is deleted.
- Order on a server: `php artisan app:migrate-central` runs `2026_12_02_000001` (re-key) and then `2026_12_02_000002` (unique store currency). `000002` stops, with a list, while duplicates remain; then run `stripe:repair-store-ids` and `stripe:repair-currency-connections` (dry run, review, `--apply`) and run `app:migrate-central` again.
## OAuth and dashboard flow

The existing dashboard payment settings GET can take `?currency=GBP`. Its Stripe configuration, status, available countries, and connection details are resolved for GBP only. The response can include the public account ID, connection type, and livemode; encrypted OAuth credentials and tokens are never returned.

Stripe authorization initiation accepts `currency` and `environment`. The server-side one-time state stores the store hash, selected currency, and environment. The callback validates and claims that state before exchanging the code, checks the provider mode, resolves the tenant from the stored store hash, and writes credentials and settings to that currency's tenant connection. It updates the legacy central account columns only when the connected currency is the store's actual default or sole transactional currency. The callback never trusts a currency query parameter.

The currency-aware disconnect accepts `currency` and revokes only that account using the matching sandbox/live platform credentials. The legacy no-currency disconnect applies to the default currency account and clears the legacy global settings; secondary currency connections remain independent.

`PATCH /payment-settings/stripe/disable` with `currency` first disables that currency and clears its settings and country availability, so checkout fails closed. It then revokes that currency's dedicated connection through the same currency-aware disconnect. That deletes the currency's tenant connection row (encrypted credentials, account reference, settings and status) and its central `stripe_currency_accounts` record. If the revoked account is also the legacy store-level account, those stored legacy credentials are cleared too. Other currencies' settings stay as they are. Shared legacy credentials are kept when the currency has no dedicated connection. If Stripe revocation fails, the request returns 422 while the currency stays disabled, and repeating the disable retries the revocation. Re-enabling requires a new OAuth connection for that currency, then configuration and enable. Historical payment snapshots are never changed.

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
