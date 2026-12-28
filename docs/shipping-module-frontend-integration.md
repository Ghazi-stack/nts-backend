# Shipping Module: Frontend Integration (Zones, Methods, Checkout Rates)

Backend: Laravel 11, multi-tenant (one tenant database per store, store resolved by `X-Store-Hash`).
Functional reference: BigCommerce Shipping Zones / Shipping Methods.

This document describes the endpoints exactly as implemented in `routes/api.php`,
`ShippingZoneController`, `ShippingMethodController`, `StoreShippingAddressController`,
`FedexConfigurationController` and `CheckoutShippingController`.

**Naming convention.** The dashboard endpoints (zones, methods, origin
address, FedEx configuration) use camelCase keys at every depth (`zoneType`,
`displayName`, `countryCode`, `createdAt`, ...). Database columns stay
snake_case; the backend maps between them. For backward compatibility, their
requests may still send the old snake_case keys (`zone_type`, `display_name`,
...): they are converted to camelCase before validation, and the camelCase key
wins if both are sent. Their responses contain camelCase keys only and their
validation errors are keyed by the camelCase field (`displayName`).

**Checkout shipping rates** (`/web/checkout/get-shipping-rates` and
`/dashboard/checkout/get-shipping-rates`, section 3) keep their **established
response**: the snake_case keys (`total_charge`, `method_id`, `display_name`,
`total_weight`, `origin.postal_code`, ...) with a camelCase alias next to each
one (`totalCharge`, `methodId`, ...), plus the camelCase `shippingCharge`,
`handlingFee` and `showHandlingFeeSeparately` split. Both accept both request
spellings, and their validation error keys stay snake_case
(`destination.country_code`).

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

Requires the `manage_shipping` permission (the store owner always has it). Writes are recorded in staff settings logs ("Shipping zones" or "Shipping methods").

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
{ "success": true, "message": "Shipping zone created successfully.", "data": { "...zone object...", "shippingMethods": [ "...the five default methods, disabled (section 2.10)..." ], "methodsCount": 5, "activeMethodsCount": 0 } }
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
| POST | `/api/dashboard/shipping-methods/duplicate-method/{id}` (new) |

Request fields (`add-method`; `update-method` takes the same fields except `methodType`, all optional):

