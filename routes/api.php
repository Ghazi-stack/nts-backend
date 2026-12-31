<?php

use App\Http\Controllers\api\Admin\CommentSettingController;
use App\Http\Controllers\api\Admin\PermissionController;
use App\Http\Controllers\api\Web\VisitorSessionController;
use App\Http\Controllers\Dashboard\OrderDiagnosticController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use App\Http\Controllers\api\Admin\{
    BannerController,
    BrandController,
    CategoryController,
    ProductController,
    ProductFilterController,
    HomeController,
    StoreController,
    CustomerController,
    GlobalSearchController,
    TransactionalEmailController,
    EmailMarketingController,
    PromotionController,
    OrderTrackingImportController,
    WebPageController,
    BlogPostController,
    CarouselController,
    LogoController,
    ScriptController,
    CouponCodeController,
    CurrencyController,
    InventorySettingController,
    RealtimeController,
    StaffLogController,
    StoreSettingController,
    UrlSettingController,
    StoreProfileController,
    OrderNotificationController,
    ReturnSettingController,
    OrderStatusController,
    LocalizationController,
    PromotionSettingController,
    PaymentSettingsController,
    GeneralController
};
use App\Http\Controllers\api\Web\{
    CartController,
    OrderController,
    ReviewController,
    WishlistController,
    StripePaymentController,
    NewsletterController,
    SearchController,
    StripeWebhookController,
    OrderItemController,
    ShipmentController,
    ContactRequestController,
    BulkInquiryController,
    CheckoutFormDataController,
    CustomerAddressController,
    CustomerMessageController,
    StripeConnectController
};
use App\Http\Controllers\api\AuthController;
use App\Http\Controllers\api\SitemapController;
use App\Http\Controllers\api\TwoFactorController;
use App\Http\Controllers\api\FedEx\ShippingZoneController;
use App\Http\Controllers\api\FedEx\ShippingMethodController;
use App\Http\Controllers\api\FedEx\FedexConfigurationController;
use App\Http\Controllers\api\FedEx\CheckoutShippingController;
use App\Http\Controllers\api\FedEx\StoreShippingAddressController;
use Illuminate\Support\Facades\DB;

// ===============================
// ðŸ” AUTHENTICATED USER CHECK
// ===============================
Route::middleware('auth:sanctum')->get('/user', function (Request $request) {
    // Safe fields only: the raw model would include 2FA secrets / OTPs.
    return new \App\Http\Resources\UserResource($request->user());
});

// ===============================
// ðŸ” AUTH ROUTES
// ===============================


// Route::prefix('user')->controller(AuthController::class)->group(function () {
//     Route::post('/register', 'register');

//     Route::post('/login', 'login');
//     Route::post('/forgot-password', 'forgotPassword');
//     Route::post('/reset-password', 'resetPassword');


//     Route::middleware('auth:sanctum')->post('/logout', 'logout');
// });

// Customer registration: resolve store and connect tenant
// Throttled: anonymous owner sign-up provisions a store database, and the
// existing-owner branch checks a password.
Route::post('/dashboard/user/register', [
    AuthController::class,
    'registerOwner',
])->middleware('throttle:5,1');

// Stripe Connect OAuth callback.
// Public endpoint: Stripe redirects the merchant here.
Route::get(
    '/web/stripe/connect/callback',
    [StripeConnectController::class, 'callback']
);

Route::prefix('user')->controller(AuthController::class)->group(function () {


    // Customer registration: resolve store and connect tenant
    Route::post('/register', 'register')
        ->middleware(['throttle:10,1', 'store.hash', 'tenant.database']);

    // Admin login: central database only; no store required
    Route::post('/login', 'login')->middleware('throttle:10,1');

    // Customer password reset endpoints
    Route::post('/forgot-password', 'forgotPassword')
        ->middleware(['throttle:5,1', 'store.hash', 'tenant.database']);

    Route::post('/reset-password', 'resetPassword')
        ->middleware(['throttle:5,1', 'store.hash', 'tenant.database']);

    // Customer logout
    Route::middleware([
        'store.hash',
        'tenant.database',
        'auth:sanctum',
    ])->post('/logout', 'logout');
});

// Admin logout — central database
Route::prefix('dashboard')->middleware(['auth:sanctum'])->group(function () {
    Route::post('/admin/logout', [AuthController::class, 'adminLogout']);
});

// Store profile updates use the central dashboard identity and do not connect
// to the tenant database. The controller enforces owner/settings permission.
Route::prefix('dashboard')->middleware(['auth:sanctum', 'store.hash'])->group(function () {
    Route::post('/store/profile', [StoreProfileController::class, 'updateStorefrontProfile']);
});

// Customer logout — tenant database
Route::prefix('web')->middleware([
    'store.hash',
    'tenant.database',
    'auth:sanctum',
])->group(function () {
    Route::post('/customer/logout', [AuthController::class, 'customerLogout']);

    // Signed-in shopper's saved Stripe cards (per currency).
    Route::get('/stripe/saved-payment-methods', [\App\Http\Controllers\api\Web\StripeSavedPaymentMethodController::class, 'index']);
    Route::delete('/stripe/saved-payment-methods/{paymentMethodId}', [\App\Http\Controllers\api\Web\StripeSavedPaymentMethodController::class, 'destroy']);
});



// Credential, reset and one-time-code endpoints are rate limited per client.
Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:10,1');
Route::post('/customer-login', [AuthController::class, 'customerLogin'])->middleware(['throttle:10,1', 'store.hash', 'tenant.database']);
Route::post('/admin/forgot-password', [AuthController::class, 'adminForgotPassword'])->middleware('throttle:5,1');
Route::post('/admin/reset-password', [AuthController::class, 'adminResetPassword'])->middleware('throttle:5,1');

Route::post('/auth/send-magic-link', [
    AuthController::class,
    'sendMagicLink',
])->middleware(['throttle:5,1', 'store.hash', 'tenant.database']);

Route::post('/auth/verify-magic-link', [
    AuthController::class,
    'verifyMagicLink',
])->middleware(['throttle:10,1', 'store.hash', 'tenant.database']);

Route::prefix('2fa')->middleware('throttle:10,1')->group(function () {
    Route::post('/verify',     [TwoFactorController::class, 'verify']);      // OTP verify → real token
    Route::post('/resend-otp', [TwoFactorController::class, 'resendOtp']);   // Email OTP dobara bhejo
});

// â”€â”€â”€ Protected (auth:sanctum middleware) â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€

Route::middleware('auth:sanctum')->group(function () {

    Route::prefix('2fa')->group(function () {
        Route::get('/status',                  [TwoFactorController::class, 'status']);
        Route::post('/enable/email',           [TwoFactorController::class, 'enableEmail']);
        Route::post('/setup/authenticator',    [TwoFactorController::class, 'setupAuthenticator']);
        Route::post('/confirm/authenticator',  [TwoFactorController::class, 'confirmAuthenticator']);
        Route::post('/disable',                [TwoFactorController::class, 'disable']);
    });
});

// ===============================
// ðŸ› ï¸ ADMIN ROUTES (Protected)
// ===============================




