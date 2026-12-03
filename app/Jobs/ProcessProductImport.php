<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use App\Imports\ProductImport;
use Maatwebsite\Excel\Facades\Excel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Queue\SerializesModels;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use App\Jobs\Middleware\RunInTenant;

class ProcessProductImport implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected $filePath;
    protected $storeId;
    protected $columnMap;
    protected $progressKey;
    protected ?string $storeHash;
    protected ?int $legacyStoreId;

    public function __construct($filePath, $storeId, $columnMap, $progressKey, ?string $storeHash = null, ?int $legacyStoreId = null)
    {
        $this->filePath = $filePath;
        $this->storeId = $storeId;
        $this->columnMap = $columnMap;
        $this->progressKey = $progressKey;
        $this->storeHash = $storeHash;
        $this->legacyStoreId = $legacyStoreId;
    }

    public function middleware(): array
    {
        return $this->storeHash ? [new RunInTenant($this->storeHash)] : [];
    }

    public function handle()
    {
        // Initialize the importer
        $importer = new ProductImport(
            $this->storeId,
            $this->progressKey,
            $this->filePath,
            $this->columnMap,
            $this->storeHash,
            $this->legacyStoreId
        );
    
        // Calculate total rows
        $totalRows = $importer->getExcelRowCount($this->filePath);
    
        // Initialize progress in cache
        if ($this->progressKey) {
            Cache::put($this->progressKey, [
                'current' => 0,
                'total' => $totalRows,
                'status' => 'processing',
            ], 3600); // 1 hour expiration
        }
    
        // Start the import
        Excel::import($importer, $this->filePath);
    }
}
