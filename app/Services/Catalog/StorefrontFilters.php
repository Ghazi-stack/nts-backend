<?php

namespace App\Services\Catalog;

use App\Models\Product;
use App\Models\ProductFilter;
use App\Models\ProductOption;
use App\Services\StockPolicy;
use App\Support\CatalogFeatures;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Products > Filtering: which filters shoppers see on category, brand and
 * search pages, and what they do to the product list.
 *
 * Choices of one filter widen the list (red or blue); different filters narrow
 * it. The counts of a filter ignore its own choices, so shoppers can add more.
 */
class StorefrontFilters
{
    public const MAX_VISIBLE = 12;
    public const MAX_VALUES = 500;
    public const OPTION = 'option';
    public const CUSTOM_FIELD = 'customField';
    /** type => [name, visible until the store saves its own settings] */
    public const SYSTEM = ['category' => ['Category', true], 'brand' => ['Brand', true], 'price' => ['Price', true], 'rating' => ['Rating', true], 'other' => ['Other', true]];
    public const OTHER = ['hasFreeShipping' => 'Free Shipping', 'isFeatured' => 'Featured', 'isInStock' => 'In Stock'];
    public const SORTS = ['alphabetical', 'optionValueOrder', 'itemCount'];

    private const PRICE = 'CASE WHEN products.sale_price > 0 AND products.sale_price < products.price THEN products.sale_price ELSE products.price END';

    public function isEnabled(int $storeId): bool
    {
        return CatalogFeatures::ready()
            && (bool) DB::connection('tenant')->table('product_filter_settings')->where('store_id', $storeId)->value('is_enabled');
    }

    /**
     * Narrow a listing by the chosen filters and return the filters to show.
     *
     * @param mixed $chosen {"brand": [3], "price": {"min", "max"}, "option-12": ["Red"]}
     * @return array|null null: filtering is off
     */
    public function run(Builder $products, int $storeId, ?int $categoryId, mixed $chosen): ?array
    {
        if (!$this->isEnabled($storeId)) {
            return null;
        }
        $this->hideUnavailable($products, $storeId);
        $base = clone $products;
        $filters = $this->definitions($storeId, $categoryId)->where('is_visible', true)->take(self::MAX_VISIBLE)
            // A price list may give this shopper other prices than the catalog's.
            ->reject(fn ($filter) => $filter->type === 'price' && PriceContext::group() !== '')->values();
        $chosen = $this->chosen($filters, $chosen);
        foreach ($filters as $filter) {
            $this->apply($products, $base, $filter, $chosen[self::key($filter)] ?? []);
        }

        return $filters->map(function ($filter) use ($base, $filters, $chosen, $storeId) {
            $matching = clone $base;
            foreach ($filters as $other) {
                if ($other !== $filter) {
                    $this->apply($matching, $base, $other, $chosen[self::key($other)] ?? []);
                }
            }
            $selected = $chosen[self::key($filter)] ?? [];
            $isPrice = $filter->type === 'price';
            $range = $isPrice ? $this->priceRange($matching) : null;
            $values = $isPrice ? [] : $this->values($filter, $matching, $selected, $storeId);
            if ($isPrice ? $range === null : $values === []) {
                return null;
            }

            return [
                'key'              => self::key($filter),
                'type'             => $filter->type,
                'displayName'      => $filter->name,
                'itemsToShow'      => $filter->items_to_show,
                'showProductCount' => $filter->show_product_count,
                'isCollapsed'      => $filter->is_collapsed,
                ...($isPrice
                    // Store default currency.
                    ? ['min' => $range['min'], 'max' => $range['max'], 'selectedMin' => $selected['min'] ?? null, 'selectedMax' => $selected['max'] ?? null]
                    : ['values' => $values]),
            ];
        })->filter()->values()->all();
    }

