# Catalog features: frontend integration

Audience: dashboard and storefront developers. Status date: 2026-12-24. Tested by `tests/Feature/Mysql/CatalogFeaturesTest.php`.
Migration: `2026_12_26_000001_add_product_options_price_lists_filters_and_pre_orders` (tenant).

## Before you start

Dashboard endpoints start with `/api/dashboard`, storefront endpoints with `/api/web`. All request and response keys in the new APIs are camelCase.

- **Headers:** send `X-Store-Hash` always, `Authorization: Bearer …` on the dashboard, and `X-Session-ID` for a guest's cart.
- **Permissions:** reading needs All products; saving needs Edit products. SKU files need Import products or Export products.
- **Migration:** until the store's database is migrated, the new dashboard endpoints answer 503 and the storefront works as before. Show "not available yet" for a 503.
- **Prices:** product prices are in the store's default currency. Convert them for display as you do now; the cart total and the order come from `orders/order-calculate`.
- **Errors:** a refused request is 422 with `errors`, keyed by the field that was sent.

## Options, variants and modifiers

For PRD-013, PRD-029 and the Options item of PRD-023. An **option** (Size, Color) makes variants, each with its own SKU, price and stock. A **modifier** (engraving, gift wrap) makes no variants but can change price and weight.

### Dashboard: Variations and Customizations

| Call | Use |
| --- | --- |
| `GET products/{productId}/options` | Options, modifiers, variants and `inventoryTracking` |
| `PUT products/{productId}/options` | Save `options` and/or `modifiers`. Each list replaces the saved one; send `id` for rows that stay, or their variants are made again. |
| `PUT products/{productId}/variants` | Save the variants grid: only the fields sent change |
| `POST products/{productId}/selection` | For a dashboard order: returns the `productId` to put in the order |
| `GET, POST shared-options` | Products > Options page; `kind` is `option` or `modifier` |
| `GET, PUT shared-options/{id}` | One shared option. A change reaches every product that uses it. |
| `POST shared-options/{id}/copy` | Copy it |
| `DELETE shared-options` with `ids` | Refused (409, or listed in `failed`) while a product uses it |

```json
{
  "inventoryTracking": "variant",
  "options": [
    { "displayName": "Size", "type": "rectangleList",
      "values": [{ "label": "S" }, { "label": "L", "isDefault": true }] },
    { "sharedOptionId": 12 }
  ],
  "modifiers": [
    { "displayName": "Gift wrap", "type": "checkbox", "isRequired": false,
      "values": [{ "label": "Yes", "priceAdjustment": { "type": "fixed", "value": 3 } }] }
  ]
}
```

- **Option types:** `swatch`, `radioButtons`, `rectangleList`, `dropdown`.
- **Modifier types:** the same four plus `checkbox`, `textField`, `multiLineTextField`, `numbersOnlyTextField`, `dateField`, `fileUpload`, `productPickList`.
- **Swatches:** up to 3 `swatchColors` (`#rrggbb`) or a `swatchImageUrl`.
- **Adjustments:** `priceAdjustment` and `weightAdjustment` take `type` `fixed` or `percent`; a negative value lowers it.
- **Limit:** a product can have 600 variants.
- **Variant fields:** `sku`, `price`, `salePrice`, `msrp`, `costPrice`, `weight`, `width`, `height`, `depth`, `isPurchasable`, `imageId`, `currentStock`, `lowStock`, `upc`, `mpn`, `gtin`, `bpn`. An empty price or size means "use the product's".
- **`inventoryTracking`:** `none`, `product` (one stock) or `variant` (stock per variant). With `variant`, Edit inventory lists the variants and the product shows their total.

### Storefront: product page

The product endpoints return `hasOptions`, `priceRange`, `options`, `modifiers` and `variants`. On cards show `priceRange.min` to `priceRange.max`, and "Choose options" instead of "Add to cart" when `hasOptions` is true.

1. Draw `options` and `modifiers` in the order returned. Hide a value with `isHidden`; mark one with `isMarkedOutOfStock`. Both follow Settings > Inventory.
2. On each choice call `POST products/{productId}/selection` for the price, SKU, photo, weight and stock. Nothing is saved.
3. For a `fileUpload` modifier, send `optionId` and `file` to `POST products/{productId}/option-files`. Use the returned `fileToken` as its value.
4. Add to cart with `productId`, `quantity` and `selections`.

```json
{
  "productId": 168068, "quantity": 2,
  "selections": [
    { "optionId": 5, "valueId": 11 },
    { "optionId": 7, "value": "Sam" },
    { "optionId": 8, "value": true }
  ]
}
```

Use `valueId` for lists and `value` for a checkbox, text, number, date (`YYYY-MM-DD`) or file. A missing choice gives 422 with `errors.selections`.

### Cart, checkout and orders

- Show the choices from `productOptions` (`name`, `value`, and `fileUrl` for a file, valid for one hour).
- Use the line's own `productId` for quantity changes, shipping, `order-calculate` and `place-order`. Use `catalogProductId` for links and reviews.
- A product with required choices is refused at checkout if only its plain `productId` is sent.
- Orders, invoices, shipments, refunds and emails keep the choices as they were when ordered.

## Price lists

For PRD-023. A price list gives a customer group, or every shopper, other prices than the catalog. The storefront needs no new screen: product, cart and order prices already follow the list.