| Field | Legacy key | Type / values |
| --- | --- | --- |
| `methodType` | `method_type` | `free_shipping` \| `flat_rate` \| `flat_rate_weight` \| `pickup_in_store` \| `fedex_realtime` \| `custom_label`. Required on create; cannot be changed |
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
| `handlingFeeAmount` | `handling_fee_amount` | number ≥0; method-owned fee used in `per_method` zone mode; fixed Pickup amount when zone handling is not `none` |
| `handlingFeeAmountType` | `handling_fee_amount_type` | `fixed` \| `percentage`; Pickup always uses fixed and rejects percentage |
| `ranges` | | array of `{ "from", "upTo", "cost" }` (legacy `up_to`), numbers ≥0, `from` ≤ `upTo`, no overlapping ranges (422 `ranges.N.upTo` / `ranges.N.from`). Ranges may be sent in any order, may leave gaps, and may touch (one `upTo` equal to the next `from`: that value belongs to the lower range). Weight ranges are in the store's Localization → Physical Dimensions weight unit; order-total ranges and costs in the store's default currency |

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
  "handlingFeeAmount": null, "handlingFeeAmountType": null,
  "createdAt": "...", "updatedAt": "...",
  "fedexConfiguration": null
}
```

`fedexConfiguration` is included by `get-methods`, `get-method`, `update-method` and `duplicate-method`. `toggle-method` returns `{ "id": 31, "isActive": false }`.

Handling fee fields belong to the `ShippingMethod` record for FedEx too. They can be saved with the carrier settings through `POST /api/dashboard/fedex-config/save-config/{id}`; the endpoint returns them in `data` and `GET /api/dashboard/fedex-config/get-config/{id}` retrieves them. The shipping-method update and retrieval endpoints continue to support these same fields. Values are stored in `shipping_methods`, not `fedex_configurations`. Method-owned fees are applied when the zone uses `handlingFeeType: per_method`; `single` uses the zone's fee, and `none` suppresses every fee.

#### Default methods of a zone

Every zone has these methods, BigCommerce-style. Static methods:

| `methodType` | Default `displayName` | Notes |
| --- | --- | --- |
| `free_shipping` | Free shipping | One per zone. `freeShippingMinOrder` empty (no minimum). |
| `flat_rate` | Flat rate | `flatRateAmount` empty: not offered at checkout until an amount is set. |
| `flat_rate_weight` | Ship by weight or order total | `chargeShippingBy: by_weight`, no ranges: not offered until ranges, a default shipping cost (or a weight rate) are set. |
| `pickup_in_store` | Pickup in store | No shipping charge. |

Real-time carrier: one `fedex_realtime` method, **FedEx**, with `fedexConfiguration: null` (no saved settings). It returns rates only after the store's account is connected through the FedEx configuration endpoints (section 2.12) and enabled. No credentials are ever created by default.

- All defaults are created **disabled** (`isActive: false`), so a new zone offers no shipping until the merchant enables a method, as before.
- They are created with the zone, in the same transaction (`add-zone`'s `data.shippingMethods` lists them).
- Zones created earlier get their missing defaults (disabled) when they are listed or opened (`get-zones`, `get-zone`, `get-methods`) or when `php artisan tenants:seed-shipping` runs. Only missing types are added; existing methods are never changed or duplicated.
- `custom_label` methods are unchanged and are not part of the defaults.

#### Duplicate a method

`POST /api/dashboard/shipping-methods/duplicate-method/{id}` (no body). Supported for `flat_rate`, `flat_rate_weight` and `pickup_in_store`.

The copy is an independent method in the same zone: same settings (amounts, ranges, conditions, description) and same enabled state, a new `id`, `displayName` "Copy of {name}", placed last (`sortOrder`). Editing either one never changes the other, and both are quoted separately at checkout.

`201`:

```json
{ "success": true, "message": "Shipping method duplicated successfully.", "data": { "id": 58, "displayName": "Copy of Standard", "methodType": "flat_rate", "isActive": true, "...": "method object", "fedexConfiguration": null } }
```

`422` for `free_shipping` ("Free shipping methods cannot be duplicated.") and `fedex_realtime` ("FedEx methods cannot be duplicated."; FedEx credentials are never copied). `404` for a method of another store.

#### Delete a method

`DELETE /api/dashboard/shipping-methods/delete-method/{id}` (unchanged endpoint and success response). A zone must always keep **at least one method of each type** `free_shipping`, `flat_rate`, `flat_rate_weight` and `pickup_in_store`:

- Any method (original default or copy) can be deleted while another method of the same type remains in its zone.
- The last method of a type cannot be deleted. Disabled methods count. Disable it instead (`toggle-method` / `isActive: false`).
- `fedex_realtime` and `custom_label` methods can always be deleted (a FedEx method's configuration is deleted with it).
- Concurrent deletions are serialized per zone, so two requests can never remove the last two methods of a type.

`422`:

```json
{ "success": false, "message": "Each shipping zone must keep at least one flat rate method. Disable it instead, or add another flat rate method first." }
```

#### Add a method

`add-method` with `methodType: free_shipping` in a zone that already has one returns `422` `{ "success": false, "message": "This zone already has a free shipping method. Edit or enable the existing one." }`. Other types can be added freely (`pickup_in_store` included).

Disabled methods are never quoted at checkout; deleted methods are no longer quoted, and storefront orders reject their `method_id` (dashboard orders treat an unmatched method as custom shipping, as before). Orders already placed keep their own shipping amount and breakdown (section 3.6).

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

**`methodId` is the zone's FedEx shipping method ID, never the zone ID.** Get it from the selected zone's methods:

```js
const { data: methods } = await api.get(`/api/dashboard/shipping-methods/get-methods/${zoneId}`);
const fedexMethod = methods.find((method) => method.methodType === 'fedex_realtime');
if (fedexMethod) {
  const config = await api.get(`/api/dashboard/fedex-config/get-config/${fedexMethod.id}`);
}
```

(`api` stands for your HTTP client, returning the JSON body.) A zone has no FedEx method after the merchant deletes it,
until the zone is next listed or opened.

Errors of `get-config` and `save-config`:

| Status | When | Body |
|---|---|---|
| `422` | The ID is a method of this store that is not `fedex_realtime` (for example, a zone ID was sent) | `{ "success": false, "message": "This shipping method is not a FedEx method. ...", "errors": { "methodId": ["..."] } }` |
| `404` | Unknown ID, or a method of another store | `{ "success": false, "message": "Shipping method not found." }` |

**No saved configuration yet.** For a new zone, or an older one never configured, `get-config` returns the default
settings in the same `data` shape, so the form can always be shown. Nothing is stored until `save-config`, and FedEx is
not enabled. `data` was `null` here before. Differences from a saved configuration:

- `data.id`, `data.createdAt` and `data.updatedAt` are `null`. Use `data.id === null` to detect an unsaved configuration.
- Two more top-level keys, as before: `message` (`"No FedEx configuration found."`, informational) and
  `connectedAccountAvailable` (boolean, the same as `data.isConnected`: the store's FedEx account is connected).

```json
{
  "success": true,
  "data": {
    "id": null, "shippingMethodId": 35,
    "clientId": "your-client-id", "clientSecret": null, "accountNumber": "123456789",
    "apiBaseUrl": "https://apis-sandbox.fedex.com", "wsKey": null, "meterNumber": null,
    "displayName": "FedEx", "dropoffType": "DROPOFF_AT_FEDEX_LOCATION", "packagingType": "YOUR_PACKAGING",
    "packingMethod": "ALL_IN_ONE", "rateType": "LIST", "includePackageValue": true, "destinationType": "COMMERCIAL",
    "enabledServices": [], "isConnected": true, "createdAt": null, "updatedAt": null,
    "handlingFeeAmount": null, "handlingFeeAmountType": null
  },
  "allServices": { "FEDEX_GROUND": "FedEx Ground", "...": "..." },
  "pickupTypes": { "USE_SCHEDULED_PICKUP": "Use Scheduled Pickup", "...": "..." },
  "enabledServices": [],
  "message": "No FedEx configuration found.",
  "connectedAccountAvailable": true
}
```

**Connected is not enabled.** `data.isConnected` is the store's one FedEx account, the same for every zone. Read it for the
connection status of any zone, saved or not. The zone's own on/off state is the FedEx method's `isActive` from
`get-methods`. A zone offers FedEx rates only when the account is connected, the zone and its FedEx method are enabled,
and its configuration is saved with at least one delivery service available for the destination.

**Shared and zone values in `data`.** Show the shared ones as connected / read-only in every zone, and leave them out of a
settings save:

| Source | Keys |
|---|---|
| The store's FedEx account, the same in every zone | `clientId`, `clientSecret` (always `null`), `accountNumber`, `apiBaseUrl`, `wsKey`, `meterNumber`, `isConnected` |
| This zone only | `displayName`, `dropoffType`, `packagingType`, `packingMethod`, `rateType`, `includePackageValue`, `destinationType`, `enabledServices`, `handlingFeeAmount`, `handlingFeeAmountType` |

Sending the shared values back unchanged is harmless. Changed credentials change the one account for **every** zone, after
FedEx verifies them. `enabledServices` is `null` for a zone saved without services (for example, one used only to enter the
credentials): treat it as an empty list. `apiBaseUrl` alone never connects an account that has no credentials.

`fedexConfiguration: null` in `get-zones` and `get-methods` means only that the zone has no saved settings. It does **not**
mean that FedEx is disconnected.

**One FedEx account per store (new).** A store has one FedEx account, shared by all its zones. Each zone keeps its own
settings: `displayName`, `dropoffType`, `packagingType`, `packingMethod`, `rateType`, `includePackageValue`,
`destinationType`, `enabledServices`, and its method fees. Each zone's FedEx is still switched on and off with the method's
own `isActive` (`shipping-methods/toggle-method/{id}`).

- Credentials sent to `save-config` on any zone (`clientId`, `clientSecret`, `accountNumber`, `apiBaseUrl`, `wsKey`,
  `wsPassword`, `meterNumber`) update the store's one account; they apply to every zone. Sending none keeps the account.
  New or changed credentials are **verified with FedEx before they are saved** (OAuth token request). Verified: they
  are saved on the store account and `isConnected` becomes `true` (with the zones restored after a disconnect, below).
  Rejected, incomplete or FedEx unreachable (timeout): `422` with
  `{ "success": false, "message": "...", "errors": { "credentials": ["..."] } }`; nothing is saved (neither the
  credentials nor the zone settings of that request) and the account keeps its previous state. Credentials sent again
  unchanged need no new verification.
- `clientSecret` is never returned (`null` in `get-config`, `save-config` and the zone list). A form may send it back
  empty or `null`: empty credential values mean "unchanged".
- `get-config` and the zone list's `fedexConfiguration` are unchanged in shape and types. `clientId`, `accountNumber`,
  `apiBaseUrl` show the store account, and `isConnected` is the account's connection state (the same for every zone).
- New zones get a disabled FedEx method; connecting the account never enables a zone.
- `test-connection/{methodId}` verifies the stored credentials with FedEx (a failure disconnects the account).
  `disconnect/{methodId}` disconnects the store account, for every zone. Both keep their
  `{ "success": bool, "message": string }` responses.

**Disconnect and reconnect.** Disconnecting records which zones had FedEx enabled, disables FedEx in every zone, sets
`isConnected` to `false` and **clears every stored credential** (client ID, secret, account number, API URL; the account
record is kept, `hasCredentials: false`). Zone settings are kept. To connect again the merchant enters the credentials
again. Checkout returns no FedEx rates while disconnected. A repeated disconnect
keeps the recorded zones and adds any zone enabled since. A successful reconnect (FedEx verified the credentials) enables FedEx again in exactly the recorded zones;
a failed reconnect changes nothing. Rules:

- A zone whose FedEx you enable or disable while disconnected keeps your choice on reconnect.
- Connecting a different FedEx account (different client ID, account number or API URL) restores no zone: enable the
  zones you want. Changing only the secret of the same account is not a different account.
- The recorded zones are never returned by the API.

Store account endpoints (new, same base, same permission):

| Method | Path | Body | Response `data` |
|---|---|---|---|
| GET | `get-account` | | the account, or `null` when the store has none |
| POST | `connect-account` | optional `clientId`, `clientSecret`, `accountNumber`, `apiBaseUrl` (saved first), then verified | the account; `200` connected, `422` not verified |
| POST | `disconnect-account` | | the account |

Account object: `{ "isConnected": bool, "hasCredentials": bool, "clientId": string|null, "accountNumber": string|null,
"apiBaseUrl": string, "connectedAt": string|null, "disconnectedAt": string|null }`. The secret is never returned.
Responses: `{ "success": bool, "message": string, "data": {...} }`.

**After the migration** (section 5) every store has an empty, disconnected account: the earlier per-zone credentials
were removed. The merchant enters the FedEx credentials once (any zone's `save-config`, or `connect-account`) and
verifies them; FedEx then quotes in every zone whose FedEx method is enabled.

**Deleting a zone** deletes its methods and their FedEx configuration. The store account, its connection and the other
zones are unchanged; a deleted method is never restored by a reconnect.

`get-services` returns `services` and `pickupTypes`.

`get-quote` parameters: `destinationCountry` (required), `destinationState`, `destinationZip`,
`packageWeight` (required), `packageValue`, `packageLength`, `packageWidth`, `packageHeight`.
Each returned rate has `serviceType`, `serviceName`, `displayName`, `totalCharge`, `currency`, `transitDays`, `deliveryDate`, ...

#### Which FedEx services are requested (checkout)

Of the method's `enabledServices`, checkout requests only the services FedEx offers on the route:

| Route | Requested |
|---|---|
| Domestic (origin country = destination country) | Domestic services only. `GROUND_HOME_DELIVERY` and `SMART_POST` only within the US |
| International | `INTERNATIONAL_*` / `FEDEX_INTERNATIONAL_*` / `EUROPE_FIRST_*` / `INTL_*` services, plus `FEDEX_GROUND` between the US and Canada (FedEx International Ground) |
| `destinationType` = `COMMERCIAL` | No `GROUND_HOME_DELIVERY` (residential only) |

Settings come from the FedEx configuration of the method in the **matched zone** (a country zone before Rest of the World):
its services, `packagingType` (sent when it is a FedEx package type), `rateType`, `dropoffType` and `destinationType`.

- `recipient.address.residential` is a JSON boolean: `true` only for `destinationType` `RESIDENTIAL` (the column default is
  `COMMERCIAL`). Changing the setting applies to the next quote.
- `INTERNATIONAL_PRIORITY` (dashboard code) is requested as `FEDEX_INTERNATIONAL_PRIORITY`, its FedEx REST name; the rate
  is returned with `serviceType` `INTERNATIONAL_PRIORITY`, so selecting and saving it works as before.
- A declared value (`includePackageValue`) is never sent for `SMART_POST`.
- A service FedEx still rejects fails on its own; the other services are returned.

#### Units and currency of FedEx requests

- **Weight and dimensions** are in the store's localization units (`physicalDimensions.weightUnit` / `lengthUnit`), as the
  merchant enters product weights. FedEx requests convert them once: `oz`/`lbs` to `LB`, `g`/`kg`/`tonnes` to `KG`, and
  dimensions are sent in the store's length unit (`in` → `IN`, `cm` → `CM`), independently of the weight unit (e.g. `LB` with
  `CM`). The package total and each customs weight use the same weight conversion.
  The checkout response's `package.weight_unit` names the store unit (`LB`, `KG`, `OZ`, `G`, `TONNES`); it was always `LB`.
  A store without localization settings uses the defaults (`lbs`, `cm`): weights are read as pounds, as they were sent
  before. A merchant-configured unit always wins.
- **Product values** come from the product's dimensions JSON (`weight`, `width`, `height`, `depth`). Its `weight` is the
  shipping weight; the top-level product weight is used only when the JSON has none. The package is built from the
  FedEx-shipped cart products and their quantities: weights are summed; the store's `factoringDimension` (e.g.
  `product_depth`) is stacked (value x quantity, summed) and the other two sides are the largest product's. FedEx
  `length` is the depth. When any of these products has a missing or zero width, height or depth, no dimensions are sent
  (FedEx rates by weight); nothing is invented.
- **Currency**: the declared value and the customs `unitPrice`/`customsValue` are in the order's selected currency,
  converted once from the store default currency with the store's exchange rates. Without a selected currency, the store
  default currency is used (never an assumed USD). FedEx's own codes are used for amounts where they differ from ISO
  (`GBP` → `UKL`, `JPY` → `JYE`, ...); `preferredCurrency` stays ISO, and FedEx charges returned as `UKL` come back as
  `GBP`. An order currency FedEx does not support falls back to the store default currency (logged).

#### International shipments: product customs data (merchant setup)

FedEx requires customs commodity data to rate an international shipment. It is built from each FedEx-shipped
product (not free-shipping or fixed-cost products) as saved on the product:

| FedEx commodity field | Product field (dashboard) | Required |
|---|---|---|
| `description` | `commodityDescription`, else the product name | Yes |
| `countryOfManufacture` | `countryOfOrigin` (2-letter ISO code, e.g. `US`), else the store's default country (Localization → Country, `countryCode`) | **Yes** |
| `harmonizedCode` | `hsCodes`: the entry for the destination country, else the entry with no country (or `ALL`) | No (used by FedEx for duty estimates only) |
| `quantity`, `unitPrice`, `customsValue`, `weight` | cart quantity, product price and line total (order currency), line weight (`LB` or `KG`) | Yes (from the cart) |

A product's own `countryOfOrigin` always takes precedence; without one, the store's saved default country is used. When
a FedEx-shipped product has no description and no name, or no country while the store has no valid default country, no
international FedEx request is made: checkout shows the zone's other methods, and the log entry "FedEx international
rates need product customs information" lists the product IDs and missing fields. Set them with the product create/update API (`countryOfOrigin`, `commodityDescription`,
`hsCodes: [{country, code}]`).

#### Localization defaults (stores)

Every store has one `localization_settings` row. Missing categories get these defaults, without changing existing ones:
country `US` / United States; physical dimensions `lbs`, `cm`, `.` decimal, `,` thousands, 2 places, `product_depth`;
timezone America/New_York, `n/j/y`, DST on, `n/j/y \ @ g:i A`. New stores get them at provisioning; existing stores
through `php artisan app:migrate-all-tenants` or `php artisan localization-settings:ensure-defaults [--tenant=<stores.id>]`
(both idempotent).

---

### 2.13 Out of Delivery Zone message (new)

One message per store, shown at checkout when the customer's address cannot be shipped to (section 3.3).
Base: `/api/dashboard/shipping-settings` (permission `manage_shipping`).

| Method | Path | Body |
|---|---|---|
| GET | `get-out-of-delivery-zone-message` | |
| PUT | `update-out-of-delivery-zone-message` | `{ "outOfDeliveryZoneMessage": "..." }` (legacy `out_of_delivery_zone_message` accepted) |

Both return:

```json
{ "success": true, "data": { "outOfDeliveryZoneMessage": "Unfortunately one or more items in your cart can't be shipped to your location. Please choose a different delivery address." } }
```

The update adds `"message": "Out of delivery zone message saved successfully."`. The message is trimmed; it is required and
at most 1000 characters (`422` validation errors keyed `outOfDeliveryZoneMessage`). Every store starts with the default
message shown above (new stores at provisioning, existing stores by the tenant migration, which never replaces a saved message).

### 2.14 Country list strategy (new)

Full guide with cURL, Postman, every error response and a frontend example: [shipping-country-state-api.md](shipping-country-state-api.md).

Which countries the storefront shipping address dropdown lists (section 3.7). One value per store, independent of every other
shipping setting. Base: `/api/dashboard/shipping-settings` (permission `manage_shipping`).

| Method | Path | Body |
|---|---|---|
| GET | `country-list` | |
| POST | `country-list` | `{ "countryListStrategy": "DISPLAY_ONLY_SHIPPABLE_COUNTRIES" }` |

| Value | Dashboard label |
|---|---|
| `DISPLAY_ALL_COUNTRIES` (default) | Display all countries |
| `DISPLAY_ONLY_SHIPPABLE_COUNTRIES` | Display only countries when a shipping method is available |

Both return the saved value; the update adds `"message": "Country list strategy saved successfully."`:

```json
{ "success": true, "data": { "countryListStrategy": "DISPLAY_ALL_COUNTRIES" } }
```

A missing or other value returns `422` with the error keyed `countryListStrategy`.

## 3. Checkout: shipping rates

| Context | Route | Headers |
| --- | --- | --- |
| Storefront | `POST` (or `GET`) `/api/web/checkout/get-shipping-rates` | `X-Store-Hash`. Guests also send `X-Session-ID`; logged-in customers send `Authorization: Bearer {customer token}` |
| Dashboard (manual orders) | `POST` (or `GET`) `/api/dashboard/checkout/get-shipping-rates` | Staff token + `X-Store-Hash` |

### 3.1 Request

```json
{
  "destination": { "country_code": "US", "state": "CA", "city": "Los Angeles", "postal_code": "90210" },
  "currency": "USD",
  "couponCode": "SAVE10",
  "products": [
    { "product_id": 168053, "quantity": 1, "price": 2600 },
    { "product_id": 94612, "quantity": 2 }
  ]
}
```

- The snake_case keys above are the established contract. The camelCase spellings (`destination.countryCode`, `destination.postalCode`, `package.totalWeight`, `package.weightUnit`, `package.orderTotal`, `package.itemCount`, `package.packageValue`) are also accepted; when both are sent, the snake_case key wins. Validation errors are always keyed in snake_case (`destination.country_code`).
- `destination.state` should be the **state/province code** (`CA` or `US-CA`), not the full name, for state zones to match.
- `destination.postal_code` is needed for ZIP zones. Without it, ZIP zones don't match and the next level is used.
- **Required address fields depend on the country**, as in BigCommerce checkout (17 December 2026; previously every country needed both):
  - `destination.state` is required only in `US`, `CA`, `AU`, `BR`, `JP` and `MX`.
  - `destination.postal_code` is required in every country that has postal codes. It is not required in the 75 countries without them, such as `HK`, `AE`, `QA` or `SA`; FedEx is then quoted on the country alone.
  - A missing required field returns `422` with `"errorCode": "SHIPPING_DESTINATION_INCOMPLETE"` and errors `destination.state` and/or `destination.postal_code`, before any calculation. The message is unchanged ("There was a problem retrieving your shipping quote. Please enter a valid state/province.").
  - `GET /api/web/shipping/states?country=XX` returns the same rules as `requiresState` and `hasPostalCodes`, so the storefront and dashboard address forms can show or require the right fields ([shipping-country-state-api.md](shipping-country-state-api.md#4-list-the-states-of-a-country)).
  - The cart page estimator of BigCommerce is stricter about the state: it asks for it in every country with a state list there (25 countries, such as `DE`, `IN`, `AE`). The states API returns that as `cartRequiresState`; the cart form enforces it, the API accepts the checkout rule.
- **FedEx address, as BigCommerce sends it** (verified against a BigCommerce store on 17 December 2026; zones are unchanged and still match the US address):
  - US territories entered as a US state (`AS`, `FM`, `GU`, `MH`, `MP`, `PR`, `PW`, `VI`) are quoted by FedEx as their own country, so they get FedEx international services. US + `PR` gives the same FedEx rates as country `PR`.
  - US military addresses (`AA`, `AE`, `AP`, i.e. APO/FPO) get no FedEx rates. The zone's other methods are still offered.
  - US and Canadian shipping addresses send their 2-letter state code to FedEx (the store origin is sent without a state, as before). FedEx checks it against the postal code; on BigCommerce, a state that does not match the ZIP (CA with 10001) shows no FedEx rates and only the other methods.
  - A country without postal codes is quoted with the country alone.
- **Dashboard: `products` is required** (same format as `POST /api/dashboard/orders/order-calculate`): `product_id` (required), `quantity` (required, ≥ 1) and optional `price`, the staff-set selling price in the charge currency (≥ 0). Without `price` the catalog price is used. The package is built on the server exactly as for the storefront cart, order-calculate and order placement: this store's products (another store's product: 422), their weight and dimensions, fixed shipping costs and free-shipping products, plus `couponCode` and the manual discount `sessionToken` for discounted-subtotal methods. `price` moves only price-based conditions (order-total ranges, free-shipping minimums) and the declared value; it never changes a product's weight, dimensions, fixed shipping cost or free shipping. Each listed rate is exactly what order-calculate and order creation charge for that method. A request without `products` (for example a browser-calculated `package`) returns 422 `errors.products`. The storefront endpoint ignores `package` and quotes its cart. The response shape is unchanged.
- **Storefront: optional `products` (multi-address checkout, 23 December 2026).** `[{ "productId": 95157, "quantity": 1 }]` (`product_id` is also accepted) quotes only those cart products, with each quantity capped at what the cart holds. This gives one destination its own rates, the same amount order-calculate charges for that destination. A list in which no product is in the cart returns 422 `"The selected products are not in the cart."`. Without `products` the whole cart is quoted, as before.
- `couponCode` (optional, request only) is the coupon the shopper entered. Methods that evaluate the **discounted subtotal** then see the coupon's item discount in this estimate. An unknown or invalid code is ignored here (the order rejects it later).
- The storefront estimate uses the shopper's **current cart** only: the active draft quote's items when a draft is open, otherwise the normal cart (the same cart the Cart API shows). When a signed-in customer has an active draft with a merchant manual discount, that discount is included in the discounted subtotal, as at order placement.
- The estimate does not know the coupon's location or shipping-method restrictions; the order applies them. A coupon limited to another destination or method can therefore make a discounted-subtotal method quote differently at placement. The order always charges its own re-quote.

### 3.2 Success: `200`

The response is the same on both endpoints (storefront and dashboard): every snake_case key (`method_id`, `total_charge`, `origin.postal_code`, `package.total_weight`, ...) with a camelCase alias appended next to it (`methodId`, `totalCharge`, `postalCode`, `totalWeight`, ...); `shippingCharge`, `handlingFee` and `showHandlingFeeSeparately` are camelCase only. Values are unchanged (`flat_rate`, `FEDEX_GROUND`, `rest_of_world`). The example shows the snake_case keys and the camelCase split.

```json
{
  "status": true,
  "message": "Shipping rates retrieved successfully.",
  "data": {
    "rates": {
      "success": true,
      "zone": { "id": 14, "name": "LA", "type": "zip" },
      "origin": { "postal_code": "91723", "country_code": "US", "state": "CA", "city": "Covina", "postalCode": "91723", "countryCode": "US" },
      "rates": [
        {
          "method_id": 33, "method_type": "flat_rate", "display_name": "LA Courier",
          "currency": "USD", "transit_days": null, "delivery_date": null,
          "service_type": "flat_rate", "is_fedex": false, "total_charge": 8,
          "shippingCharge": 8, "handlingFee": 0, "showHandlingFeeSeparately": false,
          "methodId": 33, "methodType": "flat_rate", "displayName": "LA Courier",
          "transitDays": null, "deliveryDate": null, "serviceType": "flat_rate", "isFedex": false, "totalCharge": 8
        }
      ]
    },
    "package": { "total_weight": 2.5, "weight_unit": "LB", "item_count": 2, "totalWeight": 2.5, "weightUnit": "LB", "itemCount": 2 }
  }
}
```

`totalCharge` is the amount checkout charges for the rate, and the amount order calculation and placement charge. It includes fixed product shipping charges and the selected zone or method handling fee (section 3.4). It is always split as `shippingCharge + handlingFee = totalCharge`:

- `handlingFee`: the handling fee actually applied (fixed, or a percentage of the method's charge), 0 when none applies.
- `shippingCharge`: everything else. For **Ship by weight or order total** it is the **cost of the matching range, or the default shipping cost when no range matches** (plus any fixed product shipping charges).
- `showHandlingFeeSeparately` only says how to display them: `true` = show `shippingCharge` and `handlingFee` as two lines; `false` = show `totalCharge` as one shipping line.

The detailed internal breakdown is stored with the order (section 3.6).

**Ship by weight or order total** (`flat_rate_weight`, "Estimated Freight Cost") (changed):
- **By Order Total** (`chargeShippingBy: by_order_total`): the value is the order subtotal, after merchandise discounts (coupon item discount, manual discount) when `useDiscountedSubtotal` is on, else before them. The subtotal is in the store's default currency, as configured ranges are, whatever the checkout currency.
- **By Weight** (`by_weight`): the value is the total weight of the products the method charges for (not free-shipping or fixed-cost products; a missing weight counts as 0), in the store's weight unit (Localization → Physical Dimensions: kg, lbs, …). A dashboard package that names another unit is converted to the store unit for range matching. Weights are compared at 2 decimals. `useDiscountedSubtotal` does not apply.
- The value selects **one** range: `from` ≤ value ≤ `upTo`, both inclusive (before: `upTo` exclusive). Ranges are tried in ascending `from`, so a value equal to one range's `upTo` and the next one's `from` belongs to the lower range. The charge is **that range's `cost` only** (before: `defaultShippingCost` + the range cost).
- When no range matches (below or above every range, in a gap between ranges, or no ranges at all), the charge is `defaultShippingCost`: a fixed amount, or with `rateDisplayType: percentage` that percentage of the order subtotal: in By Order Total the subtotal chosen by `useDiscountedSubtotal`; in By Weight the regular subtotal (never a percentage of the weight). Without a default cost the method is not offered.
- The handling fee is added once per rate like every other method (`none`, `single`, `per_method`; a percentage fee is a percentage of the freight charge, excluding fixed product shipping).

Example (By Order Total, ranges 1,000–5,000 → $10, 5,001–10,000 → $20, default 5%): subtotal 5,000 → $10; 5,001 → $20; 20,500 (above every range) → 5% = $1,025; 8,000 with ranges 1,000–5,000 only → 5% = $400. With a fixed $3 single zone fee: `shippingCharge` 10, `handlingFee` 3, `totalCharge` 13.

`data.rates.zone.type` is `zip` | `state` | `country` | `rest_of_world`. FedEx rates also carry `serviceName`, `deliveryDay`, `surcharges` and `rateType`. For a display-only currency, rates also carry `chargeTotal` and `chargeCurrency`, and `data.rates.isDisplayOnlyCurrency` is `true` (these three keys were camelCase in the established contract too).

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
    "package": { "total_weight": 2.5, "weight_unit": "LB", "item_count": 2 }
  }
}
```

