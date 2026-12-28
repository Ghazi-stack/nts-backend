<?php

namespace App\Http\Controllers\api\Web;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductOption;
use App\Services\Catalog\ModifierPricing;
use App\Services\Catalog\OptionPresenter;
use App\Services\Catalog\OptionWriter;
use App\Services\Catalog\ProductSelections;
use App\Services\ProductPricing;
use App\Services\Shipping\ShippingPackageBuilder;
use App\Services\StockPolicy;
use App\Support\CatalogFeatures;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** What the product page needs while a shopper chooses. */
class StorefrontProductOptionController extends Controller
{
    /**
     * POST /api/web/products/{productId}/selection {"selections", "variantId", "quantity"}
     * Price, SKU, photo, weight and stock of the current choices. Nothing is saved.
     */
    public function select(Request $request, int $productId, ProductSelections $selections, StockPolicy $stock, OptionPresenter $presenter): JsonResponse
    {
        $validated = $request->validate(['selections' => 'nullable|array|max:70', 'variantId' => 'nullable|integer', 'quantity' => 'nullable|integer|min:1']);
        $product = $this->product($productId);
        $chosen = $selections->resolve($product, $validated['selections'] ?? null, $validated['variantId'] ?? null, false);
        $row = $chosen['product'];
        $quantity = (int) ($validated['quantity'] ?? 1);
        if ($chosen['modifiers'] !== [] && $row->getAttribute('item_type') !== Product::ITEM_TYPE_CONFIGURED) {
            // Priced as the row add-cart would make, without making it.
            $row = (clone $row)->setRelation('sourceProduct', $row)
                ->setRelation('configuration', new \App\Models\ProductConfiguration(['selections' => $chosen['modifiers']]));
            $row->setAttribute('item_type', Product::ITEM_TYPE_CONFIGURED);
        }

        return response()->json(['status' => true, 'data' => [
            'variantId'  => $chosen['variant']?->id,
            'sku'        => $row->sku,
            ...ProductPricing::fields($row),
            'unitPrice'  => ProductPricing::unitPrice($row, $quantity),
            'weight'     => ModifierPricing::weight(ShippingPackageBuilder::unitWeight($chosen['product']), $chosen['modifiers']),
            'dimensions' => $row->dimensions ?? [],
            'imageUrl'   => $presenter->imageUrl($chosen['variant']),
            'isPurchasable' => (bool) $row->allow_purchase,
            ...$stock->productFields($row),
            'stockPosition' => $stock->position($row, $quantity),
        ]]);
    }

    /**
     * POST /api/web/products/{productId}/option-files (multipart: optionId, file)
     * The returned fileToken is the "value" of the file upload modifier.
     */
    public function upload(Request $request, int $productId): JsonResponse
    {
        CatalogFeatures::require();
        $product = $this->product($productId);
        $optionId = (int) $request->validate(['optionId' => 'required|integer'])['optionId'];
        $option = ProductOption::query()->with('sharedOption')->where('product_id', $product->id)->find($optionId);
        if (!$option || $option->definition()->type !== 'fileUpload') {
            return response()->json(['status' => false, 'message' => 'This option does not take a file.'], 422);
        }
        $settings = $option->definition()->settings ?? [];
        $extensions = $settings['allowedExtensions'] ?? OptionWriter::FILE_EXTENSIONS;
        $file = $request->validate(['file' => [
            'required', 'file', 'max:' . (int) ($settings['maxFileSizeKb'] ?? 10240),
            // Both what the file is and what it is called.
            'mimes:' . implode(',', $extensions), 'extensions:' . implode(',', $extensions),
        ]])['file'];

        // Private: only signed links to it are given out.
        $path = $file->storeAs(current_legacy_store_id() . '/option_files/' . $product->id, Str::random(40) . '.' . strtolower($file->getClientOriginalExtension()), ['disk' => 's3', 'visibility' => 'private']);
        if (!$path) {
            return response()->json(['status' => false, 'message' => 'The file could not be saved.'], 500);
        }
        $name = Str::limit(basename(str_replace('\\', '/', $file->getClientOriginalName())), 150, '');

        return response()->json(['status' => true, 'data' => ['fileToken' => ProductSelections::fileToken($option, $path, $name), 'fileName' => $name]], 201);
    }

    private function product(int $productId): Product
    {
        return Product::query()->where('store_id', current_store_id())->where('visible_on_storefront', 1)
            ->tap(fn ($products) => \App\Services\Catalog\CategoryAccess::applyToProducts($products))->find($productId)
            ?? abort(response()->json(['status' => false, 'message' => 'Product not found.'], 404));
    }
}
