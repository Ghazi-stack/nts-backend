<?php

namespace App\Http\Controllers\api;

use App\Models\Cart;
use App\Models\CentralUser;
use App\Models\User;
use App\Models\Customer;
use Illuminate\Http\Request;
use App\Mail\UserRegistrationMail;
use Illuminate\Support\Facades\DB;
use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use App\Http\Resources\StoreResource;
use App\Http\Resources\CustomerResource;
use App\Mail\AdminForgotPasswordMail;
use App\Models\Store;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Laravel\Sanctum\PersonalAccessToken;
use Illuminate\Support\Facades\Validator;
use Exception;
use App\Models\Permission;
use App\Mail\PasswordResetSuccessMail;
use App\Mail\StoreAccessMail;
use App\Models\Order;
use App\Models\StaffLog;
use App\Services\TwoFactorService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\Rule;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\URL;
use App\Mail\MagicLinkMail;
use App\Services\StoreRegistryService;
use App\Services\TenantProvisioningService;
use App\Services\TransactionalEmailService;

class AuthController extends Controller
{
    /**
     * Sanctum token names that authenticate a storefront customer: login
     * (`customerToken`), dashboard "login as customer" (`customer_login`)
     * and registration (`auth_token`).
     */
    private const CUSTOMER_TOKEN_NAMES = ['customerToken', 'customer_login', 'auth_token'];

    /**
     * Central registry columns a storefront may see. Everything else (tenant
     * database name, DB host/user/password/port, provisioning status, Stripe
     * account data) stays on the server.
     */
    private const STOREFRONT_STORE_COLUMNS = [
        'id', 'legacy_store_id', 'user_id', 'name', 'store_hash', 'base_url',
        'store_address', 'store_address_full', 'address_type', 'email', 'phone',
        'created_at', 'updated_at',
    ];


    // public function registerOwner(Request $request)
    // {
    //     $central = DB::connection('central');

    //     try {
    //         $userRole = (int) $request->input('userRole');

    //         // This endpoint handles owners and central staff, not customers.
    //         if (!in_array($userRole, [1, 3, 4, 5, 6], true)) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Customer registration must use the customer registration endpoint.',
    //             ], 422);
    //         }

    //         $validator = Validator::make($request->all(), [
    //             'firstName'    => 'required|string|max:100',
    //             'lastName'     => 'nullable|string|max:100',
    //             'email'        => 'required|email',
    //             'phoneNumber'  => 'nullable|string|max:20',
    //             'password'     => $userRole === 1
    //                 ? 'required|string|min:6'
    //                 : 'nullable|string|min:6',
    //             'companyName'  => 'nullable|string|max:255',
    //             'addressLine1' => 'nullable|string|max:255',
    //             'addressLine2' => 'nullable|string|max:255',
    //             'suburb'       => 'nullable|string|max:255',
    //             'country'      => 'nullable|string|max:100',
    //             'state'        => 'nullable|string|max:100',
    //             'zip'          => 'nullable|string|max:20',
    //             'storeName'    => 'nullable|string|max:255',
    //             'businessSize' => 'nullable|string|max:100',
    //             'region'       => 'nullable|string|max:100',
    //             'userRole'     => 'required|integer|in:1,3,4,5,6',
    //             'base_url'     => 'nullable|string|max:255',
    //             'permissions'  => $userRole === 1
    //                 ? 'nullable|array'
    //                 : 'required|array|min:1',
    //             'permissions.*' => [
    //                 'required',
    //                 'integer',
    //                 'distinct',
    //                 'exists:central.permissions,id',
    //             ],
    //         ]);

    //         if ($validator->fails()) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Validation errors',
    //                 'errors'  => $validator->errors(),
    //             ], 422);
    //         }

    //         /*
    //         |--------------------------------------------------------------------------
    //         | Resolve central store for roles 3–6
    //         |--------------------------------------------------------------------------
    //         */

    //         $registryStore = null;
    //         $registryStoreId = null;

    //         if ($userRole !== 1) {
    //             $storeHash = $request->header('x-store-hash')
    //                 ?: $request->header('store_hash')
    //                 ?: $request->header('storeHash');

    //             if (!$storeHash) {
    //                 return response()->json([
    //                     'status'  => false,
    //                     'message' => 'The x-store-hash header is required.',
    //                 ], 400);
    //             }

    //             $registryStore = $central->table('stores')
    //                 ->where('store_hash', $storeHash)
    //                 ->where('provisioning_status', 'active')
    //                 ->first();

    //             if (!$registryStore) {
    //                 return response()->json([
    //                     'status'  => false,
    //                     'message' => 'Store not found or not active.',
    //                 ], 404);
    //             }

    //             $registryStoreId = (int) $registryStore->id;
    //         }

    //         /*
    //         |--------------------------------------------------------------------------
    //         | CENTRAL STAFF REGISTRATION: roles 3–6
    //         |--------------------------------------------------------------------------
    //         */

    //         if ($userRole !== 1) {
    //             $central->beginTransaction();

    //             $existingUser = CentralUser::on('central')
    //                 ->where('email', $request->email)
    //                 ->first();

    //             if ($existingUser && (int) $existingUser->userRole === 2) {
    //                 $central->rollBack();

    //                 return response()->json([
    //                     'status'  => false,
    //                     'message' => 'This email already belongs to a customer.',
    //                 ], 422);
    //             }

    //             if ($existingUser) {
    //                 $membershipExists = $central->table('store_user')
    //                     ->where('user_id', $existingUser->id)
    //                     ->where('store_id', $registryStoreId)
    //                     ->exists();

    //                 if ($membershipExists) {
    //                     $central->rollBack();

    //                     return response()->json([
    //                         'status'  => false,
    //                         'message' => 'This user already has access to this store.',
    //                     ], 409);
    //                 }

    //                 $user = $existingUser;
    //             } else {

    //             Log::info('Staff registration database check', [
    //                 'connection' => (new CentralUser())->setConnection('central')
    //                     ->getConnection()->getName(),
    //                 'database' => (new CentralUser())->setConnection('central')
    //                     ->getConnection()->getDatabaseName(),
    //                 'table' => (new CentralUser())->setConnection('central')
    //                     ->getTable(),
    //                 'email' => $request->email,
    //             ]);
    //                 // Use only fields confirmed to belong to central.users.
    //                 $user = CentralUser::on('central')->create([
    //                     'name'         => trim(
    //                         $request->firstName . ' ' . ($request->lastName ?? '')
    //                     ),
    //                     'email'        => $request->email,
    //                     'password'     => bcrypt(Str::random(32)),
    //                     'userRole'     => $userRole,
    //                     'phone_number' => $request->phoneNumber,
    //                 ]);
    //             }

    //             // Store membership belongs in the central pivot table.
    //             $central->table('store_user')->insert([
    //                 'user_id'    => $user->id,
    //                 'store_id'   => $registryStoreId,
    //                 'created_at' => now(),
    //                 'updated_at' => now(),
    //             ]);

    //             $permissionIds = array_values(array_unique(
    //                 array_map('intval', $request->input('permissions', []))
    //             ));

    //             $permissionRows = [];

    //             foreach ($permissionIds as $permissionId) {
    //                 $permissionRows[] = [
    //                     'user_id'       => $user->id,
    //                     'permission_id' => $permissionId,
    //                     'store_id'      => $registryStoreId,
    //                     'created_at'    => now(),
    //                     'updated_at'    => now(),
    //                 ];
    //             }

    //             if ($permissionRows) {
    //                 $central->table('user_permissions')->insert($permissionRows);
    //             }

    //             $central->commit();

    //             // try {
    //             //     $resetToken = app('auth.password.broker')->createToken($user);

    //             //     $resetLink =
    //             //         rtrim(config('app.dashboard_url'), '/') . '/forgot-password?token='
    //             //         . $resetToken
    //             //         . '&email=' . urlencode($user->email);

    //             //     Mail::to($user->email)->send(
    //             //         new StoreAccessMail(
    //             //             $user->name,
    //             //             $user->email,
    //             //             $resetLink,
    //             //             $registryStoreId
    //             //         )
    //             //     );
    //             // } catch (\Throwable $mailError) {
    //             //     Log::error('CENTRAL STAFF ACCESS EMAIL FAILED', [
    //             //         'error' => $mailError->getMessage(),
    //             //         'email' => $user->email,
    //             //     ]);
    //             // }

    //             try {
    //                 // Generate a plain-text token for the reset link.
    //                 $resetToken = \Illuminate\Support\Str::random(64);

    //                 // Store the hashed token in the CENTRAL database.
    //                 $central->table('password_reset_tokens')->updateOrInsert(
    //                     ['email' => $user->email],
    //                     [
    //                         'token'      => \Illuminate\Support\Facades\Hash::make($resetToken),
    //                         'created_at' => now(),
    //                     ]
    //                 );

    //                 $resetLink =
    //                     rtrim(config('app.dashboard_url'), '/') . '/forgot-password?token='
    //                     . urlencode($resetToken)
    //                     . '&email=' . urlencode($user->email);

    //                 Mail::to($user->email)->send(
    //                     new StoreAccessMail(
    //                         $user->name,
    //                         $user->email,
    //                         $resetLink,
    //                         $registryStoreId
    //                     )
    //                 );
    //             } catch (\Throwable $mailError) {
    //                 Log::error('CENTRAL STAFF ACCESS EMAIL FAILED', [
    //                     'error' => $mailError->getMessage(),
    //                     'email' => $user->email,
    //                 ]);
    //             }


    //             $userPermissions = Permission::on('central')
    //                 ->whereIn('id', $permissionIds)
    //                 ->orderBy('group')
    //                 ->orderBy('sort_order')
    //                 ->get()
    //                 ->groupBy('group')
    //                 ->map(function ($items, $group) {
    //                     return [
    //                         'group' => $group,
    //                         'permissions' => $items->map(function ($p) {
    //                             return [
    //                                 'id'    => $p->id,
    //                                 'name'  => $p->name,
    //                                 'label' => $p->label,
    //                                 'slug'  => $p->slug,
    //                             ];
    //                         })->values(),
    //                     ];
    //                 })->values();

    //             $token = $user->createToken('auth_token', ['*'], now()->addDay())->plainTextToken; // bounded like a login token

    //             $publicStore = [
    //                 'id'         => $registryStore->id,
    //                 'name'       => $registryStore->name,
    //                 'base_url'   => $registryStore->base_url ?? null,
    //                 'created_at' => $registryStore->created_at,
    //                 'updated_at' => $registryStore->updated_at,
    //             ];

    //             return response()->json([
    //                 'status'      => true,
    //                 'message'     => $existingUser
    //                     ? 'Existing user added to store with permissions. Store access email sent.'
    //                     : 'Staff user registered successfully. Store access email sent.',
    //                 'token'       => $token,
    //                 'expireAt'    => Carbon::now()->addDays(1)->format('Y-m-d H:i:s'),
    //                 'user'        => new UserResource($user),
    //                 'store'       => $publicStore,
    //                 'stores'      => [$publicStore],
    //                 'permissions' => $userPermissions,
    //                 'isOwner'     => false,
    //             ], 201);
    //         }

    //         /*
    //         |--------------------------------------------------------------------------
    //         | STORE OWNER REGISTRATION: role 1
    //         |--------------------------------------------------------------------------
    //         */

    //         $central->beginTransaction();

    //         $existingUser = User::on('central')
    //             ->where('email', $request->email)
    //             ->first();

    //         if ($existingUser) {
    //             if ((int) $existingUser->userRole !== 1) {
    //                 $central->rollBack();

    //                 return response()->json([
    //                     'status'  => false,
    //                     'message' => 'This email is already registered with another role.',
    //                 ], 422);
    //             }

    //             if (!Hash::check($request->password, $existingUser->password)) {
    //                 $central->rollBack();

    //                 return response()->json([
    //                     'status'  => false,
    //                     'message' => 'Invalid password. For additional stores use the original registration password.',
    //                 ], 401);
    //             }

    //             $user = $existingUser;
    //         } else {
    //             // No store_id or store-detail fields are written to central.users.
    //             $user = User::on('central')->create([
    //                 'name'         => trim(
    //                     $request->firstName . ' ' . ($request->lastName ?? '')
    //                 ),
    //                 'email'        => $request->email,
    //                 'password'     => bcrypt($request->password),
    //                 'userRole'     => 1,
    //                 'phone_number' => $request->phoneNumber,
    //             ]);
    //         }

    //         /*
    //         * Keep the original Store model behavior.
    //         * StoreRegistryService remains responsible for registry registration.
    //         */
    //         $store = Store::create([
    //             'name'     => $request->storeName,
    //             'user_id'  => $user->id,
    //             'base_url' => $request->base_url,
    //             'store_hash'          => 'store-' . Str::lower(Str::random(12)),
    //             'provisioning_status' => 'pending',
    //         ]);


    //         // The central stores table is the only store table.
    //         // Reuse this record and set legacy_store_id to its own primary ID.
    //         $central->table('stores')
    //             ->where('id', $store->id)
    //             ->update([
    //                 'legacy_store_id' => $store->id,
    //                 'updated_at'      => now(),
    //             ]);

    //         $registryStore = app(StoreRegistryService::class)
    //             ->registerPendingStore($store, (int) $user->id);

    //         $registryStore = app(TenantProvisioningService::class)
    //             ->provisionDatabase((int) $registryStore->id);

    //         $registryStoreId = (int) $registryStore->id;

    //         // Associate the owner with the central registry store.
    //         $membershipExists = $central->table('store_user')
    //             ->where('user_id', $user->id)
    //             ->where('store_id', $registryStoreId)
    //             ->exists();

    //         if (!$membershipExists) {
    //             $central->table('store_user')->insert([
    //                 'user_id'    => $user->id,
    //                 'store_id'   => $registryStoreId,
    //                 'created_at' => now(),
    //                 'updated_at' => now(),
    //             ]);
    //         }

    //         // Assign all central permissions to the owner for this store.
    //         $allPermissions = Permission::on('central')->get();

    //         $permissionRows = [];

    //         foreach ($allPermissions as $permission) {
    //             $alreadyAssigned = $central->table('user_permissions')
    //                 ->where('user_id', $user->id)
    //                 ->where('permission_id', $permission->id)
    //                 ->where('store_id', $registryStoreId)
    //                 ->exists();

    //             if (!$alreadyAssigned) {
    //                 $permissionRows[] = [
    //                     'user_id'       => $user->id,
    //                     'permission_id' => $permission->id,
    //                     'store_id'      => $registryStoreId,
    //                     'created_at'    => now(),
    //                     'updated_at'    => now(),
    //                 ];
    //             }
    //         }

    //         if ($permissionRows) {
    //             $central->table('user_permissions')->insert($permissionRows);
    //         }

    //         $central->commit();

    //         $userPermissions = $allPermissions
    //             ->sortBy('sort_order')
    //             ->groupBy('group')
    //             ->map(function ($items, $group) {
    //                 return [
    //                     'group' => $group,
    //                     'permissions' => $items->map(function ($p) {
    //                         return [
    //                             'id'    => $p->id,
    //                             'name'  => $p->name,
    //                             'label' => $p->label,
    //                             'slug'  => $p->slug,
    //                         ];
    //                     })->values(),
    //                 ];
    //             })->values();

    //         try {
    //             Mail::to($user->email)->send(
    //                 new UserRegistrationMail($user, $store->id)
    //             );

    //             $adminEmail = env(
    //                 'MAIL_FROM_SB_ADMIN',
    //                 'hkinza575@gmail.com'
    //             );

    //             if ($adminEmail) Mail::to($adminEmail)->send(
    //                 new UserRegistrationMail($user, $store->id)
    //             );
    //         } catch (\Throwable $mailError) {
    //             Log::error('REGISTRATION EMAIL FAILED', [
    //                 'error'      => $mailError->getMessage(),
    //                 'user_email' => $user->email,
    //             ]);
    //         }

    //         $token = $user->createToken('auth_token', ['*'], now()->addDay())->plainTextToken; // bounded like a login token
    //         $expireAt = Carbon::now()->addDays(1)->format('Y-m-d H:i:s');

    //         return response()->json([
    //             'status'              => true,
    //             'message'             => $existingUser
    //                 ? 'New store created successfully for existing owner'
    //                 : 'Store owner registered successfully',
    //             'token'               => $token,
    //             'expireAt'            => $expireAt,
    //             'user'                => new UserResource($user),
    //             'store'               => $store,
    //             'permissions'         => $userPermissions,
    //             'isOwner'             => true,
    //             'store_hash'          => $registryStore->store_hash,
    //             'provisioning_status' => $registryStore->provisioning_status,
    //         ], 201);

    //     } catch (\Throwable $e) {
    //         if ($central->transactionLevel() > 0) {
    //             $central->rollBack();
    //         }

    //         Log::error('Owner/staff registration failed', [
    //             'error' => $e->getMessage(),
    //             'line'  => $e->getLine(),
    //         ]);

    //         return response()->json([
    //             'status'  => false,
    //             'message' => 'Something went wrong during registration.',
    //             'error'   => $e->getMessage(),
    //         ], 500);
    //     }
    // }


