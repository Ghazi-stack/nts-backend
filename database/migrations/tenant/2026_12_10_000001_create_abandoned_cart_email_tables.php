<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tenant: abandoned cart saver emails (Marketing > Abandoned cart emails),
 * modelled on BigCommerce.
 *
 * - abandoned_cart_email_settings: one row per store. "enabled" is the
 *   "Send abandoned cart saver emails" switch; defaults_seeded_at records
 *   that the three default templates (1 hour, 1 day, 2 days) were created
 *   once, so a store that deletes them does not get them back.
 * - abandoned_cart_email_templates: the store's templates. Any number can
 *   exist; at most three are enabled (enforced by the API). send_in_value +
 *   send_in_unit (hour|day) is the delay after the cart's last activity.
 * - abandoned_cart_email_phrases: the template's phrases ({{lang 'name'}}).
 * - abandoned_cart_email_logs: one row per email for one abandonment of one
 *   shopper's cart. The unique key (store, shopper, template, cart activity
 *   time) makes each template send at most once per abandonment, also when
 *   two scheduler runs overlap. token_hash is the sha256 of the recovery
 *   link token (the token itself is never stored).
 * - abandoned_cart_guest_emails: the email a guest entered at checkout,
 *   keyed by the guest session (carts.session_id). Kept separately because
 *   checkout_form_data rows are deleted after 24 hours.
 *
 * store_id is the store's legacy ID (stores.legacy_store_id), as in every
 * tenant table. Existing tables (carts and its email_*_sent_at columns) are
 * not changed.
 */
return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        $schema = Schema::connection('tenant');

        if (!$schema->hasTable('abandoned_cart_email_settings')) {
            $schema->create('abandoned_cart_email_settings', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('store_id');
                $table->boolean('enabled')->default(true);
                $table->timestamp('defaults_seeded_at')->nullable();
                $table->timestamps();

                $table->unique('store_id', 'abandoned_cart_email_settings_store_unique');
            });
        }

        if (!$schema->hasTable('abandoned_cart_email_templates')) {
            $schema->create('abandoned_cart_email_templates', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('store_id');
                $table->unsignedSmallInteger('send_in_value');
                $table->string('send_in_unit', 10);
                $table->unsignedBigInteger('coupon_code_id')->nullable();
                $table->boolean('enabled')->default(false);
                $table->string('subject', 255)->nullable();
                $table->longText('body_html')->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();

                $table->index(['store_id', 'enabled'], 'abandoned_cart_email_templates_store_index');
            });
        }

        if (!$schema->hasTable('abandoned_cart_email_phrases')) {
            $schema->create('abandoned_cart_email_phrases', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('template_id');
                $table->string('phrase_name', 100);
                $table->text('phrase_value')->nullable();
                $table->boolean('is_system')->default(false);
                $table->timestamps();

                $table->unique(['template_id', 'phrase_name'], 'abandoned_cart_email_phrases_name_unique');
                $table->foreign('template_id', 'abandoned_cart_email_phrases_template_foreign')
                    ->references('id')->on('abandoned_cart_email_templates')
                    ->cascadeOnDelete();
            });
        }

        if (!$schema->hasTable('abandoned_cart_email_logs')) {
            $schema->create('abandoned_cart_email_logs', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('store_id');
                // No foreign key: deleting a template keeps its history.
                $table->unsignedBigInteger('template_id');
                // "user:<id>" or "guest:<session>".
                $table->string('shopper_key', 191);
                $table->unsignedBigInteger('user_id')->nullable();
                $table->string('session_id', 191)->nullable();
                $table->string('email', 255);
                // DATETIME, not TIMESTAMP: with explicit_defaults_for_timestamp
                // off, a NOT NULL TIMESTAMP gets ON UPDATE CURRENT_TIMESTAMP and
                // would be overwritten whenever the row is updated.
                $table->dateTime('cart_activity_at');
                $table->string('status', 20);
                $table->char('token_hash', 64)->nullable();
                $table->string('coupon_code', 191)->nullable();
                $table->timestamp('sent_at')->nullable();
                $table->timestamp('clicked_at')->nullable();
                $table->text('error')->nullable();
                $table->timestamps();

                $table->unique(
                    ['store_id', 'shopper_key', 'template_id', 'cart_activity_at'],
                    'abandoned_cart_email_logs_send_unique'
                );
                $table->unique('token_hash', 'abandoned_cart_email_logs_token_unique');
                $table->index(['store_id', 'shopper_key'], 'abandoned_cart_email_logs_shopper_index');
                $table->index(['store_id', 'template_id', 'status'], 'abandoned_cart_email_logs_template_index');
            });
        }

        if (!$schema->hasTable('abandoned_cart_guest_emails')) {
            $schema->create('abandoned_cart_guest_emails', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('store_id');
                $table->string('session_id', 191);
                $table->string('email', 255);
                $table->boolean('marketing_consent')->nullable();
                $table->timestamps();

                $table->unique(['store_id', 'session_id'], 'abandoned_cart_guest_emails_session_unique');
            });
        }
    }

    public function down(): void
    {
        $schema = Schema::connection('tenant');

        $schema->dropIfExists('abandoned_cart_guest_emails');
        $schema->dropIfExists('abandoned_cart_email_logs');
        $schema->dropIfExists('abandoned_cart_email_phrases');
        $schema->dropIfExists('abandoned_cart_email_templates');
        $schema->dropIfExists('abandoned_cart_email_settings');
    }
};
