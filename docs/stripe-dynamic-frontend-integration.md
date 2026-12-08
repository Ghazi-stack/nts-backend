# Stripe (legacy and dynamic per-currency) — frontend integration guide

Audience: developers of the **dashboard** and **storefront** frontends. Everything here describes behaviour implemented in this backend repository (`nts-backend`) as of 2026-12-01. Where something is *not* implemented, it says so.

Conventions used below:

- `{API}` = the backend base URL, e.g. `https://api.example.com`. All paths start with `/api`.
- `{STORE_HASH}` = the store's hash, format `store-` + 12 lowercase letters/digits.
- JSON keys are shown exactly as the backend returns them. Some older endpoints use `snake_case`; newer ones use `camelCase`. Do not rename them on the client side without checking this guide.
- "Connect mode" = dynamic mode (`STRIPE_CONNECT_ENABLED=true`). "Platform mode" = legacy mode (`STRIPE_CONNECT_ENABLED=false`).

---

## A. Architecture overview

### A.1 Two modes

| | Platform (legacy) mode | Connect (dynamic) mode |
|---|---|---|
| Flags | `STRIPE_CONNECT_ENABLED=false`, `STRIPE_DYNAMIC_SETTINGS_ENABLED=false` | both `true` |
| Which Stripe account is charged | The single platform account (`STRIPE_SECRET`) for every store and currency | The account the store connected **for the order's currency** |
| Stripe.js | `loadStripe(platformPublishableKey)` — **no** `stripeAccount` | `loadStripe(publishableKey, { stripeAccount: stripeAccountId })` for the selected currency |
| Settings (capture mode, enabled methods) | Not dynamic: card only, **authorize only** (manual capture) | Per store + currency, set in the dashboard |
| `Stripe-Account` header on backend calls | Never sent | Always the currency's connected account |

Mixed flag combinations (one `true`, one `false`) are **not supported**. Turn both on or both off.

Connection management (connecting/disconnecting accounts in the dashboard) works in both modes, so merchants can connect accounts **before** dynamic mode is switched on. Payments only use those accounts once Connect mode is on.

### A.2 Currency-specific accounts

- Each store can connect a separate Stripe account per **transactional** currency, e.g. USD → `acct_A`, GBP → `acct_B`, EUR → `acct_C`.
- A Stripe account can currently be connected for **one currency only** (the central registry enforces a unique account ID). Using one account for several currencies is not supported in this phase.
- Display-only currencies (`is_transactional = false`) cannot have a Stripe connection. Checkout in a display-only currency is charged in the store **default** currency (on the default currency's connection). See `docs/currency-module-frontend-integration.md`.
- Being connected is not enough. A currency's account is **available** only when the backend has a verified capability record showing:
  - `charges_enabled = true`,
  - the `card_payments` capability is `active`,
  - the account's country supports charging in that currency (from Stripe's country specs).
- If any of these is false or unknown, Stripe is hidden on the storefront for that currency and payments are refused.

### A.3 Test and live

- Each connection is made in an environment: `sandbox` (Stripe test mode) or `live`. The environment chosen at OAuth time must match the account's `livemode`, otherwise the connection is rejected.
- Sandbox connections use the sandbox platform credentials (`STRIPE_SANDBOX_*`, falling back to `STRIPE_*`). Live connections use `STRIPE_LIVE_*`.
- The publishable key returned to the frontend always matches the connection's environment.

### A.4 Where data lives

| Data | Database |
|---|---|
| Store registry, `stripe_currency_accounts` (account ⇄ store/currency, current and historical) | Central (`platform_central`) |
| `store_stripe_currency_connections` (per-currency connection, encrypted OAuth tokens, settings, `account_status` capabilities) | Tenant |
| `payments` with the account snapshot (`stripe_account_id`, `stripe_livemode`, `stripe_currency`) | Tenant |
| `stripe_webhook_events` (processed-event ledger) | Tenant |

Secrets (secret keys, OAuth access tokens, webhook secrets) never leave the backend. The frontend only ever receives publishable keys and connected account IDs.

### A.5 Payment account context and history

- Every new Stripe payment saves the account it was made on:
  - Connect mode: `stripe_account_id = acct_…`.
  - Platform mode: `stripe_account_id = null`, meaning the platform account.
- Capture, refund and webhook handling always use that saved account, **not** the store's current settings. Reconnecting GBP to a new account does not move old GBP payments.
- Historical payments made before account snapshots existed have no saved account:
  - In platform mode they are captured and refunded on the platform account.
  - In Connect mode, the backend can only associate them with the store's legacy default-currency account if one is recorded, and only when that record is consistent. Otherwise it fails rather than guessing:
    - refund: `422 "Original Stripe account could not be resolved."`;
    - capture: `"Payment capture failed. Please check the payment status before retrying."`.

    Such payments must be handled in the Stripe dashboard. Running `stripe:backfill-currency-connections` before enabling Connect mode snapshots eligible old payments.

### A.6 Sequence diagrams

**Dashboard connects a Stripe account for a currency**

```mermaid
sequenceDiagram
    participant D as Dashboard
    participant B as Backend
    participant S as Stripe
    D->>B: GET /api/dashboard/stripe/connect/currencies
    B-->>D: currencies[] with stripe status per currency
    D->>B: POST /api/dashboard/stripe/connect {environment, currency}
    B-->>D: authorization_url (single-use state, 10 min)
    D->>S: browser redirect to authorization_url
    S->>B: GET /api/web/stripe/connect/callback?code&state
    B->>S: exchange code for account (oauth/token)
    B->>S: read account + country spec (capabilities)
    alt account cannot charge in currency
        B-->>D: 422 JSON in the browser tab (grant released)
    else ok
        B->>B: save connection + account_status
        B-->>D: 302 to {DASHBOARD_URL}/manage/settings/payment/stripeocs?currency=GBP
        D->>B: GET /api/dashboard/stripe/connect/currencies (refresh)
    end
```

**Storefront loads payment methods**

```mermaid
sequenceDiagram
    participant F as Storefront
    participant B as Backend
    F->>B: GET /api/web/payment-methods?currency=GBP&country=GB (X-Store-Hash)
    B->>B: filter enabled methods by currency, country,<br/>connection, capabilities
    B-->>F: paymentMethods[] (Stripe entry has publishableKey,<br/>stripeAccountId, stripeAccountMode, stripeEnvironment, stripeCurrency)
    F->>F: loadStripe(publishableKey, stripeAccountId ? {stripeAccount} : undefined)
```

**Storefront payment with 3D Secure**

```mermaid
sequenceDiagram
    participant F as Storefront
    participant B as Backend
    participant S as Stripe
    F->>S: stripe.createPaymentMethod (same Stripe.js context)
    F->>B: POST /api/web/orders/place-order {paymentMethodId,...} + Idempotency-Key
    B->>S: verify PaymentMethod, create + confirm PaymentIntent (same account)
    alt requires_action
        B-->>F: {status:"requires_action", payment_intent_client_secret, payment_intent_id}
        Note over B: nothing saved (no order, stock, coupon use)
        F->>S: stripe.handleCardAction(client_secret)
        F->>B: POST place-order again, same body + paymentIntentId, same Idempotency-Key
        B->>S: retrieve intent (same account), check amount/currency/PM/store, confirm
    end
    B->>B: save orders, payment, numbers (one transaction)
    B-->>F: {status:true, order_number, data:[orders]}
```

**Dashboard manual order with 3D Secure**

```mermaid
sequenceDiagram
    participant D as Dashboard
    participant B as Backend
    participant S as Stripe
    D->>B: GET /api/dashboard/stripe/connect/currencies (publishable key/account for currency)
    D->>S: stripe.createPaymentMethod (same context)
    D->>B: POST /api/dashboard/orders/existing-customer {paymentMethod.paymentMethodId,...}
    B->>S: verify PM, create + confirm PaymentIntent (manual capture)
    alt requires_action
        B-->>D: {status:"requires_action", payment_intent_client_secret, payment_intent_id, payment_method_id}
        D->>S: stripe.handleCardAction(client_secret)
        D->>B: same request + paymentIntentId
        B->>S: retrieve + confirm on same account
    end
    B-->>D: {status:true, message:"Order placed successfully.", data:{order}}
    Note over D,B: Later: POST /api/dashboard/stripe/capture to capture funds
```

---

## B. Environment configuration (backend `.env`)

Never put real values in frontend code or in this document. Variable names only:

| Variable | Used for |
|---|---|
| `STRIPE_CONNECT_ENABLED` | `true` = Connect mode (per-currency accounts). Default `false`. |
| `STRIPE_DYNAMIC_SETTINGS_ENABLED` | `true` = per-store/currency Stripe settings (capture mode, enabled methods). Default `false`. Turn on together with Connect. |
| `STRIPE_SECRET`, `STRIPE_KEY` | Platform account secret/publishable key used in **platform mode**. In Connect mode they are only the fallback for an unset `STRIPE_SANDBOX_SECRET`/`STRIPE_SANDBOX_KEY`; a key pair of the wrong mode is refused. |
| `STRIPE_WEBHOOK_SECRET` | Fallback signing secret for per-store platform webhooks (sandbox). |
| `STRIPE_SANDBOX_SECRET`, `STRIPE_SANDBOX_KEY` | Optional. Test-mode platform keys for **sandbox Connect connections**. Set these when `STRIPE_SECRET`/`STRIPE_KEY` hold live keys for platform mode. |
| `STRIPE_CONNECT_CLIENT_ID`, `STRIPE_CONNECT_REDIRECT_URI` (or `STRIPE_SANDBOX_CONNECT_CLIENT_ID`, `STRIPE_SANDBOX_CONNECT_REDIRECT_URI`) | Sandbox OAuth client ID and redirect URI. |
| `STRIPE_LIVE_SECRET`, `STRIPE_LIVE_KEY` | Live platform keys for **live Connect connections**. |
| `STRIPE_LIVE_CONNECT_CLIENT_ID`, `STRIPE_LIVE_CONNECT_REDIRECT_URI` | Live OAuth client ID and redirect URI. |
| `STRIPE_LIVE_WEBHOOK_SECRET`, `STRIPE_SANDBOX_WEBHOOK_SECRET` | Per-store platform webhook signing secret fallbacks per environment. |
| `STRIPE_CONNECT_WEBHOOK_SECRET`, `STRIPE_LIVE_CONNECT_WEBHOOK_SECRET` | Signing secrets of the platform's **Connect** webhook endpoints: `STRIPE_CONNECT_WEBHOOK_SECRET` = the test-mode (sandbox) endpoint, `STRIPE_LIVE_CONNECT_WEBHOOK_SECRET` = the live endpoint. When both are set, a live event signed with the test-mode secret is refused (400). |
| `DASHBOARD_URL` | Where the OAuth callback redirects after a successful connection. |
| `MAIL_FROM_SB_ADMIN` | Staff copy of order notification emails. If unset, no staff copy is sent. |
| `APP_DEBUG` | Must be `false` in production. When `true`, order-creation errors include exception message, file and line. |

