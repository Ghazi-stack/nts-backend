<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use App\Models\Permission;

/**
 * Seeds the staff permission catalogue into the CENTRAL database.
 *
 * App\Models\Permission uses the `central` connection, so every row below is
 * written to the central `permissions` table, never to a tenant database.
 * Per-store assignments live in central `user_permissions` (user_id, permission_id, store_id).
 *
 * Safe to re-run: rows are upserted by `name`. Assignments of kept permissions
 * are not touched. Every store owner is given any permission they are missing
 * for the stores they own, except Permission::NOT_FOR_OWNER, which is removed
 * from owners.
 *
 * Run: php artisan db:seed --class=PermissionSeeder
 *
 * Conventions:
 * - Only the permissions on the BigCommerce role screen are kept: 124 in total.
 * - `label` is the BigCommerce permission name.
 * - `name` is the key checked by route middleware (permission:<name>). Existing
 *   names are API contracts: never rename them.
 * - Groups follow the BigCommerce role screen: sales_staff (Sales Staff
 *   Permissions), sales_manager (Sales Manager Permissions) and system_admin
 *   (System Admin Permissions), in the same order as that screen.
 * - Permissions that are not on that screen are listed in $removed and are
 *   deleted from the central database, together with their user assignments.
 * - "Legacy / no effect" entries exist for BigCommerce parity only and are not
 *   enforced anywhere yet.
 * - Lines marked "[Removed 2026-12-09]" are commented out per the
 *   "Admin Permissions to Remove" document (Dec 9, 2026): 59 here, plus the
 *   3 stray DB rows banners/logs/redirects. They are NOT in $removed, so the
 *   seeder does not delete their existing DB rows or user assignments; they
 *   are only hidden from GET /dashboard/permissions
 *   (Permission::HIDDEN_FROM_LIST). 61 permissions remain active.
 * - manage_order_settings and manage_abandoned_cart_settings were restored
 *   (system_admin) on 2026-12-09 at the team's request; delete_orders_restorable
 *   and delete_orders_permanently (sales_manager) on 2026-12-12;
 *   analytics_store_overview_report (sales_manager) on 2026-12-14.
 * - Lines marked "[Removed 2026-12-11]" (blog "Manage News", google_xml_sitemap,
 *   analytics_store_overview, customers "Customers Report")
 *   are hidden the same way and are not given to store owners
 *   (Permission::NOT_FOR_OWNER); the seeder removes them from owners.
 */
