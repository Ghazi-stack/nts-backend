<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'central';

    public function up(): void
    {
        $schema = Schema::connection('central');

        if (!$schema->hasTable('stores')) {
            $schema->create('stores', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('legacy_store_id')->nullable()->unique();
                $table->unsignedBigInteger('user_id')->nullable()->index();
                $table->string('store_hash', 18)->nullable()->unique();
                $table->string('name')->nullable();
                $table->string('base_url')->nullable();
                $table->string('tenant_database', 64)->nullable()->unique();
                $table->string('provisioning_status', 30)->default('pending');
                $table->string('db_host')->nullable();
                $table->unsignedSmallInteger('db_port')->default(3306);
                $table->string('db_username', 128)->nullable();
                $table->text('db_password_encrypted')->nullable();
                $table->json('store_address')->nullable();
                $table->text('store_address_full')->nullable();
                $table->string('address_type')->nullable();
                $table->string('email')->nullable();
                $table->string('phone', 50)->nullable();
                $table->string('stripe_account_id', 255)->nullable()->unique();
                $table->boolean('stripe_livemode')->nullable();
                $table->timestamp('stripe_connected_at')->nullable();
                $table->timestamps();
            });

            return;
        }

        // Older central registries are left intact; add only missing nullable
        // registry fields, without imposing new unique constraints on data.
        $columns = [
            'legacy_store_id' => fn (Blueprint $table) => $table->unsignedBigInteger('legacy_store_id')->nullable(),
            'user_id' => fn (Blueprint $table) => $table->unsignedBigInteger('user_id')->nullable(),
            'store_hash' => fn (Blueprint $table) => $table->string('store_hash', 18)->nullable(),
            'name' => fn (Blueprint $table) => $table->string('name')->nullable(),
            'base_url' => fn (Blueprint $table) => $table->string('base_url')->nullable(),
            'tenant_database' => fn (Blueprint $table) => $table->string('tenant_database', 64)->nullable(),
            'provisioning_status' => fn (Blueprint $table) => $table->string('provisioning_status', 30)->default('pending'),
            'db_host' => fn (Blueprint $table) => $table->string('db_host')->nullable(),
            'db_port' => fn (Blueprint $table) => $table->unsignedSmallInteger('db_port')->default(3306),
            'db_username' => fn (Blueprint $table) => $table->string('db_username', 128)->nullable(),
            'db_password_encrypted' => fn (Blueprint $table) => $table->text('db_password_encrypted')->nullable(),
            'store_address' => fn (Blueprint $table) => $table->json('store_address')->nullable(),
            'store_address_full' => fn (Blueprint $table) => $table->text('store_address_full')->nullable(),
            'address_type' => fn (Blueprint $table) => $table->string('address_type')->nullable(),
            'email' => fn (Blueprint $table) => $table->string('email')->nullable(),
            'phone' => fn (Blueprint $table) => $table->string('phone', 50)->nullable(),
            'stripe_account_id' => fn (Blueprint $table) => $table->string('stripe_account_id', 255)->nullable(),
            'stripe_livemode' => fn (Blueprint $table) => $table->boolean('stripe_livemode')->nullable(),
            'stripe_connected_at' => fn (Blueprint $table) => $table->timestamp('stripe_connected_at')->nullable(),
        ];

        foreach ($columns as $name => $addColumn) {
            if (!$schema->hasColumn('stores', $name)) {
                $schema->table('stores', fn (Blueprint $table) => $addColumn($table));
            }
        }
    }

    public function down(): void
    {
        // Registry schema and data predate this compatibility guard; preserve both.
    }
};
