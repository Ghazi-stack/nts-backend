# Shipping Country and State APIs: Frontend Guide

These APIs fill the **Country** and **State/Province** dropdowns of the storefront shipping address, and let the merchant choose which countries are offered.

| # | API | Method and path | Used by | Token | `X-Store-Hash` |
| --- | --- | --- | --- | --- | --- |
| 1 | [Get country list setting](#1-get-the-country-list-setting) | `GET /api/dashboard/shipping-settings/country-list` | Dashboard only | Required (staff) | Required |
| 2 | [Save country list setting](#2-save-the-country-list-setting) | `POST /api/dashboard/shipping-settings/country-list` | Dashboard only | Required (staff) | Required |
| 3 | [List countries](#3-list-the-countries) | `GET /api/web/shipping/countries` | Storefront | Not needed | Required |
| 4 | [List states](#4-list-the-states-of-a-country) | `GET /api/web/shipping/states?country=US` | Storefront | Not needed | Required |

APIs 1 and 2 read and save a **setting**. They do not return countries. The countries come from API 3.

The responses below were captured from the running code. Related guide: [shipping-module-frontend-integration.md](shipping-module-frontend-integration.md).

> **Deployment status (15 December 2026)**
>
> | APIs | Status |
> | --- | --- |
> | 1 and 2, dashboard (`/country-list`) | **Not deployed.** These paths exist only in a local working copy. Production returns `404` for them until they are released. |
> | 3 and 4, storefront | **Deployed** to production (release `c83ba990`). Their live responses have not been tested yet, so call them once before relying on them. |
>
> Update or remove this note after the release.

**Contents**

- [Before you start](#before-you-start)
- [Dashboard APIs](#dashboard-apis)
- [Storefront APIs](#storefront-apis)
- [Storefront workflow](#storefront-workflow)
- [Frontend example](#frontend-example)
- [Errors shared by all four APIs](#errors-shared-by-all-four-apis)
- [Postman collection](#postman-collection)

---

## Before you start

The examples use these placeholders:

| Placeholder | Meaning |
| --- | --- |
| `https://api.example.com` | Your API host |
| `store-abc123def456` | The store's hash: `store-` followed by 12 lowercase letters or digits |
| `YOUR_STAFF_TOKEN` | The Bearer token of a signed-in dashboard user |

**Input goes in different places.** The `GET` APIs take no body: API 4 reads `country` from the **query string**. Only API 2 takes a **JSON body**.

**Error envelopes differ.** Some errors have `success: false`, one has `status: false`, and some have only `message`. Use the **HTTP status** to detect a failure, then show `message`.

---

## Dashboard APIs

Both require a signed-in staff user with access to the store. The store owner always has access. Other staff need the **Manage Shipping** permission (`manage_shipping`). A customer token is rejected.

### The setting: `countryListStrategy`

| Value | Suggested label | Storefront country dropdown |
| --- | --- | --- |
| `DISPLAY_ALL_COUNTRIES` (default) | Display all countries | Every country |
| `DISPLAY_ONLY_SHIPPABLE_COUNTRIES` | Display only countries when a shipping method is available | Only countries the store can ship to ([rules](#how-the-setting-changes-the-list)) |

### 1. Get the country list setting

Returns the store's saved setting, or `DISPLAY_ALL_COUNTRIES` when nothing is saved.

```
GET https://api.example.com/api/dashboard/shipping-settings/country-list
```

| Header | Required | Value |
| --- | --- | --- |
| `Authorization` | Yes | `Bearer YOUR_STAFF_TOKEN` |
| `X-Store-Hash` | Yes | The store's hash |
| `Accept` | Recommended | `application/json` |

Query parameters: none. Request body: none.

**cURL**

```bash
curl "https://api.example.com/api/dashboard/shipping-settings/country-list" \
  -H "Accept: application/json" \
  -H "Authorization: Bearer YOUR_STAFF_TOKEN" \
  -H "X-Store-Hash: store-abc123def456"
```

**Postman:** method `GET`; URL `{{base_url}}/api/dashboard/shipping-settings/country-list`; Authorization tab: Bearer Token `{{auth_token}}`; Headers tab: `X-Store-Hash` = `{{store_hash}}`.

**Success: `200 OK`** (there is no `message` on this response)

```json
{
  "success": true,
  "data": {
    "countryListStrategy": "DISPLAY_ALL_COUNTRIES"
  }
}
```

**Errors:** see [dashboard access errors](#dashboard-access-errors) and [shared errors](#errors-shared-by-all-four-apis).

**Integration notes**

- Call it when the shipping settings page opens, and preselect the matching radio button.
- You always get one of the two values, never `null`.

### 2. Save the country list setting

Saves the setting for the current store. No other shipping setting changes.

```
POST https://api.example.com/api/dashboard/shipping-settings/country-list
```

| Header | Required | Value |
| --- | --- | --- |
| `Authorization` | Yes | `Bearer YOUR_STAFF_TOKEN` |
| `X-Store-Hash` | Yes | The store's hash |
| `Content-Type` | Yes | `application/json` |
| `Accept` | Recommended | `application/json` |

Query parameters: none.

**JSON body**

| Field | Type | Required | Allowed values |
| --- | --- | --- | --- |
| `countryListStrategy` | string | Yes | `DISPLAY_ALL_COUNTRIES` or `DISPLAY_ONLY_SHIPPABLE_COUNTRIES` (exact, uppercase) |

```json
{
  "countryListStrategy": "DISPLAY_ONLY_SHIPPABLE_COUNTRIES"
}
```

The key `country_list_strategy` is also accepted, like the older keys of the other shipping endpoints. Use `countryListStrategy` in new code.

**cURL**

```bash
curl -X POST "https://api.example.com/api/dashboard/shipping-settings/country-list" \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -H "Authorization: Bearer YOUR_STAFF_TOKEN" \
  -H "X-Store-Hash: store-abc123def456" \
  -d '{"countryListStrategy":"DISPLAY_ONLY_SHIPPABLE_COUNTRIES"}'
```

**Postman:** method `POST`; URL `{{base_url}}/api/dashboard/shipping-settings/country-list`; Authorization tab: Bearer Token `{{auth_token}}`; Headers tab: `X-Store-Hash` = `{{store_hash}}`; Body tab: raw, JSON, with the body above.

**Success: `200 OK`**

```json
{
  "success": true,
  "message": "Country list strategy saved successfully.",
  "data": {
    "countryListStrategy": "DISPLAY_ONLY_SHIPPABLE_COUNTRIES"
  }
}
```

**Validation errors: `422`** (these have no `success` key)

Missing, `null` or empty value:

```json
{
  "message": "The country list strategy field is required.",
  "errors": {
    "countryListStrategy": ["The country list strategy field is required."]
  }
}
```

Any other string, including lowercase:

```json
{
  "message": "The selected country list strategy is invalid.",
  "errors": {
    "countryListStrategy": ["The selected country list strategy is invalid."]
  }
}
```

Not a string (number, array):

```json
{
  "message": "The country list strategy field must be a string. (and 1 more error)",
  "errors": {
    "countryListStrategy": [
      "The country list strategy field must be a string.",
      "The selected country list strategy is invalid."
    ]
  }
}
```

**Other errors:** see [dashboard access errors](#dashboard-access-errors) and [shared errors](#errors-shared-by-all-four-apis).

**Integration notes**

- Use `POST`. `PUT` and `PATCH` return `405`.
- After a success, take the value from `data.countryListStrategy`.
- The storefront uses the new value on its next request for the countries.

### Dashboard access errors

These apply to APIs 1 and 2.

| Status | When | Body |
| --- | --- | --- |
| `401` | Token missing or invalid | `{"message":"Unauthenticated."}` |
| `403` | Staff user without Manage Shipping | `{"status":false,"message":"You do not have permission to access this resource."}` |
| `403` | Staff user is inactive for this store | `{"success":false,"message":"Your account is inactive for this store."}` |
| `403` | User does not belong to this store | `{"success":false,"message":"You do not have access to this store."}` |
| `403` | Customer token used | `{"success":false,"message":"Unauthorized dashboard access."}` |

The store hash is checked before the token, so a wrong `X-Store-Hash` returns `400` or `404` even when the token is also missing.

---

## Storefront APIs

Both are public: guests and signed-in customers call them the same way, without `Authorization` or `X-Session-ID`. Each option has the same two fields:

| Field | Type | Meaning |
| --- | --- | --- |
| `label` | string | Name to show in the dropdown |
| `value` | string | Code to store and submit |

### 3. List the countries

Returns the country dropdown options for the store. The backend applies the merchant's setting, so the request and the response structure are the same for both settings.

```
GET https://api.example.com/api/web/shipping/countries
```

| Header | Required | Value |
| --- | --- | --- |
| `X-Store-Hash` | Yes | The store's hash |
| `Accept` | Recommended | `application/json` |

Query parameters: none. Request body: none.

**cURL**

```bash
curl "https://api.example.com/api/web/shipping/countries" \
  -H "Accept: application/json" \
  -H "X-Store-Hash: store-abc123def456"
```

**Postman:** method `GET`; URL `{{base_url}}/api/web/shipping/countries`; Authorization tab: No Auth; Headers tab: `X-Store-Hash` = `{{store_hash}}`.

**Success: `200 OK`**

Complete response for a store with `DISPLAY_ONLY_SHIPPABLE_COUNTRIES` that ships to three countries:

```json
{
  "success": true,
  "message": "Shipping countries retrieved successfully.",
  "data": [
    { "label": "Pakistan", "value": "PK" },
    { "label": "United Kingdom", "value": "GB" },
    { "label": "United States", "value": "US" }
  ]
}
```

With `DISPLAY_ALL_COUNTRIES`, `data` has all 250 countries. The first three are:

```json
{
  "success": true,
  "message": "Shipping countries retrieved successfully.",
  "data": [
    { "label": "Afghanistan", "value": "AF" },
    { "label": "Aland Islands", "value": "AX" },
    { "label": "Albania", "value": "AL" }
  ]
}
```

With `DISPLAY_ONLY_SHIPPABLE_COUNTRIES` and nothing the store can ship to, the request still succeeds:

```json
{
  "success": true,
  "message": "Shipping countries retrieved successfully.",
  "data": []
}
```

**Error: `500`** (the country data could not be read on the server)

```json
{
  "success": false,
  "message": "Shipping countries could not be retrieved."
}
```

**Other errors:** see [shared errors](#errors-shared-by-all-four-apis).

**Integration notes**

- `value` is the two-letter ISO country code.
- The list is mostly alphabetical, but a few entries are out of order (Kosovo, Curaçao and Sint Maarten come last). Sort by `label` if you need strict order.
- If `data` is empty, show that the store does not currently ship anywhere instead of an empty dropdown.
- Do not keep your own copy of the list: it changes when the merchant changes zones, methods or this setting.

### 4. List the states of a country

Returns the states or provinces of one country. It does not depend on the merchant's setting and does not check whether the store ships to the country.

```
GET https://api.example.com/api/web/shipping/states?country=US
```

| Header | Required | Value |
| --- | --- | --- |
| `X-Store-Hash` | Yes | The store's hash |
| `Accept` | Recommended | `application/json` |

**Query parameters**

| Parameter | Type | Required | Rules |
| --- | --- | --- | --- |
| `country` | string | Yes | Two-letter ISO code: the `value` from API 3. Lowercase is accepted. Must be a known country. |

Request body: none.

**cURL**

```bash
curl "https://api.example.com/api/web/shipping/states?country=US" \
  -H "Accept: application/json" \
  -H "X-Store-Hash: store-abc123def456"
```

**Postman:** method `GET`; URL `{{base_url}}/api/web/shipping/states`; Params tab: `country` = `US`; Authorization tab: No Auth; Headers tab: `X-Store-Hash` = `{{store_hash}}`.

**Success: `200 OK`**

Complete response for `?country=PK`:

```json
{
  "success": true,
  "message": "States retrieved successfully.",
  "data": [
    { "label": "Azad Kashmir", "value": "JK" },
    { "label": "Balochistan", "value": "BA" },
    { "label": "Federally Administered Tribal Areas", "value": "TA" },
    { "label": "Gilgit-Baltistan", "value": "GB" },
    { "label": "Islamabad Capital Territory", "value": "IS" },
    { "label": "Khyber Pakhtunkhwa", "value": "KP" },
    { "label": "Punjab", "value": "PB" },
    { "label": "Sindh", "value": "SD" }
  ]
}
```

For `?country=US`, `data` has 66 entries. The first three are:

```json
{
  "success": true,
  "message": "States retrieved successfully.",
  "data": [
    { "label": "Alabama", "value": "AL" },
    { "label": "Alaska", "value": "AK" },
    { "label": "American Samoa", "value": "AS" }
  ]
}
```

A country without states, such as `?country=PR` (Puerto Rico), is a success with an empty list:

```json
{
  "success": true,
  "message": "States retrieved successfully.",
  "data": []
}
```

**Validation errors: `422`**

Missing or empty `country`:

```json
{
  "success": false,
  "message": "Validation failed.",
  "errors": { "country": ["The country field is required."] }
}
```

Not two letters, such as `?country=USA`:

```json
{
  "success": false,
  "message": "Validation failed.",
  "errors": { "country": ["The country must be a 2-letter ISO country code."] }
}
```

Two letters, but not a known country, such as `?country=ZZ`:

```json
{
  "success": false,
  "message": "Validation failed.",
  "errors": { "country": ["The selected country is invalid."] }
}
```

**Error: `500`** (the state data could not be read on the server)

```json
{
  "success": false,
  "message": "States could not be retrieved."
}
```

**Other errors:** see [shared errors](#errors-shared-by-all-four-apis).

**Integration notes**

- Submit `value` exactly as received. Most are 2 or 3 characters, but a few are longer, such as `UM-81` (Baker Island) in the US list or `CDMX` in the Mexico list.
- State codes are unique only within a country. `GB` is Gilgit-Baltistan in Pakistan and also the country code of the United Kingdom, so always store the country with the state.
- The US list includes territories such as Guam. The UK list has 247 entries that mix countries, counties and councils, so use a searchable dropdown.

---

## Storefront workflow

1. **Load the countries** with `GET /api/web/shipping/countries` when the address form opens.
2. **Fill the country dropdown**: show `label`, use `value` as the option value.
3. **When the shopper selects a country**, clear the state and shipping rates, then call `GET /api/web/shipping/states?country={value}`.
4. **Fill the state dropdown** with the returned `label` and `value`.
5. **If `data` is empty**, replace the dropdown with a required text field. About 50 countries and territories have no states here, and the shipping-rates API still requires a state.
6. **Request shipping rates** with both codes once country, state and postal code are filled.

### Submit to `get-shipping-rates`

This existing API has not changed.

```
POST https://api.example.com/api/web/checkout/get-shipping-rates
```

Guests send `X-Session-ID`. Signed-in customers send `Authorization: Bearer {customer token}` instead.

```bash
curl -X POST "https://api.example.com/api/web/checkout/get-shipping-rates" \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -H "X-Store-Hash: store-abc123def456" \
  -H "X-Session-ID: YOUR_SESSION_ID" \
  -d '{"destination":{"country_code":"US","state":"CA","city":"Los Angeles","postal_code":"90210"},"currency":"USD"}'
```

| From | Send as |
| --- | --- |
| Country `value` | `destination.country_code` |
| State `value`, or the typed text when the country has no states | `destination.state` |

Without a state, it returns `422`:

```json
{
  "status": false,
  "message": "There was a problem retrieving your shipping quote. Please enter a valid state/province.",
  "errorCode": "SHIPPING_DESTINATION_INCOMPLETE",
  "errors": {
    "destination.state": [
      "There was a problem retrieving your shipping quote. Please enter a valid state/province."
    ]
  }
}
```

For its full request, success response and "no shipping available" errors, see [section 3 of the shipping guide](shipping-module-frontend-integration.md#3-checkout-shipping-rates).

### How the setting changes the list

**`DISPLAY_ALL_COUNTRIES`**: every country is listed, including those the store does not ship to. The shopper finds out after entering the address, from `get-shipping-rates`.

**`DISPLAY_ONLY_SHIPPABLE_COUNTRIES`**: a country is listed when at least one **enabled zone** that covers it has at least one **enabled shipping method**.

| Zone | Methods | Result |
| --- | --- | --- |
| Enabled zone for US and GB | At least one enabled | US and GB are listed |
| Enabled zone for CA | All disabled, or none | CA is not listed because of this zone |
| Disabled zone for DE | Any | DE is not listed because of this zone |
| Enabled state or ZIP zone in the US | At least one enabled | US is listed |
| Enabled Rest of World zone | At least one enabled | Every country is listed |
| Disabled Rest of World zone, or one without enabled methods | Any | Ignored |

- One matching zone is enough, and a country is never listed twice.
- An enabled FedEx method counts only while the store's FedEx account is connected.

**A listed country does not guarantee a rate.** The list does not know the full address or the cart. `get-shipping-rates` can still answer that nothing is available, for example when only one state is covered or a free-shipping minimum is not met. Always handle that answer.

---

## Frontend example

```ts
type Option = { label: string; value: string };

const API = 'https://api.example.com/api';
const STORE_HASH = 'store-abc123def456';

async function getOptions(path: string, signal?: AbortSignal): Promise<Option[]> {
  const response = await fetch(`${API}/web/shipping/${path}`, {
    headers: { Accept: 'application/json', 'X-Store-Hash': STORE_HASH },
    signal,
  });
  const body = await response.json();
  if (!response.ok) {
    throw new Error(body.errors?.country?.[0] ?? body.message);
  }
  return body.data;
}

export const getCountries = () => getOptions('countries');

export const getStates = (country: string, signal?: AbortSignal) =>
  getOptions(`states?${new URLSearchParams({ country })}`, signal);
```

React form using both calls:

```tsx
import { useEffect, useState } from 'react';

export function CountryStateFields({ onChange }: {
  onChange: (destination: { country_code: string; state: string }) => void;
}) {
  const [countries, setCountries] = useState<Option[]>([]);
  const [states, setStates] = useState<Option[] | null>(null); // null: not loaded
  const [country, setCountry] = useState('');
  const [state, setState] = useState('');
  const [error, setError] = useState('');

  useEffect(() => {
    getCountries().then(setCountries).catch((e) => setError(e.message));
  }, []);

  useEffect(() => {
    setStates(null);
    setState('');
    setError('');
    if (!country) return;

    // Cancels the previous request, so a slow answer never fills the wrong country.
    const controller = new AbortController();
    getStates(country, controller.signal)
      .then(setStates)
      .catch((e) => { if (e.name !== 'AbortError') setError(e.message); });
    return () => controller.abort();
  }, [country]);

  useEffect(() => onChange({ country_code: country, state: state.trim() }), [country, state]);

  return (
    <>
      <select value={country} onChange={(e) => setCountry(e.target.value)} required>
        <option value="">Select a country</option>
        {countries.map((c) => <option key={c.value} value={c.value}>{c.label}</option>)}
      </select>

      {states?.length === 0 ? (
        <input value={state} onChange={(e) => setState(e.target.value)} placeholder="State / Province" required />
      ) : (
        <select value={state} onChange={(e) => setState(e.target.value)} disabled={!states} required>
          <option value="">Select a state</option>
          {states?.map((s) => <option key={s.value} value={s.value}>{s.label}</option>)}
        </select>
      )}

      {error && <p role="alert">{error}</p>}
    </>
  );
}
```

Pass the result to `get-shipping-rates` as `destination`, together with `city` and `postal_code`.

Dashboard setting:

```ts
type Strategy = 'DISPLAY_ALL_COUNTRIES' | 'DISPLAY_ONLY_SHIPPABLE_COUNTRIES';

async function countryListSetting(token: string, value?: Strategy): Promise<Strategy> {
  const response = await fetch(`${API}/dashboard/shipping-settings/country-list`, {
    method: value ? 'POST' : 'GET',
    headers: {
      Accept: 'application/json',
      'Content-Type': 'application/json',
      Authorization: `Bearer ${token}`,
      'X-Store-Hash': STORE_HASH,
    },
    body: value ? JSON.stringify({ countryListStrategy: value }) : undefined,
  });
  const body = await response.json();
  if (!response.ok) throw new Error(body.message);
  return body.data.countryListStrategy;
}

export const getCountryListSetting = (token: string) => countryListSetting(token);
export const saveCountryListSetting = (token: string, value: Strategy) => countryListSetting(token, value);
```

---

## Errors shared by all four APIs

| Status | When | Body |
| --- | --- | --- |
| `400` | `X-Store-Hash` missing | `{"success":false,"message":"The store-hash header is required."}` |
| `400` | `X-Store-Hash` has the wrong format | `{"success":false,"message":"The store-hash format is invalid."}` |
| `404` | No store has this hash | `{"success":false,"message":"Store not found."}` |
| `405` | Wrong HTTP method | `{"message":"The POST method is not supported for route api/web/shipping/countries. Supported methods: GET, HEAD."}` |
| `429` | More than 600 requests a minute | `{"message":"Too Many Attempts."}` |
| `503` | The store is not active, or its database is unavailable | `{"success":false,"message":"Tenant database is not available."}` |

The message of a `405` names the method and route that were used. A `429` also has a `Retry-After` header, in seconds.

---

## Postman collection

Save this as a `.json` file and import it into Postman, then set the three collection variables.

```json
{
  "info": {
    "name": "Shipping Country and State APIs",
    "schema": "https://schema.getpostman.com/json/collection/v2.1.0/collection.json"
  },
  "variable": [
    { "key": "base_url", "value": "https://api.example.com" },
    { "key": "store_hash", "value": "store-abc123def456" },
    { "key": "auth_token", "value": "" }
  ],
  "item": [
    {
      "name": "Dashboard",
      "auth": { "type": "bearer", "bearer": [{ "key": "token", "value": "{{auth_token}}", "type": "string" }] },
      "item": [
        {
          "name": "1. Get country list setting",
          "request": {
            "method": "GET",
            "header": [
              { "key": "Accept", "value": "application/json" },
              { "key": "X-Store-Hash", "value": "{{store_hash}}" }
            ],
            "url": "{{base_url}}/api/dashboard/shipping-settings/country-list"
          }
        },
        {
          "name": "2. Save country list setting",
          "request": {
            "method": "POST",
            "header": [
              { "key": "Accept", "value": "application/json" },
              { "key": "Content-Type", "value": "application/json" },
              { "key": "X-Store-Hash", "value": "{{store_hash}}" }
            ],
            "body": {
              "mode": "raw",
              "raw": "{\n  \"countryListStrategy\": \"DISPLAY_ONLY_SHIPPABLE_COUNTRIES\"\n}",
              "options": { "raw": { "language": "json" } }
            },
            "url": "{{base_url}}/api/dashboard/shipping-settings/country-list"
          }
        }
      ]
    },
    {
      "name": "Storefront",
      "auth": { "type": "noauth" },
      "item": [
        {
          "name": "3. List countries",
          "request": {
            "method": "GET",
            "header": [
              { "key": "Accept", "value": "application/json" },
              { "key": "X-Store-Hash", "value": "{{store_hash}}" }
            ],
            "url": "{{base_url}}/api/web/shipping/countries"
          }
        },
        {
          "name": "4. List states",
          "request": {
            "method": "GET",
            "header": [
              { "key": "Accept", "value": "application/json" },
              { "key": "X-Store-Hash", "value": "{{store_hash}}" }
            ],
            "url": {
              "raw": "{{base_url}}/api/web/shipping/states?country=US",
              "host": ["{{base_url}}"],
              "path": ["api", "web", "shipping", "states"],
              "query": [{ "key": "country", "value": "US" }]
            }
          }
        }
      ]
    }
  ]
}
```
