<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Maatwebsite\Excel\Facades\Excel;
use App\Imports\ProductImport;

class ImportProductsCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'import:products 
        {storeId}
        {progressKey}
        {filePath}
        {ignoredFields?}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Import products in background without queues';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $storeId       = $this->argument('storeId');
        $progressKey   = $this->argument('progressKey');
        $filePath      = $this->argument('filePath');
        $ignoredFields = $this->argument('ignoredFields');

        $ignoredFields = $ignoredFields
            ? json_decode($ignoredFields, true)
            : [];

        // {storeId} is the operational store ID (stores.legacy_store_id). Its
        // store hash, from the central registry, is what the queued chunk
        // jobs use to connect to that store's tenant database.
        $store = \Illuminate\Support\Facades\DB::connection('central')
            ->table('stores')
            ->where('legacy_store_id', (int) $storeId)
            ->where('provisioning_status', 'active')
            ->first(['store_hash', 'legacy_store_id']);

        if (!$store || !is_string($store->store_hash) || $store->store_hash === '' || (int) $store->legacy_store_id < 1) {
            $this->error("No active store has store ID {$storeId}.");

            return Command::FAILURE;
        }

        Excel::import(
            new ProductImport(
                (int) $storeId,
                $progressKey,
                $filePath,
                is_array($ignoredFields) ? $ignoredFields : [],
                $store->store_hash,
                (int) $store->legacy_store_id
            ),
            $filePath
        );

        return Command::SUCCESS;
    }
}