Route::prefix('dashboard')->middleware([
    'store.hash',
    'tenant.database',
    'auth:sanctum'
])->group(function () {


    // Store membership + Manage Payments: these routes read and change
    // Stripe credentials, OAuth, webhook configuration and payment methods.
    Route::middleware(['auth:sanctum', 'tenant.dashboard', 'staff.settings.log:Payments'])->prefix('payment-settings')->group(function () {

        // Retrieve all payment methods.
        Route::get('/', [
            PaymentSettingsController::class,
            'index'
        ]);
    });

    Route::middleware(['auth:sanctum', 'tenant.dashboard', 'permission:manage_payments', 'staff.settings.log:Payments'])->prefix('payment-settings')->group(function () {

        Route::get('/catalog', [PaymentSettingsController::class, 'catalog']);
        // Retrieve all payment methods.
        // Route::get('/', [
        //     PaymentSettingsController::class,
        //     'index'
        // ]);

        Route::prefix('stripe')
            ->controller(\App\Http\Controllers\api\Admin\StripePaymentSettingsController::class)
            ->group(function () {
                Route::get('/configuration', 'showConfiguration');
                Route::put('/configuration', 'updateConfiguration');

                Route::get('/webhook', 'showWebhook');
                Route::put('/webhook/{environment}', 'saveWebhook');
            });

        Route::get('/{methodCode}/setup', [PaymentSettingsController::class, 'setup']);
        Route::get('/{methodCode}/providers', [PaymentSettingsController::class, 'providers']);

        Route::patch(
            '/{methodCode}/providers/{providerCode}/enable',
            [PaymentSettingsController::class, 'enableProvider']
        );

        Route::patch(
            '/{methodCode}/providers/{providerCode}/disable',
            [PaymentSettingsController::class, 'disableProvider']
        );

        // Retrieve individual payment method.
        Route::get('/{methodCode}', [
            PaymentSettingsController::class,
            'show'
        ]);

        // Save payment configuration.
        Route::post('/{methodCode}', [
            PaymentSettingsController::class,
            'save'
        ]);

        // Enable payment method.
        Route::patch('/{methodCode}/enable', [
            PaymentSettingsController::class,
            'enable'
        ]);

        // Disable payment method.
        Route::patch('/{methodCode}/disable', [
            PaymentSettingsController::class,
            'disable'
        ]);
    });

    // Settings -> Localization
    Route::prefix('settings/localization')->middleware(['tenant.dashboard', 'permission:settings', 'staff.settings.log:Localization'])->group(function () {

        Route::get('/', [LocalizationController::class, 'index']);

        Route::put('/', [LocalizationController::class, 'update']);

        Route::get('/standard-physical-dimensions', [
            LocalizationController::class,
            'standardPhysicalDimensions'
        ]);

        Route::get('/standard-date-timezone', [
            LocalizationController::class,
            'standardDateTimezone'
        ]);
    });

    // Profile (no permission needed — own profile)
    Route::prefix('profile')->controller(AuthController::class)->group(function () {
        Route::post('/update-email', 'updateEmail');
        Route::put('/update-name', 'updateName');
        Route::post('/update-password', 'updatePassword');
    });

    // Store Profile 
    // Route::get(
    //     '/settings/store-profile',
    //     [StoreProfileController::class, 'show']
    // );

    // Route::put(
    //     '/settings/store-profile',
    //     [StoreProfileController::class, 'update']
    // );

    Route::get('/settings/store-profile', [StoreProfileController::class, 'show'])
        ->middleware(['store.hash', 'tenant.dashboard']);

    Route::put('/settings/store-profile', [StoreProfileController::class, 'update'])
        ->middleware(['store.hash', 'tenant.dashboard', 'staff.settings.log:Store profile']);


    // Settings > Checkout
    Route::prefix('settings/checkout')->middleware(['store.hash', 'tenant.dashboard', 'permission:settings', 'staff.settings.log:Checkout'])->controller(\App\Http\Controllers\api\Admin\CheckoutSettingController::class)->group(function () {
        Route::get('/', 'show');
        Route::put('/', 'update');
    });

    // Settings > Domain: read-only status (DNS and SSL are managed at the provider).
    Route::get('/settings/domain', [\App\Http\Controllers\api\Admin\DomainStatusController::class, 'show'])
        ->middleware(['store.hash', 'tenant.dashboard', 'permission:settings', 'throttle:30,1']);

    // Route::get('/staff-logs', [StaffLogController::class, 'index']);

    Route::get('/staff-logs', [StaffLogController::class, 'index'])
        ->middleware(['store.hash', 'tenant.dashboard', 'permission:store_log']);
    Route::get('/staff-logs/{id}', [StaffLogController::class, 'show'])
        ->whereNumber('id')
        ->middleware(['store.hash', 'tenant.dashboard', 'permission:store_log']);
    Route::get('/system-logs', [StaffLogController::class, 'systemLogs'])
        ->middleware(['store.hash', 'tenant.dashboard', 'permission:store_log']);
    Route::get('/system-logs/{id}', [StaffLogController::class, 'systemLogShow'])
        ->middleware(['store.hash', 'tenant.dashboard', 'permission:store_log']);

    // Route::get('/admin-users', [AuthController::class, 'getAdminUsers']);
    // Route::get('/admin-users/{id}', [AuthController::class, 'getAdminUser']);
    // Route::put('/admin-users/{id}', [AuthController::class, 'updateAdminUser']);
    // Route::delete('/admin-users/{id}', [AuthController::class, 'deleteAdminUser']);
    Route::get('/admin-users', [AuthController::class, 'getAdminUsers'])
        ->middleware(['store.hash', 'tenant.dashboard', 'permission:manage_users']);

    Route::get('/admin-users/{id}', [AuthController::class, 'getAdminUser'])
        ->middleware(['store.hash', 'tenant.dashboard', 'permission:manage_users,edit_users']);

    Route::put('/admin-users/{id}', [AuthController::class, 'updateAdminUser'])
        ->middleware(['store.hash', 'tenant.dashboard', 'permission:edit_users']);

    Route::delete('/admin-users/{id}', [AuthController::class, 'deleteAdminUser'])
        ->middleware(['store.hash', 'tenant.dashboard', 'permission:delete_users']);

    // BigCommerce "Store Owner" role: transfer the store's ownership (owner only,
    // checked in the controller). 1) send / resend the code to the owner's
    // email, 2) confirm with the code.
    Route::post('/admin-users/{id}/transfer-ownership', [\App\Http\Controllers\api\Admin\StoreOwnershipController::class, 'sendCode'])
        ->whereNumber('id')
        ->middleware(['throttle:5,1', 'store.hash', 'tenant.dashboard']);

    Route::post('/admin-users/{id}/transfer-ownership/confirm', [\App\Http\Controllers\api\Admin\StoreOwnershipController::class, 'confirm'])
        ->whereNumber('id')
        ->middleware(['throttle:10,1', 'store.hash', 'tenant.dashboard']);

    // 3) after the code is confirmed, { "isOwner": true } completes the transfer.
    Route::post('/admin-users/{id}/transfer-ownership/complete', [\App\Http\Controllers\api\Admin\StoreOwnershipController::class, 'complete'])
        ->whereNumber('id')
        ->middleware(['throttle:10,1', 'store.hash', 'tenant.dashboard']);

    // Route::post('/login-as-customer', [AuthController::class, 'loginAsCustomer']);

    // // Main Search (no permission needed)
    // Route::get('/global-search', [GlobalSearchController::class, 'search']);

    Route::get('/global-search', [GlobalSearchController::class, 'search'])
        ->middleware(['store.hash', 'tenant.dashboard']);

    Route::post('/login-as-customer', [AuthController::class, 'loginAsCustomer'])
        ->middleware(['store.hash', 'tenant.dashboard', 'permission:edit_customers']);

    // Store Management (no permission needed — store selection)
    Route::prefix('stores')->controller(StoreController::class)->group(function () {
        Route::get('/list-stores', 'index');
        Route::post('/select-store', 'selectStore');
    });

    // Dashboard (no permission needed — everyone sees dashboard)
    // Route::get('/store-performance', [HomeController::class, 'storePerformance']);
    // Route::get('/store-count-filtered', [HomeController::class, 'storeCountFiltered']);
    // Route::get('/store-count', [HomeController::class, 'storeCount']);
    // Route::post('/track-visit', [HomeController::class, 'track']);
    // Route::get('/total-count', [HomeController::class, 'getStoreStats']);

    Route::middleware(['store.hash', 'tenant.dashboard'])->group(function () {
        Route::get('/store-performance', [HomeController::class, 'storePerformance']);
        Route::get('/store-count-filtered', [HomeController::class, 'storeCountFiltered']);
        Route::get('/store-count', [HomeController::class, 'storeCount']);
        Route::post('/track-visit', [HomeController::class, 'track']);
        Route::get('/total-count', [HomeController::class, 'getStoreStats']);
    });

    // Permissions (no permission needed — self check)
    // tenant.dashboard: the caller must own or be a member of the store
    // (central store_user) before the controller's permission checks.
    Route::middleware(['tenant.dashboard'])->group(function () {
        Route::get('/permissions', [PermissionController::class, 'index']);
        Route::get('/permissions/my', [PermissionController::class, 'myPermissions']);
        Route::get('/permissions/user/{userId}', [PermissionController::class, 'getUserPermissions']);
        Route::post('/permissions/assign/{userId}', [PermissionController::class, 'assignPermissions']);
    });

    // ===================== ORDERS =====================
    Route::prefix('orders')->middleware(['store.hash', 'tenant.dashboard', 'permission:all_orders'])->controller(OrderController::class)->group(function () {

        Route::get('/dashboard/overview', 'overview');
        Route::get('/show-order/{id}', 'show');
        Route::patch('/update-status/{id}', 'updateOrderStatus')->middleware('permission:edit_orders');
        Route::get('/export-orders', 'exportToExcel');
        Route::get('/get-notes/{orderId}', 'getOrderNotes');
        //  Route::get('/search-advanced', 'advancedOrderSearch');
        Route::put('/update-order/{id}', 'updateFromDashboard')->middleware('permission:edit_orders');
        Route::get('/invoice/{ids}', 'downloadInvoice');
        Route::post('/resend-invoice/{id}', 'resendInvoice');
        Route::post('/refund/{id}', 'refund')->middleware('permission:refund_orders');
        Route::get('/timeline/{id}', 'getOrderTimeline');
        Route::get('/customer-by-order/{orderId}', 'getCustomerByOrder');
        Route::get('/send-payment-invoice/{id}', 'sendPaymentInvoice');
        Route::get('/customer/{customerId}/orders', 'getCustomerWithOrders');
    });


    //     ->middleware('auth:sanctum');

    // Orders — Void transaction, Archive / Unarchive (BigCommerce order actions).
    // See docs/order-actions-frontend-integration.md.
    Route::prefix('orders')->middleware(['store.hash', 'tenant.dashboard', 'permission:all_orders'])->controller(\App\Http\Controllers\api\Admin\OrderActionController::class)->group(function () {
        Route::post('/archive', 'archive')->middleware('permission:delete_orders_restorable');
        Route::post('/unarchive', 'unarchive')->middleware('permission:delete_orders_restorable');
        Route::post('/{orderNumber}/void', 'void')->middleware('permission:refund_orders');
    });

    // Orders — clone, custom products, search options, tracking numbers,
    // payment options, saved views, exports (docs/order-tools-frontend-integration.md).
    Route::prefix('orders')->middleware(['store.hash', 'tenant.dashboard', 'permission:all_orders'])->controller(\App\Http\Controllers\api\Admin\OrderToolController::class)->group(function () {
        Route::get('/search-options', 'searchOptions');
        Route::get('/tracking-numbers', 'trackingNumbers');
        Route::get('/customer-groups', 'customerGroups');
        Route::get('/payment-options', 'paymentOptions')->middleware('permission:add_order');
        Route::post('/custom-products', 'storeCustomProduct')->middleware('permission:add_order');
        Route::get('/{orderNumber}/clone', 'cloneData')->middleware('permission:add_order');
    });
    Route::prefix('order-views')->middleware(['store.hash', 'tenant.dashboard', 'permission:all_orders'])->controller(\App\Http\Controllers\api\Admin\OrderViewController::class)->group(function () {
        Route::get('/', 'index');
        Route::post('/', 'store');
        Route::put('/{id}', 'update')->whereNumber('id');
        Route::delete('/{id}', 'destroy')->whereNumber('id');
    });
    Route::prefix('order-exports')->middleware(['store.hash', 'tenant.dashboard', 'permission:export_orders'])->controller(\App\Http\Controllers\api\Admin\OrderExportController::class)->group(function () {
        Route::get('/', 'index');
        Route::post('/', 'export');
        Route::get('/options', 'options');
        Route::post('/templates', 'saveTemplate');
        Route::put('/templates/{id}', 'saveTemplate')->whereNumber('id');
        Route::delete('/templates/{id}', 'deleteTemplate')->whereNumber('id');
        Route::get('/{id}/download', 'download')->whereNumber('id');
        Route::delete('/{id}', 'destroy')->whereNumber('id');
    });
    // Marketing > Gift certificates (settings) and their designs.
    Route::prefix('gift-certificates')->middleware(['store.hash', 'tenant.dashboard', 'permission:manage_promotions'])->controller(\App\Http\Controllers\api\Admin\GiftCertificateSettingController::class)->group(function () {
        Route::get('/settings', 'show');
        Route::put('/settings', 'update')->middleware('permission:edit_promotions');
        Route::get('/templates', 'templates');
        Route::get('/templates/{template}', 'template');
        Route::put('/templates/{template}', 'updateTemplate')->middleware('permission:edit_promotions');
        Route::post('/templates/{template}/restore', 'restoreTemplate')->middleware('permission:edit_promotions');
        Route::post('/templates/{template}/preview', 'previewTemplate');
    });
    Route::prefix('gift-certificates')->middleware(['store.hash', 'tenant.dashboard', 'permission:all_orders'])->controller(\App\Http\Controllers\api\Admin\GiftCertificateController::class)->group(function () {
        Route::delete('/bulk', 'bulkDestroy')->middleware('permission:edit_orders');
        Route::post('/{id}/resend', 'resend')->whereNumber('id')->middleware(['permission:edit_orders', 'throttle:20,1']);
        Route::get('/', 'index');
        Route::get('/{id}', 'show')->whereNumber('id');
        Route::post('/', 'store')->middleware('permission:edit_orders');
        Route::patch('/{id}', 'update')->whereNumber('id')->middleware('permission:edit_orders');
        Route::delete('/{id}', 'destroy')->whereNumber('id')->middleware('permission:edit_orders');
    });

    // Orders — Add
    Route::prefix('orders')->middleware(['store.hash', 'tenant.dashboard', 'permission:add_order'])->controller(OrderController::class)->group(function () {

        Route::post('/existing-customer', 'storeFromDashboard');
        Route::post('/new-customer', 'storeNewCustomerOrder');
        // Dashboard order-calculate: as web/orders/order-calculate with
        // "type": "dashboard", plus staff-set item prices (products.*.price).
        Route::post('/order-calculate', 'calculateDashboardOrder');
    });

    // Orders — Search
    // Route::prefix('orders')->middleware('permission:search_orders')->controller(OrderController::class)->group(function () {
    //     Route::get('/search-advanced', 'advancedOrderSearch');
    // });

    // Orders — Export
    Route::prefix('orders')->middleware(['store.hash', 'tenant.dashboard', 'permission:export_orders'])->controller(OrderController::class)->group(function () {
        Route::get('/export-orders', 'exportToExcel');
    });

    // Orders — Draft
    Route::prefix('orders')->middleware('store.hash', 'tenant.dashboard')->controller(OrderController::class)->group(function () {
        Route::get('/list-orders', 'index')->middleware('permission:all_orders');
        Route::get('/list-drafts', 'listDraftOrders')->middleware('permission:all_orders');
        Route::post('/create-draft', 'createDraftOrder')->middleware('permission:add_order');
        Route::get('/get-draft-order', 'getDraftOrders')->middleware('permission:all_orders');
        // Delete one draft (by its draft id); placed orders are refused.
        // Delete Orders (Restorable) or Delete Orders (Permanently).
        Route::delete('/drafts/{id}', 'destroyDashboardDraft')->middleware('permission:delete_orders_restorable,delete_orders_permanently');
    });

    // Orders — Shipments
    // Manage Orders (all_orders) can view shipments and create one from the
    // order table; changing or deleting a shipment is Edit Orders.
    Route::prefix('shipments')->middleware(['store.hash', 'tenant.dashboard', 'permission:all_orders'])->controller(ShipmentController::class)->group(function () {
        Route::post('/add-shipment', 'store');
        Route::put('/update-shipment/{id}', 'update')->middleware('permission:edit_orders');
        Route::delete('/destroy-shipment', 'destroy')->middleware('permission:edit_orders');
        Route::get('/packing-slip/{ids}', 'printPackingSlip');
        Route::post('/advanced-search', 'advancedSearch');
        Route::get('/export-csv', 'exportCSV');
    });
    Route::prefix('shipments')->middleware(['store.hash', 'tenant.dashboard'])->controller(ShipmentController::class)->group(function () {
        Route::get('/list-shipment', 'index')->middleware('permission:all_orders');
        Route::get('/get-shipment/{id}', 'show')->middleware('permission:all_orders');
        Route::get('/shipment-by-order', 'getShipmentByOrderId')->middleware('permission:all_orders');
    });

    // Orders — Return Request
    Route::prefix('orders')->middleware(['store.hash', 'tenant.dashboard'])->controller(OrderController::class)->group(function () {
        Route::get('admin-return-requests', [OrderController::class, 'listReturnRequestsForAdmin'])->middleware('permission:return_request');
    });

    // Orders — Refunds (BigCommerce-style: partial / remaining / order level,
    // quote, multiple methods, history). See docs/refunds-returns-frontend-integration.md.
    Route::prefix('order-refunds')->middleware(['store.hash', 'tenant.dashboard', 'permission:all_orders'])->controller(\App\Http\Controllers\api\Admin\OrderRefundController::class)->group(function () {
        Route::get('/{orderNumber}', 'index');
        Route::get('/{orderNumber}/refundable', 'refundable')->middleware('permission:refund_orders');
        Route::post('/{orderNumber}/quote', 'quote')->middleware('permission:refund_orders');
        Route::post('/{orderNumber}', 'store')->middleware('permission:refund_orders');
    });

    // Orders — Return requests management (list, detail, status, staff note, delete).
    Route::prefix('return-requests')->middleware(['store.hash', 'tenant.dashboard', 'permission:return_request'])->controller(\App\Http\Controllers\api\Admin\OrderReturnController::class)->group(function () {
        Route::get('/', 'index');
        Route::get('/statuses', 'statuses');
        Route::get('/{id}', 'show')->whereNumber('id');
        Route::patch('/{id}', 'update')->whereNumber('id');
        Route::delete('/', 'destroy');
    });

    // Orders — Tracking
    Route::prefix('orders-tracking')->middleware(['store.hash', 'tenant.dashboard', 'permission:all_orders'])->controller(OrderTrackingImportController::class)->group(function () {
        Route::post('/tracking/import', 'import')->middleware('permission:import_tracking_numbers');
        Route::get('/tracking/template', 'template');
        Route::get('/tracking/export', [\App\Http\Controllers\api\Admin\OrderToolController::class, 'exportTracking']);
        Route::post('/{order}/tracking', 'setSingle')->middleware('permission:edit_orders');
        // Route::post('/cancel-import', 'cancelImport');

    });

    Route::prefix('general')->middleware(['store.hash', 'tenant.dashboard'])->controller(GeneralController::class)->group(function () {
        Route::get('/defaults', 'getDefault');
        // Route::get('/tracking/template', 'template');
    });
    // Import wizard (BigCommerce-style): upload + import details, link fields + start, results, report.
    // "Import Tracking Numbers" or "Edit Orders" (import_tracking_numbers is hidden from the permission list).
    Route::prefix('orders-tracking/tracking/import')->middleware(['store.hash', 'tenant.dashboard', 'permission:all_orders', 'permission:import_tracking_numbers,edit_orders'])->controller(\App\Http\Controllers\api\Admin\OrderTrackingImportWizardController::class)->group(function () {
        Route::get('/fields', 'fields');
        Route::get('/template', 'template');
        Route::post('/upload', 'upload');
        Route::post('/start', 'start');
        Route::get('/progress/{progressKey}', 'progress');
        Route::get('/report/{progressKey}', 'report');
        Route::post('/cancel', 'cancelImport');

    });

    // Order Items
    Route::prefix('order-items')->middleware(['store.hash', 'tenant.dashboard', 'permission:all_orders'])->controller(OrderItemController::class)->group(function () {
        Route::post('/add/{orderId}', 'store')->middleware('permission:edit_orders');
        Route::put('/update/{id}', 'update')->middleware('permission:edit_orders');
        Route::delete('/delete/{id}', 'destroy')->middleware('permission:edit_orders');
    });
    Route::prefix('order-items')->middleware(['store.hash', 'tenant.dashboard'])->controller(OrderItemController::class)->group(function () {
        Route::get('/{orderId}', 'index')->middleware('permission:all_orders');
    });

    // ===================== PRODUCTS =====================
    Route::prefix('products')->middleware(['store.hash', 'tenant.dashboard', 'permission:all_products'])->controller(ProductController::class)->group(function () {
        Route::put('/update-product', 'updateProduct')->middleware('permission:edit_products');
        Route::post('/update-single-product/{id}', 'updateSingleProduct')->middleware('permission:edit_products');
        Route::get('/product/{id}', 'show');
        Route::delete('/delete-product/categories', 'destroyProductCategories')->middleware('permission:delete_products');
        Route::delete('/delete-product/{id?}', 'destroyProduct')->middleware('permission:delete_products');
    });
    Route::prefix('products')->middleware(['store.hash', 'tenant.dashboard', 'permission:all_products'])->controller(ProductController::class)->group(function () {
        Route::get('/products-list', 'index');
        Route::get('/purchasable-products', 'purchasableProducts');
        Route::get('/products-filter', 'filterProducts');
        Route::get('/show-product/{slug}', 'showProduct');
        Route::get('/featured-products', 'featuredProducts');
    });

    // Products — Add
    Route::prefix('products')->middleware(['store.hash', 'tenant.dashboard', 'permission:add_product'])->controller(ProductController::class)->group(function () {
        Route::post('/add-product', 'addProduct');
    });

    // Products — Search
    Route::prefix('products')->middleware(['store.hash', 'tenant.dashboard', 'permission:all_products'])->controller(ProductController::class)->group(function () {
        Route::get('/search-product', 'searchProduct');
        // Route::post('/advanced-search', 'searchAdvanced');
    });

    // Products — Import
    Route::prefix('products')->middleware(['store.hash', 'tenant.dashboard', 'permission:import_products'])->controller(ProductController::class)->group(function () {
        Route::post('/import-csv', 'importCSV');
        Route::post('/cancel-import', 'cancelImport');
        Route::get('/import-progress/{progressKey}', 'importProgress');

        // Import wizard (BigCommerce-style): upload + options, field map, start.
        Route::get('/import/progress/{progressKey}', 'importProgress');
        Route::post('/import/cancel', 'cancelImport');
    });
    Route::prefix('products/import')->middleware(['store.hash', 'tenant.dashboard', 'permission:import_products'])->controller(\App\Http\Controllers\api\Admin\ProductImportController::class)->group(function () {
        Route::get('/fields', 'fields');
        Route::post('/upload', 'upload');
        Route::post('/start', 'start');
    });

    // Products — Export
    Route::prefix('products')->middleware(['store.hash', 'tenant.dashboard', 'permission:export_products'])->controller(ProductController::class)->group(function () {
        Route::get('/export-csv', 'exportCSV');
    });

    // Products — Options and variants, SKU import/export, price lists, filtering
    Route::middleware(['store.hash', 'tenant.dashboard', 'permission:all_products'])->group(function () {
        Route::prefix('products')->controller(\App\Http\Controllers\api\Admin\ProductOptionController::class)->group(function () {
            Route::get('/{productId}/options', 'show')->whereNumber('productId');
            Route::put('/{productId}/options', 'update')->whereNumber('productId')->middleware('permission:edit_products');
            Route::put('/{productId}/variants', 'updateVariants')->whereNumber('productId')->middleware('permission:edit_products');
        });
        Route::prefix('shared-options')->controller(\App\Http\Controllers\api\Admin\SharedOptionController::class)->group(function () {
            Route::get('/', 'index');
            Route::get('/{id}', 'show')->whereNumber('id');
            Route::middleware('permission:edit_products')->group(function () {
                Route::post('/', 'store');
                Route::put('/{id}', 'update')->whereNumber('id');
                Route::post('/{id}/copy', 'copy')->whereNumber('id');
                Route::delete('/', 'destroy');
            });
        });
        Route::prefix('price-lists')->controller(\App\Http\Controllers\api\Admin\PriceListController::class)->group(function () {
            Route::get('/', 'index');
            Route::get('/{id}', 'show')->whereNumber('id');
            Route::get('/{id}/records', 'records')->whereNumber('id');
            Route::middleware('permission:edit_products')->group(function () {
                Route::post('/', 'save');
                Route::put('/{id}', 'save')->whereNumber('id');
                Route::put('/{id}/records', 'saveRecords')->whereNumber('id');
                Route::delete('/{id}', 'destroy')->whereNumber('id');
            });
        });
        Route::prefix('product-filters')->controller(\App\Http\Controllers\api\Admin\StorefrontFilterController::class)->group(function () {
            Route::get('/', 'show');
            Route::put('/', 'update')->middleware('permission:edit_products');
            Route::delete('/categories/{categoryId}', 'reset')->whereNumber('categoryId')->middleware('permission:edit_products');
        });
    });
    // Orders are made by staff who may not see Products.
    Route::post('products/{productId}/selection', [\App\Http\Controllers\api\Admin\ProductOptionController::class, 'select'])
        ->whereNumber('productId')->middleware(['store.hash', 'tenant.dashboard', 'permission:all_products,all_orders']);
    Route::prefix('products/skus')->middleware(['store.hash', 'tenant.dashboard'])->controller(\App\Http\Controllers\api\Admin\SkuTransferController::class)->group(function () {
        Route::get('/export', 'export')->middleware('permission:export_products');
        Route::post('/import', 'import')->middleware('permission:import_products');
    });

    // Products — Categories
    Route::prefix('categories')->middleware(['store.hash', 'tenant.dashboard', 'permission:categories'])->controller(CategoryController::class)->group(function () {
        Route::post('/add-categories', 'storeCategory')->middleware('permission:create_categories');
        Route::put('/update-category/{id}', 'updateSingleCategory')->middleware('permission:edit_categories');
        Route::put('/update-bulk-category', 'updateBulkCategory')->middleware('permission:edit_categories');
        Route::delete('/delete-categories', 'destroyCategory')->middleware('permission:delete_categories');
        Route::delete('/delete-subcategories/{id}', 'destroyOnlySubcategories')->middleware('permission:delete_categories');
        Route::post('/update-categorySingle/{id}', 'updateCategoryExtras')->middleware('permission:edit_categories');
    });
    Route::prefix('categories')->middleware(['store.hash', 'tenant.dashboard', 'permission:categories'])->controller(CategoryController::class)->group(function () {
        Route::get('/category/{id}', 'show');
        Route::get('/slug/{slug}', 'showBySlug');
    });
    Route::prefix('categories')->middleware(['store.hash', 'tenant.dashboard'])->controller(CategoryController::class)->group(function () {
        Route::get('/list-categories', 'listCategory');
    });

    // Products — Reviews

    Route::prefix('reviews')->middleware(['store.hash', 'tenant.dashboard', 'permission:reviews'])->controller(ReviewController::class)->group(function () {
        Route::put('/update-review/{id}', 'update')->middleware('permission:edit_reviews');
        Route::put('/bulk-status-review', 'bulkStatusUpdate')->middleware('permission:edit_reviews');
        Route::post('/approve', 'approveSelected')->middleware('permission:edit_reviews,approve_reviews');
        Route::post('/disapprove', 'disapproveSelected')->middleware('permission:edit_reviews,approve_reviews');
        Route::post('/delete', 'deleteSelected')->middleware('permission:delete_reviews');
        Route::delete('/bulk-delete-review', 'bulkDelete')->middleware('permission:delete_reviews');
    });
    Route::prefix('reviews')->middleware(['store.hash', 'tenant.dashboard', 'permission:reviews'])->controller(ReviewController::class)->group(function () {
        Route::get('/admin', 'adminIndex');
        Route::get('/get-by-id/{id}', 'show');
    });
    // Products — Brands
    Route::prefix('brands')->middleware(['store.hash', 'tenant.dashboard', 'permission:brands'])->controller(BrandController::class)->group(function () {

        Route::post('/add-brand', 'storeBrands')->middleware('permission:add_brands');
        Route::post('/update-brand/{id}', 'updateBrands')->middleware('permission:edit_brands');
        Route::delete('/delete-brand/{id}', 'destroyBrands')->middleware('permission:delete_brands');
    });
    Route::prefix('brands')->middleware(['store.hash', 'tenant.dashboard', 'permission:brands'])->controller(BrandController::class)->group(function () {
        Route::get('/brand-list', 'index');
        Route::get('/brand/{id}', 'showBrands');
    });

    // Product Filters
    // Route::prefix('product-filters')->middleware('permission:all_products')->controller(ProductFilterController::class)->group(function () {
    //     Route::get('/filter-products', 'index');
    //     Route::get('/filter-visibility', 'updateVisibility');
    // });

    // ===================== CUSTOMERS =====================
    Route::prefix('customers')->middleware([
        'store.hash',
        'tenant.dashboard',
        'permission:all_customers',
    ])->group(function () {
        Route::get('customers-by-email', [CustomerController::class, 'showByEmail']);
        Route::put('/update-customer/{id}', [CustomerController::class, 'update'])->middleware('permission:edit_customers');
        Route::delete('/delete-customer/{id?}', [CustomerController::class, 'destroy'])->middleware('permission:delete_customers');
    });
    // Contact requests and newsletter subscribers hold customer personal
    // data: listed and managed from the dashboard only (moved from /web).
    Route::middleware(['store.hash', 'tenant.dashboard'])->group(function () {
        Route::get('/contact-requests', [ContactRequestController::class, 'index'])->middleware('permission:customers');
        Route::get('/contact-requests/{contactRequest}', [ContactRequestController::class, 'show'])->middleware('permission:customers');
        Route::get('/newsletters', [NewsletterController::class, 'index'])->middleware('permission:email_marketing,export_subscribers');
        Route::get('/newsletters/{newsletter}', [NewsletterController::class, 'show'])->middleware('permission:email_marketing,export_subscribers');
        Route::match(['put', 'patch'], '/newsletters/{newsletter}', [NewsletterController::class, 'update'])->middleware('permission:email_marketing');
        Route::delete('/newsletters/{newsletter}', [NewsletterController::class, 'destroy'])->middleware('permission:email_marketing');
    });

    // Customers — Customer Groups (BigCommerce). Viewing needs Manage
    // customers; changes need Edit customers (the separate customer_groups
    // permission is hidden since 2026-12-09).
    Route::prefix('customer-groups')->middleware(['store.hash', 'tenant.dashboard', 'permission:all_customers'])
        ->controller(\App\Http\Controllers\api\Admin\CustomerGroupController::class)->group(function () {
            Route::get('/', 'index');
            Route::get('/{id}', 'show')->whereNumber('id');
            Route::middleware('permission:edit_customers')->group(function () {
                Route::post('/', 'save');
                Route::put('/{id}', 'save')->whereNumber('id');
                Route::delete('/{id}', 'destroy')->whereNumber('id');
                Route::delete('/', 'destroy');
            });
        });

    Route::prefix('customers')->middleware(['store.hash', 'tenant.dashboard'])->group(function () {
        Route::get('/get-customers', [CustomerController::class, 'index'])->middleware('permission:all_customers');
        Route::get('/get-customer/{id}', [CustomerController::class, 'show'])->middleware('permission:all_customers');
    });

    Route::prefix('customer-messages')->middleware([
        'store.hash',
        'tenant.dashboard',
        'permission:order_messages',
    ])->controller(CustomerMessageController::class)->group(function () {

        // Admin APIs
        Route::post('/admin-reply', 'adminReply');
        Route::get('/admin-messages', 'adminMessages');
        Route::get('/show/{id}', 'showMessage');
        Route::post('/mark-read', 'markAsRead');
        Route::post('/mark-unread', 'markAsUnread');
        Route::post('/toggle-flag', 'toggleFlag');
        Route::put('/update/{id}', 'updateMessage');
        Route::post('/delete', 'deleteMessages');
    });

    // Customers — Add
    Route::prefix('customers')->middleware(['store.hash', 'tenant.dashboard', 'permission:add_customer'])->group(function () {
        Route::post('/add-customer', [CustomerController::class, 'store']);
        Route::post('/add-customer/check-email', [CustomerController::class, 'checkEmail']);
    });

    // Customers — Search
    // Route::prefix('customers')->middleware('permission:search_customers')->group(function () {
    //     Route::post('/customer-search', [CustomerController::class, 'advancedSearch']);
    // });

    // Customers — Import
    Route::prefix('customers')->middleware(['store.hash', 'tenant.dashboard', 'permission:import_customers'])->group(function () {
        Route::post('/import', [CustomerController::class, 'importCSV']);
    });
    // Import wizard (BigCommerce-style): upload + options, field map, start, progress, cancel.
    Route::prefix('customers/import')->middleware(['store.hash', 'tenant.dashboard', 'permission:import_customers'])->controller(\App\Http\Controllers\api\Admin\CustomerImportController::class)->group(function () {
        Route::get('/fields', 'fields');
        Route::post('/upload', 'upload');
        Route::post('/start', 'start');
        Route::get('/progress/{progressKey}', 'progress');
        Route::post('/cancel', 'cancel');
    });

    // Customers — Export
    Route::prefix('customers')->middleware(['store.hash', 'tenant.dashboard', 'permission:export_customers'])->group(function () {
        Route::get('/export', [CustomerController::class, 'exportCSV']);
    });

    // Customer addresses: reading needs the customers permission, changing
    // them needs Edit Customers.
    Route::prefix('customer-address')->middleware(['store.hash', 'tenant.dashboard', 'permission:all_customers'])->controller(CustomerAddressController::class)->group(function () {
        Route::post('/store', 'store')->middleware('permission:edit_customers');
        Route::put('/update/{id}', 'update')->middleware('permission:edit_customers');
        Route::delete('/delete/{id}', 'destroy')->middleware('permission:edit_customers');
        Route::get('/list', 'index');
        Route::get('/show/{id}', 'show');
        Route::delete('/delete-multiple', 'destroyMultiple')->middleware('permission:edit_customers');
    });


    Route::prefix('saved-addresses')->middleware(['auth:sanctum', 'tenant.dashboard', 'permission:edit_customers'])->controller(OrderController::class)->group(function () {
        Route::get('/list', 'getSavedAddress');
        Route::delete('/delete/{id}', 'destroySavedAddress');
    });
    // // Customer self-service (no permission — own account)
    Route::prefix('customers')->middleware(['store.hash', 'tenant.dashboard'])->group(function () {
        //     Route::post('/account-settings', [CustomerController::class, 'updateAccount']);
        //     Route::get('/my-orders', [CustomerController::class, 'myOrders']);
        //     Route::get('/my-addresses', [CustomerController::class, 'getMyAddresses']);
        Route::delete('/delete-my-address/{addressId}', [CustomerController::class, 'deleteMyAddress']);
    });
    // ===================== STOREFRONT — LOGO =====================
    Route::prefix('logos')->middleware(['store.hash', 'tenant.dashboard', 'permission:store_design'])->controller(LogoController::class)->group(function () {
        Route::get('/get-logos', 'index');
        Route::get('/get-logo/{id}', 'showById');
        Route::post('/add-logo', 'store');
        Route::post('/update-logo/{id}', 'update');
        Route::delete('/delete-logo/{ids}', 'destroy');
    });

    // ===================== STOREFRONT — CAROUSEL =====================
    Route::prefix('carousels')->middleware(['store.hash', 'tenant.dashboard', 'permission:store_design'])->controller(CarouselController::class)->group(function () {
        Route::get('/get-carousel', 'index');
        Route::get('/get-single/{id}', 'show');
        Route::post('/add-carousel', 'store');
        Route::post('/update-carousel/{id}', 'update');
        Route::delete('/delete-carousel/{id}', 'destroy');
    });

    // ===================== STOREFRONT — SOCIAL MEDIA LINKS =====================
    Route::prefix('social-media-links')
        ->middleware(['store.hash', 'tenant.dashboard', 'permission:store_design', 'staff.settings.log:Social media links'])
        ->controller(\App\Http\Controllers\api\Admin\SocialMediaLinkController::class)
        ->group(function () {
            Route::get('/', 'index');
            Route::put('/', 'update');
        });

    // ===================== STOREFRONT — SCRIPTS =====================
    Route::prefix('scripts')->middleware(['store.hash', 'tenant.dashboard', 'permission:script_manager'])->controller(ScriptController::class)->group(function () {
        Route::get('/get-script', 'index');
        Route::get('/get-script/{id}', 'show');
        Route::post('/add-script', 'store');
        Route::put('/update-script/{id}', 'update');
        Route::delete('/delete-script/{ids}', 'destroy');
    });

    // ===================== STOREFRONT — WEB PAGES =====================
    Route::prefix('webpages')->middleware(['store.hash', 'tenant.dashboard', 'permission:web_pages'])->controller(WebPageController::class)->group(function () {
        Route::get('/dashboard-web-pages', 'dashboardIndex');
        Route::get('/single-page/{id}', 'show');
        Route::get('/generate-url', 'generateUrl');
        Route::post('/create-page', 'store')->middleware('permission:create_pages');
        Route::put('update/{id}', 'update')->middleware('permission:edit_pages');
        Route::put('update-navigation/{id}', 'updateNavigation')->middleware('permission:edit_pages');
        Route::delete('/delete/{ids}', 'destroy')->middleware('permission:delete_pages');
    });

    // ===================== STOREFRONT — BLOG =====================
    Route::prefix('blogs')->middleware(['store.hash', 'tenant.dashboard', 'permission:blog'])->controller(BlogPostController::class)->group(function () {

        Route::post('/add-blog', 'store');
        Route::post('/update-blog/{id}', 'update');
        Route::delete('/delete-blog/{ids}', 'destroy');
    });
    Route::prefix('blogs')->middleware(['store.hash', 'tenant.dashboard', 'permission:blog'])->controller(BlogPostController::class)->group(function () {
        Route::get('/get-blog', 'index');
        Route::get('/get-blogSingle/{id}', 'show');
        Route::get('/draft-blogs', 'drafts');
        // Blog Settings and "Blog visibility", like BigCommerce (2026-12-31).
        Route::get('/settings', 'settings');
        Route::post('/settings', 'saveSettings');
    });


    // ===================== MARKETING — COUPONS =====================
    Route::prefix('coupons')->middleware(['store.hash', 'tenant.dashboard', 'permission:coupon_codes'])->controller(CouponCodeController::class)->group(function () {

        Route::post('/add-couponcode', 'store')->middleware('permission:add_coupons');
        Route::put('/update-couponcode/{id}', 'update')->middleware('permission:edit_coupons');
        Route::put('/update-enabled/{id}', 'updateEnabled')->middleware('permission:edit_coupons');

        Route::delete('/delete-couponcode/{id}', 'destroy')->middleware('permission:delete_coupons');
    });
    Route::prefix('coupons')->middleware(['store.hash', 'tenant.dashboard', 'permission:coupon_codes'])->controller(CouponCodeController::class)->group(function () {
        Route::get('/get-couponcode', 'index');
        Route::get('/get-couponcode/{id}', 'show');
        // Store's shipping methods for the coupon "Limit by shipping" list
        Route::get('/shipping-methods', 'shippingMethods');
        Route::get('/basic-coupon-product', 'getBasic');
    });

    Route::prefix('coupons')->middleware(['store.hash', 'tenant.dashboard', 'permission:coupon_codes'])->controller(CouponCodeController::class)->group(function () {
        Route::get('/get-couponcode-dashboard', 'showDashboardCouponCode');
        Route::post('/coupon-usage/draft', 'updateMyCouponDraft');
    });
    // Dashboard order creation: the store owner, or staff with Add Order
    // (or Coupon Codes), whatever their role.
    Route::prefix('coupons')->middleware(['store.hash', 'tenant.dashboard', 'permission:add_order,coupon_codes'])->controller(CouponCodeController::class)->group(function () {
        // Same apply as get-couponcode-dashboard, with a JSON body (the
        // dashboard order-calculate payload: products, destination, methodId...).
        Route::post('/apply-couponcode-dashboard', 'showDashboardCouponCode');
        // Remove the applied coupon (id = couponUsageId from apply).
        Route::delete('/coupon-usage/remove', 'deleteCouponUsageByEmail');
    });

    // ===================== SETTINGS =====================

    // URL Settings
    // Route::post('/url-settings/product', [UrlSettingController::class, 'updateProduct']);
    // Route::post('/url-settings/category', [UrlSettingController::class, 'updateCategory']);
    // Route::post('/url-settings/webpage', [UrlSettingController::class, 'updateWebpage']);
    // Route::get('/url-settings/{entity}', [UrlSettingController::class, 'show']);

    Route::prefix('url-settings')
        ->middleware(['store.hash', 'tenant.dashboard', 'permission:settings', 'staff.settings.log:URL structure'])
        ->controller(UrlSettingController::class)
        ->group(function () {
            Route::post('/product', 'updateProduct');
            Route::post('/category', 'updateCategory');
            Route::post('/webpage', 'updateWebpage');
            Route::get('/{entity}', 'show');

            // Bulk Update
            Route::post('/product/bulk-update', 'bulkUpdateProductUrls');
            Route::post('/category/bulk-update', 'bulkUpdateCategoryUrls');
            Route::post('/webpage/bulk-update', 'bulkUpdateWebpageUrls');

            // Progress (common)
            Route::get('/product/bulk-update/progress/{progressKey}', 'bulkUpdateProgress');
            Route::get('/category/bulk-update/progress/{progressKey}', 'bulkUpdateProgress');
            Route::get('/webpage/bulk-update/progress/{progressKey}', 'bulkUpdateProgress');

            Route::post('/bulk-cancel', 'cancelBulkUpdate');
        });

    Route::prefix('currencies')->middleware([
        'store.hash',
        'tenant.dashboard',
        'staff.settings.log:Currency',
    ])->group(function () {

        Route::get('/default', [CurrencyController::class, 'getDefault']);
        // List
        Route::get('/', [CurrencyController::class, 'index']);
    });

    Route::prefix('currencies')->middleware([
        'store.hash',
        'tenant.dashboard',
        'permission:settings',
        'staff.settings.log:Currency',
    ])->group(function () {

        // Specific routes PEHLE (wildcard se pehle)
        Route::get('/options', [CurrencyController::class, 'options']);
        Route::get('/countries', [CurrencyController::class, 'countries']);
        Route::get('/current-rate', [CurrencyController::class, 'getCurrentRate']);

        Route::get('/convert-preview', [CurrencyController::class, 'convertPreview']);
        Route::post('/refresh-rates', [CurrencyController::class, 'refreshRates']);

        // CRUD
        Route::post('/', [CurrencyController::class, 'store']);

        // Single currency (ID se) — LAST mein
        Route::get('/{currency}', [CurrencyController::class, 'show']);
        Route::put('/{currency}', [CurrencyController::class, 'update']);
        Route::delete('/{currency}', [CurrencyController::class, 'destroy']);
        Route::post('/{currency}/set-default', [CurrencyController::class, 'setAsDefault']);
        Route::post('/{currency}/refresh-rate', [CurrencyController::class, 'refreshRate']);
    });


    // Email Marketing
    // Manage Email Marketing Settings (settings kept for existing users).
    Route::prefix('email-marketings')->middleware([
        'store.hash',
        'tenant.dashboard',
        'permission:email_marketing,settings',
        'staff.settings.log:Email marketing',
    ])->controller(EmailMarketingController::class)->group(function () {
        Route::get('/get-email-marketing', 'show');
        Route::put('/email-marketing', 'update');
    });
    // Analytics — Visitor Sessions
    Route::prefix('analytics')->middleware(['store.hash', 'tenant.dashboard'])->controller(RealtimeController::class)->group(function () {
        Route::get('/realtime', 'index')->middleware('permission:real_time');
        // Customer / order / product details expose personal and sales data.
        Route::get('/dashboard/search', 'searchIndex')->middleware('permission:all_customers,all_orders,all_products');
        Route::get('/customers/{id}/details', 'showSearchCustomersDetails')->middleware('permission:all_customers');
        Route::get('/orders/{id}/details', 'showSearchOrderDetails')->middleware('permission:all_orders');
        Route::get('/products/{id}/details', 'showSearchProductDetails')->middleware('permission:all_products');
        Route::get('/analytics-customers', 'analyticsCustomers')->middleware('permission:customers');
        Route::get('/analytics-orders', 'orderIndex')->middleware('permission:orders');
        Route::get('/analytics-products', 'productIndex')->middleware('permission:merchandising');
    });

    // Order Notification Routes
    Route::prefix('order-notifications')->middleware(['store.hash', 'tenant.dashboard', 'permission:manage_order_settings', 'staff.settings.log:Order notifications'])->controller(OrderNotificationController::class)->group(function () {
        Route::get('/settings', 'getSettings');
        Route::post('/settings', 'saveSettings');
        Route::post('/test-notification', 'testNotification');
    });

    // Returns Settings Routes (naya)
    Route::prefix('order-returns')->middleware(['store.hash', 'tenant.dashboard', 'permission:manage_order_settings', 'staff.settings.log:Returns'])->controller(ReturnSettingController::class)->group(function () {
        Route::get('/settings', 'getSettings');
        Route::post('/settings', 'saveSettings');
    });

    // order statuses Settings Routes (naya)
    Route::prefix('order-statuses')->middleware(['store.hash', 'tenant.dashboard', 'permission:customize_order_statuses', 'staff.settings.log:Order statuses'])->controller(OrderStatusController::class)->group(function () {
        Route::get('/', 'index');
        Route::post('/', 'save');
        Route::post('/restore/{key}', 'restore');
    });

    // inventory Settings Routes (naya)
    Route::prefix('inventory')->middleware(['store.hash', 'tenant.dashboard', 'permission:settings', 'staff.settings.log:Inventory'])->controller(InventorySettingController::class)->group(function () {
        Route::get('/settings', 'getSettings');
        Route::post('/settings', 'saveSettings');
    });

    // Products > Edit inventory (stock and backorder fields)
    Route::prefix('inventory')->middleware(['store.hash', 'tenant.dashboard', 'permission:all_products'])->group(function () {
        Route::get('/items', [\App\Http\Controllers\api\Admin\InventoryItemController::class, 'index']);
        Route::put('/items', [\App\Http\Controllers\api\Admin\InventoryItemController::class, 'update'])->middleware('permission:edit_products');
        Route::get('/backorder-messages', [InventorySettingController::class, 'listBackorderMessages']);
        Route::post('/backorder-messages', [InventorySettingController::class, 'storeBackorderMessage'])->middleware('permission:edit_products');
    });

    // comments Settings Routes (naya)
    Route::prefix('comments')->middleware(['store.hash', 'tenant.dashboard', 'permission:settings', 'staff.settings.log:Comments'])->controller(CommentSettingController::class)->group(function () {
        Route::get('/settings', 'getSettings');
        Route::post('/settings', 'saveSettings');
    });

    // promotions Settings Routes (naya)
    Route::prefix('promotions')->middleware(['store.hash', 'tenant.dashboard', 'permission:manage_promotions', 'staff.settings.log:Promotions'])->controller(PromotionSettingController::class)->group(function () {
        Route::get('/settings', 'getSettings');
        Route::post('/settings', 'saveSettings');
    });

    // redirects Settings Routes (naya)
    Route::prefix('redirects')->middleware(['store.hash', 'tenant.dashboard', 'permission:redirects_301', 'staff.settings.log:301 redirects'])->controller(UrlSettingController::class)->group(function () {
        Route::get('/setting-redirect', 'redirectsSettingGetData');          // List
        Route::post('/setting-redirect-add', 'storeRedirect');                   // Create
        Route::get('/setting-redirect-show/{id}', 'showRedirect');                // Show by ID (Edit/Copy)
        Route::put('/setting-redirect-edit/{id}', 'updateRedirect');              // Update
        Route::delete('/setting-redirect-delete/{id}', 'destroyRedirect');          // Delete
        Route::post('/setting-redirect-import', 'importRedirects');
        Route::post('/setting-redirect-export', 'exportRedirects');
        Route::get('/setting-redirect-activity', 'redirectActivityLogs');
        Route::get('/setting-redirect-activity/{id}', 'redirectActivityLogDetail');
        Route::post('/setting-redirect-bulk-delete', 'bulkDeleteRedirects');
        Route::post('/setting-redirect-bulk-export', 'bulkExportRedirects');
    });

    Route::middleware([
        'store.hash',
        'tenant.dashboard',
        'permission:settings',
    ])->group(function () {
        // Store Setting
        Route::prefix('store-setting')->middleware('staff.settings.log:Store')->controller(StoreSettingController::class)->group(function () {
            Route::get('/get-store-setting', 'index');
            Route::post('/add-store-setting', 'store');
            // Settings > Miscellaneous > "Test SMTP Settings"
            Route::post('/test-smtp', 'testSmtp')->middleware('throttle:10,1');
        });
    });

    // BigCommerce: Manage Shipping is its own permission (not Manage Settings).
    Route::middleware([
        'store.hash',
        'tenant.dashboard',
        'permission:manage_shipping',
    ])->group(function () {
        // Store Shipping Address
        Route::prefix('store-shipping-address')->middleware('staff.settings.log:Shipping origin address')->controller(StoreShippingAddressController::class)->group(function () {
            Route::get('/get-address', 'index');
            Route::post('/save-address', 'store');
        });

        // Shipping Zones
        Route::prefix('shipping-zones')->middleware('staff.settings.log:Shipping zones')->controller(ShippingZoneController::class)->group(function () {
            Route::get('/get-zones', 'index');
            Route::post('/add-zone', 'store');
            Route::get('/get-zone/{id}', 'show');
            Route::put('/update-zone/{id}', 'update');
            Route::delete('/delete-zone/{id}', 'destroy');
            Route::patch('/toggle-zone/{id}', 'toggle');
            Route::get('/match-zone', 'match');
        });

        // Shipping Methods
        Route::prefix('shipping-methods')->middleware('staff.settings.log:Shipping methods')->controller(ShippingMethodController::class)->group(function () {
            Route::get('/get-methods/{zoneId}', 'index');
            Route::get('/get-method/{id}', 'show');
            Route::post('/add-method/{zoneId}', 'store');
            Route::put('/update-method/{id}', 'update');
            Route::delete('/delete-method/{id}', 'destroy');
            Route::patch('/toggle-method/{id}', 'toggle');
            Route::post('/duplicate-method/{id}', 'duplicate');
        });

        // Store-wide shipping settings (Out of Delivery Zone message, country list strategy)
        Route::prefix('shipping-settings')->middleware('staff.settings.log:Shipping settings')->controller(\App\Http\Controllers\api\FedEx\ShippingSettingsController::class)->group(function () {
            Route::get('/get-out-of-delivery-zone-message', 'showOutOfDeliveryZoneMessage');
            Route::put('/update-out-of-delivery-zone-message', 'updateOutOfDeliveryZoneMessage');
            Route::get('/country-list', 'showCountryListStrategy');
            Route::post('/country-list', 'updateCountryListStrategy');
        });

        // FedEx Configuration
        Route::prefix('fedex-config')->middleware('staff.settings.log:FedEx shipping')->controller(FedexConfigurationController::class)->group(function () {
            Route::get('/get-config/{methodId}', 'show');
            Route::post('/save-config/{methodId}', 'storeOrUpdate');
            Route::post('/test-connection/{methodId}', 'testConnection');
            Route::post('/disconnect/{methodId}', 'disconnect');
            Route::get('/get-quote/{methodId}', 'getQuote');
            Route::post('/get-quote/{methodId}', 'getQuote');
            Route::get('/get-quote-logs/{methodId}', 'quoteLogs');
            Route::get('/get-services', 'availableServices');
            // The store's one FedEx account (shared by every zone).
            Route::get('/get-account', 'showAccount');
            Route::post('/connect-account', 'connectAccount');
            Route::post('/disconnect-account', 'disconnectAccount');
        });
    });

    Route::middleware([
        'store.hash',
        'tenant.dashboard',
        'permission:settings',
    ])->group(function () {
        // Transactional Emails
        Route::prefix('transactional-emails')->middleware(['store.hash', 'tenant.dashboard', 'staff.settings.log:Transactional emails'])->controller(TransactionalEmailController::class)->group(function () {
            Route::get('/get', 'index');
            Route::get('/get-single/{key}', 'show');
            Route::get('/variables/{key}', 'variables');
            Route::post('/create-key/{key}', 'upsert');
            Route::patch('/toggle/{key}', 'toggle');
            Route::post('/preview/{key}', 'preview');
            Route::post('/send-test/{key}', 'sendTest');

            // Phrases
            Route::post('/{key}/phrases', 'addPhrase');
            Route::put('/{key}/phrases', 'updatePhrases');
            Route::delete('/{key}/phrases/{phraseId}', 'deletePhrase');

            // Code
            Route::put('/{key}/code', 'updateCode');
            Route::post('/reset/{key}', 'resetToDefault');
        });
    });

    // Marketing > Abandoned cart emails (abandoned cart saver emails).
    Route::prefix('abandoned-cart-emails')
        ->middleware(['store.hash', 'tenant.dashboard', 'permission:manage_abandoned_cart_settings', 'staff.settings.log:Abandoned cart emails'])
        ->controller(\App\Http\Controllers\api\Admin\AbandonedCartEmailController::class)
        ->group(function () {
            Route::get('/', 'index');
            Route::put('/settings', 'updateSettings');
            Route::get('/variables', 'variables');
            Route::get('/coupons', 'coupons');
            Route::post('/preview', 'preview');
            Route::post('/send-test', 'sendTest')->middleware('throttle:10,1');

            Route::post('/templates', 'store');
            Route::get('/templates/{id}', 'show')->whereNumber('id');
            Route::put('/templates/{id}', 'update')->whereNumber('id');
            Route::delete('/templates/{id}', 'destroy')->whereNumber('id');
            Route::post('/templates/{id}/duplicate', 'duplicate')->whereNumber('id');
            Route::patch('/templates/{id}/status', 'updateStatus')->whereNumber('id');
            Route::post('/templates/{id}/reset', 'reset')->whereNumber('id');
            Route::post('/templates/{id}/preview', 'preview')->whereNumber('id');
            Route::post('/templates/{id}/send-test', 'sendTest')->whereNumber('id')->middleware('throttle:10,1');
            Route::delete('/templates/{id}/phrases/{phraseId}', 'deletePhrase')->whereNumber(['id', 'phraseId']);
        });

    // BigCommerce: Manage Banners is its own permission (not Manage Settings).
    Route::middleware([
        'store.hash',
        'tenant.dashboard',
        'permission:manage_banners',
    ])->group(function () {
        // Banners
        Route::prefix('banners')->controller(BannerController::class)->group(function () {
            Route::get('/list-banners', 'index');
            Route::get('/list-banners-by-Id/{id}', 'show');
            Route::post('/add-banner', 'storeBanner');
            Route::patch('/update-banner/{id}', 'updateBanner');
            Route::delete('/delete-banner/{id}', 'destroyBanner');
        });
    });

    // BigCommerce: Manage / Add / Edit / Delete Promotions (not Manage Settings).
    Route::middleware([
        'store.hash',
        'tenant.dashboard',
        'permission:manage_promotions',
    ])->group(function () {
        // Promotions
        Route::prefix('promotions')->controller(PromotionController::class)->group(function () {
            Route::get('/list-promotion', 'index');
            Route::get('/get-promotion/{id}', 'show');
            Route::get('/priorities', 'priorities');
            Route::put('/priorities', 'updatePriorities')->middleware('permission:edit_promotions');
            Route::post('/add-promotion', 'store')->middleware('permission:add_promotions');
            Route::post('/update-promotion/{id}', 'update')->middleware('permission:edit_promotions');
            Route::delete('/delete-promotion', 'destroy')->middleware('permission:delete_promotions');
            Route::post('/update-status', 'updateStatus')->middleware('permission:edit_promotions');
            Route::get('/download-codes/{id}', 'downloadCodes');
            Route::post('/add-codes', 'addCodes')->middleware('permission:edit_promotions');
            Route::get('/list-codes/{id}', 'listCodes');
            Route::post('/update-codes', 'updateCodes')->middleware('permission:edit_promotions');
            Route::delete('/delete-codes', 'deleteCodes')->middleware('permission:edit_promotions');
        });
    });

    // Stripe Capture
    // Route::post('/stripe/capture', [StripePaymentController::class, 'capturePayment']);
    Route::post(
        '/stripe/capture',
        [StripePaymentController::class, 'capturePayment']
    )->middleware(['store.hash', 'tenant.dashboard', 'permission:capture_funds']);

    // Authenticated store administration endpoints.
    // Stripe Connect — authenticated store administration
    Route::prefix('stripe/connect')
        ->middleware(['tenant.dashboard', 'permission:manage_payments', 'staff.settings.log:Stripe Connect'])
        ->controller(StripeConnectController::class)
        ->group(function () {

            Route::post('/', 'connect');

            Route::get('/status', 'status');

            // Per-currency Stripe account overview and capability refresh.
            Route::get('/currencies', 'currencies');
            Route::post('/refresh-status', 'refreshStatus');
            // Apple Pay / Google Pay: register the storefront domain on the
            // currency's connected account (explicit merchant action).
            Route::post('/wallet-domain', 'registerWalletDomain');

            Route::post('/disconnect', 'disconnect');
        });

    //Newsletter
    // Route::get('/subscribers/export', [NewsletterController::class, 'exportSubscribers']);
    // Route::delete('/subscribers/delete-all', [NewsletterController::class, 'deleteAllSubscribers']);
    // Export: Export Subscribers or Manage Email Marketing Settings.
    // Delete all: Manage Email Marketing Settings. settings kept for existing users.
    Route::middleware([
        'store.hash',
        'tenant.dashboard',
    ])->group(function () {
        Route::get('/subscribers/export', [NewsletterController::class, 'exportSubscribers'])
            ->middleware('permission:export_subscribers,email_marketing,settings');
        Route::delete('/subscribers/delete-all', [NewsletterController::class, 'deleteAllSubscribers'])
            ->middleware('permission:email_marketing,settings');
    });

    // â”€â”€ Checkout Shipping Rates (Dashboard) â”€â”€
    Route::prefix('checkout')->controller(CheckoutShippingController::class)->middleware(['store.hash', 'tenant.dashboard'])->group(function () {
        Route::get('/get-shipping-rates', 'getRates');
        Route::post('/get-shipping-rates', 'getRates');
    });
});





