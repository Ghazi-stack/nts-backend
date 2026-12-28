# Marketing issues - API guide

These are the APIs for the points in the Marketing issues tab. For each one I've written where it goes in the UI, with a sample request and response.

## Read this first

- Send `X-Store-Hash` on every call. Dashboard calls need the admin token, storefront calls need the customer token, or `X-Session-ID` for a guest.
- I cut the sample responses down to the parts you need, the rest is the same as before. `amount` is in cents.
- None of this is live yet. It needs a backend deploy, and the migration `2026_12_26_000003_add_promotions_and_gift_certificates_to_checkout` has to run on every store.
- Check the active promotions on each store before deploying. They did nothing until now, and after the deploy they will start changing order totals.

## MKT-001: Abandoned cart recovery link

The link in the abandoned cart email goes to /cart/recover on the storefront, and that page doesn't exist in new-town-spares, so the customer gets a 404. The API is fine. We already built this page in server-blink (`src/app/cart/recover/page.tsx`), so please copy it from there.

### `GET /api/web/abandoned-cart/recover`

**Where to bind:** new page /cart/recover on the storefront. Take the token from the URL and call this when the page loads.

**Request**

```http
GET /api/web/abandoned-cart/recover?token=Zk3v...48-characters...Qp
X-Store-Hash: store-xxxxxxxxxxxx
```

**Response**

```json
200
{
  "status": true,
  "message": "Cart found.",
  "data": {
    "shopperType": "guest",
    "sessionId": "0f3c1a7e-guest-session",
    "requiresLogin": false,
    "email": "shopper@example.com",
    "couponCode": "SAVE5",
    "cartAvailable": true,
    "items": [
      { "cartId": 812, "productId": 94404, "name": "BXG1 Desktop Processor", "sku": "BXG1", "quantity": 1 }
    ]
  }
}

404  wrong token, or a link that is too old
{ "status": false, "message": "This link is invalid or has expired." }
```

### `POST /api/web/coupons/apply-couponcode`

**Where to bind:** same page, after the cart is back. Only call it if `couponCode` came in the first response. The customer shouldn't have to type it. Send the cart products too, coupons limited to a category need them.

**Request**

```json
{
  "couponCode": "SAVE5",
  "products": [{ "product_id": 94404, "quantity": 1 }]
}
```

**Response**

```json
200  (main fields)
{
  "status": true,
  "message": "Coupon is valid.",
  "data": { "id": 5, "couponCode": "SAVE5" }
}

404
{ "status": false, "message": "Invalid coupon code" }
```

For a guest, save the `sessionId` you get back and use it as `X-Session-ID` from then on, then open the cart. If `requiresLogin` is true, send the customer to login first and bring them back to the cart.

If `cartAvailable` is false the order was already placed or the cart is empty now, so just show the message with a link to the shop.

## MKT-002: Automatic promotions

Promotions used to be saved in the dashboard but checkout never used them. Now the backend applies them on all orders (storefront, express checkout, multi address and dashboard). The promotion comes off first, then the coupon. You don't need to calculate anything on the frontend, just show what the API returns.

### `GET /api/web/promotions`

**Where to bind:** home, product, cart and checkout pages on the storefront, for the banners and the discounts the cart already has. Call it again when the cart changes.

**Request**

```http
GET /api/web/promotions?page=cart&currencyCode=USD
X-Store-Hash: store-xxxxxxxxxxxx
X-Session-ID: 0f3c1a7e-guest-session
```

**Response**

```json
200
{
  "status": true,
  "data": {
    "promotionDiscount": 0,
    "promotionItemDiscount": 0,
    "promotionShippingDiscount": 0,
    "promotions": [],
    "freeItems": [],
    "hasFreeShipping": false,
    "invalidPromotionCodes": [],
    "currencyCode": "USD",
    "featured": [
      { "id": 12, "name": "10% off", "message": "10% off orders over $100" }
    ],
    "banners": [
      {
        "promotionId": 12,
        "type": "upsell",
        "pages": ["cart"],
        "message": "Spend $25.41 more and get 10% off"
      }
    ]
  }
}
```

