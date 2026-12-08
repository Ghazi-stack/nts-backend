<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class CheckPermission
{
    
    public function handle(Request $request, Closure $next, ...$names)
    {
        $user = auth('sanctum')->user();

        if (!$user) {
            return response()->json([
                'status' => false,
                'message' => 'Unauthenticated.',
            ], 401);
        }

        // Customers cannot access dashboard resources.
        if ((int) $user->userRole === 2) {
            return response()->json([
                'status' => false,
                'message' => 'You do not have access to this resource.',
            ], 403);
        }

        // Prefer the trusted central registry record resolved by middleware.
        $store = $request->attributes->get('tenant_store')
            ?? $request->attributes->get('resolved_store');

        if (!$store || !isset($store->id)) {
            return response()->json([
                'status' => false,
                'message' => 'Store context is required.',
            ], 400);
        }

        // BigCommerce rule: the store owner implicitly has every permission,
        // including permissions added after the store was created.
        if (isset($store->user_id) && (int) $store->user_id === (int) $user->id) {
            return $next($request);
        }

        // BigCommerce: an inactive user cannot use this store.
        if (!\App\Services\StoreUserStatus::isActive((int) $user->id, (int) $store->id)) {
            return response()->json([
                'status' => false,
                'message' => 'Your account is inactive for this store.',
            ], 403);
        }

        // Several names (permission:a,b) mean "any of them". Stacked
        // middleware (permission:a then permission:b) means "all of them".
        $hasPermission = $user->permissions()
            ->whereIn('permissions.name', $names)
            ->wherePivot('store_id', (int) $store->id)
            ->exists();

        if (!$hasPermission) {
            return response()->json([
                'status' => false,
                'message' => 'You do not have permission to access this resource.',
            ], 403);
        }

        return $next($request);
    }

}
