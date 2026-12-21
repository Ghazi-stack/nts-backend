<?php

namespace App\Http\Controllers\api\Admin;

use Exception;
use App\Models\Logo;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Controller;
use App\Http\Resources\LogoResource;
use Illuminate\Support\Facades\Storage;

class LogoController extends Controller
{
    /**
     * List logos with pagination.
     */
    public function index(Request $request)
    {
        try {
            $storeId = current_store_id();
            if (!$storeId) return response()->json(['status' => false, 'message' => 'Store not selected'], 400);

            $perPage = (int) $request->get('perPage', 10);
            $page = (int) $request->get('page', 1);

            $logos = Logo::where('store_id', $storeId)
                ->orderBy('id', 'desc')
                ->paginate($perPage, ['*'], 'page', $page);

            return response()->json([
                'status' => true,
                'message' => 'Logos retrieved successfully',
                'data' => LogoResource::collection($logos),
                'pagination' => [
                    'perPage' => $perPage,
                    'currentPage' => $logos->currentPage(),
                    'totalPages' => $logos->lastPage(),
                    'totalItems' => $logos->total(),
                ],

            ]);
        } catch (Exception $e) {
            Log::error('Error fetching logos: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => 'Failed to retrieve logos',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get single logo by ID.
     */
    public function showById($id)
    {
        try {
            $storeId = current_store_id();
            if (!$storeId) return response()->json(['status' => false, 'message' => 'Store not selected'], 400);

            $logo = Logo::where('store_id', $storeId)->findOrFail($id);

            return response()->json([
                'status' => true,
                'message' => 'Logo retrieved successfully',
                'data' => new LogoResource($logo),
            ]);
        } catch (Exception $e) {
            Log::error('Error fetching logo: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => 'Logo not found',
                'error' => $e->getMessage()
            ], 404);
        }
    }

    /**
     * Create a new logo with optional image/fav upload.
     */
    public function store(Request $request)
    {
        try {
            $storeId = current_store_id();
            if (!$storeId) {
                return response()->json(['status' => false, 'message' => 'Store not selected'], 400);
            }

            $validated = $request->validate([
                'logoText' => 'nullable|string',
                'logoType' => 'nullable|string',
                'logoSize' => 'nullable|string',
                'image' => 'nullable|image|mimes:jpeg,png,jpg,gif,webp,bmp,svg|max:2048',
                'favicon' => 'nullable|image|mimes:ico,png|max:1024',
                'dimensions' => 'nullable|array',
                'dimensions.width' => 'nullable|integer',
                'dimensions.height' => 'nullable|integer',
            ]);

            // Check if logo already exists for this store
            $logo = Logo::where('store_id', $storeId)->first();


            /* ================= LOGO IMAGE ================= */
            // An SVG logo must not carry scripts (it is an XML document).
            if ($request->hasFile('image') && self::unsafeSvg($request->file('image'))) {
                return response()->json([
                    'status'  => false,
                    'message' => 'The SVG logo contains scripts or unsafe content.',
                    'errors'  => ['image' => ['The SVG logo contains scripts or unsafe content.']],
                ], 422);
            }

            if ($request->hasFile('image')) {

                $file = $request->file('image');
                $legacyStoreId = current_legacy_store_id();
                if (!$legacyStoreId) return response()->json(['status' => false, 'message' => 'Store storage identity is unavailable.'], 422);
                $path = app(\App\Services\StoreScopedMedia::class)->putFile($file, 'logos', $legacyStoreId);
                $logoUrl = app(\App\Services\StoreScopedMedia::class)->url($path);
            } else {
                $logoUrl = $logo->logo_url ?? null;
            }


            /* ================= FAVICON IMAGE ================= */
            if ($request->hasFile('favicon')) {

                $file = $request->file('favicon');
                $legacyStoreId = current_legacy_store_id();
                if (!$legacyStoreId) return response()->json(['status' => false, 'message' => 'Store storage identity is unavailable.'], 422);
                $path = app(\App\Services\StoreScopedMedia::class)->putFile($file, 'logos', $legacyStoreId);
                $faviconUrl = app(\App\Services\StoreScopedMedia::class)->url($path);
            } else {
                $faviconUrl = $logo->favicon_url ?? null;
            }


            /* ================= PREPARE DATA (UNCHANGED) ================= */
            $data = [
                'store_id'     => $storeId,
                'logo_text'    => $validated['logoText'] ?? $logo->logo_text ?? null,
                'logo_type'    => $validated['logoType'] ?? $logo->logo_type ?? null,
                'logo_size'    => $validated['logoSize'] ?? $logo->logo_size ?? null,
                'logo_url'     => $logoUrl,
                'favicon_url'  => $faviconUrl,
                'dimensions'   => $validated['dimensions'] ?? $logo->dimensions ?? null,
            ];

            // If logo exists -> update, else -> create new
            $logLogoBefore = $logo ? $logo->getAttributes() : [];

            if ($logo) {
                $logo->update($data);
                $message = 'Logo updated successfully';
            } else {
                $logo = Logo::create($data);
                $message = 'Logo created successfully';
            }

            $this->logLogoChange($logo, $logLogoBefore, empty($logLogoBefore));

            return response()->json([
                'status' => true,
                'message' => $message,
                'data' => new LogoResource($logo)
            ]);
        } catch (Exception $e) {
            Log::error('Error saving logo: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => 'Failed to save logo',
                'error' => $e->getMessage()
            ], 500);
        }
    }


    /**
     * Update existing logo with optional image/fav upload.
     */
    public function update(Request $request, $id)
    {
        try {
            $storeId = current_store_id();
            if (!$storeId) {
                return response()->json([
                    'status' => false,
                    'message' => 'Store not selected'
                ], 400);
            }

            $logo = Logo::where('store_id', $storeId)->findOrFail($id);

            $validated = $request->validate([
                'logoText' => 'nullable|string',
                'logoType' => 'nullable|string',
                'logoSize' => 'nullable|string',
                'image' => 'nullable|image|mimes:jpeg,png,jpg,gif,webp,bmp,svg|max:2048',
                'favicon' => 'nullable|image|mimes:ico,png|max:1024',
                'dimensions' => 'nullable|array',
                'dimensions.width' => 'nullable|integer',
                'dimensions.height' => 'nullable|integer',
            ]);

            $updateData = [];
            $fields = [
                'logoText'   => 'logo_text',
                'logoType'   => 'logo_type',
                'logoSize'   => 'logo_size',
                'dimensions' => 'dimensions'
            ];

            foreach ($fields as $input => $db) {
                if ($request->has($input)) {
                    $updateData[$db] = $request->input($input);
                }
            }

            /* ================= LOGO IMAGE (S3) ================= */
            // An SVG logo must not carry scripts (it is an XML document).
            if ($request->hasFile('image') && self::unsafeSvg($request->file('image'))) {
                return response()->json([
                    'status'  => false,
                    'message' => 'The SVG logo contains scripts or unsafe content.',
                    'errors'  => ['image' => ['The SVG logo contains scripts or unsafe content.']],
                ], 422);
            }

            if ($request->hasFile('image')) {

                $file = $request->file('image');
                $legacyStoreId = current_legacy_store_id();
                if (!$legacyStoreId) return response()->json(['status' => false, 'message' => 'Store storage identity is unavailable.'], 422);
                $path = app(\App\Services\StoreScopedMedia::class)->putFile($file, 'logos', $legacyStoreId);
                $updateData['logo_url'] = app(\App\Services\StoreScopedMedia::class)->url($path);
            }

            /* ================= FAVICON (S3) ================= */
            if ($request->hasFile('favicon')) {

                $file = $request->file('favicon');
                $legacyStoreId = current_legacy_store_id();
                if (!$legacyStoreId) return response()->json(['status' => false, 'message' => 'Store storage identity is unavailable.'], 422);
                $path = app(\App\Services\StoreScopedMedia::class)->putFile($file, 'logos', $legacyStoreId);
                $updateData['favicon_url'] = app(\App\Services\StoreScopedMedia::class)->url($path);
            }

            $logLogoBefore = $logo->getAttributes();

            $logo->update($updateData);

            $this->logLogoChange($logo, $logLogoBefore, false);

            return response()->json([
                'status' => true,
                'message' => 'Logo updated successfully',
                'data'    => new LogoResource($logo)
            ]);
        } catch (\Exception $e) {

            Log::error('Error updating logo: ' . $e->getMessage());

            return response()->json([
                'status'  => false,
                'message' => 'Failed to update logo',
                'error'   => $e->getMessage()
            ], 500);
        }
    }

    /**
     * True for an SVG upload with active content: scripts, event handler
     * attributes, javascript: links, embedded HTML or external entities.
     * Other image types are never checked here.
     */
    private static function unsafeSvg(\Illuminate\Http\UploadedFile $file): bool
    {
        $isSvg = $file->guessExtension() === 'svg'
            || strtolower((string) $file->getClientOriginalExtension()) === 'svg'
            || str_contains((string) $file->getMimeType(), 'svg');
        if (!$isSvg) {
            return false;
        }

        $content = (string) @file_get_contents($file->getRealPath());

        return $content === ''
            || preg_match('/<\s*script\b|\son[a-z]+\s*=|javascript\s*:|<\s*foreignObject\b|<!ENTITY|<\s*iframe\b|<\s*embed\b|<\s*object\b/i', $content) === 1;
    }

    /**
     * Staff action log for a logo / favicon save. The action names what changed:
     * "Store logo updated", "Favicon updated" or "Store logo and favicon updated".
     */
    private function logLogoChange(Logo $logo, array $before, bool $created): void
    {
        $after = $logo->getAttributes();
        $faviconChanged = ($before['favicon_url'] ?? null) !== ($after['favicon_url'] ?? null);
        $logoChanged = (bool) array_diff_key(
            \App\Services\StoreLogService::diff($before, $after),
            ['favicon_url' => true, 'store_id' => true, 'id' => true]
        );

        if ($created) {
            $subject = !empty($after['favicon_url']) ? 'Store logo and favicon' : 'Store logo';
            $verb = 'created';
        } else {
            $subject = ($faviconChanged && !$logoChanged) ? 'Favicon'
                : (($faviconChanged && $logoChanged) ? 'Store logo and favicon' : 'Store logo');
            $verb = 'updated';
        }

        \App\Services\StoreLogService::staffModelChange(
            $subject . ' ' . $verb,
            $created ? 'logo_create' : 'logo_update',
            'Logo',
            $logo->id,
            $before,
            $after
        );
    }

    /**
     * Delete logos (single/multiple)
     */
    public function destroy($ids)
    {
        try {
            $storeId = current_store_id();
            if (!$storeId) return response()->json(['status' => false, 'message' => 'Store not selected'], 400);

            $idArray = explode(',', $ids);
            $logos = Logo::where('store_id', $storeId)->whereIn('id', $idArray)->get();

            if ($logos->isEmpty()) {
                return response()->json(['status' => false, 'message' => 'No matching logos found'], 404);
            }

            foreach ($logos as $logo) {
                $logo->delete();

                \App\Services\StoreLogService::staffAction(
                    'Store logo and favicon deleted (ID: ' . $logo->id . ')',
                    'logo_delete',
                    'Logo',
                    $logo->id,
                    ['logoUrl' => $logo->logo_url, 'faviconUrl' => $logo->favicon_url, 'logoText' => $logo->logo_text]
                );
            }

            return response()->json(['status' => true, 'message' => 'Logo(s) deleted successfully']);
        } catch (Exception $e) {
            Log::error('Error deleting logos: ' . $e->getMessage());
            return response()->json(['status' => false, 'message' => 'Failed to delete logos', 'error' => $e->getMessage()], 500);
        }
    }
}
