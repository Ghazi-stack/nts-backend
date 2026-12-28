# Tracking-number import wizard: frontend integration

This document is for the dashboard frontend. It describes the API behind Orders › Tracking numbers. The wizard works like BigCommerce's own tracking-number import: the same three steps, the same options and the same messages.

The original single-call endpoint `POST /api/dashboard/orders-tracking/tracking/import` is unchanged and keeps working.

All endpoints below are under `/api/dashboard/orders-tracking/tracking/import`. They need the usual `store.hash` and `tenant.dashboard` headers. The user needs the "All orders" permission and either "Import tracking numbers" or "Edit orders". All request and response keys are camelCase.

## What an import does

For each line of the file:

1. The order is found by order number among the store's placed orders. A leading `#` is ignored, so `#225` and `225` are the same order. (BigCommerce itself rejects `#225`.)
2. If the order still has units to ship, a new **shipment** is created with every unit not yet shipped. It carries the tracking number and carrier, the order's shipping method and today's date. This happens whatever status is chosen, including "-- Do not update --". This is what BigCommerce does: tracking numbers live on shipments.
3. If nothing is left to ship, the line is a **duplicate** and nothing changes. The exception is "Override existing details": then every shipment of the order gets the new tracking number. With override the carrier cannot change, and a different carrier fails the line.
4. If "Update order status to" is not "-- Do not update --", the order gets that status.

**Emails.** No separate shipment email is sent. A changed status sends the normal order-status email when that status is turned on in Settings › Order notifications. For "Shipped", that email lists the shipped products and the tracking number. With "-- Do not update --" the customer gets no email. This matches what BigCommerce sent in a test.

**Where the result shows.**
- Shipments list
- Order detail: the shipments, plus timeline events "Shipment created", "Tracking information updated" and "Order status changed"
- The Tracking numbers list and export
- The storefront order page

## Step 1: Import details and file

### `GET /fields`

Returns everything the first two pages need:

```json
{
  "fields": [
    {"key": "orderNumber", "label": "Order number", "required": true},
    {"key": "trackingNumber", "label": "Tracking number", "required": true},
    {"key": "trackingCarrier", "label": "Tracking carrier", "required": false}
  ],
  "statuses": [
    {"value": null, "label": "-- Do not update --"},
    {"value": "Pending", "label": "Pending"},
    {"value": "Awaiting Payment", "label": "Awaiting payment"}
  ],
  "carriers": [{"code": "17postservice", "name": "17 Post Service"}],
  "options": {"statusToSet": "Shipped", "overrideExisting": false, "hasHeaders": true, "fieldSeparator": ",", "fieldEnclosure": "\""},
  "maxFileSizeKb": 10240
}
```

`statuses` holds all 15 entries, in BigCommerce's order; the example shows the first three. `carriers` is BigCommerce's full list of 913 carrier codes, also shortened here.

### `GET /template`

Downloads `tracking-number-import.csv`, in the format of BigCommerce's sample file:

```
order_number,tracking_number,tracking_carrier
100,1Z999AA10123456784,ups
```

### Page texts (BigCommerce)

| Element | Text |
|---|---|
| Title | Import tracking numbers |
| Intro | You can import tracking numbers to your store from a csv file on your computer or server. |
| Section | Order status details |
| Field | Update order status to (default: Shipped) |
| Help | The status of the orders for the tracking numbers you import can be updated at the same time. Choose a status from the list, or choose "-- Do not update --". |
| Section | Import details |
| Field | Override existing details, with checkbox "Yes, override existing records" |
| Help | If checked, any existing items with the same name will be updated with the information from the csv file. |
| Section | File details |
| Field | Import file: "Upload a csv file from my computer" |
| Field | Import file contains headers (checked by default) |
| Help | If the first line of your import file contains headers, each header should be separated with a field seperator (usually a comma). |
| Field | Field separator (default `,`) |
| Help | Enter in the character that is used in your csv import file to separate each field or column. Make sure this character does not appear elsewhere in the csv file. Usually in a csv (comma-separated values) file this character is a comma. |
| Field | Field enclosure (default `"`) |
| Help | All fields must be enclosed by this character. For example, a record might look like this: "test@test.com", "21", "Male" |
| Buttons | Cancel, Next » |

BigCommerce's "Use a file already on the server" option is not offered.

### `POST /upload` (multipart)

| Field | Notes |
|---|---|
| `file` | Required. csv, txt, xlsx or xls, up to `maxFileSizeKb`. |
| `statusToSet` | A status `value` from `/fields`. Send it **empty** for "-- Do not update --". Leave it out for the default, `Shipped`. |
| `overrideExisting` | `true` / `false`, default `false`. |
| `hasHeaders` | default `true` |
| `fieldSeparator`, `fieldEnclosure` | one character each |

Response:

```json
{
  "importId": "uuid",
  "fileName": "tracking.csv",
  "totalRows": 5,
  "hasHeaders": true,
  "fieldSeparator": ",",
  "fieldEnclosure": "\"",
  "columns": [{"index": 0, "header": "Order ID", "sample": "228"}],
  "fields": [],
  "fieldMap": {"orderNumber": null, "trackingNumber": 1, "trackingCarrier": null},
  "options": {"statusToSet": "Shipped", "overrideExisting": false}
}
```

