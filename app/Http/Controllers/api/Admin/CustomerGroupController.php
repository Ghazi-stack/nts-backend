<?php

namespace App\Http\Controllers\api\Admin;

use App\Http\Controllers\Controller;
use App\Models\CustomerGroup;
use App\Services\Customers\CustomerGroups;
use App\Support\ApiCase;
use App\Support\CatalogFeatures;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Customers > Customer Groups, like BigCommerce (v2 customer_groups):
 * name, default group for new customers, group for guests, category access,
 * group discount rules and the group's price list.
 */
class CustomerGroupController extends Controller
{
    /** GET /api/dashboard/customer-groups?search=&page=&perPage= */
    public function index(Request $request): JsonResponse
    {
        if ($problem = $this->notInstalled()) {
            return $problem;
        }
        $storeId = (int) current_store_id();
        $search = trim((string) $request->query('search'));
        $perPage = min(max((int) $request->query('perPage', 50), 1), 250);

        $page = CustomerGroup::query()->where('store_id', $storeId)
            ->when($search !== '', fn ($query) => $query->where('name', 'like', '%' . addcslashes($search, '%_\\') . '%'))
            ->orderBy('name')->paginate($perPage);

        $counts = $this->customerCounts($storeId);
        $priceLists = CustomerGroups::priceListIds($storeId);

        return response()->json([
            'status' => true,
            'data'   => collect($page->items())->map(fn ($group) => $this->row($group, $counts, $priceLists))->values(),
            'pagination' => [
                'total'       => $page->total(),
                'perPage'     => $page->perPage(),
                'currentPage' => $page->currentPage(),
                'lastPage'    => $page->lastPage(),
            ],
        ]);
    }

    /** GET /api/dashboard/customer-groups/{id} */
    public function show(int $id): JsonResponse
    {
        if ($problem = $this->notInstalled()) {
            return $problem;
        }
        $group = $this->find($id);
        $storeId = (int) $group->store_id;

        return response()->json(['status' => true, 'data' => $this->row($group, $this->customerCounts($storeId), CustomerGroups::priceListIds($storeId))]);
    }

