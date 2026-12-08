<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * BigCommerce user Status (Active / Inactive), per store.
 *
 * store_user is the central store membership, so the status belongs to one
 * store: a user can be inactive in one store and active in another.
 * Existing memberships stay active (default true).
 */
return new class extends Migration
{
    protected $connection = 'central';

    public function up(): void
    {
        $schema = Schema::connection($this->connection);

        if ($schema->hasTable('store_user') && !$schema->hasColumn('store_user', 'is_active')) {
            $schema->table('store_user', function (Blueprint $table) {
                $table->boolean('is_active')->default(true)->after('store_id');
            });
        }
    }

    public function down(): void
    {
        // Dropping the column only loses the Active / Inactive choice;
        // every user is then treated as active again.
        $schema = Schema::connection($this->connection);

        if ($schema->hasTable('store_user') && $schema->hasColumn('store_user', 'is_active')) {
            $schema->table('store_user', function (Blueprint $table) {
                $table->dropColumn('is_active');
            });
        }
    }
};
