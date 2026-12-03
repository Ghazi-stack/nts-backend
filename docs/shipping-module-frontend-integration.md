# Shipping Module: Frontend Integration (Zones, Methods, Checkout Rates)

Backend: Laravel 11, multi-tenant (one tenant database per store, store resolved by `X-Store-Hash`).
Functional reference: BigCommerce Shipping Zones / Shipping Methods.

This document describes the endpoints exactly as implemented in `routes/api.php`,
`ShippingZoneController`, `ShippingMethodController`, `StoreShippingAddressController`,
`FedexConfigurationController` and `CheckoutShippingController`.

**Naming convention: camelCase.** Every shipping request and response uses
camelCase keys at every depth (`zoneType`, `displayName`, `countryCode`,
`totalCharge`, `createdAt`, ...). Database columns stay snake_case; the backend
maps between them. For backward compatibility, requests may still send the old
snake_case keys (`zone_type`, `display_name`, `destination.country_code`, ...):
they are converted to camelCase before validation, and the camelCase key wins
if both are sent. Responses contain camelCase keys only. Validation errors are
keyed by the camelCase field (`displayName`, `destination.countryCode`).
Enum **values** are unchanged (`flat_rate`, `per_order`, `rest_of_world`,
`zip_range`, FedEx codes such as `FEDEX_GROUND`).

---

## 1. Concepts

### 1.1 Zone types

| Request `zoneType` | Response `zoneType` (stored value) | Response `matchType` | Covers |
| --- | --- | --- | --- |
| `country` | `country` | `country` | One or more whole countries |
| `state` | `state` | `state` | One or more states/provinces of **one** country |
| `zip` (alias `zip_range`) | `zip_range` | `zip` | One or more ZIP/postcodes, patterns or ranges of **one** country |
| `rest_of_world` (alias `global`) | `rest_of_world` | `rest_of_world` | Every address not covered by another enabled zone. Stored as `countries: ["*"]` |

Postcode entries in a ZIP zone can be:

| Entry | Example | Matches |
| --- | --- | --- |
| Exact code | `"90210"`, `"SW1A 1AA"` | That code. Spaces and case are ignored. A US ZIP+4 such as `90210-1234` also matches `90210` |
| Wildcard pattern | `"902*"`, `"1000?"`, `"SW1A*"` | `*` = any characters, `?` = exactly one character |
| Range | `{"from": "20000", "to": "20599"}` | Codes of the same length between `from` and `to`, inclusive |

### 1.2 How checkout picks a zone

For a shipping address (`countryCode`, `state`, `postalCode`), the backend:

1. Considers only **enabled** zones of the current store. Disabled zones are ignored, as if they did not exist.
2. Picks the **most specific** matching zone: **ZIP/Postcode → State/Province → Country → Rest of World**.
3. Offers **only that zone's active methods**. Methods are **never inherited** from broader zones.
   For example, a California address matching both a "California" state zone and a "United States" country zone gets only the California zone's methods.
4. If the matching zone has **no active methods**, shipping to that address is **blocked**. It does not fall back to a broader zone. This is how a merchant blocks an area, for example "Hawaii: no shipping".
5. If no enabled zone matches, there is no shipping.

Overlapping ZIP zones are allowed, for example `9*` and `902*`. Ties at the same level resolve in this order:

1. Exact code beats range.
2. Range beats wildcard.
3. A wildcard with more fixed characters beats one with fewer.
4. Lower `sortOrder` wins.
5. Lower `id` wins.

### 1.3 Conflicts (rejected with 422)

Conflicts are checked against all of the store's zones, enabled or disabled. That way, enabling a zone later can never create an ambiguous match.

- Only one Rest of World zone per store.
- A country can be in only one country zone.
- A state (country + state) can be in only one state zone.
- The same exact postcode, pattern or range can be in only one ZIP zone of the same country. Different overlapping patterns, such as `9*` and `902*`, are allowed and resolved by specificity.
- The same location at different levels is allowed. For example, a US country zone and a US-CA state zone can both exist, and the more specific one wins.

---

## 2. Dashboard endpoints

Base URL: `/api/dashboard`. Every call sends:

```
Authorization: Bearer {staff sanctum token}
X-Store-Hash: {STORE_HASH}
Accept: application/json
```

Requires the `settings` permission. Writes are recorded in staff settings logs ("Shipping zones" or "Shipping methods").

Common errors:

| Status | Body |
| --- | --- |
| 400 | `{"status": false, "message": "Store not selected or token invalid."}` |
| 404 | `{"success": false, "message": "Shipping zone not found."}`. Also returned for another store's zone |
| 422 | Laravel validation: `{"message": "...", "errors": {"countries": ["..."]}}` |

### 2.1 Zone object (response)

```json
{
  "id": 12,
  "storeId": 10,
  "name": "California",
  "zoneType": "state",
  "countries": ["US"],
  "states": ["CA", "NV"],
  "zipCodes": null,
  "isActive": true,
  "sortOrder": 0,
  "handlingFeeType": "none",
  "handlingFeeAmount": null,
  "handlingFeeAmountType": null,
  "showHandlingFeeSeparately": false,
  "createdAt": "2026-12-01T10:00:00.000000Z",
  "updatedAt": "2026-12-01T10:00:00.000000Z",
  "shippingMethods": [ { "id": 31, "displayName": "California Standard", "methodType": "flat_rate", "isActive": true, "...": "..." } ],

  "matchType": "state",
  "isRestOfWorld": false,
  "locations": [
    { "countryCode": "US", "stateCode": "CA", "zip": null, "zipFrom": null, "zipTo": null },
    { "countryCode": "US", "stateCode": "NV", "zip": null, "zipFrom": null, "zipTo": null }
  ],
  "methodsCount": 1,
  "activeMethodsCount": 1,
  "blocksShipping": false
}
```

- `shippingMethods` is included where the endpoint loads methods (list, show, create, update). Each entry is a method object (section 2.10).
- `methodsCount`, `activeMethodsCount` and `blocksShipping` are present only when `shippingMethods` is present.
- `blocksShipping` is `true` when the zone is enabled and has no active methods, so addresses in it cannot be shipped to. Show a warning badge in the UI.
- `zipCodes` (stored in the `zip_ranges` column) holds strings (exact codes or patterns) and/or `{"from", "to"}` objects. It uses the same name as the request field.
- The handling-fee fields are present on databases that have those columns.

### 2.2 Request fields (create/update)

camelCase is the contract. The legacy aliases are still accepted.

| Field | Legacy alias | Type | Notes |
| --- | --- | --- | --- |
| `name` | | string ≤255 | Required on create |
| `zoneType` | `zone_type`, `type` | `country` \| `state` \| `zip` \| `zip_range` \| `rest_of_world` \| `global` | Optional on create. If omitted, it is inferred: `"*"` in countries → rest_of_world; zipCodes → zip; states → state; otherwise country |
| `countries` | | string[] | ISO 3166-1 alpha-2, case-insensitive, duplicates removed. Country zone: 1 or more. State/ZIP zone: exactly 1. Ignored for rest_of_world |
| `states` | | string[] | State zone only. ISO 3166-2 subdivision code (up to 3 letters/digits): `"CA"` or `"US-CA"`. Stored without the country prefix |
| `zipCodes` | `zip_ranges`, `zipRanges`, `postcodes` | (string \| {from,to})[] | ZIP zone only, up to 1000 entries. Strings: letters, digits, `-`, `*`, `?`, at most 12 characters, spaces removed. Ranges: same length, `from` ≤ `to`, no wildcards |
| `isActive` | `is_active`, `enabled` | boolean | Default `true` |
| `sortOrder` | `sort_order` | integer ≥0 | List order and same-level tie-break |
| `handlingFeeType` | `handling_fee_type` | `none` \| `single` \| `per_method` | Optional |
| `handlingFeeAmount` | `handling_fee_amount` | number ≥0 | Optional |
| `handlingFeeAmountType` | `handling_fee_amount_type` | `fixed` \| `percentage` | Optional |
| `showHandlingFeeSeparately` | `show_handling_fee_separately` | boolean | Optional |

When the type changes, fields that don't apply to the new type are cleared. For example, changing a ZIP zone to a country zone sets `zipCodes` to `null`.

### 2.3 List zones

`GET /api/dashboard/shipping-zones/get-zones`

Optional query parameters: `status=enabled|disabled`, `type=country|state|zip|rest_of_world`.

```json
{ "success": true, "data": [ { "...zone object..." } ] }
```

The list is sorted by `sortOrder`, then `id`. Each zone includes `shippingMethods`, each with its `fedexConfiguration`.

### 2.4 Create zone

`POST /api/dashboard/shipping-zones/add-zone`