| `errorCode` | Meaning | Suggested UI |
| --- | --- | --- |
| `NO_SHIPPING_ZONE` | No enabled zone covers the address | "We don't ship to this address." |
| `SHIPPING_NOT_AVAILABLE` | The matching zone has no active methods (blocked area) | "We don't ship to this area." |
| `NO_ELIGIBLE_RATES` | The zone has methods but none apply to this order (e.g. free shipping minimum not met, weight range not matched, FedEx unavailable) | "No shipping options for this order. Try changing your cart or address." |

**Out of Delivery Zone (new).** When the address cannot be shipped to, the store's Out of Delivery Zone message (section 2.13)
replaces `message`, and the response adds `"outOfDeliveryZone": true` and `"outOfDeliveryZoneMessage"` (the same text).
This happens for `NO_SHIPPING_ZONE`, and for `SHIPPING_NOT_AVAILABLE` / `NO_ELIGIBLE_RATES` when the matched zone is the
Rest of the World zone (`data.rates.zone.type` = `rest_of_world`). `errorCode`, `data` and the HTTP status are unchanged.
Other failures (a country, state or ZIP zone with nothing eligible) keep their own message and have no `outOfDeliveryZone` key.
Show `outOfDeliveryZoneMessage` when `outOfDeliveryZone` is `true`.

