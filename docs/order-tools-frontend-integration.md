# Order tools: frontend integration

Dashboard endpoints for the order features that were missing compared with BigCommerce. All paths are under
`/api/dashboard`, need the usual dashboard token and store header, and use camelCase keys. Nothing that existed was
renamed or removed. Run the tenant migration `2026_12_20_000001_create_order_tools_tables` on every store first.

## 1. Search and lists

`GET orders/search-options` fills the Search page selects: `statuses`, `channels`, `shippingProviders`,
`shippingMethods`, `paymentMethods`, `coupons`, `dateTypes` and `deletedOrders`. Items are `{value, label}`, except `statuses`,
`shippingProviders` and `coupons`, which are plain strings. Fill the Payment method select from `paymentMethods`, not from the payment settings: it
includes "Manual payment". Send the chosen `value` as `paymentMethod` to `list-orders`.

`GET orders/list-orders` accepts these new parameters besides the existing ones:

| Parameter | Meaning |
|---|---|
| `viewId` | Apply a saved view. A parameter sent with it overrides the view's own value. Unknown view: `404`. |
| `status=On Backorder` | Orders placed with units on backorder, until they are completed or cancelled. |
| `channel` | `storefront` or a value from `search-options`. |
| `guestsWhoMayBeCustomers=true` | Guest orders whose email belongs to a customer. |

Each order returns `fraudStatus`, `fraudStatusLabel` and `isHighRisk` (also inside `payment`). Show a warning icon when
`isHighRisk` is true. `shippingZoneName` is the zone the rate came from (null for custom shipping). The value is `not_checked` for orders without a card payment.

## 2. Custom views

| Request | Body |
|---|---|
| `GET order-views` | Returns the views in `data` and the allowed filter names in `filters`. |
| `POST order-views`, `PUT order-views/{id}` | `name`, `filters` (object, at least one), optional `sortBy`, `sortDirection` |
| `DELETE order-views/{id}` | |

## 3. Export

| Request | Use |
|---|---|
| `GET order-exports/options` | `formats` (`csv`, `xml`), `columns` (`key`, `label`) and `templates`. |
| `POST order-exports` | Optional `format`, `templateId`, `columns[]`, `orderNumbers[]`, `saveToServer`, plus the list filters. Returns the file, or `201` with the saved file when `saveToServer` is true. |
| `GET order-exports`, `GET order-exports/{id}/download`, `DELETE order-exports/{id}` | Files saved on the server. |
| `POST order-exports/templates`, `PUT` and `DELETE order-exports/templates/{id}` | `name`, `format`, `columns[]`. |

`GET orders/export-orders` still returns the same CSV. It also accepts `format`, `templateId`, `columns` and `saveToServer`.

## 4. Add order

- **Clone.** `GET orders/{orderNumber}/clone` returns the data to prefill Add order: customer, currency, addresses,
  shipping, notes and products. Prices are today's catalog prices; `originalPrice` is what the old order charged.
  `unavailableProducts` counts items whose product no longer exists. Nothing is created until the form is submitted.
  `originalPrice` is already in the order's currency (`selectedCurrency`): do not multiply it by the exchange rate.
  `catalogPrice` is in the store's default currency and does need converting.
  A guest's order can be cloned and placed with `existing-customer`; it is saved as a guest order. A draft for a guest
  returns `422`, because a draft's cart link needs a customer account.
- **Custom product.** `POST orders/custom-products` with `name`, `price`, optional `sku`, `weight`. Use the returned
  `productId` as a normal order line. Custom products never appear in the catalog, product pickers or storefront.
- **Customer group.** `GET orders/customer-groups` returns the groups in use. Send `customerGroup` with
  `new-customer` or `existing-customer`.
- **Payment methods.** `GET orders/payment-options?currencyCode=GBP` lists every method with `isAvailable` and
  `unavailableReason`. Show the reason instead of hiding the method.
- **Multiple addresses.** `POST orders/existing-customer` accepts several `shippingDestinations`, each with `address`
  and `products`. They make **one order** with a consignment per address; see `multi-address-orders-frontend-integration.md`.
  `orders` in the response lists that order. A store whose database does not have the consignment tables yet still gets
  one order per address, all or none, with manual or offline payment only.

`order-calculate` (dashboard and storefront) returns two new lists. Both are empty when there is nothing to report.

- `stockWarnings[]`: `productId`, `sku`, `name`, `requestedQuantity`, `availableQuantity`, `backorderQuantity`,
  `isBlocking`, `message`. Placing the order fails when `isBlocking` is true.
- `addressWarnings[]`: a US ZIP code that belongs to another state. It is a warning only.

## 5. Inventory setting

The `allowBackorders` setting has been replaced by a backorder limit per product, as in BigCommerce. See
[backorders-frontend-integration.md](backorders-frontend-integration.md).

## 6. Tracking numbers

- `GET orders/tracking-numbers`: one row per shipment with a tracking number, including `trackingUrl`.
- `GET orders-tracking/tracking/export`: the same list as CSV. This route returned `500` before.
- `PUT shipments/update-shipment/{id}` accepts `notifyCustomer`. Send `false` to save a new tracking number without
  emailing the customer. The default is `true`.
- `GET shipments/export-csv?format=xml` downloads the shipments as `shipments.xml`. Without `format`, or with
  `format=csv`, it is the same CSV as before. The export dialog needs a CSV / XML choice, as in BigCommerce.

## 7. Gift certificates

| Request | Body |
|---|---|
| `GET gift-certificates`, `GET gift-certificates/{id}` | The detail includes `history[]`. |
| `POST gift-certificates` | `amount`; optional `currencyCode`, `code`, `status` (`pending`, `active`), sender and recipient name and email, `message`, `expiresAt` |
| `PATCH gift-certificates/{id}` | `status` (`pending`, `active`, `disabled`), `balance`, `note` and the fields above |
| `DELETE gift-certificates/{id}` | `409` once it has been used. Disable it instead. |

Not available yet: paying with a certificate at checkout, and emailing the certificate to its recipient.

## 8. Emails and invoices

- The order confirmation email includes the store's payment instructions (bank account, cash on delivery, check and
  so on). A shopper who browsed in a display-only currency also sees the total in it. Edited templates get both as well;
  a custom template needs no change.
- The invoice email prints the billing address. It printed the shipping address.

## 9. Customer sessions

`CUSTOMER_SINGLE_SESSION` (environment, default `true`) keeps the existing rule: a new sign-in signs the shopper out on
other devices. Set it to `false` to keep every device signed in for 24 hours.
