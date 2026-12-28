# Currency Module — Frontend Integration Guide

Audience: Dashboard and Storefront frontend developers.
Backend: Laravel 11, multi-tenant (one tenant database per store, store resolved by `X-Store-Hash`).
Status date: 2026-12-01. Everything below describes implemented and tested behaviour (`tests/Feature/CurrencyModuleTest.php`) unless it is marked **Not implemented**.

---

## A. Currency architecture

### A.1 Concepts

| Concept | Meaning in this platform | Where it lives |
|---|---|---|
| **Default currency** | The store's base currency. Catalog prices, shipping-method costs, coupon amounts are entered in it. Exactly one per store; always enabled; always transactional; exchange rate always `1`. | `currencies.is_default = true` |
| **Display-only currency** (BigCommerce "active" currency) | Shoppers see prices converted into it, but checkout **charges the default currency**. | `is_default = false`, `isTransactional = false` |
| **Transactional currency** | Shoppers see prices in it **and are charged in it**. It can be added before a payment method accepts it; the storefront offers it only while at least one enabled payment method accepts it. | `isTransactional = true` |
| **Settlement currency** | The currency the merchant's payout lands in. It is **not a store setting**: it is configured in the merchant's Stripe account (Stripe converts the charge currency to the payout currency). This backend never reads or sets it. | Stripe dashboard |
| **Static exchange rate** | Entered by the merchant (or filled once from "Get current rate"); never changes by itself. Used by every transactional currency. | `rateMode = "static"` |
| **Dynamic exchange rate** | Refreshed automatically every 4 hours from the provider. Only for display-only currencies with `autoUpdate = true`. | `rateMode = "dynamic"` |
| **Automatic price conversion** | `price in currency = round(default price × exchangeRate, decimalPlaces)` (half-up). Catalog prices are never changed. | `App\Services\CurrencyConverter` |
| **Explicit per-currency pricing** (price lists) | A price list can hold a product's price in another currency; it is used as it is. Every other non-default price is an automatic conversion. See `docs/catalog-features-frontend-integration.md`. | — |
| **Country default currency** | A merchant can map countries to a currency (`defaultForCountries`). A country can be mapped to only one currency per store. Unmapped countries fall back to the default currency. | `currencies.default_for_countries` |

### A.2 Exchange-rate direction (one convention everywhere)

```
exchangeRate = units of THIS currency per 1 unit of the store DEFAULT currency
default currency exchangeRate = 1

Default GBP, PKR exchangeRate 364.874523
£100.00 → 100 × 364.874523 = Rs 36,487.45
```

Conversion is done once, from the default-currency amount, and rounded once to the target currency's `decimalPlaces` (half-up). Do not chain conversions through another currency.

### A.3 Flow

```mermaid
flowchart LR
    P[Catalog price<br/>default currency] -->|× exchangeRate, round| D[Displayed price<br/>selected currency]
    D --> C{Selected currency<br/>transactional?}
    C -- yes --> T[Charge in selected currency<br/>saved rate]
    C -- no: display-only --> G[Charge in default currency<br/>rate 1]
    T --> O[(Order: currency_code = charged<br/>display_currency_code = selected)]
    G --> O
```

```mermaid
sequenceDiagram
    participant S as Storefront
    participant B as Backend
    S->>B: GET /api/web/currencies/for-country?country=PK
    B-->>S: currency (mapped or default)
    S->>B: GET /api/web/currencies
    B-->>S: enabled currencies + rates + formatting
    S->>B: POST /api/web/orders/order-calculate (selectedCurrency.id)
    B-->>S: amount (minor units) in `currency`, plus `displayCurrency`
    S->>B: POST /api/web/orders/place-order (amount, same selectedCurrency.id)
    B-->>S: order stored with charged + display currency
```

### A.4 Rate provider

- Provider: Frankfurter (`https://api.frankfurter.dev/v2`). Free, no API key. It is the provider the dashboard already used for "Get current rate".
- Scheduled job: `php artisan currencies:update-rates` every 4 hours (`routes/console.php`). It updates only display-only currencies with `autoUpdate = true`.
- A failed or invalid provider value never replaces a saved rate. The failure is recorded in `rateLastError` and `rateLastAttemptAt`.
- Not every currency is supported by the provider. For example, AFN has no live rate. Those currencies need a manual (static) rate.

### A.5 Default currency for every store

Every store starts with USD as its default, transactional currency (rate `1.000000`, 2 decimals, default for `US`). New stores get it when they are provisioned; existing stores with no currency get it on deployment (`php artisan currencies:ensure-default-usd`). Stores that already have currencies keep their own settings. The API is unchanged: USD is returned by the existing endpoints like any other currency.

