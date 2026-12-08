<?php

namespace App\Http\Middleware;

use App\Services\TenantCredentialResolver;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;
use Illuminate\Support\Facades\Log;

class ResolveDashboardTenant
{
    public function __construct(
        private TenantCredentialResolver $resolver
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = auth('sanctum')->user();

        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthenticated.',
            ], 401);
        }

        // Customers cannot access dashboard resources.
        if ((int) $user->userRole === 2) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized dashboard access.',
            ], 403);
        }

        // Resolve the store using the preceding store.hash middleware.
        $store = $request->attributes->get('resolved_store');

        if (!$store || empty($store->store_hash) || empty($store->id)) {
            return response()->json([
                'success' => false,
                'message' => 'A valid X-Store-Hash header is required.',
            ], 400);
        }

        try {
            $user = auth('sanctum')->user();
            $store = $request->attributes->get('resolved_store');

            Log::debug('Dashboard Tenant Authorization Debug', [
                'authenticated_user_id' => $user?->id,
                'authenticated_user_role' => $user?->userRole,
                'resolved_store_id' => $store?->id,
                'resolved_store_hash' => $store?->store_hash,
                'resolved_store_owner_id' => $store?->user_id,
            ]);

            $isOwner = DB::connection('central')
                ->table('stores')
                ->where('id', $store->id)
                ->where('user_id', $user->id)
                ->exists();

            $isMember = DB::connection('central')
                ->table('store_user')
                ->where('store_id', $store->id)
                ->where('user_id', $user->id)
                ->exists();

            Log::debug('Dashboard Tenant Authorization Result', [
                'is_owner' => $isOwner,
                'is_member' => $isMember,
            ]);
            // Verify ownership in the central registry.
            $isOwner = DB::connection('central')
                ->table('stores')
                ->where('id', $store->id)
                ->where('user_id', $user->id)
                ->exists();

            // Verify staff membership using the central store ID.
            $isMember = DB::connection('central')
                ->table('store_user')
                ->where('store_id', $store->id)
                ->where('user_id', $user->id)
                ->exists();

            if (!$isOwner && !$isMember) {
                return response()->json([
                    'success' => false,
                    'message' => 'You do not have access to this store.',
                ], 403);
            }

            // BigCommerce: an inactive user cannot use this store.
            if (!$isOwner && !\App\Services\StoreUserStatus::isActive((int) $user->id, (int) $store->id)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Your account is inactive for this store.',
                ], 403);
            }

            // Connect using credentials stored in the central registry.
            $connectedStore = $this->resolver->connectByStoreHash(
                $store->store_hash
            );

            // Expose the trusted store context to downstream middleware/controllers.
            $request->attributes->set('resolved_store', $connectedStore);
            $request->attributes->set(
                'store_hash',
                $connectedStore->store_hash
            );
            $request->attributes->set('tenant_store', $connectedStore);

            $response = $next($request);

            // A streamed response (CSV exports) runs its callback after this
            // middleware has returned. Keep the tenant connection until the
            // stream has finished, then release it.
            if ($response instanceof StreamedResponse) {
                $callback = $response->getCallback();
                $response->setCallback(function () use ($callback) {
                    try {
                        if ($callback !== null) {
                            $callback();
                        }
                    } finally {
                        $this->resolver->disconnect();
                    }
                });
                $deferCleanup = true;
            }

            return $response;
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'Unable to process the tenant request.',
            ], 503);
        } finally {
            // Release the tenant connection after the request, unless a
            // streamed response still needs it (released by its callback).
            if (empty($deferCleanup)) {
                $this->resolver->disconnect();
            }
        }
    }
}
