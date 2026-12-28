# Settings issues - API guide

These are the APIs for the points in the Settings issues tab. For each one I've written where it goes in the UI, with a sample request and response. Points that are only frontend or server config are at the end.

## Read this first

- Send `X-Store-Hash` on every call. Dashboard calls need the admin token, storefront calls need the customer token, or `X-Session-ID` for a guest.
- Checkout settings (SET-002), the domain page (SET-009), the notification default address (SET-013), the shipping country check (SET-010), the new error messages (SET-017) and the HTML cleaning (SET-018) are not live yet. They need a backend deploy, and the migration `2026_12_26_000004_create_checkout_settings_table` has to run on every store.
- Everything else in this guide is already in the API, it only has to be bound.

## SET-002: Checkout settings

We didn't have this page at all. The options and their wording are the same as BigCommerce > Settings > Checkout. A store that never saves the page keeps the checkout it has today.

### `GET /api/dashboard/settings/checkout`

**Where to bind:** new page Settings > Checkout in the dashboard, on load. The user needs the settings permission.

**Request**

```http
GET /api/dashboard/settings/checkout
X-Store-Hash: store-xxxxxxxxxxxx
Authorization: Bearer <admin token>
```

**Response**

```json
200
{
  "status": true,
  "message": "Checkout settings retrieved.",
  "data": {
    "checkoutType": "optimized",
    "customCheckoutScriptUrl": null,
    "customCheckoutSriHash": null,
    "customCheckoutSupportsOptimizedSettings": false,
    "customCheckoutPreloadData": false,
    "useCheckoutScriptForConfirmation": true,
    "accountRequirement": "guest_allowed",
    "existingAccounts": "allow_guest",
    "phoneValidation": false,
    "recaptchaEnabled": false,
    "passwordlessSignIn": false,
    "guestPrivacyConsent": "none",
    "defaultShippingOption": "cheapest_no_pickup",
    "allowMultipleAddresses": true,
    "addressAutocomplete": false,
    "googleMapsApiKey": null,
    "billingSameAsShipping": true,
    "couponField": "link",
    "allowOrderComments": true,
    "requireTerms": false,
    "termsType": "link",
    "termsUrl": null,
    "termsText": null,
    "enhancedCheckout": true,
    "walletButtonsAtTop": true,
    "labelsInsideFields": true,
    "confirmationContactEmail": null,
    "confirmationScriptUrl": null,
    "confirmationSriHash": null,
    "storeEmail": "sales@example.com",
    "recaptchaConfigured": false,
    "privacyPolicyUrl": null
  }
}
```

The last three are read only. Use `storeEmail` as the placeholder of the contact email. If `recaptchaConfigured` is false or `privacyPolicyUrl` is empty, show a link to Security & Privacy next to those options.

| Section on the page | Field | Values |
| --- | --- | --- |
| Checkout type | `checkoutType` | `optimized`, `custom` |
| Custom checkout (only for `custom`) | `customCheckoutScriptUrl`, `customCheckoutSriHash` | https URL, `sha256-...` |
| | `customCheckoutSupportsOptimizedSettings`, `customCheckoutPreloadData`, `useCheckoutScriptForConfirmation` | true / false |
| Customer accounts | `accountRequirement` | `guest_allowed` not required, `auto_create` create one after ordering, `account_required` must have an account |
| Existing accounts | `existingAccounts` | `allow_guest`, `prompt_sign_in`, `require_sign_in` |
| Phone number | `phoneValidation` | true / false |
| Security | `recaptchaEnabled` | true / false |
| Passwordless sign-in | `passwordlessSignIn` | true / false |
| Guest consent to privacy policy | `guestPrivacyConsent` | `none`, `checkbox`, `automatic` |
| Default shipping option | `defaultShippingOption` | `cheapest_no_pickup`, `cheapest`, `most_expensive`, `none` |
| Shipping | `allowMultipleAddresses`, `addressAutocomplete`, `googleMapsApiKey` | true / false, key as text |
| Billing | `billingSameAsShipping` | true / false |
| Coupon and gift certificate field | `couponField` | `link` hidden behind a link, `always` |
| Order | `allowOrderComments`, `requireTerms` | true / false |
| Terms content | `termsType`, `termsUrl`, `termsText` | `link` or `text` |
| Checkout styling | `enhancedCheckout`, `walletButtonsAtTop`, `labelsInsideFields` | true / false |
| Order confirmation | `confirmationContactEmail`, `confirmationScriptUrl`, `confirmationSriHash` | email, https URL, hash |