### A.6 Decimal precision

Every money amount uses the `decimalPlaces` of the currency it is in, read from the store's currency settings. Changing `decimalPlaces` changes rounding, stored amounts and formatting with no code change. Nothing assumes 2 decimals any more.

| Amount | Precision |
|---|---|
| Catalog prices, shipping settings, coupon amounts | Store default currency's `decimalPlaces` |
| Converted prices, cart and order totals, shipping rates, discounts, fees | The order (charge) currency's `decimalPlaces`, rounded half-up once per amount |
| Display-only currency amounts | The display currency's `decimalPlaces`. Display only: the order is charged and stored in the default currency |
| Card (Stripe) payments | The currency's `decimalPlaces`, capped at what Stripe can charge in that currency: 0 for JPY, KRW, ISK, UGX and the other zero-decimal currencies; 3 for BHD, JOD, KWD, OMR, TND; 2 for all others. The stored order total equals the amount charged. Example: GBP set to 6 decimals is charged and stored at 2. |
| Offline payments (bank transfer, cash on delivery, ...) | The currency's `decimalPlaces` with no cap. Example: PKR set to 3 decimals stores `1234.568`. |
| A currency code the store has not configured | Stripe's minor unit for the code (2 for most) |

`amount` / `amountCents` values sent to or returned from checkout are in **Stripe's minor unit for the currency**: ×100 for USD, EUR, GBP and PKR (unchanged); ×1 for zero-decimal currencies such as JPY (`1000` means ¥1000, not ¥10); ×1000 for three-decimal currencies such as KWD. ISK and UGX are the exception Stripe requires: charged in whole units but sent ×100 (`500` means 5 UGX). Before this change every currency used ×100.

Money columns keep up to 6 decimals. Money strings in responses that used to have exactly 2 decimals (`"12.50"`) still have at least 2, and show more only when the amount has them (`"5.125"`).

---

## B. Dashboard API

### B.0 Common

```
Base URL: /api/dashboard/currencies
Headers:
  Authorization: Bearer {staff sanctum token}
  X-Store-Hash: {STORE_HASH}
  Accept: application/json
Permission: settings
```

| Status | Body | When |
|---|---|---|
| 401 | `{"status":false,"message":"Unauthenticated."}` | No or invalid token |
| 403 | `{"status":false,"message":"You do not have permission to access this resource."}` | Staff lacks `settings` |
| 403 | `{"status":false,"message":"Unauthorized"}` | Currency id belongs to another store |
| 404 | Laravel model-not-found | Unknown currency id |
| 422 | `{"message":"...","errors":{field:[...]}}` | Validation (Laravel format) |

### B.1 Currency object (dashboard)

Returned by list, show, create, update, set-default and refresh-rate.

```json
{
  "id": 4,
  "storeId": 4,
  "code": "PKR",
  "name": "Pakistani rupee",
  "symbol": "Rs",
  "symbolLocation": "right",
  "decimalToken": ".",
  "thousandsToken": ",",
  "decimalPlaces": 2,
  "exchangeRate": "364.874523",
  "isDefault": false,
  "isTransactional": true,
  "autoUpdate": false,
  "defaultForCountries": ["PK"],
  "enabled": true,
  "createdAt": "2026-11-17T14:47:04.000000Z",
  "updatedAt": "2026-12-01T19:04:09.000000Z",
  "isDisplayOnly": false,
  "rateMode": "static",
  "rateSource": "manual",
  "rateUpdatedAt": "2026-12-01T19:04:09.000000Z",
  "rateLastAttemptAt": null,
  "rateLastError": null
}
```

The last six fields are new and read-only:
- `rateMode` is `"base"` (the default currency), `"static"` or `"dynamic"`.
- `rateSource` is `"manual"`, `"frankfurter"`, or `null` for rows saved before this change.
- `exchangeRate` is a string with 6 decimals.

### B.2 List currencies

`GET /api/dashboard/currencies?status=enabled|disabled|all`. `status` is optional. It filters `additional` only; `default` is always returned.

```json
{
  "status": true,
  "data": {
    "default": { "...currency object..." },
    "additional": [ { "...currency object..." } ]
  }
}
```

UI:
- Show `default` in the "Default Currency" table.
- Show `additional` in "Additional Currencies".
- "Transacting currency" column: `isTransactional ? "This currency (CODE)" : "Default currency (DEFAULT)"`.

Each currency object in this list also has `paymentProviders`: the payment methods a shopper can use when this currency is selected.

