<?php

namespace App\Http\Controllers\api\Admin;

use App\Http\Controllers\Controller;
use App\Models\ProductOption;
use App\Services\Catalog\OptionPresenter;
use App\Services\Catalog\OptionWriter;
use App\Support\ApiCase;
use App\Support\CatalogFeatures;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Products > Options: options and modifiers several products use. */
class SharedOptionController extends Controller
{
    public function __construct(private OptionPresenter $presenter, private OptionWriter $writer)
    {
    }

    /** GET /api/dashboard/shared-options?kind=option&search=&page=&pageSize= */
    public function index(Request $request): JsonResponse
    {
        CatalogFeatures::require();
        $validated = $request->validate([
            'kind' => ['nullable', Rule::in([ProductOption::OPTION, ProductOption::MODIFIER])],
            'search' => 'nullable|string|max:255', 'page' => 'nullable|integer|min:1', 'pageSize' => 'nullable|integer|min:1|max:250',
        ]);
        $search = addcslashes(trim((string) ($validated['search'] ?? '')), '%_\\');
        $rows = $this->shared()->with('values')
            ->when($validated['kind'] ?? null, fn ($query, $kind) => $query->where('kind', $kind))
            ->when($search !== '', fn ($query) => $query->where(fn ($match) => $match->where('name', 'like', "%{$search}%")->orWhere('display_name', 'like', "%{$search}%")))
            ->orderBy('name')->orderBy('id')->paginate((int) ($validated['pageSize'] ?? 20));
        $uses = ProductOption::query()->whereIn('shared_option_id', $rows->pluck('id'))->toBase()
            ->selectRaw('shared_option_id, COUNT(DISTINCT product_id) AS uses')->groupBy('shared_option_id')->pluck('uses', 'shared_option_id');

        return response()->json(['status' => true, 'data' => $rows->getCollection()->map(fn ($option) => $this->row($option, (int) ($uses[$option->id] ?? 0)))->values(), 'pagination' => [
            'total' => $rows->total(), 'page' => $rows->currentPage(), 'pageSize' => $rows->perPage(), 'lastPage' => $rows->lastPage(),
        ]]);
    }

    /** GET /api/dashboard/shared-options/{id} */
    public function show(int $id): JsonResponse
    {
        CatalogFeatures::require();
        $option = $this->find($id);

        return response()->json(['status' => true, 'data' => $this->row($option, $this->writer->users($option)->count())]);
    }

    /** POST /api/dashboard/shared-options {"kind", "displayName", "name", "type", "values"} */
    public function store(Request $request): JsonResponse
    {
        CatalogFeatures::require();
        $kind = $request->input('kind') === ProductOption::MODIFIER ? ProductOption::MODIFIER : ProductOption::OPTION;

        return $this->save($request, new ProductOption(['store_id' => current_store_id(), 'kind' => $kind]), 201);
    }

    /** PUT /api/dashboard/shared-options/{id}: every product using it changes too. */
    public function update(Request $request, int $id): JsonResponse
    {
        CatalogFeatures::require();

        return $this->save($request, $this->find($id), 200);
    }

    /** POST /api/dashboard/shared-options/{id}/copy */
    public function copy(int $id): JsonResponse
    {
        CatalogFeatures::require();
        $source = $this->find($id);
        $name = "Copy of {$source->name}";
        for ($number = 2; $this->shared()->where('kind', $source->kind)->where('name', $name)->exists(); $number++) {
            $name = "Copy of {$source->name} ({$number})";
        }
        $copy = $source->replicate(['name'])->fill(['name' => $name]);
        $copy->save();
        foreach ($source->values as $value) {
            $value->replicate()->fill(['option_id' => $copy->id])->save();
        }

        return response()->json(['status' => true, 'message' => 'Copied.', 'data' => $this->row($copy->fresh('values'), 0)], 201);
    }

    /** DELETE /api/dashboard/shared-options {"ids": []}: one that products use is kept. */
    public function destroy(Request $request): JsonResponse
    {
        CatalogFeatures::require();
        $ids = $request->validate(['ids' => 'required|array|min:1|max:250', 'ids.*' => 'integer'])['ids'];
        $deletedIds = [];
        $failed = [];
        foreach ($this->shared()->whereIn('id', $ids)->get() as $option) {
            $uses = $this->writer->users($option)->count();
            if ($uses > 0) {
                $failed[] = ['id' => (int) $option->id, 'error' => "{$option->name} is used by {$uses} " . ($uses === 1 ? 'product' : 'products') . '.'];
                continue;
            }
            $option->delete();
            $deletedIds[] = (int) $option->id;
        }

        return response()->json([
            'status' => $deletedIds !== [], 'message' => $deletedIds !== [] ? 'Deleted.' : ($failed[0]['error'] ?? 'Not found.'),
            'deletedIds' => $deletedIds, 'failed' => $failed,
        ], $deletedIds !== [] ? 200 : ($failed === [] ? 404 : 409));
    }

    private function save(Request $request, ProductOption $option, int $status): JsonResponse
    {
        // An update may send only what changes.
        $input = ApiCase::camelInput($request->all()) + ($option->exists ? ['displayName' => $option->display_name, 'type' => $option->type] : []);
        $validated = validator($input, OptionWriter::rules('', $option->kind))->validate();
        unset($validated['sharedOptionId']);
        if (($validated['type'] ?? null) === ProductOption::PICK_LIST) {
            throw ValidationException::withMessages(['type' => ['A pick list cannot be shared.']]);
        }
        $name = trim((string) ($validated['name'] ?? '')) ?: ($option->name ?: trim((string) $validated['displayName']));
        $isTaken = $this->shared()->where('kind', $option->kind)->where('name', $name)->when($option->exists, fn ($query) => $query->whereKeyNot($option->id))->exists();
        if ($isTaken) {
            throw ValidationException::withMessages(['name' => ['Another shared ' . $option->kind . ' already has this name.']]);
        }
        $option = $this->writer->saveShared($option, ['name' => $name] + $validated);

        return response()->json(['status' => true, 'message' => 'Saved.', 'data' => $this->row($option, $this->writer->users($option)->count())], $status);
    }

    private function shared()
    {
        return ProductOption::query()->where('store_id', current_store_id())->whereNull('product_id');
    }

    private function find(int $id): ProductOption
    {
        return $this->shared()->with('values')->find($id)
            ?? abort(response()->json(['status' => false, 'message' => 'Option not found.'], 404));
    }

    private function row(ProductOption $option, int $productCount): array
    {
        return $this->presenter->option($option) + ['productCount' => $productCount];
    }
}
