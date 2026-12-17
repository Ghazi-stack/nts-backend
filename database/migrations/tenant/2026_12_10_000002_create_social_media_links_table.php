<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tenant: Storefront > Social media links, modelled on BigCommerce.
 *
 * One row per store and network (twitter, facebook, ...; see
 * App\Support\SocialMediaNetworks). position is 1..6 when the link is live on
 * the storefront and null when it only sits under "Available networks".
 * A network without a row has no URL and is not live.
 *
 * store_id is the store's legacy ID (stores.legacy_store_id), as in every
 * tenant table. No existing table is changed.
 */
return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        $schema = Schema::connection('tenant');

        if (!$schema->hasTable('social_media_links')) {
            $schema->create('social_media_links', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('store_id');
                $table->string('network', 30);
                $table->string('url', 2048)->nullable();
                $table->unsignedTinyInteger('position')->nullable();
                $table->timestamps();

                $table->unique(['store_id', 'network'], 'social_media_links_store_network_unique');
            });
        }
    }

    public function down(): void
    {
        Schema::connection('tenant')->dropIfExists('social_media_links');
    }
};
