# Manual discount sessions: API testing guide (Postman)

This guide tests the dashboard manual discount workflow end to end:
1. start a session;
2. recalculate;
3. update the discount;
4. create a draft (existing or new customer);
5. retrieve and recalculate the draft;
6. run the security and retry cases.

The importable collection is `docs/postman/MANUAL-DISCOUNT-API.postman_collection.json`. It runs the same requests in the same order.

Dashboard calculations use their own endpoint, `POST {{baseUrl}}/dashboard/orders/order-calculate` (the storefront `web/orders/order-calculate` has no dashboard mode and ignores `type`). The contract has two fields: `manualDiscount` and `sessionToken` (plus `orderId` for an existing draft). There is no `action` field. The endpoint also accepts staff-set item prices, `products[].price`.

## How the examples were produced

- **Requests** come from the validation rules in `OrderController@calculate`, `storeFromDashboardOrder`, `storeNewCustomerDashboardOrder`, `getDraftOrders` and `loadSavedQuote` (`app/Http/Controllers/api/Web/OrderController.php`), and from the routes in `routes/api.php`.
- **"Captured" responses** were recorded on 2026-12-08 by running these exact requests through the real routes and middleware. They ran in the MySQL test fixture of `tests/Feature/Mysql/OrderCalculateManualDiscountTest.php` with:
  - product 94612 at 75.61;
  - USD;
  - flat-rate shipping 12.50 (method 41, `flat_rate`, destination US/CA/90001).

  Only long values (tokens, product lists) are shortened with `…`.
- **"Expected" responses** are shapes the code returns. They were not recorded as shown.
- Your amounts will differ: they depend on your products, prices, currency rates and shipping configuration.

## Values to replace

Set these in a Postman environment. None of the sample IDs are guaranteed to exist in your store.

| Variable | Sample value | Replace with |
|---|---|---|
| `baseUrl` | `http://127.0.0.1:8000/api` | Your API base URL, ending in `/api` |
| `storeHash` | `store-xxxxxxxxxxxx` | The store's hash (`stores.store_hash` in the central database), as the dashboard sends it |
| `staffEmail` / `staffPassword` | — | A dashboard user who owns the store or has `add_order` in it. Use test accounts only |
| `productId` | `168052` | A product of this store |
| `currencyId` | GBP's id | An enabled currency of this store (`currencies.id`). The sample uses GBP |
| `methodId` / `serviceType` | `41` / `flat_rate` | A shipping method enabled for the destination; `serviceType` is the method type, or the FedEx service (e.g. `FEDEX_GROUND`) |
| `countryCode`, `state`, `postalCode` | `GB`, ``, `SW1A 1AA` | A destination the method serves |
| `customerId` | `1` | An existing customer of this store (`customers.id`) |
| `newCustomerEmail` | `postman.{{$timestamp}}@example.test` | Must be unused; the collection generates one |
| `colleagueToken` | — | Optional: another staff member's token (for the isolation case) |
| `viewerToken` | — | Optional: a staff token without `add_order` (for the 403 case) |
| `shopperToken` | — | Optional: a storefront customer token (`POST /api/customer-login`), for the draft-link case |

The collection fills these by itself: `staffToken`, `sessionTokenA`, `sessionTokenB`, `sessionTokenRetry`, `amountA`, `amountB`, `amountRetry`, `draftIdA`, `draftIdB`, `quoteToken`.

---

## A. Authentication and common headers

**Base URL:** `{{baseUrl}}` = `https://<host>/api`. Every path below is relative to it.

**Staff Bearer token (central).** Log in once; the token is valid for 24 hours:

```http
POST {{baseUrl}}/auth/login
Content-Type: application/json
Accept: application/json

{ "email": "{{staffEmail}}", "password": "{{staffPassword}}" }
```

Expected response (`AuthController@login`):

```json
{ "status": true, "message": "User logged in successfully.", "token": "123|…", "expireAt": "2026-12-09 08:00:00",
  "user": { "…": "…" }, "stores": [ { "…": "…" } ], "permissions": [ "…" ], "isOwner": false }
```

- Use `token` as `{{staffToken}}`.
- An account with two-factor authentication returns `two_factor_required: true` instead. Finish that step in the dashboard, or use a test account without 2FA.