Other existing errors are unchanged:

- `422` "Cart is empty.", "X-Session-ID header required for guest users.", or validation errors (`{"status": false, "message": "Validation failed.", "errors": {"destination.country_code": [...]}}`).
- `422` `{"status": false, "message": ..., "data": {"rates": []}}` when a cart line's product is not one of this store's products.
- `400` store not resolved.
- `500` unexpected failure.

### 3.4 How a rate is calculated

Every flow (checkout rates, saving the cart rate, order calculate, order placement, express checkout, multi-destination orders, dashboard orders) builds the package from **this store's products** and calls the same `ShippingRateService`. Amounts sent by the client (`total_charge` / `totalCharge`, `shippingCost`, handling fees) are never used for the charge.

Product settings (Products API `freeShipping`, `fixedShippingCost`):

| Product | Effect |
| --- | --- |
| `freeShipping: true` | Ships free: adds no weight, item count or charge to any method. Its price still counts in the order subtotal. |
| `fixedShippingCost > 0` | Charged `fixedShippingCost x quantity` (the `fixedProductCharge`) on every charging method, except a free-shipping method without `excludeFixedShippingProducts` (the whole cart ships free) and the no-charge methods (`custom_label`, `pickup_in_store`). The method itself does not charge for it (no weight or item count). Its price always counts in the order subtotal. |
| Other products | Charged by the method. |

