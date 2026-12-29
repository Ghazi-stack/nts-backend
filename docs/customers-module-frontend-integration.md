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
| `storeCreditAvailable` | The customer's balance usable on this checkout. 0 for guests, and 0 when the checkout currency is not the store default currency. |
| `storeCreditBalance` | New: the customer's balance, in the store default currency (also when it cannot be used). |
| `storeCreditCurrencyCode` | New: the store default currency code, the only currency store credit works in. |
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

### 3.2.1 Only in the default currency (29 December 2026)

As BigCommerce ("Store credit in default currency"), store credit is kept in the store default currency and works only when the checkout is charged in that currency. Credit given while the default was USD is used only by a USD checkout.

- Checkout in another transactional currency (GBP, EUR): `storeCreditAvailable` is 0 and `useStoreCredit: true` does nothing. Hide the checkbox and, when `storeCreditBalance > 0`, show for example "Store credit can be used only in USD" (`storeCreditCurrencyCode`).
- Display-only currency: the order is charged in the default currency, so store credit works. Show the credit line with the new `displayStoreCreditAmount` (credit in the display currency), as BigCommerce shows "Store credit -₹2,437.80" with "You will be charged … (GBP)".
- Header / account banner "X STORE CREDIT": as BigCommerce, show it only when the shopper's currency is the default one or display-only. Hide it for another transactional currency.
- Checked on live BigCommerce, 29 December 2026: GBP default applies credit; INR display-only applies it, converted for display; USD and EUR (their own transacting currency) show no checkbox and no credit line. The admin shows the same number with the new default symbol after a default-currency change, with no conversion.
- A refund paid as store credit is converted to the default currency at the order's exchange rate (unchanged).
- Do not change the store's default currency: the balance is a plain number and would then read in the new currency.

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

**Storefront `GET /api/web/orders/order-detail?orderId=…` (added 29 December 2026).** This endpoint does not use `OrderResource`. It now returns these new keys in `data`. All existing keys are unchanged.

| Key | Meaning |
|---|---|
| `storeCreditAmount` | What store credit paid of this order, in the order currency (`currencyCode`). 0 when none. |
| `displayStoreCreditAmount` | The same amount in the display currency (`displayCurrencyCode`). |
| `storeCreditUsedDefaultCurrency` | What was taken off the customer's balance, in the store default currency. |
| `storeCreditBalance` | The customer's balance left now, in the store's default currency. Same value as `customer.storeCredit`. `null` for a guest order. |
| `storeCreditCurrencyCode` / `storeCreditCurrencySymbol` | The currency of `storeCreditUsedDefaultCurrency` and `storeCreditBalance` (the store default, for example `EUR` / `€`). |

Example: €200 credit, order in GBP fully paid by credit:
`"totalAmount": "0.000000", "storeCreditAmount": 164.58, "storeCreditUsedDefaultCurrency": 164.58, "storeCreditBalance": 35.42, "storeCreditCurrencyCode": "EUR"`.
Show "Store credit −£164.58" in the order summary and "Remaining store credit: €35.42".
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

## 5. Customer Groups (CUS-002/004, 28 December 2026)

BigCommerce Customers > Customer Groups. Built from BigCommerce's own customer group spec (v2 `customer_groups`) and its "Price Order of Operations" page. The test store's plan has no Customer Groups, so this could not be compared live.

**Needs** tenant migration `2026_12_28_000002_create_customer_groups_table`. Until it runs, these endpoints answer 503 and nothing else changes. The migration also adds every group name that customers or price lists already use, so existing groups appear straight away.

A customer still belongs to a group by name (`customerGroup`). Price lists and promotions also match groups by name. A rename is carried over to customers, price lists and promotions.

### 5.1 Endpoints

| Method | Path | Permission |
|---|---|---|
| GET | `/api/dashboard/customer-groups?search=&page=&perPage=` | Manage customers (`all_customers`) |
| GET | `/api/dashboard/customer-groups/{id}` | `all_customers` |
| POST | `/api/dashboard/customer-groups` | Edit customers (`edit_customers`) |
| PUT | `/api/dashboard/customer-groups/{id}` (send only what changes) | `edit_customers` |
| DELETE | `/api/dashboard/customer-groups/{id}`, or `/api/dashboard/customer-groups` with body `{"ids": [1, 2]}` (bulk delete) | `edit_customers` |

### 5.2 Group object (request and response)

```json
{
  "id": 3,
  "name": "Wholesale",
  "isDefault": false,
  "isGroupForGuests": false,
  "categoryAccess": { "type": "all", "categories": [] },
  "discountRules": [
    { "type": "all", "method": "percent", "amount": 10 },
    { "type": "category", "method": "fixed", "amount": 5, "categoryId": 12, "includeSubcategories": true },
    { "type": "product", "method": "price", "amount": 49.99, "productId": 120 }
  ],
  "priceListId": 2,
  "customerCount": 14,
  "createdAt": "…",
  "updatedAt": "…"
}
```

