<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Owner registration attempts, keyed by the client's idempotency key.
 *
 * The unique key is what stops a double-submitted registration from creating
 * a second store: only the request that inserts the row runs the
 * registration; a repeat gets the saved result (or "still processing").
 * The saved response never contains the login token.
 */
return new class extends Migration
{
    protected $connection = 'central';

    public function up(): void
    {
        $schema = Schema::connection($this->connection);

        if ($schema->hasTable('owner_registration_attempts')) {
            return;
        }

        $schema->create('owner_registration_attempts', function (Blueprint $table) {
            $table->id();
            $table->string('idempotency_key', 100)->unique();
            // sha256 of the registration details, so a key reused for a
            // different registration is refused.
            $table->char('request_fingerprint', 64);
            $table->string('status', 20); // processing | completed | failed
            $table->unsignedBigInteger('user_id')->nullable();
            // Operational store ID of the created store.
            $table->unsignedBigInteger('legacy_store_id')->nullable();
            $table->unsignedSmallInteger('response_status')->nullable();
            $table->longText('response_body')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::connection($this->connection)->dropIfExists('owner_registration_attempts');
    }
};
