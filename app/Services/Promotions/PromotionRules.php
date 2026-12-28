<?php

namespace App\Services\Promotions;

use App\Models\Promotion;
use App\Support\ApiCase;

/**
 * The rules saved on a promotion (promotions.conditions), in one shape.
 *
 * Rules are saved as the dashboard sent them: one rule on the top level or a
 * list in "rules", keys in camelCase or (older rows) snake_case.
 *
 *   mode            "tiered" (the last rule the cart qualifies for) or
 *                   "stacked" (every rule, from the last to the first)
 *   rules[].condition
 *     type          none | order_subtotal | buys_products | combo
 *     amount        order_subtotal: spend at least
 *     minimum       buys_products: {type: quantity|value, value}
 *     products      buys_products: a product filter (see filter())
 *     items         combo: [{products, quantity}]
 *   rules[].applyFrequency  once | unlimited
 *   rules[].reward
 *     type          gift | free_shipping | discount_shipping |
 *                   discount_products | discount_subtotal | fixed_price | set_price
 */
final class PromotionRules
{
    public const CONDITION_COMBO = 'combo';
    public const REWARD_SET_PRICE = 'set_price';

    public const SHIPPING_REWARDS = [Promotion::REWARD_FREE_SHIPPING, Promotion::REWARD_DISCOUNT_SHIPPING];

    /** @return array{mode: string, rules: array<int, array>} */
    public static function of(Promotion $promotion): array
    {
        return self::normalize((array) $promotion->conditions);
    }

    /** @return array{mode: string, rules: array<int, array>} */
    public static function normalize(array $raw): array
    {
        $raw = ApiCase::camelInput($raw);
        $list = is_array($raw['rules'] ?? null) && $raw['rules'] !== [] ? array_values($raw['rules']) : [$raw];

        $rules = [];
        foreach ($list as $rule) {
            if (is_array($rule) && ($normalized = self::rule($rule, $raw)) !== null) {
                $rules[] = $normalized;
            }
        }

        return ['mode' => ($raw['mode'] ?? null) === 'stacked' ? 'stacked' : 'tiered', 'rules' => $rules];
    }

    /**
     * What stops a promotion's rules from working at checkout, in words for
     * the dashboard; empty when the rules are complete.
     *
     * @return string[]
     */
    public static function problems(array $raw): array
    {
        $camel = ApiCase::camelInput($raw);
        $count = is_array($camel['rules'] ?? null) && $camel['rules'] !== [] ? count($camel['rules']) : 1;
        $rules = self::normalize($raw)['rules'];

        $problems = count($rules) < $count
            ? ['A rule has no valid condition or reward, so it never applies at checkout.']
            : [];

        $shipping = $cart = false;
        foreach ($rules as $rule) {
            $shipping = $shipping || $rule['reward']['type'] === Promotion::REWARD_DISCOUNT_SHIPPING;
            $cart = $cart || !in_array($rule['reward']['type'], self::SHIPPING_REWARDS, true);
        }
        if ($shipping && $cart) {
            $problems[] = 'A discount on shipping cannot be combined with cart rewards in one promotion.';
        }

        return $problems;
    }

    public static function isShipping(array $rules): bool
    {
        foreach ($rules['rules'] as $rule) {
            if (!in_array($rule['reward']['type'], self::SHIPPING_REWARDS, true)) {
                return false;
            }
        }

        return $rules['rules'] !== [];
    }

    private static function rule(array $rule, array $parent): ?array
    {
        $condition = self::condition(is_array($rule['condition'] ?? null) ? $rule['condition'] : []);
        $reward = self::reward(is_array($rule['reward'] ?? null) ? $rule['reward'] : []);
        if ($condition === null || $reward === null
            || ($reward['type'] === self::REWARD_SET_PRICE) !== ($condition['type'] === self::CONDITION_COMBO)) {
            return null;
        }

        return [
            'condition' => $condition,
            'reward'    => $reward,
            'unlimited' => ($rule['applyFrequency'] ?? $parent['applyFrequency'] ?? null) === Promotion::APPLY_UNLIMITED,
        ];
    }

    private static function condition(array $condition): ?array
    {
        switch ($condition['type'] ?? Promotion::CONDITION_NONE) {
            case Promotion::CONDITION_NONE:
                return ['type' => Promotion::CONDITION_NONE];

            case Promotion::CONDITION_ORDER_SUBTOTAL:
                $amount = self::number($condition['amount'] ?? $condition['minimum']['value'] ?? $condition['minimum'] ?? $condition['value'] ?? null);

                return $amount > 0 ? ['type' => Promotion::CONDITION_ORDER_SUBTOTAL, 'amount' => $amount] : null;

            case Promotion::CONDITION_BUYS_PRODUCTS:
                $minimum = is_array($condition['minimum'] ?? null) ? $condition['minimum'] : ['value' => $condition['minimum'] ?? $condition['quantity'] ?? 1];
                $value = self::number($minimum['value'] ?? 1);

                return $value > 0 ? [
                    'type'     => Promotion::CONDITION_BUYS_PRODUCTS,
                    'by'       => ($minimum['type'] ?? null) === 'value' ? 'value' : 'quantity',
                    'minimum'  => $value,
                    'products' => self::filter($condition['products'] ?? null),
                ] : null;

            case self::CONDITION_COMBO:
                $items = [];
                foreach ((array) ($condition['items'] ?? []) as $item) {
                    $quantity = (int) ($item['quantity'] ?? 1);
                    if (!is_array($item) || $quantity < 1) {
                        return null;
                    }
                    $items[] = ['products' => self::filter($item['products'] ?? null), 'quantity' => $quantity];
                }

                return $items !== [] ? ['type' => self::CONDITION_COMBO, 'items' => $items] : null;
        }

        return null;
    }

