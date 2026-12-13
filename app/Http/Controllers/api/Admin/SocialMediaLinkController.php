<?php

namespace App\Http\Controllers\api\Admin;

use App\Http\Controllers\Controller;
use App\Services\SocialMediaLinkService;
use App\Support\SocialMediaNetworks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Dashboard: Storefront > Social media links.
 * See docs/social-media-links-frontend-integration.md.
 */
class SocialMediaLinkController extends Controller
{
    public function __construct(private readonly SocialMediaLinkService $service)
    {
    }

    /** GET /api/dashboard/social-media-links */
    public function index(): JsonResponse
    {
        $storeId = current_store_id();
        if (!$storeId) {
            return response()->json(['status' => false, 'message' => 'Store not selected or token invalid.'], 400);
        }

        try {
            return response()->json([
                'status'  => true,
                'message' => 'Social media links retrieved successfully',
                'data'    => $this->payload($this->service->all($storeId)),
            ]);
        } catch (\Throwable $e) {
            Log::error('Error fetching social media links: ' . $e->getMessage());

            return response()->json(['status' => false, 'message' => 'Failed to retrieve social media links'], 500);
        }
    }

    /** PUT /api/dashboard/social-media-links */
    public function update(Request $request): JsonResponse
    {
        $storeId = current_store_id();
        if (!$storeId) {
            return response()->json(['status' => false, 'message' => 'Store not selected or token invalid.'], 400);
        }

        try {
            // Pasted links often carry stray spaces; an empty link means "no URL".
            $input = $request->all();
            if (isset($input['links']) && is_array($input['links'])) {
                foreach ($input['links'] as $index => $link) {
                    if (is_array($link) && isset($link['url']) && is_string($link['url'])) {
                        $url = trim($link['url']);
                        $input['links'][$index]['url'] = $url === '' ? null : $url;
                    }
                }
            }

            $validated = Validator::make($input, [
                'links'            => 'required|array|min:1|max:' . count(SocialMediaNetworks::ALL),
                'links.*'          => 'required|array',
                'links.*.network'  => ['required', 'string', 'distinct', Rule::in(SocialMediaNetworks::keys())],
                'links.*.url'      => 'sometimes|nullable|string|max:2048|url:http,https',
                'links.*.position' => 'sometimes|nullable|integer|min:1|max:' . SocialMediaNetworks::MAX_LIVE,
            ], [
                'links.*.network.in'  => 'Unknown social network.',
                'links.*.url.url'     => 'Enter a full link starting with http:// or https://.',
            ])->validate();

            $links = $this->service->save($storeId, $validated['links']);

            return response()->json([
                'status'  => true,
                'message' => 'Social media links saved successfully',
                'data'    => $this->payload($links),
            ]);
        } catch (ValidationException $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Validation failed',
                'errors'  => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error('Error saving social media links: ' . $e->getMessage());

            return response()->json(['status' => false, 'message' => 'Failed to save social media links'], 500);
        }
    }

    private function payload(array $links): array
    {
        return [
            'maxLiveLinks' => SocialMediaNetworks::MAX_LIVE,
            'links'        => $links,
        ];
    }
}