```json
"paymentProviders": [
  { "methodCode": "stripe", "displayName": "Credit card", "category": "online" },
  { "methodCode": "cash_on_delivery", "displayName": "Cash on delivery", "category": "offline" }
]
```

- Default currency: its enabled, configured methods.
- Display-only currency: the default currency's methods (it is charged in the default currency).
- Additional transactional currency: only methods configured for that currency.
- No eligible method: `[]`.

It uses the same rules as `GET /api/web/payment-methods`, so the two always agree for the same currency. Country restrictions are not applied here, because the list is not for one shopper's country.

### B.3 Get one currency (with payment availability)

`GET /api/dashboard/currencies/{id}`

Returns the currency object plus:

```json
"paymentAvailability": {
  "chargeCurrency": "PKR",
  "eligible": true,
  "methods": [ { "code": "cod", "name": "Cash on delivery" } ]
}
```

- For a display-only currency, `chargeCurrency` is the default currency code and `methods` are the default currency's methods.
- `methods` lists the enabled and configured payment methods that accept the charge currency. The checkout uses the same filter (`PaymentSettingsService::getStorefrontMethods`).
- Use it for the "Payment provider" column.

### B.4 Supported currency catalog

`GET /api/dashboard/currencies/options`

```json
{
  "status": true,
  "data": [
    {
      "code": "GBP",
      "name": "British Pound",
      "label": "GBP - British Pound",
      "symbol": "£",
      "narrowSymbol": "£",
      "decimalPlaces": 2,
      "countries": [ { "code": "GB", "name": "United Kingdom" } ],
      "isAdded": true
    }
  ],
  "source": "Unicode CLDR 46 (...)"
}
```

- The catalog has 154 ISO 4217 currencies in current use, from `resources/data/currency-catalog.json`.
- `code`, `name` and `label` are the existing keys. The other keys are new.
- Names now come from CLDR (for example "British Pound"). The old external source spelled them differently (for example "British pound").
- `isAdded = true` means the store already has the currency, so disable it in the "Add currency" picker.
- Decimal separator, thousands separator and symbol position are not part of the catalog. They depend on locale, so the merchant sets them per currency.

`GET /api/dashboard/currencies/countries` is unchanged: `[{ "code": "PK", "name": "Pakistan" }]`.

### B.5 Add a currency

`POST /api/dashboard/currencies`

```json
{
  "code": "EUR",
  "name": "Euro",
  "symbol": "€",
  "symbolLocation": "left",
  "decimalToken": ".",
  "thousandsToken": ",",
  "decimalPlaces": 2,
  "exchangeRate": 1.2022,
  "isTransactional": false,
  "autoUpdate": true,
  "defaultForCountries": ["DE", "FR"],
  "enabled": true,
  "isDefault": false
}
```

| Field | Rules |
|---|---|
| `code` | Required. 3 letters, must be in the catalog. |
| `name` | Required, max 100 characters. |
| `symbol` | Optional, max 10 characters. Defaults to the catalog symbol. |
| `symbolLocation` | `left` or `right`. Default `left`. |
| `decimalToken`, `thousandsToken` | 1 character each. Defaults `.` and `,`. |
| `decimalPlaces` | 0–6. Defaults to the catalog value. |
| `exchangeRate` | Optional, `> 0`, max 999999999. **If omitted, the live rate (default → code) is loaded. If the provider has no rate, the response is 422 and the rate must be entered.** |
| `isTransactional` | Default `false` (display-only). |
| `autoUpdate` | Default `true`. Forced to `false` when the currency is transactional. |
| `defaultForCountries` | ISO alpha-2 codes. They are uppercased and de-duplicated. |
| `enabled` | Default `true`. |
| `isDefault` | Default `false`. The first currency of a store always becomes the default with rate 1. |

Success: `201 {"status":true,"message":"Currency added successfully","data":{currency}}`

Errors (422):
- `"Unsupported currency code: XYZ."`
- `"This currency is already added for this store."`
- `"Invalid country code(s): ZZ"`
- `"Each country can be the default for only one currency."` with `"conflicts":[{"country":"DE","currency":"EUR"}]`
- `"Could not load a live rate for GBP→AFN. Enter the exchange rate manually."` with `errors.exchangeRate`
- `"The default currency must be enabled."`

**Transactional currency without a payment method:** allowed. The currency is saved with `isTransactional: true` (never changed to display-only), and no payment method is created or enabled. Until an enabled payment method of the store accepts the currency (its code, or `*`), the storefront does not offer it (C.2, C.4). As soon as one does (Settings → Payments), the storefront offers it without any change to the currency. Use `GET /api/dashboard/currencies/{id}` → `paymentAvailability` to show the merchant whether it is payable yet. (Before: 422 `No enabled payment method accepts …`.)

