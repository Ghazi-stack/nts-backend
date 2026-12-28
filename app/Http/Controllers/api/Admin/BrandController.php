<?php

namespace App\Http\Controllers\api\Admin;

use Exception;
use App\Models\Brand;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Controller;
use App\Http\Resources\BrandResource;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class BrandController extends Controller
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
            $keyword = trim((string) $request->query('keyword', ''));

            $query = Brand::query()
                ->withCount(['products' => function ($q) use ($storeId) {
                    $q->where('store_id', $storeId);
                }])
                ->where('store_id', $storeId);

            if ($keyword !== '') {
                $query->where('name', 'like', "%{$keyword}%")
                    ->orderByRaw("CASE WHEN name LIKE ? THEN 0 ELSE 1 END", ["{$keyword}%"]);
            } else {
                $query->latest('id');
            }

            $brands = $query->paginate($perPage);

            $data = $brands->getCollection()->map(function ($brand) {
                return [
                    'brand' => new BrandResource($brand),
                    'productsCount' => $brand->products_count ?? 0,
                ];
            });

            return response()->json([
                'status' => true,
                'message' => 'Brands retrieved successfully',
                'data' => $data->values(),
                'pagination' => [
                    'total'       => $brands->total(),
                    'count'       => $brands->count(),
                    'perPage'     => $brands->perPage(),
                    'currentPage' => $brands->currentPage(),
                    'totalPages'  => $brands->lastPage(),
                ]
            ], 200);
        } catch (Exception $e) {
            Log::error('Error fetching brands: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => 'Failed to retrieve brands',
            ], 500);
        }
    }
    public function showBrands($id)
    {
        try {
            $storeId = current_store_id();
            if (!$storeId) {
                return response()->json([
                    'status' => false,
                    'message' => 'Store not selected or token invalid.'
                ], 400);
            }

            $brand = Brand::where('store_id', $storeId)->findOrFail($id);

            return response()->json([
                'status' => true,
                'message' => 'Brand retrieved successfully',
                'data' => new BrandResource($brand)
            ]);
        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Brand not found'
            ], 404);
        }
    }

    public function storeBrands(Request $request)
    {
        try {
            $storeId = current_store_id();

            if (!$storeId) {
                return response()->json([
                    'status' => false,
                    'message' => 'Store not selected or token invalid.'
                ], 400);
            }

            // One brand per line, as in BigCommerce: blank lines are ignored and
            // names that already exist are skipped, not refused.
            $names = collect(preg_split('/\R/u', (string) $request->input('name', '')))
                ->map(fn ($name) => trim($name))->filter(fn ($name) => $name !== '')
                ->unique(fn ($name) => mb_strtolower($name))->values();
            if ($names->count() > 1) {
                return $this->storeSeveralBrands($request, (int) $storeId, $names);
            }
            $request->merge(['name' => $names->first()]);

            $request->validate([
                'name' => [
                    'required',
                    'string',
                    'max:255',
                    Rule::unique('brands', 'name')->where(function ($query) use ($storeId) {
                        return $query->where('store_id', $storeId);
                    }),
                ],
                'logo' => 'nullable|image|mimes:jpg,jpeg,png,webp,gif|max:2048',
            ], [
                'name.required' => 'Brand name is required.',
                'name.unique' => 'Brand already exists.',
                'logo.image' => 'The logo must be an image.',
                'logo.mimes' => 'The logo must be a jpg, jpeg, png, webp or gif file.',
                'logo.max' => 'The logo may not be greater than 2MB.',
            ]);

            $data = [
                'store_id' => $storeId,
                'name' => $request->name,
            ];

            $legacyStoreId = current_legacy_store_id();
            if ($request->hasFile('logo') && !$legacyStoreId) {
                return response()->json(['status' => false, 'message' => 'Store storage identity is unavailable.'], 422);
            }
            $brand = Brand::create($data);

            if ($request->hasFile('logo')) {
                $path = app(\App\Services\StoreScopedMedia::class)->putFile(
                    $request->file('logo'), 'brand_logos', $legacyStoreId, (int) $brand->id
                );
                $brand->logo = app(\App\Services\StoreScopedMedia::class)->url($path);
                $brand->save();
            }

            return response()->json([
                'status' => true,
                'message' => 'Brand created successfully',
                'brand' => new BrandResource($brand),
            ], 201);
        } catch (ValidationException $e) {

            return response()->json([
                'status' => false,
                'message' => $e->validator->errors()->first(),
            ], 422);
        } catch (Exception $e) {

            Log::error('Error creating brand: ' . $e->getMessage());

            return response()->json([
                'status' => false,
                'message' => 'Failed to create brand',
            ], 500);
        }
    }

    /** @param \Illuminate\Support\Collection<int, string> $names */
    private function storeSeveralBrands(Request $request, int $storeId, $names)
    {
        validator(['names' => $names->all()], ['names' => 'max:500', 'names.*' => 'max:255'], [
            'names.max' => 'Add at most 500 brands at a time.',
            'names.*.max' => 'A brand name may not be longer than 255 characters.',
        ])->validate();

        $existing = Brand::where('store_id', $storeId)->whereIn('name', $names->all())->pluck('name')
            ->map(fn ($name) => mb_strtolower($name))->all();
        [$skipped, $new] = $names->partition(fn ($name) => in_array(mb_strtolower($name), $existing, true));
        $skipped = $skipped->values();
        if ($new->isEmpty()) {
            return response()->json([
                'status' => false, 'message' => 'These brands already exist.', 'skippedBrands' => $skipped,
            ], 422);
        }

        $brands = (new Brand)->getConnection()->transaction(
            fn () => $new->values()->map(fn ($name) => Brand::create(['store_id' => $storeId, 'name' => $name]))
        );

        return response()->json([
            'status'  => true,
            'message' => $skipped->isEmpty()
                ? $brands->count() . ' brands created successfully'
                : "Some brands couldn't be created because they already exist.",
            'brand'         => new BrandResource($brands->first()),
            'brands'        => BrandResource::collection($brands),
            'skippedBrands' => $skipped,
        ], 201);
    }

    /**
     * A brand's URL is a path of this store, as in BigCommerce ("/hp/"); its
     * full storefront address is accepted and shortened. Null when it is not.
     */
    private function brandPath(string $url): ?string
    {
        $url = trim($url);
        if (preg_match('#^https?://#i', $url)) {
            $host = fn (?string $value) => preg_replace('/^www\./', '', strtolower((string) parse_url(
                preg_match('#^https?://#i', (string) $value) ? (string) $value : 'https://' . $value,
                PHP_URL_HOST
            )));
            $own = $host((string) optional(current_store_registry())->base_url);
            if ($own === '' || $host($url) !== $own) {
                return null;
            }
            $url = (string) (parse_url($url, PHP_URL_PATH) ?: '/');
        }

        return preg_match('#^/(?!/)[^\s\\\\?\#<>"]*$#u', $url) ? $url : null;
    }

    public function updateBrands(Request $request, $id)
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
                'name' => [
                    'nullable',
                    'string',
                    'max:255',
                    Rule::unique('brands', 'name')
                        ->ignore($id)
                        ->where(function ($query) use ($storeId) {
                            return $query->where('store_id', $storeId);
                        }),
                ],
                'pageTitle'         => 'nullable|string|max:255',
                'metaKeywords'      => 'nullable|string|max:255',
                'metaDescription'   => 'nullable|string|max:1000',
                'searchKeywords'    => 'nullable|string|max:255',
                'brandURL'          => 'nullable|string|max:255',
                'templateLayout'    => 'nullable|string|max:255',
                'logo'              => 'nullable|image|mimes:jpg,jpeg,png,webp,gif|max:2048',
            ], [
                'name.unique' => 'Brand already exists.',
            ]);

            $brand = Brand::where('store_id', $storeId)->findOrFail($id);

            // Sent empty: the URL is removed. Not sent: it is kept.
            $brandUrl = $brand->brand_url;
            $sent = trim((string) ($validated['brandURL'] ?? ''));
            if ($request->exists('brandURL') && $sent !== (string) $brand->brand_url) {
                $brandUrl = $sent === '' ? null : $this->brandPath($sent);
                if ($sent !== '' && $brandUrl === null) {
                    throw ValidationException::withMessages(['brandURL' => ['The brand URL must be a path of your store that starts with a forward slash (/), for example /brand-name/.']]);
                }
                if ($brandUrl !== null && Brand::where('store_id', $storeId)->where('id', '!=', $brand->id)->where('brand_url', $brandUrl)->exists()) {
                    throw ValidationException::withMessages(['brandURL' => ['Another brand already uses this URL.']]);
                }
            }

            // ✅ Update fields using fillable mapping
            // A field sent empty is cleared; one that is not sent is kept.
            $value = fn (string $field, string $column) => $request->exists($field) ? ($validated[$field] ?? null) : $brand->{$column};
            $brand->fill([
                'name'              => $validated['name'] ?? $brand->name,
                'page_title'        => $value('pageTitle', 'page_title'),
                'meta_keywords'     => $value('metaKeywords', 'meta_keywords'),
                'meta_description'  => $value('metaDescription', 'meta_description'),
                'search_keywords'   => $value('searchKeywords', 'search_keywords'),
                'brand_url'         => $brandUrl,
                'template_layout'   => $validated['templateLayout'] ?? $brand->template_layout,
            ]);

            if ($request->hasFile('logo')) {

                $file = $request->file('logo');
                $legacyStoreId = current_legacy_store_id();
                if (!$legacyStoreId) return response()->json(['status' => false, 'message' => 'Store storage identity is unavailable.'], 422);
                $path = app(\App\Services\StoreScopedMedia::class)->putFile(
                    $file, 'brand_logos', $legacyStoreId, (int) $brand->id
                );
                $brand->logo = app(\App\Services\StoreScopedMedia::class)->url($path);
            }

            $brand->save();

            return response()->json([
                'status'  => true,
                'message' => 'Brand updated successfully',
                'brand'   => new \App\Http\Resources\BrandResource($brand->fresh())
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'status' => false,
                'message' => $e->validator->errors()->first(),
            ], 422);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Brand not found.'
            ], 404);
        } catch (\Exception $e) {
            \Log::error('Error updating brand: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => 'Failed to update brand.',
                'error'    => $e->getMessage(),
            ], 500);
        }
    }

    public function destroyBrands($ids)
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

            if (empty($idArray)) {
                return response()->json([
                    'status' => false,
                    'message' => 'No brand IDs provided.'
                ], 422);
            }

            $brands = Brand::where('store_id', $storeId)
                ->whereIn('id', $idArray)
                ->get();

            if ($brands->isEmpty()) {
                return response()->json([
                    'status' => false,
                    'message' => 'No matching brands found.'
                ], 404);
            }

            foreach ($brands as $brand) {
                // products table se brand unlink
                \DB::table('products')
                    ->where('brand_id', $brand->id)
                    ->update(['brand_id' => null]);

                // brand delete
                $brand->delete();
            }

            return response()->json([
                'status' => true,
                'message' => 'Brands deleted successfully.',
                'data' => BrandResource::collection($brands)
            ]);
        } catch (Exception $e) {
            Log::error('Error deleting brands: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => 'Failed to delete brands.',
                'error' => $e->getMessage()
            ], 500);
        }
    }


    private function deleteOldLogoFromS3(?string $logoUrl): void
    {
        app(\App\Services\PersistentMedia::class)->delete($logoUrl, 'brand_logos');
    }
}
