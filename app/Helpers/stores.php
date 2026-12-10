<?php
if (!function_exists('current_store_id')) {
    function current_store_id()
    {
        $store = current_store_registry();

        // Legacy stores: preserve existing store_id filtering.
        if ($store && !empty($store->legacy_store_id)) {
            return $store->legacy_store_id;
        }

        // New stores: use the tenant's own store ID, if available.
        if ($store && isset($store->id)) {
            return $store->id;
        }

        return request()->header('storeId');
    }
}

if (!function_exists('current_registry_store_id')) {
    /**
     * Central registry store ID (central.stores.id) for the resolved store.
     * Use this for central tables such as store_user and user_permissions.
     * Use current_store_id() for tenant tables (TEN-013).
     */
    function current_registry_store_id(): ?int
    {
        $store = current_store_registry();

        return ($store && !empty($store->id)) ? (int) $store->id : null;
    }
}

if (!function_exists('current_store_hash')) {
    function current_store_hash(): ?string
    {
        $storeHash = request()->attributes->get('store_hash');

        return is_string($storeHash) ? $storeHash : null;
    }
}

if (!function_exists('current_store_registry')) {
    function current_store_registry(): ?object
    {
        $store = request()->attributes->get('resolved_store');

        return is_object($store) ? $store : null;
    }
}

if (!function_exists('current_legacy_store_id')) {
    /** Trusted canonical storage namespace from the central store registry. */
    function current_legacy_store_id(): ?int
    {
        $store = current_store_registry();
        $legacyId = (int) ($store->legacy_store_id ?? 0);

        return $legacyId > 0 ? $legacyId : null;
    }
}

if (!function_exists('store_frontend_url')) {
    /**
     * Storefront URL (central stores.base_url) for links in customer emails,
     * e.g. "https://nts.advertsedge.com". $storeId is the legacy/tenant store
     * ID from current_store_id(), which is NOT central stores.id, so it is
     * looked up by legacy_store_id instead of Store::find().
     */
    function store_frontend_url($storeId = null): string
    {
        $store = current_store_registry();

        if ((!$store || empty($store->base_url)) && $storeId) {
            $store = \App\Models\Store::on('central')->where('legacy_store_id', $storeId)->first()
                ?? \App\Models\Store::on('central')->whereNull('legacy_store_id')->find($storeId);
        }

        $url = rtrim(trim((string) ($store->base_url ?? '')), '/');

        if ($url === '') {
            return '#';
        }

        return preg_match('#^https?://#i', $url) ? $url : 'https://' . $url;
    }
}

if (!function_exists('platform_name')) {
    /**
     * The platform's own name (config app.platform_name, "XLCommerce"):
     * the default in every email when the store's name (or logo) is not
     * found, as BigCommerce emails say "BigCommerce". Never APP_NAME
     * ("Laravel") or MAIL_FROM_NAME.
     */
    function platform_name(): string
    {
        $name = trim((string) config('app.platform_name', 'XLCommerce'));

        return $name !== '' ? $name : 'XLCommerce';
    }
}