### B.6 Update a currency

`PUT /api/dashboard/currencies/{id}`. Partial update: only the keys you send change. `code` cannot be changed.

Same fields as B.5 except `code` and `isDefault`. Rules:
- **Default currency:** `exchangeRate` is forced to 1, `isTransactional` to true and `autoUpdate` to false. Sending `enabled:false` returns 422 `"The default currency cannot be disabled. Set another currency as default first."`
- **Switching to transactional:** the store needs an eligible payment method (same 422 as B.5), and `autoUpdate` is forced off.
- **Switching on `autoUpdate`** for a display-only currency without sending `exchangeRate` loads the live rate immediately.
- **`exchangeRate` sent:** saved as a manual rate (`rateSource:"manual"`).
- **`defaultForCountries`:** the same validation and conflict check as on create. `[]` clears it; `null` or omitting it leaves it unchanged.

Enable / disable: `PUT {id}` with `{"enabled": true|false}`.

### B.7 Set default currency (protected)

`POST /api/dashboard/currencies/{id}/set-default`

Effects:
- The currency becomes default, enabled, transactional and `autoUpdate:false`.
- All rates are re-based on the new default (`rate ÷ newDefault's old rate`). Example: default GBP, USD at 1.25. After setting USD as default, GBP = 0.8 and USD = 1.
- Catalog prices are **not** changed. A price of 100 now means 100 of the new default currency. BigCommerce documents the same: changing the default "will not trigger price recalculation for the catalog".
- Existing orders are not touched. Each order keeps its own currency snapshot.

Errors:
- 422 `"Enable this currency before setting it as the default."`
- Calling it on the current default returns 200 `"Currency is already the default"`.

UI: ask the merchant to confirm, and explain that catalog prices are reinterpreted in the new currency.

### B.8 Delete a currency

`DELETE /api/dashboard/currencies/{id}`. The default currency returns 422 `"Default currency cannot be deleted"`. This endpoint is unchanged.

### B.9 Get current rate (live, does not save)

`GET /api/dashboard/currencies/current-rate?to=PKR[&from=GBP]`. `from` defaults to the store's default currency.

```json
{ "status": true, "from": "GBP", "to": "PKR", "rate": 362.24, "date": "2026-12-01" }
```

Errors:
- 503 `{"status":false,"message":"Failed to fetch rate"}` or `"Rate service unavailable"`
- 404 `"No default currency found."`

UI: "Get current rate" fills the rate input. The rate is saved when the form is saved.

### B.10 Refresh and save one rate now

`POST /api/dashboard/currencies/{id}/refresh-rate`

- 200 `{"status":true,"message":"Exchange rate updated","data":{currency}}`. `rateSource` becomes `frankfurter`.
- 503 `{"status":false,"message":"No live rate available for GBP→AFN. The previous rate was kept.","data":{currency}}`
- 422 for the default currency (`"The default currency rate is always 1."`).

This works for transactional currencies too. It is an explicit merchant action that sets the static rate to the live value.

### B.11 Run the automatic update now

`POST /api/dashboard/currencies/refresh-rates`

```json
{ "status": true, "data": { "updated": ["EUR", "ZAR"], "failed": [] } }
```

It uses the same rules as the 4-hour job: only display-only currencies with `autoUpdate`.

### B.12 Preview conversion

`GET /api/dashboard/currencies/convert-preview?amount=100[&currencyId=5]`

```json
{
  "status": true,
  "data": [
    { "currencyId": 2, "code": "GBP", "exchangeRate": "1.000000", "amount": "100.00", "formatted": "£100.00",
      "isDisplayOnly": false, "chargeCurrency": "GBP", "chargeAmount": "100.00" },
    { "currencyId": 5, "code": "EUR", "exchangeRate": "1.202200", "amount": "120.22", "formatted": "€120.22",
      "isDisplayOnly": true, "chargeCurrency": "GBP", "chargeAmount": "100.00" }
  ]
}
```

A row whose rate is invalid returns `{ "currencyId", "code", "error" }` instead.

### B.13 Default currency (short form, unchanged)

`GET /api/dashboard/currencies/default` returns `code, name, symbol, symbolLocation, decimalToken, thousandsToken, decimalPlaces, exchangeRate, isDefault`, or 404 `"No default currency found."`

---

## C. Storefront API

All calls send `X-Store-Hash: {STORE_HASH}`. No authentication is required. Base URL: `/api/web`.