```json
// Country zone
{ "name": "Europe", "zoneType": "country", "countries": ["DE", "FR", "IT"] }

// State/province zone
{ "name": "West Coast", "zoneType": "state", "countries": ["US"], "states": ["CA", "OR", "WA"] }

// ZIP/postcode zone
{ "name": "NYC", "zoneType": "zip", "countries": ["US"],
  "zipCodes": ["10001", "100*", { "from": "11200", "to": "11299" }] }

// Rest of World
{ "name": "Rest of World", "zoneType": "rest_of_world" }

// Blocked area: a zone with no methods
{ "name": "Hawaii (no shipping)", "zoneType": "state", "countries": ["US"], "states": ["HI"] }
```

Response `201`:

```json
{ "success": true, "message": "Shipping zone created successfully.", "data": { "...zone object...", "shippingMethods": [] } }
```

Validation and conflict example, `422`:

```json
{
  "message": "Already in country zone \"United States\" (#3): US.",
  "errors": { "countries": ["Already in country zone \"United States\" (#3): US."] }
}
```

Error keys you can receive: `name`, `zoneType`, `countries`, `countries.N`, `states`, `states.N`, `zipCodes`, `zipCodes.N`, `isActive`, `sortOrder`.

### 2.5 Get one zone

`GET /api/dashboard/shipping-zones/get-zone/{id}`. Returns `{ "success": true, "data": {zone object} }`.

### 2.6 Update zone (partial)

`PUT /api/dashboard/shipping-zones/update-zone/{id}`

Send only what changes. Location validation and conflict checks run only when `zoneType`, `countries`, `states` or `zipCodes` is sent, so renaming or reordering an older zone never fails because of its stored data.

```json
{ "name": "Golden State" }
{ "states": ["CA", "NV"] }
{ "zoneType": "country", "countries": ["MX"] }
```

Response `200`: `{ "success": true, "message": "Shipping zone updated successfully.", "data": {zone object} }`

### 2.7 Enable / disable zone

`PATCH /api/dashboard/shipping-zones/toggle-zone/{id}`

- Empty body: flips the current state.
- `{"isActive": true|false}`: sets it explicitly.

```json
{ "success": true, "message": "Shipping zone disabled.", "data": { "id": 12, "isActive": false } }
```

`PUT update-zone` with `{"isActive": false}` also works.

### 2.8 Delete zone

`DELETE /api/dashboard/shipping-zones/delete-zone/{id}`

This deletes the zone and **its shipping methods** (and their FedEx configuration) in one transaction.

- Orders keep their stored shipping cost and method text, so historical orders are unaffected.
- Ask the user to confirm and show the `methodsCount`.

```json
{ "success": true, "message": "Shipping zone deleted successfully." }
```

### 2.9 Preview which zone an address uses

`GET /api/dashboard/shipping-zones/match-zone?countryCode=US&stateCode=CA&postalCode=90210`

`countryCode` is required (2 letters). `stateCode` and `postalCode` are optional. Use this for a "Test an address" tool in zone settings.

```json
{
  "success": true,
  "message": "Matching shipping zone found.",
  "data": { "zone": { "...zone object..." }, "methods": [ { "...active method..." } ], "shippingAvailable": true }
}
```

- No zone: `data.zone` is `null`, `shippingAvailable` is `false`, and the message is "No enabled shipping zone covers this address."
- Blocked zone: `shippingAvailable` is `false` and the message says shipping is blocked.

### 2.10 Shipping methods

Methods belong to one zone (`shippingZoneId`). Configure them per zone:

| Method | Endpoint |
| --- | --- |
| GET | `/api/dashboard/shipping-methods/get-methods/{zoneId}` |
| GET | `/api/dashboard/shipping-methods/get-method/{id}` |
| POST | `/api/dashboard/shipping-methods/add-method/{zoneId}` |
| PUT | `/api/dashboard/shipping-methods/update-method/{id}` |
| DELETE | `/api/dashboard/shipping-methods/delete-method/{id}` |
| PATCH | `/api/dashboard/shipping-methods/toggle-method/{id}` |

Request fields (`add-method`; `update-method` takes the same fields except `methodType`, all optional):

