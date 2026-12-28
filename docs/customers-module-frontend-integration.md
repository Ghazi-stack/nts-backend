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

## 3. Already supported by the backend (frontend only)

- **Store credit field (CUS-005/006):** `storeCredit` on add-customer, update-customer, get-customer and the customer list.
- **Customer list filters (CUS-008):** `get-customers` accepts `creditFrom`, `creditTo`, `customerGroup`, the join-date range filters and `search`. Each row has `storeCredit` and the join date.
- **Several addresses on Add customer (CUS-009):** `addresses[]` with `addressLine1` (required), `addressLine2`, `city`, `state`, `zip`, `country`, `firstName`, `lastName`, `phone`, `companyName`, `type` and `isDefault`.
- **Email/password pre-filled on Add customer (CUS-001):** the browser's autofill. Set `autocomplete="off"` on the email field and `autocomplete="new-password"` on both password fields.
- **Order heading on a forbidden order page (CUS-011):** the API returns only `"Order not found or access denied"`. The order number shown comes from the page URL; show a generic message instead.
