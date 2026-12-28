<?php

namespace App\Services\Catalog;

use App\Models\Product;
use App\Models\ProductOption;
use App\Models\ProductOptionValue;
use App\Models\ProductVariant;
use App\Services\Shipping\ShippingPackageBuilder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\ValidationException;

/**
 * Turns what a shopper (or staff member) chose on a product into the products
 * row that is put in the cart or order:
 *
 *   selections: [{"optionId": 12, "valueId": 40}, {"optionId": 15, "value": "For Sam"}]
 *
 * valueId is used by the choice and pick list types; value by checkbox
 * (true/false), text, number, date ("2027-01-31") and file (the fileToken of
 * the upload endpoint).
 */
class ProductSelections
{
    public function __construct(private VariantCatalog $variants)
    {
    }

    /**
     * @param array|null $selections as sent
     * @param int|null $variantId instead of the option choices
     * @param bool $persist false: only look (price check); a configured row that does not exist yet is not made
     * @return array{product: Product, variant: ?ProductVariant, modifiers: array<int, array>}
     *   product: the row to sell; with persist false the product or variant without its modifiers
     * @throws ValidationException
     */
    public function resolve(Product $product, ?array $selections, ?int $variantId = null, bool $persist = true): array
    {
        // Already a sellable row (cart quantity buttons, reorder, SKU).
        if ($product->getAttribute('item_type') === Product::ITEM_TYPE_CONFIGURED) {
            return ['product' => $product, 'variant' => null, 'modifiers' => $product->configuration?->selections ?? []];
        }
        if ($product->getAttribute('item_type') === Product::ITEM_TYPE_VARIANT) {
            $variantId ??= $product->variant?->id;
            $product = Product::query()->findOrFail($product->parent_id);
        }
        if (!$product->has_options) {
            return ['product' => $product, 'variant' => null, 'modifiers' => []];
        }

        $chosen = [];
        foreach ($selections ?? [] as $selection) {
            if (is_array($selection) && isset($selection['optionId'])) {
                $chosen[(int) $selection['optionId']] = $selection;
            }
        }
        $all = $this->variants->options((int) $product->id);
        $unknown = array_diff(array_keys($chosen), $all->pluck('id')->all());
        if ($unknown !== []) {
            throw ValidationException::withMessages(['selections' => ['Unknown option: ' . implode(', ', $unknown) . '.']]);
        }

        $variant = $this->variant($product, $all->where('kind', ProductOption::OPTION), $chosen, $variantId);
        $source = $variant ? Product::query()->findOrFail($variant->sellable_product_id) : $product;
        $modifiers = [];
        foreach ($all->where('kind', ProductOption::MODIFIER) as $modifier) {
            $read = $this->read($modifier, $chosen[$modifier->id] ?? null, (int) $product->store_id);
            if ($read !== null) {
                $modifiers[] = $read;
            }
        }

        return [
            'product'   => $modifiers !== [] && $persist ? $this->variants->configured($source, $modifiers) : $source,
            'variant'   => $variant,
            'modifiers' => $modifiers,
        ];
    }

    /** Names of the options and required modifiers a row still needs. @return string[] */
    public function missingFor(Product $row): array
    {
        if ($row->getAttribute('item_type') === Product::ITEM_TYPE_CONFIGURED) {
            return [];
        }
        $isVariant = $row->getAttribute('item_type') === Product::ITEM_TYPE_VARIANT;
        if (!$isVariant && !$row->has_options) {
            return [];
        }

        return $this->variants->options((int) $row->catalog_id)
            ->filter(fn ($option) => $option->kind === ProductOption::OPTION ? !$isVariant : $option->is_required)
            ->map(fn ($option) => $option->definition()->display_name)->values()->all();
    }