// Stripe webhooks must remain outside tenant middleware because Stripe
// does not send the X-Store-Hash header.
// Route::post('/stripe/webhook', [StripePaymentController::class, 'handleWebhook']);
Route::post(
    '/stripe/webhook/{storeHash}/{environment}',
    [StripePaymentController::class, 'handleWebhook']
)->where([
    'storeHash' => 'store-[a-z0-9]{12}',
    'environment' => 'test|live',
]);

Route::post('/stripe/connect/webhook', [
    \App\Http\Controllers\api\Web\StripeConnectWebhookController::class,
    'handle',
]);

// ===============================
// ðŸŒ PUBLIC + WEB ROUTES
// ===============================


// ðŸ”“ Public Routes (accessible without login)

// Store profile lives in the central registry, so tenant DB connection is not needed.
Route::prefix('web')->middleware(\App\Http\Middleware\ResolveStoreByHash::class)->group(function () {
    Route::get('/store/profile', [
        \App\Http\Controllers\api\Web\StorefrontStoreProfileController::class,
        'show',
    ]);
});

Route::prefix('web')->middleware([\App\Http\Middleware\ResolveStoreByHash::class, \App\Http\Middleware\ConnectTenantDatabase::class])->group(function () {

    Route::get('/payment-methods', [
        \App\Http\Controllers\api\Web\StorefrontPaymentMethodController::class,
        'index',
    ]);

    // How stock and backorders are shown
    Route::get('/inventory/settings', [\App\Http\Controllers\api\Web\StorefrontInventorySettingController::class, 'show']);

    // Country and state/province dropdowns of the shipping address
    Route::prefix('shipping')->controller(\App\Http\Controllers\api\Web\StorefrontShippingLocationController::class)->group(function () {
        Route::get('/countries', 'countries');
        Route::get('/states', 'states');
    });

    Route::middleware('auth:sanctum')->get('/customer-profile', [AuthController::class, 'getCustomerProfile']);
    Route::post('/customer/check-token', [AuthController::class, 'checkCustomerToken']);

    // A shopper's own orders' shipments only (scoped in the controller).
    Route::prefix('shipments')->middleware('auth:sanctum')->controller(ShipmentController::class)->group(function () {
        Route::get('/', 'index');
    });

    Route::prefix('blogs')->controller(BlogPostController::class)->group(function () {
        Route::get('/blog-posts', [BlogPostController::class, 'index']);
        Route::get('/blog-posts/{id}', [BlogPostController::class, 'show']);
        // Blog title/URL/visibility for the storefront, and a post by its Post URL (2026-12-31).
        Route::get('/settings', [BlogPostController::class, 'settings']);
        Route::get('/post-by-url', [BlogPostController::class, 'showByUrl']);
    });

    Route::prefix('categories')->controller(CategoryController::class)->group(function () {
        Route::get('/get-categories', 'index');
        Route::get('/categories/{id}', 'show');
        Route::get('/categories/slug/{slug}', 'showBySlug');
        Route::get('/category-filter', 'filter');
    });    // Public banner
    Route::prefix('banners')->controller(BrandController::class)->group(function () {
        Route::get('/list-banners', 'index');
    });
    Route::prefix('brands')->controller(BrandController::class)->group(function () {
        Route::get('/brands', 'index');
        Route::get('/brands/{id}', 'showBrands');
    });
    // ðŸ·ï¸ Public Brands
    Route::prefix('webpages')->controller(WebPageController::class)->group(function () {
        Route::get('/web-pages', 'index');
        Route::get('/single-page/{id}', 'show');
        Route::get('/page-by-url', 'showByUrl');
    });

    Route::prefix('products')->controller(ProductController::class)->group(function () {
        Route::get('/products', 'index');
        Route::get('/compare', [\App\Http\Controllers\api\Web\ProductCompareController::class, 'index']);
        Route::get('/get-product/{slug}', 'showProduct');
        Route::get('/get-product-by-url/{slug}', 'showProductByUrl')->where('slug', '.*');
        Route::get('/search-product', 'searchProduct');
        Route::get('/featured-products', 'featuredProducts');
        Route::get('/related-products', 'relatedProducts');
        Route::get('/products/by-brand', 'productsByBrand');
        Route::get('/popular-products', 'popularProducts');
        Route::get('/last-week-orders', 'lastWeekOrderedProducts');
        Route::get('/last-week-product', 'lastWeekProducts');
        Route::get('/product-byIds/{id?}', 'showProductsByIds')
            ->where('id', '[0-9]+');
    });
    Route::prefix('products')->controller(\App\Http\Controllers\api\Web\StorefrontProductOptionController::class)->group(function () {
        Route::post('/{productId}/selection', 'select')->whereNumber('productId')->middleware('throttle:120,1');
        Route::post('/{productId}/option-files', 'upload')->whereNumber('productId')->middleware('throttle:20,1');
    });
    // ðŸ›’ Cart (Guest + Auth dono)
    Route::prefix('cart')->controller(CartController::class)->group(function () {
        Route::get('/list',           'index');       // GET   - Cart list dekho     
        Route::post('/add-cart',      'storeCart')->middleware('store.purchasing');   // POST  - Item add karo
        Route::put('/update/{id}',    'updateCart')->middleware('store.purchasing');  // PUT   - Quantity set karo
        Route::delete('/delete/{id}', 'destroyCart');
        Route::post('/add/shipping-by-rate', 'saveShippingRate');
        Route::get('/get/shipping-by-rate', 'getShippingRate');
        // Route::delete('/cart-remove-product', 'removeProduct');
        Route::delete('/remove-shipping-rate', 'removeShippingRate');
        Route::post('/add-by-sku', 'storeCartBySku')->middleware('store.purchasing');
        Route::delete('/clear-all', 'clearCart');
    });

    Route::get('/customer-discounts', [OrderController::class, 'getCustomerOrderDiscounts']);

    // ðŸ”€ Cart Transfer (auth required)
    Route::prefix('cart')->middleware(['auth:sanctum'])->controller(CartController::class)->group(function () {
        Route::post('/transfer', 'transferGuestCartToUser');
        // Quantity of a custom product on the shopper's open draft.
        Route::put('/update-custom-item/{orderItemId}', 'updateCustomItem')->middleware('store.purchasing');
    });

    Route::prefix('cart')->middleware('auth:sanctum')->controller(OrderController::class)->group(function () {
        Route::post('/load-saved-quote', 'loadSavedQuote')->middleware('store.purchasing');
    });

    // â¤ï¸ Wishlist (auth required)
    Route::prefix('wishlist')->middleware('auth:sanctum')->controller(WishlistController::class)->group(function () {
        Route::get('/list', 'index');
        Route::post('/add', 'store');
        Route::delete('/remove/{id}', 'destroy');
    });

    // Named wish lists (BigCommerce): private, or shared by link.
    Route::prefix('wishlists')->controller(\App\Http\Controllers\api\Web\CustomerWishlistController::class)->group(function () {
        Route::get('/shared/{token}', 'shared')->whereUuid('token');

        Route::middleware('auth:sanctum')->group(function () {
            Route::get('/', 'index');
            Route::post('/', 'store');
            Route::delete('/', 'destroyAll');
            Route::post('/items', 'addItem');
            Route::get('/{id}', 'show')->whereNumber('id');
            Route::put('/{id}', 'update')->whereNumber('id');
            Route::delete('/{id}', 'destroy')->whereNumber('id');
            Route::delete('/{id}/items/{itemId}', 'removeItem')->whereNumber('id')->whereNumber('itemId');
        });
    });



    Route::prefix('orders')->controller(OrderController::class)->group(function () {
        Route::post('/place-order', 'store')->middleware('store.purchasing');
        Route::post('/order-calculate', 'calculate');
        Route::get('/order-detail', 'detail');
        Route::post('/track-order', 'trackOrder')->middleware('throttle:20,1');
        // A shopper's own order only (scoped in the controller).
        Route::post('/add-notes/{orderId}', 'addOrderNote')->middleware('auth:sanctum');
        Route::get('/my-orders-list', 'myOrdersList');
    });
    // ðŸ§¾ Orders (auth required)
    Route::prefix('orders')->middleware('auth:sanctum')->controller(OrderController::class)->group(function () {
        Route::get('/my-orders', 'index');
        Route::get('/show/{id}', 'show');
        Route::post('/return-order', 'submitReturnRequest');
        Route::post('/order-details', 'showByOrderId');
        Route::delete('/draft-orders/{id}', 'deleteDraftOrder');
        Route::get('/customer/invoices/{ids}', 'downloadCustomerInvoice'); 
        Route::get('/customer-return-requests', 'listReturnRequestsForCustomer');
    });

    // Item-level returns and refunds of the shopper's own orders.
    Route::prefix('returns')->middleware('auth:sanctum')->controller(\App\Http\Controllers\api\Web\StorefrontReturnController::class)->group(function () {
        Route::get('/', 'index');
        Route::get('/order/{orderNumber}', 'returnable');
        Route::post('/order/{orderNumber}', 'store');
        Route::get('/{id}', 'show')->whereNumber('id');
    });
    Route::get('/refunds/order/{orderNumber}', [\App\Http\Controllers\api\Web\StorefrontReturnController::class, 'refunds'])->middleware('auth:sanctum');


    Route::prefix('customer-messages')->middleware('auth:sanctum')->controller(CustomerMessageController::class)->group(function () {
        // Customer APIs
        Route::post('/send', 'store');
        Route::get('/my-messages', 'myMessages');

        // Admin APIs
        // Route::post('/admin-reply', 'adminReply');
        // Route::get('/admin-messages', 'adminMessages');
        // Route::get('/show/{id}', 'showMessage');
        // Route::post('/mark-read', 'markAsRead');
        // Route::post('/mark-unread', 'markAsUnread');
        // Route::post('/toggle-flag', 'toggleFlag');
        // Route::put('/update/{id}', 'updateMessage');
        // Route::post('/delete', 'deleteMessages');
    });

    // Customer self-service (no permission — own account)
    Route::prefix('customers')->middleware('auth:sanctum')->controller(CustomerController::class)->group(function () {
        Route::post('/account-settings', 'updateAccount');
        Route::get('/my-orders', 'myOrders');
        Route::get('/my-addresses', 'getMyAddresses');
        // Route::delete('/delete-my-address/{addressId}', 'deleteMyAddress');
        Route::put('/update-customer/{id}', 'update');
    });
    // webIndex lives on OrderItemController (scoped to the shopper's order).
    Route::prefix('order-items')->middleware('auth:sanctum')->controller(OrderItemController::class)->group(function () {
        Route::get('/order-items/{orderId}', 'webIndex');
    });
    Route::prefix('customer-address')->middleware('auth:sanctum')->controller(CustomerAddressController::class)->group(function () {
        Route::post('/store', 'store');
        Route::get('/list', 'index');
        Route::put('/update/{id}', 'update');
        Route::delete('/delete/{id}', 'destroy');
    });
    // â­ Reviews
    Route::prefix('reviews')->controller(ReviewController::class)->group(function () {
        Route::get('/product/{productId}', 'index');
        Route::post('/add', 'store');
        Route::post('/web-reviews', 'getReviews');
    });

    Route::prefix('checkout-form')
        ->controller(CheckoutFormDataController::class)
        ->group(function () {

            Route::post('/save', 'store');

            Route::get('/get', 'index');
        });

    // "Complete Your Order" link of abandoned cart saver emails.
    // Promotions of the shopper's cart and gift certificates.
    Route::get('/promotions', [\App\Http\Controllers\api\Web\PromotionController::class, 'index']);
    Route::prefix('gift-certificates')->controller(\App\Http\Controllers\api\Web\GiftCertificateController::class)->group(function () {
        Route::get('/settings', 'settings');
        Route::get('/cart', 'cart');
        Route::post('/cart', 'add')->middleware('throttle:30,1');
        Route::put('/cart/{id}', 'update')->whereNumber('id');
        Route::delete('/cart/{id}', 'remove')->whereNumber('id');
        Route::post('/preview', 'preview')->middleware('throttle:30,1');
        Route::post('/check-balance', 'checkBalance')->middleware('throttle:10,1');
    });
    Route::get('/abandoned-cart/recover', [\App\Http\Controllers\api\Web\AbandonedCartRecoveryController::class, 'recover'])
        ->middleware('throttle:30,1');
    // Checkout email step (as in BigCommerce): a guest's email is kept for
    // abandoned cart emails as soon as it is entered.
    Route::post('/abandoned-cart/guest-email', [CheckoutFormDataController::class, 'rememberGuest'])
        ->middleware('throttle:30,1');

    Route::prefix('carousels')->controller(CarouselController::class)->group(function () {
        Route::get('/get-carousel', 'index');
        Route::get('/get-single/{id}', 'show');
    });

    Route::prefix('logos')->controller(LogoController::class)->group(function () {
        Route::get('/get-logos', 'index');          // Paginated list
        Route::get('/get-logo/{id}', 'showById');   // Get single logo by ID
    });

    // Live social media links (Storefront > Social media links), in display order.
    Route::get('/social-media-links', [\App\Http\Controllers\api\Web\SocialMediaLinkController::class, 'index']);

    Route::prefix('email-marketings')->controller(EmailMarketingController::class)->group(function () {
        Route::get('/get-email-marketing', 'show');
    });

    //Contact Us
    Route::prefix('contact-requests')->controller(ContactRequestController::class)->group(function () {

        // Public: submit only. Listing / viewing moved to the dashboard
        // (GET /api/dashboard/contact-requests).
        Route::post('/submit', 'store')->middleware('throttle:10,1');
    });

    Route::prefix('bulk-inquiries')->controller(BulkInquiryController::class)->group(function () {
        Route::post('/submit', 'store');          // Submit bulk inquiry
    });

    Route::prefix('store-setting')->controller(StoreSettingController::class)->group(function () {
        // Same response as before, without SMTP server details.
        Route::get('/get-store-setting', 'publicIndex');
        Route::get('/get-website-seo', 'getWebsiteSeo');
    });


    Route::prefix('coupons')->controller(CouponCodeController::class)->group(function () {
        Route::get('/get-couponcode', 'showWebCouponCode')->middleware('throttle:30,1');   // check only, no writes
        Route::post('/apply-couponcode', 'applyWebCouponCode')->middleware('throttle:30,1'); // check + record pending coupon
        Route::get('/my-coupon-usage', 'getMyCouponUsage');
        Route::delete('/my-coupon-usage/{id?}', 'deleteMyCouponUsage');
    });

    Route::prefix('scripts')->controller(ScriptController::class)->group(function () {
        Route::get('/get-script', 'index');          // Paginated list
        Route::get('/get-script/{id}', 'show');   // Get single logo by ID
    });

    // banner get
    Route::get('banners/by-location', [BannerController::class, 'getByLocation']);
    //Newsletters
    // Public: subscribe only. Listing / editing / deleting subscribers moved
    // to the dashboard (/api/dashboard/newsletters).
    Route::post('newsletters', [NewsletterController::class, 'store'])->middleware('throttle:10,1');

    //VisitorSession
    Route::post('/visitor-session', [VisitorSessionController::class, 'store']);
    Route::get('/visitor-session/stats', [VisitorSessionController::class, 'stats']);

    //globalSearch
    Route::get('/search', [SearchController::class, 'globalSearch']);
    //get Currency
    Route::get('/currencies', [CurrencyController::class, 'allCurrencyWeb']);
    Route::get('/currencies/default', [CurrencyController::class, 'webDefault']);
    Route::get('/currencies/for-country', [CurrencyController::class, 'webForCountry']);
    Route::get('/currencies/convert', [CurrencyController::class, 'webConvert']);

    // ðŸ’³ Stripe - User/Guest (token optional)
    // Route::post('/stripe/pay', [StripePaymentController::class, 'pay']);

    Route::post(
        '/stripe/express-checkout/create-intent',
        [StripePaymentController::class, 'createExpressCheckoutIntent']
    )->middleware('store.purchasing');

    Route::post(
        'stripe/express-checkout/update-intent',
        [StripePaymentController::class, 'updateExpressCheckoutIntent']
    )->middleware('store.purchasing');

    // Settings > Checkout for the storefront checkout.
    Route::get('/checkout/settings', [\App\Http\Controllers\api\Web\StorefrontCheckoutSettingController::class, 'show']);
    Route::post('/checkout/customer-check', [\App\Http\Controllers\api\Web\StorefrontCheckoutSettingController::class, 'customerCheck'])
        ->middleware('throttle:20,1');

    // Stripe Checkout Session for the re-priced checkout (the order is
    // created by place-order with checkoutSessionId, or by the webhook).
    Route::post('/checkout/stripe-session', [OrderController::class, 'createStripeCheckoutSession'])
        ->middleware(['throttle:60,1', 'store.purchasing']);
    // Read-only status of that session (never creates the order).
    Route::get('/checkout/stripe-session/{sessionId}', [OrderController::class, 'showStripeCheckoutSession'])
        ->where('sessionId', 'cs_[A-Za-z0-9_]+')
        ->middleware('throttle:60,1');

    // â”€â”€ Checkout Shipping Rates (public) â”€â”€
    Route::prefix('checkout')->controller(CheckoutShippingController::class)->group(function () {
        Route::get('/get-shipping-rates', 'getRates');
        Route::post('/get-shipping-rates', 'getRates');
    });
});