class PermissionSeeder extends Seeder
{
    public function run(): void
    {
        $permissions = [
            // Sales Staff Permissions
            ['group' => 'sales_staff', 'name' => 'all_orders', 'label' => 'Manage Orders', 'slug' => '/manage/orders', 'sort_order' => 1],
            ['group' => 'sales_staff', 'name' => 'edit_orders', 'label' => 'Edit Orders', 'slug' => '/manage/orders/edit', 'sort_order' => 2],
            ['group' => 'sales_staff', 'name' => 'add_order', 'label' => 'Add Orders', 'slug' => '/manage/orders/add', 'sort_order' => 3],
            ['group' => 'sales_staff', 'name' => 'finalize_manual_orders', 'label' => 'Finalize Manual Orders using Manual Payments', 'slug' => '/manage/orders/finalize-manual', 'sort_order' => 4],
            ['group' => 'sales_staff', 'name' => 'return_request', 'label' => 'Manage Returns', 'slug' => '/manage/orders/returns', 'sort_order' => 5],
            ['group' => 'sales_staff', 'name' => 'capture_funds', 'label' => 'Capture Funds', 'slug' => '/manage/orders/capture-funds', 'sort_order' => 6],
            ['group' => 'sales_staff', 'name' => 'refund_orders', 'label' => 'Refund Orders', 'slug' => '/manage/orders/refund', 'sort_order' => 7],
            ['group' => 'sales_staff', 'name' => 'all_customers', 'label' => 'Manage Customers', 'slug' => '/manage/customers', 'sort_order' => 8],
            ['group' => 'sales_staff', 'name' => 'edit_customers', 'label' => 'Edit Customers', 'slug' => '/manage/customers/edit', 'sort_order' => 9],
            ['group' => 'sales_staff', 'name' => 'reviews', 'label' => 'Manage Reviews', 'slug' => '/manage/products/reviews', 'sort_order' => 10],
            ['group' => 'sales_staff', 'name' => 'edit_reviews', 'label' => 'Edit Reviews', 'slug' => '/manage/products/reviews/edit', 'sort_order' => 11],
            ['group' => 'sales_staff', 'name' => 'delete_reviews', 'label' => 'Delete Reviews', 'slug' => '/manage/products/reviews/delete', 'sort_order' => 12],
            // [Removed 2026-12-09] ['group' => 'sales_staff', 'name' => 'approve_reviews', 'label' => 'Approve Selected', 'slug' => '/manage/products/reviews/approve', 'sort_order' => 13],
            ['group' => 'sales_staff', 'name' => 'coupon_codes', 'label' => 'Manage Legacy Coupons', 'slug' => '/manage/marketing/coupon-codes', 'sort_order' => 14],
            ['group' => 'sales_staff', 'name' => 'edit_coupons', 'label' => 'Edit Legacy Coupons', 'slug' => '/manage/marketing/coupon-codes/edit', 'sort_order' => 15],
            ['group' => 'sales_staff', 'name' => 'add_coupons', 'label' => 'Add Legacy Coupons', 'slug' => '/manage/marketing/coupon-codes/add', 'sort_order' => 16],
            ['group' => 'sales_staff', 'name' => 'delete_coupons', 'label' => 'Delete Legacy Coupons', 'slug' => '/manage/marketing/coupon-codes/delete', 'sort_order' => 17],
            // [Removed 2026-12-09] ['group' => 'sales_staff', 'name' => 'manage_promotions', 'label' => 'Manage Promotions', 'slug' => '/manage/marketing/promotions', 'sort_order' => 18],
            // [Removed 2026-12-09] ['group' => 'sales_staff', 'name' => 'edit_promotions', 'label' => 'Edit Promotions', 'slug' => '/manage/marketing/promotions/edit', 'sort_order' => 19],
            // [Removed 2026-12-09] ['group' => 'sales_staff', 'name' => 'add_promotions', 'label' => 'Add Promotions', 'slug' => '/manage/marketing/promotions/add', 'sort_order' => 20],
            // [Removed 2026-12-09] ['group' => 'sales_staff', 'name' => 'delete_promotions', 'label' => 'Delete Promotions', 'slug' => '/manage/marketing/promotions/delete', 'sort_order' => 21],
            // [Removed 2026-12-09] ['group' => 'sales_staff', 'name' => 'read_channels', 'label' => 'Read Channels', 'slug' => '/manage/channels', 'sort_order' => 22],
            ['group' => 'sales_staff', 'name' => 'web_pages', 'label' => 'Manage Pages', 'slug' => '/manage/storefront/web-pages', 'sort_order' => 23],
            ['group' => 'sales_staff', 'name' => 'create_pages', 'label' => 'Create Pages', 'slug' => '/manage/storefront/web-pages/add', 'sort_order' => 24],
            ['group' => 'sales_staff', 'name' => 'edit_pages', 'label' => 'Edit Pages', 'slug' => '/manage/storefront/web-pages/edit', 'sort_order' => 25],
            ['group' => 'sales_staff', 'name' => 'delete_pages', 'label' => 'Delete Pages', 'slug' => '/manage/storefront/web-pages/delete', 'sort_order' => 26],
            ['group' => 'sales_staff', 'name' => 'manage_banners', 'label' => 'Manage Banners', 'slug' => '/manage/storefront/banners', 'sort_order' => 27],
            // [Removed 2026-12-09] ['group' => 'sales_staff', 'name' => 'manage_gift_certificates', 'label' => 'Manage Gift Certificates', 'slug' => '/manage/storefront/gift-certificates', 'sort_order' => 28],
            // [Removed 2026-12-09] ['group' => 'sales_staff', 'name' => 'image_manager', 'label' => 'Use Image Manager', 'slug' => '/manage/storefront/image-manager', 'sort_order' => 29],
            // [Removed 2026-12-09] ['group' => 'sales_staff', 'name' => 'view_locations', 'label' => 'View Locations', 'slug' => '/manage/settings/locations', 'sort_order' => 30],

            // Sales Manager Permissions
            ['group' => 'sales_manager', 'name' => 'all_products', 'label' => 'Manage Products', 'slug' => '/manage/products', 'sort_order' => 1],
            ['group' => 'sales_manager', 'name' => 'add_product', 'label' => 'Create Products', 'slug' => '/manage/products/add', 'sort_order' => 2],
            ['group' => 'sales_manager', 'name' => 'edit_products', 'label' => 'Edit Products', 'slug' => '/manage/products/edit', 'sort_order' => 3],
            ['group' => 'sales_manager', 'name' => 'delete_products', 'label' => 'Delete Products', 'slug' => '/manage/products/delete', 'sort_order' => 4],
            // [Removed 2026-12-09] ['group' => 'sales_manager', 'name' => 'download_digital_products', 'label' => 'Download Digital Products', 'slug' => '/manage/products/digital-downloads', 'sort_order' => 5],
            ['group' => 'sales_manager', 'name' => 'export_products', 'label' => 'Export Catalog Entities', 'slug' => '/manage/products/export', 'sort_order' => 6],
            // [Removed 2026-12-09] ['group' => 'sales_manager', 'name' => 'product_options', 'label' => 'Product Options', 'slug' => '/manage/products/options', 'sort_order' => 7],
            ['group' => 'sales_manager', 'name' => 'categories', 'label' => 'Manage Categories', 'slug' => '/manage/products/categories', 'sort_order' => 8],
            ['group' => 'sales_manager', 'name' => 'create_categories', 'label' => 'Create Categories', 'slug' => '/manage/products/categories/add', 'sort_order' => 9],
            ['group' => 'sales_manager', 'name' => 'edit_categories', 'label' => 'Edit Categories', 'slug' => '/manage/products/categories/edit', 'sort_order' => 10],
            ['group' => 'sales_manager', 'name' => 'delete_categories', 'label' => 'Delete Categories', 'slug' => '/manage/products/categories/delete', 'sort_order' => 11],
            ['group' => 'sales_manager', 'name' => 'export_orders', 'label' => 'Export Orders', 'slug' => '/manage/orders/export', 'sort_order' => 12],
            ['group' => 'sales_manager', 'name' => 'delete_orders_restorable', 'label' => 'Delete Orders (Restorable)', 'slug' => '/manage/orders/delete-restorable', 'sort_order' => 13], // Legacy / no effect
            ['group' => 'sales_manager', 'name' => 'delete_orders_permanently', 'label' => 'Delete Orders (Permanently)', 'slug' => '/manage/orders/delete-permanently', 'sort_order' => 14],
            // [Removed 2026-12-09] ['group' => 'sales_manager', 'name' => 'restore_orders', 'label' => 'Restore Orders', 'slug' => '/manage/orders/restore', 'sort_order' => 15],
            ['group' => 'sales_manager', 'name' => 'order_messages', 'label' => 'Order Messages', 'slug' => '/manage/orders/messages', 'sort_order' => 16],
            ['group' => 'sales_manager', 'name' => 'add_customer', 'label' => 'Add a Customer', 'slug' => '/manage/customers/add', 'sort_order' => 17],
            ['group' => 'sales_manager', 'name' => 'delete_customers', 'label' => 'Delete Customers', 'slug' => '/manage/customers/delete', 'sort_order' => 18],
            // [Removed 2026-12-09] ['group' => 'sales_manager', 'name' => 'manage_customer_store_credit', 'label' => 'Manage Customer Store Credit', 'slug' => '/manage/customers/store-credit', 'sort_order' => 19],
            ['group' => 'sales_manager', 'name' => 'export_customers', 'label' => 'Export Customers', 'slug' => '/manage/customers/export', 'sort_order' => 20],
            // [Removed 2026-12-11] ['group' => 'sales_manager', 'name' => 'blog', 'label' => 'Manage News', 'slug' => '/manage/storefront/blog', 'sort_order' => 21],
            // [Removed 2026-12-09] ['group' => 'sales_manager', 'name' => 'google_shopping_feed', 'label' => 'Google Shopping Feed', 'slug' => '/manage/marketing/google-shopping', 'sort_order' => 22], // Legacy / no effect
            // [Removed 2026-12-11] ['group' => 'sales_manager', 'name' => 'google_xml_sitemap', 'label' => 'Google XML Sitemap', 'slug' => '/manage/storefront/google-xml-sitemap', 'sort_order' => 23],
            ['group' => 'sales_manager', 'name' => 'brands', 'label' => 'Manage Brands', 'slug' => '/manage/products/brands', 'sort_order' => 24],
            ['group' => 'sales_manager', 'name' => 'add_brands', 'label' => 'Add Brands', 'slug' => '/manage/products/brands/add', 'sort_order' => 25],
            ['group' => 'sales_manager', 'name' => 'edit_brands', 'label' => 'Edit Brands', 'slug' => '/manage/products/brands/edit', 'sort_order' => 26],
            ['group' => 'sales_manager', 'name' => 'delete_brands', 'label' => 'Delete Brands', 'slug' => '/manage/products/brands/delete', 'sort_order' => 27],
            ['group' => 'sales_manager', 'name' => 'export_subscribers', 'label' => 'Export Subscribers', 'slug' => '/manage/marketing/export-subscribers', 'sort_order' => 28], // GET /subscribers/export
            // [Removed 2026-12-11] ['group' => 'sales_manager', 'name' => 'analytics_store_overview', 'label' => 'Analytics Store Overview', 'slug' => '/manage/analytics/store-overview', 'sort_order' => 29],
            // [Removed 2026-12-09] ['group' => 'sales_manager', 'name' => 'product_statistics', 'label' => 'Product Statistics', 'slug' => '/manage/analytics/product-statistics', 'sort_order' => 30],
            // [Removed 2026-12-09] ['group' => 'sales_manager', 'name' => 'order_statistics', 'label' => 'Order Statistics', 'slug' => '/manage/analytics/order-statistics', 'sort_order' => 31],
            // [Removed 2026-12-09] ['group' => 'sales_manager', 'name' => 'customer_statistics', 'label' => 'Customer Statistics', 'slug' => '/manage/analytics/customer-statistics', 'sort_order' => 32],
            // [Removed 2026-12-09] ['group' => 'sales_manager', 'name' => 'search_statistics', 'label' => 'Search Statistics', 'slug' => '/manage/analytics/search-statistics', 'sort_order' => 33],
            // [Removed 2026-12-09] ['group' => 'sales_manager', 'name' => 'manage_export_templates', 'label' => 'Manage Export Templates', 'slug' => '/manage/products/export-templates', 'sort_order' => 34],
            // [Removed 2026-12-09] ['group' => 'sales_manager', 'name' => 'list_products_on_ebay', 'label' => 'List Products on eBay', 'slug' => '/manage/marketing/ebay', 'sort_order' => 35], // Legacy / no effect
            ['group' => 'sales_manager', 'name' => 'email_marketing', 'label' => 'Manage Email Marketing Settings', 'slug' => '/manage/marketing/email-marketing', 'sort_order' => 36],
            // [Removed 2026-12-09] ['group' => 'sales_manager', 'name' => 'list_products_on_facebook', 'label' => 'List Products on Facebook', 'slug' => '/manage/marketing/facebook', 'sort_order' => 37],
            // [Removed 2026-12-09] ['group' => 'sales_manager', 'name' => 'manage_shopping_comparison_sites', 'label' => 'Manage Shopping Comparison Sites', 'slug' => '/manage/marketing/shopping-comparison-sites', 'sort_order' => 38], // Legacy / no effect
            ['group' => 'sales_manager', 'name' => 'view_inventory', 'label' => 'View Inventory', 'slug' => '/manage/products/inventory', 'sort_order' => 39],
            ['group' => 'sales_manager', 'name' => 'edit_inventory', 'label' => 'Edit Inventory', 'slug' => '/manage/products/inventory/edit', 'sort_order' => 40],
            // [Removed 2026-12-09] ['group' => 'sales_manager', 'name' => 'manage_price_lists', 'label' => 'Manage Price Lists', 'slug' => '/manage/settings/price-lists', 'sort_order' => 41],
            ['group' => 'sales_manager', 'name' => 'analytics_store_overview_report', 'label' => 'Analytics Store Overview Report', 'slug' => '/manage/analytics/store-overview-report', 'sort_order' => 42],
            // [Removed 2026-12-09] ['group' => 'sales_manager', 'name' => 'real_time', 'label' => 'Real Time Report', 'slug' => '/manage/analytics/real-time', 'sort_order' => 43],
            // [Removed 2026-12-09] ['group' => 'sales_manager', 'name' => 'merchandising', 'label' => 'Merchandising Report', 'slug' => '/manage/analytics/merchandising', 'sort_order' => 44],
            // [Removed 2026-12-09] ['group' => 'sales_manager', 'name' => 'marketing_report', 'label' => 'Marketing Report', 'slug' => '/manage/analytics/marketing', 'sort_order' => 45],
            // [Removed 2026-12-09] ['group' => 'sales_manager', 'name' => 'orders', 'label' => 'Orders Report', 'slug' => '/manage/analytics/orders', 'sort_order' => 46],
            // [Removed 2026-12-11] ['group' => 'sales_manager', 'name' => 'customers', 'label' => 'Customers Report', 'slug' => '/manage/analytics/customers', 'sort_order' => 47],
            // [Removed 2026-12-09] ['group' => 'sales_manager', 'name' => 'purchase_funnel_report', 'label' => 'Purchase Funnel Report', 'slug' => '/manage/analytics/purchase-funnel', 'sort_order' => 48],
            // [Removed 2026-12-09] ['group' => 'sales_manager', 'name' => 'abandoned_carts_report', 'label' => 'Abandoned Carts Report', 'slug' => '/manage/analytics/abandoned-carts', 'sort_order' => 49],
            // [Removed 2026-12-09] ['group' => 'sales_manager', 'name' => 'dashboard_insights_report', 'label' => 'Insights Report', 'slug' => '/manage/dashboard/insights', 'sort_order' => 50],
            // [Removed 2026-12-09] ['group' => 'sales_manager', 'name' => 'carts_report', 'label' => 'Carts Report', 'slug' => '/manage/marketing/carts-report', 'sort_order' => 51], // Legacy / no effect
            // [Removed 2026-12-09] ['group' => 'sales_manager', 'name' => 'read_translations', 'label' => 'Read Translations', 'slug' => '/manage/translations', 'sort_order' => 52],
            // [Removed 2026-12-09] ['group' => 'sales_manager', 'name' => 'edit_translations', 'label' => 'Edit Translations', 'slug' => '/manage/translations/edit', 'sort_order' => 53],
            // [Removed 2026-12-09] ['group' => 'sales_manager', 'name' => 'delete_translations', 'label' => 'Delete Translations', 'slug' => '/manage/translations/delete', 'sort_order' => 54],

            // System Admin Permissions
            ['group' => 'system_admin', 'name' => 'manage_users', 'label' => 'Manage Users', 'slug' => '/manage/settings/users', 'sort_order' => 1],
            ['group' => 'system_admin', 'name' => 'add_users', 'label' => 'Add Users', 'slug' => '/manage/settings/users/add', 'sort_order' => 2],
            ['group' => 'system_admin', 'name' => 'edit_users', 'label' => 'Edit Users', 'slug' => '/manage/settings/users/edit', 'sort_order' => 3],
            ['group' => 'system_admin', 'name' => 'delete_users', 'label' => 'Delete Users', 'slug' => '/manage/settings/users/delete', 'sort_order' => 4],
            // [Removed 2026-12-09] ['group' => 'system_admin', 'name' => 'manage_form_fields', 'label' => 'Manage Form Fields', 'slug' => '/manage/settings/form-fields', 'sort_order' => 5],
            // [Removed 2026-12-09] ['group' => 'system_admin', 'name' => 'add_form_fields', 'label' => 'Add Form Fields', 'slug' => '/manage/settings/form-fields/add', 'sort_order' => 6],
            // [Removed 2026-12-09] ['group' => 'system_admin', 'name' => 'edit_form_fields', 'label' => 'Edit Form Fields', 'slug' => '/manage/settings/form-fields/edit', 'sort_order' => 7],
            // [Removed 2026-12-09] ['group' => 'system_admin', 'name' => 'delete_form_fields', 'label' => 'Delete Form Fields', 'slug' => '/manage/settings/form-fields/delete', 'sort_order' => 8],
            ['group' => 'system_admin', 'name' => 'settings', 'label' => 'Manage Settings', 'slug' => '/manage/settings', 'sort_order' => 9],
            ['group' => 'system_admin', 'name' => 'manage_payments', 'label' => 'Manage Payments', 'slug' => '/manage/settings/payments', 'sort_order' => 10],
            ['group' => 'system_admin', 'name' => 'manage_shipping', 'label' => 'Manage Shipping', 'slug' => '/manage/settings/shipping', 'sort_order' => 11],
            // [Removed 2026-12-09] ['group' => 'system_admin', 'name' => 'manage_tax_settings', 'label' => 'Manage Tax Settings', 'slug' => '/manage/settings/tax', 'sort_order' => 12],
            ['group' => 'system_admin', 'name' => 'manage_order_settings', 'label' => 'Manage Order Settings', 'slug' => '/manage/settings/orders', 'sort_order' => 13],
            // [Removed 2026-12-09] ['group' => 'system_admin', 'name' => 'manage_privacy_settings', 'label' => 'Manage Customer Privacy Settings', 'slug' => '/manage/settings/privacy', 'sort_order' => 14],
            ['group' => 'system_admin', 'name' => 'manage_abandoned_cart_settings', 'label' => 'Manage Abandoned Cart Settings', 'slug' => '/manage/settings/abandoned-cart', 'sort_order' => 15],
            // [Removed 2026-12-09] ['group' => 'system_admin', 'name' => 'manage_cart_settings', 'label' => 'Manage Cart Settings', 'slug' => '/manage/settings/cart', 'sort_order' => 16],
            ['group' => 'system_admin', 'name' => 'import_products', 'label' => 'Import Catalog Entities', 'slug' => '/manage/products/import', 'sort_order' => 17],
            ['group' => 'system_admin', 'name' => 'import_customers', 'label' => 'Import Customers', 'slug' => '/manage/customers/import', 'sort_order' => 18],
            // [Removed 2026-12-09] ['group' => 'system_admin', 'name' => 'import_tracking_numbers', 'label' => 'Import Tracking Numbers', 'slug' => '/manage/orders/import-tracking-numbers', 'sort_order' => 19],
            ['group' => 'system_admin', 'name' => 'store_design', 'label' => 'Store Design', 'slug' => '/manage/storefront/design', 'sort_order' => 20],
            // [Removed 2026-12-09] ['group' => 'system_admin', 'name' => 'design_mode', 'label' => 'Design Mode', 'slug' => '/manage/storefront/design-mode', 'sort_order' => 21],
            ['group' => 'system_admin', 'name' => 'store_log', 'label' => 'Store Logs', 'slug' => '/manage/settings/store-log', 'sort_order' => 22],
            // [Removed 2026-12-09] ['group' => 'system_admin', 'name' => 'customer_groups', 'label' => 'Customer Groups', 'slug' => '/manage/customers/groups', 'sort_order' => 23],
            // [Removed 2026-12-09] ['group' => 'system_admin', 'name' => 'view_storefront_during_maintenance', 'label' => 'View Storefront During Maintenance', 'slug' => '/manage/settings/maintenance/view-storefront', 'sort_order' => 24],
            ['group' => 'system_admin', 'name' => 'redirects_301', 'label' => '301 Redirects', 'slug' => '/manage/storefront/301-redirects', 'sort_order' => 25],
            // [Removed 2026-12-09] ['group' => 'system_admin', 'name' => 'manage_dns_records', 'label' => 'Manage DNS Records', 'slug' => '/manage/settings/dns', 'sort_order' => 26],
            // [Removed 2026-12-09] ['group' => 'system_admin', 'name' => 'customize_order_statuses', 'label' => 'Customize Order Statuses', 'slug' => '/manage/settings/order-statuses', 'sort_order' => 27],
            // [Removed 2026-12-09] ['group' => 'system_admin', 'name' => 'manage_web_analytics', 'label' => 'Manage Web Analytics', 'slug' => '/manage/analytics/web-analytics', 'sort_order' => 28],
            // [Removed 2026-12-09] ['group' => 'system_admin', 'name' => 'manage_data_warehouses', 'label' => 'Manage Data Warehouses', 'slug' => '/manage/analytics/data-warehouses', 'sort_order' => 29],
            // [Removed 2026-12-09] ['group' => 'system_admin', 'name' => 'manage_customer_data_platforms', 'label' => 'Manage Customer Data Platforms', 'slug' => '/manage/analytics/customer-data-platforms', 'sort_order' => 30],
            // [Removed 2026-12-09] ['group' => 'system_admin', 'name' => 'create_locations', 'label' => 'Create Locations', 'slug' => '/manage/settings/locations/add', 'sort_order' => 31],
            // [Removed 2026-12-09] ['group' => 'system_admin', 'name' => 'edit_locations', 'label' => 'Edit Locations', 'slug' => '/manage/settings/locations/edit', 'sort_order' => 32],
            // [Removed 2026-12-09] ['group' => 'system_admin', 'name' => 'delete_locations', 'label' => 'Delete Locations', 'slug' => '/manage/settings/locations/delete', 'sort_order' => 33],
            // [Removed 2026-12-09] ['group' => 'system_admin', 'name' => 'manage_pickup_methods', 'label' => 'Manage Pickup Methods', 'slug' => '/manage/settings/pickup-methods', 'sort_order' => 34],
            // [Removed 2026-12-09] ['group' => 'system_admin', 'name' => 'read_webhooks', 'label' => 'Read Webhooks', 'slug' => '/manage/apps/webhooks', 'sort_order' => 35],
            ['group' => 'system_admin', 'name' => 'script_manager', 'label' => 'Use Script Manager', 'slug' => '/manage/storefront/script-manager', 'sort_order' => 36],
            // [Removed 2026-12-09] ['group' => 'system_admin', 'name' => 'update_ai_settings', 'label' => 'Update AI Settings', 'slug' => '/manage/ai/settings/edit', 'sort_order' => 37],
            // [Removed 2026-12-09] ['group' => 'system_admin', 'name' => 'view_ai_settings', 'label' => 'View AI Settings', 'slug' => '/manage/ai/settings', 'sort_order' => 38],
            // [Removed 2026-12-09] ['group' => 'system_admin', 'name' => 'view_ai_mcp_scope_grants', 'label' => 'View AI MCP Scopes Grants', 'slug' => '/manage/ai/mcp-scope-grants', 'sort_order' => 39],
            // [Removed 2026-12-09] ['group' => 'system_admin', 'name' => 'manage_ai_mcp_scope_grants', 'label' => 'Create AI MCP Scopes Grants', 'slug' => '/manage/ai/mcp-scope-grants/manage', 'sort_order' => 40],
        ];

        // Not on the BigCommerce role screen: removed from the catalogue.
        // Routes that used search_products, shipments, logo or
        // home_page_carousel now check the BigCommerce permission instead.
        $removed = [
            'search_orders', 'draft_orders', 'shipments', 'search_customers',
            'search_products', 'logo', 'home_page_carousel', 'transactional_emails',
            'manage_abandoned_cart_notifications', 'abandoned_cart_save_attempts',
            'dashboard_store_overview', 'dashboard_store_overview_report',
            'dashboard_real_time_report', 'dashboard_product_statistics',
            'dashboard_order_statistics', 'dashboard_customer_statistics',
            'dashboard_search_statistics', 'dashboard_abandoned_cart_save_attempts',
            'store_maintenance', 'list_api_accounts', 'delete_api_accounts',
            'launch_applications', 'install_applications', 'uninstall_applications',
            'manage_customer_privacy_settings', 'settings_read_webhooks',
        ];

        $this->assertUnique($permissions);

        if ($overlap = array_intersect($removed, array_column($permissions, 'name'))) {
            throw new \RuntimeException('PermissionSeeder: listed as both kept and removed: ' . implode(', ', $overlap));
        }

        DB::connection('central')->transaction(function () use ($permissions, $removed) {
            foreach ($permissions as $perm) {
                Permission::updateOrCreate(
                    ['name' => $perm['name']],
                    $perm
                );
            }

            // Delete assignments explicitly: older central tables may lack
            // the cascading foreign key.
            $removedIds = Permission::whereIn('name', $removed)->pluck('id');

            if ($removedIds->isNotEmpty()) {
                DB::connection('central')->table('user_permissions')
                    ->whereIn('permission_id', $removedIds)
                    ->delete();

                Permission::whereIn('id', $removedIds)->delete();
            }

            $this->grantAllToStoreOwners();
        });
    }

