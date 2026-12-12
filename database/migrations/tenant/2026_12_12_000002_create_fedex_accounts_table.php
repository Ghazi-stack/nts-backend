<?php

use App\Services\FedEx\FedexAccountMigrator;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Tenant: one global FedEx account per store (store_id = stores.legacy_store_id).
 *
 * Every zone's FedEx method quotes with this account; each zone keeps its own
 * settings in fedex_configurations. The zones' credential columns become
 * nullable. Existing per-zone credentials are removed (not carried over) and
 * each store gets a disconnected account to configure from the dashboard
 * (FedexAccountMigrator). Idempotent; zone settings and is_active are kept,
 * and an account the merchant configured is never changed.
 */
return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        $schema = Schema::connection('tenant');

        if (!$schema->hasTable('fedex_accounts')) {
            $schema->create('fedex_accounts', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('store_id')->unique();
                $table->string('client_id')->nullable();
                $table->text('client_secret')->nullable();
                $table->string('account_number')->nullable();
                $table->string('api_base_url')->default('https://apis-sandbox.fedex.com');
                $table->string('ws_key')->nullable();
                $table->text('ws_password')->nullable();
                $table->string('meter_number')->nullable();
                $table->boolean('is_connected')->default(false);
                $table->timestamp('connected_at')->nullable();
                $table->timestamp('disconnected_at')->nullable();
                // FedEx methods enabled at the last global disconnect, and the
                // account they belong to. Internal; never returned by the API.
                $table->json('activation_snapshot')->nullable();
                $table->char('snapshot_fingerprint', 64)->nullable();
                $table->timestamps();
            });
        }

        if ($schema->hasTable('fedex_configurations')) {
            $schema->table('fedex_configurations', function (Blueprint $table) {
                $table->string('client_id')->nullable()->change();
                $table->text('client_secret')->nullable()->change();
                $table->string('account_number')->nullable()->change();
            });
        }

        $result = app(FedexAccountMigrator::class)->migrate();
        if ($result['accountsCreated'] > 0 || $result['zoneCredentialsCleared'] > 0) {
            Log::info('FedEx account migration', $result + ['database' => \Illuminate\Support\Facades\DB::connection('tenant')->getDatabaseName()]);
        }
    }

    public function down(): void
    {
        // The removed zone credentials are not restored; FedEx stays
        // unconnected until credentials are saved again.
        Schema::connection('tenant')->dropIfExists('fedex_accounts');
    }
};
