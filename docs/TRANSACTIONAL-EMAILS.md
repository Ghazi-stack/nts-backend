# Transactional Emails

Store-editable customer emails, managed from **Dashboard → Marketing → Transactional Emails** (BigCommerce-style).

This document describes the implemented behavior, the template language, rollout steps for existing stores, and the work needed in the dashboard frontend.

---

## 1. How it works

For every email the platform sends, each store has one template row in its tenant database (`transactional_email_templates` + `transactional_email_phrases`, keyed by `store_id` = the store's legacy id, else registry id).

When an email is sent:

1. **Enabled check.** The sending code calls `TransactionalEmailService::isEnabled($storeId, $key)`. If the store disabled the template, the customer email is skipped (logged as `Transactional email skipped: template disabled`). Admin copies (`MAIL_FROM_SB_ADMIN`) are always sent.
2. **Content.** The Mail class calls `StoreMailable::buildFromStoreTemplate()`:
   - If the store's template is a **live (v2) template**, subject, HTML, from name, reply-to, cc and bcc come from the template.
   - Otherwise (no row, an old demo template, or a render error) the built-in Blade view is used, so the email is never lost.

A template is **live** when its HTML contains the marker comment `{{!-- email-engine:v2 --}}` (`TransactionalEmailService::LIVE_MARKER`). The comment is removed when rendering and never appears in the email.

The original seeded templates contained demo content ("Demo Product", "John Doe"), so they are deliberately **not** live. A store's templates become live when:
- the upgrade command is run (section 4), or
- the store owner clicks **Reset to default** on a template.

### Code map

| Piece | File |
|---|---|
| Template engine (Handlebars-style, no PHP/Blade execution) | `app/Services/EmailTemplateEngine.php` |
| Data passed to templates, sample data, variable list | `app/Services/TransactionalEmailContext.php` |
| Enabled check, render, live check | `app/Services/TransactionalEmailService.php` |
| Template-or-Blade helper for Mail classes | `app/Mail/StoreMailable.php` (`buildFromStoreTemplate`) |
| v2 default templates | `database/seeders/TransactionalEmailLiveTemplates.php` |
| Original defaults (kept for upgrade comparison) | `TransactionalEmailTemplateSeeder::legacyTemplates()` |
| Upgrade logic / command | `app/Services/TransactionalEmailTemplateUpgrader.php`, `php artisan transactional-emails:upgrade` |
| Dashboard API | `app/Http/Controllers/api/Admin/TransactionalEmailController.php` |

---

## 2. Which template controls which email

All 14 templates keep the original (BigCommerce-style) design and phrases. Only the demo values were replaced with real data.

| Template key | Email | Sent from | Toggle stops the customer email | Content from template |
|---|---|---|---|---|
| `order_email` | Order confirmation (`OrderPlacedMail`) | Storefront checkout, dashboard order, new-customer order (`Web/OrderController`) | Yes (admin copy always sent) | Yes |
| `order_status_update` | Status change (`OrderStatusUpdatedMail`) | `OrderController::updateOrderStatus` for Awaiting Fulfillment, Awaiting Shipment, Partially Shipped, Shipped, Completed, Refunded | Yes (admin copy always sent) | Yes |
| `order_ready_for_pickup` | Status change to **Awaiting Pickup** (`OrderStatusUpdatedMail`) | same | Yes | Yes |
| `guest_account_created` | Guest checkout "create your account" (`GuestAccountMail`) | Storefront checkout | Yes | Yes |
| `account_created` | Welcome + set password (`WelcomeLoginMail`), customer registration (`UserRegistrationMail`, customers only) | Dashboard customer create, new-customer order, storefront register | Yes (registration admin copy always sent) | Yes |
| `sign_in_link_request` | Magic sign-in link (`MagicLinkMail`) | `AuthController::sendMagicLink` | Yes (disabled = no token, same API response) | Yes |
| `password_reset` | **Forgot-password link** (`CustomResetPasswordNotification`) | `AuthController::forgotPassword`, forced reset at login | **No**: always sent, so customers can always reset their password. (The toggle only stops the separate "password was reset" confirmation, which keeps its built-in design.) | Yes |
| `order_notification` | Order messages: the store's reply to the customer, and the customer's message to the store admin | `CustomerMessageController::adminReply`, `CustomerMessageController::store` | Yes | Off: the customer gets no email; the admin still gets the default email `CustomerMessageAdminMail`. On without a usable store template: the built-in default template. To the admin: "Hello {{name}}" is the store, `{{store}}` in phrases is the customer's name, the button opens the dashboard, Reply-To is the customer |
| `return_requested` | **New.** Return request confirmation | `OrderController::submitReturnRequest` (storefront `POST orders/return-order`) | Yes | Yes when the template is live; otherwise the built-in default template is sent (phrases the store edited and from/reply-to/cc/bcc are kept) |
| `account_settings_edited` | **New.** "Your account details have changed" (lists Email, Password, Name, Phone, Company), sent to the address the account had **before** the change | `CustomerController::updateAccount` | Yes | Yes; sent only when the template is live |
| `product_review_request` | **New.** Product review request (one "Review product" link per item, to the product page) | `reviews:send-review-requests` (hourly), N days after the order is marked Shipped or Completed (Settings > Store settings > Miscellaneous > Product Review Emails). Guests only when "send product review emails to guest customers" is on. Sent once per order (`review_request_sent` timeline event) | Yes | Yes when the template is live; otherwise the built-in default template |

`return_requested` and `account_settings_edited` have no built-in (Blade) version. `return_requested` falls back to the built-in default template (`TransactionalEmailLiveTemplates`), so customers get it even before the store's templates are upgraded (logged as `Transactional email sent with built-in default template`). `account_settings_edited` is still sent only after the upgrade (section 4).

Not affected by templates:
- **Store owner / staff emails** (registration, store access, admin password reset).
- **`ShipmentReadyMail`** ("ready to ship"). There is no matching template.

### Templates with no sending feature yet

These templates have a working preview with sample data, but the platform has no feature that sends them (`sendsEmail: false` in the API):

| Key | Missing feature |
|---|---|
| `return_status_change` | There is no endpoint to change a return request's status. |
| `gift_certificate_recipient` | There is no gift certificate feature. |
| `guest_order_access` | There is no "email me my order link" flow (`orders/track-order` returns JSON only). |

Pickup: the platform has no pickup-location settings (address, opening hours), so "Order ready for pickup" shows the store name and website as the location.

---

## 3. Template language

The syntax is Handlebars-style, the same family BigCommerce uses. Templates are data-only: PHP, Blade and `<?php ?>` in a template are printed as text, never executed.

| Syntax | Meaning |
|---|---|
| `{{order.id}}` | Value, HTML-escaped |
| `{{{value}}}` | Value, not escaped |
| `{{lang 'title'}}` | A phrase from the template's **Phrases** tab. Phrases may contain HTML and their own `{{...}}` |
| `{{#each order.items}} … {{/each}}` | Loop. Inside the loop, item fields are available by name (`{{name}}`, `{{price}}`), plus `{{@index}}`, `{{@number}}`, `{{@first}}`, `{{@last}}`. Outer values are available by name or with `../` |
| `{{#if x}} … {{else}} … {{/if}}` | Condition. Empty string, `0`, `false` and empty list count as false |
| `{{#unless x}} … {{/unless}}` | Inverse condition |
| `{{!-- comment --}}` | Removed from the output |

Rules:
- Unknown values print as empty.
- Inside a loop, use item fields as `{{this.quantity}}`: a plain `{{quantity}}` could be confused with a phrase of the same name.
- A typo such as a missing `{{/if}}` never stops an email; the text is printed as is.
- The subject is rendered without HTML escaping. The defaults use `{{lang 'subject'}}` as the subject, so editing the **subject** phrase changes the subject.

### Variables

`GET /api/dashboard/transactional-emails/variables/{key}` returns the exact list for each template. Summary:

| Group | Variables |
|---|---|
| Store (all) | `store.name`, `store.url`, `store.domain`, `store.logo_url`, `year` |
| Customer | `customer.first_name` (falls back to "Customer"), `customer.name`, `customer.email` |
| Order | `order.id`, `order.status`, `order.date`, `order.items[]` (`name`, `sku`, `brand`, `image_url`, `quantity`, `price`, `total`), `order.item_count`, `order.subtotal`, `order.shipping`, `order.discount`, `order.manual_discount`, `order.coupon_code`, `order.total`, `order.payment_method`, `order.shipping_method`, `order.comments`, `order.tracking_number`, `order.billing_address.*` (`full_name`, `company`, `email`, `phone`, `address_line_1`, `address_line_2`, `city`, `state`, `zip`, `country`, `city_line`) |
| Status | `status.name`, `status.message`, `status.color`, `shipment.method`, `shipment.shipped_by` |
| Links | `links.order_status`, `links.account`, `links.register`, `links.set_password`, `links.sign_in` |
| Message | `message_data.subject`, `message_data.body` (`order_notification`) |
| Return | `return.reason`, `return.action`, `return.comments`, `return.status`, `return.items[]`, `links.return_status` |
| Account | `account.changes` (`account_settings_edited`) |
| Gift (preview only) | `gift.from_name`, `gift.from_email`, `gift.amount`, `gift.expiry_date`, `links.redeem` |
| Password reset | `links.reset_password` |

Money values are formatted strings in the order's own currency (`currency_code`/`currency_symbol` saved on the order; symbol position, separators and decimals from the store's currency settings), for example `£25.00`. Orders without a currency fall back to `$`. `order.currency.code` and `order.currency.symbol` are also available. `order.shipping_method` is the label shown at checkout (for example "FedEx (FedEx Ground®)"). Each money value has a raw number `*_value` (for example `order.shipping_value`) that can be used in `{{#if}}`.