    public function registerOwner(Request $request)
    {
        $central = DB::connection('central');

        try {
            $userRole = (int) $request->input('userRole');

            // This endpoint handles owners and central staff, not customers.
            if (!in_array($userRole, [1, 3, 4, 5, 6], true)) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Customer registration must use the customer registration endpoint.',
                ], 422);
            }

            // BigCommerce role preset (Sales Staff / Sales Manager / Store
            // Administrator) fills the permissions; "custom" uses the list sent.
            if ($userRole !== 1) {
                $this->applyRolePreset($request);
            }

            // central users.phone_number is unique: a duplicate is a validation
            // error, not a 500. An existing account (same email) being given
            // access to a store keeps its own number.
            $existingCentralUserId = is_string($request->input('email'))
                ? CentralUser::on('central')->where('email', $request->input('email'))->value('id')
                : null;

            $validator = Validator::make($request->all(), [
                'role'         => ['nullable', 'string', Rule::in(Permission::ROLES)],
                'firstName'    => 'nullable|string|max:100',
                'lastName'     => 'nullable|string|max:100',
                'email'        => 'required|email',
                'phoneNumber'  => [
                    'nullable', 'string', 'max:20',
                    Rule::unique('central.users', 'phone_number')->ignore($existingCentralUserId),
                ],
                'password'     => $userRole === 1
                    ? 'required|string|min:6'
                    : 'nullable|string|min:6',
                'companyName'  => 'nullable|string|max:255',
                'addressLine1' => 'nullable|string|max:255',
                'addressLine2' => 'nullable|string|max:255',
                'suburb'       => 'nullable|string|max:255',
                'country'      => 'nullable|string|max:100',
                'state'        => 'nullable|string|max:100',
                'zip'          => 'nullable|string|max:20',
                'storeName'    => 'nullable|string|max:255',
                'businessSize' => 'nullable|string|max:100',
                'region'       => 'nullable|string|max:100',
                'userRole'     => 'required|integer|in:1,3,4,5,6',
                'base_url'     => 'nullable|string|max:255',
                'permissions'  => $userRole === 1
                    ? 'nullable|array'
                    : 'required|array|min:1',
                'permissions.*' => [
                    'required',
                    'integer',
                    'distinct',
                    'exists:central.permissions,id',
                ],
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Validation errors',
                    'errors'  => $validator->errors(),
                ], 422);
            }

            /*
            |--------------------------------------------------------------------------
            | Resolve central store for roles 3–6
            |--------------------------------------------------------------------------
            */

            $registryStore = null;
            $registryStoreId = null;
            $legacyStoreId = null;

            if ($userRole !== 1) {
                $storeHash = $request->header('x-store-hash')
                    ?: $request->header('store_hash')
                    ?: $request->header('storeHash');

                if (!$storeHash) {
                    return response()->json([
                        'status'  => false,
                        'message' => 'The x-store-hash header is required.',
                    ], 400);
                }

                $registryStore = $central->table('stores')
                    ->where('store_hash', $storeHash)
                    ->where('provisioning_status', 'active')
                    ->first();

                if (!$registryStore) {
                    return response()->json([
                        'status'  => false,
                        'message' => 'Store not found or not active.',
                    ], 404);
                }

                // Central tables (store_user, user_permissions) use the
                // central registry ID; login, tenant.dashboard and
                // permission checks all read it (TEN-013).
                $registryStoreId = (int) $registryStore->id;

                // Legacy ID is still required by StoreAccessMail.
                $legacyStoreId = (int) (
                    $registryStore->legacy_store_id ?? 0
                );

                if (!$legacyStoreId) {
                    $central->rollBack();

                    return response()->json([
                        'status'  => false,
                        'message' => 'The store does not have a valid legacy_store_id.',
                    ], 422);
                }
            }

            /*
            |--------------------------------------------------------------------------
            | CENTRAL STAFF REGISTRATION: roles 3–6
            |--------------------------------------------------------------------------
            */

            if ($userRole !== 1) {
                // BigCommerce: only the store owner or a user with Add Users
                // can create store users.
                if ($denied = $this->denyStaffCreationUnlessAllowed($registryStoreId, (array) $request->input('permissions', []))) {
                    return $denied;
                }

                $central->beginTransaction();

                $existingUser = CentralUser::on('central')
                    ->where('email', $request->email)
                    ->first();

                if ($existingUser && (int) $existingUser->userRole === 2) {
                    $central->rollBack();

                    return response()->json([
                        'status'  => false,
                        'message' => 'This email already belongs to a customer.',
                    ], 422);
                }

                if ($existingUser) {
                    $membershipExists = $central->table('store_user')
                        ->where('user_id', $existingUser->id)
                        ->where('store_id', $registryStoreId)
                        ->exists();

                    if ($membershipExists) {
                        $central->rollBack();

                        return response()->json([
                            'status'  => false,
                            'message' => 'This user already has access to this store.',
                        ], 409);
                    }

                    $user = $existingUser;
                } else {
                    // Use only fields confirmed to belong to central.users.
                    $user = CentralUser::on('central')->create([
                        'name'         => trim(
                            $request->firstName . ' ' . ($request->lastName ?? '')
                        ),
                        'email'        => $request->email,
                        'password'     => bcrypt(Str::random(32)),
                        'userRole'     => $userRole,
                        'phone_number' => $request->phoneNumber,
                    ]);
                }

                // Store membership belongs in the central pivot table.
                $central->table('store_user')->insert([
                    'user_id'    => $user->id,
                    'store_id'   => $registryStoreId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                $permissionIds = array_values(array_unique(
                    array_map('intval', $request->input('permissions', []))
                ));

                $permissionRows = [];

                foreach ($permissionIds as $permissionId) {
                    $permissionRows[] = [
                        'user_id'       => $user->id,
                        'permission_id' => $permissionId,
                        'store_id'      => $registryStoreId,
                        'created_at'    => now(),
                        'updated_at'    => now(),
                    ];
                }

                if ($permissionRows) {
                    $central->table('user_permissions')->insert($permissionRows);
                }

                $central->commit();


                try {
                    // The link sets the password through this store: a
                    // store-bound central token and storeHash in the link.
                    $accessStore = $this->centralStoreForHash($registryStore->store_hash ?? null);
                    $resetLink = $this->adminResetLink($user, $accessStore);

                    Mail::to($user->email)->send(
                        new StoreAccessMail(
                            $user->name,
                            $user->email,
                            $resetLink,
                            $accessStore
                        )
                    );
                } catch (\Throwable $mailError) {
                    Log::error('CENTRAL STAFF ACCESS EMAIL FAILED', [
                        'error' => $mailError->getMessage(),
                        'email' => $user->email,
                    ]);
                }


                $userPermissions = Permission::on('central')
                    ->whereIn('id', $permissionIds)
                    ->orderBy('group')
                    ->orderBy('sort_order')
                    ->get()
                    ->groupBy('group')
                    ->map(function ($items, $group) {
                        return [
                            'group' => $group,
                            'permissions' => $items->map(function ($p) {
                                return [
                                    'id'    => $p->id,
                                    'name'  => $p->name,
                                    'label' => $p->label,
                                    'slug'  => $p->slug,
                                ];
                            })->values(),
                        ];
                    })->values();

                // The invited user signs in themselves (store access email). The
                // inviter never receives a token for the account they added.
                $token = null;

                $publicStore = [
                    'id'         => $registryStore->id,
                    'name'       => $registryStore->name,
                    'base_url'   => $registryStore->base_url ?? null,
                    'created_at' => $registryStore->created_at,
                    'updated_at' => $registryStore->updated_at,
                ];

                return response()->json([
                    'status'      => true,
                    'message'     => $existingUser
                        ? 'Existing user added to store with permissions. Store access email sent.'
                        : 'Staff user registered successfully. Store access email sent.',
                    'token'       => $token,
                    'expireAt'    => null,
                    'user'        => new UserResource($user),
                    'store'       => $publicStore,
                    'stores'      => [$publicStore],
                    'permissions' => $userPermissions,
                    'isOwner'     => false,
                ], 201);
            }

            /*
            |--------------------------------------------------------------------------
            | STORE OWNER REGISTRATION: role 1
            |--------------------------------------------------------------------------
            */

            $central->beginTransaction();

            $existingUser = CentralUser::on('central')
                ->where('email', $request->email)
                ->first();

            if ($existingUser) {
                if ((int) $existingUser->userRole !== 1) {
                    $central->rollBack();

                    return response()->json([
                        'status'  => false,
                        'message' => 'This email is already registered with another role.',
                    ], 422);
                }

                if (!Hash::check($request->password, $existingUser->password)) {
                    $central->rollBack();

                    return response()->json([
                        'status'  => false,
                        'message' => 'Invalid password. For additional stores use the original registration password.',
                    ], 401);
                }

                $user = $existingUser;
            } else {
                // No store_id or store-detail fields are written to central.users.
                $user = CentralUser::on('central')->create([
                    'name'         => trim(
                        $request->firstName . ' ' . ($request->lastName ?? '')
                    ),
                    'email'        => $request->email,
                    'password'     => bcrypt($request->password),
                    'userRole'     => 1,
                    'phone_number' => $request->phoneNumber,
                ]);
            }

            /*
            * Keep the original Store model behavior.
            * StoreRegistryService remains responsible for registry registration.
            */
            $store = Store::create([
                'name'     => $request->storeName,
                'user_id'  => $user->id,
                'base_url' => $request->base_url,
            ]);

            $registryStore = app(StoreRegistryService::class)
                ->registerPendingStore($store, (int) $user->id);

            $registryStore = app(TenantProvisioningService::class)
                ->provisionDatabase((int) $registryStore->id);

            // Central tables use the central registry ID (TEN-013).
            $registryStoreId = (int) $registryStore->id;

            $legacyStoreId = (int) (
                $registryStore->legacy_store_id ?? 0
            );

            if (!$registryStoreId || !$legacyStoreId) {
                $central->rollBack();

                return response()->json([
                    'status'  => false,
                    'message' => 'The store does not have a valid legacy_store_id.',
                ], 422);
            }

            // Associate the owner with the central registry store.
            $membershipExists = $central->table('store_user')
                ->where('user_id', $user->id)
                ->where('store_id', $registryStoreId)
                ->exists();

            if (!$membershipExists) {
                $central->table('store_user')->insert([
                    'user_id'    => $user->id,
                    'store_id'   => $registryStoreId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            // Assign all central permissions to the owner for this store.
            $allPermissions = Permission::on('central')->get();

            $permissionRows = [];

            foreach ($allPermissions as $permission) {
                $alreadyAssigned = $central->table('user_permissions')
                    ->where('user_id', $user->id)
                    ->where('permission_id', $permission->id)
                    ->where('store_id', $registryStoreId)
                    ->exists();

                if (!$alreadyAssigned) {
                    $permissionRows[] = [
                        'user_id'       => $user->id,
                        'permission_id' => $permission->id,
                        'store_id'      => $registryStoreId,
                        'created_at'    => now(),
                        'updated_at'    => now(),
                    ];
                }
            }

            if ($permissionRows) {
                $central->table('user_permissions')->insert($permissionRows);
            }

            $central->commit();

            $userPermissions = $allPermissions
                ->sortBy('sort_order')
                ->groupBy('group')
                ->map(function ($items, $group) {
                    return [
                        'group' => $group,
                        'permissions' => $items->map(function ($p) {
                            return [
                                'id'    => $p->id,
                                'name'  => $p->name,
                                'label' => $p->label,
                                'slug'  => $p->slug,
                            ];
                        })->values(),
                    ];
                })->values();

            try {
                Mail::to($user->email)->send(
                    new UserRegistrationMail($user, $store->id)
                );

                $adminEmail = config('mail.admin_notification_address');

                if ($adminEmail) Mail::to($adminEmail)->send(
                    new UserRegistrationMail($user, $store->id)
                );
            } catch (\Throwable $mailError) {
                Log::error('REGISTRATION EMAIL FAILED', [
                    'error'      => $mailError->getMessage(),
                    'user_email' => $user->email,
                ]);
            }

            $token = $user->createToken('auth_token', ['*'], now()->addDay())->plainTextToken; // bounded like a login token
            $expireAt = Carbon::now()->addDays(1)->format('Y-m-d H:i:s');

            return response()->json([
                'status'              => true,
                'message'             => $existingUser
                    ? 'New store created successfully for existing owner'
                    : 'Store owner registered successfully',
                'token'               => $token,
                'expireAt'            => $expireAt,
                'user'                => new UserResource($user),
                'store'               => $store,
                'permissions'         => $userPermissions,
                'isOwner'             => true,
                'store_hash'          => $registryStore->store_hash,
                'provisioning_status' => $registryStore->provisioning_status,
            ], 201);
        } catch (\Throwable $e) {
            if ($central->transactionLevel() > 0) {
                $central->rollBack();
            }

            // A concurrent duplicate (email / phone / membership) that passed
            // validation: a controlled conflict, not a 500 with SQL details.
            if ($duplicate = $this->duplicateRegistrationResponse($e)) {
                return $duplicate;
            }

            Log::error('Owner/staff registration failed', [
                'error' => $e->getMessage(),
                'line'  => $e->getLine(),
            ]);
            report($e);

            return response()->json([
                'status'  => false,
                'message' => 'Something went wrong during registration.',
            ], 500);
        }
    }



    // public function registerOwner(Request $request)
    // {
    //     try {
    //         // This endpoint is exclusively for owner registration.
    //         $validator = Validator::make($request->all(), [
    //             'firstName'    => 'required|string|max:100',
    //             'lastName'     => 'nullable|string|max:100',
    //             'email'        => 'required|email',
    //             'phoneNumber'  => 'nullable|string|max:20',
    //             'password'     => 'required|string|min:6',
    //             'companyName'  => 'nullable|string|max:255',
    //             'addressLine1' => 'nullable|string|max:255',
    //             'addressLine2' => 'nullable|string|max:255',
    //             'suburb'       => 'nullable|string|max:255',
    //             'country'      => 'nullable|string|max:100',
    //             'state'        => 'nullable|string|max:100',
    //             'zip'          => 'nullable|string|max:20',
    //             'storeName'    => 'nullable|string|max:255',
    //             'businessSize' => 'nullable|string|max:100',
    //             'region'       => 'nullable|string|max:100',
    //             'userRole'     => 'required|integer|in:1',
    //             'base_url'     => 'nullable|string|max:255',
    //         ]);

    //         if ($validator->fails()) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Validation errors',
    //                 'errors'  => $validator->errors(),
    //             ], 422);
    //         }

    //         DB::beginTransaction();

    //         // Check whether this email already belongs to an owner.
    //         $existingUser = User::where('email', $request->email)->first();

    //         if ($existingUser) {
    //             if ($existingUser->userRole != 1) {
    //                 DB::rollBack();

    //                 return response()->json([
    //                     'status'  => false,
    //                     'message' => 'This email is already registered as a customer.',
    //                 ], 422);
    //             }

    //             if (!Hash::check($request->password, $existingUser->password)) {
    //                 DB::rollBack();

    //                 return response()->json([
    //                     'status'  => false,
    //                     'message' => 'Invalid password. For additional stores use the original registration password.',
    //                 ], 401);
    //             }

    //             // Create an additional store for the existing owner.
    //             $store = Store::create([
    //                 'name'     => $request->storeName,
    //                 'user_id'  => $existingUser->id,
    //                 'base_url' => $request->base_url,
    //             ]);

    //             $registryStore = app(StoreRegistryService::class)
    //                 ->registerPendingStore($store, (int) $existingUser->id);

    //             $registryStore = app(TenantProvisioningService::class)
    //                 ->provisionDatabase((int) $registryStore->id);

    //             // Assign all permissions to this owner for the new store.
    //             $allPermissions = Permission::all();
    //             $inserts = [];

    //             foreach ($allPermissions as $perm) {
    //                 $inserts[] = [
    //                     'user_id'       => $existingUser->id,
    //                     'permission_id' => $perm->id,
    //                     'store_id'      => $store->id,
    //                     'created_at'    => now(),
    //                     'updated_at'    => now(),
    //                 ];
    //             }

    //             if (!empty($inserts)) {
    //                 DB::table('user_permissions')->insert($inserts);
    //             }

    //             DB::commit();

    //             $userPermissions = Permission::orderBy('group')
    //                 ->orderBy('sort_order')
    //                 ->get()
    //                 ->groupBy('group')
    //                 ->map(function ($items, $group) {
    //                     return [
    //                         'group' => $group,
    //                         'permissions' => $items->map(function ($p) {
    //                             return [
    //                                 'id'    => $p->id,
    //                                 'name'  => $p->name,
    //                                 'label' => $p->label,
    //                                 'slug'  => $p->slug,
    //                             ];
    //                         })->values(),
    //                     ];
    //                 })->values();

    //             try {
    //                 Mail::to($existingUser->email)->send(
    //                     new UserRegistrationMail($existingUser, $store->id)
    //                 );

    //                 $adminEmail = env(
    //                     'MAIL_FROM_SB_ADMIN',
    //                     'hkinza575@gmail.com'
    //                 );

    //                 if ($adminEmail) Mail::to($adminEmail)->send(
    //                     new UserRegistrationMail($existingUser, $store->id)
    //                 );
    //             } catch (\Exception $mailError) {
    //                 Log::error('REGISTRATION EMAIL FAILED', [
    //                     'error'      => $mailError->getMessage(),
    //                     'user_email' => $existingUser->email,
    //                 ]);
    //             }

    //             $token = $existingUser->createToken('auth_token')->plainTextToken;
    //             $expireAt = Carbon::now()->addDays(1)->format('Y-m-d H:i:s');

    //             return response()->json([
    //                 'status'              => true,
    //                 'message'             => 'New store created successfully for existing owner',
    //                 'token'               => $token,
    //                 'expireAt'            => $expireAt,
    //                 'user'                => new UserResource($existingUser),
    //                 'store'               => $store,
    //                 'permissions'         => $userPermissions,
    //                 'isOwner'             => true,
    //                 'store_hash'          => $registryStore->store_hash,
    //                 'provisioning_status' => $registryStore->provisioning_status,
    //             ], 201);
    //         }

    //         // First-time owner registration.
    //         $user = User::create([
    //             'name'          => $request->firstName . ' ' . $request->lastName,
    //             'email'         => $request->email,
    //             'password'      => bcrypt($request->password),
    //             'userRole'      => 1,
    //             'phone_number'  => $request->phoneNumber,
    //             'store_name'    => $request->storeName,
    //             'base_url'      => $request->base_url,
    //             'business_size' => $request->businessSize,
    //             'region'        => $request->region,
    //             'store_id'      => null,
    //             'customer_id'   => null,
    //         ]);

    //         $store = Store::create([
    //             'name'     => $request->storeName,
    //             'user_id'  => $user->id,
    //             'base_url' => $request->base_url,
    //         ]);

    //         $registryStore = app(StoreRegistryService::class)
    //             ->registerPendingStore($store, (int) $user->id);

    //         $registryStore = app(TenantProvisioningService::class)
    //             ->provisionDatabase((int) $registryStore->id);

    //         $user->store_id = $store->id;
    //         $user->save();

    //         // Assign all permissions to the owner.
    //         $allPermissions = Permission::all();
    //         $inserts = [];

    //         foreach ($allPermissions as $perm) {
    //             $inserts[] = [
    //                 'user_id'       => $user->id,
    //                 'permission_id' => $perm->id,
    //                 'store_id'      => $store->id,
    //                 'created_at'    => now(),
    //                 'updated_at'    => now(),
    //             ];
    //         }

    //         if (!empty($inserts)) {
    //             DB::table('user_permissions')->insert($inserts);
    //         }

    //         DB::commit();

    //         $userPermissions = Permission::orderBy('group')
    //             ->orderBy('sort_order')
    //             ->get()
    //             ->groupBy('group')
    //             ->map(function ($items, $group) {
    //                 return [
    //                     'group' => $group,
    //                     'permissions' => $items->map(function ($p) {
    //                         return [
    //                             'id'    => $p->id,
    //                             'name'  => $p->name,
    //                             'label' => $p->label,
    //                             'slug'  => $p->slug,
    //                         ];
    //                     })->values(),
    //                 ];
    //             })->values();

    //         try {
    //             Mail::to($user->email)->send(
    //                 new UserRegistrationMail($user, $store->id)
    //             );

    //             $adminEmail = env(
    //                 'MAIL_FROM_SB_ADMIN',
    //                 'hkinza575@gmail.com'
    //             );

    //             if ($adminEmail) Mail::to($adminEmail)->send(
    //                 new UserRegistrationMail($user, $store->id)
    //             );
    //         } catch (\Exception $mailError) {
    //             Log::error('REGISTRATION EMAIL FAILED', [
    //                 'error'      => $mailError->getMessage(),
    //                 'user_email' => $user->email,
    //             ]);
    //         }

    //         $token = $user->createToken('auth_token', ['*'], now()->addDay())->plainTextToken; // bounded like a login token
    //         $expireAt = Carbon::now()->addDays(1)->format('Y-m-d H:i:s');

    //         return response()->json([
    //             'status'              => true,
    //             'message'             => 'Store owner registered successfully',
    //             'token'               => $token,
    //             'expireAt'            => $expireAt,
    //             'user'                => new UserResource($user),
    //             'store'               => $store,
    //             'permissions'         => $userPermissions,
    //             'isOwner'             => true,
    //             'store_hash'          => $registryStore->store_hash,
    //             'provisioning_status' => $registryStore->provisioning_status,
    //         ], 201);

    //     } catch (\Throwable $e) {
    //         if (DB::transactionLevel() > 0) {
    //             DB::rollBack();
    //         }

    //         Log::error('Owner registration failed', [
    //             'error' => $e->getMessage(),
    //             'line'  => $e->getLine(),
    //         ]);

    //         return response()->json([
    //             'status'  => false,
    //             'message' => 'Something went wrong during registration.',
    //             'error'   => $e->getMessage(),
    //         ], 500);
    //     }
    // }


    public function register(Request $request)
    {
        try {
            /*
            |--------------------------------------------------------------------------
            | 1. Resolve store using store hash
            |--------------------------------------------------------------------------
            */

            $storeHash = $request->header('x-store-hash')
                ?: $request->header('store_hash')
                ?: $request->header('storeHash');

            if (!$storeHash) {
                return response()->json([
                    'status'  => false,
                    'message' => 'The store-hash header is required.',
                ], 400);
            }

            // Always resolve the store from the central registry.
            $registryStore = DB::connection('central')
                ->table('stores')
                ->where('store_hash', $storeHash)
                ->first();

            if (!$registryStore) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Invalid store hash.',
                ], 404);
            }

            if ($registryStore->provisioning_status !== 'active') {
                return response()->json([
                    'status'  => false,
                    'message' => 'The store is not active.',
                ], 409);
            }

            // Keep the IDs separate.
            $registryStoreId = (int) $registryStore->id;
            $legacyStoreId = (int) $registryStore->legacy_store_id;

            if ($legacyStoreId <= 0) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Legacy store ID is missing or invalid.',
                ], 422);
            }

            /*
            |--------------------------------------------------------------------------
            | 2. Determine registration type
            |--------------------------------------------------------------------------
            */

            $userRole = (int) $request->input('userRole');

            $isSubUser = $userRole === 1;
            $isStaffUser = $userRole >= 3;
            $isCustomer = $userRole === 2;

            if (!$isSubUser && !$isStaffUser && !$isCustomer) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Invalid user role for store registration.',
                ], 422);
            }

            $isStaffRegistration = $isSubUser || $isStaffUser;

            // Expand the preset before the Add Users / grant-authority check.
            if ($isStaffRegistration) {
                $this->applyRolePreset($request);
            }

            // BigCommerce: only the store owner or a user with Add Users can
            // create store users. Customer self-registration stays public.
            if ($isStaffRegistration) {
                if ($denied = $this->denyStaffCreationUnlessAllowed($registryStoreId, (array) $request->input('permissions', []))) {
                    return $denied;
                }
            }

            /*
            |--------------------------------------------------------------------------
            | 3. Validation
            |--------------------------------------------------------------------------
            */

            $emailRules = ['required', 'email'];

            $emailRules[] = Rule::unique('users', 'email')
                ->where(function ($query) use (
                    $registryStoreId,
                    $legacyStoreId,
                    $isCustomer
                ) {
                    return $query->where(
                        'store_id',
                        $isCustomer ? $legacyStoreId : $registryStoreId
                    );
                });

            // Staff and owners are central users, whose phone_number is unique;
            // the same person (same email) keeps their own number.
            $phoneRules = ['nullable', 'string', 'max:20'];
            if (!$isCustomer) {
                $existingCentralUserId = is_string($request->input('email'))
                    ? CentralUser::on('central')->where('email', $request->input('email'))->value('id')
                    : null;
                $phoneRules[] = Rule::unique('central.users', 'phone_number')->ignore($existingCentralUserId);
            }

            $validator = Validator::make($request->all(), [
                'role'          => ['nullable', 'string', Rule::in(Permission::ROLES)],
                'firstName'     => 'nullable|string|max:100',
                'lastName'      => 'nullable|string|max:100',
                'email'         => $emailRules,
                'phoneNumber'   => $phoneRules,

                // Customers: the same rule as every other new customer
                // password (reset, account settings): at least 8 characters.
                'password'      => $isStaffRegistration
                    ? 'nullable|string|min:6'
                    : 'required|string|min:8',

                'companyName'   => 'nullable|string|max:255',
                'addressLine1'  => 'nullable|string|max:255',
                'addressLine2'  => 'nullable|string|max:255',
                'suburb'        => 'nullable|string|max:255',
                // camelCase alias of `suburb` (the city); `suburb` wins when both are sent.
                'city'          => 'nullable|string|max:255',
                'country'       => 'nullable|string|max:100',
                'state'         => 'nullable|string|max:100',
                'zip'           => 'nullable|string|max:20',
                'storeName'     => 'nullable|string|max:255',
                'businessSize'  => 'nullable|string|max:100',
                'region'        => 'nullable|string|max:100',

                // Customer registration is always role 2.
                'userRole'      => $isCustomer
                    ? 'required|integer|in:2'
                    : 'required|integer|exists:central.roles,user_role_id',

                'permissions'   => $isStaffRegistration
                    ? 'required|array|min:1'
                    : 'nullable',

                // distinct: a repeated id would hit the unique index (500).
                'permissions.*' => 'distinct|exists:central.permissions,id',
                'base_url'      => 'nullable|string|max:255',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Validation errors',
                    'errors'  => $validator->errors(),
                ], 422);
            }

            /*
            |--------------------------------------------------------------------------
            | 4. Staff / sub-user registration
            |--------------------------------------------------------------------------
            */

            if ($isStaffRegistration) {
                $central = DB::connection('central');
                $central->beginTransaction();

                $existingUser = CentralUser::where('email', $request->email)
                    ->where('userRole', '!=', 2)
                    ->first();

                if ($existingUser) {
                    // Store access is central store_user membership (what
                    // tenant.dashboard checks), not permission rows.
                    $alreadyInStore = DB::connection('central')
                        ->table('store_user')
                        ->where('user_id', $existingUser->id)
                        ->where('store_id', $registryStoreId)
                        ->exists();

                    if ($alreadyInStore) {
                        $central->rollBack();

                        return response()->json([
                            'status'  => false,
                            'message' => 'This user already has access to this store.',
                        ], 409);
                    }

                    $inserts = [];

                    foreach (array_unique(array_map('intval', $request->permissions)) as $permissionId) {
                        $inserts[] = [
                            'user_id'       => $existingUser->id,
                            'permission_id' => $permissionId,
                            'store_id'      => $registryStoreId,
                            'created_at'    => now(),
                            'updated_at'    => now(),
                        ];
                    }

                    $central->table('user_permissions')->insert($inserts);
                    // Membership, so the dashboard admits this user to the store.
                    $central->table('store_user')->insert([
                        'user_id' => $existingUser->id, 'store_id' => $registryStoreId,
                        'created_at' => now(), 'updated_at' => now(),
                    ]);

                    $central->commit();

                    try {
                        // Store-bound link for the store access was granted to
                        // (never the central stores.id as a store ID).
                        $accessStore = $this->centralStoreForHash($registryStore->store_hash ?? null);
                        $resetLink = $this->adminResetLink($existingUser, $accessStore);

                        Mail::to($existingUser->email)->send(
                            new StoreAccessMail(
                                $existingUser->name,
                                $existingUser->email,
                                $resetLink,
                                $accessStore
                            )
                        );
                    } catch (\Throwable $mailError) {
                        Log::error('STAFF STORE ACCESS EMAIL FAILED', [
                            'error' => $mailError->getMessage(),
                            'email' => $existingUser->email,
                        ]);
                    }

                    $userPermissions = Permission::on('central')->whereIn(
                        'id',
                        $request->permissions
                    )
                        ->orderBy('group')
                        ->orderBy('sort_order')
                        ->get()
                        ->groupBy('group')
                        ->map(function ($items, $group) {
                            return [
                                'group' => $group,
                                'permissions' => $items->map(function ($permission) {
                                    return [
                                        'id'    => $permission->id,
                                        'name'  => $permission->name,
                                        'label' => $permission->label,
                                        'slug'  => $permission->slug,
                                    ];
                                })->values(),
                            ];
                        })->values();

                    $storeIds = DB::connection('central')
                        ->table('user_permissions')
                        ->where('user_id', $existingUser->id)
                        ->distinct()
                        ->pluck('store_id');

                    $allStores = Store::on('central')->whereIn('id', $storeIds)->get();

                    // Never a token for an existing account: the inviter would
                    // be signed in as that person (on every store they belong to).
                    $token = null;
                    $expireAt = null;

                    return response()->json([
                        'status'      => true,
                        'message'     => 'Existing user added to store with permissions. Store access email sent.',
                        'token'       => $token,
                        'expireAt'    => $expireAt,
                        'user'        => new UserResource($existingUser),
                        'store'       => Store::find($registryStoreId),
                        'stores'      => $allStores,
                        'permissions' => $userPermissions,
                        'isOwner'     => false,
                    ], 201);
                }

                $user = CentralUser::create([
                    'name'          => trim($request->firstName . ' ' . $request->lastName),
                    'email'         => $request->email,
                    'password'      => bcrypt(Str::random(16)),
                    'userRole'      => $userRole,
                    'phone_number'  => $request->phoneNumber,
                ]);

                $inserts = [];

                foreach (array_unique(array_map('intval', $request->permissions)) as $permissionId) {
                    $inserts[] = [
                        'user_id'       => $user->id,
                        'permission_id' => $permissionId,
                        'store_id'      => $registryStoreId,
                        'created_at'    => now(),
                        'updated_at'    => now(),
                    ];
                }

                $central->table('user_permissions')->insert($inserts);
                // Membership, so the dashboard admits this user to the store.
                $central->table('store_user')->insert([
                    'user_id' => $user->id, 'store_id' => $registryStoreId,
                    'created_at' => now(), 'updated_at' => now(),
                ]);

                $central->commit();

                try {
                    // Store-bound link for the store access was granted to
                    // (never the central stores.id as a store ID).
                    $accessStore = $this->centralStoreForHash($registryStore->store_hash ?? null);
                    $resetLink = $this->adminResetLink($user, $accessStore);

                    Mail::to($user->email)->send(
                        new StoreAccessMail(
                            $request->firstName,
                            $user->email,
                            $resetLink,
                            $accessStore
                        )
                    );
                } catch (\Throwable $mailError) {
                    Log::error('STAFF STORE ACCESS EMAIL FAILED', [
                        'error' => $mailError->getMessage(),
                        'email' => $user->email,
                    ]);
                }

                $userPermissions = Permission::on('central')->whereIn(
                    'id',
                    $request->permissions
                )
                    ->orderBy('group')
                    ->orderBy('sort_order')
                    ->get()
                    ->groupBy('group')
                    ->map(function ($items, $group) {
                        return [
                            'group' => $group,
                            'permissions' => $items->map(function ($permission) {
                                return [
                                    'id'    => $permission->id,
                                    'name'  => $permission->name,
                                    'label' => $permission->label,
                                    'slug'  => $permission->slug,
                                ];
                            })->values(),
                        ];
                    })->values();

                // The invited user signs in themselves; no token for the inviter.
                $token = null;
                $expireAt = null;

                return response()->json([
                    'status'      => true,
                    'message'     => 'Staff user registered successfully. Store access email sent.',
                    'token'       => $token,
                    'expireAt'    => $expireAt,
                    'user'        => new UserResource($user),
                    'store'       => Store::find($registryStoreId),
                    'stores'      => [Store::find($registryStoreId)],
                    'permissions' => $userPermissions,
                    'isOwner'     => false,
                ], 201);
            }

            /*
            |--------------------------------------------------------------------------
            | 5. Customer registration (tenant database)
            |--------------------------------------------------------------------------
            */

            DB::connection('tenant')->beginTransaction();

            $city = $request->input('suburb') ?? $request->input('city');

            // Guest checkouts are NOT claimed at registration. The email is
            // unverified, and place-order now keeps every guest checkout of an
            // email on one unlinked customer row (GuestCheckoutCustomerResolver),
            // so converting that row would hand all of someone's guest orders
            // (addresses, items) to whoever registers with their address.
            // Guest orders stay readable through order-detail (order number +
            // email or X-Session-ID). Linking them to the account needs email
            // verification first (business decision).
            $user = User::create([
                'name'          => trim($request->firstName . ' ' . $request->lastName),
                'email'         => $request->email,
                'password'      => bcrypt($request->password),
                'userRole'      => 2,
                'phone_number'  => $request->phoneNumber,
                'store_name'    => $request->storeName,
                'business_size' => $request->businessSize,
                'region'        => $request->region,
                'store_id'      => $legacyStoreId,
            ]);

            $customer = Customer::create([
                'store_id'              => $legacyStoreId,
                'first_name'            => $request->firstName,
                'last_name'             => $request->lastName,
                'email'                 => $request->email,
                'phone'                 => $request->phoneNumber,
                'company_name'          => $request->companyName,
                'address'               => $request->addressLine1,
                'address_line_2'        => $request->addressLine2,
                'city'                  => $city,
                'country'               => $request->country,
                'state'                 => $request->state,
                'zip'                   => $request->zip,
                'store_credit'          => 0,
                'receive_review_emails' => false,
                'force_password_reset'  => false,
            ]);

            $user->customer_id = $customer->id;
            $user->save();

            DB::connection('tenant')->commit();

            try {
                // Customer copy follows the store's "account_created" template toggle; admin copy always sent.
                if (app(TransactionalEmailService::class)->isEnabled($legacyStoreId, 'account_created')) {
                    Mail::to($user->email)->send(
                        new UserRegistrationMail($user, $legacyStoreId)
                    );
                }

                $adminEmail = config('mail.admin_notification_address');

                if ($adminEmail) Mail::to($adminEmail)->send(
                    new UserRegistrationMail($user, $legacyStoreId)
                );
            } catch (\Throwable $mailError) {
                Log::error('REGISTRATION EMAIL FAILED', [
                    'error'      => $mailError->getMessage(),
                    'user_email' => $user->email,
                ]);
            }

            $token = $user->createToken('auth_token', ['*'], now()->addDay())->plainTextToken; // bounded like a login token
            $expireAt = Carbon::now()->addDays(1)->format('Y-m-d H:i:s');

            return response()->json([
                'status'      => true,
                'message'     => 'Customer registered successfully',
                'token'       => $token,
                'expireAt'    => $expireAt,
                'store'       => $this->storefrontStorePayload(Store::find($registryStoreId)),
                'user'        => new UserResource($user),
                'customer'    => new CustomerResource($customer),
                'permissions' => null,
                'isOwner'     => false,
            ], 201);
        } catch (\Throwable $e) {
            if (DB::connection('tenant')->transactionLevel() > 0) {
                DB::connection('tenant')->rollBack();
            }

            if (DB::connection('central')->transactionLevel() > 0) {
                DB::connection('central')->rollBack();
            }

            if ($duplicate = $this->duplicateRegistrationResponse($e)) {
                return $duplicate;
            }

            Log::error('Registration failed', [
                'error' => $e->getMessage(),
                'line'  => $e->getLine(),
            ]);
            report($e);

            return response()->json([
                'status'  => false,
                'message' => 'Something went wrong during registration.',
            ], 500);
        }
    }

    /**
     * A unique-index violation during registration (two requests racing
     * past validation): 422 naming the field, without SQL details.
     */
    private function duplicateRegistrationResponse(\Throwable $e): ?\Illuminate\Http\JsonResponse
    {
        if (!$e instanceof \Illuminate\Database\UniqueConstraintViolationException) {
            return null;
        }

        $message = $e->getMessage();
        [$field, $text] = match (true) {
            str_contains($message, 'phone_number')     => ['phoneNumber', 'The phone number has already been taken.'],
            str_contains($message, 'email')            => ['email', 'The email has already been taken.'],
            str_contains($message, 'user_permissions') => ['permissions', 'These permissions are already assigned.'],
            default                                    => ['email', 'This account already exists for this store.'],
        };

        return response()->json([
            'status'  => false,
            'message' => 'Validation errors',
            'errors'  => [$field => [$text]],
        ], 422);
    }

    /**
     * The store as returned to a storefront (register, check-token): the
     * existing snake_case keys, whitelisted, plus camelCase aliases.
     * `id` is the central registry id (unchanged contract); `storeId` is the
     * operational id (legacy_store_id when set).
     */
    private function storefrontStorePayload(object|array|null $store): ?array
    {
        if (!$store) {
            return null;
        }

        $attributes = $store instanceof \Illuminate\Database\Eloquent\Model
            ? $store->attributesToArray()
            : (array) $store;

        $payload = [];
        foreach (self::STOREFRONT_STORE_COLUMNS as $column) {
            $payload[$column] = $attributes[$column] ?? null;
        }

        if (is_string($payload['store_address'])) {
            $decoded = json_decode($payload['store_address'], true);
            $payload['store_address'] = json_last_error() === JSON_ERROR_NONE ? $decoded : $payload['store_address'];
        }

        return $payload + [
            'storeId'          => $payload['legacy_store_id'] ?? $payload['id'],
            'legacyStoreId'    => $payload['legacy_store_id'],
            'storeHash'        => $payload['store_hash'],
            'baseUrl'          => $payload['base_url'],
            'storeAddress'     => $payload['store_address'],
            'storeAddressFull' => $payload['store_address_full'],
            'addressType'      => $payload['address_type'],
            'createdAt'        => $payload['created_at'],
            'updatedAt'        => $payload['updated_at'],
        ];
    }

    // public function register(Request $request)
    // {
    //     try {
    //         $storeId = current_store_id();

    //         // Fallback headers
    //         if (!$storeId) {
    //             $storeId = $request->header('storeId')
    //                 ?: $request->header('Store-Id')
    //                 ?: $request->header('X-Store-Id');
    //         }
    //         if ($storeId) {
    //             $storeId = (int) $storeId;
    //         }

    //         $isOwnerRegistration = $request->userRole == 1 && !$storeId;
    //         $isSubUser           = $request->userRole == 1 && $storeId;
    //         $isStaffUser         = $request->userRole >= 3 && $storeId; // Sales Staff, Manager, etc.

    //         // ---------- Dynamic Email Rules ----------
    //         $emailRules = ['required', 'email'];

    //         if (!$isOwnerRegistration) {
    //             $emailRules[] = Rule::unique('users', 'email')->where(function ($query) use ($storeId) {
    //                 return $query->where('store_id', $storeId);
    //             });
    //         }

    //         $validator = Validator::make($request->all(), [
    //             'firstName'     => 'required|string|max:100',
    //             'lastName'      => 'nullable|string|max:100',
    //             'email'         => $emailRules,
    //             'phoneNumber'   => 'nullable|string|max:20',
    //             'password'      => ($isSubUser || $isStaffUser) ? 'nullable|string|min:6' : 'required|string|min:6',
    //             'companyName'   => 'nullable|string|max:255',
    //             'addressLine1'  => 'nullable|string|max:255',
    //             'addressLine2'  => 'nullable|string|max:255',
    //             'suburb'        => 'nullable|string|max:255',
    //             'country'       => 'nullable|string|max:100',
    //             'state'         => 'nullable|string|max:100',
    //             'zip'           => 'nullable|string|max:20',
    //             'storeName'     => 'nullable|string|max:255',
    //             'businessSize'  => 'nullable|string|max:100',
    //             'region'        => 'nullable|string|max:100',
    //             'userRole'      => 'required|integer|exists:roles,user_role_id',
    //             'permissions'   => ($isSubUser || $isStaffUser) ? 'required|array|min:1' : 'nullable',
    //             'permissions.*' => 'exists:permissions,id',
    //             'base_url'      => 'nullable|string|max:255',
    //         ]);

    //         if ($validator->fails()) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Validation errors',
    //                 'errors'  => $validator->errors()
    //             ], 422);
    //         }

    //         DB::beginTransaction();

    //         // ===================== OWNER REGISTRATION =====================
    //         if ($isOwnerRegistration) {

    //             $existingUser = User::where('email', $request->email)->first();

    //             // Additional Store for Existing Owner
    //             if ($existingUser) {

    //                 if ($existingUser->userRole != 1) {
    //                     return response()->json([
    //                         'status'  => false,
    //                         'message' => 'This email is already registered as a customer.',
    //                     ], 422);
    //                 }

    //                 if (!Hash::check($request->password, $existingUser->password)) {
    //                     return response()->json([
    //                         'status'  => false,
    //                         'message' => 'Invalid password. For additional stores use the original registration password.',
    //                     ], 401);
    //                 }

    //                 $store = Store::create([
    //                     'name'     => $request->storeName,
    //                     'user_id'  => $existingUser->id,
    //                     'base_url' => $request->base_url,
    //                 ]);

    //                 $registryStore = app(StoreRegistryService::class)
    //                     ->registerPendingStore($store, (int) $existingUser->id);

    //                 $registryStore = app(TenantProvisioningService::class)
    //                     ->provisionDatabase((int) $registryStore->id);

    //                 // Assign ALL permissions
    //                 $allPermissions = Permission::all();
    //                 $inserts = [];
    //                 foreach ($allPermissions as $perm) {
    //                     $inserts[] = [
    //                         'user_id'       => $existingUser->id,
    //                         'permission_id' => $perm->id,
    //                         'store_id'      => $store->id,
    //                         'created_at'    => now(),
    //                         'updated_at'    => now(),
    //                     ];
    //                 }
    //                 DB::table('user_permissions')->insert($inserts);

    //                 DB::commit();

    //                 $userPermissions = Permission::orderBy('group')
    //                     ->orderBy('sort_order')
    //                     ->get()
    //                     ->groupBy('group')
    //                     ->map(function ($items, $group) {
    //                         return [
    //                             'group' => $group,
    //                             'permissions' => $items->map(function ($p) {
    //                                 return [
    //                                     'id'    => $p->id,
    //                                     'name'  => $p->name,
    //                                     'label' => $p->label,
    //                                     'slug'  => $p->slug,
    //                                 ];
    //                             })->values(),
    //                         ];
    //                     })->values();

    //                 try {
    //                     Mail::to($existingUser->email)->send(new UserRegistrationMail($existingUser, $store->id));
    //                     $adminEmail = config('mail.admin_notification_address');
    //                     if ($adminEmail) Mail::to($adminEmail)->send(new UserRegistrationMail($existingUser, $store->id));
    //                 } catch (\Exception $mailError) {
    //                     Log::error('REGISTRATION EMAIL FAILED', [
    //                         'error'      => $mailError->getMessage(),
    //                         'user_email' => $existingUser->email,
    //                     ]);
    //                 }

    //                 $token    = $existingUser->createToken('auth_token')->plainTextToken;
    //                 $expireAt = Carbon::now()->addDays(1)->format('Y-m-d H:i:s');

    //                 return response()->json([
    //                     'status'      => true,
    //                     'message'     => 'New store created successfully for existing owner',
    //                     'token'       => $token,
    //                     'expireAt'    => $expireAt,
    //                     'user'        => new UserResource($existingUser),
    //                     'store'       => $store,
    //                     'permissions' => $userPermissions,
    //                     'isOwner'     => true,
    //                     'store_hash' => $registryStore->store_hash,
    //                     'provisioning_status' => $registryStore->provisioning_status,
    //                 ], 201);
    //             }

    //             // First Time Owner Registration
    //             $user = User::create([
    //                 'name'          => $request->firstName . ' ' . $request->lastName,
    //                 'email'         => $request->email,
    //                 'password'      => bcrypt($request->password),
    //                 'userRole'      => 1,
    //                 'phone_number'  => $request->phoneNumber,
    //                 'store_name'    => $request->storeName,
    //                 'base_url'      => $request->base_url,
    //                 'business_size' => $request->businessSize,
    //                 'region'        => $request->region,
    //                 'store_id'      => null,
    //                 'customer_id'   => null,
    //             ]);

    //             $store = Store::create([
    //                 'name'     => $request->storeName,
    //                 'user_id'  => $user->id,
    //                 'base_url' => $request->base_url,
    //             ]);

    //             $registryStore = app(StoreRegistryService::class)
    //                 ->registerPendingStore($store, (int) $user->id);

    //             $registryStore = app(TenantProvisioningService::class)
    //                 ->provisionDatabase((int) $registryStore->id);

    //             $user->store_id = $store->id;
    //             $user->save();

    //             // Assign ALL permissions
    //             $allPermissions = Permission::all();
    //             $inserts = [];
    //             foreach ($allPermissions as $perm) {
    //                 $inserts[] = [
    //                     'user_id'       => $user->id,
    //                     'permission_id' => $perm->id,
    //                     'store_id'      => $store->id,
    //                     'created_at'    => now(),
    //                     'updated_at'    => now(),
    //                 ];
    //             }
    //             DB::table('user_permissions')->insert($inserts);

    //             DB::commit();

    //             $userPermissions = Permission::orderBy('group')
    //                 ->orderBy('sort_order')
    //                 ->get()
    //                 ->groupBy('group')
    //                 ->map(function ($items, $group) {
    //                     return [
    //                         'group' => $group,
    //                         'permissions' => $items->map(function ($p) {
    //                             return [
    //                                 'id'    => $p->id,
    //                                 'name'  => $p->name,
    //                                 'label' => $p->label,
    //                                 'slug'  => $p->slug,
    //                             ];
    //                         })->values(),
    //                     ];
    //                 })->values();

    //             try {
    //                 Mail::to($user->email)->send(new UserRegistrationMail($user, $store->id));
    //                 $adminEmail = config('mail.admin_notification_address');
    //                 if ($adminEmail) Mail::to($adminEmail)->send(new UserRegistrationMail($user, $store->id));
    //             } catch (\Exception $mailError) {
    //                 Log::error('REGISTRATION EMAIL FAILED', [
    //                     'error'      => $mailError->getMessage(),
    //                     'user_email' => $user->email,
    //                 ]);
    //             }

    //             $token    = $user->createToken('auth_token')->plainTextToken;
    //             $expireAt = Carbon::now()->addDays(1)->format('Y-m-d H:i:s');

    //             return response()->json([
    //                 'status'      => true,
    //                 'message'     => 'Store owner registered successfully',
    //                 'token'       => $token,
    //                 'expireAt'    => $expireAt,
    //                 'user'        => new UserResource($user),
    //                 'store'       => $store,
    //                 'permissions' => $userPermissions,
    //                 'isOwner'     => true,
    //                 'store_hash' => $registryStore->store_hash,
    //                 'provisioning_status' => $registryStore->provisioning_status,
    //             ], 201);
    //         }

    //         // ===================== SUB-USER + STAFF REGISTRATION =====================
    //         if ($isSubUser || $isStaffUser) {

    //             $existingUser = User::where('email', $request->email)
    //                 ->where('userRole', '!=', 2)
    //                 ->first();

    //             if ($existingUser) {
    //                 $alreadyInStore = DB::table('user_permissions')
    //                     ->where('user_id', $existingUser->id)
    //                     ->where('store_id', $storeId)
    //                     ->exists();

    //                 if ($alreadyInStore) {
    //                     return response()->json([
    //                         'status'  => false,
    //                         'message' => 'This user already has access to this store.',
    //                     ], 409);
    //                 }

    //                 $inserts = [];
    //                 foreach ($request->permissions as $permId) {
    //                     $inserts[] = [
    //                         'user_id'       => $existingUser->id,
    //                         'permission_id' => $permId,
    //                         'store_id'      => $storeId,
    //                         'created_at'    => now(),
    //                         'updated_at'    => now(),
    //                     ];
    //                 }
    //                 DB::table('user_permissions')->insert($inserts);

    //                 DB::commit();

    //                 try {
    //                     $token = app('auth.password.broker')->createToken($existingUser);

    //                     $resetLink = rtrim(config('app.dashboard_url'), '/') . '/forgot-password?token=' . $token .
    //                         '&email=' . urlencode($existingUser->email);

    //                     Mail::to($existingUser->email)->send(
    //                         new StoreAccessMail(
    //                             $existingUser->name,
    //                             $existingUser->email,
    //                             $resetLink,
    //                             $storeId
    //                         )
    //                     );
    //                 } catch (\Exception $mailError) {
    //                     Log::error('STAFF STORE ACCESS EMAIL FAILED', [
    //                         'error' => $mailError->getMessage(),
    //                         'email' => $existingUser->email,
    //                     ]);
    //                 }

    //                 $userPermissions = Permission::whereIn('id', $request->permissions)
    //                     ->orderBy('group')
    //                     ->orderBy('sort_order')
    //                     ->get()
    //                     ->groupBy('group')
    //                     ->map(function ($items, $group) {
    //                         return [
    //                             'group' => $group,
    //                             'permissions' => $items->map(function ($p) {
    //                                 return [
    //                                     'id'    => $p->id,
    //                                     'name'  => $p->name,
    //                                     'label' => $p->label,
    //                                     'slug'  => $p->slug,
    //                                 ];
    //                             })->values(),
    //                         ];
    //                     })->values();

    //                 $storeIds = DB::table('user_permissions')
    //                     ->where('user_id', $existingUser->id)
    //                     ->distinct()
    //                     ->pluck('store_id');
    //                 $allStores = Store::whereIn('id', $storeIds)->get();

    //                 $token = $existingUser->createToken('auth_token')->plainTextToken;
    //                 $expireAt = Carbon::now()->addDays(1)->format('Y-m-d H:i:s');

    //                 return response()->json([
    //                     'status'      => true,
    //                     'message'     => 'Existing user added to store with permissions. Store access email sent.',
    //                     'token'       => $token,
    //                     'expireAt'    => $expireAt,
    //                     'user'        => new UserResource($existingUser),
    //                     'store'       => Store::find($storeId),
    //                     'stores'      => $allStores,
    //                     'permissions' => $userPermissions,
    //                     'isOwner'     => false,
    //                 ], 201);
    //             }

    //             // New Staff / Sub-user
    //             $user = User::create([
    //                 'name'          => $request->firstName . ' ' . $request->lastName,
    //                 'email'         => $request->email,
    //                 'password'      => bcrypt(Str::random(16)),
    //                 'userRole'      => $request->userRole,
    //                 'phone_number'  => $request->phoneNumber,
    //                 'store_name'    => $request->storeName,
    //                 'business_size' => $request->businessSize,
    //                 'region'        => $request->region,
    //                 'store_id'      => $storeId,
    //                 'customer_id'   => null,
    //             ]);

    //             $inserts = [];
    //             foreach ($request->permissions as $permId) {
    //                 $inserts[] = [
    //                     'user_id'       => $user->id,
    //                     'permission_id' => $permId,
    //                     'store_id'      => $storeId,
    //                     'created_at'    => now(),
    //                     'updated_at'    => now(),
    //                 ];
    //             }
    //             DB::table('user_permissions')->insert($inserts);

    //             DB::commit();

    //             try {
    //                 $token = app('auth.password.broker')->createToken($user);

    //                 $resetLink = rtrim(config('app.dashboard_url'), '/') . '/forgot-password?token=' . $token .
    //                     '&email=' . urlencode($user->email);

    //                 Mail::to($user->email)->send(
    //                     new StoreAccessMail(
    //                         $request->firstName,
    //                         $user->email,
    //                         $resetLink,
    //                         $storeId
    //                     )
    //                 );
    //             } catch (\Exception $mailError) {
    //                 Log::error('STAFF STORE ACCESS EMAIL FAILED', [
    //                     'error' => $mailError->getMessage(),
    //                     'email' => $user->email,
    //                 ]);
    //             }

    //             $userPermissions = Permission::whereIn('id', $request->permissions)
    //                 ->orderBy('group')
    //                 ->orderBy('sort_order')
    //                 ->get()
    //                 ->groupBy('group')
    //                 ->map(function ($items, $group) {
    //                     return [
    //                         'group' => $group,
    //                         'permissions' => $items->map(function ($p) {
    //                             return [
    //                                 'id'    => $p->id,
    //                                 'name'  => $p->name,
    //                                 'label' => $p->label,
    //                                 'slug'  => $p->slug,
    //                             ];
    //                         })->values(),
    //                     ];
    //                 })->values();

    //             $token = $user->createToken('auth_token', ['*'], now()->addDay())->plainTextToken; // bounded like a login token
    //             $expireAt = Carbon::now()->addDays(1)->format('Y-m-d H:i:s');

    //             return response()->json([
    //                 'status'      => true,
    //                 'message'     => 'Staff user registered successfully. Store access email sent.',
    //                 'token'       => $token,
    //                 'expireAt'    => $expireAt,
    //                 'user'        => new UserResource($user),
    //                 'store'       => Store::find($storeId),
    //                 'stores'      => [Store::find($storeId)],
    //                 'permissions' => $userPermissions,
    //                 'isOwner'     => false,
    //             ], 201);
    //         }

    //         // ===================== CUSTOMER REGISTRATION =====================
    //         $storeId = current_store_id();

    //         $existingGuestCustomer = Customer::where('store_id', $storeId)
    //             ->where('email', $request->email)
    //             ->where('user_type', 'guest')
    //             ->first();

    //         $user = User::create([
    //             'name'          => $request->firstName . ' ' . $request->lastName,
    //             'email'         => $request->email,
    //             'password'      => bcrypt($request->password),
    //             'userRole'      => 2,
    //             'phone_number'  => $request->phoneNumber,
    //             'store_name'    => $request->storeName,
    //             'business_size' => $request->businessSize,
    //             'region'        => $request->region,
    //             'store_id'      => $storeId,
    //         ]);

    //         if ($existingGuestCustomer) {
    //             $existingGuestCustomer->update([
    //                 'first_name'      => $request->firstName,
    //                 'last_name'       => $request->lastName,
    //                 'phone'           => $request->phoneNumber,
    //                 'company_name'    => $request->companyName,
    //                 'address'         => $request->addressLine1,
    //                 'address_line_2'  => $request->addressLine2,
    //                 'city'            => $request->suburb,
    //                 'country'         => $request->country,
    //                 'state'           => $request->state,
    //                 'zip'             => $request->zip,
    //                 'user_type'       => null,
    //             ]);

    //             $customer = $existingGuestCustomer;

    //             Order::where('store_id', $storeId)
    //                 ->where('customer_id', $customer->id)
    //                 ->where('user_type', 'guest')
    //                 ->update([
    //                     'user_id'   => $user->id,
    //                     'user_type' => null,
    //                 ]);
    //         } else {
    //             $customer = Customer::create([
    //                 'store_id'        => $storeId,
    //                 'first_name'      => $request->firstName,
    //                 'last_name'       => $request->lastName,
    //                 'email'           => $request->email,
    //                 'phone'           => $request->phoneNumber,
    //                 'company_name'    => $request->companyName,
    //                 'address'         => $request->addressLine1,
    //                 'address_line_2'  => $request->addressLine2,
    //                 'city'            => $request->suburb,
    //                 'country'         => $request->country,
    //                 'state'           => $request->state,
    //                 'zip'             => $request->zip,
    //                 'store_credit'    => 0,
    //                 'receive_review_emails' => false,
    //                 'force_password_reset'  => false,
    //             ]);
    //         }

    //         $user->customer_id = $customer->id;
    //         $user->save();

    //         DB::commit();

    //         try {
    //             Mail::to($user->email)->send(new UserRegistrationMail($user, $storeId));

    //             $adminEmail = config('mail.admin_notification_address');
    //             if ($adminEmail) Mail::to($adminEmail)->send(new UserRegistrationMail($user, $storeId));
    //         } catch (\Exception $mailError) {
    //             Log::error('REGISTRATION EMAIL FAILED', [
    //                 'error' => $mailError->getMessage(),
    //                 'user_email' => $user->email,
    //             ]);
    //         }

    //         $token = $user->createToken('auth_token', ['*'], now()->addDay())->plainTextToken; // bounded like a login token
    //         $expireAt = Carbon::now()->addDays(1)->format('Y-m-d H:i:s');

    //         return response()->json([
    //             'status'      => true,
    //             'message'     => 'Customer registered successfully',
    //             'token'       => $token,
    //             'expireAt'    => $expireAt,
    //             'store'       => Store::find($storeId),
    //             'user'        => new UserResource($user),
    //             'customer'    => new CustomerResource($customer),
    //             'permissions' => null,
    //             'isOwner'     => false,
    //         ], 201);
    //     } catch (\Exception $e) {
    //         DB::rollBack();
    //         Log::error('Registration failed: ' . $e->getMessage() . ' | Line: ' . $e->getLine());

    //         return response()->json([
    //             'status'  => false,
    //             'message' => 'Something went wrong during registration.',
    //             'error'   => $e->getMessage(),
    //         ], 500);
    //     }
    // }


    protected TwoFactorService $twoFactorService;

    public function __construct(TwoFactorService $twoFactorService)
    {
        $this->twoFactorService = $twoFactorService;
    }

    // public function login(Request $request)
    // {
    //     try {
    //         $request->validate([
    //             'email'    => 'required|email',
    //             'password' => 'required',
    //         ]);

    //         $email    = $request->email;
    //         $password = $request->password;
    //         $storeId  = $request->header('storeId', $request->input('storeId'));

    //         /*
    //     |--------------------------------------------------------------------------
    //     | ADMIN / SUB-USER / STAFF LOGIN (userRole != 2)
    //     |--------------------------------------------------------------------------
    //     */
    //         // $admin = User::where('email', $email)
    //         //     ->where('userRole', '!=', 2) // Customer ko is function se block
    //         //     ->first();

    //         $admin = CentralUser::where('email', $email)->first();

    //         if (!$admin) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Invalid email or password.',
    //             ], 401);
    //         }

    //         // Check if userRole exists in roles table
    //         $roleExists = DB::connection('central')
    //         ->table('roles')
    //         ->where('user_role_id', $admin->userRole)
    //         ->exists();

    //         if (!$roleExists) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Invalid user role.',
    //             ], 401);
    //         }

    //         if (!Hash::check($password, $admin->password)) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Invalid email or password.',
    //             ], 401);
    //         }

    //         // ── 2FA CHECK ──────────────────────────────────────────
    //         if ($admin->two_factor_enabled) {

    //             if ($admin->two_factor_type === 'email') {
    //                 $this->twoFactorService->sendEmailOtp($admin);
    //             }

    //             $pendingToken = $this->twoFactorService->storePendingLogin($admin);

    //             return response()->json([
    //                 'status'              => true,
    //                 'two_factor_required' => true,
    //                 'two_factor_type'     => $admin->two_factor_type,
    //                 'pending_token'       => $pendingToken,
    //                 'message'             => $admin->two_factor_type === 'email'
    //                     ? 'OTP sent to your email. Please verify to continue.'
    //                     : 'Please enter the code from your authenticator app.',
    //             ], 200);
    //         }
    //         // ── END 2FA ────────────────────────────────────────────

    //         // ===================== GET ALL STORES =====================
    //         $isOwner = false;

    //         $ownedStores = Store::where('user_id', $admin->id)->get();
    //         if ($ownedStores->isNotEmpty()) {
    //             $isOwner = true;
    //         }

    //         $permStoreIds = DB::connection('central')
    //             ->table('user_permissions')
    //             ->where('user_id', $admin->id)
    //             ->distinct()
    //             ->pluck('store_id')
    //             ->filter()
    //             ->toArray();

    //         $permStores = !empty($permStoreIds)
    //             ? Store::whereIn('id', $permStoreIds)->get()
    //             : collect();

    //         $stores = $ownedStores->merge($permStores)->unique('id')->values();

    //         if ($stores->isEmpty() && $admin->store_id) {
    //             $stores = Store::where('id', $admin->store_id)->get();
    //         }

    //         // ===================== TOKEN =====================
    //         $tokenResult    = $admin->createToken('adminToken');
    //         $plainTextToken = $tokenResult->plainTextToken;

    //         $expireAt    = now()->addHours(24);
    //         $accessToken = PersonalAccessToken::findToken($plainTextToken);

    //         if ($accessToken) {
    //             $accessToken->expires_at = $expireAt;
    //             $accessToken->save();
    //         }

    //         // ===================== PERMISSIONS =====================
    //         $permissionStoreId = $storeId ?: $admin->store_id;
    //         if (!$permissionStoreId && $stores->isNotEmpty()) {
    //             $permissionStoreId = $stores->first()->id;
    //         }

    //         $adminPermissions = $admin->permissions()
    //             ->when($permissionStoreId, function ($q) use ($permissionStoreId) {
    //                 $q->where('user_permissions.store_id', $permissionStoreId);
    //             })
    //             ->orderBy('group')
    //             ->orderBy('sort_order')
    //             ->get()
    //             ->groupBy('group')
    //             ->map(function ($items, $group) {
    //                 return [
    //                     'group' => $group,
    //                     'permissions' => $items->map(function ($p) {
    //                         return [
    //                             'id'    => $p->id,
    //                             'name'  => $p->name,
    //                             'label' => $p->label,
    //                             'slug'  => $p->slug,
    //                         ];
    //                     })->values(),
    //                 ];
    //             })->values();

    //         // ===================== STAFF LOG: LOGIN =====================
    //         StaffLog::record([
    //             'store_id'    => $permissionStoreId ?? ($stores->first()->id ?? null),
    //             'user_id'     => $admin->id,
    //             'username'    => $admin->email,
    //             'action'      => '(Successfully logged in)',
    //             'action_type' => 'login',
    //             'ip_address'  => $request->ip(),
    //         ]);

    //         return response()->json([
    //             'status'      => true,
    //             'message'     => $isOwner
    //                 ? 'Admin logged in successfully.'
    //                 : 'User logged in successfully.',
    //             'token'       => $plainTextToken,
    //             'expireAt'    => $expireAt->toDateTimeString(),
    //             'user'        => new UserResource($admin),
    //             'stores'      => StoreResource::collection($stores),
    //             'permissions' => $adminPermissions,
    //             'isOwner'     => $isOwner,
    //         ]);
    //     } catch (\Exception $e) {
    //         Log::error('Login failed: ' . $e->getMessage());

    //         return response()->json([
    //             'status'  => false,
    //             'message' => 'Something went wrong during login.',
    //         ], 500);
    //     }
    // }


    public function login(Request $request)
    {
        try {
            $request->validate([
                'email'    => 'required|email',
                'password' => 'required',
            ]);

            $email    = $request->email;
            $password = $request->password;
            // $storeId  = $request->header('storeId', $request->input('storeId'));

            $central = DB::connection('central');

            /*
            |--------------------------------------------------------------------------
            | CENTRAL STAFF AUTHENTICATION
            |--------------------------------------------------------------------------
            */

            $admin = CentralUser::where('email', $email)->first();

            if (!$admin || !Hash::check($password, $admin->password)) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Invalid email or password.',
                ], 401);
            }

            $roleExists = $central->table('roles')
                ->where('user_role_id', $admin->userRole)
                ->exists();

            if (!$roleExists) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Invalid user role.',
                ], 401);
            }

            /*
            |--------------------------------------------------------------------------
            | TWO-FACTOR AUTHENTICATION
            |--------------------------------------------------------------------------
            */

            if ($admin->two_factor_enabled) {
                if ($admin->two_factor_type === 'email') {
                    $this->twoFactorService->sendEmailOtp($admin);
                }

                $pendingToken = $this->twoFactorService->storePendingLogin($admin);

                return response()->json([
                    'status'              => true,
                    'two_factor_required' => true,
                    'two_factor_type'     => $admin->two_factor_type,
                    'pending_token'       => $pendingToken,
                    'message'             => $admin->two_factor_type === 'email'
                        ? 'OTP sent to your email. Please verify to continue.'
                        : 'Please enter the code from your authenticator app.',
                ], 200);
            }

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
                \App\Services\StoreUserStatus::inactiveStoreIds((int) $admin->id),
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

            /*
            |--------------------------------------------------------------------------
            | RESOLVE REQUESTED STORE
            |--------------------------------------------------------------------------
            */

            // $selectedStore = null;

            // // Resolve an explicitly requested store first.
            // if ($storeId !== null && $storeId !== '') {
            //     $selectedStore = $central->table('stores')
            //         ->where('legacy_store_id', $storeId)
            //         ->first();

            //     if (!$selectedStore) {
            //         $selectedStore = $stores->first(
            //             fn ($store) => (int) $store->id === (int) $storeId
            //         );
            //     }

            //     if (
            //         !$selectedStore ||
            //         !in_array((int) $selectedStore->id, $accessibleStoreIds, true)
            //     ) {
            //         return response()->json([
            //             'status' => false,
            //             'message' => 'You do not have access to this store.',
            //         ], 403);
            //     }
            // } else {
            //     // No store was specified: default to the first owned store.
            //     $selectedStore = $ownedStores->first();

            //     // If the user owns no stores, use their first accessible store.
            //     if (!$selectedStore) {
            //         $selectedStore = $stores->first();
            //     }
            // }

            // $permissionStoreId = $selectedStore
            //     ? (int) $selectedStore->id
            //     : null;

            // /*
            // |--------------------------------------------------------------------------
            // | CENTRAL STORE-SCOPED PERMISSIONS
            // |--------------------------------------------------------------------------
            // */

            // $adminPermissions = $permissionStoreId
            //     ? $admin->permissions()
            //         ->wherePivot('store_id', $permissionStoreId)
            //         ->orderBy('group')
            //         ->orderBy('sort_order')
            //         ->get()
            //         ->groupBy('group')
            //         ->map(function ($items, $group) {
            //             return [
            //                 'group' => $group,
            //                 'permissions' => $items->map(function ($permission) {
            //                     return [
            //                         'id'    => $permission->id,
            //                         'name'  => $permission->name,
            //                         'label' => $permission->label,
            //                         'slug'  => $permission->slug,
            //                     ];
            //                 })->values(),
            //             ];
            //         })->values()
            //     : collect();

            /*
            |--------------------------------------------------------------------------
            | NO STORE SELECTED DURING LOGIN
            |--------------------------------------------------------------------------
            */

            $selectedStore = null;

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

            /*
            |--------------------------------------------------------------------------
            | STORE-SPECIFIC STAFF LOG
            |--------------------------------------------------------------------------
            */

            // if ($selectedStore) {
            //     \Log::info('Selected store tenant fields before login connection', [
            //         'id' => $selectedStore->id ?? null,
            //         'name' => $selectedStore->name ?? null,
            //         'tenant_database' => $selectedStore->tenant_database ?? null,
            //         'db_username' => $selectedStore->db_username ?? null,
            //         'has_encrypted_password' => !empty($selectedStore->db_password_encrypted),
            //         'db_host' => $selectedStore->db_host ?? null,
            //         'db_port' => $selectedStore->db_port ?? null,
            //     ]);  
            //     app(\App\Services\TenantDatabaseManager::class)
            //         ->connectForStore($selectedStore);  

            //     try {
            //         StaffLog::record([
            //             // Tenant logs retain the legacy store ID.
            //             'store_id'    => $selectedStore->legacy_store_id,
            //             'user_id'     => $admin->id,
            //             'username'    => $admin->email,
            //             'action'      => '(Successfully logged in)',
            //             'action_type' => 'login',
            //             'ip_address'  => $request->ip(),
            //         ]);
            //     } finally {
            //         app(\App\Services\TenantDatabaseManager::class)
            //             ->disconnect();
            //     }
            // }

            /*
            |--------------------------------------------------------------------------
            | CENTRAL LOGIN LOG
            |--------------------------------------------------------------------------
            */

            // ECOMAPI-30: no email (PII) in application logs; the user id
            // identifies the account.
            Log::info('Dashboard admin logged in successfully', [
                'user_id' => $admin->id,
                'ip'      => $request->ip(),
            ]);

            // Staff Action Log: "(Successfully logged in)" in every store this user can access.
            \App\Services\StoreLogService::staffLogin((int) $admin->id, $admin->email, $request->ip());

            /*
            |--------------------------------------------------------------------------
            | RESPONSE
            |--------------------------------------------------------------------------
            */

            return response()->json([
                'status'      => true,
                'message'     => $isOwner
                    ? 'Admin logged in successfully.'
                    : 'User logged in successfully.',
                'token'       => $plainTextToken,
                'expireAt'    => $expireAt->toDateTimeString(),
                'user'        => new UserResource($admin),
                'stores'      => StoreResource::collection($stores),
                'permissions' => $adminPermissions,
                'isOwner'     => $isOwner,
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            // Empty or invalid email/password is a 422 validation error,
            // not a server error.
            throw $e;
        } catch (\Exception $e) {
            Log::error('Login failed: ' . $e->getMessage(), [
                'exception' => $e,
            ]);

            return response()->json([
                'status'  => false,
                'message' => 'Something went wrong during login.',
            ], 500);
        }
    }

    // public function customerLogin(Request $request)
    // {
    //     try {
    //         $request->validate([
    //             'email'    => 'required|email',
    //             'password' => 'required',
    //         ]);

    //         $email    = $request->email;
    //         $password = $request->password;
    //         $storeId  = $request->header('storeId', $request->input('storeId'));

    //         /*
    //     |--------------------------------------------------------------------------
    //     | CUSTOMER LOGIN (userRole = 2)
    //     |--------------------------------------------------------------------------
    //     */

    //         $customer = User::where('email', $email)
    //             ->where('userRole', 2)
    //             ->where('store_id', '=', $storeId)
    //             ->first();

    //         if (!$customer) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Invalid email or password.',
    //             ], 401);
    //         }

    //         if (!Hash::check($password, $customer->password)) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Invalid email or password.',
    //             ], 401);
    //         }

    //         /*
    //     |--------------------------------------------------------------------------
    //     | STORE ID
    //     |--------------------------------------------------------------------------
    //     */

    //         if (!$storeId) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Store ID is required for customer login.',
    //             ], 422);
    //         }

    //         $store = Store::where('id', $storeId)->first();

    //         if (!$store) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Invalid store.',
    //             ], 404);
    //         }

    //         /*
    //     |--------------------------------------------------------------------------
    //     | FORCE PASSWORD RESET
    //     |--------------------------------------------------------------------------
    //     */

    //         if ($customer->customer && $customer->customer->force_password_reset) {

    //             DB::table('password_reset_tokens')
    //                 ->where('email', $customer->email)
    //                 ->delete();

    //             Password::sendResetLink([
    //                 'email' => $customer->email
    //             ]);

    //             return response()->json([
    //                 'status'               => false,
    //                 'force_password_reset' => true,
    //                 'message'              => 'Password reset is required. A reset link has been sent to your email.',
    //             ], 403);
    //         }

    //         /*
    //     |--------------------------------------------------------------------------
    //     | 2FA CHECK
    //     |--------------------------------------------------------------------------
    //     */

    //         if ($customer->two_factor_enabled) {

    //             if ($customer->two_factor_type === 'email') {
    //                 $this->twoFactorService->sendEmailOtp($customer);
    //             }

    //             $pendingToken = $this->twoFactorService->storePendingLogin($customer);

    //             return response()->json([
    //                 'status'              => true,
    //                 'two_factor_required' => true,
    //                 'two_factor_type'     => $customer->two_factor_type,
    //                 'pending_token'       => $pendingToken,
    //                 'message'             => $customer->two_factor_type === 'email'
    //                     ? 'OTP sent to your email. Please verify to continue.'
    //                     : 'Please enter the code from your authenticator app.',
    //             ], 200);
    //         }

    //         /*
    //         |--------------------------------------------------------------------------
    //         | SINGLE SESSION
    //         |--------------------------------------------------------------------------
    //         | Create the new token first.
    //         | Then remove only the customer's previous customer sessions.
    //         |--------------------------------------------------------------------------
    //         */


    //         $existingTokenIds = $customer->tokens()
    //             ->whereIn('name', ['customerToken', 'customer_login'])
    //             ->pluck('id')
    //             ->toArray();

    //         /*
    //         |--------------------------------------------------------------------------
    //         | Create new customer token
    //         |--------------------------------------------------------------------------
    //         */

    //         $tokenResult    = $customer->createToken('customerToken');
    //         $plainTextToken = $tokenResult->plainTextToken;

    //         $expireAt = now()->addHours(24);

    //         $accessToken = PersonalAccessToken::findToken($plainTextToken);

    //         if ($accessToken) {
    //             $accessToken->expires_at = $expireAt;
    //         }

    //         /*
    //         |--------------------------------------------------------------------------
    //         | Delete previous sessions only
    //         |--------------------------------------------------------------------------
    //         */

    //         if (!empty($existingTokenIds)) {
    //             $customer->tokens()
    //                 ->whereIn('id', $existingTokenIds)
    //                 ->delete();
    //         }

    //         /*
    //         |--------------------------------------------------------------------------
    //         | Save new token expiry
    //         |--------------------------------------------------------------------------
    //         */

    //         if ($accessToken) {
    //             $accessToken->save();
    //         }

    //         /*
    //     |--------------------------------------------------------------------------
    //     | RESPONSE
    //     |--------------------------------------------------------------------------
    //     */

    //         return response()->json([
    //             'status'      => true,
    //             'message'     => 'Customer logged in successfully.',
    //             'token'       => $plainTextToken,
    //             'expireAt'    => $expireAt->toDateTimeString(),
    //             'store'       => new StoreResource($store),
    //             'customer'    => new CustomerResource($customer->customer),
    //             'permissions' => null,
    //         ]);
    //     } catch (\Exception $e) {

    //         Log::error('Customer login failed: ' . $e->getMessage());

    //         return response()->json([
    //             'status'  => false,
    //             'message' => 'Something went wrong during login.',
    //         ], 500);
    //     }
    // }


    public function customerLogin(Request $request)
    {
        // Outside the try: a validation failure is a 422 {message, errors},
        // not the generic 500 login error.
        $request->validate([
            'email'    => 'required|string|email',
            'password' => 'required|string',
        ]);

        try {
            $email = $request->email;
            $password = $request->password;

            /*
            |--------------------------------------------------------------------------
            | Resolve store using existing middleware and helpers
            |--------------------------------------------------------------------------
            */

            $store = current_store_registry();
            $storeHash = current_store_hash();
            $storeId = current_store_id();

            if (!$store || !$storeHash) {
                return response()->json([
                    'status'  => false,
                    'message' => 'A valid X-Store-Hash header is required.',
                ], 422);
            }

            if (
                !isset($store->store_hash) ||
                !hash_equals((string) $store->store_hash, $storeHash)
            ) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Invalid store.',
                ], 404);
            }

            if (($store->provisioning_status ?? null) !== 'active') {
                return response()->json([
                    'status'  => false,
                    'message' => 'The store is not active.',
                ], 403);
            }

            if ($storeId === null || $storeId === '') {
                return response()->json([
                    'status'  => false,
                    'message' => 'Store ID could not be resolved.',
                ], 422);
            }

            /*
            |--------------------------------------------------------------------------
            | Connect to the selected tenant BEFORE querying customer users
            |--------------------------------------------------------------------------
            */

            $tenantManager = app(
                \App\Services\TenantDatabaseManager::class
            );

            $tenantManager->connectForStore($store);

            try {
                /*
                |--------------------------------------------------------------------------
                | Authenticate against the tenant users table
                |--------------------------------------------------------------------------
                */

                $customer = User::on('tenant')
                    ->where('email', $email)
                    ->where('userRole', 2)
                    ->where('store_id', $storeId)
                    ->first();

                if (
                    !$customer ||
                    !Hash::check($password, $customer->password)
                ) {
                    return response()->json([
                        'status'  => false,
                        'message' => 'Invalid email or password.',
                    ], 401);
                }

                /*
                |--------------------------------------------------------------------------
                | Load customer profile from the same tenant
                |--------------------------------------------------------------------------
                */

                $customerProfile = null;

                if (!empty($customer->customer_id)) {
                    $customerProfile = \App\Models\Customer::on('tenant')
                        ->where('id', $customer->customer_id)
                        ->first();
                } else {
                    // Fall back to the model relationship if no customer_id
                    // is available directly on the user record.
                    $customerProfile = $customer->customer;
                }

                /*
                |--------------------------------------------------------------------------
                | Force password reset
                |--------------------------------------------------------------------------
                */

                if (
                    $customerProfile &&
                    $customerProfile->force_password_reset
                ) {
                    DB::connection('tenant')
                        ->table('password_reset_tokens')
                        ->where('email', $customer->email)
                        ->delete();

                    Password::sendResetLink([
                        'email' => $customer->email,
                    ]);

                    return response()->json([
                        'status'                => false,
                        'force_password_reset' => true,
                        'message'               => 'Password reset is required. A reset link has been sent to your email.',
                    ], 403);
                }

                /*
                |--------------------------------------------------------------------------
                | Two-factor authentication
                |--------------------------------------------------------------------------
                |
                | Not supported for storefront customers: TwoFactorService and the
                | /api/2fa/* routes work only with central (dashboard) users, so a
                | tenant customer could never complete the OTP step (the old branch
                | raised a TypeError: 500). Storefront customers have no supported
                | way to enable 2FA, so a stale flag must not block password login.
                |
                */

                if ($customer->two_factor_enabled) {
                    Log::warning('Customer 2FA flag ignored: storefront customer 2FA is not supported', [
                        'user_id'  => $customer->getKey(),
                        'store_id' => $storeId,
                    ]);
                }

                /*
                |--------------------------------------------------------------------------
                | Single active customer session
                |--------------------------------------------------------------------------
                |
                | Revokes every earlier storefront token of this customer, including
                | the `auth_token` issued at registration.
                |
                */

                $existingTokenIds = $customer->tokens()
                    ->whereIn('name', self::CUSTOMER_TOKEN_NAMES)
                    ->pluck('id')
                    ->toArray();

                // ECOMAPI-32: expiry set at creation.
                $expireAt = now()->addHours(24);
                $tokenResult = $customer->createToken('customerToken', ['*'], $expireAt);
                $plainTextToken = $tokenResult->plainTextToken;

                // Sanctum stores the SHA-256 hash, not the plain-text token.
                $accessToken = \App\Models\PersonalAccessToken::on('tenant')
                    ->where('token', hash('sha256', $plainTextToken))
                    ->first();

                if ($accessToken) {
                    $accessToken->expires_at = $expireAt;
                    $accessToken->save();
                }

                if (!empty($existingTokenIds)) {
                    $customer->tokens()
                        ->whereIn('id', $existingTokenIds)
                        ->delete();
                }

                /*
                |--------------------------------------------------------------------------
                | Response
                |--------------------------------------------------------------------------
                */

                return response()->json([
                    'status'      => true,
                    'message'     => 'Customer logged in successfully.',
                    'token'       => $plainTextToken,
                    'expireAt'    => $expireAt->toDateTimeString(),
                    // 'store'       => $store,
                    'customer'    => $customerProfile
                        ? new CustomerResource($customerProfile)
                        : null,
                    'permissions' => null,
                ]);
            } finally {
                $tenantManager->disconnect();
            }
        } catch (\Throwable $e) {
            Log::error('Customer login failed', [
                'message' => $e->getMessage(),
                'file'    => $e->getFile(),
                'line'    => $e->getLine(),
            ]);

            return response()->json([
                'status'  => false,
                'message' => 'Something went wrong during login.',
            ], 500);
        }
    }


    public function checkCustomerToken(Request $request)
    {
        $tenantManager = null;

        try {
            /*
            |--------------------------------------------------------------------------
            | Initial diagnostic log
            |--------------------------------------------------------------------------
            */

            Log::info('Customer token check started', [
                'path' => $request->path(),
                'method' => $request->method(),
                'has_bearer_token' => $request->bearerToken() !== null,
                'has_token_header' => $request->hasHeader('token'),
                'has_store_hash' => $request->hasHeader('X-Store-Hash'),
                'store_hash_resolved' => current_store_hash() !== null,
                'store_registry_resolved' => current_store_registry() !== null,
            ]);

            /*
            |--------------------------------------------------------------------------
            | Resolve store and token
            |--------------------------------------------------------------------------
            */

            $store = current_store_registry();
            $storeHash = current_store_hash();
            $storeId = current_store_id();

            $token = $request->bearerToken()
                ?? $request->header('token')
                ?? $request->input('token');

            Log::info('Customer token context resolved', [
                'store_id' => $storeId,
                'registry_id' => $store->id ?? null,
                'legacy_store_id' => $store->legacy_store_id ?? null,
                'store_status' => $store->provisioning_status ?? null,
                'store_hash_present' => !empty($storeHash),
                'token_present' => !empty($token),
            ]);

            if (!$store || !$storeHash) {
                Log::warning('Customer token rejected', [
                    'reason' => 'store_context_missing',
                ]);

                return response()->json([
                    'status' => false,
                    'message' => 'A valid X-Store-Hash header is required.',
                ], 422);
            }

            if (
                empty($store->store_hash) ||
                !hash_equals((string) $store->store_hash, (string) $storeHash)
            ) {
                Log::warning('Customer token rejected', [
                    'reason' => 'store_hash_mismatch',
                    'registry_id' => $store->id ?? null,
                ]);

                return response()->json([
                    'status' => false,
                    'message' => 'Invalid store.',
                ], 404);
            }

            if (($store->provisioning_status ?? null) !== 'active') {
                Log::warning('Customer token rejected', [
                    'reason' => 'store_not_active',
                    'registry_id' => $store->id ?? null,
                    'store_status' => $store->provisioning_status ?? null,
                ]);

                return response()->json([
                    'status' => false,
                    'message' => 'The store is not active.',
                ], 403);
            }

            if ($storeId === null || $storeId === '') {
                Log::warning('Customer token rejected', [
                    'reason' => 'store_id_missing',
                    'registry_id' => $store->id ?? null,
                ]);

                return response()->json([
                    'status' => false,
                    'message' => 'Store ID could not be resolved.',
                ], 422);
            }

            if (!$token) {
                Log::warning('Customer token rejected', [
                    'reason' => 'token_missing',
                    'store_id' => $storeId,
                ]);

                return response()->json([
                    'status' => false,
                    'message' => 'Token expired',
                ], 401);
            }

            /*
            |--------------------------------------------------------------------------
            | Connect to the selected tenant database
            |--------------------------------------------------------------------------
            */

            $tenantManager = app(
                \App\Services\TenantDatabaseManager::class
            );

            $tenantManager->connectForStore($store);

            $tenantDatabase = DB::connection('tenant')->getDatabaseName();

            Log::info('Customer token check tenant connected', [
                'store_id' => $storeId,
                'registry_id' => $store->id ?? null,
                'tenant_database' => $tenantDatabase,
                'tenant_store_attribute' =>
                request()->attributes->get('tenant_store') !== null,
            ]);

            /*
            |--------------------------------------------------------------------------
            | Parse the Sanctum token
            |--------------------------------------------------------------------------
            |
            | Supports:
            | 1. ID|plaintext-token
            | 2. plaintext-token
            |
            */

            $plainToken = $token;
            $tokenId = null;

            if (str_contains($token, '|')) {
                [$possibleId, $possiblePlainToken] = explode('|', $token, 2);

                if (
                    $possibleId !== '' &&
                    ctype_digit($possibleId) &&
                    $possiblePlainToken !== ''
                ) {
                    $tokenId = $possibleId;
                    $plainToken = $possiblePlainToken;
                }
            }

            $hashedToken = hash('sha256', $plainToken);

            /*
            |--------------------------------------------------------------------------
            | Find the token in the tenant database
            |--------------------------------------------------------------------------
            */

            $tokenQuery = \App\Models\PersonalAccessToken::on('tenant');

            if ($tokenId !== null) {
                $accessToken = $tokenQuery
                    ->whereKey((int) $tokenId)
                    ->where('token', $hashedToken)
                    ->first();
            } else {
                $accessToken = $tokenQuery
                    ->where('token', $hashedToken)
                    ->first();
            }

            Log::info('Customer token lookup result', [
                'found' => $accessToken !== null,
                'lookup_by_id' => $tokenId !== null,
                'token_id' => $tokenId,
                'token_name' => $accessToken?->name,
                'tokenable_type' => $accessToken?->tokenable_type,
                'tokenable_id' => $accessToken?->tokenable_id,
                'tenant_database' => $tenantDatabase,
            ]);

            if (!$accessToken) {
                Log::warning('Customer token rejected', [
                    'reason' => 'token_not_found',
                    'store_id' => $storeId,
                    'tenant_database' => $tenantDatabase,
                    'lookup_by_id' => $tokenId !== null,
                ]);

                return response()->json([
                    'status' => false,
                    'message' => 'Token expired',
                ], 401);
            }

            /*
            |--------------------------------------------------------------------------
            | Validate token expiration
            |--------------------------------------------------------------------------
            */

            if (
                $accessToken->expires_at &&
                $accessToken->expires_at->isPast()
            ) {
                Log::warning('Customer token rejected', [
                    'reason' => 'token_expired',
                    'token_id' => $accessToken->getKey(),
                    'expires_at' => $accessToken->expires_at->toDateTimeString(),
                ]);

                $accessToken->delete();

                return response()->json([
                    'status' => false,
                    'message' => 'Token expired',
                ], 401);
            }

            /*
            |--------------------------------------------------------------------------
            | Validate token name
            |--------------------------------------------------------------------------
            */

            if (!in_array($accessToken->name, self::CUSTOMER_TOKEN_NAMES, true)) {
                Log::warning('Customer token rejected', [
                    'reason' => 'token_name_not_allowed',
                    'token_id' => $accessToken->getKey(),
                    'token_name' => $accessToken->name,
                ]);

                return response()->json([
                    'status' => false,
                    'message' => 'Token expired',
                ], 401);
            }

            /*
            |--------------------------------------------------------------------------
            | Validate token owner type
            |--------------------------------------------------------------------------
            */

            $expectedMorphType = (new User())->getMorphClass();

            if ($accessToken->tokenable_type !== $expectedMorphType) {
                Log::warning('Customer token rejected', [
                    'reason' => 'token_owner_type_mismatch',
                    'token_id' => $accessToken->getKey(),
                    'actual_type' => $accessToken->tokenable_type,
                    'expected_type' => $expectedMorphType,
                ]);

                return response()->json([
                    'status' => false,
                    'message' => 'Token expired',
                ], 401);
            }

            /*
            |--------------------------------------------------------------------------
            | Resolve token owner from the tenant database
            |--------------------------------------------------------------------------
            */

            $user = User::on('tenant')
                ->whereKey($accessToken->tokenable_id)
                ->first();

            if (!$user) {
                Log::warning('Customer token rejected', [
                    'reason' => 'token_owner_not_found',
                    'token_id' => $accessToken->getKey(),
                    'tokenable_id' => $accessToken->tokenable_id,
                    'tenant_database' => $tenantDatabase,
                ]);

                return response()->json([
                    'status' => false,
                    'message' => 'Token expired',
                ], 401);
            }

            /*
            |--------------------------------------------------------------------------
            | Validate customer access
            |--------------------------------------------------------------------------
            */

            $isNormalCustomer = (int) $user->userRole === 2;

            $isLoginAsUser = !empty($user->customer_id)
                && (int) $user->store_id === (int) $storeId;

            Log::info('Customer token owner resolved', [
                'user_id' => $user->getKey(),
                'user_role' => $user->userRole,
                'customer_id' => $user->customer_id,
                'user_store_id' => $user->store_id,
                'requested_store_id' => $storeId,
                'is_normal_customer' => $isNormalCustomer,
                'is_login_as_user' => $isLoginAsUser,
            ]);

            if (!$isNormalCustomer && !$isLoginAsUser) {
                Log::warning('Customer token rejected', [
                    'reason' => 'customer_access_denied',
                    'user_id' => $user->getKey(),
                    'user_role' => $user->userRole,
                    'user_store_id' => $user->store_id,
                    'requested_store_id' => $storeId,
                ]);

                return response()->json([
                    'status' => false,
                    'message' => 'Token expired',
                ], 401);
            }

            /*
            |--------------------------------------------------------------------------
            | Load customer profile from the tenant database
            |--------------------------------------------------------------------------
            */

            $customerProfile = null;

            if (!empty($user->customer_id)) {
                $customerProfile = \App\Models\Customer::on('tenant')
                    ->whereKey($user->customer_id)
                    ->first();
            } else {
                $customerProfile = $user->customer;
            }

            Log::info('Customer token check successful', [
                'user_id' => $user->getKey(),
                'customer_found' => $customerProfile !== null,
                'store_id' => $storeId,
                'tenant_database' => $tenantDatabase,
            ]);

            return response()->json([
                'status' => true,
                'message' => 'Already existed',
                // Storefront-safe fields only: never the registry row's
                // database credentials or provisioning data.
                'store' => $this->storefrontStorePayload($store),
                'customer' => $customerProfile
                    ? new CustomerResource($customerProfile)
                    : null,
            ]);
        } catch (\Throwable $e) {
            Log::error('Customer token check failed', [
                'message' => $e->getMessage(),
                'exception' => get_class($e),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'path' => $request->path(),
            ]);

            return response()->json([
                'status' => false,
                'message' => 'Something went wrong during token check.',
            ], 500);
        } finally {
            if ($tenantManager) {
                try {
                    $tenantManager->disconnect();

                    Log::info('Customer token check tenant disconnected');
                } catch (\Throwable $disconnectException) {
                    Log::error('Customer token tenant disconnect failed', [
                        'message' => $disconnectException->getMessage(),
                        'exception' => get_class($disconnectException),
                    ]);
                }
            }
        }
    }

    // public function login(Request $request)
    // {
    //     try {
    //         $request->validate([
    //             'email' => 'required|email',
    //             'password' => 'required',
    //         ]);

    //         $user = User::where('email', $request->email)->first();

    //         if (!$user || !Hash::check($request->password, $user->password)) {
    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'Invalid email or password',
    //                 'user' => null
    //             ], 401);
    //         }

    //         $roleMessage = $user->userRole == 1 ? 'Admin login successful' : 'Customer login successful';

    //          // ✅ Create token
    //         $tokenResult = $user->createToken('api_token');
    //         $plainTextToken = $tokenResult->plainTextToken;

    //         // ✅ Set expiry before checking token
    //         $expireAt = now()->addHours(12);
    //         $accessToken = \Laravel\Sanctum\PersonalAccessToken::findToken($plainTextToken);

    //         if ($accessToken) {
    //             $accessToken->expires_at = $expireAt;
    //             $accessToken->save();
    //         }

    //         // ✅ Load stores
    //         $stores = StoreResource::collection($user->stores()->get());

    //         // ✅ Return with expireAt
    //         return response()->json([
    //             'status' => true,
    //             'message' => $roleMessage,
    //             'token' => $plainTextToken,
    //             'expireAt' => $expireAt->toDateTimeString(), // ✅ Now this is always set
    //             'user' => $user,
    //             'stores' => $stores,
    //         ]);
    //     } catch (\Exception $e) {
    //         \Log::error('Login failed: ' . $e->getMessage());

    //         return response()->json([
    //             'status' => false,
    //             'message' => 'Something went wrong during login.',
    //         ], 500);
    //     }
    // }



    // public function login(Request $request)
    // {
    //     try {
    //         $request->validate([
    //             'email' => 'required|email',
    //             'password' => 'required',
    //         ]);

    //         $email = $request->email;
    //         $password = $request->password;

    //         // storeId header ya body se
    //         $storeId = $request->header('storeId', $request->input('storeId'));

    //         /*
    //     |--------------------------------------------------------------------------
    //     | ADMIN LOGIN (userRole = 1)
    //     |--------------------------------------------------------------------------
    //     */
    //         $admin = User::where('email', $email)
    //             ->where('userRole', 1)
    //             ->first();

    //         if ($admin) {

    //             if (!Hash::check($password, $admin->password)) {
    //                 return response()->json([
    //                     'status' => false,
    //                     'message' => 'Invalid email or password.',
    //                 ], 401);
    //             }

    //             $stores = Store::where('user_id', $admin->id)->get();

    //             $tokenResult = $admin->createToken('adminToken');
    //             $plainTextToken = $tokenResult->plainTextToken;

    //             $expireAt = now()->addHours(24);
    //             $accessToken = PersonalAccessToken::findToken($plainTextToken);
    //             if ($accessToken) {
    //                 $accessToken->expires_at = $expireAt;
    //                 $accessToken->save();
    //             }

    //             return response()->json([
    //                 'status' => true,
    //                 'message' => 'Admin logged in successfully.',
    //                 'token' => $plainTextToken,
    //                 'expireAt' => $expireAt->toDateTimeString(),
    //                 'user' => new UserResource($admin),
    //                 'stores' => StoreResource::collection($stores),
    //             ]);
    //         }

    //         /*
    //     |--------------------------------------------------------------------------
    //     | CUSTOMER LOGIN (userRole = 2)
    //     |--------------------------------------------------------------------------
    //     */
    //         if (!$storeId) {
    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'Store ID is required for customer login.',
    //             ], 422);
    //         }

    //         // Store validate
    //         $store = Store::where('id', $storeId)->first();
    //         if (!$storeId) {
    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'Invalid store.',
    //             ], 404);
    //         }

    //         $customer = User::where('email', $email)
    //             ->where('userRole', 2)
    //             ->where('store_id', $storeId)
    //             ->first();

    //         if (!$customer || !Hash::check($password, $customer->password)) {
    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'Invalid email, password, or store.',
    //             ], 401);
    //         }

    //         $tokenResult = $customer->createToken('customerToken');
    //         $plainTextToken = $tokenResult->plainTextToken;

    //         $expireAt = now()->addHours(24);
    //         $accessToken = PersonalAccessToken::findToken($plainTextToken);
    //         if ($accessToken) {
    //             $accessToken->expires_at = $expireAt;
    //             $accessToken->save();
    //         }

    //         return response()->json([
    //             'status' => true,
    //             'message' => 'Customer logged in successfully.',
    //             'token' => $plainTextToken,
    //             'expireAt' => $expireAt->toDateTimeString(),
    //             'store' => new StoreResource($store),
    //             'customer' => new CustomerResource($customer->customer),
    //         ]);
    //     } catch (\Exception $e) {
    //         Log::error('Login failed: ' . $e->getMessage());

    //         return response()->json([
    //             'status' => false,
    //             'message' => 'Something went wrong during login.',
    //         ], 500);
    //     }
    // }


    // public function getAdminUsers(Request $request)
    // {
    //     try {
    //         $storeId = current_store_id();

    //         if (!$storeId) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Store not selected or token invalid.'
    //             ], 400);
    //         }

    //         $currentUser = auth('sanctum')->user();

    //         // 1. Check: Current user ke paas is store ka access hai ya nahi
    //         $hasAccess = DB::table('user_permissions')
    //             ->where('user_id', $currentUser->id)
    //             ->where('store_id', $storeId)
    //             ->exists();

    //         // Owner check bhi (agar permissions table mein nahi bhi ho to)
    //         $isOwner = Store::where('id', $storeId)
    //             ->where('user_id', $currentUser->id)
    //             ->exists();

    //         if (!$hasAccess && !$isOwner) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'You do not have access to this store.',
    //             ], 403);
    //         }

    //         // 2. Is store ke saare users nikalo (Customer ke ilawa)
    //         $userIds = DB::table('user_permissions')
    //             ->where('store_id', $storeId)
    //             ->distinct()
    //             ->pluck('user_id');

    //         $users = User::whereIn('id', $userIds)
    //             ->where('userRole', '!=', 2)          // Customer exclude
    //             ->where('id', '!=', $currentUser->id) // khud ko exclude
    //             ->latest()
    //             ->get();

    //         return response()->json([
    //             'status'  => true,
    //             'message' => 'Admin users fetched successfully.',
    //             'data'    => UserResource::collection($users),
    //         ]);
    //     } catch (\Exception $e) {
    //         return response()->json([
    //             'status'  => false,
    //             'message' => 'Failed to fetch admin users.',
    //             'error'   => $e->getMessage(),
    //         ], 500);
    //     }
    // }


    // public function getAdminUsers(Request $request)
    // {
    //     try {
    //         $central = DB::connection('central');
    //         $storeId = current_store_id();

    //         if (!$storeId) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Store not selected or token invalid.',
    //             ], 400);
    //         }

    //         $currentUser = auth('sanctum')->user();

    //         if (!$currentUser) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Unauthenticated.',
    //             ], 401);
    //         }

    //         // Check current user's access in central.user_permissions.
    //         $hasAccess = $central->table('user_permissions')
    //             ->where('user_id', $currentUser->id)
    //             ->where('store_id', $storeId)
    //             ->exists();

    //         // Check ownership in central.stores.
    //         $isOwner = Store::on('central')
    //             ->where('legacy_store_id', $storeId)
    //             ->where('user_id', $currentUser->id)
    //             ->exists();

    //             // Log::info('Admin users authorization check', [
    //             //     'current_user_id' => $currentUser->id,
    //             //     'current_user_role' => $currentUser->userRole ?? null,
    //             //     'store_id' => $storeId,
    //             //     'has_permission_access' => $hasAccess,
    //             //     'is_owner' => $isOwner,
    //             //     'store_owner_id' => Store::on('central')
    //             //         ->where('id', $storeId)
    //             //         ->value('user_id'),
    //             // ]);
    //         if (!$hasAccess && !$isOwner) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'You do not have access to this store.',
    //             ], 403);
    //         }

    //         // Get users assigned to this store in the central database.
    //         $userIds = $central->table('store_user')
    //             ->where('store_id', $storeId)
    //             ->distinct()
    //             ->pluck('user_id');

    //         $users = CentralUser::on('central')
    //             ->whereIn('id', $userIds)
    //             ->whereIn('userRole', [3, 4, 5, 6])
    //             ->where('id', '!=', $currentUser->id)
    //             ->latest()
    //             ->get();

    //         return response()->json([
    //             'status'  => true,
    //             'message' => 'Admin users fetched successfully.',
    //             'data'    => UserResource::collection($users),
    //         ]);
    //     } catch (\Throwable $e) {
    //         Log::error('Failed to fetch admin users', [
    //             'error' => $e->getMessage(),
    //         ]);

    //         return response()->json([
    //             'status'  => false,
    //             'message' => 'Failed to fetch admin users.',
    //             'error'   => $e->getMessage(),
    //         ], 500);
    //     }
    // }


    /**
     * BigCommerce rule: store users can be created only by the store owner or
     * by a user holding Add Users for that store. $registryStoreId is central
     * stores.id. Returns a JSON error response, or null when allowed.
     */
    /**
     * BigCommerce user roles: when `role` is Sales Staff, Sales Manager or
     * Store Administrator, the request's `permissions` become that role's
     * permissions. "custom" (or no role) keeps the permissions sent.
     * An unknown role is left for validation to reject.
     */
    private function applyRolePreset(Request $request): void
    {
        $ids = Permission::idsForRole($request->input('role'));

        if ($ids !== null) {
            $request->merge(['permissions' => $ids]);
        }
    }

    private function denyStaffCreationUnlessAllowed(?int $registryStoreId, array $permissionIds = [])
    {
        $caller = auth('sanctum')->user();

        if (!$caller) {
            return response()->json([
                'status'  => false,
                'message' => 'Unauthenticated.',
            ], 401);
        }

        if (!$caller instanceof CentralUser || !$caller->canInStore(['add_users'], $registryStoreId)) {
            return response()->json([
                'status'  => false,
                'message' => 'You do not have permission to add users to this store.',
            ], 403);
        }

        // No privilege escalation: only permissions the caller holds here.
        if ($caller->ungrantablePermissionIds($permissionIds, $registryStoreId) !== []) {
            return response()->json([
                'status'  => false,
                'message' => 'You cannot grant permissions you do not have.',
            ], 403);
        }

        return null;
    }

    public function getAdminUsers(Request $request)
    {
        try {
            $central = DB::connection('central');
            // Central tables use the central registry ID (TEN-013).
            $storeId = current_registry_store_id();
            $registryStore = current_store_registry();

            if (!$storeId || !$registryStore) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Store not selected or token invalid.',
                ], 400);
            }

            $currentUser = auth('sanctum')->user();

            if (!$currentUser) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Unauthenticated.',
                ], 401);
            }

            // Selected store ka owner (central registry record se).
            $ownerId = (int) $registryStore->user_id;

            // Check access using the central registry store ID.
            $hasAccess = $central->table('user_permissions')
                ->where('user_id', $currentUser->id)
                ->where('store_id', $storeId)
                ->exists();

            $isOwner      = $ownerId === (int) $currentUser->id;
            $isSuperAdmin = (int) $currentUser->userRole === 1;

            if (!$hasAccess && !$isOwner && !$isSuperAdmin) {
                return response()->json([
                    'status'  => false,
                    'message' => 'You do not have access to this store.',
                ], 403);
            }

            // Fetch staff assigned to this store by central registry ID.
            $userIds = $central->table('store_user')
                ->where('store_id', $storeId)
                ->distinct()
                ->pluck('user_id');

            $users = CentralUser::on('central')
                ->where(function ($q) use ($userIds, $ownerId) {
                    // Store staff with allowed roles...
                    $q->where(function ($q) use ($userIds) {
                        // userRole 1 included: after an ownership transfer the
                        // previous owner can still own other stores (userRole 1)
                        // and is a staff member of this one.
                        $q->whereIn('id', $userIds)
                            ->whereIn('userRole', [1, 3, 4, 5, 6]);
                    })
                        // ...ya store ka owner (role filter ke baghair).
                        ->orWhere('id', $ownerId);
                })
                // BigCommerce lists every store user, the logged-in user too.
                // After an ownership transfer the previous owner (now admin)
                // stays visible in this list. Self-delete and self-deactivate
                // are still blocked by their own endpoints.
                // Owner sabse upar, baaki latest first.
                ->orderByRaw('CASE WHEN id = ? THEN 0 ELSE 1 END', [$ownerId])
                ->latest()
                ->get();

            // Role per user in this store, from assigned permission IDs
            // (one query). userRole cannot be used: a user can own another
            // store (userRole 1) and be an admin here.
            $permissionIdsByUser = $central->table('user_permissions')
                ->where('store_id', $storeId)
                ->whereIn('user_id', $users->pluck('id'))
                ->get(['user_id', 'permission_id'])
                ->groupBy('user_id');

            $data = $users->map(function ($user) use ($request, $ownerId, $currentUser, $permissionIdsByUser) {
                $row = (new UserResource($user))->resolve($request);
                $row['role'] = (int) $user->id === $ownerId
                    ? 'store_owner'
                    : Permission::roleForIds(
                        collect($permissionIdsByUser->get($user->id, []))
                            ->map(fn ($p) => (int) $p->permission_id)
                            ->all()
                    );
                // userRole in this list = the user's role in THIS store (same
                // numbers as the roles table), so the frontend keeps reading
                // userRole as before. users.userRole in the DB is not changed.
                $row['userRole'] = Permission::roleNumber($row['role']) ?? $row['userRole'];
                $row['isCurrentUser'] = (int) $user->id === (int) $currentUser->id;

                return $row;
            })->values();

            return response()->json([
                'status'  => true,
                'message' => 'Admin users fetched successfully.',
                'data'    => $data,
            ]);
        } catch (\Throwable $e) {
            Log::error('Failed to fetch admin users', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'status'  => false,
                'message' => 'Failed to fetch admin users.',
                'error'   => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }


    // public function getAdminUser($id)
    // {
    //     try {
    //         $storeId = current_store_id();

    //         if (!$storeId) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Store not selected or token invalid.'
    //             ], 400);
    //         }

    //         $hasAccess = DB::table('user_permissions')
    //             ->where('user_id', $id)
    //             ->where('store_id', $storeId)
    //             ->exists();

    //         if (!$hasAccess) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'User not found in this store.',
    //             ], 404);
    //         }

    //         $user = User::where('id', $id)
    //             ->where('userRole', '!=', 2)   // Customer exclude, baaki saare roles
    //             ->firstOrFail();

    //         // Get user permissions for this store
    //         $userPermissions = $user->permissions()
    //             ->where('user_permissions.store_id', $storeId)
    //             ->orderBy('group')
    //             ->orderBy('sort_order')
    //             ->get()
    //             ->groupBy('group')
    //             ->map(function ($items, $group) {
    //                 return [
    //                     'group' => $group,
    //                     'permissions' => $items->map(function ($p) {
    //                         return [
    //                             'id'    => $p->id,
    //                             'name'  => $p->name,
    //                             'label' => $p->label,
    //                             'slug'  => $p->slug,
    //                         ];
    //                     })->values(),
    //                 ];
    //             })->values();

    //         return response()->json([
    //             'status'      => true,
    //             'message'     => 'Admin user fetched successfully.',
    //             'data'        => new UserResource($user),
    //             'permissions' => $userPermissions,
    //         ]);
    //     } catch (ModelNotFoundException $e) {
    //         return response()->json([
    //             'status'  => false,
    //             'message' => 'Admin user not found.',
    //         ], 404);
    //     } catch (\Exception $e) {
    //         return response()->json([
    //             'status'  => false,
    //             'message' => 'Failed to fetch admin user.',
    //             'error'   => $e->getMessage(),
    //         ], 500);
    //     }
    // }

    public function getAdminUser($id)
    {
        try {
            $central = DB::connection('central');
            $storeId = current_registry_store_id();

            if (!$storeId) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Store not selected or token invalid.',
                ], 400);
            }

            $currentUser = auth('sanctum')->user();

            if (!$currentUser) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Unauthenticated.',
                ], 401);
            }

            // Authorize the caller for this store.
            $hasAccess = $central->table('user_permissions')
                ->where('user_id', $currentUser->id)
                ->where('store_id', $storeId)
                ->exists();

            $isOwner = Store::on('central')
                ->where('id', $storeId)
                ->where('user_id', $currentUser->id)
                ->exists();

            if (!$hasAccess && !$isOwner) {
                return response()->json([
                    'status'  => false,
                    'message' => 'You do not have access to this store.',
                ], 403);
            }

            // Requested user must have access to this store.
            $belongsToStore = $central->table('store_user')
                ->where('user_id', $id)
                ->where('store_id', $storeId)
                ->exists();

            if (!$belongsToStore) {
                return response()->json([
                    'status'  => false,
                    'message' => 'User not found in this store.',
                ], 404);
            }

            $user = CentralUser::on('central')
                ->where('userRole', '!=', 2)
                ->findOrFail($id);

            $userPermissions = Permission::on('central')
                ->join(
                    'user_permissions',
                    'permissions.id',
                    '=',
                    'user_permissions.permission_id'
                )
                ->where('user_permissions.user_id', $user->id)
                ->where('user_permissions.store_id', $storeId)
                ->select('permissions.*')
                ->orderBy('permissions.group')
                ->orderBy('permissions.sort_order')
                ->get()
                ->groupBy('group')
                ->map(function ($items, $group) {
                    return [
                        'group' => $group,
                        'permissions' => $items->map(function ($p) {
                            return [
                                'id'    => $p->id,
                                'name'  => $p->name,
                                'label' => $p->label,
                                'slug'  => $p->slug,
                            ];
                        })->values(),
                    ];
                })->values();

            // Role is derived from this store's assigned IDs. Owners implicitly
            // have the full permission catalogue.
            if ($user->ownsStore((int) $storeId)) {
                $userPermissions = Permission::allGrouped();
                $role = 'store_owner';
            } else {
                $role = Permission::roleForIds($central->table('user_permissions')
                    ->where('user_id', $user->id)
                    ->where('store_id', $storeId)
                    ->pluck('permission_id')
                    ->map(fn ($permissionId) => (int) $permissionId)
                    ->all());
            }

            // Staff action log (BigCommerce: "Store user 123 viewed").
            \App\Services\StoreLogService::staffStoreUser(
                (int) $user->id,
                'Store user ' . $user->id . ' viewed',
                'store_user_view',
                null,
                ['email' => $user->email]
            );

            // BigCommerce role shown in the user form. The store owner always
            // has every permission.
            if ($user->ownsStore((int) $storeId)) {
                $userPermissions = Permission::allGrouped();
                $role = 'store_owner';
            } else {
                $role = Permission::roleForIds(
                    $central->table('user_permissions')
                        ->where('user_id', $user->id)
                        ->where('store_id', $storeId)
                        ->pluck('permission_id')
                        ->all()
                );
            }

            // userRole = the role in THIS store, same as the user list.
            $data = (new UserResource($user))->resolve(request());
            $data['userRole'] = Permission::roleNumber($role) ?? $data['userRole'];
            $data['role'] = $role;

            return response()->json([
                'status'      => true,
                'message'     => 'Admin user fetched successfully.',
                'data'        => $data,
                'permissions' => $userPermissions,
                'role'        => $role,
            ]);
        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Admin user not found.',
            ], 404);
        } catch (\Throwable $e) {
            Log::error('Failed to fetch admin user', [
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'status'  => false,
                'message' => 'Failed to fetch admin user.',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    // public function updateAdminUser(Request $request, $id)
    // {
    //     try {
    //         $storeId = current_store_id();

    //         if (!$storeId) {
    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'Store not selected or token invalid.'
    //             ], 400);
    //         }

    //         $user = User::where('store_id', $storeId)
    //             ->where('userRole', '!=', 2)   // Customer exclude, baaki saare roles
    //             ->findOrFail($id);

    //         $request->validate([
    //             'firstName'     => 'nullable|string|max:100',
    //             'lastName'      => 'nullable|string|max:100',
    //             'email'         => 'nullable|email|unique:users,email,' . $user->id,
    //             //'password'      => 'nullable|string|min:6',
    //             'permissions'   => 'nullable|array',
    //             'permissions.*' => 'exists:permissions,id',
    //         ]);

    //         if ($request->filled('firstName') || $request->filled('lastName')) {
    //             $user->name = trim(
    //                 ($request->firstName ?? explode(' ', $user->name)[0] ?? '') . ' ' .
    //                     ($request->lastName ?? explode(' ', $user->name)[1] ?? '')
    //             );
    //         }

    //         if ($request->filled('email')) {
    //             $user->email = $request->email;
    //         }

    //         // if ($request->filled('password')) {
    //         //     $user->password = bcrypt($request->password);
    //         // }

    //         $user->save();

    //         // Update permissions
    //         if ($request->has('permissions')) {
    //             DB::table('user_permissions')
    //                 ->where('user_id', $user->id)
    //                 ->where('store_id', $storeId)
    //                 ->delete();

    //             $inserts = [];
    //             foreach ($request->permissions as $permId) {
    //                 $inserts[] = [
    //                     'user_id'       => $user->id,
    //                     'permission_id' => $permId,
    //                     'store_id'      => $storeId,
    //                     'created_at'    => now(),
    //                     'updated_at'    => now(),
    //                 ];
    //             }

    //             if (!empty($inserts)) {
    //                 DB::table('user_permissions')->insert($inserts);
    //             }
    //         }

    //         // Get updated permissions
    //         $userPermissions = $user->permissions()
    //             ->where('user_permissions.store_id', $storeId)
    //             ->orderBy('group')
    //             ->orderBy('sort_order')
    //             ->get()
    //             ->groupBy('group')
    //             ->map(function ($items, $group) {
    //                 return [
    //                     'group' => $group,
    //                     'permissions' => $items->map(function ($p) {
    //                         return [
    //                             'id'    => $p->id,
    //                             'name'  => $p->name,
    //                             'label' => $p->label,
    //                             'slug'  => $p->slug,
    //                         ];
    //                     })->values(),
    //                 ];
    //             })->values();

    //         return response()->json([
    //             'status'      => true,
    //             'message'     => 'Admin user updated successfully.',
    //             'data'        => new UserResource($user),
    //             'permissions' => $userPermissions,
    //         ]);
    //     } catch (ModelNotFoundException $e) {
    //         return response()->json([
    //             'status' => false,
    //             'message' => 'Admin user not found.',
    //         ], 404);
    //     } catch (\Exception $e) {
    //         return response()->json([
    //             'status' => false,
    //             'message' => 'Failed to update admin user.',
    //             'error' => $e->getMessage(),
    //         ], 500);
    //     }
    // }

    public function updateAdminUser(Request $request, $id)
    {
        try {
            $central = DB::connection('central');
            $storeId = current_registry_store_id();

            if (!$storeId) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Store not selected or token invalid.',
                ], 400);
            }

            $currentUser = auth('sanctum')->user();

            if (!$currentUser) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Unauthenticated.',
                ], 401);
            }

            // Authorize the caller for this store.
            $hasAccess = $central->table('user_permissions')
                ->where('user_id', $currentUser->id)
                ->where('store_id', $storeId)
                ->exists();

            $isOwner = Store::on('central')
                ->where('id', $storeId)
                ->where('user_id', $currentUser->id)
                ->exists();

            if (!$hasAccess && !$isOwner) {
                return response()->json([
                    'status'  => false,
                    'message' => 'You do not have access to this store.',
                ], 403);
            }

            // Find the staff account in central.users.
            $user = CentralUser::on('central')
                ->where('userRole', '!=', 2)
                ->findOrFail($id);

            $belongsToStore = $central->table('store_user')
                ->where('user_id', $user->id)
                ->where('store_id', $storeId)
                ->exists();

            if (!$belongsToStore) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Admin user not found.',
                ], 404);
            }

            // BigCommerce: the store owner account can only be changed by the owner.
            if ($user->ownsStore((int) $storeId) && (int) $user->id !== (int) $currentUser->id) {
                return response()->json([
                    'status'  => false,
                    'message' => 'The store owner can only be edited by the owner.',
                ], 403);
            }

            // Expand any preset before validating and checking grant authority.
            $this->applyRolePreset($request);

            $request->validate([
                'role'      => ['nullable', 'string', Rule::in(Permission::ROLES)],
                // BigCommerce user Status in this store.
                'status'    => ['sometimes', 'string', Rule::in([
                    \App\Services\StoreUserStatus::ACTIVE,
                    \App\Services\StoreUserStatus::INACTIVE,
                ])],
                'firstName' => 'nullable|string|max:100',
                'lastName'  => 'nullable|string|max:100',
                'email'     => [
                    'nullable',
                    'email',
                    \Illuminate\Validation\Rule::unique(
                        'central.users',
                        'email'
                    )->ignore($user->id),
                ],
                'permissions'   => 'sometimes|array',
                'permissions.*' => [
                    'integer',
                    'distinct',
                    'exists:central.permissions,id',
                ],
            ]);

            // ECOMAPI-01: central.users is a global identity shared by every
            // store the account belongs to. Another store's staff manager must
            // not be able to change it (account takeover through the email /
            // password-reset flow). Only the account itself may change its
            // email, unless the account belongs to this store alone.
            if (
                $request->filled('email')
                && strcasecmp((string) $request->email, (string) $user->email) !== 0
                && (int) $user->id !== (int) $currentUser->id
            ) {
                $otherMemberships = $central->table('store_user')
                    ->where('user_id', $user->id)
                    ->where('store_id', '!=', $storeId)
                    ->exists();
                $ownsAnyStore = Store::on('central')->where('user_id', $user->id)->exists();

                if ($otherMemberships || $ownsAnyStore) {
                    return response()->json([
                        'status'  => false,
                        'message' => 'This account belongs to other stores; only the account holder can change its email.',
                    ], 403);
                }
            }

            // ECOMAPI-11: no privilege escalation through user management.
            if (
                $request->has('permissions')
                && $currentUser instanceof CentralUser
                && $currentUser->ungrantablePermissionIds((array) $request->input('permissions', []), (int) $storeId) !== []
            ) {
                return response()->json([
                    'status'  => false,
                    'message' => 'You cannot grant permissions you do not have.',
                ], 403);
            }

            // BigCommerce user Status. The owner is always active, and a user
            // cannot make their own account inactive.
            $newIsActive = null;
            if ($request->has('status')) {
                $newIsActive = $request->input('status') === \App\Services\StoreUserStatus::ACTIVE;

                if (!$newIsActive && $user->ownsStore((int) $storeId)) {
                    return response()->json([
                        'status'  => false,
                        'message' => 'The store owner cannot be made inactive.',
                    ], 422);
                }

                if (!$newIsActive && (int) $user->id === (int) $currentUser->id) {
                    return response()->json([
                        'status'  => false,
                        'message' => 'You cannot make your own account inactive.',
                    ], 422);
                }

                if (!\App\Services\StoreUserStatus::supported()) {
                    return response()->json([
                        'status'  => false,
                        'message' => 'User status is not available yet. Please run the central migrations.',
                    ], 422);
                }
            }

            // Snapshot for the staff action log (taken before any change).
            $logStatusBefore = \App\Services\StoreUserStatus::statusFor((int) $user->id, (int) $storeId);
            $logUserBefore = ['name' => $user->name, 'email' => $user->email];
            $logPermissionIdsBefore = [];
            try {
                $logPermissionIdsBefore = $central->table('user_permissions')
                    ->where('user_id', $user->id)
                    ->where('store_id', $storeId)
                    ->pluck('permission_id')
                    ->map(fn($id) => (int) $id)
                    ->all();
            } catch (\Throwable $logEx) {
                Log::warning('Store user log snapshot failed', ['error' => $logEx->getMessage()]);
            }

            $central->beginTransaction();

            try {
                if (
                    $request->filled('firstName') ||
                    $request->filled('lastName')
                ) {
                    $nameParts = preg_split(
                        '/\s+/',
                        trim($user->name),
                        2
                    );

                    $firstName = $request->input(
                        'firstName',
                        $nameParts[0] ?? ''
                    );

                    $lastName = $request->input(
                        'lastName',
                        $nameParts[1] ?? ''
                    );

                    $user->name = trim($firstName . ' ' . $lastName);
                }

                if ($request->filled('email')) {
                    $user->email = $request->email;
                }

                // Save central.users.
                $user->save();

                // Status of this store's membership only.
                if ($newIsActive !== null) {
                    \App\Services\StoreUserStatus::set((int) $user->id, (int) $storeId, $newIsActive);
                }

                // Update permissions for this store only.
                if ($request->has('permissions')) {
                    $permissionIds = array_values(array_unique(
                        array_map(
                            'intval',
                            $request->input('permissions', [])
                        )
                    ));

                    $central->table('user_permissions')
                        ->where('user_id', $user->id)
                        ->where('store_id', $storeId)
                        ->delete();

                    $inserts = [];

                    foreach ($permissionIds as $permissionId) {
                        $inserts[] = [
                            'user_id'       => $user->id,
                            'permission_id' => $permissionId,
                            'store_id'      => $storeId,
                            'created_at'    => now(),
                            'updated_at'    => now(),
                        ];
                    }

                    if ($inserts) {
                        $central->table('user_permissions')
                            ->insert($inserts);
                    }
                }

                $central->commit();
            } catch (\Throwable $e) {
                $central->rollBack();
                throw $e;
            }

            $userPermissions = Permission::on('central')
                ->join(
                    'user_permissions',
                    'permissions.id',
                    '=',
                    'user_permissions.permission_id'
                )
                ->where('user_permissions.user_id', $user->id)
                ->where('user_permissions.store_id', $storeId)
                ->select('permissions.*')
                ->orderBy('permissions.group')
                ->orderBy('permissions.sort_order')
                ->get()
                ->groupBy('group')
                ->map(function ($items, $group) {
                    return [
                        'group' => $group,
                        'permissions' => $items->map(function ($p) {
                            return [
                                'id'    => $p->id,
                                'name'  => $p->name,
                                'label' => $p->label,
                                'slug'  => $p->slug,
                            ];
                        })->values(),
                    ];
                })->values();

            // ===================== STAFF ACTION LOG =====================
            try {
                $logUserAfter = ['name' => $user->name, 'email' => $user->email];
                $logChanges   = \App\Services\StoreLogService::diff($logUserBefore, $logUserAfter);

                \App\Services\StoreLogService::staffStoreUser(
                    (int) $user->id,
                    'Store user ' . $user->id . ' updated',
                    'store_user_update',
                    $logChanges ? array_map(fn($c) => $c['old'], $logChanges) : null,
                    $logChanges ? array_map(fn($c) => $c['new'], $logChanges) : null
                );

                // BigCommerce: "Store user 123 status changed to inactive".
                $logStatusAfter = \App\Services\StoreUserStatus::statusFor((int) $user->id, (int) $storeId);
                if ($logStatusAfter !== $logStatusBefore) {
                    \App\Services\StoreLogService::staffStoreUser(
                        (int) $user->id,
                        'Store user ' . $user->id . ' status changed to ' . $logStatusAfter,
                        'store_user_status',
                        ['status' => $logStatusBefore],
                        ['status' => $logStatusAfter]
                    );
                }

                if ($request->has('permissions')) {
                    $permissionIdsAfter = array_map('intval', $request->input('permissions', []));
                    $added   = array_values(array_diff($permissionIdsAfter, $logPermissionIdsBefore));
                    $removed = array_values(array_diff($logPermissionIdsBefore, $permissionIdsAfter));

                    if ($added || $removed) {
                        $names = Permission::on('central')
                            ->whereIn('id', array_unique(array_merge($permissionIdsAfter, $logPermissionIdsBefore)))
                            ->pluck('name', 'id');

                        $toNames = fn(array $ids) => collect($ids)
                            ->map(fn($id) => $names[$id] ?? (string) $id)
                            ->values()
                            ->all();

                        $currentNames = $toNames($permissionIdsAfter);

                        // BigCommerce: "( 123's permissions changed Manage_Orders, Edit_Orders, ... )"
                        \App\Services\StoreLogService::staffStoreUser(
                            (int) $user->id,
                            '( ' . $user->id . "'s permissions changed "
                                . ($currentNames ? implode(', ', $currentNames) : 'No permissions') . ' )',
                            'store_user_permissions',
                            ['permissions' => $toNames($logPermissionIdsBefore)],
                            [
                                'permissions' => $currentNames,
                                'added'       => $toNames($added),
                                'removed'     => $toNames($removed),
                            ]
                        );
                    }
                }
            } catch (\Throwable $logEx) {
                Log::warning('Store user update log failed', ['error' => $logEx->getMessage()]);
            }
            // ===================== STAFF ACTION LOG END =====================

            // Role in THIS store after the update (from its permissions), so
            // the response matches what GET returns next.
            $role = $user->ownsStore((int) $storeId)
                ? 'store_owner'
                : Permission::roleForIds(
                    $central->table('user_permissions')
                        ->where('user_id', $user->id)
                        ->where('store_id', $storeId)
                        ->pluck('permission_id')
                        ->all()
                );
            $data = (new UserResource($user))->resolve($request);
            $data['userRole'] = Permission::roleNumber($role) ?? $data['userRole'];
            $data['role'] = $role;

            return response()->json([
                'status'      => true,
                'message'     => 'Admin user updated successfully.',
                'data'        => $data,
                'permissions' => $userPermissions,
                'role'        => $role,
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            // Invalid input is a 422 validation error, not a server error.
            throw $e;
        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Admin user not found.',
            ], 404);
        } catch (\Throwable $e) {
            Log::error('Failed to update admin user', [
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'status'  => false,
                'message' => 'Failed to update admin user.',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    // public function deleteAdminUser($id)
    // {
    //     try {
    //         $storeId = current_store_id();

    //         if (!$storeId) {
    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'Store not selected or token invalid.'
    //             ], 400);
    //         }

    //         $currentUser = auth('sanctum')->user();

    //         if ($currentUser->id == $id) {
    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'You cannot delete your own account.',
    //             ], 403);
    //         }

    //         $user = User::where('store_id', $storeId)
    //             ->where('userRole', '!=', 2)   // Customer exclude, baaki saare roles
    //             ->findOrFail($id);

    //         // Delete permissions
    //         DB::table('user_permissions')
    //             ->where('user_id', $user->id)
    //             ->where('store_id', $storeId)
    //             ->delete();

    //         // Delete tokens
    //         $user->tokens()->delete();

    //         // Delete user
    //         $user->delete();

    //         return response()->json([
    //             'status' => true,
    //             'message' => 'Admin user deleted successfully.',
    //         ]);
    //     } catch (ModelNotFoundException $e) {
    //         return response()->json([
    //             'status' => false,
    //             'message' => 'Admin user not found.',
    //         ], 404);
    //     } catch (\Exception $e) {
    //         return response()->json([
    //             'status' => false,
    //             'message' => 'Failed to delete admin user.',
    //             'error' => $e->getMessage(),
    //         ], 500);
    //     }
    // }

    public function deleteAdminUser($id)
    {
        try {
            $central = DB::connection('central');
            $storeId = current_registry_store_id();

            if (!$storeId) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Store not selected or token invalid.',
                ], 400);
            }

            $currentUser = auth('sanctum')->user();

            if (!$currentUser) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Unauthenticated.',
                ], 401);
            }

            if ((int) $currentUser->id === (int) $id) {
                return response()->json([
                    'status'  => false,
                    'message' => 'You cannot delete your own account.',
                ], 403);
            }

            // Find the staff account in central.users.
            $user = CentralUser::on('central')
                ->where('userRole', '!=', 2)
                ->findOrFail($id);

            $belongsToStore = $central->table('store_user')
                ->where('user_id', $user->id)
                ->where('store_id', $storeId)
                ->exists();

            if (!$belongsToStore) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Admin user not found.',
                ], 404);
            }

            // BigCommerce: the store owner account cannot be deleted.
            if ($user->ownsStore((int) $storeId)) {
                return response()->json([
                    'status'  => false,
                    'message' => 'The store owner cannot be deleted.',
                ], 403);
            }

            // Only owners or users with store permissions can manage users.
            $hasAccess = $central->table('user_permissions')
                ->where('user_id', $currentUser->id)
                ->where('store_id', $storeId)
                ->exists();

            $isOwner = Store::on('central')
                ->where('id', $storeId)
                ->where('user_id', $currentUser->id)
                ->exists();

            if (!$hasAccess && !$isOwner) {
                return response()->json([
                    'status'  => false,
                    'message' => 'You do not have access to this store.',
                ], 403);
            }

            $central->beginTransaction();

            try {
                // Remove permissions for this store only.
                $central->table('user_permissions')
                    ->where('user_id', $user->id)
                    ->where('store_id', $storeId)
                    ->delete();

                // Remove this store membership only.
                $central->table('store_user')
                    ->where('user_id', $user->id)
                    ->where('store_id', $storeId)
                    ->delete();

                // Preserve the central account if it belongs to another store.
                $hasOtherStores = $central->table('store_user')
                    ->where('user_id', $user->id)
                    ->exists();

                if (!$hasOtherStores) {
                    $user->tokens()->delete();
                    $user->delete();
                }

                $central->commit();
            } catch (\Throwable $e) {
                $central->rollBack();
                throw $e;
            }

            // Staff action log (BigCommerce: "Store user 123 deleted").
            \App\Services\StoreLogService::staffStoreUser(
                (int) $id,
                'Store user ' . (int) $id . ' deleted',
                'store_user_delete',
                ['email' => $user->email, 'name' => $user->name],
                null
            );

            return response()->json([
                'status'  => true,
                'message' => 'Admin user deleted successfully.',
            ]);
        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Admin user not found.',
            ], 404);
        } catch (\Throwable $e) {
            Log::error('Failed to delete admin user', [
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'status'  => false,
                'message' => 'Failed to delete admin user.',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    // public function forgotPassword(Request $request)
    // {
    //     try {
    //         $validator = Validator::make($request->all(), [
    //             'email' => 'required|email|exists:users,email',
    //         ]);

    //         if ($validator->fails()) {
    //             return response()->json([
    //                 'status' => false,
    //                 'errors' => $validator->errors(),
    //             ], 422);
    //         }

    //         DB::table('password_reset_tokens')->where('email', $request->email)->delete();

    //         $status = Password::sendResetLink(
    //             $request->only('email')
    //         );

    //         return response()->json([
    //             'status' => $status === Password::RESET_LINK_SENT,
    //             'message' => 'Reset link sent to your email.',
    //         ]);
    //     } catch (Exception $e) {
    //         Log::error('Forgot password failed: ' . $e->getMessage());

    //         return response()->json([
    //             'status' => false,
    //             'message' => 'Something went wrong while sending the reset link.',
    //         ], 500);
    //     }
    // }

    public function forgotPassword(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'email' => 'required|email',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'status' => false,
                    'errors' => $validator->errors(),
                ], 422);
            }

            // Resolve the store from the x-store-hash middleware.
            $storeId = current_store_id();

            if (!$storeId) {
                return response()->json([
                    'status' => false,
                    'message' => 'Store not selected.',
                ], 400);
            }

            $email = strtolower(trim($request->input('email')));

            // Find the customer in the current tenant only.
            $user = User::query()
                ->whereRaw('LOWER(email) = ?', [$email])
                ->where('store_id', $storeId)
                ->where('userRole', 2)
                ->first();

            // ECOMAPI-18: identical response whether or not the account
            // exists (no account enumeration).
            if (!$user) {
                return response()->json([
                    'status' => true,
                    'message' => 'If an account exists for this email, a password reset link has been sent.',
                ]);
            }

            // Use the configured password broker.
            $broker = Password::broker();

            // Prevent repeated reset emails during the throttle period.
            $repository = $broker->getRepository();

            if ($repository->recentlyCreatedToken($user)) {
                // Same response as above: a 429 would confirm the account.
                return response()->json([
                    'status' => true,
                    'message' => 'If an account exists for this email, a password reset link has been sent.',
                ]);
            }

            // Create a token for this exact, tenant-scoped user.
            $token = $broker->createToken($user);

            // Sends CustomResetPasswordNotification via User model.
            $user->sendPasswordResetNotification($token);

            return response()->json([
                'status' => true,
                'message' => 'If an account exists for this email, a password reset link has been sent.',
            ]);
        } catch (\Throwable $e) {
            Log::error('Forgot password failed', [
                'error' => $e->getMessage(),
                'store_id' => current_store_id(),
            ]);

            return response()->json([
                'status' => false,
                'message' => 'Something went wrong while sending the reset link.',
            ], 500);
        }
    }

    public function adminForgotPassword(Request $request)
    {
        try {

            $validator = Validator::make($request->all(), [
                'email' => 'required|email',
                // The requesting store, when not sent as X-Store-Hash.
                'storeHash' => 'nullable|string|max:100',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'status' => false,
                    'errors' => $validator->errors()
                ], 422);
            }

            $user = CentralUser::on('central')->where('email', $request->email)->first();

            // The requesting store (X-Store-Hash, or storeHash in the body)
            // decides the context. A user who is not a member of
            // that store gets the same response as an unknown email, and no
            // token or email (ECOMAPI-18).
            $resetContext = $user ? $this->adminResetContext($request, $user) : null;

            // Diagnostics only (no email address): a reset with no store, or
            // with a store that was not accepted, is not store branded.
            if ($user && ($resetContext === null || $resetContext['store'] === null)) {
                $requestedStoreHash = $this->requestStoreHash($request);

                Log::info('Admin password reset without store context', [
                    'storeHashSent' => $requestedStoreHash !== null,
                    'storeHash' => is_string($requestedStoreHash) ? $requestedStoreHash : null,
                    'accepted' => $resetContext !== null,
                    'snakeCaseStoreHashSent' => $request->has('store_hash'),
                ]);
            }

            // ECOMAPI-18: identical response whether or not the account exists.
            if (!$user || $resetContext === null) {
                return response()->json([
                    'status' => true,
                    'message' => 'If an account exists for this email, a password reset link has been sent.'
                ]);
            }

            $resetStore = $resetContext['store'];

            // Store-bound central token, and a link carrying storeHash.
            $resetLink = $this->adminResetLink($user, $resetStore);

            // Email branding (name, logo, URL). Without a store in the
            // request, the user's own store is used for branding only: the
            // token and link above stay unscoped.
            $brandingStore = $resetStore ?? $this->adminBrandingStore($user);

            // The mail gets the resolved store itself, never request or
            // global state, so a queued copy keeps this store's context.
            Mail::to($user->email)->send(
                new AdminForgotPasswordMail(
                    $user->name,
                    $user->email,
                    $resetLink,
                    $brandingStore
                )
            );

            return response()->json([
                'status' => true,
                'message' => 'If an account exists for this email, a password reset link has been sent.'
            ]);
        } catch (\Exception $e) {

            Log::error($e);

            return response()->json([
                'status' => false,
                'message' => $e->getMessage()
            ], 500);
        }
    }

    // public function adminResetPassword(Request $request)
    // {
    //     try {

    //         $request->validate([
    //             'email' => 'required|email',
    //             'token' => 'required',
    //             'password' => 'required|min:8|confirmed',
    //         ]);

    //         $reset = DB::table('password_reset_tokens')
    //             ->where('email', $request->email)
    //             ->first();

    //         if (!$reset) {
    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'Invalid reset request.'
    //             ], 400);
    //         }

    //         // Check Token
    //         if (!Hash::check($request->token, $reset->token)) {
    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'Invalid or expired token.'
    //             ], 400);
    //         }

    //         // Expire after 60 minutes
    //         if (Carbon::parse($reset->created_at)->addMinutes(60)->isPast()) {

    //             DB::table('password_reset_tokens')
    //                 ->where('email', $request->email)
    //                 ->delete();

    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'Reset link has expired.'
    //             ], 400);
    //         }

    //         $user = User::where('email', $request->email)->first();

    //         if (!$user) {
    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'User not found.'
    //             ], 404);
    //         }

    //         $user->update([
    //             'password' => Hash::make($request->password)
    //         ]);

    //         DB::table('password_reset_tokens')
    //             ->where('email', $request->email)
    //             ->delete();

    //         Mail::to($user->email)->send(
    //             new PasswordResetSuccessMail($user)
    //         );

    //         return response()->json([
    //             'status' => true,
    //             'message' => 'Password reset successfully.'
    //         ]);
    //     } catch (\Exception $e) {

    //         return response()->json([
    //             'status' => false,
    //             'message' => $e->getMessage()
    //         ], 500);
    //     }
    // }


    public function adminResetPassword(Request $request)
    {
        try {
            $request->validate([
                'email'                 => 'required|email',
                'token'                 => 'required|string',
                'password'              => 'required|min:8|confirmed',
                // storeHash from the reset link, when not sent as X-Store-Hash.
                'storeHash'             => 'nullable|string|max:100',
            ]);

            $central = DB::connection('central');

            $reset = $central->table('password_reset_tokens')
                ->where('email', $request->email)
                ->first();

            if (!$reset) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Invalid reset request.',
                ], 400);
            }

            // Users are stored in the central database.
            $user = CentralUser::on('central')
                ->where('email', $request->email)
                ->first();

            if (!$user) {
                return response()->json([
                    'status'  => false,
                    'message' => 'User not found.',
                ], 404);
            }

            // The token verifies only through the store it was issued for:
            // the same X-Store-Hash context, and the user still a member.
            $resetContext = $this->adminResetContext($request, $user);

            $tokenValid = $resetContext !== null && Hash::check(
                $this->adminResetTokenSubject($resetContext['scope'], (string) $request->token),
                $reset->token
            );

            // Backward compatibility: links issued before tokens were bound
            // to a store carry no storeHash, and their token was hashed on
            // its own. Accept such a token only when the request names no
            // store, so it never verifies through a store's flow. These
            // tokens expire within 60 minutes like every other token.
            if (!$tokenValid && $resetContext !== null && $resetContext['store'] === null) {
                $tokenValid = Hash::check((string) $request->token, $reset->token);
            }

            if (!$tokenValid) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Invalid or expired token.',
                ], 400);
            }

            // Expire reset tokens after 60 minutes.
            if (Carbon::parse($reset->created_at)->addMinutes(60)->isPast()) {
                $central->table('password_reset_tokens')
                    ->where('email', $request->email)
                    ->delete();

                return response()->json([
                    'status'  => false,
                    'message' => 'Reset link has expired.',
                ], 400);
            }

            $user->password = Hash::make($request->password);
            $user->save();

            // ECOMAPI-32: a reset ends every existing session of the account.
            $user->tokens()->delete();

            $central->table('password_reset_tokens')
                ->where('email', $request->email)
                ->delete();

            try {
                Mail::to($user->email)->send(
                    PasswordResetSuccessMail::forDashboardStore($user, $resetContext['store'])
                );
            } catch (\Throwable $mailError) {
                Log::error('Password reset success email failed', [
                    'email' => $user->email,
                    'error' => $mailError->getMessage(),
                ]);
            }

            return response()->json([
                'status'  => true,
                'message' => 'Password reset successfully.',
            ]);
        } catch (\Throwable $e) {
            Log::error('Admin password reset failed', [
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'status'  => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Store context of an admin (dashboard) password reset.
     *
     * The requesting store is named by the request itself: the X-Store-Hash
     * header, or storeHash in the body (the reset page reads storeHash from
     * the reset link). It is never inferred from the email:
     *
     * - Store named: that active store, and only when the user owns it or has
     *   an active central store_user membership in it.
     * - No store named: no store ("platform" scope). The email is not
     *   branded for any store and the token verifies only without a store.
     *
     * Returns null when the request names a store the user cannot reset
     * through (unknown, inactive, not a member, or header and body disagree).
     *
     * @return array{store: ?Store, scope: string}|null
     */
    private function adminResetContext(Request $request, CentralUser $user): ?array
    {
        $storeHash = $this->requestStoreHash($request);

        if ($storeHash === false) {
            return null;
        }

        if ($storeHash === null) {
            return ['store' => null, 'scope' => $this->adminResetScope(null)];
        }

        $store = $this->adminResetStores($user)->first(
            fn (Store $store) => hash_equals((string) $store->store_hash, $storeHash)
        );

        return $store ? ['store' => $store, 'scope' => $this->adminResetScope($store)] : null;
    }

    /**
     * Store used only to brand the forgot-password email when the request
     * names no store: the first active store the user owns, else the first
     * active store they belong to; null when they have none. It never
     * scopes the reset token.
     */
    private function adminBrandingStore(CentralUser $user): ?Store
    {
        $stores = $this->adminResetStores($user);

        return $stores->first(fn (Store $store) => (int) $store->user_id === (int) $user->id)
            ?? $stores->first();
    }

    /**
     * Active stores the user may reset a password through: stores they own
     * (stores.user_id) or belong to through central store_user. A membership
     * marked inactive for a store does not count for that store.
     */
    private function adminResetStores(CentralUser $user)
    {
        $memberships = DB::connection('central')->table('store_user')
            ->where('user_id', $user->id);

        if (\App\Services\StoreUserStatus::supported()) {
            $memberships->where(function ($query) {
                $query->where('is_active', true)->orWhereNull('is_active');
            });
        }

        $memberStoreIds = $memberships->pluck('store_id');

        return Store::on('central')
            ->where('provisioning_status', 'active')
            ->where(function ($query) use ($user, $memberStoreIds) {
                $query->where('user_id', $user->id)
                    ->orWhereIn('id', $memberStoreIds);
            })
            ->orderBy('id')
            ->get();
    }

    /**
     * The store hash the request names: the X-Store-Hash header (or a
     * storeHash header), else storeHash in the body. Null when none is
     * given; false when the header and the body name different stores.
     */
    private function requestStoreHash(Request $request): string|false|null
    {
        $normalize = function ($value): ?string {
            $value = is_string($value) ? trim($value) : '';

            return $value !== '' ? $value : null;
        };

        $headerHash = $normalize(
            $request->header('x-store-hash')
                ?: $request->header('storeHash')
        );

        $bodyHash = $normalize($request->input('storeHash'));

        if ($headerHash !== null && $bodyHash !== null && !hash_equals($headerHash, $bodyHash)) {
            return false;
        }

        return $headerHash ?? $bodyHash;
    }

    /** Token scope of a store (by its store hash), or "platform" for none. */
    private function adminResetScope(?Store $store): string
    {
        return $store ? 'store:' . $store->store_hash : 'platform';
    }

    /**
     * Issue an admin (dashboard) password-reset token and return its link.
     *
     * The token stays in central password_reset_tokens (one per email: a new
     * one replaces the old) and is bound to the store, so it verifies only
     * through that store's reset. The link is the dashboard reset page with
     * token, email and, for a store, storeHash, all URL-encoded:
     * {DASHBOARD_URL}/forgot-password?token=...&email=...&storeHash=...
     */
    private function adminResetLink(CentralUser $user, ?Store $store): string
    {
        $central = DB::connection('central');
        $central->table('password_reset_tokens')
            ->where('email', $user->email)
            ->delete();

        $plainToken = Str::random(64);

        $central->table('password_reset_tokens')->insert([
            'email' => $user->email,
            'token' => Hash::make($this->adminResetTokenSubject($this->adminResetScope($store), $plainToken)),
            'created_at' => Carbon::now(),
        ]);

        $query = ['token' => $plainToken, 'email' => $user->email];

        if ($store) {
            $query['storeHash'] = (string) $store->store_hash;
        }

        return rtrim((string) config('app.dashboard_url'), '/')
            . '/forgot-password?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    /** Central Store for a store hash, as a model (mail branding, links). */
    private function centralStoreForHash(?string $storeHash): ?Store
    {
        return is_string($storeHash) && $storeHash !== ''
            ? Store::on('central')->where('store_hash', $storeHash)->first()
            : null;
    }

    /**
     * What a reset token's hash is made from: the store scope and the token.
     * Digested first so the whole value stays inside bcrypt's 72-byte input.
     */
    private function adminResetTokenSubject(string $scope, string $plainToken): string
    {
        return hash('sha256', $scope . '|' . $plainToken);
    }

    public function resetPassword(Request $request)
    {
        // Outside the try: a validation failure is a 422 {message, errors}.
        // No `exists:users,email` rule: an unknown email must look exactly
        // like a wrong token (no account enumeration).
        $request->validate([
            'email'    => 'required|string|email',
            'password' => 'required|string|min:8',
            'token'    => 'required|string',
        ]);

        try {
            $request->merge([
                'password_confirmation' => $request->password,
            ]);

            $resetUser = null;

            // Scoped to this store's customers (the broker adds every
            // non-password credential as a where clause).
            $status = Password::reset(
                $request->only('email', 'password', 'password_confirmation', 'token') + [
                    'store_id' => current_store_id(),
                    'userRole' => 2,
                ],
                function ($user, $password) use (&$resetUser) {
                    $user->forceFill([
                        'password' => Hash::make($password),
                    ])->save();

                    // ECOMAPI-32: a reset ends every existing session.
                    $user->tokens()->delete();

                    $resetUser = $user;
                }
            );

            if ($status !== Password::PASSWORD_RESET) {
                // Unknown email and wrong/expired token give the same answer.
                return response()->json([
                    'status'  => false,
                    'message' => __(Password::INVALID_TOKEN),
                ], 400);
            }

            if ($status === Password::PASSWORD_RESET) {
                $user = $resetUser;

                if ($user) {
                    // Confirmation email follows the store's "password_reset" template toggle.
                    // A mail failure must not turn a completed reset into an error.
                    try {
                        if (app(TransactionalEmailService::class)->isEnabled(current_store_id(), 'password_reset')) {
                            Mail::to($user->email)->send(new PasswordResetSuccessMail($user));
                        }
                    } catch (\Throwable $mailError) {
                        Log::error('Password reset confirmation email failed', ['error' => $mailError->getMessage()]);
                    }

                    $customerId = $user->customer_id ?? null;

                    if (!$customerId && $user->customer) {
                        $customerId = $user->customer->id;
                    }

                    if ($customerId) {
                        \App\Models\Customer::where('id', $customerId)
                            ->where('force_password_reset', 1)
                            ->update([
                                'force_password_reset' => 0,
                            ]);
                    }
                }
            }

            return response()->json([
                'status'  => $status === Password::PASSWORD_RESET,
                'message' => __($status),
            ], $status === Password::PASSWORD_RESET ? 200 : 400);
        } catch (\Throwable $e) {
            Log::error('Customer password reset failed', ['error' => $e->getMessage()]);

            return response()->json([
                'status'  => false,
                'message' => 'Something went wrong while resetting the password.',
            ], 500);
        }
    }
    public function logout(Request $request)
    {
        try {
            $user = $request->user();

            if (!$user) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Unauthenticated',
                ], 401);
            }

            // Current token revoke karo (jo request ke saath aaya hai)
            if ($user->currentAccessToken()) {
                $user->currentAccessToken()->delete();
            }

            return response()->json([
                'status'  => true,
                'message' => 'Logout successful',
            ]);
        } catch (\Exception $e) {
            \Log::error('Logout Error: ' . $e->getMessage());

            return response()->json([
                'status'  => false,
                'message' => 'Logout failed',
            ], 500);
        }
    }

    public function adminLogout(Request $request)
    {
        try {
            $user = $request->user();

            if (!$user) {
                return response()->json([
                    'status' => false,
                    'message' => 'Unauthenticated',
                ], 401);
            }

            $token = $user->currentAccessToken();

            if ($token) {
                $token->delete();
            }

            return response()->json([
                'status' => true,
                'message' => 'Admin logout successful',
            ]);
        } catch (\Throwable $e) {
            \Log::error('Admin logout failed', [
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'status' => false,
                'message' => 'Admin logout failed',
            ], 500);
        }
    }

    public function customerLogout(Request $request)
    {
        try {
            $user = $request->user();

            if (!$user) {
                return response()->json([
                    'status' => false,
                    'message' => 'Unauthenticated',
                ], 401);
            }

            $token = $user->currentAccessToken();

            if ($token) {
                $token->delete();
            }

            return response()->json([
                'status' => true,
                'message' => 'Customer logout successful',
            ]);
        } catch (\Throwable $e) {
            \Log::error('Customer logout failed', [
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'status' => false,
                'message' => 'Customer logout failed',
            ], 500);
        }
    }

    public function updateName(Request $request)
    {
        try {
            // ✅ Validate input
            $validator = Validator::make($request->all(), [
                'firstName' => 'nullable|string|max:100',
                'lastName'  => 'nullable|string|max:100',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'status' => false,
                    'message' => 'Validation errors',
                    'errors' => $validator->errors()
                ], 422);
            }

            // ✅ Get authenticated user
            $user = $request->user();

            // ✅ Update concatenated name
            $user->name = trim($request->firstName . ' ' . $request->lastName);
            $user->save();

            return response()->json([
                'status' => true,
                'message' => 'Name updated successfully',
                'user' => new UserResource($user),
            ], 200);
        } catch (\Exception $e) {
            \Log::error('Update name failed: ' . $e->getMessage());

            return response()->json([
                'status' => false,
                'message' => 'Something went wrong while updating the name',
            ], 500);
        }
    }

    public function updateEmail(Request $request)
    {
        try {
            // ✅ Validate inputs
            $validator = Validator::make($request->all(), [
                'newEmail' => 'nullable|email|unique:users,email',
                'password' => 'required|string',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'status' => false,
                    'message' => 'Validation errors',
                    'errors' => $validator->errors()
                ], 422);
            }

            $user = $request->user(); // currently logged-in user

            // ✅ Check password
            if (!Hash::check($request->password, $user->password)) {
                return response()->json([
                    'status' => false,
                    'message' => 'Incorrect password.',
                ], 401);
            }

            DB::beginTransaction();

            // ✅ Update email in users table
            $user->email = $request->newEmail;
            $user->save();

            // ✅ Update email in customers table if linked
            if ($user->customer) {
                $user->customer->email = $request->newEmail;
                $user->customer->save();
            }

            DB::commit();

            return response()->json([
                'status' => true,
                'message' => 'Email updated successfully.',
                'user' => new UserResource($user),
            ], 200);
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Email update failed: ' . $e->getMessage());

            return response()->json([
                'status' => false,
                'message' => 'Something went wrong while updating email.',
            ], 500);
        }
    }

    public function updatePassword(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'currentPassword' => 'required|string',
                'newPassword'     => 'required|string',
                'confirmPassword' => 'required|string|same:newPassword',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'status' => false,
                    'message' => 'Validation errors',
                    'errors' => $validator->errors(),
                ], 422);
            }

            $user = $request->user();

            if (!$user) {
                return response()->json([
                    'status' => false,
                    'message' => 'Unauthenticated.',
                ], 401);
            }

            // Check current password
            if (!Hash::check($request->currentPassword, $user->password)) {
                return response()->json([
                    'status' => false,
                    'message' => 'Current password is incorrect.',
                ], 401);
            }

            // Prevent reusing the same password
            if (Hash::check($request->newPassword, $user->password)) {
                return response()->json([
                    'status' => false,
                    'message' => 'New password cannot be the same as the current password.',
                ], 400);
            }

            // Update password
            $user->password = Hash::make($request->newPassword);
            $user->save();

            // Delete all tokens - logout from all devices
            $user->tokens()->delete();

            return response()->json([
                'status' => true,
                'message' => 'Password updated successfully. Please login again.',
            ], 200);
        } catch (\Exception $e) {
            \Log::error('Password update failed: ' . $e->getMessage());

            return response()->json([
                'status' => false,
                'message' => 'Something went wrong while updating the password.',
            ], 500);
        }
    }

    public function loginAsCustomer(Request $request)
    {
        try {
            $request->validate([
                'customer_id' => 'required|integer',
            ]);

            $storeId = current_store_id();
            if (!$storeId) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Store not selected.',
                ], 400);
            }

            // ECOMAPI-12: shopper accounts and their storefront tokens live
            // in the tenant database. On api/dashboard/* the User model
            // defaults to central, so the connection is pinned explicitly.
            $user = User::on('tenant')
                ->where('customer_id', $request->customer_id)
                ->where('store_id', $storeId)
                ->where('userRole', 2)
                ->first();

            if (!$user) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Customer user not found.',
                ], 404);
            }

            // Purani sari customer sessions expire
            $user->tokens()
                ->whereIn('name', ['customerToken', 'customer_login'])
                ->delete();

            // Expiry is set on creation (the token row is on the tenant
            // connection, which findToken() does not search on dashboard paths).
            $expireAt       = now()->addHours(24);
            $tokenResult    = $user->createToken('customer_login', ['*'], $expireAt);
            $plainTextToken = $tokenResult->plainTextToken;

            return response()->json([
                'status'   => true,
                'message'  => 'Customer logged in successfully.',
                'token'    => $plainTextToken,
                'expireAt' => $expireAt->toDateTimeString(),
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status'  => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    public function getCustomerProfile(Request $request)
    {
        try {
            $user = auth('sanctum')->user();
            if (!$user) {
                return response()->json([
                    'status' => false,
                    'message' => 'User not authenticated.'
                ], 401);
            }

            $storeId = current_store_id();
            // current_store_id() is stores.legacy_store_id, not stores.id.
            $store = app(\App\Services\StoreIdentity::class)->storeModelForStoreId((int) $storeId);
            $customer = $user->customer;

            // Current token ka expiry nikalo
            $currentToken = $user->currentAccessToken();
            $expireAt = $currentToken->expires_at ?? now()->addHours(24)->toDateTimeString();

            return response()->json([
                'status'   => true,
                'message'  => 'Customer profile retrieved successfully.',
                'token'    => $request->bearerToken(),
                'expireAt' => $expireAt,
                'store'    => $store ? new StoreResource($store) : null,
                'customer' => $customer ? new CustomerResource($customer) : null,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    // public function sendMagicLink(Request $request)
    // {
    //     $request->validate([
    //         'email' => 'required|email',
    //     ]);

    //     $storeId = current_store_id();

    //     if (!$storeId || !Store::where('id', $storeId)->exists()) {
    //         return response()->json([
    //             'status' => false,
    //             'message' => 'Invalid or missing store.',
    //         ], 422);
    //     }

    //     $storeId = (int) $storeId;
    //     $email = strtolower(trim($request->email));

    //     $user = User::whereRaw('LOWER(email) = ?', [$email])
    //         ->where('userRole', 2)
    //         ->where('store_id', $storeId)
    //         ->first();

    //     Log::info('Magic login lookup', [
    //         'email' => $email,
    //         'store_id' => $storeId,
    //         'user_found' => (bool) $user,
    //     ]);    
    //     // Do not reveal whether an account exists.
    //     if (!$user) {
    //         return response()->json([
    //             'status' => true,
    //             'message' =>
    //                 'If an account exists, a sign-in link will be sent.',
    //         ]);
    //     }

    //     // Do not silently bypass your existing 2FA requirement.
    //     if ($user->two_factor_enabled) {
    //         return response()->json([
    //             'status' => false,
    //             'message' =>
    //                 'This account requires additional verification. Please use the existing verification flow.',
    //         ], 403);
    //     }

    //     // Generate a cryptographically secure, one-time token.
    //     $plainToken = Str::random(64);

    //     Cache::put(
    //         'magic_login:' . hash('sha256', $plainToken),
    //         [
    //             'user_id' => $user->id,
    //             'store_id' => $storeId,
    //         ],
    //         now()->addMinutes(15)
    //     );

    //     $loginUrl = rtrim(config('app.frontend_url'), '/')
    //     . '/auth/magic-login?token=' . urlencode($plainToken);

    //     try {
    //         Mail::to($user->email)->send(
    //             new MagicLinkMail($user, $storeId, $loginUrl)
    //         );
    //     } catch (\Throwable $e) {
    //         Cache::forget(
    //             'magic_login:' . hash('sha256', $plainToken)
    //         );

    //         Log::error('Magic login email failed', [
    //             'user_id' => $user->id,
    //             'error' => $e->getMessage(),
    //         ]);

    //         return response()->json([
    //             'status' => false,
    //             'message' => 'Unable to send the sign-in email. Please try again.',
    //         ], 500);
    //     }

    //     return response()->json([
    //         'status' => true,
    //         'message' =>
    //             'If an account exists, a sign-in link will be sent.',
    //     ]);
    // }


    // public function verifyMagicLink(Request $request)
    // {
    //     $request->validate([
    //         'token' => 'required|string',
    //     ]);

    //     $storeId = current_store_id();

    //     if (!$storeId) {
    //         return response()->json([
    //             'status' => false,
    //             'message' => 'Store not selected.',
    //         ], 400);
    //     }

    //     $storeId = (int) $storeId;

    //     if (!Store::where('id', $storeId)->exists()) {
    //         return response()->json([
    //             'status' => false,
    //             'message' => 'Invalid store.',
    //         ], 422);
    //     }

    //     // Retrieve and consume the one-time magic token.
    //     $cacheKey = 'magic_login:' . hash(
    //         'sha256',
    //         $request->input('token')
    //     );

    //     $loginData = Cache::pull($cacheKey);

    //     if (!$loginData) {
    //         return response()->json([
    //             'status' => false,
    //             'message' => 'This sign-in link is invalid, expired, or already used.',
    //         ], 401);
    //     }

    //     // Ensure the token belongs to the current store.
    //     if ((int) $loginData['store_id'] !== $storeId) {
    //         return response()->json([
    //             'status' => false,
    //             'message' => 'Invalid sign-in request.',
    //         ], 401);
    //     }

    //     // Find the customer using the server-side token data.
    //     $user = User::whereKey($loginData['user_id'])
    //         ->where('userRole', 2)
    //         ->where('store_id', $storeId)
    //         ->first();

    //     if (!$user) {
    //         return response()->json([
    //             'status' => false,
    //             'message' => 'Invalid sign-in request.',
    //         ], 401);
    //     }

    //     // Do not bypass two-factor authentication.
    //     if ($user->two_factor_enabled) {
    //         return response()->json([
    //             'status' => false,
    //             'message' => 'Additional verification is required. Please use the existing verification flow.',
    //         ], 403);
    //     }

    //     $store = Store::find($storeId);

    //     if (!$store) {
    //         return response()->json([
    //             'status' => false,
    //             'message' => 'Store not found.',
    //         ], 404);
    //     }

    //     // Preserve the existing password-reset policy.
    //     if ($user->customer && $user->customer->force_password_reset) {
    //         return response()->json([
    //             'status' => false,
    //             'force_password_reset' => true,
    //             'message' => 'Password reset is required before you can continue.',
    //         ], 403);
    //     }

    //     // Match the existing loginAsCustomer() session behavior.
    //     $user->tokens()
    //         ->whereIn('name', ['customerToken', 'customer_login'])
    //         ->delete();

    //     $tokenResult = $user->createToken('customer_login');
    //     $plainTextToken = $tokenResult->plainTextToken;

    //     $expireAt = now()->addMinutes(15);

    //     $accessToken = PersonalAccessToken::findToken(
    //         $plainTextToken
    //     );

    //     if ($accessToken) {
    //         $accessToken->expires_at = $expireAt;
    //         $accessToken->save();
    //     }

    //     return response()->json([
    //         'status' => true,
    //         'message' => 'Customer logged in successfully.',
    //         'token' => $plainTextToken,
    //         'expireAt' => $expireAt->toDateTimeString(),
    //         'store' => new StoreResource($store),
    //         'customer' => new CustomerResource($user->customer),
    //         'permissions' => null,
    //     ]);
    // }



    public function sendMagicLink(Request $request)
    {
        $request->validate([
            'email' => 'required|email',
        ]);

        $storeId = current_store_id();

        // current_store_id() is stores.legacy_store_id, not stores.id.
        if (!$storeId || !app(\App\Services\StoreIdentity::class)->storeForStoreId((int) $storeId)) {
            return response()->json([
                'status' => false,
                'message' => 'Invalid or missing store.',
            ], 422);
        }

        $storeId = (int) $storeId;
        $email = strtolower(trim($request->email));

        $user = User::whereRaw('LOWER(email) = ?', [$email])
            ->where('userRole', 2)
            ->where('store_id', $storeId)
            ->first();

        Log::info('Magic login lookup', [
            'store_id' => $storeId,
            'user_found' => (bool) $user,
        ]);

        // Do not reveal whether an account exists.
        if (!$user) {
            return response()->json([
                'status' => true,
                'message' => 'If an account exists, a sign-in link will be sent.',
            ]);
        }

        // Preserve the existing 2FA requirement.
        if ($user->two_factor_enabled) {
            return response()->json([
                'status' => false,
                'message' => 'This account requires additional verification. Please use the existing verification flow.',
            ], 403);
        }

        // Store disabled the "sign_in_link_request" template: issue no token
        // and send nothing, but keep the same generic response.
        if (!app(TransactionalEmailService::class)->isEnabled($storeId, 'sign_in_link_request')) {
            return response()->json([
                'status' => true,
                'message' => 'If an account exists, a sign-in link will be sent.',
            ]);
        }

        // Generate a secure, one-time token.
        $plainToken = Str::random(64);

        $cacheKey = 'magic_login:' . hash('sha256', $plainToken);

        // Magic link expires after 15 minutes.
        Cache::put(
            $cacheKey,
            [
                'user_id' => $user->id,
                'store_id' => $storeId,
            ],
            now()->addMinutes(15)
        );

        // Keep the email URL token-only.
        $loginUrl = store_frontend_url($storeId)
            . '/?actiontoken=' . urlencode($plainToken);

        try {
            Mail::to($user->email)->send(
                new MagicLinkMail($user, $storeId, $loginUrl)
            );
        } catch (\Throwable $e) {
            Cache::forget($cacheKey);

            Log::error('Magic login email failed', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'status' => false,
                'message' => 'Unable to send the sign-in email. Please try again.',
            ], 500);
        }

        return response()->json([
            'status' => true,
            'message' => 'If an account exists, a sign-in link will be sent.',
        ]);
    }



    public function verifyMagicLink(Request $request)
    {
        $request->validate([
            'token' => 'required|string',
        ]);

        $storeId = current_store_id();

        if (!$storeId) {
            return response()->json([
                'status' => false,
                'message' => 'Store not selected.',
            ], 400);
        }

        $storeId = (int) $storeId;

        // current_store_id() is stores.legacy_store_id, not stores.id.
        if (!app(\App\Services\StoreIdentity::class)->storeForStoreId($storeId)) {
            return response()->json([
                'status' => false,
                'message' => 'Invalid store.',
            ], 422);
        }

        // Retrieve and consume the one-time magic token.
        $cacheKey = 'magic_login:' . hash(
            'sha256',
            $request->input('token')
        );

        $loginData = Cache::pull($cacheKey);

        if (!$loginData) {
            return response()->json([
                'status' => false,
                'message' => 'This sign-in link is invalid, expired, or already used.',
            ], 401);
        }

        // Ensure the token belongs to the current store.
        if ((int) $loginData['store_id'] !== $storeId) {
            return response()->json([
                'status' => false,
                'message' => 'Invalid sign-in request.',
            ], 401);
        }

        // Find the customer using the server-side token data.
        $user = User::whereKey($loginData['user_id'])
            ->where('userRole', 2)
            ->where('store_id', $storeId)
            ->first();

        if (!$user) {
            return response()->json([
                'status' => false,
                'message' => 'Invalid sign-in request.',
            ], 401);
        }

        // Do not bypass two-factor authentication.
        if ($user->two_factor_enabled) {
            return response()->json([
                'status' => false,
                'message' => 'Additional verification is required. Please use the existing verification flow.',
            ], 403);
        }

        $store = app(\App\Services\StoreIdentity::class)->storeModelForStoreId($storeId);

        if (!$store) {
            return response()->json([
                'status' => false,
                'message' => 'Store not found.',
            ], 404);
        }

        // Preserve the existing password-reset policy.
        if ($user->customer && $user->customer->force_password_reset) {
            return response()->json([
                'status' => false,
                'force_password_reset' => true,
                'message' => 'Password reset is required before you can continue.',
            ], 403);
        }

        // Match the existing loginAsCustomer() session behavior.
        $user->tokens()
            ->whereIn('name', ['customerToken', 'customer_login'])
            ->delete();

        // ECOMAPI-32: expiry set at creation.
        $expireAt = now()->addHours(24);
        $tokenResult = $user->createToken('customer_login', ['*'], $expireAt);
        $plainTextToken = $tokenResult->plainTextToken;

        $accessToken = PersonalAccessToken::findToken(
            $plainTextToken
        );

        if ($accessToken) {
            $accessToken->expires_at = $expireAt;
            $accessToken->save();
        }

        return response()->json([
            'status' => true,
            'message' => 'Customer logged in successfully.',
            'token' => $plainTextToken,
            'expireAt' => $expireAt->toDateTimeString(),
            'store' => new StoreResource($store),
            'customer' => new CustomerResource($user->customer),
            'permissions' => null,
        ]);
    }
}
