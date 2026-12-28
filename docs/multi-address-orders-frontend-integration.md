# Multi-address orders (consignments): frontend integration

ISSUE-000209 / ISSUE-000210. Applies to the storefront checkout and to the dashboard **Add order** screen.

## What changed

**Before:** a checkout or a dashboard order that shipped to 2 addresses created **2 orders**, with 2 order numbers and 2 emails.

**Now (same as BigCommerce):**

- There is **one order**, with one order number, one total, one payment and one confirmation email.
- Inside the order, every shipping address is a **consignment**. Each consignment has its own address, shipping method, shipping cost and items.
- Shipments are created **per consignment**: one address can be shipped while the other is still waiting.

Single-address orders behave exactly as before. Every new key below is **additive**: no existing key was removed or renamed.

> **Rollout note:** the new behaviour starts once the tenant migration `2026_12_18_000001_create_order_consignments_table` has run on a store. Until then, that store keeps the old behaviour (one order per address). The frontend works the same way in both cases as long as it reads `orderNumbers` as an array.

---

## 1. Storefront checkout

### 1.0 Shipping options per destination: `POST /api/web/checkout/get-shipping-rates`

Each destination has its own shipping rates, quoted only for that destination's items (as in BigCommerce). Send that destination's products in the new optional `products` field:

```json
{
  "destination": { "country_code": "US", "state": "CA", "postal_code": "90001", "city": "aba" },
  "currency": "USD",
  "products": [ { "productId": 95157, "quantity": 1 }, { "productId": 95287, "quantity": 1 } ]
}
```

- `productId` may also be sent as `product_id`.
- Only cart products are quoted. A quantity is never more than the cart holds.
- If none of the products is in the cart, the response is 422 `"The selected products are not in the cart."`.
- Without `products`, the whole cart is quoted. This is the single-address checkout, unchanged.
- Show the destination card's price from this response, or from `order-calculate` `matchedRate[i]`. Both return the same amount for that destination.

### 1.1 `POST /api/web/orders/order-calculate`

**No request change.** Send the same `isMultiAddress: true` + `destinations[]` payload as today. `data.amount` is still the one charge for every destination.

### 1.2 `POST /api/web/orders/place-order`

**No request change.** Same `isMultiAddress: true` and `destinations[]` (each with `firstName`, `lastName`, `addressLine1`, `city`, `state`, `zip`, `country`, `products[]`, `methodId`, `serviceType` and `destination`).

**Response change:** `orderNumbers` now has **one** element for a multi-address checkout.

```json
{ "status": true, "orderNumbers": ["1001"] }
```

**Frontend:**

- Keep reading `orderNumbers` as an array; do not assume it has more than one element.
- Redirect to the confirmation page with `orderNumbers[0]`.
- If the page showed "Your orders #1001, #1002", it now shows one order.

### 1.3 Order confirmation page: `GET /api/web/orders/order-detail`

New keys inside `data`:

| Key | Type | Meaning |
|---|---|---|
| `isMultiAddress` | bool | `true` when the order ships to several addresses |
| `consignments` | array | One element per shipping address; `[]` for normal orders |
| `products[].consignmentId` | int\|null | The consignment the product line ships in |

Each element of `consignments[]`:

```json
{
  "id": 12,
  "sequence": 1,
  "isShipped": false,
  "shipments": [],
  "shippingAddress": {
    "firstName": "Ada", "lastName": "Lovelace", "companyName": null,
    "email": "ada@example.test", "phone": null,
    "addressLine1": "1 Ada Street", "addressLine2": null,
    "city": "London", "state": "LDN", "zip": "N1", "country": "GB"
  },
  "shippingMethod": "Ground",
  "shippingProvider": "flat_rate",
  "shippingMethodId": 1,
  "serviceType": "GROUND",
  "shippingCost": 5,
  "displayShippingCost": 5,
  "itemCount": 1,
  "subtotal": 25,
  "displaySubtotal": 25,
  "items": [
    { "orderItemId": 55, "productId": 7, "name": "Widget", "sku": "W-1",
      "quantity": 1, "price": 25, "total": 25 }
  ]
}
```