### `POST /api/web/orders/order-calculate`

**Where to bind:** cart and checkout totals. Same request as today, `promotionCodes` is new and optional, only for promotions that have a code. On the dashboard Add Order page, `POST /api/dashboard/orders/order-calculate` returns the same new keys.

**Request**

```json
{
  "isMultiAddress": false,
  "selectedCurrency": { "id": 1, "exchangeRate": 1 },
  "products": [{ "product_id": 94404, "quantity": 2 }],
  "method_id": 41,
  "destination": { "country_code": "US", "state": "CA", "postal_code": "93313" },
  "promotionCodes": ["SPRING"]
}
```

**Response**

```json
200  (new keys only)
{
  "status": true,
  "data": {
    "amount": 14426,
    "amountDecimal": 144.26,
    "promotionDiscount": 14.92,
    "promotionItemDiscount": 14.92,
    "promotionShippingDiscount": 0,
    "promotions": [
      { "id": 12, "name": "10% off orders over $100", "displayName": "10% off", "code": null, "discount": 14.92, "shippingDiscount": 0 }
    ],
    "freeItems": [
      { "productId": 94407, "name": "BXG2 Desktop Processor", "sku": "BXG2", "quantity": 1 }
    ],
    "hasFreeShipping": false,
    "invalidPromotionCodes": ["SPRING"]
  }
}
```

### `POST /api/dashboard/promotions/add-promotion`

**Where to bind:** Save button on the create promotion page (Marketing > Promotions). For editing, send the same body to `POST /api/dashboard/promotions/update-promotion/{id}`.

**Request**

```json
{
  "kind": "automatic",
  "name": "10% off orders over $100",
  "displayName": "10% off",
  "status": "active",
  "currency": "USD",
  "canCombine": true,
  "stopProcessing": false,
  "rules": {
    "source": "custom",
    "mode": "tiered",
    "rules": [
      {
        "condition": { "type": "order_subtotal", "amount": 100 },
        "applyFrequency": "once",
        "reward": { "type": "discount_subtotal", "discountType": "percentage", "value": 10 }
      }
    ]
  },
  "banners": [
    { "type": "upsell", "message": "Spend %%condition.remaining%% more and get 10% off", "pages": ["cart"] }
  ]
}
```

**Response**

```json
201
{
  "status": true,
  "message": "Promotion created successfully",
  "data": {
    "id": 12,
    "name": "10% off orders over $100",
    "status": "active",
    "priority": 0,
    "stopProcessing": false,
    "ruleProblems": []
  }
}
```

### `PUT /api/dashboard/promotions/priorities`

**Where to bind:** Manage priority page under Marketing > Promotions. GET on the same URL gives you the list. Send the ids in the order the merchant wants, first one applies first.

**Request**

```json
{
  "promotions": [
    { "id": 12, "stopProcessing": true },
    { "id": 9 }
  ]
}
```

**Response**

```json
200
{
  "status": true,
  "message": "Promotion priorities fetched",
  "data": {
    "cart": [
      { "id": 12, "name": "10% off orders over $100", "status": "active", "priority": 1, "isFeatured": false, "stopProcessing": true, "isShipping": false }
    ],
    "shipping": [
      { "id": 9, "name": "Free shipping over $50", "status": "active", "priority": 2, "isFeatured": false, "stopProcessing": false, "isShipping": true }
    ]
  }
}
```

Show one discount line for each item in `promotions`. Use `displayName`, and if it's empty use `name`. `amount` already has the discount taken off, so don't subtract it again.

`freeItems` get added to the order by the backend. Show them in the cart as free, but don't add them to the cart yourself.

If `ruleProblems` is not empty, the promotion will never apply. Please show that text to the merchant in the list and on the edit page.

Conditions we support: `none`, `order_subtotal`, `buys_products`, `combo`. Rewards: `discount_subtotal`, `discount_products`, `gift`, `free_shipping`, `discount_shipping`, `fixed_price` and `set_price` (this last one only with `combo`).