Older names still work so that phrases edited before the upgrade keep rendering: `{{store}}`, `{{store_url}}`, `{{name}}`, `{{email}}`, `{{id}}`, `{{order_id}}`, `{{order_total}}`, `{{status}}`, `{{link}}`, and phrase names written as `{{title}}`.

---

## 4. Rollout for existing stores

Deploying the code changes nothing visible on its own: existing stores keep their demo templates, so they keep getting the Blade emails until their templates are upgraded.

1. **Deploy** the code.
2. **Dry run** (writes nothing):
   ```bash
   php artisan transactional-emails:upgrade
   php artisan transactional-emails:upgrade --store=store-xxxxxxxxxxxx
   ```
   For each active store, the command prints one result per template:
   - `upgraded`: still the original demo template, so it will switch to the current template (same design, real data).
   - `refreshed`: an untouched earlier v2 template (only stores upgraded before this version, e.g. New Town Spares), so it will switch to the current template. v2 phrase values go back to the original wording; phrases the owner edited are kept.
   - `created`: the store has no row, so one will be created (enabled).
   - `already_current`: nothing to do.
   - `customized`: the owner edited the template, so it is left untouched. The owner can switch it with **Reset to default**.
3. **Apply** (production data change, so it needs approval and a backup first):
   ```bash
   php artisan transactional-emails:upgrade --apply
   ```
   When applied, the command:
   - leaves the enabled/disabled state untouched;
   - replaces the subject only if it was never edited;
   - keeps phrase values the owner edited and custom phrases;
   - removes only old, unused system phrases that are still at their default value.
