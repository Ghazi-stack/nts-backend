<?php

namespace Tests\Feature;

use App\Mail\TwoFactorOtpMail;
use App\Models\CentralUser;
use App\Services\StoreUserStatus;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Dashboard login with an emailed two-factor code:
 * POST /api/user/login, then POST /api/2fa/verify.
 *
 * sqlite in-memory databases only. No real database or mail is touched.
 */
class TwoFactorLoginTest extends TestCase
{
    private const STORE_ID = 1;

    private CentralUser $owner;
    private CentralUser $staff;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.connections.central' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.connections.tenant'  => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.default'             => 'central',
            'cache.default'                => 'array',
            'mail.from.address'            => 'no-reply@example.com',
            'mail.from.name'               => 'Server Blink',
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
            $table->text('two_factor_secret')->nullable();
            $table->string('two_factor_otp')->nullable();
            $table->timestamp('two_factor_otp_expires_at')->nullable();
            $table->boolean('two_factor_confirmed')->default(false);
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
        $this->staff = $this->user('staff@example.com', 5);

        DB::connection('central')->table('stores')->insert([
            'id' => self::STORE_ID,
            'name' => 'NTS',
            'user_id' => $this->owner->id,
            'store_hash' => 'store-abc123def456',
            'base_url' => 'shop.example.com',
            'legacy_store_id' => 101,
            'provisioning_status' => 'active',
        ]);
        DB::connection('central')->table('store_user')->insert(['user_id' => $this->staff->id, 'store_id' => self::STORE_ID]);
    }

    public function test_staff_user_logs_in_with_the_emailed_code(): void
    {
        $pendingToken = $this->login('staff@example.com');

        $this->postJson('/api/2fa/verify', ['pending_token' => $pendingToken, 'code' => $this->sentCode('staff@example.com')])
            ->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonPath('message', 'Two-factor authentication successful.')
            ->assertJsonPath('isOwner', false)
            ->assertJsonStructure(['token', 'expireAt', 'user', 'stores', 'permissions'])
            // The store the staff user belongs to (legacy store ID).
            ->assertJsonPath('stores.0.id', 101);
    }

    public function test_store_owner_gets_the_same_response_as_a_normal_login(): void
    {
        $pendingToken = $this->login('owner@example.com');

        $response = $this->postJson('/api/2fa/verify', ['pending_token' => $pendingToken, 'code' => $this->sentCode('owner@example.com')])
            ->assertOk()
            ->assertJsonPath('isOwner', true)
            ->assertJsonPath('stores.0.id', 101);

        $this->assertNotEmpty($response->json('permissions'));
        $this->assertNotEmpty($response->json('token'));
    }

    public function test_wrong_code_is_rejected_and_the_code_works_once(): void
    {
        $pendingToken = $this->login('staff@example.com');
        $code = $this->sentCode('staff@example.com');
        $wrongCode = $code === '000000' ? '111111' : '000000';

        $this->postJson('/api/2fa/verify', ['pending_token' => $pendingToken, 'code' => $wrongCode])
            ->assertStatus(422);

        $this->postJson('/api/2fa/verify', ['pending_token' => $pendingToken, 'code' => $code])
            ->assertOk();

        // The pending login is used up.
        $this->postJson('/api/2fa/verify', ['pending_token' => $pendingToken, 'code' => $code])
            ->assertStatus(401);
    }

    public function test_staff_user_logs_in_with_the_authenticator_app_code(): void
    {
        $google2fa = new \PragmaRX\Google2FA\Google2FA();
        $secret = $google2fa->generateSecretKey();
        $this->staff->forceFill([
            'two_factor_type' => 'authenticator',
            'two_factor_secret' => encrypt($secret),
            'two_factor_confirmed' => true,
        ])->save();

        $response = $this->postJson('/api/user/login', ['email' => 'staff@example.com', 'password' => 'secret123'])
            ->assertOk()
            ->assertJsonPath('two_factor_required', true)
            ->assertJsonPath('two_factor_type', 'authenticator');

        // No email for the authenticator app.
        Mail::assertNotSent(TwoFactorOtpMail::class);

        $this->postJson('/api/2fa/verify', [
            'pending_token' => $response->json('pending_token'),
            'code' => $google2fa->getCurrentOtp($secret),
        ])
            ->assertOk()
            ->assertJsonPath('isOwner', false)
            ->assertJsonPath('stores.0.id', 101);
    }

    public function test_a_server_error_does_not_end_the_pending_login(): void
    {
        $google2fa = new \PragmaRX\Google2FA\Google2FA();
        $secret = $google2fa->generateSecretKey();
        $this->staff->forceFill([
            'two_factor_type' => 'authenticator',
            'two_factor_secret' => encrypt($secret),
            'two_factor_confirmed' => true,
        ])->save();

        $pendingToken = (string) $this->postJson('/api/user/login', ['email' => 'staff@example.com', 'password' => 'secret123'])
            ->json('pending_token');

        $failing = \Mockery::mock(\App\Services\Auth\DashboardLoginResponder::class);
        $failing->shouldReceive('respond')->once()->andThrow(new \RuntimeException('temporary failure'));
        $this->app->instance(\App\Services\Auth\DashboardLoginResponder::class, $failing);

        $this->postJson('/api/2fa/verify', ['pending_token' => $pendingToken, 'code' => $google2fa->getCurrentOtp($secret)])
            ->assertStatus(500);

        // The retry still finds the pending login.
        $this->app->forgetInstance(\App\Services\Auth\DashboardLoginResponder::class);
        $this->postJson('/api/2fa/verify', ['pending_token' => $pendingToken, 'code' => $google2fa->getCurrentOtp($secret)])
            ->assertOk();
    }

    public function test_authenticator_app_shows_the_store_name_and_email(): void
    {
        // Another store the staff user does not belong to.
        DB::connection('central')->table('stores')->insert([
            'id' => 2, 'name' => 'Other Shop', 'user_id' => $this->owner->id,
            'store_hash' => 'store-other0000001', 'legacy_store_id' => 102, 'provisioning_status' => 'active',
        ]);
        $this->user('nostore@example.com', 5);

        // The store open in the dashboard.
        $this->assertSame('NTS', $this->authenticatorIssuer($this->staff, 'store-abc123def456'));
        // No header: the platform name, never a guessed store.
        $this->assertSame('XLCommerce', $this->authenticatorIssuer($this->staff, null));
        // A store the user does not belong to is never used.
        $this->assertSame('XLCommerce', $this->authenticatorIssuer($this->staff, 'store-other0000001'));
        // The owner sees the store open in the dashboard.
        $this->assertSame('Other Shop', $this->authenticatorIssuer($this->owner, 'store-other0000001'));
        // No store at all: the platform name, never APP_NAME ("Laravel").
        config(['app.name' => 'Laravel']);
        $this->assertSame('XLCommerce', $this->authenticatorIssuer(CentralUser::on('central')->where('email', 'nostore@example.com')->first(), null));
        // PLATFORM_NAME changes it.
        config(['app.platform_name' => 'My Platform']);
        $this->assertSame('My Platform', $this->authenticatorIssuer($this->staff, null));
    }

    public function test_inactive_staff_user_is_still_denied_after_the_code(): void
    {
        StoreUserStatus::set($this->staff->id, self::STORE_ID, false);

        $pendingToken = $this->login('staff@example.com');

        $this->postJson('/api/2fa/verify', ['pending_token' => $pendingToken, 'code' => $this->sentCode('staff@example.com')])
            ->assertStatus(403);
    }

    public function test_code_email_is_sent_as_the_store(): void
    {
        $this->postJson('/api/user/login', ['email' => 'staff@example.com', 'password' => 'secret123'], ['X-Store-Hash' => 'store-abc123def456'])
            ->assertOk();

        Mail::assertSent(TwoFactorOtpMail::class, function (TwoFactorOtpMail $mail) {
            $mail->build();

            return $mail->hasTo('staff@example.com')
                && $mail->from === [['name' => 'NTS', 'address' => 'no-reply@example.com']]
                && $mail->store?->name === 'NTS';
        });
    }

    public function test_login_without_a_store_sends_the_code_as_the_platform(): void
    {
        $this->login('staff@example.com');

        Mail::assertSent(TwoFactorOtpMail::class, function (TwoFactorOtpMail $mail) {
            $mail->build();

            return $mail->hasTo('staff@example.com')
                && $mail->from === [['name' => 'XLCommerce', 'address' => 'no-reply@example.com']]
                && $mail->store === null;
        });
    }

    public function test_code_email_is_sent_as_the_store_the_login_is_for(): void
    {
        // The owner's first store is another one ("Qist Bazar").
        DB::connection('central')->table('stores')->where('id', self::STORE_ID)->update(['id' => 5]);
        DB::connection('central')->table('stores')->insert([
            'id' => 2, 'name' => 'Qist Bazar', 'user_id' => $this->owner->id,
            'store_hash' => 'store-qistbazar0001', 'legacy_store_id' => 102, 'provisioning_status' => 'active',
        ]);
        DB::connection('central')->table('stores')->insert([
            'id' => 3, 'name' => 'Someone Else', 'user_id' => $this->staff->id + 100,
            'store_hash' => 'store-notmine00001', 'legacy_store_id' => 103, 'provisioning_status' => 'active',
        ]);

        // Login through NTS (X-Store-Hash): the code comes from NTS.
        $pendingToken = (string) $this->postJson('/api/user/login', ['email' => 'owner@example.com', 'password' => 'secret123'], ['X-Store-Hash' => 'store-abc123def456'])
            ->assertOk()->json('pending_token');
        $this->assertSame(['NTS'], $this->sentStoreNames('owner@example.com'));

        // "Resend OTP" keeps the store of the login.
        Mail::fake();
        $this->postJson('/api/2fa/resend-otp', ['pending_token' => $pendingToken])->assertOk();
        $this->assertSame(['NTS'], $this->sentStoreNames('owner@example.com'));

        // storeHash in the body works too.
        Mail::fake();
        $this->postJson('/api/user/login', ['email' => 'owner@example.com', 'password' => 'secret123', 'storeHash' => 'store-abc123def456'])->assertOk();
        $this->assertSame(['NTS'], $this->sentStoreNames('owner@example.com'));

        // No store in the request: the platform, never the first store
        // ("Qist Bazar") of a user with several stores.
        Mail::fake();
        $this->postJson('/api/user/login', ['email' => 'owner@example.com', 'password' => 'secret123'])->assertOk();
        $this->assertSame(['XLCommerce'], $this->sentStoreNames('owner@example.com'));

        // A store the user does not belong to is never used.
        Mail::fake();
        $this->postJson('/api/user/login', ['email' => 'owner@example.com', 'password' => 'secret123'], ['X-Store-Hash' => 'store-notmine00001'])->assertOk();
        $this->assertSame(['XLCommerce'], $this->sentStoreNames('owner@example.com'));
    }

    public function test_code_email_uses_the_store_header_and_footer(): void
    {
        $store = \App\Models\Store::on('central')->find(self::STORE_ID);
        $html = (new TwoFactorOtpMail('482913', 'Grace', $store, 'grace@example.com'))->render();

        $this->assertStringContainsString('482913 is your verification code.', $html);
        $this->assertStringContainsString('Hello Grace', $html);
        $this->assertStringContainsString('use the code below to complete your login', $html);
        $this->assertStringContainsString('NTS', $html);
        $this->assertStringContainsString('href="https://shop.example.com"', $html);
        $this->assertStringContainsString('Go shopping', $html);

        // Older callers pass the legacy store ID.
        $mail = new TwoFactorOtpMail('482913', 'Grace', 101);
        $this->assertSame('NTS', $mail->store?->name);

        // Without a store: sent and branded as the platform (XLCommerce),
        // never MAIL_FROM_NAME; the footer links to the dashboard.
        config(['app.dashboard_url' => 'https://dashboard.example.com/']);
        $mail = new TwoFactorOtpMail('482913', 'Grace');
        $mail->build();
        $this->assertSame([['name' => 'XLCommerce', 'address' => 'no-reply@example.com']], $mail->from);
        $html = $mail->render();
        $this->assertStringContainsString('482913 is your verification code.', $html);
        $this->assertStringContainsString('<span>XLCommerce</span>', $html);
        $this->assertStringContainsString('<strong>XLCommerce</strong>', $html);
        $this->assertStringContainsString('href="https://dashboard.example.com"', $html);
        $this->assertStringContainsString('Go to dashboard', $html);
        $this->assertStringNotContainsString('Go shopping', $html);
        $this->assertStringNotContainsString('Our Store', $html);
        $this->assertSame('Your Login Verification Code - XLCommerce', $mail->envelope()->subject);
    }

    /**
     * POST /api/2fa/setup/authenticator; returns the issuer of the QR code
     * (the name the authenticator app shows) and checks the account label.
     */
    private function authenticatorIssuer(CentralUser $user, ?string $storeHash): string
    {
        \Laravel\Sanctum\Sanctum::actingAs($user, ['*'], 'sanctum');

        $url = (string) $this->postJson('/api/2fa/setup/authenticator', [], $storeHash ? ['X-Store-Hash' => $storeHash] : [])
            ->assertOk()
            ->json('qr_code_url');

        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $label = rawurldecode(ltrim((string) parse_url($url, PHP_URL_PATH), '/'));

        $this->assertSame($query['issuer'] . ':' . $user->email, $label);

        return (string) $query['issuer'];
    }

    /** Names of the stores the code emails to $email were sent as. */
    private function sentStoreNames(string $email): array
    {
        return Mail::sent(TwoFactorOtpMail::class, fn (TwoFactorOtpMail $mail) => $mail->hasTo($email))
            ->map(function (TwoFactorOtpMail $mail) {
                $mail->build();

                return $mail->from[0]['name'] ?? null;
            })
            ->values()
            ->all();
    }

    private function login(string $email): string
    {
        return (string) $this->postJson('/api/user/login', ['email' => $email, 'password' => 'secret123'])
            ->assertOk()
            ->assertJsonPath('two_factor_required', true)
            ->json('pending_token');
    }

    private function sentCode(string $email): string
    {
        $code = null;
        Mail::assertSent(TwoFactorOtpMail::class, function (TwoFactorOtpMail $mail) use ($email, &$code) {
            if ($mail->hasTo($email)) {
                $code = $mail->otp;
            }

            return $mail->hasTo($email);
        });

        return (string) $code;
    }

    private function user(string $email, int $role): CentralUser
    {
        return CentralUser::on('central')->create([
            'name' => $email,
            'email' => $email,
            'password' => 'secret123',
            'userRole' => $role,
            'two_factor_enabled' => true,
            'two_factor_type' => 'email',
        ]);
    }
}
