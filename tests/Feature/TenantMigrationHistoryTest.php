<?php

namespace Tests\Feature;

use App\Services\TenantMigrationHistory;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class TenantMigrationHistoryTest extends TestCase
{
    public function test_legacy_migration_history_filename_extension_is_normalized_idempotently(): void
    {
        config([
            'database.connections.central' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.connections.tenant' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        ]);
        DB::purge('central');
        DB::purge('tenant');

        Schema::connection('tenant')->create('migrations', function (Blueprint $table) {
            $table->id();
            $table->string('migration');
            $table->unsignedInteger('batch');
        });
        Schema::connection('tenant')->create('tenant_migrations', function (Blueprint $table) {
            $table->id();
            $table->string('migration');
            $table->unsignedInteger('batch');
        });
        DB::connection('tenant')->table('migrations')->insert([
            'migration' => '2026_10_22_000002_create_currencies_table.php',
            'batch' => 4,
        ]);
        DB::connection('tenant')->table('tenant_migrations')->insert([
            'migration' => '2026_10_22_000001_create_currencies_table.php',
            'batch' => 3,
        ]);

        $history = app(TenantMigrationHistory::class);
        $history->prepare(DB::connection('tenant'));
        $history->prepare(DB::connection('tenant'));

        $this->assertSame(2, DB::connection('tenant')->table('tenant_migrations')->count());
        $this->assertSame(
            ['2026_10_22_000001_create_currencies_table', '2026_10_22_000002_create_currencies_table'],
            DB::connection('tenant')->table('tenant_migrations')->orderBy('migration')->pluck('migration')->all()
        );
        $this->assertSame(1, DB::connection('tenant')->table('migrations')->count(), 'Legacy source history remains intact.');
    }
}
