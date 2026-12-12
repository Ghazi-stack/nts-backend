<?php

namespace App\Http\Controllers\api\Admin;

use App\Http\Controllers\Controller;
use App\Mail\StoreOwnershipTransferOtpMail;
use App\Models\CentralUser;
use App\Models\Permission;
use App\Models\Store;
use App\Services\StoreUserStatus;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * BigCommerce "Store Owner" role change: transfer the store's ownership.
 *
 * 1. The owner picks a user of this store and chooses Store Owner:
 *    POST /admin-users/{id}/transfer-ownership sends a verification code to
 *    the current owner's email (calling it again resends a new code).
 * 2. POST /admin-users/{id}/transfer-ownership/confirm with that code:
 *    only verifies the code and returns isOwner: true. Nothing changes yet.
 * 3. POST /admin-users/{id}/transfer-ownership/complete with
 *    { "isOwner": true } (within 10 minutes): the user becomes the store
 *    owner, and the previous owner stays in the store as a Store
 *    Administrator.
 *
 * Only the store owner can do this. Everything is in the central database,
 * keyed by the central registry store ID (stores.id).
 */
class StoreOwnershipController extends Controller
{
    private const CODE_TTL_MINUTES = 10;
    private const MAX_ATTEMPTS = 5;

    public function sendCode($id)
    {
        [$storeId, $owner, $error] = $this->ownerContext();
        if ($error) {
            return $error;
        }

        [$target, $error] = $this->transferTarget((int) $id, $storeId, $owner);
        if ($error) {
            return $error;
        }

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        // One pending transfer per store; a new code replaces the old one.
        Cache::put($this->cacheKey($storeId), [
            'owner_id'  => (int) $owner->id,
            'target_id' => (int) $target->id,
            'code_hash' => Hash::make($code),
            'attempts'  => 0,
        ], now()->addMinutes(self::CODE_TTL_MINUTES));

        try {
            Mail::to($owner->email)->send(new StoreOwnershipTransferOtpMail(
                $code,
                (string) $owner->email,
                (string) $target->email,
                Store::on('central')->find($storeId)
            ));
        } catch (\Throwable $e) {
            Cache::forget($this->cacheKey($storeId));
            Log::error('Store ownership transfer code email failed', [
                'store_id' => $storeId,
                'error'    => $e->getMessage(),
            ]);

            return response()->json([
                'status'  => false,
                'message' => 'The verification code could not be sent. Please try again.',
            ], 500);
        }

        return response()->json([
            'status'  => true,
            'message' => 'Verification code sent to ' . $owner->email . '.',
            'data'    => [
                'email'         => $owner->email,
                'newOwnerEmail' => $target->email,
                'expiresIn'     => self::CODE_TTL_MINUTES * 60,
            ],
        ]);
    }

    public function confirm(Request $request, $id)
    {
        $request->validate([
            'code' => 'required|string|digits:6',
        ]);

        [$storeId, $owner, $error] = $this->ownerContext();
        if ($error) {
            return $error;
        }

        [$target, $error] = $this->transferTarget((int) $id, $storeId, $owner);
        if ($error) {
            return $error;
        }

        $key = $this->cacheKey($storeId);
        $pending = Cache::get($key);

        if (
            !is_array($pending)
            || (int) $pending['owner_id'] !== (int) $owner->id
            || (int) $pending['target_id'] !== (int) $target->id
        ) {
            return response()->json([
                'status'  => false,
                'message' => 'The verification code has expired. Please request a new code.',
            ], 422);
        }

        if (!Hash::check((string) $request->input('code'), (string) $pending['code_hash'])) {
            $pending['attempts'] = (int) $pending['attempts'] + 1;

            if ($pending['attempts'] >= self::MAX_ATTEMPTS) {
                Cache::forget($key);

                return response()->json([
                    'status'  => false,
                    'message' => 'Too many wrong codes. Please request a new code.',
                ], 422);
            }

            Cache::put($key, $pending, now()->addMinutes(self::CODE_TTL_MINUTES));

            return response()->json([
                'status'  => false,
                'message' => 'The verification code is incorrect.',
            ], 422);
        }

        // Code is correct: mark the transfer as verified. Nothing is
        // transferred yet; the /complete call does that. The code cannot be
        // used again (code_hash removed).
        Cache::put($key, [
            'owner_id'  => (int) $owner->id,
            'target_id' => (int) $target->id,
            'verified'  => true,
        ], now()->addMinutes(self::CODE_TTL_MINUTES));

        return response()->json([
            'status'  => true,
            'message' => 'Verification code confirmed. Complete the transfer to make ' . $target->email . ' the store owner.',
            'data'    => [
                'isOwner'       => true,
                'userId'        => (int) $target->id,
                'newOwnerEmail' => $target->email,
                'expiresIn'     => self::CODE_TTL_MINUTES * 60,
            ],
        ]);
    }

