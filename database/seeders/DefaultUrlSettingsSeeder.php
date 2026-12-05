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
     * These are the enum values supported by both the tenant schema and the
     * existing UrlSettingController. The schema uses underscores, not hyphens.
     *
     * @return array{status:string,inserted:array<int,string>,existing:array<int,string>}
     */
    public function run(?int $storeId = null): array
    {
        if (!$storeId || $storeId < 1) {
            throw new RuntimeException('Tenant store ID (legacy_store_id) is required for URL settings seeding.');
        }

        $schema = Schema::connection('tenant');
        if (!$schema->hasTable('url_settings')) {
            return ['status' => self::NO_TABLE, 'inserted' => [], 'existing' => []];
        }

        $defaults = [
            'product' => '/%sku%/',
            'category' => '/%categoryname%/',
            'webpage' => '/%pagename%',
        ];
        $inserted = [];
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

            // The (store_id, entity_type) unique key makes this safe to repeat
            // or run concurrently. Existing merchant values are never updated.
            if ($connection->table('url_settings')->insertOrIgnore($row) === 1) {
                $inserted[] = $entityType;
            } else {
                $existing[] = $entityType;
            }
        }

        return ['status' => 'processed', 'inserted' => $inserted, 'existing' => $existing];
    }
}