    /** POST /api/dashboard/customer-groups, PUT /api/dashboard/customer-groups/{id} */
    public function save(Request $request, ?int $id = null): JsonResponse
    {
        if ($problem = $this->notInstalled()) {
            return $problem;
        }
        $storeId = (int) current_store_id();
        $group = $id === null ? new CustomerGroup(['store_id' => $storeId]) : $this->find($id);
        $input = ApiCase::camelInput($request->all());

        $validated = validator($input, [
            'name'                        => [$id === null ? 'required' : 'sometimes', 'required', 'string', 'max:255'],
            'isDefault'                   => 'sometimes|boolean',
            'isGroupForGuests'            => 'sometimes|boolean',
            'categoryAccess'              => 'sometimes|array',
            'categoryAccess.type'         => ['required_with:categoryAccess', Rule::in(CustomerGroup::ACCESS_TYPES)],
            'categoryAccess.categories'   => 'nullable|array',
            'categoryAccess.categories.*' => 'integer',
            'discountRules'               => 'sometimes|nullable|array|max:500',
            'discountRules.*.type'        => ['required', Rule::in(CustomerGroup::RULE_TYPES)],
            'discountRules.*.method'      => ['required', Rule::in(CustomerGroup::RULE_METHODS)],
            'discountRules.*.amount'      => 'required|numeric|min:0',
            'discountRules.*.categoryId'  => 'nullable|integer',
            'discountRules.*.productId'   => 'nullable|integer',
            'discountRules.*.includeSubcategories' => 'nullable|boolean',
            'priceListId'                 => 'sometimes|nullable|integer',
        ])->validate();

        $name = array_key_exists('name', $validated) ? trim($validated['name']) : $group->name;
        $errors = [];
        if ($name === '') {
            $errors['name'][] = 'The name field is required.';
        } elseif (CustomerGroup::query()->where('store_id', $storeId)->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($name)])
            ->when($group->exists, fn ($query) => $query->whereKeyNot($group->id))->exists()) {
            $errors['name'][] = 'A customer group with this name already exists.';
        }

        $access = null;
        if (array_key_exists('categoryAccess', $validated)) {
            $type = $validated['categoryAccess']['type'];
            $ids = array_values(array_unique(array_map('intval', (array) ($validated['categoryAccess']['categories'] ?? []))));
            if ($type === 'specific') {
                if ($ids === []) {
                    $errors['categoryAccess.categories'][] = 'Choose at least one category.';
                } elseif (count($ids) !== $this->categoryCount($storeId, $ids)) {
                    $errors['categoryAccess.categories'][] = 'One or more categories do not exist.';
                }
            }
            $access = ['type' => $type, 'ids' => $type === 'specific' ? $ids : null];
        }

        $rules = null;
        if (array_key_exists('discountRules', $validated)) {
            [$rules, $ruleErrors] = $this->rules($storeId, (array) ($validated['discountRules'] ?? []));
            $errors += $ruleErrors;
        }

        if (array_key_exists('priceListId', $validated) && $validated['priceListId'] !== null) {
            $exists = CatalogFeatures::ready() && DB::connection('tenant')->table('price_lists')
                ->where('store_id', $storeId)->where('id', $validated['priceListId'])->exists();
            if (!$exists) {
                $errors['priceListId'][] = 'The selected price list does not exist.';
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        DB::connection('tenant')->transaction(function () use ($group, $validated, $name, $access, $rules, $storeId) {
            $oldName = $group->exists ? $group->name : null;
            $group->name = $name;
            if (array_key_exists('isDefault', $validated)) {
                $group->is_default = (bool) $validated['isDefault'];
            }
            if (array_key_exists('isGroupForGuests', $validated)) {
                $group->is_group_for_guests = (bool) $validated['isGroupForGuests'];
            }
            if ($access !== null) {
                $group->category_access_type = $access['type'];
                $group->category_access_ids = $access['ids'];
            }
            if ($rules !== null) {
                $group->discount_rules = $rules;
            }
            $group->category_access_type ??= 'all';
            $group->save();

            // Only one default group and one group for guests (BigCommerce).
            if ($group->is_default) {
                CustomerGroup::query()->where('store_id', $storeId)->whereKeyNot($group->id)->where('is_default', true)->update(['is_default' => false]);
            }
            if ($group->is_group_for_guests) {
                CustomerGroup::query()->where('store_id', $storeId)->whereKeyNot($group->id)->where('is_group_for_guests', true)->update(['is_group_for_guests' => false]);
            }

            if ($oldName !== null && $oldName !== $name) {
                CustomerGroups::rename($storeId, $oldName, $name);
            }
            if (array_key_exists('priceListId', $validated)) {
                CustomerGroups::setPriceList($storeId, $name, $validated['priceListId'] ? (int) $validated['priceListId'] : null);
            }
        });

        CustomerGroups::forgetCached($storeId);
        $group->refresh();

        return response()->json([
            'status'  => true,
            'message' => $id === null ? 'Customer group created.' : 'Customer group updated.',
            'data'    => $this->row($group, $this->customerCounts($storeId), CustomerGroups::priceListIds($storeId)),
        ], $id === null ? 201 : 200);
    }

    /**
     * DELETE /api/dashboard/customer-groups/{id} or DELETE
     * /api/dashboard/customer-groups {"ids": [1, 2]}. The customers stay,
     * without a group (BigCommerce).
     */
    public function destroy(Request $request, ?int $id = null): JsonResponse
    {
        if ($problem = $this->notInstalled()) {
            return $problem;
        }
        $storeId = (int) current_store_id();
        $ids = $id !== null ? [$id] : array_values(array_filter(array_map('intval', (array) $request->input('ids', []))));
        if ($ids === []) {
            throw ValidationException::withMessages(['ids' => ['Choose at least one customer group.']]);
        }
        $groups = CustomerGroup::query()->where('store_id', $storeId)->whereIn('id', $ids)->get();
        if ($groups->isEmpty()) {
            return response()->json(['status' => false, 'message' => 'Customer group not found.'], 404);
        }

        DB::connection('tenant')->transaction(function () use ($groups) {
            foreach ($groups as $group) {
                CustomerGroups::delete($group);
            }
        });
        CustomerGroups::forgetCached($storeId);

        return response()->json([
            'status'  => true,
            'message' => $groups->count() === 1 ? 'Customer group deleted.' : $groups->count() . ' customer groups deleted.',
            'data'    => ['deletedIds' => $groups->pluck('id')->values()],
        ]);
    }

    private function row(CustomerGroup $group, array $counts, array $priceLists): array
    {
        $key = mb_strtolower(trim($group->name));

        return [
            'id'               => $group->id,
            'name'             => $group->name,
            'isDefault'        => (bool) $group->is_default,
            'isGroupForGuests' => (bool) $group->is_group_for_guests,
            'categoryAccess'   => [
                'type'       => $group->category_access_type ?: 'all',
                'categories' => array_values(array_map('intval', (array) ($group->category_access_ids ?? []))),
            ],
            'discountRules'    => array_values((array) ($group->discount_rules ?? [])),
            'priceListId'      => $priceLists[$key] ?? null,
            'customerCount'    => $counts[$key] ?? 0,
            'createdAt'        => $group->created_at?->toIso8601String(),
            'updatedAt'        => $group->updated_at?->toIso8601String(),
        ];
    }

    /** @return array{0: array, 1: array} clean rules and errors */
    private function rules(int $storeId, array $input): array
    {
        $rules = [];
        $errors = [];
        $seen = [];
        $categoryIds = [];
        $productIds = [];
        foreach ($input as $index => $rule) {
            $type = $rule['type'];
            $amount = round((float) $rule['amount'], 4);
            if ($rule['method'] === 'percent' && $amount > 100) {
                $errors["discountRules.{$index}.amount"][] = 'A percent discount can be at most 100.';
            }
            $clean = ['type' => $type, 'method' => $rule['method'], 'amount' => $amount];
            if ($type === 'category') {
                $categoryId = (int) ($rule['categoryId'] ?? 0);
                if ($categoryId < 1) {
                    $errors["discountRules.{$index}.categoryId"][] = 'Choose a category.';
                }
                $clean['categoryId'] = $categoryId;
                $clean['includeSubcategories'] = (bool) ($rule['includeSubcategories'] ?? true);
                $categoryIds[$index] = $categoryId;
                $seenKey = "category:{$categoryId}";
            } elseif ($type === 'product') {
                $productId = (int) ($rule['productId'] ?? 0);
                if ($productId < 1) {
                    $errors["discountRules.{$index}.productId"][] = 'Choose a product.';
                }
                $clean['productId'] = $productId;
                $productIds[$index] = $productId;
                $seenKey = "product:{$productId}";
            } else {
                $seenKey = 'all';
            }
            if (isset($seen[$seenKey])) {
                $errors["discountRules.{$index}.type"][] = $type === 'all'
                    ? 'Only one store-wide discount is allowed.'
                    : 'This ' . $type . ' already has a discount rule.';
            }
            $seen[$seenKey] = true;
            $rules[] = $clean;
        }

        if ($categoryIds !== []) {
            $found = DB::connection('tenant')->table('categories')->where('store_id', $storeId)
                ->whereIn('id', array_unique($categoryIds))->pluck('id')->map(fn ($id) => (int) $id)->all();
            foreach ($categoryIds as $index => $categoryId) {
                if ($categoryId > 0 && !in_array($categoryId, $found, true)) {
                    $errors["discountRules.{$index}.categoryId"][] = 'The selected category does not exist.';
                }
            }
        }
        if ($productIds !== []) {
            $found = DB::connection('tenant')->table('products')->where('store_id', $storeId)
                ->whereIn('id', array_unique($productIds))->pluck('id')->map(fn ($id) => (int) $id)->all();
            foreach ($productIds as $index => $productId) {
                if ($productId > 0 && !in_array($productId, $found, true)) {
                    $errors["discountRules.{$index}.productId"][] = 'The selected product does not exist.';
                }
            }
        }

        return [$rules, $errors];
    }

    /** @return array<string, int> lower-case group name => customers */
    private function customerCounts(int $storeId): array
    {
        $counts = [];
        foreach (DB::connection('tenant')->table('customers')->where('store_id', $storeId)
            ->whereNotNull('customer_group')->where('customer_group', '!=', '')
            ->selectRaw('LOWER(TRIM(customer_group)) as group_key, COUNT(*) as total')
            ->groupByRaw('LOWER(TRIM(customer_group))')->get() as $row) {
            $counts[(string) $row->group_key] = (int) $row->total;
        }

        return $counts;
    }

    private function categoryCount(int $storeId, array $ids): int
    {
        return DB::connection('tenant')->table('categories')->where('store_id', $storeId)->whereIn('id', $ids)->count();
    }

    private function find(int $id): CustomerGroup
    {
        return CustomerGroup::query()->where('store_id', (int) current_store_id())->findOrFail($id);
    }

    private function notInstalled(): ?JsonResponse
    {
        return CustomerGroups::installed() ? null : response()->json([
            'status'  => false,
            'message' => 'Customer groups are not set up yet: the tenant migration 2026_12_28_000002_create_customer_groups_table has not run.',
        ], 503);
    }
}