    /**
     * BigCommerce: the store owner has every permission. New owners get every
     * permission at registration; this gives existing owners any they are
     * missing for each store they own, and removes Permission::NOT_FOR_OWNER
     * from them. No other row is removed.
     */
    private function grantAllToStoreOwners(): void
    {
        $central = DB::connection('central');

        if (!$central->getSchemaBuilder()->hasTable('stores')) {
            return;
        }

        $allIds = Permission::ownerIds();

        // Permissions owners must not have (Permission::NOT_FOR_OWNER).
        $notForOwnerIds = Permission::whereIn('name', Permission::NOT_FOR_OWNER)->pluck('id')->all();

        $stores = $central->table('stores')
            ->whereNotNull('user_id')
            ->get(['id', 'user_id']);

        foreach ($stores as $store) {
            if ($notForOwnerIds) {
                $central->table('user_permissions')
                    ->where('user_id', $store->user_id)
                    ->where('store_id', $store->id)
                    ->whereIn('permission_id', $notForOwnerIds)
                    ->delete();
            }

            $existing = $central->table('user_permissions')
                ->where('user_id', $store->user_id)
                ->where('store_id', $store->id)
                ->pluck('permission_id')
                ->map(fn ($id) => (int) $id)
                ->all();

            $rows = [];
            foreach (array_diff($allIds, $existing) as $permissionId) {
                $rows[] = [
                    'user_id'       => $store->user_id,
                    'permission_id' => $permissionId,
                    'store_id'      => $store->id,
                    'created_at'    => now(),
                    'updated_at'    => now(),
                ];
            }

            if ($rows) {
                $central->table('user_permissions')->insert($rows);
            }
        }
    }

    /**
     * Permission names must be unique (they are the keys checked by
     * permission:<name>), and slugs are unique in the central table.
     * Stops before writing anything if either rule would be broken.
     */
    private function assertUnique(array $permissions): void
    {
        foreach (['name', 'slug'] as $field) {
            $values = array_column($permissions, $field);
            $duplicates = array_keys(array_filter(array_count_values($values), fn ($n) => $n > 1));

            if ($duplicates) {
                throw new \RuntimeException(
                    "PermissionSeeder: duplicate {$field}: " . implode(', ', $duplicates)
                );
            }
        }

        // A slug already used in the database by a different name would make
        // the insert fail halfway through, so check all of them first.
        $bySlug = array_column($permissions, 'name', 'slug');

        $conflicts = Permission::whereIn('slug', array_keys($bySlug))
            ->get(['name', 'slug'])
            ->filter(fn ($row) => $bySlug[$row->slug] !== $row->name)
            ->map(fn ($row) => "{$row->slug} (DB name: {$row->name}, seeder name: {$bySlug[$row->slug]})")
            ->values()
            ->all();

        if ($conflicts) {
            throw new \RuntimeException(
                'PermissionSeeder: slug already used by another permission: ' . implode('; ', $conflicts)
            );
        }
    }
}