### C.1 Storefront currency object

```json
{
  "id": 5,
  "code": "EUR",
  "name": "Euro",
  "symbol": "€",
  "symbolLocation": "left",
  "decimalToken": ".",
  "thousandsToken": ",",
  "decimalPlaces": 2,
  "exchangeRate": "1.202200",
  "isDefault": false,
  "isTransactional": false,
  "isDisplayOnly": true,
  "defaultForCountries": ["DE", "FR"],
  "rateUpdatedAt": "2026-12-01T16:00:02.000000Z"
}
```

This object is returned by `/currencies/default`, `/currencies/for-country` and `/currencies/convert`.

### C.2 Enabled currencies

`GET /api/web/currencies` returns `{ "status": true, "data": [ {storefront currency (C.1) + enabled, autoUpdate, rateMode, paymentAvailable}, ... ] }`.

Every enabled ("Visible") currency is listed, as in the BigCommerce currency switcher. This includes a transactional currency whose payment provider is not set up yet.

`paymentAvailable` (new, boolean) says whether checkout can be paid in the currency:
- `true` for the default currency and for display-only currencies, which are charged in the default currency;
- for a transactional currency, `true` only while at least one enabled, configured payment method of the store accepts it (its own code or `*`).

When it is `false`, the shopper can browse in that currency, but checkout has no payment method. Show a message such as "Payment in ZAR is not available, please switch currency".

`GET /api/web/currencies/for-country` matches any visible currency mapped to the country, with the same rule.

The response shape and order are unchanged.
- The default comes first, then the rest by code.
- **Behaviour change:** disabled currencies are no longer returned.
- **Behaviour change (storefront-safe fields):** each item is the storefront currency object (C.1) plus `enabled`, `autoUpdate` and `rateMode` (`base`, `dynamic` or `static`). The dashboard-only fields `storeId`, `rateSource`, `rateLastAttemptAt`, `rateLastError`, `createdAt` and `updatedAt` are no longer returned. As in C.1, the default currency's `exchangeRate` is always `"1.000000"` and `defaultForCountries` is `[]` (never `null`) when no country is mapped.

### C.3 Default currency

`GET /api/web/currencies/default` returns `{ "status": true, "data": {storefront currency} }`, or 404 `"No default currency found."`

### C.4 Currency for a shopper's country

`GET /api/web/currencies/for-country?country=PK` (a mapped currency the storefront does not offer, as in C.2, falls back to the default: `matched: false`)

```json
{ "status": true, "data": { "country": "PK", "matched": true, "currency": {storefront currency} } }
```

- `matched:false` means no enabled currency is mapped to that country, and `currency` is the store default.
- `country` must be 2 letters (422 otherwise).

### C.5 Server-side conversion

`GET /api/web/currencies/convert?currencyId=5&amounts[]=100&amounts[]=19.99` (1–200 amounts, each ≥ 0)

```json
{
  "status": true,
  "data": {
    "currency": {storefront currency},
    "chargeCurrency": "GBP",
    "amounts": [
      { "original": "100", "amount": "120.22", "formatted": "€120.22" },
      { "original": "19.99", "amount": "24.03", "formatted": "€24.03" }
    ]
  }
}
```

Errors:
- 404 `"Currency not found or disabled."`
- 422 when the saved rate is invalid.

Only saved rates are used. A rate sent by the client is never accepted.

### C.6 Checkout: `POST /api/web/orders/order-calculate`

Send `selectedCurrency.id` (required). `selectedCurrency.exchangeRate` is still required by validation but **ignored**: the server uses the saved rate.

The response includes:

```json
{
  "status": true,
  "data": {
    "amount": 20000,
    "amountDecimal": 200,
    "currency":        { "id": 2, "code": "GBP", "name": "GBP", "symbol": "£", "exchangeRate": "1.000000" },
    "displayCurrency": { "id": 5, "code": "EUR", "name": "EUR", "symbol": "€", "exchangeRate": "1.202200" },
    "isDisplayOnlyCurrency": true,
    "items": [ "..." ],
    "...": "existing keys unchanged"
  }
}
```

- `currency` is the **charge** currency, and `amount` (minor units ×100) is in it.
- For a transactional selection, `currency` and `displayCurrency` are the same and `isDisplayOnlyCurrency` is `false`.
- Multi-address `destinations[].shippingCost` must be sent in the charge currency.
- New keys `displayAmountDecimal` and `displayShippingCost` hold the total and the shipping converted to `displayCurrency` with the saved rate. They use the same calculation as order-detail, so checkout, the thank-you page and order-detail show the same numbers. Show these values instead of converting shipping yourself.

