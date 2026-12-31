<?php

namespace App\Models;

use App\Models\Store;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Models\Concerns\QueuesStoreMediaCleanup;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class BlogPost extends Model
{
    use HasFactory;
    use QueuesStoreMediaCleanup;

    protected array $storeMediaAttributes = ['thumbnail_image' => 'blog_images'];
    protected $connection = 'tenant';
    protected $fillable = [
        'store_id',
        'title',
        'slug',
        'body',
        'author',
        'tags',
        'thumbnail_image',
        'post_url',
        'meta_description',
        'is_draft',
        'published_at',
    ];

    protected $casts = [
        'tags' => 'array',
        'is_draft' => 'boolean',
        'published_at' => 'datetime',
    ];
    protected $appends = ['thumbnail_url'];

    /** Characters of the storefront summary (excerpt of the body). */
    public const SUMMARY_LENGTH = 250;

    /** @var array<string, bool> tenant database => has published_at */
    private static array $hasPublishedAt = [];

    /**
     * New thumbnails are stored on S3 with their full URL; older ones are a
     * file name under public/blog_images (shown while the file exists).
     */
    public function getThumbnailUrlAttribute()
    {
        return app(\App\Services\PersistentMedia::class)->url($this->thumbnail_image, 'blog_images');
    }
    public function store()
    {
        // store_id is the operational store ID (stores.legacy_store_id).
        return $this->belongsTo(Store::class, 'store_id', 'legacy_store_id');
    }

    /** Whether the tenant migration 2026_12_31_000001 (published_at) has run. */
    public static function hasPublishedAt(): bool
    {
        try {
            // Tenants are migrated one by one, so the answer is kept per database.
            $database = (string) \Illuminate\Support\Facades\DB::connection('tenant')->getDatabaseName();
            if (!isset(self::$hasPublishedAt[$database]) || app()->runningUnitTests()) {
                self::$hasPublishedAt[$database] = Schema::connection('tenant')->hasColumn('blog_posts', 'published_at');
            }

            return self::$hasPublishedAt[$database];
        } catch (\Throwable) {
            return false;
        }
    }

    /** "/a/b/" form of a post URL (as BigCommerce shows it); null when empty. */
    public static function normalizeUrl(?string $url): ?string
    {
        $path = trim(explode('#', explode('?', trim((string) $url))[0])[0], '/');

        return $path === '' ? null : '/' . $path . '/';
    }

    /** "/a/b/", "/a/b" and "a/b" are the same address. */
    public static function urlVariants(string $url): array
    {
        $path = trim($url, '/');

        return array_values(array_unique(['/' . $path . '/', '/' . $path, $path . '/', $path]));
    }

    /** The post's storefront address: its Post URL, or /blog/{slug}/ for older posts. */
    public function publicUrl(): ?string
    {
        return self::normalizeUrl($this->post_url) ?? ($this->slug ? '/blog/' . $this->slug . '/' : null);
    }

    /**
     * Tags as a list. Older posts keep the text the form sent ("a, b");
     * newer ones may hold a list.
     */
    public function tagList(): array
    {
        $tags = $this->tags;
        if (is_string($tags)) {
            $tags = explode(',', $tags);
        }
        if (!is_array($tags)) {
            return [];
        }

        return array_values(array_unique(array_filter(array_map(fn ($tag) => trim((string) $tag), $tags), fn ($tag) => $tag !== '')));
    }

    /** Plain-text excerpt of the body, as the BigCommerce blog list shows it. */
    public function summary(): string
    {
        $text = html_entity_decode(strip_tags(preg_replace('/<(br|\/p|\/div|\/h\d|\/li)\b[^>]*>/i', ' $0', (string) $this->body)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim(preg_replace('/\s+/u', ' ', $text));

        return Str::limit($text, self::SUMMARY_LENGTH);
    }
}
