<?php

namespace App\Http\Resources;

use Illuminate\Support\Str;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProductResource extends JsonResource
{
    private bool $withOptions = false;

    /** Product page and product editor: what can be chosen. */
    public function withOptions(): static
    {
        $this->withOptions = true;

        return $this;
    }

    public function toArray(Request $request): array
    {
        $price = $this->price ?? 0;
        $msrp = $this->msrp ?? 0;
        // Catalog prices: the store default currency's precision.
        $retailPrice = ($msrp > $price) ? round($msrp - $price, app(\App\Services\CurrencyPrecision::class)->defaultDecimals($this->store_id)) : 0;

        // $savingPercent = ($msrp > 0 && $retailPrice > 0)
        //     ? round(($retailPrice / $msrp) * 100, 2)
        //     : 0;

        $localization = app(\App\Services\StoreLocalization::class);
        $storeId = is_numeric($this->store_id) && (int) $this->store_id > 0 ? (int) $this->store_id : null;
        $dimensions = [];
        if (is_array($this->dimensions)) {
            $dimensions = $this->dimensions;
        } elseif ($this->dimensions) {
            $decoded = json_decode($this->dimensions, true);
            if (is_array($decoded)) {
                $dimensions = $decoded;
            }
        }

        return [
            'id' => $this->id,
            'name' => $this->name,
            'slug' => $this->page_slug,
            'sku' => $this->sku,
            'price' => $price,
            'retailPrice' => $retailPrice,
            'msrp' => $msrp,
            'bestSelling' => $this->sold_count,
            'condition' => $this->condition,
            'faq' => $this->faq,
            // Merchant-only: left out of storefront responses.
            'costPrice' => $this->when(!$request->is('api/web/*'), $this->cost_price),
            'salePrice' => $this->sale_price,
            // What the shopper pays: sale price and bulk pricing tiers.
            ...\App\Services\ProductPricing::fields($this->resource),
            'fixedShippingCost' => $this->fixed_shipping_cost,
            'productType' => $this->product_type,
            'optionSet' => $this->option_set,
            'optionSetAlign' => $this->option_set_align,
            'allowPurchase' => $this->allow_purchase,
            'stopProcessingRules' => $this->stop_processing_rules,
            'taxClass' => $this->tax_class,
            'isRedirect' => $this->is_redirect,
            'hasDuplicate' => $this->is_duplicate,
            'parentId' => $this->parent_id,
            'taxProviderCode' => $this->tax_provider_code,
            'brandId' => (int) $this->brand_id,
            'categoryIds' => $this->categories->pluck('id')->map(fn($id) => (int)$id),
            'brand' => $this->brand
                ? new BrandResource($this->brand)
                : null,
            //'categories' => CategoryResource::collection($this->whenLoaded('categories')),
            'dimensions' => [
                'weight' => $dimensions['weight'] ?? 0,
                'width'  => $dimensions['width'] ?? 0,
                'height' => $dimensions['height'] ?? 0,
                'depth'  => $dimensions['depth'] ?? 0,
            ],
            // The store's localization units (values are stored in them,
            // never converted) and the values formatted for display.
            'measurementUnits' => $localization->units($storeId),
            'dimensionsFormatted' => [
                'weight' => $localization->formatMeasurement($dimensions['weight'] ?? null, 'weight', $storeId),
                'width'  => $localization->formatMeasurement($dimensions['width'] ?? null, 'length', $storeId),
                'height' => $localization->formatMeasurement($dimensions['height'] ?? null, 'length', $storeId),
                'depth'  => $localization->formatMeasurement($dimensions['depth'] ?? null, 'length', $storeId),
            ],
            'quantity' => $this->additional['quantity'] ?? $this->quantity,
            'trackInventory' => $this->track_inventory,
            'currentStock' => $this->current_stock,
            // What can be sold: on hand and on backorder.
            ...app(\App\Services\StockPolicy::class)->productFields($this->resource),
            'callPricing' => $this->call_pricing,
            'callForPricingLabel' => $this->call_Pricing_Label,
            'callForPricingPhone' => $this->call_Pricing_Phone,
            'lowStock' => $this->low_stock,
            'isFeatured' => $this->is_featured,
            'isVisible' => $this->visible_on_storefront,
            'showCondition' => $this->show_condition,
            'freeShipping' => $this->free_shipping,
            'sortOrder' => $this->sort_order,
            'searchKeywords' => $this->search_keywords,

            'objectType' => $this->object_type,
            'useProductName' => (bool) $this->use_product_name,
            'graphDescription' => (bool) $this->graph_description,
            'useThumbnail' => (bool) $this->use_thumbnail,
            'dontUse' => (bool) $this->dont_use,
            'manageCustoms' => (bool) $this->manage_customs,
            'commodityDescription' => $this->commodity_description,
            'countryOfOrigin' => $this->country_of_origin,
            'hsCodes' => $this->hs_codes ?? [],

            'customFields' => collect($this->custom_fields ?? [])->mapWithKeys(function ($value, $key) {
                return [trim($key, "\"") => is_string($value) ? trim($value, "\"") : $value];
            }),
            'storeId' => $this->store_id,
            'createdAt' => $this->created_at,
            'updatedAt' => $this->updated_at,
            'createdAtFormatted' => $localization->formatDateTime($this->created_at, $storeId),
            'updatedAtFormatted' => $localization->formatDateTime($this->updated_at, $storeId),
            'image' => ProductImageResource::collection($this->whenLoaded('images', fn () => $this->imagesWithVariantFirst())),
            'description' => optional($this->content)->description,
            'warranty' => optional($this->content)->warranty,
            'availabilityText' => optional($this->content)->availability_text,
            'templateLayout' => optional($this->content)->template_layout,
            'pageTitle' => optional($this->seo)->page_title,
            'productUrl' => optional($this->seo)->product_url,
            'metaDescription' => optional($this->seo)->meta_description,
            // Only when loaded, so product lists run no extra query per product.
            ...($this->resource->relationLoaded('identifiers') ? [
                'mpn' => $this->identifiers?->mpn,
                'upc' => $this->identifiers?->upc,
                'gtin' => $this->identifiers?->gtin,
                'bpn' => $this->identifiers?->bpn,
            ] : []),
            'categoryHierarchy' => $this->whenLoaded('categories', function () {
                $primaryCategory = $this->categories->first();
                return $primaryCategory ? $this->buildCategoryHierarchy($primaryCategory) : null;
            }),
            // 'savingAmount' => $savings,
            // 'savingPercent' => $savingPercent,
            // 'profit' => $profit,
            // 'profitMargin' => $profitMargin,
            // Storefront: a pre-order released with "remove on this date" is available.
            'purchasabilityStatus' => $request->is('api/web/*') ? \App\Services\Catalog\PreOrders::status($this->resource) : $this->purchasability_status,
            ...\App\Services\Catalog\PreOrders::fields($this->resource),
            // Merchant-only: the text as saved (preOrderMessage is what shoppers read).
            ...($request->is('api/web/*') ? [] : [
                'preOrderMessageTemplate' => $this->pre_order_message,
                'removePreOrderOnRelease' => (bool) $this->remove_pre_order_on_release,
                'relatedProductIds'       => array_map('intval', $this->related_product_ids ?? []),
            ]),
            'hasOptions' => (bool) $this->has_options,
            'priceRange' => app(\App\Services\Catalog\OptionPresenter::class)->priceRange($this->resource),
            // A cart or order line of a variant: the product page it belongs to and what was chosen.
            'catalogProductId' => $this->catalog_id,
            'productOptions' => \App\Support\OrderItemChoices::choices(\App\Services\Catalog\SellableItems::choices($this->resource)),
            ...($this->withOptions ? app(\App\Services\Catalog\OptionPresenter::class)->storefront($this->resource) : []),
            'minPurchaseQuantity' => $this->min_purchase_quantity,
            'maxPurchaseQuantity' => $this->max_purchase_quantity,
            'relatedProductsEnabled' => $this->related_products_enabled,
            'taxCode' => $this->tax_code,
            'discountType' => $this->discount_type,
            'bulkPricingTiers' => $this->bulk_pricing_tiers ?? [],
            'schema' => $this->formatSchema(),
            'breadcrumbSchema' => $this->whenLoaded('categories', fn () => $this->formatBreadcrumbSchema()),
        ];
    }

    /** A variant with its own photo shows that one first. */
    private function imagesWithVariantFirst()
    {
        $image = $this->resource->isSellableRow() ? \App\Services\Catalog\SellableItems::source($this->resource)->variant?->image : null;
        if (!$image) {
            return $this->images;
        }

        return $this->images->whereNotIn('id', [$image->id])
            ->map(fn ($other) => (clone $other)->setAttribute('is_primary', false))
            ->prepend((clone $image)->setAttribute('is_primary', true))->values();
    }

    private function buildCategoryHierarchy($category)
    {
        $data = [];
        while ($category) {
            $data[] = [
                'id' => $category->id,
                'name' => $category->name,
                'slug' => $category->slug,
            ];
            $category = $category->parent;
        }

        return array_reverse($data);
    }

    private function storefrontUrl(): string
    {
        $storefront = rtrim((string) optional(request()->attributes->get('resolved_store'))->base_url, '/');

        return $storefront !== '' && !preg_match('#^https?://#i', $storefront) ? 'https://' . $storefront : $storefront;
    }

    /** One per request, so a product list reads the currency once. */
    private function currencyPrecision(): \App\Services\CurrencyPrecision
    {
        $attributes = request()->attributes;
        if (!$attributes->has('schema_currency_precision')) {
            $attributes->set('schema_currency_precision', app(\App\Services\CurrencyPrecision::class));
        }

        return $attributes->get('schema_currency_precision');
    }

    /** "79.64": the currency's decimals, without zeros past the cents. */
    private function schemaPrice($price): string
    {
        $decimals = $this->currencyPrecision()->defaultDecimals($this->store_id);
        $formatted = number_format((float) $price, $decimals, '.', '');

        return $decimals > 2 ? preg_replace('/(\.\d{2}\d*?)0+$/', '$1', $formatted) : $formatted;
    }

    /** Home > categories > product, for the page's second JSON-LD script. */
    private function formatBreadcrumbSchema(): ?array
    {
        $storefront = $this->storefrontUrl();
        if ($storefront === '') {
            return null;
        }
        $category = $this->categories->first();
        $crumbs = [['name' => 'Home', 'url' => $storefront . '/']];
        foreach ($category ? $this->buildCategoryHierarchy($category) : [] as $parent) {
            $crumbs[] = ['name' => $parent['name'], 'url' => $storefront . '/' . trim((string) $parent['slug'], '/') . '/'];
        }
        $productUrl = optional($this->seo)->product_url;
        $crumbs[] = ['name' => $this->name, 'url' => $productUrl ? $storefront . '/' . ltrim($productUrl, '/') : null];

        return [
            '@context' => 'https://schema.org/',
            '@type' => 'BreadcrumbList',
            'itemListElement' => array_map(fn ($crumb, $index) => [
                '@type' => 'ListItem',
                'position' => $index + 1,
                'item' => array_filter(['@id' => $crumb['url'], 'name' => $crumb['name']]),
            ], $crumbs, array_keys($crumbs)),
        ];
    }

    private function formatSchema(): array
    {
        // Reviews
        $reviews = $this->reviews->map(function ($review) {
            return [
                "@type" => "Review",
                "author" => [
                    "@type" => "Person",
                    "name" => $review->user->name ?? 'Anonymous'
                ],
                "datePublished" => \App\Support\StoreFormat::date($review->created_at, $review->store_id ?? null),
                "reviewBody" => $review->comment ?? '',
                "name" => substr($review->comment ?? '', 0, 50) . '...',
                "reviewRating" => [
                    "@type" => "Rating",
                    "bestRating" => "5",
                    "ratingValue" => $review->rating,
                    "worstRating" => "1"
                ]
            ];
        });

        // Images
        $images = $this->images->map(fn($img) => url($img->path))->toArray();
        $primaryImage = $this->images->where('is_primary', 1)->first()?->path ? url($this->images->where('is_primary', 1)->first()->path) : ($images[0] ?? '');

        // Ratings
        $averageRating = round($this->reviews->avg('rating') ?? 0, 1);
        $reviewCount = $this->reviews->count();

        // Search engines need the storefront pages, not this API.
        $storefront = $this->storefrontUrl();
        // Catalog prices are in the store's default currency.
        $currencyCode = strtoupper((string) ($this->currencyPrecision()->defaultCurrency($this->store_id)?->code ?: 'USD'));
        $productUrl = optional($this->seo)->product_url;
        $productUrl = $storefront !== '' && $productUrl ? $storefront . '/' . ltrim($productUrl, '/') : null;
        $brandName = $this->brand->name ?? '';
        $fixedShipping = (float) ($this->fixed_shipping_cost ?? 0);
        $shippingRate = $this->free_shipping ? 0 : ($fixedShipping > 0 ? $fixedShipping : null);
        $gtin = trim((string) ($this->identifiers?->gtin ?: $this->identifiers?->upc));

        return array_filter([
            "@context" => "https://schema.org/",
            "@type" => "Product",
            "name" => $this->name,
            "sku" => $this->sku,
            "mpn" => $this->identifiers?->mpn ?: $this->sku,
            "gtin" => $gtin !== '' ? $gtin : null,
            "url" => $productUrl,
            "brand" => $brandName === '' ? null : array_filter([
                "@type" => "Brand",
                "name" => $brandName,
                "url" => $storefront !== '' ? $storefront . '/brand/' . Str::slug($brandName) : null,
            ]),

            'description' => trim((string) preg_replace('/\s+/u', ' ', str_replace("\u{A0}", ' ', html_entity_decode(
                strip_tags(str_replace('<', ' <', (string) optional($this->content)->description)),
                ENT_QUOTES | ENT_HTML5,
                'UTF-8'
            )))),
            "image" => $primaryImage,
            // "additionalImage" => $images,
            // Google refuses a rating without reviews.
            "aggregateRating" => $reviewCount === 0 ? null : [
                "@type" => "AggregateRating",
                "ratingValue" => $averageRating,
                "reviewCount" => $reviewCount
            ],
            "review" => $reviewCount === 0 ? null : $reviews,
            "offers" => [
                "@type" => "Offer",
                "priceCurrency" => $currencyCode,
                "price" => $this->schemaPrice(\App\Services\ProductPricing::basePrice($this->resource)),
                "itemCondition" => "https://schema.org/NewCondition",
                "availability" => \App\Services\Catalog\PreOrders::isPreOrder($this->resource)
                    ? "https://schema.org/PreOrder"
                    : ($this->current_stock > 0
                    ? "https://schema.org/InStock"
                    : (app(\App\Services\StockPolicy::class)->canBackorder($this->resource) ? "https://schema.org/BackOrder" : "https://schema.org/OutOfStock")),
                "url" => $productUrl,
                "priceValidUntil" => now()->addYear()->format('Y-m-d'),
                "hasMerchantReturnPolicy" => [
                    "@type" => "MerchantReturnPolicy",
                    "name" => "Return Policy",
                    // ECOMAPI-26: the requesting store's own storefront, not
                    // one hardcoded site for every store.
                    "url" => ($storeBaseUrl = rtrim((string) optional(request()->attributes->get('resolved_store'))->base_url, '/'))
                        ? $storeBaseUrl . '/returnPolicy'
                        : null,
                    "returnPolicyCategory" => "https://schema.org/MerchantReturnFiniteReturnWindow",
                    "merchantReturnDays" => 30,
                    "returnFees" => "FreeReturn",
                    "returnMethod" => "https://schema.org/ReturnByMail",
                    "applicableCountry" => "US"
                ],
                // The product's own shipping cost, when it has one; carrier
                // rates are only known at checkout.
                ...($shippingRate === null ? [] : ["shippingDetails" => [[
                    "@type" => "OfferShippingDetails",
                    "shippingDestination" => [[
                        "@type" => "DefinedRegion",
                        "addressCountry" => "US",
                        "addressRegion" => [
                            "AL",
                            "AK",
                            "AS",
                            "AZ",
                            "AR",
                            "AE",
                            "AA",
                            "AP",
                            "CA",
                            "CO",
                            "CT",
                            "DE",
                            "DC",
                            "FM",
                            "FL",
                            "GA",
                            "GU",
                            "HI",
                            "ID",
                            "IL",
                            "IN",
                            "IA",
                            "KS",
                            "KY",
                            "LA",
                            "ME",
                            "MH",
                            "MD",
                            "MA",
                            "MI",
                            "MN",
                            "MS",
                            "MO",
                            "MT",
                            "NE",
                            "NV",
                            "NH",
                            "NJ",
                            "NM",
                            "NY",
                            "NC",
                            "ND",
                            "MP",
                            "OH",
                            "OK",
                            "OR",
                            "PW",
                            "PA",
                            "PR",
                            "RI",
                            "SC",
                            "SD",
                            "TN",
                            "TX",
                            "UT",
                            "VT",
                            "VI",
                            "VA",
                            "WA",
                            "WV",
                            "WI",
                            "WY"
                        ]
                    ]],
                    "shippingRate" => [
                        "@type" => "MonetaryAmount",
                        "value" => $shippingRate,
                        "currency" => $currencyCode
                    ],
                    "deliveryTime" => [
                        "handlingTime" => [
                            "@type" => "QuantitativeValue",
                            "minValue" => 1,
                            "maxValue" => 2,
                            "unitCode" => "DAY"
                        ],
                        "transitTime" => [
                            "@type" => "QuantitativeValue",
                            "minValue" => 3,
                            "maxValue" => 5,
                            "unitCode" => "DAY"
                        ]
                    ]
                ]]])
            ],
            // "minPurchaseQuantity" => $this->min_purchase_quantity,
            // "maxPurchaseQuantity" => $this->max_purchase_quantity,
            // "relatedProductsEnabled" => $this->related_products_enabled,
            // "hasMerchantReturnPolicy" => [
            //     "@type" => "MerchantReturnPolicy",
            //     "url" => "https://nts-ecommerce.vercel.app/returnPolicy",
            //     "returnPolicyCategory" => "https://schema.org/MerchantReturnFiniteReturnWindow",
            //     "merchantReturnDays" => 30
            // ]
        ], fn ($value) => $value !== null);
    }
}
