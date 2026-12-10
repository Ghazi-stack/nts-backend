<?php

namespace Tests\Feature;

use App\Mail\AdminForgotPasswordMail;
use App\Mail\PasswordResetSuccessMail;
use App\Models\CentralUser;
use App\Services\StoreUserStatus;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Admin (dashboard) password reset in a multi-store setup: the requesting
 * store (X-Store-Hash) decides the email branding, the reset link and the
 * store a token is valid for. Users, memberships and tokens stay central.
 *
 * sqlite in-memory central database only. No real database or mail server.
 */
class AdminPasswordResetStoreContextTest extends TestCase
{
    private const NEWTOWN_HASH = 'store-newtownspare';
    private const SERVERBLINK_HASH = 'store-serverblink1';

    private const GENERIC_MESSAGE = 'If an account exists for this email, a password reset link has been sent.';

    private CentralUser $shared;
    private CentralUser $newtownOnly;
    private CentralUser $noStore;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.connections.central' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.connections.tenant'  => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.default' => 'central',
            'app.dashboard_url' => 'https://dashboard.example.test',
            'mail.from.address' => 'no-reply@example.test',
        ]);
        DB::purge('central');
        DB::purge('tenant');
        StoreUserStatus::flush();

        $this->withoutMiddleware(ThrottleRequests::class);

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
            $table->string('tenant_database')->nullable();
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

        $owner = $this->user('owner@example.test', 'Store Owner');
        $this->shared = $this->user('shared@example.test', 'Shared Admin');
        $this->newtownOnly = $this->user('newtown-staff@example.test', 'Newtown Staff');
        $this->noStore = $this->user('nostore@example.test', 'No Store');

        // Registry IDs and operational (legacy) IDs deliberately cross, so
        // any lookup of one in the other's ID space picks the wrong store.
        DB::connection('central')->table('stores')->insert([
            [
                'id' => 1, 'name' => 'Newtown Spares', 'user_id' => $owner->id,
                'store_hash' => self::NEWTOWN_HASH, 'base_url' => 'https://newtownspares.example.test',
                'legacy_store_id' => 2, 'provisioning_status' => 'active',
            ],
            [
                'id' => 2, 'name' => 'Serverblink', 'user_id' => $owner->id,
                'store_hash' => self::SERVERBLINK_HASH, 'base_url' => 'https://serverblink.example.test',
                'legacy_store_id' => 1, 'provisioning_status' => 'active',
            ],
        ]);

        DB::connection('central')->table('store_user')->insert([
            ['user_id' => $this->shared->id, 'store_id' => 1, 'is_active' => true],
            ['user_id' => $this->shared->id, 'store_id' => 2, 'is_active' => true],
            ['user_id' => $this->newtownOnly->id, 'store_id' => 1, 'is_active' => true],
        ]);
    }

    // ------------------------------------------------------- forgot password

    public function test_a_newtownspares_request_sends_newtownspares_branding(): void
    {
        Mail::fake();

        $this->forgot($this->shared, self::NEWTOWN_HASH)
            ->assertOk()->assertJsonPath('message', self::GENERIC_MESSAGE);

        $mail = $this->onlyForgotMail();
        $this->assertBrandedFor($mail, 'Newtown Spares', self::NEWTOWN_HASH, 'https://newtownspares.example.test');
    }

    public function test_a_serverblink_request_sends_serverblink_branding(): void
    {
        Mail::fake();

        $this->forgot($this->shared, self::SERVERBLINK_HASH)
            ->assertOk()->assertJsonPath('message', self::GENERIC_MESSAGE);

        $mail = $this->onlyForgotMail();
        $this->assertBrandedFor($mail, 'Serverblink', self::SERVERBLINK_HASH, 'https://serverblink.example.test');
    }

    public function test_each_stores_email_has_its_own_reset_url_and_branding(): void
    {
        Mail::fake();

        $this->forgot($this->shared, self::NEWTOWN_HASH)->assertOk();
        $this->forgot($this->shared, self::SERVERBLINK_HASH)->assertOk();

        $mails = $this->forgotMails();
        $this->assertCount(2, $mails);

        $this->assertBrandedFor($mails[0], 'Newtown Spares', self::NEWTOWN_HASH, 'https://newtownspares.example.test');
        $this->assertBrandedFor($mails[1], 'Serverblink', self::SERVERBLINK_HASH, 'https://serverblink.example.test');

        $this->assertStringNotContainsString('Serverblink', $mails[0]->render());
        $this->assertStringNotContainsString('Newtown Spares', $mails[1]->render());
    }

    public function test_the_store_hash_header_aliases_are_accepted(): void
    {
        Mail::fake();

        $this->postJson('/api/admin/forgot-password', ['email' => $this->shared->email], ['storeHash' => self::SERVERBLINK_HASH])
            ->assertOk();

        $this->assertBrandedFor($this->onlyForgotMail(), 'Serverblink', self::SERVERBLINK_HASH, 'https://serverblink.example.test');
    }

    public function test_the_store_can_be_named_in_the_request_body(): void
    {
        Mail::fake();

        // Before login the dashboard has no X-Store-Hash: it sends the store
        // in the body, and the reset page sends storeHash from the link.
        $this->postJson('/api/admin/forgot-password', ['email' => $this->shared->email, 'storeHash' => self::NEWTOWN_HASH])
            ->assertOk();
        $this->postJson('/api/admin/forgot-password', ['email' => $this->newtownOnly->email, 'storeHash' => self::NEWTOWN_HASH])
            ->assertOk();

        [$sharedMail, $staffMail] = $this->forgotMails();
        $this->assertBrandedFor($sharedMail, 'Newtown Spares', self::NEWTOWN_HASH, 'https://newtownspares.example.test');
        $this->assertBrandedFor($staffMail, 'Newtown Spares', self::NEWTOWN_HASH, 'https://newtownspares.example.test');

        // The reset page submits storeHash exactly as the link carries it.
        parse_str((string) parse_url($sharedMail->resetLink, PHP_URL_QUERY), $link);
        $this->postJson('/api/admin/reset-password', [
            'email' => $link['email'], 'token' => $link['token'], 'storeHash' => self::SERVERBLINK_HASH,
            'password' => 'new-password-1', 'password_confirmation' => 'new-password-1',
        ])->assertStatus(400);
        $this->postJson('/api/admin/reset-password', [
            'email' => $link['email'], 'token' => $link['token'], 'storeHash' => $link['storeHash'],
            'password' => 'new-password-1', 'password_confirmation' => 'new-password-1',
        ])->assertOk();

        $this->postJson('/api/admin/reset-password', [
            'email' => $this->newtownOnly->email, 'token' => $this->tokenFrom($staffMail), 'storeHash' => self::NEWTOWN_HASH,
            'password' => 'new-password-1', 'password_confirmation' => 'new-password-1',
        ])->assertOk();

        $this->assertSame('Newtown Spares', Mail::sent(PasswordResetSuccessMail::class)->first()->store->name);
    }

    public function test_a_snake_case_store_hash_is_not_read(): void
    {
        Mail::fake();

        // Only storeHash names the store: store_hash is ignored, so this
        // request names no store and the token and link are not store-bound.
        $this->postJson('/api/admin/forgot-password', ['email' => $this->shared->email, 'store_hash' => self::NEWTOWN_HASH])
            ->assertOk()->assertJsonPath('message', self::GENERIC_MESSAGE);

        $mail = $this->onlyForgotMail();
        $this->assertStringNotContainsString('storeHash=', $mail->resetLink);

        // A store-bound token cannot be confirmed through store_hash either.
        $this->forgot($this->shared, self::NEWTOWN_HASH)->assertOk();
        $token = $this->tokenFrom($this->forgotMails()[1]);

        $this->postJson('/api/admin/reset-password', [
            'email' => $this->shared->email, 'token' => $token, 'store_hash' => self::NEWTOWN_HASH,
            'password' => 'new-password-1', 'password_confirmation' => 'new-password-1',
        ])->assertStatus(400)->assertJsonPath('message', 'Invalid or expired token.');

        $this->postJson('/api/admin/reset-password', [
            'email' => $this->shared->email, 'token' => $token, 'storeHash' => self::NEWTOWN_HASH,
            'password' => 'new-password-1', 'password_confirmation' => 'new-password-1',
        ])->assertOk();
    }

    public function test_a_header_and_body_naming_different_stores_are_rejected(): void
    {
        Mail::fake();

        $this->postJson('/api/admin/forgot-password', ['email' => $this->shared->email, 'storeHash' => self::NEWTOWN_HASH], ['X-Store-Hash' => self::SERVERBLINK_HASH])
            ->assertOk()->assertJsonPath('message', self::GENERIC_MESSAGE);

        Mail::assertNothingSent();
        $this->assertNull($this->resetRow($this->shared));
    }

    public function test_serverblinks_real_registry_values_resolve_its_store_link(): void
    {
        Mail::fake();

        // serverblink's central row: base_url with a trailing slash,
        // legacy_store_id 10, provisioning_status active.
        DB::connection('central')->table('stores')->where('store_hash', self::SERVERBLINK_HASH)
            ->update(['base_url' => 'https://blink.advertsedge.com/', 'legacy_store_id' => 10, 'provisioning_status' => 'active']);

        $this->forgot($this->shared, self::SERVERBLINK_HASH)->assertOk();
        $this->assertBrandedFor($this->onlyForgotMail(), 'Serverblink', self::SERVERBLINK_HASH, 'https://blink.advertsedge.com');

        // Without a store in the request the email is branded with the
        // user's own store (first membership here), but the link carries no
        // storeHash: the token is not store-bound.
        $this->forgot($this->shared, null)->assertOk();
        $fallback = $this->forgotMails()[1];
        $this->assertSame('Newtown Spares', $fallback->storeName);
        $this->assertSame('https://newtownspares.example.test', $fallback->storePath);
        $this->assertStringNotContainsString('storeHash=', $fallback->resetLink);
    }

    public function test_a_store_url_saved_without_a_scheme_is_a_full_link(): void
    {
        Mail::fake();

        DB::connection('central')->table('stores')->where('store_hash', self::SERVERBLINK_HASH)
            ->update(['base_url' => 'serverblink.example.test/']);

        $this->forgot($this->shared, self::SERVERBLINK_HASH)->assertOk();

        $this->assertBrandedFor($this->onlyForgotMail(), 'Serverblink', self::SERVERBLINK_HASH, 'https://serverblink.example.test');
    }

    public function test_a_store_without_a_url_never_gets_another_stores_url(): void
    {
        Mail::fake();

        DB::connection('central')->table('stores')->where('store_hash', self::SERVERBLINK_HASH)
            ->update(['base_url' => null]);

        $this->forgot($this->shared, self::SERVERBLINK_HASH)->assertOk();

        $mail = $this->onlyForgotMail();
        $this->assertSame('Serverblink', $mail->storeName);
        $this->assertSame('#', $mail->storePath);
        $this->assertStringNotContainsString('newtownspares', $mail->render());

        parse_str((string) parse_url($mail->resetLink, PHP_URL_QUERY), $query);
        $this->assertSame(self::SERVERBLINK_HASH, $query['storeHash']);
    }

    public function test_reset_link_parameters_are_url_encoded(): void
    {
        Mail::fake();

        $plus = $this->user('first+last@example.test', 'Plus Address');
        DB::connection('central')->table('store_user')->insert(['user_id' => $plus->id, 'store_id' => 2, 'is_active' => true]);

        $this->forgot($plus, self::SERVERBLINK_HASH)->assertOk();
        $mail = $this->onlyForgotMail();

        $this->assertStringContainsString('&email=first%2Blast%40example.test&', $mail->resetLink);
        $this->assertBrandedFor($mail, 'Serverblink', self::SERVERBLINK_HASH, 'https://serverblink.example.test');

        $this->reset($plus, $this->tokenFrom($mail), self::SERVERBLINK_HASH)->assertOk();
    }

    // ------------------------------------------------------- token scoping

    public function test_a_token_from_one_store_fails_through_the_other_stores_flow(): void
    {
        Mail::fake();

        $this->forgot($this->shared, self::NEWTOWN_HASH)->assertOk();
        $token = $this->tokenFrom($this->onlyForgotMail());

        $this->reset($this->shared, $token, self::SERVERBLINK_HASH)
            ->assertStatus(400)->assertJsonPath('message', 'Invalid or expired token.');

        // A multi-store user without a header has no store context either.
        $this->reset($this->shared, $token, null)
            ->assertStatus(400)->assertJsonPath('message', 'Invalid or expired token.');

        $this->assertTrue(Hash::check('secret123', $this->shared->fresh()->password));
        $this->assertNotNull($this->resetRow($this->shared));
        Mail::assertNotSent(PasswordResetSuccessMail::class);

        // It still works through the store it was issued for.
        $this->reset($this->shared, $token, self::NEWTOWN_HASH)
            ->assertOk()->assertJsonPath('message', 'Password reset successfully.');

        $this->assertTrue(Hash::check('new-password-1', $this->shared->fresh()->password));
    }

    public function test_a_token_stops_working_when_the_membership_is_removed(): void
    {
        Mail::fake();

        $this->forgot($this->newtownOnly, self::NEWTOWN_HASH)->assertOk();
        $token = $this->tokenFrom($this->onlyForgotMail());

        DB::connection('central')->table('store_user')
            ->where('user_id', $this->newtownOnly->id)->delete();

        $this->reset($this->newtownOnly, $token, self::NEWTOWN_HASH)
            ->assertStatus(400)->assertJsonPath('message', 'Invalid or expired token.');
    }

    public function test_the_stored_token_is_hashed_and_bound_to_the_store(): void
    {
        Mail::fake();

        $this->forgot($this->shared, self::NEWTOWN_HASH)->assertOk();
        $token = $this->tokenFrom($this->onlyForgotMail());
        $stored = $this->resetRow($this->shared)->token;

        $this->assertStringNotContainsString($token, $stored);
        $this->assertFalse(Hash::check($token, $stored), 'An unscoped token must not verify.');
    }

    public function test_a_link_issued_before_store_scoping_still_works_without_a_store(): void
    {
        Mail::fake();

        // Old links: token hashed on its own, no storeHash in the link.
        DB::connection('central')->table('password_reset_tokens')->insert([
            'email' => $this->shared->email, 'token' => Hash::make('legacy-token'), 'created_at' => Carbon::now(),
        ]);

        // Never through a store's flow.
        $this->reset($this->shared, 'legacy-token', self::NEWTOWN_HASH)
            ->assertStatus(400)->assertJsonPath('message', 'Invalid or expired token.');

        $this->reset($this->shared, 'legacy-token', null)->assertOk();
        $this->assertNull(Mail::sent(PasswordResetSuccessMail::class)->first()->store);
    }

    // ------------------------------------------------------- queued mail

    public function test_a_queued_email_keeps_its_store_after_another_stores_request(): void
    {
        Mail::fake();

        $this->forgot($this->shared, self::NEWTOWN_HASH)->assertOk();
        $newtownMail = $this->forgotMails()[0];

        // Another store's request runs before the first email is processed.
        $this->forgot($this->shared, self::SERVERBLINK_HASH)->assertOk();
        $this->forgot($this->newtownOnly, self::NEWTOWN_HASH)->assertOk();

        // What a queue worker does: rebuild the mailable from its payload.
        $processed = unserialize(serialize($newtownMail));

        $this->assertBrandedFor($processed, 'Newtown Spares', self::NEWTOWN_HASH, 'https://newtownspares.example.test');
        $this->assertStringNotContainsString('Serverblink', $processed->render());
    }

    public function test_a_queued_confirmation_keeps_its_store(): void
    {
        Mail::fake();

        $this->forgot($this->shared, self::SERVERBLINK_HASH)->assertOk();
        $this->reset($this->shared, $this->tokenFrom($this->onlyForgotMail()), self::SERVERBLINK_HASH)->assertOk();

        $confirmation = Mail::sent(PasswordResetSuccessMail::class)->first();
        $this->forgot($this->shared, self::NEWTOWN_HASH)->assertOk();

        $processed = unserialize(serialize($confirmation));
        $html = $processed->render();

        $this->assertSame('Serverblink', $processed->store->name);
        $this->assertTrue($processed->hasFrom('no-reply@example.test', 'Serverblink'));
        $this->assertStringContainsString('https://serverblink.example.test', $html);
        $this->assertStringNotContainsString('newtownspares', $html);
    }

    public function test_requests_from_different_stores_do_not_leak_context(): void
    {
        Mail::fake();

        $this->forgot($this->shared, self::NEWTOWN_HASH)->assertOk();
        $this->forgot($this->newtownOnly, self::NEWTOWN_HASH)->assertOk();
        $this->forgot($this->shared, self::SERVERBLINK_HASH)->assertOk();

        $mails = $this->forgotMails();
        $this->assertCount(3, $mails);

        $this->assertBrandedFor($mails[0], 'Newtown Spares', self::NEWTOWN_HASH, 'https://newtownspares.example.test');
        $this->assertBrandedFor($mails[1], 'Newtown Spares', self::NEWTOWN_HASH, 'https://newtownspares.example.test');
        $this->assertBrandedFor($mails[2], 'Serverblink', self::SERVERBLINK_HASH, 'https://serverblink.example.test');
        $this->assertTrue($mails[1]->hasTo($this->newtownOnly->email));

        // One active token per account (central table keyed by email):
        // the later serverblink request replaced the earlier newtown token.
        $this->reset($this->shared, $this->tokenFrom($mails[0]), self::NEWTOWN_HASH)->assertStatus(400);
        $this->reset($this->shared, $this->tokenFrom($mails[0]), self::SERVERBLINK_HASH)->assertStatus(400);

        // The other user's newtown token is untouched by the shared user's requests.
        $this->reset($this->newtownOnly, $this->tokenFrom($mails[1]), self::NEWTOWN_HASH)->assertOk();
        $this->reset($this->shared, $this->tokenFrom($mails[2]), self::SERVERBLINK_HASH)->assertOk();

        $confirmations = Mail::sent(PasswordResetSuccessMail::class)->values();
        $this->assertSame('Newtown Spares', $confirmations[0]->store->name);
        $this->assertTrue($confirmations[0]->hasTo($this->newtownOnly->email));
        $this->assertSame('Serverblink', $confirmations[1]->store->name);
        $this->assertTrue($confirmations[1]->hasTo($this->shared->email));
    }

    // ------------------------------------------------------- single store

    public function test_a_single_store_user_without_a_store_gets_its_branding_but_an_unscoped_token(): void
    {
        Mail::fake();

        // No store named: the user's only store brands the email, but the
        // token and link stay unscoped.
        $this->forgot($this->newtownOnly, null)->assertOk()->assertJsonPath('message', self::GENERIC_MESSAGE);

        $mail = $this->onlyForgotMail();
        $this->assertSame('Newtown Spares', $mail->store?->name);
        $this->assertSame('https://newtownspares.example.test', $mail->storePath);
        $this->assertStringNotContainsString('storeHash=', $mail->resetLink);
        $this->assertStringNotContainsString('store_hash=', $mail->resetLink);

        $token = $this->tokenFrom($mail);
        $this->reset($this->newtownOnly, $token, self::NEWTOWN_HASH)->assertStatus(400);
        $this->reset($this->newtownOnly, $token, null)
            ->assertOk()->assertJsonPath('message', 'Password reset successfully.');

        $this->assertTrue(Hash::check('new-password-1', $this->newtownOnly->fresh()->password));
    }

    public function test_a_single_store_user_resets_with_the_header(): void
    {
        Mail::fake();

        $this->forgot($this->newtownOnly, self::NEWTOWN_HASH)->assertOk();
        $this->reset($this->newtownOnly, $this->tokenFrom($this->onlyForgotMail()), self::NEWTOWN_HASH)->assertOk();

        $this->assertTrue(Hash::check('new-password-1', $this->newtownOnly->fresh()->password));
    }

    public function test_a_multi_store_user_without_the_header_gets_their_first_stores_branding(): void
    {
        Mail::fake();

        $this->forgot($this->shared, null)->assertOk();

        // Member of both stores, owner of none: the first store brands it.
        $mail = $this->onlyForgotMail();
        $this->assertSame('Newtown Spares', $mail->store?->name);
        $this->assertStringNotContainsString('storeHash=', $mail->resetLink);
        $this->assertStringNotContainsString('store_hash=', $mail->resetLink);
        $html = $mail->render();
        $this->assertStringContainsString('Newtown Spares', $html);
        $this->assertStringNotContainsString('Serverblink', $html);

        // That token belongs to no store, so a store's flow rejects it.
        $token = $this->tokenFrom($mail);
        $this->reset($this->shared, $token, self::NEWTOWN_HASH)->assertStatus(400);
        $this->reset($this->shared, $token, null)->assertOk();

        $this->assertNull(Mail::sent(PasswordResetSuccessMail::class)->first()->store);
    }

    public function test_without_the_header_a_store_the_user_owns_is_preferred_for_branding(): void
    {
        Mail::fake();

        // The shared admin now owns Serverblink and is still a member of both.
        DB::connection('central')->table('stores')->where('store_hash', self::SERVERBLINK_HASH)
            ->update(['user_id' => $this->shared->id]);

        $this->forgot($this->shared, null)->assertOk();

        $mail = $this->onlyForgotMail();
        $this->assertSame('Serverblink', $mail->storeName);
        $this->assertSame('https://serverblink.example.test', $mail->storePath);
        $this->assertStringNotContainsString('storeHash=', $mail->resetLink);
    }

    public function test_a_user_without_stores_still_resets_without_the_header(): void
    {
        Mail::fake();

        $this->forgot($this->noStore, null)->assertOk();
        $this->assertNull($this->onlyForgotMail()->store);
        // Without a store the platform name (XLCommerce), as in every email.
        $this->assertSame('XLCommerce', $this->onlyForgotMail()->storeName);
        $this->reset($this->noStore, $this->tokenFrom($this->onlyForgotMail()), null)->assertOk();

        $this->assertTrue(Hash::check('new-password-1', $this->noStore->fresh()->password));
    }

    // ------------------------------------------------------- non-members

    public function test_a_non_member_gets_the_generic_response_and_no_email(): void
    {
        Mail::fake();

        $unknown = $this->postJson('/api/admin/forgot-password', ['email' => 'nobody@example.test'], ['X-Store-Hash' => self::SERVERBLINK_HASH]);
        $nonMember = $this->forgot($this->newtownOnly, self::SERVERBLINK_HASH);
        $noStore = $this->forgot($this->noStore, self::SERVERBLINK_HASH);
        $unknownStore = $this->forgot($this->shared, 'store-unknown00000');

        foreach ([$nonMember, $noStore, $unknownStore] as $response) {
            $response->assertOk();
            $this->assertSame($unknown->json(), $response->json());
        }

        Mail::assertNothingSent();
        $this->assertSame(0, DB::connection('central')->table('password_reset_tokens')->count());
    }

    public function test_an_inactive_membership_gets_the_generic_response_and_no_email(): void
    {
        Mail::fake();

        DB::connection('central')->table('store_user')
            ->where('user_id', $this->shared->id)->where('store_id', 2)
            ->update(['is_active' => false]);

        $this->forgot($this->shared, self::SERVERBLINK_HASH)
            ->assertOk()->assertJsonPath('message', self::GENERIC_MESSAGE);

        Mail::assertNothingSent();
        $this->assertNull($this->resetRow($this->shared));

        // The active store still works.
        $this->forgot($this->shared, self::NEWTOWN_HASH)->assertOk();
        $this->assertBrandedFor($this->onlyForgotMail(), 'Newtown Spares', self::NEWTOWN_HASH, 'https://newtownspares.example.test');
    }

    public function test_a_non_member_store_request_leaves_an_existing_token_alone(): void
    {
        Mail::fake();

        $this->forgot($this->newtownOnly, self::NEWTOWN_HASH)->assertOk();
        $token = $this->tokenFrom($this->onlyForgotMail());

        $this->forgot($this->newtownOnly, self::SERVERBLINK_HASH)->assertOk();

        $this->assertCount(1, $this->forgotMails());
        $this->reset($this->newtownOnly, $token, self::NEWTOWN_HASH)->assertOk();
    }

    // ------------------------------------------------------- confirmation

    public function test_the_confirmation_is_sent_for_the_requesting_store_and_ends_sessions(): void
    {
        Mail::fake();

        $this->shared->createToken('dashboard');
        $this->assertSame(1, $this->shared->tokens()->count());

        $this->forgot($this->shared, self::SERVERBLINK_HASH)->assertOk();
        $this->reset($this->shared, $this->tokenFrom($this->onlyForgotMail()), self::SERVERBLINK_HASH)
            ->assertOk()->assertJson(['status' => true, 'message' => 'Password reset successfully.']);

        Mail::assertSent(PasswordResetSuccessMail::class, function (PasswordResetSuccessMail $mail) {
            $html = $mail->render();

            return $mail->hasTo($this->shared->email)
                && $mail->store?->store_hash === self::SERVERBLINK_HASH
                && $mail->storePath === 'https://serverblink.example.test'
                && $mail->hasFrom('no-reply@example.test', 'Serverblink')
                && str_contains($html, 'Shared Admin');
        });

        $this->assertSame(0, $this->shared->tokens()->count());
        $this->assertNull($this->resetRow($this->shared));

        // A used token cannot be replayed.
        $this->reset($this->shared, 'anything', self::SERVERBLINK_HASH)
            ->assertStatus(400)->assertJsonPath('message', 'Invalid reset request.');
    }

    public function test_an_expired_token_is_rejected(): void
    {
        Mail::fake();

        $this->forgot($this->shared, self::NEWTOWN_HASH)->assertOk();
        $token = $this->tokenFrom($this->onlyForgotMail());

        DB::connection('central')->table('password_reset_tokens')
            ->where('email', $this->shared->email)
            ->update(['created_at' => Carbon::now()->subMinutes(61)]);

        $this->reset($this->shared, $token, self::NEWTOWN_HASH)
            ->assertStatus(400)->assertJsonPath('message', 'Reset link has expired.');

        $this->assertNull($this->resetRow($this->shared));
    }

    public function test_a_wrong_token_is_rejected(): void
    {
        Mail::fake();

        $this->forgot($this->shared, self::NEWTOWN_HASH)->assertOk();

        $this->reset($this->shared, str_repeat('x', 64), self::NEWTOWN_HASH)
            ->assertStatus(400)->assertJsonPath('message', 'Invalid or expired token.');
    }

    public function test_the_mail_resolves_an_operational_store_id_by_legacy_store_id(): void
    {
        // Legacy ID 1 is Serverblink, even though registry ID 1 is Newtown Spares.
        $mail = new AdminForgotPasswordMail('Admin', 'a@example.test', 'https://dashboard.example.test/x', 1);
        $this->assertSame('Serverblink', $mail->storeName);

        // An ID with no store sends an unbranded email; no registry-ID fallback.
        $mail = new AdminForgotPasswordMail('Admin', 'a@example.test', 'https://dashboard.example.test/x', 99);
        $this->assertNull($mail->store);
    }

    // ------------------------------------------------------- helpers

    private function user(string $email, string $name): CentralUser
    {
        return CentralUser::on('central')->create([
            'name' => $name,
            'email' => $email,
            'password' => Hash::make('secret123'),
            'userRole' => 3,
        ]);
    }

    private function forgot(CentralUser $user, ?string $storeHash)
    {
        return $this->postJson(
            '/api/admin/forgot-password',
            ['email' => $user->email],
            $storeHash ? ['X-Store-Hash' => $storeHash] : []
        );
    }

    private function reset(CentralUser $user, string $token, ?string $storeHash)
    {
        return $this->postJson('/api/admin/reset-password', [
            'email' => $user->email,
            'token' => $token,
            'password' => 'new-password-1',
            'password_confirmation' => 'new-password-1',
        ], $storeHash ? ['X-Store-Hash' => $storeHash] : []);
    }

    /** @return array<int, AdminForgotPasswordMail> */
    private function forgotMails(): array
    {
        return Mail::sent(AdminForgotPasswordMail::class)->values()->all();
    }

    private function onlyForgotMail(): AdminForgotPasswordMail
    {
        $mails = $this->forgotMails();
        $this->assertCount(1, $mails);

        return $mails[0];
    }

    private function tokenFrom(AdminForgotPasswordMail $mail): string
    {
        parse_str((string) parse_url($mail->resetLink, PHP_URL_QUERY), $query);

        return (string) $query['token'];
    }

    private function resetRow(CentralUser $user): ?object
    {
        return DB::connection('central')->table('password_reset_tokens')
            ->where('email', $user->email)->first();
    }

    private function assertBrandedFor(AdminForgotPasswordMail $mail, string $storeName, string $storeHash, string $storePath): void
    {
        $this->assertSame($storeHash, $mail->store?->store_hash);
        $this->assertSame($storeName, $mail->storeName);
        $this->assertSame($storePath, $mail->storePath);

        parse_str((string) parse_url($mail->resetLink, PHP_URL_QUERY), $query);
        $this->assertStringStartsWith('https://dashboard.example.test/forgot-password?', $mail->resetLink);
        $this->assertSame($storeHash, $query['storeHash'] ?? null);
        $this->assertSame(['token', 'email', 'storeHash'], array_keys($query));
        $this->assertSame($mail->userEmail, $query['email'] ?? null);

        $html = $mail->render();
        $this->assertTrue($mail->hasFrom('no-reply@example.test', $storeName));
        $this->assertTrue($mail->hasSubject('Reset Your Password - ' . $storeName));
        $this->assertStringContainsString($storeName, $html);
        $this->assertStringContainsString($storePath, $html);
        $this->assertStringContainsString(e($mail->resetLink), $html);
    }
}
