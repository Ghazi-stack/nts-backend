<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/** Ensure missing miscellaneous defaults for one tenant store. */
class DefaultMiscellaneousSettingsSeeder extends Seeder
{
    public const NO_TABLE = 'no_table';
    public const CREATED = 'created';
    public const UPDATED = 'updated';
    public const EXISTS = 'exists';

    /** @return string self::NO_TABLE, self::CREATED, self::UPDATED or self::EXISTS */
    public function run(?int $storeId = null): string
    {
        if (!$storeId || $storeId < 1) {
            throw new RuntimeException('Tenant store ID (legacy_store_id) is required for miscellaneous settings initialization.');
        }

        $schema = Schema::connection('tenant');
        if (!$schema->hasTable('store_settings')) {
            return self::NO_TABLE;
        }

        $connection = DB::connection('tenant');
        $ownerEmail = DB::connection('central')->table('stores as s')
            ->leftJoin('users as u', 'u.id', '=', 's.user_id')
            ->where('s.legacy_store_id', $storeId)
            ->value('u.email');
        if (!is_string($ownerEmail) || filter_var($ownerEmail, FILTER_VALIDATE_EMAIL) === false) {
            $ownerEmail = null;
        }

        $defaults = [
            'reviewEmailDays' => '7',
            'sendReviewEmailToGuests' => false,
            'forwardOrderInvoices' => false,
            'invoiceEmailRecipient' => $ownerEmail,
            'smtpServerOption' => 'default',
            'administratorEmail' => $ownerEmail,
            'requireMarketingConsent' => false,
            'enableAbandonedCartEmails' => true,
            'abandonedCartThreshold' => '10',
            'emailEveryAbandonedCart' => false,
            'stopEmailOnCompleteOrder' => true,
            'enableConvertedCartEmails' => true,
            'convertedCartRecipient' => $ownerEmail,
            'allowPurchasing' => true,
            'startingOrderNumber' => '100',
            'enableThrottler' => false,
            'throttleReviewsPerPeriod' => '1',
            'throttlePeriodValue' => '30',
            'throttlePeriodUnit' => 'minutes',
        ];

        $record = $connection->table('store_settings')->where('store_id', $storeId)->first();
        if (!$record) {
            $row = ['store_id' => $storeId, 'miscellaneous' => json_encode($defaults)];
            foreach (['website', 'display', 'dateTimezone', 'search', 'securityPrivacy', 'urlStructure'] as $column) {
                if ($schema->hasColumn('store_settings', $column)) {
                    $row[$column] = null;
                }
            }
            if ($schema->hasColumn('store_settings', 'created_at')) {
                $row['created_at'] = now();
            }
            if ($schema->hasColumn('store_settings', 'updated_at')) {
                $row['updated_at'] = now();
            }
            $connection->table('store_settings')->insert($row);

            return self::CREATED;
        }

        $existing = $record->miscellaneous;
        if (is_string($existing)) {
            $existing = json_decode($existing, true);
        }
        if (!is_array($existing)) {
            $existing = [];
        }

        $merged = $existing;
        foreach ($defaults as $key => $value) {
            if (!array_key_exists($key, $merged)) {
                $merged[$key] = $value;
            }
        }

        if ($merged === $existing) {
            return self::EXISTS;
        }

        $updates = ['miscellaneous' => json_encode($merged)];
        if ($schema->hasColumn('store_settings', 'updated_at')) {
            $updates['updated_at'] = now();
        }
        $connection->table('store_settings')->where('id', $record->id)->update($updates);

        return self::UPDATED;
    }
}