    /**
     * Step 3: after the code was confirmed, the frontend sends
     * { "isOwner": true } and the ownership is transferred.
     * The legacy key "is_owner" is also accepted.
     */
    public function complete(Request $request, $id)
    {
        $input = \App\Support\ApiCase::camelInput($request->all());
        validator($input, [
            'isOwner' => ['required', 'boolean', 'accepted'],
        ])->validate();

        [$storeId, $owner, $error] = $this->ownerContext();
        if ($error) {
            return $error;
        }

        [$target, $error] = $this->transferTarget((int) $id, $storeId, $owner);
        if ($error) {
            return $error;
        }

        $key = $this->cacheKey($storeId);
        $pending = Cache::get($key);

        if (
            !is_array($pending)
            || empty($pending['verified'])
            || (int) $pending['owner_id'] !== (int) $owner->id
            || (int) $pending['target_id'] !== (int) $target->id
        ) {
            return response()->json([
                'status'  => false,
                'message' => 'Please confirm the verification code first.',
            ], 422);
        }

        // A verified transfer can be completed once.
        Cache::forget($key);

        $central = DB::connection('central');

        try {
            $central->transaction(function () use ($central, $storeId, $owner, $target) {
                // The store must still belong to the caller.
                $store = $central->table('stores')->where('id', $storeId)->lockForUpdate()->first();
                if (!$store || (int) $store->user_id !== (int) $owner->id) {
                    throw new \RuntimeException('ownership_changed');
                }

                $central->table('stores')->where('id', $storeId)->update([
                    'user_id'    => $target->id,
                    'updated_at' => now(),
                ]);

                // New owner: every permission (as for every store owner),
                // except Permission::NOT_FOR_OWNER.
                $this->replacePermissions($target->id, $storeId, Permission::ownerIds());
                $this->ensureActiveMembership($target->id, $storeId);

                // Previous owner stays in the store as a Store Administrator.
                $this->replacePermissions($owner->id, $storeId, Permission::idsForRole('store_administrator') ?? []);
                $this->ensureActiveMembership($owner->id, $storeId);

                // userRole (roles table): 1 Store Owner, 5 Store Administrator.
                $central->table('users')->where('id', $target->id)->update([
                    'userRole'   => 1,
                    'updated_at' => now(),
                ]);

                // A user who still owns another store keeps the owner role.
                $stillOwnsAStore = $central->table('stores')->where('user_id', $owner->id)->exists();
                if (!$stillOwnsAStore) {
                    $central->table('users')->where('id', $owner->id)->update([
                        'userRole'   => 5,
                        'updated_at' => now(),
                    ]);
                }
            });
        } catch (\RuntimeException $e) {
            if ($e->getMessage() !== 'ownership_changed') {
                throw $e;
            }

            return response()->json([
                'status'  => false,
                'message' => 'Only the store owner can transfer ownership.',
            ], 403);
        }

        // Later checks in this request read the new owner.
        $resolved = request()->attributes->get('resolved_store');
        if (is_object($resolved)) {
            $resolved->user_id = $target->id;
        }

        try {
            \App\Services\StoreLogService::staffStoreUser(
                (int) $target->id,
                'Store ownership transferred from ' . $owner->email . ' to ' . $target->email,
                'store_owner_transfer',
                ['owner' => $owner->email],
                ['owner' => $target->email]
            );
        } catch (\Throwable $e) {
            Log::warning('Store ownership transfer log failed', ['error' => $e->getMessage()]);
        }

        return response()->json([
            'status'  => true,
            'message' => 'Store ownership transferred to ' . $target->email . '.',
            'data'    => [
                'isOwner'  => true,
                'newOwner' => [
                    'id'    => $target->id,
                    'email' => $target->email,
                    'role'  => 'store_owner',
                ],
                'previousOwner' => [
                    'id'    => $owner->id,
                    'email' => $owner->email,
                    'role'  => 'store_administrator',
                ],
            ],
        ]);
    }