| Field | Legacy key | Type / values |
| --- | --- | --- |
| `methodType` | `method_type` | `free_shipping` \| `flat_rate` \| `flat_rate_weight` \| `fedex_realtime` \| `custom_label`. Required on create; cannot be changed |
| `displayName` | `display_name` | string ≤255. Required on create |
| `isActive` | `is_active` | boolean |
| `sortOrder` | `sort_order` | integer |
| `flatRateAmount` | `flat_rate_amount` | number ≥0 |
| `flatRateType` | `flat_rate_type` | `per_order` \| `per_item` |
| `weightThreshold` | `weight_threshold` | number ≥0 |
| `weightRateAmount` | `weight_rate_amount` | number ≥0 |
| `freeShippingMinOrder` | `free_shipping_min_order` | number ≥0 |
| `customDescription` | `custom_description` | string ≤1000 |
| `chargeShippingBy` | `charge_shipping_by` | `by_weight` \| `by_order_total` |
| `defaultShippingCost` | `default_shipping_cost` | number ≥0 |
| `rateDisplayType` | `rate_display_type` | `fixed` \| `percentage` |
| `useDiscountedSubtotal` | `use_discounted_subtotal` | boolean |
| `excludeFixedShippingProducts` | `exclude_fixed_shipping_products` | boolean |
| `ranges` | | array of `{ "from", "upTo", "cost" }` (legacy `up_to`), numbers ≥0 |

```json
{ "methodType": "flat_rate", "displayName": "Standard", "flatRateAmount": 7.5, "flatRateType": "per_order" }

{ "methodType": "flat_rate_weight", "displayName": "By weight", "chargeShippingBy": "by_weight",
  "ranges": [ { "from": 0, "upTo": 5, "cost": 4 }, { "from": 5.01, "upTo": 20, "cost": 9 } ] }
```

Method object (response):

```json
{
  "id": 31, "storeId": 10, "shippingZoneId": 12,
  "methodType": "flat_rate", "displayName": "Standard", "isActive": true, "sortOrder": 0,
  "flatRateAmount": "7.50", "flatRateType": "per_order",
  "weightThreshold": null, "weightRateAmount": null, "freeShippingMinOrder": null,
  "customDescription": null, "chargeShippingBy": null, "defaultShippingCost": null,
  "rateDisplayType": "fixed", "ranges": null,
  "createdAt": "...", "updatedAt": "...",
  "fedexConfiguration": null
}
```

`fedexConfiguration` is included by `get-methods`, `get-method` and `update-method`. `toggle-method` returns `{ "id": 31, "isActive": false }`.

### 2.11 Shipping origin address

