# Refunds and returns: frontend integration

This guide is for the admin dashboard (port 747) and storefront (port 3000)
developers. It covers refunds (Orders › Refund) and return requests
(Orders › Return request), which behave like BigCommerce's. The flows were
checked against a live BigCommerce store.

**Contents**

1. Which API to call for each screen and option
2. Common rules
3. Dashboard refund APIs
4. Dashboard return-request APIs
5. Settings › Returns (existing API, now enforced)
6. Storefront APIs
7. End-to-end flows
8. What happens on the server
9. Differences from BigCommerce

---

## 1. Which API to call for each screen and option

Base URL: `http://127.0.0.1:8000/api`.

### Dashboard: Orders › Refund order

| Screen or option (BigCommerce label) | Call |
|---|---|
| Open "Refund order #…" (customer details, refund rate, order summary, refundable items) | `GET /dashboard/order-refunds/{orderNumber}/refundable` |
| Tab **Refund individual items**: change "Quantity to refund", shipping or handling amount | `POST /dashboard/order-refunds/{orderNumber}/quote` with `items` |
| Tab **Refund entire order** / **Refund all remaining items** | `POST …/quote` with `{ "allRemaining": true }` |
| Tab **Apply an order level refund**: "Amount to be refunded" | `POST …/quote` with `{ "orderLevelAmount": 5 }` |
| **Continue** (open "Confirm refund": summary, tax, total, refund methods) | Use the last quote response |
| **Override** link: "Override Refund Amount" | `POST …/quote` with `merchantCalculatedOverride.totalAmount` |
| Choose a **refund method** radio button | No call; the methods come from `quote.refundMethods` |
| Checkbox **Refund transaction processed external to …** (under Stripe) | Send the Stripe payment with `"offline": true` |
| **Reason for refund** text box | Send it as `reason` on create |
| **Return items to stock** (extra; see section 9) | Send `returnToStock` on create |
| **Confirm Refund** | `POST /dashboard/order-refunds/{orderNumber}` |
| Refund history on the order (and the "Refunded" amount) | `GET /dashboard/order-refunds/{orderNumber}` |
| Order timeline: "Refund submitted for $…" | Existing `GET /dashboard/orders/timeline/{orderNumber}` |

### Dashboard: Orders › Return request

| Screen or option | Call |
|---|---|
| "View Return Requests" list, keyword filter | `GET /dashboard/return-requests?keyword=` |
| **Advanced Search**: status, return ID range, date range, sort order | `GET /dashboard/return-requests?status=&returnIdFrom=&returnIdTo=&dateRange=&dateFrom=&dateTo=&sortBy=&sortDirection=` |
| Status drop-down values | `GET /dashboard/return-requests/statuses` |
| Expand a row (Return details: reason, action, comments, staff note) | `GET /dashboard/return-requests/{id}` |
| Change the **status** drop-down, after the "Are you sure…" confirmation | `PATCH /dashboard/return-requests/{id}` with `{ "status": "Received" }` |
| **Update Notes** (staff note) | `PATCH /dashboard/return-requests/{id}` with `{ "staffNotes": "…" }` |
| Options › **Issue Refund** | Open the refund screen for the return's `orderNumber`. Pre-fill `items` with the return's `suggestedRefundItems` and send `returnRequestId` on quote and create. |
| **Delete Selected** | `DELETE /dashboard/return-requests` with `{ "ids": [..] }` |

### Dashboard: Settings › Returns

These are existing endpoints; their settings are now enforced.

| Option | Call |
|---|---|
| Load the settings page | `GET /dashboard/order-returns/settings` |
| Save | `POST /dashboard/order-returns/settings` |

### Storefront: My account

| Screen or option | Call |
|---|---|
| Order page: "Return items" button and form | `GET /web/returns/order/{orderNumber}` (show the button only when `isReturnable` is true) |
| Submit the return form | `POST /web/returns/order/{orderNumber}` |
| "Returns" tab: list | `GET /web/returns` |
| A return's detail | `GET /web/returns/{id}` |
| Order page: refunds and refunded amount | `GET /web/refunds/order/{orderNumber}` |

---

## 2. Common rules

- **Headers.**
  - Dashboard: `Authorization: Bearer <staff token>` and `X-Store-Hash`.
  - Storefront: `Authorization: Bearer <shopper token>` and `X-Store-Hash`.
- **Permissions.**
  - Refund history needs `all_orders`.
  - Refundable, quote and create also need `refund_orders`.
  - All `/dashboard/return-requests` calls need `return_request`.
- **`{orderNumber}`** is the order number of a placed order (not a draft).
- **Key names.** Keys are camelCase. BigCommerce snake_case request keys
  (`item_type`, `item_id`, `provider_id`, `merchant_calculated_override`, …)
  are also accepted.
- **Money.** All amounts are in the order currency (`currencyCode`) at the
  precision configured for that currency.
- **Response shape.** Success is `{ "status": true, "message": "…", "data": … }`.
- **Errors.** `422` returns `{ "status": false, "message": "<first error>",
  "errors": { "field": ["…"] } }`. `404` means the order or return was not
  found.
- **Unchanged older endpoints.**
  - `POST /dashboard/orders/refund/{id}` still refunds the whole order.
  - `POST /web/orders/return-order` still creates a whole-order return.
  - `GET /dashboard/orders/admin-return-requests` still lists returns.
  - `GET /web/orders/customer-return-requests` still lists the shopper's
    returns.

---

## 3. Dashboard refund APIs

### 3.1 `GET /dashboard/order-refunds/{orderNumber}/refundable`

Returns the refund page's data. Call it when the page opens and after each
refund.

```jsonc
{
  "orderId": "600106", "orderNumber": "600106", "status": "Awaiting Fulfillment",
  "currencyCode": "USD", "currencySymbol": "$", "decimals": 2,
  "isRefundable": true,
  "notRefundableReason": null,     // e.g. "The order has not been paid yet." / "Nothing is left to refund on this order."
  "customer": {
    "customerId": 1438, "isGuest": false, "name": "…", "email": "…",
    "billingAddress": { "firstName": "…", "lastName": "…", "companyName": null, "addressLine1": "…",
                        "addressLine2": null, "city": "…", "state": "…", "zip": "…", "country": "…" },
    "refundRate": { "orders": 12, "refunded": 1, "percent": 8.33 }        // "Refund rate (last 365 days)"
  },
  "summary": {
    "orderTotal": 428.23, "refundedAmount": 0, "availableFunds": 428.23,
    "shippingCost": 30.7, "handlingFee": 0, "tax": 0,
    "paymentProvider": "Credit Card (via Stripe)",   // or "Bank deposit", "Cash on delivery", "Manual payment"
    "paymentStatus": "completed", "paymentMethod": null,
    "orderDate": "2026-12-08 01:00:46", "channel": null,
    "orderSource": "Storefront"                      // "Order source": "Storefront" or "Manual". Use this, not channel.
  },
  "items": [ { "itemType": "PRODUCT", "itemId": 420, "orderItemId": 420, "productId": 94429, "name": "…", "sku": "BXG10",
               "quantityOrdered": 1, "quantityRefunded": 0, "quantityRefundable": 1, "unitPrice": 98.49 } ],
  "shipping": { "itemType": "SHIPPING", "total": 30.7, "refunded": 0, "refundable": 30.7 },
  "handling": { "itemType": "HANDLING", "total": 0,    "refunded": 0, "refundable": 0 },
  "refundModes": [
    { "mode": "items",        "label": "Refund individual items" },
    { "mode": "allRemaining", "label": "Refund entire order" },          // "Refund all remaining items" after a refund
    { "mode": "orderLevel",   "label": "Apply an order level refund" }
  ],
  "returnToStockDefault": false
}
```

How to render it:

- **Quantity to refund:** a drop-down from 0 to `quantityRefundable`. Show
  `quantityOrdered (quantityRefunded refunded)` as BigCommerce does.
- **Paid by:** leave the row out when `paymentMethod` is null, as BigCommerce does.
- **Shipping and handling:** amount inputs, each capped at its `refundable`
  value.