    /** [central store ID, owner, null] or [.., .., error response]. */
    private function ownerContext(): array
    {
        $storeId = current_registry_store_id();
        $user = auth('sanctum')->user();

        if (!$user) {
            return [null, null, response()->json(['status' => false, 'message' => 'Unauthenticated.'], 401)];
        }

        if (!$storeId) {
            return [null, null, response()->json(['status' => false, 'message' => 'Store not selected or token invalid.'], 400)];
        }

        if (!$user instanceof CentralUser || !$user->ownsStore((int) $storeId)) {
            return [null, null, response()->json([
                'status'  => false,
                'message' => 'Only the store owner can transfer ownership.',
            ], 403)];
        }

        return [(int) $storeId, $user, null];
    }

    /** [target user, null] or [null, error response]. */
    private function transferTarget(int $id, int $storeId, CentralUser $owner): array
    {
        if ($id === (int) $owner->id) {
            return [null, response()->json([
                'status'  => false,
                'message' => 'You are already the store owner.',
            ], 422)];
        }

        $target = CentralUser::on('central')->where('userRole', '!=', 2)->find($id);

        $isMember = $target && DB::connection('central')->table('store_user')
            ->where('user_id', $target->id)
            ->where('store_id', $storeId)
            ->exists();

        if (!$isMember) {
            return [null, response()->json([
                'status'  => false,
                'message' => 'User not found in this store.',
            ], 404)];
        }

        if (!StoreUserStatus::isActive((int) $target->id, $storeId)) {
            return [null, response()->json([
                'status'  => false,
                'message' => 'An inactive user cannot become the store owner.',
            ], 422)];
        }

        return [$target, null];
    }

    private function replacePermissions(int $userId, int $storeId, array $permissionIds): void
    {
        $central = DB::connection('central');

        $central->table('user_permissions')
            ->where('user_id', $userId)
            ->where('store_id', $storeId)
            ->delete();

        $now = now();
        $rows = array_map(fn ($permissionId) => [
            'user_id'       => $userId,
            'permission_id' => (int) $permissionId,
            'store_id'      => $storeId,
            'created_at'    => $now,
            'updated_at'    => $now,
        ], array_values(array_unique($permissionIds)));

        foreach (array_chunk($rows, 200) as $chunk) {
            $central->table('user_permissions')->insert($chunk);
        }
    }

    private function ensureActiveMembership(int $userId, int $storeId): void
    {
        $central = DB::connection('central');

        $exists = $central->table('store_user')
            ->where('user_id', $userId)
            ->where('store_id', $storeId)
            ->exists();

        if (!$exists) {
            $central->table('store_user')->insert([
                'user_id'    => $userId,
                'store_id'   => $storeId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        if (StoreUserStatus::supported()) {
            StoreUserStatus::set($userId, $storeId, true);
        }
    }

    private function cacheKey(int $storeId): string
    {
        return 'store_ownership_transfer:' . $storeId;
    }
}
