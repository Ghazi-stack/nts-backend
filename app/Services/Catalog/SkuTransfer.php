<?php

namespace App\Services\Catalog;

use App\Http\Controllers\api\Admin\ProductOptionController;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\ProductInventoryFields;
use App\Support\CsvSafe;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Products > Export SKUs / Import SKUs: the variants of every product as CSV. */
class SkuTransfer
{
    public const MAX_ROWS = 10000;

    /** column => field of ProductOptionController::saveVariants() */
    private const FIELDS = [
        'SKU' => 'sku', 'Price' => 'price', 'Sale Price' => 'salePrice', 'MSRP' => 'msrp', 'Cost Price' => 'costPrice',
        'Weight' => 'weight', 'Width' => 'width', 'Height' => 'height', 'Depth' => 'depth',
        'Purchasable' => 'isPurchasable', 'Stock Level' => 'currentStock', 'Low Stock Level' => 'lowStock',
        'Safety Stock' => 'safetyStock', 'UPC/EAN' => 'upc', 'MPN' => 'mpn', 'GTIN' => 'gtin', 'BPN' => 'bpn',
    ];

    /** The variant is found by these; Product Name and Options only help the reader. */
    private const KEYS = ['Variant ID', 'Product SKU', 'Product Name', 'Options'];

    public static function columns(): array
    {
        return [...self::KEYS, ...array_keys(self::FIELDS)];
    }

    /** @param resource $stream */
    public function export(int $storeId, $stream, array $productIds = []): int
    {
        fwrite($stream, "\xEF\xBB\xBF");
        fputcsv($stream, self::columns(), ',', '"', '');
        $count = 0;
        ProductVariant::query()->with(['sellable.identifiers'])->where('store_id', $storeId)
            ->when($productIds, fn ($query) => $query->whereIn('product_id', $productIds))
            ->orderBy('id')->chunkById(200, function ($variants) use ($stream, &$count) {
                $products = Product::query()->whereIn('id', $variants->pluck('product_id')->unique())->get(['id', 'sku', 'name'])->keyBy('id');
                foreach ($variants as $variant) {
                    $row = $variant->sellable;
                    $product = $products->get($variant->product_id);
                    if (!$row || !$product) {
                        continue;
                    }
                    $options = array_map(fn ($choice) => "{$choice['name']}={$choice['value']}", SellableItems::choices($row));
                    fputcsv($stream, CsvSafe::row([
                        $variant->id, $product->sku, $product->name, implode('; ', $options),
                        $row->sku, $variant->price, $variant->sale_price, $variant->msrp, $variant->cost_price,
                        $variant->weight, $variant->width, $variant->height, $variant->depth,
                        $variant->is_purchasable ? 'Y' : 'N', $row->current_stock, $row->low_stock, $row->safety_stock,
                        $row->identifiers?->upc, $row->identifiers?->mpn, $row->identifiers?->gtin, $row->identifiers?->bpn,
                    ]), ',', '"', '');
                    $count++;
                }
            });

        return $count;
    }

