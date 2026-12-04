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

## Customer import

`POST /api/admin/customers/import` (multipart, field `file`)

New 422 responses use the endpoint's existing error shape, `{"error": "..."}`, for example:

- `Customer import files can be at most 10 MB.`
- `The file has 12,000 rows. Customer imports can take at most 10,000 rows per file: split it into smaller files and import them one after another.`

Default limits are 10 MB, 10,000 rows and 60 columns. The success response is unchanged.

## Tracking-number import

`POST /api/admin/orders-tracking/tracking/import` (multipart, field `file`; optional `hasHeaders`, `separator`, `enclosure`)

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

The web server and PHP upload limits (`client_max_body_size`, `upload_max_filesize`, `post_max_size`) must be at least the largest file-size limit. Otherwise an oversized upload is refused there, without these messages. The product import lock needs a cache store shared by all web and queue servers (Redis or database).