Precedence per product: `freeShipping: true` first (any fixed cost is ignored), then `fixedShippingCost > 0`, then the method.

If every product is free-shipping or fixed-cost, no method calculates anything and FedEx is not called. The zone then returns **one** rate, in the usual rate shape:
- when the products' fixed costs are charged: `method_type: "fixed_shipping"`, `display_name: "Fixed shipping"` (changed: before, `"Fixed Shipping"`, or the Free Shipping method's own name and type when that method excludes fixed-cost products). The shipping charge is the sum of `fixedShippingCost x quantity`, plus the zone's handling fee (new): `shippingCharge` = the fixed total, `handlingFee` = the fee, `total_charge`/`totalCharge` = both, `showHandlingFeeSeparately` as configured. The fee follows the zone's mode: `single` uses the zone fee, `per_method` the carrying method's own fee (a Free Shipping method's own fee too), `none` none. A fixed fee applies once per rate; a percentage fee is 0, because fixed product shipping is never a percentage base (as on every other rate);
- when a qualifying Free Shipping method waives them (no `excludeFixedShippingProducts`): that method's rate, under its own `display_name` and `method_type`, `shippingCharge: 0`, plus the zone handling fee (changed: before, no fee);
- when every product ships free: `display_name: "Free Shipping"`, `shippingCharge: 0`, plus the zone handling fee (changed: before, no fee).