- **Order-level amount:** capped at `summary.availableFunds`.

### 3.2 `POST /dashboard/order-refunds/{orderNumber}/quote`

Prices a refund without making it. Send one of the request bodies below.

```jsonc
// Refund individual items: any mix. PRODUCT uses quantity; the others use amount.
{ "items": [
    { "itemType": "PRODUCT",  "itemId": 420, "quantity": 1 },   // itemId = orderItemId
    { "itemType": "SHIPPING", "amount": 10 },
    { "itemType": "HANDLING", "amount": 5 }
] }

// Refund entire order / all remaining items
{ "allRemaining": true }

// Apply an order level refund (tax liability is not changed)
{ "orderLevelAmount": 5 }                 // same as items: [{ "itemType": "ORDER", "amount": 5 }]

// Optional on any of them
{ "merchantCalculatedOverride": { "totalAmount": 50 },   // the "Override" link
  "returnRequestId": 7 }                                 // refund issued from a return (applies Settings › Returns store-credit rule)
```

Response: the "Confirm refund" screen.

```jsonc
{
  "orderId": "600106", "currencyCode": "USD", "currencySymbol": "$",
  "items": [
    { "itemType": "PRODUCT",  "itemId": 420, "productId": 94429, "name": "…", "quantity": 1, "unitPrice": 98.49, "amount": 98.49 },
    { "itemType": "SHIPPING", "itemId": null, "productId": null, "name": "Shipping cost", "quantity": null, "unitPrice": null, "amount": 5 }
  ],
  "subtotal": 103.49,                 // "Refund subtotal"
  "totalRefundTaxAmount": 0,          // "Tax refund"
  "adjustment": 0,                    // negative when lines exceed funds available (e.g. discounted order)
  "rounding": 0,                      // to the payment unit (e.g. 400.693 -> 400.69)
  "totalRefundAmount": 103.49,        // "Refund total"
  "availableFunds": 428.23,           // "Total funds available for refund" (Override / order level)
  "usesMerchantOverride": false,
  "taxInclusive": false,
  "refundMethods": [ /* see below */ ],
  "returnToStockDefault": false
}
```

#### Refund methods

Render one radio button per entry in `refundMethods`, in the order given:

| `providerId` | Label (BigCommerce) | When it appears | Notes |
|---|---|---|---|
| `stripe` | Credit Card (via Stripe): "Funds will be returned via this payment provider." | Order paid by Stripe | `canMarkProcessedExternally: true`, so show the "Refund transaction processed external…" checkbox under it. `amount` is the most Stripe can still refund. When the payment was authorized but not captured, `action` is `"void"`: only the whole order can be refunded, which releases the authorization. |
| `offline` | The order's own method, e.g. "Bank deposit", "Cash on delivery", "Check", "Manual payment" | Order not paid by Stripe | Always processed outside the platform. |
| `storecredit` | Store Credit: "This amount will be credited to customer's account." | Always listed | Unavailable for guests. Also unavailable for a refund from a return when Settings › Returns › Allow Store Credits is off. |
| `custom` | Refund customer through third party provider | Always listed | Always processed outside the platform. |

Each entry has this shape:

```jsonc
{ "providerId": "stripe", "providerDescription": "Credit Card (via Stripe)", "description": "…",
  "amount": 103.49, "offline": false, "offlineProvider": false, "action": "refund",
  "isAvailable": true, "unavailableReason": null, "canMarkProcessedExternally": true }
```

When `isAvailable` is false, disable that radio button and show
`unavailableReason`.

### 3.3 `POST /dashboard/order-refunds/{orderNumber}` (Confirm Refund)

Send the same body as the quote, plus `payments` and the options below.

```jsonc
{
  "items": [ { "itemType": "PRODUCT", "itemId": 420, "quantity": 1 }, { "itemType": "SHIPPING", "amount": 5 } ],
  "reason": "Damaged in transit",            // "Reason for refund" (optional, max 1000)
  "returnToStock": false,                    // optional; default = returnToStockDefault
  "returnRequestId": 7,                      // optional; refund issued from a return
  "markReturnRefunded": false,               // optional; true = also set the return to "Item(s) Refunded"
  "payments": [                              // required; amounts must add up to totalRefundAmount
    { "providerId": "stripe", "amount": 103.49, "offline": false }
  ]
}
```

Ways to fill `payments`:

| Merchant picks | Send |
|---|---|
| Credit Card (via Stripe) | `[{ "providerId": "stripe", "amount": <total> }]` |
| Credit Card with "processed external" ticked | `[{ "providerId": "stripe", "amount": <total>, "offline": true }]`. This only records the refund; Stripe is not called. |
| Bank deposit or another offline method | `[{ "providerId": "offline", "amount": <total> }]` |
| Store Credit | `[{ "providerId": "storecredit", "amount": <total> }]` |
| Refund customer through third party provider | `[{ "providerId": "custom", "amount": <total> }]` |
| Split across methods (API only) | For example `[{ "providerId": "storecredit", "amount": 50 }, { "providerId": "stripe", "amount": 53.49 }]`. Each method can be used once. |

`201` response:

```jsonc
{ "refund": { /* refund object, see 3.4 */ }, "orderStatus": "Partially Refunded",
  "refundedAmount": 103.49, "availableFunds": 324.74 }
```

Then show "Your refund on order … has been submitted successfully." and
reload the order.

Errors:

- **422 (validation):** for example, a quantity above what is refundable, an
  amount above the shipping still refundable, a total above the funds
  available, payments that do not add up to the total, store credit on a
  guest order, or a refund on an unpaid order.
- **422 (declined):** `{ "message": "The payment provider declined the refund.
  Nothing was refunded.", "declinedMessage": "<Stripe message>" }`. Nothing
  is saved: no store credit, no stock change.

### 3.4 `GET /dashboard/order-refunds/{orderNumber}` (refund history)

```jsonc
{ "orderId": "600106", "orderNumber": "600106", "status": "Partially Refunded",
  "currencyCode": "USD", "currencySymbol": "$",
  "orderTotal": 428.23, "refundedAmount": 1, "availableFunds": 427.23,
  "refunds": [ {
    "id": 1, "orderId": "600106", "returnRequestId": null, "userId": 1,
    "reason": "…", "totalAmount": 1, "totalTax": 0,
    "usesMerchantOverrideValues": false, "returnedToStock": false, "currencyCode": "USD",
    "createdAt": "2026-12-18 16:24:52", "createdAtIso": "2026-12-18T16:24:52+00:00",
    "items":    [ { "itemType": "ORDER", "itemId": null, "productId": null, "name": "Order level refund",
                    "quantity": null, "requestedAmount": 1, "returnedToStock": false } ],
    "payments": [ { "id": 1, "providerId": "stripe", "providerDescription": "Credit Card (via Stripe)",
                    "amount": 1, "offline": false, "action": "refund",
                    "isDeclined": false, "declinedMessage": null, "transactionId": "re_..." } ]
  } ] }
```

**Also in the order list.** `GET /dashboard/orders/list-orders` now returns
`refundedAmount`, `availableFunds` and `refunds` on every order, with the same
values and shape as this endpoint (newest refund first; `refunds: []` when the
order has none). The order list does not need one `order-refunds` call per
order. The order's total is the list's existing `totalAmount`. The storefront
order list (`/web/...`) does not return these fields.

---

## 4. Dashboard return-request APIs

The statuses are the same as BigCommerce's: `Pending`, `Received`,
`Return Authorized`, `Item(s) Repaired`, `Item(s) Refunded`,
`Request Rejected`, `Cancelled`.

### 4.1 `GET /dashboard/return-requests` (list and Advanced Search)

