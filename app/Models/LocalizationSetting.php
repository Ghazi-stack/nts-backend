<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

class LocalizationSetting extends Model
{
    use HasFactory;

    protected $table = 'localization_settings';
    protected $connection = 'tenant';

    protected $fillable = [
        'store_id',
        'country',
        'physical_dimensions',
        'date_timezone',
    ];

    protected $casts = [
        'country' => 'array',
        'physical_dimensions' => 'array',
        'date_timezone' => 'array',
    ];

    /** The three localization categories (JSON columns). */
    public const CATEGORIES = ['country', 'physical_dimensions', 'date_timezone'];

    /**
     * Default localization settings of a newly provisioned store
     * (TenantProvisioningService -> DefaultLocalizationSettingsSeeder with
     * $newStore): the United States standard. Never overwrites a category a
     * store already has. Stores that already exist read and are backfilled
     * with fallbackSettings() instead, so changing these defaults never
     * changes an existing store.
     */
    public static function defaultSettings(): array
    {
        return [
            'country' => [
                'country_code' => 'US',
                'default_country' => 'United States',
            ],

            // The United States standard (config country_defaults.US):
            // ounces and inches; "Jul 24th 2020" and "Jul 24th 2020 @ 3:49 AM"
            // (LocalizationOptions month_day_ordinal_year(_time)). Only stores
            // provisioned from now on get these: existing rows are never
            // rewritten.
            'physical_dimensions' => [
                'length_unit' => 'in',
                'weight_unit' => 'oz',
                'decimal_token' => '.',
                'decimal_places' => 2,
                'thousands_token' => ',',
                'factoring_dimension' => 'product_depth',
            ],

            'date_timezone' => [
                'timezone' => 'America/New_York',
                'date_format' => 'M jS Y',
                'dst_enabled' => true,
                'extended_date_time_format' => 'M jS Y @ g:i A',
            ],
        ];
    }

    /**
     * Settings of a store that already exists but has no saved row or
     * category (or a saved category missing a key): the values such stores
     * have always been served, kept as they were when the new-store
     * defaults changed (pounds, centimetres, n/j/y). Product weights and
     * dimensions are stored in the store's units, so these must not change
     * under existing stores. Used by every read fallback, the first-read
     * row of getForCurrentStore() and the backfill of existing tenants.
     */
    public static function fallbackSettings(): array
    {
        return [
            'country' => [
                'country_code' => 'US',
                'default_country' => 'United States',
            ],

            'physical_dimensions' => [
                'length_unit' => 'cm',
                'weight_unit' => 'lbs',
                'decimal_token' => '.',
                'decimal_places' => 2,
                'thousands_token' => ',',
                'factoring_dimension' => 'product_depth',
            ],

            'date_timezone' => [
                'timezone' => 'America/New_York',
                'date_format' => 'n/j/y',
                'dst_enabled' => true,
                'extended_date_time_format' => 'n/j/y \\ @ g:i A',
            ],
        ];
    }

    /**
     * Get or initialize localization settings
     * for the currently resolved tenant (an existing store: a missing row
     * or category gets fallbackSettings(), the values it was already served).
     */
    public static function getForCurrentStore(): self
    {
        $storeId = current_store_id();

        if (!$storeId) {
            throw new RuntimeException(
                'Unable to resolve the current store legacy ID.'
            );
        }

        $defaults = self::fallbackSettings();

        $settings = self::firstOrCreate(
            [
                'store_id' => (int) $storeId,
            ],
            [
                'country' => $defaults['country'],
                'physical_dimensions' => $defaults['physical_dimensions'],
                'date_timezone' => $defaults['date_timezone'],
            ]
        );

        // A row missing one category gets only that category's defaults.
        $changed = false;
        foreach (self::CATEGORIES as $category) {
            if (empty($settings->{$category})) {
                $settings->{$category} = $defaults[$category];
                $changed = true;
            }
        }
        if ($changed) {
            $settings->save();
        }

        return $settings;
    }

    /**
     * Read-only localization settings of a store (tenant connection), for
     * services that run outside the dashboard request (checkout, carrier
     * rates). A missing row or category reads as its default; nothing is
     * written here (provisioning and the backfill create the rows).
     *
     * @return array{country: array, physical_dimensions: array, date_timezone: array}
     */
    public static function forStore(?int $storeId): array
    {
        $defaults = self::fallbackSettings();
        $row = null;

        if ($storeId) {
            try {
                $row = self::query()->where('store_id', $storeId)->first();
            } catch (\Throwable $e) {
                // No localization table in this tenant (yet): defaults.
                report($e);
            }
        }

        $settings = [];
        foreach (self::CATEGORIES as $category) {
            $value = $row?->{$category};
            $settings[$category] = is_array($value) && $value !== []
                ? array_merge($defaults[$category], $value)
                : $defaults[$category];
        }

        return $settings;
    }
}