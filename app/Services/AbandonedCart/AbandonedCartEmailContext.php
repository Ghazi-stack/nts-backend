<?php

namespace App\Services\AbandonedCart;

use App\Models\CouponCode;
use App\Models\Logo;
use App\Models\Store;
use App\Services\TransactionalEmailContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Data an abandoned cart saver email template is rendered with.
 *
 *   store     {name, url, domain, logoUrl}
 *   customer  {name, firstName, email}
 *   cart      {items: [{name, sku, quantity, price, total, imageUrl}], itemCount, subtotal}
 *   coupon    {code, name} (empty when the template has no coupon)
 *   recoveryUrl  link that restores the cart (and applies the coupon)
 *   year
 */
final class AbandonedCartEmailContext
{
    /** @return array<string, string> variable => description, for the code editor */
    public static function variables(): array
    {
        return [
            'store.name'                 => 'Store name',
            'store.url'                  => 'Storefront URL',
            'store.domain'               => 'Storefront domain (without https://)',
            'store.logoUrl'              => 'Store logo URL (empty when the store has no logo)',
            'customer.name'              => "Shopper's full name (or email for guests without a name)",
            'customer.firstName'         => "Shopper's first name",
            'customer.email'             => "Shopper's email",
            'cart.items'                 => 'Cart items: use {{#each cart.items}} ... {{/each}}',
            'cart.items.name'            => 'Item: product name ({{this.name}} inside the loop)',
            'cart.items.sku'             => 'Item: SKU ({{this.sku}})',
            'cart.items.quantity'        => 'Item: quantity ({{this.quantity}})',
            'cart.items.price'           => 'Item: unit price, formatted ({{this.price}})',
            'cart.items.total'           => 'Item: line total, formatted ({{this.total}})',
            'cart.items.imageUrl'        => 'Item: product image URL ({{this.imageUrl}})',
            'cart.itemCount'             => 'Number of items in the cart',
            'cart.subtotal'              => 'Cart subtotal, formatted',
            'coupon.code'                => 'Coupon code of this email (empty when none)',
            'coupon.name'                => 'Coupon name',
            'recoveryUrl'                => 'Link that restores the cart and applies the coupon',
            'year'                       => 'Current year',
        ];
    }

    /** Store part of the context, from the central registry. */
    public static function store(int $storeId): array
    {
        $registry = Store::on('central')->where('legacy_store_id', $storeId)->first()
            ?? Store::on('central')->whereNull('legacy_store_id')->find($storeId);

        $logoUrl = null;
        try {
            $logoUrl = Logo::where('store_id', $storeId)->value('logo_url');
        } catch (\Throwable $e) {
            // No logo table or row: the email shows the store name.
        }

        $base = TransactionalEmailContext::store($registry, $logoUrl);
        $url = self::absoluteUrl($base['url']);

        return [
            '__toString' => $base['name'],
            'name'       => $base['name'],
            'url'        => $url ?? '',
            'domain'     => $base['domain'],
            'logoUrl'    => $base['logo_url'],
        ];
    }

    /**
     * Full context for a real email.
     *
     * @param Collection<int, \App\Models\Cart> $carts cart rows with product.images loaded
     */
    public static function forCart(
        int $storeId,
        Collection $carts,
        string $email,
        ?string $name,
        ?CouponCode $coupon,
        string $recoveryUrl
    ): array {
        $format = self::currencyFormat($storeId);
        $items = [];
        $subtotal = 0.0;
        $count = 0;

        foreach ($carts as $cart) {
            $product = $cart->product;
            $quantity = max(1, (int) $cart->quantity);
            $unit = self::unitPrice($product, $quantity);
            $line = $unit * $quantity;
            $subtotal += $line;
            $count += $quantity;

            $items[] = [
                'name'     => (string) ($product?->name ?? 'Product'),
                'sku'      => (string) ($product?->sku ?? ''),
                'quantity' => $quantity,
                'price'    => $product ? TransactionalEmailContext::money($unit, $format) : '',
                'total'    => $product ? TransactionalEmailContext::money($line, $format) : '',
                'imageUrl' => $product ? TransactionalEmailContext::productImage($product) : '',
            ];
        }

        return self::assemble(
            $storeId,
            $email,
            $name,
            $items,
            $count,
            TransactionalEmailContext::money($subtotal, $format),
            $coupon,
            $recoveryUrl
        );
    }

