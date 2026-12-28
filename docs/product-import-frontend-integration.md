# Spreadsheet imports: frontend integration

Covers the product, customer and tracking-number import endpoints. All of them sit behind the usual `store.hash` and `tenant.dashboard` middleware.

The success responses are unchanged. What is new:
- one product import per store at a time (409);
- size, row and column limits on every import (422).

## Product import

`POST /api/admin/products/import-csv` (multipart, field `file`: `.xlsx`, `.xls` or `.csv`)

| Status | Body | When |
|---|---|---|
| 200 | `{"success": true, "progress_key": "import_progress_s{storeId}_{uuid}"}` | Queued. Unchanged. |
| 409 | `{"error": "A product import is already running for this store. Wait for it to finish, then try again."}` | **New.** Another product import for this store has not finished yet. |
| 422 | `{"message": "...", "errors": {"file": ["..."]}}` | Validation: missing file, wrong type, **too large, too many rows or too many columns (new)**. |
| 422 | `{"error": "Unable to read the uploaded spreadsheet."}` | The file could not be read. Unchanged. |

Limit messages in `errors.file[0]` (defaults shown; operations can change them):

- `Product import files can be at most 20 MB.`
- `The file has 30,000 rows. Product imports can take at most 25,000 rows per file: split it into smaller files and import them one after another.`
- `The file has 150 columns. Product imports can take at most 120 columns: remove the columns you do not need.`

Rows are data rows. The heading row and blank rows are not counted, so the number matches the progress `total`.

### The per-store lock

- The lock is taken when the upload is accepted. It is held until the last queued chunk finishes, until the import fails for good, or until the upload request itself fails.
- Cancelling (`POST /api/admin/products/cancel-import` with `progress_key`) frees the store at once. The cancelled import's remaining chunks skip their rows.
- Stores never block each other.
- A crashed worker cannot block a store for good: the lock expires after 2 hours without progress.

Frontend handling:
1. Disable the submit button while the upload request is in flight, so one click sends one request.
2. On 409, show the `error` text and keep the user's file selected so they can retry later. Do not retry automatically.
3. Keep polling `GET /api/admin/products/import-progress/{progressKey}` as before. The store can accept a new import once `status` is `completed`, `completed_with_errors`, `failed` or `cancelled`.

## Product import wizard (BigCommerce-style)

New endpoints that copy BigCommerce's **Products › Import** wizard: step 1 is the upload and options, step 2 is "Link Import Fields", step 3 is progress and the report. They live next to `import-csv`, which is unchanged. The routes are served under `/api/dashboard/products/import/...` (the real prefix of every route in this document), need the `import_products` permission and the `X-Store-Hash` header, and use camelCase keys throughout.

### Matching and overwrite

- Each row is matched to an existing product by **SKU**, then by **Product Name**. The name comparison is case-insensitive (MySQL collation), as in BigCommerce. Product ID is never used for matching: IDs from another platform's export would hit the wrong products.
- If a match is found and `overwriteExisting` is false, the row is **skipped**, with a message in the log. If it is true, the product is **updated**. If no match is found, a new product is **created**. A new product needs a Product Name.
- A product matched by name takes the row's SKU.
- An update writes **only the mapped fields**. Unmapped fields, the slug and anything else not in the file are not changed.
- If `ignoreBlankValues` is true (the default), a blank cell keeps the current value. If it is false, a blank cell clears the field.
- Variant rows (Item Type `SKU` or `Rule`) are skipped: the platform has no variants yet.
- A bad value, such as a price that is not a number, fails only its row.

### 1. `GET /products/import/fields`

Returns `{fields: [{field, label, group, supported}], options: {...defaults}, optionTypes: [...]}`. `supported: false` fields (downloads, metadata, shipping groups, event date details, Product ID) are listed as in BigCommerce but are never written.

### 2. `POST /products/import/upload` (multipart)

