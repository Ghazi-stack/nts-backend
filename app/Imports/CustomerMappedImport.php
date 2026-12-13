<?php

namespace App\Imports;

use App\Imports\Concerns\BuffersImportProgress;
use App\Jobs\Middleware\RunInTenant;
use App\Services\CustomerImportRowWriter;
use App\Services\StoreImportLock;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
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
 * The mapped customer import (POST /customers/import/start), queued in
 * chunks. Each row is written by CustomerImportRowWriter; progress is kept
 * in the cache under the progress key with the same shape as the product
 * import wizard: current, total, imported, skipped, failed, created,
 * updated, status, errors, warnings.
 *
 * The original POST /customers/import (CustomerImport) is unchanged.
 */
class CustomerMappedImport implements OnEachRow, WithChunkReading, WithStartRow, WithCustomCsvSettings, ShouldQueue, SkipsEmptyRows, WithEvents
{
    use BuffersImportProgress;

    public const LOCK_KIND = 'customers';

    /** Row errors and warnings kept for the progress endpoint. */
    private const MAX_ERRORS = 50;

    public $timeout = 3300;
    public $tries = 3;
    public $backoff = [60, 300, 900];

    /** Built in the worker for each chunk job; never serialized. */
    private ?CustomerImportRowWriter $rowWriter = null;

    /**
     * @param  array{fieldMap: array<string, int|null>, hasHeaders: bool, fieldSeparator: string, fieldEnclosure: string, overwriteExisting: bool, bulkEditTemplate: bool}  $options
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
        // Fewer jobs and fewer re-reads of the file (each chunk reads the
        // file up to its rows); 250 rows of at most 60 columns stay small.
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

            $this->rowWriter ??= new CustomerImportRowWriter($this->storeId, $this->options);

            $result = $this->rowWriter->write($row->toArray(), $this->rowWrittenBefore($rowIndex));

            $this->bufferRow($result['outcome'], $rowIndex, $result['error'], $result['action'], $result['warnings']);
        } catch (\Throwable $e) {
            if (ProductImport::isConnectionFailure($e)) {
                throw $e;
            }

            Log::error('Customer import row error', ['row' => $rowIndex, 'error' => $e->getMessage()]);
            $this->bufferRow('failed', $rowIndex, 'The row could not be saved.');
        }
    }

    private function publishProgress(string $status, ?string $message = null): void
    {
        $progress = [
            'current'  => (int) Cache::get($this->progressKey . '_count', 0),
            'total'    => (int) Cache::get($this->progressKey . '_total', 0),
            'imported' => (int) Cache::get($this->progressKey . '_imported', 0),
            'skipped'  => (int) Cache::get($this->progressKey . '_skipped', 0),
            'failed'   => (int) Cache::get($this->progressKey . '_failed', 0),
            'created'  => (int) Cache::get($this->progressKey . '_created', 0),
            'updated'  => (int) Cache::get($this->progressKey . '_updated', 0),
            'status'   => $status,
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

            // "failed" only when every row failed; skipped rows (existing
            // customers without Override) are a finished import.
            $this->publishProgress(match (true) {
                $imported === 0 && $skipped === 0 && $failed > 0 => 'failed',
                $failed > 0 || $skipped > 0                      => 'completed_with_errors',
                default                                          => 'completed',
            });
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
