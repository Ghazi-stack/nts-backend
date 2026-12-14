<?php

namespace Database\Seeders;

use App\Models\LocalizationSetting;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Ensure the default localization settings (country, physical dimensions,
 * date/timezone) for one tenant store. Idempotent:
 *  - no row: one row with all three defaults (store_id is unique, so a
 *    concurrent or repeated run inserts nothing twice);
 *  - a row missing a category (NULL or empty JSON): only that category is
 *    set;
 *  - a category the store already has is never changed.
 *
 * Values: a newly provisioned store ($newStore, TenantProvisioningService)
 * gets LocalizationSetting::defaultSettings() (the United States standard);
 * an existing store (backfill commands, tenant migrations) gets
 * fallbackSettings(), the values it was already served, so a change of the
 * new-store defaults never changes an existing store.
 */
class DefaultLocalizationSettingsSeeder extends Seeder
{
    public const NO_TABLE = 'no_table';

    /**
     * @return array{status: string, created: array<int, string>, existing: array<int, string>}
     *         created/existing: category names (country, physical_dimensions, date_timezone)
     */
    public function run(?int $storeId = null, bool $newStore = false): array
    {
        if (!$storeId || $storeId < 1) {
            throw new RuntimeException('Tenant store ID (legacy_store_id) is required for localization settings initialization.');
        }

        if (!Schema::connection('tenant')->hasTable('localization_settings')) {
            return ['status' => self::NO_TABLE, 'created' => [], 'existing' => []];
        }

        $connection = DB::connection('tenant');
        $defaults = $newStore ? LocalizationSetting::defaultSettings() : LocalizationSetting::fallbackSettings();
        $now = now();

        $row = ['store_id' => $storeId, 'created_at' => $now, 'updated_at' => $now];
        foreach (LocalizationSetting::CATEGORIES as $category) {
            $row[$category] = json_encode($defaults[$category]);
        }

        if ($connection->table('localization_settings')->insertOrIgnore($row) === 1) {
            return ['status' => 'processed', 'created' => LocalizationSetting::CATEGORIES, 'existing' => []];
        }

        $existingRow = $connection->table('localization_settings')->where('store_id', $storeId)->first();
        if (!$existingRow) {
            throw new RuntimeException("Localization settings for store {$storeId} could not be created.");
        }

        $created = [];
        $existing = [];
        foreach (LocalizationSetting::CATEGORIES as $category) {
            $value = $existingRow->{$category} ?? null;
            $decoded = is_string($value) ? json_decode($value, true) : $value;
            if (is_array($decoded) && $decoded !== []) {
                $existing[] = $category;
                continue;
            }

            // Only while it still holds the missing value just read: a
            // concurrent merchant save wins.
            $query = $connection->table('localization_settings')->where('store_id', $storeId);
            if ($value === null) {
                $query->whereNull($category);
            } else {
                $query->whereRaw("CAST({$category} AS CHAR) = ?", [(string) $value]);
            }
            $updated = $query->update([$category => json_encode($defaults[$category]), 'updated_at' => $now]);

            if ($updated > 0) {
                $created[] = $category;
            } else {
                $existing[] = $category;
            }
        }

        return ['status' => 'processed', 'created' => $created, 'existing' => $existing];
    }
}
