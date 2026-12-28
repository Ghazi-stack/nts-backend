<?php

namespace App\Imports\Concerns;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Row outcomes of a queued, chunked import wizard (products, customers),
 * counted in the cache in batches.
 *
 * Counting each row on its own took a cache lock and about twenty cache
 * calls per row: as long as writing the row itself. Here the outcomes of a
 * chunk are kept in memory and written every FLUSH_ROWS rows, every
 * FLUSH_SECONDS, and when the chunk ends, under one lock per write. The
 * progress shape is unchanged.
 *
 * A retried chunk still counts each row once: the outcomes of a chunk are
 * stored together under the chunk's first row
 * ({progressKey}_chunk_{startRow}), and a row the import already wrote is
 * not skipped as "already exists" when the chunk runs again.
 *
 * The host class has $progressKey, MAX_ERRORS and publishProgress().
 */
trait BuffersImportProgress
{
    /** @var array<int, array{outcome: string, action: ?string, error: ?string, warnings: array<int, string>}> */
    private array $pendingRows = [];

    /** First row of the chunk being read; set by Laravel Excel for each chunk. */
    private int $chunkStartRow = 0;

    /** @var array<int, array{o: string, a: ?string}>|null this chunk's stored outcomes, loaded once */
    private ?array $chunkOutcomes = null;

    private float $lastFlushAt = 0.0;
    private int $rowsSinceCancelCheck = 0;
    private bool $cancelSeen = false;
    private bool $cancelPublished = false;

    /**
     * Worker-side state of this trait: never serialized with the job.
     * The host's __sleep() leaves these out.
     *
     * @return array<int, string>
     */
    protected static function bufferedProgressState(): array
    {
        return ['pendingRows', 'chunkStartRow', 'chunkOutcomes', 'lastFlushAt', 'rowsSinceCancelCheck', 'cancelSeen', 'cancelPublished'];
    }

    /** Called by Laravel Excel's ReadChunk before each chunk. */
    public function setChunkOffset(int $startRow): void
    {
        if ($startRow === $this->chunkStartRow && $this->chunkOutcomes !== null) {
            return;
        }

        $this->flushProgress();
        $this->chunkStartRow = $startRow;
        $this->chunkOutcomes = null;
        $this->rowsSinceCancelCheck = 0;
        $this->lastFlushAt = microtime(true);
    }

    /** The cancel flag, read every few rows instead of on every row. */
    protected function importCancelled(): bool
    {
        if (!$this->cancelSeen && $this->rowsSinceCancelCheck++ % 10 === 0) {
            $this->cancelSeen = (bool) Cache::get($this->progressKey . '_cancel');
        }

        if ($this->cancelSeen && !$this->cancelPublished) {
            $this->flushProgress();
            $this->publishProgress('cancelled');
            $this->cancelPublished = true;
        }

        return $this->cancelSeen;
    }

    /** This import wrote the row before (an earlier run of the same chunk). */
    protected function rowWrittenBefore(int $rowIndex): bool
    {
        $this->chunkOutcomes ??= (array) Cache::get($this->chunkOutcomesKey(), []);

        return ($this->chunkOutcomes[$rowIndex]['o'] ?? null) === 'imported';
    }

    /**
     * @param  array<string, string>  $details  extra keys of the row's error
     *   entry (the tracking import's report: line, orderNumber ...); none by default
     */
    protected function bufferRow(string $outcome, int $rowIndex, ?string $error = null, ?string $action = null, array $warnings = [], array $details = []): void
    {
        $this->pendingRows[$rowIndex] = [
            'outcome'  => $outcome,
            'action'   => $action,
            'error'    => $error,
            'warnings' => $warnings,
            'details'  => $details,
        ];

        if (count($this->pendingRows) >= 25 || microtime(true) - $this->lastFlushAt >= 1.0) {
            $this->flushProgress();
        }
    }

    /** Writes the buffered outcomes: counters, errors, warnings, progress. */
    public function flushProgress(): void
    {
        if ($this->pendingRows === []) {
            return;
        }

        $rows = $this->pendingRows;
        $this->pendingRows = [];
        $this->lastFlushAt = microtime(true);
        $key = $this->progressKey;
        $recordKey = $this->chunkOutcomesKey();

        Cache::lock($key . '_progress_lock', 10)->block(5, function () use ($rows, $key, $recordKey) {
            $stored = (array) Cache::get($recordKey, []);
            $delta = [];

            foreach ($rows as $rowIndex => $row) {
                $previous = $stored[$rowIndex] ?? null;
                $previousAction = $previous['a'] ?? null;
                $action = $previousAction;

                // Imported rows split into created and updated. A retried
                // row keeps the action it had the first time.
                if ($row['outcome'] !== 'imported' && $previousAction !== null) {
                    $delta[$previousAction] = ($delta[$previousAction] ?? 0) - 1;
                    $action = null;
                } elseif ($row['outcome'] === 'imported' && $row['action'] !== null && $previousAction === null) {
                    $delta[$row['action']] = ($delta[$row['action']] ?? 0) + 1;
                    $action = $row['action'];
                }

                if ($previous === null) {
                    $delta['count'] = ($delta['count'] ?? 0) + 1;
                } elseif ($previous['o'] !== $row['outcome']) {
                    $delta[$previous['o']] = ($delta[$previous['o']] ?? 0) - 1;
                }
                if (($previous['o'] ?? null) !== $row['outcome']) {
                    $delta[$row['outcome']] = ($delta[$row['outcome']] ?? 0) + 1;
                }

                $stored[$rowIndex] = ['o' => $row['outcome'], 'a' => $action];
            }

            foreach ($delta as $counter => $by) {
                if ($by > 0) {
                    Cache::increment($key . '_' . $counter, $by);
                } elseif ($by < 0) {
                    Cache::decrement($key . '_' . $counter, -$by);
                }
            }
            Cache::put($recordKey, $stored, 86400);
            $this->chunkOutcomes = $stored;

            // Errors: one per row, at most MAX_ERRORS; a row that is now
            // imported loses its earlier error.
            $errors = collect(Cache::get($key . '_errors', []))
                ->reject(fn ($item) => isset($rows[(int) ($item['row'] ?? 0)]));
            foreach ($rows as $rowIndex => $row) {
                if ($row['error'] !== null && $row['outcome'] !== 'imported' && $errors->count() < self::MAX_ERRORS) {
                    $errors->push(['row' => $rowIndex, 'outcome' => $row['outcome'], 'error' => Str::limit($row['error'], 200)]
                        + array_map(fn ($value) => Str::limit((string) $value, 500), $row['details'] ?? []));
                }
            }
            Cache::put($key . '_errors', $errors->sortBy('row')->values()->all(), 86400);

            $withWarnings = array_filter($rows, fn ($row) => $row['warnings'] !== []);
            if ($withWarnings !== []) {
                $kept = collect(Cache::get($key . '_warnings', []))
                    ->reject(fn ($item) => isset($withWarnings[(int) ($item['row'] ?? 0)]));
                foreach ($withWarnings as $rowIndex => $row) {
                    foreach ($row['warnings'] as $warning) {
                        $kept->push(['row' => $rowIndex, 'warning' => Str::limit($warning, 200)]);
                    }
                }
                Cache::put($key . '_warnings', $kept->sortBy('row')->take(self::MAX_ERRORS)->values()->all(), 86400);
            }
        });

        $this->publishProgress($this->cancelSeen ? 'cancelled' : 'processing');
    }

    private function chunkOutcomesKey(): string
    {
        return $this->progressKey . '_chunk_' . $this->chunkStartRow;
    }
}
