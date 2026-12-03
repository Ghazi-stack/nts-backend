<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Store identity for the payment and Stripe modules.
 *
 * - A store is identified by its store_hash (the X-Store-Hash header).
 * - Its operational store ID is central stores.legacy_store_id. That is the
 *   store_id of every payment / Stripe record, tenant and central.
 * - Central stores.id is an internal primary key only. It is never used as
 *   a store ID, and there is no fallback to it: a store without a
 *   legacy_store_id has no payment identity and payment operations fail
 *   closed for it.
 */
class StoreIdentity
{
    /** Active central store row for a store hash. */
    public function storeForHash(?string $storeHash): ?object
    {
        if (!is_string($storeHash) || !preg_match('/^store-[a-z0-9]{12}$/', $storeHash)) {
            return null;
        }

        return DB::connection('central')->table('stores')
            ->where('store_hash', $storeHash)
            ->where('provisioning_status', 'active')
            ->first();
    }

    /** Active central store row for the request's X-Store-Hash context. */
    public function storeForRequest(Request $request): ?object
    {
        $resolved = $request->attributes->get('resolved_store')
            ?? $request->attributes->get('tenant_store');

        return is_object($resolved) ? $this->storeForHash($resolved->store_hash ?? null) : null;
    }

    /**
     * Active central store row for an operational store ID
     * (stores.legacy_store_id, which is unique). When a tenant database is
     * connected, the store must own it, so an ID can never resolve to a
     * store other than the one whose tenant data is being used.
     */
    public function storeForStoreId(int $storeId): ?object
    {
        if ($storeId < 1) {
            return null;
        }

        $store = DB::connection('central')->table('stores')
            ->where('legacy_store_id', $storeId)
            ->where('provisioning_status', 'active')
            ->first();

        $tenantDatabase = $this->connectedTenantDatabase();
        if ($store && $tenantDatabase !== null
            && !hash_equals((string) ($store->tenant_database ?? ''), $tenantDatabase)) {
            return null;
        }

        return $store;
    }

    /**
     * The same store as storeForStoreId(), as a central Store model, for
     * callers that need the model (resources, views, updates). Never a
     * lookup by central stores.id from an operational store ID.
     */
    public function storeModelForStoreId(int $storeId): ?\App\Models\Store
    {
        $store = $this->storeForStoreId($storeId);

        return $store ? \App\Models\Store::on('central')->find($store->id) : null;
    }

    /** Operational store ID of a central store row, or null if it has none. */
    public function storeId(?object $store): ?int
    {
        $storeId = (int) ($store->legacy_store_id ?? 0);

        return $storeId > 0 ? $storeId : null;
    }

    /** Operational store ID for the request's X-Store-Hash context. */
    public function storeIdForRequest(Request $request): ?int
    {
        return $this->storeId($this->storeForRequest($request));
    }

    /** Name of the tenant database currently configured, when it is a real one. */
    private function connectedTenantDatabase(): ?string
    {
        $database = config('database.connections.tenant.database');

        return is_string($database) && $database !== '' && $database !== ':memory:'
            ? $database
            : null;
    }
}