Redirect URI to register in the Stripe Connect settings (both environments): `{API}/api/web/stripe/connect/callback`.

After changing any of these on a server: `php artisan config:clear && php artisan config:cache`.

### Supported combinations

| `STRIPE_CONNECT_ENABLED` | `STRIPE_DYNAMIC_SETTINGS_ENABLED` | Status |
|---|---|---|
| false | false | **Supported** — legacy platform mode (current production). |
| true | true | **Supported** — dynamic mode. |
| true | false | Not supported (connected accounts but no per-currency settings: card only, manual capture). |
| false | true | Not supported (storefront hides Stripe unless a connection exists). |

### Activating dynamic mode (backend team)

1. Deploy, run central then tenant migrations (`app:migrate-central`, `app:migrate-all-tenants`).
2. `php artisan stripe:backfill-currency-connections --dry-run`, review, then run without `--dry-run`. This moves legacy single-account connections into per-currency connections.
3. `php artisan stripe:refresh-account-status` (dry run), review, then `php artisan stripe:refresh-account-status --apply`. Until this has run, connections report `account_unverified` and are **not** used for payments.
4. Configure webhooks (section G).
5. Set both flags to `true`, then `config:cache`.

---

## C. Dashboard API reference

All dashboard endpoints require:

```
Authorization: Bearer {sanctum token of a staff user}
X-Store-Hash: {STORE_HASH}
Accept: application/json
Content-Type: application/json
```

Customer accounts (`userRole` 2) get `403 {"success":false,"message":"Unauthorized dashboard access."}`. Missing token: `401`. Missing/invalid store hash: `400 {"success":false,"message":"A valid X-Store-Hash header is required."}`.

### C.1 Currency overview — `GET /api/dashboard/stripe/connect/currencies`

Lists every **enabled** store currency and the Stripe account (if any) for it. Makes no Stripe API calls.

Response `200`:

```json
{
  "status": true,
  "data": {
    "paymentAccountMode": "connect",
    "platformPublishableKey": null,
    "connectEnabled": true,
    "dynamicSettingsEnabled": true,
    "currencies": [
      {
        "currency": "USD",
        "name": "US Dollar",
        "isDefault": true,
        "isTransactional": true,
        "stripe": {
          "connected": false,
          "accountId": null,
          "environment": null,
          "livemode": null,
          "connectionType": null,
          "publishableKey": null,
          "isEnabled": false,
          "isConfigured": false,
          "isLegacyConnection": false,
          "canConnect": true,
          "available": false,
          "unavailableReason": "not_connected",
          "accountStatus": {
            "verified": false, "chargesEnabled": null, "cardPayments": null,
            "country": null, "defaultCurrency": null, "currencySupported": null, "verifiedAt": null
          }
        }
      },
      {
        "currency": "GBP",
        "name": "British Pound",
        "isDefault": false,
        "isTransactional": true,
        "stripe": {
          "connected": true,
          "accountId": "acct_1Example",
          "environment": "sandbox",
          "livemode": false,
          "connectionType": "standard",
          "publishableKey": "pk_test_…",
          "isEnabled": true,
          "isConfigured": true,
          "isLegacyConnection": false,
          "canConnect": true,
          "available": true,
          "unavailableReason": null,
          "accountStatus": {
            "verified": true, "chargesEnabled": true, "cardPayments": "active",
            "country": "GB", "defaultCurrency": "GBP", "currencySupported": true,
            "verifiedAt": "2026-12-01T10:00:00+00:00"
          }
        }
      }
    ]
  }
}
```

- In platform mode `paymentAccountMode` is `"platform"` and `platformPublishableKey` is the platform publishable key. Use that key, with no account, for every currency.
- `unavailableReason` values:
  - `not_connected`
  - `disabled`: connected, but Stripe is switched off for that currency in settings
  - `account_unverified`: no capability record yet; call refresh-status
  - `charges_disabled`: Stripe onboarding is incomplete
  - `card_payments_inactive`
  - `currency_not_supported`
  - `connection_inconsistent`: central and tenant records disagree; needs support
- `canConnect` is `false` for display-only currencies.

Errors: `400 Store not selected.`, `404 Store not found.`, `500 Unable to retrieve Stripe currency connections.`

Frontend: render one row per currency showing environment, account ID, availability and reason. Offer **Connect** when `canConnect && !connected`, **Reconnect / Disconnect** when connected, and **Refresh status** when `unavailableReason` is `account_unverified` or `charges_disabled`.

### C.2 Start OAuth — `POST /api/dashboard/stripe/connect`

Request:

```json
{ "environment": "sandbox", "currency": "GBP" }
```

`environment`: `sandbox` or `live` (required). `currency`: 3 letters. Optional; it defaults to the store's default currency.

Response `200`:

```json
{
  "status": true,
  "environment": "sandbox",
  "currency": "GBP",
  "authorization_url": "https://connect.stripe.com/oauth/authorize?client_id=…&response_type=code&scope=read_write&redirect_uri=…&state=…"
}
```

Errors:
- `422 {"status":false,"message":"Invalid Stripe environment.","errors":{…}}`
- `422 A valid store currency is required.`
- `422 The selected currency is not enabled for transactions in this store.`
- `404 Active store not found.`
- `500 Stripe {environment} Connect is not configured.`

Frontend: redirect the browser (same tab) to `authorization_url`. The state is single-use and expires after 10 minutes.

Reconnect = call this again for the same currency. The new account replaces the current one for **new** payments; existing payments keep their account.

### C.3 OAuth callback — `GET /api/web/stripe/connect/callback`

Called by Stripe in the merchant's browser, not by your code. **Every outcome is a `302` redirect** to the dashboard Stripe page:

`{DASHBOARD_URL}{STRIPE_CONNECT_DASHBOARD_PATH}?stripe_status=<status>&currency=<CODE>`

In production: `https://dashboard.advertsedge.com/manage/settings/payment/stripeocs?stripe_status=success&currency=USD`. `DASHBOARD_URL` is the existing backend setting (`app.dashboard_url`); `STRIPE_CONNECT_DASHBOARD_PATH` defaults to `/manage/settings/payment/stripeocs`. The target never comes from the request, so it cannot be used as an open redirect. The query carries only these two values: never the authorization code, state, a token or a Stripe error.

| `stripe_status` | When | `currency` |
|---|---|---|
| `success` | Account connected and saved for the currency; its Stripe settings are activated when Stripe confirms it can charge | yes |
| `cancelled` | The merchant cancelled or denied in Stripe (`access_denied`). Nothing changed; an existing connection is kept | yes |
| `expired` | Missing, expired (>10 min), unknown, malformed or already-used state. Nothing changed | no |
| `reconnect_required` | Stripe rejected the authorization code (`invalid_grant`: expired, used or revoked), or the platform cannot access the account it was given | yes |
| `error` | Anything else: other Stripe errors, environment mismatch, an account that cannot charge in the currency, missing platform configuration, unexpected failure | yes |

`currency` comes from the validated OAuth state, so it is absent when the state could not be validated. Technical details are logged on the backend only. If `DASHBOARD_URL` is not configured (API clients, local development), the callback keeps returning its previous JSON, now with `stripeStatus` and `currency`.

**Dashboard handling on the `stripeocs` page:**

1. On load, read `stripe_status` and `currency` from the query string; ignore any other value.
2. Show one toast:
   - `success`: "Stripe connected successfully for USD." Then refresh `GET /api/dashboard/stripe/connect/currencies` and `GET /api/dashboard/payment-settings/stripe/configuration?currency=USD`.
   - `cancelled`: "Stripe connection was cancelled."
   - `expired`: "Your Stripe connection session expired. Please try again."
   - `error`: "Unable to connect Stripe. Please try again."
   - `reconnect_required`: "Your Stripe connection requires authorization again."
3. Remove both parameters with a router *replace* (not push), e.g. `router.replace(...)` or `history.replaceState`, so a refresh shows no second toast.
4. Never display raw backend errors.

```ts
const MESSAGES: Record<string, (currency?: string) => string> = {
  success: (c) => `Stripe connected successfully${c ? ` for ${c}` : ''}.`,
  cancelled: () => 'Stripe connection was cancelled.',
  expired: () => 'Your Stripe connection session expired. Please try again.',
  error: () => 'Unable to connect Stripe. Please try again.',
  reconnect_required: () => 'Your Stripe connection requires authorization again.',
};

/** Returns the connected currency on success so the page can refresh it. */
export function consumeStripeCallback(
  url: URL,
  notify: (kind: 'success' | 'info' | 'error', text: string) => void,
): string | null {
  const status = url.searchParams.get('stripe_status');
  if (!status || !(status in MESSAGES)) return null;
  const raw = url.searchParams.get('currency');
  const currency = raw && /^[A-Z]{3}$/.test(raw) ? raw : undefined;
  notify(status === 'success' ? 'success' : status === 'cancelled' ? 'info' : 'error', MESSAGES[status](currency));
  url.searchParams.delete('stripe_status');
  url.searchParams.delete('currency');
  window.history.replaceState(null, '', url.toString()); // no duplicate toast on refresh
  return status === 'success' ? currency ?? null : null;
}
```

### C.4 Connection status (single currency) — `GET /api/dashboard/stripe/connect/status?currency=GBP`

Existing endpoint (snake_case keys):

```json
{ "status": true, "data": { "connected": true, "account_id": "acct_…", "livemode": false,
  "is_enabled": true, "is_configured": true, "currency": "GBP", "connection_type": "standard" } }
```

Without `currency`, it returns the legacy default-currency connection plus `environment`. Prefer C.1 for new UI.

### C.5 Disconnect — `POST /api/dashboard/stripe/connect/disconnect`

Request: `{ "currency": "GBP" }` revokes only that currency's account at Stripe and closes its connection.

- Response `200 {"status":true,"message":"Stripe disconnected for this currency."}`.
- Without `currency` it performs the **legacy** store-wide disconnect of the default-currency account (`"Stripe disconnected successfully."`).
- Errors: `422 A valid currency is required.`, `422 {message}` when Stripe refuses the revocation or the connection cannot be resolved, `500 Unable to disconnect Stripe.`

Existing payments keep their saved account, so they can still be refunded on that account as long as it exists in Stripe.

### C.6 Refresh account capabilities — `POST /api/dashboard/stripe/connect/refresh-status`

Request: `{ "currency": "GBP" }`. Reads the account and its country spec from Stripe and saves them.

