# Order actions, shipments and order fields: frontend integration

Backend changes that bring the Orders area in line with BigCommerce. All paths are under `/api`. Dashboard
routes need the usual `Authorization` and `X-Store-Hash` headers. Refunds and returns are documented in
`refunds-returns-frontend-integration.md`.

Deployment: run the tenant migration `2026_12_19_000001_create_shipment_items_table` for every store. Until it
has run, partial shipments are not available for that store.

## 1. Which actions to show

Every dashboard order (list and detail) returns `availableActions`. Show a button only when its flag is true:

```json
"availableActions": {
  "shipItems": true, "viewShipments": false, "captureFunds": true,
  "voidTransaction": true, "archive": true, "unarchive": false
}
```

Do not derive these from `status` or from whether `shipmentId` exists. An order can have a shipment and still have
items to ship.

## 2. Void transaction

`POST dashboard/orders/{orderNumber}/void`, no body. Permission: `refund_orders`.

Releases an authorized, uncaptured card payment in Stripe, sets the payment to Void and the order to Cancelled.
This cannot be undone. Returns `422` with a `message` when there is nothing to void or Stripe refuses.

Changing the status to Cancelled does **not** release the card authorization. The Void button must call this
endpoint.

## 3. Archive and unarchive

`POST dashboard/orders/archive` and `POST dashboard/orders/unarchive`. Permission: `delete_orders_restorable`.

```json
{ "orderNumbers": ["600121", "600122"] }
```

Archived orders leave the normal list, search and dashboard totals. List them with `status=Archived`; pre-orders
with `status=Pre-orders`. An archived order can still be opened (`isArchived: true`).

## 4. Shipments

`POST dashboard/shipments/add-shipment` accepts two new optional fields besides the existing ones:

| Field | Meaning |
|---|---|
| `products` | `[{ "productId": 94987, "quantity": 1 }]`. Leave it out to ship everything that remains. |
| `updateStatusAndNotify` | `true`: status becomes Partially Shipped or Shipped and the customer is emailed. `false`: status unchanged, no email. Left out: status unchanged, customer emailed (earlier behaviour). |

The response adds `orderStatus` and `isFullyShipped`.

| Status | Reason |
|---|---|
| `409` | Everything on the order is already shipped. |
| `422` | Quantity is zero or above what remains, or the product is not on the order. |

**Remove the separate "set status to Shipped" request after `add-shipment`.** It overwrites Partially Shipped. Send
`updateStatusAndNotify` instead.

Other shipment changes:

- `GET` shipment by order returns `shipments`, all shipments of the order, besides the existing latest one.
- Shipment rows return `shippingMethodName`, `totalItems` and `orderProducts[]` with `quantity` (units in this
  shipment), `orderedQuantity` and `productId`.
- `GET dashboard/shipments/packing-slip/{orderNumber}?shipmentId=` prints one shipment.
- Deleting a shipment makes its units shippable again, and clears the order's ship date when none is left.

The storefront order detail (`web/orders/order-detail`) also returns `shipments[]` with `dateShippedFormatted`,
`trackingNumber`, `trackingCarrier`, `trackingUrl` (null for an unknown carrier) and `shippingMethodName`. Show it on
My Account, order details.

## 5. New order fields

| Field | Use |
|---|---|
| `totalQuantity`, `quantityShipped`, `quantityRemaining`, `isFullyShipped` | Shipping progress. Each product has `quantityShipped` and `quantityRemaining`. |
| `payment.paymentStatusLabel` | Payment status as text: Authorized, Void and so on. |
| `shipments[].shippingMethodName` | Name to show instead of codes such as `flat_rate_weight`. |
| `billingAddress` | Real billing address. The storefront "Bill to" block must use it; `billingInformation` is the shipping address. |

The storefront does not receive `availableActions` or `isArchived`.

Editing an order with `emailInvoice: true` emails the updated invoice.

## 6. Checkout and Add order

- Placing a storefront order accepts an optional `billingAddress` with `firstName`, `lastName`, `companyName`,
  `phone`, `addressLine1`, `addressLine2`, `city`, `state`, `zip`, `country`. Without it, the saved checkout form
  is used when the shopper unticked "same as shipping".
- Dashboard Add order: the password for a new customer is optional.

## 7. Coupons

- The dashboard coupon list returns `numberOfUses` and `isExpired`.
- The storefront gets the same "invalid" answer for an unknown and for a disabled code.

## 8. Messages

- `from` and `to` now name the real sender and receiver. For a store message `from` is the store name; it was the
  customer's email. Customer messages keep `from: "[Customer]"`.
- `subject` is returned as typed, without an added "Re:".
- New `status`: `Sent` for store messages, `Read` or `Unread` for customer messages. Show it instead of "N/A".

## 9. Dates

`createdAt` values are UTC. Show `createdAtFormatted`, which is in the store's time zone and format, on the Draft
orders and Messages pages.

## 10. Storefront API changes

- `costPrice` is no longer returned by any `web/*` product or cart response. `MobileSearchBar.tsx` falls back to it
  when a product has no price; use the call-for-pricing label there instead.
- `GET web/cart/get/shipping-by-rate` returns `200` with `data: null` when no rate has been chosen. It was `404`.
- Order detail returns the offline payment instructions (bank deposit, cash on delivery, check and so on) for every
  billing country, as long as the method is still enabled.

## 11. Coupon limit for guests

`POST web/coupons/apply-couponcode` refuses a one-per-customer coupon for a guest whose checkout email already used
it. The email saved by the checkout form is used; an optional `email` field can be sent instead.
