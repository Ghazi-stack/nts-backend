<?php

namespace Tests\Feature;

use App\Services\TenantCredentialResolver;
use App\Services\TenantProvisioningService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * ECOMAPI-28 / ECOMAPI-29: operational commands must be usable by automation
 * and must report failure instead of silently succeeding. sqlite in-memory
 * central database; provisioning and tenant access are mocked.
 */
class TenantOperationsCommandsTest extends TestCase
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

        Schema::connection('central')->create('stores', function (Blueprint $table) {
            $table->id();
            $table->string('store_hash')->nullable();
            $table->unsignedBigInteger('legacy_store_id')->nullable();
            $table->string('tenant_database')->nullable();
            $table->string('provisioning_status', 30)->nullable();
        });
    }

    public function test_provision_with_confirm_runs_without_a_prompt_when_non_interactive(): void
    {
        DB::connection('central')->table('stores')->insert(['id' => 7, 'provisioning_status' => 'pending']);

        $provisioner = \Mockery::mock(TenantProvisioningService::class);
        $provisioner->shouldReceive('provisionDatabase')->once()->with(7)
            ->andReturn((object) ['id' => 7, 'tenant_database' => 'tenant_7', 'provisioning_status' => 'active']);
        $this->app->instance(TenantProvisioningService::class, $provisioner);

        $this->artisan('tenant:provision', ['store_id' => 7, '--confirm' => true, '--no-interaction' => true])
            ->assertExitCode(0);
    }

    public function test_declining_the_interactive_prompt_is_a_failure_and_changes_nothing(): void
    {
        DB::connection('central')->table('stores')->insert(['id' => 7, 'provisioning_status' => 'pending']);

        $provisioner = \Mockery::mock(TenantProvisioningService::class);
        $provisioner->shouldNotReceive('provisionDatabase');
        $this->app->instance(TenantProvisioningService::class, $provisioner);

        $this->artisan('tenant:provision', ['store_id' => 7, '--confirm' => true])
            ->expectsConfirmation('Provision registry store ID 7? This creates a database and MySQL user.', 'no')
            ->assertExitCode(1);
    }

    public function test_template_seeding_fails_without_active_stores(): void
    {
        $this->artisan('seed:transactional-emails')->assertExitCode(1);
    }

    public function test_template_seeding_uses_per_store_credentials_and_reports_failures(): void
    {
        DB::connection('central')->table('stores')->insert([
            ['id' => 1, 'store_hash' => 'hash-one', 'legacy_store_id' => 10, 'tenant_database' => 'db_one', 'provisioning_status' => 'active'],
            // No legacy store ID: must not fall back to the registry ID.
            ['id' => 2, 'store_hash' => 'hash-two', 'legacy_store_id' => null, 'tenant_database' => 'db_two', 'provisioning_status' => 'active'],
        ]);

        $opened = [];
        $resolver = \Mockery::mock(TenantCredentialResolver::class);
        $resolver->shouldReceive('runForStoreHash')->andReturnUsing(function (string $hash) use (&$opened) {
            $opened[] = $hash;
            throw new \RuntimeException('tenant unavailable in this test');
        });
        $this->app->instance(TenantCredentialResolver::class, $resolver);

        $this->artisan('seed:transactional-emails')->assertExitCode(1);

        // Only the store with a legacy ID is opened, through its own credentials.
        $this->assertSame(['hash-one'], $opened);
    }
}
