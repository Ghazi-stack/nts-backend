<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Cross-Origin Resource Sharing (CORS) Configuration
    |--------------------------------------------------------------------------
    |
    | Here you may configure your settings for cross-origin resource sharing
    | or "CORS". This determines what cross-origin operations may execute
    | in web browsers. You are free to adjust these settings as needed.
    |
    | To learn more: https://developer.mozilla.org/en-US/docs/Web/HTTP/CORS
    |
    */

    'paths' => ['api/*', 'sanctum/csrf-cookie','broadcasting/auth'],

    'allowed_methods' => ['*'],

    // ECOMAPI-32: set CORS_ALLOWED_ORIGINS (comma-separated) in production.
    // Default keeps the current behaviour until the storefront and dashboard
    // origins are confirmed.
    'allowed_origins' => array_values(array_filter(array_map('trim', explode(',', (string) env('CORS_ALLOWED_ORIGINS', '*'))))),

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    // Seconds a browser may reuse a preflight answer. Every API call sends
    // X-Store-Hash, so with 0 each call cost an extra OPTIONS round trip.
    'max_age' => (int) env('CORS_MAX_AGE', 7200),

    // Auth uses Bearer tokens, not cookies; set CORS_SUPPORTS_CREDENTIALS=false
    // once no frontend sends credentialed (cookie) requests.
    'supports_credentials' => (bool) env('CORS_SUPPORTS_CREDENTIALS', true),

];
