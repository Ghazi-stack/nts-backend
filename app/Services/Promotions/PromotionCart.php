<?php

namespace App\Services\Promotions;

/**
 * The cart lines while promotions are applied: which units a rule already
 * used, and the discount of every line so far.
 */
final class PromotionCart
{
    /** @var array<int, int> units of each line the current rule already used */
    private array $used = [];

    /**
     * @param array<int, array{quantity: int, price: float, discount: float, products: int[], categories: int[], brand: int, onSale: bool}> $lines
     * @param bool $cumulative promotions use the already discounted prices
     */
    public function __construct(public array $lines, public readonly int $decimals, private bool $cumulative)
    {
    }

    public function startRule(): void
    {
        $this->used = [];
    }

    /** Unit price the current rule sees. */
    public function price(int $index): float
    {
        $line = $this->lines[$index];

        return $this->cumulative ? max(0.0, $line['price'] - $line['discount'] / $line['quantity']) : $line['price'];
    }

    /** Everything taken off the lines so far. */
    public function discount(): float
    {
        return round(array_sum(array_column($this->lines, 'discount')), $this->decimals);
    }

    public function subtotal(): float
    {
        $total = 0.0;
        foreach ($this->lines as $index => $line) {
            $total += $this->price($index) * $line['quantity'];
        }

        return $total;
    }

    /** Quantity or value of the matching lines. */
    public function total(array $filter, string $by): float
    {
        $total = 0.0;
        foreach ($this->lines as $index => $line) {
            if ($this->matches($line, $filter)) {
                $total += $line['quantity'] * ($by === 'value' ? $this->price($index) : 1);
            }
        }

        return $total;
    }

    /** Uses up the units that meet a condition (most expensive first); false when too few are left. */
    public function take(array $filter, string $by, float $required): bool
    {
        $left = $required;
        $taken = [];
        foreach ($this->available($filter, false, true) as $index => $quantity) {
            $worth = $by === 'value' ? $this->price($index) : 1.0;
            if ($worth <= 0) {
                continue;
            }
            $taken[$index] = min($quantity, (int) ceil(round($left / $worth, 6)));
            $left -= $taken[$index] * $worth;
            if ($left <= 0.000001) {
                break;
            }
        }
        if ($left > 0.000001) {
            return false;
        }
        $this->markUsed($taken);

        return true;
    }

    /**
     * Unused matching units, marked as used.
     *
     * @return array<int, int> line index => units
     */
    public function pick(array $filter, ?int $quantity, bool $cheapestFirst, bool $includeSaleItems): array
    {
        $picked = [];
        $left = $quantity ?? PHP_INT_MAX;
        foreach ($this->available($filter, $cheapestFirst, $includeSaleItems) as $index => $units) {
            if ($left < 1) {
                break;
            }
            $picked[$index] = min($units, $left);
            $left -= $picked[$index];
        }
        $this->markUsed($picked);

        return $picked;
    }

    public function value(array $units): float
    {
        $total = 0.0;
        foreach ($units as $index => $quantity) {
            $total += $this->price($index) * $quantity;
        }

        return $total;
    }

    /** Discounts the units; returns what was really taken off. */
    public function discountUnits(array $units, float $value, bool $percentage, bool $perProduct, float $budget): float
    {
        $worth = $this->value($units);
        if ($worth <= 0) {
            return 0.0;
        }
        $shares = [];
        foreach ($units as $index => $quantity) {
            $shares[$index] = match (true) {
                $percentage => $this->price($index) * $quantity * min(100.0, $value) / 100,
                $perProduct => min($value, $this->price($index)) * $quantity,
                default     => min($value, $worth) * $this->price($index) * $quantity / $worth,
            };
        }

        return $this->allocate($shares, $budget);
    }

    /** An order discount over all lines, by their share of the subtotal. */
    public function spread(float $discount): float
    {
        $subtotal = $this->subtotal();
        if ($subtotal <= 0 || $discount <= 0) {
            return 0.0;
        }
        $discount = min($discount, $subtotal);
        $shares = [];
        foreach ($this->lines as $index => $line) {
            $shares[$index] = $discount * $this->price($index) * $line['quantity'] / $subtotal;
        }

        return $this->allocate($shares, INF);
    }

    /** Adds the shares to the lines so they add up exactly to the rounded total; no line goes below 0. */
    private function allocate(array $shares, float $budget): float
    {
        $target = round(min(array_sum($shares), $budget), $this->decimals);
        $scale = array_sum($shares) > 0 ? $target / array_sum($shares) : 0;
        $left = $target;
        $given = 0.0;
        $last = array_key_last($shares);
        foreach ($shares as $index => $share) {
            $line = $this->lines[$index];
            $room = round($line['price'] * $line['quantity'] - $line['discount'], $this->decimals);
            $amount = $index === $last ? $left : round($share * $scale, $this->decimals);
            $amount = max(0.0, min($amount, $room, $left));
            $this->lines[$index]['discount'] = round($line['discount'] + $amount, $this->decimals);
            $left = round($left - $amount, $this->decimals);
            $given += $amount;
        }

        return round($given, $this->decimals);
    }

    /** @return array<int, int> line index => unused units */
    private function available(array $filter, bool $cheapestFirst, bool $includeSaleItems): array
    {
        $indexes = array_keys(array_filter($this->lines, fn (array $line, int $index) => $line['quantity'] > ($this->used[$index] ?? 0)
            && ($includeSaleItems || !$line['onSale'])
            && $this->matches($line, $filter), ARRAY_FILTER_USE_BOTH));
        usort($indexes, fn (int $a, int $b) => ($cheapestFirst ? 1 : -1) * ($this->price($a) <=> $this->price($b)) ?: $a <=> $b);

        $available = [];
        foreach ($indexes as $index) {
            $available[$index] = $this->lines[$index]['quantity'] - ($this->used[$index] ?? 0);
        }

        return $available;
    }

    private function markUsed(array $units): void
    {
        foreach ($units as $index => $quantity) {
            $this->used[$index] = ($this->used[$index] ?? 0) + $quantity;
        }
    }

    private function matches(array $line, array $filter): bool
    {
        $exclude = $filter['exclude'];
        if (array_intersect($line['products'], $exclude['products'])
            || array_intersect($line['categories'], $exclude['categories'])
            || in_array($line['brand'], $exclude['brands'], true)) {
            return false;
        }

        return match ($filter['scope']) {
            'products'   => (bool) array_intersect($line['products'], $filter['ids']),
            'categories' => (bool) array_intersect($line['categories'], $filter['ids']),
            'brands'     => in_array($line['brand'], $filter['ids'], true),
            default      => true,
        };
    }
}