- `name`: required and unique in the store (case is ignored).
- `isDefault` = **"Default group for new customers"**. Customers who sign up on the storefront join it. So does a customer added in the dashboard when no group is sent. Only one group can be the default: setting it on one group clears it on the others.
- `isGroupForGuests` = **"Group for guests"**. Shoppers who are not signed in get this group's pricing (discounts, price list, promotions). Only one group can have it.
- `discountRules` (the group discount). Send the whole list each time; `[]` removes every rule.
  - `type`:
    - `all`: store-wide; at most one.
    - `category`: needs `categoryId`. `includeSubcategories` defaults to true; send false for "products in this category only".
    - `product`: needs `productId` (its variants are covered too).
  - `method`:
    - `percent`: % off, 0–100.
    - `fixed`: that amount off.
    - `price`: a fixed price.
  - Amounts are in the store's default currency.
- `priceListId`: the group's price list, as in BigCommerce (one per group); `null` removes it. It is the same as assigning the list to the group on the Price lists page.
- `categoryAccess`: `type` is `all` (default), `specific` (send `categories`: category ids) or `none`. See 5.6 for what shoppers see.
  - The list is explicit: to allow a subcategory, send its id too. In the category tree UI, ticking a parent should tick its children.
- 422 errors are keyed by field, for example `discountRules.1.categoryId` or `name`.

### 5.3 How prices change (storefront and checkout)

Applied in BigCommerce's order. The catalog price comes first, then the sale price. **The group discount** comes next, then bulk pricing (its tiers use the group price), then modifiers.

- The most specific rule decides: a **product** rule wins over a **category** rule, which wins over the **store-wide** rule. If several category rules match a product, the lowest price counts.
- When the product is on sale, the discount comes off the sale price.
- A **price list record replaces the group discount** for that product (BigCommerce: price lists override everything before them).
- A signed-in customer without a group pays catalog prices. Guests do too, unless a "group for guests" exists.

Product price responses (`ProductPricing` fields) gain `customerGroupDiscount`: the amount per unit the group discount took off (null when none). `calculatedPrice` already includes the discount. order-calculate and place-order use the same prices; no new request key is needed.

### 5.4 Customers in groups

- Add customer / update customer accept **`customerGroupId`** (the dropdown's group id). It wins over `customerGroup`. On update, `customerGroupId: null` removes the group. An unknown id returns 422 `customerGroupId`.
- `customerGroup` (a name) still works as before. A new name becomes a group automatically.
- On Add customer, when neither key is sent, the default group is used. For "No group" send `customerGroupId: null`.
- get-customer, the customer list rows and CustomerResource now include `customerGroupId`.
- The customer list's "View customers" link for a group: `get-customers?customerGroupId={id}`. The existing `customerGroup={name}` filter is still there.
- `GET /api/dashboard/orders/customer-groups` (the Add order dropdown) now also lists groups without customers.

### 5.5 Delete

As in BigCommerce:
- The group's customers stay, without a group.
- Its price list is no longer assigned to it.
- It is removed from promotions that target it.

### 5.6 Category access on the storefront

For shoppers in a group with `specific` or `none` access (signed-in members, and guests when the group is the "group for guests"):

- **Categories** outside the list are hidden:
  - the category tree (`/api/web/categories/get-categories`) leaves them out, together with their subcategories;
  - the category pages (`categories/{id}`, `categories/slug/{slug}`) answer 404;
  - the category filter (`category-filter`) and search results drop them.
- **Products** are shown only when at least one of their categories is in the list. A product in no category at all stays visible. A variant follows its product.
  - Lists hide the other products. This covers the product list, search, featured, related, by brand, popular, recently ordered, new this week, recently viewed and compare.
  - The product page (`get-product/{sku}`, `get-product-by-url/...`) answers 404 for them.
  - Add to cart (`add-cart`, `add-by-sku`), the option selection and the wishlist refuse them with 404.
- The dashboard is never restricted. Groups with `all` access, customers without a group and guests (when no group for guests is set) see everything, as before.

The frontend needs no change for this: endpoints simply return fewer items, or 404. Show the normal "not found" page for a 404.

Not covered:
- the XML sitemap (it still lists every visible product);
- place-order called directly with a hidden product id (normal shoppers cannot reach it, because the product cannot be opened or added to the cart).

## 6. Already supported by the backend (frontend only)

- **Store credit field (CUS-005/006):** `storeCredit` on add-customer, update-customer, get-customer and the customer list.
- **Customer list filters (CUS-008):** `get-customers` accepts `creditFrom`, `creditTo`, `customerGroup`, the join-date filters, the order-count filters (section 4) and `search`. Each row has `storeCredit` and the join date.
- **Several addresses on Add customer (CUS-009):** `addresses[]` with `addressLine1` (required), `addressLine2`, `city`, `state`, `zip`, `country`, `firstName`, `lastName`, `phone`, `companyName`, `type` and `isDefault`.
- **Email/password pre-filled on Add customer (CUS-001):** the browser's autofill. Set `autocomplete="off"` on the email field and `autocomplete="new-password"` on both password fields.
- **Order heading on a forbidden order page (CUS-011):** the API returns only `"Order not found or access denied"`. The order number shown comes from the page URL; show a generic message instead.