Response `200`:

```json
{ "status": true, "data": { "currency": "GBP", "available": true, "unavailableReason": null,
  "chargesEnabled": true, "cardPayments": "active", "country": "GB", "currencySupported": true,
  "verifiedAt": "2026-12-01T10:00:00+00:00" } }
```

Errors:
- `422 A valid currency is required.`
- `422 No currency-specific Stripe connection exists for this currency.`
- `422 This currency still uses the legacy store-wide Stripe connection. Run stripe:backfill-currency-connections first.`
- `502 Unable to refresh the Stripe account status.` when Stripe cannot be reached

The response also has `walletEligibility`: the Apple Pay / Google Pay check of this account for the storefront domain (`stores.base_url`), read-only:

```json
"walletEligibility": {
  "domain": "shop.example.com", "domainRegistered": true, "domainEnabled": true,
  "verifiedAt": "2026-12-05T10:00:00+00:00",
  "applePay":  { "eligible": false, "unavailableReason": "payment_method_domain_inactive", "domainStatus": "inactive", "stripeMessage": "…" },
  "googlePay": { "eligible": true,  "unavailableReason": null, "domainStatus": "active", "stripeMessage": null }
}
```

`eligible` is about the account only (whatever the wallet switch says). `stripeMessage` is Stripe's own explanation when a wallet is inactive on the domain.

### C.6a Register the storefront domain for wallets — `POST /api/dashboard/stripe/connect/wallet-domain`

Request: `{ "currency": "USD" }`. Registers the store's storefront domain (host of `stores.base_url`) as a Payment Method Domain **on the Stripe account connected for that currency** (direct charges need the domain on the connected account), or re-validates the existing registration. This is the only call that writes to the Stripe account; it runs only when the merchant presses the button. The result is saved and returned as `data.walletEligibility` (same shape as C.6).

Errors:
- `422 Set the storefront URL for this store before registering it for Apple Pay and Google Pay.` (`unavailableReason: storefront_domain_missing`)
- `422 No currency-specific Stripe connection exists for this currency.`
- `422 Stripe could not register the storefront domain: …` (Stripe's message)
- `502 Unable to register the storefront domain with Stripe.`

Apple Pay additionally needs the domain to serve Apple's verification file; Stripe reports the result as `applePay.domainStatus`. Refresh status (C.6) to pick up a later change.

### C.7 Existing payment settings APIs

All under `/api/dashboard/payment-settings`. Pass `?currency=XXX` (GET) or `"currency"` (body) to work on one currency:

| Method & path | Purpose |
|---|---|
| `GET /payment-settings?currency=GBP` | All methods grouped by category for that currency |
| `GET /payment-settings/catalog` | Static method catalog |
| `GET /payment-settings/{methodCode}?currency=GBP` | One method |
| `POST /payment-settings/{methodCode}` | Save method configuration |
| `PATCH /payment-settings/{methodCode}/enable` / `/disable` (body `{"currency":"GBP"}`) | Enable/disable for a currency. For `apple_pay` / `google_pay` this saves that currency's Stripe setting `currencySettings.{CUR}.payment_methods.apple_pay` / `google_pay` (the same one as `PUT stripe/configuration` and the provider endpoints; default: the store's default currency). Enabling needs a connected, eligible Stripe account (422 otherwise); disabling never disconnects Stripe. `data` is the wallet's entry of `GET /payment-settings` for that currency, after the save. Wallet fields (here, in `GET /payment-settings` and in `/providers`): `isEnabled` is the merchant's preference for the currency; `isAvailable` / `unavailableReason` are Stripe's connection and eligibility only (a disabled but eligible wallet is `isEnabled: false`, `isAvailable: true`, `unavailableReason: null`). Checkout offers the wallet only when both are true (`storefrontAvailable` in `/providers`, `paymentOptions` on the storefront). |
| `GET /payment-settings/stripe/configuration?currency=GBP` | Stripe settings for that currency (camelCase) |
| `PUT /payment-settings/stripe/configuration` | Update Stripe settings for that currency |
| `GET /payment-settings/stripe/webhook`, `PUT /payment-settings/stripe/webhook/{test\|live}` | Per-store webhook endpoint secret |
| `GET /payment-settings/{methodCode}/providers`, `PATCH …/providers/{providerCode}/enable\|disable` | Wallet providers (Apple Pay / Google Pay via Stripe) |

`PUT /payment-settings/stripe/configuration` body:

```json
{
  "currency": "GBP",
  "configuration": {
    "transactionType": "authorize_capture",
    "testMode": true,
    "statementDescriptor": "MYSTORE",
    "sendReceiptEmail": false,
    "stripeLinkEnabled": false,
    "paymentMethods": { "card": true, "applePay": false, "googlePay": false, "link": false }
  }
}
```

- `transactionType`: `authorize_capture` (charge immediately) or `authorize_only` (capture later).
- `testMode` must match the connection's environment. Otherwise you get `422 "Stripe test mode must match the connected account environment."`
- `authorize_only` requires card, Apple Pay or Google Pay to be enabled.

#### C.7.1 Stripe settings: runtime behavior and validation

Each setting below changes payment processing. Settings are per currency in Connect mode, because each currency is charged on its own connected account.

| Setting (`configuration.*`) | Validation | Effect |
|---|---|---|
| `transactionType` | `authorize_capture` \| `authorize_only` | `capture_method` `automatic` / `manual` on checkout and express-checkout PaymentIntents. **Default when never saved: `authorize_only`.** That is what checkout has always done; the dashboard used to show `authorize_capture` by mistake. |
| `testMode` | boolean | Read-only in practice: it must match the connection's environment (Connect) or the platform keys' mode (platform mode). Otherwise `422`. |
| `statementDescriptor` | ≤ 22 chars, at least one letter, none of `< > \ ' " *` | Sent as `statement_descriptor_suffix` (card payments). It is not sent when empty. |
| `createCustomerOnPaymentAttempt` | boolean | For **guests** (and for stores with saved cards off), storefront checkout creates a new Stripe Customer on the charged account for each new payment attempt and attaches it to the PaymentIntent. A retry of the same attempt reuses it. Signed-in customers of a store with saved cards on always use their own persistent Customer instead (D.7). Express checkout has no email yet, so it does not create one. |
| `sendReceiptEmail` | boolean | Stripe's own receipt (not the store's order confirmation) to the checkout email. For every flow (place-order, Checkout Session, express) it is set once the order exists, so the receipt carries the order's description: on the PaymentIntent when it is only authorized (Stripe sends the receipt at capture), or on its Charge when it is already captured (Stripe sends the receipt then). Never at creation; set once only. If that post-order update fails, it is logged and no receipt is sent. Stripe sends receipts for live-mode payments only. When off, Stripe can still email the payment's Customer if the connected account has "Successful payments" emails on in its Dashboard. |
| `sortPaymentMethodsFirst` | boolean | Stripe is listed before the store's other methods in `GET /api/web/payment-methods`. With the current catalog Stripe is already first. The flag is also returned to the storefront as `sortPaymentMethodsFirst`, to place Stripe's widget first. |
| `stripeLinkEnabled` + `paymentMethods.link` | boolean | One rule decides Link everywhere (storefront `paymentOptions.link`, place-order, express checkout, Checkout Sessions): **both** must be true, and in Connect mode the connected account must have Stripe's `link_payments` capability **active** (from its account status; refreshed by `account.updated` or `POST …/refresh-status`). Otherwise Link is off and a Link PaymentMethod is refused with `422`. The reason is in `resolvedSettings.effective.linkUnavailableReason`: `stripe_link_disabled`, `link_payment_method_disabled`, `link_capability_unverified` or `link_capability_inactive`. |
| `adaptivePricingEnabled` | boolean | Applied **only** to Stripe Checkout Sessions (D.8) and **only with `transactionType: authorize_capture`**: manual capture turns Adaptive Pricing off in Stripe, and authorize-only is never switched to automatic capture to allow it. The PaymentIntent checkout never applies it. `resolvedSettings.adaptivePricingEnabled` / `resolvedSettings.effective.adaptivePricing` are `true` only when it can apply; otherwise `unsupportedSettings.adaptivePricingEnabled` explains why (`effective.adaptivePricingUnavailableReason`: `adaptive_pricing_disabled` or `requires_authorize_capture`). It must also be turned on in the Stripe Dashboard of the charged account. |
| `savedCardsEnabled` | boolean | Lets signed-in customers save cards and pay with them (see D.7). |
| `paymentMethodConfigurationId` | `pmc_…`, **currency required in Connect mode** | Checked with Stripe on save: it must exist and be active **on that currency's charged account**. Otherwise `422`. When set, PaymentIntents use `automatic_payment_methods` + `payment_method_configuration` instead of `payment_method_types`, and the storefront receives it as `paymentMethodConfigurationId`. Send `null` to clear it. |
| `paymentMethods.googlePay` / `applePay` | boolean | Offered only when this flag is on **and** the wallet's Stripe provider is enabled, available and connected. |

`GET /payment-settings/stripe/configuration` also returns `unsupportedSettings` (an object of setting → reason).

#### C.7.2 Webhook settings

`GET /payment-settings/stripe/webhook` adds these fields for each environment:
- `notificationUrl`: the URL to register in Stripe (`POST /api/stripe/webhook/{storeHash}/{test|live}`);
- `requiredEvents`: the events this backend processes, including `charge.refunded`;
- `missingEvents`: required events the saved endpoint does not list;
- `endpointUrlMatches`.

`PUT /payment-settings/stripe/webhook/{test|live}` changes:
- `endpointUrl` is now optional and defaults to `notificationUrl`.
- `signingSecret` must start with `whsec_`.
- `charge.refunded` is accepted.
- `isVerified` becomes `true` when the first event signed with the saved secret arrives. Saving a new secret resets it to `false`.

### C.8 Capture — `POST /api/dashboard/stripe/capture`

For payments in `authorized` status (all dashboard manual orders, and storefront orders when the currency uses `authorize_only`).

Request: `{ "payment_intent_id": "pi_…" }` or `{ "payment_intent_ids": ["pi_…","pi_…"] }`, optional `"amount_to_capture"` (integer, minor units).

Single-intent response:

```json
{ "status": true, "message": "Payment captured successfully.", "amount_captured": 2500, "payment_status": "completed", "order_id": 12 }
```

Returns `400` with `status:false` on failure. The `message` is either Stripe's card error or `"Payment capture failed. Please check the payment status before retrying."`. Bulk requests return `{status, message:"N captured, M failed.", success_count, failed_count, data:[…]}`. Capture always uses the payment's saved account; the order moves to `Awaiting Fulfillment`.

### C.9 Refund — `POST /api/dashboard/orders/refund/{orderId}`

