# Customers module: frontend integration (BigCommerce parity)

QA list "Customers" (CUS-001 … CUS-012). This file lists the backend changes; existing keys are unchanged.

## 1. Add customer: `POST /api/dashboard/customers/add-customer` (24 December 2026)

**Notes (CUS-010).** New optional field `notes` (text), the same field `update-customer` already accepts. It is returned as `data.notes`.

**Password is optional (CUS-003), as in BigCommerce.**

- Leave `password` and `password_confirmation` out: the customer is created **with a login**. The customer sets their own password:
  - through the "Set Your Password" link in the welcome email, when the store's "Account created" email is enabled, or
  - through "Forgot password" on the storefront.
- When a password is sent, it needs at least 8 characters (the same rule as edit customer and registration) and `password_confirmation`. A shorter one returns 422 `errors.password`.
- If a login with this email already exists in the store, it is kept. No second login is created.
- Frontend: make the Password and Confirm password fields optional on the Add customer form.

## 2. Export: `GET /api/dashboard/customers/export` (24 December 2026)

New optional `format` (CUS-012):

| `format` | File |
|---|---|
| none or `csv` | `customers.csv` (unchanged) |
| `xml` | `customers.xml` |
| anything else | 422 `"format must be csv or xml."` |

The XML has the same columns and values as the CSV: one `<customer>` element per customer inside `<customers>`. Each column is an element named after its CSV heading (`<Customer_ID>`, `<First_Name>`, `<Last_Name>`, `<Company>`, `<Email>`, `<Phone>`, `<Notes>`, `<Store_Credit>`, `<Customer_Group>`, `<Date_Joined>`, `<Addresses>`, `<Receive_Review_Abandoned_Cart_Emails>`, `<Tax_Exempt_Category>`). `customer_ids[]` works as before.

## 3. Store credit at checkout (CUS-005/006, 28 December 2026)

Works like BigCommerce: a signed-in customer's store credit pays part or all of an order. It is applied after shipping, handling, promotions, the coupon and gift certificates, and never for more than what is left to pay.

**Needs the tenant migration `2026_12_28_000001_add_store_credit_to_checkout`.** Until it has run, store credit is never applied and every response below shows `storeCreditAvailable: 0`. Checkout keeps working as before.

### 3.1 Show the balance (storefront)

`GET /api/web/customer-profile` already returns `data.storeCredit`, the balance in the store's default currency.

- Show it in the header and on the account page, for example "$20.00 USD STORE CREDIT".
- Hide it when the balance is 0, as BigCommerce does.

### 3.2 Checkout: `POST /api/web/orders/order-calculate`

New optional request key `useStoreCredit` (boolean, default `false`). Without it the total is calculated exactly as before.

New response keys (always present):

| Key | Meaning |
|---|---|
| `storeCreditAvailable` | The customer's balance in the checkout currency. 0 for guests. |
| `storeCreditAmount` | What store credit pays of this order. 0 unless `useStoreCredit` is true. |
| `useStoreCredit` | True when store credit was applied. |

When store credit is applied, `amount` and `amountDecimal` are already reduced by it.

What the frontend does:
1. On the payment step, when `storeCreditAvailable > 0`, show a checkbox "Apply $X store credit to order", where X is `storeCreditAvailable`.
2. Tick the checkbox by default, as BigCommerce does. Send `useStoreCredit: true` and call order-calculate again whenever the checkbox changes.
3. In the order summary, show the line "Store credit −$`storeCreditAmount`", then the new total `amountDecimal`.
4. If `amount` is 0, store credit covers the whole order. Hide the payment methods and place the order with `paymentMethodCode: "store_credit"` (step 3.3).

Example:
```json
// request (other keys as today)
{ "useStoreCredit": true, "products": [{ "product_id": 95145, "quantity": 1 }], "isMultiAddress": false, "selectedCurrency": { "id": 1 } }
// response data (new keys)
{ "amount": 1500, "amountDecimal": 15, "storeCreditAvailable": 20, "storeCreditAmount": 20, "useStoreCredit": true }
```

### 3.3 Place order: `POST /api/web/orders/place-order`

- Send the same `useStoreCredit` value that order-calculate used. Send `amount` from order-calculate, which already has the store credit taken off.
- **Part of the order:** use any payment method as usual (card, cash on delivery, and so on). The card is charged only the rest.
- **The whole order:** send `paymentMethodCode: "store_credit"`, `paymentMethod: "Store Credit"` and `amount: 0`. The order is saved with the payment method "Store Credit" and status Awaiting Fulfillment.
  - `store_credit` with a total above 0 returns 422 `reason: "payment_required"`.
