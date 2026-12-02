<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\Permission;

/**
 * Seeds the staff permission catalogue into the CENTRAL database.
 *
 * App\Models\Permission uses the `central` connection, so every row below is
 * written to the central `permissions` table, never to a tenant database.
 * Per-store assignments live in central `user_permissions` (user_id, permission_id, store_id).
 *
 * Safe to re-run: rows are upserted by `name`, and existing assignments are not touched.
 *
 * Run: php artisan db:seed --class=PermissionSeeder
 */
class PermissionSeeder extends Seeder
{
    public function run(): void
    {
        $permissions = [
            // Orders
            ['group' => 'orders', 'name' => 'all_orders', 'label' => 'All Orders', 'slug' => '/manage/orders', 'sort_order' => 1],
            ['group' => 'orders', 'name' => 'add_order', 'label' => 'Add', 'slug' => '/manage/orders/add', 'sort_order' => 2],
            ['group' => 'orders', 'name' => 'search_orders', 'label' => 'Search', 'slug' => '/manage/orders/search', 'sort_order' => 3],
            ['group' => 'orders', 'name' => 'export_orders', 'label' => 'Export', 'slug' => '/manage/orders/export', 'sort_order' => 4],
            ['group' => 'orders', 'name' => 'draft_orders', 'label' => 'Draft Orders', 'slug' => '/manage/orders/draft', 'sort_order' => 5],
            ['group' => 'orders', 'name' => 'shipments', 'label' => 'Shipments', 'slug' => '/manage/orders/shipments', 'sort_order' => 6],
            ['group' => 'orders', 'name' => 'return_request', 'label' => 'Return Request', 'slug' => '/manage/orders/returns', 'sort_order' => 7],

            // Products
            ['group' => 'products', 'name' => 'all_products', 'label' => 'All Products', 'slug' => '/manage/products', 'sort_order' => 1],
            ['group' => 'products', 'name' => 'add_product', 'label' => 'Add', 'slug' => '/manage/products/add', 'sort_order' => 2],
            ['group' => 'products', 'name' => 'search_products', 'label' => 'Search', 'slug' => '/manage/products/search', 'sort_order' => 3],
            ['group' => 'products', 'name' => 'import_products', 'label' => 'Import', 'slug' => '/manage/products/import', 'sort_order' => 4],
            ['group' => 'products', 'name' => 'export_products', 'label' => 'Export', 'slug' => '/manage/products/export', 'sort_order' => 5],
            ['group' => 'products', 'name' => 'categories', 'label' => 'Categories', 'slug' => '/manage/products/categories', 'sort_order' => 6],
            ['group' => 'products', 'name' => 'reviews', 'label' => 'Reviews', 'slug' => '/manage/products/reviews', 'sort_order' => 7],
            ['group' => 'products', 'name' => 'brands', 'label' => 'Brands', 'slug' => '/manage/products/brands', 'sort_order' => 8],

            // Customers
            ['group' => 'customers', 'name' => 'all_customers', 'label' => 'All Customers', 'slug' => '/manage/customers', 'sort_order' => 1],
            ['group' => 'customers', 'name' => 'add_customer', 'label' => 'Add', 'slug' => '/manage/customers/add', 'sort_order' => 2],
            ['group' => 'customers', 'name' => 'search_customers', 'label' => 'Search', 'slug' => '/manage/customers/search', 'sort_order' => 3],
            ['group' => 'customers', 'name' => 'import_customers', 'label' => 'Import', 'slug' => '/manage/customers/import', 'sort_order' => 4],
            ['group' => 'customers', 'name' => 'export_customers', 'label' => 'Export', 'slug' => '/manage/customers/export', 'sort_order' => 5],

            // Storefront
            ['group' => 'storefront', 'name' => 'logo', 'label' => 'Logo', 'slug' => '/manage/storefront/logo', 'sort_order' => 1],
            ['group' => 'storefront', 'name' => 'home_page_carousel', 'label' => 'Home Page Carousel', 'slug' => '/manage/storefront/carousel', 'sort_order' => 2],
            ['group' => 'storefront', 'name' => 'script_manager', 'label' => 'Script Manager', 'slug' => '/manage/storefront/script-manager', 'sort_order' => 3],
            ['group' => 'storefront', 'name' => 'web_pages', 'label' => 'Web Pages', 'slug' => '/manage/storefront/web-pages', 'sort_order' => 4],
            ['group' => 'storefront', 'name' => 'blog', 'label' => 'Blog', 'slug' => '/manage/storefront/blog', 'sort_order' => 5],

            // Marketing
            ['group' => 'marketing', 'name' => 'coupon_codes', 'label' => 'Coupon Codes', 'slug' => '/manage/marketing/coupon-codes', 'sort_order' => 1],
            ['group' => 'marketing', 'name' => 'email_marketing', 'label' => 'Email Marketing', 'slug' => '/manage/marketing/email-marketing', 'sort_order' => 2],
            ['group' => 'marketing', 'name' => 'transactional_emails', 'label' => 'Transactional emails', 'slug' => '/manage/marketing/transactional-emails', 'sort_order' => 3],

            // analytics
            ['group' => 'analytics', 'name' => 'real_time', 'label' => 'Real Time', 'slug' => '/manage/analytics/real-time', 'sort_order' => 1],
            ['group' => 'analytics', 'name' => 'merchandising', 'label' => 'Merchandising', 'slug' => '/manage/analytics/merchandising', 'sort_order' => 2],
            ['group' => 'analytics', 'name' => 'orders', 'label' => 'Orders', 'slug' => '/manage/analytics/orders', 'sort_order' => 3],
            ['group' => 'analytics', 'name' => 'customers', 'label' => 'Customers', 'slug' => '/manage/analytics/customers', 'sort_order' => 4],

            // Settings
            ['group' => 'settings', 'name' => 'settings', 'label' => 'Settings', 'slug' => '/manage/settings', 'sort_order' => 1],
            ['group' => 'settings', 'name' => 'store_log', 'label' => 'Store Log', 'slug' => '/manage/settings/store-log', 'sort_order' => 2],

            /*
            |------------------------------------------------------------------
            | BigCommerce-style permissions (additions)
            |------------------------------------------------------------------
            | The entries above are existing contracts: route middleware
            | (permission:<name>) depends on their `name` values. Do not rename them.
            |
            | BigCommerce permissions already covered above are not repeated:
            |   Manage Orders=all_orders, Add Orders=add_order, Export Orders=export_orders,
            |   Manage Returns=return_request, Manage Products=all_products,
            |   Create Products=add_product, Import/Export Catalog=import_/export_products,
            |   Manage Categories=categories, Manage Brands=brands, Manage Reviews=reviews,
            |   Manage Customers=all_customers, Add/Import/Export Customers=*_customer(s),
            |   Manage Legacy Coupons=coupon_codes, Manage Email Marketing=email_marketing,
            |   Manage News=blog, Manage Pages=web_pages, Use Script Manager=script_manager,
            |   Real Time/Merchandising/Orders/Customers Report=analytics entries,
            |   Manage Settings=settings, Store Logs=store_log.
            |
            | Entries marked "Legacy / no effect" are listed for BigCommerce parity
            | only and are not enforced anywhere yet.
            */

            // Dashboard (Home)
            ['group' => 'dashboard', 'name' => 'dashboard_store_overview', 'label' => 'Store Overview', 'slug' => '/manage/dashboard/store-overview', 'sort_order' => 1],
            ['group' => 'dashboard', 'name' => 'dashboard_store_overview_report', 'label' => 'Store Overview Report', 'slug' => '/manage/dashboard/store-overview-report', 'sort_order' => 2],
            ['group' => 'dashboard', 'name' => 'dashboard_real_time_report', 'label' => 'Real Time Report', 'slug' => '/manage/dashboard/real-time', 'sort_order' => 3],
            ['group' => 'dashboard', 'name' => 'dashboard_insights_report', 'label' => 'Insights Report', 'slug' => '/manage/dashboard/insights', 'sort_order' => 4],
            ['group' => 'dashboard', 'name' => 'dashboard_product_statistics', 'label' => 'Product Statistics', 'slug' => '/manage/dashboard/product-statistics', 'sort_order' => 5],
            ['group' => 'dashboard', 'name' => 'dashboard_order_statistics', 'label' => 'Order Statistics', 'slug' => '/manage/dashboard/order-statistics', 'sort_order' => 6],
            ['group' => 'dashboard', 'name' => 'dashboard_customer_statistics', 'label' => 'Customer Statistics', 'slug' => '/manage/dashboard/customer-statistics', 'sort_order' => 7],
            ['group' => 'dashboard', 'name' => 'dashboard_search_statistics', 'label' => 'Search Statistics', 'slug' => '/manage/dashboard/search-statistics', 'sort_order' => 8],
            ['group' => 'dashboard', 'name' => 'dashboard_abandoned_cart_save_attempts', 'label' => 'Abandoned Cart Save Attempts', 'slug' => '/manage/dashboard/abandoned-cart-save-attempts', 'sort_order' => 9],

            // Orders
            ['group' => 'orders', 'name' => 'edit_orders', 'label' => 'Edit Orders', 'slug' => '/manage/orders/edit', 'sort_order' => 8],
            ['group' => 'orders', 'name' => 'finalize_manual_orders', 'label' => 'Finalize Manual Orders using Manual Payments', 'slug' => '/manage/orders/finalize-manual', 'sort_order' => 9],
            ['group' => 'orders', 'name' => 'capture_funds', 'label' => 'Capture Funds', 'slug' => '/manage/orders/capture-funds', 'sort_order' => 10],
            ['group' => 'orders', 'name' => 'refund_orders', 'label' => 'Refund Orders', 'slug' => '/manage/orders/refund', 'sort_order' => 11],
            ['group' => 'orders', 'name' => 'delete_orders_restorable', 'label' => 'Delete Orders (Restorable)', 'slug' => '/manage/orders/delete-restorable', 'sort_order' => 12], // Legacy / no effect
            ['group' => 'orders', 'name' => 'delete_orders_permanently', 'label' => 'Delete Orders (Permanently)', 'slug' => '/manage/orders/delete-permanently', 'sort_order' => 13],
            ['group' => 'orders', 'name' => 'restore_orders', 'label' => 'Restore Orders', 'slug' => '/manage/orders/restore', 'sort_order' => 14],
            ['group' => 'orders', 'name' => 'order_messages', 'label' => 'Order Messages', 'slug' => '/manage/orders/messages', 'sort_order' => 15],
            ['group' => 'orders', 'name' => 'import_tracking_numbers', 'label' => 'Import Tracking Numbers', 'slug' => '/manage/orders/import-tracking-numbers', 'sort_order' => 16],

            // Products
            ['group' => 'products', 'name' => 'edit_products', 'label' => 'Edit Products', 'slug' => '/manage/products/edit', 'sort_order' => 9],
            ['group' => 'products', 'name' => 'delete_products', 'label' => 'Delete Products', 'slug' => '/manage/products/delete', 'sort_order' => 10],
            ['group' => 'products', 'name' => 'download_digital_products', 'label' => 'Download Digital Products', 'slug' => '/manage/products/digital-downloads', 'sort_order' => 11],
            ['group' => 'products', 'name' => 'product_options', 'label' => 'Product Options', 'slug' => '/manage/products/options', 'sort_order' => 12],
            ['group' => 'products', 'name' => 'view_inventory', 'label' => 'View Inventory', 'slug' => '/manage/products/inventory', 'sort_order' => 13],
            ['group' => 'products', 'name' => 'edit_inventory', 'label' => 'Edit Inventory', 'slug' => '/manage/products/inventory/edit', 'sort_order' => 14],
            ['group' => 'products', 'name' => 'create_categories', 'label' => 'Create Categories', 'slug' => '/manage/products/categories/add', 'sort_order' => 15],
            ['group' => 'products', 'name' => 'edit_categories', 'label' => 'Edit Categories', 'slug' => '/manage/products/categories/edit', 'sort_order' => 16],
            ['group' => 'products', 'name' => 'delete_categories', 'label' => 'Delete Categories', 'slug' => '/manage/products/categories/delete', 'sort_order' => 17],
            ['group' => 'products', 'name' => 'add_brands', 'label' => 'Add Brands', 'slug' => '/manage/products/brands/add', 'sort_order' => 18],
            ['group' => 'products', 'name' => 'edit_brands', 'label' => 'Edit Brands', 'slug' => '/manage/products/brands/edit', 'sort_order' => 19],
            ['group' => 'products', 'name' => 'delete_brands', 'label' => 'Delete Brands', 'slug' => '/manage/products/brands/delete', 'sort_order' => 20],
            ['group' => 'products', 'name' => 'manage_export_templates', 'label' => 'Manage Export Templates', 'slug' => '/manage/products/export-templates', 'sort_order' => 21],
            // Reviews stay in the products group, next to the existing `reviews` permission.
            ['group' => 'products', 'name' => 'edit_reviews', 'label' => 'Edit Reviews', 'slug' => '/manage/products/reviews/edit', 'sort_order' => 22],
            ['group' => 'products', 'name' => 'delete_reviews', 'label' => 'Delete Reviews', 'slug' => '/manage/products/reviews/delete', 'sort_order' => 23],

            // Customers
            ['group' => 'customers', 'name' => 'edit_customers', 'label' => 'Edit Customers', 'slug' => '/manage/customers/edit', 'sort_order' => 6],
            ['group' => 'customers', 'name' => 'delete_customers', 'label' => 'Delete Customers', 'slug' => '/manage/customers/delete', 'sort_order' => 7],
            ['group' => 'customers', 'name' => 'manage_customer_store_credit', 'label' => 'Manage Customer Store Credit', 'slug' => '/manage/customers/store-credit', 'sort_order' => 8],
            ['group' => 'customers', 'name' => 'customer_groups', 'label' => 'Customer Groups', 'slug' => '/manage/customers/groups', 'sort_order' => 9],
            ['group' => 'customers', 'name' => 'manage_customer_privacy_settings', 'label' => 'Manage Customer Privacy Settings', 'slug' => '/manage/customers/privacy-settings', 'sort_order' => 10],

            // Storefront
            ['group' => 'storefront', 'name' => 'create_pages', 'label' => 'Create Pages', 'slug' => '/manage/storefront/web-pages/add', 'sort_order' => 6],
            ['group' => 'storefront', 'name' => 'edit_pages', 'label' => 'Edit Pages', 'slug' => '/manage/storefront/web-pages/edit', 'sort_order' => 7],
            ['group' => 'storefront', 'name' => 'delete_pages', 'label' => 'Delete Pages', 'slug' => '/manage/storefront/web-pages/delete', 'sort_order' => 8],
            ['group' => 'storefront', 'name' => 'manage_banners', 'label' => 'Manage Banners', 'slug' => '/manage/storefront/banners', 'sort_order' => 9],
            ['group' => 'storefront', 'name' => 'image_manager', 'label' => 'Use Image Manager', 'slug' => '/manage/storefront/image-manager', 'sort_order' => 10],
            ['group' => 'storefront', 'name' => 'manage_gift_certificates', 'label' => 'Manage Gift Certificates', 'slug' => '/manage/storefront/gift-certificates', 'sort_order' => 11],
            ['group' => 'storefront', 'name' => 'store_design', 'label' => 'Store Design', 'slug' => '/manage/storefront/design', 'sort_order' => 12],
            ['group' => 'storefront', 'name' => 'design_mode', 'label' => 'Design Mode', 'slug' => '/manage/storefront/design-mode', 'sort_order' => 13],
            ['group' => 'storefront', 'name' => 'google_xml_sitemap', 'label' => 'Google XML Sitemap', 'slug' => '/manage/storefront/google-xml-sitemap', 'sort_order' => 14],
            ['group' => 'storefront', 'name' => 'redirects_301', 'label' => '301 Redirects', 'slug' => '/manage/storefront/301-redirects', 'sort_order' => 15],

            // Marketing
            ['group' => 'marketing', 'name' => 'add_coupons', 'label' => 'Add Coupon Codes', 'slug' => '/manage/marketing/coupon-codes/add', 'sort_order' => 4],
            ['group' => 'marketing', 'name' => 'edit_coupons', 'label' => 'Edit Coupon Codes', 'slug' => '/manage/marketing/coupon-codes/edit', 'sort_order' => 5],
            ['group' => 'marketing', 'name' => 'delete_coupons', 'label' => 'Delete Coupon Codes', 'slug' => '/manage/marketing/coupon-codes/delete', 'sort_order' => 6],
            ['group' => 'marketing', 'name' => 'manage_promotions', 'label' => 'Manage Promotions', 'slug' => '/manage/marketing/promotions', 'sort_order' => 7],
            ['group' => 'marketing', 'name' => 'add_promotions', 'label' => 'Add Promotions', 'slug' => '/manage/marketing/promotions/add', 'sort_order' => 8],
            ['group' => 'marketing', 'name' => 'edit_promotions', 'label' => 'Edit Promotions', 'slug' => '/manage/marketing/promotions/edit', 'sort_order' => 9],
            ['group' => 'marketing', 'name' => 'delete_promotions', 'label' => 'Delete Promotions', 'slug' => '/manage/marketing/promotions/delete', 'sort_order' => 10],
            ['group' => 'marketing', 'name' => 'manage_abandoned_cart_notifications', 'label' => 'Manage Abandoned Cart Notifications', 'slug' => '/manage/marketing/abandoned-cart-notifications', 'sort_order' => 11],
            ['group' => 'marketing', 'name' => 'list_products_on_facebook', 'label' => 'List Products on Facebook', 'slug' => '/manage/marketing/facebook', 'sort_order' => 12],
            ['group' => 'marketing', 'name' => 'export_subscribers', 'label' => 'Export Subscribers', 'slug' => '/manage/marketing/export-subscribers', 'sort_order' => 13], // Legacy / no effect
            ['group' => 'marketing', 'name' => 'list_products_on_ebay', 'label' => 'List Products on eBay', 'slug' => '/manage/marketing/ebay', 'sort_order' => 14], // Legacy / no effect
            ['group' => 'marketing', 'name' => 'google_shopping_feed', 'label' => 'Google Shopping Feed', 'slug' => '/manage/marketing/google-shopping', 'sort_order' => 15], // Legacy / no effect
            ['group' => 'marketing', 'name' => 'manage_shopping_comparison_sites', 'label' => 'Manage Shopping Comparison Sites', 'slug' => '/manage/marketing/shopping-comparison-sites', 'sort_order' => 16], // Legacy / no effect
            ['group' => 'marketing', 'name' => 'carts_report', 'label' => 'Carts Report', 'slug' => '/manage/marketing/carts-report', 'sort_order' => 17], // Legacy / no effect

            // Analytics
            ['group' => 'analytics', 'name' => 'analytics_store_overview', 'label' => 'Store Overview', 'slug' => '/manage/analytics/store-overview', 'sort_order' => 5],
            ['group' => 'analytics', 'name' => 'analytics_store_overview_report', 'label' => 'Store Overview Report', 'slug' => '/manage/analytics/store-overview-report', 'sort_order' => 6],
            ['group' => 'analytics', 'name' => 'marketing_report', 'label' => 'Marketing Report', 'slug' => '/manage/analytics/marketing', 'sort_order' => 7],
            ['group' => 'analytics', 'name' => 'purchase_funnel_report', 'label' => 'Purchase Funnel Report', 'slug' => '/manage/analytics/purchase-funnel', 'sort_order' => 8],
            ['group' => 'analytics', 'name' => 'abandoned_carts_report', 'label' => 'Abandoned Carts Report', 'slug' => '/manage/analytics/abandoned-carts', 'sort_order' => 9],
            ['group' => 'analytics', 'name' => 'product_statistics', 'label' => 'Product Statistics', 'slug' => '/manage/analytics/product-statistics', 'sort_order' => 10],
            ['group' => 'analytics', 'name' => 'order_statistics', 'label' => 'Order Statistics', 'slug' => '/manage/analytics/order-statistics', 'sort_order' => 11],
            ['group' => 'analytics', 'name' => 'customer_statistics', 'label' => 'Customer Statistics', 'slug' => '/manage/analytics/customer-statistics', 'sort_order' => 12],
            ['group' => 'analytics', 'name' => 'search_statistics', 'label' => 'Search Statistics', 'slug' => '/manage/analytics/search-statistics', 'sort_order' => 13],
            ['group' => 'analytics', 'name' => 'abandoned_cart_save_attempts', 'label' => 'Abandoned Cart Save Attempts', 'slug' => '/manage/analytics/abandoned-cart-save-attempts', 'sort_order' => 14],
            ['group' => 'analytics', 'name' => 'manage_web_analytics', 'label' => 'Manage Web Analytics', 'slug' => '/manage/analytics/web-analytics', 'sort_order' => 15],
            ['group' => 'analytics', 'name' => 'manage_data_warehouses', 'label' => 'Manage Data Warehouses', 'slug' => '/manage/analytics/data-warehouses', 'sort_order' => 16],
            ['group' => 'analytics', 'name' => 'manage_customer_data_platforms', 'label' => 'Manage Customer Data Platforms', 'slug' => '/manage/analytics/customer-data-platforms', 'sort_order' => 17],

            // Settings
            ['group' => 'settings', 'name' => 'manage_users', 'label' => 'Manage Users', 'slug' => '/manage/settings/users', 'sort_order' => 3],
            ['group' => 'settings', 'name' => 'add_users', 'label' => 'Add Users', 'slug' => '/manage/settings/users/add', 'sort_order' => 4],
            ['group' => 'settings', 'name' => 'edit_users', 'label' => 'Edit Users', 'slug' => '/manage/settings/users/edit', 'sort_order' => 5],
            ['group' => 'settings', 'name' => 'delete_users', 'label' => 'Delete Users', 'slug' => '/manage/settings/users/delete', 'sort_order' => 6],
            ['group' => 'settings', 'name' => 'manage_payments', 'label' => 'Manage Payments', 'slug' => '/manage/settings/payments', 'sort_order' => 7],
            ['group' => 'settings', 'name' => 'manage_shipping', 'label' => 'Manage Shipping', 'slug' => '/manage/settings/shipping', 'sort_order' => 8],
            ['group' => 'settings', 'name' => 'manage_tax_settings', 'label' => 'Manage Tax Settings', 'slug' => '/manage/settings/tax', 'sort_order' => 9],
            ['group' => 'settings', 'name' => 'manage_order_settings', 'label' => 'Manage Order Settings', 'slug' => '/manage/settings/orders', 'sort_order' => 10],
            ['group' => 'settings', 'name' => 'manage_form_fields', 'label' => 'Manage Form Fields', 'slug' => '/manage/settings/form-fields', 'sort_order' => 11],
            ['group' => 'settings', 'name' => 'add_form_fields', 'label' => 'Add Form Fields', 'slug' => '/manage/settings/form-fields/add', 'sort_order' => 12],
            ['group' => 'settings', 'name' => 'edit_form_fields', 'label' => 'Edit Form Fields', 'slug' => '/manage/settings/form-fields/edit', 'sort_order' => 13],
            ['group' => 'settings', 'name' => 'delete_form_fields', 'label' => 'Delete Form Fields', 'slug' => '/manage/settings/form-fields/delete', 'sort_order' => 14],
            ['group' => 'settings', 'name' => 'manage_abandoned_cart_settings', 'label' => 'Manage Abandoned Cart Settings', 'slug' => '/manage/settings/abandoned-cart', 'sort_order' => 15],
            ['group' => 'settings', 'name' => 'manage_cart_settings', 'label' => 'Manage Cart Settings', 'slug' => '/manage/settings/cart', 'sort_order' => 16],
            ['group' => 'settings', 'name' => 'customize_order_statuses', 'label' => 'Customize Order Statuses', 'slug' => '/manage/settings/order-statuses', 'sort_order' => 17],
            ['group' => 'settings', 'name' => 'store_maintenance', 'label' => 'Take Store Down for Maintenance', 'slug' => '/manage/settings/maintenance', 'sort_order' => 18],
            ['group' => 'settings', 'name' => 'manage_dns_records', 'label' => 'Manage DNS Records', 'slug' => '/manage/settings/dns', 'sort_order' => 19],
            ['group' => 'settings', 'name' => 'view_locations', 'label' => 'View Locations', 'slug' => '/manage/settings/locations', 'sort_order' => 20],
            ['group' => 'settings', 'name' => 'create_locations', 'label' => 'Create Locations', 'slug' => '/manage/settings/locations/add', 'sort_order' => 21],
            ['group' => 'settings', 'name' => 'edit_locations', 'label' => 'Edit Locations', 'slug' => '/manage/settings/locations/edit', 'sort_order' => 22],
            ['group' => 'settings', 'name' => 'delete_locations', 'label' => 'Delete Locations', 'slug' => '/manage/settings/locations/delete', 'sort_order' => 23],
            ['group' => 'settings', 'name' => 'manage_pickup_methods', 'label' => 'Manage Pickup Methods', 'slug' => '/manage/settings/pickup-methods', 'sort_order' => 24],
            ['group' => 'settings', 'name' => 'manage_price_lists', 'label' => 'Manage Price Lists', 'slug' => '/manage/settings/price-lists', 'sort_order' => 25],
            ['group' => 'settings', 'name' => 'manage_privacy_settings', 'label' => 'Manage Customer Privacy Settings', 'slug' => '/manage/settings/privacy', 'sort_order' => 26],

            // Apps / Integrations / API (high-risk)
            ['group' => 'apps', 'name' => 'list_api_accounts', 'label' => 'List store-level API Accounts', 'slug' => '/manage/apps/api-accounts', 'sort_order' => 1],
            ['group' => 'apps', 'name' => 'delete_api_accounts', 'label' => 'Delete store-level API Accounts', 'slug' => '/manage/apps/api-accounts/delete', 'sort_order' => 2],
            ['group' => 'apps', 'name' => 'launch_applications', 'label' => 'Launch applications', 'slug' => '/manage/apps/launch', 'sort_order' => 3],
            ['group' => 'apps', 'name' => 'install_applications', 'label' => 'Install applications', 'slug' => '/manage/apps/install', 'sort_order' => 4],
            ['group' => 'apps', 'name' => 'uninstall_applications', 'label' => 'Uninstall applications', 'slug' => '/manage/apps/uninstall', 'sort_order' => 5],
            ['group' => 'apps', 'name' => 'read_webhooks', 'label' => 'Read Webhooks', 'slug' => '/manage/apps/webhooks', 'sort_order' => 6],

            // AI / MCP Settings (early access)
            ['group' => 'ai', 'name' => 'view_ai_settings', 'label' => 'View AI Settings', 'slug' => '/manage/ai/settings', 'sort_order' => 1],
            ['group' => 'ai', 'name' => 'update_ai_settings', 'label' => 'Update AI Settings', 'slug' => '/manage/ai/settings/edit', 'sort_order' => 2],
            ['group' => 'ai', 'name' => 'view_ai_mcp_scope_grants', 'label' => 'View AI MCP Scopes Grants', 'slug' => '/manage/ai/mcp-scope-grants', 'sort_order' => 3],
            ['group' => 'ai', 'name' => 'manage_ai_mcp_scope_grants', 'label' => 'Create AI MCP Scopes Grants', 'slug' => '/manage/ai/mcp-scope-grants/manage', 'sort_order' => 4],
        ];

        foreach ($permissions as $perm) {
            Permission::updateOrCreate(
                ['name' => $perm['name']],
                $perm
            );
        }
    }
}