For buy one get one, use this condition: `{"type":"buys_products","minimum":{"type":"quantity","value":1},"products":{"scope":"products","ids":[94404]}}` with this reward: `{"type":"discount_products","discountType":"percentage","value":100,"quantity":1,"includeConditionItems":false,"products":{"scope":"products","ids":[94404]}}` and `applyFrequency` set to `unlimited`.

Banner types are `availability`, `upsell`, `eligibility` and `congratulations`. In the banner text the merchant can use `%%condition.required%%`, `%%condition.matched%%`, `%%condition.remaining%%` and `%%action.discount.applied%%`.

Order details also return `promotionDiscount` and `promotions` now, so add them to the order page, confirmation page and invoice.

## MKT-003, MKT-005: Gift certificates

Both points are about the same feature, so I kept them together. The merchant turns gift certificates on and picks the amounts, a customer buys one, and the other person gets it by email after the order is paid. They can then use the code at checkout. It's off by default, same as BigCommerce.

### `PUT /api/dashboard/gift-certificates/settings`

**Where to bind:** settings page under Marketing > Gift certificates. Each currency is saved separately. To load the page use GET on the same URL, the values are in `data.currencies`.

**Request**

```json
{
  "currencyCode": "USD",
  "isEnabled": true,
  "valueMode": "list",
  "allowedValues": [25, 50, 100],
  "minimumValue": null,
  "maximumValue": null,
  "expires": true,
  "expiryNumber": 1,
  "expiryUnit": "years"
}
```

**Response**

```json
200
{
  "status": true,
  "message": "Gift certificate settings saved.",
  "data": {
    "currencyCode": "USD",
    "isEnabled": true,
    "valueMode": "list",
    "allowedValues": [25, 50, 100],
    "minimumValue": null,
    "maximumValue": null,
    "expires": true,
    "expiryNumber": 1,
    "expiryUnit": "years"
  }
}
```

### `PUT /api/dashboard/gift-certificates/templates/{template}`

**Where to bind:** edit template page. The list comes from `GET /api/dashboard/gift-certificates/templates`, which also gives you the variables. For the preview button use `POST .../{template}/preview`, and `POST .../{template}/restore` to go back to the original design.

**Request**

```json
{
  "html": "<html>...%%GLOBAL_GiftCertificateCode%%...</html>"
}
```

**Response**

```json
200
{
  "status": true,
  "message": "Gift certificate template saved.",
  "data": { "key": "birthday", "name": "Birthday", "html": "<html>...</html>" }
}
```

### `GET /api/dashboard/gift-certificates`

**Where to bind:** gift certificates list under Orders, and its advanced search. You can filter by `keyword`, `status`, `idFrom`/`idTo`, `amountFrom`/`amountTo`, `balanceFrom`/`balanceTo`, `purchasedFrom`/`purchasedTo` and `expiresFrom`/`expiresTo`. For sorting and paging use `sortBy`, `sortDirection`, `perPage` and `page`.

**Request**

```http
GET /api/dashboard/gift-certificates?status=active&amountFrom=25
X-Store-Hash: store-xxxxxxxxxxxx
Authorization: Bearer <admin token>
```

**Response**

```json
200
{
  "status": true,
  "data": [
    {
      "id": 31,
      "code": "7KQM-2XRA-9HTB-VC4E",
      "amount": 50,
      "balance": 50,
      "currencyCode": "USD",
      "status": "active",
      "senderName": "Ada",
      "senderEmail": "ada@example.com",
      "recipientName": "Grace",
      "recipientEmail": "grace@example.com",
      "message": "Enjoy",
      "template": "birthday",
      "emailedAt": "2026-12-26T12:10:04+00:00",
      "orderNumber": "1042",
      "expiresAt": "2027-12-26T12:09:58+00:00",
      "createdAt": "2026-12-26T12:09:58+00:00"
    }
  ],
  "statuses": ["pending", "active", "disabled", "expired"],
  "pagination": { "total": 1, "count": 1, "perPage": 20, "currentPage": 1, "totalPages": 1 }
}
```