**Calculation rules** (order-calculate and place-order use the same rules):

- **Selling price:** each line's selling price is the product's `price`, or its `salePrice` when that is above 0 and below `price`; the bulk pricing tier of the quantity then applies to it (`percent` and `off-unit` come off the sale price, `fixed` replaces it; with several addresses the units of the whole cart count). It is converted with the charge currency's saved rate and rounded half-up to its `decimal_places`. `msrp` (retail price) and `costPrice` are never the selling price. `items[].basePrice` is the list `price`, for a "Was" price; `items[].convertedPrice` is the price charged.
- **Ignored request values:** monetary values in the request are ignored for the calculation: prices, line totals, `shippingCost`, `discountAmount`, `manualDiscount`, `selectedCurrency.exchangeRate` and `amount`.
- **Shipping:** without `methodId` and `destination`, the order total is the product subtotal with zero shipping. A missing shipping match never changes product prices.
- **Shipping conversion:** shipping amounts are set in the store default currency and converted with the store's saved rates, the same rates as products.
- **Manual discount:** a draft order's manual discount is kept in the draft's currency. It is converted only when the shopper checks out in another currency. `manualDiscount` in the response is in the charge currency.
- **Errors:**
  - A product that is not this store's: 422 `{"status": false, "message": "Product not found.", "productId": …}`.
  - Invalid input (an unknown product ID, a quantity below 1): 422 `{"status": false, "message": "…", "errors": {…}}`. Previously this returned 500 `"Calculation failed"`.
  - A transactional currency with no usable exchange rate: 422 `"The selected currency has no valid exchange rate."`.

**Shipping rates** (`GET|POST /api/web/checkout/get-shipping-rates`, `currency` = selected code): for a display-only currency, rates are now quoted in the charge currency and converted with the store's saved rate. Before this change, they used the FedEx or live market rate, so checkout shipping did not match the charged amount. Each rate's `total_charge` and `currency` are in the display currency. New keys:
- `chargeTotal`: the amount that is actually charged.
- `chargeCurrency`: the currency of `chargeTotal`.
- `isDisplayOnlyCurrency: true`: set on the response.

Rate keys: the established keys are **snake_case** (`total_charge`, `method_id`, `service_type`, ...; see `docs/shipping-module-frontend-integration.md` §3.2). An earlier version of this document said they had been renamed to `totalCharge`; that was wrong. Every snake_case key of the response (`data.rates`, each rate, `zone`, `origin` and `data.package`) now also has a camelCase alias with the same value (`totalCharge`, `methodId`, `serviceType`, `methodType`, `displayName`, `transitDays`, `deliveryDate`, `isFedex`, `countryCode`, `postalCode`, `totalWeight`, `weightUnit`, `itemCount`, ...). The snake_case keys are kept. Values are unchanged (for example `zone.type` stays `rest_of_world`, FedEx codes stay `FEDEX_GROUND`).

Currency default: when `currency` is omitted, rates are quoted in the store's **enabled default currency** (USD only when the store has none), the same default as `cart/add/shipping-by-rate` and `payment-methods`. Previously the default was always USD. Always send the selected currency.

### C.7 Checkout: `POST /api/web/orders/place-order`

- Send the same `selectedCurrency.id` and `amount` as returned by order-calculate. A mismatch returns 422 `"Amount mismatch. Order cannot be placed."`
- Create the Stripe PaymentMethod for the charge currency's account (see `docs/stripe-dynamic-frontend-integration.md`).
- The order saves `currency_code`, `currency_symbol` and `exchange_rate` for the **charged** currency, and `display_currency_code`, `display_currency_symbol` and `display_exchange_rate` for the **selected** currency.
- Order resources return the new keys `displayCurrencyCode`, `displayCurrencySymbol` and `displayExchangeRate`. Older orders fall back to the charged currency.

### C.7b Return requests (dashboard `GET /api/dashboard/orders/admin-return-requests`, storefront `/return-order` and `/customer-return-requests`)

The existing keys are unchanged: `product[].price` is still the catalog price in the default currency. New keys carry the order's **transactional** (charged) currency:

| Key | Example | Meaning |
|---|---|---|
| `currencyCode` / `currencySymbol` / `exchangeRate` | `"PKR"` / `"Rs"` / `"364.874523"` | Currency the order was charged in |
| `product[].orderPrice` | `36487.45` | Unit price paid, in `currencyCode` |
| `product[].orderQuantity` | `2` | Quantity ordered |
| `product[].orderLineTotal` | `72974.9` | `orderPrice × orderQuantity` |
| `product[].orderItemId` | `7` | Order line id |
| `product[].currencyCode` / `currencySymbol` | `"PKR"` / `"Rs"` | Same as the top-level keys |