4. **New stores.** Provisioning does not seed templates. Run the upgrade command with `--store=` for the new store (it creates the template rows).

> ⚠️ Do **not** use `php artisan seed:transactional-emails` on existing stores. That command runs the seeder with `updateOrCreate`, which overwrites every template including owner edits, and re-enables disabled templates.

---

## 5. Dashboard API

All routes are under `/api/dashboard/transactional-emails`, with middleware `store.hash` and `tenant.dashboard`. Existing request and response shapes are unchanged; new fields are additive.

| Method | Path | Change |
|---|---|---|
| GET | `/get` | Each template now also has `isLive` (bool) and `sendsEmail` (bool) |
| GET | `/get-single/{key}` | Same new fields |
| GET | **`/variables/{key}`** | **New.** Returns `{ key, isLive, sendsEmail, variables: [{ name, description }] }` |
| POST | `/preview/{key}` | Now renders with realistic sample data (order, items, totals, customer) and the real store name, URL and logo. Optional `data` overrides sample values. Response unchanged: `data.subject`, `data.html`, `data.text` |
| POST | `/send-test/{key}` | Same sample data as preview |
| POST | `/reset/{key}` | Resets HTML, subject and phrases to the current default (v2 for sending templates). Also removes old system phrases the default no longer has |
| PATCH | `/toggle/{key}` | Unchanged. Now controls sending, as described in section 2 |

