<?php

namespace App\Http\Controllers\api\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\BulkCreateProductRedirects;
use App\Jobs\BulkCreateCategoryRedirects;
use App\Jobs\BulkCreateWebpageRedirects;
use Illuminate\Http\Request;
use App\Models\UrlSetting;
use App\Models\Redirect;
use App\Models\ProductSeo;
use App\Models\Product;
use App\Models\Category;
use App\Models\RedirectActivityLog;
use App\Models\WebPage;
use App\Http\Resources\CategoryResource;
use App\Http\Resources\WebPageResource;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;


class UrlSettingController extends Controller
{
    /** Redirect exports are kept off the public bucket. */
    private const EXPORT_DISK = 'local';
    private const EXPORT_FOLDER = 'private-redirect-exports';

    private function getStoreId()
    {
        $storeId = current_store_id();

        if (!$storeId) {
            abort(400, 'Store not selected or token invalid.');
        }

        return $storeId;
    }

    private function getDomain()
    {
        $storeId = $this->getStoreId();

        // The middleware-resolved registry record is the trusted association
        // between this tenant request and its central store row. This also
        // handles new stores with no legacy_store_id.
        $resolvedStore = current_store_registry();
        if ($resolvedStore && !empty($resolvedStore->base_url)) {
            return $this->normalizeDomain((string) $resolvedStore->base_url);
        }

        $registryStoreId = current_registry_store_id();
        if ($registryStoreId) {
            $store = \DB::connection('central')->table('stores')->where('id', $registryStoreId)
                ->first(['id', 'name', 'base_url']);
            if ($store && !empty($store->base_url)) {
                return $this->normalizeDomain((string) $store->base_url);
            }
        }

        // current_store_id() is the tenant's legacy store ID. Never fall back
        // to stores.id: central and tenant IDs are separate namespaces.
        $store = \DB::connection('central')
            ->table('stores')
            ->where('legacy_store_id', $storeId)
            ->first(['id', 'name', 'base_url']);

        return !empty($store->base_url) ? $this->normalizeDomain((string) $store->base_url) : null;
    }

    private function normalizeDomain(string $baseUrl): string
    {
        $baseUrl = rtrim(trim($baseUrl), '/');
        return preg_match('#^https?://#i', $baseUrl) ? $baseUrl : 'https://' . $baseUrl;
    }

    /**
     * Old URL, and the New URL of a manual redirect, must be a path on the
     * store that starts with one forward slash ("/old-url"). A full URL
     * pasted from the browser ("https://store.com/abc") or "//store.com/abc"
     * is rejected: the dashboard shows the store domain in front of it, so a
     * full URL doubled the domain. A dynamic redirect builds its New URL from
     * the selected item, so that is not checked.
     * Returns a 422 response, or null when the URLs are valid.
     */
    private function validateRedirectPaths(array $validated, ?string $redirectType): ?\Illuminate\Http\JsonResponse
    {
        $errors = [];
        $labels = ['oldUrl' => 'an Old URL'];
        if ($redirectType !== 'dynamic') {
            $labels['newUrl'] = 'a New URL';
        }

        foreach ($labels as $key => $label) {
            if (!isset($validated[$key]) || trim((string) $validated[$key]) === '') {
                continue;
            }

            $url = trim((string) $validated[$key]);
            if (!str_starts_with($url, '/') || str_starts_with($url, '//')) {
                $errors[$key] = ["You must prefix {$label} with a forward slash (/)."];
            }
        }

        if (!$errors) {
            return null;
        }

        return response()->json([
            'status'  => false,
            'message' => reset($errors)[0],
            'errors'  => $errors,
        ], 422);
    }

    /** 422 for a redirect that points to itself or closes a loop, else null. */
    private function redirectLoopResponse($storeId, string $oldUrl, ?string $newUrl, ?int $ignoreId = null): ?\Illuminate\Http\JsonResponse
    {
        $message = Redirect::loopError($storeId, $oldUrl, $newUrl, $ignoreId);

        return $message === null ? null : response()->json([
            'status'  => false,
            'message' => $message,
            'errors'  => ['newUrl' => [$message]],
        ], 422);
    }

    /** Whether a Domain cell of an import file is this store's domain (scheme, "www." and case ignored). */
    private function isStoreDomain(string $domain): bool
    {
        $host = fn (?string $value) => preg_replace('/^www\./', '', strtolower((string) parse_url(
            preg_match('#^https?://#i', (string) $value) ? (string) $value : 'https://' . $value,
            PHP_URL_HOST
        )));

        return $host($domain) !== '' && $host($domain) === $host($this->getDomain());
    }

    /** Export files are private: a link that works for 15 minutes, never a public file. */
    private function exportDownloadUrl(?string $path): ?string
    {
        if (!$path) {
            return null;
        }

        return \Illuminate\Support\Facades\URL::temporarySignedRoute(
            'redirect-exports.download',
            now()->addMinutes(15),
            ['file' => \Illuminate\Support\Facades\Crypt::encryptString($path)]
        );
    }

    /** GET /api/redirect-exports/download?file=...&expires=...&signature=... */
    public function downloadRedirectExport(Request $request)
    {
        try {
            $path = \Illuminate\Support\Facades\Crypt::decryptString((string) $request->query('file'));
        } catch (\Throwable) {
            abort(404);
        }
        // Exports made before they were private are still on S3.
        $disk = str_starts_with($path, self::EXPORT_FOLDER . '/') ? self::EXPORT_DISK : 's3';
        if (!str_contains($path, 'redirect') || str_contains($path, '..') || !Storage::disk($disk)->exists($path)) {
            return response()->json(['status' => false, 'message' => 'Export file not found.'], 404);
        }

        return Storage::disk($disk)->download($path, basename($path), ['Content-Type' => 'text/csv', 'Cache-Control' => 'no-store']);
    }

