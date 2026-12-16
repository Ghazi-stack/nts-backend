# Frontend Order & Payment API Integration

This document is for the storefront (frontend) team. It describes every checkout and order API the backend has today, how to call them and in what order, and what the backend guarantees. It was written from the code: routes in `routes/api.php`, the controllers, validation rules, services, feature tests and Postman collections, as of 2026-12-07, after the audit fixes.

- Only what is implemented is documented. Where the code behaves in a way a frontend would not expect, it is marked **⚠ Caveat**. [§9](#9-audit-findings-final-status) gives the final status (fixed / requires decision) of every finding from the first audit.
- Where something could not be determined from code, it says so.
- Companion docs, not repeated here:
  - `docs/stripe-dynamic-frontend-integration.md`: the Stripe dashboard settings, Connect onboarding and wallet setup.
  - `docs/currency-module-frontend-integration.md`: currency administration.


## 0. camelCase-only responses (2026-12-10) — breaking change

Responses no longer return a snake_case key **next to** its camelCase twin. Only the camelCase key is kept. Request keys are unchanged (both spellings are still accepted where they were), validation error keys are unchanged, and stored values (enum codes such as `flat_rate`, `FEDEX_GROUND`) are unchanged. Responses that only ever had snake_case keys (no twin) are unchanged.

Exceptions that keep their established response (snake_case keys with camelCase aliases): `GET|POST /web/checkout/get-shipping-rates`, `GET|POST /dashboard/checkout/get-shipping-rates`, `POST /web/cart/add/shipping-by-rate`, `GET /web/cart/get/shipping-by-rate`, `POST /web/checkout-form/save`.

| Endpoint / response | Removed snake_case keys (use the camelCase key) |
|---|---|
| `order-calculate` `data.matchedRate` | snake_case rate keys (`total_charge`, `method_id`, `method_type`, `service_type`, `display_name`, `transit_days`, `delivery_date`, `is_fedex`, …) |
| `cart/clear-all` / delete cart items | `deleted_items`, `deleted_count` |
| `checkout-form/get` (`data`). **Not** `POST checkout-form/save`, which keeps its established snake_case keys with camelCase aliases. | `store_id`, `user_id`, `session_id`, `quote_token`, `billing_form_data`, `shipping_form_data`, `created_at`, `updated_at` (the saved form JSON inside is returned as sent) |
| `place-order` success / replay / offline replay | `order_number`, `payment_intent_id`, `payment_status`, `capture_method` |
| `place-order` `requires_action` (200) | `payment_intent_client_secret`, `payment_intent_id`, `payment_status`, `order_number` |
| `place-order` card declined (402) | `decline_code` |
| Storefront order shape (`data[].payment`, order detail, saved quote) | `payment.payment_status` |
| Return request (`submit`, customer list) | `is_submit` |
| `customer-address/list` | `customer_addresses` and every snake_case item key (`store_id`, `first_name`, `address_line_1`, `address_type`, `is_default`, `created_at`, …) |
| `customers/my-orders` | `order_number`, `total_amount` |
| `order-items/order-items/{orderId}` items | `product_id` |
| `stripe/express-checkout/update-intent` | `payment_intent_id`, `amount_cents` |
| `register`, `customer/check-token` (`store`) | `legacy_store_id`, `store_hash`, `base_url`, `store_address`, `store_address_full`, `address_type`, `created_at`, `updated_at` |

Shipping amounts: `totalCharge` = `shippingCharge` + `handlingFee` and is the amount every flow charges. See the shipping module guide §3.2 for **Ship by weight or order total** (default shipping cost + matching range cost + handling fee).

## Contents

1. [Overview](#1-overview)
2. [Integration rules (read first)](#2-integration-rules-read-first)
3. [Calling sequences A–G](#3-calling-sequences)
4. [Stripe integration](#4-stripe-integration)
5. [Errors and how to handle them](#5-errors-and-how-to-handle-them)
6. [Reference tables](#6-reference-tables)
7. [Frontend implementation checklist](#7-frontend-implementation-checklist)
8. [Endpoint reference](#8-endpoint-reference)
   - 8.1 Store identification, customer accounts and addresses
   - 8.2 Cart, checkout form, currencies, payment methods, shipping, coupons
   - 8.3 Order calculation and order placement (incl. drafts/quotes)
   - 8.4 Stripe storefront endpoints and webhooks
   - 8.5 After the order: details, history, tracking
9. [Audit findings: final status](#9-audit-findings-final-status)

---

## 1. Overview

```mermaid
flowchart LR
  FE[Storefront<br/>browser] -- "X-Store-Hash<br/>X-Session-ID (guest)<br/>Bearer (customer)" --> API[/api/web/*]
  FE -- "Stripe.js<br/>(publishable key +<br/>connected account)" --> STRIPE[(Stripe)]
  API --> MW[ResolveStoreByHash +<br/>ConnectTenantDatabase]
  MW --> TENANT[(Tenant DB:<br/>carts, orders, payments,<br/>customers, coupons)]
  API -- "secret key +<br/>Stripe-Account" --> STRIPE
  STRIPE -- "webhooks" --> WH[/api/stripe/connect/webhook<br/>/api/stripe/webhook/{storeHash}/{env}/]
  WH --> TENANT
```

**The checkout in one paragraph.** The frontend builds a cart (guest: keyed by `X-Session-ID`; customer: keyed by the token's user). It loads currencies, payment methods and shipping rates for the selected currency and destination. It then calls `order-calculate` to get the **authoritative total**: `data.amount`, an integer in Stripe minor units of the charge currency. Finally `place-order` is called with the same cart, shipping choice, coupon and that `amount`. The server **re-prices everything** and rejects the order if the total differs by more than 1 minor unit. It takes the payment and creates the order. Payment is one of three things:
- a Stripe PaymentIntent (card / Apple Pay / Google Pay / Link via a `paymentMethodId`);
- a Stripe Checkout Session (`stripe-session`, then `place-order` with `checkoutSessionId`, or the webhook);
- an offline method (`paymentMethodCode`).

The response returns the public `order_number`, which is the only order id the frontend should keep.

---

## 2. Integration rules (read first)

### 2.1 Store identification
- Every `/api/web/*` request **must** send `X-Store-Hash: store-xxxxxxxxxxxx`. It is the only way the store is resolved: no query parameter or body field is accepted. Missing, malformed or unknown hashes, and stores whose tenant database is not ready, fail before any controller runs (400/404/503; see §8.1).
- Inside the backend the operational store id is `stores.legacy_store_id` (what `current_store_id()` returns). Central `stores.id` is a different number. **Never send either as a store selector.** Ids such as the `storeId` in `GET /payment-methods` are informational.
- Send `Accept: application/json` on every call. Every `api/*` error is rendered as JSON even without it (401, 404, 422), but the header keeps responses predictable.

### 2.2 Guest vs signed-in identity
| | Guest | Registered customer |
|---|---|---|
| Identity header | `X-Session-ID: <opaque id>` (generate once, persist in storage, send the **plain value** without quotes or spaces) | `Authorization: Bearer <token>` from `POST /api/customer-login` (or `register`) |
| Cart / checkout form keyed by | `X-Session-ID` | user id |
| `place-order` | `X-Session-ID` **required** (422 `errors.sessionId` otherwise) | `X-Session-ID` optional |
| Order linked to | the store's guest `customers` row for that email (one per email, never a registered account's customer), `orders.session_id` | the user's customer |
| Reading the order later | `GET /orders/order-detail?orderId=…` with the same `X-Session-ID`, or the billing email (guest orders only) | the customer's own token, plus `my-orders` lists. The email alone never opens a registered customer's order |

- Every endpoint normalizes `X-Session-ID` (trims spaces and surrounding quotes); rows saved earlier with quotes are still found. Still send the same plain string every time.
- After login, call `POST /api/web/cart/transfer` to move the guest cart to the account (§8.1).
- Login revokes the customer's earlier tokens, including the one issued at registration: one active session per customer. A self-service password change signs out the customer's other devices.

### 2.3 Public ids
- `orders.order_number` (string, may be zero-padded, e.g. `"0108"`) is the **public order id**. Store it, show it, and use it in URLs and order lookups.
- `orders.id` is internal and never needed for a placed order: `order-items/{orderId}` and `POST order-details` use the order number. Draft (quote) endpoints use the draft's id (`customer-discounts` `orderId`, `order-items/{id}?isDraft=1`, `show/{id}?isDraft=1`).
- An order has no `order_number` until payment is verified. Drafts (merchant quotes) are orders with `is_draft = 1` and no number yet.

### 2.4 Prices, totals and currency: the backend decides
- **The browser never sets a price.** Product prices, exchange rates, shipping cost, coupon discount, manual discount and the total are calculated on the server. Fields such as `shippingCost`, `discountAmount`, `manualDiscount`, `shippingMethod`, `shippingData` and `currency` are still accepted for compatibility but **ignored**. `selectedCurrency.exchangeRate` is optional and ignored: the server's rate is used (§8.3).
- `amount` in `place-order` / `stripe-session` is an **integer in Stripe minor units of the charge currency**: cents for USD, whole yen for JPY, thousandths for KWD/BHD; ISK and UGX are whole units ×100. Always copy it from the last `order-calculate` `data.amount` made with the **same** cart, currency, shipping method/service, destination and coupon. A difference of more than ±1 returns 422 `Amount mismatch. Order cannot be placed.` with `calculated` / `received`.
- **Charge currency vs display currency.**
  - A currency with `is_transactional = false` (not the default) is **display-only**: prices may be shown in it, but the order is charged and recorded in the store default currency.
  - `GET /payment-methods?currency=X` returns `chargeCurrency`. `order-calculate` returns `currency` (charge) and `displayCurrency`, plus `isDisplayOnlyCurrency`.
  - Initialise Stripe.js and show the "you will be charged" amount in the **charge** currency.
- Precision: line totals are rounded half-up to the currency's decimals. Card totals are rounded to `min(currency decimals, Stripe exponent)`. Show `amountDecimal` / `displayAmountDecimal` from `order-calculate`; do not recompute.

### 2.5 Shipping
- Get rates from `GET|POST /api/web/checkout/get-shipping-rates` and keep the chosen rate's `method_id` and `service_type`. `place-order` re-quotes shipping on the server and matches `method_id` (+ `service_type`) for the given `destination`.
- Single address: send `methodId`/`method_id`, `serviceType`/`service_type` and `destination: { countryCode|country_code, state, city, postalCode|postal_code }` (both spellings accepted in `order-calculate` and `place-order`, single and multi-address). Without a method **and** a destination, the call fails with 422 `A valid server-quoted shipping method and destination are required.`
- Multi-address: each `destinations[]` entry carries its own address, `methodId`, `serviceType`, `destination` and `products`.
- When `currency` is omitted, `get-shipping-rates` uses the store default currency (USD only if the store has none). The storefront rates keep their snake_case keys with camelCase aliases (`total_charge`/`totalCharge`, `method_id`/`methodId`, `service_type`/`serviceType`).
- The shipping rate saved with `cart/add/shipping-by-rate` only restores the UI. Checkout never reads it; place-order deletes it for the cart it checked out.

### 2.6 Payment method selection
- Build the payment UI only from `GET /api/web/payment-methods?currency=<selected>&country=<ISO2>`.
- **Offline method:** send `paymentMethodCode` = the item's `methodCode` (`bank_deposit`, `cash_on_delivery`, `check`, `money_order`, `pay_in_store`) and a display label in `paymentMethod`. No `paymentMethodId`. The label alone never makes a method offline.
- **Stripe card / wallet / Link (PaymentIntent flow):** send `paymentMethodId` (`pm_…`, created by Stripe.js on the **same account context** as the `stripe` item: `publishableKey` + `stripeAccountId`), `paymentMethod` label, and optionally `paymentMethodCode: "stripe"`.
- **Stripe Checkout Session flow:** `paymentMethodId: ""` and a Stripe `paymentMethodCode`, sent to `stripe-session` first (§3.D).
- Show Apple Pay / Google Pay / Link only when `paymentOptions.applePay|googlePay|link` is `true`. `paymentOptionReasons` says why one is off (§4.4).

### 2.7 Idempotency and duplicate prevention
- Send `Idempotency-Key: <uuid>` on `place-order`. Generate **one per checkout attempt**. Reuse it for network retries and for the 3D Secure resubmission. Generate a new one when the shopper changes the cart or payment method.
- A replay of an already-recorded Stripe payment returns **200** `"Order already placed successfully."` with the same `order_number` and creates no second order. Someone else's replay returns 409.
- **Offline orders are idempotent.** With an `Idempotency-Key` (or `checkout_id`), a retry returns the same order (200 "Order already placed successfully."); the same key with a different checkout → 409 `idempotency_key_reused`; a retry while the first is still running → 409 `checkout_in_progress` (retry shortly). Without a key, an identical checkout from the same shopper within 120 seconds returns the first order. Still disable the submit button while waiting.
- Checkout Session completion is idempotent by `checkoutSessionId` (the browser and the webhook never create two orders).
- `express-checkout/create-intent` uses the `Idempotency-Key` header if present, otherwise a random key (every retry makes a new intent; send the header).
- A concurrent `place-order` with the same Stripe idempotency key → 409 `reason: checkout_in_progress`. Retry the same request after a moment.

### 2.8 Response shapes are not uniform
- Controllers answer `{ "status": true|false, "message": …, "data": … }`. Store middleware answers `{ "success": false, "message": … }`. Laravel validation answers `{ "message": …, "errors": { field: [..] } }`.
- `place-order` returns camelCase top-level keys (`orderNumber`, `orderNumbers`, `paymentIntentId`, `paymentStatus`, `captureMethod`) and `requiresAction` (boolean), with a **camelCase** `data[]` (storefront order shape). The snake_case twins (`order_number`, `payment_intent_id`, `payment_status`, `capture_method`) were removed (§0). Branch on `requiresAction`; the legacy `status` is still the string `"requires_action"` in that case.
- Validation failures are 422 with field `errors` on every checkout endpoint (no more 500).
- Older endpoints still return snake_case keys; camelCase twins were added next to them (§9, #30). Prefer the camelCase keys shown in §8.

---

## 3. Calling sequences

Common prefix for every flow (not repeated in the diagrams):
1. `GET /api/web/currencies` (or `currencies/default`, `currencies/for-country?country=XX`) → selected currency.
2. Cart: `cart/add-cart` or `add-by-sku`, `cart/list`, `update/{id}`, `delete/{id}`.
3. Optional: `checkout-form/save` / `get` to persist the form across reloads.

### A. Guest checkout (card, PaymentIntent)

```mermaid
sequenceDiagram
  autonumber
  participant B as Browser
  participant API as Backend /api/web
  participant S as Stripe
  Note over B: X-Session-ID generated once and stored
  B->>API: GET /payment-methods?currency=EUR&country=DE
  API-->>B: chargeCurrency, stripe item {publishableKey, stripeAccountId, paymentOptions}
  B->>API: POST /checkout/get-shipping-rates {currency, destination, products}
  API-->>B: rates [{methodId, serviceType, totalCharge, ...}]
  B->>API: POST /orders/order-calculate {products, methodId, serviceType, destination, selectedCurrency, coupon?}
  API-->>B: data.amount (minor units), items, shippingCost, coupon
  B->>S: stripe.createPaymentMethod (Stripe.js, same account)
  S-->>B: pm_...
  B->>API: POST /orders/place-order (Idempotency-Key, X-Session-ID) {paymentMethodId, amount, ...}
  alt success
    API->>S: PaymentIntent create+confirm (server total)
    API-->>B: 200 {status:true, order_number, data:[order]}
    B->>B: clear local cart state, go to /order/{order_number}
  else 3D Secure
    API-->>B: 200 {requiresAction:true, nextAction{type, clientSecret, resubmitWith{paymentIntentId}}, + legacy keys}
    Note over B,S: continue with flow C
  else amount changed
    API-->>B: 422 Amount mismatch {calculated, received}
    B->>API: re-run order-calculate, show new total, shopper confirms
  else declined
    API-->>B: 402 {reason:"payment_declined", error, code, declineCode}
    B->>B: show error, new PaymentMethod, new Idempotency-Key
  end
```
- On a page **refresh** before the response: if a response never arrived, resend the **same** payload with the **same** `Idempotency-Key`. A recorded payment comes back as "Order already placed successfully." If the key was lost, look up the order with `GET /orders/order-detail` (guest: `X-Session-ID` + `orderId`) only if you have the number. Otherwise the shopper must contact the store; do not charge again blindly.
- **Cancel**: before `place-order` nothing exists server-side. After `requires_action` nothing is saved either (no order, no stock), so abandoning is safe.
- After success the server clears the guest cart, shipping selection and checkout form for that `X-Session-ID`.

### B. Registered customer checkout

```mermaid
sequenceDiagram
  autonumber
  participant B as Browser
  participant API as Backend
  participant S as Stripe
  B->>API: POST /api/customer-login {email, password}
  API-->>B: token
  B->>API: POST /api/web/cart/transfer (Bearer + X-Session-ID)
  API-->>B: guest cart merged into account cart
  B->>API: GET /api/web/customer-address/list (Bearer)
  B->>API: GET /api/web/stripe/saved-payment-methods?currency=… (Bearer, when savedCardsEnabled)
  B->>API: POST /orders/order-calculate (Bearer)
  API-->>B: data.amount
  B->>S: createPaymentMethod (or pick a saved pm_)
  B->>API: POST /orders/place-order (Bearer, Idempotency-Key) {paymentMethodId, amount, savePaymentMethod?}
  API-->>B: 200 {status:true, order_number}
  B->>API: GET /orders/my-orders-list (Bearer)
```
- `savePaymentMethod: true` is allowed only when signed in **and** the stripe item's `savedCardsEnabled` is true; otherwise 422.
- A Stripe Customer is created for the shopper only when they save a card or the store has `createCustomerOnPaymentAttempt` on. Registration and login never create one.
- After success the server clears the account's cart (or the draft cart, see G) and checkout form.

### C. Stripe PaymentIntent with 3D Secure / failure handling

```mermaid
sequenceDiagram
  autonumber
  participant B as Browser
  participant API as Backend
  participant S as Stripe
  B->>API: POST /orders/place-order (key K) {paymentMethodId: pm_1, amount}
  API->>S: create PaymentIntent (confirm, manual confirmation)
  S-->>API: requires_action
  API-->>B: 200 {requiresAction:true, paymentIntentId: pi_1, paymentIntentClientSecret, nextAction}
  Note over API: nothing saved: no order, no stock change
  B->>S: stripe.handleCardAction(client_secret) (same Stripe instance)
  alt authenticated
    S-->>B: ok
    B->>API: POST /orders/place-order (same key K) {same payload + paymentIntentId: pi_1}
    API->>S: retrieve pi_1, check amount/currency/pm/store; confirm if needed
    API-->>B: 200 {status:true, order_number}
  else shopper fails/cancels 3DS
    S-->>B: error
    B->>B: show error; new PaymentMethod, new Idempotency-Key, new attempt
  end
```
- If the cart or total changed between the two calls, the resubmission fails with 422 `This payment does not match the current checkout. Start the payment again.`
- `Payment verification failed.` (422, with `payment_status`/`expected_status`) means Stripe ended in an unexpected state. The server has already released the intent. Start a fresh attempt.
- Capture: with `transactionType = authorize_capture` the payment is captured immediately (`payment_status: succeeded`); with `authorize_only` it is only authorized (`requires_capture`) and the merchant captures it later in the dashboard. Either way the order is created `Awaiting Payment` (only the dashboard's `manual_payment` creates an order `Awaiting Fulfillment`); the `payment_intent.succeeded` webhook and the dashboard capture move it on. The frontend does nothing differently, but it should not tell the shopper "paid" from the order `status` alone.

### D. Stripe Checkout Session (Checkout Elements, `ui_mode: custom` / `elements`)

Enabled in the frontend by `NEXT_PUBLIC_STRIPE_CHECKOUT_SESSIONS` (frontend flag, not read by the backend).

```mermaid
sequenceDiagram
  autonumber
  participant B as Browser
  participant API as Backend
  participant S as Stripe
  participant WH as Webhook
  B->>API: POST /orders/order-calculate
  API-->>B: data.amount
  B->>API: POST /checkout/stripe-session {place-order payload, paymentMethodId:"", paymentMethodCode:"stripe", amount, currency, stripeCurrency}
  API->>S: create Checkout Session (server total, line items, return_url = storefront/checkout/complete?session_id=...)
  API-->>B: 200 {clientSecret, sessionId}
  Note over B: persist sessionId (sessionStorage)
  B->>S: stripe.initCheckout({clientSecret}); checkout.updateEmail(email); checkout.confirm()
  alt confirm resolves in page
    B->>API: POST /orders/place-order {checkoutSessionId, email}
  else redirect method
    S-->>B: redirect to /checkout/complete?session_id=cs_...
    B->>API: POST /orders/place-order {checkoutSessionId, email}
  end
  par webhook (may arrive first)
    S->>WH: checkout.session.completed / async_payment_succeeded
    WH->>API: create order from stored payload (same lock)
  end
  alt order created / already existed
    API-->>B: 200 {status:true, order_number}
  else still processing
    API-->>B: 409 {reason:"awaiting_payment"} or 503
    loop until orderCreated
      B->>API: GET /checkout/stripe-session/{sessionId} (X-Session-ID or ?email=)
      API-->>B: {paid, orderCreated, orderNumber, checkoutStatus}
    end
  end
```
- **Return page `/checkout/complete`** must exist. It reads `session_id`, then calls `place-order` with `checkoutSessionId` (guests also send the checkout `email`) and polls the status endpoint if needed.
- **Refresh / return later:** completion is idempotent. Calling it again returns the same `order_number`.
- **Do not pay again** after 409 `awaiting_payment` or 503 "The payment could not be confirmed with Stripe…". The webhook creates the order when Stripe confirms.
- **Cancel / abandon:** nothing is written until payment. The session simply expires. Each `stripe-session` call creates a new session: after any cart change, create a new one; never reuse an old `clientSecret`.
- **Rejected after payment:** if the paid checkout can no longer be fulfilled (stock, coupon limit, price change), the backend marks it failed and **releases the payment** (cancel or refund). The shopper sees a 4xx message. For `amount_mismatch` the payment is released once when Stripe proves it belongs to this checkout; `session_mismatch` or unproven ownership goes to manual review and is never refunded automatically. The 422 and the status endpoint carry `paymentReleaseStatus` (`refunded`, `canceled`, `manual_review`, or a retrying state).
- `returnUrl` cannot be sent: the server builds it from the store's frontend URL.

### E. Offline payment (bank deposit, COD, check, money order, pay in store)

```mermaid
sequenceDiagram
  autonumber
  participant B as Browser
  participant API as Backend
  B->>API: GET /payment-methods?currency=…
  API-->>B: offline items {methodCode, paymentInstructions}
  B->>API: POST /orders/order-calculate
  API-->>B: data.amount
  B->>API: POST /orders/place-order (Idempotency-Key) {paymentMethodCode:"cash_on_delivery", paymentMethod:"Cash on delivery", amount, ...} (no paymentMethodId)
  API-->>B: 200 {status:true, order_number, payment_intent_id:null, data:[{status:"Awaiting Payment"}]}
  B->>B: show paymentInstructions + order_number
```
- Stripe is never called, and offline checkout works even with no Stripe configuration.
- The placed order's status is `Awaiting Payment` (only the dashboard's `manual_payment` creates an order `Awaiting Fulfillment`). Its `billingInformation.paymentMethod` is the store's configured name of the method (`store_payment_methods.display_name`, else the catalog name), not the code. Orders saved earlier with a code (`bank_deposit`, `check`, ...) are also returned with the name.
- The method must be offered for the **charge** currency, otherwise 422 `The selected payment method is not available for this store or currency.`
- Idempotent: send an `Idempotency-Key` and reuse it on retries (§2.7).

### F. Multi-address checkout

```mermaid
sequenceDiagram
  autonumber
  participant B as Browser
  participant API as Backend
  participant S as Stripe
  loop each destination
    B->>API: POST /checkout/get-shipping-rates {destination, products of that address}
    API-->>B: rates
  end
  B->>API: POST /orders/order-calculate {isMultiAddress:true, destinations:[{methodId, serviceType, destination, products}, ...]}
  API-->>B: data.amount (whole checkout)
  B->>API: POST /orders/place-order {isMultiAddress:true, email, destinations:[{firstName,lastName,addressLine1,city,state,zip,country, methodId, destination, products}], amount, paymentMethodId|paymentMethodCode}
  API->>S: one PaymentIntent for the whole total
  API-->>B: 200 {order_number (first order), data:[one order per destination]}
```
- Each destination creates its own order, and `data[]` has one entry per destination. Keep all `data[].orderNumber`.
- Coupons must be valid for **every** destination's address.
- No Stripe `shipping` contact is sent for multi-address payments.
- Each order's `total_amount` is its own share: its lines and shipping minus its share of the coupon/manual discount (split in proportion to each destination's lines + shipping). The orders add up to the single charge, and `payments.amount` is the charge.
- `order-calculate` and `place-order` read the same destination fields, so both quote the same total. On `Amount mismatch`, re-calculate and show the new total.

### G. Draft order / merchant quote

```mermaid
sequenceDiagram
  autonumber
  participant M as Merchant dashboard
  participant B as Browser
  participant API as Backend
  M->>B: quote link .../?quoteToken=<token> (email)
  B->>API: POST /api/customer-login (the quote's customer)
  B->>API: POST /api/web/cart/load-saved-quote {quoteToken} (Bearer)
  API-->>B: draft cart becomes current cart context
  B->>API: GET /api/web/cart/list (Bearer) → draft lines
  B->>API: POST /orders/order-calculate (Bearer) → total incl. draft manual discount
  B->>API: POST /orders/place-order (Bearer) — no draft id in body
  API-->>B: 200 {order_number} (draft converted in place)
```
- The draft is chosen **only** by the server-side cart context. No draft id, quote token or discount goes in `order-calculate`/`place-order`.
- **Staff-set item prices in a draft** (dashboard "Manually set the price", saved in `order_cart_item_products`): while the shopper's draft is the current cart context, the storefront `order-calculate` and `place-order` price those products at the draft price (converted from the draft's currency to the checkout currency, like its manual discount); the order items keep that price. Other products use the catalog price. A `price` sent by the storefront is never read.
- **The draft's shipping is kept** (BigCommerce-style quote): while the shopper's draft is the current cart context, the cart's products and quantities equal the draft cart, and the request sends either no `method_id` or the draft's own method id, the storefront `order-calculate` and `place-order` use the draft's shipping cost (converted from the draft's currency like its prices). No new carrier quote is made, so custom shipping set by staff also works. `place-order` then needs no `method_id`/`destination`. If the shopper changes the cart or picks another method, shipping is quoted as usual. Show the draft amounts from the `order-calculate` response (`items[].convertedPrice`, `items[].lineTotal`, `shippingCost`, `manualDiscount`, `amountDecimal`); do not multiply them by the exchange rate again. Send the shopper's Bearer token on every call after `load-saved-quote`.
- The draft's manual discount is applied by the server. The browser's `manualDiscount` is ignored.
- **Dashboard order creation (staff):** the dashboard uses its own `POST /api/dashboard/orders/order-calculate` with its dashboard Bearer token (same calculation as the storefront endpoint; `web/orders/order-calculate` has no dashboard mode). Before the draft exists, the manual discount lives in a server-side **manual discount session** (`manualDiscount` starts it, `sessionToken` recalculates with it, both together update it); an existing draft is recalculated with `orderId`. It also accepts staff-set item prices (`products[].price`, "Customize > Manually set the price"). See "Dashboard endpoint" under `POST /orders/order-calculate`.
- **Delete a draft (staff):** `DELETE /api/dashboard/orders/drafts/{id}` (dashboard token, `X-Store-Hash`, permission `add_order`). `{id}` is the draft's `id` from `list-drafts`. Only drafts of this store: a placed order (or a wrong id) returns 404 `Draft order not found.`. The draft is soft deleted and its quote is closed: its draft cart rows, saved checkout form and shipping selection, its pending coupon reservation, and the cart context of any shopper still on it (they go back to their normal cart). Response 200: `{ "status": true, "message": "Draft order deleted.", "data": { "id": 3021 } }`.
- `order-calculate` quotes only the selected shipping method and FedEx service, and returns a `Server-Timing` header with per-stage durations (shown in the browser's network panel).
- `DELETE /api/web/orders/draft-orders/{id}` lets the shopper discard a draft (§8.3).
- Errors: 401 `Current draft context is invalid or expired.`, 403 `Draft context does not belong to the authenticated user.`, 404 `Draft order not found.` / `Draft cart is empty.` (the context is reset to the normal cart; reload it).

---

## 4. Stripe integration

### 4.1 Account modes
| | Platform mode | Connect (dynamic settings on) |
|---|---|---|
| Who owns the charge | Platform account | The store's connected account **for the charge currency** (direct charges) |
| Stripe.js init | `Stripe(publishableKey)` | `Stripe(publishableKey, { stripeAccount: stripeAccountId })` |
| Values come from | the `stripe` item of `GET /payment-methods` (`publishableKey`, `stripeAccountId`, `stripeAccountMode`, `stripeEnvironment`, `stripeCurrency`) | same |
| If the account is unusable | — | Stripe is **not listed** / 422 `Stripe is not connected and enabled for this currency.`. There is never a silent fallback to the platform account. |

- **Sandbox vs live**: `stripeEnvironment` (`sandbox`/`live`) and the key prefix (`pk_test_`/`pk_live_`). Never hard-code keys in the frontend; always use the values the API returns for the current currency.
- A PaymentMethod made with a different key or account is rejected: 422 `The selected payment method is not available on this currency’s connected Stripe account…`. When the shopper switches currency, reload payment methods and re-initialise Stripe.js.

### 4.2 Frontend vs backend responsibilities
| Frontend | Backend |
|---|---|
| Load the payment-methods list and initialise Stripe.js with the returned key and account | Resolve the account, key, environment and allowed method types per currency |
| Render Payment Element / Card Element / Express Checkout Element only with the options returned | Decide wallet/Link eligibility (`paymentOptions`, `paymentOptionReasons`) |
| Create the PaymentMethod (`pm_…`) or run the Checkout Session UI | Create, confirm and verify the PaymentIntent or Checkout Session **for the server total** |
| Run `handleCardAction` on `requires_action`, then resubmit | Check the 3DS resubmission matches the checkout; confirm; record the order |
| Send `Idempotency-Key` | Scope Stripe idempotency keys per shopper |
| Show the order number and the shopper-safe error messages | Set the Stripe description `Order # <number> for <billing email>`, the minimal metadata, shipping and itemized summary |
| Never call capture, refund or dashboard endpoints | Capture, refund and webhooks (dashboard / Stripe only) |
| Never put secrets in the browser | Hold the secret keys; never return them |

### 4.3 Supported payment flows
1. **PaymentIntent** through `place-order` with `paymentMethodId` (flows A–C). It is confirmed server-side, `confirmation_method: manual`.
2. **Checkout Session** through `POST /checkout/stripe-session`, then completion (flow D).
3. **Express checkout** (`stripe/express-checkout/create-intent|update-intent`): the intent is priced like `place-order` (store default currency, converted prices). Complete it with `place-order` sending `paymentIntentId` + `paymentMethodId` (the intent's PaymentMethod); that creates the order. If the checkout no longer matches the intent, the held payment is released (422 `reason: express_payment_released`). ⚠ An express payment that never reaches `place-order` is not released automatically, and coupons are not priced by express checkout: prefer flow A when a coupon is applied. See §8.4.

### 4.4 Payment method availability, Apple Pay, Google Pay, Link
- `paymentOptions` on the `stripe` item: `card`, `applePay`, `googlePay`, `link`, `adaptivePricing`. `paymentOptionReasons` gives the reason for each that is off.
- Pass them through to Stripe Elements, e.g. `wallets: { applePay: paymentOptions.applePay ? 'auto' : 'never', googlePay: paymentOptions.googlePay ? 'auto' : 'never' }`. Never show a wallet that is `false`.
- Wallets are `true` only when:
  - the wallet is switched on;
  - the connected account can take card payments;
  - the storefront domain is registered as a Payment Method Domain **on that connected account** and Stripe reports the wallet active there;
  - it is available in the Payment Method Configuration (if used).
  The device and browser still decide at runtime (Apple Pay needs Safari and a card in Wallet).
- Reasons include `wallet_disabled_in_settings`, `storefront_domain_missing`, `wallet_eligibility_unverified`, `account_unverified`, `card_payments_inactive`, `payment_method_domain_not_registered`, `payment_method_domain_disabled`, `payment_method_domain_inactive`, `disabled_in_payment_method_configuration`, `wallet_provider_disabled`, `dynamic_settings_disabled`. Card, Link and Adaptive Pricing have their own rules and reasons (`card_disabled_in_settings`, `link_capability_unverified`, `link_capability_inactive`, `adaptive_pricing_disabled`, `requires_authorize_capture`, `charges_disabled`, …). Full tables: `docs/stripe-dynamic-frontend-integration.md` §D.1.2 and §D.1.2a. The backend re-checks every option with Stripe automatically after the response; the frontend never calls a refresh.
- **Domain registration and Apple Pay domain verification are dashboard/merchant tasks** (`POST /api/dashboard/stripe/connect/wallet-domain`, plus hosting Apple's verification file on the storefront domain). The storefront never calls them. The storefront only has to be served from the registered domain (`stores.base_url`) and serve the verification file if the merchant uses Apple Pay.
- Wallet payments ride on the `card` payment method type, so `place-order` handles them like cards.

### 4.5 Customers, billing and shipping details
- Guests: a Stripe Customer is created only if the store enables `createCustomerOnPaymentAttempt`, described by the checkout name, email and phone.
- Signed-in shoppers: a Customer is created only when saving a card or with `createCustomerOnPaymentAttempt`. It is described by the account's name, email and phone and reused afterwards. Saved cards: `GET/DELETE /api/web/stripe/saved-payment-methods`.
- Billing details: let the Payment Element collect them, or pass them to `createPaymentMethod`. The backend reads the card's billing details back for `billingAddress` / saved billing address.
- Shipping: the backend sends the single-address shipping name, phone and address to Stripe itself. The frontend does not.

### 4.6 What Stripe shows for each payment (backend-set)
- Description `Order # <order_number> for <billing email>`, set after the order is numbered.
- Metadata (direct PaymentIntents): `store_id`, `currency`, `customer_id`, and `order_number` once the order exists (express also `checkout_type`). Checkout Sessions: `storeId`, `pendingCheckoutId`.
- Itemized summary: PaymentIntent `amount_details` (products, shipping, discount), or Checkout Session lines (products + `Shipping`). Sent only when the lines add up exactly to the charge.

### 4.7 Webhooks, polling and recovery
- Webhooks (`POST /api/stripe/connect/webhook`, `POST /api/stripe/webhook/{storeHash}/{environment}`) are **Stripe → backend only**. They complete paid Checkout Sessions and record payment state.
- The frontend's recovery tools:
  - the same `Idempotency-Key` replay (PaymentIntent flow);
  - `place-order` with `checkoutSessionId` (idempotent);
  - polling `GET /checkout/stripe-session/{sessionId}` until `orderCreated` (Checkout Session flow). Poll every few seconds with a cap; the route is throttled to 60/min.
- On a failure **after** an intent was created but before the order committed, the backend releases (cancels or refunds) the intent. The shopper is not charged for an order that does not exist.

---

## 5. Errors and how to handle them

### 5.1 Error body shapes
| Source | Shape | Example |
|---|---|---|
| Store middleware | `{ "success": false, "message": "…" }` | 503 `Tenant database is not available.` |
| Validation | `{ "status": false, "message": "…", "errors": { "field": ["…"] } }` (Laravel's `{message, errors}` on account endpoints) | 422 `place-order` without `X-Session-ID` → `errors.sessionId` |
| Controller | `{ "status": false, "message": "…", …extra }` | 422 `{ "status": false, "message": "Amount mismatch. Order cannot be placed.", "calculated": 2600, "received": 2500 }` |
| Uncaught exception | JSON 500 with a generic message (no internal details) | |

### 5.2 Key checkout errors
| HTTP | Message | Meaning / what to do |
|---|---|---|
| 422 | `Amount mismatch. Order cannot be placed.` (+`calculated`, `received`) | Prices, shipping or coupon changed. Re-run `order-calculate`, show the new total, re-confirm. |
| 422 | `Insufficient stock for <name>.` (+`productId`) | Reduce the quantity or remove the item. |
| 422 | `The selected shipping method is not available for this destination.` | Re-fetch shipping rates. |
| 422 | `A valid server-quoted shipping method and destination are required.` | Send `methodId` + `destination`. |
| 404 / 422 | `Invalid coupon` / coupon calculator message / `This coupon has reached its usage limit.` / `You have already used this coupon.` | Remove the coupon and recalculate. |
| 200 | `requiresAction: true` (legacy `status: "requires_action"`) | Run 3DS (flow C) with `nextAction.clientSecret`, then resubmit with `nextAction.resubmitWith.paymentIntentId`. |
| 402 | `Order creation failed`, `reason: "payment_declined"`, `error: "Your card was declined."`, `code`, `declineCode` | Show `error`, ask for another card, new `Idempotency-Key`. |
| 422 | `Payment verification failed.` (+`payment_status`, `expected_status`) | Start a new attempt. The previous intent is released. |
| 422 | `This payment does not match the current checkout. Start the payment again.` | The 3DS resubmission doesn't match. Start over. |
| 422 | same message, plus `reason: "express_payment_released"`, `paymentReleased: true` | An express-checkout intent no longer matches the checkout; its authorization was canceled (or charge refunded) once. Ask the shopper to pay again. |
| 422 | `The selected payment method is not available on this currency’s connected Stripe account. …` | Stripe.js was initialised on the wrong key/account. Reload payment methods. |
| 422 | `Saving cards is available only to signed-in customers when the store enables saved cards.` | Hide the "save card" option. |
| 422 | `This currency is display-only. Select a transactional currency to check out.` / `currency XXX does not match the charge currency YYY. …` (+`chargeCurrency`) | Use the charge currency from payment-methods. |
| 409 | `This payment was already used for another order.` | Idempotency key or payment reused by someone else. New attempt. |
| 409 | `The payment for this checkout is not complete yet.` (`reason: awaiting_payment`) | Do not pay again. Poll the session status. |
| 409 | `reason: "checkout_in_progress"` | The same checkout is still being processed. Retry the same request after a moment. |
| 409 | `reason: "idempotency_key_reused"` | The `Idempotency-Key` was used for a different offline checkout. Generate a new key. |
| 503 | `The payment could not be confirmed with Stripe. Do not pay again; …` | Same: poll. |
| 422 | `errors: { field: [...] }` | Body validation failed (`place-order`, `stripe-session`, `order-calculate`). Show the field errors. |
| 500 | `Order creation failed` + `error: "An unexpected error occurred. …"` | Unexpected server error. Nothing was charged without an order (intents are released). Retry with the same key. |

All errors for every endpoint are listed in its own section in §8.

---

## 6. Reference tables

### 6.1 Endpoint summary (storefront)
All paths are under `/api`. **G** = guest allowed, **B** = Bearer required, **O** = optional Bearer. All `/api/web/*` need `X-Store-Hash`.

| # | Method | Path | Auth | Purpose |
|---|---|---|---|---|
| 1 | POST | `/user/register` | G | Create a customer account |
| 2 | POST | `/customer-login` | G | Customer token |
| 3 | POST | `/web/customer/check-token` | G (checks the token itself) | Validate token |
| 4 | POST | `/web/customer/logout` | B | Logout |
| 5 | POST | `/user/logout` | B | Logout (duplicate) |
| 6 | POST | `/user/forgot-password` | G | Reset email |
| 7 | POST | `/user/reset-password` | G | Reset password |
| 8 | GET | `/web/customer-profile` | B | Profile |
| 9 | POST | `/web/customers/account-settings` | B | Update account |
| 10 | PUT | `/web/customers/update-customer/{id}` | B | Update customer |
| 11 | GET | `/web/customers/my-addresses` | B | Addresses (legacy shape) |
| 12 | GET | `/web/customer-address/list` | B | Address book |
| 13 | POST | `/web/customer-address/store` | B | Add address |
| 14 | PUT | `/web/customer-address/update/{id}` | B | Update address |
| 15 | DELETE | `/web/customer-address/delete/{id}` | B | Delete address |
| 16 | POST | `/web/cart/transfer` | B | Guest cart → account |
| 17 | GET | `/web/cart/list` | G/O | Cart |
| 18 | POST | `/web/cart/add-cart` | G/O | Add item |
| 19 | POST | `/web/cart/add-by-sku` | G/O | Add by SKU |
| 20 | PUT | `/web/cart/update/{id}` | G/O | Change quantity |
| 21 | DELETE | `/web/cart/delete/{id}` | G/O | Remove item |
| 22 | DELETE | `/web/cart/clear-all` | G/O | Empty cart |
| 23 | POST | `/web/cart/add/shipping-by-rate` | G/O | Save the UI shipping choice |
| 24 | GET | `/web/cart/get/shipping-by-rate` | G/O | Read the saved choice |
| 25 | DELETE | `/web/cart/remove-shipping-rate` | G/O | Clear the saved choice |
| 26 | GET | `/web/checkout-form/get` | G/O | Load the form draft |
| 27 | POST | `/web/checkout-form/save` | G/O | Save the form draft |
| 28 | GET | `/web/currencies` | G | Currencies |
| 29 | GET | `/web/currencies/default` | G | Default currency |
| 30 | GET | `/web/currencies/for-country` | G | Currency for country |
| 31 | GET | `/web/currencies/convert` | G | Display conversion |
| 32 | GET | `/web/payment-methods` | G | Checkout payment methods + Stripe context |
| 33 | GET/POST | `/web/checkout/get-shipping-rates` | G/O | Shipping quotes |
| 34 | GET | `/web/coupons/get-couponcode` | G/O | Check a coupon (read-only) |
| 34a | POST | `/web/coupons/apply-couponcode` | G/O | Apply a coupon (records the pending coupon) |
| 35 | GET | `/web/customer-discounts` | O | Customer discounts |
| 35a | GET / DELETE | `/web/coupons/my-coupon-usage[/{id}]` | G/O | Coupon usage (not detailed; see §8.2) |
| 36 | POST | `/web/orders/order-calculate` | G/O | Authoritative total |
| 37 | POST | `/web/orders/place-order` | G/O | Pay and create order / complete Checkout Session |
| 38 | POST | `/web/cart/load-saved-quote` | B | Load a merchant quote |
| 39 | DELETE | `/web/orders/draft-orders/{id}` | B | Discard a draft |
| 40 | POST | `/web/checkout/stripe-session` | G/O | Create a Checkout Session |
| 41 | GET | `/web/checkout/stripe-session/{sessionId}` | G/O | Checkout Session status |
| 42 | POST | `/web/stripe/express-checkout/create-intent` | G/O | Express intent (complete with `place-order`) |
| 43 | POST | `/web/stripe/express-checkout/update-intent` | G/O | Re-price an express intent |
| 44 | GET | `/web/stripe/saved-payment-methods` | B | Saved cards |
| 45 | DELETE | `/web/stripe/saved-payment-methods/{paymentMethodId}` | B | Remove saved card |
| 46 | GET | `/web/orders/order-detail` | G/O | One order by `orderId` (= order number) |
| 47 | POST | `/web/orders/order-details` | B | Legacy order details |
| 48 | GET | `/web/orders/show/{id}` | B | Order or draft |
| 49 | GET | `/web/orders/my-orders` | B | Orders |
| 50 | GET | `/web/orders/my-orders-list` | B (checked in controller, own 401) | Orders (paged list) |
| 51 | GET | `/web/customers/my-orders` | B | Orders (customer view) |
| 52 | GET | `/web/order-items/order-items/{orderId}` | B | Items by order number (`?isDraft=1`: draft id) |
| 53 | POST | `/web/orders/track-order` | G | Tracking |
| 54 | GET | `/web/shipments` | B | Shipments |
| 55–58 | GET/POST | `/web/orders/customer/invoices/{ids}`, `/web/orders/add-notes/{orderId}`, `/web/orders/return-order`, `/web/orders/customer-return-requests` | B | Invoices, notes, returns (brief) |
| — | POST | `/stripe/connect/webhook`, `/stripe/webhook/{storeHash}/{environment}` | Stripe | Webhooks (backend only) |

The exact auth for each route is in its section in §8. Where this table and §8 differ, §8 wins.

**New key `shippingCostAfterDiscount`** (storefront order endpoints, rows 46–49, the place-order response, and every dashboard response built with `OrderResource`: order list, order detail, customer orders, search). The shipping after a `shipping_discount` / `free_shipping` coupon (`"0.000000"` with free shipping); without a shipping coupon it equals `shippingCost`. Example, order with $55 shipping and a $10 shipping coupon: `shippingCost` `"55.000000"` (unchanged), `shippingCostAfterDiscount` `"45.000000"`. `shippingCost`, `discountAmount` and `totalAmount` are unchanged. Drafts (quotes) return their stored shipping in it. Order emails and the invoice PDF add a "Shipping After Discount" line only for a shipping coupon; custom email templates can use `order.shipping_after_discount`.

**New key `couponType`** (the same responses, and order-calculate): the applied coupon's discount type, the value of the coupon's radio button (`per_item_discount`, `percentage_discount`, `per_total_discount`, `shipping_discount`, `free_shipping`); `null` without a coupon. For placed orders it is the type recorded when the order was placed, else the coupon's current type (`null` when the coupon no longer exists). In order-calculate it equals `coupon.discountType`.

### 6.2 Headers
| Header | When | Notes |
|---|---|---|
| `X-Store-Hash` | every `/api/web/*` call | `store-` + 12 lowercase alphanumerics |
| `X-Session-ID` | guests: cart, checkout form, shipping, `place-order`, `stripe-session`, order lookup | Stable opaque string, no spaces or quotes, ≤255 |
| `Authorization: Bearer <token>` | signed-in customers | From `customer-login` / `register` |
| `Idempotency-Key` | `place-order` (Stripe), `express-checkout/create-intent` | One per checkout attempt; reuse on retry and 3DS |
| `Accept: application/json` | always | Avoids HTML/redirect error responses |
| `Content-Type: application/json` | requests with a body | |

### 6.3 Frontend environment variables
| Variable | Used for |
|---|---|
| `NEXT_PUBLIC_STRIPE_CHECKOUT_SESSIONS` | Frontend switch between flow D (Checkout Session) and flow A (PaymentIntent). The backend does not read it. |
| API base URL / store hash | Defined by the frontend project; not determined from backend code. |

There is **no** Stripe publishable key, account id or return URL to configure in the frontend. They come from `GET /payment-methods`, and the return URL is built by the backend.

### 6.4 Data flow of one order
```mermaid
flowchart TD
  C[cart + checkout form<br/>X-Session-ID / user] --> Q[order-calculate<br/>server prices, shipping, coupon]
  Q -- data.amount --> P[place-order]
  P --> V{re-price<br/>|server−amount| ≤ 1?}
  V -- no --> E422[422 Amount mismatch]
  V -- yes --> PAY{payment}
  PAY -- offline --> O1[order: Awaiting Payment]
  PAY -- Stripe PI --> S1[PaymentIntent server total] --> R{status}
  R -- requires_action --> TDS[200 requires_action<br/>nothing saved]
  R -- succeeded / requires_capture --> O2[orders, items, stock, payments,<br/>timeline, order_calculations]
  O1 --> N[order_number assigned]
  O2 --> N --> POST[after commit: Stripe description,<br/>emails, cart cleared]
```

### 6.5 Values the frontend should persist
| Value | Where from | Keep for |
|---|---|---|
| `X-Session-ID` | generated by frontend | Guest identity (localStorage), until the order is placed and beyond for order lookup |
| Bearer token | `customer-login` | Session; clear on logout or 401 |
| Selected currency code + `id` | `currencies` | Every pricing call |
| `chargeCurrency`, `publishableKey`, `stripeAccountId`, `paymentOptions` | `payment-methods` | Stripe.js init for this currency only |
| Chosen rate `method_id`, `service_type` + destination | `get-shipping-rates` | `order-calculate` and `place-order` |
| `data.amount` | `order-calculate` | `place-order` `amount` |
| `Idempotency-Key` | generated per attempt | Retries / 3DS resubmission |
| `payment_intent_id` (3DS) | `place-order` | Resubmission |
| `sessionId` | `stripe-session` | Completion and polling |
| `order_number` (+ every `data[].orderNumber` for multi-address) | `place-order` | Confirmation page, order lookup |

### 6.6 Never trust from the browser (the backend ignores or overrides them)
- Product prices, line totals, `selectedCurrency.exchangeRate`.
- `shippingCost`, `shippingMethod`, `shippingData`, and any rate amount.
- `discountAmount`, `manualDiscount`, the coupon discount value.
- The total: `amount` is only compared, never charged.
- The charge currency: a display-only selection is switched to the default.
- The store id: resolved only from `X-Store-Hash`.
- The return URL for Checkout Sessions.
- Order status and payment status shown to the shopper. Always read them back from the API.

---

## 7. Frontend implementation checklist

- [ ] Send `X-Store-Hash`, `Accept: application/json` (and `Content-Type` for bodies) on every request.
- [ ] Generate a stable `X-Session-ID` for guests; send the plain value on cart, checkout form, shipping, `place-order`, `stripe-session` and order lookup.
- [ ] After login, call `cart/transfer`. Handle a 401 by clearing the token.
- [ ] Load currencies, then `payment-methods?currency=&country=`. Use `chargeCurrency` for Stripe and for "you will be charged" text.
- [ ] Initialise Stripe.js with the returned `publishableKey` and `stripeAccountId`. Re-initialise when the currency changes.
- [ ] Show Apple Pay / Google Pay / Link only when `paymentOptions` says `true`.
- [ ] Get shipping rates with an explicit `currency`. Send `methodId`, `serviceType` and `destination` (`postalCode` or `postal_code`).
- [ ] Call `order-calculate` after every cart, shipping, coupon or currency change. Display only its numbers.
- [ ] Send `amount = data.amount` to `place-order`. On `Amount mismatch`, recalculate and re-confirm.
- [ ] Offline: send `paymentMethodCode` and an `Idempotency-Key`; reuse the key on retries.
- [ ] Stripe PI: one `Idempotency-Key` per attempt. Handle `requiresAction === true` with `handleCardAction(nextAction.clientSecret)` and resubmit with `nextAction.resubmitWith.paymentIntentId`.
- [ ] Treat HTTP 402 `reason: payment_declined` as a card decline: show `error`, ask for another card.
- [ ] Show 422 field `errors` next to the form fields. On 409 `checkout_in_progress`, retry the same request after a moment.
- [ ] Checkout Session: store `sessionId`, build `/checkout/complete`, complete with `checkoutSessionId` (+ `email` for guests), and poll the status on 409/503. Never let the shopper pay twice.
- [ ] Multi-address: show every `data[].orderNumber`.
- [ ] Quotes: `load-saved-quote` after login. Never send draft ids or discounts.
- [ ] Use `order_number` as the only public order id. Do not build URLs from internal ids.
- [ ] Do not build a 2FA/OTP screen for customers (customer 2FA is not offered; §9, #7).
- [ ] Provide the `/auth/signup` and `/auth/reset-password` pages that the backend's emails link to.

---

## 8. Endpoint reference

Each endpoint follows the same template: purpose, auth, headers, query, body (example + field table), success response, errors, frontend notes, source.

### 8.1 Store identification, customer accounts and addresses

This section explains how the backend identifies the store and the shopper on every storefront request. It also documents customer registration, login, token checks, logout, password reset, profile and account updates, and saved addresses. It then covers how guest and registered orders are linked to accounts, and how a guest cart is moved into a customer's cart after login.

> **Every `api/*` error is JSON**, with or without `Accept: application/json` (`App\Exceptions\Handler::shouldRenderJsonWhen`). A failed `auth:sanctum` check returns `401 {"message":"Unauthenticated."}`; a failed `$request->validate()` returns `422 {"message":"…","errors":{…}}`; an unknown route returns a JSON 404. Sending `Accept: application/json` is still recommended.

---

#### 1. Store (tenant) resolution

Every route in this section passes through two middlewares: `ResolveStoreByHash` (alias `store.hash`), then `ConnectTenantDatabase` (alias `tenant.database`). The exception is the `/api/2fa/*` routes, which have no store middleware. In `app/Http/Kernel.php` `$middlewarePriority`, both run **before** `auth:sanctum` and before throttling.

**Accepted source:** only the HTTP header `X-Store-Hash`. No query parameter, body field or cookie is accepted. `AuthController@register` also reads the headers `store_hash` and `storeHash`, but that code never runs: the middleware has already rejected any request that lacks `X-Store-Hash`.

**Format:** `^store-[a-z0-9]{12}$`, for example `store-a1b2c3d4e5f6`. Letters must be lowercase.

##### Errors produced before any controller code runs

| Status | Body | When |
|---|---|---|
| 400 | `{"success": false, "message": "The store-hash header is required."}` | `X-Store-Hash` is missing or empty |
| 400 | `{"success": false, "message": "The store-hash format is invalid."}` | The value does not match `store-[a-z0-9]{12}` (for example, uppercase letters) |
| 404 | `{"success": false, "message": "Store not found."}` | No central `stores` row has this `store_hash` |
| 500 | `{"success": false, "message": "Unable to resolve the store."}` | The central registry query threw an exception |
| 400 | `{"success": false, "message": "Store resolution is required."}` | `ConnectTenantDatabase` ran without a resolved hash. Should not happen when both middlewares are attached |
| 400 | `{"success": false, "message": "Invalid tenant configuration."}` | `TenantCredentialResolver` threw `InvalidArgumentException` (bad hash format) |
| **503** | `{"success": false, "message": "Tenant database is not available."}` | The store exists but `provisioning_status !== 'active'` (**not provisioned or suspended**), or its tenant DB name, host, user, password or port is missing or invalid, or the connection failed. Every `RuntimeException` from `TenantCredentialResolver::connectByStoreHash` produces this response |
| 500 | `{"success": false, "message": "Unable to process the tenant request."}` | Any other exception thrown while connecting, **or any uncaught exception from the controller** (the middleware wraps `$next()` in a try/catch) |

These middleware errors use the key **`success`**. Controller responses use **`status`**. Frontends should handle both.

##### Store IDs (`current_store_id()`)
Defined in `app/Helpers/stores.php`:
- `current_store_id()` returns `stores.legacy_store_id` when it is set. For stores without a legacy id it returns the central `stores.id`. A last fallback, the `storeId` request header, applies only when no store was resolved. That cannot happen on these routes.
- `current_registry_store_id()` always returns the central `stores.id`.
- All tenant data (customers, users, carts, orders, addresses) is scoped by `current_store_id()`, i.e. `legacy_store_id`. The frontend never sends a store id. It sends only `X-Store-Hash`.
- Store ids appear in responses in different forms. `StoreResource.id` is `legacy_store_id ?? id`, the operational id (profile endpoint). The raw `Store` model in the registration response, and the raw registry row in check-token, have `id` = **central id** plus a separate `legacy_store_id` field. Do not treat `store.id` from those two responses as the operational id.

---

#### 2. Guest identity: `X-Session-ID`

Guests (requests without a Bearer token) are identified only by the `X-Session-ID` header. The backend **never generates it**. The frontend must create a stable random id, persist it (for example in localStorage) and send it on every guest request. Never send it with surrounding quotes or whitespace.

| Where | How it is read | When it is missing (guest) |
|---|---|---|
| Cart (`/api/web/cart/*`, `CartController`) | `resolveIdentity()`: if a Bearer user exists, the session is **ignored** (token wins). Otherwise the raw header is used, **not normalized**. Guest cart rows are matched by `session_id` with `user_id IS NULL` | `422 {"status": false, "message": "X-Session-ID header required for guest users."}` |
| Checkout form (`/api/web/checkout-form/*`, `CheckoutFormDataController`) | Raw header, not normalized. Saved as `session_id` only for guests | Save: `422 {"status": false, "message": "Session ID is required for guest user."}`. Get: `422 {"status": false, "message": "Authorization token or sessionId is required."}` |
| Place order (`POST /api/web/orders/place-order`, `OrderController@store`) | `normalizeGuestSessionId()`: `trim()` of whitespace **and `"` / `'` quotes**. An empty result counts as missing. For guests the result is validated as `sessionId`: `required|string|max:255`, no control characters or spaces. The normalized value replaces the header for the rest of the request (cart lookup, stored `orders.session_id`). Signed-in orders store `session_id = null` | Guest without the header: Laravel validation `422 {"message": "The session id field is required.", "errors": {"sessionId": ["The session id field is required."]}}` (thrown before the try block) |
| Order detail (`GET /api/web/orders/order-detail`, `OrderController@detail`) | Same normalization. Guests match the order by `session_id` (the exact value or the value wrapped in quotes) **or** by billing `email` | Guest with neither session nor `email`: `404 {"status": false, "message": "Order not found."}` |
| Cart transfer (`POST /api/web/cart/transfer`) | Raw header (the guest session to merge from) | `422 {"status": false, "message": "X-Session-ID header required"}` |

The cart and checkout-form endpoints store the header **as sent**, while place-order strips quotes. A frontend that sends a quoted value to the cart, then the stripped value to place-order, would not find its cart. Send the plain value everywhere.

---

#### POST /api/user/register
- **Purpose:** Self-registration of a storefront customer (`userRole: 2`). The same endpoint also registers staff users (`userRole` 1 or ≥ 3, with permission checks). This document covers only the customer branch.
- **Auth:** Guest. No token is needed for `userRole: 2`.
- **Headers:** `X-Store-Hash` (required), `Content-Type: application/json`, `Accept: application/json`. Throttle: 10 requests per minute.
- **Query parameters:** None
- **Request body:**
```json
{
  "userRole": 2,
  "firstName": "Ada",
  "lastName": "Lovelace",
  "email": "ada@example.com",
  "password": "secret12",
  "phoneNumber": "+1 555 0100",
  "companyName": "Analytical Engines Ltd",
  "addressLine1": "12 Main St",
  "addressLine2": "Suite 4",
  "suburb": "Springfield",
  "state": "IL",
  "zip": "62701",
  "country": "US"
}
```
| field | type | required | notes |
|---|---|---|---|
| userRole | integer | yes | Must be `2` for a customer. Any other value starts staff registration or returns `Invalid user role…` |
| firstName | string ≤100 | yes | |
| lastName | string ≤100 | no | |
| email | email | yes | Unique in tenant `users.email` for `store_id = legacy_store_id` |
| password | string ≥8 | yes | Same rule as every new customer password (reset, account settings, update-customer) |
| phoneNumber | string ≤20 | no | Stored in `users.phone_number` and `customers.phone` |
| companyName | string ≤255 | no | |
| addressLine1 / addressLine2 | string ≤255 | no | Stored in `customers.address` / `address_line_2`. **No `customer_addresses` row is created** |
| suburb | string ≤255 | no | This is the **city**. Stored in `customers.city` |
| city | string ≤255 | no | camelCase alias of `suburb` (the city). `suburb` wins when both are sent |
| state / country / zip | string | no | `zip` ≤20, stored in `customers.zip` |
| storeName, businessSize, region | string | no | Stored on the user. Not relevant for shoppers |
| role, permissions, base_url | — | no | Ignored for customers |

- **Success response:** `201`
```json
{
  "status": true,
  "message": "Customer registered successfully",
  "token": "15|kV3x…",
  "expireAt": "2026-12-06 10:15:00",
  "store": { "id": 7, "legacy_store_id": 2, "user_id": 3, "name": "My Store", "store_hash": "store-a1b2c3d4e5f6", "base_url": "https://shop.example.com", "store_address": null, "store_address_full": null, "address_type": null, "email": null, "phone": null, "created_at": "…", "updated_at": "…", "storeId": 2, "legacyStoreId": 2, "storeHash": "store-a1b2c3d4e5f6", "baseUrl": "https://shop.example.com", "storeAddress": null, "storeAddressFull": null, "addressType": null, "createdAt": "…", "updatedAt": "…" },
  "user": { "id": 41, "name": "Ada Lovelace", "email": "ada@example.com", "phoneNumber": "+1 555 0100", "userRole": 2, "businessSize": null, "storeName": null, "region": null, "is_owner": false, "created_at": "2026-12-05T10:15:00.000000Z" },
  "customer": { "id": 88, "storeId": 2, "firstName": "Ada", "lastName": "Lovelace", "companyName": "Analytical Engines Ltd", "email": "ada@example.com", "customerGroup": null, "phone": "+1 555 0100", "storeCredit": 0, "receiveReviewEmails": false, "forcePasswordReset": false, "taxExemptCode": null, "country": "US", "addressLine1": "12 Main St", "addressLine2": "Suite 4", "city": "Springfield", "state": "IL", "zip": "62701", "analytics": null, "functional": null, "targeting": null, "notes": null, "userType": null, "createdAt": "…", "updatedAt": "…", "totalOrders": 0, "joinDate": "Dec 05, 2026" },
  "permissions": null,
  "isOwner": false
}
```
`customer` is `CustomerResource` (now includes `city` and `zip`). `addresses` and `billingInformation` appear only when those relations are loaded, which they are not here. `store` is a whitelisted storefront-safe object (same shape as check-token): the whitelisted fields with camelCase keys where they have one (`id` = **central id**; `user_id`, `name`, `email`, `phone` as before; no snake_case duplicates, §0); `storeId` is the operational id (`legacy_store_id ?? id`). No DB credentials, tenant database, provisioning status or Stripe account fields.

- **Errors:**

| status | message / body | when |
|---|---|---|
| 400 / 404 / 503 / 500 | Middleware errors (section 1) | Bad or unknown store |
| 422 | `{"status": false, "message": "Legacy store ID is missing or invalid."}` | The store has no `legacy_store_id`. Customers cannot register on such stores |
| 422 | `{"status": false, "message": "Invalid user role for store registration."}` | `userRole` is missing, 0 or not numeric |
| 422 | `{"status": false, "message": "Validation errors", "errors": {"email": ["The email has already been taken."]}}` | Validation failed. Keys are camelCase |
| 422 | Same shape. `errors` is `{"email": ["The email has already been taken."]}` or `{"email": ["This account already exists for this store."]}` | Duplicate caught by a DB unique index (two concurrent requests) |
| 429 | Laravel throttle | More than 10 requests per minute |
| 500 | `{"status": false, "message": "Something went wrong during registration."}` | Any other exception |
| (409) | `The store is not active.` | Unreachable: the middleware returns 503 first |

- **Frontend notes:**
  - Store `token` and `expireAt` (format `Y-m-d H:i:s`, app timezone, 24 h). The token is named `auth_token`, and check-token accepts it. A later customer login **revokes** it (login revokes every `customerToken`/`customer_login`/`auth_token` of the customer). Either logout route revokes it.
  - Registration always creates a **new** `customers` row for the account. Earlier **guest** checkouts with the same email are **not** claimed (the email is unverified): the guest row and its orders stay guest and remain readable via `order-detail` (order number + email or `X-Session-ID`). See section 4.
  - A welcome email ("account_created" template, if enabled) is sent. A mail failure does not fail the request.
  - After a successful registration, call `POST /api/web/cart/transfer` (section 5).
- **Source:** `AuthController@register` (`app/Http/Controllers/api/AuthController.php:1272`). Duplicate handling: `duplicateRegistrationResponse` (:1785). Resources: `UserResource`, `CustomerResource`.

---

#### POST /api/customer-login
- **Purpose:** Log a customer in and get a Bearer token.
- **Auth:** Guest
- **Headers:** `X-Store-Hash` (required), `Content-Type: application/json`, `Accept: application/json`. Throttle: 10 requests per minute.
- **Query parameters:** None
- **Request body:**
```json
{ "email": "ada@example.com", "password": "secret12" }
```
| field | type | required | notes |
|---|---|---|---|
| email | string, email | yes | Matched exactly against tenant `users.email` with `userRole = 2` and `store_id = current_store_id()` |
| password | string | yes | Any length (existing passwords may be shorter than 8) |

- **Success response:** `200`
```json
{
  "status": true,
  "message": "Customer logged in successfully.",
  "token": "23|Qm9…",
  "expireAt": "2026-12-06 10:20:00",
  "customer": { "id": 88, "storeId": 2, "firstName": "Ada", "lastName": "Lovelace", "email": "ada@example.com", "…": "CustomerResource, same shape as in register" },
  "permissions": null
}
```
`customer` can be `null` if the user has no linked customer row.

There is no 2FA response for storefront customers: a `users.two_factor_enabled` flag on a customer is ignored (logged as a warning) and the normal 200 above is returned. See "2FA" below.

- **Errors:**

| status | message / body | when |
|---|---|---|
| 400 / 404 / 503 / 500 | Middleware errors (section 1) | |
| 401 | `{"status": false, "message": "Invalid email or password."}` | Unknown email for this store, not a customer, or wrong password |
| 403 | `{"status": false, "force_password_reset": true, "message": "Password reset is required. A reset link has been sent to your email."}` | The merchant set "force password reset". A reset email is sent automatically |
| 422 | `A valid X-Store-Hash header is required.` / `Store ID could not be resolved.` | Defensive checks. Not reachable after the middleware |
| 404 / 403 | `Invalid store.` / `The store is not active.` | Defensive checks. Not reachable (an inactive store gets 503 from the middleware) |
| 422 | `{"message": "The email field is required. (and 1 more error)", "errors": {"email": ["…"], "password": ["…"]}}` | Missing/invalid `email` or missing `password` (standard Laravel body, camelCase keys) |
| 500 | `{"status": false, "message": "Something went wrong during login."}` | Unexpected exception |
| 429 | throttle | |

- **Frontend notes:**
  - **One active session per customer.** Each login deletes the customer's earlier `customerToken`/`customer_login`/`auth_token` (registration) tokens, so logging in on a second device signs out the first. The other device's next authenticated call gets 401.
  - The token expires after 24 h (`expireAt`). There is no refresh endpoint. Log in again.
  - Show field errors from `errors` on 422.
  - After login, call `POST /api/web/cart/transfer` with the old guest `X-Session-ID` (section 5).
- **Source:** `AuthController@customerLogin` (`AuthController.php:2994`), `TwoFactorService`, `TenantDatabaseManager`.

##### 2FA for customers (`POST /api/2fa/verify`, `POST /api/2fa/resend-otp`)
**Customer 2FA is not supported.** `customerLogin` no longer enters a 2FA branch (it used to pass a tenant `User` to `TwoFactorService`, typed for `CentralUser`, which returned 500). A customer's `two_factor_enabled` flag is ignored and login returns a token. The `/api/2fa/*` routes remain dashboard-only (central users; no store middleware), and there is no tenant-scoped way to enable 2FA for a customer. Enabling customer 2FA is a product decision (tenant-aware pending token, store-scoped verify/resend routes, enable/disable UI).

**Do not build a customer OTP screen.** For reference, `resend-otp` takes `{"pending_token": "…"}` and returns `200 {"status": true, "message": "OTP has been resent to your email."}`, `401 "Session expired or invalid token. Please login again."`, or `422 "Resend OTP is only available for email type."`.

---

#### POST /api/web/customer/check-token
- **Purpose:** Check whether a stored customer token is still valid, and get the customer profile back.
- **Auth:** The route has no `auth:sanctum`. The token is read from `Authorization: Bearer …`, or else a `token` header, or else a `token` body field.
- **Headers:** `X-Store-Hash` (required), `Authorization: Bearer <token>` (recommended), `Accept: application/json`.
- **Query parameters:** None
- **Request body:** None required. Optional `{ "token": "23|Qm9…" }`. Both `id|plaintext` and bare-plaintext token formats are accepted.
- **Success response:** `200`
```json
{
  "status": true,
  "message": "Already existed",
  "store": { "id": 7, "legacy_store_id": 2, "user_id": 3, "name": "My Store", "store_hash": "store-a1b2c3d4e5f6", "base_url": "…", "store_address": null, "store_address_full": null, "address_type": null, "email": null, "phone": null, "created_at": "…", "updated_at": "…", "storeId": 2, "legacyStoreId": 2, "storeHash": "store-a1b2c3d4e5f6", "baseUrl": "…", "storeAddress": null, "storeAddressFull": null, "addressType": null, "createdAt": "…", "updatedAt": "…" },
  "customer": { "…": "CustomerResource or null" }
}
```
`store` is a whitelist of storefront-safe registry fields (camelCase keys for the fields that have one; no snake_case duplicates, §0). `id` is still the **central** id; use `storeId` (= `legacy_store_id ?? id`) as the operational id. `tenant_database`, `provisioning_status`, `db_host`, `db_port`, `db_username`, `db_password_encrypted` and the `stripe_*` columns are no longer returned.
- **Errors:**

| status | message | when |
|---|---|---|
| 401 | `{"status": false, "message": "Token expired"}` | No token, unknown token, expired token (an expired token is also deleted), token name not `customerToken`/`customer_login`/`auth_token`, owner not a tenant `User`, owner missing, or owner neither `userRole 2` nor a user with `customer_id` in this store |
| 422 / 404 / 403 | `A valid X-Store-Hash header is required.` / `Invalid store.` / `The store is not active.` / `Store ID could not be resolved.` | Defensive checks. Effectively unreachable after the middleware |
| 500 | `{"status": false, "message": "Something went wrong during token check."}` | Exception |

- **Frontend notes:** Use this on app load to decide whether the user is signed in. On `401`, clear the token and treat the user as a guest. A token revoked by a later login, a logout, a password reset or a password change also gets `401`.
- **Source:** `AuthController@checkCustomerToken` (`AuthController.php:3220`).

---

#### POST /api/web/customer/logout
- **Purpose:** Revoke the current customer token.
- **Auth:** Bearer required (`auth:sanctum`).
- **Headers:** `X-Store-Hash`, `Authorization: Bearer <token>`, `Accept: application/json`.
- **Query parameters / Request body:** None
- **Success response:** `200 {"status": true, "message": "Customer logout successful"}`
- **Errors:** `401 {"message": "Unauthenticated."}` (middleware) or `401 {"status": false, "message": "Unauthenticated"}`. `500 {"status": false, "message": "Customer logout failed"}`.
- **Frontend notes:** Deletes only the token used for the request, whatever its kind (login `customerToken`, registration `auth_token`, `customer_login`). After logout, start or continue a guest `X-Session-ID`. The customer's server-side cart stays with the account.
- **Source:** `AuthController@customerLogout` (`AuthController.php:5371`).

#### POST /api/user/logout
- **Purpose:** Deletes the current token. The route is commented as "Customer logout" and uses `store.hash` + `tenant.database` + `auth:sanctum`, so it works for customer tokens. It behaves exactly like `/api/web/customer/logout`, but the success message is `"Logout successful"` and the 500 message is `"Logout failed"`.
- **Auth:** Bearer required. **Headers:** `X-Store-Hash`, `Authorization`.
- **Frontend notes:** Use `/api/web/customer/logout` as the canonical storefront logout. This route is kept for backward compatibility and revokes the same token (including a registration `auth_token`).
- **Source:** `AuthController@logout` (`AuthController.php:5306`).

---

#### POST /api/user/forgot-password
- **Purpose:** Email a password-reset link to a customer.
- **Auth:** Guest. **Headers:** `X-Store-Hash` (required), `Accept: application/json`. Throttle: 5 requests per minute.
- **Request body:** `{ "email": "ada@example.com" }` (`email`: required, valid email. Matched case-insensitively against customers of this store.)
- **Success response:** `200 {"status": true, "message": "If an account exists for this email, a password reset link has been sent."}`. The response is identical whether or not the account exists, and when a link was already sent recently (broker throttle).
- **Errors:**

| status | body | when |
|---|---|---|
| 422 | `{"status": false, "errors": {"email": ["…"]}}` (no `message` key) | Missing or invalid email |
| 400 | `{"status": false, "message": "Store not selected."}` | No store id (defensive) |
| 500 | `{"status": false, "message": "Something went wrong while sending the reset link."}` | Mail or token failure, including the store having no `base_url` (the notification throws) |
| 429 | throttle | |

- **Frontend notes:** The email links to `{store base_url}/auth/reset-password?token=<token>&email=<urlencoded email>`. The storefront must have a page at **`/auth/reset-password`** that reads `token` and `email` from the query string and calls reset-password.
- **Source:** `AuthController@forgotPassword` (`AuthController.php:4922`), `App\Notifications\CustomResetPasswordNotification`.

#### POST /api/user/reset-password
- **Purpose:** Set a new password using the emailed token.
- **Auth:** Guest. **Headers:** `X-Store-Hash` (required). Throttle: 5 requests per minute.
- **Request body:**
```json
{ "email": "ada@example.com", "token": "<token from link>", "password": "newSecret1" }
```
| field | type | required | notes |
|---|---|---|---|
| email | string, email | yes | Matched against this store's customers (`store_id = current_store_id()`, `userRole 2`). Not checked for existence during validation |
| token | string | yes | From the link |
| password | string ≥8 | yes | No confirmation field is needed. The server copies `password` into `password_confirmation` |

- **Success response:** `200 {"status": true, "message": "Your password has been reset."}`
- **Errors:**

| status | message | when |
|---|---|---|
| 400 | `{"status": false, "message": "This password reset token is invalid."}` | Wrong or expired token **or** unknown email (identical answer: no account enumeration) |
| 422 | `{"message": "…", "errors": {"email"\|"token"\|"password": ["…"]}}` | Missing/invalid field, password shorter than 8 (standard Laravel body) |
| 500 | `{"status": false, "message": "Something went wrong while resetting the password."}` | Unexpected exception (no internal message). A failing confirmation email does not fail a completed reset |
| 429 | throttle | |

- **Frontend notes:** On success **every token of this user is revoked**, so all devices are logged out. The `force_password_reset` flag is cleared, and a confirmation email is sent if the store's template is enabled. Send the user to login next. All new customer passwords need at least 8 characters.
- **Source:** `AuthController@resetPassword` (`AuthController.php:5245`).

---

#### GET /api/web/customer-profile
- **Purpose:** Get the signed-in customer's profile plus store info.
- **Auth:** Bearer required.
- **Headers:** `X-Store-Hash`, `Authorization: Bearer`, `Accept: application/json`.
- **Query parameters / body:** None
- **Success response:** `200`
```json
{
  "status": true,
  "message": "Customer profile retrieved successfully.",
  "token": "23|Qm9…",
  "expireAt": "2026-12-06T10:20:00.000000Z",
  "store": { "id": 2, "user_id": 3, "name": "My Store", "baseUrl": "https://shop.example.com", "storeHash": "store-a1b2c3d4e5f6", "createdAt": "…", "updatedAt": "…" },
  "customer": { "…": "CustomerResource or null" }
}
```
`store` is `StoreResource`, where `id` is the operational id (`legacy_store_id ?? id`). The resource mixes `user_id` (snake_case) with camelCase keys. `store` can be `null`.
- **Errors:** `401 {"message": "Unauthenticated."}`, `401 {"status": false, "message": "User not authenticated."}`, `500 {"status": false, "message": "<exception message, sanitized if internal>"}`.
- **Frontend notes:** `token` echoes the Bearer token sent. `expireAt` is an ISO-8601 string when the token has an expiry. When it does not, it falls back to `Y-m-d H:i:s` (now + 24 h). Parse both formats.
- **Source:** `AuthController@getCustomerProfile` (`AuthController.php:5620`).

---

#### POST /api/web/customers/account-settings
- **Purpose:** The signed-in customer edits name, email, phone, company or password.
- **Auth:** Bearer required.
- **Headers:** `X-Store-Hash`, `Authorization`, `Content-Type: application/json`, `Accept: application/json`.
- **Request body:**
```json
{
  "firstName": "Ada", "lastName": "King", "email": "ada.king@example.com",
  "phone": "+1 555 0101", "companyName": "AE Ltd",
  "currentPassword": "secret12", "password": "newSecret1", "password_confirmation": "newSecret1"
}
```
| field | type | required | notes |
|---|---|---|---|
| firstName, lastName | string ≤255 | no | |
| email | email | no | Unique in tenant `users` (not store-scoped). Updates `users.email` **and `customers.email`** |
| phone | string ≤20 | no | |
| companyName | string ≤255 | no | |
| password | string ≥8 | no | Requires `password_confirmation` (**snake_case**, from Laravel's `confirmed` rule) and `currentPassword` |
| currentPassword | string | when `password` is sent | Only verified against the stored password; no length rule (older 6–7 character passwords work) |

- **Success response:** `200 {"status": true, "message": "Account updated successfully.", "customer": { …CustomerResource… }}`
- **Errors:**

| status | body | when |
|---|---|---|
| 422 | `{"errors": {"field": ["…"]}}` (no `status`/`message`) | Validation |
| 403 | `{"status": false, "message": "Current password is incorrect."}` | Wrong `currentPassword` |
| 404 | `{"status": false, "message": "Customer record not found."}` | User has no customer |
| 401 | `{"message": "Unauthenticated."}` / `{"status": false, "message": "User not authenticated."}` | |
| 500 | `{"error": "<message>"}` | Exception |

- **Frontend notes:** An "Account Settings Edited" email goes to the **previous** email when something changed and the template is enabled. Changing the password **revokes the customer's other tokens** (other devices get 401); the token used for the request stays valid.
- **Source:** `Admin\CustomerController@updateAccount` (`app/Http/Controllers/api/Admin/CustomerController.php:846`).

#### PUT /api/web/customers/update-customer/{id}
- **Purpose:** Update the signed-in customer's own record (shared with the dashboard update). This is an alternative to account-settings and can also edit addresses.
- **Auth:** Bearer required. `{id}` must equal the token user's `customer_id`, and the token user must belong to this store (`users.store_id = current_store_id()`).
- **Headers:** `X-Store-Hash`, `Authorization`, `Content-Type: application/json`, `Accept: application/json`.
- **Path:** `id`: customer id (`CustomerResource.id`).
- **Request body:**
```json
{
  "firstName": "Ada", "lastName": "King", "email": "ada.king@example.com", "phone": "+1 555 0101",
  "companyName": "AE Ltd", "country": "US", "state": "IL", "address": "12 Main St",
  "receiveReviewEmails": true, "analytics": "1", "functional": "1", "targeting": "0",
  "currentPassword": "secret12", "password": "newSecret1", "password_confirmation": "newSecret1",
  "addresses": [ { "id": 5, "addressLine1": "12 Main St", "addressLine2": null, "city": "Springfield", "state": "IL", "zip": "62701", "country": "US" } ]
}
```
| field | type | required | notes |
|---|---|---|---|
| firstName, lastName | string ≤255 | no (`sometimes`) | |
| email | email | no | Unique among this store's `customers`. Also copied to `users.email` |
| phone | string ≤20 | no | |
| companyName | string ≤255 | no | |
| country, state | string ≤100 | no | |
| address | string ≤255 | no | Sets `customers.address` and overwrites `address_line_1` of the **first** saved address, or creates one |
| receiveReviewEmails | boolean | no | |
| analytics, functional, targeting | string ≤255 | no | Cookie-consent flags |
| password | string ≥8 | no | Needs `password_confirmation` and (storefront) `currentPassword`. On success the customer's other tokens are revoked; the current one stays valid |
| currentPassword | string | when `password` is sent (storefront) | Verified against the stored password (no length rule). Ignored on the dashboard route |
| addresses[] | array | no | Each item: `addressLine1` required; `id` updates an existing address (must exist in `customer_addresses`, ownership checked through the relation); without `id` a new address is created. Only line1/line2/city/state/zip/country are written (no name, phone, type or default) |
| storeCredit, customerGroup, forcePasswordReset, taxExemptCode, notes | — | — | **Stripped** on storefront requests |

- **Success response:** `200 {"status": true, "message": "Customer updated successfully", "data": { …CustomerResource including "addresses": [AddressResource…] } }`
- **Errors:**

| status | body | when |
|---|---|---|
| 403 | `{"status": false, "message": "You can only update your own account."}` | `{id}` is not the shopper's `customer_id`, the shopper has no customer, or the shopper belongs to another store |
| 403 | `{"status": false, "message": "Current password is incorrect."}` | `password` sent with a wrong `currentPassword` (nothing is saved) |
| 422 | `{"errors": {…}}` | Validation (e.g. `errors.currentPassword` when `password` is sent without it; `errors.password` when shorter than 8) |
| 400 | `{"status": false, "message": "Store not selected or token invalid."}` | Defensive |
| 500 | `{"error": "<message>"}` | Exception |

- **Source:** `Admin\CustomerController@update` (`CustomerController.php:651`).

#### GET /api/web/customers/my-addresses
- **Purpose:** A simple list of the signed-in customer's saved addresses.
- **Auth:** Bearer required. **Headers:** `X-Store-Hash`, `Authorization`.
- **Success response:** `200`
```json
{ "status": true, "addresses": [ { "addressId": 5, "addressLine1": "12 Main St", "addressLine2": null, "city": "Springfield", "country": "US", "state": "IL", "zip": "62701", "customerName": "Ada Lovelace", "id": 5, "firstName": "Ada", "lastName": "Lovelace", "companyName": null, "phoneNumber": "+1 555 0100", "isDefault": true, "addressType": "Residential" } ] }
```
- **Errors:** `401 {"status": false, "message": "User not authenticated or customer not found."}` (also when the user has no customer row). `500 {"status": false, "error": "…"}`.
- **Frontend notes:** Reads the same `customer_addresses` table as `/customer-address/list`. `addressId` = `id`. `customerName` is the **account** holder's name; the address's own name is `firstName`/`lastName`. `addressType` is Residential/Commercial (the same value as `type` in customer-address store/update). The added keys (`id`…`addressType`) use the same names as `customer-address/list`.
- **Source:** `Admin\CustomerController@getMyAddresses` (`CustomerController.php:1680`).

---

#### GET /api/web/customer-address/list
- **Purpose:** The signed-in customer's address book, newest first.
- **Auth:** Bearer required. **Headers:** `X-Store-Hash`, `Authorization`, `Accept: application/json`.
- **Query parameters:** None for customers. `customer_id` is honoured only when the token user's `userRole !== 2`.
- **Success response:** `200`. camelCase keys only (§0); the list is under `customerAddresses`:
```json
{
  "status": true,
  "data": {
    "customerAddresses": [
      { "type": "customer_address", "recordType": "customer_address", "id": 5, "storeId": 2, "customerId": 88, "firstName": "Ada", "lastName": "Lovelace", "companyName": null, "phoneNumber": "+1 555 0100", "addressLine1": "12 Main St", "addressLine2": null, "city": "Springfield", "state": "IL", "zip": "62701", "country": "US", "addressType": "Residential", "isDefault": true, "createdAt": "2026-12-05 10:15:00", "updatedAt": "2026-12-05 10:15:00" }
    ]
  }
}
```
Meanings: `type` / `recordType` are always the constant `"customer_address"` (record kind). Residential/Commercial is **`addressType`** (= legacy `address_type`, = `type` in store/update). `type` cannot be changed here without breaking clients, so prefer `addressType`.
- **Errors:** `400 {"status": false, "message": "Store not selected or token invalid."}` (defensive), `401 {"message": "Unauthenticated."}`.
- **Source:** `Web\CustomerAddressController@index` (`app/Http/Controllers/api/Web/CustomerAddressController.php`).

#### POST /api/web/customer-address/store
- **Purpose:** Add an address to the address book. Returns the existing address when an identical one exists.
- **Auth:** Bearer required. **Headers:** `X-Store-Hash`, `Authorization`, `Content-Type: application/json`, `Accept: application/json`.
- **Request body:**
```json
{ "firstName": "Ada", "lastName": "Lovelace", "companyName": null, "phoneNumber": "+1 555 0100", "addressLine1": "12 Main St", "addressLine2": null, "city": "Springfield", "state": "IL", "zip": "62701", "country": "US", "isDefault": true, "type": "Residential" }
```
| field | type | required | notes |
|---|---|---|---|
| firstName, lastName | string ≤100 | yes | |
| companyName | string ≤255 | no | |
| phoneNumber | string ≤30 | no | |
| addressLine1 | string ≤255 | yes | |
| addressLine2 | string ≤255 | no | |
| city, state | string ≤100 | yes | |
| zip | string ≤30 | no | |
| country | string ≤100 | yes | |
| isDefault | boolean | no | When true, clears `is_default` on the customer's other addresses |
| type | `Residential` \| `Commercial` | no | Default `Residential` |
| customerId | integer | no | **Ignored for customers.** The id is always taken from the token |

- **Success response:** `200` (not 201)
```json
{ "status": true, "message": "Address created successfully.", "data": { "id": 5, "storeId": 2, "customerId": 88, "firstName": "Ada", "lastName": "Lovelace", "companyName": null, "phoneNumber": "+1 555 0100", "addressLine1": "12 Main St", "addressLine2": null, "city": "Springfield", "state": "IL", "zip": "62701", "country": "US", "isDefault": true, "type": "Residential", "createdAt": "2026-12-05T10:15:00.000000Z", "updatedAt": "2026-12-05T10:15:00.000000Z" } }
```
Duplicate case: all fields match after case-insensitive comparison with trimmed whitespace. Returns `200` with `"message": "This address already exists."` and the existing address in `data`. If `isDefault` is true, that address becomes the default.
- **Errors:** `422` Laravel validation (`{"message": "…", "errors": {"firstName": […]}}`), `400` store (defensive), `401`.
- **Source:** `Web\CustomerAddressController@store`.

#### PUT /api/web/customer-address/update/{id}
- **Purpose:** Partially update one of the customer's addresses.
- **Auth:** Bearer required. The address must belong to the token's `customer_id` and the current store.
- **Request body:** Any subset of the store fields, all `sometimes`: `firstName`, `lastName`, `companyName`, `phoneNumber`, `addressLine1`, `addressLine2`, `city`, `state`, `zip`, `country`, `isDefault` (boolean), `type` (`Residential|Commercial`).
- **Success response:** `200 {"status": true, "message": "Address updated successfully.", "data": { …same camelCase shape as store… }}`
- **Errors:** `404 {"status": false, "message": "Address not found."}` (not found or not owned, checked **before** validation), `422` validation, `400`, `401`.
- **Frontend notes:** Sending `null` for a nullable field (for example `"addressLine2": null`) does **not** clear it: the controller uses `isset()`. To clear a value, send an empty string. That may fail `string` validation (Laravel converts empty strings to null), so clearing is effectively not supported. `"isDefault": false` is applied.
- **Source:** `Web\CustomerAddressController@update`.

#### DELETE /api/web/customer-address/delete/{id}
- **Purpose:** Delete one of the customer's addresses. This is a hard delete.
- **Auth:** Bearer required. Ownership is checked as for update.
- **Success response:** `200 {"status": true, "message": "Address deleted successfully."}`
- **Errors:** `404 {"status": false, "message": "Address not found."}`, `400`, `401`.
- **Frontend notes:** Deleting the default address does not promote another address to default.
- **Source:** `Web\CustomerAddressController@destroy`.

---

#### 4. How orders are linked to guests and accounts (observable effects)

`OrderController@store` (place-order, around `OrderController.php:5335`):
1. **Signed in (Bearer):** the order gets the token user's `user_id` and that user's customer. If the user has no customer row, one is created from the checkout data and linked. `orders.session_id` is `null`. The order appears in `my-orders`.
2. **Guest whose checkout `email` matches a registered customer of this store:** (place-order fix, `GuestCheckoutCustomerResolver`) the order stays a **guest** order; it is not attached to the account and does not appear in that account's history.
3. **Guest checkout:** the oldest unlinked `customers` row for this store + normalized email is reused (created with `user_type = "guest"` when none exists); an account's customer is never reused. The order has `user_id = null`, `user_type = "guest"` and `session_id` = the normalized `X-Session-ID`. After payment succeeds, if the store's `guest_account_created` template is enabled, a "create your account" email is sent with a link to `{base_url}/auth/signup`. The storefront needs that route.
4. **A guest registers later** (`POST /api/user/register` with the same email): registration creates a **new** customer for the account and does **not** claim guest checkouts (the email is unverified; claiming them would expose a person's guest orders to anyone registering with their address). The guest customer row and its orders stay guest. Linking past guest orders to an account requires email verification first (business decision). Guests always look orders up via `GET /api/web/orders/order-detail?orderId=<order_number>&email=…` (or with `X-Session-ID`). Signed-in users only see orders whose `user_id` is theirs.

---

#### POST /api/web/cart/transfer
- **Purpose:** Merge the guest cart (identified by `X-Session-ID`) into the signed-in user's normal cart.
- **Auth:** Bearer required.
- **Headers:** `X-Store-Hash`, `Authorization: Bearer <new token>`, **`X-Session-ID: <the guest session used before login>`** (required), `Accept: application/json`.
- **Query parameters / Request body:** None
- **When to call:** Right after a successful `customer-login` (or `register`, which also returns a token), before reading the cart. Send the guest session id the shopper used while anonymous. Normal cart calls ignore `X-Session-ID` once a Bearer token is present, so without this call the guest items stay invisible.
- **Behaviour:** Only guest rows with `session_id = header`, `user_id IS NULL`, no `quote_token` and not a draft are moved. If the user's normal cart already has the same `product_id`, the quantities are **added**. Otherwise a new user cart row is created. Guest rows are then deleted. The whole merge runs in one DB transaction. Draft or quote carts are never targeted.
- **Success responses:**
  - `200 {"status": true, "message": "No guest cart items to transfer"}`: nothing to merge. Safe to call every time.
  - `200 {"status": true, "message": "Guest cart transferred successfully", "data": [ …CartResource items of the user's normal cart… ]}`
- **Errors:**

| status | body | when |
|---|---|---|
| 422 | `{"status": false, "message": "X-Session-ID header required"}` | Header missing |
| 401 | `{"message": "Unauthenticated."}` / `{"status": false, "message": "Authentication required."}` | No or invalid token |
| 400 | `{"status": false, "message": "Store not selected or token invalid."}` | Defensive |
| 500 | `{"status": false, "message": "Failed to transfer guest cart", "error": "…"}` | Exception (`error` sanitized if internal) |

- **Frontend notes:** The call is idempotent: a second call finds no guest rows. The merged quantity is not checked against stock or max-quantity limits here, so re-read the cart and run the cart's own validation. Keep a guest session id for after logout.
- **Source:** `Web\CartController@transferGuestCartToUser` (`app/Http/Controllers/api/Web/CartController.php`, around line 2170).

---

#### Mismatches / caveats

1. **Fixed.** `check-token` (and the `register` response) no longer return the raw registry row: `store` is a whitelist of storefront-safe fields plus camelCase aliases; DB credentials, `tenant_database`, `provisioning_status` and `stripe_*` are not returned.
2. **Fixed (login) / Requires decision (enabling customer 2FA).** `customerLogin` no longer calls `TwoFactorService` (no more TypeError 500); a customer's 2FA flag is ignored. Real customer 2FA needs tenant-aware pending tokens, store-scoped `/2fa` routes and an enable UI: product decision.
3. **Fixed.** `customer-login` and `reset-password` validation failures return 422 with the standard `{message, errors}` body.
4. **Not changed (out of this fix's scope).** register `{status, message, errors}`, forgot-password `{status, errors}`, account-settings/update-customer `{errors}` keep their existing shapes (changing them is a contract change); login/reset now use Laravel's `{message, errors}`.
5. **Not changed (out of scope).** `success` (middleware) vs `status` (controllers); account-settings/update-customer 500 still use `error`. reset-password's 500 no longer leaks the exception message.
6. **Not changed (out of scope).** Unreachable defensive branches remain; they are harmless.
7. **Requires decision.** Customer registration still requires `legacy_store_id`; whether stores without one should accept customers is a product/tenancy decision.
8. **Partly fixed.** `customer-address/list` items now also carry camelCase keys (`addressLine1`, `isDefault`, `addressType`, `recordType`…) and `data.customerAddresses`; `my-addresses` gained `id`, `firstName`, `lastName`, `companyName`, `phoneNumber`, `isDefault`, `addressType`; register/check-token `store` gained camelCase aliases. Old keys are kept, so `type` still means the record kind in `list`. `UserResource`/`StoreResource` casing and `password_confirmation` unchanged (contract).
9. **Fixed.** `CustomerResource` now includes `city` and `zip`. (`Customer::$fillable` also gained `address_line_2`, `city`, `zip`: before, registration and checkout passed them to `create()` but they were silently dropped.)
10. **Partly fixed.** `city` is accepted as an alias of `suburb`. Creating a `customer_addresses` row at registration was not added (requires decision: name/phone/default rules for that row).
11. **Fixed.** Every new customer password needs at least 8 characters (register, reset, account-settings, update-customer). `currentPassword` is only verified, never length-checked, so customers with older 6–7 character passwords can still log in and change them.
12. **Fixed.** account-settings updates `customers.email` too; update-customer requires `currentPassword` for a storefront password change and checks the shopper belongs to this store; a self-service password change revokes the customer's other tokens (current one kept). The account-settings uniqueness check is still tenant-wide on `users` (stricter than needed; unchanged).
13. **Fixed.** `exists:users,email` removed; the reset is scoped to this store's customers; an unknown email returns the same 400 as a wrong token.
14. **Fixed.** Login revokes earlier `customerToken`, `customer_login` and registration `auth_token` tokens.
15. **Not changed (out of scope).** `expireAt` format still differs between login/register and customer-profile.
16. **Fixed (place-order side by another change; registration side here).** Place-order reuses one unlinked guest customer per store + email and no longer attaches guest checkouts to an account by email. Registration no longer claims guest rows/orders by unverified email. **Requires decision:** linking past guest orders after email verification.
17. **Not changed here** (session normalization belongs to the cart/checkout fixes).
18. **Not changed (out of scope).**
19. **Not changed (out of scope).**
20. **Fixed (kept for compatibility).** Both logout routes stay and revoke the current token of any customer kind, including `auth_token`. `/api/web/customer/logout` is the canonical one.
21. **Resolved.** The consolidated tenant schema defines all `two_factor_*` columns on `users`; with item 2 fixed, the flag no longer breaks login either way.
22. **Fixed.** `api/*` errors are JSON even without `Accept: application/json` (401 instead of a redirect to a missing `login` route / 500; 422 JSON instead of a redirect).

### 8.2 Cart, checkout form, currencies, payment methods and shipping

Every endpoint in this section is under `/api/web`. Each one needs `X-Store-Hash`. None of them uses `ApiCase`, so every response shape below is written out by hand in the controller. Some keys are camelCase (cart, currencies, payment methods) and some are snake_case (shipping rates, saved cart rate, checkout form, coupon columns). Use the keys exactly as shown.

Send `Accept: application/json` on every call. Several endpoints let Laravel's own `ValidationException` escape. Without that header Laravel answers with a redirect instead of a JSON 422.

#### Identity: guest vs signed-in (applies to cart, checkout form, shipping, coupons)

- **Signed in:** send `Authorization: Bearer <token>`. The token always wins. When a valid token is present, `X-Session-ID` is ignored and rows are keyed by `user_id` (`CartController::resolveIdentity`, CartController.php:35).
- **Guest:** send `X-Session-ID`. Rows are keyed by `session_id` with `user_id IS NULL`. The cart, checkout-form, shipping-rates, saved-shipping-rate, coupon and cart-transfer APIs **normalize** the value (trim, strip surrounding quotes; `App\Support\GuestSession`), as place-order does, and store the normalized value. Rows saved earlier with the raw (quoted) value are still found: lookups match the normalized value, `"value"`, `'value'` and the header as received.
- **Cart context (draft quotes):** a signed-in customer who loaded a merchant quote (`POST /api/web/cart/load-saved-quote`) has a current `quote_token` in `user_cart_contexts`. While a draft is active, every cart, checkout-form, shipping-rate and coupon endpoint works on **that draft's rows only** (`quote_token = token`, `isdraftcart = 1`). Otherwise they work on the normal cart (`quote_token` NULL/empty, `isdraftcart` 0/NULL). The frontend never sends the quote token to these endpoints. The server resolves it (`CartContextService::getCurrentQuoteToken`).
- **Guest to customer:** `POST /api/web/cart/transfer` (Bearer + `X-Session-ID`) moves the guest's normal cart to the user. It is listed here for context only and is not detailed below.

#### What is cleared after a successful order

This happens in `OrderController::store` (place-order), after the order is committed (OrderController.php:6208-6300). A cleanup failure is logged and never changes the order result.

| Shopper | Cart rows | Saved shipping rate (`cart_shipping_rates`) | Checkout form |
|---|---|---|---|
| Guest | `GuestCheckoutCleanupService::clearGuestSession` soft-deletes the session's **normal** (non-draft) cart rows. For a Stripe Checkout Session order, only rows created before the session began are deleted, so items added later are kept. | Rows of that session whose `cart_ids` contain a deleted cart id are deleted. | All of the session's normal-context rows are deleted. |
| Signed in, normal cart | The user's normal cart rows are soft-deleted and the context is reset to the normal cart. | Deleted by `CartContextService::clearSavedShippingRate($storeId, $user, null)` once place-order calls it (coordinator wiring in `OrderController::store`; until then not deleted, invalidated by the next cart change). | The user's normal-context rows are deleted, plus the draft's rows when checking out a draft. |
| Signed in, draft | The draft's cart rows (`quote_token`, `isdraftcart = 1`) are deleted and the context is reset to the normal cart. | Same method with the draft's quote token (only that draft's rate), once wired. | Normal-context rows and the draft's rows are deleted. |

The guest session is matched by its normalized value, `"value"`, `'value'`, and the header value exactly as received (`GuestCheckoutCleanupService::sessionValues`).

---

#### Cart

Cart rows hold only `product_id` and `quantity`. The cart has **no currency**. Prices come from the catalog live, in the store default currency. The payable total is computed only by order-calculate and place-order.

**Every cart change deletes the saved shipping rate of the current context:** add-cart, add-by-sku (for normal carts only the rate containing the new row's id), update, delete and clear-all. After any cart change, call `POST /cart/add/shipping-by-rate` again.

##### Cart item object (`CartResource`)

```json
{
  "id": 812,
  "productId": 145,
  "quantity": 2,
  "isdraftcart": false,
  "product": {
    "id": 145, "name": "Steel Bolt M8", "slug": "steel-bolt-m8", "sku": "SB-M8",
    "price": 12.5, "retailPrice": 15, "msrp": 15, "salePrice": 0,
    "fixedShippingCost": 0, "freeShipping": false,
    "currentStock": 40, "trackInventory": true,
    "minPurchaseQuantity": 0, "maxPurchaseQuantity": 0,
    "purchasabilityStatus": "available", "allowPurchase": true,
    "dimensions": { "weight": 0.5, "width": 0, "height": 0, "depth": 0 },
    "image": [ { "...": "ProductImageResource" } ],
    "...": "the full ProductResource (see the products section)"
  }
}
```

- `isdraftcart` is cast to a boolean.
- `product` is the full `ProductResource` (app/Http/Resources/ProductResource.php).
- For a draft cart row, `GET /cart/list` replaces `quantity` and `product.price` with the draft's override values from `order_cart_item_products`. Add, update and add-by-sku responses do not apply the override.

#### GET /api/web/cart/list
- **Purpose:** List the current cart (normal cart, or the active draft) with product details.
- **Auth:** Optional. A Bearer token uses the user's cart. Without one, `X-Session-ID` is required.
- **Headers:** `X-Store-Hash` (required). `Authorization` or `X-Session-ID` (one is required).
- **Query parameters:**

| name | type | required | notes |
|---|---|---|---|
| perPage | integer | no | Default 20. Passed straight to `paginate()` with no upper limit. |
| page | integer | no | Laravel paginator page. |

- **Request body:** None.
- **Success response:** `200`
```json
{
  "status": true,
  "message": "Cart items retrieved successfully",
  "data": [ { "id": 812, "productId": 145, "quantity": 2, "isdraftcart": false, "product": { "...": "..." } } ],
  "pagination": { "total": 1, "count": 1, "perPage": 20, "currentPage": 1, "totalPages": 1 }
}
```
- **Errors:**

| status | message / body | when |
|---|---|---|
| 400 | `Store not selected or token invalid.` | The store id cannot be resolved. |
| 422 | `X-Session-ID header required for guest users.` | No token and no session header. |
| 500 | `Something went wrong while retrieving the cart` + `error` | Any exception. |

- **Frontend notes:** An invalid or expired Bearer token silently falls back to guest mode. If `X-Session-ID` is also missing, the call returns 422. Do not trust prices in the cart for totals. Use order-calculate.
- **Source:** `CartController@index` (app/Http/Controllers/api/Web/CartController.php:612), `CartContextService`, `CartResource`.

#### POST /api/web/cart/add-cart
- **Purpose:** Add a product by id. If the product is already in the current cart context, the quantity is **incremented**.
- **Auth:** Optional (as above).
- **Headers:** `X-Store-Hash`, `Content-Type: application/json`, and `Authorization` or `X-Session-ID`.
- **Query parameters:** None.
- **Request body:**
```json
{ "productId": 145, "quantity": 2 }
```

| field | type | required | notes |
|---|---|---|---|
| productId | integer | yes | `exists:products,id`. There is no snake_case alias. |
| quantity | integer | yes | Minimum 1. This amount is **added** to any existing quantity. |

- **Success response:** `201`
```json
{ "status": true, "message": "Item added to cart successfully.", "data": { "id": 812, "productId": 145, "quantity": 4, "isdraftcart": false, "product": { "...": "..." } } }
```
- **Errors:**

| status | message / body | when |
|---|---|---|
| 400 | `Store not selected or token invalid.` | The store cannot be resolved. |
| 422 | `{"status":false,"message":"Validation failed.","errors":{...}}` | Validation failed. Keys are `productId` and `quantity`. |
| 422 | `X-Session-ID header required for guest users.` | No identity. |
| 404 | `Product not found.` | `Product::find` returned null. |
| 422 | `Minimum purchase quantity for this product is N.` | `quantity` is below `min_purchase_quantity`. This checks the request quantity, not the cart total. |
| 422 | `Maximum purchase quantity for this product is N.` | `quantity` is above `max_purchase_quantity`. This checks the request quantity, not the cart total. |
| 422 | `Only N item(s) available in stock.` | Only checked when both min and max are 0: existing quantity + `quantity` > `current_stock`. |
| 422 | `This product is call for price.` | `purchasability_status` is not `available` (NULL included), or price ≤ 0. |
| 422 | `This product is not available for purchase.` | `allow_purchase` is false. |
| 500 | `Failed to add item to cart.` + `error` | Any other exception. |

- **Frontend notes:** Same product checks as add-by-sku: the product must belong to this store and be `visible_on_storefront` (otherwise 404 `Product not found.`), and pass the call-for-price and `allow_purchase` checks. The saved shipping rate is deleted after the item is added.
- **Source:** `CartController@storeCart` (CartController.php:1370).

#### POST /api/web/cart/add-by-sku
- **Purpose:** Add a product by SKU (quick order). The quantity is incremented if the product is already in the cart.
- **Auth:** Optional (as above).
- **Headers:** `X-Store-Hash`, `Content-Type: application/json`, and `Authorization` or `X-Session-ID`.
- **Query parameters:** None.
- **Request body:**
```json
{ "sku": "SB-M8", "quantity": 1 }
```

| field | type | required | notes |
|---|---|---|---|
| sku | string | yes | Max 255. Matched exactly against products of this store that are `visible_on_storefront = 1`. |
| quantity | integer | yes | Minimum 1. |

- **Success response:** `201`, with `message` `Item added to cart successfully` (no trailing period) and `data` a cart item object.
- **Errors:**

| status | message / body | when |
|---|---|---|
| 400 | `Store not selected or token invalid.` | |
| 422 | `{"status":false,"message":"Validation failed","errors":{...}}` | Validation failed. |
| 422 | `X-Session-ID header required for guest users.` | |
| 404 | `Product not found with this SKU.` | |
| 422 | `This product is call for price.` | `purchasability_status` is not `available`, or price ≤ 0. |
| 422 | `This product is not available for purchase.` | `allow_purchase` is false. |
| 422 | min / max / stock messages | Same as add-cart. |
| 500 | `Failed to add item to cart` + `error` | |

- **Frontend notes:** Normal cart: only a saved rate whose `cart_ids` contains this row's id is deleted. A new row is not in any saved rate, so a previously saved rate stays and becomes stale. Draft cart: the draft's saved rate is deleted and the draft order is re-synced.
- **Source:** `CartController@storeCartBySku` (CartController.php:816).

#### PUT /api/web/cart/update/{id}
- **Purpose:** Set (not increment) the quantity of one cart row.
- **Auth:** Optional (as above).
- **Headers:** `X-Store-Hash`, `Content-Type: application/json`, and `Authorization` or `X-Session-ID`.
- **Query parameters:** None. Path `{id}` is the cart row `id` (from `data[].id`), **not** the product id.
- **Request body:**
```json
{ "quantity": 3 }
```

| field | type | required | notes |
|---|---|---|---|
| quantity | integer | yes | Minimum 1. To remove an item, use DELETE. |

- **Success response:** `200`
```json
{ "status": true, "message": "Cart item updated successfully", "data": { "id": 812, "productId": 145, "quantity": 3, "isdraftcart": false, "product": { "...": "..." } } }
```
- **Errors:**

| status | message / body | when |
|---|---|---|
| 400 | `Store not selected or token invalid.` | |
| 422 | `X-Session-ID header required for guest users.` | |
| 404 | `Cart item not found` | The row is not in the shopper's current cart context. |
| 404 | `Product not found.` | The product was deleted or is not this store's. |
| 422 | min / max messages | Same as add-cart. |
| 422 | `{"status":false,"message":"Validation failed.","errors":{"quantity":[...]}}` | `quantity` missing or < 1 (was 500 before the fix). |
| 422 | `Only N item(s) available in stock.` | Same stock rule as add-cart (min and max both 0): the new quantity > `current_stock`. |
| 500 | `Failed to update cart item` + `error` | Any other exception. |

- **Frontend notes:** For a draft, the server also updates the draft line quantity and re-syncs the draft order. The saved shipping rate is deleted.
- **Source:** `CartController@updateCart` (CartController.php:1707).

#### DELETE /api/web/cart/delete/{id}
- **Purpose:** Remove one cart row (soft delete).
- **Auth:** Optional (as above).
- **Headers:** `X-Store-Hash`, and `Authorization` or `X-Session-ID`.
- **Query parameters:** None. Path `{id}` is the cart row id.
- **Request body:** None.
- **Success response:** `200` `{ "status": true, "message": "Cart item removed successfully" }`
- **Errors:**

| status | message / body | when |
|---|---|---|
| 400 | `Store not selected or token invalid.` | |
| 422 | `X-Session-ID header required for guest users.` | |
| 404 | `Cart item not found` | |
| 500 | `Failed to remove cart item` + `error` | |

- **Frontend notes:** Normal cart: the saved rate containing this row is deleted. Draft cart: the draft's rate is deleted. If the draft becomes empty, the draft order is soft-deleted and the context switches back to the normal cart. Re-read `/cart/list` afterwards.
- **Source:** `CartController@destroyCart` (CartController.php:1934).

#### DELETE /api/web/cart/clear-all
- **Purpose:** Empty the current cart context (normal cart, or the active draft).
- **Auth:** Optional (as above).
- **Headers:** `X-Store-Hash`, and `Authorization` or `X-Session-ID`.
- **Query parameters:** None.
- **Request body:** None.
- **Success response:** `200`
```json
{ "status": true, "message": "Cart cleared successfully.", "data": { "deletedItems": 3 } }
```
If the cart is already empty: `200` `{ "status": true, "message": "Cart is already empty." }`, with no `data`.
- **Errors:**

| status | message / body | when |
|---|---|---|
| 400 | `Store not selected or token invalid.` | |
| 422 | `X-Session-ID header required for guest users.` | |
| 500 | `Failed to clear cart.` + `error` | |

- **Frontend notes:** `deletedItems` is the number of deleted rows (`deleted_items` was removed, §0). The saved shipping rate of the context is deleted. Clearing a draft cart deletes the draft order and resets the context.
- **Source:** `CartController@clearCart` (CartController.php:1052).

#### POST /api/web/cart/add/shipping-by-rate
- **Purpose:** Save the shopper's chosen shipping rate for the current cart, so the selection survives page reloads. The server **re-quotes** the method and stores the server amount. The submitted amount is ignored.
- **Auth:** Optional (as above).
- **Headers:** `X-Store-Hash`, `Content-Type: application/json`, and `Authorization` or `X-Session-ID`.
- **Query parameters:** None.
- **Request body** (camelCase rate keys from the rates API are accepted, as are snake_case keys):
```json
{
  "countryCode": "US",
  "country": "United States",
  "state": "CA",
  "city": "Los Angeles",
  "zip": "90210",
  "currency": "USD",
  "couponCode": "SAVE10",
  "rate": { "method_id": 33, "service_type": "flat_rate", "method_type": "flat_rate", "total_charge": 8, "currency": "USD" }
}
```

| field | type | required | notes |
|---|---|---|---|
| countryCode | string(2) | yes | ISO-2. Legacy clients may send only `country` as a 2-letter code, which is copied into `countryCode`. |
| country | string | no | Stored as `country` (falls back to `countryCode`). |
| state | string | no | Used as `destination.state` for the re-quote. Send the state **code**. |
| city | string | no | |
| zip | string | no | Used as `destination.postal_code`. |
| method_id | integer ≥1 | yes, unless `rate.method_id` is sent | Alias `methodId`. Must be one of this store's `shipping_methods.id`. |
| service_type | string | no | Alias `serviceType`. Narrows the match. Needed for FedEx, where one method returns several services. |
| method_type | string | no | Alias `methodType`. Replaced by the server's value. |
| total_charge | number ≥0 | no | Alias `totalCharge`. **Ignored.** The server quote is stored. |
| rate | object | no | May hold `method_id`, `service_type`, `method_type`, `total_charge`, `currency` (camelCase aliases accepted inside it too). Top-level values win. |
| currency | string(3) | no | The currency the rates were requested and shown in. It may also be sent as `rate.currency`. If both are sent they must match. Default: the store default currency, or `USD` if none. |
| couponCode | string | no | Lets discounted-subtotal methods see the coupon's item discount. |
| cartId, cartIds | any / array | no | Accepted but **ignored**. The server uses the current cart context. |

- **Success response:** `201`
```json
{
  "status": true,
  "message": "Shipping rate saved successfully.",
  "data": {
    "id": 57,
    "storeId": 4,
    "cartIds": [812, 813],
    "method_id": 33,
    "country": "United States",
    "state": "CA",
    "city": "Los Angeles",
    "zip": "90210",
    "rate": {
      "method_id": 33,
      "service_type": "flat_rate",
      "method_type": "flat_rate",
      "total_charge": 8,
      "currency": "USD",
      "chargeTotal": 8,
      "chargeCurrency": "USD",
      "methodId": 33, "serviceType": "flat_rate", "methodType": "flat_rate", "totalCharge": 8
    },
    "methodId": 33
  }
}
```
  - Established response of this endpoint: `method_id` (top level and in `rate`), `rate.service_type`, `rate.method_type` and `rate.total_charge`, with the camelCase aliases `methodId`, `serviceType`, `methodType` and `totalCharge` (same values). `GET /cart/get/shipping-by-rate` returns the same shape.
  - `rate.currency`, `rate.chargeTotal` and `rate.chargeCurrency` are present only when the tenant has the currency columns **and** the row has a `currency`.
  - For a display-only currency, `total_charge`/`totalCharge` and `currency` are the display amount and code, and `chargeTotal` and `chargeCurrency` are the amount actually charged.
  - `method_id`/`methodId` is `null` for rows saved before the column existed.
- **Errors:**

| status | message / body | when |
|---|---|---|
| 400 | `Store not selected or token invalid.` | |
| 422 | `Authentication or Session ID required.` | No identity. |
| 422 | `{"status":false,"message":"Validation failed","errors":{...}}` | Validation failed. Error keys are snake_case (`method_id`, `rate.method_id`), plus `countryCode`. |
| 422 | `Validation failed` with `errors.currency`: `The currency does not match the selected rate's currency.` | Top-level `currency` differs from `rate.currency`. |
| 422 | `Validation failed` with `errors.method_id`: `The selected shipping method is not available for this store.` | The method id does not belong to this store. |
| 404 | `Cart not found.` | The current cart context is empty. |
| 422 | `{"status":false,"message":"..."}`, one of: `A valid server-resolved shipping method is required.`, `A destination country is required to verify shipping.`, `Shipping rates could not be converted to the selected currency.`, `Shipping is unavailable for this destination and order.`, `The selected shipping method is not available for this destination.`, `Invalid product allocation for shipping quote.`, `A checkout product is unavailable for shipping quote.` | The re-quote failed (`CheckoutShippingQuoteService` or `ShippingPackageBuilder`). |
| 500 | `Failed to save shipping rate` + `error` | |

- **Frontend notes:** This record is for **restoring the UI only** (by design: checkout stays server-quoted). Order-calculate and place-order do not read it. They require `methodId`, `serviceType` and `destination` in their own request and re-quote. Each context has one saved rate: a new save replaces the previous one. For a draft, the server also writes the shipping cost (in the store default currency) to the draft order.
- **Source:** `CartController@saveShippingRate` (CartController.php:2439), `CheckoutShippingQuoteService::quote`, `ShippingDisplayCurrency`, `ShippingPackageBuilder`.

#### GET /api/web/cart/get/shipping-by-rate
- **Purpose:** Read the saved shipping rate of the current cart context, to pre-select it in the UI.
- **Auth:** Optional (as above).
- **Headers:** `X-Store-Hash`, and `Authorization` or `X-Session-ID`.
- **Query parameters:** None. `cartIds` is no longer read.
- **Request body:** None.
- **Success response:** `200` `{ "status": true, "message": "Shipping rate fetched successfully.", "data": { ... } }`. Same shape as the save response: top-level `method_id` and `methodId`, and `rate` with `method_id`, `service_type`, `method_type`, `total_charge`, `currency`?, `chargeTotal`?, `chargeCurrency`? followed by the camelCase aliases `methodId`, `serviceType`, `methodType`, `totalCharge`.
- **Errors:**

| status | message / body | when |
|---|---|---|
| 400 | `Store not selected or token invalid.` | |
| 422 | `Authentication or Session ID required.` | |
| 404 | `Shipping rate not found.` | Nothing has been saved, or the saved rate was invalidated by a cart change. |
| 500 | `Failed to fetch shipping rate.` + `error` | |

- **Frontend notes:** A 404 is normal after any cart change. Re-fetch rates and save again. The stored `total_charge` may be out of date if shipping settings changed. Always show the amount order-calculate returns.
- **Source:** `CartController@getShippingRate` (CartController.php:2844), `shippingRateData` (:2942).

#### DELETE /api/web/cart/remove-shipping-rate
- **Purpose:** Delete the saved shipping rate of the current context.
- **Auth:** Optional (as above).
- **Headers:** `X-Store-Hash`, and `Authorization` or `X-Session-ID`.
- **Query parameters:** None.
- **Request body:** None.
- **Success response:** `200` `{ "status": true, "message": "Shipping rate removed successfully." }`. It returns 200 even when nothing was deleted.
- **Errors:** 400 `Store not selected or token invalid.`. 422 `Authentication or Session ID required.`. 500 `Failed to remove shipping rate.` + `error`.
- **Frontend notes:** This does not touch a draft order's shipping cost.
- **Source:** `CartController@removeShippingRate` (CartController.php:3326).

---

#### Checkout form persistence

These endpoints store the shopper's in-progress billing and shipping form so it can be restored. The data is free-form JSON that the server does not validate. It is **not** used by order-calculate or place-order: send the address there yourself.

#### GET /api/web/checkout-form/get
- **Purpose:** Read the saved billing and shipping form for the current context (normal cart or active draft).
- **Auth:** Optional. Bearer, or `X-Session-ID`.
- **Headers:** `X-Store-Hash`, and `Authorization` or `X-Session-ID`.
- **Query parameters:** None.
- **Request body:** None.
- **Success response:** `200`. `data` is the `CheckoutFormData` row with camelCase top-level keys only (`id`, `storeId`, `userId`, `sessionId`, `quoteToken`, `billingFormData`, `shippingFormData`, `createdAt`, `updatedAt`), or `null`. `POST /checkout-form/save` returns its established shape instead (see below). The saved form JSON is returned exactly as sent; `session_id` is now the normalized value.
```json
{
  "status": true,
  "data": {
    "id": 31,
    "storeId": 4,
    "userId": null,
    "sessionId": "a1b2c3",
    "quoteToken": null,
    "billingFormData": { "firstName": "Ali", "email": "ali@example.com" },
    "shippingFormData": { "addressLine1": "1 Main St", "country": "US" },
    "createdAt": "2026-12-05T10:00:00.000000Z",
    "updatedAt": "2026-12-05T10:05:00.000000Z"
  }
}
```
- **Errors:**

| status | message / body | when |
|---|---|---|
| 400 | `Store not selected or token invalid.` | |
| 422 | `Authorization token or sessionId is required.` | No identity. |

- **Frontend notes:** A row not updated for **24 hours** is deleted on read, and `data: null` is returned. The JSON inside `billingFormData` and `shippingFormData` is returned exactly as you saved it. There is no try/catch, so an unexpected error gives Laravel's default 500.
- **Source:** `CheckoutFormDataController@index` (app/Http/Controllers/api/Web/CheckoutFormDataController.php:152).

#### POST /api/web/checkout-form/save
- **Purpose:** Create or replace (upsert) the saved form for the current context.
- **Auth:** Optional. Bearer, or `X-Session-ID`.
- **Headers:** `X-Store-Hash`, `Content-Type: application/json`, and `Authorization` or `X-Session-ID`.
- **Query parameters:** None.
- **Request body:**
```json
{
  "billingFormData": { "firstName": "Ali", "lastName": "Khan", "email": "ali@example.com" },
  "shippingFormData": { "addressLine1": "1 Main St", "city": "Los Angeles", "state": "CA", "zip": "90210", "country": "US" }
}
```

| field | type | required | notes |
|---|---|---|---|
| billingFormData | object | no | Any keys. Stored as `billing_form_data`. |
| shippingFormData | object | no | Any keys. Stored as `shipping_form_data`. |

- **Success response:** `200` `{ "status": true, "message": "Checkout form saved successfully.", "data": { ... } }`. `data` keeps this endpoint's established shape: the `CheckoutFormData` columns (snake_case: `id`, `store_id`, `user_id`, `session_id`, `quote_token`, `billing_form_data`, `shipping_form_data`, `created_at`, `updated_at`) followed by a camelCase alias of each top-level key (`storeId`, `userId`, `sessionId`, `quoteToken`, `billingFormData`, `shippingFormData`, `createdAt`, `updatedAt`), same values. The saved form JSON is returned exactly as sent. (`GET /checkout-form/get` returns the camelCase keys only.)
- **Errors:**

| status | message / body | when |
|---|---|---|
| 400 | `Store not selected or token invalid.` | |
| 422 | `{"status":false,"message":"Validation failed.","errors":{"billingFormData":[...]}}` | A field is not an array (JSON even without `Accept`). |
| 422 | `Session ID is required for guest user.` | No identity. |

- **Frontend notes:** A guest row saved earlier under a quoted session is found and updated (to the normalized session). Both fields are **replaced** on every save. A field you omit is saved as `null`, so always send both. Guests' rows are deleted after a successful order (see above).
- **Source:** `CheckoutFormDataController@store` (CheckoutFormDataController.php:22).

---

#### Currencies

**Concepts:**

- **Default currency** (`isDefault: true`): exactly one per store. It is always transactional and its rate is `1`. Catalog prices, shipping-method amounts and coupon amounts are entered in it.
- **Transactional currency** (`isTransactional: true`): the shopper sees prices in it **and is charged in it**, using the saved `exchangeRate`.
- **Display-only currency** (`isTransactional: false`, not default, so `isDisplayOnly: true`): prices are shown converted, but checkout **charges the store default currency** (`OrderController::resolveChargeCurrency`). Order-calculate returns `currency` (charge) and `displayCurrency` (selected). If the store has no enabled default currency, order-calculate and place-order return 422 `Store default currency is not configured.`.
- **Exchange rate:** `exchangeRate` is the number of units of this currency per 1 unit of the default currency. Conversion: `round(defaultAmount × exchangeRate, decimalPlaces)`, rounded half-up, once (`CurrencyConverter::fromDefault`). The server always uses the **saved** rate. Rates sent by the client are ignored. Display-only currencies with `autoUpdate` refresh every 4 hours.
- **Precision (`decimalPlaces`):**
  - Every amount is rounded to the `decimalPlaces` of the currency it is in (0–6). Nothing assumes 2.
  - If `decimal_places` is unset, Stripe's minor unit for the code is used.
  - **Card (Stripe) payments** are rounded to `min(decimalPlaces, Stripe exponent)`. The Stripe exponent is 0 for BIF, CLP, DJF, GNF, ISK, JPY, KMF, KRW, MGA, PYG, RWF, UGX, VND, VUV, XAF, XOF, XPF; 3 for BHD, JOD, KWD, OMR, TND; 2 for all others. The stored total equals the charge.
  - **Offline payments** keep the full `decimalPlaces`.
- **Minor units:** `amount` values exchanged with checkout are in Stripe's minor unit (`CurrencyConverter::toMinorUnits`):
  - ×100 for 2-decimal currencies.
  - ×1 for zero-decimal currencies (`1000` = ¥1000).
  - ×1000 for 3-decimal currencies.
  - **ISK and UGX are the exception:** they are charged in whole units but sent ×100 (`500` = 5 UGX).

  Do not hard-code ×100.
- **Charge currency the frontend should expect:**
  - Transactional or default selection: the selected currency.
  - Display-only selection: the store default currency.

  `GET /payment-methods` returns `chargeCurrency`, `GET /currencies/convert` returns `chargeCurrency`, and the shipping rates carry `chargeCurrency` for display-only currencies.

#### GET /api/web/currencies
- **Purpose:** List the store's **enabled** currencies, with the default first and then the rest by code.
- **Auth:** None.
- **Headers:** `X-Store-Hash`.
- **Query parameters:** None.
- **Request body:** None.
- **Success response:** `200`. Each item is the **storefront currency object** (below) plus `enabled`, `autoUpdate` and `rateMode`:
```json
{
  "status": true,
  "data": [
    {
      "id": 5, "code": "EUR", "name": "Euro", "symbol": "€", "symbolLocation": "left",
      "decimalToken": ".", "thousandsToken": ",", "decimalPlaces": 2,
      "exchangeRate": "0.920000", "isDefault": false, "isTransactional": false, "isDisplayOnly": true,
      "defaultForCountries": ["DE", "FR"], "rateUpdatedAt": "2026-12-05T08:00:02.000000Z",
      "enabled": true, "autoUpdate": true, "rateMode": "dynamic"
    }
  ]
}
```
  - `exchangeRate` is a 6-decimal string; the default currency's is always `"1.000000"`.
  - `rateMode` is `base` (the default currency), `dynamic` (display-only with auto-update) or `static`.
  - `defaultForCountries` is `[]` when no country is mapped.
  - No longer returned (internal): `storeId`, `rateSource`, `rateLastAttemptAt`, `rateLastError`, `createdAt`, `updatedAt`.
- **Errors:** 400 `Missing store-id in headers.` when the store cannot be resolved.
- **Frontend notes:** Use `exchangeRate` and `decimalPlaces` for display, or call `/currencies/convert`.
- **Source:** `CurrencyController@allCurrencyWeb` (app/Http/Controllers/api/Admin/CurrencyController.php:253), `formatCurrency` (:46).

##### Storefront currency object (used by the three endpoints below)

```json
{
  "id": 5, "code": "EUR", "name": "Euro", "symbol": "€", "symbolLocation": "left",
  "decimalToken": ".", "thousandsToken": ",", "decimalPlaces": 2,
  "exchangeRate": "0.920000", "isDefault": false, "isTransactional": false, "isDisplayOnly": true,
  "defaultForCountries": ["DE", "FR"], "rateUpdatedAt": "2026-12-05T08:00:02.000000Z"
}
```
For the default currency, `exchangeRate` is always the string `"1.000000"` (`formatStorefrontCurrency`, CurrencyController.php:955).

#### GET /api/web/currencies/default
- **Purpose:** Get the store's enabled default currency.
- **Auth:** None.
- **Headers:** `X-Store-Hash`.
- **Query parameters:** None.
- **Request body:** None.
- **Success response:** `200` `{ "status": true, "data": { ...storefront currency object... } }`
- **Errors:** 404 `No default currency found.`. 400 `Missing store-id in headers.`.
- **Frontend notes:** Use this as the initial currency when there is no country match.
- **Source:** `CurrencyController@webDefault` (:978).

#### GET /api/web/currencies/for-country
- **Purpose:** Get the enabled currency the merchant mapped to a country, or the default currency as a fallback.
- **Auth:** None.
- **Headers:** `X-Store-Hash`.
- **Query parameters:**

| name | type | required | notes |
|---|---|---|---|
| country | string(2) | yes | ISO-2, case-insensitive. |

- **Request body:** None.
- **Success response:** `200`
```json
{ "status": true, "data": { "country": "DE", "matched": true, "currency": { "...": "storefront currency object" } } }
```
`matched: false` means no enabled currency lists the country, and `currency` is the default currency.
- **Errors:** 422 Laravel default `{"message":"...","errors":{"country":[...]}}` when `country` is missing or not 2 characters. 404 `No default currency found.`. 400 `Missing store-id in headers.`.
- **Source:** `CurrencyController@webForCountry` (:995).

#### GET /api/web/currencies/convert
- **Purpose:** Server-side conversion of default-currency amounts for display, using saved rates only.
- **Auth:** None.
- **Headers:** `X-Store-Hash`.
- **Query parameters:**

| name | type | required | notes |
|---|---|---|---|
| currencyId | integer | yes | An enabled currency of this store. |
| amounts[] | number[] | yes | 1–200 items, each 0 – 999,999,999. Amounts are in the default currency. |

- **Request body:** None.
- **Success response:** `200`
```json
{
  "status": true,
  "data": {
    "currency": { "...": "storefront currency object" },
    "chargeCurrency": "USD",
    "amounts": [
      { "original": "100", "amount": "92.00", "formatted": "€92.00" },
      { "original": "19.99", "amount": "18.39", "formatted": "€18.39" }
    ]
  }
}
```
  - `amount` is a string rounded to `decimalPlaces`.
  - `formatted` uses the symbol, its location, the separators and the decimals. When the symbol is on the right it is `"1.234,50 €"`.
  - `chargeCurrency` is the default currency's code for a display-only currency, otherwise the selected code.
- **Errors:** 404 `Currency not found or disabled.`. 422 `{"status":false,"message":"Currency EUR has no valid exchange rate."}` (or `Amount must be numeric.`). 422 Laravel default validation body. 400 `Missing store-id in headers.`.
- **Source:** `CurrencyController@webConvert` (:1031), `CurrencyConverter::fromDefault` / `format`.

---

#### Payment methods

#### GET /api/web/payment-methods
- **Purpose:** List the payment methods a shopper can use at checkout for the selected currency and country, including the public Stripe.js context.
- **Auth:** None. A token is not used.
- **Headers:** `X-Store-Hash`.
- **Query parameters:**

| name | type | required | notes |
|---|---|---|---|
| currency | string(3), letters only | no | The shopper's **selected** currency. If omitted, the enabled default currency is used. |
| country | string(2), letters only | no | ISO-2. Filters methods by their available countries. |

- **Request body:** None.
- **Charge-currency rules** (`checkoutPaymentMethods`, StorefrontPaymentMethodController.php:92):
  - Default currency: its eligible methods.
  - **Display-only** currency: `chargeCurrency` is the enabled default currency and the default's methods are listed. If there is no enabled default, the result is `chargeCurrency: null` and an empty list.
  - **Additional transactional** currency: only methods configured specifically for that currency.
  - A code that is not one of the store's currencies is evaluated as given.
- **Success response:** `200`
```json
{
  "status": true,
  "message": "Storefront payment methods retrieved successfully.",
  "data": {
    "storeId": 4,
    "currency": "EUR",
    "chargeCurrency": "USD",
    "country": "DE",
    "paymentMethods": [
      {
        "methodCode": "stripe",
        "category": "online",
        "displayName": "Credit card",
        "description": "Accept credit cards and supported payment methods through Stripe.",
        "icon": "stripe",
        "isEnabled": true,
        "isConfigured": true,
        "isAvailable": true,
        "availableCountries": { "allCountries": true, "countries": [] },
        "supportedCurrencies": ["USD"],
        "paymentOptions": { "card": true, "applePay": false, "googlePay": false, "link": false, "adaptivePricing": false },
        "paymentOptionReasons": { "card": null, "applePay": "wallet_disabled_in_settings", "googlePay": "wallet_disabled_in_settings", "link": "stripe_link_disabled", "adaptivePricing": "adaptive_pricing_disabled" },
        "stripeAccountId": "acct_1Example",
        "publishableKey": "pk_test_...",
        "stripeAccountMode": "connect",
        "stripeEnvironment": "sandbox",
        "stripeCurrency": "USD",
        "sandboxPlatformFallback": false,
        "savedCardsEnabled": false,
        "paymentMethodConfigurationId": null,
        "sortPaymentMethodsFirst": false
      },
      {
        "methodCode": "bank_deposit",
        "category": "offline",
        "displayName": "Bank deposit",
        "description": "Allow customers to pay through a bank deposit.",
        "icon": "bank",
        "isEnabled": true,
        "isConfigured": true,
        "isAvailable": true,
        "availableCountries": null,
        "supportedCurrencies": ["*"],
        "paymentInstructions": "Bank: Example Bank\nIBAN: ..."
      }
    ]
  }
}
```

**Fields on every method:**

| key | type | notes |
|---|---|---|
| methodCode | string | Send this back as `paymentMethodCode` in place-order, order-calculate and the Stripe session calls. |
| category | string | `online`, `wallet` or `offline`. Items are ordered online, then wallet, then offline. |
| displayName | string | The merchant's label, or the catalog name. |
| description, icon | string\|null | From `config/payment_methods.php`. |
| isEnabled, isConfigured, isAvailable | bool | Always `true` (unavailable methods are not listed). |
| availableCountries | object\|null | `{ allCountries: bool, countries: string[] }`, or `null` when there is no restriction setting. |
| supportedCurrencies | string[] | The method's `available_currencies`, as stored. |
| paymentInstructions | string | Offline methods only, and only when non-empty. Taken from the merchant's `account_information` (bank_deposit), `delivery_information` (cash_on_delivery) or `payment_information` (check, money_order, pay_in_store). Show it to the shopper. |

**Stripe-only fields** (present only on the `stripe` item):

| key | notes |
|---|---|
| publishableKey | The **platform** publishable key of the environment. |
| stripeAccountId | The connected account id (Connect mode), or `null` (platform mode). Pass it as `{ stripeAccount }` to Stripe.js when it is set. |
| stripeAccountMode | `connect` or `platform`. |
| stripeEnvironment | The connection's environment, for example `sandbox` or `live`. Not determined from code for platform mode beyond `StripePlatformKeys::legacy()['environment']`. |
| stripeCurrency | The currency Stripe charges. This equals `chargeCurrency`. |
| sandboxPlatformFallback | Connect mode only, always `false`. Kept for compatibility. |
| paymentOptions | `{ card, applePay, googlePay, link, adaptivePricing }`, all booleans. `adaptivePricing` is read only by the Checkout Session flow. |
| paymentOptionReasons | `{ card, applePay, googlePay, link, adaptivePricing }`. The value is `null` when the option is usable, otherwise a reason code: `card_disabled_in_settings`, `wallet_disabled_in_settings`, `wallet_provider_disabled`, `stripe_link_disabled`, `adaptive_pricing_disabled`, `dynamic_settings_disabled`, or another reason passed through from `StripePaymentSettingsResolver`. |
| savedCardsEnabled | Whether saved cards are offered to signed-in shoppers. |
| paymentMethodConfigurationId | string\|null. The Payment Element must use this. |
| sortPaymentMethodsFirst | When `true`, the server has already moved Stripe to the top of the list. |

**`methodCode` values from the catalog** (`config/payment_methods.php`):

| methodCode | category | can appear? | place-order handling |
|---|---|---|---|
| `stripe` | online | Yes, if it passes the Stripe checks below. | Card flow. `paymentMethodId` is required, unless the Checkout Session flow is used. |
| `bank_deposit` | offline | Yes | Offline: no `paymentMethodId`. |
| `cash_on_delivery` | offline | Yes | Offline |
| `check` | offline | Yes | Offline |
| `money_order` | offline | Yes | Offline |
| `pay_in_store` | offline | Yes | Offline |
| `apple_pay`, `google_pay` | wallet | Listed if the merchant enabled and configured them as store methods. They are not offline, so place-order treats them like the Stripe flow and requires `paymentMethodId`. | Wallets are normally used through Stripe's `paymentOptions`. Not determined from code: how a standalone wallet entry is meant to be paid. |
| `paypal` | online | **Never.** It is always removed. | — |

Place-order decides "offline" **only** from `paymentMethodCode` against the catalog category (`OrderController::offlineCheckoutMethodCode`). A missing or unknown code is treated as Stripe.

**When Stripe is omitted** (logged as "Stripe omitted from storefront payment methods."):
- It is not enabled or configured for the charge currency, does not accept the currency, or is not available in `country`.
- Platform mode: no valid platform key for that mode.
- Connect mode, any of these reasons:
  - `currency_unresolved`
  - `not_connected`
  - `account_unavailable` (or a `StripeAccountUnavailableException` reason)
  - `platform_secret_missing`
  - `connection_error`
  - a platform key/environment mismatch reason from `StripePlatformKeys::connect`
  - the connected account id does not match the account resolved for the request
- The Stripe settings are inactive for a reason other than `dynamic_settings_disabled`.
- `no_payment_options_enabled`: card, Apple Pay, Google Pay and Link are all off.

When the dynamic-settings flag is off, Stripe stays listed with card only. Link and wallets are off with reason `dynamic_settings_disabled`.

- **Errors:**

| status | message / body | when |
|---|---|---|
| 422 | `{"status":false,"message":"Validation failed.","errors":{"currency":[...]}}` | `currency` is not 3 letters, or `country` is not 2 letters. |
| 400 | `The resolved store has no valid tenant store ID.` | |
| 500 | `Unable to retrieve storefront payment methods.` | Any exception (reported). |

- **Frontend notes:**
  - Call this again whenever the currency or country changes.
  - Re-initialise Stripe.js when `publishableKey` or `stripeAccountId` changes.
  - An empty `paymentMethods` array means checkout cannot be paid.
  - `data.currency` echoes the query value and is `null` when omitted. `chargeCurrency` is the resolved charge currency.
  - Do not send `storeId` back.
- **Source:** `StorefrontPaymentMethodController@index` / `checkoutPaymentMethods` / `availablePaymentMethods` / `formatMethod` / `stripeAvailability` (app/Http/Controllers/api/Web/StorefrontPaymentMethodController.php:25-461), `PaymentSettingsService::getStorefrontMethods`.

---

#### Shipping rates

#### GET or POST /api/web/checkout/get-shipping-rates
- **Purpose:** Quote the shipping options for the shopper's **current cart** (active draft, or normal cart) to a destination. GET and POST behave the same way. With GET, send the fields as query parameters, for example `destination[country_code]=US`.
- **Auth:** Optional. Bearer, or `X-Session-ID`. An identity is required unless a `package` is supplied (dashboard use).
- **Headers:** `X-Store-Hash`, and `Authorization` or `X-Session-ID`. Add `Content-Type: application/json` for POST.
- **Query parameters:** For GET, the same fields as the body.
- **Request body:**
```json
{
  "destination": { "country_code": "US", "state": "CA", "city": "Los Angeles", "postal_code": "90210" },
  "currency": "USD",
  "couponCode": "SAVE10"
}
```

| field | type | required | notes |
|---|---|---|---|
| destination.country_code | string(2) | yes | Alias `destination.countryCode`. The snake_case key wins. |
| destination.state | string | no | Send the state **code** (`CA` or `US-CA`) for state zones to match. |
| destination.city | string | no | |
| destination.postal_code | string | no | Alias `destination.postalCode`. Needed for ZIP zones and for FedEx. |
| currency | string(3) | no | The **selected** currency. Default: the store's enabled default currency (`USD` only when the store has none), like shipping-by-rate and payment-methods. |
| couponCode | string | no | Alias `coupon_code`. Only affects methods that use the discounted subtotal. Invalid codes are ignored here. |
| package.total_weight, package.weight_unit, package.order_total, package.item_count, package.package_value | | no | **Dashboard only.** The storefront must not send these. The package is built from the cart. camelCase aliases are accepted. |

- **Success response:** `200`. The established storefront shape: the rate keys are **snake_case**, and every snake_case key (in `data.rates`, each rate, `zone`, `origin`, `data.package`, also in the 422 failure body) has a **camelCase alias** with the same value appended next to it (`totalCharge`, `methodId`, `serviceType`, `methodType`, `displayName`, `transitDays`, `deliveryDate`, `isFedex`, `countryCode`, `postalCode`, `totalWeight`, `weightUnit`, `itemCount`, ...). `shippingCharge`, `handlingFee` and `showHandlingFeeSeparately` are camelCase only. Values are unchanged. The example shows the camelCase keys; each one with a snake_case name (`methodId` ← `method_id`) is also returned under that name. The dashboard endpoint `/api/dashboard/checkout/get-shipping-rates` returns the same shape. `data.rates` is an **object**, and the list is `data.rates.rates`.
```json
{
  "status": true,
  "message": "Shipping rates retrieved successfully.",
  "data": {
    "rates": {
      "success": true,
      "zone": { "id": 14, "name": "LA", "type": "zip" },
      "origin": { "postalCode": "91723", "countryCode": "US", "state": "CA", "city": "Covina" },
      "rates": [
        {
          "methodId": 33,
          "methodType": "flat_rate",
          "displayName": "LA Courier",
          "currency": "USD",
          "transitDays": null,
          "deliveryDate": null,
          "serviceType": "flat_rate",
          "isFedex": false,
          "totalCharge": 8,
          "shippingCharge": 8,
          "handlingFee": 0,
          "showHandlingFeeSeparately": false
        },
        {
          "serviceType": "FEDEX_GROUND",
          "serviceName": "FedEx Ground",
          "displayName": "FedEx (FedEx Ground)",
          "totalCharge": 14.37,
          "currency": "USD",
          "transitDays": "3",
          "deliveryDate": null,
          "deliveryDay": null,
          "surcharges": [],
          "rateType": "ACCOUNT",
          "methodId": 41,
          "methodType": "fedex_realtime",
          "isFedex": true,
          "shippingCharge": 14.37,
          "handlingFee": 0,
          "showHandlingFeeSeparately": false
        }
      ]
    },
    "package": { "totalWeight": 2.5, "weightUnit": "LB", "itemCount": 2 }
  }
}
```
  - Static methods come first, then FedEx. Within each group, rates are sorted by `totalCharge`.
  - `zone.type` is `zip`, `state`, `country` or `rest_of_world`.
  - FedEx rates also carry `serviceName`, `deliveryDay`, `surcharges` and `rateType`.
  - **Display-only currency:** rates are quoted in the default (charge) currency and converted with the saved rate. Each rate's `totalCharge` and `currency` are then the **display** values, and each rate also has `chargeTotal` and `chargeCurrency` (camelCase). `data.rates.isDisplayOnlyCurrency: true` and `data.rates.chargeCurrency` are added.
  - `totalCharge` already includes fixed product charges and handling fees, and is what order-calculate and place-order charge. `shippingCharge + handlingFee = totalCharge` always: `handlingFee` is the fee actually applied, `shippingCharge` the rest (for Ship by weight or order total: default shipping cost + matching range cost). `showHandlingFeeSeparately` only chooses the display (two lines, or `totalCharge` as one line).
- **Errors:**

| status | message / body | when |
|---|---|---|
| 400 | `Store not selected or token invalid.` | |
| 422 | `{"status":false,"message":"Validation failed.","errors":{"destination.country_code":[...]}}` | Validation failed. Error keys are snake_case. |
| 422 | `X-Session-ID header required for guest users.` | No identity and no package. |
| 422 | `Cart is empty.` with `data.rates: []` | The current cart has no rows. |
| 422 | `Cart does not contain any valid items.` with `data.rates: []` | No row has a product and a quantity > 0. |
| 422 | `Unable to calculate shipping weight for the cart.` with `data.rates: []` | The total product weight is 0. |
| 422 | `Invalid product allocation for shipping quote.` / `A checkout product is unavailable for shipping quote.` with `data.rates: []` | `ShippingPackageBuilder` rejected a line (for example, not this store's product). |
| 422 | `Unable to calculate shipping weight.` / `Unable to calculate shipping item count.` with `data.rates: []` | The final package is invalid. |
| 422 | `{"status":false,"message":<error>,"errorCode":<code>,"data":{"rates":{"success":false,"code":...,"error":...,"zone"?:...,"rates":[]},"package":{...}}}` | `NO_SHIPPING_ZONE` (`No shipping zone configured for this destination.`), `SHIPPING_NOT_AVAILABLE` (`Shipping is not available to this destination.`), `NO_ELIGIBLE_RATES` (`No shipping method is available for this destination and order.`), `SHIPPING_CURRENCY_CONVERSION_FAILED` (`Shipping rates could not be converted to the selected currency.`). |
| 500 | `Failed to retrieve shipping rates.` + `error` | Any other throwable. |

- **What to send back:** order-calculate and place-order need these from the chosen rate:
  - `methodId` (or `method_id`) = the rate's `method_id`, which is the `shipping_methods.id`.
  - `serviceType` (or `service_type`) = the rate's `service_type`. This is **required to pick a specific FedEx service**, because one FedEx method returns several services with the same `method_id`. Without it, the first rate with that `method_id` is used.
  - `destination` = the same object you sent here: `{ country_code | countryCode, state, city, postal_code }`. In place-order and order-calculate, `destination` is `required_with:method_id,methodId`.

  Place-order maps `destination.countryCode` to `country_code`, but **does not map `destination.postalCode`**. Send `postal_code` in snake_case to those endpoints.
- **Server re-quote at place-order:** `OrderController@store` (OrderController.php:5098-5150) does not trust the client's shipping amount:
  - It rebuilds the package from the store's products (`ShippingPackageBuilder::build`, including the merchandise discount for discounted-subtotal methods).
  - It calls `ShippingRateService::getCheckoutShippingRates($destination, $package, $storeId, null, <charge currency code>)`.
  - It picks the rate whose `method_id` (and `service_type`, if sent) matches.

  If nothing matches: 422 `The selected shipping method is not available for this destination.`. A single-address order with no `method_id` or `destination` gets 422 `A valid server-quoted shipping method and destination are required.`. The charged shipping is that rate's `totalCharge` in the **charge** currency. Order-calculate applies the same rules.
- **Frontend notes:**
  - Re-request rates whenever the country, state, postcode, cart or currency changes.
  - Show `total_charge` in `currency`. For the final payable amount, show what order-calculate returns.
  - Never send `total_charge` as the shipping cost.
- **Source:** `CheckoutShippingController@getRates` (app/Http/Controllers/api/FedEx/CheckoutShippingController.php:760), `ShippingRateService::getCheckoutShippingRates` / `responseRate` (app/Services/FedEx/ShippingRateService.php:38, :526), `ShippingDisplayCurrency`, `ShippingPackageBuilder`.

---

#### Coupons at checkout

A coupon is **applied** by sending `coupon.couponCode` to order-calculate and place-order (OrderController.php:5013, :6823). Those endpoints compute the discount. The endpoint below only **validates** the code and prepares it. It does not return a discount amount for the cart.

#### GET /api/web/coupons/get-couponcode
- **Purpose:** Check that a coupon code exists, is enabled and not expired, and passes its product, category, minimum, usage-limit, location and shipping-method rules. **Read-only:** it creates no `coupon_usages` row and never changes a draft order.
- **Applying a coupon:** `POST /api/web/coupons/apply-couponcode` (new; same parameters, checks and responses, `throttle:30,1`) additionally records the pending usage (`user_used = 0`, reused when one is pending) and, for an active draft, applies the coupon to the draft order. `GET /coupons/my-coupon-usage` returns that pending coupon; `DELETE /coupons/my-coupon-usage/{id?}` removes it.
- **Limit by shipping uses shipping types (dashboard):** `GET /dashboard/coupons/shipping-methods` now returns the shipping types, the same list for every country / zone (BigCommerce style): `[{ "id": "fedex", "name": "FedEx", "methodType": "fedex_realtime", "isActive": true, "methodIds": [30] }, ...]`. Types: `fedex`, `ship_by_order_total`, `ship_by_weight`, `flat_rate_per_order`, `flat_rate_per_item`, `pickup_in_store` (free shipping and custom label are not listed, as in BigCommerce: a coupon limited by shipping does not apply to them). `isActive`: an enabled method of that type exists in some zone; `activeOnly=1` lists only those. Save the chosen `id`s in `allowedShippingMethodIds` as before, e.g. `["flat_rate_per_order", "fedex"]`: the coupon then applies to that kind of method in every zone (a flat rate per order of the US zone and of the Afghanistan zone both match). Coupons saved with method ids keep matching those exact methods; ids are still accepted. `perMethod=1` returns the previous per-zone list (`id` = method id). Checkout keeps sending `method_id` / `shippingMethodId`: the backend finds its type.
- **Minimum purchase is required (dashboard):** `minimumPurchase` is required for every coupon type on `POST /dashboard/coupons/add-couponcode` and, when sent, on `PUT /dashboard/coupons/update-couponcode/{id}` (a number, 0 or more; 0 = no minimum). Empty or null returns 422 `Minimum purchase is required. Enter 0 for no minimum.` Leaving it out of an update keeps the saved value. The dashboard form should validate the same way.
- **Location / shipping-method limits are checked when applying:** send the shopper's shipping address and method to `apply-couponcode` (and to the `get-couponcode` check) so `This coupon is not available for your shipping address.` / `...for the selected shipping method.` comes from there instead of first from order-calculate. The order-calculate payload can be sent as it is: `destination` {`country_code`, `state`, `postal_code`}, `method_id`, `destinations[]` (multi-address, each address checked), `products[]` (as `cart`), `coupon` {`id`, `couponCode`} (as `couponCode`), `selectedCurrency.id` (as `currencyId`), `manualDiscount` (a coupon set to exclude cart-level discounts then fails here too). The existing keys (`couponCode`, `countryCode`, `state`, `postalCode`, `shippingMethodId`, `cart`, `currencyId`) still work and win. Without any of them, the shipping saved for the cart (`POST /web/cart/add/shipping-by-rate`) is used. Apply returns 400 `Please click 'Estimate Shipping & Tax' before applying a coupon code with free/discounted shipping.` (BigCommerce's message) when what the coupon needs is missing: a coupon limited by location without the country, or without the state / ZIP its allowed locations require; a coupon limited by shipping method, or a `free_shipping` / `shipping_discount` coupon, without a shipping method id. It is reported only after every other rule passed. Product coupons without location / shipping limits need no address or method. If the cart, address, method or currency changes after applying, order-calculate checks again: on a coupon error there, remove the coupon (`DELETE my-coupon-usage`) and show the message.
- **Dashboard order creation uses the same checks:** `GET /api/dashboard/coupons/get-couponcode-dashboard` (existing) and the new `POST /api/dashboard/coupons/apply-couponcode-dashboard` (same endpoint, JSON body) check the coupon like the storefront apply: location and shipping-method limits, `Please click 'Estimate Shipping & Tax' before applying a coupon code with free/discounted shipping.`, minimum purchase, `manualDiscount`, and currency. They take the same keys as the storefront apply: `couponCode`, the required `email` (customer), `cart[]` or `products[]` (dashboard order-calculate shape), `countryCode` / `state` / `postalCode` / `shippingMethodId`, or `destination` + `methodId` / `method_id`, or `destinations[]`, and `currencyId` / `selectedCurrency.id`. Access: a dashboard login Bearer token of the store owner, or of a staff member (any role) with Add Order or Coupon Codes (`permission:add_order,coupon_codes` on the POST route and on `coupon-usage/remove`; the GET route keeps `permission:coupon_codes`). Customer accounts get 403. The dashboard has no cart, so no saved cart shipping is read: send the address and method chosen on the order form, apply the coupon after shipping is chosen, and on a coupon error from `POST /api/dashboard/orders/order-calculate` (422) remove the coupon (`DELETE /api/dashboard/coupons/coupon-usage/remove`).
- **Empty cart removes the coupon:** when the cart becomes empty (`DELETE /web/cart/delete/{id}` of the last item, or `DELETE /web/cart/clear-all`), the backend removes that cart's pending coupon. When the first product is added to an empty cart (`add-cart`, `add-by-sku`), a pending coupon left over from an earlier cart is removed too. `GET my-coupon-usage` then returns `data: null`. A draft cart only loses its own draft's coupon. The storefront must not keep showing a coupon from its own local state after the cart was emptied: drop it, or re-read `GET my-coupon-usage`.
- **Auth:** Optional. Bearer, or `X-Session-ID`. One of them is required (see errors).
- **Headers:** `X-Store-Hash`, and `Authorization` or `X-Session-ID`.
- **Rate limit:** `throttle:30,1` (30 requests per minute).
- **Query parameters** (read with `$request->input`, so they can be sent as query parameters):

| name | type | required | notes |
|---|---|---|---|
| couponCode | string | yes | Matched against `coupon_code.couponCode` of this store. |
| productIds | int[] or comma string or JSON string | conditional | Required when the coupon is limited to products or categories. Alias `product_id`. |
| cart | array of `{productId \| product_id, quantity}` | no | Used for product ids when `productIds` is absent. **The minimum-purchase check runs only when `cart` is sent**, using catalog `price` × quantity in the default currency. |
| countryCode, state, postalCode | string | no | Checked against the coupon's location limits when sent. |
| shippingMethodId | integer | no | Checked against the coupon's shipping-method limits when sent. |
| shippingCost | number | no | Shipping cost in the default currency. Used only for `calculatedDiscount` / `shippingDiscount` of `shipping_discount` and `free_shipping` coupons; defaults to 0. |
| currencyId (or currencyCode) | integer (string) | no | **New.** The shopper's selected currency. When sent, a coupon of another currency is rejected here (see `currencyCode` below), and catalog prices and `shippingCost` are converted into its charge currency, so `calculatedDiscount`, `itemDiscount` and `shippingDiscount` are in that currency. A display-only currency counts as the store default currency, as at checkout. When omitted, the store default currency is assumed. |

- **Request body:** None.
- **Success response:** `200`. `data` is the raw `coupon_code` row. Its columns are camelCase in the database, apart from `store_id`, `created_at` and `updated_at`.
```json
{
  "status": true,
  "message": "Coupon is valid.",
  "data": {
    "id": 9, "store_id": 4,
    "couponCode": "SAVE10", "couponName": "10% off",
    "discountType": "percentage_discount", "discountAmount": 10, "minimumPurchase": 0,
    "enabled": true, "expiration": "2026-12-31",
    "appliesToCategories": false, "appliesToProducts": true,
    "categoryIds": [], "productIds": [145, 146],
    "excludeCartDiscounts": false,
    "limitByLocation": false, "limitByShipping": false,
    "limitTotalUses": false, "limitUsesPerCustomer": true,
    "maxTotalUses": null, "maxUsesPerCustomer": 1,
    "allowedLocations": null, "allowedShippingMethodIds": null,
    "currencyCode": "USD",
    "created_at": "...", "updated_at": "...",
    "applicableProductIds": [145],
    "calculatedDiscount": 10.0, "itemDiscount": 10.0, "shippingDiscount": 0.0,
    "freeShipping": false
  }
}
```
  - `discountType` is one of `per_total_discount`, `per_item_discount`, `percentage_discount`, `shipping_discount`, `free_shipping`.
  - `applicableCategoryIds` is present only for category coupons. `applicableProductIds` is present only for product coupons.
  - Amounts are in the store default currency.
  - **Currency (new):** `currencyCode` is the currency the coupon was created in (the store default currency on its creation day; existing coupons were given the store's default currency when the column was added). Its amounts are in that currency, and **it applies only to orders charged in that currency**. In any other charge currency, every endpoint (this one when `currencyId` is sent, order-calculate, place-order, dashboard orders, draft orders) rejects it with `This coupon can only be used for orders in USD.` (the coupon's code). A display-only currency is charged in the store default currency, so the coupon applies there when it is in the default currency. Admin coupon responses (add, list, show, update) also return `currencyCode`. Saving the coupon from the dashboard edit form (`PUT /dashboard/coupons/update-couponcode/{id}`) sets `currencyCode` to the store default currency of that moment (e.g. USD → GBP after the default changed; the amount number is kept, not converted). The enable/disable toggle does not change it.
  - **Advanced limits at checkout:** "Limit by location" checks the shipping address (country; with states: country and state code such as `CA`; with ZIP codes: country and ZIP, `*` / `?` wildcards). "Limit by shipping" checks the chosen shipping method (`method_id`). In a multi-address order, **every** destination must pass both, using its server-resolved address and method; order-calculate and place-order reject otherwise (422).
  - **Coupon amounts are in the coupon's currency.** In an order in that currency they are used as they are, never converted: a GBP 10 "each item" coupon takes GBP 10 off each item of a GBP order, also after the store default currency changed (e.g. to USD). The minimum purchase works the same way. While the coupon's currency is the store default (the usual case), nothing changes: the rate is 1.
  - **New fields (added, existing fields unchanged):** `calculatedDiscount`, `itemDiscount` and `shippingDiscount` are the discount for the products sent, by the coupon's type (same `CouponDiscountCalculator` as checkout; catalog prices; quantities from `cart`, else 1 each; shipping from `shippingCost`). They are `null` when no products were sent. `freeShipping` is `true` for a `free_shipping` coupon. For display only: the charged discount is the `convertedCouponDiscount` that order-calculate returns.
  - Discount types: `per_total_discount` = amount off the items subtotal (once per order, at most the subtotal); `per_item_discount` = amount off each eligible unit (at most its price); `percentage_discount` = percent off the eligible items; `shipping_discount` = amount off shipping only (at most the shipping cost); `free_shipping` = the whole shipping cost. The minimum purchase (items subtotal) applies to every type.
- **Errors:**

| status | message / body | when |
|---|---|---|
| 400 | `Store not selected or token invalid.` | |
| 400 | `CouponCode or ID is required` | `couponCode` is missing. |
| 404 | `Invalid coupon code` | Not found for this store. |
| 400 | `This coupon is not enabled.` / `This coupon has expired.` | |
| 400 | `Product IDs are required to apply this coupon.` | The coupon is limited to products or categories and no ids were sent. |
| 400 | `This coupon is not applicable to the products in your cart.` | No product or category matches. |
| 400 | `This coupon can only be used for orders in USD.` | `currencyId` / `currencyCode` was sent and its charge currency is not the coupon's currency. Order-calculate and place-order return the same message with 422. |
| 400 | One of: `A minimum purchase of X is required to use this coupon.` (X with the order currency's symbol and the currency's decimals, e.g. `$100.000000` at 6 decimals; `USD 100.000000` when the store has no such currency set up), `This coupon cannot be combined with other discounts.`, `This coupon has reached its usage limit.`, `You have already used this coupon.`, `This coupon is not available for your shipping address.`, `This coupon is not available for the selected shipping method.` | A `CouponDiscountCalculator` rule failed. |
| 400 | `Token or X-Session-ID is required` | No identity. This is checked **after** the rule checks. |
| 429 | Laravel throttle response | More than 30 calls per minute. |
| 500 | `Something went wrong` + `error` | |

- **Frontend notes:**
  - **Contract change:** the GET no longer records the coupon. A storefront that relied on it to remember the coupon (my-coupon-usage) or to apply it to a draft must call `POST /coupons/apply-couponcode` when the shopper applies the code. Usage limits count placed orders, not usage rows, so limits are unaffected.
  - A valid response here does not guarantee the discount at placement. Order-calculate and place-order re-check every rule with the real cart, destination and shipping method.
  - Remove a coupon with `DELETE /api/web/coupons/my-coupon-usage/{id?}` (not detailed here).
- **Source:** `CouponCodeController@showWebCouponCode` (app/Http/Controllers/api/Admin/CouponCodeController.php:872), `checkCouponRules` (:401), `CouponDiscountCalculator`.

#### GET /api/web/customer-discounts
- **Purpose:** For a signed-in customer, return the coupon and manual discount of the **active draft order** (merchant quote). With a normal cart it returns zeros.
- **Auth:** **Bearer required.** The route has no `auth:sanctum` middleware, but the controller returns 401 without a user.
- **Headers:** `X-Store-Hash`, `Authorization`.
- **Query parameters:** None.
- **Request body:** None.
- **Success response:** `200`
```json
{ "status": true, "message": "Discounts retrieved successfully", "data": { "customerId": 77, "couponCode": "VIP5", "discountAmount": 5, "manualDiscount": 12.5, "orderId": 3021 } }
```
  - With a normal cart (no active draft): `{ "customerId": 77, "couponCode": null, "discountAmount": 0, "manualDiscount": 0 }`, with no `orderId`.
  - Amounts are floats rounded to the draft order's currency decimals.
- **Errors:**

| status | message / body | when |
|---|---|---|
| 400 | `Store not selected` | |
| 401 | `User not authenticated.` | No valid token. |
| 401 | `Invalid or expired token` | The draft quote token cannot be decoded. |
| 403 | `Unauthorized draft access.` | The token's store or user does not match. |
| 404 | `Draft order not found in token.` / `Order not found` | |
| 500 | `Failed to retrieve discounts` + `error` | |

- **Frontend notes:** This is only relevant to draft-quote checkouts. It is display information only. Order-calculate and place-order read the draft's manual discount on the server ("never read from the request"). `orderId` is the internal `orders.id`. Do not show it as the order number.
- **Source:** `OrderController@getCustomerOrderDiscounts` (app/Http/Controllers/api/Web/OrderController.php:~7216).

---

#### Mismatches / caveats

1. **`PUT /cart/update/{id}` returns 500 for validation errors.** `ValidationException` is caught by `catch (Exception)`, so a quantity of 0 or a missing quantity gives `500 "Failed to update cart item"` with the validation text in `error`. Other cart endpoints return 422. **Fixed:** now 422 `{status:false, message:"Validation failed.", errors}`.
2. **`PUT /cart/update/{id}` has no stock check**, while add-cart and add-by-sku have one. Min/max checks look only at the request quantity, never at the accumulated cart quantity on add. **Fixed:** update now applies the add-cart stock rule to the new quantity. (Min/max on add still check the request quantity only: unchanged, not in scope.)
3. **`POST /cart/add-cart` does not check purchasability.** It skips `visible_on_storefront`, `purchasability_status`, price > 0 and `allow_purchase`, and does not scope the product lookup to the store (`exists:products,id`, `Product::find`). `add-by-sku` does all of these checks. **Fixed:** add-cart now uses the store-scoped, visible-only lookup and the same call-for-price / allow_purchase checks (shared helper). **Requires decision:** products with NULL `purchasability_status` (dashboard products saved without the field) are now rejected by add-cart, as add-by-sku already did.
4. **Inconsistent saved-rate invalidation.** add-by-sku on a normal cart deletes only a saved rate whose `cart_ids` contains the new row id, so an existing saved rate survives a new item. add-cart and update delete the context's rate. **Requires decision:** unchanged (not in the assigned findings); add-by-sku still leaves an older saved rate in place.
5. **Inconsistent message punctuation.** Some messages end with a period and some don't: `Item added to cart successfully.` (add-cart) vs `Item added to cart successfully` (add-by-sku), and `Validation failed.` vs `Validation failed`. Do not match on message text. **Requires decision:** unchanged; message texts were kept for compatibility.
6. **Mixed key casing.** **Fixed (2026-12-10, breaking):** these responses now return camelCase keys only (`deletedItems`, saved-rate `methodId`/`rate.*`, checkout-form top level, every shipping-rate key); the snake_case duplicates were removed (§0). The coupon response is unchanged.
   - Checkout-form responses are raw snake_case model columns.
   - Shipping rates are snake_case with camelCase `shippingCharge`, `handlingFee`, `showHandlingFeeSeparately`, `chargeTotal`, `chargeCurrency` and `isDisplayOnlyCurrency`.
   - The coupon response is a raw model with camelCase columns plus `store_id`, `created_at` and `updated_at`.
7. **The docs disagree with the code on shipping rate keys.** `docs/currency-module-frontend-integration.md` §C.6 says rates use camelCase `totalCharge` ("formerly `total_charge`"). The code (`CheckoutShippingController`, `ShippingRateService::responseRate`) and `docs/shipping-module-frontend-integration.md` return snake_case `total_charge`. Code wins. **Fixed:** `docs/currency-module-frontend-integration.md` corrected (snake_case keys, camelCase aliases now also returned).
8. **Default currency differs between endpoints.** `get-shipping-rates` defaults `currency` to **`USD`** when it is omitted. `add/shipping-by-rate` defaults to the **store default currency**. `payment-methods` defaults to the enabled default currency. Always send `currency`. **Fixed:** get-shipping-rates now defaults to the store's enabled default currency (USD only when none).
9. **Place-order and order-calculate map `destination.countryCode` but not `destination.postalCode`** to snake_case. The rates endpoint and `CheckoutShippingQuoteService` accept both spellings. Send `postal_code` to place-order and order-calculate. **Requires decision:** OrderController (coordinator's area), not changed here.
10. **The saved cart shipping rate is not used by checkout.** Order-calculate and place-order ignore `cart_shipping_rates` and require `methodId`, `serviceType` and `destination` in the request. For a signed-in normal cart, the saved rate is not deleted after an order. **Fixed (cleanup method) / by design (UI-only):** checkout stays server-quoted and the saved rate is documented as UI-only. `CartContextService::clearSavedShippingRate()` deletes a signed-in shopper's rate; it takes effect once place-order calls it.
11. **`GET /currencies` uses the dashboard format** (`storeId`, `autoUpdate`, `rateSource`, `rateLastError`, `rateLastAttemptAt`, `rateMode`, `enabled`, `createdAt`). The other storefront currency endpoints use the smaller storefront format. Internal tracking fields are exposed publicly. **Fixed:** storefront currency object + `enabled`, `autoUpdate`, `rateMode`; internal fields removed.
12. **Laravel's default validation body.** `GET /currencies/for-country`, `GET /currencies/convert` and `POST /checkout-form/save` call `$request->validate()` without a try/catch. Errors come back in Laravel's default format (`{"message","errors"}`, no `status` key) and only when `Accept: application/json` is sent. **Fixed for checkout-form** (standard 422 body); **Requires decision** for currencies (still Laravel's default 422 body; status code was already correct).
13. **Coupon lookup has a side effect.** `GET /coupons/get-couponcode` creates `coupon_usages` rows, and for drafts it changes the draft order. The identity check (`Token or X-Session-ID is required`) runs only after all coupon rule checks. Its minimum-purchase check uses default-currency catalog prices and runs only when `cart` is sent. **Fixed:** GET is read-only; the write moved to new `POST /coupons/apply-couponcode`. Identity check now runs right after the rule checks (same 400). Minimum-purchase behaviour unchanged.
14. **`GET /customer-discounts` exposes the internal `orders.id`** as `orderId`, and has no route-level `auth:sanctum` (the controller enforces it). **Requires decision:** OrderController, not in this area.
15. **Wallet methods can be listed as standalone entries.** `apple_pay` and `google_pay` exist in the payment catalog and are listed if the merchant enables and configures them. Place-order does not treat them as offline, so it would require a Stripe `paymentMethodId`. The intended storefront flow for these standalone entries is not determined from code. Stripe wallets are normally exposed via `stripe.paymentOptions`. **Requires decision:** not in this area.
16. **`payment-methods` `data.currency`** echoes the query value (`null` when omitted), while `chargeCurrency` is resolved. `storeId` (the tenant store id) is exposed but must not be sent back. **Requires decision:** not in this area.
17. **Namespace casing.** `CheckoutFormDataController` declares `namespace App\Http\Controllers\Api\Web` (capital `Api`) and `CheckoutShippingController` declares `App\Http\Controllers\API\FedEx`, while `routes/api.php` imports `api\...`. This works on case-insensitive filesystems or with an optimized classmap. Not determined from code whether it autoloads on a case-sensitive production host without a classmap. **Requires decision:** unchanged (renaming namespaces is out of scope).
18. **Guest session ID is stored raw.** The cart, checkout-form and coupon endpoints store `X-Session-ID` verbatim, quotes included. Send exactly the same string on every call. Only place-order normalizes it, and only the post-order cleanup matches the quoted and unquoted spellings. **Fixed:** cart, checkout-form, shipping rates, saved rate, coupons and cart transfer normalize via `App\Support\GuestSession`; old quoted rows are still matched.
19. **`GET /cart/list` `perPage` has no upper bound.** **Requires decision:** unchanged (not assigned).
20. **Checkout-form rows expire after 24 hours on read.** GET deletes a row that has not been updated for 24 hours. **Requires decision:** unchanged (existing behaviour).

### 8.3 Order calculation and order placement

These two endpoints price the checkout and place the order. Both price the cart **only from server data**: product catalog prices, the store's currency settings, server-quoted shipping, coupon rules and, for merchant quotes, the server-side draft. A client value for prices, exchange rate, shipping cost or discount is never used as the amount. `order-calculate` returns the total in the same form (`amount`, integer minor units) that `place-order` checks. The frontend should therefore always send `data.amount` from the last `order-calculate` as `amount` to `place-order`.

Shared pricing rules (from `App\Services\CheckoutPricing`, `App\Services\CurrencyConverter`):

- Catalog prices are in the store default currency. `currencies.exchange_rate` means "1 default = X of this currency". The default currency always has rate 1.
- The rate used is the **store's own** rate. `selectedCurrency.exchangeRate` from the request is required by validation but **ignored**. A non-default currency without a valid rate fails with 422.
- Line total = `round_half_up(convert(catalogPrice) × quantity, currencyDecimals)`. Currency decimals come from `currencies.decimal_places`, or from the Stripe minor unit for that code when the column is unset.
- **Display-only currency.** A currency with `is_transactional = false` that is not the default is display-only. Totals are then calculated and charged in the **store default currency**, and the selected currency is only used for display.
- `amount` is in the payment provider's (Stripe's) minor unit. That is cents for USD, yen for JPY (0 decimals), and 3-decimal units for KWD/BHD/etc. ISK and UGX are whole units sent ×100. The total is first rounded to "card precision" = `min(currency decimals, Stripe exponent)`.
- Final total = Σ lines + shipping − coupon discount − draft manual discount. A negative total becomes 0.

---

#### POST /api/web/orders/order-calculate

- **Purpose:** Price a checkout without writing an order. It returns the authoritative total (`amount` in minor units) that `place-order` will accept, the per-line prices, the server-quoted shipping rate and the coupon discount. When `orderId` is sent it can also write an `order_calculations` row (see below).
- **Auth:** Optional. Guests can call it. A Bearer token matters in two cases: (1) coupon per-customer limits use the signed-in user id/email; (2) when the signed-in shopper has a merchant quote loaded (see "Draft orders / quotes"), that draft's manual discount is applied.
- **Headers:** `X-Store-Hash` (required). `Content-Type: application/json`, `Accept: application/json`. `Authorization: Bearer …` (optional). `X-Session-ID` is not read by this method.
- **Query parameters:** None.

**Request body (single address, with a shipping quote):**
```json
{
  "isMultiAddress": false,
  "selectedCurrency": { "id": 1, "exchangeRate": 1 },
  "products": [ { "product_id": 12, "quantity": 2 } ],
  "methodId": 3,
  "serviceType": "FEDEX_GROUND",
  "destination": { "countryCode": "US", "state": "CA", "city": "Los Angeles", "postal_code": "90001" },
  "coupon": { "id": 5, "couponCode": "SAVE10" },
  "orderId": "0004"
}
```

**Request body (multi-address):**
```json
{
  "isMultiAddress": true,
  "selectedCurrency": { "id": 1, "exchangeRate": 1 },
  "destinations": [
    {
      "methodId": 3,
      "serviceType": "FEDEX_GROUND",
      "destination": { "country_code": "US" },
      "products": [ { "product_id": 12, "quantity": 1 } ]
    },
    {
      "methodId": 4,
      "destination": { "country_code": "GB" },
      "products": [ { "product_id": 13, "quantity": 1 } ]
    }
  ]
}
```

| Field | Type | Required | Notes |
|---|---|---|---|
| `isMultiAddress` | boolean | yes | Chooses between `products` (false) and `destinations` (true). |
| `selectedCurrency` | object | yes | |
| `selectedCurrency.id` | integer | yes | Must be an **enabled** currency of this store. Otherwise 404 `Currency not found`. |
| `selectedCurrency.exchangeRate` | numeric | no | Optional (no longer required). Accepted for compatibility and **ignored**: the store's rate is used. |
| `products` | array (min 1) | when `isMultiAddress=false` | |
| `products.*.product_id` | integer | yes | Must exist in `products` (validation `exists:products,id`), then must belong to this store. Otherwise 422 `Product not found.` |
| `products.*.quantity` | integer ≥ 1 | yes | **snake_case only** (`productId` is not accepted). |
| `methodId` / `method_id` | integer | no | Shipping method id. Both spellings are accepted: `method_id` wins if both are sent. `methodId` must be ≥ 1. |
| `serviceType` / `service_type` | string | no | Narrows the match when the method returns several services (e.g. FedEx). `service_type` wins if both are sent. |
| `destination` | object | required with `method_id`/`methodId` | |
| `destination.country_code` / `destination.countryCode` | string(2) | no | `countryCode` is copied to `country_code` when only it is sent. |
| `destination.state` | string ≤255 | no | |
| `destination.city` | string ≤255 | no | |
| `destination.postal_code` / `destination.postalCode` | string ≤50 | no | Either spelling (`postal_code` wins if both are sent). |
| `destinations` | array (min 1) | when `isMultiAddress=true` | |
| `destinations.*.products` | array (min 1) | yes | Each item needs `product_id` (integer, exists) and `quantity` (integer ≥1). |
| `destinations.*.methodId` / `method_id` | integer ≥1 | no | Can also come from `destinations.*.shippingData.methodId`/`method_id`, or from a numeric `destinations.*.shippingMethod`. |
| `destinations.*.serviceType` / `service_type` | string ≤255 | no | Can also come from `shippingData.serviceType`/`service_type`. |
| `destinations.*.destination` | object | no | `country_code`/`countryCode` (2), `state`, `city`, `postal_code`/`postalCode`. All are kept and used for the quote, exactly as in `place-order`. |
| `destinations.*.country`, `.state`, `.city`, `.zip` | string | no | Address fallback for the quote when `destination` is absent (same as `place-order`). |
| `destinations.*.shippingCost` | numeric ≥0 | no | Ignored. Replaced by the server quote. |
| `destinations.*.shippingMethod`, `destinations.*.shippingData` | any | no | Used only as the fallback sources for method/service/destination listed above. |
| `coupon` | object | no | |
| `coupon.id` | integer | required with `coupon` | Must match an **enabled** coupon of this store with exactly this `couponCode`. Otherwise 404 `Invalid coupon`. |
| `coupon.couponCode` | string | required with `coupon` | |
| `shippingCost` | numeric | no | Not used as the fee. If it is non-zero and no method/destination is sent, the request fails with 422. |
| `discountAmount` | numeric | no | Validated, **ignored**. |
| `manualDiscount` | numeric | no | Validated, **ignored** on the storefront. Dashboard endpoint only: starts a session (without `sessionToken`) or updates it (with `sessionToken`); ≥ 0, in the selected currency. Ignored with `orderId`. |
| `type` | string | no | Accepted and **ignored**. `web/orders/order-calculate` is always storefront; dashboard order creation uses `POST /api/dashboard/orders/order-calculate`. |
| `sessionToken` | string ≤ 128 | no | Dashboard endpoint only: the manual discount session token returned when the session started. |
| `orderId` | string of 1–20 digits | no | Regex `^\d{1,20}$`. A draft's internal id or a placed order's number (leading zeros kept, e.g. "0004"). A calculation row is written only when the order belongs to the **signed-in caller** in this store; otherwise it is ignored (`data.calculationRecorded: false`). |

**Shipping rules (single address):**
- `method_id` and `destination` both present: the rate is re-quoted on the server (`ShippingPackageBuilder` + `ShippingRateService::getCheckoutShippingRates` in the charge currency). The match is on `method_id`, and also on `service_type` when it is sent. `shippingCost` = the matched rate's `total_charge`.
- Only one of them present: 422.
- Neither present, `shippingCost` 0 or missing: shipping = 0 (a pre-selection preview).
- Neither present, `shippingCost` non-zero: 422.

**Multi-address:** each destination is quoted through `CheckoutShippingQuoteService`, and shipping = the sum of the destination quotes.

**Coupon:** calculated by `CouponDiscountCalculator` on the converted lines, the shipping cost and the destination. It checks enabled, expiry, product applicability, minimum purchase, combinability with a manual discount, usage limits, location and shipping method. An invalid coupon makes the whole call fail with 422 (it is not silently dropped).

**`order_calculations` write.** It happens only when `orderId` is filled **and** names an order of this store owned by the signed-in caller (`orders.user_id` = token user): a draft by internal id or a placed order by number. Guests and other shoppers never write rows. A new row is created (`order_id`, `store_id`, `currency_id`, `amount_decimal`, `amount_cents`, `shipping_cost`, `manual_discount`, `converted_coupon_discount`, `currency`, `coupon`, `matched_rate` (the full rate), `items`, `payload` = the full request). There is one exception: no row is written when `orderId` is the number of a **placed** order (`is_draft = 0`) that already has a calculation row (`place-order` writes that row). For drafts, every call adds a new row.

**Success response:** `200`
```json
{
  "status": true,
  "data": {
    "amount": 5498,
    "amountDecimal": 54.98,
    "currency": { "id": 1, "code": "USD", "name": "US Dollar", "symbol": "$", "exchangeRate": "1.000000" },
    "displayCurrency": { "id": 1, "code": "USD", "name": "US Dollar", "symbol": "$", "exchangeRate": "1.000000" },
    "isDisplayOnlyCurrency": false,
    "displayAmountDecimal": 54.98,
    "displayShippingCost": 9.99,
    "coupon": { "id": 5, "couponCode": "SAVE10", "discountAmount": 10, "discountType": "percentage" },
    "manualDiscount": 0,
    "convertedCouponDiscount": 5,
    "shippingCost": 9.99,
    "shippingCostAfterDiscount": 9.99,
    "couponType": "percentage",
    "matchedRate": {
      "methodId": 3,
      "methodType": "flat_rate",
      "displayName": "Flat Rate",
      "currency": "USD",
      "transitDays": null,
      "deliveryDate": null,
      "serviceType": "flat_rate",
      "isFedex": false,
      "totalCharge": 9.99,
      "shippingCharge": 9.99,
      "handlingFee": 0,
      "showHandlingFeeSeparately": false
    },
    "items": [
      {
        "productId": 12,
        "name": "Widget",
        "sku": "W-1",
        "basePrice": "24.99",
        "convertedPrice": 24.99,
        "quantity": 2,
        "lineTotal": 49.98
      }
    ]
  }
}
```
Field meaning:
- `amount`: **integer, Stripe minor units, in the charge currency** (`currency`). Send this to `place-order` as `amount`.
- `amountDecimal`: the total rounded to the charge currency's own decimals.
- `currency`: the **charge** currency. `exchangeRate` is a string with 6 decimals (the store's rate).
- `displayCurrency`: the currency the shopper selected. It differs from `currency` only when `isDisplayOnlyCurrency` is true. `displayCurrency.exchangeRate` is the stored rate of the selected currency (string, 6 decimals).
- `displayAmountDecimal`, `displayShippingCost`: the charge amounts converted to the display currency (`amount × displayRate ÷ chargeRate`), rounded to the display currency's decimals. Show these when `isDisplayOnlyCurrency` is true.
- `coupon`: `null` when no coupon was sent. `discountAmount` is the coupon's configured value (not the money discount), and `discountType` is the stored type.
- `convertedCouponDiscount`: the coupon's money discount in the charge currency (products and shipping parts together).
- `manualDiscount`: the draft manual discount in the charge currency (0 unless a merchant quote is loaded for the signed-in shopper).
- `shippingCost`: in the charge currency. The shipping cost **before** the coupon (unchanged).
- `shippingCostAfterDiscount` (new): `shippingCost` minus a `shipping_discount` coupon (never below 0), `0` with a `free_shipping` coupon, otherwise equal to `shippingCost`. Example: shipping GBP 25.78 with a GBP 10 shipping coupon gives `shippingCost` 25.78, `shippingCostAfterDiscount` 15.78, `convertedCouponDiscount` 10. The total stays `amountDecimal`.
- `matchedRate`: single-address with a quote: one rate object with snake_case keys, without the record-only keys `shipping_charge`, `handling_fee`, `show_handling_fee_separately`, `breakdown`, `decimals`, and with camelCase `shippingCharge`, `handlingFee`, `showHandlingFeeSeparately` added. Multi-address: a **list** of such objects, one per destination. Otherwise `null`.
- `items[]`: camelCase. `basePrice` is the raw `products.price` column (a decimal string as Eloquent returns it), not necessarily the catalog price used (`ShippingPackageBuilder::catalogPrice`, which may be a sale price). `convertedPrice` is the unit price in the charge currency, and `lineTotal` is the line total in the charge currency.

**Errors:**

| Status | Body (`message`) | When |
|---|---|---|
| 422 | `{status:false, message:<first error>, errors:{…}}` | Validation failed (unknown product id, bad quantity, missing currency, bad `orderId`…). Error keys are as sent (e.g. `products.0.product_id`). |
| 400 | `Store not selected` | No store resolved. |
| 404 | `Currency not found` | `selectedCurrency.id` is not an enabled currency of this store. |
| 422 | `Store default currency is not configured.` | Display-only currency selected, and the store has no enabled default currency. |
| 422 | `The selected currency has no valid exchange rate.` | Charge currency has no usable rate. |
| 404 | `Invalid coupon` | `coupon.id` + `couponCode` do not match an enabled coupon of this store. |
| 422 | `Both a shipping method and destination are required to quote shipping.` | A method (`methodId` / `method_id`) was sent without a `destination` (single address). A `destination` **without** a method is not an error: the address is entered but no shipping method is chosen yet, so the total is calculated with shipping `0` and `matchedRate` `null` (before this change it returned this 422). `place-order` still requires both. |
| 422 | `A server-quoted shipping method and destination are required for non-zero shipping.` | `shippingCost` ≠ 0 without method + destination. |
| 422 | `The selected shipping method is not available for this destination.` | No server rate matched the method (and service). |
| 422 | `Shipping rates could not be converted to the selected currency.` | Rate conversion failed (single address). |
| 422 | `Invalid product allocation for shipping quote.` / `A checkout product is unavailable for shipping quote.` | Package builder rejected the products. |
| 422 | `Destination N: <reason>` | Multi-address quote failed for destination N (1-based). `<reason>` is one of: `A valid server-resolved shipping method is required.`, `A destination country is required to verify shipping.`, `Shipping rates could not be converted to the selected currency.`, `Shipping is unavailable for this destination and order.`, `The selected shipping method is not available for this destination.`, or a package-builder message. |
| 422 | `{status:false, message:"Product not found.", productId:<int>}` | Product exists but belongs to another store. |
| 422 | coupon message | Coupon rejected by the calculator: `This coupon is not enabled.`, `This coupon has expired.`, `Product IDs are required to apply this coupon.`, `This coupon is not applicable to the products in your cart.`, `A minimum purchase of X is required to use this coupon.`, `This coupon cannot be combined with other discounts.`, `This coupon has reached its usage limit.`, `You have already used this coupon.`, `This coupon is not available for your shipping address.`, `This coupon is not available for the selected shipping method.` |
| 500 | `{status:false, message:"Calculation failed", error:"An unexpected error occurred. Please try again or contact support."}` | Any other exception. The exception is logged; its text is never returned. |

- **Frontend notes:**
  - Call it again whenever the cart, currency, shipping selection, address or coupon changes. Then pass `data.amount` unchanged to `place-order`.
  - Do not compute totals client-side for payment. The server ignores client prices, shipping fees, discounts and exchange rates.
  - For a display-only currency, show `displayAmountDecimal` / `displayShippingCost` in `displayCurrency`, and tell the shopper that the charge happens in `currency`.
  - Send `orderId` only if you need a calculation record for the signed-in shopper's own draft. It is not needed for normal checkout. `data.calculationRecorded` says whether a row was written.
**Dashboard endpoint: `POST /api/dashboard/orders/order-calculate` (custom item prices)**

A separate endpoint for dashboard order creation, next to `orders/existing-customer` and `orders/new-customer` (middleware `store.hash`, `tenant.dashboard`, `permission:add_order`). `POST /api/web/orders/order-calculate` is storefront only: it never reads an item price and has no dashboard mode (`type` is ignored).

- Same calculation, request body and response as `web/orders/order-calculate`, plus the dashboard parts below; `type` is not needed. Sessions (`manualDiscount` / `sessionToken`), `orderId`, coupon, shipping, currency and multi-address all work the same.
- **Extra: `products[].price`** (and `destinations[].products[].price`): optional, numeric ≥ 0. The unit price staff set in "Customize > Manually set the price for this item", in the charge currency (the same value sent as `products[].price` to `existing-customer` / `new-customer`). The line is priced at it (rounded to the currency's decimals); the coupon applies to it. A line without `price` uses the catalog price. The product's own price is not changed.
- The response shape is unchanged: `items[].convertedPrice` is the custom price and `items[].lineTotal` = price × quantity (`basePrice` stays the catalog price).
- Shipping quotes use the same line prices: a custom `price` counts for price-based shipping conditions (order-total ranges, free-shipping minimums), in order-calculate, `existing-customer` / `new-customer` and `GET /api/dashboard/checkout/get-shipping-rates` alike. It never changes a product's weight, dimensions, fixed shipping cost or free shipping.
- Send the same `products` (with the same `price`) to `existing-customer` / `new-customer` together with `data.amount`. The order items, order list, order detail, invoice and order email then show the custom price.

```json
POST /api/dashboard/orders/order-calculate
Authorization: Bearer 12|dashboard-token…
X-Store-Hash: store-abcdefghijkl

{ "manualDiscount": 10,
  "isMultiAddress": false, "selectedCurrency": { "id": 1 },
  "method_id": 41, "service_type": "flat_rate",
  "destination": { "country_code": "US", "state": "CA", "postal_code": "90001" },
  "products": [ { "product_id": 94612, "quantity": 2, "price": 20 } ] }
```
→ `data.amount` 4250 (2 × 20.00 + 12.50 shipping − 10.00), `data.items[0].convertedPrice` 20.

**Dashboard order creation: amount and shipping** (`POST /api/dashboard/orders/existing-customer`, `POST /api/dashboard/orders/new-customer`)

A placed (non-draft) order is priced exactly as `POST /api/dashboard/orders/order-calculate` prices it, whatever the payment method (Stripe, manual or offline). Send the same order inputs and the `data.amount` order-calculate returned as `amount`.

- Shipping: the selected method (`method_id` / `methodId`, `service_type` / `serviceType`, `destination` in either spelling) is quoted on its own, as order-calculate quotes it. When that method has no rate for the destination the request fails with 422 `The selected shipping method is not available for this destination.` (or `Shipping rates could not be converted to the selected currency.`); it is no longer placed with shipping 0 (which used to surface as `Amount mismatch` with `calculated` missing the shipping).
- Currency: a display-only `selectedCurrency` is charged in the store default currency, at the store's own exchange rate (the default currency always 1), as order-calculate and place-order do.
- `amount` is still verified: a different amount returns 422 `Amount mismatch. Order cannot be placed.` with the server's `calculated` amount.
- Drafts (`isDraft: true`) are unchanged.

**Dashboard order creation: payment methods** (`POST /api/dashboard/orders/existing-customer`, `POST /api/dashboard/orders/new-customer`)

`paymentMethod.method` of a placed (non-draft) order is checked against the store's payment settings for the charge currency, with the storefront's rules. Drafts take no payment and are not checked; draft creation, saving and placement are unchanged.

| `paymentMethod.method` | Accepted when | Order status | Payment record |
|---|---|---|---|
| `stripe`, `credit_card`, `card`, `credit card`, `Credit Card (Via Stripe)` | Stripe is not switched off for the currency (as place-order: 422 `Stripe is not enabled for this currency.`) | `Awaiting Payment` (authorized, captured later), unchanged | Stripe PaymentIntent `authorized`, unchanged. 3D Secure: `status: "requires_action"`, resubmit with `paymentIntentId` (unchanged) |
| An offline method: `bank_deposit`, `cash_on_delivery`, `check`, `money_order`, `pay_in_store`, or its display name (`Cash on delivery`, the store's own label) | The store offers it for the currency (enabled, configured, currency accepted; as the storefront payment list). Otherwise 422 `The selected payment method is not available for this store or currency.` | `Awaiting Payment` (only `manual_payment` creates an order `Awaiting Fulfillment`). `billingInformation.paymentMethod` is the store's configured name of the method (e.g. `Bank deposit` or the merchant's own label), not the code | none, unchanged (recorded when the merchant receives the money) |
| `manual_payment` (new) | Always (staff records the payment) | **`Awaiting Fulfillment`** | `payment_status: "completed"`, no PaymentIntent, `paymentMethod: "manual_payment"`, `description` |
| anything else (`paypal`, `apple_pay`, `google_pay`, unknown names) | Never: 422 `The selected payment method is not available for dashboard orders.` | | |

Manual payment:

```json
"paymentMethod": { "method": "manual_payment", "description": "Paid by bank transfer, ref 42", "emailInvoice": true }
```

- `description` is optional (string, max 1000). It is trimmed and stored on the payment; empty or omitted is stored as `null`. Stripe card fields (`paymentMethodId`, card number, ...) are not needed and are ignored.
- The order shows `paymentMethod: "Manual payment"` (billing information). The order detail (`GET /api/dashboard/orders/show-order/{id}`) `payment` object has `payment_status: "completed"`, `payment_intent_id: null`, and the new keys `paymentMethod` (`manual_payment`, null for Stripe payments) and `description`. Storefront order responses do not include these two keys.
- The timeline gets a `payment_received` event ("Manual payment recorded").

Invoice email (`emailInvoice`): `paymentMethod.emailInvoice` when sent, else the top-level `emailInvoice`, else `true`. When true, the existing order email (the store's order email template, plus the admin copy) is sent once the order is created; when false, nothing is sent. Drafts never send it (unchanged). A mail failure is logged and never fails the order.

Repeated requests: a placed order paid without Stripe (manual payment and offline methods) is deduplicated per staff user like storefront offline checkout. With the same `Idempotency-Key` header (recommended: one key per "Create order" click), or without a key for an identical request within 2 minutes, the response is `200 "Order already placed successfully."` with the first order(s). No second order, payment or email is created. Reusing a key for a different order returns 409 `reason: idempotency_key_reused`. Card orders are deduplicated by their PaymentIntent, as before.

**Orders: shipping charge and handling fee** (every order response: `OrderResource` (dashboard `list-orders`, order detail, order creation responses, customer search orders, storefront `my-orders`), storefront `GET /api/web/orders/order-detail`, `POST /api/web/orders/order-details`, and `GET /api/web/customers/my-orders` (which also gains `shippingCost`))

Three new keys next to the existing `shippingCost` (unchanged: the shipping charged, handling fee included):

| Key | Type | Meaning |
|---|---|---|
| `shippingCharge` | number \| null | The shipping without the handling fee. |
| `handlingFee` | number \| null | The shipping zone handling fee saved with the order's rate (0 when none). `shippingCharge + handlingFee = shippingCost`. |
| `showHandlingFeeSeparately` | boolean | The zone's "Show handling fee separately" setting when the order was placed (false when there is no fee). Show the fee as its own line only when true; otherwise show `shippingCost` as one amount, as before. |

**Money precision:** order money values are rounded to the decimal places the store configured for the order's currency (`currencies.decimal_places`): `shippingCost`, `shippingCharge`, `handlingFee`, `shippingCostAfterDiscount`, `totalAmount`, `discountAmount`, `manualDiscount` (and `total_amount` / `totalAmount` of the my-orders lists). Each keeps its type: decimal strings stay strings (`"23.793000"` → `"23.79"` for a 2-decimal currency, `"23.793"` for 3), numbers stay numbers. `shippingCharge + handlingFee` always equals the shown `shippingCost`. Stored values are never rounded; JSON writes whole numbers without a fraction (`13.0` → `13`).

**Emails and invoices:** the order confirmation (store template `order_email`, the built-in order email and the status-update email) and the PDF invoice show "Shipping" and "Handling fee" as two lines when `showHandlingFeeSeparately` is true, else one shipping line as before; the total is unchanged (the fee is already in it). Store templates get the variables `order.shipping_charge`, `order.handling_fee` and `order.show_handling_fee_separately`; stores using the unedited default template get the new lines with `php artisan transactional-emails:upgrade --apply` (a dry run without `--apply`; edited templates are left alone).

The values come from the server-quoted rate saved with the order (`billing_information.shipping_data`), never from the browser. The fee is part of `shippingCost` and of the order total once; nothing is recalculated when an order is read. Orders placed before the fee was saved, orders with custom shipping, and orders whose shipping amount was edited later return `handlingFee: 0` and `shippingCharge` = `shippingCost` (their totals are unchanged). `null` only when the order has no `shippingCost`. Before placement, the same split is in the rates (`shippingCharge`, `handlingFee`, `showHandlingFeeSeparately`) and in order-calculate `data.matchedRate`.

**Dashboard order creation: custom shipping and "None"** (`POST /api/dashboard/orders/existing-customer`, `POST /api/dashboard/orders/new-customer`, and `POST /api/dashboard/orders/order-calculate` for the total)

Sent in the existing `shippingMethod` object. A configured method keeps working as before (`methodId` / `serviceType` / `destination`).

```json
"shippingMethod": { "method": "custom", "name": "Same-day courier", "cost": 250 }
"shippingMethod": { "method": "none" }
```

| Option | Charged shipping | Saved and returned (`billingInformation`) |
|---|---|---|
| `method: "custom"` | `cost` (required, number ≥ 0, in the order currency), added to the total once. Missing or negative: 422 with `errors["shippingMethod.cost"]`. | `shippingMethod: "custom"`, `shippingData`: `name` (string ≤ 255; `"Custom"` when empty) |
| `method: "none"` | 0 | `shippingMethod: "none"`, `shippingData: "No Shipping Method"` |

- No configured shipping method is looked up or quoted for either option, even when `methodId` is also sent. `shippingCost` is the custom cost (or 0).
- `order-calculate` (dashboard endpoint only, single address) applies the same option, so its `data.amount` is the `amount` to send when creating the order. Amount verification, payment checks and every other validation are unchanged.
- `list-orders`, the order detail and the creation responses return the same `shippingCost`, `billingInformation.shippingMethod` and `billingInformation.shippingData`. Drafts save the option too.
- The storefront ignores both options.

**Dashboard order creation: saving addresses** (`isSaveAddressForBilling`, `isSaveAddressForShipping`)

Each flag saves its address to the customer's addresses (`customer_addresses`, what `customer-address/list` returns) with the rules of `POST /api/dashboard/customer-address/store`: billing = `billingAddress`, shipping = `billingInformation`. An identical address (every field, ignoring case and surrounding spaces) is not saved again, so billing and shipping with the same address make one entry. `type` is `Residential`. The address becomes the default only when the customer has no address yet; existing addresses are never changed. An address without the fields `customer-address/store` requires (first and last name, address line 1, city, country) is not saved, and the order is still placed. A false or omitted flag saves nothing for that address.

**Dashboard endpoint: manual discount sessions**

Used by dashboard order creation (existing-customer and new-customer drafts). Only on `POST /api/dashboard/orders/order-calculate`. A step-by-step Postman guide is in `docs/MANUAL-DISCOUNT-API-TESTING.md`.

- **Authentication on every request.** `Authorization: Bearer <dashboard login token>` (the `token` from `POST /api/auth/login`, the same one `/api/dashboard/*` uses) and `X-Store-Hash`. The token is checked against the central database: it must exist (not revoked), not be expired, belong to a dashboard user (not a customer account), and that user must own the store or be a member with the `add_order` permission in it. No or invalid token → **401** `Dashboard authentication is required.`; no store access or no `add_order` → **403** `You do not have permission to create orders in this store.` The dashboard endpoint never falls back to storefront mode.
- **A session** holds one draft workflow's manual discount on the server (tenant table `pending_manual_discounts`). Its token is generated by the server (64 hex characters), returned **once**, and stored only as a hash. It belongs to that staff member and store: anyone else's token, or another store's, is "not found". One staff member may keep several sessions open at once (several tabs or drafts); each is independent. A session expires 12 hours after its last successful use (`DASHBOARD_MANUAL_DISCOUNT_SESSION_MINUTES`).
- **The mode follows from the fields sent.** There is no other selector:

| Sent | Mode | Discount used |
|---|---|---|
| `manualDiscount`, no `sessionToken` | **Start a session** | The `manualDiscount` sent. The response adds `sessionToken` and `sessionExpiresAt`. |
| `sessionToken`, no `manualDiscount` | **Recalculate** | The session's saved discount. |
| `sessionToken` **and** `manualDiscount` | **Update the discount** | The `manualDiscount` sent, saved to the session once the token is verified. |
| `orderId` (an existing draft) | **Existing draft** | The draft's saved `manual_discount`. `manualDiscount` and `sessionToken` are ignored. |
| none of these | | **422** |

- **Send `manualDiscount` only when the staff member enters or changes the discount.** Omit it (do not send `0` or the current value) on every other recalculation (products, quantities, coupon, shipping, currency): with a `sessionToken`, any `manualDiscount` sent is saved as the new discount.
- Recalculation always uses the latest products, quantities, coupon, shipping and currency from the request, and converts the saved discount to the selected currency. The applied amount is capped at the merchandise total after the coupon.
- A session is created or changed only when the calculation succeeds (200). Each successful use extends it; the response then carries `sessionExpiresAt`.

Start (staff opens "create order" and enters a 10.00 discount):
```json
POST /api/dashboard/orders/order-calculate
Authorization: Bearer 12|dashboard-token…
X-Store-Hash: store-abcdefghijkl

{ "manualDiscount": 10,
  "isMultiAddress": false, "selectedCurrency": { "id": 1 },
  "method_id": 41, "service_type": "flat_rate",
  "destination": { "country_code": "US", "state": "CA", "postal_code": "90001" },
  "products": [ { "product_id": 94612, "quantity": 1 } ] }
```
```json
{ "status": true,
  "data": { "amount": 7811, "amountDecimal": 78.11, "manualDiscount": 10, "…": "…",
            "calculationRecorded": false,
            "sessionToken": "9f0c…64 hex…e1", "sessionExpiresAt": "2026-12-08T22:15:03+00:00" } }
```
- Recalculate (cart, coupon, currency or shipping changed): `{ "sessionToken": "9f0c…e1", …cart fields… }` → `data.manualDiscount` = the saved discount in the selected currency.
- Change the discount: `{ "sessionToken": "9f0c…e1", "manualDiscount": 7.25, …cart fields… }`.
- Existing draft: `{ "orderId": "3021", …cart fields… }` (the draft's `id`). No session is needed; the draft's saved discount is used.

Dashboard-mode errors (in addition to the table above):

| Status | `message` | When |
|---|---|---|
| 401 | `Dashboard authentication is required.` | No, invalid, expired, revoked or customer token |
| 403 | `You do not have permission to create orders in this store.` | No store access or no `add_order` |
| 422 | `sessionToken, manualDiscount or orderId is required.` | None of the three was sent |
| 422 | `The manualDiscount must be 0 or more.` | Negative `manualDiscount` |
| 404 | `Manual discount session not found.` | Unknown or made-up token, or another staff member's or store's session (nothing is saved) |
| 410 | `The manual discount session has expired. Start a new one.` | Expired: start a new session (send `manualDiscount` without `sessionToken`) |
| 404 | `Draft order not found.` | `orderId` is not a draft of this store |

**Creating the draft.** Send the session to the existing save endpoints, `POST /api/dashboard/orders/existing-customer` and `POST /api/dashboard/orders/new-customer`, as `sessionToken`. Nothing else about them changes; `amount` must still match the calculated total.
- The server reads the discount from the session (it must be this staff member's and this store's, and not expired) and writes it to the draft exactly as before (`orders.manual_discount` and the per-product manual discount records). A `manualDiscount` in the body is ignored.
- On success the session is deleted (only that one; the staff member's other sessions stay). Discard the `sessionToken`.
- On failure (validation, amount mismatch, any error) the session is kept unchanged: fix the request and retry with the same `sessionToken`.
- The session is locked while a save is running: a second simultaneous save with it returns **409** `This manual discount session is already being used to create an order.` A lock left by a crashed request lapses after 2 minutes.
- After a successful save the token is gone, so a retried save returns **422** `Manual discount session not found.` and never creates a second discounted draft. Check the drafts list before creating another.
- Expired session: **410** `The manual discount session has expired. Start a new one.`
- No `sessionToken`: the draft has no manual discount.

**After the draft exists nothing changes.** Draft fetching, the draft link (`quoteToken`), `POST /api/web/cart/load-saved-quote` and the draft responses are as before. Staff recalculate a draft with `orderId`; a customer opening the draft link gets the draft's saved discount through the existing cart context.

- **Source:** `App\Http\Controllers\api\Web\OrderController@calculate` (app/Http/Controllers/api/Web/OrderController.php:6710–7127). Services: `CheckoutPricing`, `CurrencyConverter`, `ShippingPackageBuilder`, `FedEx\ShippingRateService` (`getCheckoutShippingRates`, `responseRate`), `CheckoutShippingQuoteService` (multi-address, via `resolveMultiDestinationQuotes` :6641), `CouponDiscountCalculator`, `OrderCalculationRecorder::forOrderNumber`, `trustedDraft` (:6513).

---

#### POST /api/web/orders/place-order

- **Purpose:** Re-price the checkout on the server, take payment, and create the order(s). Payment is either a Stripe PaymentIntent (card / Apple Pay / Google Pay / Link), an offline method, or the completion of a Stripe Checkout Session.
- **Auth:** Optional.
  - **Guest:** the `X-Session-ID` header is **required**. It is trimmed and surrounding `"`/`'` are stripped. After that it must be non-empty, ≤255 characters, and contain no spaces or control characters. Without it the request fails with Laravel's standard 422 (`{"message":"The session id field is required.","errors":{"sessionId":[…]}}`). This check runs outside the controller's try/catch, so it is a real 422.
  - **Signed-in:** `Authorization: Bearer <sanctum token>`. `X-Session-ID` is then optional, and a new authenticated order is not linked to a guest session.
- **Headers:**

| Header | Required | Notes |
|---|---|---|
| `X-Store-Hash` | yes | |
| `X-Session-ID` | guests: yes | Same id as the guest cart. Used for the order's `session_id`, the post-order guest cart/checkout-form cleanup and coupon usage marking. |
| `Authorization` | signed-in shoppers | |
| `Idempotency-Key` | strongly recommended (card **and** offline) | One per checkout attempt. Card: scopes the Stripe idempotency key. Offline: a retry with the same key returns the order already placed. Body field `checkout_id` is a fallback if the header is absent. |
| `Content-Type: application/json`, `Accept: application/json` | yes | |

- **Query parameters:** None.

##### Canonical request (from `tests/Feature/Mysql/StripeCheckoutFlowsTest.php::placeOrder()`)
```http
POST /api/web/orders/place-order
X-Store-Hash: <store hash>
X-Session-ID: guest-session-from-test
Idempotency-Key: checkout-attempt-1
Content-Type: application/json
```
```json
{
  "paymentMethodId": "pm_card",
  "paymentMethod": "card",
  "firstName": "Ada",
  "lastName": "Lovelace",
  "email": "ada@example.test",
  "addressLine1": "1 Test Street",
  "city": "London",
  "state": "LDN",
  "zip": "N1",
  "country": "GB",
  "isMultiAddress": false,
  "amount": 2500,
  "shippingCost": 0,
  "method_id": 1,
  "service_type": "GROUND",
  "destination": { "country_code": "GB" },
  "selectedCurrency": { "id": 1, "exchangeRate": 1 },
  "products": [ { "product_id": 7, "quantity": 1 } ]
}
```
The offline variant (`offlinePayload()` in the same test) drops `paymentMethodId` and sends `"paymentMethod": "Cash on delivery", "paymentMethodCode": "cash_on_delivery"` with the same remaining fields.

##### Request fields

**Payment**

| Field | Type | Required | Notes |
|---|---|---|---|
| `paymentMethodId` | string | **required** for Stripe payments. Optional (nullable) for offline methods and for Checkout Session completion. | A Stripe PaymentMethod id (`pm_…`) created with Stripe.js on the **same Stripe account context** that the backend resolves for this store and currency. Ignored for offline methods (Stripe is never called). |
| `paymentMethodCode` | string ≤100 | no | The **only** way to select an offline method. Compared case-insensitively against the payment catalog (`config/payment_methods.php`). Offline codes: `bank_deposit`, `cash_on_delivery`, `check`, `money_order`, `pay_in_store`. Any other value (`stripe`, `paypal`, `apple_pay`, `google_pay`, an unknown code) or a missing value means the **Stripe flow**, so `paymentMethodId` is required. |
| `paymentMethod` | string ≤100 | **yes** | Display label, stored in `billing_information.payment_method` (e.g. `"card"`, `"Cash on delivery"`). Never used to detect an offline method. |
| `paymentIntentId` | string, starts with `pi_`, ≤255 | no | Send it only when resubmitting after 3D Secure (see below). |
| `savePaymentMethod` | boolean | no | Save the card to the signed-in shopper's Stripe Customer. Allowed only for signed-in customers when the store enables saved cards. Otherwise 422. |
| `checkoutSessionId` | string `cs_…` | no | When present, the request is a **Checkout Session completion**, and none of the other rules in this table apply (see "Checkout Session completion"). |
| `currency` | string(3) | no | Validated, **ignored** by `place-order` (it is used only by `POST /api/web/checkout/stripe-session`). |

**Customer / single address** (`isMultiAddress = false`)

| Field | Type | Required | Notes |
|---|---|---|---|
| `email` | email | **yes** (also for multi-address) | Order email. Lower-cased and trimmed for ownership/coupon checks. |
| `firstName` | string ≤255 | when `isMultiAddress=false` | |
| `lastName` | string ≤255 | when `isMultiAddress=false` | |
| `addressLine1` | string ≤255 | when `isMultiAddress=false` | |
| `companyName` | string ≤255 | no | |
| `phone` | string ≤20 | no | |
| `addressLine2` | string ≤255 | no | |
| `city` | string ≤100 | no | |
| `state` | string ≤100 | no | |
| `zip` | string ≤20 | no | |
| `country` | string ≤100 | no | Free text. Used for the coupon location only when `destination.country_code` is missing. |

**Shipping (single address)** — required in practice

| Field | Type | Required | Notes |
|---|---|---|---|
| `method_id` / `methodId` | integer (`methodId` ≥1) | **effectively yes** | Without method **and** destination: 422 `A valid server-quoted shipping method and destination are required.` `method_id` wins if both are sent. |
| `service_type` / `serviceType` | string | no | Narrows the match. `service_type` wins if both are sent. |
| `destination` | object | required with `method_id`/`methodId` | |
| `destination.country_code` / `countryCode` | string(2) | no (but needed for a real quote) | `countryCode` is copied to `country_code` when only it is sent. |
| `destination.state` / `.city` / `.postal_code` (or `.postalCode`) | string | no | Either postal-code spelling; `postal_code` wins if both are sent. |
| `shippingCost` | numeric | no | **Ignored.** Replaced by the matched rate's `total_charge`. |
| `shippingMethod` | string ≤100 | no | Ignored in practice. Replaced by the matched rate's `service_type`. |
| `shippingData` | any | no | Ignored in practice. Replaced by a server snapshot of the quoted rate. |

**Multi-address** (`isMultiAddress = true`): `destinations` (array, min 1) is required. Each entry:

| Field | Type | Required | Notes |
|---|---|---|---|
| `firstName`, `lastName`, `addressLine1` | string ≤255 | yes | |
| `city` | string ≤100 | yes | |
| `state` | string ≤100 | yes | |
| `zip` | string ≤20 | yes | |
| `country` | string ≤100 | yes | A 2-letter value is used as the quote country when `destination` is missing. |
| `companyName`, `addressLine2` | string ≤255 | no | |
| `phone` | string ≤20 | no | |
| `methodId` / `method_id` | integer ≥1 | no* | *A method must resolve, either from here, from `shippingData.methodId`/`method_id`, or from a numeric `shippingMethod`. Otherwise 422 `Destination N: A valid server-resolved shipping method is required.` |
| `serviceType` / `service_type` | string ≤255 | no | |
| `destination` | object | no | `country_code`/`countryCode` (2), `state`, `city`, `postal_code`. Note: only `country_code` is read by the quote fallback. A `countryCode`-only object is not normalised here. |
| `products` | array min 1 | yes | `product_id` (integer, exists), `quantity` (integer ≥1). |
| `shippingCost`, `shippingMethod`, `shippingData` | | no | Overwritten by the server quote (`shippingCost` = `total_charge`, `shippingMethod` = rate `display_name`, `shippingData` = full rate). |

**Cart, pricing and currency**

| Field | Type | Required | Notes |
|---|---|---|---|
| `isMultiAddress` | boolean | **yes** | |
| `products` | array min 1 | when `isMultiAddress=false` | `products.*.product_id` (integer, `exists:products,id`), `products.*.quantity` (integer ≥1). snake_case keys only. The products come **from the request**, not from the server cart. |
| `amount` | **integer** | **yes** | The total the shopper saw, in **Stripe minor units of the charge currency**: `data.amount` from `order-calculate`. It is compared to the server total, never charged. |
| `selectedCurrency.id` | integer | yes | Enabled currency of this store. |
| `selectedCurrency.exchangeRate` | numeric | no | Optional (was required). Accepted for compatibility, **ignored**: the store's rate is used. |
| `coupon` | object | no | `{ id: integer, couponCode: string }` (both required when `coupon` is sent). |
| `discountAmount` | numeric | no | Validated, **ignored**. |
| `manualDiscount` | numeric | no | Validated, **ignored** (ECOMAPI-05). Only a server-side merchant draft supplies a manual discount. |

**Other order fields (stored as sent)**

| Field | Type | Stored in |
|---|---|---|
| `comments` | string ≤1000 | `orders.comments` |
| `newsletter` | boolean | `orders.newsletter` (default false) |
| `billingSame` | boolean | `orders.billing_same` (default **true**) |
| `isSaveAddressForShipping` | boolean | `orders.is_save_address_for_shipping`. When true and the shopper has a user account, a `saved_addresses` row is written. |
| `isSaveAddressForBilling` | boolean | `orders.is_save_address_for_billing`. Same as above, using Stripe's card billing details when available. |
| `ipAddress` | string ≤45 | `orders.ip_address` (falls back to the request IP) |
| `orderPlaceCountry` | string ≤45 | `orders.order_place_country` |
| `deviceType` | string ≤1000 | `orders.device_type` |
| `userType` | string ≤100 | `orders.user_type` for non-guests (guests always get `"guest"`) |

Alias summary: `methodId`→`method_id`, `serviceType`→`service_type`, `destination.countryCode`→`destination.country_code`, `destination.postalCode`→`destination.postal_code` (top level and inside each `destinations[].destination`). If both spellings are sent, the snake_case one wins. All other keys are accepted only in the casing shown above.

##### Processing order (what the server does)

1. A filled `checkoutSessionId` switches to Checkout Session completion.
2. Guest `X-Session-ID` check (422).
3. The offline method is detected from `paymentMethodCode`.
4. Validation.
5. Store check, then the currency is resolved. A display-only currency is switched to the **charge currency** (the store default). Then the store's exchange rate is read.
6. **Offline:** the method must be offered by the store for the charge currency. It must be enabled and configured under the same rules as the storefront payment list, and for a non-default transactional currency it must be configured specifically for that currency. Otherwise 422. The order status becomes `Awaiting Payment`, and the method's configured name is saved as the payment method.
   **Stripe:**
   - Stripe settings for the currency are resolved and the Stripe account context (platform or connected account) is resolved.
   - The PaymentMethod `paymentMethodId` is looked up **on that account**.
   - The capture method is set. If the store's transaction type is `authorize_capture`, it is `automatic`: payment `completed`, Stripe status expected `succeeded`. Otherwise it is `manual`: payment `authorized`, Stripe status expected `requires_capture`. The order status is `Awaiting Payment` in both cases (only `manual_payment` creates an order `Awaiting Fulfillment`).
   - The allowed method types are `card` (if card / Apple Pay / Google Pay is on) and `link` (if Link is effectively on).
   - Saved-card checks run, then 3D Secure resubmission ownership checks, then the Stripe Customer is resolved. All of this happens **before** any DB write.
7. **Draft context** (signed-in only): the shopper's current merchant quote is loaded, if any (see "Draft orders / quotes").
8. **Server re-pricing:**
   - The coupon is looked up.
   - The draft manual discount is converted to the charge currency.
   - Shipping is re-quoted. Single address: `ShippingPackageBuilder` + `ShippingRateService::getCheckoutShippingRates`, matched on `method_id` (+ `service_type`). Multi-address: per destination via `CheckoutShippingQuoteService`.
   - Lines are priced with `CheckoutPricing::line`.
   - The coupon discount is calculated by `CouponDiscountCalculator` with `requireDestination = true`. For multi-address, **every** destination must pass the coupon's location rule.
   - Total = lines + shipping − coupon − manual discount, floored at 0.
9. **Amount check:**
   - `calculatedCents = toMinorUnits(roundTo(total, cardDecimals))`.
   - If `|calculatedCents − amount| > 1`, the request fails with 422 `Amount mismatch…`. A difference of up to ±1 minor unit is tolerated.
   - The **server** total is charged and stored, never the client's.
   - Stored `total_amount` precision: card payments use card precision (`min(currency decimals, Stripe exponent)`), offline orders use the currency's own decimals.
10. A DB transaction is opened on the tenant connection.
11. The coupon usage limit is re-checked under a row lock.
12. The customer is resolved or created. Signed-in: the account's customer. **Guest: never the registered account with the same email**; a guest customer of this store is reused for the same email (case-insensitive) or created. Offline checkouts first claim their idempotency row here (see "Idempotency").
13. The order(s) are created with `order_number = null`.
14. Stock is reserved per line with a conditional decrement. Oversell returns 422 and everything is rolled back.
15. **Stripe:** the PaymentIntent is created or resumed, and its status is verified. **Offline:** this step is skipped.
16. Order numbers are assigned. Stripe billing details and risk data are read. `saved_addresses`, `payments` (Stripe only), the timeline and `order_calculations` are written.
17. **COMMIT.**
18. Best effort after the commit: the PaymentIntent description/metadata get the order number, the guest account email and order emails are sent, system logs are written, and the cart and checkout form are cleared.

Any early return, a `requires_action` result, or an exception before the commit **rolls back every write**: customer, billing, orders, items, stock and coupon usage.

##### Charge currency

- The order is charged and recorded in the **charge currency**. That is the selected currency if it is the default or transactional, otherwise the store default currency.
- `orders.currency_code/currency_symbol/exchange_rate` describe the charge currency. `orders.display_currency_code/display_currency_symbol/display_exchange_rate` record what the shopper selected.
- The Stripe PaymentIntent currency = the charge currency (lower-case). `payments.stripe_currency` = upper-case charge currency.
- With Stripe Connect enabled, a non-transactional charge currency returns 422 `This currency is display-only. Select a transactional currency to check out.` (This is a safety net. Normally it is unreachable because of the switch above.)

##### Idempotency and duplicate prevention (Stripe flow)

- The Stripe idempotency key for the PaymentIntent (and for a per-attempt Stripe Customer) is `payment_s{storeId}_` + sha256 of:
  - the **owner**: `u{userId}` for a signed-in shopper, `e{lower-cased email}` for a guest;
  - and either the client key, which is the `Idempotency-Key` header, or the body field `checkout_id` when the header is absent;
  - or, when there is no client key, `[paymentMethodId, calculatedCents, currency]`.
- Two shoppers sending the same `Idempotency-Key` never share an intent.
- **Retry with the same key:**
  - Stripe replays the same PaymentIntent. If a `payments` row already references that intent (`payments.stripe_session_id = intent id`), nothing new is written, the transaction is rolled back, and the **existing order** is returned with HTTP 200:
    ```json
    {
      "status": true,
      "message": "Order already placed successfully.",
      "payment_intent_id": "pi_once",
      "payment_status": "requires_capture",
      "capture_method": "manual",
      "order_number": "1001",
      "data": [ /* OrderResource of the recorded order */ ]
    }
    ```
    Note: there are no `risk_score` / `risk_level` keys in this variant.
  - If the recorded order belongs to someone else (a different user id, or for guests a different billing email), the request fails with 409 `This payment was already used for another order.`
- **Offline orders (fixed).** A retried or double-submitted offline `place-order` no longer creates a second order. The checkout claims a row in `checkout_idempotency_keys` inside its transaction, scoped to the shopper (account, or guest `X-Session-ID` + email) and:
  - the `Idempotency-Key` header (or `checkout_id`): the same key always returns the first order with HTTP 200 `"Order already placed successfully."` and the same body shape. The same key with a **different** checkout returns 409 `{reason: "idempotency_key_reused"}`;
  - without a key, the checkout content: an identical checkout within **120 seconds** returns the first order; after that the same cart can be ordered again.
  - Concurrent identical requests wait for each other on the unique index; the second returns the first's order. A failed checkout (stock, coupon…) rolls its claim back, so its retry proceeds.
- A concurrent request with the same card `Idempotency-Key` that Stripe is still processing returns 409 `{reason: "checkout_in_progress"}`; retry with the same key.
- Use a new `Idempotency-Key` per checkout attempt, and the same key for network retries of that attempt. After a decline the shopper usually creates a new PaymentMethod, which changes the fallback key in any case. Reusing the same `Idempotency-Key` after a decline makes Stripe replay the original error (standard Stripe behaviour).

##### Success response — order placed (Stripe or offline)

`200` (final `return response()->json([...])` of `store()`, OrderController.php:6302):
```json
{
  "status": true,
  "message": "Order placed successfully.",
  "payment_intent_id": "pi_3PxAbc...",
  "payment_status": "requires_capture",
  "capture_method": "manual",
  "risk_score": 32,
  "risk_level": "normal",
  "order_number": "1001",
  "data": [
    {
      "id": "1001",
      "orderNumber": "1001",
      "status": "Awaiting Payment",
      "shippingCost": "9.99",
      "comments": null,
      "staffNotes": null,
      "isDraft": false,
      "isDraftUrl": null,
      "deviceType": null,
      "userType": "guest",
      "emailInvoice": null,
      "totalAmount": "34.98",
      "currencyCode": "USD",
      "currencySymbol": "$",
      "exchangeRate": "1.000000",
      "displayCurrencyCode": "USD",
      "displayCurrencySymbol": "$",
      "displayExchangeRate": "1.000000",
      "discountAmount": "0.00",
      "couponCode": null,
      "manualDiscount": 0,
      "newsletter": false,
      "ipAddress": "203.0.113.7",
      "orderPlaceCountry": null,
      "isSaveAddressForShipping": false,
      "isSaveAddressForBilling": false,
      "billingSame": true,
      "isMessage": 0,
      "messageCount": 0,
      "shipmentId": null,
      "trackingNumber": null,
      "carrierCode": null,
      "carrierName": null,
      "shippedAt": null,
      "billingInformation": {
        "id": 55, "storeId": 3, "customerId": 40, "userId": null,
        "firstName": "Ada", "lastName": "Lovelace", "companyName": null,
        "email": "ada@example.test", "phone": null,
        "addressLine1": "1 Test Street", "addressLine2": null,
        "city": "London", "state": "LDN", "zip": "N1", "country": "GB",
        "paymentMethod": "card", "shippingMethod": "GROUND",
        "shippingData": "Ground",
        "createdAt": "2026-12-05T10:00:00.000000Z", "updatedAt": "2026-12-05T10:00:00.000000Z"
      },
      "billingAddress": {
        "name": "Ada Lovelace", "firstName": null, "lastName": null, "companyName": null,
        "email": "ada@example.test", "phone": null,
        "addressLine1": "1 Test Street", "addressLine2": null,
        "city": "London", "state": "LDN", "zip": "N1", "country": "GB"
      },
      "products": [
        {
          "id": 7, "name": "Widget", "slug": "widget", "sku": "W-1",
          "price": "24.99",
          "quantity": 1,
          "retailPrice": 0, "msrp": "0.00",
          "image": [ { "path": "https://…", "url": "https://…", "isPrimary": 1, "store_id": 3, "altText": null, "description": null } ],
          "…": "other product fields (see OrderResource)"
        }
      ],
      "customer": { "id": 40, "firstName": "Ada", "lastName": "Lovelace", "email": "ada@example.test", "userType": "guest", "…": "CustomerResource fields" },
      "createdAt": "2026-12-05 10:00:00",
      "updatedAt": "2026-12-05 10:00:00"
    }
  ]
}
```
Notes on the shape:
- Top-level keys are **snake_case** (`payment_intent_id`, `payment_status`, `capture_method`, `risk_score`, `risk_level`, `order_number`). The `data[]` entries are camelCase `OrderResource`.
- `order_number` is a **string** (e.g. `"1001"`, possibly zero-padded). It is the order number of the first order. `data[].id` is the public id, which equals `orderNumber` for placed orders.
- `data` is **always an array**. It has one element for single-address orders and one per destination for multi-address orders.
- Offline orders: `payment_intent_id`, `payment_status`, `capture_method`, `risk_score`, `risk_level` are all `null`. `data[].status` is `"Awaiting Payment"`. No `payments` row is written.
- Stripe: `payment_status` is the PaymentIntent status (`succeeded` for automatic capture, `requires_capture` for manual). `risk_level` is Stripe's outcome value, or `null` when there is no charge outcome (the stored payment row defaults to `normal`).
- `billingAddress` comes from Stripe's card billing details when present (the `name` is filled, `firstName`/`lastName` are null), otherwise from the billing information.
- In `products[]` the key `price` is the **order item price** (the later key overrides the catalog `price` in the resource). For a merchant draft it can be the draft's line price.
- `payment`, `notes` and `shippingDestinations` are **not present** (the relations are not loaded). `isMessage` is always 0 here.

##### 3D Secure (`requires_action`)

When Stripe returns `requires_action` / `requires_source_action`, **nothing is saved**: no order, customer or stock change. The response is **HTTP 200**:
```json
{
  "status": "requires_action",
  "requiresAction": true,
  "message": "Additional authentication is required to complete the payment.",
  "payment_intent_client_secret": "pi_3ds_secret_…",
  "payment_intent_id": "pi_3ds",
  "payment_status": "requires_action",
  "order_number": null,
  "paymentIntentClientSecret": "pi_3ds_secret_…",
  "paymentIntentId": "pi_3ds",
  "paymentStatus": "requires_action",
  "orderNumber": null,
  "nextAction": { "type": "handle_card_action", "clientSecret": "pi_3ds_secret_…", "resubmitWith": { "paymentIntentId": "pi_3ds" } }
}
```
- HTTP 200 is kept on purpose: the request did not fail, the payment needs the shopper. Branch on `requiresAction` (boolean, present in **every** place-order success/3DS body: `false` on success). The legacy `status: "requires_action"` string is kept for existing clients.
- Next steps:
  1. Call `stripe.handleCardAction(payment_intent_client_secret)` with the **same Stripe.js instance** (same publishable key and connected account) that created the PaymentMethod.
  2. On success, **resubmit the same `place-order` payload** (same `paymentMethodId`, same cart, same `amount`) plus `"paymentIntentId": "<payment_intent_id>"`.
  3. Keep the same `Idempotency-Key` (recommended).
- On resubmission the server re-prices the cart, then retrieves the intent on the same account. It requires that the intent's amount = the recalculated amount, the currency matches, the PaymentMethod = `paymentMethodId`, and `metadata.store_id` = this store. If any of these differ, or the intent does not exist on that account: 422 `This payment does not match the current checkout. Start the payment again.` The same 422 is returned when the intent's Stripe Customer is another shopper's saved-cards Customer.
- If the intent is `requires_confirmation`, the server confirms it. The normal status check and order creation then follow, and the order number is assigned only now.

##### Declined card and other payment failures

| Status | Body | When |
|---|---|---|
| **402** | `{ "status": false, "message": "Order creation failed", "reason": "payment_declined", "error": "Your card was declined.", "code": "card_declined", "decline_code": "generic_decline", "declineCode": "generic_decline" }` | Stripe `CardException` (decline, incorrect CVC, expired…). `error` is Stripe's shopper-safe message. `code` / `decline_code` / `declineCode` are present only when Stripe sends them. Everything is rolled back, and the failure is logged. (Was HTTP 500.) |
| 422 | `{ "status": false, "message": "Payment verification failed.", "payment_status": "<stripe status>", "expected_status": "succeeded" \| "requires_capture" }` | The intent ended in a different status than the capture mode expects (e.g. `processing`, `requires_payment_method`, or authorised while automatic capture was expected). Everything is rolled back, and the intent is **released** (cancelled / refunded) by `releaseUnrecordedIntent`. |
| 422 | `{ "status": false, "message": "<first error>", "errors": { "<field>": ["…"] } }` | Request validation failed (was a generic 500). Nothing is written. |
| 500 | `{ "status": false, "message": "Order creation failed", "error": "An unexpected error occurred. Please try again or contact support." }` | Any other exception (Stripe API error, DB error). With `APP_DEBUG=true` the body is `error` = exception message, plus `line` and `file`. If the PaymentIntent had already been created when the failure happened, the orders are rolled back and the intent is **released** (except for a Checkout Session completion, which is left for the webhook to retry). |

##### Offline method success

Same body as "order placed" with the Stripe fields `null` (verified by the test `test_cash_on_delivery_order_succeeds_without_a_payment_method_id`):
```json
{ "status": true, "message": "Order placed successfully.", "payment_intent_id": null, "payment_status": null, "capture_method": null, "risk_score": null, "risk_level": null, "order_number": "1001", "data": [ … ] }
```
`paymentMethodId` may be omitted, `null` or `""`. If one is sent it is ignored and Stripe is never called. Offline checkout works even when Stripe is not set up at all.

##### Checkout Session completion (`checkoutSessionId`)

`POST /api/web/orders/place-order` with `{ "checkoutSessionId": "cs_…", "email": "<checkout email, guests>" }` creates the order of a Stripe Checkout Session that was paid via `POST /api/web/checkout/stripe-session`. It uses the payload stored when the session was created. The Stripe webhook does the same if the browser never calls this.
- Validation: `checkoutSessionId` required, string, starts with `cs_`, ≤255. `email` is a nullable email.
- Ownership: if the session belongs to a signed-in user, the same Bearer user is required. For a guest session, `email` must equal the checkout email (case-insensitive). Otherwise 403 `This checkout belongs to another customer.`
- Responses:

| Status | Body | When |
|---|---|---|
| 200 | `{status:true, message:"Order already placed successfully.", payment_intent_id, payment_status:null, capture_method, order_number, data:[OrderResource]}` | The session already has an order (from an earlier call or the webhook). |
| 200 | Normal "Order placed successfully." body | The order was created now. |
| 400 | `Store not selected` | |
| 404 | `Checkout session not found.` | Unknown session for this store. |
| 409 | `{status:false, message:"This checkout session can no longer be completed.", reason}` | Session expired or failed. |
| 409 | `{status:false, message:"The payment for this checkout is not complete yet.", reason:"awaiting_payment"}` | Not paid yet. |
| 409 / 422 | `{status:false, message:"This checkout session has not been paid.", reason}` | 422 when `reason` is `amount_mismatch` or `session_mismatch`, otherwise 409. |
| 409 | `The checkout data for this session is no longer available.` | Stored payload missing. |
| 422 | `The order total changed after payment. The payment is released and the order was not placed.` | Re-priced total ≠ paid amount. |
| 503 | `The payment could not be confirmed with Stripe. Do not pay again; the order is created as soon as Stripe confirms it.` | Stripe read failed. |

Any other 4xx except 409 from the inner `place-order` (stock, coupon limit, price change…) marks the session failed and releases the payment.

##### Other errors (all `{ "status": false, "message": … }` unless shown)

| Status | Message / body | When |
|---|---|---|
| 422 | Laravel validation body (`sessionId`) | Guest without a valid `X-Session-ID`. |
| 400 | `Store not selected` | |
| 404 | `Currency not found` | `selectedCurrency.id` not an enabled currency of this store. |
| 422 | `Store default currency is not configured.` | Display-only currency and no enabled default. |
| 422 | `The selected currency has no valid exchange rate.` | |
| 422 | `The selected payment method is not available for this store or currency.` | Offline code not offered for the charge currency. |
| 422 | `Stripe is not enabled for this currency.` | Stripe settings say not enabled/configured. |
| 422 | `This currency is display-only. Select a transactional currency to check out.` | Connect enabled and the charge currency is not transactional. |
| 422 | `Stripe is not connected and enabled for this currency.` / `Stripe is not available for this currency.` / account-status reason message | Stripe account unavailable (`StripeAccountUnavailableException`). |
| 422 | `The selected payment method is not available on this currency’s connected Stripe account. Recreate it using Stripe.js initialized with this store’s connected account for the selected currency.` (Connect on) / `The selected payment method is not available on the platform Stripe account. Recreate it using Stripe.js initialized with the platform publishable key without a connected account.` (Connect off) | `paymentMethodId` not found on the resolved account. Note the typographic apostrophe `’` in "currency’s". |
| 422 | `No Stripe payment methods are enabled for this currency.` | Card, wallets and Link all off. |
| 422 | `This payment method type is not enabled for this store's Stripe checkout.` | e.g. a `link` PaymentMethod while Link is off. |
| 422 | `This saved card cannot be used for this checkout.` | PaymentMethod attached to a Customer that is not this signed-in shopper's (or saved cards are off). |
| 422 | `Saving cards is available only to signed-in customers when the store enables saved cards.` | `savePaymentMethod: true` not allowed. |
| 422 | `This payment does not match the current checkout. Start the payment again.` | 3DS resubmission mismatch (see above). |
| 422 | same message, plus `reason: "express_payment_released"`, `paymentReleased: true` | An express-checkout intent no longer matches the checkout; its authorization was canceled (or charge refunded) once. Ask the shopper to pay again. |
| 401 | `Current draft context is invalid or expired.` | Signed-in shopper's loaded quote token cannot be decoded. |
| 403 | `Draft context does not belong to the authenticated user.` | Quote token for another store or user. |
| 404 | `Draft order not found.` | The quote's draft order no longer exists or is no longer a draft. |
| 404 | `Draft cart is empty.` | The quote's draft cart has no items. The shopper's context is reset to the normal cart. |
| 404 | `Invalid coupon` | Coupon id/code not found or disabled. |
| 422 | Coupon calculator message (same list as `order-calculate`) | Coupon rejected. With multi-address, every destination's address must be allowed. |
| 422 | `This coupon has reached its usage limit.` / `You have already used this coupon.` | Re-check under lock at write time (concurrent use). |
| 422 | `A valid server-quoted shipping method and destination are required.` | Single address without `method_id`+`destination`. |
| 422 | `The selected shipping method is not available for this destination.` | No server rate matched. |
| 422 | `Destination N: <reason>` | Multi-address quote failed (reasons as in `order-calculate`). |
| 422 | Package builder message | `Invalid product allocation for shipping quote.` / `A checkout product is unavailable for shipping quote.` |
| 422 | `{status:false, message:"Product not found.", productId:<int>}` | Product of another store. |
| 422 | `{ "status": false, "message": "Amount mismatch. Order cannot be placed.", "calculated": 2600, "received": 2500 }` | `|server minor units − amount| > 1`. `calculated`/`received` are integers in minor units. |
| 422 | `{ "status": false, "message": "Insufficient stock for <product name>.", "productId": <int> }` | A tracked-inventory product has less stock than the quantity (checked atomically). Everything is rolled back. |
| 409 | `This payment was already used for another order.` | Idempotent replay of someone else's order. |
| 422 | `Payment verification failed.` (+`payment_status`, `expected_status`) | See above. |
| 402 | `Order creation failed` + `reason: payment_declined`, `error`, `code`, `decline_code` | Card declined. |
| 422 | Validation body `{status:false, message, errors}` | Invalid request body. |
| 409 | `{reason: "idempotency_key_reused"}` / `{reason: "checkout_in_progress"}` | Offline key reused for another checkout / same key still being processed. |
| 500 | `Order creation failed` (+`error`; `line`/`file` only with APP_DEBUG) | Unexpected server error. |

##### What is written (on success only; all inside one transaction)

- **customers**: an existing customer is reused (signed-in user's customer, or the customer of a store user with role 2 and the same email). Otherwise a new one is created from the first address (`user_type = 'guest'` when the email has no store account).
- **billing_information**: one per order. It holds the address, `payment_method` = `paymentMethod`, `shipping_method` = the matched `service_type` (multi: the rate `display_name`), and `shipping_data` = a snapshot of the quoted rate (`display_name`, `label`, `data`, `method_id`, `method_type`, `service_type`, `is_fedex`, `currency`, `transit_days`, `delivery_date`, `total_charge`, `shipping_charge`, `handling_fee`, `show_handling_fee_separately`, `breakdown`, `quoted_at`). For multi-address it holds the full rate.
- **orders**: one for a single address, **one per destination** for multi-address. Fields: `status`, `shipping_cost`, `total_amount` (the server total), the charge-currency fields, the display-currency fields, `discountAmount` (coupon money discount), `coupon_code`, `is_multi_address`, `session_id` (guests; for a draft, the draft's own), plus the "other order fields" above. `order_number` is assigned after payment verification (`OrderNumberGenerator`). A merchant draft is **converted in place** (`is_draft = 0`, `isdrafturl = null`, its old items deleted) instead of creating a new order.
- **order_items**: `product_id`, `quantity`, `price` = (draft line price if a draft is loaded, else catalog price) × rate, rounded. Stock (`products.current_stock`) is decremented.
- **coupon_usages**: existing rows for this coupon + email (+ user or session) are set to `user_used = 1`.
- **payments** (Stripe only): `order_id` (first order), `stripe_session_id` = PaymentIntent id, `amount`, `discountAmount`, `payment_status` (`completed`/`authorized`), `stripe_account_id`, `stripe_livemode`, `stripe_currency`, `risk_score`, `risk_level` (default `normal`). For Checkout Sessions it also holds `stripe_checkout_session_id`, `presentment_currency` and `presentment_amount`.
- **saved_addresses**: written when `isSaveAddressForShipping`/`isSaveAddressForBilling` is set and a user exists.
- **order_timelines**: `order_created`, `status_changed`, `shipping_quote`, `order_confirmed`, plus `payment_completed`/`payment_authorized` for Stripe.
- **order_calculations**: one per order, keyed by the order number (`recordPlacedOrder`). Same values as `order-calculate`, with `payload` = the full request body.
- After the commit (best effort, a failure is only logged):
  - the PaymentIntent gets `description` / `metadata` with the order number;
  - the **guest account email** (`GuestAccountMail` with a link to `{storefront}/auth/signup`) is sent when the shopper is a guest and the store's `guest_account_created` email template is enabled;
  - the order email goes to the customer if the `order_email` template is enabled, and an admin copy goes to `mail.admin_notification_address`;
  - system logs are written;
  - the cart is cleared: for a signed-in shopper, the normal cart, or the draft cart when a quote was used, and the context is reset to the normal cart; for a guest, the session's cart, shipping selection and checkout form;
  - the signed-in shopper's checkout form data is cleared.

- **Frontend notes:**
  - Always send `amount` = `order-calculate` `data.amount` from a call made with the **same** cart, currency, shipping method/service, destination and coupon. If you get the 422 `Amount mismatch`, re-run `order-calculate`, show the new total, and let the shopper confirm.
  - Branch on the response: `status === "requires_action"` → 3DS. `status === true` → success (store `order_number`). `status === false` → error (`message`; `error`/`decline_code` for card declines, which arrive as **HTTP 500**).
  - Store `order_number` (string) as the public id. Do not use internal ids.
  - Do not send prices, shipping cost or discounts expecting them to apply. They are ignored.
  - For offline methods, always send `paymentMethodCode` (catalog code). The label in `paymentMethod` alone does not make a method offline.
  - Use one `Idempotency-Key` per checkout attempt. Reuse it for retries and for the 3DS resubmission.
  - Guests must send the same `X-Session-ID` as the cart, so that the cart is cleared after the order.
- **Source:**
  - `OrderController@store` (app/Http/Controllers/api/Web/OrderController.php:4537–6374);
  - helpers `completeStripeCheckoutSession` (:4322), `runCheckoutSessionCompletion` (:4396), `checkoutSessionOrderResponse` (:4512), `normalizeGuestSessionId` (:4530), `offlineCheckoutMethodCode` (:6422), `offlineMethodAvailable` (:6445), `resolveChargeCurrency` (:6468), `trustedDraft` (:6513), `reserveCheckoutStock` (:6552), `shippingRateSnapshot` (:6580), `resolveMultiDestinationQuotes` (:6641), `orderFailureDetails` (:10376), `scopedIdempotencyKey` (:13996);
  - services: `CheckoutPricing`, `CurrencyConverter`, `CouponDiscountCalculator`, `ShippingPackageBuilder`, `FedEx\ShippingRateService`, `CheckoutShippingQuoteService`, `StripePaymentSettingsResolver`, `StripeConnectAccountResolver`, `StripeCurrencyConnectionResolver`, `StripeConnectedPaymentService` (`findPaymentMethod`, `createPaymentIntent`, `resumePaymentIntent`, `releaseUnrecordedIntent`), `StripeCheckoutCustomers`, `StripeOrderSummary`, `OrderNumberGenerator`, `OrderCalculationRecorder`, `PaymentSettingsService`, `GuestCheckoutCleanupService`, `CartContextService`, `DraftQuote` decoder;
  - resources: `OrderResource`, `BillingInformationResource`, `CustomerResource`.

---

#### Draft orders / quotes on the storefront

A merchant creates a draft order (quote) in the dashboard. The draft's `isdrafturl` contains a `quoteToken=<token>` query parameter (an encoded payload with `store_id`, `order_id`, `user_id`, `email`). The storefront flow is:

1. The shopper opens the quote link and signs in as the draft's customer.
2. The frontend calls `POST /api/web/cart/load-saved-quote` with the `quoteToken`. This makes the draft the shopper's **current cart context** (`user_cart_contexts.quote_token`).
3. `order-calculate` and `place-order` read the draft **from that server-side context**. **No draft id, quote token or discount is sent in the request.** No `draftOrderId`/`quote` field exists in `place-order`. The only draft-related request field is `orderId` on `order-calculate`, which affects nothing but the `order_calculations` write.
4. With a draft loaded:
   - the draft's `manual_discount` (converted from the draft's currency to the charge currency) is subtracted in both endpoints;
   - order item prices come from the draft's line prices (`order_cart_item_products.price`);
   - `place-order` converts the draft row itself into the placed order;
   - the draft cart is cleared and the shopper's context is reset to the normal cart.

The draft is used only for a signed-in shopper (guests never have one).

##### POST /api/web/cart/load-saved-quote
- **Purpose:** Load a merchant quote (draft order) into the signed-in shopper's cart context and return the draft for display.
- **Auth:** Bearer **required** (`auth:sanctum`). The token's user must be the draft's owner. The owner is resolved from the token `user_id`, then `email`, then the draft's customer.
- **Headers:** `X-Store-Hash`, `Authorization`, `Content-Type: application/json`.
- **Query parameters:** `quoteToken` (string) is accepted here as an alternative to the body.
- **Request body:**
  ```json
  { "quoteToken": "<token from the quote link>" }
  ```
  | Field | Type | Required | Notes |
  |---|---|---|---|
  | `quoteToken` | string | yes (body or query) | No other validation. |
- **Success response:** `200`
  ```json
  {
    "status": true,
    "message": "Saved quote loaded",
    "alreadyLoggedIn": true,
    "token": null,
    "user": { "id": 21, "email": "buyer@example.test", "name": "Buyer Name" },
    "data": {
      "id": 88,
      "orderNumber": null,
      "status": "Draft",
      "isDraft": true,
      "isDraftUrl": "https://shop.example/checkout?quoteToken=…",
      "totalAmount": "70.30",
      "currencyCode": "USD",
      "manualDiscount": 10,
      "payment": null,
      "notes": [],
      "billingInformation": { "…": "BillingInformationResource" },
      "billingAddress": { "…": "…" },
      "customer": { "…": "CustomerResource" },
      "paymentMethod": { "method": "draft" },
      "shippingMethod": {
        "method_id": 3, "method_type": "flat_rate", "display_name": "Flat Rate",
        "total_charge": 9.99, "currency": "USD", "transit_days": null, "delivery_date": null,
        "service_type": "flat_rate", "is_fedex": false, "provider": "Flat Rate",
        "method": "Flat Rate", "cost": "9.99", "data": "Flat Rate"
      },
      "billingFormData": { "…": "present only when checkout form data exists for this quote" },
      "shippingFormData": { "…": "present only when checkout form data exists for this quote" },
      "…": "other OrderResource keys"
    }
  }
  ```
  - `data` is `OrderResource` **without `products`** (removed). It adds `paymentMethod`, `isDraft: true`, `isDraftUrl` and `shippingMethod` (snake_case keys), plus `billingFormData` / `shippingFormData` when they exist.
  - `paymentMethod` is `{method:'draft'}` when there is no payment. Otherwise it is `{method, paymentStatus, paymentIntentId, amount, riskLevel}`.
  - `shippingMethod.currency` falls back to the literal `"USD"`.
  - `token` is always `null` and `alreadyLoggedIn` is always `true`.
  - `data.id` is the draft's **internal id** (the public id of a draft).
- **Errors:**

| Status | Message | When |
|---|---|---|
| 401 | `Unauthenticated.` (Laravel default) | No/invalid Bearer token. |
| 422 | `quoteToken is required` | Missing token. |
| 401 | `Invalid or expired quote token` | Token cannot be decoded. |
| 401 | `Invalid quote token` | Token without `store_id` or `order_id`. |
| 404 | `Draft order not found` | No draft with that id/store (or it is no longer a draft). |
| 403 | `User not found` | Signed-in user is not the draft's owner (or the owner cannot be resolved). |
| 404 | `Draft cart is no longer available` | No draft cart rows (`isdraftcart = 1`) for this token and user. |
| 500 | `{status:false, message:"Failed to load saved quote", error:<exception message>}` | Any exception. |

- **Frontend notes:**
  - Loading a quote **deletes the shopper's normal cart** (soft delete) and switches the context to the draft.
  - Afterwards, call `order-calculate` as usual: `manualDiscount` in the response shows the draft discount. Then call `place-order` normally. Nothing draft-specific is sent.
- **Source:** `OrderController@loadSavedQuote` (OrderController.php:9804–10177). Uses `CartContextService::setCurrentDraft`, `OrderResource`, `CartShippingRate`, `CheckoutFormData`.

##### DELETE /api/web/orders/draft-orders/{id}
- **Purpose:** The signed-in shopper deletes one of **their own** draft orders.
- **Auth:** Bearer **required** (`auth:sanctum`).
- **Headers:** `X-Store-Hash`, `Authorization`.
- **Path parameter:** `id`: the draft's **internal** order id (drafts have no order number).
- **Query parameters:** None. **Request body:** None.
- **Success response:** `200`
  ```json
  { "status": true, "message": "Draft order deleted." }
  ```
  The order is **soft-deleted** (`Order` uses `SoftDeletes`). Draft cart rows and the cart context are **not** cleaned up by this endpoint.
- **Errors:**

| Status | Body | When |
|---|---|---|
| 401 | `Unauthenticated.` | No/invalid token. |
| 404 | Laravel default not-found JSON (`message` like `No query results for model [App\Models\Order] 88`) | No draft with that id in this store owned by this user (`findOrFail`; there is no custom handler). |

- **Frontend notes:** If the deleted draft was the currently loaded quote, a later `place-order` fails with 404 `Draft order not found.` until the context changes (for example, by loading another quote).
- **Source:** `OrderController@deleteDraftOrder` (OrderController.php:8103–8117).

---

#### Mismatches / caveats

1. **Validation errors in `place-order` are HTTP 500, not 422.** `$request->validate()` runs inside `try { … } catch (\Exception)`, so a bad body (e.g. invalid email, missing `amount`) returns 500 `{"status":false,"message":"Order creation failed","error":"An unexpected error occurred…"}` without field errors. This is confirmed by a comment in `StripeCheckoutFlowsTest` (line 1324). Only the guest `X-Session-ID` check returns a real 422. Validate on the client. (`order-calculate` does return 422 with `errors`.)
2. **Card declines are HTTP 500** (`message: "Order creation failed"`, `error`, `code`, `decline_code`). They are not 402/422.
3. **`requires_action` is HTTP 200 with `status: "requires_action"`** (a string), while success uses `status: true` and errors use `status: false`.
4. **Mixed casing in responses:**
   - `place-order` top-level keys are snake_case (`payment_intent_id`, `order_number`…), but `data[]` is camelCase.
   - The 3DS key is `payment_intent_client_secret` (not `clientSecret`). The Checkout Session endpoint uses camelCase `clientSecret`/`sessionId`.
   - `order-calculate` `matchedRate` has snake_case keys plus three camelCase keys.
   - `load-saved-quote` `data.shippingMethod` is snake_case.
   - Request keys are mixed: `products.*.product_id` is snake_case only, `method_id`/`methodId` are both accepted, `destination.postal_code` is snake_case only. This goes against the camelCase rule in CLAUDE.md. The keys are an existing contract.
5. **Ignored request fields:**
   - Accepted by validation but ignored: `selectedCurrency.exchangeRate` (required!), `shippingCost`, `discountAmount`, `manualDiscount`, `currency` (place-order), `shippingMethod`/`shippingData` (overwritten by the server quote).
   - Clients cannot apply a manual discount. Only a loaded merchant draft can.
6. **Multi-address totals look wrong:**
   - Each destination order gets `total_amount` = the **whole** checkout total, not its own share.
   - The `payments.amount` row = the sum over orders (N × total). The Stripe charge itself is the correct single total.
   - Every order gets the full coupon `discountAmount`.
   - `payment_intent_id`/`order_number` in the response refer to the first order only.
7. **Multi-address in `order-calculate`:**
   - The validation rules list only `destinations.*.destination.country_code`. With Laravel's default `validated()` (unvalidated array keys excluded), the destination `state`/`city`/`postal_code` and `destinations.*.country`/`state` are dropped.
   - So `order-calculate` quotes multi-address shipping and checks coupon location with less data than `place-order` (which validates those keys). Zone/postal-based rates or coupon location rules can then differ, which risks `Amount mismatch` or a coupon passing in calculate and failing at place-order. This was not verified by a test. It is inferred from the rules plus Laravel 11 behaviour.
8. **Multi-address coupon country:** `order-calculate` uses `destinations[0].country` for the coupon location (and that field is not validated there, see #7). `place-order` checks **every** destination.
9. **Draft line prices vs charged total.** For a loaded draft, `order_items.price` uses the draft's line price (`order_cart_item_products.price`). The charged and checked total uses **catalog** prices plus the draft manual discount. If the merchant edited line prices in the draft, the item prices stored on the order do not add up to `total_amount`.
10. **`orders.manual_discount` is not written by `place-order`.** The order payload uses key `manualDiscount`, which is not in `Order::$fillable` (the column is `manual_discount`), so it is silently dropped. For a converted draft the draft's existing `manual_discount` stays. For new orders it is null, and `OrderResource.manualDiscount` shows 0. The discount still lowers `total_amount` and is stored in `order_calculations.manual_discount`.
11. **No idempotency for offline orders.** Retrying an offline `place-order` creates a duplicate order and decrements stock again.
12. **The "already placed" variant omits keys.** The idempotent-replay success body has no `risk_score`/`risk_level` keys. The Checkout Session "already placed" body has `payment_status: null`.
13. **`order-calculate` writes `order_calculations` for any `orderId`** without checking that the caller owns that draft or order. The full request is stored as `payload`. The 500 response includes the raw exception message (`error`).
14. **`place-order` uses the request's `products`, not the server cart.** The cart is only cleared afterwards. A client could send a product list different from the cart (it is still priced and stock-checked on the server).
15. **Guest email lookup without store scope.** When there is no bearer user and the email matches no store customer user, a later fallback `User::where('email', …)->first()` (no store filter) may still set `orders.user_id`. This happens only when `$isGuest` is false, which requires a store user to exist. In practice it should be the same user, but the query is not store-scoped.
16. **`load-saved-quote` does not compare the token's `store_id` with the resolved store** (`X-Store-Hash`). It queries the tenant DB with the token's store id. `place-order`/`trustedDraft` do check it.
17. **`load-saved-quote` `data.shippingMethod.currency`** defaults to `"USD"` when no currency is known.
18. **`order-calculate` `items[].basePrice`** is the raw `products.price` column, not necessarily the price that was used (`catalogPrice`, e.g. a sale price).
19. **Not determined from code:**
    - the exact `OrderNumberGenerator` format (tests show `"1001"` from `startingOrderNumber`; zero-padding depends on store settings);
    - the decimal formatting of `totalAmount`/`shippingCost` in `OrderResource` (no casts on those columns, so the DB driver's representation is returned, typically decimal strings).

### 8.4 Stripe storefront endpoints and webhooks

This section covers the Stripe-specific storefront endpoints: the Stripe Checkout Session flow, express-checkout PaymentIntents, saved cards, the Stripe webhooks (backend-only), and two dashboard-only Stripe Connect endpoints the storefront must not call. The card flow through `POST /api/web/orders/place-order` with `paymentMethodId` is covered in the place-order section. This section only lists what Stripe receives from it and how capture works.

All `/api/web/...` routes below need `X-Store-Hash`. See the global facts.

#### Overview: the three Stripe payment paths

| Path | Who creates the PaymentIntent | Who creates the order |
|---|---|---|
| **A. PaymentIntent (card element)**: `place-order` with `paymentMethodId` | Backend, inside place-order (`confirm: true`, manual confirmation) | place-order, in the same request. On a 3D Secure step it returns `status: "requires_action"`. The browser handles it and resubmits with `paymentIntentId`. |
| **B. Checkout Session**: `POST /api/web/checkout/stripe-session`, then `place-order` with `checkoutSessionId` | Stripe (Checkout Session, `ui_mode: elements`) | `place-order` with `checkoutSessionId`, **or** the `checkout.session.completed` / `async_payment_succeeded` webhook, whichever comes first. Never two orders. |
| **C. Express checkout**: `create-intent` / `update-intent` | Backend (`express-checkout/create-intent`), priced like place-order | `place-order` with `paymentIntentId` + `paymentMethodId` after the wallet confirmed the intent (see "How an express payment becomes an order"). No webhook creates express orders. |

---

#### What Stripe receives (PaymentIntent path A, `place-order` with `paymentMethodId`)

Built in `OrderController::store()` (`app/Http/Controllers/api/Web/OrderController.php` ~5653–5716) and sent through `StripeConnectedPaymentService::createPaymentIntent`. Parameters whose value is `null` are dropped (`array_filter`) before the call.

| Parameter | Value |
|---|---|
| `amount` | Server-calculated total in the charge currency's Stripe minor units (`calculatedCents`). The client `amount` is only compared with it (±1 minor unit) and is never charged. |
| `currency` | Charge currency, lowercase. A display-only currency is charged in the store default currency. |
| `payment_method` | `paymentMethodId` from the request |
| `confirmation_method` | `"manual"` |
| `confirm` | `true` |
| `capture_method` | `"automatic"` when Stripe settings are active **and** `transactionType === "authorize_capture"`. Otherwise `"manual"`, which includes inactive or unsaved settings. |
| `payment_method_types` | Sent only when no Payment Method Configuration is set. `["card"]` if card, Apple Pay or Google Pay is on, plus `"link"` when Link is effectively on. Settings inactive: `["card"]`. No enabled types: 422 *"No Stripe payment methods are enabled for this currency."* |
| `automatic_payment_methods` | `{ "enabled": true, "allow_redirects": "never" }`, only when a Payment Method Configuration is set |
| `payment_method_configuration` | `settings.paymentMethodConfigurationId`, when set and settings are active |
| `customer` | Always set when Stripe can provide one. Signed-in shopper: their one Customer on that account (created once; also used for saved cards). Guest: one reusable Customer per checkout email (`purpose: guest_checkout`). With `createCustomerOnPaymentAttempt` on (and saved cards off for signed-in shoppers): a new per-attempt Customer. For a saved card, the card's own Customer after an ownership check. Omitted only when Stripe could not provide one (the payment is never blocked). |
| `setup_future_usage` | `"on_session"` when `savePaymentMethod: true` and the card is not already saved. This needs a signed-in customer and saved cards on; otherwise 422. |
| `receipt_email` | Not sent at creation. Set after the order exists (see below). |
| `statement_descriptor_suffix` | `settings.statementDescriptor`, when settings are active |
| `shipping` | `{ name, phone?, address{ line1, line2?, city?, state?, postal_code?, country? } }` from the single-address checkout (`StripeOrderSummary::shipping`). Null (omitted) for multi-address orders or when the name or `addressLine1` is empty. The country comes from `destination.country_code`/`countryCode`, otherwise from a 2-letter `country`. |
| `amount_details` | `{ line_items[{product_name, product_code?, quantity, unit_cost}], shipping{amount, to_postal_code?}, discount_amount?, enforce_arithmetic_validation: false }`. Sent only when the lines add up exactly to the amount charged. If Stripe rejects `amount_details`, the intent is created again without it. |
| `metadata` (at creation) | `{ store_id, currency, customer_id? }`: `store_id` binds the intent to the store (3DS resubmission, webhook retry guard); `customer_id` (tenant `customers.id`) for a signed-in shopper. No description, products or contact details. |
| Request options | `stripe_account` = the currency's connected account (Connect mode), or none (platform mode). `idempotency_key` = `payment_s<storeId>_<sha256>` scoped to the shopper and the `Idempotency-Key` header (or body `checkout_id`). Without either, it is scoped to paymentMethodId + amount + currency. |

**After the order is committed** (best effort; a failure is only logged), `PaymentIntent::update` is called on the same account:

| Parameter | Value |
|---|---|
| `description` | `"Order # <order_number> for <billing email>"`, e.g. `Order # 600106 for test@test.com` |
| `receipt_email` | The checkout `email`, only when settings are active, `sendReceiptEmail` is on, the payment is not yet captured and has no receipt email. When it is already captured, `Charge::update(latest_charge, { receipt_email, description })` is called instead and Stripe sends the receipt then. |
| `metadata` (merged by Stripe) | `{ order_number, customer_id }` (Checkout Session payments: none) |

The same description and receipt update is applied to the Checkout Session's PaymentIntent in path B; its metadata is not changed.

**Capture behaviour** (paths A and B):

| Store setting `transactionType` | `capture_method` | Stripe status required | `payments.payment_status` | Order `status` |
|---|---|---|---|---|
| `authorize_capture` (settings active) | `automatic` | `succeeded` | `completed` | `Awaiting Payment` (at creation) |
| `authorize_only`, or settings inactive or never saved | `manual` | `requires_capture` | `authorized` | `Awaiting Payment` |

Any other final status gets 422 *"Payment verification failed."* with `payment_status` and `expected_status`, and the hold is released. Funds of an `authorized` payment are taken later through the dashboard capture (`POST /api/dashboard/stripe/capture`, not a storefront call). For path B the capture method is the one stored with the session when it was created.

---

#### POST /api/web/checkout/stripe-session
- **Purpose:** Validate and re-price the checkout exactly as place-order does, then create a Stripe Checkout Session (Checkout Elements: `ui_mode: "custom"` on the Stripe API version stripe-php 17 pins, `"elements"` on stripe-php 20 / API dahlia; the same mode under its two names. `mode: "payment"`) for the server total. The checkout payload is stored encrypted until the session is paid. **No order, customer, payment or stock row is written.**
- **Auth:** Optional. A guest must send `X-Session-ID`. A signed-in customer sends `Authorization: Bearer`; the session is then tied to that user (`user_id`).
- **Headers:** `X-Store-Hash` (required). `X-Session-ID` (required for guests; quotes and whitespace are stripped; it becomes the session's `cart_session_id`). `Authorization` (optional). `Content-Type: application/json`. `Idempotency-Key` is not used: each call creates a new session.
- **Throttle:** 60 requests/minute.
- **Query parameters:** None
- **Request body:** the full place-order payload (single or multi-address) with `paymentMethodId: ""` and a Stripe `paymentMethodCode`, plus `currency` and `stripeCurrency`. Example (from `tests/Feature/Mysql/StripeCheckoutFlowsTest.php`):
```json
{
  "paymentMethodId": "",
  "paymentMethod": "Stripe",
  "paymentMethodCode": "stripe",
  "firstName": "Ada",
  "lastName": "Lovelace",
  "email": "ada@example.test",
  "addressLine1": "1 Test Street",
  "city": "London",
  "state": "LDN",
  "zip": "N1",
  "country": "GB",
  "isMultiAddress": false,
  "amount": 2500,
  "methodId": 1,
  "serviceType": "GROUND",
  "destination": { "countryCode": "GB" },
  "selectedCurrency": { "id": 3, "exchangeRate": 1 },
  "currency": "GBP",
  "stripeCurrency": "GBP",
  "products": [{ "product_id": 12, "quantity": 1 }]
}
```

| Field | Type | Required | Notes |
|---|---|---|---|
| all place-order fields | – | as in place-order | Validated by the same rules (see the place-order section). `paymentMethodId` is `nullable` in this flow. `amount` is required (integer, minor units) and must equal the server total ±1. |
| `currency` | string(3) | no | Validated `size:3` before anything else (Laravel 422). It must equal the **charge** currency (case-insensitive) or 422 with `chargeCurrency`. |
| `stripeCurrency` | string(3) | no | Same rule as `currency` |
| `paymentMethodCode` | string | no | If it names an **offline** method (e.g. `cash_on_delivery`), the request is refused with 422 |
| `savePaymentMethod`, `paymentIntentId`, `checkoutSessionId` | – | – | Removed from the stored payload. Saved cards and 3DS resubmission do not apply to this flow. |
| `returnUrl` | – | – | **Not accepted.** The server always sets `return_url = <store frontend URL>/checkout/complete?session_id={CHECKOUT_SESSION_ID}`. |

- **Success response:** `200`
```json
{
  "status": true,
  "message": "Checkout session created.",
  "data": {
    "clientSecret": "cs_test_a1B2c3_secret_xyz",
    "sessionId": "cs_test_a1B2c3"
  }
}
```
- **What the Checkout Session is created with** (`StripeCheckoutSessionService::create`):
  - `line_items`: one line per product plus a `"Shipping"` line, but only when they add up exactly to the amount and there is no discount. Otherwise a single line named `"Order from <store name>"` (or `"Order"`) for the whole total.
  - `payment_method_types`: same list as path A. With a Payment Method Configuration it sends `payment_method_configuration` and `excluded_payment_method_types` (`klarna`, plus `link` when Link is off) instead.
  - `adaptive_pricing.enabled`: true only with automatic capture **and** Adaptive Pricing enabled.
  - `customer_creation: "always"` when `createCustomerOnPaymentAttempt` is on.
  - No `customer_email`. The storefront sets it with Stripe.js `checkout.updateEmail`.
  - `payment_intent_data`: `capture_method: "manual"` (authorize-only only), `statement_descriptor_suffix`, `shipping` (this checkout's own name, phone and address from `firstName`/`lastName`/`phone`/`addressLine1`…`country`; omitted for multi-address checkouts), and metadata.
  - Billing and shipping stay separate: `shipping` is the checkout address on the PaymentIntent; billing is what the shopper enters in the Payment Element (the PaymentMethod's `billing_details`), also when `billingSame` is true. Neither is written to a Stripe Customer, so a shared Customer never changes what earlier orders show.
  - `metadata` (on the session and on `payment_intent_data`): `{ storeId, pendingCheckoutId }` only; verification, the webhook and recovery read them. No receipt email and no description yet: the order number does not exist before payment.
  - After the order is created (browser-first or webhook-first, once): the PaymentIntent gets `description: "Order # <order_number> for <billing email>"`, plus the receipt email when `sendReceiptEmail` is on (on the Charge instead when already captured). The session itself is not updated. Best effort: a Stripe error here is logged and never fails the order.
  - Request options: the currency's connected account, or the platform account in platform mode. The idempotency key is `checkout_session_<pending reference>`.
- **Errors:**

| Status | Message / body | When |
|---|---|---|
| 422 | Laravel validation body `{ "message", "errors": { "currency" \| "stripeCurrency": [...] } }` | `currency`/`stripeCurrency` not 3 characters |
| 422 | Laravel validation body with `errors.sessionId` | Guest without a usable `X-Session-ID` |
| 422 | `"Checkout Sessions are used only for Stripe payments."` | `paymentMethodCode` is an offline method |
| 500 | `{ "status": false, "message": "Order creation failed", "error": "An unexpected error occurred. Please try again or contact support." }` | **Any place-order field validation failure.** Validation runs inside place-order's `try` and is caught as a generic failure. With `APP_DEBUG` on, `error` holds the validation message plus `line`/`file`. |
| 404 | `"Currency not found"` | `selectedCurrency.id` is unknown or disabled for the store |
| 422 | `"Store default currency is not configured."` | Display-only currency selected and the store has no enabled default |
| 422 | `"The selected currency has no valid exchange rate."` | – |
| 422 | `"Stripe is not enabled for this currency."` | Stripe is not enabled or configured for the charge currency |
| 422 | `"This currency is display-only. Select a transactional currency to check out."` | Connect mode safety net |
| 422 | Stripe account message, e.g. `"Stripe is not connected and enabled for this currency."`, `"Stripe is not available for this currency."`, or an account-status reason | No usable connected account (`StripeAccountUnavailableException`). Never falls back to the platform. |
| 422 | `"No Stripe payment methods are enabled for this currency."` | – |
| 422 | `{ "status": false, "message": "Amount mismatch. Order cannot be placed.", "calculated": 2500, "received": 999 }` | Browser `amount` differs from the server total by more than 1 minor unit |
| 422 | Coupon, stock or product messages from place-order (e.g. `"Insufficient stock for Widget."`, `"Invalid coupon"` (404)) | Same checks as place-order |
| 422 | `{ "status": false, "message": "currency PKR does not match the charge currency USD. Reload the payment methods and try again.", "chargeCurrency": "USD" }` | `currency` or `stripeCurrency` ≠ charge currency (e.g. a display-only currency). The message starts with the field name, `currency` or `stripeCurrency`. |
| 503 | `{ "status": false, "message": "The payment provider is temporarily unavailable. Please try again in a moment.", "reason": "checkout_session_failed", "retryable": true, "referenceId": "<uuid>", "stripeErrorCode": null }` | Stripe outage, connection failure or rate limit while creating the session. Retry the same request. Nothing was written (the pending row is deleted). |
| 500 | `{ "status": false, "message": "The payment could not be started. Please try again later or contact the store with reference <uuid>.", "reason": "checkout_session_failed", "retryable": false, "referenceId": "<uuid>", "stripeErrorCode": "<code or null>" }` | Stripe rejected the session (store configuration, account permissions, parameters) or another server error. Show the message; support finds the Stripe request id and error in the log by `referenceId`. Nothing was written. Never 502 (Cloudflare would replace a 502 with its own error page). |
| 500 | Laravel default error | Any other exception from session creation (e.g. platform secret missing). Not caught by the controller. |

- **Frontend notes:**
  - Initialise Stripe.js with the publishable key and `stripeAccount` of the **charge** currency (from the payment-methods endpoint), then `initCheckout({ clientSecret })`. Store `sessionId` (needed to complete the order).
  - On 422 with `chargeCurrency`, reload payment methods and retry with that currency. Do not try to charge in a display-only currency.
  - Each call creates a new session; an abandoned one simply expires. Do not reuse a `clientSecret` after the cart changes.
  - Build a `/checkout/complete?session_id=...` page. Stripe redirects there after redirect-based methods.

- **Source:** `OrderController@createStripeCheckoutSession` (`app/Http/Controllers/api/Web/OrderController.php:4120`), which runs `store()` in `'quote'` stage (`:5255`). Also `App\Services\StripeCheckoutSessionService::create`, `StripeOrderSummary::checkoutSessionLineItems`, and the `StripeCheckoutSession` model (`payload` cast `encrypted:array`).

---

#### POST /api/web/orders/place-order (completing a Checkout Session)
- **Purpose:** Create the order for a **paid** Checkout Session from the payload stored at session creation. If the order already exists (webhook or earlier call), it returns that order.
- **Auth:** Must be the shopper who started the checkout. If the session was started by a signed-in user, the same Bearer token is required. If it was started by a guest, body `email` must equal the checkout email (case-insensitive). `X-Session-ID` is **not** checked in this branch.
- **Headers:** `X-Store-Hash` (required), `Authorization` (required for sessions started while signed in), `Content-Type: application/json`.
- **Query parameters:** None
- **Request body:** Triggered whenever `checkoutSessionId` is non-empty. **Only these two fields are read**; everything else is ignored (the stored payload is used).
```json
{ "checkoutSessionId": "cs_test_a1B2c3", "email": "ada@example.test", "paymentMethodId": "" }
```

| Field | Type | Required | Notes |
|---|---|---|---|
| `checkoutSessionId` | string | yes | `starts_with:cs_`, max 255 |
| `email` | string (email) | guests: effectively yes | `nullable\|email`. A guest session without a matching email returns 403. |
| other place-order fields | – | no | Ignored. Sending the usual payload is harmless. |

- **Success response:** `200`, in the normal place-order shape:
```json
{
  "status": true,
  "message": "Order placed successfully.",
  "payment_intent_id": "pi_3Q...",
  "payment_status": "succeeded",
  "capture_method": "automatic",
  "risk_score": null,
  "risk_level": null,
  "order_number": "1001",
  "data": [ { "orderNumber": "1001", "...": "OrderResource fields (see place-order section)" } ]
}
```
  Repeat call (or the webhook already created it):
```json
{
  "status": true,
  "message": "Order already placed successfully.",
  "payment_intent_id": "pi_3Q...",
  "payment_status": null,
  "capture_method": "automatic",
  "order_number": "1001",
  "data": [ { "...": "OrderResource" } ]
}
```
  `payment_status` is `null` and `risk_score`/`risk_level` are absent in the "already placed" shape. The resulting payment is `completed` (automatic capture) or `authorized` (manual); the order is created `Awaiting Payment` either way.
- **Errors:**

| Status | Message / body | When |
|---|---|---|
| 422 | Laravel validation body (`errors.checkoutSessionId` / `errors.email`) | Bad `checkoutSessionId` format or invalid email |
| 400 | `"Store not selected"` | – |
| 404 | `"Checkout session not found."` | No pending checkout with this ID in this store |
| 409 | `{ "status": false, "message": "This checkout session can no longer be completed.", "reason": "<failure_reason or status>" }` | Session already `expired` or `failed` without an order (a settled mismatch returns its 422 above instead). `reason` is e.g. `session_expired`, `async_payment_failed`, `order_rejected_422`, `expired` or `failed`. |
| 403 | `"This checkout belongs to another customer."` | Wrong or missing user, or guest email mismatch |
| 503 | `"The payment could not be confirmed with Stripe. Do not pay again; the order is created as soon as Stripe confirms it."` | Stripe unreachable, or the session's account or environment can no longer be used |
| 409 | `{ "status": false, "message": "The payment for this checkout is not complete yet.", "reason": "awaiting_payment" }` | Delayed payment method still processing (marks the session `awaiting_payment`) |
| 409 | `{ "status": false, "message": "This checkout session has not been paid.", "reason": "session_not_complete" }` | `reason` is one of `session_not_complete`, `session_expired` (also marks it expired), `session_not_found`, `payment_not_successful` |
| 422 | `{ "status": false, "message": "This checkout session has not been paid.", "reason": "amount_mismatch" \| "session_mismatch", "paymentReleaseStatus": "..." }` | Stripe's session or intent does not match the stored amount, currency, store or reference. No order is created. The failure is recorded on the pending checkout (reason, Stripe IDs, details). The payment is released (authorization canceled / charge refunded, Stripe idempotency keys `release_cancel_<pi>` / `release_refund_<pi>`) **only** when Stripe confirms the intent belongs to this checkout (session and intent metadata `storeId`/`pendingCheckoutId`, the session's account, livemode, no payment row uses it); otherwise `manual_review`, never refunded. `paymentReleaseStatus`: `refunded`, `canceled`, `manual_review` (final: the session becomes `failed`, and every later place-order call, webhook and status read returns the same outcome without calling Stripe), or `not_charged`, `pending_release` (intent processing), `release_failed` (retried on the next call; the webhook answers 500 so Stripe redelivers). Rows with a release status are never pruned. |
| 409 | `"The checkout data for this session is no longer available."` | Stored payload is gone |
| 422 | `"The order total changed after payment. The payment is released and the order was not placed."` | Re-pricing at completion differs from the paid amount |
| 4xx (not 409) | any place-order rejection (stock, coupon limit, product removed, ...) | The store rejects the paid checkout for good. The session is marked `failed` (`order_rejected_<status>`) and the payment is **released**: the authorization is cancelled or the charge refunded. |
| 500 | `"Order creation failed"` + `error` | Server error. The payment is kept, and a retry or the webhook can still create the order. |

- **Frontend notes:**
  - Call this after `checkout.confirm()` resolves successfully. On 409 `awaiting_payment` or 503, tell the shopper **not to pay again**. Poll `GET /api/web/checkout/stripe-session/{sessionId}` until `orderCreated` is true; the webhook creates the order.
  - The call is idempotent: retrying returns the same `order_number`.
  - Guests must send the same `email` they checked out with.
- **Source:** `OrderController@store` (`:4537`) branches to `completeStripeCheckoutSession` (`:4322`), then `runCheckoutSessionCompletion` (`:4396`) and `store()` in `'complete'` stage. Also `StripeCheckoutSessionService::verifyPaid`.

**Paid means** (`verifyPaid`): session `status: complete`, amount and currency equal to the stored values, session metadata `storeId`/`pendingCheckoutId` matching, and a PaymentIntent with the same amount and currency that is either `succeeded` with session `payment_status: paid` (automatic capture) or `requires_capture` (manual capture).

---

#### GET /api/web/checkout/stripe-session/{sessionId}
- **Purpose:** Read-only status of a Checkout Session for the return page. It asks Stripe for the live state until the order exists. **It never creates or changes an order.** It only marks the session `expired` or `awaiting_payment` when Stripe reports that.
- **Auth:** Only the shopper who started the checkout. A session started by a signed-in user needs that user's Bearer token. A guest session needs the same `X-Session-ID` (normalized; quotes are ignored) **or** `?email=` equal to the checkout email. Anyone else gets 404. A signed-in user cannot read a guest's session without the session ID or email.
- **Headers:** `X-Store-Hash` (required), `X-Session-ID` (guests), `Authorization` (signed-in).
- **Throttle:** 60 requests/minute. The route only matches `cs_[A-Za-z0-9_]+`; anything else is a router 404.
- **Query parameters:**

| Name | Type | Required | Notes |
|---|---|---|---|
| `email` | string | no | Guest alternative to `X-Session-ID` (case-insensitive match) |

- **Request body:** None
- **Success response:** `200`
```json
{
  "status": true,
  "data": {
    "sessionId": "cs_test_a1B2c3",
    "checkoutStatus": "pending",
    "reason": null,
    "stripeStatus": "complete",
    "paymentStatus": "paid",
    "paymentIntentStatus": "succeeded",
    "paid": true,
    "orderCreated": false,
    "orderNumber": null,
    "paymentIntentId": "pi_3Q...",
    "currency": "GBP",
    "amount": 2500,
    "amountDecimal": "25.00",
    "presentmentCurrency": "USD",
    "presentmentAmount": 3100,
    "captureMethod": "automatic",
    "livemode": false,
    "expiresAt": "2026-12-06T10:00:00+00:00",
    "completedAt": null
  }
}
```

| Key | Type | Notes |
|---|---|---|
| `sessionId` | string | |
| `checkoutStatus` | string | Backend state: `pending` \| `awaiting_payment` \| `completed` \| `failed` \| `expired`. It stays `pending` for a paid session until the order is created. |
| `reason` | string\|null | Live reason (`session_not_complete`, `awaiting_payment`, `session_expired`, `payment_not_successful`, `amount_mismatch`, `session_mismatch`, `session_not_found`), else the stored failure reason; null when paid |
| `stripeStatus`, `paymentStatus`, `paymentIntentStatus` | string\|null | Stripe's own values. `null` when Stripe was not asked: the order exists, or the session is `failed`. |
| `paid` | bool | True if the order exists, or Stripe reports paid (or authorized for manual capture) and the session matches |
| `orderCreated` | bool | |
| `orderNumber` | string\|null | Public order number |
| `paymentIntentId` | string\|null | |
| `currency` | string | Charge currency |
| `amount` | int | Stripe minor units |
| `amountDecimal` | string | e.g. `"25.00"` (a string, from `CurrencyConverter::fromMinorUnits`) |
| `presentmentCurrency`, `presentmentAmount` | string\|null, int\|null | What the shopper actually paid with Adaptive Pricing |
| `captureMethod` | `"automatic"`\|`"manual"` | |
| `livemode` | bool | |
| `expiresAt`, `completedAt` | ISO-8601\|null | |
| `paymentReleaseStatus` | string\|null | Only for a paid session that did not match its checkout (see the place-order 422 above); null otherwise |

- **Errors:**

| Status | Message / body | When |
|---|---|---|
| 400 | `"Store not selected"` | – |
| 404 | `"Checkout session not found."` | Unknown session, another store's session, or the caller is not the owner |
| 503 | `{ "status": false, "message": "The payment status could not be read from Stripe. Try again shortly.", "data": { ...stored state, Stripe fields null... } }` | Stripe unreachable, or the account/environment is no longer usable |

- **Frontend notes:** Use it for display only. To create the order, call place-order with `checkoutSessionId` (or wait for the webhook). Poll when `paid: true` and `orderCreated: false`.
- **Source:** `OrderController@showStripeCheckoutSession` (`:4203`), `ownsCheckoutSession` (`:4254`), `checkoutSessionStatusData` (`:4279`)

---

#### POST /api/web/stripe/express-checkout/create-intent
- **Purpose:** Create a PaymentIntent for wallet / Express Checkout Element buttons (Apple Pay, Google Pay, Link, ...). The amount is computed exactly as place-order prices a single-destination checkout without a coupon: catalog prices converted to the charge currency with `CheckoutPricing` (store exchange rate, line rounding), plus the server-quoted shipping rate in that currency, rounded to card precision. It is created on the charge currency's connected account.
- **Auth:** Optional. A Bearer token or `X-Session-ID` only scopes the idempotency key.
- **Headers:** `X-Store-Hash` (required), `Content-Type: application/json`, `Idempotency-Key` (optional; without it a random UUID is used, so retries create new intents), `X-Session-ID` (optional).
- **Query parameters:** None
- **Request body:**
```json
{
  "products": [{ "product_id": 12, "quantity": 1 }],
  "methodId": 1,
  "serviceType": "flat_rate",
  "destination": { "countryCode": "US", "state": "CA", "postal_code": "90210" },
  "currency": "USD"
}
```

| Field | Type | Required | Notes |
|---|---|---|---|
| `products` | array (min 1) | yes | `products.*.product_id` (int, exists) and `products.*.quantity` (int ≥ 1). Snake_case keys. |
| `methodId` | int ≥ 1 | yes | Shipping method; the rate is re-quoted server-side |
| `serviceType` | string | no | |
| `destination` | object | yes | `country_code`/`countryCode` (2 characters), `state`, `city`, `postal_code` |
| `currency` | string(3) | no | An enabled store currency; defaults to the **store default currency**. A display-only currency is refused (422 with `chargeCurrency`); an unknown or disabled one is 404 `"Currency not found"`. |
| `shippingCost`, `discountAmount`, `manualDiscount` | number | no | Accepted but **ignored**: discounts are forced to 0 and shipping is re-quoted |
| `isMultiAddress` | bool | no | `true` returns 422 |
| `destinations` | array | no | Accepted, unused |

- **What Stripe receives:** `amount` (minor units), `currency`, and `capture_method` from the store setting (`automatic` for authorize_capture, else `manual`). With settings active: `payment_method_types` (card/link), or `automatic_payment_methods: {enabled: true}` + `payment_method_configuration`, plus `statement_descriptor_suffix`. With settings inactive: `automatic_payment_methods: {enabled: true}`. `metadata: { store_id, checkout_type: "express_checkout", currency }`. Not sent: `confirm`, customer, receipt email or shipping.
- **Success response:** `200` (snake_case keys)
```json
{
  "status": true,
  "message": "Express Checkout PaymentIntent created.",
  "data": {
    "payment_intent_id": "pi_3Q...",
    "client_secret": "pi_3Q..._secret_...",
    "amount": 30.5,
    "amount_cents": 3050,
    "currency": "usd",
    "status": "requires_payment_method",
    "capture_method": "manual"
  }
}
```
- **Errors:**

| Status | Message / body | When |
|---|---|---|
| 422 | Laravel validation body | Validation failure |
| 400 | `"Store not selected."` | – |
| 422 | `"Express checkout does not support multi-destination orders."` | `isMultiAddress: true` |
| 404 | `{ "status": false, "message": "Product not found.", "product_id": 12 }` | Product not in this store |
| 422 | `"Insufficient stock for <name>."` | |
| 422 | shipping quote error message | `CheckoutShippingQuoteService` refused the method/destination |
| 422 | `"Payment amount must be greater than zero."` | |
| 404 | `"Currency not found"` | `currency` is not an enabled currency of the store |
| 422 | `"Store default currency is not configured."` | No `currency` and no enabled default |
| 422 | `{ "status": false, "message": "This currency is display-only. Use the charge currency for express checkout.", "chargeCurrency": "USD" }` | Display-only currency |
| 422 | `"The selected currency has no valid exchange rate."` | |
| 422 | `"Stripe is not enabled for this currency."` / `"No Stripe payment methods are enabled for this currency."` | |
| 500 | `<Stripe error message>` | Stripe API error |
| 500 | `"Unable to create payment."` | Any other error, including no connected account for the currency |

- **Source:** `StripePaymentController@createExpressCheckoutIntent` (`app/Http/Controllers/api/Web/StripePaymentController.php:1608`)

#### POST /api/web/stripe/express-checkout/update-intent
- **Purpose:** Re-price an express PaymentIntent after the shopper picks a shipping rate.
- **Auth:** Optional. **Headers:** `X-Store-Hash` (required), `Content-Type`.
- **Query parameters:** None
- **Request body:** the same fields as create-intent (without `isMultiAddress`/`destinations`) plus:

| Field | Type | Required | Notes |
|---|---|---|---|
| `paymentIntentId` (or legacy `payment_intent_id`) | string `pi_...` | yes (one of them) | It must exist on the charge currency's account and carry `metadata.store_id` = this store and `metadata.checkout_type = express_checkout`; its currency must equal the charge currency. |

- **What it does:** re-prices with the same server quote as create-intent (client `shippingCost`/discounts ignored) and calls `PaymentIntent::update(<id>, { amount, metadata }, { stripe_account })` on the charge currency's account.
- **Success response:** `200` `{ "status": true, "message": "Express Checkout PaymentIntent updated.", "data": { "payment_intent_id", "amount", "amount_cents", "currency", "status", "paymentIntentId", "amountCents" } }` (camelCase aliases added; snake_case keys kept)
- **Errors:**

| Status | Message / body | When |
|---|---|---|
| 422 | Laravel validation body | |
| 400 | `"Store not selected."` | |
| 403 | `"Invalid payment intent."` | Intent not found on this currency's account, or its store / checkout_type does not match |
| 422 | `"PaymentIntent currency does not match the requested currency."` | |
| 422 | `{ "message": "PaymentIntent can no longer be updated.", "payment_status": "<status>" }` | Intent not in `requires_payment_method` / `requires_confirmation` |
| 404 / 422 | product, stock, shipping, zero-amount messages as in create-intent | |
| 422 | `"Unable to update payment amount."` | Stripe API error |
| 404 / 422 | currency errors as in create-intent | |
| 500 | `"Unable to update Express Checkout."` | Any other error |

- **Source:** `StripePaymentController@updateExpressCheckoutIntent` (`:1942`)

**How an express payment becomes an order** (verified by `tests/Feature/Mysql/StripeExpressCheckoutTest.php`):
1. `create-intent` with the cart, `methodId`, `destination` and the charge `currency`. Initialise the Express Checkout Element with `amount_cents`/`currency` and `stripeAccount` of that currency.
2. On a shipping-rate or address change in the wallet sheet: `update-intent` with `paymentIntentId`, then update the element with the returned `amountCents`.
3. Confirm in the browser (`stripe.confirmPayment({ elements, clientSecret, redirect: "if_required" })`).
4. `POST /api/web/orders/place-order` with the normal single-address payload (wallet name, email, address), the same products/`methodId`/`destination`/`selectedCurrency`, `amount` = `amount_cents`, `paymentIntentId` = the express intent and `paymentMethodId` = the intent's `payment_method`. place-order re-prices, verifies amount, currency, payment method and `metadata.store_id` on the same account, and records the order (no second PaymentIntent). A retry returns the same order.

Limits: express pricing has no coupon or merchant-draft discount, so a cart with a coupon must not use express checkout (place-order would refuse the amount with 422 *"This payment does not match the current checkout."*, and that path does not release the intent). A shopper who pays and never reaches place-order has a payment without an order; no webhook creates one (express intents carry no stored checkout payload).

---

#### GET /api/web/stripe/saved-payment-methods
- **Purpose:** List the signed-in shopper's saved cards for one currency. Each currency may use a different Stripe account, so saved cards differ by currency.
- **Auth:** Bearer required (`auth:sanctum`). The user must be a customer (`userRole = 2`) of this store.
- **Headers:** `X-Store-Hash`, `Authorization: Bearer <token>`.
- **Query parameters:**

| Name | Type | Required | Notes |
|---|---|---|---|
| `currency` | string(3), alpha | no | Defaults to the store's default Stripe currency |

- **Request body:** None
- **Success response:** `200`
```json
{
  "status": true,
  "message": "Saved cards retrieved successfully.",
  "data": {
    "currency": "GBP",
    "savedCardsEnabled": true,
    "paymentMethods": [
      { "id": "pm_1Q...", "brand": "visa", "last4": "4242", "expMonth": 12, "expYear": 2030, "wallet": null }
    ]
  }
}
```
  `paymentMethods` is `[]` when saved cards are off or the shopper has no Customer on that account.
- **Errors:**

| Status | Message / body | When |
|---|---|---|
| 401 | `{ "message": "Unauthenticated." }` | No or invalid token |
| 422 | `{ "status": false, "message": "Validation failed.", "errors": {...} }` | Bad `currency` |
| 400 | `"Store not selected."` | |
| 403 | `"Sign in as a customer of this store."` | Token is not a customer of this store |
| 422 | `"Select a currency."` | No currency given and no default |
| 422 | Account message, or `"Stripe is not available for this currency."` | No usable Stripe account for the currency |
| 502 | `"Saved cards could not be loaded. Try again."` | Stripe error |

- **Frontend notes:** Pay with a saved card by sending its `id` as `paymentMethodId` to place-order (path A). Save a new card with `savePaymentMethod: true` (path A only, not Checkout Sessions).
- **Source:** `StripeSavedPaymentMethodController@index` (`app/Http/Controllers/api/Web/StripeSavedPaymentMethodController.php:33`), `StripeCheckoutCustomers::savedCards`

#### DELETE /api/web/stripe/saved-payment-methods/{paymentMethodId}
- **Purpose:** Detach one of the shopper's own saved cards. This still works after the store turns saved cards off.
- **Auth / Headers / Query:** same as the list (`?currency=` selects the account).
- **Request body:** None
- **Success response:** `200` `{ "status": true, "message": "Saved card removed successfully." }`
- **Errors:** `404 "Saved card not found."` (ID not `pm_[A-Za-z0-9]+`, no Customer, or the card belongs to someone else). `502 "The saved card could not be removed. Try again."` Also 401/403/422/400 as for the list.
- **Source:** `StripeSavedPaymentMethodController@destroy` (`:66`)

---

#### Webhooks (backend-only, the storefront never calls these)

##### POST /api/stripe/connect/webhook
Connected-account events, with no tenant middleware. The signature is verified against the Connect test and live secrets. The store is found from `event.account` (central `stripe_currency_accounts`, legacy `stores.stripe_account_id`). The environment must match. Each event is applied at most once (event ledger).

| Event | Effect |
|---|---|
| `checkout.session.completed` | Paid, or manual capture: **creates the order** (same code as place-order completion) unless it exists. Unpaid with automatic capture (delayed method): session marked `awaiting_payment`. |
| `checkout.session.async_payment_succeeded` | Creates the order unless it exists |
| `checkout.session.async_payment_failed` | Session `failed` (`async_payment_failed`), payload dropped |
| `checkout.session.expired` | Session `expired` (`session_expired`), payload dropped |
| `account.application.deauthorized` | Local connections to that account are closed (revoked) |
| `account.updated` | Account capability status recorded |
| `payment_intent.amount_capturable_updated` | Open payment → `authorized` |
| `payment_intent.succeeded` | Open payment → `completed`. An order still awaiting payment → `Awaiting Fulfillment`, with timeline events. |
| `payment_intent.canceled` | `pending`/`authorized` payment → `expired`. Order awaiting payment → `Payment Expired`. |
| `payment_intent.payment_failed` | Open payment → `failed`. Order awaiting payment → `Payment Failed`, with a system log. |
| `charge.refunded` | Refund recorded (`StripeRefundWebhookRecorder`) |

Session events are ignored when the account, livemode or `metadata.storeId` do not match the pending checkout. A server error creating the order returns 500, so Stripe redelivers. A paid session that does not match its pending checkout runs the same recovery as place-order (record, release once if ownership is proven, else manual review); while the release is `pending_release` or `release_failed` the event returns 500 so Stripe redelivers it, and once the outcome is final every redelivery is acknowledged without another refund or cancel. Duplicate event IDs return `duplicate: true`; different events for the same session, and a webhook racing the browser completion, serialize on the pending-checkout row lock and produce one order (tests in `tests/Feature/Mysql/StripeCheckoutRecoveryTest.php`). Responses: `{ "received": true }` (plus `"duplicate": true`); 400 for a bad signature or environment mismatch; 409 when the event is in progress or the claim was lost; 500 when not configured or processing failed. Source: `StripeConnectWebhookController@handle` (`app/Http/Controllers/api/Web/StripeConnectWebhookController.php:22`), `App\Services\StripeCheckoutSessionWebhook`.

##### POST /api/stripe/webhook/{storeHash}/{environment}
The per-store platform-account webhook. `storeHash` matches `store-[a-z0-9]{12}` and `environment` is `test|live`. The secret is the store's saved endpoint secret, falling back to the platform secret. A disabled endpoint returns 403. The first valid event marks the endpoint verified. Events with the wrong livemode get 400.
- `checkout.session.*`: same handling as above, for sessions created in platform mode (Stripe Connect disabled). Returns `{ "status": "success", "message": "Checkout Session event: <outcome>." }`.
- `charge.refunded`, `payment_intent.amount_capturable_updated`, `payment_intent.succeeded`, `payment_intent.canceled`, `payment_intent.payment_failed`: same payment and order effects as the Connect table. A success event for an intent whose payment row does not exist yet returns 500 so Stripe retries. Failure or cancellation of unknown intents is acknowledged.
- Source: `StripePaymentController@handleWebhook` (`:1131`).

---

#### Dashboard-only Stripe Connect endpoints (the storefront must NOT call these)
Both endpoints sit under `/api/dashboard` with `store.hash`, `tenant.database`, `auth:sanctum` (staff token), `tenant.dashboard` and `permission:manage_payments`. Body: `{ "currency": "GBP" }` (required, 3 letters).
- **POST /api/dashboard/stripe/connect/wallet-domain**: the merchant registers the storefront domain (`stores.base_url`) for Apple Pay / Google Pay on the currency's connected account and saves the wallet status. 422 `storefront_domain_missing` when the store has no storefront URL. Source: `StripeConnectController@registerWalletDomain` (`app/Http/Controllers/api/Web/StripeConnectController.php:969`).
- **POST /api/dashboard/stripe/connect/refresh-status**: re-reads the connected account's capabilities from Stripe and may activate the currency. Returns `available`, `unavailableReason`, `chargesEnabled`, `cardPayments` and similar status fields. Source: `StripeConnectController@refreshStatus` (`:884`).

---

#### Mismatches / caveats
1. **Fixed.** `update-intent` now calls `PaymentIntent::update($id, $params, $opts)` statically on the charge currency's account (tested). Was: It calls `$intent->update([...], $stripeOptions)` on an instance. In stripe-php 20.x, `PaymentIntent::update($id, $params, $opts)` is static, so the params array is passed as `$id`. The expected result is a `TypeError` caught as 500 `"Unable to update Express Checkout."`, and the amount is never updated. Not covered by tests.
2. **Fixed (via place-order) / Requires decision for abandoned payments.** Express intents are priced like place-order and complete through place-order with `paymentIntentId` (tested). When place-order no longer matches the confirmed express intent (cart, coupon or shipping changed), it answers 422 `{status:false, message, reason:"express_payment_released", paymentReleased:true}` and cancels the authorization (or refunds the charge) once, with the fixed `release_cancel_<pi>` / `release_refund_<pi>` idempotency keys, only when the intent's metadata names this store and `express_checkout`, it was read on this checkout's account and the request carries the intent's own PaymentMethod (tested); a payment never followed by place-order still has no order and no automatic release. Was: There is no order-creation endpoint or webhook for `checkout_type: express_checkout` intents (the existing docs agree). A shopper could be charged without an order.
3. **Fixed for currency; coupons Requires decision.** Currency defaults to the store default, must be enabled and transactional, and prices are converted with `CheckoutPricing`; coupons are still not supported by express. Was: `currency` defaults to `USD`, not the store default. Products use `catalogPrice` (the base `price`) with no exchange rate even for a non-default currency, while shipping is quoted in `currency`. Discounts and coupons are forced to 0. The currency is not checked for being enabled or transactional.
4. **Partly fixed.** `update-intent` accepts `paymentIntentId` and adds `paymentIntentId`/`amountCents`; create-intent and place-order top-level keys unchanged (owner constraint / API contract). Was: for request (`payment_intent_id`, `products.*.product_id`) and response keys (`payment_intent_id`, `client_secret`, `amount_cents`, `capture_method`). Place-order's top-level response is snake_case too (`payment_intent_id`, `order_number`, ...). The Checkout Session endpoints and saved cards are camelCase.
5. **Fixed (coordinator, place-order).** Validation failures now return 422 `{status:false,message,errors}` in every stage. Was: **Validation errors in the place-order payload** (also when sent to `checkout/stripe-session`) return **500** `"Order creation failed"` with a generic `error` (the real message only with `APP_DEBUG`), not 422. This is caught by the `catch (\Exception)` in `store()`, and the tests confirm it. Only the guest `X-Session-ID` check and the `currency`/`stripeCurrency` and `checkoutSessionId` validations give a normal Laravel 422.
6. **Requires decision.** Unchanged by design (completion proves ownership by email; status allows the session ID). **Completing a guest Checkout Session needs the body `email`**, not `X-Session-ID`. The status endpoint accepts either `X-Session-ID` or `?email=`, so the two endpoints use different ownership rules.
7. **Requires decision.** Unchanged by design (prevents open redirects). **`returnUrl` cannot be sent.** It is fixed to `<store frontend URL>/checkout/complete?session_id={CHECKOUT_SESSION_ID}`; the storefront must serve that path.
8. **Requires decision (doc only).** Code is correct; the older doc wording needs updating. **`docs/stripe-dynamic-frontend-integration.md` §D.8 says "one line item for the re-priced total".** The code now sends one line per product plus a `Shipping` line when they add up exactly and there is no discount; otherwise a single `"Order from <store>"` line.
9. **Fixed.** The mismatch is recorded and the payment released once when ownership is proven, else `manual_review` (`paymentReleaseStatus`, tested). Was: the order is not created and the payment is **not** released automatically (it is only logged as critical). On other permanent 4xx rejections the payment is released.
10. **Requires decision.** Unchanged by design (use `paid`/`orderCreated`; a mismatch now also shows `paymentReleaseStatus`). **`checkoutStatus` stays `pending`** for a session that Stripe reports paid until the order exists. Use `paid` and `orderCreated` rather than `checkoutStatus`.
11. **Requires decision.** Unchanged (number assigned after payment by design). Creation metadata is now `store_id` only. The post-order update sets the `"Order # <n> for <email>"` description. That update is best effort and only logged on failure.
12. **Requires decision.** Not changed (create-intent kept minimal); send an `Idempotency-Key` header. Was: when no `Idempotency-Key` header is sent, so network retries create duplicate intents.
13. **Requires decision.** Unchanged (product scope). **The Checkout Session flow does not support saved cards** (`savePaymentMethod` is stripped). A Customer is created only when `createCustomerOnPaymentAttempt` is on (`customer_creation: always`).

### 8.5 After the order: details, history, tracking

All routes below are under `/api/web/...` and need `X-Store-Hash`. Send `Accept: application/json` on every call: Laravel's own 401/404/422 responses (thrown outside the controllers' try/catch) are rendered as JSON only when the request expects JSON.

**Which identifier each endpoint takes**

| Endpoint | Identifier | Notes |
|---|---|---|
| `GET orders/order-detail` | `orderId` = order number | Recommended endpoint for the thank-you page and the order page |
| `POST orders/order-details` | `orderId` (or `orderNumber`) = order number | Response `id` is the order number |
| `GET orders/show/{id}` | order number (placed) or internal id (draft) | `?isDraft=1|0` chooses which one |
| `GET orders/my-orders` | none (list) | `id` = order number |
| `GET orders/my-orders-list` | none (list) | `id` = order number |
| `GET customers/my-orders` | none (list) | `id` = order number (internal id for drafts) |
| `GET order-items/order-items/{orderId}` | order number (`?isDraft=1`: a draft's internal id) | A legacy internal `orders.id` is still accepted when no order has that number, only for the caller's own order |
| `POST orders/track-order` | `orderNumber` + email | |
| `GET shipments` | none (list) | `orderId` = order number |
| `GET orders/customer/invoices/{ids}` | comma-separated order numbers | |
| `POST orders/add-notes/{orderId}` | order number, or internal id for a draft | `?isDraft=1|0` |
| `POST orders/return-order` | `orderId` = order number | |

The public order identifier is `orderNumber`, a string that may be zero-padded (for example `"0004"`). Keep it as a string. Never convert it to a number.

---

#### GET /api/web/orders/order-detail
- **Purpose:** Read one placed order. Works for guests (thank-you page, guest order lookup) and for signed-in shoppers. This is the endpoint to use after checkout.
- **Auth:** Optional. The route has no `auth:sanctum` middleware. Always scoped to the store (`store_id = current_store_id()`), `is_draft = 0`, and an exact `order_number`. Then (`App\Support\StorefrontOrderAccess::canRead`):
  - **Identity:** a bearer token counts only when it resolves to a user of **this** store. No token, a placeholder (`Bearer null`, `Bearer undefined`, `Bearer `), an invalid/expired token or a token of another store's user = no identity (guest request, not 401).
  - **Registered customer's order** (`orders.user_id` set): readable with the owner's token. A billing email **never** opens it. Without any token, the `X-Session-ID` that placed it also opens it (session_id is only stored for orders placed without a token). A signed-in shopper never reads another account's order, whatever session/email they send.
  - **Guest order** (`orders.user_id` NULL): readable with or without a token when either credential matches:
    - `X-Session-ID` equals `orders.session_id` (normalized: surrounding whitespace and `"`/`'` trimmed; legacy quoted values matched exactly);
    - `email` equals the billing email (`billing_informations.email`, case-insensitive, trimmed) **and** the order is a genuine guest order: its customer record is not linked to a registered account (`users.customer_id`).
  - No token, no session and no email: 404.
- **Headers:** `X-Store-Hash` (required); `X-Session-ID` (guest, recommended); `Authorization: Bearer <token>` (signed-in); `Accept: application/json`.
- **Query parameters:**

| name | type | required | notes |
|---|---|---|---|
| `orderId` | string | yes | **Order number**, not the internal id. Trimmed, then matched exactly: `"0004"` ≠ `"4"`. Sending the internal `orders.id` returns 404 (tested). |
| `email` | string (email) | no | Guest fallback credential. Trimmed. Must be a valid email if sent. Ignored for signed-in shoppers. |

- **Request body:** None.
- **Success response:** `200`
```json
{
  "status": true,
  "message": "Order retrieved successfully.",
  "data": {
    "id": "1001",
    "orderNumber": "1001",
    "status": "Awaiting Fulfillment",
    "shippingCost": "10.00",
    "staffNotes": null,
    "trackingNumber": null,
    "shippedAt": null,
    "discountAmount": "0.00",
    "manualDiscount": null,
    "couponCode": null,
    "totalAmount": "50.00",
    "amountDecimal": 50,
    "currencyCode": "USD",
    "currencySymbol": "$",
    "exchangeRate": "1.000000",
    "displayCurrencyCode": "GBP",
    "displayCurrencySymbol": "£",
    "displayExchangeRate": "0.800000",
    "isDisplayOnlyCurrency": true,
    "displayTotalAmount": 40,
    "displayShippingCost": 8,
    "createdAt": "2026-12-05T10:15:00.000000Z",
    "updatedAt": "2026-12-05T10:15:00.000000Z",
    "createdAtIso": "2026-12-05T10:15:00+00:00",
    "updatedAtIso": "2026-12-05T10:15:00+00:00",
    "shippedAtIso": null,
    "billingAddress": {
      "name": "Ada Lovelace", "email": "ada@example.com", "phone": null,
      "addressLine1": "1 Main St", "addressLine2": null, "city": "Austin",
      "state": "TX", "zip": "78701", "country": "US"
    },
    "customer": {
      "id": 12, "storeId": 4, "firstName": "Ada", "lastName": "Lovelace",
      "companyName": null, "email": "ada@example.com", "customerGroup": null,
      "phone": null, "storeCredit": "0.00", "receiveReviewEmails": false,
      "forcePasswordReset": false, "taxExemptCode": null, "country": "US",
      "addressLine1": null, "addressLine2": null, "state": "TX",
      "createdAt": "...", "updatedAt": "..."
    },
    "products": [
      {
        "id": 55, "name": "Lamp", "slug": "lamp", "sku": "LMP-1",
        "...": "all other ProductResource fields",
        "quantity": 3,
        "price": "12.50",
        "displayPrice": 10
      }
    ]
  }
}
```
  Field notes:
  - `id` is the public id, which equals `orderNumber` for placed orders.
  - The money fields `shippingCost`, `totalAmount`, `discountAmount` and `products[].price` are DB decimals serialized as **strings**, in the **charged** currency (`currencyCode`).
  - `displayTotalAmount`, `displayShippingCost` and `products[].displayPrice` are **numbers**, rounded to the display currency's precision. They equal the charged values when `isDisplayOnlyCurrency` is false. `displayExchangeRate` is always a 6-decimal string.
  - `amountDecimal` is the saved checkout calculation total (`order_calculations.amount_decimal`, number). It is `null` when no calculation row exists, for example on legacy orders (tested). It is never back-filled.
  - `staffNotes` is always `null` here.
  - `billingAddress` is the raw `orders.billing_address` JSON. Storefront orders fill it only from the Stripe card's billing details (`name, email, phone, addressLine1, addressLine2, city, state, zip, country`). For offline/manual payments it is usually `null`.
  - `customer` is `null` for guest orders that are not linked to a customer.
  - `products[]`: items whose product has been deleted are omitted. Each entry is the `ProductResource` catalog fields **without** the merchant-only `costPrice`, `taxClass`, `taxProviderCode`, `stopProcessingRules`, plus `quantity`, `price` (order-time values, taking a saved quantity/price override if present) and `displayPrice`.
  - `createdAtIso` / `updatedAtIso` / `shippedAtIso`: ISO-8601 with offset. The same keys exist on every order endpoint (use them instead of `createdAt`, whose format differs per endpoint).
- **Errors:**

| status | message / body | when |
|---|---|---|
| 422 | Laravel validation body (`errors.orderId` / `errors.email`) | `orderId` missing or blank, or `email` not a valid email |
| 404 | `{"status":false,"message":"Order not found."}` | No credential at all; no order matches number + store + not-draft; the access rules above refuse it (registered order by email, another shopper's order, other store, draft) |
| 403 | `{"status":false,"message":"Store not found or unauthorized."}` | `current_store_id()` empty (store hash did not resolve) |
| 500 | `{"status":false,"message":"Failed to retrieve order.","error":"<exception text>"}` | Any other exception (logged) |

- **Frontend notes:**
  - On the thank-you page, call this with the same `X-Session-ID` that was sent to place-order and the `order_number` from the place-order response. Also send the billing `email` as a fallback for guest orders, because one valid credential is enough.
  - Signed-in shoppers: send the token. Orders of their account open with the token; guest orders they placed open with the session or billing email even while signed in.
  - Guest order lookup by number + email works only for genuine guest orders. A registered customer must sign in to see their orders.
  - Show `display*` amounts to the shopper when `isDisplayOnlyCurrency` is true. The charged amounts are what the card was charged.
  - A 404 is the same response for "does not exist" and "not yours". Do not retry automatically.
- **Source:** `OrderController@detail`, `App\Support\StorefrontOrderAccess`, `App\Support\GuestSession`, `StorefrontOrderResource::sanitizeProduct`, `CurrencyPrecision`, `ProductResource`, `OrderCalculation`. Tests: `tests/Feature/Mysql/StorefrontOrderAfterPlacementTest.php`, `tests/Feature/Mysql/OrderDetailAccessTest.php`, `tests/Feature/Mysql/StripeCheckoutFlowsTest.php` (guest tests around lines 1141–1241, 1456, 1507–1540).

---

#### POST /api/web/orders/order-details
- **Purpose:** Legacy order-detail variant with a different response shape (`order` is an array holding one object). Prefer `GET order-detail`.
- **Auth:** Bearer required (`auth:sanctum` group). The order must belong to the signed-in shopper of this store (`user_id`; a token of another store's user matches nothing). The dead guest/session branch was removed.
- **Headers:** `X-Store-Hash`, `Authorization: Bearer <token>`, `Content-Type: application/json`.
- **Query parameters:** None.
- **Request body:**
```json
{ "orderId": "1001" }
```
| field | type | required | notes |
|---|---|---|---|
| `orderId` (alias `orderNumber`) | string | effectively yes | **Order number** of a placed order (trimmed, exact; drafts excluded). Not validated: missing → 404. |

- **Success response:** `200`
```json
{
  "status": true,
  "message": "Order detail retrieved successfully",
  "order": [
    {
      "id": "1001",
      "orderNumber": "1001",
      "status": "Awaiting fulfillment",
      "shippingCost": "10.00",
      "comments": null,
      "staffNotes": null,
      "isDraft": false,
      "totalAmount": "50.00",
      "amountDecimal": 50,
      "currencyCode": "USD",
      "currencySymbol": "$",
      "exchangeRate": "1.000000",
      "trackingNumber": null,
      "carrierCode": "fedex",
      "carrierName": "fedex",
      "shippedAt": null,
      "discountAmount": "0.00",
      "couponCode": null,
      "manualDiscount": 0,
      "customerId": 12,
      "customerGroup": null,
      "receiveOffers": 0,
      "customer": { "...": "CustomerResource without notes" },
      "createdAtIso": "2026-12-05T10:15:00+00:00",
      "updatedAtIso": "2026-12-05T10:15:00+00:00",
      "shippedAtIso": null,
      "billingInformation": {
        "firstName": "Ada", "lastName": "Lovelace", "phone": null, "companyName": null,
        "addressLine1": "1 Main St", "addressLine2": null, "city": "Austin", "state": "TX",
        "zip": "78701", "country": "US", "email": "ada@example.com",
        "paymentMethod": "card", "shippingMethod": "FEDEX_GROUND", "shippingData": "FedEx Ground"
      },
      "paymentMethod": {
        "method": "card", "cardType": null, "cardholderName": null, "creditCardNo": null,
        "ccv2Value": null, "expirationMonth": null, "expirationYear": null, "emailInvoice": null
      },
      "products": [ { "...": "ProductListResource of the catalog product, without costPrice/taxClass/taxProviderCode/stopProcessingRules" } ],
      "shippingDestinations": [
        {
          "address": { "firstName": "Ada", "...": "billing address fields + email" },
          "products": [ { "productId": 55, "quantity": 3, "price": "12.50" } ]
        }
      ],
      "shippingMethod": { "provider": "fedex", "cost": "10.00", "method": "FEDEX_GROUND" }
    }
  ]
}
```
  Field notes:
  - `id` is the public order id (the order number). It used to be the internal `orders.id`.
  - `staffNotes` is always `null`.
  - `products[]` skips items whose product was deleted (they used to make the whole response fail with 500).
  - `status` is passed through `ucfirst()`. It is otherwise the stored value.
  - `carrierCode` and `carrierName` both come from `orders.shipping_provider`.
  - `shippingDestinations` always contains a single group, built from the **billing** information, not from a shipping address.
- **Errors:**

| status | message / body | when |
|---|---|---|
| 404 | `{"status":false,"message":"Order not found or access denied"}` | No matching order of this shopper in this store (was HTTP 200 with the same body) |
| 401 | `{"message":"Unauthenticated."}` | No or invalid token (middleware) |
| 500 | `{"status":false,"message":"Failed to retrieve order detail","error":"..."}` | Other exception |

- **Frontend notes:** Prefer `GET order-detail`. `order[0].id` and `orderNumber` are both the order number.
- **Source:** `OrderController@showByOrderId`, `StorefrontOrderAccess`, `StorefrontOrderResource::sanitizeCustomer/sanitizeProduct`, `ProductListResource`, `OrderCalculation`. Tests: `StorefrontOrderAfterPlacementTest::test_order_details_uses_the_order_number_and_404_when_not_found`.

---

#### GET /api/web/orders/show/{id}
- **Purpose:** One order of the signed-in shopper in the `OrderResource` shape (the same shape as items of `my-orders`).
- **Auth:** Bearer required. Storefront requests are scoped to `user_id` = the token's user, who must belong to this store (another store's token matches nothing). The dead guest/session branch was removed.
- **Response resource:** storefront requests get `StorefrontOrderResource` (dashboard `show-order/{id}` keeps `OrderResource`).
- **Headers:** `X-Store-Hash`, `Authorization: Bearer <token>`.
- **Path parameter `{id}`:** the **order number** for placed orders, or the **internal id** for a draft order (drafts have no number). Resolution is done by `Order::findByPublicIdOrFail`.
- **Query parameters:**

| name | type | required | notes |
|---|---|---|---|
| `isDraft` | `1`/`0`/`true`/`false` | no | `0` looks up only a placed order by number. `1` looks up only a draft by internal id. If omitted, both lookups run. When both match, the response is 409. |

- **Request body:** None.
- **Success response:** `200`
```json
{
  "status": true,
  "message": "Order detail retrieved successfully",
  "data": {
    "id": "1001",
    "orderNumber": "1001",
    "status": "Awaiting Fulfillment",
    "shippingCost": "10.00",
    "comments": null,
    "staffNotes": null,
    "isDraft": false,
    "isDraftUrl": null,
    "deviceType": "desktop",
    "userType": "customer",
    "emailInvoice": false,
    "totalAmount": "50.00",
    "currencyCode": "USD",
    "currencySymbol": "$",
    "exchangeRate": "1.000000",
    "displayCurrencyCode": "USD",
    "displayCurrencySymbol": "$",
    "displayExchangeRate": "1.000000",
    "discountAmount": "0.00",
    "couponCode": null,
    "manualDiscount": 0,
    "newsletter": false,
    "orderPlaceCountry": "US",
    "isSaveAddressForShipping": false,
    "isSaveAddressForBilling": false,
    "billingSame": true,
    "isMessage": 0,
    "messageCount": 0,
    "shipmentId": null,
    "trackingNumber": null,
    "carrierCode": null,
    "carrierName": null,
    "shippedAt": null,
    "payment": {
      "payment_status": "requires_capture", "amount": "50.00", "discountAmount": "0.00",
      "paymentStatus": "requires_capture"
    },
    "billingInformation": {
      "firstName": "Ada", "lastName": "Lovelace",
      "companyName": null, "email": "ada@example.com", "phone": null, "addressLine1": "1 Main St",
      "addressLine2": null, "city": "Austin", "state": "TX", "zip": "78701", "country": "US",
      "paymentMethod": "card", "shippingMethod": "FEDEX_GROUND", "shippingData": "FedEx Ground",
      "createdAt": "...", "updatedAt": "..."
    },
    "billingAddress": {
      "name": "Ada Lovelace", "firstName": "Ada", "lastName": "Lovelace", "companyName": null,
      "email": "ada@example.com", "phone": null, "addressLine1": "1 Main St", "addressLine2": null,
      "city": "Austin", "state": "TX", "zip": "78701", "country": "US"
    },
    "notes": ["Please leave at the door"],
    "products": [
      { "id": 55, "name": "Lamp", "sku": "LMP-1", "price": "12.50", "quantity": 3, "image": [], "...": "see OrderResource" }
    ],
    "customer": { "...": "CustomerResource without notes, or null" },
    "shippingDestinations": [],
    "createdAt": "2026-12-05 10:15:00",
    "updatedAt": "2026-12-05 10:15:00",
    "createdAtIso": "2026-12-05T10:15:00+00:00",
    "updatedAtIso": "2026-12-05T10:15:00+00:00",
    "shippedAtIso": null
  }
}
```
  Field notes:
  - `id` is the order number, or the internal id for drafts.
  - Removed on the storefront (merchant-only): `ipAddress`; `payment.id`, `payment.payment_intent_id`, `payment.risk_score`, `payment.risk_level`; `billingInformation.id/storeId/customerId/userId`; `customer.notes`; `products[].costPrice/taxClass/taxProviderCode/stopProcessingRules`. `staffNotes` is always `null`. `payment.paymentStatus` was added (camelCase copy of `payment_status`).
  - `billingAddress` is normalized here: it comes from `orders.billing_address`, falling back to the billing information.
  - `payment` keys are **snake_case**.
  - `products[].price` and `products[].quantity` are the order-item values. The resource also writes the catalog `price` first, but the item price overwrites it.
  - `isMessage` is always `0` on this endpoint because `withExists('messages')` is not loaded here.
  - `shippingDestinations` is always `[]` because the relation is not loaded.
- **Errors:**

| status | message / body | when |
|---|---|---|
| 404 | `{"status":false,"message":"Order not found or access denied"}` | No match for this user/store |
| 409 | `{"status":false,"message":"This identifier matches both a draft and a placed order. Send isDraft=1 for the draft or isDraft=0 for the order."}` | `isDraft` omitted and the value matches both a placed order number and a draft id |
| 422 | `{"status":false,"message":"isDraft must be 1 or 0."}` | `isDraft` present but not boolean |
| 403 | `{"status":false,"message":"Store not found or unauthorized."}` | Store did not resolve |
| 401 | `{"message":"Unauthenticated."}` | No or invalid token |
| 500 | `{"status":false,"message":"Failed to retrieve order detail","error":"..."}` | Other exception |

- **Frontend notes:** Always send `?isDraft=0` when opening a placed order by its number. That avoids the 409 ambiguity, which can only happen when the shopper owns both a draft whose internal id equals one of their order numbers. This rule is intentional (never guess between the two identifier types).
- **Source:** `OrderController@show`, `StorefrontOrderResource`, `findSharedOrder` (:6402), `Order::findByPublicIdOrFail` (app/Models/Order.php:199), `OrderResource`.

---

#### GET /api/web/orders/my-orders
- **Purpose:** Paginated order history of the signed-in shopper, as full `OrderResource` objects. Drafts are excluded.
- **Auth:** Bearer required. Storefront requests always add `user_id = <token user>` (a user of this store; another store's token lists nothing). Items are `StorefrontOrderResource` (same fields as `GET orders/show/{id}` above).
- **Headers:** `X-Store-Hash`, `Authorization: Bearer <token>`.
- **Query parameters:** The action is shared with the dashboard, so it accepts many filters. The ones that make sense for a shopper:

| name | type | required | notes |
|---|---|---|---|
| `perPage` | int | no | Default 20, max 50 |
| `page` | int | no | Laravel paginator page |
| `keyword` | string | no | LIKE on order number, status, total, customer/billing name/email/phone, payment/shipping method, product name/SKU |
| `status` | string | no | Exact status. `Incomplete` maps to `Pending`. `High Risk` filters by payment risk. |
| `sortBy` | string | no | Lower-cased before lookup. Usable values: `id` (default), `order_id`, `order_number`, `total`, `total_amount`, `date`, `created_at`, `updated_at`, `status`, `shipped_at`, `customer`. `id`, `orderid`, `order_id`, `ordernumber` and `order_number` sort by the order number (compared as a number: `1000` after `999`), not by the internal id. |
| `sortDirection` | `ASC`/`DESC` | no | Default `DESC` |
| `dateRange`, `dateType`, `dateFrom`, `dateTo`, `orderIdFrom`, `orderIdTo` (order-number range), `orderTotalFrom`, `orderTotalTo`, `paymentMethod`, `shippingMethod`, `shippingProvider`, `coupon`, `productId`, `customerId`, `fulfillmentSource`, `guest`, `preorderYes`, `preorderNo`, `deletedOrder` | various | no | Dashboard filters. They work, but are not needed on the storefront. |

- **Request body:** None.
- **Success response:** `200`
```json
{
  "status": true,
  "message": "Orders retrieved successfully",
  "data": [ { "id": "1001", "orderNumber": "1001", "status": "Awaiting Fulfillment", "...": "OrderResource, see GET orders/show/{id}" } ],
  "pagination": { "total": 7, "count": 7, "perPage": 20, "currentPage": 1, "totalPages": 1 }
}
```
  In this list, `isMessage` is meaningful: it is 1 when the order has any messages. `messageCount` counts only **unread customer** messages. `products[].quantity` and `price` reflect saved order overrides.
- **Errors:**

| status | message / body | when |
|---|---|---|
| 403 | `{"status":false,"message":"Store not found or unauthorized."}` | Store did not resolve |
| 401 | `{"message":"Unauthenticated."}` | No or invalid token |
| 500 | `{"status":false,"message":"Failed to retrieve orders","error":"..."}` | Exception |

- **Frontend notes:** Use `data[].orderNumber` (or `id`, which is the same for placed orders) to open details through `order-detail`.
- **Source:** `OrderController@index` (OrderController.php:67), `OrderResource`.

---

#### GET /api/web/orders/my-orders-list
- **Purpose:** Light list for dropdowns, such as "which order is this message/return about". It returns `orderNumber`, date and a formatted label.
- **Auth:** **The route has no auth middleware**, but the controller itself calls `auth('sanctum')->user()` and returns 401 when there is no valid token. In practice a Bearer token is required. The customer is identified only by the token's user id (`orders.user_id`); a token of another store's user gets the same 401. `X-Session-ID` is not used, so guests cannot use this endpoint.
- **Headers:** `X-Store-Hash`, `Authorization: Bearer <token>`.
- **Query parameters:** None. Returns all non-draft orders of the user, newest first, with no pagination.
- **Request body:** None.
- **Success response:** `200`
```json
{
  "status": true,
  "message": "Orders retrieved successfully.",
  "data": [
    {
      "id": "1001",
      "orderNumber": "1001",
      "createdAt": "Dec 05, 2026",
      "createdAtIso": "2026-12-05T10:15:00+00:00",
      "totalAmount": "50.00",
      "label": "Order #1001 - Placed on Dec 05, 2026 for $50.00"
    }
  ]
}
```
  `totalAmount` is in the order's charged currency. The `label` is formatted with that currency's store format settings.
- **Errors:**

| status | message / body | when |
|---|---|---|
| 401 | `{"status":false,"message":"User not authenticated."}` | No valid sanctum token. This body comes from the controller, not the middleware. |
| 500 | `{"status":false,"message":"<exception text>"}` | Exception. The raw exception message is returned as `message`. |

- **Source:** `OrderController@myOrdersList` (OrderController.php:1102), `TransactionalEmailContext::currencyFormat/money`.

---

#### GET /api/web/customers/my-orders
- **Purpose:** Order history of the signed-in shopper with return-request status and the saved checkout total (`amountDecimal`). Non-paginated.
- **Auth:** Bearer required (`auth:sanctum`). Scoped to `user_id`.
- **Headers:** `X-Store-Hash`, `Authorization: Bearer <token>`.
- **Query parameters:**

| name | type | required | notes |
|---|---|---|---|
| `isDraft` | bool (`1`/`0`/`true`/`false`) | no | Default: placed orders only. `isDraft=1` returns the user's **draft** orders. Their `id` is then the internal `orders.id`. An unparseable value falls back to placed orders. |

- **Request body:** None.
- **Success response:** `200`. The top-level key is `orders`, not `data`.
```json
{
  "status": true,
  "orders": [
    {
      "id": "0004",
      "order_number": "0004",
      "status": "Awaiting Fulfillment",
      "total_amount": "25.00",
      "currencyCode": "USD",
      "currencySymbol": "$",
      "exchangeRate": "1.000000",
      "created_at": "2026-12-05 10:15:00",
      "updated_at": "2026-12-05 10:15:00",
      "returnRequest": {
        "id": 9, "reason": "Damaged", "returnAction": "Refund", "comments": null,
        "status": "Pending", "isSubmit": true, "createdAt": "2026-12-06 09:00:00"
      },
      "products": [
        { "id": 55, "name": "Lamp", "quantity": 1, "price": "25.00", "image": [ { "...": "ProductImageResource" } ] }
      ],
      "amountDecimal": 25,
      "orderNumber": "0004",
      "totalAmount": "25.00",
      "isDraft": false,
      "createdAtIso": "2026-12-05T10:15:00+00:00",
      "updatedAtIso": "2026-12-05T10:15:00+00:00"
    }
  ]
}
```
  Field notes:
  - The legacy snake_case keys `order_number`, `total_amount`, `created_at`, `updated_at` are kept; camelCase `orderNumber`, `totalAmount`, `isDraft`, `createdAtIso`, `updatedAtIso` (and `returnRequest.createdAtIso`) were added. Use the camelCase ones.
  - Scoped to the token's user **of this store** (another store's token returns an empty list).
  - `returnRequest` is `null` when no return request exists.
  - Items whose product has been deleted are removed.
  - `amountDecimal` is the latest `order_calculations` row for the order number, or `null`. Calculations are matched **by order number** (keyed with leading zeros stripped, so `"0004"` matches stored `4`), never by internal id (tested in `StripeCheckoutFlowsTest`).
  - If building one order fails, that order is **silently skipped**.
- **Errors:**

| status | message / body | when |
|---|---|---|
| 401 | `{"message":"Unauthenticated."}` | Middleware: no or invalid token |
| 500 | `{"status":false,"message":"Unable to load orders right now. Please try again."}` | Exception |

- **Source:** `CustomerController@myOrders` (app/Http/Controllers/api/Admin/CustomerController.php:1048), `MyOrderResource`, `OrderCalculationRecorder::orderNumberKey`.

---

#### GET /api/web/order-items/order-items/{orderId}
- **Purpose:** The line items of one of the shopper's orders.
- **Auth:** Bearer required. Scoped to the token's user (of this store) and the store.
- **Headers:** `X-Store-Hash`, `Authorization: Bearer <token>`.
- **Path parameter `{orderId}`:** the **order number** of a placed order. With `?isDraft=1`: a draft's internal id. Backward compatibility: when no order with that number exists (and no `isDraft` hint), a legacy internal `orders.id` is still accepted, only for an order the caller owns in this store. The order number always wins over the legacy id.
- **Query parameters:** `isDraft` (`1`/`0`, optional; `0` = order number only, no legacy fallback; invalid → 422 `{"status":false,"message":"isDraft must be 1 or 0."}`). **Request body:** None.
- **Success response:** `200`
```json
{
  "status": true,
  "orderId": "1001",
  "orderNumber": "1001",
  "isDraft": false,
  "data": [
    { "id": 4410, "product_id": 55, "productId": 55, "product": { "...": "ProductResource without costPrice/taxClass/taxProviderCode/stopProcessingRules" }, "quantity": 3, "price": "12.50" }
  ]
}
```
  `product_id` is kept; `productId` was added. `product` is `null` when the product was deleted. Order-level quantity/price overrides are **not** applied here, unlike `order-detail`.
- **Errors:**

| status | message / body | when |
|---|---|---|
| 404 | `{"status":false,"message":"Order not found or access denied."}` | No such order of this user in this store |
| 422 | `{"status":false,"message":"isDraft must be 1 or 0."}` | Bad `isDraft` |
| 401 | `{"message":"Unauthenticated."}` | No or invalid token |

- **Frontend notes:** Send the order number. `order-detail` (`products[]`) is still the richer source.
- **Source:** `OrderItemController@webIndex`, `OrderItemResource`, `StorefrontOrderResource::sanitizeProduct`.

---

#### POST /api/web/orders/track-order
- **Purpose:** Public order-status lookup by order number + billing email. Returns only the status and the product names.
- **Auth:** Guest (no token or session needed). Rate limited: `throttle:20,1`, which allows 20 requests per minute.
- **Headers:** `X-Store-Hash`, `Content-Type: application/json`, `Accept: application/json`.
- **Query parameters:** None.
- **Request body:**
```json
{ "orderNumber": "1001", "email": "ada@example.com" }
```
| field | type | required | notes |
|---|---|---|---|
| `orderNumber` | string | yes | max 255. Trimmed, then matched exactly against `order_number` of a placed (non-draft) order. |
| `email` | string (email) | yes | Trimmed; compared case-insensitively with `billing_informations.email`. |

- **Ownership (new):** the billing email must match **and** the same rules as `GET order-detail` must allow it: the email alone opens only a **genuine guest order** (no `user_id`, customer not linked to an account). A registered customer's order also needs the owner's token (optional `Authorization` header; or, without a token, the `X-Session-ID` that placed it).

- **Success response:** `200`
```json
{
  "status": true,
  "message": "Order found successfully.",
  "data": { "status": "Shipped", "products": ["Lamp", "Desk"] }
}
```
  There is no tracking number, carrier or dates in the response. Drafts are excluded.
- **Errors:**

| status | message / body | when |
|---|---|---|
| 404 | `{"status":false,"message":"Order not found with provided details."}` | No placed order with that number + billing email in this store, or the ownership rules refuse it (registered customer's order without the owner's token) |
| 422 | `{"status":false,"message":"...","errors":{"orderNumber":[...],"email":[...]}}` | Missing or invalid `orderNumber`/`email` (was 500). JSON regardless of `Accept`. |
| 429 | Laravel throttle response | More than 20 requests per minute |
| 500 | `{"status":false,"message":"Something went wrong.","error":"..."}` | Other exception |

- **Frontend notes:** Show field errors from `errors`. A registered customer should sign in to see their orders.
- **Source:** `OrderController@trackOrder`, `StorefrontOrderAccess`. Tests: `StorefrontOrderAfterPlacementTest::test_track_order_*`.

---

#### GET /api/web/shipments
- **Purpose:** Shipments of the signed-in shopper's own orders, with tracking numbers and the full order.
- **Auth:** Bearer required. Storefront requests are scoped to `order.user_id = <token user>` and `order.store_id` = this store (another store's token lists nothing). The nested `order` is a `StorefrontOrderResource` (no merchant-only fields).
- **Headers:** `X-Store-Hash`, `Authorization: Bearer <token>`.
- **Query parameters:**

| name | type | required | notes |
|---|---|---|---|
| `keyword` (alias `searchKeywords`) | string | no | Numeric: matches the shipment id, the exact tracking number, or the exact order number. Text: LIKE on shipped by/to, tracking number, shipping method, order number. `0` is ignored. |
| `orderIdFrom`, `orderIdTo` | number | no | **Order-number** range (numeric cast). Non-drafts only. |
| `shipmentIdFrom`, `shipmentIdTo` | int | no | Shipment id range |
| `shippingDate` | date `Y-m-d` | no | `date_shipped` day |
| `orderDate` | date `Y-m-d` | no | Order `created_at` day |
| `sortBy` (alias `sortField`) | string | no | `id` (default), `order_id`/`orderid`/`order_number`, `total`, `date`, `updated_at`, `status`, `shipped_at`, `customer`, `messages` |
| `sortDirection` (alias `sortOrder`) | `ASC`/`DESC` | no | Default `DESC` |
| `pageSize` | int | no | Default 20. There is no maximum. |
| `page` | int | no | |

- **Request body:** None.
- **Success response:** `200`
```json
{
  "status": true,
  "message": "Shipments fetched successfully.",
  "data": [
    {
      "id": 31,
      "orderId": "1001",
      "shippedTo": "Ada Lovelace",
      "dateShipped": "2026-12-06",
      "shippingMethod": "FEDEX_GROUND",
      "trackingCarrier": "UPS",
      "shippedBy": "Warehouse",
      "packingSlipNotes": null,
      "trackingNumber": "794600000000",
      "createdAt": "Dec 06, 2026",
      "orderDate": "Dec 05, 2026",
      "dateShippedIso": "2026-12-06",
      "createdAtIso": "2026-12-06T09:00:00+00:00",
      "orderDateIso": "2026-12-05T10:15:00+00:00",
      "orderProducts": [
        { "productName": "Lamp", "quantity": 3, "price": "12.50", "total": 37.5, "productUrl": "/lamp" }
      ],
      "order": { "...": "StorefrontOrderResource (see GET orders/show/{id})" }
    }
  ],
  "pagination": { "total": 1, "page": 1, "pageSize": 20, "lastPage": 1 }
}
```
  `orderId` is the order number. The shipment `id` is an internal shipment id, which is fine to use for display. `trackingCarrier` now reads the real column `shipments.tracking_carrie` (it was always `null`); the nested `order.carrierCode/carrierName` also use it. The dashboard `update-shipment` now saves `trackingCarrier` to that column too (it was silently dropped).
- **Errors:** `401 {"message":"Unauthenticated."}` when there is no or an invalid token. Other exceptions are not caught, so they produce Laravel's default 500.
- **Source:** `ShipmentController@index`, `whereOrderNumberRange`, `StorefrontShipmentResource`, `ShipmentResource`.

---

#### GET /api/web/orders/customer/invoices/{ids} (brief)
- **Auth:** Bearer required. The user must also be a customer (`userRole === 2`) of this store (another store's token → 403).
- **Path `{ids}`:** comma-separated **order numbers**, for example `1001,1002`. Trimmed, blanks dropped, de-duplicated. Only the user's own non-draft orders in this store are included.
- **Success:** `200` **PDF download**, not JSON. The filename is `invoice-<orderNumber>.pdf` for one order, or `invoices-YYYYMMDD-HHMMSS.pdf` for several. Fetch it as a blob.
- **Errors:** `403 {"status":false,"message":"Unauthorized. Customer access only."}` (not a customer role); `422 {"status":false,"message":"Please provide at least one order id."}`; `404 {"status":false,"message":"Invoice not found."}` (none of the numbers belong to the user); `401` from middleware. Other errors are uncaught and produce Laravel's default 500.
- **Source:** `OrderController@downloadCustomerInvoice` (OrderController.php:13658).

#### POST /api/web/orders/add-notes/{orderId} (brief)
- **Auth:** Bearer required. Only the shopper's own orders (`user_id`) in this store (another store's token matches nothing).
- **Path `{orderId}`:** the order number, or a draft's internal id. `?isDraft=1|0` selects which, with the same 409/422 rules as `GET orders/show/{id}`.
- **Body:** `{ "note": "Please leave at the door" }`. `note` is required, string, max 1000.
- **Success:** `200 {"status":true,"message":"Note added successfully.","data":{"id":15,"note":"Please leave at the door","user":{"name":"Ada","email":"ada@example.com"},"created_at":"2026-12-05 10:20:00","createdAtIso":"2026-12-05T10:20:00+00:00"}}`. `created_at` is kept; `createdAtIso` was added.
- **Errors:** `422` validation (`errors.note`); `422 {"status":false,"message":"isDraft must be 1 or 0."}`; `409` ambiguous identifier (message as above); `404 {"status":false,"message":"Order not found."}` (was Laravel's default `ModelNotFoundException` body); `401` from middleware.
- **Source:** `OrderController@addOrderNote`, `OrderNoteResource`.

#### POST /api/web/orders/return-order (brief)
- **Auth:** Bearer required. Only the shopper's own placed order.
- **Body:**
```json
{ "orderId": "1001", "reason": "Damaged", "returnAction": "Refund", "comments": "Box crushed", "isSubmit": true }
```
  `orderId` is required and is the **order number**. `reason`, `returnAction` and `comments` are optional strings (max 500 each). `isSubmit` is an optional boolean (default false).
- **Success:** `200 {"status":true,"message":"Return request submitted successfully.","data":{ReturnRequest}}`. `data` contains: `id`, `orderId` (order number), `orderNumber`, `customerId`, `customerName`, `reason`, `returnAction`, `comments`, `status` (`"Pending"`), `is_submit` (kept) and `isSubmit` (added), `createdAt` (`Y-m-d H:i:s`) and `createdAtIso` (added, ISO-8601), and `product[]` (`ProductResource` per item, without `costPrice/taxClass/taxProviderCode/stopProcessingRules`). The order must belong to the token's user of this store. The server also sends a "Return Requested" email when that template is enabled.
- **Errors:** `422` validation; `404 {"status":false,"message":"Order not found."}`; `422 {"status":false,"message":"The order id has already been taken.","errors":{"orderId":["The order id has already been taken."]}}` (only one return request is allowed per order); `401`. No try/catch, so other errors produce Laravel's default 500.
- **Source:** `OrderController@submitReturnRequest` (OrderController.php:8119), `ReturnRequestResource`.

#### GET /api/web/orders/customer-return-requests (brief)
- **Auth:** Bearer required. Returns the return requests on the shopper's own orders in this store, newest first, 20 per page (`?page=`).
- **Success:** `200 {"status":true,"data":[ReturnRequest, ...]}`, in the same (sanitized) item shape as return-order. Scoped to orders of the token's user in this store. **No pagination metadata is returned**: the paginator is wrapped inside a plain array, so only the items are serialized.
- **Source:** `OrderController@listReturnRequestsForCustomer` (OrderController.php:8218).

---

#### Mismatches / caveats
1. **Fixed.** `order-items/{orderId}` takes the order number; a legacy internal id is accepted only as a fallback for the caller's own order.
2. **Fixed** for orders: `order-details` `id` is the order number; storefront `payment.id` and `billingInformation.id/userId/customerId/storeId` removed. **By design:** drafts keep internal ids (no number); `customer.id` kept (used by `customers/update-customer/{id}`); order-item `id` and shipment `id` are line/shipment ids, not order ids. `customer-discounts` `orderId` is a draft id (now flagged `isDraft: true`).
3. **Fixed:** not found is 404. **Unchanged (not in scope):** its `paymentMethod.creditCardNo/ccv2Value/cardType/...` keys read columns that do not exist on `billing_informations`, so they are always `null`. Its `products[]` uses `ProductListResource` with `->additional([...])`, which is not serialized when nested, so `products[].quantity`/`price` are the **catalog** product's values, not the ordered quantity/price (use `shippingDestinations[0].products` for those). It has no `display*` currency fields. Its `shippingDestinations` is built from the billing address. `carrierCode` and `carrierName` both come from `shipping_provider`.
4. **Fixed.** `track-order` validation errors are 422 with `errors`; the email is trimmed and case-insensitive; drafts excluded; registered customers' orders need the owner's token.
5. **Fixed.** `order-detail` rules are explicit (see the endpoint): guest credentials work with or without a token for guest orders; a billing email never opens a registered customer's order; placeholder/invalid/other-store tokens are deliberately treated as guest (no 401), which is safe because guest credentials only open guest orders. The email is still matched against `billing_informations.email` only.
6. **Fixed.** Storefront order endpoints use `StorefrontOrderResource` (or the same sanitizer): no `ipAddress`, payment internals, billing internal ids, `customer.notes`, product `costPrice/taxClass/taxProviderCode/stopProcessingRules`; `staffNotes` always `null`. `currentStock` is kept (public catalog data). The dashboard `OrderResource` is unchanged.
7. **Fixed additively** (legacy keys kept): `customers/my-orders` adds `orderNumber/totalAmount/isDraft/createdAtIso/updatedAtIso`; `payment.paymentStatus`; `order-items` `productId`; `add-notes` `createdAtIso`; return requests `isSubmit/createdAtIso`. Every order endpoint now has ISO-8601 `createdAtIso` (+ `updatedAtIso`/`shippedAtIso` where applicable; shipments `dateShippedIso/createdAtIso/orderDateIso`). **Requires decision:** removing the legacy snake_case / `M d, Y` keys is an API contract change.
8. **Unchanged (not in scope), `order-detail` field oddities:** `billingAddress` is the raw stored JSON. It is often `null` for non-card orders. `OrderResource.billingAddress`, by contrast, falls back to the billing information. `staffNotes` is hard-coded `null`. `customer.addressLine1` reads `customers.address_line_1`, while `CustomerResource` reads `customers.address`. Which column exists was not determined from code.
9. **Partly fixed:** the dead guest/session branches (and the `session()->getId()` fallback) in `show` and `showByOrderId` were removed. **Unchanged (not in scope):** `isMessage` always 0 and `shippingDestinations` always `[]` on `show`. The 409 on an ambiguous id without `?isDraft` is kept on purpose (never guess; only possible when the shopper owns both).
10. **Unchanged (not in scope):** `my-orders-list` has no auth middleware but returns its own 401 (also for another store's token); its 500 still returns the raw exception text.
11. **Fixed:** `trackingCarrier` reads `shipments.tracking_carrie`; the nested order's shipment relation now selects it; dashboard `update-shipment` writes it. **Unchanged:** `pageSize` is unbounded.
12. **Unchanged (not in scope), `my-orders` sortBy:** the input is lower-cased, so the camelCase map keys (`orderId`, `orderTotal`, `Total`, `Date`, `Status`) never match. Use snake_case or lowercase values.
13. **Unchanged (not in scope):** `customer-return-requests` paginates (20) but returns no pagination metadata. `customers/my-orders` silently drops orders whose resource throws.
14. **Partly fixed:** storefront `add-notes` 404 is now `{"status":false,"message":"Order not found."}`. **Unchanged:** the errors of `return-order`, `invoices` and `shipments` are not wrapped in try/catch.
15. **Fixed (new):** every storefront order endpoint ignores a token whose user belongs to another store (no identity / no orders), on top of `orders.store_id` scoping. They use Laravel's default exception JSON (send `Accept: application/json`).

---

## 9. Audit findings: final status

The first version of this document (commit b29b68d) listed 38 mismatches found while reading the code. All 38 have been worked through. This section gives the final status of each one; the endpoint sections in §8 describe the corrected behaviour, and their "Mismatches / caveats" lists carry the same Fixed / Requires decision tags.

Status values:
- **Fixed**: changed in the backend; a regression test exists (see "Verification" below for which tests have run).
- **Partly fixed**: the defect is fixed; a follow-on feature needs a business decision.
- **Requires decision**: left unchanged because the right behaviour is a business choice. The reason is given.
- **Not a defect**: the behaviour is intended; documented.

### 9.1 Security / data exposure

| # | Finding | Status | What changed (frontend impact in **bold**) |
|---|---|---|---|
| 1 | check-token returned the raw central `stores` row (DB credentials) | Fixed | check-token and register return a whitelisted `store` object (`storeId`, `storeHash`, `baseUrl`, …). **`tenant_database`, `provisioning_status`, `db_*` and `stripe_*` are gone.** |
| 2 | Order endpoints leaked staff notes, IP, risk data, PI id, cost price; internal `orders.id` exposed | Fixed | Storefront order responses (place-order, Checkout Session order, my-orders, show, order-detail, order-details, order-items, shipments, returns, saved quote) use `StorefrontOrderResource`: **no `ipAddress`, payment `id`/`payment_intent_id`/`risk_score`/`risk_level`, billing ids, `customer.notes`, product `costPrice`/tax config; `staffNotes` is always null.** `order-details` `id` and `order-items/{orderId}` use the **order number** (drafts: `?isDraft=1` + draft id). Dashboard `OrderResource` unchanged. |
| 3 | Guest checkout with a registered email attached the order to that account; unscoped user lookup; email alone opened any order | Fixed | Guests are never attached to an account; guest orders reuse one unlinked guest customer per email (`GuestCheckoutCustomerResolver`). Order access (`StorefrontOrderAccess::canRead`): **a registered customer's order needs that customer's token** (or the session that placed it without a token); a guest order opens with its session, or its billing email if not linked to an account. A token from another store is no identity. |
| 4 | `order-calculate` wrote `order_calculations` for any `orderId`; 500 leaked the exception | Fixed | The row is written only for the caller's own draft (by id, signed in) or placed order (by number). **New `data.calculationRecorded`.** 500 returns a generic message. |
| 5 | `load-saved-quote` did not compare the token's store | Fixed | **403 "This quote belongs to another store."** |
| 6 | reset-password revealed account existence; update-customer changed the password without the current one | Fixed | Unknown email and bad token both give **400 "This password reset token is invalid."**. update-customer: only the shopper's own record; **password change needs `currentPassword`** (422 missing / 403 wrong). |

### 9.2 Broken or unusable flows

| # | Finding | Status | What changed |
|---|---|---|---|
| 7 | Customer 2FA login was a 500 | Partly fixed | Login works; a customer's 2FA flag is ignored (logged). **Requires decision:** real customer 2FA needs store-scoped verify/resend routes and enrolment UI. Do not build an OTP screen. |
| 8 | Express checkout: no order step, USD default, `update-intent` 500 | Fixed | `update-intent` works (static `PaymentIntent::update` on the charge currency's account; server amount; intent from another account → **403**; accepts `paymentIntentId`; adds `data.paymentIntentId`/`amountCents`). `create-intent`/`update-intent` price with the same rules as place-order: **default = store default currency, converted prices; display-only currency → 422 with `chargeCurrency`; unknown/disabled → 404.** Completion: **call `place-order` with `paymentIntentId` + `paymentMethodId`** (the intent's PaymentMethod). If the checkout no longer matches the confirmed intent (cart, coupon or shipping changed), place-order returns **422 with `reason:"express_payment_released"`, `paymentReleased:true`**, and the authorization is canceled (or the charge refunded) once, idempotently, only when the intent is provably this store's express intent and the caller holds its PaymentMethod. **Requires decision:** an express payment that never reaches place-order is not released automatically (cleanup job or forced manual capture); coupons are not priced by express checkout. |
| 9 | Offline orders had no idempotency | Fixed | `checkout_idempotency_keys` claim row in the checkout transaction. **Send `Idempotency-Key`** (or `checkout_id`): same key → same order (200 "Order already placed successfully."), same key with a different checkout → **409 `idempotency_key_reused`**, in progress → **409 `checkout_in_progress`**. Without a key, an identical checkout within 120 s returns the first order. |
| 10 | Paid Checkout Sessions rejected for `amount_mismatch` / `session_mismatch` were not released | Fixed | The completion records the reason and, inside a locked tenant transaction, re-reads the PaymentIntent on the checkout's own account. **`amount_mismatch` with proven ownership** (session id and metadata store/pending checkout match, same account and livemode, no `payments` row uses the intent or session) → authorization **canceled** or charge **refunded** with fixed idempotency keys. **`session_mismatch` or unproven ownership → `manual_review`, never refunded.** Final outcomes are stored; every retry, webhook redelivery and status read returns the same 422 (adds **`paymentReleaseStatus`**, also on `GET checkout/stripe-session/{id}`) without calling Stripe again. A failed release is retried by the webhook (500 → Stripe redelivers). Duplicate webhooks and a webhook racing the browser create exactly one order (verified by tests). |

### 9.3 HTTP status codes

| # | Finding | Status | What changed |
|---|---|---|---|
| 11 | Validation failures returned 500 (place-order, stripe-session, customer-login, reset-password, cart/update, track-order) | Fixed | **422 `{status:false, message, errors}`** (Laravel `{message, errors}` on login/reset). |
| 12 | Card declines returned 500 | Fixed | **402 `{status:false, reason:"payment_declined", error, code, decline_code, declineCode}`.** A concurrent request with the same Stripe idempotency key → **409 `checkout_in_progress`**. |
| 13 | 3D Secure returned 200 with a string status | Fixed (shape) | Still 200 (it is not an error), legacy keys kept, plus **`requiresAction:true`, `paymentIntentId`, `paymentIntentClientSecret`, `orderNumber:null`, `nextAction{type:"handle_card_action", clientSecret, resubmitWith{paymentIntentId}}`**. Success bodies carry `requiresAction:false`, `orderNumber`, `orderNumbers`, `paymentIntentId`, `paymentStatus`, `captureMethod`. |
| 14 | `order-details` not found was 200 | Fixed | **404**, same body. |
| 15 | Unreachable 409/403 "store not active" branches | Not a defect | The middleware answers 503 first; branches kept as defensive checks. |
| 16 | No `Accept` header → redirect to missing `login` route (500) / HTML | Fixed | All `api/*` errors render JSON (**401/422/404 JSON** without `Accept`). |

### 9.4 Fields accepted but ignored, or not accepted

| # | Finding | Status | What changed |
|---|---|---|---|
| 17 | `selectedCurrency.exchangeRate` required but ignored; other ignored fields | Fixed | **`exchangeRate` is optional** (the server rate is used). `shippingCost`, `discountAmount`, `manualDiscount`, `currency`, `shippingMethod`, `shippingData` are still accepted for compatibility and **documented as ignored**. |
| 18 | `destination.postalCode` not mapped | Fixed | **`postalCode`/`countryCode` and `postal_code`/`country_code` both accepted** (single and multi-address, calculate and place-order). |
| 19 | `returnUrl` cannot be sent for Checkout Sessions | Not a defect | Built on the server on purpose (no open redirect). |
| 20 | `orders.manual_discount` never written | Fixed | Written under its column name. |
| 21 | Multi-address `order-calculate` dropped destination fields | Fixed | Validation rules added for `destinations.*.country/state/city/zip` and `destination.*` aliases; covered by a test. |
| 22 | Draft line prices vs catalog charge | Requires decision | Which price is authoritative for a merchant quote (custom draft price or catalog) is a pricing policy decision. Unchanged. |

### 9.5 Data inconsistencies

| # | Finding | Status | What changed |
|---|---|---|---|
| 23 | Multi-address: each order had the whole total; `payments.amount` = N × total | Fixed | Discounts split in proportion to each destination's gross; **each order's `total_amount` is its own share**; `payments.amount` = the charge; per-order `order_calculations`. |
| 24 | `trackingCarrier` always null | Fixed | Reads/writes the `tracking_carrie` column. |
| 25 | Guest orders create customer rows; registration links only the first | Partly fixed | One guest customer per email. Registration no longer claims guest rows/orders (an unverified email must not take them). **Requires decision:** linking past guest orders after email verification. |
| 26 | Account email change did not update `customers.email` | Fixed | Both updated. |
| 27 | Saved cart shipping rate never used and not deleted for signed-in carts | Fixed | Deleted after place-order for the checked-out context (normal cart or draft). Documented as UI-only: checkout always re-quotes. |
| 28 | `GET get-couponcode` had side effects | Fixed | **GET is read-only. New `POST /api/web/coupons/apply-couponcode`** records the pending coupon (same checks/responses). |
| 29 | add-cart skipped product checks; update had no stock check | Fixed (one decision) | Same checks as add-by-sku; update checks stock (**422 "Only N item(s) available in stock."**; other-store/hidden product → 404). **Requires decision:** products with NULL `purchasability_status` are now refused as call-for-price, like add-by-sku. |

### 9.6 Contract inconsistencies

| # | Finding | Status | What changed |
|---|---|---|---|
| 30 | Mixed snake/camelCase | Fixed (additive) | camelCase aliases added next to existing keys: place-order top level (`orderNumber`, `paymentIntentId`, …), shipping rates at every depth (**`totalCharge`**), saved rate, cart, checkout-form, addresses. Old keys kept. |
| 31 | Three error shapes; mixed date formats | Partly fixed | ISO-8601 `*Iso` date keys added on order endpoints. The middleware `success` shape and legacy `M d, Y` keys are kept for compatibility. |
| 32 | `get-shipping-rates` defaulted to USD | Fixed | **Store default currency** (USD only if the store has none). |
| 33 | Password rules differed | Fixed | **8 characters minimum** for every new password; `currentPassword` only checked against the hash. |
| 34 | Address shapes; `CustomerResource` without city/zip | Partly fixed | camelCase keys on address list and my-addresses; `CustomerResource` `city`/`zip`; register accepts `city`. **Requires decision:** creating an address-book row at registration. |
| 35 | `X-Session-ID` normalized only in some endpoints | Fixed | `GuestSession` helper used by cart, checkout-form, shipping rates, coupons, place-order and order lookups; rows saved with quotes are still found. |
| 36 | `/web/currencies` returned the dashboard format | Fixed | **Storefront-safe currency objects**; internal fields removed; `defaultForCountries` is `[]` not null. |
| 37 | order-detail token/guest rules; `show/{id}` ambiguity | Fixed | Rules as in #3; guest credentials work with or without a token. `show/{id}` 409 kept for the ambiguous case (`?isDraft` resolves it). |
| 38 | Duplicate logout routes; registration token not revoked | Fixed | Both routes kept and revoke the current token; login revokes the registration token; a password change signs out other devices. |

### 9.7 Still not determined from code
- The order number format and zero-padding policy.
- How standalone `apple_pay` / `google_pay` catalog entries are meant to be paid (`place-order` treats them as Stripe).
- What `stripeEnvironment` contains in platform mode.
- Whether controllers with mismatched namespace casing (`Api\Web`, `API\FedEx`) autoload on a case-sensitive host.

### 9.8 Migrations

Two tenant migrations; run them on every tenant (`php artisan` tenant migration command / `TenantMigrationRunner`) before deploying the code:
- `2026_12_05_000001_create_checkout_idempotency_keys_table`
- `2026_12_05_000101_add_payment_release_to_stripe_checkout_sessions_table`
- `2026_12_10_000001_add_manual_payment_fields_to_payments_table` (dashboard manual payment: `payments.payment_method`, `payments.description`, `payments.stripe_session_id` nullable). Required before dashboard orders can use `manual_payment`.