### `PUT /api/dashboard/settings/checkout`

**Where to bind:** Save button of the same page. You can send the whole form or only what changed, anything you leave out keeps its value.

**Request**

```json
{
  "accountRequirement": "auto_create",
  "existingAccounts": "prompt_sign_in",
  "requireTerms": true,
  "termsType": "link",
  "termsUrl": "https://www.example.com/terms"
}
```

**Response**

```json
200
{
  "status": true,
  "message": "Checkout settings saved.",
  "data": { "accountRequirement": "auto_create", "existingAccounts": "prompt_sign_in" }
}

422  an option is on but the thing it needs is missing
{
  "message": "Enter the link to your terms and conditions page.",
  "errors": { "termsUrl": ["Enter the link to your terms and conditions page."] }
}
```

`data` is the full object, same as the GET.

### `GET /api/web/checkout/settings`

**Where to bind:** storefront checkout page, once on load. It decides what to show: guest form or sign in only, comments box, terms checkbox, coupon link or field, wallet buttons on top, billing checkbox, the shipping method selected by default, and the contact email on the order confirmation page.

**Request**

```http
GET /api/web/checkout/settings
X-Store-Hash: store-xxxxxxxxxxxx
```

**Response**

```json
200  (main fields)
{
  "status": true,
  "data": {
    "confirmationContactEmail": "sales@example.com",
    "accountRequirement": "guest_allowed",
    "existingAccounts": "prompt_sign_in",
    "requireTerms": true,
    "termsType": "link",
    "termsUrl": "https://www.example.com/terms",
    "couponField": "link",
    "googleMapsApiKey": null,
    "recaptchaSiteKey": null,
    "privacyPolicyUrl": "https://www.example.com/privacy"
  }
}
```

`recaptchaSiteKey` and `googleMapsApiKey` only have a value when the option is on.

### `POST /api/web/checkout/customer-check`

**Where to bind:** customer step of checkout, after a guest types the email and before going to the next step.

**Request**

```json
{ "email": "shopper@example.com" }
```

**Response**

```json
200
{ "status": true, "data": { "action": "prompt_sign_in", "passwordlessSignIn": true } }
```

- `continue`: carry on as guest.
- `prompt_sign_in`: show the sign in form with a "continue as guest" link.
- `require_sign_in`: show the sign in form only.

When `passwordlessSignIn` is true, also show "Email me a sign-in link". That button uses the login link API we already have, `POST /api/auth/send-magic-link` with `{ "email": "shopper@example.com" }`.

### `POST /api/web/orders/place-order`

**Where to bind:** Place order, same as now. There are three new fields, and you only need to send them when the matching setting is on. `POST /api/web/checkout/stripe-session` takes the same three.

**Request**

```json
{
  "email": "shopper@example.com",
  "phone": "+14155552671",
  "termsAccepted": true,
  "privacyPolicyConsent": true,
  "recaptchaToken": "03AFcWeA..."
}
```

(new fields only, plus email and phone. The rest of the body stays as it is.)

**Response**

```json
422
{
  "status": false,
  "message": "You must accept the terms and conditions to place the order.",
  "reason": "terms_required",
  "errors": { "termsAccepted": ["You must accept the terms and conditions to place the order."] }
}
```

| `reason` | What to do |
| --- | --- |
| `account_required` | Send the shopper to sign in or sign up |
| `sign_in_required` | This email has an account, show the sign in form |
| `privacy_consent_required` | Show the error under the privacy checkbox |
| `terms_required` | Show the error under the terms checkbox |
| `invalid_phone` | The phone needs the country code, like +14155552671 |
| `multiple_addresses_not_allowed` | Hide "Ship to multiple addresses" |
| `recaptcha_failed` | Reset the reCAPTCHA and ask again |

A reCAPTCHA token works once, so get a new one for every attempt. `account_required` and `sign_in_required` can also come from `POST /api/web/stripe/express-checkout/create-intent`, because in BigCommerce the wallets are only for signed in customers in those two modes.

With `auto_create` there is nothing to bind. After a guest order the account is created and the customer gets an email with a link to set the password.

## SET-003 and SET-008: Phone number and store name

