<?php

/*
|--------------------------------------------------------------------------
| Admin navigation entries for the dashboard global search
|--------------------------------------------------------------------------
|
| GET /api/dashboard/global-search returns these under data.navigation when
| the query matches an entry's title or keywords. "path" is the dashboard
| (frontend) route the search result opens. Adjust a path here if the
| frontend route differs; no code change is needed.
|
*/

return [
    // Settings → Setup
    ['title' => 'Store profile', 'section' => 'Settings', 'group' => 'Setup', 'description' => 'Basic information about your business', 'path' => '/manage/settings/store-profile', 'keywords' => ['store', 'profile', 'business', 'store name', 'address']],
    ['title' => 'Localization', 'section' => 'Settings', 'group' => 'Setup', 'description' => 'Languages and regional settings for your storefronts', 'path' => '/manage/settings/localization', 'keywords' => ['language', 'region', 'timezone', 'locale']],
    ['title' => 'Currencies', 'section' => 'Settings', 'group' => 'Setup', 'description' => 'Currencies customers will see and be charged in at your store', 'path' => '/manage/settings/currencies', 'keywords' => ['currency', 'exchange rate', 'money']],
    ['title' => 'Payments', 'section' => 'Settings', 'group' => 'Setup', 'description' => 'Payment methods for the currencies you support in your store', 'path' => '/manage/settings/payment', 'keywords' => ['payment', 'stripe', 'paypal', 'gateway', 'checkout']],
    ['title' => 'Shipping', 'section' => 'Settings', 'group' => 'Setup', 'description' => "Store's origin address, shipping zones, and shipping services", 'path' => '/manage/settings/shipping', 'keywords' => ['shipping', 'zones', 'fedex', 'delivery', 'origin address']],

    // Settings → General
    ['title' => 'Website', 'section' => 'Settings', 'group' => 'General', 'description' => 'Physical dimension settings, search engine optimization, HTTPS, search engine robots', 'path' => '/manage/settings/website', 'keywords' => ['website', 'seo', 'https', 'robots', 'dimensions', 'weight']],
    ['title' => 'URL structure', 'section' => 'Settings', 'group' => 'General', 'description' => 'Product, category and web pages URL settings', 'path' => '/manage/settings/url-structure', 'keywords' => ['url', 'permalink', 'slug']],
    ['title' => 'Miscellaneous', 'section' => 'Settings', 'group' => 'General', 'description' => 'Email settings, advanced store settings, order settings, throttler', 'path' => '/manage/settings/miscellaneous', 'keywords' => ['email settings', 'advanced', 'throttler', 'order settings']],

    // Settings → Orders
    ['title' => 'Order notifications', 'section' => 'Settings', 'group' => 'Orders', 'description' => 'Brief messages informing you that an order has been placed, etc.', 'path' => '/manage/settings/order-notifications', 'keywords' => ['notification', 'order email', 'alerts']],

    // Settings → Domain
    ['title' => '301 Redirects', 'section' => 'Settings', 'group' => 'Domain', 'description' => '301 redirect tells search engines that a page on your website has moved', 'path' => '/manage/settings/redirects', 'keywords' => ['redirect', '301', 'domain']],

    // Settings → Advanced
    ['title' => 'Store logs', 'section' => 'Settings', 'group' => 'Advanced', 'description' => 'System logs and staff action logs rules', 'path' => '/manage/settings/store-logs', 'keywords' => ['logs', 'staff logs', 'system logs', 'activity']],
    ['title' => 'Users', 'section' => 'Settings', 'group' => 'Advanced', 'description' => 'Providing access to the administration area of your store', 'path' => '/manage/settings/users', 'keywords' => ['user', 'users', 'staff', 'admin', 'roles', 'permissions', 'team']],
    ['title' => 'Settings', 'section' => 'Settings', 'group' => 'Settings', 'description' => 'All store settings', 'path' => '/manage/settings', 'keywords' => ['settings', 'configuration']],
];
