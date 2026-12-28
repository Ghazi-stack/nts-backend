<?php

namespace App\Services\Catalog;

use App\Models\Product;
use App\Models\ProductOption;
use App\Models\ProductOptionValue;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Saves options and modifiers, of one product or shared. */
class OptionWriter
{
    public const MAX_VALUES = 250;

    private const SETTING_RULES = [
        'textField'            => ['defaultValue', 'minLength', 'maxLength'],
        'multiLineTextField'   => ['defaultValue', 'minLength', 'maxLength', 'maxLines'],
        'numbersOnlyTextField' => ['defaultValue', 'minValue', 'maxValue', 'isWholeNumber'],
        'dateField'            => ['defaultValue', 'earliestDate', 'latestDate'],
        'fileUpload'           => ['maxFileSizeKb', 'allowedExtensions'],
        'checkbox'             => ['isCheckedByDefault', 'checkboxLabel'],
        'productPickList'      => ['adjustsInventory', 'adjustsPrice', 'shippingCalculation', 'showsImages'],
    ];

    /** File types a shopper may be asked for; scripts and web pages never are. */
    public const FILE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'tiff', 'pdf', 'txt', 'csv', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'zip', 'ai', 'eps', 'psd'];

    public function __construct(private VariantCatalog $variants)
    {
    }

    /** Rules of one option or modifier under $prefix ("options.*."). */
    public static function rules(string $prefix, string $kind): array
    {
        $types = $kind === ProductOption::OPTION ? ProductOption::CHOICE_TYPES : ProductOption::MODIFIER_TYPES;
        $rules = [
            'id'             => 'nullable|integer',
            'sharedOptionId' => 'nullable|integer',
            'displayName'    => 'required_without:' . $prefix . 'sharedOptionId|nullable|string|max:255',
            'name'           => 'nullable|string|max:255',
            'type'           => ['required_without:' . $prefix . 'sharedOptionId', 'nullable', Rule::in($types)],
            'isRequired'     => 'nullable|boolean',
            'values'         => 'nullable|array|max:' . self::MAX_VALUES,
            'values.*.id'    => 'nullable|integer',
            'values.*.label' => 'required|string|max:255',
            'values.*.isDefault'        => 'nullable|boolean',
            'values.*.swatchColors'     => 'nullable|array|max:3',
            'values.*.swatchColors.*'   => ['string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'values.*.swatchImageUrl'   => ['nullable', 'url:http,https', 'max:2048'],
        ];
        if ($kind === ProductOption::MODIFIER) {
            $rules += [
                'values.*.productId'              => 'nullable|integer',
                'values.*.priceAdjustment'        => 'nullable|array',
                'values.*.priceAdjustment.type'   => ['required_with:' . $prefix . 'values.*.priceAdjustment', Rule::in(['fixed', 'percent'])],
                'values.*.priceAdjustment.value'  => 'required_with:' . $prefix . 'values.*.priceAdjustment|numeric|between:-999999999,999999999',
                'values.*.weightAdjustment'       => 'nullable|array',
                'values.*.weightAdjustment.type'  => ['required_with:' . $prefix . 'values.*.weightAdjustment', Rule::in(['fixed', 'percent'])],
                'values.*.weightAdjustment.value' => 'required_with:' . $prefix . 'values.*.weightAdjustment|numeric|between:-999999,999999',
                'settings'                        => 'nullable|array',
                'settings.defaultValue'           => 'nullable|max:2000',
                'settings.minLength'              => 'nullable|integer|min:0|max:2000',
                'settings.maxLength'              => 'nullable|integer|min:1|max:2000',
                'settings.maxLines'               => 'nullable|integer|min:1|max:200',
                'settings.minValue'               => 'nullable|numeric',
                'settings.maxValue'               => 'nullable|numeric',
                'settings.isWholeNumber'          => 'nullable|boolean',
                'settings.earliestDate'           => 'nullable|date_format:Y-m-d',
                'settings.latestDate'             => 'nullable|date_format:Y-m-d',
                'settings.maxFileSizeKb'          => 'nullable|integer|min:1|max:524288',
                'settings.allowedExtensions'      => 'nullable|array',
                'settings.allowedExtensions.*'    => ['string', Rule::in(self::FILE_EXTENSIONS)],
                'settings.isCheckedByDefault'     => 'nullable|boolean',
                'settings.checkboxLabel'          => 'nullable|string|max:255',
                'settings.adjustsInventory'       => 'nullable|boolean',
                'settings.adjustsPrice'           => 'nullable|boolean',
                'settings.showsImages'            => 'nullable|boolean',
                'settings.shippingCalculation'    => ['nullable', Rule::in(['none', 'weight', 'package'])],
            ];
        }

        return collect($rules)->mapWithKeys(fn ($rule, $key) => [$prefix . $key => $rule])->all();
    }

    /**
     * Replace a product's options and/or modifiers with the lists sent (null:
     * leave that list as it is) and make its variants again.
     */
    public function saveForProduct(Product $product, ?array $options, ?array $modifiers): void
    {
        DB::connection('tenant')->transaction(function () use ($product, $options, $modifiers) {
            Product::query()->whereKey($product->id)->lockForUpdate()->value('id');
            foreach ([ProductOption::OPTION => $options, ProductOption::MODIFIER => $modifiers] as $kind => $rows) {
                if ($rows !== null) {
                    $this->saveList($product, $kind, array_values($rows));
                }
            }
            $names = $this->variants->options((int) $product->id)->map(fn ($option) => mb_strtolower($option->definition()->display_name));
            if ($names->duplicates()->isNotEmpty()) {
                throw ValidationException::withMessages(['options' => ['Two options of a product cannot have the same display name.']]);
            }
            $this->variants->rebuild($product);
        });
    }

    /** Create or change a shared option; every product using it follows. */
    public function saveShared(ProductOption $option, array $input): ProductOption
    {
        return DB::connection('tenant')->transaction(function () use ($option, $input) {
            if ($option->exists && isset($input['type']) && $input['type'] !== $option->type) {
                throw ValidationException::withMessages(['type' => ['The type of a saved option cannot change.']]);
            }
            $option->is_required = $input['isRequired'] ?? $option->is_required ?? $option->kind === ProductOption::OPTION;
            $this->write($option, $input, '');
            $this->rebuildUsers($option);

            return $option->fresh('values');
        });
    }

    /** @return \Illuminate\Support\Collection<int, int> ids of the products using a shared option */
    public function users(ProductOption $shared)
    {
        return ProductOption::query()->where('shared_option_id', $shared->id)->distinct()->pluck('product_id');
    }

    private function rebuildUsers(ProductOption $shared): void
    {
        foreach (Product::query()->whereIn('id', $this->users($shared))->get() as $product) {
            $this->variants->rebuild($product);
        }
    }

    private function saveList(Product $product, string $kind, array $rows): void
    {
        $existing = ProductOption::query()->where('product_id', $product->id)->where('kind', $kind)->get()->keyBy('id');
        $kept = [];
        foreach ($rows as $index => $input) {
            $prefix = "{$kind}s.{$index}.";
            $option = !empty($input['id'])
                ? ($existing->get((int) $input['id']) ?? throw ValidationException::withMessages([$prefix . 'id' => ['This option does not belong to the product.']]))
                : new ProductOption(['store_id' => $product->store_id, 'product_id' => $product->id, 'kind' => $kind]);
            if (in_array($option->id, $kept, true) && $option->exists) {
                throw ValidationException::withMessages([$prefix . 'id' => ['This option is listed twice.']]);
            }
            $option->sort_order = $index;
            $option->is_required = $kind === ProductOption::OPTION || ($input['isRequired'] ?? $option->is_required ?? false);

            $sharedId = array_key_exists('sharedOptionId', $input) ? $input['sharedOptionId'] : $option->shared_option_id;
            if ($sharedId) {
                $shared = ProductOption::query()->where('store_id', $product->store_id)->whereNull('product_id')->where('kind', $kind)->find((int) $sharedId)
                    ?? throw ValidationException::withMessages([$prefix . 'sharedOptionId' => ['This shared option was not found.']]);
                $option->fill(['shared_option_id' => $shared->id, 'name' => $shared->name, 'display_name' => $shared->display_name, 'type' => $shared->type, 'settings' => null])->save();
                $option->values()->delete();
            } else {
                $option->shared_option_id = null;
                $this->write($option, $input, $prefix);
            }
            $kept[] = (int) $option->id;
        }
        ProductOption::query()->whereIn('id', $existing->keys()->diff($kept))->get()->each->delete();
    }

    private function write(ProductOption $option, array $input, string $prefix): void
    {
        $type = $input['type'] ?? $option->type;
        $displayName = trim((string) ($input['displayName'] ?? $option->display_name));
        $settings = array_filter(
            array_intersect_key($input['settings'] ?? $option->settings ?? [], array_flip(self::SETTING_RULES[$type] ?? [])),
            fn ($value) => $value !== null && $value !== ''
        );
        foreach ([['minLength', 'maxLength'], ['minValue', 'maxValue'], ['earliestDate', 'latestDate']] as [$low, $high]) {
            if (isset($settings[$low], $settings[$high]) && $settings[$low] > $settings[$high]) {
                throw ValidationException::withMessages([$prefix . "settings.{$low}" => ['This limit is above the other one.']]);
            }
        }
        $option->fill([
            'type' => $type, 'display_name' => $displayName,
            'name' => trim((string) ($input['name'] ?? $option->name)) ?: $displayName,
            'settings' => $settings ?: null,
        ])->save();

        if ($type === 'checkbox') {
            // One value: what a ticked box adds.
            $first = $input['values'][0] ?? null;
            $current = $option->values()->first();
            $input['values'] = [['id' => $current?->id, 'label' => $settings['checkboxLabel'] ?? $first['label'] ?? 'Yes']
                + ($first ?? $current?->settings ?? [])];
        } elseif (!$option->hasValues()) {
            $option->values()->delete();

            return;
        }
        if (!array_key_exists('values', $input) && $option->values()->exists()) {
            return;
        }
        $this->writeValues($option, array_values($input['values'] ?? []), $prefix);
    }

    private function writeValues(ProductOption $option, array $rows, string $prefix): void
    {
        if ($rows === []) {
            throw ValidationException::withMessages([$prefix . 'values' => ['Add at least one value.']]);
        }
        $labels = array_map(fn ($row) => mb_strtolower(trim((string) $row['label'])), $rows);
        if (count($labels) !== count(array_unique($labels))) {
            throw ValidationException::withMessages([$prefix . 'values' => ['Each value needs its own name.']]);
        }

        $existing = $option->values()->get()->keyBy('id');
        $kept = [];
        $hasDefault = false;
        foreach ($rows as $index => $row) {
            $value = !empty($row['id'])
                ? ($existing->get((int) $row['id']) ?? throw ValidationException::withMessages([$prefix . "values.{$index}.id" => ['This value does not belong to the option.']]))
                : new ProductOptionValue(['option_id' => $option->id]);
            $settings = array_filter([
                'swatchColors'     => $option->type === 'swatch' ? ($row['swatchColors'] ?? null) : null,
                'swatchImageUrl'   => $option->type === 'swatch' ? ($row['swatchImageUrl'] ?? null) : null,
                'priceAdjustment'  => $this->adjustment($row['priceAdjustment'] ?? null),
                'weightAdjustment' => $this->adjustment($row['weightAdjustment'] ?? null),
                'productId'        => $option->type === ProductOption::PICK_LIST ? $this->pickedProduct($option, $row, $prefix . "values.{$index}.productId") : null,
            ]);
            // Only one value is chosen from the start.
            $isDefault = !$hasDefault && (bool) ($row['isDefault'] ?? false);
            $hasDefault = $hasDefault || $isDefault;
            $value->fill(['label' => trim((string) $row['label']), 'is_default' => $isDefault, 'sort_order' => $index, 'settings' => $settings ?: null])->save();
            $kept[] = (int) $value->id;
        }
        ProductOptionValue::query()->whereIn('id', $existing->keys()->diff($kept))->delete();
        $option->unsetRelation('values');
    }

    private function adjustment(?array $adjustment): ?array
    {
        return $adjustment && (float) $adjustment['value'] !== 0.0 ? ['type' => $adjustment['type'], 'value' => (float) $adjustment['value']] : null;
    }

    private function pickedProduct(ProductOption $option, array $row, string $key): int
    {
        $product = Product::query()->where('store_id', $option->store_id)->find((int) ($row['productId'] ?? 0));
        if (!$product || $product->isSellableRow() || $product->isCustomItem() || (int) $product->id === (int) $option->product_id) {
            throw ValidationException::withMessages([$key => ['Choose a product of this store.']]);
        }
        if ($product->has_options) {
            throw ValidationException::withMessages([$key => ['A pick list can only hold products without options.']]);
        }

        return (int) $product->id;
    }
}
