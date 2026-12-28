# Backorders API Guide

A backorder lets a customer buy more units than you have in stock. They pay now, and you ship the rest when new stock arrives.

This guide covers the new APIs, the changes to existing APIs, and what the frontend needs to show.
Examples only show the fields related to backorders. All other fields in the existing APIs are the same as before.

**Before you start**

- Run the migration `2026_12_24_000001_add_backorder_inventory` on every tenant. Backorders stay off until then.
- Every request needs the `X-Store-Hash` header. Dashboard requests also need the staff login token.

## 1. How it works

Every product has its own backorder settings:

| Field | Meaning |
|---|---|
| `currentStock` | Units you have on hand. |
| `safetyStock` | Units you keep aside and do not sell. |
| `backorderLimit` | How many units can be sold on backorder. `0` = off, `null` = unlimited. |
| `qtyBackordered` | Units already sold that you still owe to customers. |
| `availability` | `false` means the product cannot be bought, even if it is in stock. |

These fields are edited on the **Edit inventory** page, not in the product form. This is the same as BigCommerce: the product form only has Track inventory, Current stock and Low stock, plus an "Edit inventory" button.

The formula is:

> **Available to sell = current stock + backorder limit − qty backordered − safety stock**

Example: 6 in stock, backorder limit 10, nothing backordered yet, no safety stock. You can sell 16.

| Customer orders | Ready to ship | On backorder | Result |
|---|---|---|---|
| 5 | 5 | 0 | Normal order |
| 8 | 6 | 2 | Order accepted |
| 16 | 6 | 10 | Order accepted, this is the maximum |
| 17 | - | - | Refused with a `422` error |

Good to know:

- The limit is shared by all customers. It is not per order.
- Adding to cart does not reduce stock. Placing the order does.
- Products with "Track inventory" off can always be bought and never go on backorder.
- Digital products never go on backorder.

## 2. API list

**New**

| Method | Endpoint | Used for |
|---|---|---|
| GET | `/api/dashboard/inventory/items` | List stock and backorder values |
| PUT | `/api/dashboard/inventory/items` | Update many products at once |
| GET | `/api/dashboard/inventory/backorder-messages` | Options for the backorder message dropdown |
| POST | `/api/dashboard/inventory/backorder-messages` | Add a backorder message |
| GET | `/api/web/inventory/settings` | Storefront display settings |

**Changed: dashboard**

| Method | Endpoint | What changed |
|---|---|---|
| GET | `/api/dashboard/products/products-list` | Returns the backorder fields, new filters and sorting |
| GET, POST | `/api/dashboard/inventory/settings` | `allowBackorders` removed, new rules |
| GET | `/api/dashboard/orders/list-orders` | Returns backorder details |
| GET | `/api/dashboard/orders/show-order/{id}` | Returns backorder details |
| POST | `/api/dashboard/orders/order-calculate` | Returns `stockPositions` |
| PUT | `/api/dashboard/orders/update-order/{id}` | Same body. Now also updates backordered units |
| POST, PUT, DELETE | `/api/dashboard/order-items/...` | Same body. Now updates stock |

**Changed: storefront**

| Method | Endpoint | What changed |
|---|---|---|
| GET | `/api/web/products/products`, `/get-product/{slug}` and other product APIs | Return what can be sold |
| GET | `/api/web/cart/list` | Returns `stockPosition` for each item |
| POST, PUT | `/api/web/cart/add-cart`, `/api/web/cart/update/{id}` | New stock check |
| POST | `/api/web/orders/order-calculate` | Returns `stockPositions` |
| GET | `/api/web/orders/order-detail` | Returns backorder details |

---

## 3. New dashboard APIs

### Edit inventory page: load products

`GET /api/dashboard/inventory/items?productIds=7,8`

Send the id of one product (from the product form) or many (from the product list). You can also send `page` and `pageSize` (up to 250). Without `productIds` you get all products.