| Method | Endpoint |
| --- | --- |
| GET | `/api/dashboard/store-shipping-address/get-address` |
| POST | `/api/dashboard/store-shipping-address/save-address` (creates or updates the store's single address) |

| Field | Legacy key | Notes |
| --- | --- | --- |
| `addressLine1` | `address_line_1` | Required |
| `addressLine2` | `address_line_2` | Optional |
| `city` | | Required |
| `postalCode` | `postal_code` | Required |
| `country` | | Country name. Used to derive `countryCode` when that is not sent |
| `countryCode` | `country_code` | Up to 5 characters |
| `state` | | State name. Used to derive `stateCode` (US states) when that is not sent |
| `stateCode` | `state_code` | Up to 5 characters |
| `phoneNumber` | `phone_number` | Optional |

The response `data` is the address with the same camelCase keys plus `id`, `storeId`, `isActive`, `createdAt` and `updatedAt`.

### 2.12 FedEx configuration (per method)

Base: `/api/dashboard/fedex-config`. Endpoints: `get-config/{methodId}`, `save-config/{methodId}`,
`test-connection/{methodId}`, `disconnect/{methodId}`, `get-quote/{methodId}`, `get-quote-logs/{methodId}`, `get-services`.

`save-config` fields (legacy snake_case keys accepted): `clientId`, `clientSecret`, `accountNumber`,
`apiBaseUrl`, `wsKey`, `wsPassword`, `meterNumber`, `displayName`, `dropoffType`, `packagingType`,
`packingMethod`, `rateType`, `includePackageValue`, `destinationType`, `enabledServices` (FedEx codes).

`get-config` returns `data` (configuration with camelCase keys), `allServices`, `pickupTypes` and
`enabledServices`. These three are maps keyed by FedEx code (`FEDEX_GROUND`, `USE_SCHEDULED_PICKUP`). The codes are not converted.
`get-services` returns `services` and `pickupTypes`.

`get-quote` parameters: `destinationCountry` (required), `destinationState`, `destinationZip`,
`packageWeight` (required), `packageValue`, `packageLength`, `packageWidth`, `packageHeight`.
Each returned rate has `serviceType`, `serviceName`, `displayName`, `totalCharge`, `currency`, `transitDays`, `deliveryDate`, ...

---

## 3. Checkout: shipping rates

| Context | Route | Headers |
| --- | --- | --- |
| Storefront | `POST` (or `GET`) `/api/web/checkout/get-shipping-rates` | `X-Store-Hash`. Guests also send `X-Session-ID`; logged-in customers send `Authorization: Bearer {customer token}` |
| Dashboard (manual orders) | `POST` (or `GET`) `/api/dashboard/checkout/get-shipping-rates` | Staff token + `X-Store-Hash` |

### 3.1 Request

```json
{
  "destination": { "countryCode": "US", "state": "CA", "city": "Los Angeles", "postalCode": "90210" },
  "currency": "USD",
  "couponCode": "SAVE10",
  "package": { "totalWeight": 2.5, "weightUnit": "LB", "orderTotal": 80, "itemCount": 2, "packageValue": 80 }
}
```

- Legacy keys still accepted: `destination.country_code`, `destination.postal_code`, `package.total_weight`, `package.weight_unit`, `package.order_total`, `package.item_count`, `package.package_value`.
- `destination.state` should be the **state/province code** (`CA` or `US-CA`), not the full name, for state zones to match.
- `destination.postalCode` is needed for ZIP zones (and for FedEx). Without it, ZIP zones don't match and the next level is used.
- `package` is used by the dashboard only. The storefront computes the package from the cart. A dashboard-supplied package has no product details, so product rules (free-shipping / fixed-shipping-cost products) are not applied to that estimate; the order itself is always re-quoted from its products.
- `couponCode` (optional) is the coupon the shopper entered. Methods that evaluate the **discounted subtotal** then see the coupon's item discount in this estimate. An unknown or invalid code is ignored here (the order rejects it later).
- The storefront estimate uses the shopper's **current cart** only: the active draft quote's items when a draft is open, otherwise the normal cart (the same cart the Cart API shows). When a signed-in customer has an active draft with a merchant manual discount, that discount is included in the discounted subtotal, as at order placement.
- The estimate does not know the coupon's location or shipping-method restrictions; the order applies them. A coupon limited to another destination or method can therefore make a discounted-subtotal method quote differently at placement. The order always charges its own re-quote.

### 3.2 Success: `200`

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
          "methodId": 33, "methodType": "flat_rate", "displayName": "LA Courier",
          "totalCharge": 8, "currency": "USD", "transitDays": null, "deliveryDate": null,
          "serviceType": "flat_rate", "isFedex": false,
          "shippingCharge": 6, "handlingFee": 2, "showHandlingFeeSeparately": true,
          "breakdown": { "methodCharge": 3, "fixedProductCharge": 3, "handlingFee": 2 }
        }
      ]
    },
    "package": { "totalWeight": 2.5, "weightUnit": "LB", "itemCount": 2 }
  }
}
```

Charge fields of every rate (static and FedEx):

| Field | Meaning |
| --- | --- |
| `totalCharge` | **The amount checkout charges for this rate.** It already includes fixed product shipping charges and the zone handling fee. Never add `handlingFee` or `breakdown` values to it. |
| `shippingCharge` | Shipping line to display. With `showHandlingFeeSeparately: true` it is `totalCharge - handlingFee`; otherwise it equals `totalCharge` (the fee is included). |
| `handlingFee` | Handling line to display: the zone fee when `showHandlingFeeSeparately` is `true`, else `0`. |
| `showHandlingFeeSeparately` | The zone setting. `true`: show "Shipping" and "Handling" lines. `false`: show one shipping amount. |
| `breakdown` | Actual components for records and support: `methodCharge` (the method's own charge), `fixedProductCharge` (products with a fixed shipping cost) and `handlingFee`. They add up to `totalCharge`. Informational only. |

`data.rates.zone.type` is `zip` | `state` | `country` | `rest_of_world`. FedEx rates also carry `serviceName`, `deliveryDay`, `surcharges` and `rateType`. For a display-only currency, rates also carry `chargeTotal` and `chargeCurrency`, and `data.rates.isDisplayOnlyCurrency` is `true`.

### 3.3 No shipping available: `422` (changed)

Before this change, "no zone" came back as HTTP 200 with `status: true` and `data.rates.success: false`. It now returns a clear error with the same data shape:

```json
{
  "status": false,
  "message": "Shipping is not available to this destination.",
  "errorCode": "SHIPPING_NOT_AVAILABLE",
  "data": {
    "rates": {
      "success": false,
      "code": "SHIPPING_NOT_AVAILABLE",
      "error": "Shipping is not available to this destination.",
      "zone": { "id": 20, "name": "Hawaii (no shipping)", "type": "state" },
      "rates": []
    },
    "package": { "totalWeight": 2.5, "weightUnit": "LB", "itemCount": 2 }
  }
}
```

| `errorCode` | Meaning | Suggested UI |
| --- | --- | --- |
| `NO_SHIPPING_ZONE` | No enabled zone covers the address | "We don't ship to this address." |
| `SHIPPING_NOT_AVAILABLE` | The matching zone has no active methods (blocked area) | "We don't ship to this area." |
| `NO_ELIGIBLE_RATES` | The zone has methods but none apply to this order (e.g. free shipping minimum not met, weight range not matched, FedEx unavailable) | "No shipping options for this order. Try changing your cart or address." |

Other existing errors are unchanged:

- `422` "Cart is empty.", "X-Session-ID header required for guest users.", or validation errors.
- `400` store not resolved.
- `500` unexpected failure.

### 3.4 How a rate is calculated

Every flow (checkout rates, saving the cart rate, order calculate, order placement, express checkout, multi-destination orders, dashboard orders) builds the package from **this store's products** and calls the same `ShippingRateService`. Amounts sent by the client (`totalCharge`, `shippingCost`, handling fees) are never used for the charge.

Product settings (Products API `freeShipping`, `fixedShippingCost`):

| Product | Effect |
| --- | --- |
| `freeShipping: true` | Ships free: adds no weight, item count or charge to any method. Its price still counts in the order subtotal. |
| `fixedShippingCost > 0` | Charged `fixedShippingCost x quantity` on every method (the `fixedProductCharge`). The method itself does not charge for it (no weight or item count). |
| Other products | Charged by the method. |

If every product is free-shipping or fixed-cost, methods add no charge of their own (`methodCharge: 0`); a free-shipping minimum still applies. FedEx is then not called, and each connected FedEx method returns one rate with `serviceType: "fedex_realtime"`.

Method settings:

| Setting | Effect |
| --- | --- |
| `freeShippingMinOrder` | Free shipping is offered only when the order subtotal (see below) reaches it. |
| `flatRateType` | `per_order`: charged once; `per_item`: multiplied by the number of method-charged items. |
| `chargeShippingBy` + `ranges` | Range matched on the method-charged weight (`by_weight`) or the order subtotal (`by_order_total`). |
| `defaultShippingCost` + `rateDisplayType` | Used when no range matches: a fixed amount, or with `rateDisplayType: "percentage"` that percentage of the order subtotal. Without it the method is not offered when no range matches. |
| `useDiscountedSubtotal` | The order subtotal used above is after the merchandise discount (coupon item discount and manual discount; never a shipping discount). |
| `excludeFixedShippingProducts` | The order subtotal used above leaves out fixed-shipping-cost products (with their share of the discount). Their fixed charges are still added. |

Zone handling fee (zone settings):

| `handlingFeeType` | `handlingFeeAmountType: fixed` | `handlingFeeAmountType: percentage` |
| --- | --- | --- |
| `none` | no fee | no fee |
| `single` | the amount, on every method | that % of the shipment's merchandise subtotal, the same on every method |
| `per_method` | the amount, on every method | that % of each method's shipping charge (method + fixed product charges) |

The fee is added once per shipment (per destination for multi-address orders), to every method including free shipping. A missing, zero or invalid configuration adds nothing. There is one fee amount per zone; per-method amounts are not stored.

Currency: configured amounts (method, fixed product, fixed handling fee) are in the store's base currency (USD) and are converted to the checkout currency; FedEx rates come in the checkout currency. A conversion failure returns `SHIPPING_CURRENCY_CONVERSION_FAILED` with no rates. Amounts are rounded to 2 decimals, and the parts always add up to `totalCharge`.

### 3.5 Saving the selected rate (storefront cart)

`POST /api/web/cart/add/shipping-by-rate` (customer token or `X-Session-ID`, plus `X-Store-Hash`). The server re-quotes the selected method for the current cart and stores **its** total.

```json
{
  "countryCode": "US", "state": "CA", "city": "Los Angeles", "zip": "90210",
  "rate": { "methodId": 33, "serviceType": "flat_rate" },
  "couponCode": "SAVE10"
}
```

| Field | Notes |
| --- | --- |
| `countryCode` | Required, ISO-2. Older clients may send only `country` as an ISO-2 code. |
| `methodId` or `rate.methodId` | Required: the rate's `methodId`. Legacy `method_id` / `rate.method_id` accepted. Another store's method is rejected (422). |
| `serviceType` / `rate.serviceType` | Needed for FedEx (several services per method). Legacy `service_type` accepted. |
| `methodType`, `totalCharge` | Accepted for compatibility but ignored: the charge is the server quote. |
| `couponCode` | Optional, as in 3.1. |

The whole rate object from 3.2 may be sent as `rate`. Response `201` (existing Cart API keys, unchanged):

```json
{
  "status": true,
  "message": "Shipping rate saved successfully.",
  "data": {
    "id": 296, "storeId": 4, "cartIds": [10, 11], "method_id": 33,
    "country": "US", "state": "CA", "city": "Los Angeles", "zip": "90210",
    "rate": { "method_id": 33, "service_type": "flat_rate", "method_type": "flat_rate", "total_charge": "8.00" }
  }
}
```

`GET /api/web/cart/get/shipping-by-rate` returns the same `data`. `rate.total_charge` is the full charge (handling fee included). Errors: `422` (validation, unavailable method, conversion failure) and `404` "Cart not found.".

### 3.6 Order placement

Order calculation and order placement (`/web/orders/order-calculate`, `/web/orders/place-order`, dashboard order creation) re-quote shipping through the same service with the order's own products, coupon and manual discount. Send the selected rate's `methodId` as `method_id` (or `methodId`) and its `serviceType` as `service_type` (or `serviceType`). The rate must be one of those returned for the **same destination**. Multi-address orders send `methodId` / `serviceType` / `destination` per destination; each destination is quoted as its own shipment and the merchandise discount is split across them by subtotal. The charged shipping is `totalCharge`.

What the order keeps (historical record):

| Record | Content |
| --- | --- |
| `orders.shipping_cost` | The charged shipping (`totalCharge`, handling fee included), in the order currency. |
| `billing_information.shipping_data` | Snapshot of the matched rate when placed: `display_name`, `label`, `data`, `method_id`, `method_type`, `service_type`, `currency`, `total_charge`, `shipping_charge`, `handling_fee`, `show_handling_fee_separately`, `breakdown` (`method_charge`, `fixed_product_charge`, `handling_fee`) and `quoted_at`. Multi-address orders keep each destination's full rate on that destination's billing record. Dashboard orders with a custom amount (no server rate matched) keep only the label keys. |

The snapshot is written once, at placement. Later changes to shipping settings, product shipping fields or FedEx rates do not change it, and no order path recalculates shipping from current settings; only an explicit dashboard edit of the shipping amount changes `shipping_cost`. Order API responses are unchanged: `billingInformation.shippingData` is still the display label string.

Dashboard order creation: when a method is selected and the server quotes it, the server quote is charged, including a free (0) quote. The `shippingMethod.cost` sent by the dashboard is used only when no server rate matches (custom shipping).

---

## 4. Frontend examples

### 4.1 Dashboard: zone service (TypeScript)

```ts
const api = (path: string, init: RequestInit = {}) =>
  fetch(`/api/dashboard${path}`, {
    ...init,
    headers: {
      Accept: 'application/json',
      'Content-Type': 'application/json',
      Authorization: `Bearer ${staffToken}`,
      'X-Store-Hash': storeHash,
      ...(init.headers || {}),
    },
  }).then(async (r) => ({ ok: r.ok, status: r.status, body: await r.json() }));

