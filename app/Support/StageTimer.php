<?php

namespace App\Support;

/**
 * Elapsed time of the stages of one request, for a Server-Timing response
 * header (shown in the browser's network panel), e.g.
 * "validate;dur=12.3, shippingRates;dur=840.1, total;dur=901.0".
 */
class StageTimer
{
    private float $start;
    private float $last;

    /** @var array<string, float> milliseconds per stage */
    private array $stages = [];

    public function __construct()
    {
        $this->start = $this->last = hrtime(true) / 1e6;
    }

    /** Ends the current stage under $name (repeated names add up). */
    public function mark(string $name): void
    {
        $now = hrtime(true) / 1e6;
        $this->stages[$name] = ($this->stages[$name] ?? 0.0) + ($now - $this->last);
        $this->last = $now;
    }

    /** @return array<string, float> */
    public function stages(): array
    {
        return $this->stages + ['total' => hrtime(true) / 1e6 - $this->start];
    }

    public function header(): string
    {
        $parts = [];
        foreach ($this->stages() as $name => $ms) {
            $parts[] = $name . ';dur=' . number_format($ms, 1, '.', '');
        }

        return implode(', ', $parts);
    }
}
