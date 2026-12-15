<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
        'scheme' => 'https',
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'stripe' => [
        'secret' => env('STRIPE_SECRET'),
        'key' => env('STRIPE_KEY'),
        'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'),
        'connect' => [
            'client_id' => env('STRIPE_CONNECT_CLIENT_ID'),
            'redirect_uri' => env('STRIPE_CONNECT_REDIRECT_URI'),
            'webhook_secret' => env('STRIPE_CONNECT_WEBHOOK_SECRET'),
            // Stripe signs test and live Connect endpoints with different
            // secrets; the Connect webhook accepts either when both are set.
            'live_webhook_secret' => env('STRIPE_LIVE_CONNECT_WEBHOOK_SECRET'),

            // Dashboard page the OAuth callback returns the merchant to, on
            // app.dashboard_url (DASHBOARD_URL). Every callback outcome
            // redirects here with ?stripe_status=...&currency=...
            'dashboard_return_path' => env('STRIPE_CONNECT_DASHBOARD_PATH', '/manage/settings/payment/stripeocs'),

            'connect_enabled' => env('STRIPE_CONNECT_ENABLED', false),
            'dynamic_settings_enabled' => env('STRIPE_DYNAMIC_SETTINGS_ENABLED', false),

            // Test mode only: when a connected TEST account cannot charge yet
            // (e.g. Stripe's "blank test account" with onboarding skipped),
            // sandbox checkout charges the platform's test account instead,
            // labelled stripeAccountMode "platform". Never applies to live.
            'sandbox_platform_fallback' => env('STRIPE_SANDBOX_PLATFORM_FALLBACK', true),

            // Environment-specific credentials.
            // Sandbox falls back to the legacy STRIPE_* values (unchanged
            // behaviour). Set STRIPE_SANDBOX_* when STRIPE_SECRET/STRIPE_KEY
            // hold live keys for legacy platform mode, so test-mode
            // connections never use live credentials.
            'sandbox' => [
                'secret' => env('STRIPE_SANDBOX_SECRET', env('STRIPE_SECRET')),
                'key' => env('STRIPE_SANDBOX_KEY', env('STRIPE_KEY')),
                'client_id' => env('STRIPE_SANDBOX_CONNECT_CLIENT_ID', env('STRIPE_CONNECT_CLIENT_ID')),
                'redirect_uri' => env('STRIPE_SANDBOX_CONNECT_REDIRECT_URI', env('STRIPE_CONNECT_REDIRECT_URI')),
                'webhook_secret' => env('STRIPE_SANDBOX_WEBHOOK_SECRET', env('STRIPE_WEBHOOK_SECRET')),
            ],

            'live' => [
                'secret' => env('STRIPE_LIVE_SECRET'),
                'key' => env('STRIPE_LIVE_KEY'),
                'client_id' => env('STRIPE_LIVE_CONNECT_CLIENT_ID'),
                'redirect_uri' => env('STRIPE_LIVE_CONNECT_REDIRECT_URI'),
                'webhook_secret' => env('STRIPE_LIVE_WEBHOOK_SECRET'),
            ],
        ],
    ],

    // Draft quote links (/cart?action=loadSavedQuote&quoteToken=...) use the
    // owning store's storefront URL (central stores.base_url). Only when that
    // cannot be resolved is this fallback used. Unset in production means no
    // link is generated rather than one on another domain; outside
    // production the previous staging default is kept.
    'draft_quote' => [
        'fallback_url' => env('DRAFT_QUOTE_FALLBACK_URL'),
    ],

    // Node runs scripts/country-state-data.cjs, which reads the npm package
    // country-state-city (shipping address countries and states). Set
    // NODE_BINARY to the full path when node is not on the web server's PATH.
    'node' => [
        'binary' => env('NODE_BINARY') ?: 'node',
        'timeout' => (int) env('NODE_TIMEOUT', 10),
    ],

    // Default FedEx account used only by ShippingSeeder (tenants:seed-shipping)
    // when creating a store's default FedEx method. Leave empty to create the
    // method disabled so each store connects its own account.
    // Dashboard order creation: minutes a manual discount session
    // (order-calculate type "dashboard") stays valid after its last use.
    'dashboard_orders' => [
        'manual_discount_session_minutes' => (int) env('DASHBOARD_MANUAL_DISCOUNT_SESSION_MINUTES', 720),
    ],

    'fedex' => [
        'client_id' => env('FEDEX_CLIENT_ID'),
        'client_secret' => env('FEDEX_CLIENT_SECRET'),
        'account_number' => env('FEDEX_ACCOUNT_NUMBER'),
        'api_base_url' => env('FEDEX_API_BASE_URL', 'https://apis-sandbox.fedex.com'),
        // Seconds a rate or OAuth request may take / may wait to connect.
        // Checkout waits for the quote, so a stalled FedEx call must end.
        'rate_timeout' => (int) env('FEDEX_RATE_TIMEOUT', 15),
        'connect_timeout' => (int) env('FEDEX_CONNECT_TIMEOUT', 5),
        // Seconds a successful FedEx rate quote is reused for the identical
        // request (same store, account, service, addresses, package, value
        // and currency): the rate list, order-calculate and order creation
        // of one checkout then ask FedEx once. Failures are never kept.
        // 0 disables the cache.
        'rate_cache_ttl' => (int) env('FEDEX_RATE_CACHE_TTL', 120),
        // Seconds the currency a FedEx account accepts (learned from FedEx's
        // CURRENCY.TYPE.INVALID answer) is remembered per account and origin
        // country, so later quotes ask in that currency directly.
        'account_currency_ttl' => (int) env('FEDEX_ACCOUNT_CURRENCY_TTL', 86400),
    ],

];