// ===================== SITEMAP ROUTES (Clean Version) =====================
// Route::prefix('sitemap')->group(function () {

//     // Main Entry Point (yeh important hai)
//     Route::get('/xmlsitemap', [SitemapController::class, 'index']);

//     // Individual sitemaps
//     Route::get('/pages',       [SitemapController::class, 'pagesXml']);
//     Route::get('/products/{page?}', [SitemapController::class, 'productsXml'])
//         ->where('page', '[0-9]+');

//     Route::get('/categories/{page?}', [SitemapController::class, 'categoriesXml'])
//         ->where('page', '[0-9]+');

//     Route::get('/brands/{page?}', [SitemapController::class, 'brandsXml'])
//         ->where('page', '[0-9]+');

//     Route::post('/clear-cache', [SitemapController::class, 'clearCache']);
// });

// (A duplicate /web/check-redirect product closure was removed: the route below, registered on the same URI, always overrode it.)

// category current Url
Route::prefix('web')
    ->middleware(['store.hash', 'tenant.database'])
    ->group(function () {
        Route::get('/check-redirect', function (\Illuminate\Http\Request $request) {
            $path = $request->query('path');
            $storeId = current_store_id();

            if (!$path || !$storeId) {
                return response()->json(['redirect' => null]);
            }

            // Redirects table check (Category + Web Page + Product).
            // A product's current URL is never redirected away (an old redirect from a
            // URL that is live again is stale), and chains A -> B -> C resolve to C.
            // This also replaces the old product_seo fallback, which redirected a live
            // product URL to wherever a stale redirect pointed.
            $resolved = \App\Models\Redirect::resolveForPath($storeId, $path);

            if ($resolved) {
                return response()->json([
                    'redirect'    => $resolved['newUrl'],
                    'entity_type' => $resolved['entityType'],
                ]);
            }

            return response()->json(['redirect' => null]);
        });
    });