**Screen (as BigCommerce):** when `isMultiAddress` is true, show one block per consignment, titled "Shipping address 1 of 2" (use `sequence` and `consignments.length`). Each block shows the address, the shipping method and cost, and its items. The order totals at the bottom stay as they are today, for the whole order.

### 1.4 My account → order details: `POST /api/web/orders/order-details`

- Adds `isMultiAddress` and `consignments` (same shape as 1.3).
- For a multi-address order, `shippingDestinations` is now built from the consignments. Each element has `consignmentId`, `sequence`, `address`, `products[]` (`productId`, `quantity`, `price`), `shippingMethod` and `shippingCost`.
- `GET /api/web/orders/my-orders-list` is unchanged: one row per order.

### 1.5 Order email

The order email now lists every shipping address ("Shipping Address 1 of 2" and so on), with its method, cost and items. No frontend work is needed.

---

## 2. Dashboard: Add order

Endpoints:

- `POST /api/dashboard/orders/existing-customer`
- `POST /api/dashboard/orders/new-customer`
- `POST /api/dashboard/orders/order-calculate`

### 2.1 Request: `shippingDestinations[]`

A multi-address order is sent when `shippingDestinations` has **2 or more** elements. Each element needs an `address` object and a non-empty `products` array. If either is missing, the request is treated as a normal single-address order, as before.

```json
{
  "customerId": 3,
  "selectedCurrency": { "id": 1, "exchangeRate": 1 },
  "products": [ { "product_id": 7, "quantity": 2 } ],
  "billingInformation": { "...": "unchanged" },
  "paymentMethod": { "...": "unchanged" },
  "shippingDestinations": [
    {
      "address": {
        "firstName": "Ada", "lastName": "Lovelace", "companyName": null,
        "email": "ada@example.test", "phone": null,
        "addressLine1": "1 Ada Street", "addressLine2": null,
        "city": "Los Angeles", "state": "CA", "zip": "90001", "country": "US"
      },
      "products": [ { "productId": 7, "quantity": 2, "price": 25 } ],
      "methodId": 41,
      "serviceType": "GROUND",
      "destination": { "countryCode": "US", "state": "CA", "postalCode": "90001" }
    },
    {
      "address": { "firstName": "Byron", "lastName": "Lovelace", "addressLine1": "2 Byron Road",
                   "city": "Austin", "state": "TX", "zip": "73301", "country": "US" },
      "products": [ { "productId": 9, "quantity": 1 } ],
      "shippingMethod": { "method": "custom", "name": "Courier", "cost": 7.5 }
    }
  ]
}
```

**Rules:**

- **Products:**
  - `products[].productId` (or `product_id`) must be a product of this store.
  - `quantity` must be 1 or more.
  - `price` is optional; it is the staff-set price, as today.
- **The destinations' products are the order's products.** The top-level `products` are ignored for a multi-address order, but keep sending them, because they are still validated.
- **Shipping per destination.** Use one of:
  - `methodId` + `serviceType` + `destination`: a quoted rate, the same as the "Fetch shipping quotes" result for that address.
  - `shippingMethod: { "method": "custom", "name": "...", "cost": 7.5 }`: a custom cost.
  - `shippingMethod: { "method": "none" }`: no shipping (cost 0).
- **If any destination has its own shipping, every destination must have one.** Otherwise you get 422 `"Destination 2: Choose a shipping method."`. Drafts (`isDraft: true`) may leave a destination without shipping; it is saved at cost 0.
- **If no destination has its own shipping,** the top-level shipping (`method_id`/`shippingMethod`, as today) is charged once, on the first address.
- **Coupons** must be valid for every address. An error is prefixed with `"Destination N: ..."`.
- `billingInformation` is unchanged.

**422 messages to show the staff user** (from `message`):

- `Destination N: add at least one product.`
- `Destination N: every product needs a product of this store and a quantity of 1 or more.`
- `Destination N: Choose a shipping method.`
- `Destination N: A custom shipping cost of 0 or more is required.`