| Query parameter | BigCommerce field | Values |
|---|---|---|
| `keyword` | Search Keywords | Return ID, order number, customer name or email |
| `status` | Return Status | One of the statuses above |
| `returnIdFrom`, `returnIdTo` | Search by Range › Return ID | Integers |
| `dateRange` | Search by Date | `today`, `yesterday`, `last24Hours`, `last7Days`, `last30Days`, `thisMonth`, `thisYear`, `custom` |
| `dateFrom`, `dateTo` | Custom Period | `YYYY-MM-DD` (with `dateRange=custom`) |
| `sortBy` | Sort Order | `id` (default), `customer`, `date`, `status` |
| `sortDirection` | Ascending or Descending | `asc`, `desc` (default) |
| `page`, `perPage` | | `perPage` up to 100 (default 20) |

The response has `data`, a list of return objects (see 4.2), and
`meta: { currentPage, lastPage, perPage, total, statuses }`.

For the "Returned Item" column, show
`items[0].quantity + " x " + items[0].name`, and add "…" when there is more
than one item.

### 4.2 `GET /dashboard/return-requests/{id}`

```jsonc
{ "id": 7, "orderId": "600144", "orderNumber": "600144", "orderStatus": "Shipped",
  "status": "Received", "reason": "Received wrong product", "returnAction": "Repair", "comments": "…",
  "isWholeOrder": false,      // true = made by the older whole-order endpoint; items = the order's items
  "currencyCode": "USD", "currencySymbol": "$",
  "items": [ { "orderItemId": 1, "productId": 9, "name": "…", "sku": "…", "image": "…", "imageUrl": "https://…", "unitPrice": 200.35,
               "quantity": 3, "refundedQuantity": 2 } ],
  "refunds": [ /* refund objects issued with this returnRequestId */ ],
  "staffNotes": "…",
  "orderArchived": false,     // true = the order was archived: restore it before refunding (suggestedRefundItems is empty)
  "customer": { "customerId": 5, "name": "…", "email": "…" },
  "suggestedRefundItems": [ { "itemType": "PRODUCT", "itemId": 1, "quantity": 1 } ],   // pre-fill for "Issue Refund"
  "availableStatuses": [ "Pending", "Received", "…" ],
  "createdAt": "2026-12-02 10:00:00", "createdAtIso": "…", "updatedAtIso": "…" }
```

Return items (list, detail and the storefront return form) carry two image
fields. Use `imageUrl` in `<img>`: it is the full URL of the product's primary
image (else its first image), or `null` when there is none. `image` is the
stored value, often a relative path; it is kept for existing clients.

"Issue Refund" opens the refund screen for `orderNumber`. When
`suggestedRefundItems` is empty, either everything has been refunded or the
order has nothing left; hide the option, as BigCommerce does.

### 4.3 `PATCH /dashboard/return-requests/{id}`

```jsonc
{ "status": "Received", "staffNotes": "Items checked in", "notifyCustomer": true }   // any of the three
```

- Ask "Are you sure you want to change status from "X" to "Y"?" before
  sending a status change, as BigCommerce does.
- The customer gets the `return_status_change` email when Settings › Returns
  › "Send the customer an email when a return status is changed" is on.
  `notifyCustomer` overrides that setting for this one change.
- The response is the updated return object.

### 4.4 `DELETE /dashboard/return-requests`

Send `{ "ids": [7, 8] }`. The response is `{ deletedIds: [...] }`. Refunds
already issued are kept; they only lose the link to the return.

---

## 5. Settings › Returns (existing API, now enforced)

`GET` and `POST /dashboard/order-returns/settings` are unchanged. Each
BigCommerce option is now enforced:

| BigCommerce option | Key | Effect |
|---|---|---|
| Enable Returns System | `returnsEnabled` | When off, the storefront form has `isReturnable: false` and submitting is refused. |
| Return Instructions | `returnInstructions` | Returned in the storefront form; show it after a return is submitted. Send `""` or `null` to clear it. |
| Return Reasons and Return Actions | `returnReasons`, `returnActions` | The choices on the storefront form. The submitted value must be one of them, and a reason is required when the list is not empty. |
| Use default values for reasons and actions | `useDefaultReasonsActions` | When ticked, the default reasons and actions are used instead of the custom lists. |
| Allow staff to issue store credits for returned items | `allowStoreCredits` | When off, "Store credit" is not a return action, and `storecredit` is unavailable for refunds sent with `returnRequestId`. |
| Send me an email when I receive a new return request | `notifyNewReturn` | Emails the store admin (Settings › Miscellaneous › Administrator's Email). |
| Send a confirmation message to the customer | `notifyCustomerConfirmation` | Sends the `return_requested` email. |
| Send the customer an email when a return status is changed | `notifyStatusChange` | Sends the `return_status_change` email. |

---

## 6. Storefront APIs

These cover only the signed-in shopper's own orders.

### 6.1 `GET /web/returns/order/{orderNumber}` (return form)

```jsonc
{ "orderId": "600216", "orderNumber": "600216", "orderStatus": "Shipped",
  "currencyCode": "USD", "currencySymbol": "$",
  "isReturnable": true,
  "notReturnableReason": null,   // "Returns are not enabled for this store." / "Items can be returned once the order has shipped." / "Items of a refunded order cannot be returned." / "Every item of this order has already been returned."
  "returnInstructions": "Please contact support before returning.",
  "returnReasons": ["Received wrong product", "Wrong product ordered", "Not satisfied with the product", "There was a problem with the product"],
  "returnActions": ["Repair", "Replacement", "Store credit"],
  "items": [ { "orderItemId": 1, "productId": 9, "name": "…", "sku": "…", "image": "…", "imageUrl": "https://…", "unitPrice": 100.01,
               "quantityOrdered": 2, "quantityReturned": 0, "quantityReturnable": 2 } ] }
```

Orders can be returned when they are **Shipped** or **Completed**, as on
BigCommerce. Partially shipped, partially refunded and refunded orders cannot.
Show the button from `isReturnable`; do not check the order status yourself.
Units in a return marked `Request Rejected` or
`Cancelled` can be returned again.

### 6.2 `POST /web/returns/order/{orderNumber}` (submit)

```jsonc
{ "items": [ { "orderItemId": 1, "quantity": 1 } ],   // quantity 0 lines are ignored
  "reason": "Received wrong product",
  "returnAction": "Repair",
  "comments": "Box was damaged" }                       // max 255
```

As on BigCommerce, **each returned item line becomes its own return
request**. A submission returning three different items creates three
returns. They share the same reason, action and comments. Each has its own
ID, status, staff note and refunds. Lines with quantity 0 create nothing.

The response is `201`:

```jsonc
{ "status": true,
  "message": "Return requests submitted successfully.",   // singular when one line
  "data": { /* the first return (unchanged shape for older clients) */ },
  "returnRequests": [ { /* return #10 */ }, { /* return #11 */ } ] }
```

Each return object is as in 4.2, without `staffNotes`, `customer` and
`suggestedRefundItems`, and its `items` has exactly one line. Use
`returnRequests` to show every created return. An order can have several
returns, as long as quantities remain. The shopper gets one confirmation
email and the merchant one notification per submission.

### 6.3 `GET /web/returns` and `GET /web/returns/{id}`

These return the shopper's returns, newest first, with items, status and
refunds. `meta` has `{ currentPage, lastPage, total }`.

### 6.4 `GET /web/refunds/order/{orderNumber}`

Same as 3.4, without `userId`. Show the total refunded and each refund
(date, amount, method, items).

---

## 7. End-to-end flows

These are the same flows run on BigCommerce.

**A. Partial refund, then the rest (Stripe order)**

1. `GET …/refundable`.
2. Set 1 × item, 10 shipping and 5 handling, then `POST …/quote`. The total
   is 115.01 and Stripe is available.
3. `POST …/order-refunds/{n}` with `payments: [{ stripe, 115.01 }]`. The order
   becomes **Partially Refunded**, Stripe refunds 115.01, and stock is not
   changed.
4. `GET …/refundable`. The second tab now reads "Refund all remaining items".
5. `POST …/quote` with `{ allRemaining: true }`, then create with
   `[{ custom, 95 }]`. The order becomes **Refunded**.

**B. Return, then refund as store credit**

1. Storefront: `GET /web/returns/order/{n}`, then `POST` the form. The return
   is created as **Pending**.
2. Dashboard: `PATCH /return-requests/{id}` with `{ status: "Received" }` and
   the customer is emailed. `PATCH` again with `{ staffNotes }`.
3. Issue Refund: `POST …/quote` with `items: suggestedRefundItems` and
   `returnRequestId`.
4. Create with `[{ storecredit, total }]`. The customer's store credit goes
   up. The return stays **Received**, as on BigCommerce. Set it to
   "Item(s) Refunded" with `PATCH`, or send `markReturnRefunded: true` on
   create.

**C. Order-level refund already made in Stripe**

`POST …/quote` with `{ orderLevelAmount: 5 }`, then create with
`[{ stripe, 5, offline: true }]`. The refund is recorded but Stripe is not
called.

**D. Bank deposit or cash-on-delivery order**

The methods are `offline` (for example "Bank deposit"), `storecredit` and
`custom`. Create with `[{ offline, total }]`.

**E. Payment authorized but not captured**

Only a full refund is possible: `allRemaining` with
`[{ stripe, total }]` voids the authorization. A partial refund is refused
until the payment is captured.

---

## 8. What happens on the server

- **Order status:** **Refunded** when no funds are left, otherwise
  **Partially Refunded**. The customer and admin status emails follow
  Settings › Order notifications.
- **Payment status:** `partially_refunded` or `refunded`, or `cancelled`
  after a void.
- **Store credit:** added to `customers.store_credit` in the store's default
  currency, converted with the order's exchange rate.
- **Stock:** with `returnToStock`, the refunded quantities are added back to
  `products.current_stock`.
- **Timeline:** `status_changed`, plus `order_refunded` or
  `order_partially_refunded`. The entry records the amount, the methods
  (marked processed externally where that applies), the reason, refunded
  by, the refund type ("This was an order level refund" or
  "Refund of items") and the return ID. A staff log entry is also written.
- **One refund at a time:** refunds on one order run in sequence, because
  the order is locked. A retried request never refunds Stripe twice.
- **Stripe webhook:** refunds made here are not recorded a second time when
  `charge.refunded` arrives. Refunds made in the Stripe dashboard still
  appear on the timeline, as before.

---

## 9. Differences from BigCommerce

- **Tax:** orders have no tax lines, so the tax refund is always 0.
- **Shipping and handling:** refunded per order, not per shipping address.
- **Return to stock:** an extra per-refund option (`returnToStock`).
  BigCommerce restocks only through its inventory setting; the default here
  follows Settings › Inventory "adjust stock on refund / cancel".
- **Split payments:** one refund can be paid back with several methods
  through the API, as in BigCommerce's API. The BigCommerce control panel
  offers one method per refund.
- **Linking a refund to a return:** `returnRequestId` and
  `markReturnRefunded` link a refund to its return. BigCommerce's
  "Issue Refund" does not keep that link.

---

## 10. Example requests and responses for every API

These examples come from real responses on the local store "New Town
Spares" (`X-Store-Hash: store-zeg5dpw5cz6j`). Long product names are
shortened to "BXG10 Desktop Processor". This store's USD is configured with 6
decimals, so `decimals` is 6 and unit prices have 6 decimals.

Headers for dashboard calls:

```http
Authorization: Bearer <staff token>
X-Store-Hash: store-zeg5dpw5cz6j
Accept: application/json
Content-Type: application/json
```

Storefront calls send the same headers, with the shopper's token.

---

### 10.1 Refund page data

`GET /api/dashboard/order-refunds/600106/refundable` (no body)

Response `200`:

```json
{
  "status": true,
  "message": "Refundable items retrieved.",
  "data": {
    "orderId": "600106",
    "orderNumber": "600106",
    "status": "Partially Refunded",
    "currencyCode": "USD",
    "currencySymbol": "$",
    "decimals": 6,
    "isRefundable": true,
    "notRefundableReason": null,
    "customer": {
      "customerId": 1438,
      "isGuest": false,
      "name": "Ahmed Raza",
      "email": "ahmed.raza@example.com",
      "billingAddress": {
        "firstName": "Ahmed", "lastName": "Raza", "companyName": null,
        "addressLine1": "Imran Arcade bldg", "addressLine2": null,
        "city": "Karachi", "state": "CA", "zip": "93312", "country": "US"
      },
      "refundRate": { "orders": 12, "refunded": 2, "percent": 16.67 }
    },
    "summary": {
      "orderTotal": 428.23,
      "refundedAmount": 1,
      "availableFunds": 427.23,
      "shippingCost": 30.7,
      "handlingFee": 0,
      "tax": 0,
      "paymentProvider": "Credit Card (via Stripe)",
      "paymentStatus": "partially_refunded",
      "paymentMethod": null,
      "orderDate": "2026-12-08 01:00:46",
      "channel": null,
      "orderSource": "Storefront"
    },
    "items": [
      {
        "itemType": "PRODUCT", "itemId": 420, "orderItemId": 420, "productId": 94429,
        "name": "BXG10 Desktop Processor", "sku": "BXG10",
        "quantityOrdered": 1, "quantityRefunded": 0, "quantityRefundable": 1,
        "unitPrice": 98.491345
      },
      {
        "itemType": "PRODUCT", "itemId": 421, "orderItemId": 421, "productId": 94604,
        "name": "BXG100 Desktop Processor", "sku": "BXG100",
        "quantityOrdered": 3, "quantityRefunded": 0, "quantityRefundable": 3,
        "unitPrice": 99.678305
      }
    ],
    "shipping": { "itemType": "SHIPPING", "total": 30.7, "refunded": 0, "refundable": 30.7 },
    "handling": { "itemType": "HANDLING", "total": 0, "refunded": 0, "refundable": 0 },
    "refundModes": [
      { "mode": "items", "label": "Refund individual items" },
      { "mode": "allRemaining", "label": "Refund all remaining items" },
      { "mode": "orderLevel", "label": "Apply an order level refund" }
    ],
    "returnToStockDefault": false
  }
}
```

When the order cannot be refunded, the response is still `200` with the
same fields, and:

```json
{ "isRefundable": false, "notRefundableReason": "The order has not been paid yet." }
```

Other values of `notRefundableReason`:

- "Nothing is left to refund on this order."
- "A cancelled order cannot be refunded."
- "Draft orders cannot be refunded."

Order not found, `404`:

```json
{ "status": false, "message": "Order not found for this store." }
```

---

### 10.2 Quote

`POST /api/dashboard/order-refunds/600106/quote`

**a) Refund individual items**

```json
{
  "items": [
    { "itemType": "PRODUCT", "itemId": 420, "quantity": 1 },
    { "itemType": "SHIPPING", "amount": 5 }
  ]
}
```

Response `200`:

```json
{
  "status": true,
  "message": "Refund quote calculated.",
  "data": {
    "orderId": "600106",
    "currencyCode": "USD",
    "currencySymbol": "$",
    "items": [
      {
        "itemType": "PRODUCT", "itemId": 420, "productId": 94429,
        "name": "BXG10 Desktop Processor", "quantity": 1,
        "unitPrice": 98.491345, "amount": 98.491345
      },
      {
        "itemType": "SHIPPING", "itemId": null, "productId": null,
        "name": "Shipping cost", "quantity": null, "unitPrice": null, "amount": 5
      }
    ],
    "subtotal": 103.491345,
    "totalRefundTaxAmount": 0,
    "adjustment": 0,
    "rounding": -0.001345,
    "totalRefundAmount": 103.49,
    "availableFunds": 427.23,
    "usesMerchantOverride": false,
    "taxInclusive": false,
    "refundMethods": [
      {
        "providerId": "stripe",
        "providerDescription": "Credit Card (via Stripe)",
        "description": "Funds will be returned via this payment provider.",
        "amount": 103.49,
        "offline": false,
        "offlineProvider": false,
        "action": "refund",
        "isAvailable": true,
        "unavailableReason": null,
        "canMarkProcessedExternally": true
      },
      {
        "providerId": "storecredit",
        "providerDescription": "Store Credit",
        "description": "This amount will be credited to customer's account.",
        "amount": 103.49,
        "offline": false,
        "offlineProvider": false,
        "action": "refund",
        "isAvailable": true,
        "unavailableReason": null,
        "canMarkProcessedExternally": false
      },
      {
        "providerId": "custom",
        "providerDescription": "Refund customer through third party provider",
        "description": "Refund processed external to the platform.",
        "amount": 103.49,
        "offline": true,
        "offlineProvider": true,
        "action": "refund",
        "isAvailable": true,
        "unavailableReason": null,
        "canMarkProcessedExternally": false
      }
    ],
    "returnToStockDefault": false
  }
}
```

