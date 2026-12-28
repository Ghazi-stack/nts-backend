<?php

namespace App\Http\Controllers\api\Admin;

use Exception;
use App\Models\BlogPost;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Controller;
use App\Http\Resources\BlogPostResource;

class BlogPostController extends Controller
{
    /**
     * Display a paginated list of blog posts for the current store.
     */
    public function index(Request $request)
    {
        try {
            $storeId = current_store_id();
            if (!$storeId) {
                return response()->json([
                    'status' => false,
                    'message' => 'Store not selected or token invalid.'
                ], 400);
            }

            $perPage = (int) $request->query('perPage', 20);
            $page = (int) $request->query('page', 1);

            $query = BlogPost::where('store_id', $storeId)
                ->where('is_draft', false)
                ->orderBy('id', 'desc');

            // Optional: search/filter by keyword
            if ($keyword = $request->query('keyword')) {
                $query->where('title', 'like', "%{$keyword}%");
            }

            $posts = $query->paginate($perPage, ['*'], 'page', $page);

            return response()->json([
                'status' => true,
                'message' => 'Published blog posts retrieved successfully',
                'data' => BlogPostResource::collection($posts),
                'pagination' => [
                    'total' => $posts->total(),
                    'count' => $posts->count(),
                    'perPage' => $posts->perPage(),
                    'currentPage' => $posts->currentPage(),
                    'totalPages' => $posts->lastPage(),
                ]
            ]);
        } catch (Exception $e) {
            Log::error('Error fetching published blog posts: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => 'Failed to retrieve posts',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Show a single blog post by ID.
     */
    public function show($identifier)
    {
        try {
            $storeId = current_store_id();

            if (!$storeId) {
                return response()->json([
                    'status' => false,
                    'message' => 'Store not selected or token invalid.'
                ], 400);
            }

            // Shoppers cannot open a draft; the dashboard can edit it.
            $post = BlogPost::where('store_id', $storeId)
                ->when(request()->is('api/web/*'), fn ($query) => $query->where('is_draft', false))
                ->where(function ($q) use ($identifier) {
                    if (is_numeric($identifier)) {
                        $q->where('id', $identifier);
                    } else {
                        $q->where('slug', $identifier);
                    }
                })
                ->firstOrFail();

            return response()->json([
                'status' => true,
                'message' => 'Blog post retrieved successfully',
                'data' => new BlogPostResource($post),
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Blog post not found'
            ], 404);
        } catch (\Exception $e) {
            Log::error('Error fetching blog post: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => 'Something went wrong',
                'error' => $e->getMessage()
            ], 500);
        }
    }


    /**
     * Store a newly created blog post.
     */
    public function store(Request $request)
    {
        try {
            $storeId = current_store_id();

            if (!$storeId) {
                return response()->json([
                    'status' => false,
                    'message' => 'Store not selected or token invalid.'
                ], 400);
            }

            // ✅ Merge camelCase → snake_case for DB
            $request->merge([
                'post_url' => $request->postUrl,
                'meta_description' => $request->metaDescription,
                'is_draft' => $request->isDraft, // 👈 new field
            ]);

            $validated = $request->validate([
                'title' => 'nullable|string|max:255',
                'body' => 'nullable|string',
                'author' => 'nullable|string|max:255',
                'tags' => 'nullable|string|max:255',
                'thumbnail' => 'nullable|image|mimes:jpeg,png,jpg,gif,webp|max:2048', // frontend sends "thumbnail"
                'post_url' => 'nullable|string|max:255|unique:blog_posts,post_url',
                'meta_description' => 'nullable|string|max:1000',
                'is_draft' => 'nullable', // ✅ added
            ]);

            // ✅ Upload thumbnail if exists
            $thumbnailName = null;
            if ($request->hasFile('thumbnail')) {
                // Persistent storage (S3): public/ is replaced on every
                // deployment. thumbnail_image keeps the full URL.
                $thumbnailName = app(\App\Services\PersistentMedia::class)
                    ->store($request->file('thumbnail'), 'blog_images', (int) $storeId);
            }

            // ✅ Create post
            $post = BlogPost::create([
                'store_id' => $storeId,
                'title' => $validated['title'] ?? null,
                'slug' => Str::slug($validated['title']) . '-' . uniqid(),
                'body' => $validated['body'] ?? null,
                'author' => $validated['author'] ?? null,
                'tags' => $validated['tags'] ?? null,
                'thumbnail_image' => $thumbnailName,
                'post_url' => $validated['post_url'] ?? null,
                'meta_description' => $validated['meta_description'] ?? null,
                'is_draft' => filter_var($validated['is_draft'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0,

            ]);

            \App\Services\StoreLogService::staffAction(
                "Blog post '" . $this->blogLogTitle($post) . "' " . ($post->is_draft ? 'created as draft' : 'created and published'),
                'blog_create',
                'BlogPost',
                $post->id,
                null,
                ['title' => $post->title, 'isDraft' => (bool) $post->is_draft]
            );

            return response()->json([
                'status' => true,
                'message' => 'Blog post created successfully',
                'data' => new BlogPostResource($post),
            ], 201);
        } catch (Exception $e) {
            Log::error('Error creating blog post: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => 'Failed to create blog post',
                'error' => $e->getMessage(),
            ], 500);
        }
    }
    public function update(Request $request, $id)
    {
        try {
            $storeId = current_store_id();

            if (!$storeId) {
                return response()->json([
                    'status' => false,
                    'message' => 'Store not selected or token invalid.'
                ], 400);
            }

            $post = BlogPost::where('store_id', $storeId)->findOrFail($id);

            // ✅ Merge camelCase → snake_case
            $request->merge([
                'post_url' => $request->postUrl,
                'meta_description' => $request->metaDescription,
                'is_draft' => $request->isDraft,
            ]);

            $validated = $request->validate([
                'title' => 'nullable',
                'body' => 'nullable',
                'author' => 'nullable',
                'tags' => 'nullable',
                'thumbnail' => 'nullable|image|mimes:jpeg,png,jpg,gif,webp',
                'post_url' => 'nullable|string|max:255|unique:blog_posts,post_url,' . $id,
                'meta_description' => 'nullable',
                'is_draft' => 'nullable',
            ]);

            // ✅ Handle new thumbnail upload
            if ($request->hasFile('thumbnail')) {
                // Upload first; the model queues safe old-key cleanup only after save commits.
                $media = app(\App\Services\PersistentMedia::class);
                $validated['thumbnail_image'] = $media->store($request->file('thumbnail'), 'blog_images', (int) $storeId);
            }

            $logPostBefore = $post->getAttributes();

            $post->update([
                'title' => $validated['title'] ?? $post->title,
                // The post keeps its address until its title changes.
                'slug' => $post->slug && ($validated['title'] ?? $post->title) === $post->title
                    ? $post->slug
                    : Str::slug($validated['title'] ?? $post->title) . '-' . uniqid(),
                'body' => $validated['body'] ?? $post->body,
                'author' => $validated['author'] ?? $post->author,
                'tags' => $validated['tags'] ?? $post->tags,
                'thumbnail_image' => $validated['thumbnail_image'] ?? $post->thumbnail_image,
                'post_url' => $validated['post_url'] ?? $post->post_url,
                'meta_description' => $validated['meta_description'] ?? $post->meta_description,
                'is_draft' => isset($validated['is_draft'])
                    ? (filter_var($validated['is_draft'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0)
                    : $post->is_draft,
            ]);

            // Staff action log: Publish / Unpublish are named; otherwise "updated" with the changed fields.
            $logWasDraft = (bool) ($logPostBefore['is_draft'] ?? false);
            $logIsDraft  = (bool) $post->is_draft;
            [$logVerb, $logType] = match (true) {
                $logWasDraft && !$logIsDraft => ['published', 'blog_publish'],
                !$logWasDraft && $logIsDraft => ['unpublished', 'blog_unpublish'],
                default                      => ['updated', 'blog_update'],
            };
            \App\Services\StoreLogService::staffModelChange(
                "Blog post '" . $this->blogLogTitle($post) . "' " . $logVerb,
                $logType,
                'BlogPost',
                $post->id,
                $logPostBefore,
                $post->getAttributes(),
                ['body'],
                // The slug follows the title, so it is not a change of its own.
                ['updated_at', 'created_at', 'slug']
            );

            return response()->json([
                'status' => true,
                'message' => $post->is_draft ? 'Blog draft updated successfully' : 'Blog post updated successfully',
                'data' => new BlogPostResource($post),
            ]);
        } catch (Exception $e) {
            Log::error('Error updating blog post: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => 'Failed to update blog post',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Blog title for staff log text (the title is optional, so fall back to the ID).
     */
    private function blogLogTitle(BlogPost $post): string
    {
        $title = trim((string) $post->title);

        return $title !== '' ? $title : 'ID: ' . $post->id;
    }

    public function drafts(Request $request)
    {
        try {
            $storeId = current_store_id();
            if (!$storeId) {
                return response()->json([
                    'status' => false,
                    'message' => 'Store not selected or token invalid.'
                ], 400);
            }

            $perPage = (int) $request->query('perPage', 20);
            $page = (int) $request->query('page', 1);

            $query = BlogPost::where('store_id', $storeId)
                ->where('is_draft', true)
                ->orderBy('id', 'desc');

            $drafts = $query->paginate($perPage, ['*'], 'page', $page);

            return response()->json([
                'status' => true,
                'message' => 'Draft posts retrieved successfully',
                'data' => BlogPostResource::collection($drafts),
                'pagination' => [
                    'total' => $drafts->total(),
                    'count' => $drafts->count(),
                    'perPage' => $drafts->perPage(),
                    'currentPage' => $drafts->currentPage(),
                    'totalPages' => $drafts->lastPage(),
                ]
            ]);
        } catch (Exception $e) {
            Log::error('Error fetching draft posts: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => 'Failed to retrieve drafts',
                'error' => $e->getMessage()
            ], 500);
        }
    }


    /**
     * Delete one or multiple blog posts.
     */
    public function destroy($ids)
    {
        try {
            $storeId = current_store_id();

            if (!$storeId) {
                return response()->json([
                    'status' => false,
                    'message' => 'Store not selected or token invalid.'
                ], 400);
            }

            $idArray = explode(',', $ids);
            $posts = BlogPost::where('store_id', $storeId)->whereIn('id', $idArray)->get();

            if ($posts->isEmpty()) {
                return response()->json([
                    'status' => false,
                    'message' => 'No matching posts found'
                ], 404);
            }

            foreach ($posts as $post) {
                $post->delete();

                \App\Services\StoreLogService::staffAction(
                    "Blog post '" . $this->blogLogTitle($post) . "' deleted",
                    'blog_delete',
                    'BlogPost',
                    $post->id,
                    ['title' => $post->title, 'isDraft' => (bool) $post->is_draft]
                );
            }

            return response()->json([
                'status' => true,
                'message' => 'Blog posts deleted successfully'
            ]);
        } catch (Exception $e) {
            Log::error('Error deleting blog posts: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => 'Failed to delete blog posts',
                'error' => $e->getMessage()
            ], 500);
        }
    }
}
