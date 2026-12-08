<?php

namespace Tests\Feature;

use App\Services\TenantDatabaseManager;
use App\Services\TenantMigrationRunner;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

/**
 * app:migrate-all-tenants removes the untouched default rows of payment
 * methods excluded from the defaults (config payment_methods.excludedDefaults,
 * e.g. PayPal) from every tenant, with the rules of
 * tenants:prune-excluded-payment-methods. Central registry is an in-memory
 * sqlite database; each tenant is its own sqlite file, opened through a
 * mocked TenantDatabaseManager exactly like a real tenant switch.
 */
class MigrateAllTenantsPaymentMethodsTest extends TestCase
{
    /** @var string[] tenant sqlite files */
    private array $files = [];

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
            $table->string('name')->nullable();
            $table->string('store_hash')->nullable();
            $table->unsignedBigInteger('legacy_store_id')->nullable();
            $table->string('tenant_database')->nullable();
            $table->string('provisioning_status', 30)->nullable();
        });

        $manager = Mockery::mock(TenantDatabaseManager::class);
        $manager->shouldReceive('connectForStore')->andReturnUsing(function (object $store) {
            config(['database.connections.tenant.database' => $store->tenant_database]);
            DB::purge('tenant');
        });
        $manager->shouldReceive('disconnect')->andReturnUsing(function () {
            DB::purge('tenant');
            config(['database.connections.tenant.database' => ':memory:']);
        });
        $this->app->instance(TenantDatabaseManager::class, $manager);

        $runner = Mockery::mock(TenantMigrationRunner::class);
        $runner->shouldReceive('migrateCurrentTenant')->andReturn(0);
        $this->app->instance(TenantMigrationRunner::class, $runner);
    }

    protected function tearDown(): void
    {
        DB::purge('tenant');
        foreach ($this->files as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    /** A tenant database seeded with the store's default methods, plus $paypal rows. */
    private function tenant(int $storeId, array $paypal): string
    {
        $file = tempnam(sys_get_temp_dir(), 'nts_tenant_');
        $this->files[] = $file;
        $this->onTenant($file, function () use ($storeId, $paypal) {
            Schema::connection('tenant')->create('store_payment_methods', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('store_id');
                $table->string('method_code', 50);
                $table->string('category', 30);
                $table->string('display_name');
                $table->boolean('is_enabled')->default(false);
                $table->boolean('is_configured')->default(false);
                $table->json('available_countries')->nullable();
                $table->json('available_currencies')->nullable();
                $table->json('configuration')->nullable();
                $table->longText('credentials')->nullable();
                $table->timestamps();
                $table->unique(['store_id', 'method_code']);
            });
            (new \Database\Seeders\PaymentMethodsSeeder())->run($storeId);
            if ($paypal !== []) {
                DB::connection('tenant')->table('store_payment_methods')->insert($paypal + [
                    'store_id' => $storeId, 'method_code' => 'paypal', 'category' => 'online', 'display_name' => 'PayPal',
                    'is_enabled' => false, 'is_configured' => false, 'available_currencies' => json_encode(['*']),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        });

        return $file;
    }

    private function onTenant(string $file, callable $callback): mixed
    {
        config(['database.connections.tenant.database' => $file]);
        DB::purge('tenant');
        try {
            return $callback();
        } finally {
            DB::purge('tenant');
            config(['database.connections.tenant.database' => ':memory:']);
        }
    }

    private function methods(string $file): array
    {
        return $this->onTenant($file, fn () => DB::connection('tenant')->table('store_payment_methods')
            ->orderBy('method_code')->get(['method_code', 'is_enabled', 'configuration'])
            ->map(fn ($row) => (array) $row)->all());
    }

    private function store(int $id, int $legacyStoreId, string $file): void
    {
        DB::connection('central')->table('stores')->insert([
            'id' => $id, 'name' => "Store {$id}", 'store_hash' => "store-{$id}",
            'legacy_store_id' => $legacyStoreId, 'tenant_database' => $file, 'provisioning_status' => 'active',
        ]);
    }

    public function test_migrating_tenants_removes_untouched_default_paypal_and_keeps_merchant_paypal(): void
    {
        $untouched = $this->tenant(41, ['configuration' => null]);
        $customized = $this->tenant(42, ['is_enabled' => true, 'is_configured' => true, 'configuration' => json_encode(['client_id' => 'merchant-id'])]);
        $withoutPaypal = $this->tenant(43, []);
        $this->store(1, 41, $untouched);
        $this->store(2, 42, $customized);
        $this->store(3, 43, $withoutPaypal);
        $before = [$this->methods($customized), $this->methods($withoutPaypal)];

        $this->artisan('app:migrate-all-tenants')
            ->expectsOutputToContain('Excluded default payment methods removed for store ID 1: 1.')
            ->expectsOutputToContain('Merchant-configured excluded payment methods kept for store ID 2: 1.')
            ->assertExitCode(0);

        // Store 1: PayPal gone, the other defaults kept.
        $codes = array_column($this->methods($untouched), 'method_code');
        $this->assertNotContains('paypal', $codes);
        $this->assertCount(8, $codes);
        // Store 2: the merchant's PayPal and everything else unchanged; store 3 untouched.
        $this->assertSame($before, [$this->methods($customized), $this->methods($withoutPaypal)]);

        // Repeatable: nothing more is removed, nothing is re-created.
        $this->artisan('app:migrate-all-tenants')
            ->doesntExpectOutputToContain('Excluded default payment methods removed')
            ->assertExitCode(0);
        $this->assertSame($codes, array_column($this->methods($untouched), 'method_code'));
        $this->assertSame($before[0], $this->methods($customized));
    }

    public function test_only_the_requested_tenant_is_cleaned(): void
    {
        $first = $this->tenant(51, ['configuration' => null]);
        $second = $this->tenant(52, ['configuration' => null]);
        $this->store(1, 51, $first);
        $this->store(2, 52, $second);

        $this->artisan('app:migrate-all-tenants', ['--tenant' => 2])->assertExitCode(0);

        $this->assertContains('paypal', array_column($this->methods($first), 'method_code'));
        $this->assertNotContains('paypal', array_column($this->methods($second), 'method_code'));
    }

    public function test_nothing_is_removed_when_no_method_is_excluded(): void
    {
        // PayPal re-included in the defaults: the seeder creates it again.
        config(['payment_methods.excludedDefaults' => []]);
        $file = $this->tenant(61, []);
        $this->store(1, 61, $file);

        $this->artisan('app:migrate-all-tenants')->assertExitCode(0);

        $this->assertContains('paypal', array_column($this->methods($file), 'method_code'));
    }
}
