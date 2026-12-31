<?php

namespace App\Http\Controllers\api\Admin;

use Exception;
use App\Models\BlogPost;
use App\Models\BlogSetting;
use App\Models\Redirect;
use App\Support\ApiCase;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use App\Http\Controllers\Controller;
use App\Http\Resources\BlogPostResource;

/**
 * Blog, like BigCommerce (Storefront > Blog).
 *
 * - Dashboard: Published and Draft tabs, New/Edit post (Title and Body
 *   required; Author, Tags, Summary thumbnail image, Post URL, Meta
 *   description optional), Save Draft / Publish / Unpublish / Update,
 *   Publication Date on the edit page, and a redirect from the old Post URL
 *   when it changes. Blog Settings and "Blog visibility" are settings()/saveSettings().
 * - Storefront: published posts only, newest publication first, a summary of
 *   each body, tag pages (?tag=), and nothing at all while the blog is hidden.
 */
class BlogPostController extends Controller
{
    /** camelCase API key => blog_settings column. */
    private const SETTING_COLUMNS = [
        'blogTitle' => 'blog_title',
        'blogDescription' => 'blog_description',
        'blogUrl' => 'blog_url',
        'isVisible' => 'is_visible',
        'excludeStoreName' => 'exclude_store_name',
        'disqusEnabled' => 'disqus_enabled',
        'disqusShortname' => 'disqus_shortname',
    ];

    /**
     * Published posts: the dashboard's Published tab and the storefront list.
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

            if ($hidden = $this->hiddenFromShoppers((int) $storeId)) {
                return $hidden;
            }

            $perPage = (int) $request->query('perPage', 20);
            $page = (int) $request->query('page', 1);

            $query = BlogPost::where('store_id', $storeId)
                ->where('is_draft', false)
                ->when(BlogPost::hasPublishedAt(), fn ($q) => $q->orderByDesc('published_at'))
                ->orderBy('id', 'desc');

            // Optional: search/filter by keyword
            if ($keyword = $request->query('keyword')) {
                $query->where('title', 'like', "%{$keyword}%");
            }

            // Tag page (/blog/tag/{tag}/ on BigCommerce).
            if (is_string($tag = $request->query('tag')) && trim($tag) !== '') {
                $this->whereHasTag($query, trim($tag));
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
     * Show a single blog post by ID, slug or Post URL.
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

            if ($hidden = $this->hiddenFromShoppers((int) $storeId)) {
                return $hidden;
            }

            // Shoppers cannot open a draft; the dashboard can edit it.
            $post = BlogPost::where('store_id', $storeId)
                ->when($this->isStorefront(), fn ($query) => $query->where('is_draft', false))
                ->where(function ($q) use ($identifier) {
                    if (is_numeric($identifier)) {
                        $q->where('id', $identifier);
                    } else {
                        $q->where('slug', $identifier)
                            ->orWhereIn('post_url', BlogPost::urlVariants('/blog/' . trim((string) $identifier, '/')));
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
     * Storefront: the published post at a Post URL (?url=/blog/hello/), like
     * BigCommerce opens /blog/{post}/.
     */
    public function showByUrl(Request $request)
    {
        $storeId = current_store_id();
        if (!$storeId) {
            return response()->json(['status' => false, 'message' => 'Store not selected or token invalid.'], 400);
        }
        if ($hidden = $this->hiddenFromShoppers((int) $storeId)) {
            return $hidden;
        }

        $url = BlogPost::normalizeUrl((string) $request->query('url', ''));
        $post = $url === null ? null : BlogPost::where('store_id', $storeId)
            ->where('is_draft', false)
            ->where(function ($q) use ($url) {
                $q->whereIn('post_url', BlogPost::urlVariants($url));
                // Older posts without a Post URL live at /blog/{slug}/.
                if (preg_match('#^/blog/([^/]+)/$#', $url, $match)) {
                    $q->orWhere(fn ($old) => $old->whereNull('post_url')->where('slug', $match[1]));
                }
            })
            ->first();

        if (!$post) {
            return response()->json(['status' => false, 'message' => 'Blog post not found'], 404);
        }

        return response()->json([
            'status' => true,
            'message' => 'Blog post retrieved successfully',
            'data' => new BlogPostResource($post),
        ]);
    }

