<?php

namespace App\Support;

use Illuminate\Support\Facades\Schema;

/**
 * Whether this tenant database has the tables of migration 2026_12_26_000001
 * (options, price lists, filters, pre-orders). Until it does, products behave
 * as before.
 */
class CatalogFeatures
{
    /** Tenant databases whose tables were seen (per process). */
    private static array $ready = [];

    public static function ready(): bool
    {
        $database = (string) config('database.connections.tenant.database');
        if ($database !== ':memory:' && !empty(self::$ready[$database])) {
            return true;
        }
        // Not ready: asked once per request.
        $attributes = request()->attributes;
        $key = "catalog_features_missing_{$database}";
        if ($database !== ':memory:' && $attributes->get($key)) {
            return false;
        }
        try {
            $schema = Schema::connection('tenant');
            // The migration's last change.
            $exists = $schema->hasTable('product_variants') && $schema->hasColumn('order_items', 'is_pre_order');
        } catch (\Throwable) {
            return false;
        }
        $exists ? self::$ready[$database] = true : $attributes->set($key, true);

        return $exists;
    }

    /** New product columns, for product queries that select their columns. */
    public static function productColumns(): array
    {
        return self::ready()
            ? ['has_options', 'inventory_tracking', 'release_date', 'pre_order_message', 'remove_pre_order_on_release']
            : [];
    }

    /** Aborts a dashboard endpoint of these features until the tenant is migrated. */
    public static function require(): void
    {
        if (!self::ready()) {
            abort(response()->json(['status' => false, 'message' => 'Run the tenant migrations to use this feature.'], 503));
        }
    }
}
