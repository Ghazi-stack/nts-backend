<?php

namespace App\Services\Auth;

use App\Http\Resources\StoreResource;
use App\Http\Resources\UserResource;
use App\Models\CentralUser;
use App\Models\Permission;
use App\Services\StoreLogService;
use App\Services\StoreUserStatus;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * The end of a dashboard login, once the password (and the two-factor code,
 * when enabled) is accepted: the user's stores, the token and the response.
 *
 * Used by POST /api/user/login and POST /api/2fa/verify, so a login that
 * needs a two-factor code ends with exactly the same response, checks and
 * logs as a login without one.
 */
class DashboardLoginResponder
{
    public function respond(CentralUser $admin, string $ip, ?string $message = null): JsonResponse
    {
        $central = DB::connection('central');

        /*
        |--------------------------------------------------------------------------
        | CENTRAL STORE OWNERSHIP AND MEMBERSHIPS
        |--------------------------------------------------------------------------
        */

        $ownedStores = $central->table('stores')
            ->where('user_id', $admin->id)
            ->get();

        $isOwner = $ownedStores->isNotEmpty();

        $membershipStoreIds = $central->table('store_user')
            ->where('user_id', $admin->id)
            ->pluck('store_id')
            ->map(fn($id) => (int) $id)
            ->all();

        $permissionStoreIds = $central->table('user_permissions')
            ->where('user_id', $admin->id)
            ->distinct()
            ->pluck('store_id')
            ->map(fn($id) => (int) $id)
            ->all();

        $ownedStoreIds = $ownedStores->pluck('id')->map(fn($id) => (int) $id)->all();

        $accessibleStoreIds = array_values(array_unique(array_merge(
            $ownedStoreIds,
            $membershipStoreIds,
            $permissionStoreIds
        )));

        // BigCommerce: stores where this user is inactive are not listed
        // (an owner is always active in the stores they own).
        $inactiveStoreIds = array_diff(
            StoreUserStatus::inactiveStoreIds((int) $admin->id),
            $ownedStoreIds
        );

        if ($inactiveStoreIds) {
            $accessibleStoreIds = array_values(array_diff($accessibleStoreIds, $inactiveStoreIds));

            if (!$accessibleStoreIds) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Your account is inactive.',
                ], 403);
            }
        }

        $stores = !empty($accessibleStoreIds)
            ? $central->table('stores')
            ->whereIn('id', $accessibleStoreIds)
            ->orderBy('id')
            ->get()
            : collect();

        // BigCommerce: a store owner has every permission, so the
        // dashboard can show the full menu right after login. Staff
        // permissions depend on the store and come from /permissions/my
        // once a store is selected.
        $adminPermissions = $isOwner ? Permission::allGrouped() : collect();

        /*
        |--------------------------------------------------------------------------
        | CREATE CENTRAL STAFF TOKEN
        |--------------------------------------------------------------------------
        */

        // ECOMAPI-32: expiry set at creation (the post-hoc update below
        // depends on a lookup that can miss and leave it unbounded).
        $expireAt = now()->addHours(24);
        $tokenResult = $admin->createToken('adminToken', ['*'], $expireAt);
        $plainTextToken = $tokenResult->plainTextToken;

        $accessToken = PersonalAccessToken::findToken($plainTextToken);

        if ($accessToken) {
            $accessToken->expires_at = $expireAt;
            $accessToken->save();
        }

        // ECOMAPI-30: no email (PII) in application logs; the user id
        // identifies the account.
        Log::info('Dashboard admin logged in successfully', [
            'user_id' => $admin->id,
            'ip'      => $ip,
        ]);

        // Staff Action Log: "(Successfully logged in)" in every store this user can access.
        StoreLogService::staffLogin((int) $admin->id, $admin->email, $ip);

        return response()->json([
            'status'      => true,
            'message'     => $message ?? ($isOwner
                ? 'Admin logged in successfully.'
                : 'User logged in successfully.'),
            'token'       => $plainTextToken,
            'expireAt'    => $expireAt->toDateTimeString(),
            'user'        => new UserResource($admin),
            'stores'      => StoreResource::collection($stores),
            'permissions' => $adminPermissions,
            'isOwner'     => $isOwner,
        ]);
    }
}