    /**
     * ===================== PRODUCT URL SETTINGS =====================
     */
    public function updateProduct(Request $request)
    {
        $storeId = $this->getStoreId();

        $validated = $request->validate([
            'format_type' => ['required', Rule::in([
                'seo_optimized_short',
                'seo_optimized_long',
                'seo_optimized_category',
                'custom'
            ])],
            'custom_format' => 'required_if:format_type,custom|nullable|string|max:500',
        ]);

        // %title% check karo
        if ($validated['format_type'] === 'custom' && !empty($validated['custom_format'])) {
            if (str_contains($validated['custom_format'], '%title%')) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Use %productname% instead of %title%. Available placeholders: %productname%, %sku%, %category%, %id%',
                ], 400);
            }
        }

        $setting = UrlSetting::updateOrCreate(
            ['store_id' => $storeId, 'entity_type' => 'product'],
            [
                'format_type'   => $validated['format_type'],
                'custom_format' => $validated['format_type'] === 'custom'
                    ? $validated['custom_format']
                    : null,
            ]
        );

        return response()->json([
            'status'  => true,
            'message' => 'Product URL settings updated successfully',
            'data'    => $setting
        ]);
    }

    /**
     * ===================== CATEGORY URL SETTINGS =====================
     */
    public function updateCategory(Request $request)
    {
        $storeId = $this->getStoreId();

        $validated = $request->validate([
            'format_type' => ['required', Rule::in([
                'seo_optimized_short',
                'seo_optimized_long',
                'custom'
            ])],
            'custom_format' => 'required_if:format_type,custom|nullable|string|max:500',
        ]);

        $setting = UrlSetting::updateOrCreate(
            ['store_id' => $storeId, 'entity_type' => 'category'],
            [
                'format_type'   => $validated['format_type'],
                'custom_format' => $validated['format_type'] === 'custom'
                    ? $validated['custom_format']
                    : null,
            ]
        );

        return response()->json([
            'status'  => true,
            'message' => 'Category URL settings updated successfully',
            'data'    => $setting
        ]);
    }

    /**
     * ===================== WEB PAGE URL SETTINGS =====================
     */
    public function updateWebpage(Request $request)
    {
        $storeId = $this->getStoreId();

        $validated = $request->validate([
            'format_type' => ['required', Rule::in([
                'seo_optimized_short',
                'seo_optimized_long',
                'custom'
            ])],
            'custom_format' => 'required_if:format_type,custom|nullable|string|max:500',
        ]);

        $setting = UrlSetting::updateOrCreate(
            ['store_id' => $storeId, 'entity_type' => 'webpage'],
            [
                'format_type'   => $validated['format_type'],
                'custom_format' => $validated['format_type'] === 'custom'
                    ? $validated['custom_format']
                    : null,
            ]
        );

        return response()->json([
            'status'  => true,
            'message' => 'Web Page URL settings updated successfully',
            'data'    => $setting
        ]);
    }

    /**
     * Current settings dekhne ke liye
     */
    public function show(string $entity)
    {
        $storeId = $this->getStoreId();

        if (!in_array($entity, ['product', 'category', 'webpage'])) {
            return response()->json(['status' => false, 'message' => 'Invalid entity'], 400);
        }

        $setting = UrlSetting::where('store_id', $storeId)
            ->where('entity_type', $entity)
            ->first();

        return response()->json([
            'status' => true,
            'data'   => $setting ?? [
                'format_type'   => 'seo_optimized_short',
                'custom_format' => null
            ]
        ]);
    }

    /**
     * ===================== BULK UPDATE PRODUCT =====================
     */
    public function bulkUpdateProductUrls(Request $request)
    {
        $storeId = $this->getStoreId();

        $validated = $request->validate([
            'updateAll'       => 'required|boolean',
            'createRedirects' => 'required|boolean',
        ]);

        if (!$validated['createRedirects']) {
            return response()->json(['status' => true, 'message' => 'Redirects creation skipped.']);
        }

        $setting = UrlSetting::where('store_id', $storeId)->where('entity_type', 'product')->first();
        if (!$setting) {
            return response()->json(['status' => false, 'message' => 'Product URL setting not found.'], 400);
        }

        $total = Product::where('store_id', $storeId)->count();
        if ($total === 0) {
            return response()->json(['status' => true, 'message' => 'No products found.', 'created' => 0]);
        }

        $progressKey = 'url_redirect_' . 's' . (int) $storeId . '_' . Str::uuid(); // bound to this store

        Cache::put($progressKey, [
            'current' => 0,
            'total'   => $total,
            'created' => 0,
            'status'  => 'queued',
        ], 7200);

        dispatch(new BulkCreateProductRedirects(
            $storeId,
            $progressKey,
            $setting->toArray(),
            current_store_hash(), // the job reconnects with this store's own credentials
            $this->getDomain(),
            'dynamic',
            (bool) $validated['updateAll']
        ))->onQueue('imports');

        return response()->json([
            'status'       => true,
            'message'      => 'Redirect creation started.',
            'progress_key' => $progressKey,
            'total'        => $total,
        ]);
    }

    public function bulkUpdateCategoryUrls(Request $request)
    {
        $storeId = $this->getStoreId();

        $validated = $request->validate([
            'updateAll'       => 'required|boolean',
            'createRedirects' => 'required|boolean',
        ]);

        if (!$validated['createRedirects']) {
            return response()->json(['status' => true, 'message' => 'Redirects creation skipped.']);
        }

        $setting = UrlSetting::where('store_id', $storeId)->where('entity_type', 'category')->first();
        if (!$setting) {
            return response()->json(['status' => false, 'message' => 'Category URL setting not found.'], 400);
        }

        $total = Category::where('store_id', $storeId)->count();
        if ($total === 0) {
            return response()->json(['status' => true, 'message' => 'No categories found.', 'created' => 0]);
        }

        $progressKey = 'url_redirect_cat_' . 's' . (int) $storeId . '_' . Str::uuid(); // bound to this store

        Cache::put($progressKey, [
            'current' => 0,
            'total'   => $total,
            'created' => 0,
            'status'  => 'queued',
        ], 7200);

        dispatch(new BulkCreateCategoryRedirects(
            $storeId,
            $progressKey,
            $setting->toArray(),
            current_store_hash(), // the job reconnects with this store's own credentials
            $this->getDomain(),
            'dynamic',
            (bool) $validated['updateAll']
        ))->onQueue('imports');

        return response()->json([
            'status'       => true,
            'message'      => 'Category redirect creation started.',
            'progress_key' => $progressKey,
            'total'        => $total,
        ]);
    }

    public function bulkUpdateWebpageUrls(Request $request)
    {
        $storeId = $this->getStoreId();

        $validated = $request->validate([
            'updateAll'       => 'required|boolean',
            'createRedirects' => 'required|boolean',
        ]);

        if (!$validated['createRedirects']) {
            return response()->json(['status' => true, 'message' => 'Redirects creation skipped.']);
        }

        $setting = UrlSetting::where('store_id', $storeId)->where('entity_type', 'webpage')->first();
        if (!$setting) {
            return response()->json(['status' => false, 'message' => 'Web Page URL setting not found.'], 400);
        }

        $total = WebPage::where('store_id', $storeId)->count();
        if ($total === 0) {
            return response()->json(['status' => true, 'message' => 'No web pages found.', 'created' => 0]);
        }

        $progressKey = 'url_redirect_page_' . 's' . (int) $storeId . '_' . Str::uuid(); // bound to this store

        Cache::put($progressKey, [
            'current' => 0,
            'total'   => $total,
            'created' => 0,
            'status'  => 'queued',
        ], 7200);

        dispatch(new BulkCreateWebpageRedirects(
            $storeId,
            $progressKey,
            $setting->toArray(),
            current_store_hash(), // the job reconnects with this store's own credentials
            $this->getDomain(),
            'dynamic',
            (bool) $validated['updateAll']
        ))->onQueue('imports');

        return response()->json([
            'status'       => true,
            'message'      => 'Web Page redirect creation started.',
            'progress_key' => $progressKey,
            'total'        => $total,
        ]);
    }

    /**
     * Progress keys carry the store that started the job; another store's
     * admin cannot read or cancel it, even holding the key.
     */
    private function isOwnProgressKey($progressKey): bool
    {
        return is_string($progressKey)
            && preg_match('/^url_redirect(_cat|_page)?_s' . (int) current_store_id() . '_[0-9a-f-]{36}$/', $progressKey) === 1;
    }

    public function bulkUpdateProgress($progressKey)
    {
        if (!$this->isOwnProgressKey($progressKey)) {
            return response()->json(['status' => 'unknown', 'message' => 'Progress not found.'], 404);
        }

        $progress = Cache::get($progressKey, [
            'current' => 0,
            'total'   => 0,
            'created' => 0,
            'status'  => 'unknown',
        ]);

        // Message
        $message = null;
        switch ($progress['status']) {
            case 'queued':
                $message = 'Waiting to start...';
                break;
            case 'processing':
                $message = "Processing {$progress['current']} of {$progress['total']}...";
                break;
            case 'completed':
                $message = $progress['created'] === 0
                    ? 'No updates needed. All URLs are already up to date.'
                    : "Completed. {$progress['created']} redirect(s) created.";
                break;
            case 'cancelled':
                $message = 'Process was cancelled.';
                break;
            case 'failed':
                $message = 'Process failed.';
                break;
        }

        $progress['message'] = $message;

        return response()->json($progress);
    }


    public function cancelBulkUpdate(Request $request)
    {
        $progressKey = $request->input('progress_key');

        if (!$progressKey) {
            return response()->json(['status' => false, 'message' => 'Progress key is required.'], 400);
        }
        if (!$this->isOwnProgressKey($progressKey)) {
            return response()->json(['status' => false, 'message' => 'Progress not found.'], 404);
        }

        Cache::put($progressKey . '_cancel', true, 7200);

        return response()->json([
            'status'  => true,
            'message' => 'Cancel requested.',
        ]);
    }

    // ===================== REDIRECTS CRUD =====================

    public function redirectsSettingGetData(Request $request)
    {
        try {
            $storeId = current_store_id();
            if (!$storeId) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Store not selected or token invalid.',
                ], 400);
            }

            $perPage       = $request->query('perPage', 50);
            $search        = trim((string) $request->query('search', ''));
            $sortBy        = $request->query('sortBy', 'created_at');
            $sortDirection = $request->query('sortDirection', 'desc');

            // Sirf old_url aur redirect_type allowed
            $allowedSort = ['old_url', 'redirect_type'];
            if (!in_array($sortBy, $allowedSort)) {
                $sortBy = 'created_at';
            }
            $sortDirection = strtolower($sortDirection) === 'asc' ? 'asc' : 'desc';

            $query = Redirect::where('store_id', $storeId);

            if ($search !== '') {
                $query->where(function ($q) use ($search) {
                    $q->where('old_url', 'like', "%{$search}%")
                        ->orWhere('new_url', 'like', "%{$search}%")
                        ->orWhere('entity_type', 'like', "%{$search}%")
                        ->orWhere('redirect_type', 'like', "%{$search}%");
                });
            }

            $total = $query->count();
            $redirects = $query->orderBy($sortBy, $sortDirection)->paginate($perPage);

            $data = $redirects->getCollection()->map(function ($redirect) {
                return [
                    'id'           => $redirect->id,
                    'storeId'      => $redirect->store_id,
                    'productId'    => $redirect->product_id,
                    'entityId'     => $redirect->entity_id,
                    'entityType'   => $redirect->entity_type,
                    'redirectType' => $redirect->redirect_type ?? 'dynamic',
                    'domain'       => $redirect->domain ?? $this->getDomain(),
                    'oldUrl'       => $redirect->old_url,
                    'newUrl'       => $redirect->new_url,
                    'isActive'     => (bool) $redirect->is_active,
                    'createdAt'    => $redirect->created_at,
                    'updatedAt'    => $redirect->updated_at,
                ];
            });

            return response()->json([
                'status'      => true,
                'message'     => 'Redirects retrieved successfully',
                'total'       => $total,
                'count'       => $redirects->count(),
                'perPage'     => $redirects->perPage(),
                'currentPage' => $redirects->currentPage(),
                'totalPages'  => $redirects->lastPage(),
                'data'        => $data,
            ], 200);
        } catch (\Exception $e) {
            Log::error('Error fetching redirects: ' . $e->getMessage());
            return response()->json([
                'status'  => false,
                'message' => 'Failed to retrieve redirects',
            ], 500);
        }
    }
    public function storeRedirect(Request $request)
    {
        try {
            $storeId = $this->getStoreId();

            $validated = $request->validate([
                'oldUrl'       => 'required|string|max:255',
                'redirectType' => 'required|in:manual,dynamic',
                'newUrl'       => 'required_if:redirectType,manual|nullable|string|max:500',
                'entityType'   => 'required_if:redirectType,dynamic|nullable|in:product,brand,category,page,blog_post,webpage',
                'entityId'     => 'required_if:redirectType,dynamic|nullable|integer',
                'isActive'     => 'sometimes|boolean',
            ]);

            if ($urlError = $this->validateRedirectPaths($validated, $validated['redirectType'])) {
                return $urlError;
            }

            if (Redirect::where('store_id', $storeId)->where('old_url', $validated['oldUrl'])->exists()) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Old URL already exists for this store.',
                ], 422);
            }

            $newUrl = $validated['newUrl'] ?? null;

            if ($validated['redirectType'] === 'dynamic') {
                $newUrl = $this->generateDynamicUrl($validated['entityType'], $validated['entityId'], $storeId);
                if (!$newUrl) {
                    return response()->json([
                        'status'  => false,
                        'message' => 'Selected item not found or URL could not be generated.',
                    ], 404);
                }
            }

            if ($loop = $this->redirectLoopResponse($storeId, $validated['oldUrl'], $newUrl)) {
                return $loop;
            }

            $redirect = Redirect::create([
                'store_id'      => $storeId,
                'product_id'    => ($validated['entityType'] ?? null) === 'product' ? ($validated['entityId'] ?? null) : null,
                'entity_id'     => $validated['entityId'] ?? null,
                'entity_type'   => $validated['entityType'] ?? ($validated['redirectType'] === 'manual' ? 'manual' : 'unknown'),
                'redirect_type' => $validated['redirectType'],
                'domain'        => $this->getDomain(),
                'old_url'       => $validated['oldUrl'],
                'new_url'       => $newUrl,
                'is_active'     => $validated['isActive'] ?? true,
            ]);

            return response()->json([
                'status'  => true,
                'message' => 'Redirect created successfully',
                'data'    => [
                    'id'           => $redirect->id,
                    'storeId'      => $redirect->store_id,
                    'productId'    => $redirect->product_id,
                    'entityId'     => $redirect->entity_id,
                    'entityType'   => $redirect->entity_type,
                    'redirectType' => $redirect->redirect_type,
                    'domain'       => $redirect->domain,
                    'oldUrl'       => $redirect->old_url,
                    'newUrl'       => $redirect->new_url,
                    'isActive'     => (bool) $redirect->is_active,
                    'createdAt'    => $redirect->created_at,
                    'updatedAt'    => $redirect->updated_at,
                ],
            ], 201);
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw $e; // 422 with the field errors
        } catch (\Exception $e) {
            Log::error('Create Redirect Error: ' . $e->getMessage());
            return response()->json([
                'status'  => false,
                'message' => 'Failed to create redirect',
            ], 500);
        }
    }

    public function showRedirect($id)
    {
        try {
            $storeId = $this->getStoreId();
            $redirect = Redirect::where('store_id', $storeId)->find($id);

            if (!$redirect) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Redirect not found',
                ], 404);
            }

            $data = [
                'id'           => $redirect->id,
                'storeId'      => $redirect->store_id,
                'productId'    => $redirect->product_id,
                'entityId'     => $redirect->entity_id,
                'entityType'   => $redirect->entity_type,
                'redirectType' => $redirect->redirect_type,
                'domain'       => $redirect->domain,
                'oldUrl'       => $redirect->old_url,
                'newUrl'       => $redirect->new_url,
                'isActive'     => (bool) $redirect->is_active,
                'createdAt'    => $redirect->created_at,
                'updatedAt'    => $redirect->updated_at,
                'image'        => null,
                'entity'       => null,
            ];

            // Product — sirf image
            if ($redirect->entity_type === 'product' && $redirect->entity_id) {
                $product = Product::with(['images'])
                    ->where('store_id', $storeId)
                    ->find($redirect->entity_id);

                if ($product && $product->images) {
                    $data['image'] = $product->images->map(function ($img) {
                        $url = Storage::disk('s3')->url($img->path);
                        return [
                            'path'        => $url,
                            'url'         => $url,
                            'isPrimary'   => (int) $img->is_primary,
                            'store_id'    => $img->store_id,
                            'altText'     => $img->alt_text,
                            'description' => $img->description,
                        ];
                    });
                }
            }

            // Category — sirf name, slug, image
            if ($redirect->entity_type === 'category' && $redirect->entity_id) {
                $category = Category::where('store_id', $storeId)->find($redirect->entity_id);

                if ($category) {
                    $data['entity'] = [
                        'id'    => $category->id,
                        'name'  => $category->name,
                        'slug'  => $category->slug,
                        'image' => $category->image ? Storage::disk('s3')->url($category->image) : null,
                    ];
                }
            }

            // Webpage — sirf pageName, slugWithUrl
            if (in_array($redirect->entity_type, ['webpage', 'page']) && $redirect->entity_id) {
                $page = WebPage::where('store_id', $storeId)->find($redirect->entity_id);

                if ($page) {
                    $data['entity'] = [
                        'id'          => $page->id,
                        'pageName'    => $page->page_name,
                        'slugWithUrl' => $page->slugWithUrl,
                    ];
                }
            }

            return response()->json([
                'status' => true,
                'data'   => $data,
            ]);
        } catch (\Exception $e) {
            Log::error('Show Redirect Error: ' . $e->getMessage());
            return response()->json([
                'status'  => false,
                'message' => 'Failed to fetch redirect',
            ], 500);
        }
    }

    public function updateRedirect(Request $request, $id)
    {
        try {
            $storeId  = $this->getStoreId();
            $redirect = Redirect::where('store_id', $storeId)->find($id);

            if (!$redirect) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Redirect not found',
                ], 404);
            }

            $validated = $request->validate([
                'oldUrl'       => 'sometimes|required|string|max:255',
                'redirectType' => 'sometimes|required|in:manual,dynamic',
                'newUrl'       => 'nullable|string|max:500',
                'entityType'   => 'nullable|in:product,brand,category,page,blog_post,webpage',
                'entityId'     => 'nullable|integer',
                'isActive'     => 'sometimes|boolean',
            ]);

            if ($urlError = $this->validateRedirectPaths($validated, $validated['redirectType'] ?? $redirect->redirect_type)) {
                return $urlError;
            }

            if (isset($validated['oldUrl']) && $validated['oldUrl'] !== $redirect->old_url) {
                $exists = Redirect::where('store_id', $storeId)
                    ->where('old_url', $validated['oldUrl'])
                    ->where('id', '!=', $id)
                    ->exists();

                if ($exists) {
                    return response()->json([
                        'status'  => false,
                        'message' => 'Old URL already exists for this store.',
                    ], 422);
                }
            }

            $redirectType = $validated['redirectType'] ?? $redirect->redirect_type;
            $entityType   = $validated['entityType'] ?? $redirect->entity_type;
            $entityId     = $validated['entityId'] ?? $redirect->entity_id;
            $newUrl       = $validated['newUrl'] ?? $redirect->new_url;

            if ($redirectType === 'dynamic' && isset($validated['entityType'], $validated['entityId'])) {
                $generated = $this->generateDynamicUrl($validated['entityType'], $validated['entityId'], $storeId);
                if ($generated) {
                    $newUrl = $generated;
                }
            }

            if (($validated['isActive'] ?? $redirect->is_active)
                && ($loop = $this->redirectLoopResponse($storeId, $validated['oldUrl'] ?? $redirect->old_url, $newUrl, (int) $redirect->id))) {
                return $loop;
            }

            // Redirect jis connection (tenant DB) par hai, web_pages bhi wahi hai.
            $connection = DB::connection($redirect->getConnectionName());
            $webPageUpdated = false;

            $connection->transaction(function () use (
                $connection,
                $redirect,
                $validated,
                $redirectType,
                $entityType,
                $entityId,
                $newUrl,
                $storeId,
                &$webPageUpdated
            ) {
                $redirect->update([
                    'old_url'       => $validated['oldUrl'] ?? $redirect->old_url,
                    'redirect_type' => $redirectType,
                    'entity_type'   => $entityType,
                    'entity_id'     => $entityId,
                    'product_id'    => $entityType === 'product' ? $entityId : $redirect->product_id,
                    'domain'        => $this->getDomain(),
                    'new_url'       => $newUrl,
                    'is_active'     => $validated['isActive'] ?? $redirect->is_active,
                ]);

                // Page redirect ho to web_pages ki row ka slugWithUrl bhi update karo.
                if (in_array($entityType, ['page', 'webpage'], true) && $entityId && $newUrl) {
                    $affected = $connection->table('web_pages')
                        ->where('id', $entityId)
                        ->where('store_id', $storeId)
                        ->update([
                            'slugWithUrl' => $newUrl,
                            'updated_at'    => now(),
                        ]);

                    $webPageUpdated = $affected > 0;
                }
            });

            $fresh = $redirect->fresh();

            return response()->json([
                'status'  => true,
                'message' => 'Redirect updated successfully',
                'data'    => [
                    'id'             => $fresh->id,
                    'storeId'        => $fresh->store_id,
                    'productId'      => $fresh->product_id,
                    'entityId'       => $fresh->entity_id,
                    'entityType'     => $fresh->entity_type,
                    'redirectType'   => $fresh->redirect_type,
                    'domain'         => $fresh->domain,
                    'oldUrl'         => $fresh->old_url,
                    'newUrl'         => $fresh->new_url,
                    'isActive'       => (bool) $fresh->is_active,
                    'webPageUpdated' => $webPageUpdated,
                    'createdAt'      => $fresh->created_at,
                    'updatedAt'      => $fresh->updated_at,
                ],
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw $e; // Laravel khud 422 response bhejega
        } catch (\Throwable $e) {
            Log::error('Update Redirect Error: ' . $e->getMessage(), [
                'redirect_id' => $id,
            ]);

            return response()->json([
                'status'  => false,
                'message' => 'Failed to update redirect',
            ], 500);
        }
    }

    public function destroyRedirect($id)
    {
        try {
            $storeId = $this->getStoreId();
            $redirect = Redirect::where('store_id', $storeId)->find($id);

            if (!$redirect) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Redirect not found',
                ], 404);
            }

            $redirect->delete();

            return response()->json([
                'status'  => true,
                'message' => 'Redirect deleted successfully',
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Failed to delete redirect',
            ], 500);
        }
    }

    private function generateDynamicUrl(string $entityType, int $entityId, int $storeId): ?string
    {
        switch ($entityType) {
            case 'product':
                $product = Product::where('id', $entityId)
                    ->where('store_id', $storeId)
                    ->first();

                if (!$product) return null;

                // Dynamic link = the product's real current URL, when it has one.
                // (Building it from the URL setting could point to a URL where the
                // product does not live, e.g. after a custom format or a manual edit.)
                $currentUrl = ProductSeo::where('product_id', $entityId)
                    ->where('store_id', $storeId)
                    ->value('product_url');

                if (!empty($currentUrl)) {
                    return '/' . ltrim($currentUrl, '/');
                }

                // UrlSetting se format lo
                $setting = UrlSetting::where('store_id', $storeId)
                    ->where('entity_type', 'product')
                    ->first();

                if (!$setting) {
                    // Fallback to ProductSeo
                    $seo = ProductSeo::where('product_id', $entityId)->first();
                    return $seo?->product_url ? '/' . ltrim($seo->product_url, '/') : null;
                }

                return $this->generateProductUrlFromSetting($product, $setting);

            case 'category':
                $category = Category::where('id', $entityId)->where('store_id', $storeId)->first();
                if (!$category) return null;

                $setting = UrlSetting::where('store_id', $storeId)
                    ->where('entity_type', 'category')
                    ->first();

                return $setting
                    ? $this->generateCategoryUrlFromSetting($category, $setting)
                    : ('/' . ltrim($category->slug ?? '', '/') . '/');

            case 'webpage':
            case 'page':
                $page = WebPage::where('id', $entityId)->where('store_id', $storeId)->first();
                if (!$page) return null;

                $setting = UrlSetting::where('store_id', $storeId)
                    ->where('entity_type', 'webpage')
                    ->first();

                return $setting
                    ? $this->generateWebpageUrlFromSetting($page, $setting)
                    : ($page->page_url ?? ('/' . Str::slug($page->page_name) . '/'));

            default:
                return null;
        }
    }

    private function generateProductUrlFromSetting($product, $setting): string
    {
        $format = $setting->format_type;
        $custom = $setting->custom_format;
        $productName = Str::slug($product->name ?? '');
        $sku = $product->sku ?? '';

        // First category lo (category_product table se)
        $categorySlug = '';

        // Pivot table se first category_id lo
        $categoryProduct = DB::table('category_product')
            ->where('product_id', $product->id)
            ->orderBy('id', 'asc')
            ->first();

        if ($categoryProduct && $categoryProduct->category_id) {
            $category = Category::find($categoryProduct->category_id);
            if ($category) {
                $categorySlug = $category->slug ?? Str::slug($category->name ?? '');
            }
        }
        // Fallback: products.category_id
        elseif ($product->category_id) {
            $category = Category::find($product->category_id);
            if ($category) {
                $categorySlug = $category->slug ?? Str::slug($category->name);
            }
        }

        switch ($format) {
            case 'seo_optimized_short':
                return '/' . $productName . '/';

            case 'seo_optimized_long':
                return '/products/' . $productName . '.html';

            case 'seo_optimized_category':
                if ($categorySlug) {
                    return '/' . $categorySlug . '/' . $productName . '/';
                }
                return '/' . $productName . '/';

            case 'custom':
                if (empty($custom)) return '/' . $productName . '/';

                $url = str_replace(
                    ['%productname%', '%sku%', '%id%', '%category%', '%categoryname%', '%parent%'],
                    [$productName, $sku, $product->id, $categorySlug, $categorySlug, $categorySlug],
                    $custom
                );

                if (!str_starts_with($url, '/')) $url = '/' . $url;
                if (!str_ends_with($url, '/') && !str_contains($url, '.')) $url .= '/';
                return $url;

            default:
                return '/' . $productName . '/';
        }
    }

    private function generateCategoryUrlFromSetting($category, $setting): string
    {
        $format = $setting->format_type;
        $custom = $setting->custom_format;
        $categoryName = Str::slug($category->name ?? '');

        $parentName = '';
        if ($category->parent_id) {
            $parent = Category::find($category->parent_id);
            if ($parent) {
                $parentName = Str::slug($parent->name ?? '');
            }
        }

        switch ($format) {
            case 'seo_optimized_short':
                return '/' . $categoryName . '/';
            case 'seo_optimized_long':
                return '/categories/' . $categoryName . '.html';
            case 'custom':
                if (empty($custom)) return '/' . $categoryName . '/';
                $url = str_replace(
                    ['%categoryname%', '%parent%', '%id%'],
                    [$categoryName, $parentName, $category->id],
                    $custom
                );
                if (!str_starts_with($url, '/')) $url = '/' . $url;
                if (!str_ends_with($url, '/') && !str_contains($url, '.')) $url .= '/';
                return $url;
            default:
                return '/' . $categoryName . '/';
        }
    }

    private function generateWebpageUrlFromSetting($page, $setting): string
    {
        return app(\App\Services\WebPageUrl::class)->fromFormat(
            $setting->format_type, $setting->custom_format, $page->store_id, (string) $page->page_name, $page->parent_page, $page->id
        );
    }

    public function importRedirects(Request $request)
    {
        try {
            $storeId = $this->getStoreId();

            $request->validate([
                'file' => 'required|file|mimes:csv,txt|max:10240',
            ]);

            $file = $request->file('file');
            $handle = fopen($file->getRealPath(), 'r');

            fgetcsv($handle); // skip header (row 1)

            $imported = 0;
            $skipped  = 0;
            $errors   = []; // [{row: X, message: "..."}]
            $rowNum   = 1; // header is row 1

            while (($row = fgetcsv($handle)) !== false) {
                $rowNum++; // data starts at row 2

                $domain    = trim($row[0] ?? '');
                $oldPath   = trim($row[1] ?? '');
                $manualUrl = trim($row[2] ?? '');
                $dynType   = trim($row[3] ?? '');
                $dynId     = trim($row[4] ?? '');

                if (empty($oldPath)) {
                    $skipped++;
                    $errors[] = ['row' => $rowNum, 'message' => 'Old Path is empty'];
                    continue;
                }

                if (!str_starts_with($oldPath, '/')) {
                    $oldPath = '/' . $oldPath;
                }

                if ($domain !== '' && !$this->isStoreDomain($domain)) {
                    $skipped++;
                    $errors[] = ['row' => $rowNum, 'message' => "The domain does not belong to this store: {$domain}"];
                    continue;
                }

                if (Redirect::where('store_id', $storeId)->where('old_url', $oldPath)->exists()) {
                    $skipped++;
                    $errors[] = ['row' => $rowNum, 'message' => "Already exists: {$oldPath}"];
                    continue;
                }

                $redirectType = 'manual';
                $newUrl       = $manualUrl;
                $entityType   = 'manual';
                $entityId     = null;
                $productId    = null;

                if (!empty($dynType) && !empty($dynId)) {
                    $redirectType = 'dynamic';
                    $entityType   = strtolower($dynType);
                    $entityId     = (int) $dynId;
                    $productId    = ($entityType === 'product') ? $entityId : null;

                    $newUrl = $this->generateDynamicUrl($entityType, $entityId, $storeId);

                    if (!$newUrl) {
                        $skipped++;
                        $errors[] = ['row' => $rowNum, 'message' => "Dynamic target not found: {$oldPath} (Type: {$dynType}, ID: {$dynId})"];
                        continue;
                    }
                }

                if ($redirectType === 'manual') {
                    if (empty($newUrl)) {
                        $skipped++;
                        $errors[] = ['row' => $rowNum, 'message' => "No destination for: {$oldPath}"];
                        continue;
                    }
                    if (!str_starts_with($newUrl, '/')) {
                        $newUrl = '/' . $newUrl;
                    }
                }

                if ($loopError = Redirect::loopError($storeId, $oldPath, $newUrl)) {
                    $skipped++;
                    $errors[] = ['row' => $rowNum, 'message' => "{$loopError} ({$oldPath})"];
                    continue;
                }

                Redirect::create([
                    'store_id'      => $storeId,
                    'product_id'    => $productId,
                    'entity_id'     => $entityId,
                    'entity_type'   => $entityType,
                    'redirect_type' => $redirectType,
                    'domain'        => $this->getDomain(),
                    'old_url'       => $oldPath,
                    'new_url'       => $newUrl,
                    'is_active'     => true,
                ]);

                $imported++;
            }

            fclose($handle);

            // Activity Log with row-wise errors
            $log = RedirectActivityLog::create([
                'store_id'      => $storeId,
                'type'          => 'import',
                'total_items'   => $imported + $skipped,
                'successful'    => $imported,
                'errors'        => $skipped,
                'status'        => 'complete',
                'file_name'     => $file->getClientOriginalName(),
                'error_message' => !empty($errors) ? json_encode($errors) : null,
            ]);

            return response()->json([
                'status'   => true,
                'message'  => 'Import completed successfully',
                'imported' => $imported,
                'skipped'  => $skipped,
                'errors'   => $errors,
                'log_id'   => $log->id,
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw $e; // 422: no file, or not a CSV
        } catch (\Exception $e) {
            Log::error('Redirect Import Error: ' . $e->getMessage());

            RedirectActivityLog::create([
                'store_id'      => $this->getStoreId(),
                'type'          => 'import',
                'status'        => 'failed',
                'errors'        => 1,
                'error_message' => json_encode([['row' => null, 'message' => $e->getMessage()]]),
            ]);

            return response()->json([
                'status'  => false,
                'message' => 'Import failed',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    public function exportRedirects(Request $request)
    {
        try {
            $storeId = $this->getStoreId();
            $legacyStoreId = current_legacy_store_id();
            if (!$legacyStoreId) return response()->json(['status' => false, 'message' => 'Store storage identity is unavailable.'], 422);
            $includeDynamicUrl = $request->boolean('exportDynamicUrls', false);

            $redirects = Redirect::where('store_id', $storeId)->orderBy('id')->get();

            if ($redirects->isEmpty()) {
                return response()->json([
                    'status'  => false,
                    'message' => 'No redirects found to export.',
                ], 404);
            }

            $csv = $this->generateRedirectsCsv($redirects, $includeDynamicUrl);

            $fileName = 'Redirect-Export-' . Str::random(10) . '-' . now()->format('YmdHis') . '.csv';

            try {
                $s3Path = self::EXPORT_FOLDER . "/{$legacyStoreId}/{$fileName}";
                if (!Storage::disk(self::EXPORT_DISK)->put($s3Path, $csv)) {
                    throw new \RuntimeException('The export could not be saved.');
                }
            } catch (\Throwable $uploadError) {
                return response()->json([
                    'status'  => false,
                    'message' => 'The export could not be saved.',
                ], 500);
            }

            $downloadUrl = $this->exportDownloadUrl($s3Path);

            $log = RedirectActivityLog::create([
                'store_id'     => $storeId,
                'type'         => 'export',
                'total_items'  => $redirects->count(),
                'successful'   => $redirects->count(),
                'errors'       => 0,
                'status'       => 'complete',
                'file_name'    => $fileName,
                's3_path'      => $s3Path,
            ]);

            return response()->json([
                'status'       => true,
                'message'      => 'Export completed successfully',
                'total'        => $redirects->count(),
                'file_name'    => $fileName,
                'download_url' => $downloadUrl,
                's3_path'      => $s3Path,
                'log_id'       => $log->id,
            ]);
        } catch (\Exception $e) {
            Log::error('Export Error: ' . $e->getMessage());

            RedirectActivityLog::create([
                'store_id'      => $this->getStoreId(),
                'type'          => 'export',
                'status'        => 'failed',
                'errors'        => 1,
                'error_message' => $e->getMessage(),
            ]);

            return response()->json([
                'status'  => false,
                'message' => 'Export failed',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    private function generateRedirectsCsv($redirects, bool $includeDynamicUrl): string
    {
        $handle = fopen('php://temp', 'r+');

        $headers = [
            'Domain',
            'Old Path',
            'Manual URL/Path',
            'Dynamic Target Type',
            'Dynamic Target ID',
        ];

        if ($includeDynamicUrl) {
            $headers[] = 'Dynamic Target URL (read-only)';
        }

        fputcsv($handle, $headers);

        foreach ($redirects as $redirect) {
            $row = [
                $redirect->domain ?? '',
                $redirect->old_url ?? '',
                $redirect->redirect_type === 'manual' ? ($redirect->new_url ?? '') : '',
                $redirect->redirect_type === 'dynamic' ? ucfirst($redirect->entity_type ?? '') : '',
                $redirect->redirect_type === 'dynamic' ? ($redirect->entity_id ?? '') : '',
            ];

            if ($includeDynamicUrl) {
                $fullUrl = '';
                if ($redirect->redirect_type === 'dynamic' && !empty($redirect->new_url)) {
                    $domain = rtrim($redirect->domain ?? $this->getDomain(), '/');
                    $path   = '/' . ltrim($redirect->new_url, '/');
                    $fullUrl = $domain . $path;
                }
                $row[] = $fullUrl;
            }

            fputcsv($handle, \App\Support\CsvSafe::row($row));
        }

        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }

    public function redirectActivityLogs(Request $request)
    {
        $storeId = $this->getStoreId();
        $perPage = $request->query('perPage', 10);

        $logs = RedirectActivityLog::where('store_id', $storeId)
            ->latest()
            ->paginate($perPage);

        $data = $logs->getCollection()->map(function ($log) {
            return [
                'id'           => $log->id,
                'dateFinished' => \App\Support\StoreFormat::dateTime($log->created_at, $log->store_id ?? null),
                'type'         => ucfirst($log->type),
                'totalItems'   => $log->total_items,
                'successful'   => $log->successful,
                'errors'       => $log->errors,
                'status'       => strtoupper($log->status),
                'fileName'     => $log->file_name,
                'downloadUrl'  => $this->exportDownloadUrl($log->s3_path),
            ];
        });

        return response()->json([
            'status'      => true,
            'total'       => $logs->total(),
            'perPage'     => $logs->perPage(),
            'currentPage' => $logs->currentPage(),
            'totalPages'  => $logs->lastPage(),
            'data'        => $data,
        ]);
    }

    public function redirectActivityLogDetail($id)
    {
        $storeId = $this->getStoreId();

        $log = RedirectActivityLog::where('store_id', $storeId)->find($id);

        if (!$log) {
            return response()->json(['status' => false, 'message' => 'Log not found'], 404);
        }

        // errorMessage ko array mein convert karo
        $errorMessage = null;
        if (!empty($log->error_message)) {
            $decoded = json_decode($log->error_message, true);
            $errorMessage = is_array($decoded) ? $decoded : [
                ['row' => null, 'message' => $log->error_message]
            ];
        }

        return response()->json([
            'status' => true,
            'data'   => [
                'id'           => $log->id,
                'dateFinished' => \App\Support\StoreFormat::dateTime($log->created_at, $log->store_id ?? null),
                'type'         => ucfirst($log->type),
                'totalItems'   => $log->total_items,
                'successful'   => $log->successful,
                'errors'       => $log->errors,
                'status'       => strtoupper($log->status),
                'fileName'     => $log->file_name,
                'downloadUrl'  => $this->exportDownloadUrl($log->s3_path),
                'errorMessage' => $errorMessage,
            ]
        ]);
    }

    public function bulkDeleteRedirects(Request $request)
    {
        try {
            $storeId = $this->getStoreId();

            $validated = $request->validate([
                'ids'   => 'required|array|min:1',
                'ids.*' => 'integer',
            ]);

            $ids = $validated['ids'];

            $deleted = Redirect::where('store_id', $storeId)
                ->whereIn('id', $ids)
                ->delete();

            // Activity Log
            RedirectActivityLog::create([
                'store_id'    => $storeId,
                'type'        => 'bulk_delete',
                'total_items' => count($ids),
                'successful'  => $deleted,
                'errors'      => count($ids) - $deleted,
                'status'      => 'complete',
            ]);

            return response()->json([
                'status'  => true,
                'message' => "{$deleted} redirect(s) deleted successfully",
                'deleted' => $deleted,
            ]);
        } catch (\Exception $e) {
            Log::error('Bulk Delete Error: ' . $e->getMessage());
            return response()->json([
                'status'  => false,
                'message' => 'Bulk delete failed',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    public function bulkExportRedirects(Request $request)
    {
        try {
            $storeId = $this->getStoreId();
            $legacyStoreId = current_legacy_store_id();
            if (!$legacyStoreId) return response()->json(['status' => false, 'message' => 'Store storage identity is unavailable.'], 422);

            $validated = $request->validate([
                'ids'               => 'required|array|min:1',
                'ids.*'             => 'integer',
                'exportDynamicUrls' => 'sometimes|boolean',
            ]);

            $ids = $validated['ids'];
            $includeDynamicUrl = $request->boolean('exportDynamicUrls', false);

            $redirects = Redirect::where('store_id', $storeId)
                ->whereIn('id', $ids)
                ->orderBy('id')
                ->get();

            if ($redirects->isEmpty()) {
                return response()->json([
                    'status'  => false,
                    'message' => 'No redirects found for selected IDs.',
                ], 404);
            }

            $csv = $this->generateRedirectsCsv($redirects, $includeDynamicUrl);

            $fileName = 'Redirect-Export-Selected-' . Str::random(8) . '-' . now()->format('YmdHis') . '.csv';

            try {
                $s3Path = self::EXPORT_FOLDER . "/{$legacyStoreId}/{$fileName}";
                if (!Storage::disk(self::EXPORT_DISK)->put($s3Path, $csv)) {
                    throw new \RuntimeException('The export could not be saved.');
                }
            } catch (\Throwable $uploadError) {
                return response()->json([
                    'status'  => false,
                    'message' => 'The export could not be saved.',
                ], 500);
            }

            $downloadUrl = $this->exportDownloadUrl($s3Path);

            // Activity Log
            $log = RedirectActivityLog::create([
                'store_id'     => $storeId,
                'type'         => 'bulk_export',
                'total_items'  => $redirects->count(),
                'successful'   => $redirects->count(),
                'errors'       => 0,
                'status'       => 'complete',
                'file_name'    => $fileName,
                's3_path'      => $s3Path,
            ]);

            return response()->json([
                'status'       => true,
                'message'      => 'Selected redirects exported successfully',
                'total'        => $redirects->count(),
                'file_name'    => $fileName,
                'download_url' => $downloadUrl,
                's3_path'      => $s3Path,
                'log_id'       => $log->id,
            ]);
        } catch (\Exception $e) {
            Log::error('Bulk Export Error: ' . $e->getMessage());
            return response()->json([
                'status'  => false,
                'message' => 'Bulk export failed',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }
}