On the return detail screen, show `currencySymbol` + `orderPrice` instead of `price`.

### C.8 Cart

The cart has no currency of its own. Cart rows store product and quantity only, and prices are read live from the catalog in the default currency.
- Convert for display with the saved `exchangeRate` (C.2), or call C.5.
- A currency change only changes the display. The server calculates the payable total at order-calculate.
- The saved cart shipping rate (`POST /api/web/cart/add/shipping-by-rate`, `GET /api/web/cart/get/shipping-by-rate`) only restores the shopper's selection in the UI. order-calculate and place-order never read it: send `methodId`, `serviceType` and `destination` to them, and show the shipping amount order-calculate returns. The saved rate is deleted with the cart after an order (guests and signed-in shoppers). Its `data` and `data.rate` now also carry camelCase aliases (`methodId`, `serviceType`, `methodType`, `totalCharge`) next to the existing snake_case keys.
- **Not implemented:** a server-side cart currency lock (BigCommerce locks the cart's transactional currency).

---

## D. Request and response examples

Every example above is taken from the implemented responses. The values match `tests/Feature/CurrencyModuleTest.php`, for example GBP default and EUR `1.2022`: `100 → "120.22"`, `19.99 → "24.03"`.

TypeScript types:

```ts
export type RateMode = 'base' | 'static' | 'dynamic';

export interface StoreCurrency {
  id: number; code: string; name: string; symbol: string | null;
  symbolLocation: 'left' | 'right'; decimalToken: string; thousandsToken: string;
  decimalPlaces: number; exchangeRate: string; isDefault: boolean;
  isTransactional: boolean; isDisplayOnly: boolean; defaultForCountries: string[] | null;
}

export interface DashboardCurrency extends StoreCurrency {
  storeId: number; autoUpdate: boolean; enabled: boolean; createdAt: string; updatedAt: string;
  rateMode: RateMode; rateSource: 'manual' | 'frankfurter' | null;
  rateUpdatedAt: string | null; rateLastAttemptAt: string | null; rateLastError: string | null;
}
```

Client-side display formatting, matching `CurrencyConverter::format`:

```ts
export function formatMoney(amount: string, c: StoreCurrency): string {
  const neg = amount.startsWith('-');
  const [int, frac = ''] = amount.replace('-', '').split('.');
  const grouped = int.replace(/\B(?=(\d{3})+(?!\d))/g, c.thousandsToken);
  const num = c.decimalPlaces > 0 ? `${grouped}${c.decimalToken}${frac.padEnd(c.decimalPlaces, '0')}` : grouped;
  const sym = c.symbol || c.code;
  const text = c.symbolLocation === 'right' ? `${num} ${sym}` : `${sym}${num}`;
  return neg ? `-${text}` : text;
}
```

Pass `amount` already rounded, from the server (`/currencies/convert`) or from your own `round(price × rate, decimalPlaces)`. Use a decimal library rather than floats for totals.

---

## E. Frontend checklists

**Dashboard: currency settings**
- [ ] Load `GET /currencies` and `GET /currencies/options`. Disable catalog entries with `isAdded`.
- [ ] Add form: when the user picks a code, prefill `symbol` and `decimalPlaces` from options.
- [ ] Transacting currency radio maps to `isTransactional`. When it is "This currency", hide the automatic-rate option and show only the static rate.
- [ ] Exchange rate: "Get current rate" calls B.9 and fills the input. "Automatic" (display-only only) sets `autoUpdate:true`.
- [ ] Show `rateUpdatedAt`. Show `rateLastError` as a warning.
- [ ] Payment provider column: `GET /currencies/{id}`, then `paymentAvailability.methods`.
- [ ] Handle the 422 when making a currency transactional without a payment method. Link to payment settings.
- [ ] Set-default: confirm dialog (B.7). Disable "Disable" for the default.
- [ ] Country defaults: multi-select. Show `conflicts` from 422.

**Storefront: currency selector**
- [ ] `GET /web/currencies` (enabled only). Show `name`/`code`.
- [ ] Remember the shopper's choice locally (currency id).
- [ ] When the cart already has items, show that the billing currency is decided at checkout.

**Storefront: country-based default**
- [ ] On the first visit, call `GET /web/currencies/for-country?country={geo country}`. Use `currency` unless the shopper already chose one.

**Storefront: prices**
- [ ] `displayPrice = round(price × exchangeRate, decimalPlaces)`, formatted with the currency's tokens. Or use `/web/currencies/convert`.
- [ ] Do not convert sale prices or shipping with a different rate. Always use the same `exchangeRate`.

**Storefront: checkout**
- [ ] Call order-calculate. Charge `data.amount` in `data.currency.code`.
- [ ] If `isDisplayOnlyCurrency`, show "You will be billed {currency.symbol}{amountDecimal} ({currency.code})" next to the display amount.
- [ ] Send place-order with the same `selectedCurrency.id` and `amount`.
- [ ] Load payment methods with `?currency={data.currency.code}`.

---

## F. Error handling

| Case | Response | UI |
|---|---|---|
| Unsupported currency code | 422 `Unsupported currency code: XYZ.` | Pick from options |
| Disabled currency (storefront convert) | 404 `Currency not found or disabled.` | Reset to default |
| Disabled currency at checkout | 404 `Currency not found` | Reset to default |
| Invalid exchange rate (0 / negative / huge) | 422 validation `exchangeRate` | Field error |
| Saved rate invalid (legacy data) | Storefront convert 422; preview row `error` | Ask merchant to fix rate |
| Provider has no rate | Add: 422 `Could not load a live rate…`; refresh: 503 `… previous rate was kept.` | Enter rate manually |
| Missing country mapping | `for-country` → `matched:false` + default | Use default |
| Country conflict | 422 + `conflicts[]` | Show which currency owns the country |
| Display-only checkout | 200, charged in default currency | Show billing currency |
| No payment method for a transactional currency | Saved (201 / 200); not listed on the storefront until a payment method accepts it | Show `paymentAvailability` with a link to payment settings |
| Stripe not enabled for the charge currency | 422 `Stripe is not enabled for this currency.` (place-order) | Choose another payment method or currency |
| Default currency disable / set-default on disabled | 422 messages in B.6 / B.7 | Block action |
| Tenant authorization | 403 `Unauthorized` (other store's currency); 400 invalid `X-Store-Hash` | — |

---

## G. BigCommerce comparison

Sources read: the BigCommerce developer docs pages *Currencies overview*, *How currencies work*, *Currencies API (create/update)* and *Price lists*. The support articles *Managing Currencies* and *Using Multiple Currencies* could not be fetched, because the pages render client-side only. Behaviour that is documented only there is not claimed here.

| Topic | BigCommerce (documented) | This platform | Difference |
|---|---|---|---|
| Display-only vs transactional | Display-only ("active") currency: shown, but "the actual order will be transacted in the store's default currency" | Same | — |
| Auto-update | `auto_update` "only applies to non-transactional currencies", via Open Exchange Rates | Same rule. Provider is Frankfurter, every 4 hours | Different provider. The 4-hour interval is our choice (the fetched docs give no interval) |
| Rate convention | `currency_exchange_rate` = amount per 1 USD (docs examples use a USD default) | Amount per 1 **store default** currency | Ours is default-based so the default is always 1 |
| Default change | New default becomes transactional; "will not trigger price recalculation for the catalog" | Same. Rates are also re-based to the new default | Re-basing is our design decision |
| `is_default` | Can only be set true, cannot be unset | Same (set-default only); default cannot be deleted or disabled | Disable guard is our decision |
| Country defaults | `default_for_country_codes` field exists; rules not documented in fetched pages | Validated alpha-2, one currency per country, fallback to default | Rules are our design |
| Order currency fields | `currency_code` (shown), `default_currency_code` (transacted), `store_default_to_transactional_exchange_rate` | `currency_code` = **charged**, `display_currency_code` = shown | Field names differ (the existing `currency_code` contract was kept) |
| Refunds | Display-only: refund the transactional amount | Refund always uses the original PaymentIntent (charged currency and account) | Equivalent |
| Cart currency lock | Cart is locked to the transactional currency; shopper must empty cart to change | **Not implemented** (cart has no currency) | Deferred |
| Price lists (per-currency prices) | Supported; falls back to auto conversion | **Not implemented** | Requires a pricing module |
| Channels (per-storefront currencies) | Price lists assignable per channel | **Not supported** (one storefront per store) | Deferred |
| Coupons | Coupons work in the default currency only | Coupon amounts are converted with the saved rate | Existing behaviour, not changed |
| Gateways | Stripe supports multi-currency; default currency can use any gateway | Transactional currencies need an eligible payment method | Eligibility uses the existing payment-method currency filter |

**Intentionally unsupported now:** channels, cart currency lock, tax currency handling (there is no tax engine), and rounding rules other than half-up to `decimalPlaces`.