### 2.2 `POST /api/dashboard/orders/order-calculate`

The request shape is the one the dashboard calculate already uses: `isMultiAddress: true` and `destinations[]`. Each element has `products[]` (`product_id`, `quantity`, optional `price`) and either `methodId` + `serviceType` + `destination`, or the new custom option.

What's new: a destination may carry a custom `shippingMethod` (`{ "method": "custom", "name": "...", "cost": 7.5 }` or `{ "method": "none" }`) instead of a `methodId`. Use the same per-address choice you will send in 2.1.

```json
{
  "isMultiAddress": true,
  "selectedCurrency": { "id": 1, "exchangeRate": 1 },
  "destinations": [
    { "products": [ { "product_id": 7, "quantity": 2, "price": 25 } ],
      "methodId": 41, "serviceType": "GROUND",
      "destination": { "countryCode": "US", "state": "CA", "postalCode": "90001" } },
    { "products": [ { "product_id": 9, "quantity": 1 } ],
      "shippingMethod": { "method": "custom", "name": "Courier", "cost": 7.5 } }
  ]
}
```

The response is unchanged: one total, which includes every destination's shipping. Show that total on the summary step. It must match the order created in 2.1.

### 2.3 Response

The response is unchanged: one order number. The order now has `isMultiAddress: true` and `consignments[]`.

### 2.4 Screen (as BigCommerce "Add order")

1. In the **Shipping** step, choose "Ship to multiple addresses". For each address, the staff user picks the items and quantities, then fetches quotes or enters a custom cost for that address.
2. The **Summary** shows one block per address (its items and shipping) and one combined total.
3. After saving, open the single order.

---

## 3. Dashboard: View order and order list

- `GET /api/dashboard/orders/show-order/{id}` and the order list/overview now include `isMultiAddress` and `consignments[]`, in the same shape as 1.3 but without the `display*` fields.
- `products[]` items also have `orderItemId` and `consignmentId`.

**Screen:** when `isMultiAddress` is true, replace the single "Shipping address" panel with one panel per consignment. Each panel shows the address, method, cost, items, and a **Ship items** button (hide it, or show "Shipped" with the tracking number, when `isShipped` is true).

The order list still shows one row per order. You may add a "Multiple addresses" badge when `isMultiAddress` is true.

---

## 4. Shipments per consignment

### 4.1 `POST /api/dashboard/shipments/add-shipment`

New optional request key: **`consignmentId`** (int, the `consignments[].id`).

| Order | `consignmentId` | Result |
|---|---|---|
| Normal (single address) | not sent | Same as today: one shipment per order; a second one returns 409 |
| Multi-address | **required** | 422 if missing or if it is not a consignment of that order |
| Multi-address | sent | Creates the shipment for that address; a second one for the **same** consignment returns 409 |

```json
{ "orderId": "1001", "consignmentId": 12, "dateShipped": "2026-12-18",
  "shippingMethod": "Ground", "trackingCarrier": "FedEx", "trackingId": "TRACK-1" }
```

- An address can ship in parts, like a normal order: send `products: [{ "productId": 5, "quantity": 1 }]` with the `consignmentId`. Without `products`, everything left at that address ships. The 409 comes once nothing is left at the address.
- Custom products have no product id: send `productId: 0`. When an address has several custom products, they ship together.
- `consignments[]` has `quantityShipped` and `quantityRemaining`. `isShipped` is `true` only when the whole address has shipped, so keep the **Ship items** button while `quantityRemaining` is above 0.
- `shippedTo` defaults to the consignment's name (normal orders still use the customer's name).
- The order status is **not** changed automatically. This matches how single-address orders work today.

### 4.2 Shipment responses

Shipment list, get and create responses (`ShipmentResource`) add `consignmentId` (null for normal orders). For a consignment shipment, `orderProducts` lists only that consignment's items.

**Screen:** the "Ship items" dialog for a multi-address order opens from a consignment panel and sends that panel's `consignmentId`. The order's shipments list shows which address each shipment went to (match `consignmentId` to `consignments[].id`).

---

## 5. Frontend checklist

