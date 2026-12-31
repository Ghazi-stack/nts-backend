<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/**
 * Blog Settings, like BigCommerce (Storefront > Blog > Blog Settings) plus the
 * list page's "Blog visibility" toggle. One row per store.
 */
class BlogSetting extends Model
{
    protected $connection = 'tenant';

    protected $table = 'blog_settings';

    protected $fillable = [
        'store_id',
        'blog_title',
        'blog_description',
        'blog_url',
        'is_visible',
        'exclude_store_name',
        'disqus_enabled',
        'disqus_shortname',
    ];

    protected $casts = [
        'is_visible' => 'boolean',
        'exclude_store_name' => 'boolean',
        'disqus_enabled' => 'boolean',
    ];

    public const DEFAULTS = [
        'blog_title' => 'Blog',
        'blog_description' => null,
        'blog_url' => '/blog/',
        'is_visible' => true,
        'exclude_store_name' => false,
        'disqus_enabled' => false,
        'disqus_shortname' => null,
    ];

    public static function installed(): bool
    {
        try {
            return Schema::connection('tenant')->hasTable('blog_settings');
        } catch (\Throwable) {
            return false;
        }
    }

    /** The store's settings, or the defaults when none were saved (or the table is not installed yet). */
    public static function forStore(int $storeId): self
    {
        $saved = self::installed() ? self::where('store_id', $storeId)->first() : null;

        return $saved ?? new self(['store_id' => $storeId] + self::DEFAULTS);
    }

    /** API shape (camelCase). */
    public function toApi(): array
    {
        return [
            'blogTitle' => (string) ($this->blog_title ?? self::DEFAULTS['blog_title']),
            'blogDescription' => $this->blog_description,
            'blogUrl' => (string) ($this->blog_url ?: self::DEFAULTS['blog_url']),
            'isVisible' => $this->is_visible === null ? true : (bool) $this->is_visible,
            'excludeStoreName' => (bool) $this->exclude_store_name,
            'disqusEnabled' => (bool) $this->disqus_enabled,
            'disqusShortname' => $this->disqus_shortname,
        ];
    }
}