### `POST /api/dashboard/gift-certificates/{id}/resend`

**Where to bind:** Resend option in the row menu. It always goes to the original recipient.

**Request**

```http
POST /api/dashboard/gift-certificates/31/resend
X-Store-Hash: store-xxxxxxxxxxxx
Authorization: Bearer <admin token>
```

**Response**

```json
200
{ "status": true, "message": "Gift certificate sent to grace@example.com.", "data": { "id": 31, "status": "active" } }

409
{ "status": false, "message": "Only an active gift certificate can be sent." }
```

### `DELETE /api/dashboard/gift-certificates/bulk`

**Where to bind:** checkboxes plus the delete icon above the list. Certificates that were already used are not deleted, they come back in `keptIds`.

**Request**

```json
{
  "ids": [31, 32]
}
```

**Response**

```json
200
{
  "status": true,
  "message": "1 gift certificate(s) deleted. Used or unknown certificates were not deleted.",
  "data": { "deletedIds": [32], "keptIds": [31] }
}
```

### `GET /api/web/gift-certificates/settings`

**Where to bind:** new /gift-certificates page on the storefront. If `isEnabled` is false, hide the page and the link to it. If `valueMode` is `list` show the amounts to pick from, if it's `range` let the customer type one.

**Request**

```http
GET /api/web/gift-certificates/settings?currencyCode=USD
X-Store-Hash: store-xxxxxxxxxxxx
```

**Response**

```json
200
{
  "status": true,
  "data": {
    "currencyCode": "USD",
    "isEnabled": true,
    "valueMode": "list",
    "allowedValues": [25, 50, 100],
    "minimumValue": null,
    "maximumValue": null,
    "expires": true,
    "expiryNumber": 1,
    "expiryUnit": "years",
    "templates": [
      { "key": "birthday", "name": "Birthday" },
      { "key": "general", "name": "General" }
    ]
  }
}
```

### `POST /api/web/gift-certificates/cart`

**Where to bind:** Add to Cart button on that page. For the Preview button send the same body to `POST /api/web/gift-certificates/preview` and show `data.html`.

**Request**

```json
{
  "amount": 50,
  "currencyCode": "USD",
  "senderName": "Ada",
  "senderEmail": "ada@example.com",
  "recipientName": "Grace",
  "recipientEmail": "grace@example.com",
  "message": "Enjoy",
  "template": "birthday"
}
```

**Response**

```json
201
{
  "status": true,
  "message": "Gift certificate added to your cart.",
  "data": {
    "items": [
      {
        "id": 7,
        "amount": 50,
        "currencyCode": "USD",
        "senderName": "Ada",
        "senderEmail": "ada@example.com",
        "recipientName": "Grace",
        "recipientEmail": "grace@example.com",
        "message": "Enjoy",
        "template": "birthday"
      }
    ],
    "total": 50
  }
}
```

### `GET /api/web/gift-certificates/cart`

**Where to bind:** cart page and mini cart, below the normal products. PUT and DELETE on `/api/web/gift-certificates/cart/{id}` edit and remove a line, and both return the updated list.

**Request**

```http
GET /api/web/gift-certificates/cart
X-Store-Hash: store-xxxxxxxxxxxx
X-Session-ID: 0f3c1a7e-guest-session
```

**Response**

```json
200
{
  "status": true,
  "message": "Gift certificates retrieved.",
  "data": { "items": [], "total": 0 }
}
```

### `POST /api/web/gift-certificates/check-balance`

**Where to bind:** check balance tab on the /gift-certificates page.

**Request**

```json
{
  "code": "7KQM-2XRA-9HTB-VC4E"
}
```

**Response**

```json
200
{
  "status": true,
  "message": "Gift certificate found.",
  "data": {
    "code": "7KQM-2XRA-9HTB-VC4E",
    "balance": 15,
    "amount": 50,
    "currencyCode": "USD",
    "status": "active",
    "isUsable": true,
    "expiresAt": "2027-12-26T12:09:58+00:00"
  }
}

404
{ "status": false, "message": "This gift certificate code is not valid." }
```

