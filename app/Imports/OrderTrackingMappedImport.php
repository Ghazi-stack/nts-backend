<?php

namespace App\Imports;

use App\Imports\Concerns\BuffersImportProgress;
use App\Jobs\Middleware\RunInTenant;
use App\Services\StoreImportLock;
use App\Services\TrackingNumberImportRowWriter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Maatwebsite\Excel\Concerns\OnEachRow;
use Maatwebsite\Excel\Concerns\SkipsEmptyRows;
use Maatwebsite\Excel\Concerns\WithChunkReading;
use Maatwebsite\Excel\Concerns\WithCustomCsvSettings;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithStartRow;
use Maatwebsite\Excel\Events\AfterChunk;
use Maatwebsite\Excel\Events\AfterImport;
use Maatwebsite\Excel\Events\ImportFailed;
use Maatwebsite\Excel\Row;

/**
 * The tracking-number import wizard's import (POST
 * /orders-tracking/tracking/import/start), queued in chunks. Each row is
 * written by TrackingNumberImportRowWriter.
 *
 * Progress, in the cache under the progress key: current, total, imported,
 * updated (orders that got a new shipment), duplicates, failures,
 * warnings, status. Rows not imported, with their line and reason, are
 * under {progressKey}_errors for the report.
 *
 * The original POST /orders-tracking/tracking/import (OrderTrackingImport)
 * is unchanged.
 */
class OrderTrackingMappedImport implements OnEachRow, WithChunkReading, WithStartRow, WithCustomCsvSettings, ShouldQueue, SkipsEmptyRows, WithEvents
{
    use BuffersImportProgress;

    public const LOCK_KIND = 'tracking';

    /** Report lines kept (duplicates and failures together). */
    private const MAX_ERRORS = 1000;

    public $timeout = 3300;
    public $tries = 3;
    public $backoff = [60, 300, 900];

    /** Built in the worker for each chunk job; never serialized. */
    private ?TrackingNumberImportRowWriter $rowWriter = null;

    /**
     * @param  array{fieldMap: array<string, int|null>, hasHeaders: bool, fieldSeparator: string, fieldEnclosure: string, statusToSet: ?string, overrideExisting: bool}  $options
     */
    public function __construct(
        protected int $storeId,
        protected string $progressKey,
        protected ?string $storeHash,
        protected array $options
    ) {
    }

    public function middleware(): array
    {
        return $this->storeHash ? [new RunInTenant($this->storeHash)] : [];
    }

    public function registerEvents(): array
    {
        return [
            AfterChunk::class   => function () {
                $this->flushProgress();
                $this->storeHash && StoreImportLock::refresh(self::LOCK_KIND, $this->storeHash, $this->progressKey);
            },
            AfterImport::class  => fn () => $this->finalizeProgress(),
            ImportFailed::class => fn (ImportFailed $event) => $this->markFailed($event->getException()),
        ];
    }

    public function startRow(): int
    {
        return ($this->options['hasHeaders'] ?? true) ? 2 : 1;
    }

    public function getCsvSettings(): array
    {
        return [
            'delimiter' => $this->options['fieldSeparator'] ?? ',',
            'enclosure' => $this->options['fieldEnclosure'] ?? '"',
            'input_encoding' => 'guess',
        ];
    }

    public function chunkSize(): int
    {
        return 250;
    }

    public function __sleep(): array
    {
        return array_values(array_diff(array_keys(get_object_vars($this)), ['rowWriter', ...self::bufferedProgressState()]));
    }

    public function onRow(Row $row): void
    {
        $rowIndex = $row->getIndex();

        try {
            if ($this->importCancelled()) {
                return;
            }

            $this->rowWriter ??= new TrackingNumberImportRowWriter($this->storeId, $this->options);

            $result = $this->rowWriter->write($row->toArray(), $this->rowWrittenBefore($rowIndex));

            $this->bufferRow($result['outcome'], $rowIndex, $result['error'], $result['action'], $result['warnings'], $result['details']);
        } catch (\Throwable $e) {
            if (ProductImport::isConnectionFailure($e)) {
                throw $e;
            }

            Log::error('Tracking number import row error', ['row' => $rowIndex, 'error' => $e->getMessage()]);
            $this->bufferRow('failed', $rowIndex, 'The row could not be saved.', null, [], [
                'line' => implode($this->options['fieldSeparator'] ?? ',', array_map(fn ($value) => trim((string) $value), $row->toArray())),
            ]);
        }
    }

    private function publishProgress(string $status, ?string $message = null): void
    {
        $warnings = Cache::get($this->progressKey . '_warnings', []);
        $progress = [
            'current'    => (int) Cache::get($this->progressKey . '_count', 0),
            'total'      => (int) Cache::get($this->progressKey . '_total', 0),
            'imported'   => (int) Cache::get($this->progressKey . '_imported', 0),
            'updated'    => (int) Cache::get($this->progressKey . '_' . TrackingNumberImportRowWriter::ACTION_SHIPMENT_CREATED, 0),
            'duplicates' => (int) Cache::get($this->progressKey . '_skipped', 0),
            'failures'   => (int) Cache::get($this->progressKey . '_failed', 0),
            'warnings'   => count(array_unique(array_column($warnings, 'row'))),
            'status'     => $status,
        ];
        if ($message !== null) {
            $progress['message'] = $message;
        }

        Cache::put($this->progressKey, $progress, 86400);
    }

    public function finalizeProgress(): void
    {
        try {
            $this->flushProgress();

            if (Cache::get($this->progressKey . '_cancel')) {
                $this->publishProgress('cancelled');

                return;
            }

            $imported = (int) Cache::get($this->progressKey . '_imported', 0);
            $failed = (int) Cache::get($this->progressKey . '_failed', 0);
            $skipped = (int) Cache::get($this->progressKey . '_skipped', 0);

            // BigCommerce says "completed successfully" with failed lines
            // too; "failed" is kept for an import that stopped.
            $this->publishProgress($failed > 0 || $skipped > 0 || $imported === 0 ? 'completed_with_errors' : 'completed');
        } finally {
            $this->releaseLock();
        }
    }

    public function markFailed(\Throwable $e): void
    {
        try {
            report($e);
            $this->publishProgress('failed', 'The import stopped because of an unexpected error. No further rows were processed.');
        } finally {
            $this->releaseLock();
        }
    }

    private function releaseLock(): void
    {
        if ($this->storeHash) {
            StoreImportLock::release(self::LOCK_KIND, $this->storeHash, $this->progressKey);
        }
    }
}