- [ ] Storefront: treat `orderNumbers` as an array; a multi-address checkout returns one number.
- [ ] Storefront confirmation and account order page: render `consignments[]` when `isMultiAddress` is true.
- [ ] Dashboard Add order: send `shippingDestinations[]` with `address`, `products` and per-address shipping; show `Destination N:` errors.
- [ ] Dashboard order-calculate: per-address custom shipping allowed.
- [ ] Dashboard View order: one panel per consignment, with a "Ship items" button for each.
- [ ] Ship items: send `consignmentId` for multi-address orders; handle 422 and 409.

## Not in this release

These are planned next and not built yet:

- Editing a multi-address order (`PUT /api/dashboard/orders/update-order/{id}`): changing or deleting a consignment. Editing still works for the order as a whole, but it does not change its consignments.
- Consignment blocks on the invoice PDF and the packing slip.

---

## Shipment popup: `GET /api/dashboard/shipments/shipment-by-order` (24 December 2026)

Whenever `shipmentId` is sent, the response is the compact popup view. `order_id` is not needed; if it is sent, it must be the shipment's order (otherwise 404). A request with only `order_id` (no `shipmentId`) returns the same compact shape: for a single-address order `data` is one object; for a multi-address order `data` is a list with one object per shipment, next to `isMultiAddress: true` and `shipmentCount`.

**Request**

- Multi-address order: `?shipmentId=49&consignmentId=47`
- Single-address order: `?shipmentId=51`

`consignmentId` is checked against the shipment. A shipment of another address returns 404 `"Shipment not found for this shipment / address."`.

**`data` keys**

| Key | Meaning |
|---|---|
| `shipmentId`, `consignmentId` | The shipment, and its consignment (null for a single-address order). |
| `orderId`, `customerId` | The order number and the order's customer id. |
| `orderDate` | Order date, ISO-8601. |
| `createdAt`, `createdAtIso` | When the shipment was created (store format / ISO-8601). |
| `dateShipped`, `dateShippedFormatted` | The ship date (calendar date / store format). |
| `billingAddress` | The order's billing address (as `order.billingAddress`). |
| `consignment` | The shipped address. See below. |
| `products[]` | That address's products: `id`, `orderItemId`, `isCustom`, `name`, `slug`, `sku`, `quantity`, `price`, `retailPrice`, `msrp`, `pageTitle`, `productUrl`. |

**`consignment`**

- **Multi-address order:** the consignment exactly as in `order.consignments[]`, without the `shippingRate` object. It always carries `shippingCharge`, `handlingFee` and `showHandlingFeeSeparately`.
- **Single-address order:** the same keys, with `id` null and `sequence` 1:
  - `shippingAddress` and `shippingMethod` come from the order's `billingInformation`.
  - `shippingCost`, `shippingCharge` and `handlingFee` are the order's charges.
  - `items` lists every order item.
- `consignment.itemCount` is the total quantity (for "N items").
- The tracking number is in `consignment.shipments[0].trackingNumber`.

**Custom product:** `id`, `slug`, `pageTitle` and `productUrl` are null, and `isCustom` is true.

## Packing slip of one shipment: `GET /api/dashboard/shipments/packing-slip/{orderNumber}` (24 December 2026)

New optional `?shipmentId=`. Without it the PDF is unchanged: one slip per shipping address of the order (or orders).

- `?shipmentId=49`: only that shipment's slip. For a multi-address order this is that address and its items.
- The shipment must belong to the order in the path. Otherwise 404 `"Shipment not found for this order."`.
- A value that is not a whole number returns 422.

## Shipments of one order: `GET /api/dashboard/shipments/list-shipment?orderId=` (24 December 2026)

New optional `orderId` filter. Without it the list is unchanged (every shipment of the store).

- Example: `?page=1&perPage=50&orderId=600349`.
- `orderId` is the order number shown on the order page.
- The list contains only that order's shipments. A multi-address order returns one row per shipment.
- If the number matches no placed order, the list is empty (200, no error).
- The row shape, pagination, sorting and the other filters are the same as before. `orderId` can be combined with them.
