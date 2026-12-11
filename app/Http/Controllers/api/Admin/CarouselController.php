<?php

namespace App\Http\Controllers\api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\CarouselResource;
use App\Models\Carousel;
use App\Models\CarouselSetting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * The store's home page carousel: one carousel per store, made of slides
 * (rows of `carousels`) and settings (carousel_settings: swapInterval).
 *
 * Every query is limited to the store resolved from X-Store-Hash
 * (current_store_id(), the store's legacy ID). Slides are identified by
 * their ID; their position is `order` (renumbered 1..n after every change).
 *
 * Responses: { status, message, settings: { swapInterval }, slides | slide }.
 * Errors: 422 { status: false, message, errors } for invalid input, 404 for
 * slides that are not this store's, 500 { status: false, message } for
 * unexpected failures (logged; no internal details returned).
 */
class CarouselController extends Controller
{
    /** Slide fields the API reads (camelCase) => column. */
    private const SLIDE_FIELDS = [
        'heading'    => 'heading',
        'text'       => 'text',
        'buttonText' => 'button_text',
        'link'       => 'link',
        'altText'    => 'alt_text',
    ];

    /** Image uploads: types and maximum size (KB). */
    private const IMAGE_RULE = 'nullable|file|image|mimes:jpg,jpeg,png,gif,webp|max:5120';

    private const MEDIA_FOLDER = 'carousel_images';

    /** GET carousels/get-carousel: the carousel (settings and every slide, in order). */
    public function index(Request $request): JsonResponse
    {
        $storeId = current_store_id();
        if (!$storeId) {
            return $this->storeMissing();
        }

        try {
            return $this->carouselResponse((int) $storeId, 'Carousel items retrieved successfully');
        } catch (\Throwable $e) {
            return $this->serverError('Failed to retrieve carousels', $e, (int) $storeId);
        }
    }

    /** GET carousels/get-single/{id}: one slide of this store, with the carousel settings. */
    public function show($id): JsonResponse
    {
        $storeId = current_store_id();
        if (!$storeId) {
            return $this->storeMissing();
        }

        try {
            $slide = $this->storeSlide((int) $storeId, $id);
            if (!$slide) {
                return $this->slideNotFound();
            }

            return response()->json([
                'status'   => true,
                'message'  => 'Carousel item retrieved successfully',
                'settings' => ['swapInterval' => CarouselSetting::swapIntervalFor((int) $storeId)],
                'slide'    => new CarouselResource($slide),
            ]);
        } catch (\Throwable $e) {
            return $this->serverError('Failed to retrieve the carousel item', $e, (int) $storeId);
        }
    }

    /**
     * POST carousels/add-carousel: adds slides (slides[]) and saves the
     * settings (settings.swapInterval), in one transaction. Returns the
     * whole carousel.
     */
    public function store(Request $request): JsonResponse
    {
        $storeId = current_store_id();
        if (!$storeId) {
            return $this->storeMissing();
        }
        $storeId = (int) $storeId;

        $validator = Validator::make($request->all(), [
            'slides'   => 'required|array|min:1',
            'slides.*' => 'array',
        ] + $this->slideRules('slides.*.') + $this->settingsRules());
        if ($validator->fails()) {
            return $this->validationError($validator->errors()->toArray());
        }

        $uploaded = [];
        try {
            $entries = [];
            foreach (array_values((array) $request->input('slides', [])) as $index => $input) {
                $entries[] = [
                    'input' => is_array($input) ? $input : [],
                    'image' => $this->upload($request->file("slides.$index.image"), $storeId, $uploaded),
                ];
            }

            DB::connection('tenant')->transaction(function () use ($request, $storeId, $entries) {
                $this->saveSettings($request, $storeId);
                $explicit = [];
                foreach ($entries as $entry) {
                    $slide = $this->createSlide($storeId, $entry['input'], $entry['image']);
                    if (isset($entry['input']['order'])) {
                        $explicit[] = $slide->id;
                    }
                }
                $this->renumber($storeId, $explicit);
            });
        } catch (\Throwable $e) {
            $this->discardUploads($uploaded);

            return $this->serverError('Failed to create carousel slides', $e, $storeId);
        }

        return $this->carouselResponse($storeId, 'Carousel slides created successfully', 201);
    }

    /**
     * POST carousels/update-carousel/{id}: {id} is a slide of this store
     * (404 otherwise). In one transaction:
     *  - top-level slide fields (heading, text, buttonText, link, altText,
     *    order, image, removeImage) edit slide {id};
     *  - slides[]: an entry with `id` edits that slide (it must be this
     *    store's), an entry without `id` adds a slide;
     *  - removeSlideIds[]: deletes those slides (this store's only);
     *  - settings.swapInterval: saved.
     * A field that is not sent is unchanged; a field sent empty (or null)
     * is cleared. An image is replaced only by a new upload and removed
     * only with removeImage. Returns the whole carousel.
     */
    public function update(Request $request, $id): JsonResponse
    {
        $storeId = current_store_id();
        if (!$storeId) {
            return $this->storeMissing();
        }
        $storeId = (int) $storeId;

        if (!$this->storeSlide($storeId, $id)) {
            return $this->slideNotFound();
        }

        $validator = Validator::make($request->all(), $this->slideRules('') + [
            'slides'           => 'nullable|array',
            'slides.*'         => 'array',
            'slides.*.id'      => 'nullable|integer|min:1',
            'removeSlideIds'   => 'nullable|array',
            'removeSlideIds.*' => 'integer|min:1',
        ] + $this->slideRules('slides.*.') + $this->settingsRules());
        if ($validator->fails()) {
            return $this->validationError($validator->errors()->toArray());
        }

        // Every referenced slide must belong to this store's carousel.
        $ownErrors = [];
        $owned = Carousel::query()->where('store_id', $storeId)->pluck('id')->map(fn ($slideId) => (int) $slideId)->all();
        foreach (array_values((array) $request->input('slides', [])) as $index => $input) {
            if (is_array($input) && isset($input['id']) && !in_array((int) $input['id'], $owned, true)) {
                $ownErrors["slides.$index.id"] = ["The selected slide is not part of this store's carousel."];
            }
        }
        foreach (array_values((array) $request->input('removeSlideIds', [])) as $index => $removeId) {
            if (!in_array((int) $removeId, $owned, true)) {
                $ownErrors["removeSlideIds.$index"] = ["The selected slide is not part of this store's carousel."];
            }
        }
        if ($ownErrors !== []) {
            return $this->validationError($ownErrors);
        }

        $uploaded = [];
        try {
            $entries = [];
            $topLevel = array_intersect_key($request->all(), array_flip([...array_keys(self::SLIDE_FIELDS), 'order', 'image', 'removeImage']));
            if ($topLevel !== []) {
                $entries[] = [
                    'input' => ['id' => (int) $id] + $topLevel,
                    'image' => $this->upload($request->file('image'), $storeId, $uploaded),
                ];
            }
            foreach (array_values((array) $request->input('slides', [])) as $index => $input) {
                $entries[] = [
                    'input' => is_array($input) ? $input : [],
                    'image' => $this->upload($request->file("slides.$index.image"), $storeId, $uploaded),
                ];
            }
            $removeIds = array_values(array_unique(array_map('intval', (array) $request->input('removeSlideIds', []))));

            DB::connection('tenant')->transaction(function () use ($request, $storeId, $entries, $removeIds) {
                $this->saveSettings($request, $storeId);

                foreach (Carousel::query()->where('store_id', $storeId)->whereIn('id', $removeIds)->get() as $slide) {
                    $this->deleteSlide($slide);
                }

                $explicit = [];
                foreach ($entries as $entry) {
                    $input = $entry['input'];
                    if (isset($input['id'])) {
                        $slide = Carousel::query()->where('store_id', $storeId)->whereKey((int) $input['id'])->lockForUpdate()->first();
                        if (!$slide) {
                            continue; // removed in this request
                        }
                        $this->updateSlide($slide, $input, $entry['image']);
                    } else {
                        $slide = $this->createSlide($storeId, $input, $entry['image']);
                    }
                    if (array_key_exists('order', $input) && $input['order'] !== null) {
                        $explicit[] = $slide->id;
                    }
                }

                $this->renumber($storeId, $explicit);
            });
        } catch (\Throwable $e) {
            $this->discardUploads($uploaded);

            return $this->serverError('Failed to update carousel slides', $e, $storeId);
        }

        return $this->carouselResponse($storeId, 'Carousel slides updated successfully');
    }

    /**
     * DELETE carousels/delete-carousel/{id}: deletes the slide {id}, or the
     * slides of a comma-separated list ("12,13"), of this store only. Their
     * images are removed from storage after the deletion is committed.
     */
    public function destroy($ids): JsonResponse
    {
        $storeId = current_store_id();
        if (!$storeId) {
            return $this->storeMissing();
        }
        $storeId = (int) $storeId;

        $idArray = array_values(array_filter(array_map('intval', explode(',', (string) $ids)), fn ($slideId) => $slideId > 0));

        try {
            $deleted = DB::connection('tenant')->transaction(function () use ($storeId, $idArray) {
                $slides = Carousel::query()->where('store_id', $storeId)->whereIn('id', $idArray)->lockForUpdate()->get();
                foreach ($slides as $slide) {
                    $this->deleteSlide($slide);
                }
                if ($slides->isNotEmpty()) {
                    $this->renumber($storeId, []);
                }

                return $slides->count();
            });
        } catch (\Throwable $e) {
            return $this->serverError('Failed to delete carousel items', $e, $storeId);
        }

        if ($deleted === 0) {
            return response()->json(['status' => false, 'message' => 'No matching carousel items found'], 404);
        }

        return response()->json(['status' => true, 'message' => 'Carousel items deleted successfully']);
    }

    // ------------------------------------------------------------------

    /** Validation of one slide's fields under $prefix ("" = top level, "slides.*."). */
    private function slideRules(string $prefix): array
    {
        return [
            $prefix . 'heading'     => 'nullable|string|max:255',
            $prefix . 'text'        => 'nullable|string|max:65535',
            $prefix . 'buttonText'  => 'nullable|string|max:255',
            $prefix . 'link'        => 'nullable|string|max:255',
            $prefix . 'altText'     => 'nullable|string|max:255',
            $prefix . 'order'       => 'nullable|integer|min:0',
            $prefix . 'image'       => self::IMAGE_RULE,
            $prefix . 'removeImage' => 'nullable|boolean',
        ];
    }

    private function settingsRules(): array
    {
        return [
            'settings'              => 'nullable|array',
            'settings.swapInterval' => 'nullable|integer|min:1|max:600',
        ];
    }

    /** Saves settings.swapInterval when it was sent. */
    private function saveSettings(Request $request, int $storeId): void
    {
        $swapInterval = $request->input('settings.swapInterval');
        if ($swapInterval === null || $swapInterval === '') {
            return;
        }

        CarouselSetting::query()->updateOrCreate(['store_id' => $storeId], ['swap_interval' => (int) $swapInterval]);
    }

    private function createSlide(int $storeId, array $input, ?string $imageUrl): Carousel
    {
        $attributes = ['store_id' => $storeId, 'image_url' => $imageUrl];
        foreach (self::SLIDE_FIELDS as $key => $column) {
            $attributes[$column] = self::text($input[$key] ?? null);
        }
        // Without an order: after the store's last slide.
        $attributes['order'] = isset($input['order'])
            ? (int) $input['order']
            : ((int) Carousel::query()->where('store_id', $storeId)->max('order')) + 1;

        $slide = Carousel::create($attributes);
        $this->logSlideCreated($slide);

        return $slide;
    }

    /** Applies the sent fields only; a field sent empty or null is cleared. */
    private function updateSlide(Carousel $slide, array $input, ?string $imageUrl): void
    {
        $before = $slide->getAttributes();
        $changes = [];
        foreach (self::SLIDE_FIELDS as $key => $column) {
            if (array_key_exists($key, $input)) {
                $changes[$column] = self::text($input[$key]);
            }
        }
        if (array_key_exists('order', $input) && $input['order'] !== null) {
            $changes['order'] = (int) $input['order'];
        }
        if ($imageUrl !== null) {
            $changes['image_url'] = $imageUrl;
        } elseif (filter_var($input['removeImage'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $changes['image_url'] = null;
        }

        // The model queues the replaced image's removal after the commit.
        $slide->update($changes);

        if (\App\Services\StoreLogService::diff($before, $slide->getAttributes())) {
            \App\Services\StoreLogService::staffModelChange(
                'Home page carousel slide ' . $this->slideLogLabel($slide) . ' updated',
                'carousel_update',
                'Carousel',
                $slide->id,
                $before,
                $slide->getAttributes()
            );
        }
    }

    /** Deletes one slide; the model queues its image's removal after the commit. */
    private function deleteSlide(Carousel $slide): void
    {
        $slide->delete();

        \App\Services\StoreLogService::staffAction(
            'Home page carousel slide ' . $this->slideLogLabel($slide) . ' deleted',
            'carousel_delete',
            'Carousel',
            $slide->id,
            ['heading' => $slide->heading, 'order' => $slide->order, 'imageUrl' => $slide->image_url]
        );
    }

    /**
     * Positions 1..n of the store's slides. Slides given an order in this
     * request ($explicit: moved or new slides) are placed at that position
     * (1 = first); the others keep their relative order (by order, then
     * ID) around them. Only changed positions are written (no model
     * events: a position is not a content change).
     */
    private function renumber(int $storeId, array $explicit): void
    {
        $all = Carousel::query()->where('store_id', $storeId)->get(['id', 'order']);
        $byPosition = fn ($a, $b) => [(int) ($a->order ?? PHP_INT_MAX), $a->id] <=> [(int) ($b->order ?? PHP_INT_MAX), $b->id];

        $slides = $all->reject(fn ($slide) => in_array($slide->id, $explicit, true))->sort($byPosition)->values()->all();
        foreach ($all->filter(fn ($slide) => in_array($slide->id, $explicit, true))->sort($byPosition) as $moved) {
            $position = min(max(((int) $moved->order) - 1, 0), count($slides));
            array_splice($slides, $position, 0, [$moved]);
        }

        foreach ($slides as $index => $slide) {
            if ((int) $slide->order !== $index + 1 || $slide->order === null) {
                Carousel::query()->whereKey($slide->id)->update(['order' => $index + 1]);
            }
        }
    }

    /** Stores an uploaded image (persistent storage) and remembers it for cleanup on failure. */
    private function upload(?UploadedFile $file, int $storeId, array &$uploaded): ?string
    {
        if (!$file) {
            return null;
        }
        $url = app(\App\Services\PersistentMedia::class)->store($file, self::MEDIA_FOLDER, $storeId);
        $uploaded[] = $url;

        return $url;
    }

    /** Images uploaded for a request that was not saved. */
    private function discardUploads(array $uploaded): void
    {
        foreach ($uploaded as $url) {
            try {
                app(\App\Services\PersistentMedia::class)->delete($url, self::MEDIA_FOLDER);
            } catch (\Throwable $e) {
                Log::warning('Unsaved carousel image could not be removed.', ['error' => $e->getMessage()]);
            }
        }
    }

    /** The carousel of a store: settings and every slide, in order. */
    private function carouselResponse(int $storeId, string $message, int $status = 200): JsonResponse
    {
        $slides = Carousel::query()->where('store_id', $storeId)->orderBy('order')->orderBy('id')->get();

        return response()->json([
            'status'   => true,
            'message'  => $message,
            'settings' => ['swapInterval' => CarouselSetting::swapIntervalFor($storeId)],
            'slides'   => CarouselResource::collection($slides),
        ], $status);
    }

    private function storeSlide(int $storeId, $id): ?Carousel
    {
        if (!is_numeric($id) || (int) $id < 1) {
            return null;
        }

        return Carousel::query()->where('store_id', $storeId)->whereKey((int) $id)->first();
    }

    /** A trimmed string, or null for an empty value (clears the field). */
    private static function text(mixed $value): ?string
    {
        if ($value === null || !is_scalar($value)) {
            return null;
        }
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private function storeMissing(): JsonResponse
    {
        return response()->json(['status' => false, 'message' => 'Store not selected or token invalid.'], 400);
    }

    private function slideNotFound(): JsonResponse
    {
        return response()->json(['status' => false, 'message' => 'Carousel item not found.'], 404);
    }

    private function validationError(array $errors): JsonResponse
    {
        return response()->json([
            'status'  => false,
            'message' => (string) (collect($errors)->flatten()->first() ?? 'The given data was invalid.'),
            'errors'  => $errors,
        ], 422);
    }

    /** Logged with its details; the response never includes them. */
    private function serverError(string $message, \Throwable $e, int $storeId): JsonResponse
    {
        if ($e instanceof ValidationException) {
            return $this->validationError($e->errors());
        }
        Log::error($message, ['store_id' => $storeId, 'error' => $e->getMessage(), 'file' => $e->getFile(), 'line' => $e->getLine()]);

        return response()->json(['status' => false, 'message' => $message], 500);
    }

    /** Staff log text for a slide: its heading, or its position / ID when it has none. */
    private function slideLogLabel(Carousel $carousel): string
    {
        $heading = trim((string) $carousel->heading);

        if ($heading !== '') {
            return "'" . $heading . "'";
        }

        return $carousel->order !== null ? '#' . $carousel->order : '(ID: ' . $carousel->id . ')';
    }

    private function logSlideCreated(Carousel $carousel): void
    {
        \App\Services\StoreLogService::staffAction(
            'Home page carousel slide ' . $this->slideLogLabel($carousel) . ' created',
            'carousel_create',
            'Carousel',
            $carousel->id,
            null,
            ['heading' => $carousel->heading, 'order' => $carousel->order, 'imageUrl' => $carousel->image_url]
        );
    }
}