- The balance is taken off only when the order is placed. If a payment fails, nothing is taken.
- If the balance changed after order-calculate, the request returns 422. The reason is `"store_credit_changed"`, or `"Amount mismatch"` if the total no longer matches. Call order-calculate again and show the new total.
- Express checkout (Apple Pay / Google Pay buttons) does not apply store credit, the same as gift certificates. Do not send `useStoreCredit` there.

### 3.4 Order details (dashboard and storefront)

Every order response from `OrderResource` has two new keys:

| Key | Meaning |
|---|---|
| `storeCreditAmount` | What store credit paid, in the order currency. 0 when none. |
| `paymentMethodDisplay` | The payment method as BigCommerce shows it, for example `"Cash on delivery / Store Credit ($20.00)"`. `null` when no store credit was used. Show it in place of the payment method when it is not null. |

- `totalAmount` is what is left to pay with the payment method. BigCommerce's order list also shows this net total.
- The invoice PDF and the order-placed email show a "Store credit −$20.00" line.
- The orders export column "Store Credit Redeemed" now holds the amount. It used to be always 0.
- The order timeline has the event `store_credit_redeemed` ("Paid with store credit").

### 3.5 Refunds (dashboard)

- The refund quote counts the store credit part too: `availableFunds` is the payment plus the store credit.
- To do a full refund like BigCommerce, split it:
  - the payment part (for example Cash on delivery $15), and
  - "Store Credit" $20 back to the balance.
  - Staff can also choose to give everything back as store credit.
- If the card was only authorized (not captured), a full refund voids the card part and the store credit part goes back as store credit.

### 3.6 Cancelled orders

Like BigCommerce (checked live on order #235), cancelling an order does **not** give the store credit back. The order still shows "… / Store Credit ($20.00)" after it is cancelled. Only a refund returns store credit (section 3.5).

## 4. Customer list filters (CUS-008, 28 December 2026)

`GET /api/dashboard/customers/get-customers` now has the BigCommerce "Filters" panel fields. Everything already there works as before. That includes `ordersFrom` / `ordersTo`, which is an order-NUMBER range, not a count.

**Date joined:** `dateJoined`

| Value | Meaning |
|---|---|
| `last_24_hours`, `today`, `yesterday`, `last_7_days`, `last_30_days` | unchanged |
| `this_month` (new) | from the 1st of this month until today |
| `this_year` (new) | from 1 January until today |
| `custom` (new) | send `dateJoinedFrom` and/or `dateJoinedTo` as `YYYY-MM-DD`; both days are included |

Days follow the store's timezone.

**Number of orders (new):** `orderCountFrom` and/or `orderCountTo`, whole numbers of 0 or more. Only placed orders count; drafts do not (this is the same number as the list's Orders column). `orderCountTo=0` returns customers with no orders.

All filters can be combined, for example `?dateJoined=custom&dateJoinedFrom=2026-01-01&dateJoinedTo=2026-06-30&orderCountFrom=1&creditFrom=10`.

**Errors (HTTP 422, `{ "status": false, "message": "..." }`):**
- unknown `dateJoined`;
- `custom` without a date;
- a date that is not a real `YYYY-MM-DD`;
- From after To (dates or counts);
- a negative or non-whole order count.

## 5. Already supported by the backend (frontend only)

- **Store credit field (CUS-005/006):** `storeCredit` on add-customer, update-customer, get-customer and the customer list.
- **Customer list filters (CUS-008):** `get-customers` accepts `creditFrom`, `creditTo`, `customerGroup`, the join-date filters, the order-count filters (section 4) and `search`. Each row has `storeCredit` and the join date.
- **Several addresses on Add customer (CUS-009):** `addresses[]` with `addressLine1` (required), `addressLine2`, `city`, `state`, `zip`, `country`, `firstName`, `lastName`, `phone`, `companyName`, `type` and `isDefault`.
- **Email/password pre-filled on Add customer (CUS-001):** the browser's autofill. Set `autocomplete="off"` on the email field and `autocomplete="new-password"` on both password fields.
- **Order heading on a forbidden order page (CUS-011):** the API returns only `"Order not found or access denied"`. The order number shown comes from the page URL; show a generic message instead.