**b) Refund entire order / all remaining items**

```json
{ "allRemaining": true }
```

The response has the same shape. `items` lists every unrefunded line plus
the remaining shipping and handling, and `totalRefundAmount` equals
`availableFunds` (427.23 here).

**c) Apply an order level refund**

```json
{ "orderLevelAmount": 5 }
```

The response has the same shape, with:

```json
{
  "items": [
    { "itemType": "ORDER", "itemId": null, "productId": null, "name": "Order level refund",
      "quantity": null, "unitPrice": null, "amount": 5 }
  ],
  "subtotal": 5,
  "totalRefundTaxAmount": 0,
  "adjustment": 0,
  "rounding": 0,
  "totalRefundAmount": 5,
  "availableFunds": 427.23
}
```

**d) Override the refund amount**

```json
{
  "items": [ { "itemType": "PRODUCT", "itemId": 421, "quantity": 2 } ],
  "merchantCalculatedOverride": { "totalAmount": 150 }
}
```

The response has the same shape, with:

```json
{ "subtotal": 199.35661, "adjustment": 0, "totalRefundAmount": 150, "usesMerchantOverride": true }
```

**e) Discounted order: the lines exceed the funds available**

Request: `{ "allRemaining": true }`. The response has the same shape, with:

```json
{ "subtotal": 310.02, "adjustment": -110, "rounding": 0, "totalRefundAmount": 200.02 }
```

**f) Bank deposit order (600088): `refundMethods` in the response**

```json
[
  {
    "providerId": "offline",
    "providerDescription": "Bank deposit",
    "description": "Refund transaction processed external to the platform: return the money with Bank deposit.",
    "amount": 1, "offline": true, "offlineProvider": true, "action": "refund",
    "isAvailable": true, "unavailableReason": null, "canMarkProcessedExternally": false
  },
  {
    "providerId": "storecredit", "providerDescription": "Store Credit",
    "description": "This amount will be credited to customer's account.",
    "amount": 1, "offline": false, "offlineProvider": false, "action": "refund",
    "isAvailable": true, "unavailableReason": null, "canMarkProcessedExternally": false
  },
  {
    "providerId": "custom", "providerDescription": "Refund customer through third party provider",
    "description": "Refund processed external to the platform.",
    "amount": 1, "offline": true, "offlineProvider": true, "action": "refund",
    "isAvailable": true, "unavailableReason": null, "canMarkProcessedExternally": false
  }
]
```

**g) Guest order: the store credit entry**

```json
{
  "providerId": "storecredit", "providerDescription": "Store Credit", "amount": 103.49,
  "isAvailable": false, "unavailableReason": "Unable to provide store credit for a guest customer."
}
```

**h) Authorized, uncaptured payment, partial amount: the Stripe entry**

```json
{
  "providerId": "stripe", "providerDescription": "Credit Card (via Stripe)",
  "description": "The payment was authorized but not captured: the authorization will be voided.",
  "amount": 5, "action": "void", "isAvailable": false,
  "unavailableReason": "The payment has not been captured. Capture it before a partial refund, or refund the whole order to void the authorization."
}
```

**i) Refund from a return while Settings › Returns › Allow Store Credits is off**

Request:

```json
{ "items": [ { "itemType": "PRODUCT", "itemId": 501, "quantity": 1 } ], "returnRequestId": 22 }
```

The store credit entry in the response:

```json
{
  "providerId": "storecredit", "isAvailable": false,
  "unavailableReason": "Store credits for returned items are turned off in Settings > Returns."
}
```

**Validation error:** more units than can still be refunded. Response `422`:

```json
{
  "status": false,
  "message": "Only 1 of this item can still be refunded.",
  "errors": { "items.0.quantity": [ "Only 1 of this item can still be refunded." ] }
}
```

Other `422` errors for this endpoint:

| `errors` key | Message |
|---|---|
| `items.0.itemId` | The item is not part of this order. |
| `items.0.itemType` | The selected items.0.itemType is invalid. |
| `items.0.amount` | Shipping refund cannot exceed $25.70. |
| `items.0.amount` | Handling refund cannot exceed $5.00. |
| `items.0.amount` | Order level refund cannot exceed the funds available ($427.23). |
| `merchantCalculatedOverride.totalAmount` | The refund cannot exceed the funds available ($427.23). |
| `items` | Choose items, shipping, handling, an order level amount, or allRemaining. |
| `order` | The order has not been paid yet. |
| `returnRequestId` | The return request does not belong to this order. |

---

### 10.3 Create refund (Confirm Refund)

`POST /api/dashboard/order-refunds/600106`

**a) Credit Card (via Stripe), returning the item to stock**

```json
{
  "items": [
    { "itemType": "PRODUCT", "itemId": 420, "quantity": 1 },
    { "itemType": "SHIPPING", "amount": 5 }
  ],
  "reason": "Damaged in transit",
  "returnToStock": true,
  "payments": [ { "providerId": "stripe", "amount": 103.49, "offline": false } ]
}
```

Response `201`:

```json
{
  "status": true,
  "message": "Refund issued successfully.",
  "data": {
    "refund": {
      "id": 2,
      "orderId": "600106",
      "returnRequestId": null,
      "userId": 1,
      "reason": "Damaged in transit",
      "totalAmount": 103.49,
      "totalTax": 0,
      "usesMerchantOverrideValues": false,
      "returnedToStock": true,
      "currencyCode": "USD",
      "createdAt": "2026-12-18 17:05:11",
      "createdAtIso": "2026-12-18T17:05:11+00:00",
      "items": [
        {
          "itemType": "PRODUCT", "itemId": 420, "productId": 94429, "name": "BXG10 Desktop Processor",
          "quantity": 1, "requestedAmount": 98.491345, "returnedToStock": true
        },
        {
          "itemType": "SHIPPING", "itemId": null, "productId": null, "name": "Shipping cost",
          "quantity": null, "requestedAmount": 5, "returnedToStock": false
        }
      ],
      "payments": [
        {
          "id": 2, "providerId": "stripe", "providerDescription": "Credit Card (via Stripe)",
          "amount": 103.49, "offline": false, "action": "refund",
          "isDeclined": false, "declinedMessage": null,
          "transactionId": "re_3Uk85bQGYDEwUNjE0WyEBITq"
        }
      ]
    },
    "orderStatus": "Partially Refunded",
    "refundedAmount": 104.49,
    "availableFunds": 323.74
  }
}
```

**b) All remaining items as Store Credit, from return #22, and mark the return refunded**

```json
{
  "allRemaining": true,
  "reason": "Return #22 refunded as store credit",
  "returnRequestId": 22,
  "markReturnRefunded": true,
  "payments": [ { "providerId": "storecredit", "amount": 323.74 } ]
}
```

Response `201` (the same shape as a):

```json
{
  "status": true,
  "message": "Refund issued successfully.",
  "data": {
    "refund": {
      "id": 3, "orderId": "600106", "returnRequestId": 22, "userId": 1,
      "reason": "Return #22 refunded as store credit",
      "totalAmount": 323.74, "totalTax": 0, "usesMerchantOverrideValues": false, "returnedToStock": false,
      "currencyCode": "USD", "createdAt": "2026-12-18 17:10:40", "createdAtIso": "2026-12-18T17:10:40+00:00",
      "items": [
        { "itemType": "PRODUCT", "itemId": 421, "productId": 94604, "name": "BXG100 Desktop Processor",
          "quantity": 3, "requestedAmount": 299.034915, "returnedToStock": false },
        { "itemType": "SHIPPING", "itemId": null, "productId": null, "name": "Shipping cost",
          "quantity": null, "requestedAmount": 25.7, "returnedToStock": false }
      ],
      "payments": [
        { "id": 3, "providerId": "storecredit", "providerDescription": "Store Credit", "amount": 323.74,
          "offline": false, "action": "refund", "isDeclined": false, "declinedMessage": null, "transactionId": null }
      ]
    },
    "orderStatus": "Refunded",
    "refundedAmount": 428.23,
    "availableFunds": 0
  }
}
```

