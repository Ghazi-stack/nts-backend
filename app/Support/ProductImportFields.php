<?php

namespace App\Support;

/**
 * The product fields a mapped product import can fill (BigCommerce's
 * "Link Import Fields" step), and the automatic matching of spreadsheet
 * columns to them.
 *
 * Field keys are the API contract (camelCase). Labels are BigCommerce's
 * CSV headings, so a BigCommerce export maps itself. Image fields repeat per
 * image: productImageFile1, productImageDescription1, ... productImageFile2.
 */
final class ProductImportFields
{
    /** Images numbered "- 1" ... "- N" in the headings; at least one is always offered. */
    public const MAX_IMAGES = 50;

    /** BigCommerce's option types (step 1 "Default Option Type"). */
    public const OPTION_TYPES = ['C', 'RB', 'RT', 'S', 'P', 'PI', 'CS'];

    /**
     * key => [label, aliases, bulk-edit aliases, supported, group].
     * Aliases are compared after normalizeHeading(). Bulk-edit aliases apply
     * only when the file was exported with the Bulk Edit template (our own
     * product export uses it): there "Retail Price" is the price.
     */
    private const FIELDS = [
        'itemType'                 => ['Item Type', [], [], true, 'product'],
        'productId'                => ['Product ID', [], ['Product ID'], false, 'product'],
        'productName'              => ['Product Name', ['name', 'product title', 'title'], ['Name'], true, 'product'],
        'productType'              => ['Product Type', [], ['Product Type'], true, 'product'],
        'productCodeSku'           => ['Product Code/SKU', ['sku', 'product code', 'code'], ['Code'], true, 'product'],
        'brandName'                => ['Brand Name', ['brand', 'manufacturer'], ['Brand'], true, 'product'],
        'category'                 => ['Category', ['categories'], ['Category Details'], true, 'product'],
        'productWeight'            => ['Product Weight', ['weight'], ['Weight'], true, 'dimensions'],
        'productDescription'       => ['Product Description', ['description'], ['Description'], true, 'product'],
        'price'                    => ['Price', ['unit price', 'product price'], ['Retail Price'], true, 'pricing'],
        'retailPrice'              => ['Retail Price', ['msrp'], [], true, 'pricing'],
        'salePrice'                => ['Sale Price', ['special price'], ['Sale Price'], true, 'pricing'],
        'costPrice'                => ['Cost Price', ['cost'], ['Cost Price'], true, 'pricing'],
        'backorderMessageId'       => ['Backorder Message ID', [], [], true, 'inventory'],
        'currentStockLevel'        => ['Current Stock Level', ['stock', 'stock level', 'quantity'], ['Stock Level'], true, 'inventory'],
        'trackInventory'           => ['Track Inventory', ['product inventoried'], ['Product Inventoried'], true, 'inventory'],
        'lowStockLevel'            => ['Low Stock Level', ['low stock'], ['Low Stock Level'], true, 'inventory'],
        'sortOrder'                => ['Sort Order', [], [], true, 'storefront'],
        'productVisible'           => ['Product Visible', ['product visible?', 'visible'], ['Product Visible'], true, 'storefront'],
        'allowPurchases'           => ['Allow Purchases?', ['allow purchases', 'allow purchase'], ['Allow Purchases'], true, 'storefront'],
        'availability'             => ['Availability', ['product availability'], ['Product Availability'], true, 'storefront'],
        'minimumPurchaseQuantity'  => ['Minimum Purchase Quantity', [], [], true, 'storefront'],
        'maximumPurchaseQuantity'  => ['Maximum Purchase Quantity', [], [], true, 'storefront'],
        'freeShipping'             => ['Free Shipping', [], ['Free Shipping'], true, 'shipping'],
        'fixedShippingCost'        => ['Fixed Shipping Cost', ['fixed shipping', 'fixed shipping price'], ['Fixed Shipping Price'], true, 'shipping'],
        'productWidth'             => ['Product Width', ['width'], ['Width'], true, 'dimensions'],
        'productHeight'            => ['Product Height', ['height'], ['Height'], true, 'dimensions'],
        'productDepth'             => ['Product Depth', ['depth'], ['Depth'], true, 'dimensions'],
        'productWarranty'          => ['Product Warranty', ['warranty'], ['Warranty'], true, 'product'],
        'binPickingNumber'         => ['Bin Picking Number', ['bpn'], [], true, 'identifiers'],
        'productCondition'         => ['Product Condition', ['condition'], ['Product Condition'], true, 'product'],
        'showProductCondition'     => ['Show Product Condition?', ['show product condition'], [], true, 'product'],
        'productUpcEan'            => ['Product UPC/EAN', ['upc', 'ean', 'upc/ean'], [], true, 'identifiers'],
        'productTaxClass'          => ['Product Tax Class', ['tax class'], [], true, 'tax'],
        'taxProviderTaxCode'       => ['Tax Provider Tax Code', ['product tax code', 'tax code'], ['Product Tax Code'], true, 'tax'],
        'searchKeywords'           => ['Search Keywords', ['keywords'], [], true, 'seo'],
        'pageTitle'                => ['Page Title', ['meta title'], ['Page Title'], true, 'seo'],
        'metaKeywords'             => ['Meta Keywords', [], ['META Keywords'], true, 'seo'],
        'metaDescription'          => ['Meta Description', [], ['META Description'], true, 'seo'],
        'productUrl'               => ['Product URL', [], ['Product URL'], true, 'seo'],
        'redirectOldUrl'           => ['Redirect Old URL?', ['redirect old url'], ['Redirect Old URL?'], true, 'seo'],
        'optionSet'                => ['Option Set', [], [], true, 'options'],
        'optionSetAlign'           => ['Option Set Align', [], [], true, 'options'],
        'stopProcessingRules'      => ['Stop Processing Rules', [], [], true, 'options'],
        'productCustomFields'      => ['Product Custom Fields', ['custom fields'], ['Product Custom Fields'], true, 'product'],
        'productImages'            => ['Product Images', [], ['Images'], true, 'images'],
        'productFile'              => ['Product File', [], [], false, 'downloads'],
        'productFileDescription'   => ['Product File Description', [], [], false, 'downloads'],
        'productFileMaxDownloads'  => ['Product File Max Downloads', [], [], false, 'downloads'],
        'productFileExpiresAfter'  => ['Product File Expires After', [], [], false, 'downloads'],
        'productMetadata'          => ['Product Metadata', [], [], false, 'product'],
        'shippingGroups'           => ['Shipping Groups', [], [], false, 'shipping'],
        'originLocations'          => ['Origin Locations', [], [], false, 'shipping'],
        'dimensionalRules'         => ['Dimensional Rules', [], [], false, 'shipping'],
        'eventDateRequired'        => ['Event Date Required?', ['event date required'], [], true, 'eventDate'],
        'eventDateName'            => ['Event Date Name', [], [], false, 'eventDate'],
        'eventDateIsLimited'       => ['Event Date Is Limited?', [], [], false, 'eventDate'],
        'eventDateStartDate'       => ['Event Date Start Date', [], [], false, 'eventDate'],
        'eventDateEndDate'         => ['Event Date End Date', [], [], false, 'eventDate'],
        'globalTradeItemNumber'    => ['Global Trade Item Number', ['gtin', 'gps global trade item number'], [], true, 'identifiers'],
        'manufacturerPartNumber'   => ['Manufacturer Part Number', ['mpn', 'gps manufacturer part number'], [], true, 'identifiers'],
        // This platform's own columns (written by the original import too).
        'distributorName'          => ['Distributor Name', [], [], true, 'extra'],
        'distributorSku'           => ['Distributor SKU', [], [], true, 'extra'],
        'gpsGender'                => ['GPS Gender', [], [], true, 'extra'],
        'gpsAgeGroup'              => ['GPS Age Group', [], [], true, 'extra'],
        'gpsEnabled'               => ['GPS Enabled', [], [], true, 'extra'],
        'myobAssetAcct'            => ['MYOB Asset Acct', [], [], true, 'extra'],
        'myobIncomeAcct'           => ['MYOB Income Acct', [], [], true, 'extra'],
        'myobExpenseAcct'          => ['MYOB Expense Acct', [], [], true, 'extra'],
    ];