**Headers on every request:**

| Header | Value |
|---|---|
| `Authorization` | `Bearer {{staffToken}}` (central staff token; a storefront customer token is refused) |
| `X-Store-Hash` | `{{storeHash}}` |
| `Content-Type` | `application/json` |
| `Accept` | `application/json` |

No other header is required. `Idempotency-Key` is not used by these endpoints.

**Permissions:**

| Endpoint | Store owner | Staff member needs |
|---|---|---|
| `POST /dashboard/orders/order-calculate` | allowed | membership of the store + `add_order` |
| `POST /dashboard/orders/existing-customer`, `/new-customer` | allowed | membership + `add_order` |
| `GET /dashboard/orders/get-draft-order` | allowed | membership + `all_orders` |

Accounts with `userRole` 2 (customers) are always refused.

---

## B. Start a dashboard discount session

`POST {{baseUrl}}/dashboard/orders/order-calculate`

Rule: send `manualDiscount` **without** `sessionToken` to start a session.

```json
{
  "manualDiscount": 51.42,
  "isMultiAddress": false,
  "selectedCurrency": { "id": {{currencyId}} },
  "coupon": null,
  "method_id": {{methodId}},
  "service_type": "{{serviceType}}",
  "destination": { "country_code": "{{countryCode}}", "state": "{{state}}", "postal_code": "{{postalCode}}" },
  "products": [ { "product_id": {{productId}}, "quantity": 1 } ]
}
```

| Field | Rule | Meaning |
|---|---|---|
| `manualDiscount` | numeric ≥ 0 | The discount, in the selected currency. Here it starts a session |
| `sessionToken` | absent | No session yet, so the server creates one |
| `isMultiAddress` | boolean, required | `false` for one address (multi-address uses `destinations[]`, as on the storefront) |
| `selectedCurrency.id` | integer, required | Charge currency |
| `coupon` | `null` or `{ "id", "couponCode" }` | Optional coupon |
| `method_id`, `service_type` | integer, string | Shipping method (`methodId`/`serviceType` also accepted) |
| `destination` | object | `country_code` (2 letters), `state`, `city`, `postal_code` (camelCase keys accepted too) |
| `products[]` | required | `product_id`, `quantity` ≥ 1 |

**Captured response** (200; fixture: 75.61 + 12.50 − 51.42 = 36.69):

```json
{
  "status": true,
  "data": {
    "amount": 3669,
    "amountDecimal": 36.69,
    "currency": { "id": 1, "code": "USD", "name": "USD", "symbol": "USD", "exchangeRate": "1.000000" },
    "displayCurrency": { "id": 1, "code": "USD", "name": "USD", "symbol": "USD", "exchangeRate": "1.000000" },
    "isDisplayOnlyCurrency": false,
    "displayAmountDecimal": 36.69,
    "displayShippingCost": 12.5,
    "coupon": null,
    "manualDiscount": 51.42,
    "convertedCouponDiscount": 0,
    "shippingCost": 12.5,
    "matchedRate": { "method_id": 41, "method_type": "flat_rate", "display_name": "Standard", "currency": "USD",
      "transit_days": null, "delivery_date": null, "service_type": "flat_rate", "is_fedex": false,
      "total_charge": 12.5, "shippingCharge": 12.5, "handlingFee": 0, "showHandlingFeeSeparately": false },
    "items": [ { "productId": 94612, "name": "Imported lamp", "sku": "EE6B33C5", "basePrice": "75.610000",
      "convertedPrice": 75.61, "quantity": 1, "lineTotal": 75.61 } ],
    "calculationRecorded": false,
    "sessionToken": "3e4d7a519b4c928a3841a6a234337e99820cd04e778850428e2024cb9fd9e952",
    "sessionExpiresAt": "2026-12-09T04:23:42+00:00"
  }
}
```

**Capture the token.**
- `data.sessionToken` is generated by the server: 64 hex characters, 256 random bits.
- It is returned **only in this response**. The database stores only its SHA-256 hash, so it cannot be recovered later.
- The collection's test script saves it:
  ```js
  pm.collectionVariables.set("sessionTokenA", pm.response.json().data.sessionToken);
  ```