`fieldMap` is the suggested link for each field. A column links by itself only when its heading is the field name, ignoring case, spaces and punctuation: "Tracking Number", `tracking_number`, `order_number`. "Order ID" is not linked by itself, which is also how BigCommerce behaves. Without headings, columns are named "Column 1", "Column 2", and so on.

Errors are validation errors on `file` or `statusToSet`. They include the size, row and column limits, and "The file has no tracking number rows."

## Step 2: Link import fields

Page text: "Use the form below to define which import fields should map to which tracking number fields." Heading: "Link import fields". There are three dropdowns:
- Match "Order number" with:
- Match "Tracking number" with:
- Match "Tracking carrier" with:

Each dropdown lists "Ignore" followed by the file's `columns`. The buttons are Cancel and Next ».

When Next is pressed, the page moves to step 3. BigCommerce's step 3 is "Your tracking numbers are now ready to be imported into your store." with a single **Start import** button. Call `/start` when Start import is pressed. Check the links before showing step 3, either by calling `/start` or by applying the same two checks in the frontend.

### `POST /start` (JSON)

```json
{"importId": "uuid", "fieldMap": {"orderNumber": 0, "trackingNumber": 1, "trackingCarrier": 2}}
```

Use `null` or `-1` for "Ignore". The same column may be linked to two fields; BigCommerce allows this too. The two required fields are checked one at a time, with BigCommerce's exact messages:

- `fieldMap.orderNumber`: "The 'Order Number' field is not linked. You must link this field to continue."
- `fieldMap.trackingNumber`: "The 'Tracking Number' field is not linked. You must link this field to continue."

BigCommerce shows these in a "Confirmation" dialog with an Ok button.

Response: `{"progressKey": "...", "totalRows": 5, "status": "queued"}`. The import runs on the `imports` queue.

Other responses:
- **404**: the upload expired or was already used. Upload the file again.
- **409**: another tracking import is still running for this store.

## Step 3: Results

### `GET /progress/{progressKey}`

Poll this endpoint until `finished` is `true`.

```json
{
  "current": 5, "total": 5,
  "imported": 2, "updated": 2, "duplicates": 1, "failures": 2, "warnings": 0,
  "status": "completed_with_errors", "finished": true
}
```

`status` is one of `queued`, `processing`, `completed`, `completed_with_errors` or `failed`. `failed` means the import stopped on an unexpected error, and then `message` is set.

Results page texts (BigCommerce). For any count of 1, use the singular wording, for example "1 tracking number was imported successfully".

- Intro: The import process is now complete and the results are shown below.
- Green box: The order tracking number import has completed successfully
- `{imported}` tracking numbers were imported successfully
- `{updated}` tracking numbers were updated successfully. This counts the orders that got a new shipment.
- `{duplicates}` duplicate tracking numbers were not imported [More Information]
- `{failures}` tracking numbers failed to be imported [More Information]
- `{warnings}` tracking numbers were not able to be fully imported [More Information]

### `GET /report/{progressKey}?type=duplicates|failures|warnings`

This is the "More Information" popup.

```json
{
  "type": "failures",
  "title": "Invalid Records",
  "description": "The following lines were not imported because they contain invalid or missing data.",
  "records": [
    {"line": 5, "text": "227,,ups,2026-12-22,empty tracking", "reason": "Missing tracking number", "orderNumber": "227", "trackingNumber": ""}
  ]
}
```

Show each record as BigCommerce does:
- failures: `Line {line} {text} <-- {reason}`
- duplicates: `Line {line} {text}`, where `text` is the order number and the tracking number

`line` counts data lines from 1, without the heading line. The popup's button is "Close Window". At most 1,000 lines are kept per import, duplicates and failures together.

| type | title | description |
|---|---|---|
| duplicates | Duplicate Records | The following records were not imported because they already exist. |
| failures | Invalid Records | The following lines were not imported because they contain invalid or missing data. |
| warnings | Import Warnings | The following records were imported, however not all information was able to be imported successfully. |

Failure reasons:

| Reason | When |
|---|---|
| Missing tracking number | The tracking number is empty. |
| Invalid order number or order is digital only | No placed order with this number, or the order has only digital products. |
| Invalid Tracking Carrier. Please check tracking carrier list or enter empty string ''. | The carrier is not a BigCommerce code. An empty carrier is allowed. |
| Tracking Carrier is not same as existing shipping provider. Please re-create shipment to update tracking carrier. | Override with a carrier that differs from the one on the shipments. |
| Orders with the status "Cancelled" cannot be shipped. | The order is Cancelled, Declined, Refunded or Incomplete. |

## Configuration

`TRACKING_IMPORT_MAX_FILE_SIZE_KB` (10240), `TRACKING_IMPORT_MAX_ROWS` (10000), `TRACKING_IMPORT_MAX_COLUMNS` (30) and `TRACKING_IMPORT_LOCK_SECONDS` (7200) in `config/imports.php`. A queue worker must listen on the `imports` queue.
