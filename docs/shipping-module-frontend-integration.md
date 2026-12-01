# Shipping Module: Frontend Integration (Zones, Methods, Checkout Rates)

Backend: Laravel 11, multi-tenant (one tenant database per store, store resolved by `X-Store-Hash`).
Functional reference: BigCommerce Shipping Zones / Shipping Methods.

This document describes the endpoints exactly as implemented in `routes/api.php`,
`ShippingZoneController`, `ShippingMethodController` and `CheckoutShippingController`.

---

## 1. Concepts

### 1.1 Zone types

| API `zoneType` | Stored `zone_type` | Response `matchType` | Covers |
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

For a shipping address (`country_code`, `state`, `postal_code`), the backend:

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
4. Lower `sort_order` wins.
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

Responses keep the existing snake_case fields unchanged and add camelCase fields.

```json
{
  "id": 12,
  "store_id": 10,
  "name": "California",
  "zone_type": "state",
  "countries": ["US"],
  "states": ["CA", "NV"],
  "zip_ranges": null,
  "is_active": true,
  "sort_order": 0,
  "created_at": "2026-12-01T10:00:00.000000Z",
  "updated_at": "2026-12-01T10:00:00.000000Z",
  "shipping_methods": [ { "id": 31, "display_name": "California Standard", "method_type": "flat_rate", "is_active": true, "...": "..." } ],

  "matchType": "state",
  "isRestOfWorld": false,
  "isActive": true,
  "locations": [
    { "countryCode": "US", "stateCode": "CA", "zip": null, "zipFrom": null, "zipTo": null },
    { "countryCode": "US", "stateCode": "NV", "zip": null, "zipFrom": null, "zipTo": null }
  ],
  "methodsCount": 1,
  "activeMethodsCount": 1,
  "blocksShipping": false
}
```

- `shipping_methods` is included where the endpoint loads methods (list, show, create, update).
- `methodsCount`, `activeMethodsCount` and `blocksShipping` are present only when `shipping_methods` is present.
- `blocksShipping` is `true` when the zone is enabled and has no active methods, so addresses in it cannot be shipped to. Show a warning badge in the UI.
- `zip_ranges` holds strings (exact codes or patterns) and/or `{"from", "to"}` objects.

### 2.2 Request fields (create/update)

camelCase is the documented contract. The legacy snake_case keys are still accepted.

| Field | Legacy alias | Type | Notes |
| --- | --- | --- | --- |
| `name` | | string ≤255 | Required on create |
| `zoneType` | `zone_type`, `type` | `country` \| `state` \| `zip` \| `zip_range` \| `rest_of_world` \| `global` | Optional on create. If omitted, it is inferred: `"*"` in countries → rest_of_world; zipCodes → zip; states → state; otherwise country |
| `countries` | | string[] | ISO 3166-1 alpha-2, case-insensitive, duplicates removed. Country zone: 1 or more. State/ZIP zone: exactly 1. Ignored for rest_of_world |
| `states` | | string[] | State zone only. ISO 3166-2 subdivision code (up to 3 letters/digits): `"CA"` or `"US-CA"`. Stored without the country prefix |
| `zipCodes` | `zip_ranges`, `zipRanges`, `postcodes` | (string \| {from,to})[] | ZIP zone only, up to 1000 entries. Strings: letters, digits, `-`, `*`, `?`, at most 12 characters, spaces removed. Ranges: same length, `from` ≤ `to`, no wildcards |
| `isActive` | `is_active`, `enabled` | boolean | Default `true` |
| `sortOrder` | `sort_order` | integer ≥0 | List order and same-level tie-break |

When the type changes, fields that don't apply to the new type are cleared. For example, changing a ZIP zone to a country zone sets `zip_ranges` to `null`.

### 2.3 List zones

`GET /api/dashboard/shipping-zones/get-zones`

Optional query parameters: `status=enabled|disabled`, `type=country|state|zip|rest_of_world`.

```json
{ "success": true, "data": [ { "...zone object..." } ] }
```

The list is sorted by `sort_order`, then `id`. Each zone includes `shipping_methods`, each with its `fedex_configuration`.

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
{ "success": true, "message": "Shipping zone created successfully.", "data": { "...zone object...", "shipping_methods": [] } }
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
{ "success": true, "message": "Shipping zone disabled.", "data": { "id": 12, "is_active": false, "isActive": false } }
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