Both are saved correctly. The storefront has them written in the code (`src/const/contact.ts` and `FooterBottom.tsx`).

### `GET /api/web/store/profile`

**Where to bind:** header, footer, contact page and the footer copyright line. Use `phone` for the phone links and `name` in "© 2026 ...".

**Request**

```http
GET /api/web/store/profile
X-Store-Hash: store-xxxxxxxxxxxx
```

**Response**

```json
200
{
  "status": true,
  "message": "Store profile retrieved successfully.",
  "data": {
    "name": "New Town Spares",
    "storeAddress": "Lytchett House, Poole, Dorset",
    "storeAddressFull": "Lytchett House, Poole, Dorset, United Kingdom",
    "addressType": "office",
    "email": "sales@example.com",
    "phone": "+44 1202 000000"
  }
}
```

## SET-004: Currencies without a payment method

I tested this on the BigCommerce store with QAR. It stays in the currency list, prices show in QAR, and checkout goes back to the store currency: "Total (USD)". So the currency should not be removed from the list.

### `GET /api/web/currencies`

**Where to bind:** currency switcher, and the total on the checkout page.

**Request**

```http
GET /api/web/currencies
X-Store-Hash: store-xxxxxxxxxxxx
```

**Response**

```json
200  (main fields)
{
  "status": true,
  "data": [
    { "id": 1, "code": "USD", "symbol": "$", "isDefault": true, "rateMode": "base", "paymentAvailable": true },
    { "id": 7, "code": "QAR", "symbol": "QR", "isDefault": false, "rateMode": "dynamic", "paymentAvailable": false }
  ]
}
```

A display-only currency is charged in the store's default currency, the API already does that. On checkout show the total in the currency the order is charged in, and tell the shopper before they pay.

## SET-005: Website title and description

### `GET /api/web/store-setting/get-website-seo`

**Where to bind:** `generateMetadata` of the storefront home page. If `homePageTitle` is empty use the store name, BigCommerce does the same.

**Request**

```http
GET /api/web/store-setting/get-website-seo
X-Store-Hash: store-xxxxxxxxxxxx
```

**Response**

```json
200
{
  "status": true,
  "data": {
    "homePageTitle": "New Town Spares | Computer parts",
    "metaKeywords": "cpu, ram, ssd",
    "metaDescription": "Computer and server parts with fast delivery.",
    "wwwRedirect": null
  }
}
```

## SET-009: Domain

In BigCommerce this page shows the store domain and its DNS records. The API below gives us those, plus the SSL status. Buying a domain, editing DNS and issuing SSL need an account with a DNS or hosting provider, so those buttons can't be made until we pick one.

### `GET /api/dashboard/settings/domain`

**Where to bind:** Settings > Domain, a new "Domain name" page above 301 Redirects. Show the domain and SSL status on top and the DNS records in a table. The result is kept for 5 minutes.

**Request**

```http
GET /api/dashboard/settings/domain
X-Store-Hash: store-xxxxxxxxxxxx
Authorization: Bearer <admin token>
```

**Response**

```json
200
{
  "status": true,
  "data": {
    "domain": "www.example.com",
    "url": "https://www.example.com",
    "dnsRecords": [
      { "type": "A", "name": "www.example.com", "value": "76.76.21.21", "priority": null, "ttl": 300 },
      { "type": "MX", "name": "www.example.com", "value": "mail.example.com", "priority": 10, "ttl": 3600 }
    ],
    "ssl": {
      "status": "active",
      "issuer": "Let's Encrypt",
      "validFrom": "2026-11-02T08:10:00Z",
      "validTo": "2027-01-31T08:09:59Z"
    },
    "checkedAt": "2026-12-26T14:30:00+00:00"
  }
}
```

`ssl.status` is `active`, `expired`, `wrong_domain` (the certificate is for another domain) or `unavailable` (no HTTPS answer).

## SET-010: Shipping origin

The origin is its own setting, same as BigCommerce, so it doesn't have to match the store address. For this store it is simply saved as California and somebody has to correct it.

I did find a bug here. When the form sent a country name we didn't know, the API saved it as US. Now it recognises every country, and returns an error for a name that doesn't exist.

### `POST /api/dashboard/store-shipping-address/save-address`

**Where to bind:** Settings > Shipping, origin address form. `GET /api/dashboard/store-shipping-address/get-address` fills the form.

**Request**