    /** Per-image fields: key prefix => [label prefix, extra aliases]. */
    private const IMAGE_FIELDS = [
        'productImageFile'        => ['Product Image File', ['product image']],
        'productImageUrl'         => ['Product Image URL', []],
        'productImageDescription' => ['Product Image Description', []],
        'productImageIsThumbnail' => ['Product Image Is Thumbnail', []],
        'productImageSort'        => ['Product Image Sort', []],
    ];

    /** Fields that identify a product: at least one must be mapped. */
    public const IDENTIFYING = ['productName', 'productCodeSku'];

    /**
     * Every field offered for these headings, in BigCommerce's order, with
     * image fields for each numbered image the headings contain.
     *
     * @param  array<int, string>  $headings
     * @return array<int, array{field: string, label: string, group: string, supported: bool}>
     */
    public static function catalogue(array $headings = []): array
    {
        $fields = [];
        foreach (self::FIELDS as $key => [$label, , , $supported, $group]) {
            if ($key === 'productImages') {
                foreach (range(1, self::imageCount($headings)) as $number) {
                    foreach (self::IMAGE_FIELDS as $prefix => [$imageLabel]) {
                        $fields[] = [
                            'field'     => $prefix . $number,
                            'label'     => $imageLabel . ' - ' . $number,
                            'group'     => 'images',
                            'supported' => true,
                        ];
                    }
                }
            }
            $fields[] = ['field' => $key, 'label' => $label, 'group' => $group, 'supported' => $supported];
        }

        return $fields;
    }

