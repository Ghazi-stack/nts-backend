<?php

namespace App\Services\Promotions;

use App\Models\Promotion;

/** What promotions did to one cart. Amounts are in the order currency. */
final class PromotionResult
{
    /** @var array<int, float> item index => discount */
    public array $lineDiscounts = [];

    /** Off the products and off the shipping of the whole order. */
    public float $itemDiscount = 0.0;
    public float $shippingDiscount = 0.0;

    /** A free shipping promotion applies (its amount is known once shipping is chosen). */
    public bool $freeShipping = false;

    /** @var array<int, ?float> shipment index => shipping left to pay, without handling */
    public array $shippingLeft = [];

    /** @var array<int, array{productId: int, name: string, sku: ?string, quantity: int}> gifts added for free */
    public array $freeItems = [];

    /** @var array<int, array{id: int, name: string, displayName: ?string, code: ?string, discount: float, shippingDiscount: float}> */
    public array $applied = [];

    /** @var array<int, array{id: int, code: string}> promotion id => its coupon code */
    public array $codes = [];

    /** @var string[] codes that are unknown, expired or used up */
    public array $invalidCodes = [];

    /** Banner progress of every promotion this shopper can get. */
    public array $stages = [];

    /** A promotion that cannot be combined applies: nothing else does. */
    public bool $exclusive = false;

    public function snapshot(): array
    {
        return ['items' => $this->itemDiscount, 'shipping' => $this->shippingDiscount];
    }

    public function record(Promotion $promotion, array $before, float $itemDiscount): void
    {
        $this->itemDiscount = round($before['items'] + $itemDiscount, 6);
        $this->applied[] = [
            'id'               => (int) $promotion->id,
            'name'             => (string) $promotion->name,
            'displayName'      => $promotion->display_name ?: null,
            'code'             => $this->codes[$promotion->id]['code'] ?? null,
            'discount'         => round($itemDiscount, 6),
            'shippingDiscount' => round($this->shippingDiscount - $before['shipping'], 6),
        ];
    }

    public function discount(): float
    {
        return round($this->itemDiscount + $this->shippingDiscount, 6);
    }
}
