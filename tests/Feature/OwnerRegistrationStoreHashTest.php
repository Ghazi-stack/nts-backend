<?php

namespace Tests\Feature;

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

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.connections.central' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.connections.tenant'  => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.default' => 'central',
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

        if ($this->failProvisioning) {
            throw new RuntimeException('Tenant provisioning failed.');
        }

        $central->table('stores')->where('id', $registryStoreId)->update([
            'tenant_database' => 'tenant_' . $registryStoreId, 'provisioning_status' => 'active',
        ]);

        return $central->table('stores')->where('id', $registryStoreId)->first();
    }

    private function register(array $overrides = [])
    {
        return $this->postJson('/api/dashboard/user/register', $overrides + [
            'userRole' => 1,
            'firstName' => 'Sara',
            'lastName' => 'Khan',
            'email' => 'sara@example.com',
            'password' => 'Secret123',
            'storeName' => 'Sara Store',
            'base_url' => 'https://sara.example.com',
        ]);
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
}