// Redirect export files: a signed link that expires, made by the export
// endpoints (the dashboard opens it in a new tab, without a token).
Route::get('/redirect-exports/download', [UrlSettingController::class, 'downloadRedirectExport'])
    ->middleware('signed')->name('redirect-exports.download');

// WebPage current Url (legacy path). The store comes from X-Store-Hash and
// its own tenant connection; it no longer takes a raw store_id or rewrites
// the process-wide tenant configuration.
Route::get('/check-redirect', function (\Illuminate\Http\Request $request) {
    $path = $request->query('path');
    $storeId = current_store_id();

    if (!$path || !$storeId) {
        return response()->json(['redirect' => null]);
    }

    // Same rules as /web/check-redirect: no redirect from a live product URL,
    // and chains A -> B -> C resolve to C.
    $resolved = \App\Models\Redirect::resolveForPath($storeId, $path);

    if ($resolved) {
        return response()->json([
            'redirect'    => $resolved['newUrl'],
            'entity_type' => $resolved['entityType'],
        ]);
    }

    return response()->json(['redirect' => null]);
})->middleware(['store.hash', 'tenant.database']);


Route::prefix('sitemap')
    ->middleware(['store.hash', 'tenant.database'])
    ->group(function () {

        Route::get('/xmlsitemap', [SitemapController::class, 'index']);

        Route::get('/pages', [SitemapController::class, 'pagesXml']);

        Route::get('/products/{page?}', [SitemapController::class, 'productsXml'])
            ->where('page', '[0-9]+');

        Route::get('/categories/{page?}', [SitemapController::class, 'categoriesXml'])
            ->where('page', '[0-9]+');

        Route::get('/brands/{page?}', [SitemapController::class, 'brandsXml'])
            ->where('page', '[0-9]+');

        Route::post('/clear-cache', [SitemapController::class, 'clearCache'])
            ->middleware(['auth:sanctum', 'tenant.dashboard', 'permission:google_xml_sitemap,settings']);
    });