**c) Order-level refund already made in the Stripe dashboard (the "processed external" checkbox)**

```json
{
  "orderLevelAmount": 5,
  "reason": "Refunded directly in Stripe",
  "payments": [ { "providerId": "stripe", "amount": 5, "offline": true } ]
}
```

The `data.refund.payments[0]` in the response:

```json
{ "providerId": "stripe", "providerDescription": "Credit Card (via Stripe)", "amount": 5,
  "offline": true, "action": "refund", "isDeclined": false, "declinedMessage": null, "transactionId": null }
```

Stripe is not called.

**d) Bank deposit order: refund through the order's own offline method**

```json
{
  "orderLevelAmount": 5,
  "reason": "Returned by bank transfer",
  "payments": [ { "providerId": "offline", "amount": 5 } ]
}
```

The `data.refund.payments[0]` in the response:

```json
{ "providerId": "offline", "providerDescription": "Bank deposit", "amount": 5,
  "offline": true, "action": "refund", "isDeclined": false, "declinedMessage": null, "transactionId": null }
```

**e) Refund customer through third party provider**

```json
{
  "orderLevelAmount": 5,
  "reason": "Paid back by PayPal",
  "payments": [ { "providerId": "custom", "amount": 5 } ]
}
```

The `data.refund.payments[0]` in the response:

```json
{ "providerId": "custom", "providerDescription": "Refund customer through third party provider", "amount": 5,
  "offline": true, "action": "refund", "isDeclined": false, "declinedMessage": null, "transactionId": null }
```

**f) Split across methods (API only)**

```json
{
  "items": [ { "itemType": "PRODUCT", "itemId": 421, "quantity": 1 } ],
  "payments": [
    { "providerId": "storecredit", "amount": 50 },
    { "providerId": "stripe", "amount": 49.68 }
  ]
}
```

The `data.refund.payments` in the response has two entries, `storecredit 50`
and `stripe 49.68` (with `transactionId: "re_..."`).

**g) Void an uncaptured authorization (full order only)**

```json
{ "allRemaining": true, "payments": [ { "providerId": "stripe", "amount": 428.23 } ] }
```

The response includes:

```json
{
  "refund": {
    "payments": [ { "providerId": "stripe", "amount": 428.23, "offline": false, "action": "void", "transactionId": "pi_3Uk..." } ]
  },
  "orderStatus": "Refunded",
  "refundedAmount": 428.23,
  "availableFunds": 0
}
```

The payment status becomes `cancelled`.

**Errors: `422`**

Payments that don't add up to the refund total:

```json
{
  "status": false,
  "message": "The refund methods add up to $100.00 but the refund total is $103.49.",
  "errors": { "payments": [ "The refund methods add up to $100.00 but the refund total is $103.49." ] }
}
```

Store credit on a guest order:

```json
{
  "status": false,
  "message": "Unable to provide store credit for a guest customer.",
  "errors": { "payments.0.providerId": [ "Unable to provide store credit for a guest customer." ] }
}
```

Other `422` errors for this endpoint:

| `errors` key | Message |
|---|---|
| `payments` | The payments field is required. |
| `payments.0.providerId` | The selected payments.0.providerId is invalid. |
| `payments.0.amount` | At most $103.49 can be refunded with Credit Card (via Stripe). |
| `payments.1.providerId` | Each refund method can be used once per refund. |
| `payments.0.amount` | A void releases the whole authorization: use the full refund total. |
| `payments.0.offline` | An authorization that was never captured cannot be marked as refunded externally. |

The quote's errors (10.2) apply here too.

Stripe declined the refund (nothing was saved):

```json
{
  "status": false,
  "message": "The payment provider declined the refund. Nothing was refunded.",
  "declinedMessage": "Charge ch_3Uk85bQGYDEwUNjE0 has already been refunded."
}
```

---

### 10.4 Refund history

`GET /api/dashboard/order-refunds/600106` (no body)

Response `200`:

```json
{
  "status": true,
  "message": "Order refunds retrieved.",
  "data": {
    "orderId": "600106",
    "orderNumber": "600106",
    "status": "Partially Refunded",
    "currencyCode": "USD",
    "currencySymbol": "$",
    "orderTotal": 428.23,
    "refundedAmount": 1,
    "availableFunds": 427.23,
    "refunds": [
      {
        "id": 1,
        "orderId": "600106",
        "returnRequestId": null,
        "userId": 1,
        "reason": "Partial refund",
        "totalAmount": 1,
        "totalTax": 0,
        "usesMerchantOverrideValues": false,
        "returnedToStock": false,
        "currencyCode": "USD",
        "createdAt": "2026-12-18 16:24:52",
        "createdAtIso": "2026-12-18T16:24:52+00:00",
        "items": [
          { "itemType": "ORDER", "itemId": null, "productId": null, "name": "Order level refund",
            "quantity": null, "requestedAmount": 1, "returnedToStock": false }
        ],
        "payments": [
          { "id": 1, "providerId": "stripe", "providerDescription": "Credit Card (via Stripe)",
            "amount": 1, "offline": false, "action": "refund", "isDeclined": false,
            "declinedMessage": null, "transactionId": "re_3Uk85bQGYDEwUNjE0WyEBITq" }
        ]
      }
    ]
  }
}
```

An order without refunds returns `"refunds": []`, `"refundedAmount": 0` and
`"availableFunds"` equal to the order total.

---

### 10.5 Return requests list (Advanced Search)

`GET /api/dashboard/return-requests?status=Pending&dateRange=last30Days&sortBy=customer&sortDirection=asc&perPage=1&page=1` (no body)

Response `200`:

```json
{
  "status": true,
  "message": "Return requests retrieved.",
  "data": [
    {
      "id": 21,
      "orderId": "600064",
      "orderNumber": "600064",
      "orderStatus": "Completed",
      "status": "Pending",
      "reason": "Wrong Product Order",
      "returnAction": null,
      "comments": "Please replace",
      "isWholeOrder": true,
      "currencyCode": "USD",
      "currencySymbol": "$",
      "items": [
        { "orderItemId": 350, "productId": 94429, "name": "BXG10 Desktop Processor", "sku": "BXG10",
          "image": "4/product_images/94429/primary.jpg",
          "imageUrl": "https://<bucket>.s3.amazonaws.com/4/product_images/94429/primary.jpg",
          "unitPrice": 74.68, "quantity": 1, "refundedQuantity": null },
        { "orderItemId": 353, "productId": 94604, "name": "BXG100 Desktop Processor", "sku": "BXG100",
          "image": "4/product_images/94604/primary.jpg",
          "imageUrl": "https://<bucket>.s3.amazonaws.com/4/product_images/94604/primary.jpg",
          "unitPrice": 200, "quantity": 3, "refundedQuantity": null }
      ],
      "refunds": [],
      "createdAt": "2026-12-02 21:42:18",
      "createdAtIso": "2026-12-02T21:42:18+00:00",
      "updatedAtIso": "2026-12-02T21:42:18+00:00",
      "staffNotes": null,
      "customer": { "customerId": 107, "name": "Ulric Bentley", "email": "ulric@example.com" },
      "suggestedRefundItems": [
        { "itemType": "PRODUCT", "itemId": 350, "quantity": 1 },
        { "itemType": "PRODUCT", "itemId": 353, "quantity": 3 }
      ],
      "availableStatuses": [ "Pending", "Received", "Return Authorized", "Item(s) Repaired", "Item(s) Refunded", "Request Rejected", "Cancelled" ]
    }
  ],
  "meta": {
    "currentPage": 1,
    "lastPage": 9,
    "perPage": 1,
    "total": 9,
    "statuses": [ "Pending", "Received", "Return Authorized", "Item(s) Repaired", "Item(s) Refunded", "Request Rejected", "Cancelled" ]
  }
}
```

