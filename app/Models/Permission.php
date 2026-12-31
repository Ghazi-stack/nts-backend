<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Permission extends Model
{

    protected $connection = 'central';

    protected $fillable = [
        'group',
        'name',
        'label',
        'slug',
        'sort_order',
    ];

    /**
     * BigCommerce user roles. A role is a preset: picking it ticks the
     * permission groups below. "custom" means the permissions are chosen
     * one by one. Only permissions are stored; the role is worked out from them.
     */
    public const ROLE_GROUPS = [
        'sales_staff'         => ['sales_staff'],
        'sales_manager'       => ['sales_staff', 'sales_manager'],
        'store_administrator' => ['sales_staff', 'sales_manager', 'system_admin'],
    ];

    public const ROLES = ['sales_staff', 'sales_manager', 'store_administrator', 'custom'];

    /**
     * Permission IDs of a preset role, or null for "custom". Hidden
     * permissions (HIDDEN_FROM_LIST) are not part of any preset: the
     * dashboard never shows them, so it can never send them back.
     */
    public static function idsForRole(?string $role): ?array
    {
        if (!$role || !isset(self::ROLE_GROUPS[$role])) {
            return null;
        }

        return static::whereIn('group', self::ROLE_GROUPS[$role])
            ->whereNotIn('name', self::HIDDEN_FROM_LIST)
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * "Admin Permissions to Remove" document (Dec 9, 2026): 65 permissions
     * (68 minus manage_order_settings, manage_abandoned_cart_settings,
     * delete_orders_restorable, delete_orders_permanently and
     * analytics_store_overview_report, restored,
     * plus google_xml_sitemap, analytics_store_overview and customers, hidden on
     * 2026-12-11)
     * hidden from GET /dashboard/permissions. Their DB rows and existing user
     * assignments are kept (nothing is deleted), and route checks are not
     * changed. Commented out in PermissionSeeder as well (except the 3 stray
     * rows banners/logs/redirects, which are not in the seeder).
     */
    public const HIDDEN_FROM_LIST = [
        // Unused permissions from the Dec 5 review (53)
        'banners',                            // 29  duplicate of manage_banners
        'download_digital_products',          // 57
        'product_options',                    // 58
        // 'delete_orders_restorable' restored 2026-12-12 (sales_manager)
        // 'delete_orders_permanently' restored 2026-12-12 (sales_manager)
        'restore_orders',                     // 52
        'manage_customer_store_credit',       // 72
        'google_shopping_feed',               // 96
        'product_statistics',                 // 104
        'order_statistics',                   // 105
        'customer_statistics',                // 106
        'search_statistics',                  // 107
        'manage_export_templates',            // 67
        'list_products_on_ebay',              // 95
        'list_products_on_facebook',          // 94
        'manage_shopping_comparison_sites',   // 97
        'manage_price_lists',                 // 135
        // 'analytics_store_overview_report' restored 2026-12-14 (sales_manager)
        'marketing_report',                   // 101
        'purchase_funnel_report',             // 102
        'abandoned_carts_report',             // 103
        'dashboard_insights_report',          // 40
        'carts_report',                       // 98
        'read_translations',                  // 149
        'edit_translations',                  // 150
        'delete_translations',                // 151
        'approve_reviews',                    // 147 covered by edit_reviews
        'edit_promotions',                    // 89
        'add_promotions',                     // 90
        'delete_promotions',                  // 91
        'read_channels',                      // 148
        'manage_gift_certificates',           // 80
        'image_manager',                      // 79
        'logs',                               // 35  duplicate of store_log
        'redirects',                          // 36  duplicate of redirects_301
        'manage_form_fields',                 // 120
        'add_form_fields',                    // 121
        'edit_form_fields',                   // 122
        'delete_form_fields',                 // 123
        'manage_privacy_settings',            // 136
        // 'manage_abandoned_cart_settings' restored 2026-12-09 (system_admin)
        'manage_cart_settings',               // 125
        'design_mode',                        // 82
        'view_storefront_during_maintenance', // 152
        'manage_web_analytics',               // 109
        'manage_data_warehouses',             // 110
        'manage_customer_data_platforms',     // 111
        'delete_locations',                   // 133
        'read_webhooks',                      // 142
        'update_ai_settings',                 // 144
        'view_ai_settings',                   // 143
        'view_ai_mcp_scope_grants',           // 145
        'manage_ai_mcp_scope_grants',         // 146

        // Additional permissions (15)
        'import_tracking_numbers',            // 54
        'customer_groups',                    // 73
        'manage_tax_settings',                // 118
        // 'manage_order_settings' restored 2026-12-09 (system_admin)
        'customize_order_statuses',           // 127
        'manage_dns_records',                 // 129
        'manage_pickup_methods',              // 134
        'manage_promotions',                  // 88
        'view_locations',                     // 130
        'create_locations',                   // 131
        'edit_locations',                     // 132
        // 'blog' ("Manage News") shown again 2026-12-29 at the user's request (sales_manager)
        'real_time',                          // 31
        'merchandising',                      // 32
        'orders',                             // 33  Orders Report

        // Hidden 2026-12-11 at the team's request; not given to owners either.
        'google_xml_sitemap',
        'analytics_store_overview',
        'customers',                          // Customers Report
    ];

    /**
     * Not given to store owners (registration, ownership transfer, seeder,
     * owner permission lists). Every other permission, the hidden ones
     * included, is still given to owners as before.
     */
    public const NOT_FOR_OWNER = [
        'google_xml_sitemap',       // Google XML Sitemap
        // 'blog' (Manage News) given to owners again 2026-12-29
        'analytics_store_overview', // Analytics Store Overview
        'customers',                // Customers Report
    ];

    /** IDs of every permission a store owner gets. */
    public static function ownerIds(): array
    {
        return static::whereNotIn('name', self::NOT_FOR_OWNER)
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /** Role slug => userRole number (roles table, user_role_id). */
    public const ROLE_NUMBERS = [
        'store_owner'         => 1,
        'sales_staff'         => 3,
        'sales_manager'       => 4,
        'store_administrator' => 5,
        'custom'              => 6,
    ];

    /** userRole number of a role slug, or null when unknown. */
    public static function roleNumber(?string $role): ?int
    {
        return self::ROLE_NUMBERS[$role] ?? null;
    }

    /**
     * The preset role that exactly matches these permission IDs, else
     * "custom". Hidden permissions a user still holds (older assignments)
     * are ignored, so they do not turn a preset role into "custom".
     */
    public static function roleForIds(array $ids): string
    {
        $hiddenIds = static::whereIn('name', self::HIDDEN_FROM_LIST)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $ids = array_values(array_unique(array_diff(array_map('intval', $ids), $hiddenIds)));
        sort($ids);

        foreach (array_keys(self::ROLE_GROUPS) as $role) {
            if ($ids === self::idsForRole($role)) {
                return $role;
            }
        }

        return 'custom';
    }

    /**
     * Every permission a store owner has (all but NOT_FOR_OWNER), grouped the
     * same way as the permission API responses. Used for owner responses.
     */
    public static function allGrouped()
    {
        return static::whereNotIn('name', self::NOT_FOR_OWNER)
            ->orderBy('group')
            ->orderBy('sort_order')
            ->get()
            ->groupBy('group')
            ->map(fn ($items, $group) => [
                'group' => $group,
                'permissions' => $items->map(fn ($p) => [
                    'id'    => $p->id,
                    'name'  => $p->name,
                    'label' => $p->label,
                    'slug'  => $p->slug,
                ])->values(),
            ])->values();
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(
            CentralUser::class,
            'user_permissions',
            'permission_id',
            'user_id'
        )
            ->withPivot('store_id')
            ->withTimestamps();
    }
}