// Route::post('/test/fedex/rates', [FedExTestController::class, 'rates']);

// Route::get('/test-store-hash', function (Request $request) {
//     $store = current_store_registry();

//     return response()->json([
//         'success' => true,
//         'store_hash' => current_store_hash(),
//         'registry_id' => $store->id ?? null,
//         'legacy_store_id' => $store->legacy_store_id ?? null,
//         'provisioning_status' => $store->provisioning_status ?? null,
//     ]);
// })->middleware('store.hash');

// Route::get('/test-tenant-connection', function (Request $request) {
//     $store = $request->attributes->get('tenant_store');

//     return response()->json([
//         'success' => true,
//         'store_hash' => $store->store_hash,
//         'database' => DB::connection('tenant')->getDatabaseName(),
//         'tenant_record' => $store->name ?? null,
//     ]);
// })->middleware(['store.hash', 'tenant.database']);

// Route::get('/debug-sodium', function () {
//     return response()->json([
//         'php_version' => PHP_VERSION,
//         'php_binary' => PHP_BINARY,
//         'sodium_loaded' => extension_loaded('sodium'),
//         'secretbox_open_exists' => function_exists('sodium_crypto_secretbox_open'),
//     ]);
// });

Route::middleware(['auth:sanctum', 'store.hash', 'tenant.database'])
    ->prefix('dashboard')
    ->group(function () {
        Route::post(
            '/diagnostics/order-calculation',
            [OrderDiagnosticController::class, 'inspect']
        );
    });