### `POST /api/web/orders/order-calculate`

**Where to bind:** cart and checkout again. Put the code the customer types in `giftCertificateCodes`. If they are buying certificates, put the cart ids in `giftCertificateItemIds`. When the cart only has certificates you can leave out products, address and shipping.

**Request**

```json
{
  "isMultiAddress": false,
  "selectedCurrency": { "id": 1, "exchangeRate": 1 },
  "products": [{ "product_id": 94404, "quantity": 1 }],
  "giftCertificateCodes": ["7KQM-2XRA-9HTB-VC4E"],
  "giftCertificateItemIds": []
}
```

**Response**

```json
200  (new keys only)
{
  "status": true,
  "data": {
    "amount": 6459,
    "amountDecimal": 64.59,
    "giftCertificateAmount": 10,
    "giftCertificates": [
      {
        "code": "7KQM-2XRA-9HTB-VC4E",
        "amountUsed": 10,
        "balanceBefore": 10,
        "balanceRemaining": 0,
        "currencyCode": "USD",
        "expiresAt": null
      }
    ],
    "giftCertificatePurchaseTotal": 0
  }
}

422
{
  "status": false,
  "message": "This gift certificate has expired.",
  "reason": "gift_certificate_invalid",
  "giftCertificateCode": "7KQM-2XRA-9HTB-VC4E"
}
```

### `POST /api/web/orders/place-order`

**Where to bind:** Place Order button. Send the same codes and ids you sent in the last order-calculate. If `amount` is 0, hide the payment methods and send the payment method from this example.

**Request**

```json
{
  "paymentMethod": "Gift certificate",
  "paymentMethodCode": "gift_certificate",
  "amount": 0,
  "giftCertificateCodes": ["7KQM-2XRA-9HTB-VC4E"],
  "products": [{ "product_id": 94404, "quantity": 1 }]
}
```

**Response**

```json
200  (main fields)
{ "status": true, "message": "Order placed successfully.", "order_number": "1043" }

422
{
  "status": false,
  "message": "There is still an amount to pay. Choose a payment method for the rest.",
  "reason": "payment_required",
  "calculated": 2000
}
```

If place-order returns 422, check `reason`. `payment_required` means there is still something to pay, `gift_certificate_changed` means the balance changed in between, and `promotion_unavailable` means the promotion ran out. In all three cases call order-calculate again and show the new total.

In the place-order example I only put the keys that matter for gift certificates. Send the address and contact fields like you do today.

A new certificate stays `pending` until the order is paid. The email goes out once the status is Completed, Awaiting Fulfillment, Awaiting Pickup, Awaiting Shipment, Partially Shipped or Shipped.

If the merchant turns the feature off, nobody can buy new ones, but codes already sold keep working. A code only works for orders in its own currency.

The code itself is in the PDF attached to the email, not in the email text.

Order details have four new keys: `giftCertificateAmount`, `giftCertificates`, `giftCertificatePurchaseTotal` and `purchasedGiftCertificates`. Same places as promotions: order page, confirmation and invoice.

## MKT-004: Abandoned cart email sender

These emails were going out from the testing address. They now use the email from Settings > Store Profile, and replies go there too. Gift certificate emails work the same way. Nothing to change on the frontend, but you can use the test email button to check it.

### `POST /api/dashboard/abandoned-cart-emails/templates/{id}/send-test`

**Where to bind:** Send test email button under Marketing > Abandoned cart emails.

**Request**

```json
{
  "to": "owner@example.com"
}
```

**Response**

```json
200
{ "status": true, "message": "Test email sent." }
```

If the store profile has no email, or the mail server refuses it, the platform address is used so the email still goes out.

SPF and DKIM have to be set up on the store's domain, otherwise these emails can land in spam.

## MKT-006: Email marketing

Nothing to build here. I checked BigCommerce and its Email marketing page also only has the newsletter settings, a few recommended apps and the subscriber export. Campaigns are sent from those apps. We already have the export: `GET /api/dashboard/subscribers/export`, for the Export button on that page.