    /** @return array<int, string> every valid field key for these headings */
    public static function keys(array $headings = []): array
    {
        return array_column(self::catalogue($headings), 'field');
    }

    public static function isSupported(string $field): bool
    {
        if (isset(self::FIELDS[$field])) {
            return self::FIELDS[$field][3];
        }

        return self::imageField($field) !== null;
    }

    /**
     * For an image field key: [prefix, number]. Null for other keys.
     *
     * @return array{0: string, 1: int}|null
     */
    public static function imageField(string $field): ?array
    {
        foreach (array_keys(self::IMAGE_FIELDS) as $prefix) {
            if (preg_match('/^' . $prefix . '([1-9][0-9]*)$/', $field, $m) && (int) $m[1] <= self::MAX_IMAGES) {
                return [$prefix, (int) $m[1]];
            }
        }

        return null;
    }

    /**
     * Column index for each field, matched by heading: BigCommerce labels,
     * then aliases. A column is used for one field at most; each field takes
     * the first column that matches it. Unmatched fields are null.
     *
     * @param  array<int, string>  $headings  column index => heading
     * @return array<string, int|null>
     */
    public static function autoMap(array $headings, bool $bulkEditTemplate = false): array
    {
        $byHeading = [];
        foreach ($headings as $index => $heading) {
            $normalized = self::normalizeHeading((string) $heading);
            if ($normalized !== '' && !isset($byHeading[$normalized])) {
                $byHeading[$normalized] = (int) $index;
            }
        }

        $map = [];
        $used = [];
        $take = function (string $field, array $candidates) use (&$map, &$used, $byHeading): void {
            foreach ($candidates as $candidate) {
                $index = $byHeading[self::normalizeHeading($candidate)] ?? null;
                if ($index !== null && !isset($used[$index])) {
                    $map[$field] = $index;
                    $used[$index] = true;

                    return;
                }
            }
            $map[$field] ??= null;
        };

        // Bulk Edit headings first, so its "Retail Price" becomes the price.
        if ($bulkEditTemplate) {
            foreach (self::FIELDS as $key => [, , $bulkAliases]) {
                if ($bulkAliases !== []) {
                    $take($key, $bulkAliases);
                }
            }
        }

        // Exact BigCommerce labels before loose aliases.
        foreach (self::catalogue($headings) as $field) {
            if (($map[$field['field']] ?? null) === null) {
                $take($field['field'], [$field['label']]);
            }
        }
        foreach (self::FIELDS as $key => [, $aliases]) {
            if (($map[$key] ?? null) === null) {
                $take($key, $aliases);
            }
        }
        foreach (self::catalogue($headings) as $field) {
            if (($map[$field['field']] ?? null) === null && ($image = self::imageField($field['field'])) !== null) {
                [$prefix, $number] = $image;
                $aliases = array_map(fn ($alias) => $alias . ' - ' . $number, self::IMAGE_FIELDS[$prefix][1]);
                if ($number === 1) {
                    $aliases = array_merge($aliases, self::IMAGE_FIELDS[$prefix][1]);
                }
                $take($field['field'], $aliases);
            }
        }

        // Unsupported fields are offered, but never matched automatically.
        foreach ($map as $field => $index) {
            if ($index !== null && !self::isSupported($field)) {
                $map[$field] = null;
            }
        }

        return $map;
    }

    /** "Product Code/SKU", "product_code_sku" and "Product Code - SKU" compare equal. */
    public static function normalizeHeading(string $heading): string
    {
        $heading = preg_replace('/[\x00-\x1F\x7F\xA0\x{200B}-\x{200D}\x{FEFF}]/u', '', trim($heading));
        $heading = str_replace(['\\', '/', '_', '-'], ' ', (string) $heading);
        $heading = preg_replace('/[^\pL\pN ]/u', ' ', $heading);
        $heading = preg_replace('/\s+/', ' ', (string) $heading);

        return mb_strtolower(trim((string) $heading));
    }

    /** Highest image number in the headings ("Product Image File - 3"), at least 1. */
    private static function imageCount(array $headings): int
    {
        $count = 1;
        foreach ($headings as $heading) {
            if (preg_match('/^product image (?:id|file|url|description|is thumbnail|sort) ([0-9]+)$/', self::normalizeHeading((string) $heading), $m)) {
                $count = max($count, min(self::MAX_IMAGES, (int) $m[1]));
            }
        }

        return $count;
    }
}
