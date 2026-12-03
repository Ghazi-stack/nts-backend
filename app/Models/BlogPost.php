<?php

namespace App\Models;

use App\Models\Store;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Models\Concerns\QueuesStoreMediaCleanup;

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
    ];

    protected $casts = [
        'tags' => 'array',
        'is_draft' => 'boolean',
    ];
    protected $appends = ['thumbnail_url'];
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
}