More query examples:

- `?keyword=600064`
- `?keyword=ulric@example.com`
- `?returnIdFrom=1&returnIdTo=3&sortBy=date`
- `?dateRange=custom&dateFrom=2026-12-01&dateTo=2026-12-18`

An invalid filter returns `422`:

```json
{ "status": false, "message": "The selected status is invalid.", "errors": { "status": [ "The selected status is invalid." ] } }
```

---

### 10.6 Return statuses

`GET /api/dashboard/return-requests/statuses` (no body)

Response `200`:

```json
{
  "status": true,
  "message": "Return statuses retrieved.",
  "data": [ "Pending", "Received", "Return Authorized", "Item(s) Repaired", "Item(s) Refunded", "Request Rejected", "Cancelled" ]
}
```

---

### 10.7 Return request detail

`GET /api/dashboard/return-requests/22` (no body)

Response `200`, for an item-level return made with
`POST /web/returns/order/{n}`:

```json
{
  "status": true,
  "message": "Return request retrieved.",
  "data": {
    "id": 22,
    "orderId": "600216",
    "orderNumber": "600216",
    "orderStatus": "Shipped",
    "status": "Received",
    "reason": "Received wrong product",
    "returnAction": "Repair",
    "comments": "Box was damaged",
    "isWholeOrder": false,
    "currencyCode": "USD",
    "currencySymbol": "$",
    "items": [
      { "orderItemId": 501, "productId": 94429, "name": "BXG10 Desktop Processor", "sku": "BXG10",
        "image": "4/product_images/94429/primary.jpg",
        "imageUrl": "https://<bucket>.s3.amazonaws.com/4/product_images/94429/primary.jpg",
        "unitPrice": 98.49, "quantity": 1, "refundedQuantity": 0 }
    ],
    "refunds": [],
    "createdAt": "2026-12-18 17:20:00",
    "createdAtIso": "2026-12-18T17:20:00+00:00",
    "updatedAtIso": "2026-12-18T17:25:00+00:00",
    "staffNotes": "Items checked in",
    "customer": { "customerId": 1438, "name": "Ahmed Raza", "email": "ahmed.raza@example.com" },
    "suggestedRefundItems": [ { "itemType": "PRODUCT", "itemId": 501, "quantity": 1 } ],
    "availableStatuses": [ "Pending", "Received", "Return Authorized", "Item(s) Repaired", "Item(s) Refunded", "Request Rejected", "Cancelled" ]
  }
}
```

Not found, `404`:

```json
{ "status": false, "message": "Return request not found." }
```

---

### 10.8 Update return status or staff note

`PATCH /api/dashboard/return-requests/22`

```json
{ "status": "Received", "staffNotes": "Items checked in", "notifyCustomer": true }
```

Send only what changes:

- `{ "status": "Return Authorized" }`
- `{ "staffNotes": "Waiting for courier" }`
- `{ "status": "Request Rejected", "notifyCustomer": false }`

Response `200`:

```json
{
  "status": true,
  "message": "Return request updated.",
  "data": {
    "id": 22,
    "orderId": "600216",
    "orderNumber": "600216",
    "orderStatus": "Shipped",
    "status": "Received",
    "reason": "Received wrong product",
    "returnAction": "Repair",
    "comments": "Box was damaged",
    "isWholeOrder": false,
    "currencyCode": "USD",
    "currencySymbol": "$",
    "items": [
      { "orderItemId": 501, "productId": 94429, "name": "BXG10 Desktop Processor", "sku": "BXG10",
        "image": "4/product_images/94429/primary.jpg",
        "imageUrl": "https://<bucket>.s3.amazonaws.com/4/product_images/94429/primary.jpg",
        "unitPrice": 98.49, "quantity": 1, "refundedQuantity": 0 }
    ],
    "refunds": [],
    "createdAt": "2026-12-18 17:20:00",
    "createdAtIso": "2026-12-18T17:20:00+00:00",
    "updatedAtIso": "2026-12-18T17:25:00+00:00",
    "staffNotes": "Items checked in",
    "customer": { "customerId": 1438, "name": "Ahmed Raza", "email": "ahmed.raza@example.com" },
    "suggestedRefundItems": [ { "itemType": "PRODUCT", "itemId": 501, "quantity": 1 } ],
    "availableStatuses": [ "Pending", "Received", "Return Authorized", "Item(s) Repaired", "Item(s) Refunded", "Request Rejected", "Cancelled" ]
  }
}
```

Errors (`422`):

```json
{ "status": false, "message": "The selected status is invalid.", "errors": { "status": [ "The selected status is invalid." ] } }
```

```json
{ "status": false, "message": "Send a status or staffNotes.", "errors": { "status": [ "Send a status or staffNotes." ] } }
```

---

### 10.9 Delete return requests

`DELETE /api/dashboard/return-requests`

```json
{ "ids": [ 21, 22 ] }
```

Response `200`:

```json
{ "status": true, "message": "2 return request(s) deleted.", "data": { "deletedIds": [ 21, 22 ] } }
```

Validation error, `422`:

```json
{ "status": false, "message": "The ids field is required.", "errors": { "ids": [ "The ids field is required." ] } }
```

---

### 10.10 Return settings (existing API)

`GET /api/dashboard/order-returns/settings` (no body)

Response `200`:

```json
{
  "status": true,
  "message": "Return settings retrieved successfully",
  "data": {
    "id": 1,
    "storeId": 4,
    "returnsEnabled": true,
    "returnInstructions": "Please contact support before returning.",
    "returnReasons": [ "Received wrong product", "Wrong product ordered", "Not satisfied with the product", "There was a problem with the product" ],
    "returnActions": [ "Repair", "Replacement", "Store credit" ],
    "useDefaultReasonsActions": true,
    "allowStoreCredits": true,
    "notifyNewReturn": true,
    "notifyCustomerConfirmation": true,
    "notifyStatusChange": true,
    "createdAt": "2026-11-04T00:12:58.000000Z",
    "updatedAt": "2026-11-04T00:12:58.000000Z"
  }
}
```

`POST /api/dashboard/order-returns/settings`

```json
{
  "returnsEnabled": true,
  "returnInstructions": "Contact support before sending items back.",
  "returnReasons": [ "Too small", "Too large", "Damaged" ],
  "returnActions": [ "Exchange", "Repair", "Store credit" ],
  "useDefaultReasonsActions": false,
  "allowStoreCredits": false,
  "notifyNewReturn": true,
  "notifyCustomerConfirmation": true,
  "notifyStatusChange": true
}
```

Response `200`:

```json
{
  "status": true,
  "message": "Return settings updated successfully",
  "data": {
    "id": 1,
    "storeId": 4,
    "returnsEnabled": true,
    "returnInstructions": "Contact support before sending items back.",
    "returnReasons": [ "Too small", "Too large", "Damaged" ],
    "returnActions": [ "Exchange", "Repair", "Store credit" ],
    "useDefaultReasonsActions": false,
    "allowStoreCredits": false,
    "notifyNewReturn": true,
    "notifyCustomerConfirmation": true,
    "notifyStatusChange": true,
    "createdAt": "2026-11-04T00:12:58.000000Z",
    "updatedAt": "2026-12-18T17:30:00.000000Z"
  }
}
```

With these settings, the storefront form (10.11) shows the reasons
`["Too small", "Too large", "Damaged"]` and the actions
`["Exchange", "Repair"]`. "Store credit" is hidden because store credits are
off.

---

### 10.11 Storefront: return form

`GET /api/web/returns/order/600216` (no body)

Response `200`:

