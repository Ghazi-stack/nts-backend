# Localization settings: frontend integration

Endpoints (dashboard, `permission:settings`):

- `GET /api/dashboard/settings/localization`
- `PUT /api/dashboard/settings/localization`
- `GET /api/dashboard/settings/localization/standard-date-timezone?country=US`
- `GET /api/dashboard/settings/localization/standard-physical-dimensions?country=US`

All existing response fields are unchanged. The fields below are **additions**.

## GET response

```json
{
  "success": true,
  "data": {
    "country": { "countryCode": "PK", "defaultCountry": "Pakistan" },
    "physicalDimensions": {
      "weightUnit": "kg", "lengthUnit": "cm", "decimalToken": ".", "thousandsToken": ",",
      "decimalPlaces": 2, "factoringDimension": "product_depth",
      "dropdownOptions": {
        "weightMeasurements": [{ "label": "Pounds (LBS)", "value": "lbs" }, "…"],
        "lengthMeasurements": [{ "label": "Inches", "value": "in" }, { "label": "Centimeters", "value": "cm" }],
        "decimalPlaces": [{ "label": "0", "value": 0 }, "…", { "label": "4", "value": 4 }],
        "factoringDimensions": [{ "label": "Product depth", "value": "product_depth" }, "…"]
      }
    },
    "dateTimezone": {
      "timezone": "Asia/Karachi",
      "dstEnabled": true,
      "dateFormat": "d/m/y",
      "extendedDateTimeFormat": "d.m.Y G:i",
      "timezoneLabel": "Ekaterinburg, Islamabad, Karachi, Tashkent (GMT +5:00)",
      "dateFormatId": "dd_mm_yy_slash",
      "dateFormatSelection": { "type": "predefined", "id": "dd_mm_yy_slash", "value": "d/m/y", "displayValue": "24/07/20" },
      "customDateFormat": "D, d M Y",
      "extendedDateTimeFormatId": "dd_mm_yyyy_dot_time24",
      "extendedDateTimeFormatSelection": { "type": "predefined", "id": "dd_mm_yyyy_dot_time24", "value": "d.m.Y G:i", "displayValue": "24.07.2020 3:49" },
      "customExtendedDateTimeFormat": null,
      "dropdownOptions": {
        "timezones": [{ "label": "Midway Island, Samoa (GMT -11:00)", "value": "Pacific/Midway" }, "…"],
        "dateFormats": [{ "label": "24th Jul 2020", "value": "day_ordinal_month_year" }, "…", { "label": "Custom format", "value": "custom" }],
        "extendedDateTimeFormats": [{ "label": "24th Jul 2020 @ 3:49 AM", "value": "day_ordinal_month_year_time" }, "…", { "label": "Custom format", "value": "custom" }]
      }
    }
  }
}
```

Notes:

