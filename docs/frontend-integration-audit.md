# Frontend integration audit: FedEx currency and shipping handling fee

**Audience:** dashboard and storefront frontend developers.
**Scope:** two backend changes:
- A: FedEx currency handling;
- B: handling fee fields in order responses.

**Basis:** the backend implementation in this repository. The frontend source code is not in this workspace, so each item below describes what the frontend must do against the API contract. Before closing a task, confirm against the actual components that they behave as described.

## Summary

| # | Area | Change needed? | Priority |
|---|---|---|---|
| 1 | Dashboard shipping rates (`get-shipping-rates`) | No change to requests or responses | None |
| 2 | Storefront shipping rates (`get-shipping-rates`) | No change to requests or responses | None |
| 3 | Shipping method selection and checkout totals | Only if the frontend converts or adds amounts itself (see 3) | Mandatory only in that case |
| 4 | Dashboard `order-calculate` | No | None |
| 5 | Existing-customer and new-customer order creation | No payload change | None |
| 6 | Storefront `place-order` | No payload change | None |
| 7 | Order list, order detail and customer search displays | New fields available for a separate handling-fee line | **Optional** (recommended) |
| 8 | Shipping, handling fee and total presentation | Never add `handlingFee` to the total | **Mandatory** wherever the new fields are used |
| 9 | FedEx currency display | No; never convert FedEx amounts in the browser | **Mandatory** only if the frontend converts today |

**Mandatory:**
- Do not add `handlingFee` to any total.
- Do not convert shipping amounts again.

Both apply only if the frontend does either today, or starts using the new fields. Nothing breaks if the frontend is left unchanged.

**Optional:** show the handling fee as its own line on order screens when `showHandlingFeeSeparately` is `true`.

---

## A. FedEx currency handling

### What changed on the backend
- FedEx is asked for rates in the order (selected) currency, as before.
- If the FedEx account rejects that currency (`CURRENCY.TYPE.INVALID`), the backend repeats the quote once in a currency FedEx says the account accepts. For example, a US account accepts USD while the store sells in GBP. The retry happens only if the store has that currency, with an exchange rate, in its currency settings.
- The FedEx amounts are converted once, server side, to the selected currency using the store's exchange rates.
- The accepted currency is remembered per FedEx account and origin country (`FEDEX_ACCOUNT_CURRENCY_TTL`, default one day).
- The dashboard and storefront rate endpoints use the same logic. For the same cart, destination and currency they return identical rates.

### 1. Dashboard shipping rates: `GET` / `POST /api/dashboard/checkout/get-shipping-rates`
- **Existing behaviour:** the request sends `destination`, `currency` and `products`. The response lists rates under `data.rates.rates[]`, each with `total_charge` / `totalCharge` and `currency` (= the selected currency).
- **New behaviour:** none in the contract. FedEx rates now appear for stores whose currency the FedEx account does not accept. Before, those stores got no FedEx rates at all.
- **Fields:** unchanged. `total_charge` is already in the selected currency.
- **Frontend change:** **none required.**
- **Compatibility:** fully compatible.

### 2. Storefront shipping rates: `GET` / `POST /api/web/checkout/get-shipping-rates`
Same as item 1. **No change required.**

### 9. FedEx currency display
- **Rule:** every rate's `total_charge` / `totalCharge`, `shippingCharge` and `handlingFee` is already in `rate.currency`, which is the currency the shopper or staff selected. Show these amounts as returned.
- **Mandatory, but only if applicable:** if any frontend code assumes FedEx rates are in USD, or converts rate amounts with an exchange rate, remove that conversion. Otherwise the amount is converted twice.
- **Display-only currencies:** unchanged. When the selected currency is display-only, each rate also has `chargeTotal` and `chargeCurrency` (the amount actually charged), and `data.rates.isDisplayOnlyCurrency` is `true`.
- **FedEx unavailable:** if the store has no exchange rate for any currency the FedEx account accepts, no FedEx rate is listed. The other methods are still returned. This is not a new response shape. Configure the missing currency in the store's currency settings; the error log names it.

---

## B. Handling fee in order responses

### What changed on the backend
- The handling fee was already part of each shipping rate, and it was already saved with the order (`billing_information.shipping_data`) and included in `orders.shipping_cost`.
- Order responses now also return:

| Field | Type | Meaning |
|---|---|---|
| `shippingCharge` | number \| null | Shipping without the handling fee. |
| `handlingFee` | number \| null | The handling fee saved with the order's rate. It's `0` when there was none, or when the order has no saved fee (older orders, custom shipping, shipping edited later). |
| `showHandlingFeeSeparately` | boolean | The zone setting at the time the order was placed (`false` when there is no fee). |

- **Invariant:** `shippingCharge + handlingFee = shippingCost`. `shippingCost` is unchanged and still includes the fee.
- **Order total:** `totalAmount` is unchanged and already includes the fee exactly once.
- **Where the new fields appear:** every response built by `OrderResource`:

| Endpoint | Where |
|---|---|
| `GET /api/dashboard/orders/list-orders` | `data[]` |
| `GET /api/dashboard/orders/show-order/{id}` | order detail |
| `POST /api/dashboard/orders/existing-customer` | `data` |
| `POST /api/dashboard/orders/new-customer` | `data[]` |
| `GET /api/dashboard/customers/get-customers` | `data[].currentOrders[]` and `data[].pastOrders[]` |
| Storefront order responses (my orders, order detail) | `StorefrontOrderResource`, same three fields |

