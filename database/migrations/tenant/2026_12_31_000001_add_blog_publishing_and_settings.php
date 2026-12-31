<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tenant: Blog like BigCommerce (Storefront > Blog). Additive only.
 *
 * - blog_posts.published_at: "Published on" in the list and "Publication
 *   Date" on the edit page. Posts already published get their created_at.
 * - blog_settings: Blog Title, Blog Description, Blog URL, "Blog visibility",
 *   "Exclude Store Name in Blog Post Titles" and Disqus comments, one row per
 *   store. A store without a row uses the defaults (visible, "Blog", /blog/).
 */
return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        $schema = Schema::connection('tenant');

        if ($schema->hasTable('blog_posts') && !$schema->hasColumn('blog_posts', 'published_at')) {
            $schema->table('blog_posts', function (Blueprint $table) {
                $table->timestamp('published_at')->nullable()->after('is_draft');
            });

            DB::connection('tenant')->table('blog_posts')
                ->where('is_draft', false)
                ->whereNull('published_at')
                ->update(['published_at' => DB::raw('created_at')]);
        }

        if (!$schema->hasTable('blog_settings')) {
            $schema->create('blog_settings', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('store_id')->unique();
                $table->string('blog_title')->default('Blog');
                $table->text('blog_description')->nullable();
                $table->string('blog_url')->default('/blog/');
                $table->boolean('is_visible')->default(true);
                $table->boolean('exclude_store_name')->default(false);
                $table->boolean('disqus_enabled')->default(false);
                $table->string('disqus_shortname')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        // Additive only: nothing is dropped, so no blog data can be lost.
    }
};