- `dateFormat` / `extendedDateTimeFormat` are still the PHP formats in use (kept for compatibility). **Do not show them in the dropdown.** Bind the dropdowns to `dateFormatId` / `extendedDateTimeFormatId`; their values match the `dropdownOptions` `value`s.
- `…Selection.displayValue` is the readable example of the selected format (also for custom formats). `…Selection.label` is the selected option's dropdown label: the example for a listed format, `"Custom format"` otherwise.
- `timezoneSelection` is `{ "label", "value", "listed" }`. `value` is the IANA zone. For a zone that is not one of the 29 options, `label` is the zone with its standard offset (for example `"America/Aruba (GMT -4:00)"`) and `listed` is `false`.
- `physicalDimensions` also has `weightUnitSelection`, `lengthUnitSelection`, `decimalPlacesSelection` and `factoringDimensionSelection`, each `{ "label", "value" }`. For example, `lbs` has the label `"Pounds (LBS)"`, `in` has `"Inches"` and `product_depth` has `"Product depth"`. The label is `null` for a value that is not in the options.
- Show the custom text input under a dropdown only when its `…Id` is `custom`. Fill it with `customDateFormat` / `customExtendedDateTimeFormat`. These values are kept while a predefined option is selected.
- `timezoneLabel` is `null` when the saved timezone is a valid IANA zone that is not one of the 29 listed options (e.g. set from a country's standard settings).
- Stores saved before this change: a format matching a listed option is reported as that option; any other format is reported as `custom` with the format in the custom field.

## Standard (country) defaults

`standard-date-timezone` and `standard-physical-dimensions` return a country's preset in the same shape as the matching section of the GET response. The raw keys are unchanged and still come first. The response also includes the selections and the custom formats. It has no `dropdownOptions`: only `GET /api/dashboard/settings/localization` returns the option lists. Most country presets use date formats that match no option, for example AU `j/n/y`. Those are reported as `custom`, with the format in `customDateFormat` / `customExtendedDateTimeFormat`. To apply a preset, send these values back in the PUT body. An unknown country returns `422`.

## PUT request

**Partial update.** Every section (`country`, `physicalDimensions`, `dateTimezone`) and every field inside it is optional. Only the fields you send are changed; the others keep their saved values. At least one section is required. For example, `{"physicalDimensions": {"weightUnit": "kg"}}` changes only the weight unit. Sending the full GET response back (with your changes) also works.

In `dateTimezone`:

| Key | Value |
|---|---|
| `dateFormatId` | an option `value` (e.g. `dd_mm_yy_slash`), or `custom`. Preferred way to select the format |
| `dateFormat` | same as `dateFormatId` (older key), or a PHP format string |
| `customDateFormat` | optional; the custom PHP date format. Required (or previously saved) when the selection is `custom` |
| `extendedDateTimeFormatId` / `extendedDateTimeFormat` | an option `value`, or `custom` |
| `customExtendedDateTimeFormat` | optional; same rules, saved independently |

- If both `dateFormatId` and `dateFormat` are sent, the one that differs from the saved selection is applied; if both differ, `dateFormatId` wins. The same applies to the extended format.
- Sending only `customDateFormat` keeps the saved selection and updates the saved custom value (applied at once when the selection is `custom`).
- Sending a predefined option without a custom value keeps the saved custom value. While a predefined option is selected, an invalid custom value is ignored (not saved) instead of failing the request.
- Older clients may still send a PHP format string as `dateFormat`; it maps to the matching option, otherwise to `custom`.
- The other read-only keys of the GET response (`dropdownOptions`, `…Selection`, `timezoneLabel`) may be sent back; they are ignored.
- Send the options' `value`s. A dropdown label is mapped to its value before validation and saving, so only machine values are stored. For example, `"Pounds (LBS)"` is saved as `lbs`, `"Hawaii (GMT -10:00)"` as `Pacific/Honolulu`, `"24/07/20"` as `dd_mm_yy_slash`, and `"Custom format"` as `custom`.
- A custom format that is a display label (for example `"July 24, 2020"`) is rejected with `422`, because it would render the wrong date.
- The response is the same shape as the GET response.
- Invalid custom formats return `422` with errors under `dateTimezone.customDateFormat`, `dateTimezone.customExtendedDateTimeFormat` or `dateTimezone.dateFormat`. Rejected: empty, too long (100 / 150), control characters or `<` `>`, or no PHP date format character. Nothing is replaced with a default.

## Where the settings apply

General rules:

- Timestamps are stored in UTC and never rewritten. Responses keep their raw fields (same keys, same values). Store-local text is in added `…Formatted` fields, or in existing *display-only* label strings (noted below).
- Store-local display uses the store's timezone (`dstEnabled` false: the zone's standard offset all year), date format (`dateFormat`, or the custom format) and extended format (`extendedDateTimeFormat`, or the custom format).
- Calendar dates (DATE columns: shipment `date_shipped`, coupon `expiration`) are never shifted between timezones.
- Date filters (`today`, `last 7 days`, a custom `from`/`to`, a single day) mean store-local days. The backend converts their boundaries to UTC. Rolling windows such as "last 24 hours" stay rolling.
- Measurements are stored in the store's units and never converted on save or on display. FedEx gets one conversion to LB/KG and IN/CM in `FedExRateService`.
- Settings are per store (`store_id`). A store never uses another store's settings. A store without saved settings uses the defaults.
- **United States defaults (changed):** the US preset (`standard-physical-dimensions?country=US`, `standard-date-timezone?country=US`) and the settings of newly provisioned stores are `weightUnit: "oz"` (Ounces), `lengthUnit: "in"` (Inches), `dateFormat: "M jS Y"` (`month_day_ordinal_year`, "Jul 24th 2020") and `extendedDateTimeFormat: "M jS Y @ g:i A"` (`month_day_ordinal_year_time`, "Jul 24th 2020 @ 3:49 AM"), both predefined selections; timezone `America/New_York` with DST, unchanged. Before: `lbs`, and `n/j/y` / `n/j/y \ @ g:i A` (custom). Existing stores are not changed: their saved settings stay as they are, and a missing setting of an existing store still reads as the previous values (`lbs`, `cm`, `n/j/y`), because product weights and dimensions are stored in the store's units. No migration.
- **United Kingdom preset (changed):** `standard-physical-dimensions?country=GB` and `standard-date-timezone?country=GB` return `weightUnit: "kg"` (Kilograms (KGS)), `lengthUnit: "cm"` (Centimeters), `thousandsToken: ","`, `decimalToken: "."`, `decimalPlaces: 2`, `factoringDimension: "product_depth"`; `timezone: "Europe/London"` (the existing option "Western Europe Time, London, Lisbon, Casablanca (GMT)"), `dstEnabled: false`, `dateFormat: "jS M Y"` (`day_ordinal_month_year`, "24th Jul 2020") and `extendedDateTimeFormat: "jS M Y @ g:i A"` (`day_ordinal_month_year_time`, "24th Jul 2020 @ 3:49 AM"). Before: `lbs`, `in`, DST on, `d/m/Y` and a custom extended format.
- Presets depend only on the requested `country`, never on the requesting store, and reading them saves nothing. A store's settings change only when the dashboard sends the preset back with `PUT /api/dashboard/settings/localization`; product weights and dimensions are never converted.