```json
{
  "status": true,
  "data": [
    {
      "productId": 7,
      "name": "Widget",
      "sku": "W-1",
      "trackInventory": true,
      "onHand": 6,
      "lowStock": 2,
      "bpn": "BIN-1",
      "safetyStock": 0,
      "backorderLimit": 10,
      "qtyBackordered": 0,
      "backorderMessageId": null,
      "availability": true,
      "unlimitedBackorder": false,
      "availableToSell": 16,
      "backorderMessage": "Ships in 2 weeks"
    }
  ],
  "pagination": { "total": 1, "page": 1, "pageSize": 10, "lastPage": 1 }
}
```

If `trackInventory` is `false`, the stock values are `null`. Show a dash (-) for them.

### Edit inventory page: save

`PUT /api/dashboard/inventory/items`

Send only the fields you want to change.

```json
{
  "items": [
    { "productId": 7, "adjustBy": 5, "backorderLimit": 20 },
    { "productId": 8, "onHand": 0, "backorderLimit": null, "safetyStock": 1 }
  ]
}
```

| Field | Notes |
|---|---|
| `productId` | Required |
| `adjustBy` | Adds to the current stock. Use a minus number to reduce it |
| `onHand` | Sets the exact stock. Do not send it together with `adjustBy` |
| `lowStock`, `safetyStock`, `qtyBackordered` | 0 or more |
| `backorderLimit` | 0 or more, or `null` for unlimited. An empty value (`""`) is also read as unlimited |
| `backorderMessageId` | A message id, or `null` for the default message |
| `availability` | `true` or `false` |
| `bpn` | Bin picking number |

Response: `status`, `message` ("Changes successfully saved") and `data`, the updated products in the same format as the list above.

If one product has an error, nothing is saved:

```json
{
  "message": "Product not found.",
  "errors": { "items.1.productId": ["Product not found."] }
}
```

**When new stock arrives**, update both numbers. For example, you owe 7 units and receive 20:

```json
{ "items": [{ "productId": 7, "onHand": 13, "qtyBackordered": 0 }] }
```

This is not automatic. Shipping an order does not reduce `qtyBackordered`.

### Backorder message dropdown

`GET /api/dashboard/inventory/backorder-messages`

Use this for the dropdown on the Edit inventory page. It returns the messages saved in Inventory settings.

```json
{
  "status": true,
  "data": [
    { "id": 1, "name": "Default", "message": "Ships in 2 weeks", "isDefault": true },
    { "id": 2, "name": "Long wait", "message": "Ships in 6 weeks", "isDefault": false }
  ]
}
```

If the product's `backorderMessageId` is `null`, select the message with `isDefault: true`.

When the user picks a message, save its `id` with the inventory API:

```json
{ "items": [{ "productId": 7, "backorderMessageId": 2 }] }
```

### Add a new message from the dropdown

`POST /api/dashboard/inventory/backorder-messages`

```json
{ "name": "Two weeks", "message": "Ships in 2 weeks" }
```

Response (`201`):

```json
{
  "status": true,
  "message": "Backorder message added.",
  "data": { "id": 2, "name": "Two weeks", "message": "Ships in 2 weeks", "isDefault": false }
}
```

Use the returned `id` as the product's `backorderMessageId`. A message can have up to 50 characters, and a store can have up to 10 messages.

---

## 4. Changed dashboard APIs

### Product list

`GET /api/dashboard/products/products-list`

Each product now also returns:

```json
{
  "currentStock": 6,
  "backorderLimit": 10,
  "qtyBackordered": 0,
  "canBackorder": true,
  "availableToSell": 16,
  "availableOnHand": 6,
  "availableForBackorder": 10,
  "unlimitedBackorder": false,
  "backorderMessage": "Ships in 2 weeks"
}
```

New filters: `backorderLimitMin`, `backorderLimitMax`, `qtyBackorderedMin`, `qtyBackorderedMax`, `availableToSellMin`, `availableToSellMax`.

New `sortBy` values: `backorderLimit`, `qtyBackordered`, `availableToSell`.

### CSV import and export

There is one new column: Backorder Message ID.

### Inventory settings

`GET /api/dashboard/inventory/settings`
`POST /api/dashboard/inventory/settings`

Example body for saving:

```json
{
  "autoAdjustStockOnRefundCancel": true,
  "showPreOrderInventory": false,
  "showQuantityOnHand": true,
  "showQuantityOnBackorder": true,
  "showBackorderMessage": true,
  "backorderMessages": [
    { "id": 1, "name": "Default", "message": "Ships in 2 weeks", "isDefault": true },
    { "name": "Long wait", "message": "Ships in 6 weeks", "isDefault": false }
  ],
  "showBackorderAvailabilityPrompt": true,
  "moreAvailableForBackorder": "More available for backorder",
  "showShippingExpectation": true,
  "shippingExpectationMessage": "We ship available items right away."
}
```

What changed:

- **`allowBackorders` is removed.** Please remove this switch from the settings page. Use `backorderLimit` on each product instead.
- `showPreOrderInventory` is new.
- `backorderMessages` replaces the whole list. Send the `id` of messages you want to keep. A message without an `id` is added as new.
- The default message cannot be deleted. Choose another default first.
- Products that used a deleted message go back to the default message.
- If you do not send a switch, it keeps its value. Before, it was turned off.
- `backorderMessages[].message` and `moreAvailableForBackorder` can have up to 50 characters, and `shippingExpectationMessage` up to 200. Longer text returns `422`.

### Orders

`GET /api/dashboard/orders/list-orders`
`GET /api/dashboard/orders/show-order/{id}`

Use `?status=On Backorder` to list only backorders. An order leaves this list when it is completed or cancelled.

New fields in each order:

```json
{
  "backorderShippingExpectationMessage": "We ship available items right away.",
  "products": [
    {
      "quantity": 8,
      "quantityReadyToShip": 6,
      "quantityBackordered": 2,
      "quantityBackorderedRefunded": 0,
      "backorderMessage": "Ships in 2 weeks"
    }
  ]
}
```

These numbers show what was true when the order was placed or last edited. They do not change when new stock arrives.

### Stock when an order changes

- **Quantity reduced or item removed:** the units come back, backordered units first.
- **Order cancelled:** the units come back only if `autoAdjustStockOnRefundCancel` is on.
- **Refund:** the same setting is the default.
- **`order-items` add, update and delete:** these now update stock for placed orders. If there is not enough stock, they return `422`.

---

## 5. Storefront APIs

### Display settings (new)

`GET /api/web/inventory/settings`

No login is needed. The merchant uses these settings to choose what customers can see.

```json
{
  "status": true,
  "data": {
    "stockLevelDisplay": null,
    "outOfStockMessage": null,
    "showOosOnListing": true,
    "showPreOrderInventory": false,
    "showQuantityOnHand": true,
    "showQuantityOnBackorder": true,
    "showBackorderMessage": true,
    "showBackorderAvailabilityPrompt": true,
    "backorderAvailabilityPrompt": "More available for backorder",
    "showShippingExpectation": true,
    "shippingExpectationMessage": "We ship available items right away."
  }
}
```

### Product (changed)

`GET /api/web/products/products`
`GET /api/web/products/get-product/{slug}`

New fields in each product:

```json
{
  "canBackorder": true,
  "availableToSell": 16,
  "availableOnHand": 6,
  "availableForBackorder": 10,
  "unlimitedBackorder": false,
  "backorderMessage": "Ships in 2 weeks"
}
```

| Field | Meaning |
|---|---|
| `canBackorder` | The customer can order more than what is in stock. This field is not new, but it now depends on the product's own limit. |
| `availableToSell` | The most a customer can buy. `null` = no limit |
| `availableOnHand` | Units ready to ship |
| `availableForBackorder` | Units that can go on backorder. `null` = unlimited |
| `unlimitedBackorder` | `true` when the backorder limit is unlimited |
| `backorderMessage` | The message to show, or `null` |

How to use them:

```js
// Can the customer buy it? (Also keep your existing allowPurchase checks.)
const canBuy = product.availableToSell === null || product.availableToSell > 0;

// How many of the selected quantity will be backordered?
const backordered = product.canBackorder
  ? Math.max(0, quantity - product.availableOnHand)
  : 0;
```