    /**
     * The filters of the storefront, or of one category when it has its own.
     * Options and custom fields nobody configured yet come last, hidden.
     *
     * @return Collection<int, ProductFilter>
     */
    public function definitions(int $storeId, ?int $categoryId = null, bool $withUnsaved = false): Collection
    {
        $saved = $categoryId ? $this->saved($storeId, $categoryId) : collect();
        if ($saved->isEmpty()) {
            $saved = $this->saved($storeId, null);
        }
        if ($saved->isEmpty()) {
            $order = 0;
            foreach (self::SYSTEM as $type => [$name, $isVisible]) {
                $saved->push($this->make($storeId, $type, null, $name, $isVisible, $order++));
            }
        }
        if ($withUnsaved) {
            $known = $saved->map(fn ($filter) => $filter->type . '|' . mb_strtolower((string) $filter->source_name))->flip();
            foreach ([self::OPTION => $this->optionNames($storeId), self::CUSTOM_FIELD => $this->customFieldNames($storeId)] as $type => $names) {
                foreach ($names as $name) {
                    if (!$known->has($type . '|' . mb_strtolower($name))) {
                        $saved->push($this->make($storeId, $type, $name, $name, false, $saved->count()));
                    }
                }
            }
        }

        return $saved->values();
    }

    public function hasOwn(int $storeId, int $categoryId): bool
    {
        return $this->saved($storeId, $categoryId)->isNotEmpty();
    }

    /** The name of a filter in the listing request and response. */
    public static function key(ProductFilter $filter): string
    {
        return isset(self::SYSTEM[$filter->type]) ? $filter->type : "{$filter->type}-{$filter->id}";
    }

    private function saved(int $storeId, ?int $categoryId): Collection
    {
        return ProductFilter::query()->where('store_id', $storeId)->where('category_id', $categoryId)
            ->whereIn('type', [...array_keys(self::SYSTEM), self::OPTION, self::CUSTOM_FIELD])->orderBy('sort_order')->orderBy('id')->get()
            // MySQL matches "Category" too: rows of the old filter page.
            ->filter(fn ($filter) => isset(self::SYSTEM[$filter->type]) || in_array($filter->type, [self::OPTION, self::CUSTOM_FIELD], true))->values();
    }

    private function make(int $storeId, string $type, ?string $source, string $name, bool $isVisible, int $order): ProductFilter
    {
        return new ProductFilter([
            'store_id' => $storeId, 'type' => $type, 'source_name' => $source, 'name' => $name, 'is_visible' => $isVisible, 'sort_order' => $order,
            'sort_by' => 'alphabetical', 'items_to_show' => 10, 'show_product_count' => true, 'is_collapsed' => false,
        ]);
    }

    /** Settings > Inventory "Hide the product" also hides products nobody can buy from filtered lists. */
    private function hideUnavailable(Builder $products, int $storeId): void
    {
        if (str_starts_with(strtolower((string) app(StockPolicy::class)->settings($storeId)?->product_no_longer_sold), 'hide the product')) {
            $this->inStock($products);
        }
    }

    private function inStock(Builder $products): void
    {
        $products->where(function ($match) {
            $match->where('products.track_inventory', 0);
            if (!StockPolicy::ready()) {
                $match->orWhere('products.current_stock', '>', 0);

                return;
            }
            // StockPolicy::levels() in SQL.
            $match->orWhere(fn ($tracked) => $tracked->where('products.inventory_available', 1)->where(fn ($units) => $units
                ->whereRaw('products.current_stock - products.safety_stock > 0 AND (products.backorder_limit IS NULL OR products.current_stock - products.safety_stock + products.backorder_limit - products.qty_backordered > 0)')
                ->orWhere(fn ($backorder) => $backorder->whereRaw("LOWER(COALESCE(products.product_type, '')) <> 'digital'")
                    ->whereRaw('(products.backorder_limit IS NULL OR products.current_stock - products.safety_stock + products.backorder_limit - products.qty_backordered > 0)'))));
        });
    }

    /** Keep only choices the shown filters have. */
    private function chosen(Collection $filters, mixed $input): array
    {
        if (is_string($input)) {
            $input = json_decode($input, true);
        }
        $chosen = [];
        foreach ($filters as $filter) {
            $value = is_array($input) ? $input[self::key($filter)] ?? null : null;
            if ($filter->type === 'price') {
                $range = is_array($value) ? array_filter(['min' => $value['min'] ?? null, 'max' => $value['max'] ?? null], 'is_numeric') : [];
                $chosen['price'] = array_map('floatval', $range);
                continue;
            }
            $values = array_filter(is_array($value) ? $value : [$value], fn ($item) => is_scalar($item) && (string) $item !== '');
            $chosen[self::key($filter)] = array_slice(array_values(array_unique(array_map('strval', $values))), 0, 100);
        }

        return $chosen;
    }