- Also save `data.amount`. The draft's `amount` must match the latest calculation.

The session row (`pending_manual_discounts`) records:
- the token hash;
- the store's `legacy_store_id`;
- the staff member's central user ID;
- the amount and currency (code and rate);
- the expiry (12 hours after its last use).

---

## C. Calculate using the saved session

Rule: send `sessionToken` **without** `manualDiscount` for an ordinary recalculation.

```json
{
  "sessionToken": "{{sessionTokenA}}",
  "isMultiAddress": false,
  "selectedCurrency": { "id": {{currencyId}} },
  "coupon": null,
  "method_id": {{methodId}},
  "service_type": "{{serviceType}}",
  "destination": { "country_code": "{{countryCode}}", "state": "{{state}}", "postal_code": "{{postalCode}}" },
  "products": [ { "product_id": {{productId}}, "quantity": 1 } ]
}
```

How the backend finds the discount:
1. It authenticates the token and checks the store and `add_order` again.
2. It looks up the session by the SHA-256 of `sessionToken`, **and** this store, **and** the authenticated staff member.
   - Another staff member's or another store's session is treated as not found.
   - An expired session gets 410.
3. It converts the saved amount from the session's currency to the selected currency.
4. It calculates with the products, quantities, coupon, shipping and currency **of this request**, capped at the merchandise after the coupon.

`session_token` (snake_case) is not part of the API: it is ignored. Send `sessionToken` only.

**Captured response** (200): the same structure as in section B, with `"manualDiscount": 51.42`, `"amount": 3669` and a refreshed `sessionExpiresAt`. There is no `sessionToken` in the response.

Change the cart (products, quantities, coupon, currency, shipping) and resend: the saved discount follows.

---

## D. Update the manual discount

Rule: `sessionToken` **and** `manualDiscount` together are an explicit update.

```json
{
  "sessionToken": "{{sessionTokenA}}",
  "manualDiscount": 60.00,
  "isMultiAddress": false,
  "selectedCurrency": { "id": {{currencyId}} },
  "coupon": null,
  "method_id": {{methodId}},
  "service_type": "{{serviceType}}",
  "destination": { "country_code": "{{countryCode}}", "state": "{{state}}", "postal_code": "{{postalCode}}" },
  "products": [ { "product_id": {{productId}}, "quantity": 1 } ]
}
```

- **Authorization:** the same staff token (owner, or `add_order` member) that owns the session, in the same store. The session is verified (owner, store, not expired) **before** anything is saved:
  - someone else's token gets 404 and nothing changes;
  - a negative amount gets 422.
- The amount is saved **only if the calculation succeeds** (200). It is stored in the selected currency.

**Captured response** (200; 75.61 + 12.50 − 60.00 = 28.11): the section B structure with `"amount": 2811`, `"amountDecimal": 28.11` and `"manualDiscount": 60`. Later recalculations (section C, without `manualDiscount`) return 60.

**Ordinary recalculation never overwrites the saved discount, because it sends no `manualDiscount`.** The frontend must send `manualDiscount` only when the staff member types a new value. Sending it on every recalculation would save it each time.

---

## E. Create a draft for an existing customer

Existing endpoint: `POST {{baseUrl}}/dashboard/orders/existing-customer` (middleware: `store.hash`, `tenant.dashboard`, `permission:add_order`).

```json
{
  "customerId": {{customerId}},
  "isDraft": true,
  "amount": {{amountA}},
  "sessionToken": "{{sessionTokenA}}",
  "selectedCurrency": { "id": {{currencyId}} },
  "method_id": {{methodId}},
  "service_type": "{{serviceType}}",
  "destination": { "country_code": "{{countryCode}}", "state": "{{state}}", "postal_code": "{{postalCode}}" },
  "products": [ { "product_id": {{productId}}, "quantity": 1 } ],
  "billingInformation": {
    "firstName": "Test", "lastName": "Customer", "email": "test.customer@example.test",
    "addressLine1": "1 Test Street", "city": "London", "state": "", "zip": "SW1A 1AA", "country": "GB"
  }
}
```