| Dashboard call | Use |
| --- | --- |
| `GET, POST price-lists` | List and create: `name`, `isActive`, `assignments` |
| `GET, PUT, DELETE price-lists/{id}` | Read, change or delete one |
| `GET price-lists/{id}/records` | Products and variants with catalog price and list price. Filters: `search`, `currencyCode`, `onlyPriced`, `page`, `pageSize` |
| `PUT price-lists/{id}/records` | Save up to 1,000 prices |

```json
{ "name": "Trade", "isActive": true,
  "assignments": [{ "customerGroup": "vip", "priority": 1 }] }

{ "records": [{ "productId": 168070, "currencyCode": "USD", "price": 30,
  "salePrice": null, "discountType": "percent",
  "bulkPricingTiers": [{ "minQty": 3, "price": 10 }] }] }
```

- `customerGroup: null` means every shopper. Priority 1 is asked first; 2 to 5 are fallbacks when a product has no price in the first list.
- `price: null` removes the record, so the catalog price counts again.
- Prices for a variant use the variant's `productId`.
- Add `?currencyCode=EUR` to storefront product calls to use the list's EUR prices. Without a EUR price, the default price is converted.
- For a dashboard order, send `customerId` to the dashboard `order-calculate` so the customer's group prices apply.

## Filtering

For PRD-023, and the price ranges of PRD-044. Filtering is off until staff turn it on.

### Dashboard: Products > Filtering

| Call | Use |
| --- | --- |
| `GET product-filters?categoryId=` | `isEnabled`, `filters`, and `isInherited` for a category |
| `PUT product-filters` | `isEnabled`, and `filters` as the whole list in display order. Add `categoryId` to save a category's own list. |
| `DELETE product-filters/categories/{categoryId}` | Use the storefront list again |

- **Fields:** `type`, `sourceName`, `displayName`, `isVisible`, `sortBy` (`alphabetical`, `optionValueOrder`, `itemCount`), `itemsToShow` (5, 10, 15), `showProductCount`, `isCollapsed`.
- **Types:** `category`, `brand`, `price`, `rating`, `other`, `option`, `customField`.
- **Other:** `settings` turns `hasFreeShipping`, `isFeatured` and `isInStock` on or off.
- New product options and custom fields appear at the end of the list, hidden. Up to 12 filters can be visible.
- A category's own list applies to that category only, not to its subcategories.

### Storefront: category, brand and search pages

`GET /api/web/search` now also returns `filteringEnabled` and `filters`. Draw a filter panel when `filteringEnabled` is true.

```json
{ "key": "option-6", "type": "option", "displayName": "Color",
  "itemsToShow": 10, "showProductCount": true, "isCollapsed": false,
  "values": [{ "value": "Red", "label": "Red", "count": 4, "isSelected": false }] }
```

- Send choices back by `key`: `filters[option-6][]=Red&filters[brand][]=3`.
- The price filter has `min` and `max` instead of `values`. Send `filters[price][min]=10&filters[price][max]=50`.
- Two values of one filter widen the list; two filters narrow it. Counts are already correct for the current choices.
- Keep the chosen filters in the page URL, and go back to page 1 when they change.
- The price filter is not returned to a signed-in customer in a group, because their prices can differ.

## Import and export SKUs

For PRD-023. Both work on the variants of all products.

- **Export:** `GET products/skus/export` returns the CSV file. Add `productIds=1,2` for chosen products.
- **Import:** `POST products/skus/import` with `file` (CSV, up to 10 MB and 10,000 rows). It changes existing variants; it does not create them.
- **How a row finds its variant:** by Variant ID, else by Product SKU with Options (`Size=L; Color=Red`), else by SKU.
- **Columns:** SKU, Price, Sale Price, MSRP, Cost Price, Weight, Width, Height, Depth, Purchasable (Y or N), Stock Level, Low Stock Level, Safety Stock, UPC/EAN, MPN, GTIN, BPN. A missing column changes nothing; an empty price or size goes back to the product's.
- **Result:** `data.updated`, `data.skipped` and `data.errors` (`row`, `message`). Show the errors in a table: the other rows are saved.

## Pre-orders and related products

### Pre-orders (PRD-036)

In the dashboard, add a third choice under Purchasability: "This product is coming soon but I want to take pre-orders". Send these with the product:

- `purchasabilityStatus: "preOrder"`
- `releaseDate` (`YYYY-MM-DD`, optional)
- `preOrderMessage`, where `%%DATE%%` becomes the date. Empty uses the message in Settings > General > Display.
- `removePreOrderOnRelease: true` to sell it normally from the release date on

The edit page reads the saved text from `preOrderMessageTemplate`. On the storefront, when `isPreOrder` is true, label the button "Pre-Order Now" and show `preOrderMessage`. A cart line has these fields inside `product`; order products have `isPreOrder`, `releaseDate` and `preOrderMessage` as they were when ordered.

### Related products (PRD-012)

The product form saves `relatedProducts` (true: automatic) and `relatedProductIds` (up to 100, in order). The storefront call with `productId` returns the chosen products when automatic is off, and the automatic ones otherwise.

## How it is stored

- A variant, and a product or variant with chosen modifiers, is sold through its own row in `products` (`item_type` `variant` / `configured`, `parent_id` = the catalog product). Carts, orders, stock, shipping and refunds keep working by `product_id`.
- `App\Models\Scopes\CatalogRowsScope` hides those rows from lists, searches, exports and the sitemap. `Product::withVariants()` includes variants.
- A price is chosen in this order: price, sale price, price list, modifiers, bulk pricing tier, coupon.
- Product import refuses a SKU that belongs to a variant. Use Import SKUs for variants.