| Field | Default | BigCommerce option |
|---|---|---|
| `file` (`.csv`, `.xlsx`, `.xls`) | required | Upload a CSV file |
| `bulkEditTemplate` | false | File was exported using the 'Bulk Edit' template. Use it for files from our own `export-csv` (where `Retail Price` is the price) |
| `overwriteExisting` | false | Overwrite existing products |
| `deleteExistingImages` | false | Delete existing images. Only with overwrite, and only for rows that have images |
| `deleteExistingDownloads` | false | Delete existing downloads. Accepted, no effect: there are no downloads |
| `detectCategories` | true | Detect product categories from CSV file |
| `categoryId` | null | Category to import into when `detectCategories` is false. Required then, and must belong to the store |
| `ignoreBlankValues` | true | Ignore blank values during import |
| `defaultOptionType` | `S` | Default Option Type (`C`, `RB`, `RT`, `S`, `P`, `PI`, `CS`). Accepted, no effect yet |
| `hasHeaders` | true | File contains headers |
| `fieldSeparator` | `,` | Field Separator |
| `fieldEnclosure` | `"` | Field Enclosure |

Booleans can be `true`/`false` or `1`/`0`. Response `200`:

```json
{
  "importId": "uuid",
  "fileName": "products.csv",
  "totalRows": 120,
  "hasHeaders": true, "fieldSeparator": ",", "fieldEnclosure": "\"",
  "columns": [{"index": 0, "header": "Product Name", "sample": "Blue Mug"}],
  "fields": [{"field": "productName", "label": "Product Name", "group": "product", "supported": true}],
  "fieldMap": {"productName": 0, "productCodeSku": 1, "price": null},
  "options": {"overwriteExisting": false, "ignoreBlankValues": true, "detectCategories": true, "...": "..."}
}
```

`fieldMap` is the suggested map: columns are matched by their headings, so a BigCommerce export maps itself. Show one select per field ("Match "Product Name" with: [Ignore | columns...]"), preselected from `fieldMap`. Image fields repeat per image found in the headings: `productImageFile1`, `productImageUrl1`, `productImageDescription1`, `productImageIsThumbnail1`, `productImageSort1`, `productImageFile2`... Errors are `422` (file, limits, "The file has no product rows.", `categoryId`) or `400` (no store). The upload is kept for 2 hours.

### 3. `POST /products/import/start` (JSON)

```json
{"importId": "uuid", "fieldMap": {"productName": 0, "productCodeSku": 1, "price": 2, "category": [5, 6]}}
```

- `fieldMap` values are column indexes or `null` (Ignore). Only `category` may take several columns, like BigCommerce's "My category information is in more than one column".
- Product Name or Product Code/SKU must be mapped.
- Any step 1 option can be sent again here to override it.

Responses:

| Status | Body |
|---|---|
| 200 | `{"progressKey": "import_progress_s{storeId}_{uuid}", "totalRows": 120, "status": "queued"}` |
| 404 | The upload expired or was already started |
| 409 | The same message and per-store lock as `import-csv` |
| 422 | `errors["fieldMap"]`, `errors["fieldMap.{field}"]` or `errors["categoryId"]` |

### 4. Progress and cancel

- Wizard imports end `failed` only when every row failed. An import whose rows were all skipped (for example a re-import without `overwriteExisting`) ends `completed_with_errors`, as BigCommerce reports it ("0 imported, 10 skipped"). The original `import-csv` keeps its rule.
- Row checks as in BigCommerce: Product Name at most 250 characters, Product Code/SKU at most 255, and prices, costs, shipping cost and dimensions cannot be negative. Such a row fails with a message; a database error shows "The row could not be saved. Check its values and try again." (the details are in the server log).
- `GET /products/import/progress/{progressKey}` returns `{current, total, imported, created, updated, skipped, failed, status, errors: [{row, outcome, error}], warnings: [{row, warning}]}`. Progress is written in batches (every 25 rows or every second), so `current` moves in steps. This is the same endpoint as `import-progress`, which now also returns `created`, `updated` and `warnings`. `imported = created + updated`. Warnings are images that could not be read; the row itself is still imported.
- `POST /products/import/cancel` takes `{"progressKey": "..."}`. The original `cancel-import` with `progress_key` still works.