- `sessionToken` is a top-level field. It is the only source of the draft's manual discount. A `manualDiscount` in this body is ignored.
- `amount` is in minor units and must equal the latest calculation's `data.amount` for the same cart. Otherwise the result is `422 Amount mismatch`.
- `paymentMethod` is not required when `isDraft` is `true`.

**Captured response** (200, shortened):

```json
{
  "status": true,
  "message": "Order placed successfully.",
  "data": {
    "id": 2,
    "orderNumber": null,
    "status": "Awaiting Payment",
    "isDraft": true,
    "isDraftUrl": "https://alpha.example/cart?action=loadSavedQuote&quoteToken=ZXlK…",
    "totalAmount": "28.110000",
    "shippingCost": "12.500000",
    "currencyCode": "USD",
    "manualDiscount": 60,
    "billingInformation": { "…": "…" },
    "products": [ { "…": "…" } ],
    "…": "…"
  }
}
```

Discount transfer, captured in the database after this request:
- `orders.manual_discount` = `60.000000` (the session's amount), `currency_code` = `USD`, `total_amount` = `28.110000`.
- One `manual_discounts` row per product: `discount_amount 60.000000`, `total_amount 28.110000`.
- The session row is deleted.
- Session B of the same staff member is still there (1 session left).

Save `data.id` as `{{draftIdA}}`. For a draft it is the draft's internal ID; drafts have no order number.

---

## F. Create a draft for a new customer

Existing endpoint: `POST {{baseUrl}}/dashboard/orders/new-customer` (same middleware). This uses **Session B**; start it as in section B with `"manualDiscount": 25.00`.

```json
{
  "email": "{{newCustomerEmail}}",
  "password": "secret123",
  "password_confirmation": "secret123",
  "firstName": "Postman",
  "lastName": "Tester",
  "isDraft": true,
  "amount": {{amountB}},
  "sessionToken": "{{sessionTokenB}}",
  "selectedCurrency": { "id": {{currencyId}} },
  "method_id": {{methodId}},
  "service_type": "{{serviceType}}",
  "destination": { "country_code": "{{countryCode}}", "state": "{{state}}", "postal_code": "{{postalCode}}" },
  "products": [ { "product_id": {{productId}}, "quantity": 1 } ],
  "billingInformation": {
    "firstName": "Postman", "lastName": "Tester", "email": "{{newCustomerEmail}}",
    "addressLine1": "1 Test Street", "city": "London", "state": "", "zip": "SW1A 1AA", "country": "GB"
  }
}
```

Required fields:
- `email`, which must be new to the store;
- `password` (≥ 6 characters) with `password_confirmation`;
- `firstName`;
- `lastName`;
- `billingInformation`;
- `products`.

**Captured response** (200, shortened; 75.61 + 12.50 − 25.00 = 63.11):

```json
{
  "status": true,
  "message": "New customer created and orders placed successfully.",
  "data": [
    { "id": 3, "orderNumber": null, "status": "Incomplete", "isDraft": true,
      "isDraftUrl": "https://alpha.example/cart?action=loadSavedQuote&quoteToken=ZXlK…",
      "totalAmount": "63.110000", "currencyCode": "USD", "manualDiscount": 25, "…": "…" }
  ]
}
```

- `data` is an **array** here. Save `data[0].id` as `{{draftIdB}}`.
- The transfer and clearing work as in section E. After this request the staff member had no sessions left.

---

## G. Retrieve the existing draft (unchanged endpoint)

`GET {{baseUrl}}/dashboard/orders/get-draft-order?isDraft=1`

- It needs `permission:all_orders`. A staff member with only `add_order` gets `403 {"status":false,"message":"You do not have permission to access this resource."}` (captured).
- `isDraft=1` is required; without it the response is `400 isDraft must be true`.

**Captured response** (200, shortened):

```json
{
  "status": true,
  "message": "Draft orders retrieved successfully",
  "data": [
    { "id": 3, "isDraft": true, "manualDiscount": 25, "totalAmount": "63.110000", "currencyCode": "USD",
      "isDraftUrl": "https://alpha.example/cart?action=loadSavedQuote&quoteToken=ZXlK…", "…": "…" },
    { "id": 2, "isDraft": true, "manualDiscount": 60, "totalAmount": "28.110000", "…": "…" }
  ]
}
```

To verify a draft, find it by `id == {{draftIdA}}` and check `manualDiscount`. The collection does this.

**Draft link (customer side, unchanged).**
1. The customer opens `isDraftUrl`. The storefront calls `POST {{baseUrl}}/web/cart/load-saved-quote` with:
   ```json
   { "quoteToken": "<the part after quoteToken=>" }
   ```
   The request carries the customer's own Bearer token. Captured response: `200 "Saved quote loaded"` with `data.manualDiscount: 60`.
2. The storefront's ordinary `order-calculate`, with no `type`, then returns `manualDiscount: 60` and `amount: 2811`. That held even when the captured request sent `"manualDiscount": 999`.

---

## H. Recalculate an existing draft

The draft context is `orderId` (the draft's `id`). No session is needed, and none should be sent. Do not send `manualDiscount`.

```json
{
  "orderId": "{{draftIdA}}",
  "isMultiAddress": false,
  "selectedCurrency": { "id": {{currencyId}} },
  "coupon": null,
  "method_id": {{methodId}},
  "service_type": "{{serviceType}}",
  "destination": { "country_code": "{{countryCode}}", "state": "{{state}}", "postal_code": "{{postalCode}}" },
  "products": [ { "product_id": {{productId}}, "quantity": 2 } ]
}
```

The backend loads the draft with `orderId`, this store and `is_draft = 1` (otherwise `404 Draft order not found.`). It then reads `orders.manual_discount` and converts it from the draft's `currency_code` / `exchange_rate` to the selected currency, as place-order does.

`manualDiscount` and `sessionToken` are ignored in this mode. The captured request sent `"manualDiscount": 999` and still got `"manualDiscount": 60`.

**Captured response** (200, same cart as the draft): `"amount": 2811`, `"manualDiscount": 60`, `"calculationRecorded": true`. A calculation row is written for the draft, as before.

---

## I. Multiple simultaneous sessions

Run these in order with the same staff token:

| # | Request | Captured result |
|---|---|---|
| 1 | B: start, `"manualDiscount": 51.42` | `sessionToken` → `sessionTokenA`, `manualDiscount 51.42`, amount 3669 |
| 2 | B: start, `"manualDiscount": 25.00` | a **different** `sessionToken` → `sessionTokenB`, `manualDiscount 25`, amount 6311 |
| 3 | C with `sessionTokenA` | `manualDiscount 51.42` |
| 4 | C with `sessionTokenB` | `manualDiscount 25` |
| 5 | D with `sessionTokenA`, `60.00` | A → 60 (amount 2811) |
| 6 | C with `sessionTokenB` | still `25`: B is untouched |
| 7 | E with `sessionTokenA` | draft A, `manualDiscount 60`; only session A deleted |
| 8 | F with `sessionTokenB` | draft B, `manualDiscount 25`; session B deleted |

Each session is a separate row with its own random token. Every lookup requires token hash, store and staff member. An update or draft save touches only the row its token names, and clearing deletes only that row. Pruning of expired rows, done when a new session starts, removes only the caller's own expired sessions in that store.

---

## J. Security testing

All requests are `POST {{baseUrl}}/dashboard/orders/order-calculate` with the cart fields of section B, unless noted. Missing or invalid logins may be rejected by the route middleware (`auth:sanctum`, `tenant.dashboard`, `permission:add_order`) with its own 401/403 message before the staff check runs.

| Case | Change from section B | Expected (captured) |
|---|---|---|
| Missing authentication | no `Authorization` header | `401` (or the middleware's 401/403) |
| Invalid staff token | `Authorization: Bearer 999\|invalid` | `401` same message |
| Expired or revoked staff token | an expired / logged-out token | `401` same message (covered by automated tests) |
| Missing `add_order` | `Bearer {{viewerToken}}` | `403 {"status":false,"message":"You do not have permission to create orders in this store."}` |
| No mode field | `{…cart}` without `manualDiscount`, `sessionToken` or `orderId` | `422 {"status":false,"message":"sessionToken, manualDiscount or orderId is required.","errors":{"sessionToken":["sessionToken, manualDiscount or orderId is required."]}}` |
| Negative discount | `"manualDiscount": -5` | `422 {"status":false,"message":"The manualDiscount must be 0 or more.","errors":{"manualDiscount":[…]}}` |
| Invalid session token | `"sessionToken": "aaaa…(64)"` | `404 {"status":false,"message":"Manual discount session not found."}` |
| Another staff member's session | `Bearer {{colleagueToken}}`, `"sessionToken": "{{sessionTokenA}}"` (with or without `manualDiscount`) | `404` same message; the saved amount is unchanged |
| Another store's session | the same token with another store's `X-Store-Hash` | `404` same message when you are staff (`add_order`) of that store too; otherwise `403` first (automated test) |
| Expired session | a session not used for 12 h | `410 {"status":false,"message":"The manual discount session has expired. Start a new one."}` |
| Frontend manipulating `manualDiscount` on recalculation | storefront request (`web/orders/order-calculate`) with `"manualDiscount": 50` | `200`, `manualDiscount 0`: ignored (captured) |
| Draft recalculation with `manualDiscount` | section H plus `"manualDiscount": 999` | `200`, the draft's saved discount (captured: 60) |
| Draft save with `manualDiscount` | section E plus `"manualDiscount": 999` | ignored; the session amount is saved (automated test) |
| Storefront sending `type: dashboard` | `web/orders/order-calculate` with `"type": "dashboard"`, with or without a token | `200`, storefront total: `type` and `manualDiscount` ignored, no session |
| Customer token on the dashboard endpoint | `Bearer {{shopperToken}}` | `401`/`403` |

For the draft save endpoints:
- an unknown session, or another staff member's session, returns `422 {"status":false,"message":"Manual discount session not found."}`;
- an expired session returns `410`.

---

## K. Failure and retry

Use a fresh session (`sessionTokenRetry`; start it as in section B).

| # | Request | Expected (captured) |
|---|---|---|
| 1 | E with `"sessionToken": "{{sessionTokenRetry}}"` and a wrong `"amount": 1` | `422 {"status":false,"message":"Amount mismatch. Order cannot be placed.","calculated":<n>,"received":1}`. No draft is created; the session is kept and unlocked |
| 2 | C with `sessionTokenRetry` | `200`: the session still works, same discount |
| 3 | E with `sessionTokenRetry` and the correct `amount` | `200 "Order placed successfully."`, draft with the session's discount; session deleted |
| 4 | Repeat request 3 exactly | `422 {"status":false,"message":"Manual discount session not found."}`. No second draft, so the discount transfers exactly once |
| 5 | C with `sessionTokenB` (if not yet used) | `200`: other sessions are untouched |

**Concurrency.**
- While a save runs, the session is locked. A second save with the same token at the same moment gets `409 {"status":false,"message":"This manual discount session is already being used to create an order."}` (captured by locking the row in the test).
- A lock left by a crashed request expires after 2 minutes.

---

## What still needs manual configuration

- A dashboard test user, without 2FA, who owns the store or has `add_order` (plus `all_orders` for section G), with its email and password in the environment.
- Real `productId`, `currencyId`, `methodId` / `serviceType`, destination and `customerId` values from your store. The shipping method must serve the destination, or calculate returns `422 The selected shipping method is not available for this destination.`
- The product's price must be above 60.00 in the selected currency, or the 51.42 / 60.00 discounts are capped at the merchandise total and the collection's discount assertions fail. Use a pricier product or lower amounts.
- Put only the values you replace in a Postman **environment**. Leave `staffToken`, the `sessionToken*`, `amount*`, `draftId*` and `quoteToken` variables out of it: the scripts write them as collection variables, and an environment variable of the same name would override them.
- `shopperToken` must belong to the draft's customer (`customerId`), or `load-saved-quote` refuses the link.
- Optional tokens for the negative cases: `viewerToken`, `colleagueToken`, `shopperToken`. Requests that need an empty one are skipped by their scripts.
- The tenant migration `2026_12_08_000001_create_pending_manual_discounts_table` must have run on the store's tenant database.
- The expired-session case (410) needs a session older than `DASHBOARD_MANUAL_DISCOUNT_SESSION_MINUTES` (default 720), or a manual `expires_at` change on a **test** database.
