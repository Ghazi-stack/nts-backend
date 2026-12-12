<?php

namespace Tests\Feature;

use App\Mail\StoreOwnershipTransferOtpMail;
use App\Models\CentralUser;
use App\Services\StoreUserStatus;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * BigCommerce store ownership transfer (verification code to the owner's
 * email) and user Status (Active / Inactive) per store.
 *
 * sqlite in-memory databases only. No real database or mail is touched.
 */
class StoreOwnershipAndUserStatusTest extends TestCase
{
    private const STORE_ID = 1;
    private const STORE_HASH = 'store-abc123def456';

    private CentralUser $owner;
    private CentralUser $admin;
    private CentralUser $sales;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.connections.central' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.connections.tenant'  => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.default'             => 'central',
            'cache.default'                => 'array',
        ]);
        DB::purge('central');
        DB::purge('tenant');
        StoreUserStatus::flush();
        Mail::fake();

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

        // store_user as it is after the new is_active migration.
        $schema->create('store_user', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('store_id');
            $table->boolean('is_active')->default(true);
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

        foreach ([1 => 'store_owner', 2 => 'customer', 3 => 'sales_staff', 4 => 'sales_manager', 5 => 'store_administrator', 6 => 'custom'] as $id => $slug) {
            DB::connection('central')->table('roles')->insert(['name' => $slug, 'slug' => $slug, 'user_role_id' => $id]);
        }

        $this->owner = $this->user('owner@example.com', 1);
        $this->admin = $this->user('admin@example.com', 5);
        $this->sales = $this->user('sales@example.com', 3);

        $this->store(self::STORE_ID, self::STORE_HASH, $this->owner);

        foreach ([$this->admin, $this->sales] as $member) {
            DB::connection('central')->table('store_user')->insert(['user_id' => $member->id, 'store_id' => self::STORE_ID]);
        }

        $this->grantRole($this->admin, 'store_administrator');
        $this->grantRole($this->sales, 'sales_staff');
    }

    // ---------------------------------------------------- ownership transfer

    public function test_owner_transfers_ownership_with_the_emailed_code(): void
    {
        Sanctum::actingAs($this->owner, ['*'], 'sanctum');

        $this->dashboard()->postJson($this->transferUrl($this->admin), [], $this->headers())
            ->assertOk()
            ->assertJsonPath('data.email', 'owner@example.com')
            ->assertJsonPath('data.newOwnerEmail', 'admin@example.com');

        $code = $this->sentCode('owner@example.com');

        // Wrong code: nothing changes.
        $wrong = $code === '000000' ? '111111' : '000000';
        $this->dashboard()->postJson($this->transferUrl($this->admin) . '/confirm', ['code' => $wrong], $this->headers())
            ->assertStatus(422);
        $this->assertSame($this->owner->id, $this->storeOwnerId());

        // Correct code: only verified, nothing transferred yet.
        $this->dashboard()->postJson($this->transferUrl($this->admin) . '/confirm', ['code' => $code], $this->headers())
            ->assertOk()
            ->assertJsonPath('data.isOwner', true)
            ->assertJsonPath('data.userId', $this->admin->id);
        $this->assertSame($this->owner->id, $this->storeOwnerId());

        // Complete needs isOwner: true.
        $this->dashboard()->postJson($this->transferUrl($this->admin) . '/complete', [], $this->headers())
            ->assertStatus(422)
            ->assertJsonValidationErrors('isOwner');
        $this->assertSame($this->owner->id, $this->storeOwnerId());

        $this->dashboard()->postJson($this->transferUrl($this->admin) . '/complete', ['isOwner' => true], $this->headers())
            ->assertOk()
            ->assertJsonPath('data.isOwner', true)
            ->assertJsonPath('data.newOwner.role', 'store_owner')
            ->assertJsonPath('data.previousOwner.role', 'store_administrator');

        $central = DB::connection('central');
        $this->assertSame($this->admin->id, $this->storeOwnerId());
        $this->assertSame(1, (int) $central->table('users')->where('id', $this->admin->id)->value('userRole'));
        $this->assertSame(5, (int) $central->table('users')->where('id', $this->owner->id)->value('userRole'));

        // Previous owner stays as a Store Administrator member of the store.
        $this->assertTrue($central->table('store_user')->where('user_id', $this->owner->id)->where('store_id', self::STORE_ID)->exists());
        $this->assertCount(58, $this->permissionIds($this->owner));
        $this->assertCount(58, $this->permissionIds($this->admin));

        // The code and the completion cannot be used twice.
        $this->dashboard()->postJson($this->transferUrl($this->admin) . '/confirm', ['code' => $code], $this->headers())
            ->assertStatus(403);
        $this->dashboard()->postJson($this->transferUrl($this->admin) . '/complete', ['isOwner' => true], $this->headers())
            ->assertStatus(403);
    }

    public function test_complete_without_a_confirmed_code_transfers_nothing(): void
    {
        Sanctum::actingAs($this->owner, ['*'], 'sanctum');

        // No code at all.
        $this->dashboard()->postJson($this->transferUrl($this->admin) . '/complete', ['isOwner' => true], $this->headers())
            ->assertStatus(422);

        // Code sent but not confirmed.
        $this->dashboard()->postJson($this->transferUrl($this->admin), [], $this->headers())->assertOk();
        $this->dashboard()->postJson($this->transferUrl($this->admin) . '/complete', ['isOwner' => true], $this->headers())
            ->assertStatus(422);

        // Confirmed for admin, but completing for another user is refused.
        $this->dashboard()->postJson($this->transferUrl($this->admin) . '/confirm', ['code' => $this->sentCode('owner@example.com')], $this->headers())
            ->assertOk();
        $this->dashboard()->postJson($this->transferUrl($this->sales) . '/complete', ['isOwner' => true], $this->headers())
            ->assertStatus(422);

        // isOwner false is refused.
        $this->dashboard()->postJson($this->transferUrl($this->admin) . '/complete', ['isOwner' => false], $this->headers())
            ->assertStatus(422);

        $this->assertSame($this->owner->id, $this->storeOwnerId());

        // The legacy key is_owner is accepted too.
        $this->dashboard()->postJson($this->transferUrl($this->admin) . '/complete', ['is_owner' => true], $this->headers())
            ->assertOk();
        $this->assertSame($this->admin->id, $this->storeOwnerId());
    }

    public function test_previous_owner_appears_in_the_new_owners_user_list(): void
    {
        $this->transfer($this->admin);

        Sanctum::actingAs($this->admin->fresh(), ['*'], 'sanctum');

        $emails = collect($this->dashboard()->getJson('/api/dashboard/admin-users', $this->headers())
            ->assertOk()->json('data'))->pluck('email')->all();

        $this->assertContains('owner@example.com', $emails);
    }

    public function test_previous_owner_sees_self_as_administrator_in_the_user_list(): void
    {
        $this->transfer($this->admin);

        Sanctum::actingAs($this->owner->fresh(), ['*'], 'sanctum');

        $rows = collect($this->dashboard()->getJson('/api/dashboard/admin-users', $this->headers())
            ->assertOk()->json('data'))->keyBy('email');

        $this->assertTrue($rows->has('owner@example.com'));
        $this->assertSame('store_administrator', $rows['owner@example.com']['role']);
        $this->assertSame(5, $rows['owner@example.com']['userRole']);
        $this->assertSame(1, $rows[$this->admin->email]['userRole']);
        $this->assertTrue($rows['owner@example.com']['isCurrentUser']);
        $this->assertFalse($rows['owner@example.com']['is_owner']);

        $newOwner = $rows[$this->admin->email];
        $this->assertSame('store_owner', $newOwner['role']);
        $this->assertTrue($newOwner['is_owner']);
        $this->assertFalse($newOwner['isCurrentUser']);
    }

    public function test_new_owner_changes_the_previous_owners_role_and_get_returns_it(): void
    {
        // Previous owner also owns another store (userRole 1 in the DB).
        $this->store(2, 'store-second000002', $this->owner);
        $this->transfer($this->admin);

        Sanctum::actingAs($this->admin->fresh(), ['*'], 'sanctum');
        $url = '/api/dashboard/admin-users/' . $this->owner->id;

        // After the transfer: Store Administrator.
        $this->dashboard()->getJson($url, $this->headers())
            ->assertOk()
            ->assertJsonPath('role', 'store_administrator')
            ->assertJsonPath('data.userRole', 5);

        // New owner changes the role to Sales Staff.
        $this->dashboard()->putJson($url, ['role' => 'sales_staff'], $this->headers())
            ->assertOk()
            ->assertJsonPath('role', 'sales_staff')
            ->assertJsonPath('data.userRole', 3);

        // GET (single and list) returns the new role.
        $this->dashboard()->getJson($url, $this->headers())
            ->assertOk()
            ->assertJsonPath('role', 'sales_staff')
            ->assertJsonPath('data.role', 'sales_staff')
            ->assertJsonPath('data.userRole', 3);

        $row = collect($this->dashboard()->getJson('/api/dashboard/admin-users', $this->headers())
            ->assertOk()->json('data'))->firstWhere('id', $this->owner->id);
        $this->assertSame('sales_staff', $row['role']);
        $this->assertSame(3, $row['userRole']);

        // Back to Store Administrator.
        $this->dashboard()->putJson($url, ['role' => 'store_administrator'], $this->headers())
            ->assertOk()
            ->assertJsonPath('role', 'store_administrator')
            ->assertJsonPath('data.userRole', 5);

        // The account itself is untouched: still owner of the other store.
        $this->assertSame(1, (int) DB::connection('central')->table('users')->where('id', $this->owner->id)->value('userRole'));
        $this->assertSame($this->admin->id, $this->storeOwnerId());
    }

    /**
     * Issue: after Ghazi -> Shehrose, editing Ghazi's role stayed "Custom".
     * A live database still has the hidden permission rows, but the
     * dashboard only sends the permissions it shows.
     */
    public function test_role_is_detected_when_hidden_permissions_still_exist_in_the_database(): void
    {
        $central = DB::connection('central');
        $hiddenId = $central->table('permissions')->insertGetId([
            'group' => 'sales_manager', 'name' => 'real_time', 'label' => 'Real Time Report',
            'slug' => '/manage/analytics/real-time', 'sort_order' => 43,
        ]);
        // The old owner held every permission, the hidden one too.
        $central->table('user_permissions')->insert([
            'user_id' => $this->owner->id, 'permission_id' => $hiddenId, 'store_id' => self::STORE_ID,
        ]);

        $this->transfer($this->admin);

        Sanctum::actingAs($this->admin->fresh(), ['*'], 'sanctum');
        $url = '/api/dashboard/admin-users/' . $this->owner->id;

        $this->dashboard()->getJson($url, $this->headers())
            ->assertOk()
            ->assertJsonPath('role', 'store_administrator');
        $this->assertNotContains($hiddenId, $this->permissionIds($this->owner));

        // What the dashboard sends: the ticked permissions it shows.
        $visible = fn (array $groups) => \App\Models\Permission::whereIn('group', $groups)
            ->whereNotIn('name', \App\Models\Permission::HIDDEN_FROM_LIST)
            ->pluck('id')->map(fn ($id) => (int) $id)->all();

        $this->dashboard()->putJson($url, ['permissions' => $visible(['sales_staff', 'sales_manager'])], $this->headers())
            ->assertOk()
            ->assertJsonPath('role', 'sales_manager')
            ->assertJsonPath('data.userRole', 4);

        $this->dashboard()->getJson($url, $this->headers())
            ->assertOk()
            ->assertJsonPath('role', 'sales_manager')
            ->assertJsonPath('data.userRole', 4);

        // A user who still holds a hidden permission keeps the preset role.
        $central->table('user_permissions')->insert([
            'user_id' => $this->owner->id, 'permission_id' => $hiddenId, 'store_id' => self::STORE_ID,
        ]);
        $this->dashboard()->getJson($url, $this->headers())
            ->assertOk()
            ->assertJsonPath('role', 'sales_manager');

        $this->dashboard()->putJson($url, ['permissions' => $visible(['sales_staff', 'sales_manager', 'system_admin'])], $this->headers())
            ->assertOk()
            ->assertJsonPath('role', 'store_administrator')
            ->assertJsonPath('data.userRole', 5);
    }

    public function test_owner_who_owns_another_store_keeps_the_owner_role(): void
    {
        $this->store(2, 'store-second000001', $this->owner);

        $this->transfer($this->admin);

        $this->assertSame(1, (int) DB::connection('central')->table('users')->where('id', $this->owner->id)->value('userRole'));
    }

    public function test_only_the_owner_can_transfer_ownership(): void
    {
        // A Store Administrator holds every permission but is not the owner.
        Sanctum::actingAs($this->admin, ['*'], 'sanctum');

        $this->dashboard()->postJson($this->transferUrl($this->sales), [], $this->headers())
            ->assertStatus(403);

        Mail::assertNothingSent();
    }

    public function test_transfer_needs_a_code_that_was_sent(): void
    {
        Sanctum::actingAs($this->owner, ['*'], 'sanctum');

        $this->dashboard()->postJson($this->transferUrl($this->admin) . '/confirm', ['code' => '123456'], $this->headers())
            ->assertStatus(422);

        $this->assertSame($this->owner->id, $this->storeOwnerId());
    }

    public function test_code_for_one_user_cannot_transfer_to_another(): void
    {
        Sanctum::actingAs($this->owner, ['*'], 'sanctum');

        $this->dashboard()->postJson($this->transferUrl($this->admin), [], $this->headers())->assertOk();
        $code = $this->sentCode('owner@example.com');

        $this->dashboard()->postJson($this->transferUrl($this->sales) . '/confirm', ['code' => $code], $this->headers())
            ->assertStatus(422);

        $this->assertSame($this->owner->id, $this->storeOwnerId());
    }

    public function test_too_many_wrong_codes_cancel_the_code(): void
    {
        Sanctum::actingAs($this->owner, ['*'], 'sanctum');

        $this->dashboard()->postJson($this->transferUrl($this->admin), [], $this->headers())->assertOk();
        $code = $this->sentCode('owner@example.com');
        $wrong = $code === '000000' ? '111111' : '000000';

        for ($i = 0; $i < 5; $i++) {
            $this->dashboard()->postJson($this->transferUrl($this->admin) . '/confirm', ['code' => $wrong], $this->headers())
                ->assertStatus(422);
        }

        $this->dashboard()->postJson($this->transferUrl($this->admin) . '/confirm', ['code' => $code], $this->headers())
            ->assertStatus(422);
        $this->assertSame($this->owner->id, $this->storeOwnerId());
    }

    public function test_cannot_transfer_to_a_user_outside_the_store_or_an_inactive_user(): void
    {
        $outsider = $this->user('outsider@example.com', 3);
        Sanctum::actingAs($this->owner, ['*'], 'sanctum');

        $this->dashboard()->postJson($this->transferUrl($outsider), [], $this->headers())->assertStatus(404);

        StoreUserStatus::set($this->sales->id, self::STORE_ID, false);
        $this->dashboard()->postJson($this->transferUrl($this->sales), [], $this->headers())->assertStatus(422);

        Mail::assertNothingSent();
    }

    public function test_the_verification_email_renders(): void
    {
        $html = (new StoreOwnershipTransferOtpMail('123456', 'owner@example.com', 'admin@example.com', null))->render();

        $this->assertStringContainsString('123456 is your verification code.', $html);
        $this->assertStringContainsString('Hello owner@example.com', $html);
        $this->assertStringContainsString('Someone is attempting to perform a secure action with your user account.', $html);
        $this->assertStringContainsString('If this is you, use the code below to verify the action:', $html);

        // Store header / footer: name, URL and "Go shopping".
        DB::connection('central')->table('stores')->where('id', self::STORE_ID)->update(['base_url' => 'https://shop.example.com/']);
        $store = \App\Models\Store::on('central')->find(self::STORE_ID);
        $html = (new StoreOwnershipTransferOtpMail('123456', 'owner@example.com', 'admin@example.com', $store))->render();

        $this->assertStringContainsString('Store 1', $html);
        $this->assertStringContainsString('href="https://shop.example.com"', $html);
        $this->assertStringContainsString('shop.example.com', $html);
        $this->assertStringContainsString('Go shopping', $html);
    }

    // ----------------------------------------------------------- user status

    public function test_owner_makes_a_user_inactive_and_active_again(): void
    {
        Sanctum::actingAs($this->owner, ['*'], 'sanctum');

        $this->dashboard()->putJson('/api/dashboard/admin-users/' . $this->sales->id, ['status' => 'inactive'], $this->headers())
            ->assertOk()
            ->assertJsonPath('data.status', 'inactive');

        $this->dashboard()->getJson('/api/dashboard/admin-users/' . $this->sales->id, $this->headers())
            ->assertOk()
            ->assertJsonPath('data.status', 'inactive');

        // The inactive user cannot use the store.
        Sanctum::actingAs($this->sales->fresh(), ['*'], 'sanctum');
        $this->dashboard()->getJson('/api/dashboard/admin-users', $this->headers())->assertStatus(403);

        Sanctum::actingAs($this->owner, ['*'], 'sanctum');
        $this->dashboard()->putJson('/api/dashboard/admin-users/' . $this->sales->id, ['status' => 'active'], $this->headers())
            ->assertOk()
            ->assertJsonPath('data.status', 'active');
        $this->assertTrue(StoreUserStatus::isActive($this->sales->id, self::STORE_ID));
    }

    public function test_inactive_user_is_denied_by_the_permission_check(): void
    {
        StoreUserStatus::set($this->admin->id, self::STORE_ID, false);
        Sanctum::actingAs($this->admin, ['*'], 'sanctum');

        $request = \Illuminate\Http\Request::create('/test', 'GET');
        $request->attributes->set('tenant_store', (object) ['id' => self::STORE_ID, 'user_id' => $this->owner->id]);

        $response = (new \App\Http\Middleware\CheckPermission())
            ->handle($request, fn () => response()->json(['ok' => true]), 'manage_users');

        $this->assertSame(403, $response->getStatusCode());
    }

    public function test_user_inactive_in_every_store_cannot_log_in(): void
    {
        StoreUserStatus::set($this->sales->id, self::STORE_ID, false);

        $this->postJson('/api/user/login', ['email' => 'sales@example.com', 'password' => 'secret123'])
            ->assertStatus(403);

        // Active users still log in.
        $this->postJson('/api/user/login', ['email' => 'admin@example.com', 'password' => 'secret123'])
            ->assertOk();
    }

    public function test_inactive_store_is_hidden_from_login_when_another_store_is_active(): void
    {
        $this->store(2, 'store-second000001', $this->owner);
        DB::connection('central')->table('store_user')->insert(['user_id' => $this->sales->id, 'store_id' => 2]);
        StoreUserStatus::set($this->sales->id, self::STORE_ID, false);

        $ids = collect($this->postJson('/api/user/login', ['email' => 'sales@example.com', 'password' => 'secret123'])
            ->assertOk()->json('stores'))->pluck('id')->all();

        // StoreResource returns the legacy store ID (100 + id here).
        $this->assertSame([102], $ids);
    }

    public function test_owner_and_self_cannot_be_made_inactive(): void
    {
        // The admin edits the owner: refused (the owner is not an editable store user).
        Sanctum::actingAs($this->admin, ['*'], 'sanctum');
        $this->assertContains(
            $this->dashboard()->putJson('/api/dashboard/admin-users/' . $this->owner->id, ['status' => 'inactive'], $this->headers())->status(),
            [403, 404]
        );

        // Even as a member row, the owner cannot be made inactive.
        DB::connection('central')->table('store_user')->insert(['user_id' => $this->owner->id, 'store_id' => self::STORE_ID]);
        Sanctum::actingAs($this->owner, ['*'], 'sanctum');
        $this->dashboard()->putJson('/api/dashboard/admin-users/' . $this->owner->id, ['status' => 'inactive'], $this->headers())
            ->assertStatus(422);
        $this->assertTrue(StoreUserStatus::isActive($this->owner->id, self::STORE_ID));

        Sanctum::actingAs($this->admin, ['*'], 'sanctum');

        // The admin cannot deactivate their own account.
        $this->dashboard()->putJson('/api/dashboard/admin-users/' . $this->admin->id, ['status' => 'inactive'], $this->headers())
            ->assertStatus(422);

        $this->assertTrue(StoreUserStatus::isActive($this->admin->id, self::STORE_ID));
    }

    public function test_unknown_status_is_rejected(): void
    {
        Sanctum::actingAs($this->owner, ['*'], 'sanctum');

        $this->dashboard()->putJson('/api/dashboard/admin-users/' . $this->sales->id, ['status' => 'paused'], $this->headers())
            ->assertStatus(422);
    }

    public function test_before_the_migration_everyone_is_active_and_status_cannot_be_set(): void
    {
        Schema::connection('central')->table('store_user', fn (Blueprint $table) => $table->dropColumn('is_active'));
        StoreUserStatus::flush();

        $this->assertTrue(StoreUserStatus::isActive($this->sales->id, self::STORE_ID));

        Sanctum::actingAs($this->owner, ['*'], 'sanctum');
        $this->dashboard()->putJson('/api/dashboard/admin-users/' . $this->sales->id, ['status' => 'inactive'], $this->headers())
            ->assertStatus(422);

        // Other edits keep working.
        $this->dashboard()->putJson('/api/dashboard/admin-users/' . $this->sales->id, ['firstName' => 'Sam'], $this->headers())
            ->assertOk();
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

    private function store(int $id, string $hash, CentralUser $owner): void
    {
        DB::connection('central')->table('stores')->insert([
            'id' => $id,
            'name' => 'Store ' . $id,
            'user_id' => $owner->id,
            'store_hash' => $hash,
            'legacy_store_id' => 100 + $id,
            'provisioning_status' => 'active',
        ]);
    }

    private function grantRole(CentralUser $user, string $role): void
    {
        foreach (\App\Models\Permission::idsForRole($role) as $permissionId) {
            DB::connection('central')->table('user_permissions')->insert([
                'user_id' => $user->id, 'permission_id' => $permissionId, 'store_id' => self::STORE_ID,
            ]);
        }
    }

    private function permissionIds(CentralUser $user): array
    {
        return DB::connection('central')->table('user_permissions')
            ->where('user_id', $user->id)->where('store_id', self::STORE_ID)
            ->pluck('permission_id')->all();
    }

    private function storeOwnerId(): int
    {
        return (int) DB::connection('central')->table('stores')->where('id', self::STORE_ID)->value('user_id');
    }

    private function transferUrl(CentralUser $target): string
    {
        return '/api/dashboard/admin-users/' . $target->id . '/transfer-ownership';
    }

    private function transfer(CentralUser $target): void
    {
        Sanctum::actingAs($this->owner, ['*'], 'sanctum');
        $this->dashboard()->postJson($this->transferUrl($target), [], $this->headers())->assertOk();
        $this->dashboard()->postJson($this->transferUrl($target) . '/confirm', ['code' => $this->sentCode('owner@example.com')], $this->headers())
            ->assertOk();
        $this->dashboard()->postJson($this->transferUrl($target) . '/complete', ['isOwner' => true], $this->headers())
            ->assertOk();
    }

    private function sentCode(string $email): string
    {
        $code = null;
        Mail::assertSent(StoreOwnershipTransferOtpMail::class, function ($mail) use ($email, &$code) {
            if ($mail->hasTo($email)) {
                $code = $mail->otp;
            }

            return $mail->hasTo($email);
        });

        return (string) $code;
    }

    private function headers(): array
    {
        return ['x-store-hash' => self::STORE_HASH];
    }

    // Real store.hash and tenant.dashboard checks; only the tenant database
    // connection itself is replaced.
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
}
