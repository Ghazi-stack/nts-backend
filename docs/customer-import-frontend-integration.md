# Customer import wizard: frontend integration

These endpoints copy BigCommerce's **Customers › Import** page (`/manage/customers/import`):

- Step 1: import details and the file.
- Step 2: "Link Import Fields".
- Step 3: progress and the report.

They work the same way as the product import wizard (`docs/product-import-frontend-integration.md`).

All routes are under `/api/dashboard/customers/import/...`. They need the `import_customers` permission and the `X-Store-Hash` header, and use camelCase keys throughout.

The original `POST /api/dashboard/customers/import` is **unchanged**: it is a one-shot, header-based, synchronous import. New screens should use the wizard.

| Method | Path | Purpose |
|---|---|---|
| GET | `/customers/import/fields` | Field list and option defaults (to draw step 2 before an upload, optional) |
| POST | `/customers/import/upload` | Step 1: file + options → columns and a suggested field map |
| POST | `/customers/import/start` | Step 2: confirmed field map → queued import, `progressKey` |
| GET | `/customers/import/progress/{progressKey}` | Step 3: poll |
| POST | `/customers/import/cancel` | Stop the import |

## Matching and override

- Each row is matched to a customer **of this store** by **email address**, ignoring case.
- With **Bulk Edit template** on, a row that has a **Customer ID** is matched by ID instead. This lets a bulk-edit file change a customer's email. An unknown ID fails the row. IDs are never used without the Bulk Edit template.
- If a match is found and `overwriteExisting` is false (BigCommerce's "Override existing records"), the row is **skipped**. If it is true, the customer is **updated**. If no match is found, a customer is **created**, and the row needs an email address.
- An update writes **only the mapped fields that have a value**. A blank cell keeps the stored value.
- Addresses are **added, never deleted**. An address equal to one the customer already has (line 1, line 2, city, zip and country, ignoring case) is not added again. The first address of a customer without a default address becomes the default.
- **Customer Password** creates the customer's storefront login, or sets its password. This is the same login as `POST /customers` creates. Rows without a password create no login. **No welcome email is sent** by the import.
- If a Bulk Edit row changes a customer's email, the customer's login email changes too.
- A bad value fails only its row. Examples: an invalid email, store credit that is not a number or is negative, a Y/N field with another value, or a password shorter than 7 characters.

## 1. `POST /customers/import/upload` (multipart)

| Field | Default | BigCommerce option |
|---|---|---|
| `file` | required | Upload a csv file (`.csv`, `.txt`, `.xlsx`, `.xls`; at most 10 MB, 10,000 rows, 60 columns) |
| `bulkEditTemplate` | `false` | File was exported using the 'Bulk Edit' template |
| `overwriteExisting` | `false` | Override existing records |
| `hasHeaders` | `true` | This file contains headers |
| `fieldSeparator` | `,` | Field separator (one character) |
| `fieldEnclosure` | `"` | Field enclosure (one character) |

Booleans may be sent as `true`/`false`, `1`/`0`.

Response `200`:

```json
{
  "importId": "6f1c…",
  "fileName": "customers.csv",
  "totalRows": 2,
  "hasHeaders": true,
  "fieldSeparator": ",",
  "fieldEnclosure": "\"",
  "columns": [{"index": 0, "header": "Email Address", "sample": "ann@example.com"}],
  "fields": [{"field": "email", "label": "Email Address", "group": "customer", "supported": true}],
  "fieldMap": {"email": 0, "firstName": 1, "lastName": null},
  "options": {"bulkEditTemplate": false, "overwriteExisting": false}
}
```

- `fieldMap` maps every field to a column `index`, or to `null` when no column matched.
- Show one dropdown per field. Its choices are the `columns` plus "None", and the `fieldMap` value is preselected.
- Columns are matched by BigCommerce's headings and common aliases. A file exported from our **Customers › Export** maps itself when `bulkEditTemplate` is on.
- Errors:
  - `422` with `errors.file`: missing or wrong file, file too large, too many rows or columns, or no rows.
  - `422` with `{"error": "Unable to read the uploaded spreadsheet."}`.
- The upload is kept for 2 hours.

### Fields (`group`)

| field | label | notes |
|---|---|---|
| `customerId` | Customer ID | Used only with `bulkEditTemplate` |
| `email` | Email Address | Required (or `customerId` with Bulk Edit) |
| `firstName`, `lastName`, `company`, `phone`, `notes` | | |
| `storeCredit` | Store Credit | `12.50`, `$1,250.00` |
| `customerGroup` | Customer Group | Stored as written |
| `password` | Customer Password | At least 7 characters |
| `forcePasswordReset` | Force Password Reset? | Y/N, Yes/No, 1/0, true/false |
| `receiveReviewEmails` | Receive Review/Abandoned Cart Emails? | Y/N … |
| `taxExemptCode` | Tax Exempt Category | |
| `dateJoined` | Date Joined | `supported: false`: listed, never written |
| `addresses` | Addresses | Every address in one cell, as our export writes it: `Address First Name: Jo, Address Line 1: 1 Main St, City/Suburb: Leeds, Country: UK\|Address Line 1: …` |
| `addressFirstName` … `addressType` | Address First Name, Address Last Name, Address Company, Address Line 1, Address Line 2, City/Suburb, State/Province, Zip/Postcode, Country, Address Phone, Address Type | One address in separate columns. An address without Line 1 is not imported; the row gets a warning instead. |

## 2. `POST /customers/import/start` (JSON)

```json
{"importId": "6f1c…", "fieldMap": {"email": 0, "firstName": 1, "lastName": null}, "overwriteExisting": true}
```

- Send the full `fieldMap`. Use `null` for "None".
- `bulkEditTemplate` and `overwriteExisting` may be changed here too. Values left out keep the step 1 values.

| Status | Body | When |
|---|---|---|
| 200 | `{"progressKey": "customer_import_progress_s{storeId}_{uuid}", "totalRows": 2, "status": "queued"}` | Queued |
| 422 | `errors.fieldMap` / `errors["fieldMap.<field>"]` | Email Address not mapped (and no Customer ID with Bulk Edit), unknown field, or a column outside the file |
| 404 | `{"error": "This upload has expired or was already imported. Upload the file again."}` | Each upload can be started once |
| 409 | `{"error": "A customer import is already running for this store. …"}` | One customer import per store at a time. It does not block product imports. |

## 3. `GET /customers/import/progress/{progressKey}`

```json
{
  "current": 120, "total": 500,
  "imported": 110, "created": 100, "updated": 10,
  "skipped": 6, "failed": 4,
  "status": "processing",
  "errors": [{"row": 7, "outcome": "failed", "error": "\"bob@\" is not a valid email address."}],
  "warnings": [{"row": 9, "warning": "Address 1 was not imported: it has no Address Line 1."}]
}
```

- `status` is one of `queued`, `processing`, `completed`, `completed_with_errors`, `failed` or `cancelled`. `failed` means every row failed; an import whose rows were all skipped (existing customers without Override) ends `completed_with_errors`.
- Progress is written in batches (every 25 rows or every second), so `current` moves in steps.
- Stop polling at `completed`, `completed_with_errors`, `failed` or `cancelled`.
- `row` is the line number in the file, so the heading row is line 1.
- At most 50 errors and 50 warnings are kept.
- A key from another store returns `404`.

## `POST /customers/import/cancel` (JSON)

- Send `{"progressKey": "…"}`. The response is `{"status": "cancelRequested"}`.
- Rows that are already imported stay imported.
- After a cancel, the progress `status` becomes `cancelled`.

## Notes

- The import runs on the `imports` queue, the same queue as the product import.
- One customer import runs per store at a time. A worker that stops cannot block a store for good: the lock expires after 2 hours without progress (`CUSTOMER_IMPORT_LOCK_SECONDS`).
- The staff log records the import once when the dashboard sees it finish (`customer_import`), and records each cancel (`customer_import_cancel`).