export type ZoneType = 'country' | 'state' | 'zip' | 'rest_of_world';
export type ZipEntry = string | { from: string; to: string };

export const listZones = (q = '') => api(`/shipping-zones/get-zones${q}`);
export const getZone = (id: number) => api(`/shipping-zones/get-zone/${id}`);
export const createZone = (data: {
  name: string; zoneType: ZoneType; countries?: string[]; states?: string[];
  zipCodes?: ZipEntry[]; isActive?: boolean; sortOrder?: number;
}) => api('/shipping-zones/add-zone', { method: 'POST', body: JSON.stringify(data) });
export const updateZone = (id: number, data: Partial<Parameters<typeof createZone>[0]>) =>
  api(`/shipping-zones/update-zone/${id}`, { method: 'PUT', body: JSON.stringify(data) });
export const toggleZone = (id: number, isActive?: boolean) =>
  api(`/shipping-zones/toggle-zone/${id}`, {
    method: 'PATCH', body: JSON.stringify(isActive === undefined ? {} : { isActive }),
  });
export const deleteZone = (id: number) => api(`/shipping-zones/delete-zone/${id}`, { method: 'DELETE' });
export const matchZone = (countryCode: string, stateCode?: string, postalCode?: string) =>
  api(`/shipping-zones/match-zone?${new URLSearchParams({
    countryCode, ...(stateCode ? { stateCode } : {}), ...(postalCode ? { postalCode } : {}),
  })}`);