    /**
     * Store a newly created blog post ("Save Draft" or "Publish").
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

            $validated = $this->validatePost($request, true);
            $isDraft = filter_var($validated['isDraft'] ?? false, FILTER_VALIDATE_BOOLEAN);

            // Post URL: what the form sends, else /blog/{title}/ like BigCommerce.
            $postUrl = BlogPost::normalizeUrl($validated['postUrl'] ?? null);
            if ($postUrl !== null && $this->urlTaken((int) $storeId, $postUrl)) {
                return $this->urlTakenResponse();
            }
            $slug = $this->uniqueSlug((int) $storeId, $postUrl !== null ? $this->lastSegment($postUrl) : (string) $validated['title']);
            $postUrl ??= '/blog/' . $slug . '/';

            // ✅ Upload thumbnail if exists
            $thumbnailName = null;
            if ($request->hasFile('thumbnail')) {
                // Persistent storage (S3): public/ is replaced on every
                // deployment. thumbnail_image keeps the full URL.
                $thumbnailName = app(\App\Services\PersistentMedia::class)
                    ->store($request->file('thumbnail'), 'blog_images', (int) $storeId);
            }

            $columns = [
                'store_id' => $storeId,
                'title' => $validated['title'],
                'slug' => $slug,
                'body' => $validated['body'],
                'author' => $validated['author'] ?? null,
                'tags' => $this->tagsValue($validated['tags'] ?? null),
                'thumbnail_image' => $thumbnailName,
                'post_url' => $postUrl,
                'meta_description' => $validated['metaDescription'] ?? null,
                'is_draft' => $isDraft ? 1 : 0,
            ];
            if (BlogPost::hasPublishedAt()) {
                $columns['published_at'] = $validated['publishedAt'] ?? ($isDraft ? null : now());
            }

            $post = BlogPost::create($columns);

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
        } catch (ValidationException $e) {
            return $this->validationResponse($e);
        } catch (Exception $e) {
            Log::error('Error creating blog post: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => 'Failed to create blog post',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * "Update", "Publish" (isDraft false) or "Unpublish" (isDraft true).
     */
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

            $validated = $this->validatePost($request, false);

            $oldUrl = $post->publicUrl();
            $newUrl = array_key_exists('postUrl', $validated) ? BlogPost::normalizeUrl($validated['postUrl']) : null;
            $urlChanged = $newUrl !== null && $oldUrl !== null
                ? strcasecmp(rtrim($newUrl, '/'), rtrim($oldUrl, '/')) !== 0
                : $newUrl !== null;
            if ($urlChanged && $this->urlTaken((int) $storeId, $newUrl, (int) $post->id)) {
                return $this->urlTakenResponse();
            }

            // ✅ Handle new thumbnail upload
            if ($request->hasFile('thumbnail')) {
                // Upload first; the model queues safe old-key cleanup only after save commits.
                $media = app(\App\Services\PersistentMedia::class);
                $validated['thumbnailImage'] = $media->store($request->file('thumbnail'), 'blog_images', (int) $storeId);
            }

            $logPostBefore = $post->getAttributes();
            $isDraft = array_key_exists('isDraft', $validated) && $validated['isDraft'] !== null
                ? filter_var($validated['isDraft'], FILTER_VALIDATE_BOOLEAN)
                : (bool) $post->is_draft;

            $columns = [
                'title' => $validated['title'] ?? $post->title,
                // Like BigCommerce, the address changes only with the Post URL, never with the title.
                'slug' => $urlChanged ? $this->uniqueSlug((int) $storeId, $this->lastSegment($newUrl), (int) $post->id) : $post->slug,
                'body' => $validated['body'] ?? $post->body,
                'author' => array_key_exists('author', $validated) ? $validated['author'] : $post->author,
                'tags' => array_key_exists('tags', $validated) ? $this->tagsValue($validated['tags']) : $post->tags,
                'thumbnail_image' => $validated['thumbnailImage'] ?? $post->thumbnail_image,
                'post_url' => $urlChanged ? $newUrl : $post->post_url,
                'meta_description' => array_key_exists('metaDescription', $validated) ? $validated['metaDescription'] : $post->meta_description,
                'is_draft' => $isDraft ? 1 : 0,
            ];
            if (BlogPost::hasPublishedAt()) {
                $publishedAt = array_key_exists('publishedAt', $validated) ? $validated['publishedAt'] : $post->published_at;
                // Publishing a post without a publication date dates it today.
                $columns['published_at'] = !$isDraft && empty($publishedAt) ? now() : $publishedAt;
            }

            $post->update($columns);

