<?php

namespace Tests\Feature;

use App\Mail\UserRegistrationMail;
use App\Models\Store;
use App\Services\TenantProvisioningService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/**
 * Owner registration (POST /api/dashboard/user/register, userRole 1) stores a
 * store_hash in the BackfillStoreHashes format in the insert itself.
 *
 * sqlite in-memory central database only; tenant provisioning is replaced by
 * a stand-in, so no database is created.
 */
class OwnerRegistrationStoreHashTest extends TestCase
{
    private const EXISTING_HASH = 'store-abc123def456';

    /** store_hash of each store when provisioning started, by registry ID. */
    private array $provisionedHashes = [];

    private bool $failProvisioning = false;

    /** Runs while a registration is provisioning (a request arriving meanwhile). */
    private ?\Closure $duringProvisioning = null;

    /** provisionDatabase() calls, in order. */
    private int $provisionCalls = 0;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.connections.central' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.connections.tenant'  => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.default' => 'central',
            // Not from the developer's .env: tests of the admin copy set it.
            'mail.admin_notification_address' => null,
        ]);
        DB::purge('central');
        DB::purge('tenant');

        $schema = Schema::connection('central');

        $schema->create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('phone_number')->nullable()->unique();
            $table->integer('userRole')->default(3);
            $table->string('password');
            $table->boolean('two_factor_enabled')->default(false);
            $table->string('two_factor_type')->nullable();
            $table->text('two_factor_secret')->nullable();
            $table->string('two_factor_otp')->nullable();
            $table->timestamp('two_factor_otp_expires_at')->nullable();
            $table->boolean('two_factor_confirmed')->default(false);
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

        // Like the central registry: store_hash is required (no default).
        $schema->create('stores', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->unsignedBigInteger('user_id');
            $table->string('store_hash', 18)->unique();
            $table->string('base_url')->nullable();
            $table->unsignedBigInteger('legacy_store_id')->nullable();
            $table->string('tenant_database')->nullable();
            $table->string('provisioning_status')->nullable();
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

        // Central migration 2026_12_12_000001 (owner registration attempts).
        $schema->create('owner_registration_attempts', function (Blueprint $table) {
            $table->id();
            $table->string('idempotency_key', 100)->unique();
            $table->char('request_fingerprint', 64);
            $table->string('status', 20);
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('legacy_store_id')->nullable();
            $table->unsignedSmallInteger('response_status')->nullable();
            $table->longText('response_body')->nullable();
            $table->timestamps();
        });

        // UserRegistrationMail reads the store logo from the tenant connection.
        Schema::connection('tenant')->create('logos', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->string('logo_url')->nullable();
            $table->timestamps();
        });

        // An existing store with its own hash.
        DB::connection('central')->table('stores')->insert([
            'id' => 1, 'name' => 'Existing', 'user_id' => 999, 'store_hash' => self::EXISTING_HASH,
            'legacy_store_id' => 1, 'tenant_database' => 'tenant_1', 'provisioning_status' => 'active',
        ]);

        // Provisioning stand-in: records the hash it was given and activates
        // the store the way the real service does.
        $test = $this;
        $this->app->instance(TenantProvisioningService::class, new class($test) extends TenantProvisioningService {
            public function __construct(private $test) {}

            public function provisionDatabase(int $registryStoreId): object
            {
                return $this->test->provision($registryStoreId);
            }
        });

        Mail::fake();
    }

    protected function tearDown(): void
    {
        Str::createRandomStringsNormally();
        parent::tearDown();
    }

    public function provision(int $registryStoreId): object
    {
        $central = DB::connection('central');
        $store = $central->table('stores')->where('id', $registryStoreId)->first();
        $this->provisionedHashes[$registryStoreId] = $store->store_hash;
        $this->provisionCalls++;

        if ($this->duringProvisioning) {
            $during = $this->duringProvisioning;
            $this->duringProvisioning = null;
            $during();
        }

        if ($this->failProvisioning) {
            throw new RuntimeException('Tenant provisioning failed.');
        }

        $central->table('stores')->where('id', $registryStoreId)->update([
            'tenant_database' => 'tenant_' . $registryStoreId, 'provisioning_status' => 'active',
        ]);

        return $central->table('stores')->where('id', $registryStoreId)->first();
    }

    private function register(array $overrides = [], array $headers = [])
    {
        return $this->postJson('/api/dashboard/user/register', $overrides + [
            'userRole' => 1,
            'firstName' => 'Sara',
            'lastName' => 'Khan',
            'email' => 'sara@example.com',
            'password' => 'Secret123',
            'storeName' => 'Sara Store',
            'base_url' => 'https://sara.example.com',
        ], $headers);
    }

    public function test_owner_registration_saves_a_generated_store_hash(): void
    {
        $response = $this->register()->assertStatus(201);

        $store = DB::connection('central')->table('stores')->where('name', 'Sara Store')->first();
        $this->assertNotNull($store);
        $this->assertMatchesRegularExpression(Store::HASH_PATTERN, $store->store_hash);
        $this->assertSame($store->store_hash, $response->json('store_hash'));
        $this->assertSame('active', $response->json('provisioning_status'));
        $this->assertNotNull($response->json('token'));

        // Provisioning received the store with this hash already saved.
        $this->assertSame([(int) $store->id => $store->store_hash], $this->provisionedHashes);

        // The existing store keeps its hash.
        $this->assertSame(self::EXISTING_HASH, DB::connection('central')->table('stores')->where('id', 1)->value('store_hash'));
    }

    public function test_a_new_owner_has_email_two_factor_enabled_by_default(): void
    {
        $this->register()->assertStatus(201);

        $owner = DB::connection('central')->table('users')->where('email', 'sara@example.com')->first();
        $this->assertSame(1, (int) $owner->two_factor_enabled);
        $this->assertSame('email', $owner->two_factor_type);
        $this->assertNull($owner->two_factor_secret);
    }

    public function test_the_hash_is_part_of_the_insert(): void
    {
        $inserts = [];
        DB::connection('central')->listen(function ($query) use (&$inserts) {
            if (str_starts_with(strtolower($query->sql), 'insert into "stores"')) {
                $inserts[] = $query->sql;
            }
        });

        $this->register()->assertStatus(201);

        $this->assertCount(1, $inserts);
        $this->assertStringContainsString('"store_hash"', $inserts[0]);
    }

    public function test_each_store_of_the_same_owner_gets_its_own_hash(): void
    {
        $this->register()->assertStatus(201);
        $this->register(['storeName' => 'Second Store'])->assertStatus(201)
            ->assertJsonPath('message', 'New store created successfully for existing owner');

        $hashes = DB::connection('central')->table('stores')->orderBy('id')->pluck('store_hash')->all();
        $this->assertCount(3, $hashes);
        $this->assertSame(self::EXISTING_HASH, $hashes[0]);
        $this->assertCount(3, array_unique($hashes));
        foreach ($hashes as $hash) {
            $this->assertMatchesRegularExpression(Store::HASH_PATTERN, $hash);
        }
    }

    public function test_a_hash_already_in_use_is_never_reused(): void
    {
        // The first random value is the existing store's hash: it is skipped.
        // (Exercised on the generator: the registration request draws other
        // random strings too.)
        Str::createRandomStringsUsingSequence(['abc123def456', 'zzz999yyy888']);
        $this->assertSame('store-zzz999yyy888', Store::generateUniqueHash());

        Str::createRandomStringsUsingSequence(['ABC123DEF456', 'qqq111www222']);
        $store = Store::create(['name' => 'Collision', 'user_id' => 1]);
        $this->assertSame('store-qqq111www222', $store->fresh()->store_hash);
    }

    public function test_generated_hashes_match_the_backfill_command_format(): void
    {
        // A row without a valid hash, repaired by the backfill command.
        DB::connection('central')->table('stores')->insert([
            'id' => 2, 'name' => 'Legacy', 'user_id' => 999, 'store_hash' => '',
            'legacy_store_id' => 2, 'provisioning_status' => 'active',
        ]);
        $this->artisan('stores:backfill-hashes')->assertSuccessful();
        $backfilled = DB::connection('central')->table('stores')->where('id', 2)->value('store_hash');

        $this->register()->assertStatus(201);
        $generated = DB::connection('central')->table('stores')->where('name', 'Sara Store')->value('store_hash');

        foreach ([$backfilled, $generated] as $hash) {
            $this->assertMatchesRegularExpression('/^store-[a-z0-9]{12}$/', $hash);
            $this->assertSame(18, strlen($hash));
        }
        $this->assertNotSame($backfilled, $generated);

        // Running the command again changes no valid hash.
        $before = DB::connection('central')->table('stores')->orderBy('id')->pluck('store_hash', 'id')->all();
        $this->artisan('stores:backfill-hashes')->assertSuccessful();
        $this->assertSame($before, DB::connection('central')->table('stores')->orderBy('id')->pluck('store_hash', 'id')->all());
    }

    public function test_a_valid_hash_set_by_the_caller_is_kept_and_an_invalid_one_replaced(): void
    {
        $kept = Store::create(['name' => 'A', 'user_id' => 1, 'store_hash' => 'store-aaaaaaaaaaaa']);
        $replaced = Store::create(['name' => 'B', 'user_id' => 1, 'store_hash' => 'not-a-hash']);

        $this->assertSame('store-aaaaaaaaaaaa', $kept->fresh()->store_hash);
        $this->assertMatchesRegularExpression(Store::HASH_PATTERN, $replaced->fresh()->store_hash);
    }

    public function test_a_failed_registration_leaves_no_store_user_or_permissions(): void
    {
        $this->failProvisioning = true;

        $this->register()->assertStatus(500)
            ->assertJsonPath('message', 'Something went wrong during registration.');

        $central = DB::connection('central');
        $this->assertSame(1, $central->table('stores')->count());
        $this->assertSame(self::EXISTING_HASH, $central->table('stores')->value('store_hash'));
        $this->assertSame(0, $central->table('users')->count());
        $this->assertSame(0, $central->table('store_user')->count());
        $this->assertSame(0, $central->table('user_permissions')->count());
        // Provisioning was reached with the new store's hash.
        $this->assertCount(1, $this->provisionedHashes);
        $this->assertMatchesRegularExpression(Store::HASH_PATTERN, array_values($this->provisionedHashes)[0]);
    }

    // ------------------------------------------- "Thanks for registering" email

    public function test_a_new_store_sends_one_registration_email_to_its_owner(): void
    {
        config(['mail.admin_notification_address' => null]);

        $this->register()->assertStatus(201);

        Mail::assertSent(UserRegistrationMail::class, 1);
        Mail::assertSent(UserRegistrationMail::class, function (UserRegistrationMail $mail) {
            $store = DB::connection('central')->table('stores')->where('name', 'Sara Store')->first();

            return $mail->hasTo('sara@example.com')
                && (int) $mail->store->id === (int) $store->id
                && $mail->user->email === 'sara@example.com';
        });
    }

    public function test_the_admin_copy_is_not_a_second_email_to_the_owner(): void
    {
        // The owner registers with the admin notification address.
        config(['mail.admin_notification_address' => ' Sara@Example.com ']);

        $this->register()->assertStatus(201);

        Mail::assertSent(UserRegistrationMail::class, 1);
        Mail::assertSent(UserRegistrationMail::class, fn (UserRegistrationMail $mail) => $mail->hasTo('sara@example.com'));
    }

    public function test_a_different_admin_address_still_gets_its_copy(): void
    {
        config(['mail.admin_notification_address' => 'admin@example.com']);

        $this->register()->assertStatus(201);

        Mail::assertSent(UserRegistrationMail::class, 2);
        Mail::assertSent(UserRegistrationMail::class, fn (UserRegistrationMail $mail) => $mail->hasTo('sara@example.com') && !$mail->hasTo('admin@example.com'));
        Mail::assertSent(UserRegistrationMail::class, fn (UserRegistrationMail $mail) => $mail->hasTo('admin@example.com') && !$mail->hasTo('sara@example.com'));
    }

    public function test_a_failed_registration_sends_no_registration_email(): void
    {
        config(['mail.admin_notification_address' => 'admin@example.com']);
        $this->failProvisioning = true;

        $this->register()->assertStatus(500);

        Mail::assertNothingSent();
        Mail::assertNothingQueued();
    }

    public function test_each_new_store_of_an_owner_sends_its_own_single_email(): void
    {
        config(['mail.admin_notification_address' => null]);

        $this->register()->assertStatus(201);
        $this->register(['storeName' => 'Second Store'])->assertStatus(201);

        // One per successful registration; nothing is queued for a retry.
        Mail::assertSent(UserRegistrationMail::class, 2);
        Mail::assertNothingQueued();
    }

    // ------------------------------------------------ idempotent registration

    private function storeCount(): int
    {
        // Stores created by registration (the existing store is ID 1).
        return DB::connection('central')->table('stores')->where('id', '>', 1)->count();
    }

    private function attempt(string $key): ?object
    {
        return DB::connection('central')->table('owner_registration_attempts')->where('idempotency_key', $key)->first();
    }

    public function test_the_same_key_twice_creates_one_store_and_replays_the_result(): void
    {
        $key = ['Idempotency-Key' => 'reg-0d6f6b0e-7a41-4a8e'];

        $first = $this->register([], $key)->assertStatus(201);
        $second = $this->register([], $key)->assertStatus(201)->assertHeader('Idempotent-Replayed', 'true');

        // One user, store, provisioning and email.
        $this->assertSame(1, $this->storeCount());
        $this->assertSame(1, DB::connection('central')->table('users')->count());
        $this->assertSame(1, $this->provisionCalls);
        Mail::assertSent(UserRegistrationMail::class, 1);

        // The original result, same keys and order, with a new working token.
        $this->assertSame(array_keys($first->json()), array_keys($second->json()));
        foreach (['message', 'store_hash', 'provisioning_status', 'store', 'user', 'permissions', 'isOwner'] as $field) {
            $this->assertSame($first->json($field), $second->json($field), $field);
        }
        $this->assertSame('Store owner registered successfully', $second->json('message'));
        $this->assertNotSame($first->json('token'), $second->json('token'));
        $this->assertNotEmpty($second->json('token'));

        // The saved result never holds a token; it records the operational store ID.
        $attempt = $this->attempt('reg-0d6f6b0e-7a41-4a8e');
        $this->assertSame('completed', $attempt->status);
        $this->assertStringNotContainsString('token', (string) $attempt->response_body);
        $store = DB::connection('central')->table('stores')->where('id', '>', 1)->first();
        $this->assertSame((int) $store->legacy_store_id, (int) $attempt->legacy_store_id);
    }

    public function test_a_replay_requires_the_original_password_and_creates_nothing(): void
    {
        $key = ['Idempotency-Key' => 'reg-password-check-1'];
        $this->register([], $key)->assertStatus(201);

        $this->register(['password' => 'Wrong-pass'], $key)->assertStatus(401);

        $this->assertSame(1, $this->storeCount());
        $this->assertSame(1, $this->provisionCalls);
        $this->assertSame(1, DB::connection('central')->table('personal_access_tokens')->count());
        Mail::assertSent(UserRegistrationMail::class, 1);
    }

    public function test_a_retry_while_the_first_request_is_processing_starts_nothing(): void
    {
        $key = ['Idempotency-Key' => 'reg-inflight-0001'];
        $retry = null;
        // The retry arrives while the first request is provisioning.
        $this->duringProvisioning = function () use (&$retry, $key) {
            $retry = $this->register([], $key);
        };

        $this->register([], $key)->assertStatus(201);

        $retry->assertStatus(409)->assertHeader('Retry-After', '5')
            ->assertJsonPath('status', false);
        $this->assertSame(1, $this->storeCount());
        $this->assertSame(1, $this->provisionCalls);
        Mail::assertSent(UserRegistrationMail::class, 1);

        // Once finished, the retry gets the result.
        $this->register([], $key)->assertStatus(201)->assertHeader('Idempotent-Replayed', 'true');
        $this->assertSame(1, $this->storeCount());
    }

    public function test_simultaneous_requests_with_one_key_run_one_registration(): void
    {
        // The other request inserted the attempt row first (it holds the
        // unique key) and is still running.
        $fingerprint = \App\Services\OwnerRegistrationAttempts::fingerprint([
            'email' => 'sara@example.com', 'userRole' => 1, 'storeName' => 'Sara Store', 'base_url' => 'https://sara.example.com',
        ]);
        DB::connection('central')->table('owner_registration_attempts')->insert([
            'idempotency_key' => 'reg-race-00000001', 'request_fingerprint' => $fingerprint,
            'status' => 'processing', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->register([], ['Idempotency-Key' => 'reg-race-00000001'])->assertStatus(409);

        $this->assertSame(0, $this->storeCount());
        $this->assertSame(0, DB::connection('central')->table('users')->count());
        $this->assertSame(0, $this->provisionCalls);
        Mail::assertNothingSent();
        $this->assertSame(1, DB::connection('central')->table('owner_registration_attempts')->count());

        // An attempt abandoned long ago (the request died) can run again.
        DB::connection('central')->table('owner_registration_attempts')->update(['updated_at' => now()->subHour()]);
        $this->register([], ['Idempotency-Key' => 'reg-race-00000001'])->assertStatus(201);
        $this->assertSame(1, $this->storeCount());
    }

    public function test_a_failed_registration_can_be_retried_with_the_same_key(): void
    {
        $key = ['Idempotency-Key' => 'reg-retry-after-failure'];
        $this->failProvisioning = true;
        $this->register([], $key)->assertStatus(500);

        $this->assertSame('failed', $this->attempt('reg-retry-after-failure')->status);
        $this->assertSame(0, $this->storeCount());
        Mail::assertNothingSent();

        $this->failProvisioning = false;
        $this->register([], $key)->assertStatus(201)->assertHeaderMissing('Idempotent-Replayed');

        $this->assertSame('completed', $this->attempt('reg-retry-after-failure')->status);
        $this->assertSame(1, $this->storeCount());
        $this->assertSame(2, $this->provisionCalls);
        Mail::assertSent(UserRegistrationMail::class, 1);
    }

    public function test_separate_attempts_by_the_same_owner_each_create_a_store(): void
    {
        $this->register([], ['Idempotency-Key' => 'reg-owner-first-store'])->assertStatus(201);
        $this->register(['storeName' => 'Second Store'], ['Idempotency-Key' => 'reg-owner-second-store'])->assertStatus(201)
            ->assertJsonPath('message', 'New store created successfully for existing owner');

        $this->assertSame(2, $this->storeCount());
        $this->assertSame(2, $this->provisionCalls);
        Mail::assertSent(UserRegistrationMail::class, 2);
    }

    public function test_different_keys_register_different_owners(): void
    {
        $this->register([], ['Idempotency-Key' => 'reg-owner-a-0001'])->assertStatus(201);
        // Body key (idempotencyKey) works like the header.
        $this->register(['email' => 'omar@example.com', 'storeName' => 'Omar Store', 'idempotencyKey' => 'reg-owner-b-0001'])->assertStatus(201);

        $this->assertSame(2, $this->storeCount());
        $this->assertSame(2, DB::connection('central')->table('users')->count());
        $this->assertSame(['completed', 'completed'], DB::connection('central')->table('owner_registration_attempts')->orderBy('id')->pluck('status')->all());
        Mail::assertSent(UserRegistrationMail::class, 2);
    }

    public function test_a_key_reused_for_another_registration_is_refused(): void
    {
        $this->register([], ['Idempotency-Key' => 'reg-reused-key-01'])->assertStatus(201);

        $this->register(['storeName' => 'Other Store'], ['Idempotency-Key' => 'reg-reused-key-01'])->assertStatus(422)
            ->assertJsonPath('message', 'This idempotency key was already used for a different registration.');
        $this->register([], ['Idempotency-Key' => 'bad key!'])->assertStatus(422)
            ->assertJsonValidationErrors(['idempotencyKey']);

        $this->assertSame(1, $this->storeCount());
        $this->assertSame(1, $this->provisionCalls);
        Mail::assertSent(UserRegistrationMail::class, 1);
    }

    public function test_without_a_key_registration_works_as_before(): void
    {
        $this->register()->assertStatus(201)->assertHeaderMissing('Idempotent-Replayed');

        $this->assertSame(1, $this->storeCount());
        $this->assertSame(0, DB::connection('central')->table('owner_registration_attempts')->count());
    }
}