```json
{
  "addressLine1": "Lytchett House, 13 Freeland Park",
  "city": "Poole",
  "state": "Dorset",
  "postalCode": "BH16 6FA",
  "country": "United Kingdom",
  "countryCode": "GB"
}
```

**Response**

```json
200  (main fields)
{
  "success": true,
  "message": "Shipping address updated successfully.",
  "data": { "city": "Poole", "postalCode": "BH16 6FA", "country": "United Kingdom", "countryCode": "GB" }
}

422
{
  "message": "Select a valid country, or send its two-letter countryCode.",
  "errors": { "country": ["Select a valid country, or send its two-letter countryCode."] }
}
```

## SET-011: Domain on the Create Redirect form

`https://dashboard.advertsedge.com` is written in the dashboard code (`redirects/[id]/constant.ts`, line 25).

### `GET /api/dashboard/settings/store-profile`

**Where to bind:** Domain field on Settings > Redirects > Create Redirect. Show `base_url`. On edit use `domain` from the redirect itself.

**Request**

```http
GET /api/dashboard/settings/store-profile
X-Store-Hash: store-xxxxxxxxxxxx
Authorization: Bearer <admin token>
```

**Response**

```json
200  (the field you need)
{ "status": true, "data": { "base_url": "https://nts.wexldigital.com" } }
```

## SET-012: Localization

The country, units and timezone are saved as US for this store, nothing is wrong in the API. Change them on the Localization page.

About the customer password: BigCommerce also asks for a password and confirm password when you add a customer, and only staff users get an invite. Ours works the same way, so I left it.

### `PUT /api/dashboard/settings/localization`

**Where to bind:** Settings > Localization, Save button. It is already bound, only the values need to change.

**Request**

```json
{
  "country": { "defaultCountry": "United Kingdom", "countryCode": "GB" },
  "physicalDimensions": { "weightUnit": "kg", "lengthUnit": "cm" },
  "dateTimezone": { "timezone": "Europe/London" }
}
```

**Response**

```json
200  (main fields)
{
  "success": true,
  "data": {
    "country": { "defaultCountry": "United Kingdom", "countryCode": "GB" },
    "physicalDimensions": { "weightUnit": "kg", "lengthUnit": "cm" },
    "dateTimezone": { "timezone": "Europe/London" }
  }
}
```

## SET-013: Order notification email

The API accepts several addresses with commas between them. If the form refuses the comma, remove the single email check on that input.

### `GET /api/dashboard/order-notifications/settings`

**Where to bind:** Settings > Order notifications, on load. If `data` is null, fill the input with `defaultEmailAddress`, which is the store email.

**Request**

```http
GET /api/dashboard/order-notifications/settings
X-Store-Hash: store-xxxxxxxxxxxx
Authorization: Bearer <admin token>
```

**Response**

```json
200  nothing saved yet
{
  "status": true,
  "message": "Order notification settings retrieved successfully",
  "data": null,
  "allowedStatuses": ["..."],
  "defaultEmailAddress": "sales@example.com"
}
```

### `POST /api/dashboard/order-notifications/settings`

**Where to bind:** Save button on the same page.

**Request**

```json
{
  "emailEnabled": true,
  "emailAddress": "orders@example.com, warehouse@example.com",
  "notifyOnStatuses": []
}
```

**Response**

```json
200  (main fields)
{
  "status": true,
  "message": "Order notification settings updated successfully",
  "data": { "emailAddress": "orders@example.com,warehouse@example.com", "emailEnabled": true, "notifyOnStatuses": [] }
}
```

## SET-017: API error messages

Nothing to bind. If the frontend compares error text anywhere, use the status code instead, because these messages changed:

```json
404  wrong URL or missing record
{ "status": false, "message": "Not found." }

405  wrong method
{ "status": false, "message": "Method not allowed." }

400  store header missing or wrong
{ "success": false, "message": "The store could not be identified." }
```

Messages we wrote ourselves, like "Product not found.", are the same as before. `APP_DEBUG` must be `false` on the live server.

## SET-018: HTML in product descriptions

The API did not clean this HTML before. Now scripts, `onclick` type attributes and `javascript:` links are removed from the description and warranty when a product is saved, from the form, the API or an import. Normal formatting, tables, images and YouTube, Vimeo and Google Maps embeds stay.

Nothing to bind. The product save API is the same, the saved description can just come back without the unsafe part.