```json
{
  "status": true,
  "message": "Returnable items retrieved.",
  "data": {
    "orderId": "600216",
    "orderNumber": "600216",
    "orderStatus": "Shipped",
    "currencyCode": "USD",
    "currencySymbol": "$",
    "isReturnable": true,
    "notReturnableReason": null,
    "returnInstructions": "Please contact support before returning.",
    "returnReasons": [ "Received wrong product", "Wrong product ordered", "Not satisfied with the product", "There was a problem with the product" ],
    "returnActions": [ "Repair", "Replacement", "Store credit" ],
    "items": [
      { "orderItemId": 501, "productId": 94429, "name": "BXG10 Desktop Processor", "sku": "BXG10",
        "image": "4/product_images/94429/primary.jpg",
        "imageUrl": "https://<bucket>.s3.amazonaws.com/4/product_images/94429/primary.jpg",
        "unitPrice": 98.49,
        "quantityOrdered": 2, "quantityReturned": 0, "quantityReturnable": 2 }
    ]
  }
}
```

Response `200` when nothing is left to return (real response for order
600064):

```json
{
  "status": true,
  "message": "Returnable items retrieved.",
  "data": {
    "orderId": "600064",
    "orderNumber": "600064",
    "orderStatus": "Completed",
    "currencyCode": "USD",
    "currencySymbol": "$",
    "isReturnable": false,
    "notReturnableReason": "Every item of this order has already been returned.",
    "returnInstructions": "Please contact support before returning.",
    "returnReasons": [ "Received wrong product", "Wrong product ordered", "Not satisfied with the product", "There was a problem with the product" ],
    "returnActions": [ "Repair", "Replacement", "Store credit" ],
    "items": [
      { "orderItemId": 350, "productId": 94429, "name": "BXG10 Desktop Processor", "sku": "BXG10",
        "image": "4/product_images/94429/primary.jpg",
        "imageUrl": "https://<bucket>.s3.amazonaws.com/4/product_images/94429/primary.jpg",
        "unitPrice": 74.68,
        "quantityOrdered": 1, "quantityReturned": 1, "quantityReturnable": 0 }
    ]
  }
}
```

Other values of `notReturnableReason`:

- "Returns are not enabled for this store."
- "Items can be returned once the order has shipped."
- "Items of a refunded order cannot be returned."

Not the shopper's order, or not signed in, `404`:

```json
{ "status": false, "message": "Order not found." }
```

---

### 10.12 Storefront: submit a return

`POST /api/web/returns/order/600216`

```json
{
  "items": [ { "orderItemId": 501, "quantity": 1 } ],
  "reason": "Received wrong product",
  "returnAction": "Repair",
  "comments": "Box was damaged"
}
```

Response `201`:

```json
{
  "status": true,
  "message": "Return request submitted successfully.",
  "data": {
    "id": 22,
    "orderId": "600216",
    "orderNumber": "600216",
    "orderStatus": "Shipped",
    "status": "Pending",
    "reason": "Received wrong product",
    "returnAction": "Repair",
    "comments": "Box was damaged",
    "isWholeOrder": false,
    "currencyCode": "USD",
    "currencySymbol": "$",
    "items": [
      { "orderItemId": 501, "productId": 94429, "name": "BXG10 Desktop Processor", "sku": "BXG10",
        "image": "4/product_images/94429/primary.jpg",
        "imageUrl": "https://<bucket>.s3.amazonaws.com/4/product_images/94429/primary.jpg",
        "unitPrice": 98.49, "quantity": 1, "refundedQuantity": 0 }
    ],
    "refunds": [],
    "createdAt": "2026-12-18 17:20:00",
    "createdAtIso": "2026-12-18T17:20:00+00:00",
    "updatedAtIso": "2026-12-18T17:20:00+00:00"
  }
}
```

Errors (`422`):

```json
{ "status": false, "message": "Only 1 of this item can be returned.", "errors": { "items.0.quantity": [ "Only 1 of this item can be returned." ] } }
```

```json
{ "status": false, "message": "Choose a return reason.", "errors": { "reason": [ "Choose a return reason." ] } }
```

```json
{ "status": false, "message": "Choose one of: Repair, Replacement, Store credit.", "errors": { "returnAction": [ "Choose one of: Repair, Replacement, Store credit." ] } }
```

```json
{ "status": false, "message": "Choose at least one item and quantity to return.", "errors": { "items": [ "Choose at least one item and quantity to return." ] } }
```

```json
{ "status": false, "message": "Returns are not enabled for this store.", "errors": { "orderId": [ "Returns are not enabled for this store." ] } }
```

```json
{ "status": false, "message": "The items field is required.", "errors": { "items": [ "The items field is required." ] } }
```

---

### 10.13 Storefront: my returns

`GET /api/web/returns?page=1&perPage=20` (no body)

Response `200`:

```json
{
  "status": true,
  "message": "Return requests retrieved.",
  "data": [
    {
      "id": 22,
      "orderId": "600216",
      "orderNumber": "600216",
      "orderStatus": "Shipped",
      "status": "Received",
      "reason": "Received wrong product",
      "returnAction": "Repair",
      "comments": "Box was damaged",
      "isWholeOrder": false,
      "currencyCode": "USD",
      "currencySymbol": "$",
      "items": [
        { "orderItemId": 501, "productId": 94429, "name": "BXG10 Desktop Processor", "sku": "BXG10",
          "image": "4/product_images/94429/primary.jpg",
          "imageUrl": "https://<bucket>.s3.amazonaws.com/4/product_images/94429/primary.jpg",
          "unitPrice": 98.49, "quantity": 1, "refundedQuantity": 0 }
      ],
      "refunds": [],
      "createdAt": "2026-12-18 17:20:00",
      "createdAtIso": "2026-12-18T17:20:00+00:00",
      "updatedAtIso": "2026-12-18T17:25:00+00:00"
    }
  ],
  "meta": { "currentPage": 1, "lastPage": 1, "total": 1 }
}
```

`GET /api/web/returns/22` (no body)

Response `200`: `data` is the same object as one entry above.

```json
{ "status": true, "message": "Return request retrieved.", "data": { "id": 22, "orderNumber": "600216", "status": "Received" } }
```

Not found, `404`:

```json
{ "status": false, "message": "Return request not found." }
```

---

### 10.14 Storefront: refunds of my order

`GET /api/web/refunds/order/600106` (no body)

Response `200`: the same as 10.4, without `userId`.

```json
{
  "status": true,
  "message": "Order refunds retrieved.",
  "data": {
    "orderId": "600106",
    "orderNumber": "600106",
    "status": "Partially Refunded",
    "currencyCode": "USD",
    "currencySymbol": "$",
    "orderTotal": 428.23,
    "refundedAmount": 1,
    "availableFunds": 427.23,
    "refunds": [
      {
        "id": 1,
        "orderId": "600106",
        "returnRequestId": null,
        "reason": "Partial refund",
        "totalAmount": 1,
        "totalTax": 0,
        "usesMerchantOverrideValues": false,
        "returnedToStock": false,
        "currencyCode": "USD",
        "createdAt": "2026-12-18 16:24:52",
        "createdAtIso": "2026-12-18T16:24:52+00:00",
        "items": [
          { "itemType": "ORDER", "itemId": null, "productId": null, "name": "Order level refund",
            "quantity": null, "requestedAmount": 1, "returnedToStock": false }
        ],
        "payments": [
          { "id": 1, "providerId": "stripe", "providerDescription": "Credit Card (via Stripe)",
            "amount": 1, "offline": false, "action": "refund", "isDeclined": false,
            "declinedMessage": null, "transactionId": "re_3Uk85bQGYDEwUNjE0WyEBITq" }
        ]
      }
    ]
  }
}
```

Not the shopper's order, `404`:

```json
{ "status": false, "message": "Order not found." }
```

---

### 10.15 Errors on every endpoint

Not signed in, `401`:

```json
{ "message": "Unauthenticated." }
```

Missing permission (dashboard), `403`: the existing permission-middleware
response.

Unexpected server error on the refund endpoints, `500`:

```json
{ "status": false, "message": "Refund failed.", "error": "<details>" }
```