Use `availableToSell` as the maximum in the quantity box. If it is `null`, do not set a maximum.

### Cart list (changed)

`GET /api/web/cart/list`

Example with 8 units in the cart and 6 in stock:

```json
{
  "status": true,
  "data": [
    {
      "id": 15,
      "productId": 7,
      "quantity": 8,
      "stockPosition": {
        "quantityOnHand": 6,
        "quantityBackordered": 2,
        "quantityOutOfStock": 0,
        "backorderMessage": "Ships in 2 weeks"
      }
    }
  ],
  "shippingExpectationMessage": "We ship available items right away."
}
```

`shippingExpectationMessage` is `null` when nothing is on backorder or the setting is off.

If `quantityOutOfStock` is more than 0, the stock changed after the item was added. Ask the customer to lower the quantity.

### Showing "2 will be backordered"

The API sends the number. The frontend writes the sentence:

```jsx
const stock = item.stockPosition;

{stock?.quantityBackordered > 0 && (
  <div>
    {settings.showQuantityOnHand && stock.quantityOnHand > 0 &&
      <p>{stock.quantityOnHand} ready to ship</p>}
    {settings.showQuantityOnBackorder &&
      <p>{stock.quantityBackordered} will be backordered</p>}
    {settings.showBackorderMessage && stock.backorderMessage &&
      <p>{stock.backorderMessage}</p>}
  </div>
)}
```

### Add to cart and update cart (changed)

`POST /api/web/cart/add-cart`

```json
{ "productId": 7, "quantity": 8 }
```

`PUT /api/web/cart/update/{id}`

```json
{ "quantity": 8 }
```

The body is the same as before. If the customer asks for too many, the API returns `422` and the cart does not change:

```json
{
  "status": false,
  "message": "Only 16 item(s) available in stock.",
  "availableQuantity": 6,
  "availableQuantityForBackorder": 10
}
```

Units already in the cart are counted too.

### Checkout (changed)

`POST /api/web/orders/order-calculate`
`POST /api/dashboard/orders/order-calculate`

The body is the same as before. New fields inside `data`:

```json
{
  "stockPositions": [
    {
      "productId": 7,
      "quantity": 8,
      "quantityOnHand": 6,
      "quantityBackordered": 2,
      "quantityOutOfStock": 0,
      "backorderMessage": "Ships in 2 weeks"
    }
  ],
  "shippingExpectationMessage": "We ship available items right away."
}
```

If an order has more than one address, the first address gets the units in stock.

`stockWarnings` also has a new field, `availableQuantityForBackorder` (`null` = unlimited). The order will be refused if `isBlocking` is `true`.

### Order confirmation (changed)

`GET /api/web/orders/order-detail?orderId=1001`

Send `email` as well if the customer is not logged in, as before. New fields inside `data`:

```json
{
  "backorderShippingExpectationMessage": "We ship available items right away.",
  "products": [
    {
      "quantity": 8,
      "quantityReadyToShip": 6,
      "quantityBackordered": 2,
      "quantityBackorderedRefunded": 0,
      "backorderMessage": "Ships in 2 weeks"
    }
  ]
}
```

The default order confirmation email also shows the backordered units. Email templates that a store has customized are not changed. They can use `{{this.quantity_ready}}`, `{{this.quantity_backordered}}` and `{{this.backorder_message}}` inside `{{#each order.items}}`.

---

## 6. Frontend checklist

**Dashboard**

- [ ] Remove the "Allow backorders" switch.
- [ ] Add an "Edit inventory" button to the product form and the product list.
- [ ] Build the Edit inventory page, with an unlimited (∞) button that sends `null` for the backorder limit.
- [ ] Add the backorder message dropdown with "Add new message".
- [ ] Show ready to ship and backordered units on the order page.

**Storefront**

- [ ] Load the inventory settings once.
- [ ] Use `availableToSell` for the Add to Cart button and the maximum quantity.
- [ ] Show the backorder text on the product, cart, checkout and confirmation pages.
- [ ] Handle the `422` error in the cart.

## 7. Not supported

Product variants and multiple stock locations are not supported.