### 2.10 Shipping methods (existing; unchanged)

Methods belong to one zone (`shipping_zone_id`). Configure them per zone:

| Method | Endpoint |
| --- | --- |
| GET | `/api/dashboard/shipping-methods/get-methods/{zoneId}` |
| GET | `/api/dashboard/shipping-methods/get-method/{id}` |
| POST | `/api/dashboard/shipping-methods/add-method/{zoneId}` |
| PUT | `/api/dashboard/shipping-methods/update-method/{id}` |
| DELETE | `/api/dashboard/shipping-methods/delete-method/{id}` |
| PATCH | `/api/dashboard/shipping-methods/toggle-method/{id}` |

The `add-method` body is unchanged (snake_case):

```json
{ "method_type": "flat_rate", "display_name": "Standard", "flat_rate_amount": 7.5, "flat_rate_type": "per_order" }
```

`method_type` is one of: `free_shipping`, `flat_rate`, `flat_rate_weight`, `fedex_realtime`, `custom_label`.

FedEx credentials are per method: `/api/dashboard/fedex-config/...`.

---

## 3. Checkout: shipping rates

| Context | Route | Headers |
| --- | --- | --- |
| Storefront | `POST` (or `GET`) `/api/web/checkout/get-shipping-rates` | `X-Store-Hash`. Guests also send `X-Session-ID`; logged-in customers send `Authorization: Bearer {customer token}` |
| Dashboard (manual orders) | `POST` (or `GET`) `/api/dashboard/checkout/get-shipping-rates` | Staff token + `X-Store-Hash` |

### 3.1 Request (unchanged)

```json
{
  "destination": { "country_code": "US", "state": "CA", "city": "Los Angeles", "postal_code": "90210" },
  "currency": "USD",
  "package": { "total_weight": 2.5, "weight_unit": "LB", "order_total": 80, "item_count": 2 }
}
```

- `destination.state` should be the **state/province code** (`CA` or `US-CA`), not the full name, for state zones to match.
- `destination.postal_code` is needed for ZIP zones (and for FedEx). Without it, ZIP zones don't match and the next level is used.
- `package` is used by the dashboard only. The storefront computes the package from the cart.

### 3.2 Success: `200`

```json
{
  "status": true,
  "message": "Shipping rates retrieved successfully.",
  "data": {
    "rates": {
      "success": true,
      "zone": { "id": 14, "name": "LA", "type": "zip" },
      "origin": { "postal_code": "91723", "country_code": "US", "state": "CA", "city": "Covina" },
      "rates": [
        {
          "method_id": 33, "method_type": "flat_rate", "display_name": "LA Courier",
          "total_charge": 3, "currency": "USD", "transit_days": null, "delivery_date": null,
          "service_type": "flat_rate", "is_fedex": false
        }
      ]
    },
    "package": { "total_weight": 2.5, "weight_unit": "LB", "item_count": 2 }
  }
}
```

`data.rates.zone.type` is new: `zip` | `state` | `country` | `rest_of_world`.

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

Other existing errors are unchanged:

- `422` "Cart is empty.", "X-Session-ID header required for guest users.", or validation errors.
- `400` store not resolved.
- `500` unexpected failure.

### 3.4 Order placement

Order calculation and order placement (`/web/orders/order-calculate`, `/web/orders/place-order`, dashboard order creation) recalculate shipping through the same `ShippingRateService`. The `method_id` (and `service_type` for FedEx) sent with the order must be one of the rates returned for the **same destination**. Keep sending `method_id` and `service_type` from the selected rate.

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
- **Zone responses:** existing snake_case keys are unchanged. camelCase keys were added.
- **Zone validation errors:** now keyed by the camelCase field (`zoneType`, `zipCodes`, …) even when legacy snake_case keys were sent.
- **Checkout when no shipping is available:** now HTTP 422 with `status: false` and `errorCode`, instead of HTTP 200 with `status: true` and `data.rates.success: false`. Success responses are unchanged apart from the added `data.rates.zone.type`.
- **Matching:**
  - ZIP zones now actually match on `postal_code`. Before, postcodes were ignored.
  - A state zone no longer matches an address that has no state. Such an address falls to the country or Rest of World zone.
  - Disabled zones and zones without methods behave as described in section 1.2.
- **Deleting a zone also deletes its methods.** Before, they were left behind as orphaned rows.
