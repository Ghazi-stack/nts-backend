<?php

namespace App\Services\Auth;

use App\Models\CentralUser;
use App\Models\PersonalAccessToken;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Recognises dashboard staff on a storefront (api/web) route.
 *
 * Sanctum resolves api/web Bearer tokens against the tenant database
 * (shoppers), so a dashboard login token is never seen there. Where a
 * storefront endpoint offers staff-only behaviour, this class checks the
 * Bearer token explicitly against the central database, with the same rules
 * as the dashboard middleware:
 *  - a central personal access token whose hash matches, not expired
 *    (token expires_at and sanctum.expiration), owned by a CentralUser;
 *  - not a customer account (userRole 2);
 *  - owner of the resolved store, or a member of it (store_user) with the
 *    permission (user_permissions for that store), as CheckPermission does.
 *
 * Store access uses the central registry's stores.id, as the dashboard
 * middleware does: the central permission tables are keyed by it. Tenant
 * records are looked up by the caller with current_store_id()
 * (stores.legacy_store_id), never with stores.id.
 */
class DashboardStaffAuthorizer
{
    public const NOT_STAFF = 'notStaff';
    public const FORBIDDEN = 'forbidden';
    public const AUTHORIZED = 'authorized';

    /**
     * @return array{status: string, user: ?CentralUser}
     *         notStaff: no valid dashboard token (a shopper, a guest, or an
     *         invalid/expired token); forbidden: valid staff without access
     *         to this store or without the permission; authorized.
     */
    public function authorize(Request $request, string $permission): array
    {
        $user = $this->staffUser($request);
        if (!$user) {
            return ['status' => self::NOT_STAFF, 'user' => null];
        }

        $store = $request->attributes->get('resolved_store') ?? $request->attributes->get('tenant_store');
        if (!$store || empty($store->id)) {
            return ['status' => self::FORBIDDEN, 'user' => $user];
        }

        return [
            'status' => $this->canUseStore($user, (int) $store->id, $permission) ? self::AUTHORIZED : self::FORBIDDEN,
            'user' => $user,
        ];
    }

    /** The dashboard (central) user behind the Bearer token, or null. */
    private function staffUser(Request $request): ?CentralUser
    {
        $plain = $request->bearerToken();
        if (!is_string($plain) || $plain === '') {
            return null;
        }

        $id = null;
        if (str_contains($plain, '|')) {
            [$id, $plain] = explode('|', $plain, 2);
            if ($id === '' || !ctype_digit($id) || $plain === '') {
                return null;
            }
        }
        $hash = hash('sha256', $plain);

        try {
            $query = (new PersonalAccessToken())->setConnection('central')->newQuery();
            $token = $id !== null ? $query->whereKey((int) $id)->first() : $query->where('token', $hash)->first();
        } catch (\Throwable) {
            return null;
        }

        if (!$token || !is_string($token->token) || !hash_equals($token->token, $hash)) {
            return null;
        }
        if ($token->expires_at && $token->expires_at->isPast()) {
            return null;
        }
        $minutes = config('sanctum.expiration');
        if ($minutes && $token->created_at && $token->created_at->lte(now()->subMinutes((int) $minutes))) {
            return null;
        }
        if ($token->tokenable_type !== CentralUser::class) {
            return null;
        }

        $user = CentralUser::on('central')->find($token->tokenable_id);
        if (!$user || (int) $user->userRole === 2) {
            return null;
        }

        return $user;
    }

    /** Owner (every permission), or a member holding $permission for this store. */
    private function canUseStore(CentralUser $user, int $centralStoreId, string $permission): bool
    {
        $central = DB::connection('central');
        if ($central->table('stores')->where('id', $centralStoreId)->where('user_id', $user->id)->exists()) {
            return true;
        }
        if (!$central->table('store_user')->where('store_id', $centralStoreId)->where('user_id', $user->id)->exists()) {
            return false;
        }

        return $user->permissions()
            ->where('permissions.name', $permission)
            ->wherePivot('store_id', $centralStoreId)
            ->exists();
    }
}