            // "Create a redirect from the old URL to the new URL" (the default on BigCommerce).
            if ($urlChanged && $oldUrl !== null) {
                $this->redirectOldUrl((int) $storeId, $post, $oldUrl, $newUrl, filter_var($validated['createRedirect'] ?? true, FILTER_VALIDATE_BOOLEAN));
            }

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
                // The slug follows the Post URL, so it is not a change of its own.
                ['updated_at', 'created_at', 'slug']
            );

            return response()->json([
                'status' => true,
                'message' => $post->is_draft ? 'Blog draft updated successfully' : 'Blog post updated successfully',
                'data' => new BlogPostResource($post),
            ]);
        } catch (ValidationException $e) {
            return $this->validationResponse($e);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['status' => false, 'message' => 'Blog post not found'], 404);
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

    /**
     * The dashboard's Draft tab, last saved first.
     */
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
                ->orderByDesc('updated_at')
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

    /**
     * Blog Settings and "Blog visibility" (dashboard and storefront).
     */
    public function settings()
    {
        $storeId = current_store_id();
        if (!$storeId) {
            return response()->json(['status' => false, 'message' => 'Store not selected or token invalid.'], 400);
        }

        return response()->json([
            'status' => true,
            'message' => 'Blog settings retrieved successfully',
            'data' => BlogSetting::forStore((int) $storeId)->toApi(),
        ]);
    }

    /**
     * "Save Settings", and the list page's "Blog visibility" toggle (send only isVisible).
     */
    public function saveSettings(Request $request)
    {
        $storeId = current_store_id();
        if (!$storeId) {
            return response()->json(['status' => false, 'message' => 'Store not selected or token invalid.'], 400);
        }
        if (!BlogSetting::installed()) {
            return response()->json([
                'status' => false,
                'message' => 'Blog settings are not installed for this store yet. Please run the tenant migrations.',
            ], 409);
        }

        $validator = Validator::make(ApiCase::camelInput($request->all()), [
            // Required on BigCommerce's form; the visibility toggle sends only isVisible.
            'blogTitle' => 'sometimes|required|string|max:255',
            'blogDescription' => 'sometimes|nullable|string|max:5000',
            'blogUrl' => 'sometimes|required|string|max:255',
            'isVisible' => 'sometimes|boolean',
            'excludeStoreName' => 'sometimes|boolean',
            'disqusEnabled' => 'sometimes|boolean',
            'disqusShortname' => 'nullable|string|max:255|required_if:disqusEnabled,true,1',
        ]);
        if ($validator->fails()) {
            return response()->json(['status' => false, 'message' => $validator->errors()->first(), 'errors' => $validator->errors()], 422);
        }

        $validated = $validator->validated();
        if (array_key_exists('blogUrl', $validated)) {
            $validated['blogUrl'] = BlogPost::normalizeUrl($validated['blogUrl']) ?? BlogSetting::DEFAULTS['blog_url'];
        }

        $setting = BlogSetting::firstOrNew(['store_id' => (int) $storeId]);
        if (!$setting->exists) {
            $setting->fill(BlogSetting::DEFAULTS);
        }
        $before = $setting->exists ? $setting->toApi() : null;
        $setting->fill(ApiCase::toColumns($validated, self::SETTING_COLUMNS))->save();

        \App\Services\StoreLogService::staffAction('Blog settings updated', 'blog_settings_update', 'BlogSetting', $setting->id, $before, $setting->toApi());

        return response()->json([
            'status' => true,
            'message' => 'Blog settings saved successfully',
            'data' => $setting->toApi(),
        ]);
    }

    // ----------------------------------------------------------- helpers

    private function isStorefront(): bool
    {
        return request()->is('api/web/*');
    }

    /** While "Blog visibility" is off, the storefront has no blog (BigCommerce hides it). */
    private function hiddenFromShoppers(int $storeId)
    {
        if (!$this->isStorefront() || BlogSetting::forStore($storeId)->toApi()['isVisible']) {
            return null;
        }

        return response()->json(['status' => false, 'message' => 'The blog is not available.'], 404);
    }

    /**
     * Validated camelCase post fields. Legacy snake_case keys (post_url,
     * meta_description, is_draft) are still accepted.
     */
    private function validatePost(Request $request, bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes|required';

        return Validator::make(ApiCase::camelInput($request->all()), [
            'title' => $required . '|string|max:255',
            'body' => $required . '|string',
            'author' => 'nullable|string|max:255',
            'tags' => 'nullable',
            'tags.*' => 'nullable|string|max:100',
            'thumbnail' => 'nullable|image|mimes:jpeg,png,jpg,gif,webp|max:2048', // frontend sends "thumbnail"
            'postUrl' => 'nullable|string|max:255',
            'metaDescription' => 'nullable|string|max:1000',
            'isDraft' => 'nullable',
            'publishedAt' => 'nullable|date',
            'createRedirect' => 'nullable',
        ], [
            'title.required' => 'Title is required.',
            'body.required' => 'Body is required.',
        ])->validate();
    }

    private function validationResponse(ValidationException $e)
    {
        return response()->json([
            'status' => false,
            'message' => $e->validator->errors()->first(),
            'errors' => $e->errors(),
        ], 422);
    }

    /**
     * Tags as the form sent them: a list (["a","b"]) is kept as a clean list,
     * text ("a, b", the older form) is kept as text so older readers still work.
     */
    private function tagsValue($tags)
    {
        if (is_array($tags)) {
            $list = array_values(array_unique(array_filter(array_map(fn ($tag) => trim((string) $tag), $tags), fn ($tag) => $tag !== '')));

            return $list === [] ? null : $list;
        }
        $tags = trim((string) $tags);

        return $tags === '' ? null : $tags;
    }

    /** Posts whose tags include $tag (case-insensitive), stored as a list or as "a, b" text. */
    private function whereHasTag($query, string $tag): void
    {
        $needle = mb_strtolower(str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $tag));
        // The column holds JSON: ["a","b"] or "a, b". Spaces around commas are ignored.
        $column = "LOWER(REPLACE(REPLACE(tags, ', ', ','), ' ,', ','))";
        $query->where(function ($q) use ($column, $needle) {
            foreach (['%"' . $needle . '"%', '%"' . $needle . ',%', '%,' . $needle . '"%', '%,' . $needle . ',%'] as $pattern) {
                $q->orWhereRaw("{$column} LIKE ?", [$pattern]);
            }
        });
    }

    private function lastSegment(string $url): string
    {
        $parts = array_values(array_filter(explode('/', trim($url, '/')), fn ($part) => $part !== ''));

        return (string) end($parts);
    }

    /** The title (or URL) as a slug no other post of the store uses: hello, hello-2, ... */
    private function uniqueSlug(int $storeId, string $text, ?int $ignoreId = null): string
    {
        $base = Str::slug($text) ?: 'post';
        $slug = $base;
        for ($n = 2; $this->slugTaken($storeId, $slug, $ignoreId); $n++) {
            $slug = $base . '-' . $n;
        }

        return $slug;
    }

    private function slugTaken(int $storeId, string $slug, ?int $ignoreId): bool
    {
        return BlogPost::where('store_id', $storeId)
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->where(fn ($q) => $q->where('slug', $slug)->orWhereIn('post_url', BlogPost::urlVariants('/blog/' . $slug)))
            ->exists();
    }

    /** Another post (in any store of this tenant: the column is unique) already has this Post URL. */
    private function urlTaken(int $storeId, string $url, ?int $ignoreId = null): bool
    {
        $match = preg_match('#^/blog/([^/]+)/$#', $url, $m) ? $m[1] : null;

        return BlogPost::query()
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->where(function ($q) use ($url, $match, $storeId) {
                $q->whereIn('post_url', BlogPost::urlVariants($url));
                if ($match !== null) {
                    $q->orWhere(fn ($old) => $old->where('store_id', $storeId)->whereNull('post_url')->where('slug', $match));
                }
            })
            ->exists();
    }

    private function urlTakenResponse()
    {
        return response()->json([
            'status' => false,
            'message' => 'Another blog post already uses this Post URL.',
            'errors' => ['postUrl' => ['Another blog post already uses this Post URL.']],
        ], 422);
    }

    /**
     * After a Post URL change: visitors of the old URL go to the new one
     * (unless "Do not create a redirect this time"). A redirect that started
     * from the new URL is removed, so going back to an earlier URL never loops.
     */
    private function redirectOldUrl(int $storeId, BlogPost $post, string $oldUrl, string $newUrl, bool $create): void
    {
        try {
            Redirect::where('store_id', $storeId)->whereIn('old_url', BlogPost::urlVariants($newUrl))->delete();

            if (!$create || Redirect::loopError($storeId, $oldUrl, $newUrl) !== null) {
                return;
            }

            $redirect = Redirect::where('store_id', $storeId)->whereIn('old_url', BlogPost::urlVariants($oldUrl))->first()
                ?? new Redirect(['store_id' => $storeId, 'old_url' => $oldUrl]);
            $redirect->fill([
                'entity_type' => 'blog_post',
                'entity_id' => $post->id,
                'redirect_type' => 'manual',
                'new_url' => $newUrl,
                'is_active' => true,
            ])->save();
        } catch (\Throwable $e) {
            // The post is saved; a missing redirect must not undo it.
            Log::warning('Blog post redirect not saved: ' . $e->getMessage(), ['postId' => $post->id]);
        }
    }
}