---

## 6. Frontend work (dashboard)

The frontend is not in this repository. Needed changes, in priority order:

1. **Show the live state.** When `isLive` is `false` and `sendsEmail` is `true`, show a notice such as: *"Customers currently receive the standard email. Click Reset to default to use this editable template."* Without this, owners may edit a template and expect changes that don't apply.
2. **Hide or label templates that don't send.** When `sendsEmail` is `false`, show a "Not available yet" badge and disable or explain the toggle.
3. **Variables panel in the code editor.** Call `GET /variables/{key}` and list the variables with click-to-insert (`{{order.total}}`, `{{#each order.items}}…{{/each}}`, `{{lang 'title'}}`).
4. **Preview.** Call `POST /preview/{key}` after saving code or phrases and show `data.html` in a sandboxed `<iframe srcdoc>`. Sample data is filled in by the backend, so no `data` needs to be sent.
5. **Code editor warning.** If the owner removes the `{{!-- email-engine:v2 --}}` line, the template stops being live and customers get the standard email. Recommended: keep that line out of the editable area, or warn on save when it is missing (`isLive` becomes `false` after save).
6. **Reset confirmation.** "Reset to default" now replaces the HTML, the subject and the system phrases, and deletes custom phrases. The confirmation text should say so.
7. **Toggle copy.** The toggle stops the email to the customer. Admin copies are still sent. For "Account Created", disabling means customers created from the dashboard do not get their set-password link. For "Sign-in Link Request", it disables magic-link login.

No existing field was renamed or removed, so the current dashboard keeps working without these changes.

---

## 7. Testing

**Automated** (no database needed):
```bash
php artisan test tests/Unit
```
- `EmailTemplateEngineTest`: syntax, escaping, loops and conditions, phrases, legacy names, typos, and that no PHP/Blade is executed.
- `TransactionalEmailTemplatesTest`: every v2 template renders real data cleanly; correct subjects; escaping; Awaiting Pickup → pickup template; old demo templates never live; edited legacy phrases still render.
- `StoreMailableTemplateTest`: uses the template when available and falls back to Blade otherwise; reply-to, bcc and from name are applied.

**Manual, on a staging store** (cannot be automated without tenant databases):

1. Run the upgrade command for the store (dry run, then `--apply`), and check that the dashboard shows `isLive: true`.
2. Place an order. The customer gets the template email with the real items, totals and address. The admin copy arrives too.
3. Edit the "Order Email" title phrase, then place another order. The new title appears.
4. Disable "Order Email", then place an order. The customer gets nothing, the admin copy still arrives, and `laravel.log` shows `Transactional email skipped`.
5. Change status to Shipped (status template) and to Awaiting Pickup (pickup template).
6. Create a customer from the dashboard (Account Created with the set-password button), register on the storefront (Account Created with the sign-in button), and request a magic link.
7. On a store that was **not** upgraded, confirm the emails are still the standard (Blade) ones.