    private function apply(Builder $products, Builder $base, ProductFilter $filter, array $values): void
    {
        if ($values === []) {
            return;
        }
        match ($filter->type) {
            'category' => $products->whereIn('products.id', fn ($query) => $query->select('product_id')->from('category_product')->whereIn('category_id', array_map('intval', $values))),
            'brand'    => $products->whereIn('products.brand_id', array_map('intval', $values)),
            'price'    => $products->when(isset($values['min']), fn ($query) => $query->whereRaw(self::PRICE . ' >= ?', [$values['min']]))
                ->when(isset($values['max']), fn ($query) => $query->whereRaw(self::PRICE . ' <= ?', [$values['max']])),
            'rating'   => $products->whereIn('products.id', fn ($query) => $query->select('product_id')->from('reviews')->where('approved', 1)
                ->groupBy('product_id')->havingRaw('AVG(rating) >= ?', [min(array_map('floatval', $values))])),
            'other'    => $this->applyOther($products, $filter, $values),
            self::OPTION => $products->whereIn('products.id', $this->optionValues($filter)->whereIn('product_option_values.label', $values)->select('used.product_id')),
            self::CUSTOM_FIELD => $products->whereIn('products.id', $this->customFieldProducts($filter, $base, $values)),
            default => null,
        };
    }

    private function applyOther(Builder $products, ProductFilter $filter, array $values): void
    {
        foreach (array_intersect($values, $this->otherChoices($filter)) as $value) {
            match ($value) {
                'hasFreeShipping' => $products->where('products.free_shipping', 1),
                'isFeatured'      => $products->where('products.is_featured', 1),
                'isInStock'       => $this->inStock($products),
            };
        }
    }

    /** @return string[] */
    private function otherChoices(ProductFilter $filter): array
    {
        return array_values(array_filter(array_keys(self::OTHER), fn ($choice) => $filter->settings[$choice] ?? true));
    }

    private function values(ProductFilter $filter, Builder $matching, array $selected, int $storeId): array
    {
        $ids = fn () => (clone $matching)->select('products.id');
        $table = fn (string $name) => DB::connection('tenant')->table($name);
        // rows: value, label, count, position
        $rows = match ($filter->type) {
            'category' => $table('category_product')->join('categories', 'categories.id', '=', 'category_product.category_id')
                ->where('categories.store_id', $storeId)->where('categories.is_visible', 1)->whereIn('category_product.product_id', $ids())
                ->groupBy('categories.id', 'categories.name')
                ->selectRaw('categories.id AS value, categories.name AS label, COUNT(DISTINCT category_product.product_id) AS count, 0 AS position')->get(),
            'brand' => $table('products')->join('brands', 'brands.id', '=', 'products.brand_id')->whereIn('products.id', $ids())
                ->groupBy('brands.id', 'brands.name')->selectRaw('brands.id AS value, brands.name AS label, COUNT(*) AS count, 0 AS position')->get(),
            self::OPTION => $this->optionValues($filter)->whereIn('used.product_id', $ids())->groupBy('product_option_values.label')
                ->selectRaw('product_option_values.label AS value, product_option_values.label AS label, COUNT(DISTINCT used.product_id) AS count, MIN(product_option_values.sort_order) AS position')->get(),
            self::CUSTOM_FIELD => $this->customFieldValues($filter, $matching),
            'rating' => $this->ratings($matching),
            'other'  => collect($this->otherChoices($filter))->map(function ($choice, $index) use ($filter, $matching) {
                $this->applyOther($narrowed = clone $matching, $filter, [$choice]);

                return (object) ['value' => $choice, 'label' => self::OTHER[$choice], 'count' => $narrowed->count(), 'position' => $index];
            })->filter(fn ($row) => $row->count > 0),
        };

        $rows = collect($rows)->take(5000);
        $rows = in_array($filter->type, ['rating', 'other'], true) ? $rows : match ($filter->sort_by) {
            'itemCount'        => $rows->sortBy([['count', 'desc'], ['label', 'asc']]),
            'optionValueOrder' => $rows->sortBy([['position', 'asc'], ['label', 'asc']]),
            default            => $rows->sortBy('label', SORT_NATURAL | SORT_FLAG_CASE),
        };

        return $rows->take(self::MAX_VALUES)->map(fn ($row) => [
            'value' => $row->value, 'label' => $row->label, 'count' => (int) $row->count,
            'isSelected' => in_array((string) $row->value, $selected, true),
        ])->values()->all();
    }

