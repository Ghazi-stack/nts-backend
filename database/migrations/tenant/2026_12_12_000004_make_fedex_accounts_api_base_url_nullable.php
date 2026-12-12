<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tenant: disconnecting the store's FedEx account clears all of its
 * credentials, including the API base URL, so fedex_accounts.api_base_url
 * must accept NULL (the default URL is used when it is empty). Idempotent.
 */
return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        $schema = Schema::connection('tenant');

        if ($schema->hasTable('fedex_accounts') && $schema->hasColumn('fedex_accounts', 'api_base_url')) {
            $schema->table('fedex_accounts', function (Blueprint $table) {
                $table->string('api_base_url')->nullable()->default(null)->change();
            });
        }
    }

    public function down(): void
    {
        // Kept nullable: rows may hold NULL after a disconnect.
    }
};