Field formats:
- **Category:** `Shop All;Kitchen/Pans`, with `;` between categories and `/` between levels. Missing categories are created. On overwrite, the row's categories replace the product's. The Bulk Edit `Category Details` format is understood too.
- **Yes/no fields:** `Y`/`N`.
- **Track Inventory:** `none`/`by product`/`by option`.
- **Product Type:** `P`/`D`.
- **Custom fields:** `Name=Value;Name2=Value2`.
- **Images:** a URL (downloaded through the SSRF-safe fetcher) or a file in `public/product_images`. Re-importing the same image updates it; it is not added twice.

## "Last imported" product view

`GET /api/dashboard/products/products-list?lastImported=1`

BigCommerce's **Last imported** preset view: only the products created or updated by the store's most recent product import. The response is the same as without the filter.

- It has one value, on (`1` or `true`), like BigCommerce's "Last imported: Enabled". Leave the parameter out to turn it off; `0` and `false` are ignored.
- It combines with search, sorting, paging and every other filter of the list.
- Imports from the wizard and from `import-csv` both count. Skipped and failed rows are not listed. An import that writes no product leaves the previous list in place.
- The list fills while an import is running, and a cancelled import lists what it wrote before it stopped.
- It is empty until the store's first import after the migration `2026_12_24_000002_add_last_imported_at_to_products` (run it on every tenant). Earlier imports were not recorded.

Frontend: add a "Last imported" tab after "Inventory low", with the filter chip "Last imported is enabled".

## Customer import

`POST /api/admin/customers/import` (multipart, field `file`)

New 422 responses use the endpoint's existing error shape, `{"error": "..."}`, for example:

- `Customer import files can be at most 10 MB.`
- `The file has 12,000 rows. Customer imports can take at most 10,000 rows per file: split it into smaller files and import them one after another.`

Default limits are 10 MB, 10,000 rows and 60 columns. The success response is unchanged.

## Tracking-number import

`POST /api/dashboard/orders-tracking/tracking/import` (multipart, field `file`; optional `hasHeaders`, `separator`, `enclosure`)

The BigCommerce-style import wizard for tracking numbers (upload, link fields, start, results, report) is described in [tracking-import-frontend-integration.md](tracking-import-frontend-integration.md).

Limit errors are validation errors on `file`, in the same shape as the endpoint's other validation errors: `{"message": "...", "errors": {"file": ["..."]}}`. Default limits are 10 MB, 10,000 rows and 30 columns. The maximum file size was previously 500 MB.

## Configuration (operations)

`config/imports.php`, all optional environment overrides:

| Variable | Default |
|---|---|
| `PRODUCT_IMPORT_MAX_FILE_SIZE_KB` | 20480 |
| `PRODUCT_IMPORT_MAX_ROWS` | 25000 |
| `PRODUCT_IMPORT_MAX_COLUMNS` | 120 |
| `PRODUCT_IMPORT_LOCK_SECONDS` | 7200 |
| `CUSTOMER_IMPORT_MAX_FILE_SIZE_KB` | 10240 |
| `CUSTOMER_IMPORT_MAX_ROWS` | 10000 |
| `CUSTOMER_IMPORT_MAX_COLUMNS` | 60 |
| `TRACKING_IMPORT_MAX_FILE_SIZE_KB` | 10240 |
| `TRACKING_IMPORT_MAX_ROWS` | 10000 |
| `TRACKING_IMPORT_MAX_COLUMNS` | 30 |
| `TRACKING_IMPORT_LOCK_SECONDS` | 7200 |

The web server and PHP upload limits (`client_max_body_size`, `upload_max_filesize`, `post_max_size`) must be at least the largest file-size limit. Otherwise an oversized upload is refused there, without these messages. The product import lock needs a cache store shared by all web and queue servers (Redis or database).