    /**
     * Change existing variants, found by Variant ID, else by SKU, else by
     * Product SKU and Options. A column that is not in the file is left alone;
     * an empty price or size goes back to the product's. A wrong row is
     * reported and the others are saved.
     *
     * @return array{updated: int, skipped: int, errors: array<int, array{row: int, message: string}>}
     */
    public function import(int $storeId, string $path): array
    {
        $file = fopen($path, 'r');
        $header = array_map(fn ($name) => trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $name)), fgetcsv($file, 0, ',', '"', '') ?: []);
        $positions = array_change_key_case(array_flip($header));
        if (array_intersect(['variant id', 'sku', 'product sku'], array_keys($positions)) === []) {
            fclose($file);
            throw ValidationException::withMessages(['file' => ['The file needs a "Variant ID" or "SKU" column.']]);
        }

        $result = ['updated' => 0, 'skipped' => 0, 'errors' => []];
        $changedProducts = [];
        for ($line = 2; ($cells = fgetcsv($file, 0, ',', '"', '')) !== false; $line++) {
            if ($cells === [null] || implode('', $cells) === '') {
                continue;
            }
            if ($line > self::MAX_ROWS + 1) {
                $result['errors'][] = ['row' => $line, 'message' => 'A file can have ' . self::MAX_ROWS . ' rows; the rest was not read.'];
                break;
            }
            $cell = fn (string $column) => isset($positions[strtolower($column)]) ? CsvSafe::import(trim((string) ($cells[$positions[strtolower($column)]] ?? ''))) : null;
            try {
                $variant = $this->find($storeId, $cell);
                $input = $this->fields($cell) + ['id' => $variant->id];
                $product = Product::query()->findOrFail($variant->product_id);
                DB::connection('tenant')->transaction(fn () => app(ProductOptionController::class)->saveVariants($product, [$input]));
                $changedProducts[$product->id] = $product;
                $result['updated']++;
            } catch (ValidationException $exception) {
                $result['skipped']++;
                $result['errors'][] = ['row' => $line, 'message' => collect($exception->errors())->flatten()->first()];
            }
        }
        fclose($file);
        foreach ($changedProducts as $product) {
            app(VariantCatalog::class)->sync($product);
        }

        return $result;
    }

    private function find(int $storeId, \Closure $cell): ProductVariant
    {
        $variants = ProductVariant::query()->where('store_id', $storeId);
        $id = (string) $cell('Variant ID');
        if ($id !== '') {
            return $variants->find((int) $id) ?? $this->fail("Variant {$id} was not found.");
        }
        $productSku = (string) $cell('Product SKU');
        $options = (string) $cell('Options');
        if ($productSku !== '' && $options !== '') {
            $product = Product::query()->where('store_id', $storeId)->where('sku', $productSku)->first() ?? $this->fail("Product {$productSku} was not found.");
            $wanted = $this->normalized(explode(';', $options));
            $match = (clone $variants)->with('sellable')->where('product_id', $product->id)->get()->first(fn ($variant) => $variant->sellable
                && $this->normalized(array_map(fn ($choice) => "{$choice['name']}={$choice['value']}", SellableItems::choices($variant->sellable))) === $wanted);

            return $match ?? $this->fail("{$productSku} has no variant with {$options}.");
        }
        $sku = (string) $cell('SKU');
        if ($sku === '') {
            $this->fail('The row has no Variant ID, SKU or Product SKU with Options.');
        }

        return $variants->whereHas('sellable', fn ($query) => $query->where('sku', $sku))->first() ?? $this->fail("SKU {$sku} was not found.");
    }

    private function normalized(array $choices): array
    {
        $choices = array_filter(array_map(fn ($choice) => mb_strtolower(preg_replace('/\s*=\s*/', '=', trim($choice))), $choices));
        sort($choices);

        return $choices;
    }

    private function fields(\Closure $cell): array
    {
        $fields = [];
        foreach (self::FIELDS as $column => $field) {
            $value = $cell($column);
            if ($value === null) {
                continue;
            }
            if ($value === '' && in_array($field, ['sku', 'isPurchasable', 'currentStock', 'lowStock', 'safetyStock'], true)) {
                continue; // these have no "use the product's" state
            }
            $fields[$field] = $field === 'isPurchasable' ? in_array(strtolower($value), ['y', 'yes', '1', 'true'], true) : ($value === '' ? null : $value);
        }
        $amount = 'nullable|numeric|min:0|max:999999999';
        $names = array_flip(self::FIELDS);
        Validator::make($fields, [
            'sku' => 'string|max:255', 'price' => $amount, 'salePrice' => $amount, 'msrp' => $amount, 'costPrice' => $amount,
            'weight' => $amount, 'width' => $amount, 'height' => $amount, 'depth' => $amount,
            'currentStock' => 'integer|min:0|max:2147483647', 'lowStock' => 'integer|min:0|max:2147483647',
            'upc' => 'nullable|string|max:255', 'mpn' => 'nullable|string|max:255', 'gtin' => 'nullable|string|max:255', 'bpn' => 'nullable|string|max:255',
        ] + ProductInventoryFields::rules(), [], $names)->validate();

        return $fields;
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['row' => [$message]]);
    }
}