    private function priceRange(Builder $matching): ?array
    {
        $range = (clone $matching)->toBase()->selectRaw('MIN(' . self::PRICE . ') AS min, MAX(' . self::PRICE . ') AS max')->first();

        return $range?->max === null ? null : ['min' => (float) $range->min, 'max' => (float) $range->max];
    }

    /** "4 & up" and so on, from approved reviews. */
    private function ratings(Builder $matching): Collection
    {
        $averages = DB::connection('tenant')->table('reviews')->where('approved', 1)->whereIn('product_id', (clone $matching)->select('products.id'))
            ->groupBy('product_id')->selectRaw('AVG(rating) AS average')->pluck('average');

        return collect([4, 3, 2, 1])->map(fn ($stars, $index) => (object) [
            'value' => $stars, 'label' => "{$stars} & up", 'count' => $averages->filter(fn ($average) => (float) $average >= $stars)->count(), 'position' => $index,
        ])->filter(fn ($row) => $row->count > 0);
    }

    /** Values of an option by its display name; a product using a shared option has the shared one's values. */
    private function optionValues(ProductFilter $filter)
    {
        return DB::connection('tenant')->table('product_options as used')
            ->join('product_options as defined', fn ($join) => $join->whereRaw('defined.id = COALESCE(used.shared_option_id, used.id)'))
            ->join('product_option_values', 'product_option_values.option_id', '=', 'defined.id')
            ->whereNotNull('used.product_id')->where('used.kind', ProductOption::OPTION)
            ->where('used.store_id', $filter->store_id)->where('defined.display_name', $filter->source_name);
    }

    private function optionNames(int $storeId): Collection
    {
        return DB::connection('tenant')->table('product_options')->where('store_id', $storeId)->where('kind', ProductOption::OPTION)
            ->distinct()->orderBy('display_name')->pluck('display_name')->unique(fn ($name) => mb_strtolower($name))->take(self::MAX_VALUES);
    }

    private function customFieldNames(int $storeId): Collection
    {
        $names = [];
        foreach ($this->customFields(Product::query()->where('store_id', $storeId)) as $fields) {
            foreach (array_keys($fields) as $name) {
                $names[mb_strtolower((string) $name)] ??= (string) $name;
            }
        }
        ksort($names);

        return collect(array_values($names))->take(self::MAX_VALUES);
    }

    private function customFieldValues(ProductFilter $filter, Builder $matching): Collection
    {
        $rows = [];
        foreach ($this->customFields($matching) as $fields) {
            $value = $this->customField($fields, $filter->source_name);
            if ($value !== null) {
                $rows[mb_strtolower($value)] ??= (object) ['value' => $value, 'label' => $value, 'count' => 0, 'position' => 0];
                $rows[mb_strtolower($value)]->count++;
            }
        }

        return collect(array_values($rows));
    }

    /** @return int[] */
    private function customFieldProducts(ProductFilter $filter, Builder $base, array $values): array
    {
        $wanted = array_flip(array_map('mb_strtolower', $values));
        $ids = [];
        foreach ($this->customFields($base) as $id => $fields) {
            $value = $this->customField($fields, $filter->source_name);
            if ($value !== null && isset($wanted[mb_strtolower($value)])) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    private function customField(array $fields, ?string $name): ?string
    {
        foreach ($fields as $field => $value) {
            if (mb_strtolower((string) $field) === mb_strtolower((string) $name)) {
                return $value;
            }
        }

        return null;
    }

    /** @return iterable<int, array<string, string>> product id => name => value */
    private function customFields(Builder $products): iterable
    {
        $rows = (clone $products)->toBase()->reorder()->whereNotNull('products.custom_fields')->whereNotIn('products.custom_fields', ['', '[]', '{}', 'null'])
            ->select(['products.id', 'products.custom_fields'])->cursor();
        foreach ($rows as $row) {
            $fields = json_decode((string) $row->custom_fields, true);
            $clean = [];
            foreach (is_array($fields) ? $fields : [] as $name => $value) {
                // Stored as {"name": "value"} or as [{"name", "value"}].
                if (is_array($value)) {
                    [$name, $value] = [$value['name'] ?? '', $value['value'] ?? ''];
                }
                $name = trim((string) $name, "\" \t");
                $value = is_scalar($value) ? trim((string) $value, "\" \t") : '';
                if ($name !== '' && $value !== '') {
                    $clean[$name] = $value;
                }
            }
            if ($clean !== []) {
                yield (int) $row->id => $clean;
            }
        }
    }
}
