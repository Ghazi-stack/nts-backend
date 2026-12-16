<?php

namespace Tests\Feature;

use App\Http\Middleware\CheckPermission;
use App\Models\CentralUser;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * BigCommerce-style user permissions: the store owner implicitly has every
 * permission, granular permissions (Edit / Delete ...) are enforced on top of
 * the "Manage" permission, user management requires the Users permissions,
 * and staff accounts can no longer be created anonymously.
 *
 * sqlite in-memory central database only. No real database is touched.
 */
class UserPermissionsTest extends TestCase
{
    private const STORE_ID = 1;
    private const STORE_HASH = 'store-abc123def456';

    private CentralUser $owner;
    private CentralUser $staff;
    private CentralUser $other;

    protected function setUp(): void
    {
        parent::setUp();

        // Both connections are in-memory, so nothing (including the staff log
        // written on the tenant connection) can reach a real database.
        config([
            'database.connections.central' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.connections.tenant'  => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            // Sanctum's PersonalAccessToken model uses the default connection.
            // Keep auth token lookups inside the in-memory central test DB.
            'database.default' => 'central',
        ]);
        DB::purge('central');
        DB::purge('tenant');

        $schema = Schema::connection('central');

        $schema->create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('phone_number')->nullable();
            $table->integer('userRole')->default(3);
            $table->boolean('two_factor_enabled')->default(false);
            $table->string('two_factor_type')->nullable();
            $table->string('password');
            $table->rememberToken();
            $table->timestamps();
        });

        $schema->create('roles', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug');
            $table->unsignedBigInteger('user_role_id');
            $table->timestamps();
        });

        $schema->create('personal_access_tokens', function (Blueprint $table) {
            $table->id();
            $table->morphs('tokenable');
            $table->string('name');
            $table->string('token', 64)->unique();
            $table->text('abilities')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });

        $schema->create('password_reset_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });

        $schema->create('stores', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->unsignedBigInteger('user_id');
            $table->string('store_hash');
            $table->string('base_url')->nullable();
            $table->unsignedBigInteger('legacy_store_id')->nullable();
            $table->string('provisioning_status')->default('active');
            $table->timestamps();
        });

        $schema->create('store_user', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('store_id');
            $table->timestamps();
        });

        $schema->create('permissions', function (Blueprint $table) {
            $table->id();
            $table->string('group');
            $table->string('name');
            $table->string('label');
            $table->string('slug')->unique();
            $table->integer('sort_order')->default(0);
            $table->timestamps();
        });

        $schema->create('user_permissions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('permission_id');
            $table->unsignedBigInteger('store_id');
            $table->timestamps();
        });

        (new PermissionSeeder())->run();

        $this->owner = $this->user('owner@example.com', 1);
        $this->staff = $this->user('staff@example.com', 3);
        $this->other = $this->user('other@example.com', 3);

        DB::connection('central')->table('stores')->insert([
            'id' => self::STORE_ID,
            'name' => 'Store',
            'user_id' => $this->owner->id,
            'store_hash' => self::STORE_HASH,
            'legacy_store_id' => 100,
            'provisioning_status' => 'active',
        ]);

        foreach ([$this->staff, $this->other] as $member) {
            DB::connection('central')->table('store_user')->insert([
                'user_id' => $member->id,
                'store_id' => self::STORE_ID,
            ]);
        }

        foreach ([1 => 'Owner', 3 => 'Staff'] as $roleId => $roleName) {
            DB::connection('central')->table('roles')->insert([
                'name' => $roleName, 'slug' => strtolower($roleName), 'user_role_id' => $roleId,
            ]);
        }
    }

    private function storeUserPermissionIds(CentralUser $user): array
    {
        return DB::connection('central')->table('user_permissions')
            ->where('user_id', $user->id)->where('store_id', self::STORE_ID)
            ->orderBy('permission_id')->pluck('permission_id')->map(fn ($id) => (int) $id)->all();
    }

    // ------------------------------------------------------------------ roles

    public function test_role_presets_match_the_bigcommerce_groups(): void
    {
        $this->assertCount(21, \App\Models\Permission::idsForRole('sales_staff'));
        $this->assertCount(46, \App\Models\Permission::idsForRole('sales_manager'));
        $this->assertCount(61, \App\Models\Permission::idsForRole('store_administrator'));
        $this->assertNull(\App\Models\Permission::idsForRole('custom'));
    }

    public function test_assigning_a_role_gives_its_permissions_and_reports_the_role(): void
    {
        Sanctum::actingAs($this->owner, ['*'], 'sanctum');

        $this->dashboard()->postJson('/api/dashboard/permissions/assign/' . $this->other->id, [
            'role' => 'sales_manager',
        ], $this->headers())->assertOk();

        $this->assertSame(\App\Models\Permission::idsForRole('sales_manager'), $this->storeUserPermissionIds($this->other));

        $this->dashboard()->getJson('/api/dashboard/permissions/user/' . $this->other->id, $this->headers())
            ->assertOk()
            ->assertJsonPath('role', 'sales_manager');
    }

    public function test_custom_permissions_report_the_custom_role(): void
    {
        Sanctum::actingAs($this->owner, ['*'], 'sanctum');

        $this->dashboard()->postJson('/api/dashboard/permissions/assign/' . $this->other->id, [
            'role' => 'custom',
            'permissions' => [$this->permissionId('all_orders'), $this->permissionId('edit_orders')],
        ], $this->headers())->assertOk();

        $this->dashboard()->getJson('/api/dashboard/permissions/user/' . $this->other->id, $this->headers())
            ->assertOk()
            ->assertJsonPath('role', 'custom');
    }

    public function test_unknown_role_is_rejected(): void
    {
        Sanctum::actingAs($this->owner, ['*'], 'sanctum');

        $this->dashboard()->postJson('/api/dashboard/permissions/assign/' . $this->other->id, [
            'role' => 'super_admin',
            'permissions' => [$this->permissionId('all_orders')],
        ], $this->headers())->assertStatus(422);
    }

    public function test_owner_creates_staff_with_a_role(): void
    {
        Sanctum::actingAs($this->owner, ['*'], 'sanctum');

        $this->dashboard()->postJson('/api/dashboard/user/register', [
            'firstName' => 'Sara',
            'email' => 'sara@example.com',
            'userRole' => 3,
            'role' => 'sales_staff',
        ], $this->headers())->assertStatus(201);

        $sara = CentralUser::on('central')->where('email', 'sara@example.com')->firstOrFail();
        $this->assertSame(\App\Models\Permission::idsForRole('sales_staff'), $this->storeUserPermissionIds($sara));
    }

    public function test_the_store_access_email_links_to_this_stores_reset(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        DB::connection('central')->table('stores')->where('id', self::STORE_ID)
            ->update(['base_url' => 'store.example.com']);
        Sanctum::actingAs($this->owner, ['*'], 'sanctum');

        $this->dashboard()->postJson('/api/dashboard/user/register', [
            'firstName' => 'Sara',
            'email' => 'sara@example.com',
            'userRole' => 3,
            'role' => 'sales_staff',
        ], $this->headers())->assertStatus(201);

        $mails = \Illuminate\Support\Facades\Mail::sent(\App\Mail\StoreAccessMail::class)->values();
        $this->assertCount(1, $mails);
        $mail = $mails[0];

        $this->assertSame(self::STORE_HASH, $mail->store->store_hash);
        $this->assertSame('https://store.example.com', $mail->storePath);
        $this->assertStringStartsWith(rtrim(config('app.dashboard_url'), '/') . '/forgot-password?', $mail->resetLink);

        parse_str((string) parse_url($mail->resetLink, PHP_URL_QUERY), $query);
        $this->assertSame(['token', 'email', 'storeHash'], array_keys($query));
        $this->assertSame('sara@example.com', $query['email']);
        $this->assertSame(self::STORE_HASH, $query['storeHash']);

        // The link's token sets the password only through this store.
        $reset = fn (array $store) => $this->postJson('/api/admin/reset-password', [
            'email' => 'sara@example.com', 'token' => $query['token'],
            'password' => 'new-password-1', 'password_confirmation' => 'new-password-1',
        ] + $store);

        $reset([])->assertStatus(400);
        $reset(['storeHash' => $query['storeHash']])->assertOk();
    }

    // ------------------------------------------------------------ store owner

    public function test_seeder_gives_existing_owners_every_permission(): void
    {
        (new PermissionSeeder())->run();

        $this->assertCount(61, $this->storeUserPermissionIds($this->owner));
    }

    public function test_login_with_empty_email_and_password_is_a_validation_error_not_a_500(): void
    {
        $this->postJson('/api/user/login', ['email' => '', 'password' => ''])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email', 'password']);
    }

    public function test_owner_login_returns_every_permission(): void
    {
        $groups = $this->postJson('/api/user/login', [
            'email' => 'owner@example.com',
            'password' => 'secret123',
        ])->assertOk()->assertJsonPath('isOwner', true)->json('permissions');

        $this->assertSame(61, collect($groups)->sum(fn ($g) => count($g['permissions'])));
    }

    public function test_staff_login_still_returns_no_permissions_until_a_store_is_selected(): void
    {
        $this->postJson('/api/user/login', [
            'email' => 'staff@example.com',
            'password' => 'secret123',
        ])->assertOk()->assertJsonPath('permissions', []);
    }

    // ---------------------------------------------------------------- helpers

    private function user(string $email, int $role): CentralUser
    {
        return CentralUser::on('central')->create([
            'name' => $email,
            'email' => $email,
            'password' => 'secret123',
            'userRole' => $role,
        ]);
    }

    private function grant(CentralUser $user, array $names): void
    {
        $ids = DB::connection('central')->table('permissions')->whereIn('name', $names)->pluck('id');

        foreach ($ids as $id) {
            DB::connection('central')->table('user_permissions')->insert([
                'user_id' => $user->id,
                'permission_id' => $id,
                'store_id' => self::STORE_ID,
            ]);
        }
    }

    private function permissionId(string $name): int
    {
        return (int) DB::connection('central')->table('permissions')->where('name', $name)->value('id');
    }

    /** Runs CheckPermission with the given names and returns the status code. */
    private function middleware(CentralUser $user, string ...$names): int
    {
        Sanctum::actingAs($user, ['*'], 'sanctum');

        $request = Request::create('/test', 'GET');
        $request->attributes->set('tenant_store', (object) ['id' => self::STORE_ID, 'user_id' => $this->owner->id]);

        $response = (new CheckPermission())->handle($request, fn () => response()->json(['ok' => true]), ...$names);

        return $response->getStatusCode();
    }

    private function headers(): array
    {
        return ['x-store-hash' => self::STORE_HASH];
    }

    // Real store.hash resolution and the real tenant.dashboard owner/member
    // check; only the tenant database connection itself is replaced.
    private function dashboard(): self
    {
        $resolver = \Mockery::mock(\App\Services\TenantCredentialResolver::class);
        $resolver->shouldReceive('connectByStoreHash')->andReturnUsing(
            fn (string $hash) => DB::connection('central')->table('stores')->where('store_hash', $hash)->first()
        );
        $resolver->shouldReceive('disconnect')->zeroOrMoreTimes();
        $this->app->instance(\App\Services\TenantCredentialResolver::class, $resolver);

        return $this->withoutMiddleware([\App\Http\Middleware\ConnectTenantDatabase::class]);
    }

    // ------------------------------------------------------------------ seeder

    public function test_seeder_names_and_slugs_are_unique_and_rerunnable(): void
    {
        $central = DB::connection('central');
        $count = $central->table('permissions')->count();

        (new PermissionSeeder())->run();

        $this->assertSame($count, $central->table('permissions')->count());
        $this->assertSame($count, $central->table('permissions')->distinct()->count('name'));
        $this->assertSame('Manage Products', $central->table('permissions')->where('name', 'all_products')->value('label'));
    }

    public function test_seeder_keeps_only_bigcommerce_permissions_and_removes_old_extras(): void
    {
        $central = DB::connection('central');

        // An old non-BigCommerce permission, assigned to a staff member.
        $oldId = $central->table('permissions')->insertGetId([
            'group' => 'orders', 'name' => 'shipments', 'label' => 'Shipments',
            'slug' => '/manage/orders/shipments', 'sort_order' => 6,
        ]);
        $this->grant($this->staff, ['shipments', 'all_orders']);

        (new PermissionSeeder())->run();

        $this->assertSame(61, $central->table('permissions')->count());
        $this->assertFalse($central->table('permissions')->where('id', $oldId)->exists());
        $this->assertFalse($central->table('user_permissions')->where('permission_id', $oldId)->exists());
        // Assignments of kept permissions stay.
        $this->assertTrue($central->table('user_permissions')
            ->where('user_id', $this->staff->id)
            ->where('permission_id', $this->permissionId('all_orders'))
            ->exists());
    }

    public function test_seeder_uses_the_three_bigcommerce_role_groups(): void
    {
        $central = DB::connection('central');

        $this->assertSame(21, $central->table('permissions')->where('group', 'sales_staff')->count());
        $this->assertSame(25, $central->table('permissions')->where('group', 'sales_manager')->count());
        $this->assertSame(15, $central->table('permissions')->where('group', 'system_admin')->count());

        $this->assertSame(
            ['sales_manager', 'sales_staff', 'system_admin'],
            $central->table('permissions')->distinct()->orderBy('group')->pluck('group')->all()
        );
        $this->assertSame('sales_staff', $central->table('permissions')->where('name', 'all_orders')->value('group'));
        $this->assertSame('sales_manager', $central->table('permissions')->where('name', 'all_products')->value('group'));
        $this->assertSame('system_admin', $central->table('permissions')->where('name', 'manage_users')->value('group'));
        $this->assertSame('Edit Reviews', $central->table('permissions')->where('name', 'edit_reviews')->value('label'));
        // Commented out of the seeder (Dec 9, 2026 removal document).
        $this->assertFalse($central->table('permissions')->where('name', 'approve_reviews')->exists());
    }

    // ----------------------------------------------------------- store profile

    public function test_store_profile_uses_the_central_store_not_the_legacy_id(): void
    {
        // Store 2's legacy ID equals store 1's central ID: the old lookup
        // (Store::find(legacy ID)) returned store 1 for a store 2 request.
        DB::connection('central')->table('stores')->insert([
            'id' => 2,
            'name' => 'Second Store',
            'user_id' => $this->owner->id,
            'store_hash' => 'store-second000001',
            'legacy_store_id' => self::STORE_ID,
            'provisioning_status' => 'active',
        ]);
        $this->addStoreProfileColumns();
        Sanctum::actingAs($this->owner, ['*'], 'sanctum');

        $this->withoutMiddleware([
            \App\Http\Middleware\ConnectTenantDatabase::class,
            \App\Http\Middleware\ResolveDashboardTenant::class,
        ])->getJson('/api/dashboard/settings/store-profile', ['x-store-hash' => 'store-second000001'])
            ->assertOk()
            ->assertJsonPath('data.id', 2)
            ->assertJsonPath('data.store_name', 'Second Store');
    }

    private function addStoreProfileColumns(): void
    {
        Schema::connection('central')->table('stores', function (Blueprint $table) {
            $table->text('store_address')->nullable();
            $table->text('store_address_full')->nullable();
            $table->string('address_type')->nullable();
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
        });
    }

    // -------------------------------------------------------------- middleware

    public function test_store_owner_has_every_permission_without_assignments(): void
    {
        $this->assertSame(200, $this->middleware($this->owner, 'edit_products'));
        $this->assertSame(200, $this->middleware($this->owner, 'delete_users'));
    }

    public function test_manage_permission_alone_does_not_allow_edit_or_delete(): void
    {
        $this->grant($this->staff, ['all_products']);

        $this->assertSame(200, $this->middleware($this->staff, 'all_products'));
        $this->assertSame(403, $this->middleware($this->staff, 'edit_products'));
        $this->assertSame(403, $this->middleware($this->staff, 'delete_products'));
    }

    public function test_granular_permission_allows_its_action(): void
    {
        $this->grant($this->staff, ['all_products', 'edit_products']);

        $this->assertSame(200, $this->middleware($this->staff, 'edit_products'));
        $this->assertSame(403, $this->middleware($this->staff, 'delete_products'));
    }

    public function test_approve_selected_allows_review_approval_route_permissions(): void
    {
        // approve_reviews is commented out of the seeder (Dec 9, 2026
        // removal document: "covered by edit_reviews"). The approve route
        // still accepts edit_reviews.
        $this->grant($this->staff, ['reviews', 'edit_reviews']);

        $this->assertSame(200, $this->middleware($this->staff, 'edit_reviews', 'approve_reviews'));

        DB::connection('central')->table('user_permissions')->where('user_id', $this->staff->id)->delete();
        $this->grant($this->staff, ['reviews']);
        $this->assertSame(403, $this->middleware($this->staff, 'edit_reviews', 'approve_reviews'));
    }

    public function test_several_names_mean_any_of_them(): void
    {
        $this->grant($this->staff, ['all_products']);

        $this->assertSame(200, $this->middleware($this->staff, 'all_orders', 'all_products'));
    }

    public function test_customers_are_always_denied(): void
    {
        $customer = $this->user('customer@example.com', 2);

        $this->assertSame(403, $this->middleware($customer, 'all_products'));
    }

    // ------------------------------------------------------- user permissions

    public function test_assigning_permissions_requires_edit_users(): void
    {
        Sanctum::actingAs($this->staff, ['*'], 'sanctum');

        $this->dashboard()->postJson('/api/dashboard/permissions/assign/' . $this->other->id, [
            'permissions' => [$this->permissionId('all_orders')],
        ], $this->headers())->assertStatus(403);
    }

    public function test_user_with_edit_users_can_assign_new_central_permissions(): void
    {
        $this->grant($this->staff, ['edit_users', 'all_orders', 'refund_orders']);
        Sanctum::actingAs($this->staff, ['*'], 'sanctum');

        $ids = [$this->permissionId('all_orders'), $this->permissionId('refund_orders')];

        $this->dashboard()->postJson('/api/dashboard/permissions/assign/' . $this->other->id, [
            'permissions' => $ids,
        ], $this->headers())->assertOk()->assertJson(['status' => true]);

        $this->assertSame(
            $ids,
            DB::connection('central')->table('user_permissions')
                ->where('user_id', $this->other->id)->where('store_id', self::STORE_ID)
                ->orderBy('permission_id')->pluck('permission_id')->map(fn ($id) => (int) $id)->all()
        );
    }

    // ------------------------------------------- ECOMAPI-01/11/18 regressions

    public function test_staff_cannot_grant_permissions_they_do_not_hold(): void
    {
        $this->grant($this->staff, ['edit_users', 'all_orders']);
        Sanctum::actingAs($this->staff, ['*'], 'sanctum');

        $this->dashboard()->postJson('/api/dashboard/permissions/assign/' . $this->other->id, [
            'permissions' => [$this->permissionId('all_orders'), $this->permissionId('manage_payments')],
        ], $this->headers())->assertStatus(403)
            ->assertJsonPath('message', 'You cannot grant permissions you do not have.');

        $this->assertSame([], $this->storeUserPermissionIds($this->other));
    }

    public function test_staff_cannot_escalate_through_the_admin_user_update(): void
    {
        $this->grant($this->staff, ['edit_users']);
        Sanctum::actingAs($this->staff, ['*'], 'sanctum');

        $this->dashboard()->putJson('/api/dashboard/admin-users/' . $this->other->id, [
            'permissions' => [$this->permissionId('manage_payments')],
        ], $this->headers())->assertStatus(403)
            ->assertJsonPath('message', 'You cannot grant permissions you do not have.');

        $this->assertSame([], $this->storeUserPermissionIds($this->other));
    }

    public function test_another_stores_staff_manager_cannot_change_a_shared_accounts_email(): void
    {
        // $this->other also works for a second store: its central identity
        // (email, password-reset target) is shared across stores.
        DB::connection('central')->table('stores')->insert([
            'id' => 2, 'name' => 'Second', 'user_id' => $this->owner->id,
            'store_hash' => 'store-second0000000', 'legacy_store_id' => 200, 'provisioning_status' => 'active',
        ]);
        DB::connection('central')->table('store_user')->insert(['user_id' => $this->other->id, 'store_id' => 2]);

        $this->grant($this->staff, ['edit_users']);
        Sanctum::actingAs($this->staff, ['*'], 'sanctum');

        $this->dashboard()->putJson('/api/dashboard/admin-users/' . $this->other->id, [
            'email' => 'attacker@example.com',
        ], $this->headers())->assertStatus(403)
            ->assertJsonPath('message', 'This account belongs to other stores; only the account holder can change its email.');

        $this->assertSame('other@example.com', CentralUser::on('central')->find($this->other->id)->email);
    }

    public function test_admin_forgot_password_does_not_reveal_whether_an_account_exists(): void
    {
        \Illuminate\Support\Facades\Mail::fake();

        $unknown = $this->postJson('/api/admin/forgot-password', ['email' => 'nobody@example.com']);
        $known = $this->postJson('/api/admin/forgot-password', ['email' => 'staff@example.com']);

        $unknown->assertOk();
        $known->assertOk();
        $this->assertSame($unknown->json(), $known->json());
    }

    public function test_store_owner_permissions_cannot_be_changed(): void
    {
        Sanctum::actingAs($this->owner, ['*'], 'sanctum');

        $this->dashboard()->postJson('/api/dashboard/permissions/assign/' . $this->owner->id, [
            'permissions' => [$this->permissionId('all_orders')],
        ], $this->headers())->assertStatus(422);
    }

    public function test_cannot_assign_permissions_to_a_user_outside_the_store(): void
    {
        $outsider = $this->user('outsider@example.com', 3);
        Sanctum::actingAs($this->owner, ['*'], 'sanctum');

        $this->dashboard()->postJson('/api/dashboard/permissions/assign/' . $outsider->id, [
            'permissions' => [$this->permissionId('all_orders')],
        ], $this->headers())->assertStatus(404);
    }

    public function test_a_non_member_with_permission_rows_is_refused_by_the_store_membership_gate(): void
    {
        // Holds edit_users rows for the store but is neither owner nor
        // store_user member: tenant.dashboard refuses before the controller.
        $outsider = $this->user('rows-only@example.com', 3);
        $this->grant($outsider, ['edit_users']);
        Sanctum::actingAs($outsider, ['*'], 'sanctum');

        $this->dashboard()->postJson('/api/dashboard/permissions/assign/' . $this->other->id, [
            'permissions' => [$this->permissionId('edit_orders')],
        ], $this->headers())->assertStatus(403);

        $this->assertSame(0, DB::connection('central')->table('user_permissions')->where('user_id', $this->other->id)->count());
    }

    public function test_assigning_the_same_permissions_twice_is_idempotent(): void
    {
        $this->grant($this->staff, ['edit_users', 'edit_orders', 'settings']);
        Sanctum::actingAs($this->staff, ['*'], 'sanctum');
        $payload = ['permissions' => [$this->permissionId('edit_orders'), $this->permissionId('settings')]];

        foreach ([1, 2] as $attempt) {
            $this->dashboard()->postJson('/api/dashboard/permissions/assign/' . $this->other->id, $payload, $this->headers())
                ->assertOk();
        }

        $rows = DB::connection('central')->table('user_permissions')->where('user_id', $this->other->id)->where('store_id', self::STORE_ID);
        $this->assertSame(2, $rows->count());

        // A repeated id in one request is a validation error, not a 500.
        $this->dashboard()->postJson('/api/dashboard/permissions/assign/' . $this->other->id, [
            'permissions' => [$this->permissionId('edit_orders'), $this->permissionId('edit_orders')],
        ], $this->headers())->assertStatus(422);
        $this->assertSame(2, DB::connection('central')->table('user_permissions')->where('user_id', $this->other->id)->count());
    }

    public function test_store_profile_allows_the_owner_and_settings_staff_but_not_other_staff(): void
    {
        $this->addStoreProfileColumns();
        $this->grant($this->staff, ['settings']);

        foreach ([[$this->owner, 200], [$this->staff, 200], [$this->other, 403]] as [$user, $status]) {
            Sanctum::actingAs($user, ['*'], 'sanctum');
            $this->dashboard()->getJson('/api/dashboard/settings/store-profile', $this->headers())
                ->assertStatus($status);
        }
    }

    public function test_viewing_a_users_permissions_requires_manage_users(): void
    {
        Sanctum::actingAs($this->staff, ['*'], 'sanctum');
        $this->dashboard()->getJson('/api/dashboard/permissions/user/' . $this->other->id, $this->headers())->assertStatus(403);

        $this->grant($this->staff, ['manage_users']);
        $this->dashboard()->getJson('/api/dashboard/permissions/user/' . $this->other->id, $this->headers())->assertOk();
    }

    public function test_permissions_from_the_removal_document_are_hidden_but_not_deleted(): void
    {
        $central = DB::connection('central');

        // A live database still has the old rows (the seeder no longer
        // creates them but does not delete them either).
        $realTimeId = $central->table('permissions')->insertGetId([
            'group' => 'sales_manager', 'name' => 'real_time', 'label' => 'Real Time Report',
            'slug' => '/manage/analytics/real-time', 'sort_order' => 43,
        ]);
        $central->table('user_permissions')->insert([
            'user_id' => $this->staff->id, 'permission_id' => $realTimeId, 'store_id' => self::STORE_ID,
        ]);

        Sanctum::actingAs($this->owner, ['*'], 'sanctum');
        $names = collect($this->dashboard()->getJson('/api/dashboard/permissions', $this->headers())
            ->assertOk()->json('data'))->flatMap(fn ($g) => collect($g['permissions'])->pluck('name'))->all();

        $this->assertCount(61, $names);
        $this->assertContains('analytics_store_overview_report', $names);
        $this->assertContains('delete_orders_restorable', $names);
        $this->assertContains('delete_orders_permanently', $names);
        $this->assertNotContains('real_time', $names);
        $this->assertNotContains('blog', $names);
        $this->assertNotContains('google_xml_sitemap', $names);
        $this->assertNotContains('analytics_store_overview', $names);
        $this->assertNotContains('customers', $names);
        $this->assertContains('manage_order_settings', $names);
        $this->assertContains('manage_abandoned_cart_settings', $names);
        $this->assertSame([], array_values(array_intersect($names, \App\Models\Permission::HIDDEN_FROM_LIST)));

        // Re-running the seeder keeps the row and the staff assignment,
        // so the real_time route keeps working for that staff member.
        $this->seed(\Database\Seeders\PermissionSeeder::class);
        $this->assertTrue($central->table('permissions')->where('id', $realTimeId)->exists());
        $this->assertSame(200, $this->middleware($this->staff, 'real_time'));
    }

    public function test_removed_report_sitemap_and_news_permissions_are_not_given_to_the_owner(): void
    {
        $central = DB::connection('central');

        // A live database still has these rows, and the owner holds them.
        $ids = [];
        foreach ([
            ['name' => 'blog', 'label' => 'Manage News', 'slug' => '/manage/storefront/blog', 'sort_order' => 21],
            ['name' => 'google_xml_sitemap', 'label' => 'Google XML Sitemap', 'slug' => '/manage/storefront/google-xml-sitemap', 'sort_order' => 23],
            ['name' => 'analytics_store_overview', 'label' => 'Analytics Store Overview', 'slug' => '/manage/analytics/store-overview', 'sort_order' => 29],
            ['name' => 'customers', 'label' => 'Customers Report', 'slug' => '/manage/analytics/customers', 'sort_order' => 47],
        ] as $row) {
            $ids[] = $id = $central->table('permissions')->insertGetId($row + ['group' => 'sales_manager']);
            $central->table('user_permissions')->insert([
                'user_id' => $this->owner->id, 'permission_id' => $id, 'store_id' => self::STORE_ID,
            ]);
        }

        // Any other permission, hidden ones included, is still given to the owner.
        $realTimeId = $central->table('permissions')->insertGetId([
            'group' => 'sales_manager', 'name' => 'real_time', 'label' => 'Real Time Report',
            'slug' => '/manage/analytics/real-time', 'sort_order' => 43,
        ]);

        // The seeder takes them away from the owner and gives the rest.
        $this->seed(\Database\Seeders\PermissionSeeder::class);
        $ownerIds = $this->storeUserPermissionIds($this->owner);
        $this->assertSame([], array_values(array_intersect($ids, $ownerIds)));
        $this->assertContains($realTimeId, $ownerIds);
        $this->assertSame(4, $central->table('permissions')->whereIn('id', $ids)->count());
        $this->assertSame(\App\Models\Permission::ownerIds(), collect($ownerIds)->sort()->values()->all());

        // The owner's own permission list does not show them.
        Sanctum::actingAs($this->owner, ['*'], 'sanctum');
        $names = collect($this->dashboard()->getJson('/api/dashboard/permissions/my', $this->headers())
            ->assertOk()->json('data'))->flatMap(fn ($g) => collect($g['permissions'])->pluck('name'))->all();
        $this->assertNotContains('blog', $names);
        $this->assertNotContains('google_xml_sitemap', $names);
        $this->assertNotContains('analytics_store_overview', $names);
        $this->assertNotContains('customers', $names);
        $this->assertContains('real_time', $names);
    }

    public function test_email_marketing_and_subscriber_export_accept_their_own_permissions(): void
    {
        $expected = [
            'api/dashboard/email-marketings/get-email-marketing' => ['GET', 'email_marketing,settings'],
            'api/dashboard/email-marketings/email-marketing'     => ['PUT', 'email_marketing,settings'],
            'api/dashboard/subscribers/export'                   => ['GET', 'export_subscribers,email_marketing,settings'],
            'api/dashboard/subscribers/delete-all'               => ['DELETE', 'email_marketing,settings'],
        ];

        foreach ($expected as $uri => [$method, $permissions]) {
            $route = collect(\Illuminate\Support\Facades\Route::getRoutes()->getRoutes())
                ->first(fn ($r) => $r->uri() === $uri && in_array($method, $r->methods(), true));

            $this->assertNotNull($route, "$method $uri");
            $this->assertContains("permission:$permissions", $route->gatherMiddleware(), "$method $uri");
        }

        // A staff member with only email_marketing or export_subscribers passes.
        $this->grant($this->staff, ['email_marketing']);
        $this->assertSame(200, $this->middleware($this->staff, 'email_marketing', 'settings'));

        $this->grant($this->other, ['export_subscribers']);
        $this->assertSame(200, $this->middleware($this->other, 'export_subscribers', 'email_marketing', 'settings'));
        $this->assertSame(403, $this->middleware($this->other, 'email_marketing', 'settings'));
    }

    public function test_draft_order_delete_accepts_either_delete_orders_permission(): void
    {
        $route = collect(\Illuminate\Support\Facades\Route::getRoutes()->getRoutes())
            ->first(fn ($r) => $r->uri() === 'api/dashboard/orders/drafts/{id}' && in_array('DELETE', $r->methods(), true));

        $this->assertNotNull($route);
        $this->assertContains('permission:delete_orders_restorable,delete_orders_permanently', $route->gatherMiddleware());

        $names = ['delete_orders_restorable', 'delete_orders_permanently'];

        // Neither (add_order alone is not enough).
        $this->grant($this->staff, ['add_order']);
        $this->assertSame(403, $this->middleware($this->staff, ...$names));

        // Either one is enough.
        $this->grant($this->staff, ['delete_orders_restorable']);
        $this->assertSame(200, $this->middleware($this->staff, ...$names));
        $this->grant($this->other, ['delete_orders_permanently']);
        $this->assertSame(200, $this->middleware($this->other, ...$names));

        // The owner has both (and passes every check).
        $this->seed(\Database\Seeders\PermissionSeeder::class);
        $ownerIds = $this->storeUserPermissionIds($this->owner);
        $this->assertContains($this->permissionId('delete_orders_restorable'), $ownerIds);
        $this->assertContains($this->permissionId('delete_orders_permanently'), $ownerIds);
        $this->assertSame(200, $this->middleware($this->owner, ...$names));
    }

    public function test_my_permissions_returns_every_permission_for_the_owner(): void
    {
        Sanctum::actingAs($this->owner, ['*'], 'sanctum');

        $groups = $this->dashboard()->getJson('/api/dashboard/permissions/my', $this->headers())
            ->assertOk()
            ->json('data');

        $total = collect($groups)->sum(fn ($g) => count($g['permissions']));

        $this->assertSame(DB::connection('central')->table('permissions')->count(), $total);
    }

    // ----------------------------------------------------- staff registration

    private function staffPayload(): array
    {
        return [
            'firstName' => 'New',
            'email' => 'new.staff@example.com',
            'userRole' => 3,
            'permissions' => [$this->permissionId('all_orders')],
        ];
    }

    public function test_anonymous_caller_cannot_create_staff(): void
    {
        $this->dashboard()->postJson('/api/dashboard/user/register', $this->staffPayload(), ['x-store-hash' => self::STORE_HASH])
            ->assertStatus(401);

        $this->assertFalse(DB::connection('central')->table('users')->where('email', 'new.staff@example.com')->exists());
    }

    public function test_staff_with_a_phone_number_already_in_use_is_a_validation_error_not_a_500(): void
    {
        DB::connection('central')->table('users')->where('id', $this->other->id)->update(['phone_number' => '555-0100']);
        Sanctum::actingAs($this->owner, ['*'], 'sanctum');

        $response = $this->dashboard()->postJson('/api/dashboard/user/register',
            $this->staffPayload() + ['phoneNumber' => '555-0100'],
            ['x-store-hash' => self::STORE_HASH]);

        $response->assertStatus(422)->assertJsonValidationErrors(['phoneNumber']);
        $this->assertStringNotContainsString('SQLSTATE', $response->getContent());
        $this->assertFalse(DB::connection('central')->table('users')->where('email', 'new.staff@example.com')->exists());
    }

    public function test_an_existing_account_keeps_its_own_phone_number_when_given_access(): void
    {
        DB::connection('central')->table('users')->where('id', $this->other->id)->update(['phone_number' => '555-0100']);
        Sanctum::actingAs($this->owner, ['*'], 'sanctum');

        // Same person (same email) and same number: not a duplicate.
        $response = $this->dashboard()->postJson('/api/dashboard/user/register',
            ['email' => $this->other->email, 'phoneNumber' => '555-0100'] + $this->staffPayload(),
            ['x-store-hash' => self::STORE_HASH]);

        $this->assertArrayNotHasKey('phoneNumber', $response->json('errors') ?? []);
    }

    public function test_select_store_validates_against_central_stores_and_allows_owners_and_members_only(): void
    {
        foreach ([[$this->owner, 200], [$this->staff, 200]] as [$user, $status]) {
            Sanctum::actingAs($user, ['*'], 'sanctum');
            $this->dashboard()->postJson('/api/dashboard/stores/select-store', ['storeId' => self::STORE_ID], $this->headers())
                ->assertStatus($status);
        }

        $outsider = $this->user('outsider@example.com', 3);
        Sanctum::actingAs($outsider, ['*'], 'sanctum');
        $this->dashboard()->postJson('/api/dashboard/stores/select-store', ['storeId' => self::STORE_ID], $this->headers())
            ->assertStatus(403);
        $this->dashboard()->postJson('/api/dashboard/stores/select-store', ['storeId' => 999], $this->headers())
            ->assertStatus(422);
    }

    public function test_track_visit_returns_a_controlled_response_instead_of_a_missing_table_error(): void
    {
        Sanctum::actingAs($this->owner, ['*'], 'sanctum');
        $this->dashboard()->postJson('/api/dashboard/track-visit', [], $this->headers())->assertStatus(410);
    }

    public function test_old_commands_fail_visibly_without_a_trusted_store(): void
    {
        // import:products needs an active store for its ID to connect to.
        $this->artisan('import:products', ['storeId' => 4242, 'progressKey' => 'k', 'filePath' => 'missing.csv'])
            ->assertExitCode(1);
        // Retired: replaced by cart:send-abandoned-reminders.
        $this->artisan('cart:send-abandoned-emails')->assertExitCode(1);
    }

    public function test_staff_without_add_users_cannot_create_staff(): void
    {
        $this->grant($this->staff, ['all_orders']);
        Sanctum::actingAs($this->staff, ['*'], 'sanctum');

        $this->dashboard()->postJson('/api/dashboard/user/register', $this->staffPayload(), ['x-store-hash' => self::STORE_HASH])
            ->assertStatus(403);

        $this->assertFalse(DB::connection('central')->table('users')->where('email', 'new.staff@example.com')->exists());
    }
}