**Request**

```json
{ "description": "<p>750W power supply</p><script>alert(1)</script>" }
```

**Saved and returned as**

```json
{ "description": "<p>750W power supply</p>" }
```

Products saved earlier are not touched by the deploy. `php artisan products:clean-descriptions` lists the ones that would change, and `--apply` cleans them.

## SET-020: Product link

The product lists already return one correct link for each product, `productUrl`. The storefront builds its own links from the SKU and category, which is why it gets all those redirects.

### `GET /api/web/products/products`

**Where to bind:** every product card (home page, category, search, related). Use `productUrl` as the link, not the SKU or the category slug.

**Request**

```http
GET /api/web/products/products?page=1
X-Store-Hash: store-xxxxxxxxxxxx
```

**Response**

```json
200  (one product, only the field you need)
{ "id": 94404, "name": "BXG1 Desktop Processor", "productUrl": "/products/bxg1-desktop-processor.html" }
```

## SET-021: Already fixed

Decimal places save correctly now, the sheet already says so. For reference it is `decimalPlaces` in `PUT /api/dashboard/currencies/{id}`.

**Where to bind:** already bound on Settings > Currencies > Edit.

**Request**

```json
{ "decimalPlaces": 3 }
```

**Response**

```json
200  (main fields)
{ "status": true, "data": { "id": 1, "code": "USD", "decimalPlaces": 3 } }
```

## SET-022: Automatic exchange rates

This is in the API and in our newer dashboard code. Rates update every 4 hours when automatic is on. Like in BigCommerce, automatic is for currencies that are charged in the store's default currency. A currency that charges in its own money has a fixed rate, with a button to get the current one.

### `PUT /api/dashboard/currencies/{id}`

**Where to bind:** Settings > Currencies > Edit, the rate option (automatic or static) and Save.

**Request**

```json
{ "isTransactional": false, "autoUpdate": true }
```

**Response**

```json
200  (main fields)
{
  "status": true,
  "data": {
    "id": 7,
    "code": "QAR",
    "exchangeRate": 3.64,
    "isTransactional": false,
    "autoUpdate": true,
    "rateMode": "dynamic",
    "rateUpdatedAt": "2026-12-26T12:00:00.000000Z"
  }
}
```

### `POST /api/dashboard/currencies/{id}/refresh-rate`

**Where to bind:** "Get current rate" button on the edit form. For all currencies together use `POST /api/dashboard/currencies/refresh-rates`.

**Request**

```http
POST /api/dashboard/currencies/7/refresh-rate
X-Store-Hash: store-xxxxxxxxxxxx
Authorization: Bearer <admin token>
```

**Response**

```json
200  (main fields)
{
  "status": true,
  "message": "Exchange rate updated",
  "data": { "id": 7, "code": "QAR", "exchangeRate": 3.64, "autoUpdate": true }
}
```

## SET-023: Shipping badge unit

Already solved with this API.

### `GET /api/dashboard/general/defaults`

**Where to bind:** wherever the weight unit is shown, instead of the fixed "LBS".

**Request**

```http
GET /api/dashboard/general/defaults
X-Store-Hash: store-xxxxxxxxxxxx
Authorization: Bearer <admin token>
```

**Response**

```json
200  (main fields)
{
  "status": true,
  "data": {
    "code": "USD",
    "symbol": "$",
    "physicalDimensions": { "weightUnit": "oz", "lengthUnit": "in" },
    "dateTimezone": { "timezone": "America/New_York" }
  }
}
```

## Points that need no API

- **SET-006** (storefront security headers), **SET-014** (`x-powered-by` on the dashboard) and **SET-016** (CSP): set in `next.config.ts` of each app. For SET-014 it is one line, `poweredByHeader: false`.
- **SET-015** (dashboard in search engines): add a `robots.txt` with `Disallow: /` and the header `X-Robots-Tag: noindex, nofollow`.
- **SET-007** (login token in localStorage): the API and the storefront are on different domains, so browsers would block a cookie set by the API. The storefront has to keep the token itself. Call login from a Next.js route, save the token there in an HttpOnly, Secure cookie, and add the `Authorization` header on the server.
- **SET-019** (404 pages): the API already answers 404 for a product or page that doesn't exist. The storefront has to call `notFound()` before it starts sending the page, otherwise Next.js has already sent a 200.
