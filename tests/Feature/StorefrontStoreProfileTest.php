<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use App\Models\CentralUser;
use Tests\TestCase;

class StorefrontStoreProfileTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.connections.central' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.connections.tenant' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        ]);
        DB::purge('central');
        DB::purge('tenant');

        Schema::connection('central')->create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->string('password')->nullable();
            $table->unsignedBigInteger('userRole')->nullable();
        });
        Schema::connection('central')->create('stores', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('legacy_store_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('store_hash')->nullable()->unique();
            $table->string('provisioning_status')->default('active');
            $table->string('name')->nullable();
            $table->json('store_address')->nullable();
            $table->text('store_address_full')->nullable();
            $table->string('address_type')->nullable();
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->text('db_password_encrypted')->nullable();
            $table->string('tenant_database')->nullable();
        });
        Schema::connection('central')->create('store_user', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('user_id');
        });
        Schema::connection('central')->create('permissions', function (Blueprint $table) {
            $table->id();
            $table->string('name');
        });
        Schema::connection('central')->create('user_permissions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('permission_id');
            $table->unsignedBigInteger('store_id');
        });
    }

    protected function tearDown(): void
    {
        DB::purge('tenant');
        DB::purge('central');
        parent::tearDown();
    }

    public function test_returns_only_camel_case_profile_fields_from_central_store(): void
    {
        $this->insertStore('store-aaaaaaaaaaaa', 81, 'Central Shop');

        // The tenant connection intentionally has no stores table or tenant data.
        $response = $this->getJson('/api/web/store/profile', [
            'X-Store-Hash' => 'store-aaaaaaaaaaaa',
        ]);

        $response->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonPath('data.name', 'Central Shop')
            ->assertJsonPath('data.storeAddress.line1', '12 Central Street')
            ->assertJsonPath('data.storeAddressFull', '12 Central Street, Central City')
            ->assertJsonPath('data.addressType', 'business')
            ->assertJsonPath('data.email', 'shop@example.test')
            ->assertJsonPath('data.phone', '+1234567890')
            ->assertExactJsonStructure([
                'status',
                'message',
                'data' => ['name', 'storeAddress', 'storeAddressFull', 'addressType', 'email', 'phone'],
            ]);

        $data = $response->json('data');
        $this->assertArrayNotHasKey('store_address', $data);
        $this->assertArrayNotHasKey('store_address_full', $data);
        $this->assertArrayNotHasKey('address_type', $data);
        $this->assertArrayNotHasKey('store_hash', $data);
        $this->assertArrayNotHasKey('legacy_store_id', $data);
        $this->assertArrayNotHasKey('tenant_database', $data);
        $this->assertArrayNotHasKey('db_password_encrypted', $data);
    }

    public function test_each_store_hash_returns_only_its_resolved_store_profile(): void
    {
        $this->insertStore('store-aaaaaaaaaaaa', 81, 'First Store');
        $this->insertStore('store-bbbbbbbbbbbb', 82, 'Second Store');

        $this->getJson('/api/web/store/profile', ['X-Store-Hash' => 'store-aaaaaaaaaaaa'])
            ->assertOk()->assertJsonPath('data.name', 'First Store');
        $this->getJson('/api/web/store/profile', ['X-Store-Hash' => 'store-bbbbbbbbbbbb'])
            ->assertOk()->assertJsonPath('data.name', 'Second Store');
    }

    public function test_null_profile_fields_are_returned_as_null(): void
    {
        $this->insertStore('store-aaaaaaaaaaaa', 81, 'Nullable Store', [
            'store_address' => null,
            'store_address_full' => null,
            'address_type' => null,
            'email' => null,
            'phone' => null,
        ]);

        $response = $this->getJson('/api/web/store/profile', [
            'X-Store-Hash' => 'store-aaaaaaaaaaaa',
        ]);

        $response->assertOk()
            ->assertJsonPath('data.storeAddress', null)
            ->assertJsonPath('data.storeAddressFull', null)
            ->assertJsonPath('data.addressType', null)
            ->assertJsonPath('data.email', null)
            ->assertJsonPath('data.phone', null);
    }

    public function test_post_updates_central_profile_with_camel_case_mapping_and_get_returns_it(): void
    {
        $this->insertUser(1);
        $this->insertStore('store-aaaaaaaaaaaa', 81, 'Old Name', ['user_id' => 1]);
        $this->authenticateAs(1);
        $payload = [
            'name' => 'Updated Store',
            'storeAddress' => '123 Main Street',
            'storeAddressFull' => '123 Main Street, Anytown',
            'addressType' => 'business',
            'email' => 'updated@example.test',
            'phone' => '+12025550100',
        ];

        $response = $this->postJson('/api/dashboard/store/profile', $payload, [
            'X-Store-Hash' => 'store-aaaaaaaaaaaa',
        ]);

        $response->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonPath('message', 'Store profile updated successfully.')
            ->assertJsonPath('data.name', 'Updated Store')
            ->assertJsonPath('data.storeAddress', '123 Main Street')
            ->assertJsonPath('data.storeAddressFull', '123 Main Street, Anytown')
            ->assertJsonPath('data.addressType', 'business')
            ->assertJsonPath('data.email', 'updated@example.test')
            ->assertJsonPath('data.phone', '+12025550100');

        $stored = DB::connection('central')->table('stores')
            ->where('store_hash', 'store-aaaaaaaaaaaa')->first();
        $this->assertSame('Updated Store', $stored->name);
        $this->assertSame('123 Main Street', json_decode($stored->store_address, true));
        $this->assertSame('123 Main Street, Anytown', $stored->store_address_full);
        $this->assertSame('business', $stored->address_type);
        $this->assertSame('updated@example.test', $stored->email);
        $this->assertSame('+12025550100', $stored->phone);

        $this->getJson('/api/web/store/profile', [
            'X-Store-Hash' => 'store-aaaaaaaaaaaa',
        ])->assertOk()->assertJsonPath('data.name', 'Updated Store')
            ->assertJsonPath('data.storeAddressFull', '123 Main Street, Anytown');
    }

    public function test_multiline_address_round_trips_exactly_with_lf_and_crlf_line_endings(): void
    {
        $this->insertUser(1);
        $this->insertStore('store-aaaaaaaaaaaa', 81, 'Address Store', ['user_id' => 1]);
        $this->authenticateAs(1);
        $lfAddress = "MAILING ADDRESS: 1032 E BRANDON BLVD\nSuite 1124 BRANDON, FL 33511\n\nCALIFORNIA ADDRESS: 440 N Barranca Ave\nCovina, CA 91723";
        $addresses = [$lfAddress, str_replace("\n", "\r\n", $lfAddress)];

        foreach ($addresses as $address) {
            $response = $this->postJson('/api/dashboard/store/profile', [
                'storeAddressFull' => $address,
            ], ['X-Store-Hash' => 'store-aaaaaaaaaaaa'])->assertOk();

            $stored = DB::connection('central')->table('stores')
                ->where('store_hash', 'store-aaaaaaaaaaaa')->first();

            $this->assertSame($address, $stored->store_address_full);
            $this->assertSame($address, $response->json('data.storeAddressFull'));
            $this->getJson('/api/web/store/profile', [
                'X-Store-Hash' => 'store-aaaaaaaaaaaa',
            ])->assertOk()->assertJsonPath('data.storeAddressFull', $address);
            $this->assertSame('Address Store', $stored->name);
            $this->assertSame('shop@example.test', $stored->email);
            $this->assertSame('+1234567890', $stored->phone);
        }
    }

    public function test_post_can_only_update_the_store_resolved_by_header(): void
    {
        $this->insertUser(1);
        $this->insertUser(2);
        $this->insertStore('store-aaaaaaaaaaaa', 81, 'First Store', ['user_id' => 1]);
        $this->insertStore('store-bbbbbbbbbbbb', 82, 'Second Store', ['user_id' => 2]);
        $this->authenticateAs(1);

        $this->postJson('/api/dashboard/store/profile', [
            'name' => 'Updated First Store',
            'storeId' => 2,
            'legacyStoreId' => 82,
            'storeHash' => 'store-bbbbbbbbbbbb',
        ], ['X-Store-Hash' => 'store-aaaaaaaaaaaa'])->assertOk();

        $this->assertSame('Updated First Store', DB::connection('central')->table('stores')->where('store_hash', 'store-aaaaaaaaaaaa')->value('name'));
        $this->assertSame('Second Store', DB::connection('central')->table('stores')->where('store_hash', 'store-bbbbbbbbbbbb')->value('name'));

        $this->postJson('/api/dashboard/store/profile', ['name' => 'Attempted Cross-Store Update'], [
            'X-Store-Hash' => 'store-bbbbbbbbbbbb',
        ])->assertForbidden();
        $this->assertSame('Second Store', DB::connection('central')->table('stores')->where('store_hash', 'store-bbbbbbbbbbbb')->value('name'));
    }

    public function test_authorized_store_member_can_update_profile_without_tenant_database(): void
    {
        $this->insertUser(1);
        $this->insertUser(3);
        $this->insertStore('store-aaaaaaaaaaaa', 81, 'Member Store', ['user_id' => 1]);
        $registryStoreId = DB::connection('central')->table('stores')->where('store_hash', 'store-aaaaaaaaaaaa')->value('id');
        DB::connection('central')->table('store_user')->insert(['store_id' => $registryStoreId, 'user_id' => 3]);
        DB::connection('central')->table('permissions')->insert(['id' => 9, 'name' => 'settings']);
        DB::connection('central')->table('user_permissions')->insert([
            'user_id' => 3,
            'permission_id' => 9,
            'store_id' => $registryStoreId,
        ]);
        $this->authenticateAs(3);

        $this->postJson('/api/dashboard/store/profile', ['name' => 'Member Updated Store'], [
            'X-Store-Hash' => 'store-aaaaaaaaaaaa',
        ])->assertOk()->assertJsonPath('data.name', 'Member Updated Store');
    }

    public function test_post_supports_nullable_fields_and_rejects_invalid_values(): void
    {
        $this->insertUser(1);
        $this->insertStore('store-aaaaaaaaaaaa', 81, 'Nullable Store', ['user_id' => 1]);
        $this->authenticateAs(1);

        $this->postJson('/api/dashboard/store/profile', [
            'storeAddress' => null,
            'storeAddressFull' => null,
            'addressType' => null,
            'email' => null,
            'phone' => null,
        ], ['X-Store-Hash' => 'store-aaaaaaaaaaaa'])->assertOk()
            ->assertJsonPath('data.storeAddress', null)
            ->assertJsonPath('data.storeAddressFull', null)
            ->assertJsonPath('data.addressType', null)
            ->assertJsonPath('data.email', null)
            ->assertJsonPath('data.phone', null);

        $this->postJson('/api/dashboard/store/profile', [
            'email' => 'not-an-email',
            'storeAddress' => ['line1' => 'not-a-string'],
            'phone' => str_repeat('1', 51),
        ], ['X-Store-Hash' => 'store-aaaaaaaaaaaa'])->assertUnprocessable()
            ->assertJsonValidationErrors(['email', 'storeAddress', 'phone']);
    }

    public function test_post_requires_a_valid_store_hash_and_preserves_unrelated_columns(): void
    {
        $this->insertUser(1);
        $this->authenticateAs(1);
        $this->postJson('/api/dashboard/store/profile', ['name' => 'No Header'])
            ->assertStatus(400)
            ->assertJsonPath('message', 'The store could not be identified.');
        $this->postJson('/api/dashboard/store/profile', ['name' => 'Bad Header'], [
            'X-Store-Hash' => 'invalid',
        ])->assertStatus(400)->assertJsonPath('message', 'The store could not be identified.');

        $this->insertStore('store-aaaaaaaaaaaa', 81, 'Before', ['user_id' => 1]);
        $before = DB::connection('central')->table('stores')->where('store_hash', 'store-aaaaaaaaaaaa')->first();
        $this->postJson('/api/dashboard/store/profile', ['name' => 'After'], [
            'X-Store-Hash' => 'store-aaaaaaaaaaaa',
        ])->assertOk();
        $after = DB::connection('central')->table('stores')->where('store_hash', 'store-aaaaaaaaaaaa')->first();

        $this->assertSame($before->legacy_store_id, $after->legacy_store_id);
        $this->assertSame($before->store_hash, $after->store_hash);
        $this->assertSame($before->provisioning_status, $after->provisioning_status);
        $this->assertSame($before->tenant_database, $after->tenant_database);
        $this->assertSame($before->db_password_encrypted, $after->db_password_encrypted);
    }

    public function test_dashboard_post_rejects_unauthenticated_requests(): void
    {
        $this->insertStore('store-aaaaaaaaaaaa', 81, 'Private Store');

        $this->postJson('/api/dashboard/store/profile', [
            'name' => 'Unauthorized Update',
        ], ['X-Store-Hash' => 'store-aaaaaaaaaaaa'])->assertUnauthorized();
        $this->assertSame('Private Store', DB::connection('central')->table('stores')->where('store_hash', 'store-aaaaaaaaaaaa')->value('name'));
    }

    public function test_missing_invalid_and_unknown_store_hashes_use_resolution_errors(): void
    {
        $this->getJson('/api/web/store/profile')
            ->assertStatus(400)
            ->assertJsonPath('message', 'The store could not be identified.');

        $this->getJson('/api/web/store/profile', ['X-Store-Hash' => 'not-a-store-hash'])
            ->assertStatus(400)
            ->assertJsonPath('message', 'The store could not be identified.');

        $this->getJson('/api/web/store/profile', ['X-Store-Hash' => 'store-cccccccccccc'])
            ->assertNotFound()
            ->assertJsonPath('message', 'Store not found.');
    }

    /** @param array<string, mixed> $overrides */
    private function insertStore(string $hash, int $legacyStoreId, string $name, array $overrides = []): void
    {
        DB::connection('central')->table('stores')->insert(array_merge([
            'legacy_store_id' => $legacyStoreId,
            'user_id' => null,
            'store_hash' => $hash,
            'provisioning_status' => 'active',
            'name' => $name,
            'store_address' => json_encode(['line1' => '12 Central Street']),
            'store_address_full' => '12 Central Street, Central City',
            'address_type' => 'business',
            'email' => 'shop@example.test',
            'phone' => '+1234567890',
            'db_password_encrypted' => 'must-not-be-exposed',
            'tenant_database' => 'must-not-be-exposed',
        ], $overrides));
    }

    private function insertUser(int $id, int $role = 1): void
    {
        DB::connection('central')->table('users')->insert([
            'id' => $id,
            'name' => "Dashboard User {$id}",
            'email' => "user{$id}@example.test",
            'password' => 'test-password',
            'userRole' => $role,
        ]);
    }

    private function authenticateAs(int $id): void
    {
        $this->actingAs(CentralUser::on('central')->findOrFail($id), 'sanctum');
    }
}