### Dates and times

| Area | Fields / behaviour |
| --- | --- |
| Orders list, models | `createdAtFormatted`, `shippedAtFormatted`; date filters are store-local days (index and advanced search) |
| Order detail (`OrderResource`) | `createdAtFormatted`, `updatedAtFormatted`, `shippedAtFormatted` |
| Order timeline | `date` (date format), `time` (store-local `g:i A`), new `dateTimeFormatted` |
| My orders (storefront) | `createdAt` label uses the date format; `MyOrderResource` adds `createdAtFormatted`, `updatedAtFormatted`, return request `createdAtFormatted` |
| Order notes, reviews, return requests, contact requests | added `createdAtFormatted` |
| Product reviews in `ProductResource` | `datePublished` uses the store date format (display label) |
| Dashboard overview (`storePerformance`, `storeCountFiltered`) | days and periods are store-local; `dateFormatted` per day; `dateRange.from/to` use the date format |
| Realtime analytics | `from`/`to` query values are store-local; presets (today, this week, …) are store-local; chart and row dates are store-local `Y-m-d`; `placedOn` uses the extended format; latest activity adds `createdAtFormatted` |
| Customers | `dateJoined` filters are store-local days; `joinDate` uses the date format |
| Customer messages | `createdAtFormatted` uses the extended format in the store timezone |
| Shipments | `createdAt`/`orderDate` labels use the date format; adds `dateShippedFormatted` (calendar date); the `orderDate` filter is a store-local day |
| Promotions | list `startLabel`/`endLabel` use the extended format; `startDateFormatted`, `endDateFormatted`, `createdAtFormatted`, `updatedAtFormatted`; **`startDateLocal` / `endDateLocal`** (store-local `Y-m-d H:i:s` for date/time inputs) |
| Promotion codes | `validFrom`/`validUntil` labels and `createdLabel` use the extended format; adds `validFromLocal`, `validUntilLocal`, `lastUsedFormatted`; `validFrom`/`validUntil` filters are store-local days; codes CSV "Created"/"Last used" use the extended format |
| Coupons | a coupon expires after its `expiration` day **in the store's timezone** (was the server's UTC day) |
| Banners | `startDate`/`endDate` without an offset are store-local; a date-only `endDate` includes that whole store-local day |
| Staff and system logs | `date` uses the extended format in the store timezone |
| URL settings logs | `dateFinished` uses the extended format |
| CSV exports (orders, customers, products, shipments) | the date is the store-local day; each export keeps its existing column layout (`d/m/Y`, or `M jS Y` for shipments), so spreadsheets and re-imports keep working |
| PDFs (invoice, packing slip) | order date uses the store date format |
| Emails | order-status-updated (extended), payment invoice (date), shipment-ready and tracking-updated (calendar date), newsletter-subscribed (extended); template variable `order.date` (extended format, order's store) |

### Scheduled dates: sending store-local values

Promotions accept optional store-local keys next to the existing UTC keys:

| Store-local key (new) | Fills |
| --- | --- |
| `startDateLocal`, `endDateLocal` | `startDate`, `endDate` |
| `coupon.validFromLocal`, `coupon.validUntilLocal` | `coupon.validFrom`, `coupon.validUntil` |
| `validFromLocal`, `validUntilLocal` (code generation / code update) | `validFrom`, `validUntil` |

- Values are `Y-m-d H:i[:s]` in the store's timezone. A value with an explicit offset or `Z` keeps its own offset.
- The backend converts each value once to UTC. A `…Local` key wins over its raw key.
- Without `…Local` keys nothing changes: existing clients that send UTC keep the same activation times.
- Prefill date/time inputs from `startDateLocal` / `endDateLocal` / `validFromLocal` / `validUntilLocal`, and send them back unchanged.

### Measurements

| Area | Fields / behaviour |
| --- | --- |
| Product detail (`ProductResource`) and product list (`ProductListResource`) | `measurementUnits` (`weightUnit`, `lengthUnit`) and `dimensionsFormatted` (`weight`, `width`, `height`, `depth`, for example `"1.234,500 kg"`); `dimensions` keep the raw numbers |
| Checkout / dashboard shipping quote | a dashboard-supplied package without `weight_unit` is in the store's weight unit (was always `LB`) |
| FedEx test quote (`fedex-config/get-quote`) | `packageWeight` and the package sides are in the store's units (were always `LB`/`IN`) |
| Shipping quote log | the logged weight unit is the package's, or else the store's |
| Package factoring | unchanged: the selected side is summed over items × quantity, the other two sides are the largest |

Inputs: show `measurementUnits.weightUnit` / `lengthUnit` next to weight and dimension inputs. Send plain numbers with `.` as the decimal point, in those units.

### Coverage matrix (BigCommerce parity)

BigCommerce applies the store timezone and date formats to control panel and storefront dates, and the physical-dimension settings to product weights and dimensions and to shipping quotes. Its help pages could not be fetched (they are rendered with JavaScript). Where a rule could not be confirmed, the existing behaviour was kept and is listed under limitations.

| Area | Applied here | Notes |
| --- | --- | --- |
| Settings API | yes | options, custom formats, labels |
| Orders, timeline, my orders | yes | added fields and store-local filters |
| Dashboard overview, realtime analytics | yes | store-local days and periods |
| Customers, messages | yes | |
| Shipments | yes | `date_shipped` is a calendar date |
| Promotions, codes, coupons | yes | store-local inputs are opt-in |
| Banners | yes | store-local windows |
| Logs (staff, system, URL) | yes | |
| CSV exports | timezone yes, format no | column layouts kept for compatibility |
| PDFs, emails | yes | |
| Products (detail, list) | yes | units and formatted values |
| Shipping, FedEx | yes | one conversion, factoring unchanged |
| Product import | no | numbers are read as plain decimals; no unit or separator parsing |
| Order export "Product Weight" | value only | raw number in the store unit, so the pipe/comma-delimited field stays parseable |
| Frontend | n/a | separate repository; it uses the fields above |