That rate carries no method charge. Its `method_id` and `service_type` are those of the carrying method: the zone's Free Shipping method whose minimum the order meets, else the zone's first offering method (for a FedEx method, `serviceType: "fedex_realtime"`). Select it like any other rate (cart save-rate and order placement match `method_id` + `service_type`). Pickup in Store and Ship on my own are still listed as separate choices.

Example: a $50 fixed-cost product, a US zone with Free Shipping (excluding fixed-cost products) and a fixed $10 zone handling fee shown separately:

```json
{ "method_type": "fixed_shipping", "display_name": "Fixed shipping", "service_type": "free_shipping", "currency": "USD",
  "total_charge": 60, "totalCharge": 60, "shippingCharge": 50, "handlingFee": 10, "showHandlingFeeSeparately": true }
```

In a mixed cart, fixed-cost and free-shipping products are left out of the FedEx request (weight, and declared value when enabled). The fixed total is added to every FedEx service and every charging static method. No separate "Fixed Shipping" rate is returned.

A Free Shipping method with `excludeFixedShippingProducts` charges only that fixed total in a mixed cart. Its rate is therefore returned as `method_type: "fixed_shipping"`, `display_name: "Fixed shipping"` (changed: before, the method's own `free_shipping` type and name), keeping the method's `method_id` and `service_type: "free_shipping"` for selection. Without a fixed-cost product in the cart, or when the method waives fixed costs, it stays a free rate under its own name. Every rate carries the zone handling fee once, including Free Shipping and Fixed shipping rates.

Example: a $25 fixed-cost product and a regular product, US zone with Free Shipping (excluding fixed-cost products), FedEx, and a fixed $10 single zone fee shown separately:

| Rate | `shippingCharge` | `handlingFee` | `totalCharge` |
| --- | ---: | ---: | ---: |
| Fixed shipping (`method_id` of the Free Shipping method, `service_type: "free_shipping"`) | 25 | 10 | 35 |
| FedEx Ground | 49.77 | 10 | 59.77 |
| FedEx Express | 93.24 | 10 | 103.24 |

```json
{ "method_id": 8, "method_type": "fixed_shipping", "display_name": "Fixed shipping", "service_type": "free_shipping", "currency": "USD",
  "shippingCharge": 25, "handlingFee": 10, "total_charge": 35, "totalCharge": 35, "showHandlingFeeSeparately": true }
```

With only regular products, the same Free Shipping rate is `free_shipping` / its own name with `shippingCharge: 0`, `handlingFee: 10`, `totalCharge: 10`.

Method settings:

| Setting | Effect |
| --- | --- |
| `freeShippingMinOrder` | Free shipping is offered only when the order subtotal (see below) reaches it: the threshold is inclusive (a subtotal equal to the minimum qualifies). |
| `flatRateType` | `per_order`: charged once; `per_item`: multiplied by the number of method-charged items. |
| `chargeShippingBy` + `ranges` | Range matched on the method-charged weight in the store's weight unit (`by_weight`) or the order subtotal (`by_order_total`). A range matches `from <= value <= upTo` (both inclusive; touching ranges: the lower one). Only that range's cost is charged. Stored ranges without a numeric `upTo`/`cost`, with negative values, or with `upTo < from`, are ignored. |
| `defaultShippingCost` + `rateDisplayType` | Used only when no range matches (or there are no ranges): a fixed amount, or with `rateDisplayType: "percentage"` that percentage of the order subtotal (By Weight: the regular subtotal). Without it the method is not offered when no range matches. |
| `useDiscountedSubtotal` | The order subtotal used above is after the merchandise discount (coupon item discount and manual discount; never a shipping discount). For Ship by weight or order total it applies to By Order Total only. |
| `excludeFixedShippingProducts` | Free-shipping methods only: fixed-shipping-cost products are excluded from free shipping and still pay their fixed cost. Their prices still count toward `freeShippingMinOrder`. Without it, the free method ships the whole cart free. Requests may also send it as `excludeFixedShippingProductsFromFreeShipping`; responses keep `excludeFixedShippingProducts`. |

`custom_label` ("ship on my own") is always `0`, with no fixed product charge or handling fee. `pickup_in_store` is offered only when active; its base shipping and fixed-product charges are zero, and its own `handlingFeeAmount` (fixed only) is the pickup charge when the zone handling mode is not `none`. The order subtotal is never added to any rate.

Zone handling fee (zone settings):

| `handlingFeeType` | `handlingFeeAmountType: fixed` | `handlingFeeAmountType: percentage` |
| --- | --- | --- |
| `none` | no fee | no fee |
| `single` | the amount, on every eligible method | that % of each method's own shipping charge |
| `per_method` | each method's own `handlingFeeAmount` | each method's own percentage of its shipping charge |

`none` disables every handling fee in the zone, including fixed, percentage and Pickup method amounts. `single` uses the zone amount and does not add method amounts. `per_method` uses the selected method fee and does not stack the zone amount. Existing shared `per_method` fees are copied to eligible methods by the tenant migration. Fees apply once per shipment (once per destination for multi-address orders). Free Shipping rates receive the fee like every other rate (changed: before, free-shipping methods never received one); a percentage fee on a free rate is 0, since its method charge is 0. Ship on My Own never receives a handling fee. Pickup uses only its own fixed amount when zone handling is enabled. A missing or zero amount adds nothing.

The checkout rate response retains legacy `total_charge` (the final combined amount) and adds camelCase `shippingCharge`, `handlingFee`, and `showHandlingFeeSeparately`. When separate display is enabled, `shippingCharge + handlingFee = total_charge`; when disabled, `shippingCharge = total_charge` and `handlingFee = 0`. The final payable amount is identical either way. `order-calculate.matchedRate` returns the same fields; placed-order snapshots retain their existing internal breakdown.

Currency: configured amounts (method, fixed product, fixed handling fee) are in the store's default currency and are converted to the checkout currency; FedEx rates come in the checkout currency. A conversion failure returns `SHIPPING_CURRENCY_CONVERSION_FAILED` with no rates. Amounts are rounded to the rate currency's `decimalPlaces` (configured amounts to the default currency's first), and the parts always add up to `total_charge`. For a display-only currency, `total_charge`, `shippingCharge` and `handlingFee` are all shown in the display currency at its `decimalPlaces`; `chargeTotal` stays in the charge currency.

### 3.5 Saving the selected rate (storefront cart)

`POST /api/web/cart/add/shipping-by-rate` (customer token or `X-Session-ID`, plus `X-Store-Hash`). The server re-quotes the selected method for the current cart and stores **its** total.

```json
{
  "countryCode": "US", "state": "CA", "city": "Los Angeles", "zip": "90210",
  "rate": { "methodId": 33, "serviceType": "flat_rate", "currency": "PKR" },
  "couponCode": "SAVE10"
}
```

| Field | Notes |
| --- | --- |
| `countryCode` | Required, ISO-2. Older clients may send only `country` as an ISO-2 code. |
| `methodId` or `rate.methodId` | Required: the rate's `methodId`. Legacy `method_id` / `rate.method_id` accepted. Another store's method is rejected (422). |
| `serviceType` / `rate.serviceType` | Needed for FedEx (several services per method). Legacy `service_type` accepted. |
| `methodType`, `totalCharge` | Accepted for compatibility but ignored: the charge is the server quote. |
| `currency` or `rate.currency` | The currency the rates were requested in (3.1), ISO 4217. Send the rate's `currency` back. When both are sent they must match (422 otherwise). Without it, the store default currency is used. |
| `couponCode` | Optional, as in 3.1. |

The whole rate object from 3.2 may be sent as `rate`. Response `201` (existing Cart API keys, unchanged):

```json
{
  "status": true,
  "message": "Shipping rate saved successfully.",
  "data": {
    "id": 296, "storeId": 4, "cartIds": [10, 11], "method_id": 33,
    "country": "US", "state": "CA", "city": "Los Angeles", "zip": "90210",
    "rate": {
      "method_id": 13, "service_type": "FEDEX_GROUND", "method_type": "fedex_realtime",
      "total_charge": 5300.47, "currency": "PKR", "chargeTotal": 19.14, "chargeCurrency": "USD"
    }
  }
}
```

The saved rate is quoted exactly like the rates list (3.2), in the selected currency:

| Key | Meaning |
| --- | --- |
| `total_charge` | Amount in `currency`, the one the shopper selected and saw (stored with that currency's `decimalPlaces`, up to 6). |
| `currency` | The selected / display currency. |
| `chargeTotal` | The quoted amount in `chargeCurrency`. |
| `chargeCurrency` | The currency the order is charged in: the store default for a display-only currency, otherwise the same as `currency`. |

The submitted amount is never used. Order calculate and order placement re-quote by `methodId` in the order's currency, so the saved amount is never converted a second time; a draft order's shipping cost is updated with the amount in the store default currency. Rates saved before this change have no `currency`, `chargeTotal` or `chargeCurrency` keys.

`GET /api/web/cart/get/shipping-by-rate` returns the same `data`. `rate.total_charge` is the full charge (handling fee included). Errors: `422` (validation, unavailable method or FedEx service, currency mismatch, conversion failure) and `404` "Cart not found.".

### 3.6 Order placement

Order calculation and order placement (`/web/orders/order-calculate`, `/web/orders/place-order`, dashboard order creation) re-quote shipping through the same service with the order's own products, coupon and manual discount. Send the selected rate's `methodId` as `method_id` (or `methodId`) and its `serviceType` as `service_type` (or `serviceType`). The rate must be one of those returned for the **same destination**. Multi-address orders send `methodId` / `serviceType` / `destination` per destination; each destination is quoted as its own shipment and the merchandise discount is split across them by subtotal. The charged shipping is the rate's `total_charge`. The order-calculate response returns the matched rate as `matchedRate` in the same shape as the checkout rates (section 3.2), without the breakdown.

What the order keeps (historical record):

| Record | Content |
| --- | --- |
| `orders.shipping_cost` | The charged shipping (`total_charge`, handling fee included), in the order currency. |
| `billing_information.shipping_data` | Snapshot of the matched rate when placed (stored only; order API responses still return the label string): `display_name`, `label`, `data`, `method_id`, `method_type`, `service_type`, `currency`, `total_charge`, `shipping_charge`, `handling_fee`, `show_handling_fee_separately`, `breakdown` (`method_charge`, `fixed_product_charge`, `handling_fee`) and `quoted_at`. Multi-address orders keep each destination's full rate on that destination's billing record. Dashboard orders with a custom amount (no server rate matched) keep only the label keys. |

The snapshot is written once, at placement. Later changes to shipping settings, product shipping fields or FedEx rates do not change it, and no order path recalculates shipping from current settings; only an explicit dashboard edit of the shipping amount changes `shipping_cost`. Order API responses are unchanged: `billingInformation.shippingData` is still the display label string.

FedEx currency: FedEx is asked for rates in the order currency. When the FedEx account does not accept it (`CURRENCY.TYPE.INVALID`, for example a USD-only US account and a GBP order), the quote is repeated once in the currency FedEx names (declared and customs values too) and the rates are converted once to the order currency with the store's exchange rates; the account currency is remembered (`FEDEX_ACCOUNT_CURRENCY_TTL`, default one day) so later quotes ask in it directly. The store must have that currency (with an exchange rate) in its currencies; otherwise no FedEx rate is listed and the error log names the currency to add. Responses are unchanged: rates are in the selected currency.

Dashboard order creation: when a method is selected and the server quotes it, the server quote is charged, including a free (0) quote. The `shippingMethod.cost` sent by the dashboard is used only when no server rate matches (custom shipping). Explicit dashboard options: `shippingMethod: {"method": "custom", "name": "...", "cost": 250}` charges that cost without quoting any method (saved as `shippingMethod: "custom"`, `shippingData`: the name), and `shippingMethod: {"method": "none"}` places the order without shipping (`shippingMethod: "none"`, `shippingData: "No Shipping Method"`). See `FRONTEND-ORDER-PAYMENT-INTEGRATION.md`.

### 3.7 Country and state dropdowns (new)

Full guide with cURL, Postman, every error response and a frontend example: [shipping-country-state-api.md](shipping-country-state-api.md).

Public, with the `X-Store-Hash` header. Every `label` and `value` comes from the npm package `country-state-city`.

**`GET /api/web/shipping/countries`**: the countries of the store's country list strategy (section 2.14), in the package's order.

```json
{ "success": true, "message": "Shipping countries retrieved successfully.", "data": [ { "label": "Canada", "value": "CA" }, { "label": "United States", "value": "US" } ] }
```

With `DISPLAY_ONLY_SHIPPABLE_COUNTRIES`, a country is listed when at least one **enabled** zone covering it (country, state or ZIP
zone) has at least one **enabled** method. An enabled FedEx method counts only while the store's FedEx account is connected. An
enabled Rest of World zone with such a method lists every country. With nothing to ship, `data` is `[]`. Order conditions (minimum
subtotal, weight ranges) are not checked here, so `get-shipping-rates` can still answer that nothing is available.

**`GET /api/web/shipping/states?country=US`**: the states/provinces of one country, whatever the store's strategy.

```json
{ "success": true, "message": "States retrieved successfully.", "data": [ { "label": "California", "value": "CA" }, { "label": "Texas", "value": "TX" } ] }
```

- A country without states returns `"data": []`. Show a free-text state/province field then: `get-shipping-rates` still requires a non-empty `destination.state`.
- A missing, malformed or unknown country returns `422` `{"success": false, "message": "Validation failed.", "errors": {"country": [...]}}`.

Flow: load the countries, load the states each time the country changes, then send the two `value`s as `destination.country_code`
and `destination.state` to `get-shipping-rates` as before.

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
        country_code: address.countryCode,
        state: address.stateCode,          // code, e.g. "CA"
        city: address.city,
        postal_code: address.postalCode,
      },
      currency: selectedCurrency,
    }),
  });
  const body = await r.json();

  if (!body.status) {
    // NO_SHIPPING_ZONE | SHIPPING_NOT_AVAILABLE | NO_ELIGIBLE_RATES, or a cart/validation error
    return { rates: [], error: body.message, errorCode: body.errorCode ?? null };
  }
  // Each rate: { method_id, method_type, display_name, total_charge, currency, service_type, is_fedex, ... }
  return { rates: body.data.rates.rates, zone: body.data.rates.zone, error: null };
}
```

Re-request rates whenever the country, state or postcode changes. A different postcode can move the address into another zone, with different methods.

---

## 5. Compatibility notes

- **Tenant schema migration:** `database/migrations/tenant/2026_12_04_000001_add_method_handling_fee_fields.php` adds method-owned handling-fee columns and copies legacy shared `per_method` fee values to eligible methods. It does not modify central tables. Existing zones keep working:
  - `countries: ["*"]` is read as Rest of World.
  - A zone with `states` is read as a state zone.
  - `zone_type: "zip_range"` with `zip_ranges` is read as a ZIP zone.
- **Existing response keys:** dashboard shipping responses use camelCase. Checkout rates preserve established snake_case response fields (section 3.2) and add camelCase `shippingCharge`, `handlingFee`, and `showHandlingFeeSeparately` fields. Requests accept both spellings. Existing snake_case response fields remain available.
- **Not changed:** database columns, stored enum values, endpoints, and the Orders and Cart API **responses** (`/web/orders/*`, `/web/cart/*shipping-by-rate`). Those still use their existing keys. The cart save-rate request also accepts the camelCase rate keys (section 3.5).
- **Shipping settings now affect the charge** (section 3.4): zone and method handling fees, free-shipping eligibility, and fixed product shipping are authoritative. Existing `total_charge` remains the final amount; checkout rates add camelCase split fields for optional separate display.
- **Shipping rule corrections:** percentage fees use the method's own charge, excluding fixed product shipping; free-shipping methods never received handling fees (superseded: Free Shipping and Fixed shipping rates now carry the zone or method fee like every other rate); `none` suppresses all zone and method handling fees, while Pickup has its own fixed fee under other zone modes.
- **Ship by weight or order total (Estimated Freight Cost) corrections:** a matching range now charges its own `cost` only (before: `defaultShippingCost` + the range cost); the default applies only when no range matches. `upTo` is now inclusive (before: "up to, but not including"); where ranges touch, the shared value belongs to the lower range. Saving ranges rejects `upTo < from` and overlapping ranges (422). By Weight ignores `useDiscountedSubtotal` (a percentage default uses the regular subtotal), and a package weight in another unit is converted to the store's weight unit. Dashboard: label the range limits as inclusive ("From" / "Up to") and the weight unit from Localization → Physical Dimensions; existing ranges need no migration.
- **Validation errors:** dashboard endpoints key them by the camelCase field (`zoneType`, `zipCodes`, `displayName`, `ranges.0.upTo`, `addressLine1`, …) even when legacy snake_case keys were sent. Checkout rates key them in snake_case (`destination.country_code`).
- **Checkout when no shipping is available:** now HTTP 422 with `status: false` and `errorCode`, instead of HTTP 200 with `status: true` and `data.rates.success: false`. Success responses also gained `data.rates.zone.type`.
- **Matching:**
  - ZIP zones now actually match on the destination `postalCode`. Before, postcodes were ignored.
  - A state zone no longer matches an address that has no state. Such an address falls to the country or Rest of World zone.
  - Disabled zones and zones without methods behave as described in section 1.2.
- **Deleting a zone also deletes its methods.** Before, they were left behind as orphaned rows.
- **One FedEx account per store** (tenant migration `2026_12_12_000002_create_fedex_accounts_table.php`): creates `fedex_accounts` in each tenant database (never in the central database), makes the zone credential columns of `fedex_configurations` nullable, removes the existing per-zone FedEx credentials (they are not carried over) and gives every store of the tenant an empty, disconnected account. Zone settings and each method's `isActive` are kept; no FedEx rate is requested until new credentials are saved and verified. Running it again changes nothing. FedEx endpoints and response shapes are unchanged (section 2.12).
- **FedEx disconnect clears credentials** (tenant migration `2026_12_12_000004_make_fedex_accounts_api_base_url_nullable.php`): `fedex_accounts.api_base_url` accepts NULL so a disconnect can clear it.
- **Out of Delivery Zone message** (tenant migration `2026_12_12_000003_create_shipping_settings_table.php`): creates `shipping_settings` in each tenant database with the default message for its stores; new stores get it at provisioning. A saved message is never replaced.
- **Country list strategy** (tenant migration `2026_12_15_000001_add_country_list_strategy_to_shipping_settings_table.php`): adds `shipping_settings.country_list_strategy`, `DISPLAY_ALL_COUNTRIES` for every store without a value. A saved choice is never replaced. The country and state endpoints (section 3.7) need Node and the production npm packages (`npm ci --omit=dev`) on the server; set `NODE_BINARY` when `node` is not on the web server's PATH.
