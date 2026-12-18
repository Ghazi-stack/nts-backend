<?php

namespace App\Http\Controllers\api\Web;

use App\Http\Controllers\Controller;
use App\Services\SocialMediaLinkService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;

/**
 * Storefront: the store's live social media links, in display order.
 * See docs/social-media-links-frontend-integration.md.
 */
class SocialMediaLinkController extends Controller
{
    /** GET /api/web/social-media-links */
    public function index(SocialMediaLinkService $service): JsonResponse
    {
        $storeId = current_store_id();
        if (!$storeId) {
            return response()->json(['status' => false, 'message' => 'Store not found.'], 400);
        }

        try {
            return response()->json([
                'status'  => true,
                'message' => 'Social media links retrieved successfully',
                'data'    => $service->live($storeId),
            ]);
        } catch (\Throwable $e) {
            Log::error('Error fetching storefront social media links: ' . $e->getMessage());

            return response()->json(['status' => false, 'message' => 'Failed to retrieve social media links'], 500);
        }
    }
}