// Showing validation errors next to fields
const res = await createZone({ name: 'NYC', zoneType: 'zip', countries: ['US'], zipCodes: ['10001', '100*'] });
if (res.status === 422) {
  // keys: countries, countries.0, states.1, zipCodes.2, zoneType, ...
  setFieldErrors(res.body.errors);
}
```

UI suggestions:

- Zone form: pick the type first.
  - Country: multi-select countries.
  - State: one country, then multi-select states.
  - ZIP: one country, then a list of codes, patterns or ranges.
  - Rest of World: name only.
- List view: group or label zones by `matchType`, show an "Disabled" badge from `isActive`, and show a "Shipping blocked" badge from `blocksShipping`.
- Only one Rest of World zone is allowed. Hide the option when the list already contains a zone with `isRestOfWorld`.

### 4.2 Storefront: rates at checkout

```ts
async function loadShippingRates(address: { countryCode: string; stateCode?: string; city?: string; postalCode?: string }) {
  const r = await fetch('/api/web/checkout/get-shipping-rates', {
    method: 'POST',
    headers: {
      Accept: 'application/json',
      'Content-Type': 'application/json',
      'X-Store-Hash': storeHash,
      ...(customerToken ? { Authorization: `Bearer ${customerToken}` } : { 'X-Session-ID': sessionId }),
    },
    body: JSON.stringify({
      destination: {
        countryCode: address.countryCode,
        state: address.stateCode,          // code, e.g. "CA"
        city: address.city,
        postalCode: address.postalCode,
      },
      currency: selectedCurrency,
    }),
  });
  const body = await r.json();

  if (!body.status) {
    // NO_SHIPPING_ZONE | SHIPPING_NOT_AVAILABLE | NO_ELIGIBLE_RATES, or a cart/validation error
    return { rates: [], error: body.message, errorCode: body.errorCode ?? null };
  }
  return { rates: body.data.rates.rates, zone: body.data.rates.zone, error: null };
}
```

Re-request rates whenever the country, state or postcode changes. A different postcode can move the address into another zone, with different methods.

---

## 5. Compatibility notes

- **No database migration.** Zones use the existing tenant columns `zone_type`, `countries`, `states`, `zip_ranges`, `is_active` and `sort_order`. Existing rows keep working:
  - `countries: ["*"]` is read as Rest of World.
  - A zone with `states` is read as a state zone.
  - `zone_type: "zip_range"` with `zip_ranges` is read as a ZIP zone.
- **camelCase API (breaking for response readers):** every shipping response now has camelCase keys only. That covers zones, methods, the origin address, FedEx configuration and checkout rates. The old snake_case response keys (`zone_type`, `is_active`, `shipping_methods`, `display_name`, `total_charge`, `method_id`, `created_at`, ...) are no longer returned. Zone `zip_ranges` is now returned as `zipCodes`. Clients must read the camelCase keys. Old snake_case request keys are still accepted.
- **Not changed:** database columns, stored enum values, endpoints, and the Orders and Cart API **responses** (`/web/orders/*`, `/web/cart/*shipping-by-rate`). Those still use their existing keys. The cart save-rate request also accepts the camelCase rate keys (section 3.5).
- **Shipping settings now affect the charge** (section 3.4): `useDiscountedSubtotal`, `excludeFixedShippingProducts`, `defaultShippingCost` / `rateDisplayType`, the zone handling-fee settings, and the product `freeShipping` / `fixedShippingCost` fields. Stores that configured these values will see different quotes. Rates gained `shippingCharge`, `handlingFee`, `showHandlingFeeSeparately` and `breakdown`; `totalCharge` remains the amount charged.
- **Validation errors:** keyed by the camelCase field (`zoneType`, `zipCodes`, `displayName`, `ranges.0.upTo`, `destination.countryCode`, `addressLine1`, …) even when legacy snake_case keys were sent.
- **Checkout when no shipping is available:** now HTTP 422 with `status: false` and `errorCode`, instead of HTTP 200 with `status: true` and `data.rates.success: false`. Success responses also gained `data.rates.zone.type`.
- **Matching:**
  - ZIP zones now actually match on the destination `postalCode`. Before, postcodes were ignored.
  - A state zone no longer matches an address that has no state. Such an address falls to the country or Rest of World zone.
  - Disabled zones and zones without methods behave as described in section 1.2.
- **Deleting a zone also deletes its methods.** Before, they were left behind as orphaned rows.