Full refund on the payment's saved account. `200 {"status":true,"message":"Order refunded successfully.","data":{order}}`; the order becomes `Refunded` and the payment `refunded`. Errors: `400 Order already refunded or cancelled.`, `422 Original Stripe account could not be resolved.` Partial refunds are not available from this endpoint; refunds made in the Stripe dashboard are picked up by webhooks (section G).

---

## D. Storefront API reference

All storefront calls send `X-Store-Hash: {STORE_HASH}`. A logged-in shopper also sends `Authorization: Bearer {token}`; guests send `X-Session-ID` when the cart uses it.

### D.1 Payment methods — `GET /api/web/payment-methods?currency=GBP&country=GB`

- `currency`: the shopper's selected currency (3 letters).
- `country`: 2-letter ISO code. Both are optional, but send them; the list changes with both.

Response `200`:

```json
{
  "status": true,
  "message": "Storefront payment methods retrieved successfully.",
  "data": {
    "storeId": 4,
    "currency": "GBP",
    "chargeCurrency": "GBP",
    "country": "GB",
    "paymentMethods": [
      {
        "methodCode": "stripe",
        "category": "online",
        "displayName": "Credit card",
        "description": "…",
        "icon": "…",
        "isEnabled": true,
        "isConfigured": true,
        "isAvailable": true,
        "availableCountries": { "allCountries": true, "countries": [] },
        "supportedCurrencies": ["*"],
        "paymentOptions": { "card": true, "applePay": false, "googlePay": false, "link": false, "adaptivePricing": false },
        "stripeAccountId": "acct_1Example",
        "publishableKey": "pk_test_…",
        "stripeAccountMode": "connect",
        "stripeEnvironment": "sandbox",
        "stripeCurrency": "GBP"
      },
      { "methodCode": "bank_deposit", "category": "offline", "displayName": "Bank deposit", "paymentInstructions": "…" }
    ]
  }
}
```

Rules:
- **Stripe is omitted** when the currency has no usable account: not connected, disabled, unverified, charges disabled, or the currency is unsupported. Do not show a card form in that case.
- In Connect mode, `stripeAccountMode: "connect"` and `stripeAccountId` is set: initialise Stripe.js with `{ stripeAccount }`.
- In platform mode (`STRIPE_CONNECT_ENABLED=false`), `stripeAccountMode: "platform"`, `stripeAccountId: null` and `publishableKey` is the platform key: initialise without `stripeAccount`. This includes full legacy mode (both flags off); Stripe is listed when it is enabled and configured for the charge currency.
- **No platform fallback.** When a connected account is configured for the currency, every Stripe call uses it (platform secret + `Stripe-Account`). If that account is missing, disconnected, unverified, cannot charge, or its environment does not match the platform keys, Stripe is **omitted** (test and live alike). The platform account is used only in platform mode (`STRIPE_CONNECT_ENABLED=false`). `sandboxPlatformFallback` is still returned for compatibility and is always `false`. Payments the former sandbox fallback already created on the platform test account are still captured and refunded there.
- **Activation after connecting** (OAuth, status refresh, settings save): `isEnabled`/`isConfigured` become `true` when the account can charge in the currency, and also for a **test** account Stripe has verified but not yet enabled for charges (new test account). In that case `storefrontAvailability.isAvailable` stays `false` with `unavailableReason: charges_disabled` (or `card_payments_inactive`) until Stripe enables the account; checkout is never sent to the platform account. A live account that cannot charge, an unverified account (`account_unverified`) or an unsupported currency is not activated. A connection saved while Stripe could not be read is re-checked automatically (at most every 5 minutes) on the next payment-settings or storefront request and activates once Stripe confirms the account.
- `storeId` is the tenant store ID (`stores.legacy_store_id`, or `stores.id` for a store without one), not the central registry ID. Do not send it back; the store is always identified by `X-Store-Hash`.
- `chargeCurrency` is the currency the order will be charged in, and the list is the methods for that currency:
  - Default currency: its eligible methods.
  - Display-only currency: the default currency's methods (`chargeCurrency` is the default).
  - Additional transactional currency: only methods configured for that currency (its own `currencySettings` entry or Stripe currency connection).
  - `currency` omitted: the store default currency.
- A method is listed only when it is enabled and configured for the charge currency, allowed for `country`, and (for Stripe) passes the account checks above. An empty `paymentMethods` array means no payment method is available.
- Call this again **every time** the currency or country changes, and compare `publishableKey` + `stripeAccountId` with the current Stripe.js instance (see F.2).

#### D.1.1 Publishable key and new Stripe fields

- **Which key.** Checkout makes **direct charges** on the currency's connected account: the PaymentIntent is created with the platform secret key and the `Stripe-Account` header. For that model Stripe requires Stripe.js to be initialised with the **platform** publishable key of the same environment plus `{ stripeAccount }`. So `publishableKey` is the platform key of the connection's environment (test or live). The connected account's own publishable key is not used.
- **Mode check.** The backend publishes a key only when the key and its secret are of the connection's mode (`pk_test_`/`sk_test_` for sandbox, `pk_live_`/`sk_live_` for live).
  - Example: the sandbox key falls back to a live `STRIPE_KEY`. Stripe is then omitted with reason `platform_keys_environment_mismatch` instead of mixing modes.
  - A missing key gives `platform_publishable_key_missing`.