    private function variant(Product $product, $options, array $chosen, ?int $variantId): ?ProductVariant
    {
        if ($options->isEmpty()) {
            return null;
        }
        if ($variantId !== null) {
            $variant = ProductVariant::query()->where('product_id', $product->id)->find($variantId);

            return $variant ?? throw ValidationException::withMessages(['variantId' => ['This variant does not belong to the product.']]);
        }
        $ids = [];
        $errors = [];
        foreach ($options as $option) {
            $name = $option->definition()->display_name;
            $valueId = (int) ($chosen[$option->id]['valueId'] ?? $chosen[$option->id]['value'] ?? 0);
            if ($valueId === 0) {
                $errors[] = "Please choose {$name}.";
            } elseif (!$option->availableValues()->contains('id', $valueId)) {
                $errors[] = "Choose one of the values of {$name}.";
            } else {
                $ids[] = $valueId;
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages(['selections' => $errors]);
        }
        sort($ids);

        return ProductVariant::query()->where('product_id', $product->id)->where('combination', implode('-', $ids))->first()
            ?? throw ValidationException::withMessages(['selections' => ['This combination is not available.']]);
    }

    /** One modifier's choice as it is kept with the configured row; null when nothing was chosen. */
    private function read(ProductOption $modifier, ?array $chosen, int $storeId): ?array
    {
        $definition = $modifier->definition();
        $settings = $definition->settings ?? [];
        $name = $definition->display_name;
        $fail = fn (string $message) => throw ValidationException::withMessages(['selections' => [$message]]);
        $raw = $chosen['valueId'] ?? $chosen['value'] ?? null;
        if (is_array($raw)) {
            $fail("{$name} is not valid.");
        }
        $raw = is_string($raw) ? trim($raw) : $raw;
        $base = ['optionId' => (int) $modifier->id, 'name' => $name, 'type' => $definition->type];

        if ($definition->type === 'checkbox') {
            $isChecked = filter_var($raw, FILTER_VALIDATE_BOOLEAN);
            if (!$isChecked) {
                return $modifier->is_required ? $fail("{$name} must be ticked.") : null;
            }
            $value = $modifier->availableValues()->first();

            return $value ? $base + $this->choice($value) : null;
        }
        if ($raw === null || $raw === '') {
            return $modifier->is_required ? $fail("Please choose {$name}.") : null;
        }
        if ($modifier->hasValues()) {
            $value = $modifier->availableValues()->firstWhere('id', (int) $raw) ?? $fail("Choose one of the values of {$name}.");

            return $base + $this->choice($value) + ($definition->type === ProductOption::PICK_LIST ? $this->picked($value, $settings, $storeId, $fail) : []);
        }

        return $base + match ($definition->type) {
            'textField', 'multiLineTextField' => $this->text($name, (string) $raw, $settings, $definition->type, $fail),
            'numbersOnlyTextField' => $this->number($name, $raw, $settings, $fail),
            'dateField' => $this->date($name, (string) $raw, $settings, $storeId, $fail),
            'fileUpload' => $this->file($name, (string) $raw, $modifier, $fail),
        };
    }

    private function choice(ProductOptionValue $value): array
    {
        return array_filter([
            'valueId' => (int) $value->id, 'value' => (int) $value->id, 'label' => $value->label,
            'priceAdjustment' => $value->settings['priceAdjustment'] ?? null,
            'weightAdjustment' => $value->settings['weightAdjustment'] ?? null,
        ], fn ($item) => $item !== null);
    }

    private function picked(ProductOptionValue $value, array $settings, int $storeId, \Closure $fail): array
    {
        $product = Product::query()->where('store_id', $storeId)->find((int) ($value->settings['productId'] ?? 0));
        if (!$product || $product->has_options) {
            $fail("{$value->label} is no longer available.");
        }
        $adjustsInventory = (bool) ($settings['adjustsInventory'] ?? false);
        if ($adjustsInventory && !app(\App\Services\StockPolicy::class)->canSell($product, 1)) {
            $fail("{$value->label} is out of stock.");
        }

        return [
            'pickedProductId'  => (int) $product->id,
            'adjustsInventory' => $adjustsInventory,
            'pickedPrice'      => ($settings['adjustsPrice'] ?? false) ? \App\Services\ProductPricing::basePrice($product) : 0.0,
            // "package" and "weight" both ship the picked product with the line.
            'pickedWeight'     => ($settings['shippingCalculation'] ?? 'none') === 'none' ? 0.0 : ShippingPackageBuilder::unitWeight($product),
        ];
    }

    private function text(string $name, string $text, array $settings, string $type, \Closure $fail): array
    {
        $length = mb_strlen($text);
        if ($length < (int) ($settings['minLength'] ?? 0)) {
            $fail("{$name} needs at least {$settings['minLength']} characters.");
        }
        $maxLength = (int) ($settings['maxLength'] ?? 0) ?: 2000;
        if ($length > $maxLength) {
            $fail("{$name} can have {$maxLength} characters.");
        }
        if ($type === 'textField' && preg_match('/[\r\n]/', $text)) {
            $fail("{$name} must be one line.");
        }
        $maxLines = (int) ($settings['maxLines'] ?? 0);
        if ($type === 'multiLineTextField' && $maxLines > 0 && count(preg_split('/\r\n|\r|\n/', $text)) > $maxLines) {
            $fail("{$name} can have {$maxLines} lines.");
        }

        return ['value' => $text, 'label' => $text];
    }

    private function number(string $name, mixed $raw, array $settings, \Closure $fail): array
    {
        if (!is_numeric($raw)) {
            $fail("{$name} must be a number.");
        }
        $number = $raw + 0;
        if (($settings['isWholeNumber'] ?? false) && floor($number) != $number) {
            $fail("{$name} must be a whole number.");
        }
        if (isset($settings['minValue']) && $number < $settings['minValue']) {
            $fail("{$name} must be {$settings['minValue']} or more.");
        }
        if (isset($settings['maxValue']) && $number > $settings['maxValue']) {
            $fail("{$name} must be {$settings['maxValue']} or less.");
        }

        return ['value' => (string) $number, 'label' => (string) $number];
    }

    private function date(string $name, string $raw, array $settings, int $storeId, \Closure $fail): array
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $raw);
        if (!$date || $date->format('Y-m-d') !== $raw) {
            $fail("{$name} must be a date (YYYY-MM-DD).");
        }
        $format = fn ($value) => \App\Support\StoreFormat::calendarDate($value, $storeId);
        if (!empty($settings['earliestDate']) && $raw < $settings['earliestDate']) {
            $fail("{$name} must be {$format($settings['earliestDate'])} or later.");
        }
        if (!empty($settings['latestDate']) && $raw > $settings['latestDate']) {
            $fail("{$name} must be {$format($settings['latestDate'])} or earlier.");
        }

        return ['value' => $raw, 'label' => (string) $format($raw)];
    }

    /** The upload endpoint's token: made here, so a shopper cannot point to another file. */
    private function file(string $name, string $token, ProductOption $modifier, \Closure $fail): array
    {
        try {
            $file = json_decode(Crypt::decryptString($token), true);
        } catch (\Throwable) {
            $file = null;
        }
        if (!is_array($file) || (int) ($file['storeId'] ?? 0) !== (int) $modifier->store_id || (int) ($file['optionId'] ?? 0) !== (int) $modifier->id) {
            $fail("Upload a file for {$name} again.");
        }

        return ['value' => $file['path'], 'label' => $file['name'], 'filePath' => $file['path']];
    }

    public static function fileToken(ProductOption $modifier, string $path, string $name): string
    {
        return Crypt::encryptString(json_encode(['storeId' => (int) $modifier->store_id, 'optionId' => (int) $modifier->id, 'path' => $path, 'name' => $name]));
    }
}