    /** Sample context for preview and test emails. */
    public static function sample(int $storeId, ?CouponCode $coupon): array
    {
        $format = self::currencyFormat($storeId);
        $store = self::store($storeId);

        $items = [
            ['name' => 'Sample Product', 'sku' => 'SKU-001', 'quantity' => 2, 'price' => TransactionalEmailContext::money(25, $format), 'total' => TransactionalEmailContext::money(50, $format), 'imageUrl' => ''],
            ['name' => 'Another Product', 'sku' => 'SKU-002', 'quantity' => 1, 'price' => TransactionalEmailContext::money(19.99, $format), 'total' => TransactionalEmailContext::money(19.99, $format), 'imageUrl' => ''],
        ];

        $recoveryUrl = ($store['url'] !== '' ? $store['url'] : '#') . '/cart';

        return self::assemble(
            $storeId,
            'jane.doe@example.com',
            'Jane Doe',
            $items,
            3,
            TransactionalEmailContext::money(69.99, $format),
            $coupon,
            $recoveryUrl
        );
    }

    /** Absolute storefront URL with a scheme, or null when the store has none. */
    public static function absoluteUrl(?string $url): ?string
    {
        $url = rtrim(trim((string) $url), '/');

        if ($url === '') {
            return null;
        }

        return preg_match('#^https?://#i', $url) ? $url : 'https://' . $url;
    }

    private static function assemble(
        int $storeId,
        string $email,
        ?string $name,
        array $items,
        int $count,
        string $subtotal,
        ?CouponCode $coupon,
        string $recoveryUrl
    ): array {
        $name = trim((string) $name);
        $firstName = $name !== '' ? explode(' ', $name)[0] : '';

        return [
            'store'    => self::store($storeId),
            'customer' => [
                '__toString' => $name !== '' ? $name : $email,
                'name'       => $name !== '' ? $name : $email,
                'firstName'  => $firstName !== '' ? $firstName : 'there',
                'email'      => $email,
            ],
            'cart' => [
                'items'     => $items,
                'itemCount' => $count,
                'subtotal'  => $subtotal,
            ],
            'coupon' => $coupon ? [
                '__toString' => (string) $coupon->couponCode,
                'code'       => (string) $coupon->couponCode,
                'name'       => (string) $coupon->couponName,
            ] : [],
            'recoveryUrl' => $recoveryUrl,
            'year'        => date('Y'),
        ];
    }

    /**
     * The unit price the storefront cart and checkout charge (sale price and
     * bulk pricing included), so the email shows the same amounts the shopper
     * sees when they return.
     */
    private static function unitPrice($product, int $quantity = 1): float
    {
        if (!$product) {
            return 0.0;
        }

        return $product instanceof \App\Models\Product
            ? \App\Services\ProductPricing::unitPrice($product, $quantity)
            : (float) ($product->price ?? 0);
    }

    /** The store's default currency format, or "$" with 2 decimals. */
    private static function currencyFormat(int $storeId): ?array
    {
        try {
            $currency = DB::connection('tenant')->table('currencies')
                ->where('store_id', $storeId)
                ->where('is_default', 1)
                ->first();
        } catch (\Throwable $e) {
            return null;
        }

        if (!$currency) {
            return null;
        }

        $symbol = trim((string) ($currency->symbol ?? ''));

        return [
            'symbol'   => $symbol !== '' ? $symbol : ((string) ($currency->code ?? '') . ' '),
            'decimals' => isset($currency->decimal_places) ? (int) $currency->decimal_places : 2,
        ];
    }
}
