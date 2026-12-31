<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class BlogPostResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'storeId' => $this->store_id,
            'title' => $this->title,
            'slug' => $this->slug,
            'body' => $this->body,
            'author' => $this->author,
            'tags' => $this->tags,
            'thumbnailImage' => $this->thumbnail_image,
            'thumbnail' => $this->thumbnail_url, 
            'postUrl' => $this->post_url,
            'metaDescription' => $this->meta_description,
            'createdAt' => $this->created_at,
            'updatedAt' => $this->updated_at,
            'isDraft' => $this->is_draft,
            // BigCommerce-like keys (2026-12-31), additive.
            'url' => $this->publicUrl(),
            'tagList' => $this->tagList(),
            'summary' => $this->summary(),
            'isPublished' => !$this->is_draft,
            // "Published on" (Published tab) and "Publication Date" (edit page).
            'publishedAt' => $this->published_at ?? (!$this->is_draft && !\App\Models\BlogPost::hasPublishedAt() ? $this->created_at : null),
            // "Last saved" (Draft tab).
            'lastSavedAt' => $this->updated_at,
        ];
    }
}
