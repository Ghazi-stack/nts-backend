# Abandoned Cart Emails: Frontend Integration

This covers the dashboard screen **Marketing > Abandoned cart emails** (BigCommerce's "Abandoned cart saver emails") and the two storefront changes it needs. All keys are camelCase.

## 1. How it works

- A shopper's cart counts as abandoned once nobody has touched it for the template's **Send in** delay. The minimum delay is 1 hour. Adding, changing or removing items counts as activity and starts a new abandonment.
- These shoppers are eligible:
  - logged-in customers;
  - guests who entered their email at checkout (see §4.1).
- Each store has templates. It can have any number of them, but **at most 3 enabled** at once. New stores get three enabled defaults: **1 hour**, **1 day** and **2 days**.
- Each email is sent at most once per abandonment. If more than one template is due, only the latest one is sent, and only within 24 hours of its delay. This means a cart abandoned long ago never triggers a burst of emails.
- No email is sent when any of these is true:
  - the store switch is off;
  - the shopper has placed an order since the abandonment;
  - the shopper clicked the link in an earlier email and **Stop sending when the shopper clicks "Complete Order"** (`stopEmailOnCompleteOrder`, Settings > Miscellaneous, on by default) is on;
  - **Require Consent** (`requireMarketingConsent`) is on and the shopper has not consented. For customers, consent is `receiveReviewEmails`; for guests, it is `acceptsAbandonedCartEmails` (§4.1).
- The scheduler runs every 5 minutes (`cart:send-abandoned-reminders`). The server needs the Laravel scheduler cron running, plus a queue worker unless `QUEUE_CONNECTION=sync`.
- The email link points to `{storeUrl}/cart/recover?token=…[&couponCode=…]`. The storefront must have this page (§4.2).
- Merchant alerts for abandoned and converted carts: see §5.

## 2. Dashboard API

Base path: `/api/dashboard/abandoned-cart-emails`. Send the same headers as every other dashboard call: `Authorization: Bearer …` and `X-Store-Hash`. The required permission is **Manage Abandoned Cart Settings** (`manage_abandoned_cart_settings`).

Error format:
- validation errors: `422 {"status": false, "message": "...", "errors": {"field": ["..."]}}`
- unknown template: `404 {"status": false, "message": "Template not found."}`

| Method | Path | Screen element |
|---|---|---|
| GET | `/` | List page |
| PUT | `/settings` | "Send abandoned cart saver emails" switch |
| POST | `/templates` | Add template |
| GET | `/templates/{id}` | Edit template page |
| PUT | `/templates/{id}` | Edit page **Save** |
| PATCH | `/templates/{id}/status` | Row menu: Enable / Disable |
| POST | `/templates/{id}/duplicate` | Row menu: Duplicate |
| DELETE | `/templates/{id}` | Row menu: Delete |
| DELETE | `/templates/{id}/phrases/{phraseId}` | Phrases tab: delete a phrase |
| POST | `/templates/{id}/reset` | Restore the default subject, code and phrases |
| POST | `/templates/{id}/preview`, `/preview` | Preview tab |
| POST | `/templates/{id}/send-test`, `/send-test` | Send test email |
| GET | `/coupons` | "Browse Coupon Codes" dialog |
| GET | `/variables` | Code tab help: variables and default phrases; also `defaultSubject` and `defaultBodyHtml`, used to fill in "Add template" |

### 2.1 GET `/`

```json
{
  "status": true,
  "data": {
    "enabled": true,
    "scope": "global",
    "scopes": [
      { "id": "global", "name": "Global (storefront defaults)" },
      { "id": "storefront", "name": "Alpha Store" }
    ],
    "maxEnabledTemplates": 3,
    "enabledCount": 3,
    "templates": [
      {
        "id": 1, "sendInValue": 1, "sendInUnit": "hour", "sendInHours": 1, "sendInLabel": "1 hour",
        "couponCodeId": null, "coupon": null, "emailsSent": 5581,
        "enabled": true, "status": "enabled", "createdAt": "…", "updatedAt": "…"
      }
    ]
  }
}
```

- Templates are sorted by send time.
- Each store has one storefront, so both entries in `scopes` show the same templates. Show the dropdown, but changing it does not change the data.
- `coupon`, when set, is `{id, name, code, enabled, status: "active"|"disabled"|"expired", expiration}`.

### 2.2 PUT `/settings`

Request: `{ "enabled": false }`. Response: `{ "status": true, "data": { "enabled": false } }`.

### 2.3 Template body: GET, POST and PUT `/templates/{id}`

Responses contain the list fields from §2.1 plus:

```json
"subject": "{{lang 'subject'}}",
"bodyHtml": "<!DOCTYPE html>…",
"phrases": [ { "id": 10, "phraseName": "subject", "phraseValue": "Complete your purchase at {{store.name}}", "isSystem": true } ]
```

POST (Add template) and PUT (Save) accept the same body. On PUT, any field you leave out keeps its current value.

| Field | Rules |
|---|---|
| `sendInValue` | Integer. 1–23 for `hour`, 1–10 for `day`. Required on POST. |
| `sendInUnit` | `hour` or `day`. Required on POST. |
| `couponCodeId` | ID from `/coupons`, or `null` to remove the coupon. |
| `couponCode` | Alternative to `couponCodeId`: a code typed in directly. `""` removes the coupon. |
| `enabled` | Boolean. On POST it defaults to `false`. |
| `subject` | The Code tab's subject line. It can use phrases and variables. |
| `bodyHtml` | The Code tab's HTML. |
| `phrases` | `[{id?, phraseName, phraseValue}]`. A row with an `id` updates that phrase. A row without one updates the phrase with the same name, or adds a new phrase. Phrases you don't send are kept. A name starts with a letter and contains only letters, digits and `_`. |

Enabling a template fails with `422` (`errors.enabled`) in two cases:
- 3 templates are already enabled ("You can have up to 3 emails enabled at any one time…");
- another enabled template has the same send time.

A duplicated template is created **disabled**.

### 2.4 PATCH `/templates/{id}/status`

Request: `{ "enabled": true }`. The same `422` rules as in §2.3 apply.

### 2.5 Preview and test email

`POST /templates/{id}/preview` renders the saved template with sample data. The body can carry the editor's **unsaved** values, which override the saved ones: `subject`, `bodyHtml`, `phrases` (`[{phraseName, phraseValue}]`) and `couponCodeId`. `POST /preview` with no ID renders the built-in default, which is useful while adding a template.

Response: `{ "status": true, "data": { "subject": "…", "html": "…", "text": "…" } }`

`send-test` accepts the same body plus `"to": "owner@example.com"`, and sends the rendered email to that address. It is limited to 10 requests per minute.

### 2.6 GET `/coupons`

Query parameters: `search` (matches name or code), `page`, `pageSize` (default 10).

Response: `data` is a list of `{id, name, code, enabled, status, expiration}`, plus `pagination: {total, page, pageSize, lastPage}`. The coupon is inserted in an email only while it is enabled and not expired.

## 3. Template syntax (Code tab)

Templates use the same Handlebars-style engine as transactional emails:

- `{{lang 'phraseName'}}`: a phrase. Phrases can contain HTML and variables.
- `{{value}}`: an HTML-escaped value. `{{{value}}}`: the raw value.
- `{{#each cart.items}}…{{/each}}`, `{{#if …}}…{{else}}…{{/if}}`, `{{#unless …}}`

Variables:

| Variable | Value |
|---|---|
| `store.name`, `store.url`, `store.domain`, `store.logoUrl` | Store details |
| `customer.name`, `customer.firstName`, `customer.email` | The shopper. Guests have no name, so `firstName` is "there". |
| `cart.items` | List of `{name, sku, quantity, price, total, imageUrl}`. Inside the loop, use `this.` |
| `cart.itemCount`, `cart.subtotal` | Item count and formatted subtotal |
| `coupon.code`, `coupon.name` | The email's coupon. Empty when there is none. |
| `recoveryUrl` | The "Complete Your Order" link |
| `year` | Current year |

Default phrases: `subject`, `title`, `hello`, `message`, `quantity`, `subtotal`, `couponMessage`, `completeOrder`, `closing`, `thanks`.

## 4. Storefront changes

### 4.1 Guest checkout email: `POST /api/web/checkout-form/save` (existing endpoint)

For a guest (who sends `X-Session-ID`), the backend now remembers the checkout email so abandoned cart emails can reach the guest. It reads:

- a top-level `email`, else `billingFormData.email`, else `shippingFormData.email` (the current storefront sends the email in `shippingFormData`, so no storefront change is needed to capture it);
- optionally `acceptsAbandonedCartEmails` (boolean), top-level or inside `billingFormData` or `shippingFormData`. This field is needed only when the store turns on **Require Consent**. Show an opt-in checkbox and send its value.

Nothing else about this endpoint has changed. The fields are optional, and an invalid email is ignored rather than rejected. Send the form as soon as the shopper enters their email, not only at the end of checkout.

#### Email step: `POST /api/web/abandoned-cart/guest-email` (new)

BigCommerce keeps a guest's email as soon as it is entered at the checkout email step, before any address. Call this when a guest clicks **Continue** on the email step:

```json
{ "email": "guest@example.com", "acceptsAbandonedCartEmails": true }
```

Headers: `X-Store-Hash`, `X-Session-ID`. `acceptsAbandonedCartEmails` is optional: send the "Subscribe to our newsletter" box, which is the marketing consent that **Require Consent** checks. The saved checkout form is not changed.

- `200 {"status": true, "message": "Email saved."}`. For signed-in shoppers nothing is stored; their account email is used.
- `422` when the email is missing or invalid, or when a guest sends no `X-Session-ID`. Limited to 30 requests per minute.

### 4.2 Recovery page: `{storeUrl}/cart/recover?token=…&couponCode=…`

The page should call:

`GET /api/web/abandoned-cart/recover?token=…`

Headers: `X-Store-Hash`, plus `Authorization` if the shopper is signed in. The endpoint is limited to 30 requests per minute.

```json
{
  "status": true,
  "message": "Cart found.",
  "data": {
    "shopperType": "guest",
    "sessionId": "a1b2c3",
    "requiresLogin": false,
    "email": "guest@example.com",
    "couponCode": "SAVE5",
    "cartAvailable": true,
    "items": [ { "cartId": 12, "productId": 7, "name": "Widget", "sku": "W-1", "quantity": 2 } ]
  }
}
```

Then:

1. **Guest** (`shopperType: "guest"`): store `sessionId` as the storefront's guest session, and send it as `X-Session-ID` from now on. The guest's cart then loads as usual, on any device.
2. **Customer**: if `requiresLogin` is true, send the shopper to sign in, prefilling `email`. Their cart is saved on the account, so it loads once they are signed in.
3. **Coupon**: if `couponCode` is set, apply it with the existing `POST /api/web/coupons/apply-couponcode`.
4. Go to the cart or checkout page.

When the link is unknown or older than 30 days, the endpoint returns `404 {"status": false, "message": "This link is invalid or has expired."}`. When `cartAvailable` is false, the cart is gone (for example, it was already ordered), so show the shop.

Opening the link is recorded as a click. With **Stop sending when the shopper clicks "Complete Order"** on, no further emails are sent for that abandonment.

## 5. Store alerts (Settings > Miscellaneous)

These run with the same scheduler (`cart:send-abandoned-reminders`). The settings already exist on the Miscellaneous page, so no frontend change is needed. They work even when the abandoned cart saver email switch is off.

- **Abandoned Cart Emails**: when "Email me when a shopper abandons their cart" (`enableAbandonedCartEmails`) is on, a cart counts as abandoned once it has been inactive for one hour. Each abandonment is recorded once, in the new tenant table `abandoned_cart_events`. Emails go to the **Administrator's Email** (`administratorEmail`):
  - with "Email me every time a cart is abandoned" (`emailEveryAbandonedCart`), one email per abandoned cart;
  - otherwise, one summary email after every N abandoned carts (`abandonedCartThreshold`, default 10).

  Each email lists the shopper's email, the item count, the subtotal and the time of last activity. Carts abandoned while the alert is off are never sent later.
- **Converted Cart Emails**: when "Email me when an abandoned cart is saved and results in an order" (`enableConvertedCartEmails`) is on, and a shopper who was sent an abandoned cart saver email places an order within 30 days, one email goes to **Send Emails To** (`convertedCartRecipient`), or to the Administrator's Email if that field is empty. One order counts towards one abandonment only: the one whose email was sent last before the order.

## 6. Not included

The abandoned cart recovery report (statistics) is not implemented yet.
