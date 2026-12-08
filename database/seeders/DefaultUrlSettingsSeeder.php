<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/** Ensure the three default URL structures for one tenant store. */
class DefaultUrlSettingsSeeder extends Seeder
{
    public const NO_TABLE = 'no_table';

    /**
     * These are the existing defaults supported by the tenant schema and
     * UrlSettingController. Existing populated values remain merchant-owned.
     *
     * @return array{status:string,inserted:array<int,string>,updated:array<int,string>,existing:array<int,string>}
     */
    public function run(?int $storeId = null): array
    {
        if (!$storeId || $storeId < 1) {
            throw new RuntimeException('Tenant store ID (legacy_store_id) is required for URL settings seeding.');
        }

        $schema = Schema::connection('tenant');
        if (!$schema->hasTable('url_settings')) {
            return ['status' => self::NO_TABLE, 'inserted' => [], 'updated' => [], 'existing' => []];
        }

        $defaults = [
            'product' => '/%sku%/',
            'category' => '/%categoryname%/',
            'webpage' => '/%pagename%',
        ];
        $inserted = [];
        $updated = [];
        $existing = [];
        $connection = DB::connection('tenant');

        foreach ($defaults as $entityType => $customFormat) {
            $row = [
                'store_id' => $storeId,
                'entity_type' => $entityType,
                'format_type' => 'seo_optimized_short',
                'custom_format' => $customFormat,
                'created_at' => now(),
                'updated_at' => now(),
            ];

            // Add missing entity rows, even when this store already has other
            // URL settings. The unique key makes repeated inserts harmless.
            if ($connection->table('url_settings')->insertOrIgnore($row) === 1) {
                $inserted[] = $entityType;
                continue;
            }

            $existingRow = $connection->table('url_settings')
                ->where('store_id', $storeId)
                ->where('entity_type', $entityType)
                ->first();

            if (!$existingRow) {
                // Defensive fallback for unusual schemas where insertOrIgnore
                // reports an ignored row without a matching store/entity.
                $existing[] = $entityType;
                continue;
            }

            $changes = [];
            if ($existingRow->format_type === null) {
                $changes['format_type'] = 'seo_optimized_short';
            }
            if ($existingRow->custom_format === null) {
                $changes['custom_format'] = $customFormat;
            }

            if ($changes !== []) {
                $changes['updated_at'] = now();
                $connection->table('url_settings')
                    ->where('store_id', $storeId)
                    ->where('entity_type', $entityType)
                    ->update($changes);
                $updated[] = $entityType;
            } else {
                $existing[] = $entityType;
            }
        }

        return ['status' => 'processed', 'inserted' => $inserted, 'updated' => $updated, 'existing' => $existing];
    }
}
