<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::connection('tenant')->hasTable('stripe_webhook_events')) {
            throw new RuntimeException('stripe_webhook_events must exist before claim-token migration.');
        }

        if (Schema::connection('tenant')->hasColumn('stripe_webhook_events', 'claim_token')) {
            return;
        }

        Schema::connection('tenant')->table('stripe_webhook_events', function (Blueprint $table) {
            $table->uuid('claim_token')->nullable()->after('source');
        });
    }

    public function down(): void
    {
        if (Schema::connection('tenant')->hasTable('stripe_webhook_events')
            && Schema::connection('tenant')->hasColumn('stripe_webhook_events', 'claim_token')) {
            Schema::connection('tenant')->table('stripe_webhook_events', function (Blueprint $table) {
                $table->dropColumn('claim_token');
            });
        }
    }
};
