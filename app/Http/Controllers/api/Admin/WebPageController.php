<?php

namespace App\Http\Controllers\api\Admin;

use Exception;
use App\Models\WebPage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Controller;
use App\Http\Resources\WebPageResource;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\Rule;

class WebPageController extends Controller
{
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

            // Optional keyword search
            $keyword = trim((string) $request->query('keyword', ''));

            $query = WebPage::where('store_id', $storeId)
                ->where('is_page_visible', true)
                ->orderBy('id', 'desc');

            if ($keyword !== '') {
                $query->where('page_name', 'like', "%{$keyword}%");
            }

            $pages = $query->paginate($perPage, ['*'], 'page', $page);

            return response()->json([
                'status' => true,
                'message' => 'Web pages retrieved successfully',
                'data' => WebPageResource::collection($pages),
                'pagination' => [
                    'total' => $pages->total(),
                    'count' => $pages->count(),
                    'perPage' => $pages->perPage(),
                    'currentPage' => $pages->currentPage(),
                    'totalPages' => $pages->lastPage(),
                ]
            ]);
        } catch (Exception $e) {
            Log::error('Error fetching web pages: ' . $e->getMessage());

            return response()->json([
                'status' => false,
                'message' => 'Failed to retrieve pages',
                'error' => $e->getMessage()
            ], 500);
        }
    }
    public function dashboardIndex(Request $request)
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

            // Optional keyword search
            $keyword = trim((string) $request->query('keyword', ''));

            $query = WebPage::where('store_id', $storeId)
                ->orderBy('id', 'desc');

            if ($keyword !== '') {
                $query->where('page_name', 'like', "%{$keyword}%");
            }

            $pages = $query->paginate($perPage, ['*'], 'page', $page);

            return response()->json([
                'status' => true,
                'message' => 'Web pages retrieved successfully',
                'data' => WebPageResource::collection($pages),
                'pagination' => [
                    'total' => $pages->total(),
                    'count' => $pages->count(),
                    'perPage' => $pages->perPage(),
                    'currentPage' => $pages->currentPage(),
                    'totalPages' => $pages->lastPage(),
                ]
            ]);
        } catch (Exception $e) {
            Log::error('Error fetching web pages: ' . $e->getMessage());

            return response()->json([
                'status' => false,
                'message' => 'Failed to retrieve pages',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    public function show($id)
    {
        try {
            $storeId = current_store_id();

            if (!$storeId) {
                return response()->json([
                    'status' => false,
                    'message' => 'Store not selected or token invalid.'
                ], 400);
            }

            $page = WebPage::where('store_id', $storeId)->findOrFail($id);

            return response()->json([
                'status' => true,
                'message' => 'Web page retrieved successfully',
                'data' => new WebPageResource($page),
            ]);
        } catch (Exception $e) {
            Log::error('Error fetching web page: ' . $e->getMessage());

            return response()->json([
                'status' => false,
                'message' => 'Web page not found',
                'error' => $e->getMessage()
            ], 404);
        }
    }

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

            $validated = $request->validate([
                'pageName' => [
                    'required',
                    'string',
                    'max:255',
                    Rule::unique('web_pages', 'page_name')->where(function ($query) use ($storeId) {
                        return $query->where('store_id', $storeId);
                    }),
                ],

                'slugWithUrl' => 'required|string|max:500',

                'pageTitle' => 'nullable|string|max:255',
                'pageContent' => 'nullable|string',
                'pageType' => 'nullable',
                'templateLayoutFile' => 'nullable|string|max:255',
                'metaKeywords' => 'nullable|string|max:255',
                'metaDescription' => 'nullable|string|max:1000',
                'searchKeywords' => 'nullable|string|max:255',
                'displayAsHomePage' => 'boolean',
                'restrictToCustomersOnly' => 'boolean',
                'showInNavigation' => 'boolean',
                'isPageVisible' => 'boolean',
                'sortOrder' => 'nullable',
                'parentPage' => 'nullable',
                'link' => 'nullable|string|max:255',
                'emailQuestionsTo' => 'nullable|string|max:255',
                'showTheseFields' => 'nullable|array',
                'rawHtml' => 'nullable|string',
            ]);

            $data = [
                'store_id' => $storeId,
                'page_name' => $validated['pageName'] ?? null,
                'slugWithUrl' => $validated['slugWithUrl'] ?? null,
                'page_title' => $validated['pageTitle'] ?? null,
                'page_content' => $validated['pageContent'] ?? null,
                'page_type' => $validated['pageType'] ?? null,
                'template_layout_file' => $validated['templateLayoutFile'] ?? null,
                'meta_keywords' => $validated['metaKeywords'] ?? null,
                'meta_description' => $validated['metaDescription'] ?? null,
                'search_keywords' => $validated['searchKeywords'] ?? null,
                'display_as_home_page' => $validated['displayAsHomePage'] ?? false,
                'restrict_to_customers_only' => $validated['restrictToCustomersOnly'] ?? false,
                'show_in_navigation' => $validated['showInNavigation'] ?? false,
                'is_page_visible' => $validated['isPageVisible'] ?? false,
                'sort_order' => $validated['sortOrder'] ?? null,
                'parent_page' => $validated['parentPage'] ?? null,
                'link' => $validated['link'] ?? null,
                'emailQuestionsTo' => $validated['emailQuestionsTo'] ?? null,
                'showTheseFields' => $validated['showTheseFields'] ?? null,
                'rawHtml' => $validated['rawHtml'] ?? null,
            ];

            $page = WebPage::create($data);

            \App\Services\StoreLogService::staffAction(
                "Web page '" . $page->page_name . "' created",
                'webpage_create',
                'WebPage',
                $page->id,
                null,
                [
                    'pageName'         => $page->page_name,
                    'isPageVisible'    => (bool) $page->is_page_visible,
                    'showInNavigation' => (bool) $page->show_in_navigation,
                ]
            );

            return response()->json([
                'status' => true,
                'message' => 'Web page created successfully',
                'data' => new WebPageResource($page)
            ], 201);
        } catch (Exception $e) {
            Log::error('Error creating web page: ' . $e->getMessage());

            return response()->json([
                'status' => false,
                'message' => 'Failed to create page',
                'error' => $e->getMessage()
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

            $page = WebPage::where('store_id', $storeId)->findOrFail($id);

            $validated = $request->validate([
                'pageName' => [
                    'required',
                    'string',
                    'max:255',
                    Rule::unique('web_pages', 'page_name')
                        ->where(function ($query) use ($storeId) {
                            return $query->where('store_id', $storeId);
                        })
                        ->ignore($page->id),
                ],

                'slugWithUrl' => 'required|string|max:500',

                'pageTitle' => 'nullable|string|max:255',
                'pageContent' => 'nullable|string',
                'pageType' => 'nullable|string|max:100',
                'templateLayoutFile' => 'nullable|string|max:255',
                'metaKeywords' => 'nullable|string|max:255',
                'metaDescription' => 'nullable|string|max:1000',
                'searchKeywords' => 'nullable|string|max:255',
                'displayAsHomePage' => 'boolean',
                'restrictToCustomersOnly' => 'boolean',
                'showInNavigation' => 'boolean',
                'isPageVisible' => 'boolean',
                'sortOrder' => 'nullable',
                'parentPage' => 'nullable',
                'link' => 'nullable|string|max:255',
                'emailQuestionsTo' => 'nullable|string|max:255',
                'showTheseFields' => 'nullable|array',
                'rawHtml' => 'nullable|string',
            ], [
                'pageName.unique' => 'A page with this name already exists for this store.',
            ]);

            $data = [
                'page_name' => $validated['pageName'] ?? $page->page_name,
                'slugWithUrl' => $validated['slugWithUrl'] ?? $page->slugWithUrl,
                'page_title' => $validated['pageTitle'] ?? $page->page_title,
                'page_content' => $validated['pageContent'] ?? $page->page_content,
                'page_type' => $validated['pageType'] ?? $page->page_type,
                'template_layout_file' => $validated['templateLayoutFile'] ?? $page->template_layout_file,
                'meta_keywords' => $validated['metaKeywords'] ?? $page->meta_keywords,
                'meta_description' => $validated['metaDescription'] ?? $page->meta_description,
                'search_keywords' => $validated['searchKeywords'] ?? $page->search_keywords,
                'display_as_home_page' => $validated['displayAsHomePage'] ?? $page->display_as_home_page,
                'restrict_to_customers_only' => $validated['restrictToCustomersOnly'] ?? $page->restrict_to_customers_only,
                'show_in_navigation' => $validated['showInNavigation'] ?? $page->show_in_navigation,
                'is_page_visible' => $validated['isPageVisible'] ?? $page->is_page_visible,
                'sort_order' => $validated['sortOrder'] ?? $page->sort_order,
                'parent_page' => $validated['parentPage'] ?? $page->parent_page,
                'link' => $validated['link'] ?? null,
                'emailQuestionsTo' => $validated['emailQuestionsTo'] ?? null,
                'showTheseFields' => $validated['showTheseFields'] ?? null,
                'rawHtml' => $validated['rawHtml'] ?? null,
            ];

            $logPageBefore = $page->getAttributes();

            $page->update($data);

            // Staff action log: what changed; enabling/disabling the page is named in the action.
            $logVisibilityNote = '';
            if ((bool) ($logPageBefore['is_page_visible'] ?? false) !== (bool) $page->is_page_visible) {
                $logVisibilityNote = $page->is_page_visible ? ' (enabled)' : ' (disabled)';
            }
            \App\Services\StoreLogService::staffModelChange(
                "Web page '" . $page->page_name . "' updated" . $logVisibilityNote,
                'webpage_update',
                'WebPage',
                $page->id,
                $logPageBefore,
                $page->getAttributes(),
                ['page_content', 'rawHtml']
            );

            return response()->json([
                'status' => true,
                'message' => 'Web page updated successfully',
                'data' => new WebPageResource($page->fresh())
            ]);
        } catch (Exception $e) {
            Log::error('Error updating web page: ' . $e->getMessage());

            return response()->json([
                'status' => false,
                'message' => 'Failed to update page',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    public function updateNavigation(Request $request, $id)
    {
        try {
            $storeId = current_store_id();

            if (!$storeId) {
                return response()->json([
                    'status' => false,
                    'message' => 'Store not selected or token invalid.'
                ], 400);
            }

            $page = WebPage::where('store_id', $storeId)->findOrFail($id);

            $validated = $request->validate([
                'showInNavigation' => 'nullable|boolean',
                'isPageVisible'    => 'nullable|boolean',
            ]);

            $logVisibleBefore    = (bool) $page->is_page_visible;
            $logNavigationBefore = (bool) $page->show_in_navigation;

            $page->update([
                'show_in_navigation' => array_key_exists('showInNavigation', $validated)
                    ? $validated['showInNavigation']
                    : $page->show_in_navigation,
                'is_page_visible' => array_key_exists('isPageVisible', $validated)
                    ? $validated['isPageVisible']
                    : $page->is_page_visible,
            ]);

            // Staff action log: Enable/Disable and navigation toggles (only when they changed).
            if ($logVisibleBefore !== (bool) $page->is_page_visible) {
                \App\Services\StoreLogService::staffAction(
                    "Web page '" . $page->page_name . "' " . ($page->is_page_visible ? 'enabled' : 'disabled'),
                    $page->is_page_visible ? 'webpage_enable' : 'webpage_disable',
                    'WebPage',
                    $page->id,
                    ['isPageVisible' => $logVisibleBefore],
                    ['isPageVisible' => (bool) $page->is_page_visible]
                );
            }
            if ($logNavigationBefore !== (bool) $page->show_in_navigation) {
                \App\Services\StoreLogService::staffAction(
                    "Web page '" . $page->page_name . "' " . ($page->show_in_navigation ? 'shown in navigation' : 'hidden from navigation'),
                    'webpage_navigation',
                    'WebPage',
                    $page->id,
                    ['showInNavigation' => $logNavigationBefore],
                    ['showInNavigation' => (bool) $page->show_in_navigation]
                );
            }

            return response()->json([
                'status' => true,
                'message' => 'Navigation visibility updated successfully',
                'data' => new WebPageResource($page)
            ]);
        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Web page not found'
            ], 404);
        } catch (Exception $e) {
            return response()->json([
                'status' => false,
                'message' => 'Failed to update navigation visibility',
                'error' => $e->getMessage()
            ], 500);
        }
    }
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

            $pages = WebPage::where('store_id', $storeId)
                ->whereIn('id', $idArray)
                ->get();

            if ($pages->isEmpty()) {
                return response()->json([
                    'status' => false,
                    'message' => 'No matching pages found'
                ], 404);
            }

            foreach ($pages as $page) {
                $page->delete();

                \App\Services\StoreLogService::staffAction(
                    "Web page '" . $page->page_name . "' deleted",
                    'webpage_delete',
                    'WebPage',
                    $page->id,
                    ['pageName' => $page->page_name]
                );
            }

            return response()->json([
                'status' => true,
                'message' => 'Web pages deleted successfully'
            ]);
        } catch (Exception $e) {
            Log::error('Error deleting web pages: ' . $e->getMessage());

            return response()->json([
                'status' => false,
                'message' => 'Failed to delete pages',
                'error' => $e->getMessage()
            ], 500);
        }
    }
}