- **New fields** on the Stripe entry:
  - `savedCardsEnabled`;
  - `paymentMethodConfigurationId` (pass it to `stripe.elements({ paymentMethodConfiguration })` when it is set, so the Payment Element matches the server's PaymentIntent);
  - `sortPaymentMethodsFirst`;
  - `paymentOptions.adaptivePricing` (Checkout Sessions only; see D.8).
  - `paymentOptionReasons`: for each of `card`, `applePay`, `googlePay`, `link`, `adaptivePricing`, `null` when the option is usable, otherwise why it is off. The dashboard's `storefrontAvailability` has the same field. Each option is decided by its own rules (D.1.2a); one option being off never turns another off.

#### D.1.2 Apple Pay and Google Pay

`paymentOptions.applePay` / `googlePay` are `true` only when the wallet is switched on in the Stripe settings **and** Stripe can really show it:

1. the currency's connected account can take card payments;
2. the storefront domain (`stores.base_url`) is registered on that account (C.6a) and Stripe reports the wallet `active` on it;
3. if the store uses a Payment Method Configuration, the wallet is available in it;
4. the store has not switched the Stripe provider off for that wallet.

The storefront must pass the result to the Payment Element (`wallets: { applePay: paymentOptions.applePay ? 'auto' : 'never', googlePay: paymentOptions.googlePay ? 'auto' : 'never' }`) and must not show a wallet that is `false`. The browser/device still decides at runtime (Safari with a card in Wallet for Apple Pay; a supported browser for Google Pay).

`paymentOptionReasons.applePay` / `googlePay` values:

| Reason | Meaning | Fix |
|---|---|---|
| `wallet_disabled_in_settings` | Switched off in the Stripe settings | Turn it on |
| `storefront_domain_missing` | The store has no storefront URL | Set the store URL |
| `account_unverified` / `card_payments_inactive` | The account cannot take card payments | Complete the account in Stripe, refresh status |
| `wallet_eligibility_unverified` | Never checked, or checked for another domain, account or Payment Method Configuration | Nothing: the backend re-checks it automatically after the next read (see below); refresh status (C.6) still works |
| `payment_method_domain_not_registered` | Domain not registered on the connected account | Register it (C.6a) |
| `payment_method_domain_disabled` | Registered but disabled in Stripe | Enable it in Stripe, or register again |
| `payment_method_domain_inactive` | Stripe has not activated the wallet on the domain (e.g. Apple Pay verification) | See `walletEligibility.*.stripeMessage` |
| `disabled_in_payment_method_configuration` | Off in the Payment Method Configuration | Turn it on in Stripe |
| `wallet_provider_disabled` | The Stripe provider was switched off for this wallet | Enable it in Payment settings > wallet providers |
| `dynamic_settings_disabled` | Dynamic Stripe settings are off: card-only checkout | — |

#### D.1.2a Card, Link and Adaptive Pricing

Every option is switched off when the settings switch it off, whatever Stripe says. When it is switched on (Connect mode):

| Option | Needs | `paymentOptionReasons` values when off |
|---|---|---|
| `card` | The account can take card payments (otherwise Stripe is not offered at all). Not off in the Payment Method Configuration as last read from Stripe. No payment method domain needed. | `card_disabled_in_settings`, `disabled_in_payment_method_configuration` |
| `link` | `stripeLinkEnabled` and `paymentMethods.link`; the account's `link_payments` capability active; not off in the Payment Method Configuration; if the storefront domain is registered on the account, the domain enabled and Stripe's `link` status on it `active`. An unregistered or not yet checked domain does not turn Link off (registering it is recommended, C.6a). | `stripe_link_disabled`, `link_payment_method_disabled`, `link_capability_unverified`, `link_capability_inactive`, `disabled_in_payment_method_configuration`, `payment_method_domain_disabled`, `payment_method_domain_inactive` |
| `applePay` / `googlePay` | D.1.2 | D.1.2 table |
| `adaptivePricing` | `adaptivePricingEnabled`, `transactionType: authorize_capture`, an account verified to take charges. Stripe has no eligibility flag for it: it applies it per Checkout Session where it can and shows the original currency otherwise. | `adaptive_pricing_disabled`, `requires_authorize_capture`, `account_unverified`, `charges_disabled`, `dynamic_settings_disabled` |

A Payment Method Configuration that Stripe could not read, or that was read for another configuration, is never treated as "off" for card or Link; Apple Pay and Google Pay are not offered on it (`wallet_eligibility_unverified`).

**Automatic re-check (no frontend or admin call needed).** It covers every option, in three independent parts:

| Part | Read from Stripe (read-only) | Options it decides | Stale when |
|---|---|---|---|
| Account | the account (capabilities, charges) | card, Link, Adaptive Pricing | missing, or older than 6 hours (15 minutes while charges, `card_payments`, or `link_payments` with Link on, are not active) |
| Domain | payment method domains, for the storefront domain | Apple Pay, Google Pay, Link | a storefront URL is set, a wallet or Link is on, and the result is missing, for another domain or account, failed, or older than 6 hours (15 minutes while the domain or a switched-on option is not active) |
| Configuration | the Payment Method Configuration | card, Link, Apple Pay, Google Pay | one is set, and the result is for another configuration, failed, or older than 6 hours (15 minutes while a switched-on option is not available) |

- **When (merchant triggers: a full check, every time, never throttled):**
  - `GET …/stripe/configuration`: every call, for the requested (or default) currency's connection.
  - `PUT …/stripe/configuration`: every save, changed or not, once the save is committed.
  - An account connected or reconnected.
  - The storefront URL changed.
  - Stripe sends `account.updated` or `capability.updated`.
  The check runs **after the response is sent**, so these responses show the last verified result and the next read shows the new one (normally within a few seconds). The request itself never waits for Stripe.
- **When (storefront reads):** every read of the Stripe settings (storefront payment methods, place-order, the Checkout Session endpoint) checks only the parts that are missing, stale or failed, at most once every 5 minutes per connection and domain.
- **Concurrency:** one check per store, currency, account, environment and storefront domain at a time (a cache lock). A merchant trigger that arrives while a check runs is queued (not dropped) and one more full check runs as soon as the running one ends, so a change made in Stripe meanwhile is read.
- **Tenant database:** the check runs after `ConnectTenantDatabase` has released the request's tenant connection, so the job connects to its own store's tenant database itself (by `stores.legacy_store_id`, with that store's registry credentials) and restores the previous state afterwards.
- **Scope:** the currency's own connected account, with the key of its own environment (sandbox or live). Account events change only the connections of the event's environment (a standard account has the same `acct_` ID in test and live mode).
- **Failures:** a part Stripe cannot read keeps its last verified result; other parts are still updated. An option is never reported available before Stripe confirms it. A domain or configuration result older than 7 days is no longer used (Apple Pay and Google Pay become `wallet_eligibility_unverified`; Link and card fall back to their capability rules).
- Registering the domain stays an explicit merchant action (C.6a); the automatic check never writes to Stripe.

#### D.1.3 What Stripe shows for each payment

- **Description:** exactly `Order # <order number> for <billing email>` (e.g. `Order # 600106 for test@test.com`): the public `orders.order_number` and the order's billing email (the checkout `email` when the billing address has none). Set once the order is numbered on the PaymentIntent of place-order, Checkout Session and express payments, and on the Charge too when a receipt email is set on an already captured payment. Stripe documents no rule for whether its receipt shows the description; check a live receipt.
- **Metadata, direct PaymentIntents** (place-order card checkout, express checkout, dashboard orders; no Checkout Session): the PaymentIntent's metadata is its only record in Stripe.
  - At creation: `store_id` and `currency` (uppercase ISO code), plus `customer_id` (tenant `customers.id`) when the customer is already known (signed-in shopper, dashboard order). Express PaymentIntents keep their own `store_id`, `checkout_type` (`express_checkout`) and `currency`.
  - Once the order exists: `order_number` (the public number) and `customer_id` are added; Stripe merges them with the keys above.
  - Not sent: `description` (it has its own field), product lists, `currency_id` (no code reads it) and contact details.
- **Metadata, Checkout Sessions** (session and its PaymentIntent): `storeId` and `pendingCheckoutId`, unchanged after the order exists.
- Existing Stripe objects keep their old metadata (nothing is rewritten in bulk). Stripe Customers keep their own `purpose`/`store_id`/`user_id` metadata.
- **Shipping:** the order's shipping name, phone and address (single-address orders), on the PaymentIntent for both PaymentIntent and Checkout Session payments. Billing is the PaymentMethod's own billing details. Neither is written to a Stripe Customer.
- **Order summary:** PaymentIntent `amount_details` with each product (name, SKU, quantity, unit price), shipping and the order discount; Checkout Sessions list each product and a separate `Shipping` line. Sent only when the lines add up exactly to the amount charged (otherwise none, or one order line for a session). A discounted Checkout Session keeps every product line and applies the discount as a single-use `Order discount` coupon on the session's account (amount off, the order currency, expiring with the session); if Stripe refuses the coupon, the session falls back to one order line.
- **Customer (direct PaymentIntents):** every place-order card payment belongs to a Stripe Customer (`customer` on the PaymentIntent), so the Dashboard shows who paid.
  - Signed-in shopper: their one Customer on that account and mode (`stripe_customers`), created once and described by their account's name, email and phone; saved cards use the same Customer.
  - Guest: one reusable Customer per checkout email on that account (metadata `purpose: guest_checkout`, `store_id`; email stored lowercase), found again by email; never a signed-in shopper's Customer, and no card is ever saved on it.
  - `createCustomerOnPaymentAttempt` on: a new Customer for each attempt instead (unchanged).
  - Stripe failing to provide one never blocks the payment (it then has no Customer). A 3D Secure resubmission keeps its intent's Customer. Express checkout and dashboard orders have no Customer. Registration and login never create Stripe Customers.
  - Checkout Sessions are unchanged: Stripe records the session's customer details itself (`customer_creation: always` only with `createCustomerOnPaymentAttempt`).

### D.2 Transactional vs display-only currencies

- Only transactional currencies are charged in their own currency. When the shopper selected a display-only currency, `order-calculate` and `place-order` switch the charge to the store default currency (the default is always transactional).
- BigCommerce documents the equivalent behaviour: a display-only currency is shown to shoppers but the order is transacted in the store's default currency.
- `order-calculate` returns `currency` (charge currency), `displayCurrency` and `isDisplayOnlyCurrency`; send `amount` and create the Stripe intent in the charge currency. The `422 "This currency is display-only…"` branch in place-order remains in the code but is not reached, because the charge currency is resolved first.

### D.3 Place order — `POST /api/web/orders/place-order`

Headers: `X-Store-Hash`, `Idempotency-Key: {one stable value per checkout attempt}` (strongly recommended), and `Authorization` for logged-in shoppers.

Request (single address):

```json
{
  "paymentMethodId": "pm_…",
  "paymentMethod": "card",
  "firstName": "Ada", "lastName": "Lovelace", "email": "ada@example.com",
  "phone": "…", "companyName": null,
  "addressLine1": "1 Test Street", "addressLine2": null,
  "city": "London", "state": "LDN", "zip": "N1", "country": "GB",
  "isMultiAddress": false,
  "amount": 2500,
  "shippingCost": 0,
  "selectedCurrency": { "id": 7, "exchangeRate": 1 },
  "products": [ { "product_id": 101, "quantity": 1 } ],
  "coupon": null,
  "paymentIntentId": null
}
```

- `amount` is the order total in **minor units** of the selected currency. It must match the backend calculation within 1, otherwise `422 Amount mismatch` is returned.
- `paymentIntentId` is set **only** when resubmitting after 3D Secure (D.5).
- Multi-address orders use `isMultiAddress: true` and `destinations[]` (unchanged).

Success `200`:

```json
{
  "status": true,
  "message": "Order placed successfully.",
  "payment_intent_id": "pi_…",
  "payment_status": "requires_capture",
  "capture_method": "manual",
  "risk_score": 12,
  "risk_level": "normal",
  "order_number": "1001",
  "data": [ { "…order resource…" } ]
}
```

`payment_status` is `succeeded` when the currency uses `authorize_capture` (order status `Awaiting Fulfillment`). It is `requires_capture` for authorize-only (order status `Awaiting Payment`; staff capture later).

### D.4 Idempotency-Key

- Send the same `Idempotency-Key` header for retries of **the same checkout attempt** (network timeout, double click, 3D Secure resubmission).
- Generate a **new** key when the cart, amount, currency or card changes. Stripe rejects a reused key with different parameters, and the backend returns a 500.
- If the earlier request already created the order, the retry returns `200 {"status":true,"message":"Order already placed successfully.", "order_number":…, "data":[…]}` without creating a second order or charge.
- Without the header, the backend uses `checkout_id` from the body if present, otherwise a random key. In that case retries **can** create a second charge.

### D.5 3D Secure (`requires_action`)

First response:

```json
{
  "status": "requires_action",
  "payment_intent_client_secret": "pi_…_secret_…",
  "payment_intent_id": "pi_…",
  "order_number": null
}
```

Note that `status` is the **string** `"requires_action"`, not a boolean.

- **Nothing is saved:** no order, customer, stock change or coupon usage. The order number is assigned on the final submission.
- **Frontend steps:**
  1. Call `stripe.handleCardAction(payment_intent_client_secret)` with the **same Stripe.js instance** (same key and account).
  2. If it succeeds, resubmit the **same** request body plus `"paymentIntentId": payment_intent_id`, with the same `paymentMethodId` and the same `Idempotency-Key`.
  3. If it returns an error (authentication failed or was cancelled), show the error, discard the PaymentMethod, collect a card again and start a **new** attempt with a new `Idempotency-Key`.
- **Backend check on resubmission:** the intent must exist on the same Stripe account and match this checkout's amount, currency, PaymentMethod and store. Otherwise you get `422 "This payment does not match the current checkout. Start the payment again."`
- **If the shopper never resubmits:** no order exists. The authorization (if any) expires at Stripe after about 7 days. Always resubmit right after `handleCardAction` succeeds.

### D.6 Failure responses

| Status | Body | When |
|---|---|---|
| 422 | `{"status":false,"message":"Validation …"}` (Laravel validation format) | Missing/invalid fields |
| 404 | `Currency not found` | `selectedCurrency.id` not enabled for the store |
| 422 | `Stripe is not enabled for this currency.` | Dynamic settings disabled Stripe for the currency |
| 422 | `This currency is display-only. Select a transactional currency to check out.` | Connect mode — not reached since display-only checkout is charged in the default currency |
| 422 | `Stripe is not connected and enabled for this currency.` | No connection |
| 422 | `The Stripe account connected for GBP has not been verified yet. Refresh its status in payment settings.` | `account_unverified` |
| 422 | `The Stripe account connected for GBP cannot accept charges yet. Complete the account setup in Stripe.` | `charges_disabled` |
| 422 | `Card payments are not active on the Stripe account connected for GBP.` | |
| 422 | `The Stripe account connected for GBP does not support charging in GBP.` | |
| 422 | `The selected payment method is not available on this currency’s connected Stripe account. Recreate it using Stripe.js initialized with this store’s connected account for the selected currency.` | Connect mode: PaymentMethod was created with another key or account |
| 422 | `The selected payment method is not available on the platform Stripe account. Recreate it using Stripe.js initialized with the platform publishable key without a connected account.` | Platform mode, same cause |
| 422 | `No Stripe payment methods are enabled for this currency.` | |
| 422 | `Amount mismatch. Order cannot be placed.` + `calculated`, `received` | Totals differ |
| 422 | `This payment does not match the current checkout. Start the payment again.` | Bad `paymentIntentId` |
| 422 | `Payment verification failed.` + `payment_status`, `expected_status` | Stripe returned an unexpected status; any hold is released |
| 500 | `{"status":false,"message":"Order creation failed","error":"Your card was declined.","code":"card_declined","decline_code":"insufficient_funds"}` | **Card declined**: show `error` |
| 500 | `{"status":false,"message":"Order creation failed","error":"An unexpected error occurred. Please try again or contact support."}` | Any other failure; nothing saved; any authorization is cancelled automatically |

After **any** failure, nothing is saved. The shopper can correct the problem and try again with a **new** `Idempotency-Key` and, for card problems, a new PaymentMethod.

---

### D.7 Saved cards (signed-in customers)

Saved cards are available when `savedCardsEnabled` is `true` and the shopper is signed in (Sanctum token of a customer of this store).
- Each currency's Stripe account keeps its own saved cards.
- Only brand, last 4 digits and expiry are returned.

**One Customer per shopper.** Each signed-in shopper has one Stripe Customer per Stripe account and mode (sandbox or live). It is created on their first payment and used for every later payment, whether or not they save the card. The link is stored before the payment starts, so it is kept through 3D Secure, declines and retries.

**Save while paying.** Send `"savePaymentMethod": true` with `POST /api/web/orders/place-order`. After a 3D Secure step, resubmit with `paymentIntentId` as usual; the card is still saved.
- The card is attached to the shopper's Stripe Customer on the charged account (`setup_future_usage: on_session`).
- A guest, or a store with saved cards off, gets `422`.

**Pay with a saved card.** Send its `id` as `paymentMethodId`. A card saved by another shopper gets `422 "This saved card cannot be used for this checkout."` Resubmitting another shopper's PaymentIntent gets `422 "This payment does not match the current checkout. Start the payment again."`

**List saved cards:** `GET /api/web/stripe/saved-payment-methods?currency=GBP`

```json
{ "status": true, "message": "Saved cards retrieved successfully.",
  "data": { "currency": "GBP", "savedCardsEnabled": true,
            "paymentMethods": [ { "id": "pm_…", "brand": "visa", "last4": "4242", "expMonth": 12, "expYear": 2030, "wallet": null } ] } }
```

**Remove a saved card:** `DELETE /api/web/stripe/saved-payment-methods/{paymentMethodId}?currency=GBP` returns `200`.
- A card that is not the shopper's own returns `404`.
- Removing still works after the store turns saved cards off.

**Errors:**
- `403`: not signed in as a customer of this store.
- `422`: Stripe is not available for the currency.

### D.8 Stripe Checkout Sessions (storefront flag `NEXT_PUBLIC_STRIPE_CHECKOUT_SESSIONS`)

This flow runs next to the PaymentIntent flow (D.3); requests without `checkoutSessionId` are unchanged.

**1. `POST /api/web/checkout/stripe-session`** (same headers as place-order; `Authorization` and `X-Session-ID` when present). Body: exactly the place-order payload (single or multi-address, `paymentMethodId: ""`, `paymentMethodCode: "stripe"`), plus `currency` and `stripeCurrency`.

- The backend validates and re-prices the order exactly as place-order does (products, shipping quote, coupon, draft discount, currency). A browser `amount` that differs gets `422 "Amount mismatch…"` with `calculated`.
- The session is created in the **charge currency**. A display-only currency (e.g. PKR) is charged in the store default (e.g. USD). If `currency` or `stripeCurrency` differs from the charge currency: `422` with `chargeCurrency`; reload payment-methods and retry.
- Created on the charged account (`Stripe-Account: acct_…` in Connect mode, platform account in platform mode) with `ui_mode: "elements"`, `mode: "payment"`, one line per product plus a separate `Shipping` line when they add up exactly to the re-priced total (a discount as a single-use coupon in `discounts`; otherwise one line for the whole order), `return_url: <site>/checkout/complete?session_id={CHECKOUT_SESSION_ID}`, and metadata `storeId` and `pendingCheckoutId` only; `payment_intent_data.shipping` is the checkout address. After the order exists the PaymentIntent gets `description: "Order # <number> for <billing email>"` (and the receipt email, when on); the session is not updated. No `customer_email` (use `checkout.updateEmail`).
- Payment methods: `card` (Apple Pay / Google Pay ride on it) and `link` only when effectively on (C.7.1); Klarna is never offered. With a Payment Method Configuration, the configuration is used and `klarna` (and `link` when off) are excluded.
- `transactionType: authorize_only` sends `payment_intent_data.capture_method: "manual"` and `adaptive_pricing.enabled: false`. Adaptive Pricing is requested only with automatic capture and `adaptivePricingEnabled`.
- Each call creates a new session; abandoned ones are simply left to expire.

Response: `{ "status": true, "message": "Checkout session created.", "data": { "clientSecret": "cs_…_secret_…", "sessionId": "cs_…" } }`. Errors: any non-2xx with `message` (`422` validation/pricing/currency/Stripe unavailable, `502` Stripe refused the session).

**2. `POST /api/web/orders/place-order` with `checkoutSessionId`** (after `checkout.confirm()` succeeds; send the usual payload, `paymentMethodId: ""`).

- The order is built from the payload stored with the session, not from this request. Only the shopper who started it may complete it (same signed-in user; for guests the same `email`), otherwise `403`.
- The session and its PaymentIntent are read on the account the session was created on. Required: `status: complete`, the same amount and currency as stored, and a paid PaymentIntent (`succeeded` with `payment_status: paid`; with authorize-only, `requires_capture`). The order total is re-priced again and must still match.
- Response: the normal place-order response (`order_number`, `data[0].orderNumber`). If the webhook already created the order, the same order comes back with `"message": "Order already placed successfully."`.
- Not paid yet: `409` with `reason` (`session_not_complete`, `awaiting_payment`). Expired/failed: `409`. Stripe unreachable: `503`. Tell the shopper not to pay again; the webhook creates the order.
- If the store rejects a paid checkout for good (out of stock, coupon limit, price changed), the payment is released (authorization cancelled / payment refunded) and the `422` is returned.

**2a. `GET /api/web/checkout/stripe-session/{sessionId}`** (read-only status; same headers). Use it on a return page, or to tell the shopper whether a payment went through when place-order could not be completed. It never creates or changes an order.

- Only the shopper who started the checkout can read it: the same signed-in customer, a guest with the same `X-Session-ID` (quotes and spaces are ignored), or `?email=` equal to the checkout email. Anyone else gets `404`, as for an unknown session.
- Until the order exists, the backend asks Stripe each time (on the account the session was created on). A session Stripe reports as expired is marked `expired`.
- Response `data` (camelCase):
  - `sessionId`.
  - `checkoutStatus`: `pending` | `awaiting_payment` | `completed` | `failed` | `expired`.
  - `reason`: `session_not_complete`, `awaiting_payment`, `session_expired`, `payment_not_successful`, `amount_mismatch`, `session_mismatch` or `session_not_found`; null when paid.
  - `stripeStatus`, `paymentStatus`, `paymentIntentStatus`: Stripe's own values; null once the order exists.
  - `paid`: paid, or authorized for authorize-only stores, and matching the checkout.
  - `orderCreated`, `orderNumber`, `paymentIntentId`.
  - `currency`, `amount` (Stripe minor units), `amountDecimal`.
  - `presentmentCurrency` / `presentmentAmount`: what the shopper paid with Adaptive Pricing; null otherwise.
  - `captureMethod`, `livemode`, `expiresAt`, `completedAt`.
- `503` with `data` = the stored state when Stripe cannot be reached.

**3. Records.** `payments.stripe_session_id` = PaymentIntent ID (as before), `payments.stripe_checkout_session_id` = session ID (unique: one order per session), `presentment_currency` / `presentment_amount` = what the shopper actually paid (`presentment_details`; differs with Adaptive Pricing). Order status: `Awaiting Fulfillment` (automatic capture) or `Awaiting Payment` (authorize-only, capture later as today).

**4. Pending checkouts** (tenant table `stripe_checkout_sessions`): the payload is stored encrypted and cleared once the order exists, the session expires or fails. Rows without an order are deleted 24 hours after the session expired (Stripe's default lifetime is 24 hours); paid or awaiting-payment rows are never deleted.

**5. Webhook** (G.1): the order is also created when the browser never calls place-order. Both paths lock the same pending checkout, so only one order is created.

## E. Dashboard manual-order payments

Both endpoints require dashboard headers (section C) plus the `add_order` permission. Both always **authorize only**: the order is created with status `Awaiting Payment` and payment status `authorized`. Funds are taken later with capture (C.8).

### E.1 Endpoints

- `POST /api/dashboard/orders/existing-customer`: order for an existing customer, which must be linked to a tenant user account.
- `POST /api/dashboard/orders/new-customer`: creates the customer + user and the order(s).

Send `Idempotency-Key: {stable per submission attempt}` on both.

### E.2 Card collection (required for live)

Create the PaymentMethod in the browser with Stripe.js, using the context of the order's currency:

- **Connect mode:** `currencies[i].stripe.publishableKey` + `currencies[i].stripe.accountId` from `GET /api/dashboard/stripe/connect/currencies` for the selected currency. If `stripe.available` is `false`, the currency cannot be charged; show `unavailableReason`.
- **Platform mode:** `data.platformPublishableKey`, no account.

Then send `paymentMethod.paymentMethodId`.

The older raw-card fields (`creditCardNo`, `ccv2Value`, …) are only accepted for **Stripe test card numbers** (for example `4242424242424242`): the backend maps them to Stripe test tokens. Real card numbers are refused with `"Raw card numbers cannot be sent to Stripe from the server. Use test card 4242424242424242 or send paymentMethodId from Stripe.js."`. Do not send real card data to the backend.

### E.3 Existing customer — request

```json
{
  "customerId": 15,
  "amount": 2500,
  "selectedCurrency": { "id": 7 },
  "paymentMethod": { "method": "credit_card", "paymentMethodId": "pm_…" },
  "products": [ { "product_id": 101, "quantity": 1 } ],
  "billingInformation": { "firstName": "Grace", "lastName": "Hopper", "email": "grace@example.com",
    "addressLine1": "2 Test Road", "city": "London", "state": "LDN", "zip": "N2", "country": "GB" },
  "shippingMethod": { "method": "flat_rate", "cost": 0 },
  "isDraft": false,
  "paymentIntentId": null
}
```

Success `200`: `{"status":true,"message":"Order placed successfully.","data":{…order resource…}}`.

### E.4 New customer — request

As E.3 minus `customerId`, plus:

```json
{
  "email": "new@example.com", "password": "…", "password_confirmation": "…",
  "firstName": "Alan", "lastName": "Turing",
  "billingInformation": { "firstName": "Alan", "lastName": "Turing", "addressLine1": "…", "city": "…", "state": "…", "zip": "…", "country": "GB" }
}
```

Multiple destinations (`shippingDestinations[]`) create one order and **one PaymentIntent per destination** with the same card.

Success `200`: `{"status":true,"message":"New customer created and orders placed successfully.","data":[…orders…]}`.

The welcome/login email to the new customer is sent only after the order is saved.

### E.5 3D Secure on manual orders

First response:

```json
{
  "status": "requires_action",
  "payment_intent_client_secret": "pi_…_secret_…",
  "payment_intent_id": "pi_…",
  "payment_method_id": "pm_…"
}
```

The new-customer endpoint also returns `"data": []`. Nothing is saved: no order, no new customer, no email.

Frontend steps:
1. Show the card holder the authentication with `stripe.handleCardAction(payment_intent_client_secret)`, using the same Stripe.js context that created the card. For phone orders where the card holder is not present, 3D Secure cannot be completed: cancel and use another payment method.
2. On success, resubmit the **same** request with:
   - `"paymentIntentId": payment_intent_id`
   - `"paymentMethod": { "method": "credit_card", "paymentMethodId": payment_method_id }`

   Use `payment_method_id` from the response even if you originally sent test-card fields, and keep the same `Idempotency-Key`.
3. The backend reads the intent on the same account, checks amount, currency, PaymentMethod and store, confirms it, and creates the order (`status: true`).

Limitations:
- **New-customer orders with several destinations do not support 3D Secure.** The response is `422 "This card requires authentication (3D Secure), which is not supported for multi-destination orders. Create one order per destination or use another card."` Any authorizations made for other destinations in that request are cancelled.
- A `paymentIntentId` on a multi-destination new-customer request gets `422 "Resuming a 3D Secure payment is only supported for single-destination orders."`

### E.6 Duplicate submissions

If the intent already belongs to a saved order (authorized or completed), the response is `200` with the existing order:
- existing-customer: `"message":"Order already placed successfully."`
- new-customer: `"message":"Payment already processed."`

No second order is created. Other already-recorded states return `409`.

### E.7 Failures

| Status | `message` | Action |
|---|---|---|
| 422 | account messages as in D.6 (unverified, charges disabled, …) | Fix the currency's Stripe connection |
| 422 | `The card was not created for the Stripe account of this currency. Re-enter the card for the selected currency.` (Connect) / `…for the platform Stripe account…` (platform) | Recreate the card with the right Stripe.js context |
| 422 | `This payment does not match the current checkout. Start the payment again.` | Bad resubmission |
| 400 | `Payment authorization failed. Status: {status}` | Unexpected status; nothing saved |
| 402 | Stripe's decline message, e.g. `Your card was declined.` | Show it, collect another card |
| 404 | `Currency not found` | |
| 422 | `Selected customer is not associated with a user account.` | existing-customer only |
| 500 | `Order creation failed.` (+ `error` generic in production) | Nothing saved; any authorization is cancelled automatically |

---

## F. Stripe.js integration

Package: `@stripe/stripe-js`. The examples use the Card Element with `createPaymentMethod`, which matches the backend's manual-confirmation flow.

### F.1 Types for the backend context

```ts
import { loadStripe, Stripe, StripeElements, StripeCardElement } from '@stripe/stripe-js';

/** From /api/web/payment-methods (storefront) or /api/dashboard/stripe/connect/currencies (dashboard). */
export interface StripeContext {
  publishableKey: string;
  stripeAccountId: string | null; // null in platform mode
  environment: 'sandbox' | 'live';
  currency: string;
}

export function contextFromStorefrontMethod(m: any): StripeContext | null {
  if (m?.methodCode !== 'stripe' || !m.publishableKey) return null;
  return {
    publishableKey: m.publishableKey,
    stripeAccountId: m.stripeAccountMode === 'connect' ? m.stripeAccountId : null,
    environment: m.stripeEnvironment,
    currency: m.stripeCurrency,
  };
}

export function contextFromDashboardOverview(data: any, currency: string): StripeContext | null {
  if (data.paymentAccountMode === 'platform') {
    return data.platformPublishableKey
      ? { publishableKey: data.platformPublishableKey, stripeAccountId: null,
          environment: data.platformPublishableKey.startsWith('pk_live_') ? 'live' : 'sandbox', currency }
      : null;
  }
  const row = data.currencies.find((c: any) => c.currency === currency);
  if (!row?.stripe?.available || !row.stripe.publishableKey) return null;
  return { publishableKey: row.stripe.publishableKey, stripeAccountId: row.stripe.accountId,
           environment: row.stripe.environment, currency };
}
```

### F.2 Initialising and re-initialising

A PaymentMethod belongs to the account whose key and `stripeAccount` created it. When the currency changes to one with a different account, key or environment, you must create a **new** Stripe instance and new Elements, and throw away any PaymentMethod already created.

```ts
let current: { key: string; stripe: Promise<Stripe | null> } | null = null;

function contextKey(c: StripeContext) {
  return `${c.publishableKey}|${c.stripeAccountId ?? 'platform'}`;
}

export function getStripe(ctx: StripeContext): Promise<Stripe | null> {
  const key = contextKey(ctx);
  if (current?.key !== key) {
    current = {
      key,
      stripe: ctx.stripeAccountId
        ? loadStripe(ctx.publishableKey, { stripeAccount: ctx.stripeAccountId }) // Connect mode
        : loadStripe(ctx.publishableKey),                                         // platform mode
    };
  }
  return current.stripe;
}

/** Call whenever the selected currency (or country) changes. */
export async function onCurrencyChanged(newCtx: StripeContext | null, state: CheckoutState) {
  const changed = !newCtx || !state.ctx || contextKey(newCtx) !== contextKey(state.ctx);
  if (changed) {
    state.card?.unmount();              // discard stale Elements
    state.card = null;
    state.paymentMethodId = null;       // a PaymentMethod from the old account is unusable
    state.idempotencyKey = crypto.randomUUID();
  }
  state.ctx = newCtx;                   // null => hide card payment
  if (newCtx && changed) await mountCard(state);
}
```

### F.3 Creating a PaymentMethod

```ts
interface CheckoutState {
  ctx: StripeContext | null;
  elements?: StripeElements;
  card: StripeCardElement | null;
  paymentMethodId: string | null;
  idempotencyKey: string;
}

async function mountCard(state: CheckoutState) {
  const stripe = await getStripe(state.ctx!);
  state.elements = stripe!.elements();
  state.card = state.elements.create('card');
  state.card.mount('#card-element');
}

async function createPaymentMethod(state: CheckoutState, billing: { name: string; email: string }) {
  const stripe = await getStripe(state.ctx!);
  const { paymentMethod, error } = await stripe!.createPaymentMethod({
    type: 'card',
    card: state.card!,
    billing_details: billing,
  });
  if (error) throw new Error(error.message);
  state.paymentMethodId = paymentMethod.id;
  return paymentMethod.id;
}
```

### F.4 Placing the order, with 3D Secure

```ts
async function placeOrder(state: CheckoutState, body: Record<string, unknown>) {
  const post = (extra: Record<string, unknown> = {}) =>
    fetch(`${API}/api/web/orders/place-order`, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        Accept: 'application/json',
        'X-Store-Hash': STORE_HASH,
        'Idempotency-Key': state.idempotencyKey,
        ...(token ? { Authorization: `Bearer ${token}` } : {}),
      },
      body: JSON.stringify({ ...body, paymentMethodId: state.paymentMethodId, ...extra }),
    }).then(async r => ({ http: r.status, json: await r.json() }));

  let res = await post();

  if (res.json.status === 'requires_action') {
    const stripe = await getStripe(state.ctx!);                 // same instance/context
    const { error } = await stripe!.handleCardAction(res.json.payment_intent_client_secret);
    if (error) {
      state.paymentMethodId = null;                             // collect the card again
      state.idempotencyKey = crypto.randomUUID();               // new attempt
      throw new Error(error.message ?? 'Authentication failed.');
    }
    res = await post({ paymentIntentId: res.json.payment_intent_id });
  }

  if (res.json.status === true) return res.json;                // order placed (or already placed)

  state.idempotencyKey = crypto.randomUUID();                   // next attempt is a new one
  throw new Error(res.json.error ?? res.json.message ?? 'Payment failed.');
}
```

The dashboard flow is the same, with these differences:
- the request goes to `/api/dashboard/orders/existing-customer` or `/new-customer` with dashboard headers;
- the card ID is sent as `paymentMethod.paymentMethodId`;
- on resubmission, send `paymentIntentId` and set `paymentMethod.paymentMethodId` to the returned `payment_method_id`.

### F.5 Do not

- Do not call `stripe.confirmCardPayment` / `confirmPayment` on these intents. The backend uses **manual confirmation** and confirms on the server after `handleCardAction`.
- Do not reuse a PaymentMethod across currencies or accounts.
- Do not cache the publishable key or account ID across stores, currencies or environments.

---

## G. Webhooks and payment lifecycle

### G.1 What the backend handles automatically

Two endpoints:

1. **Per-store platform webhook**: `POST {API}/api/stripe/webhook/{STORE_HASH}/{test|live}`. Signed with the store's saved secret (dashboard webhook settings) or the environment fallback. Used for platform-mode payments.
2. **Connect webhook** (one for the platform, "Events from: Connected accounts"): `POST {API}/api/stripe/connect/webhook`. One endpoint per Stripe mode for all stores and currencies, created on the **platform** account. Signed with `STRIPE_CONNECT_WEBHOOK_SECRET` (test-mode endpoint) or `STRIPE_LIVE_CONNECT_WEBHOOK_SECRET` (live endpoint).
   - **Routing:** `event.account` is looked up in central `stripe_currency_accounts` (its `store_id` is `stores.legacy_store_id`); every currency connection of that account in that store is updated. Only an account with no currency mapping falls back to the pre-registry `stores.stripe_account_id`. An account claimed by more than one store is never applied (`200`, `ignored: ambiguous_account`). An unknown account is acknowledged and ignored.
   - **Environment:** `event.livemode` must match the connection's environment. Stripe also delivers test-mode events to the live endpoint, so an event for the other environment is acknowledged (`200`, `ignored: environment_mismatch`) and never applied.
   - **Duplicates:** each event ID is applied once per store (`stripe_webhook_events`), including the same test event delivered to both endpoints.
   - `account.updated` records the account's capabilities on that environment's connections and schedules a full eligibility re-check of that account only, after the response. `capability.updated` schedules the same re-check. Each new event is checked (no throttle); a redelivered event ID is a duplicate.

Subscribe to:
- `payment_intent.succeeded`, `payment_intent.amount_capturable_updated`, `payment_intent.payment_failed`, `payment_intent.canceled`
- `charge.refunded`
- Connect only: `account.updated`, `capability.updated` and `account.application.deauthorized`
- Checkout Sessions (D.8): `checkout.session.completed`, `checkout.session.async_payment_succeeded`, `checkout.session.async_payment_failed`, `checkout.session.expired` (Connect webhook for connected accounts; the per-store platform webhook in platform mode)

| Event | Effect |
|---|---|
| `payment_intent.amount_capturable_updated` | payment → `authorized` (unless already completed) |
| `payment_intent.succeeded` | payment → `completed`, order → `Awaiting Fulfillment` (once) |
| `payment_intent.payment_failed` | payment → `failed`, order → `Payment Failed` (if not completed) |
| `payment_intent.canceled` | pending/authorized payment → `expired`, order → `Payment Expired` |
| `charge.refunded` (full) | payment → `refunded`, order → `Refunded` |
| `charge.refunded` (partial) | timeline entry only; payment status unchanged |
| `account.updated` | Refreshes the account's capability record (can make a currency available/unavailable) |
| `account.application.deauthorized` | Merchant revoked access in Stripe: that account's connections are closed. Old payments keep their account ID. |
| `checkout.session.completed` (paid, or authorized with authorize-only) | Creates the order from the pending checkout unless it exists |
| `checkout.session.completed` (unpaid, delayed method) | Pending checkout → `awaiting_payment`; no order |
| `checkout.session.async_payment_succeeded` | Creates the order (delayed methods) |
| `checkout.session.async_payment_failed` | Pending checkout → `failed` (payload dropped) |
| `checkout.session.expired` | Pending checkout → `expired` (payload dropped) |

Safety rules applied:
- Signatures are always verified.
- Each event is applied **at most once** per store (event ledger). Redeliveries are acknowledged.
- A Connect event must come from the account saved on the payment; events from another account are ignored.
- Success events for an intent whose order is not yet saved get `500`, so Stripe retries. Failure and cancellation events for intents with no order (rolled-back checkouts) are acknowledged.

### G.2 What the frontend must do

- Nothing for webhooks. Show order and payment status from the order APIs; they are updated by the backend.
- After `handleCardAction`, **always resubmit**. Webhooks do not create orders.
- **Express checkout (wallet buttons via `/api/web/stripe/express-checkout/*`) does not create orders yet.** A successful express payment currently has no order-creation step. Do not enable express checkout in production until that workflow exists.

### G.3 Status reference

| Payment status | Order status | How it happens |
|---|---|---|
| `authorized` | `Awaiting Payment` | Authorize-only checkout, or dashboard manual order |
| `completed` | `Awaiting Fulfillment` | Automatic capture, staff capture, or `payment_intent.succeeded` |
| `failed` | `Payment Failed` | Webhook |
| `expired` | `Payment Expired` | Authorization cancelled or expired |
| `refunded` | `Refunded` | Dashboard refund or full refund in Stripe |

---

## H. Error reference (what to show and do)

| Situation | Backend signal | Frontend behaviour |
|---|---|---|
| Unsupported currency (account cannot charge it) | Stripe missing from `/payment-methods`; place-order `422 …does not support charging in…`; dashboard `unavailableReason: currency_not_supported` | Hide card payment for that currency; suggest another currency |
| Display-only currency | Charged in the store default currency | Show "You will be billed in {default}"; use `currency` from order-calculate |
| Account disconnected | Stripe missing; `422 Stripe is not connected and enabled for this currency.`; dashboard `not_connected` | Storefront: hide card; dashboard: offer Connect |
| Account restricted / onboarding incomplete | `charges_disabled` or `card_payments_inactive` | Dashboard: link merchant to Stripe, then Refresh status |
| Account not verified yet | `account_unverified` | Dashboard: Refresh status (C.6) |
| PaymentMethod from a different account | `422 The selected payment method is not available on …` (storefront) / `422 The card was not created for …` (dashboard) | Re-initialise Stripe.js for the current context (F.2), recreate the card |
| Invalid PaymentIntent on resubmission | `422 This payment does not match the current checkout. Start the payment again.` | New PaymentMethod + new Idempotency-Key, start over |
| Additional authentication required | `status: "requires_action"` | `handleCardAction`, then resubmit with `paymentIntentId` |
| Duplicate / idempotent request | `200 Order already placed successfully.` (or `Payment already processed.`) | Treat as success; do not resubmit |
| Authentication failed or expired | `handleCardAction` returns `error` | Show the error; new card; new Idempotency-Key |
| Card declined | storefront `500` with `error` = Stripe message, `code`, `decline_code`; dashboard `402` with `message` | Show the message; ask for another card |
| OAuth cancelled by merchant | Browser shows `400 Stripe authorization was canceled or denied.` | Ask the merchant to return to Payments and try again |
| OAuth state expired/reused | Browser shows `400 Invalid or expired Stripe connection state.` | Start the connection again |
| Wrong environment at OAuth | Browser shows `422 …environment does not match…` | Connect with the matching test/live account |
| Unexpected server error | `500` with generic `error` | Show a generic error; nothing was saved; retry with a new Idempotency-Key |

---

## I. Implementation checklists

### I.1 Dashboard frontend

- [ ] Payments settings page calls `GET /api/dashboard/stripe/connect/currencies` and shows one row per currency: `currency`, `isDefault`, `isTransactional`, `stripe.connected`, `stripe.environment`, `stripe.accountId`, `stripe.available`, `stripe.unavailableReason`, `stripe.accountStatus.*`.
- [ ] Banner from `paymentAccountMode`: "Payments currently use the platform account" in platform mode.
- [ ] **Connect** button (only if `canConnect`): environment picker (`sandbox`/`live`) → `POST /api/dashboard/stripe/connect {environment, currency}` → `window.location.href = authorization_url`.
- [ ] Route `/manage/settings/payment/stripeocs?currency=XXX`: on load, refresh the overview and highlight `currency`.
- [ ] **Disconnect**: confirmation dialog → `POST /api/dashboard/stripe/connect/disconnect {currency}`.
- [ ] **Reconnect**: same as Connect for the same currency (explain that new payments will use the new account).
- [ ] **Refresh status**: `POST /api/dashboard/stripe/connect/refresh-status {currency}`; show `unavailableReason`.
- [ ] Per-currency Stripe settings: `GET/PUT /api/dashboard/payment-settings/stripe/configuration?currency=XXX`; keep `testMode` equal to the connection environment.
- [ ] Manual orders: card collection with Stripe.js using `contextFromDashboardOverview(data, currency)`; re-initialise when the order currency changes (F.2); send `paymentMethod.paymentMethodId`; generate an `Idempotency-Key` per submission.
- [ ] Manual orders: handle `status: "requires_action"` → `handleCardAction` → resubmit with `paymentIntentId` and the returned `payment_method_id`; handle the multi-destination 3D Secure `422`.
- [ ] Manual orders: treat `Order already placed successfully.` / `Payment already processed.` as success.
- [ ] Capture button for `authorized` payments → `POST /api/dashboard/stripe/capture`.
- [ ] Refund button → `POST /api/dashboard/orders/refund/{orderId}`.
- [ ] Never send real card numbers to the backend.

### I.2 Storefront frontend

- [ ] On currency or country change: `GET /api/web/payment-methods?currency=XXX&country=YY` with `X-Store-Hash`.
- [ ] If no `methodCode: "stripe"` entry: hide the card form and wallets for that currency.
- [ ] Build `StripeContext` from the Stripe entry (`publishableKey`, `stripeAccountId`, `stripeAccountMode`, `stripeEnvironment`, `stripeCurrency`); `loadStripe(publishableKey, stripeAccountId ? { stripeAccount: stripeAccountId } : undefined)`.
- [ ] When the context changes: unmount Elements, discard the PaymentMethod, new Idempotency-Key (F.2).
- [ ] For display-only currencies, show the billing currency and charge the amount returned by order-calculate (default currency).
- [ ] `createPaymentMethod` with the current instance → `POST /api/web/orders/place-order` with `paymentMethodId`, `amount` in minor units, `selectedCurrency.id`, and the `Idempotency-Key` header.
- [ ] `status: "requires_action"` → `handleCardAction(payment_intent_client_secret)` → resubmit the same body + `paymentIntentId`, same Idempotency-Key.
- [ ] `status: true` → confirmation page with `order_number`.
- [ ] Failure → show `error` (declines) or `message`; new Idempotency-Key for the next attempt.
- [ ] Do not use `confirmCardPayment`. Do not enable express checkout in production (no order creation yet).

---

## J. Staging test plan

Use Stripe **test mode** and test cards only:
- `4242 4242 4242 4242`: success
- `4000 0000 0000 0002`: declined
- `4000 0000 0000 9995`: insufficient funds
- `4000 0025 0000 3155`: requires 3D Secure

1. **Legacy mode** (both flags `false`):
   - Storefront success: order saved, payment `authorized`, `stripe_account_id` empty.
   - Declined card: no order, stock unchanged, coupon not used.
   - 3D Secure: complete it, then resubmit; exactly one order.
   - Retry with the same Idempotency-Key: same order.
   - Dashboard existing and new customer orders, then capture and refund.
2. **Backfill and verify**: `stripe:backfill-currency-connections --dry-run`, then the real run; `stripe:refresh-account-status`, then with `--apply`; check `/currencies`.
3. **Dynamic mode** (both flags `true`, `config:cache`):
   - Connect USD and GBP to two different test accounts.
   - Check `/payment-methods?currency=USD|GBP` returns different `stripeAccountId`s.
   - Run checkout in each currency.
   - In the Stripe dashboard, each payment must appear on the right account.
4. **Unsupported / unverified**: connect an account whose country does not support a currency (expect callback `422`). Make an account restricted and check that Stripe disappears from the storefront after `account.updated` or refresh-status.
5. **Display-only currency**: order is charged and recorded in the default currency; the selected currency is stored as the display currency.
6. **Dashboard manual orders (dynamic)**:
   - Card via Stripe.js with the currency context.
   - 3D Secure round trip.
   - Duplicate submission returns the existing order.
   - Declined card returns `402` with nothing saved.
   - Capture, then refund: both appear on the connected account.
7. **Webhooks**:
   - From the Stripe dashboard, refund (full and partial) and cancel an authorization; check payment and order statuses.
   - Resend an event from the Stripe dashboard: it must not change anything twice.
   - Send an event with a wrong signature: `400`.
8. **Disconnect / reconnect**:
   - Disconnect GBP: Stripe hidden for GBP. Refund an old GBP payment; it still uses the old account.
   - Reconnect GBP to another account: new payments use it, old ones keep theirs.
   - Revoke access from inside Stripe (Connected apps): the GBP connection closes automatically.
9. **Historical payments**: capture and refund a payment created before this release in legacy mode (platform), then again after dynamic mode is enabled. It must either succeed on the right account or fail with "Original Stripe account could not be resolved." (never silently use a different account).
10. **Test/live separation**: a live connection uses `pk_live_…`; a sandbox one `pk_test_…`; the environment picker must match the account's mode.
