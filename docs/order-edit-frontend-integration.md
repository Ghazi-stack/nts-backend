# Order Edit (Dashboard): Frontend Integration

Edit any order from the dashboard: one placed on the storefront, one created from the dashboard, or a draft. Prices, shipping, coupon and manual discount are calculated the same way as **Add Order**.

## 1. Load the order for the edit form

`GET /api/dashboard/orders/show-order/{orderNumber}`

- Placed orders are identified by their **order number**.
- Drafts are identified by their internal id. Add `?isDraft=1`.

The response holds the whole order: products, customer, `billingInformation` (the shipping address), `billingAddress`, payment, shipment, notes, coupon and discounts.

## 2. Save the edit

`PUT /api/dashboard/orders/update-order/{orderNumber}` (drafts: `?isDraft=1`)

Permission: `edit_orders`. Headers: as for every dashboard order route (auth token and store hash).

**Send only the fields you changed.** A field that is left out keeps its current value.

### Customer, address and notes

| Field | Type | What it changes |
|---|---|---|
| `comments` | string | Customer comments |
| `staffNotes` | string | Staff notes |
| `customerId` | int | Customer the order belongs to |
| `customerGroup`, `receiveOffers` | string, bool | Customer record |
| `billingAddress` | object | Billing address (`firstName`, `lastName`, `companyName`, `email`, `phone`, `addressLine1`, `addressLine2`, `city`, `state`, `zip`, `country`). Only the keys you send change. |
| `billingInformation` | object | Shipping address (same keys). Only the keys you send change. |
| `paymentMethod` | object | `{ "method": "..." }`, the payment method label |
| `newsletter`, `billingSame` | bool | Order flags |
| `isDraft` | bool | `false` places a draft (assigns its order number and sends its confirmation email) |

### Products and prices (same as Add Order)

`products` **replaces all order lines**. Send every line you want to keep:

```json
{ "products": [ { "productId": 12, "quantity": 2, "price": 19.99 }, { "productId": 7, "quantity": 1 } ] }
```

- `price` is optional. When it is sent, that price is used.
- When it is left out, a product already on the order keeps the price it was ordered at. A new product uses its catalog price in the order's currency.

### Shipping (same as Add Order)

Use one of these:

| Shipping | Send |
|---|---|
| A configured method (server quotes the rate) | `"methodId": 3, "serviceType": "FEDEX_GROUND", "destination": { "countryCode": "US", "state": "CA", "city": "LA", "postalCode": "90001" }` |
| Custom | `"shippingMethod": { "method": "custom", "cost": 12, "name": "Courier" }` |
| None | `"shippingMethod": { "method": "none" }` |

- A configured method is quoted on the server with the order's products, exactly as Add Order does. Handling fee, free shipping and discounted subtotal rules are included.
- If the method is not available for the destination, the response is `422` and nothing is saved.
- Get the list of methods and rates for the form from `POST /api/dashboard/orders/order-calculate`, the same call Add Order uses.
- Products changes do not re-quote shipping on their own. Send `methodId` + `destination` again to re-quote.

### Coupon (same as Add Order)

| Action | Send |
|---|---|
| Apply or replace a coupon | `"coupon": { "id": 5, "couponCode": "SAVE10" }` |
| Remove the coupon | `"coupon": null` |

- The coupon is validated as in Add Order: enabled, expiry, minimum purchase, products and categories, location, shipping method and usage limits. The order's own earlier use of the coupon does not count against its limits.
- If the coupon is invalid, the response is `422` (unknown coupon: `404`) with the reason. Nothing is saved.
- When products or shipping change, the order's existing coupon is **recalculated automatically**, for example 10% of the new subtotal.
- If the existing coupon no longer applies (for example it expired), its earlier discount is kept and the response has a `couponWarning` message.
- The old fields `couponCode` and `discountAmount` (without `coupon`) still work as before. They store the values exactly as sent.

### Manual discount

`"manualDiscount": 10` sets the order's manual discount, in the order's currency. Like Add Order, it is capped at the item subtotal after the coupon.

### Total

```
total = items + shipping - coupon discount - manual discount   (never below 0)
```

- The total is recalculated only when products, shipping, coupon/discount or manual discount is sent. Any other edit keeps the order's total.
- Amounts are in the order's own currency.
- Editing never charges or refunds the customer. Use the refund endpoint for refunds.

### Stock

A placed order holds its stock. When `products` changes on a placed order, only the difference moves stock. Added quantity is reserved, and removed or reduced lines return their stock. Not enough stock returns `422`, and nothing is saved:

```json
{ "status": false, "message": "Insufficient stock for Gadget.", "productId": 7 }
```

Drafts hold no stock.

## 3. Live preview (like order-calculate for Add Order)

Send the same body with `"preview": true` to see the new totals before saving. **Nothing is saved**: no items, stock, total or log change.

```json
{ "products": [ { "productId": 12, "quantity": 3 } ], "methodId": 3, "destination": { "countryCode": "US", "postalCode": "90001" }, "preview": true }
```

```json
{
  "status": true,
  "message": "Order edit preview. Nothing was saved.",
  "data": {
    "currencyCode": "USD", "currencySymbol": "$",
    "products": [ { "productId": 12, "quantity": 3, "price": 25, "lineTotal": 75 } ],
    "subtotal": 75, "shippingCost": 5, "shippingMethod": "Ground",
    "couponCode": "SAVE10", "discountAmount": 7.5, "manualDiscount": 2,
    "totalAmount": 70.5, "previousTotal": 50, "couponWarning": null
  }
}
```

Recommended flow: on every change in the edit form, call with `preview: true` and show the totals. On **Save**, send the same body without `preview`.

## 4. Response

```json
{ "status": true, "message": "Order updated successfully.", "data": { "...": "the full order, same shape as show-order" } }
```

Every edit is recorded in the staff action log, with the fields that changed. Order status and tracking keep their own endpoints: `PATCH /orders/update-status/{id}` and `POST /orders-tracking/{order}/tracking`.