- **Data types:**
  - `shippingCost` is returned as a string, rounded to the order currency's configured decimal places (for example `"13.75"`; it was `"13.750000"` before).
  - `shippingCharge` and `handlingFee` are JSON numbers.
  - Parse both before doing any arithmetic or comparison.

### 3. Shipping method selection and checkout calculations
- **Existing behaviour:** rates already carried `total_charge` (fee included), plus `shippingCharge`, `handlingFee` and `showHandlingFeeSeparately`. These are unchanged.
- **Frontend change:** **none required.**
- **Rules to confirm in the checkout and dashboard order screens:**
  - Send only `methodId` and `serviceType` to the backend. Never send a shipping amount, and never send a handling fee.
  - When `showHandlingFeeSeparately` is `true`, the selected rate can be shown as two lines: `shippingCharge` and `handlingFee`. Their sum is `total_charge`.
  - When it is `false`, show `total_charge` as one shipping line, as before.
  - **Mandatory:** do not add `handlingFee` to `total_charge`. It is already included.

### 4. Dashboard `order-calculate` (`POST /api/dashboard/orders/order-calculate`)
- **Existing behaviour:**
  - `data.shippingCost` is the shipping charged, fee included.
  - `data.matchedRate` contains `shippingCharge`, `handlingFee` and `showHandlingFeeSeparately`.
  - `data.amount` is the total in minor units, fee included once.
- **Frontend change:** **none.** The response is unchanged. Use `data.amount` as the order `amount` as before.

### 5. Existing-customer and new-customer order creation
- **Payload:** unchanged. The backend re-quotes the selected method and saves the rate with its fee. A fee sent from the browser is never used.
- **Response:** `data` (existing customer) or `data[]` (new customer) now also includes the three fields.
- **Frontend change:** **none required.** You can optionally show the split on the confirmation screen.

### 6. Storefront `place-order` (`POST /api/web/orders/place-order`)
- **Payload:** unchanged.
- **Response:** unchanged. The storefront order endpoints return the new fields when the order is read.
- **Frontend change:** **none required.**

### 7. Order list, order detail and customer search displays
- **Existing behaviour:** a single shipping amount, from `shippingCost`.
- **New behaviour (optional, recommended):**
  - If `showHandlingFeeSeparately === true`: show "Shipping" = `shippingCharge` and "Handling fee" = `handlingFee`.
  - Otherwise: show "Shipping" = `shippingCost`, exactly as today.
- **Compatibility:**
  - Older orders and custom-shipping orders return `handlingFee: 0` and `showHandlingFeeSeparately: false`, so they keep the combined display automatically.
  - If a frontend build ignores the new fields, nothing changes.

### 8. Shipping, handling fee and total presentation (mandatory rules)
1. **Total:** show `totalAmount` as returned. Never compute `totalAmount + handlingFee`, and never compute `shippingCost + handlingFee`.
2. **Separate lines:** only when `showHandlingFeeSeparately` is `true`. The two lines are `shippingCharge` and `handlingFee`, and they replace the single shipping line; they are not shown in addition to it.
3. **No conversion:** amounts are in the order currency (`currencyCode` / `currencySymbol`). Do not apply exchange rates to them.
4. **Types:** `shippingCost` is a string; convert it with `Number(...)` before formatting.

```ts
type OrderShipping = {
  shippingCost: string | number | null;      // fee included, as before
  shippingCharge: number | null;             // new
  handlingFee: number | null;                // new
  showHandlingFeeSeparately: boolean;        // new
};

function shippingLines(order: OrderShipping) {
  const total = Number(order.shippingCost ?? 0);
  if (order.showHandlingFeeSeparately && (order.handlingFee ?? 0) > 0) {
    return [
      { label: 'Shipping', amount: order.shippingCharge ?? total - (order.handlingFee ?? 0) },
      { label: 'Handling fee', amount: order.handlingFee ?? 0 },
    ];
  }
  return [{ label: 'Shipping', amount: total }];
}
// The order total is order.totalAmount; never add handlingFee to it.
```

### Example: order response excerpt
Flat rate 12.50 with a 10% zone handling fee, shown separately:

```json
{
  "shippingCost": "13.75",
  "shippingCharge": 12.5,
  "handlingFee": 1.25,
  "showHandlingFeeSeparately": true,
  "totalAmount": "89.36"
}
```

The same order with "show separately" off:

```json
{
  "shippingCost": "13.75",
  "shippingCharge": 12.5,
  "handlingFee": 1.25,
  "showHandlingFeeSeparately": false,
  "totalAmount": "89.36"
}
```

Here the fee is still reported, but the frontend shows the single combined shipping line.

---

## Not verified

- **Frontend code:** the dashboard and storefront source is not in this workspace. The items above can't be matched to specific component files. Check every place that:
  - converts shipping amounts;
  - adds amounts to build a total;
  - assumes FedEx rates are in USD.
- **Live FedEx account behaviour:** verified with a simulated FedEx account that accepts only USD, using FedEx's `CURRENCY.TYPE.INVALID` / `CURRENCY_CODE_LIST` answer. A real account must return the same error format for the automatic retry to happen.

## Related earlier contract (still in effect)

`get-shipping-rates` on the dashboard requires `products[]` (`product_id`, `quantity`, optional `price`). See `FRONTEND-ORDER-PAYMENT-INTEGRATION.md` and `shipping-module-frontend-integration.md`.