    private static function reward(array $reward): ?array
    {
        $type = $reward['type'] ?? null;
        $percentage = in_array($reward['discountType'] ?? null, ['percentage', 'percent'], true);
        $value = self::number($reward['value'] ?? $reward['amount'] ?? null);
        $maximum = self::number($reward['maxDiscount'] ?? null) ?: null;

        switch ($type) {
            case Promotion::REWARD_FREE_SHIPPING:
                $zones = (array) ($reward['shippingZones'] ?? []);

                return ['type' => $type, 'zoneIds' => ($zones['scope'] ?? 'all') === 'all' ? null : self::ids($zones['ids'] ?? [])];

            case Promotion::REWARD_DISCOUNT_SHIPPING:
                $methods = (array) ($reward['shippingMethods'] ?? []);

                return $value > 0 ? [
                    'type' => $type, 'percentage' => $percentage, 'value' => $value, 'maximum' => $maximum,
                    'methodIds' => ($methods['scope'] ?? 'all') === 'all' ? null : self::ids($methods['ids'] ?? []),
                ] : null;

            case Promotion::REWARD_DISCOUNT_SUBTOTAL:
                return $value > 0 ? ['type' => $type, 'percentage' => $percentage, 'value' => $value, 'maximum' => $maximum] : null;

            case Promotion::REWARD_DISCOUNT_PRODUCTS:
                $quantity = (int) ($reward['quantity'] ?? 0);

                return $value > 0 ? [
                    'type'                  => $type,
                    'percentage'            => $percentage,
                    'value'                 => $value,
                    'maximum'               => $maximum,
                    // "each": off every product's price; "total": off the included products together.
                    'perProduct'            => ($reward['applyTo'] ?? 'each') !== 'total',
                    // Null: every matching product; else the N most / least expensive.
                    'quantity'              => $quantity > 0 ? $quantity : null,
                    'cheapestFirst'         => ($reward['order'] ?? 'least_expensive') !== 'most_expensive',
                    'includeSaleItems'      => filter_var($reward['includeSaleItems'] ?? true, FILTER_VALIDATE_BOOLEAN),
                    'includeConditionItems' => filter_var($reward['includeConditionItems'] ?? true, FILTER_VALIDATE_BOOLEAN),
                    'products'              => self::filter($reward['products'] ?? null),
                ] : null;

            case Promotion::REWARD_FIXED_PRICE:
                $quantity = (int) ($reward['quantity'] ?? 0);

                return $quantity > 0 ? ['type' => $type, 'value' => $value, 'quantity' => $quantity, 'products' => self::filter($reward['products'] ?? null)] : null;

            case self::REWARD_SET_PRICE:
                return ['type' => $type, 'value' => $value];

            case Promotion::REWARD_GIFT:
                $productId = (int) ($reward['productId'] ?? 0);

                return $productId > 0 ? ['type' => $type, 'productId' => $productId, 'quantity' => max(1, (int) ($reward['quantity'] ?? 1))] : null;
        }

        return null;
    }

    /**
     * {scope: all|products|categories|brands, ids: [], exclude: {productIds, categoryIds, brandIds}}
     */
    private static function filter(mixed $filter): array
    {
        $filter = is_array($filter) ? $filter : [];
        $exclude = (array) ($filter['exclude'] ?? []);
        $scope = $filter['scope'] ?? 'all';

        return [
            'scope'   => in_array($scope, ['products', 'categories', 'brands'], true) ? $scope : 'all',
            'ids'     => self::ids($filter['ids'] ?? []),
            'exclude' => [
                'products'   => self::ids($exclude['productIds'] ?? []),
                'categories' => self::ids($exclude['categoryIds'] ?? []),
                'brands'     => self::ids($exclude['brandIds'] ?? []),
            ],
        ];
    }

    /** @return int[] */
    private static function ids(mixed $ids): array
    {
        return array_values(array_unique(array_filter(array_map(
            fn ($id) => is_scalar($id) ? (int) $id : 0,
            is_array($ids) ? $ids : []
        ))));
    }

    private static function number(mixed $value): float
    {
        return is_numeric($value) ? max(0.0, (float) $value) : 0.0;
    }
}
