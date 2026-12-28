<?php

/*
|--------------------------------------------------------------------------
| Spreadsheet import limits
|--------------------------------------------------------------------------
|
| Checked before an import does any heavy work. Rows are the data rows the
| import will process (blank rows and the heading row are not counted);
| columns are the widest column that holds data. Memory follows the number
| of cells, not the file size: a 4.2 MB .xlsx of 20,003 x 55 cells needed
| over 1.8 GB when the whole workbook was loaded.
|
| maxFileSizeKb must not exceed the web server and PHP upload limits
| (client_max_body_size, upload_max_filesize, post_max_size), or large
| uploads fail there before this check can explain why.
|
*/

return [

    'products' => [
        'maxFileSizeKb' => (int) env('PRODUCT_IMPORT_MAX_FILE_SIZE_KB', 20480),
        'maxRows' => (int) env('PRODUCT_IMPORT_MAX_ROWS', 25000),
        'maxColumns' => (int) env('PRODUCT_IMPORT_MAX_COLUMNS', 120),

        // One product import per store at a time. The lock is held from the
        // upload until the last queued chunk finishes or fails, refreshed by
        // every chunk; it expires after this many seconds without a refresh
        // (a worker that died), so it can never block a store for good.
        // Keep it above the chunk job timeout plus its longest retry backoff.
        'lockSeconds' => (int) env('PRODUCT_IMPORT_LOCK_SECONDS', 7200),
    ],

    // Customer and tracking-number imports load the whole file in the
    // request, so their limits are tighter.
    'customers' => [
        'maxFileSizeKb' => (int) env('CUSTOMER_IMPORT_MAX_FILE_SIZE_KB', 10240),
        'maxRows' => (int) env('CUSTOMER_IMPORT_MAX_ROWS', 10000),
        'maxColumns' => (int) env('CUSTOMER_IMPORT_MAX_COLUMNS', 60),

        // The import wizard (POST /customers/import/start) is queued: one
        // per store at a time, as products (StoreImportLock, kind "customers").
        'lockSeconds' => (int) env('CUSTOMER_IMPORT_LOCK_SECONDS', 7200),
    ],

    'tracking' => [
        'maxFileSizeKb' => (int) env('TRACKING_IMPORT_MAX_FILE_SIZE_KB', 10240),
        'maxRows' => (int) env('TRACKING_IMPORT_MAX_ROWS', 10000),
        'maxColumns' => (int) env('TRACKING_IMPORT_MAX_COLUMNS', 30),

        // The import wizard (POST /orders-tracking/tracking/import/start) is
        // queued: one per store at a time (StoreImportLock, kind "tracking").
        'lockSeconds' => (int) env('TRACKING_IMPORT_LOCK_SECONDS', 7200),
    ],

];
