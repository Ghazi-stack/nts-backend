<?php

namespace Tests\Feature;

use App\Models\LocalizationSetting;
use App\Models\Order;
use App\Models\Promotion;
use App\Models\Shipment;
use App\Models\StaffLog;
use App\Models\SystemLog;
use App\Services\StoreLocalization;
use App\Support\LocalizationOptions;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Localization settings as in BigCommerce: dropdown options, readable
 * selected date formats, custom formats, and the settings applied to
 * store-local dates and measurements.
 */
class LocalizationSettingsEnhancementTest extends TestCase
{
    private const STORE_ID = 77;
    private const URL = '/api/dashboard/settings/localization';

    private const DATE_LABELS = [
        '24th Jul 2020', 'Jul 24th 2020', '2020 Jul 24th', 'Jul 24, 2020', 'Jul 24 2020', 'July 24, 2020',
        '07 24 2020', '07/24/2020', '24.07.20', '24/07/20', '24/07/2020', '24.07.2020', '2020-07-24', 'Custom format',
    ];

    private const EXTENDED_LABELS = [
        '24th Jul 2020 @ 3:49 AM', 'Jul 24th 2020 @ 3:49 AM', '2020 Jul 24th @ 3:49 AM', 'Jul 24, 2020 @ 3:49 AM',
        'Jul 24 2020 @ 3:49 AM', '24 Jul 2020 @ 3:49 AM', 'July 24, 2020 @ 3:49 AM', '07 24 2020 @ 3:49 AM',
        '07/24/2020 @ 3:49 AM', '24.07.20 3:49', '24.07.2020 03:49', '24.07.2020 3:49', '24.07.20 03:49',
        '2020-07-24 3:49', 'Custom format',
    ];

    private const TIMEZONE_LABELS = [
        'Midway Island, Samoa (GMT -11:00)', 'Hawaii (GMT -10:00)', 'Alaska (GMT -9:00)',
        'Pacific Time (US & Canada) (GMT -8:00)', 'Mountain Time (US & Canada) (GMT -7:00)',
        'Central Time (US & Canada), Mexico City (GMT -6:00)', 'Eastern Time (US & Canada), Bogota, Lima (GMT -5:00)',
        'Atlantic Time (Canada), Caracas, La Paz (GMT -4:00)', 'Newfoundland (GMT -3:30)',
        'Brasília, Buenos Aires, Georgetown (GMT -3:00)', 'Mid-Atlantic (GMT -2:00)', 'Azores, Cape Verde Islands (GMT -1:00)',
        'Western Europe Time, London, Lisbon, Casablanca (GMT)', 'Brussels, Copenhagen, Madrid, Paris, Stockholm (GMT +1:00)',
        'Kaliningrad, South Africa (GMT +2:00)', 'Baghdad, Riyadh, Moscow, St. Petersburg (GMT +3:00)', 'Tehran (GMT +3:30)',
        'Abu Dhabi, Muscat, Baku, Tbilisi (GMT +4:00)', 'Kabul (GMT +4:30)', 'Ekaterinburg, Islamabad, Karachi, Tashkent (GMT +5:00)',
        'Bombay, Calcutta, Madras, New Delhi (GMT +5:30)', 'Almaty, Dhaka, Colombo (GMT +6:00)', 'Bangkok, Hanoi, Jakarta (GMT +7:00)',
        'Beijing, Perth, Singapore, Hong Kong (GMT +8:00)', 'Tokyo, Seoul, Osaka, Sapporo, Yakutsk (GMT +9:00)',
        'Adelaide, Darwin (GMT +9:30)', 'Eastern Australia, Guam, Vladivostok (GMT +10:00)',
        'Magadan, Solomon Islands, New Caledonia (GMT +11:00)', 'Auckland, Wellington, Fiji, Kamchatka (GMT +12:00)',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.connections.central' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.connections.tenant' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.default' => 'tenant',
        ]);
        DB::purge('central');
        DB::purge('tenant');
        Schema::connection('tenant')->create('localization_settings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id')->unique();
            $table->json('country')->nullable();
            $table->json('physical_dimensions')->nullable();
            $table->json('date_timezone')->nullable();
            $table->timestamps();
        });
        $this->withoutMiddleware();
    }

    private function readSettings(): \Illuminate\Testing\TestResponse
    {
        return $this->getJson(self::URL, ['storeId' => self::STORE_ID])->assertOk();
    }

    private function saveSettings(array $dateTimezone, array $physical = []): \Illuminate\Testing\TestResponse
    {
        return $this->putJson(self::URL, [
            'country' => ['defaultCountry' => 'Pakistan', 'countryCode' => 'PK'],
            'physicalDimensions' => array_merge([
                'weightUnit' => 'kg', 'lengthUnit' => 'cm', 'thousandsToken' => ',', 'decimalToken' => '.',
                'decimalPlaces' => 2, 'factoringDimension' => 'product_depth',
            ], $physical),
            'dateTimezone' => array_merge(['timezone' => 'Asia/Karachi', 'dstEnabled' => true], $dateTimezone),
        ], ['storeId' => self::STORE_ID]);
    }

    private function stored(): array
    {
        return LocalizationSetting::query()->where('store_id', self::STORE_ID)->firstOrFail()->date_timezone;
    }

    /** An existing store's settings (the values existing stores are served), with changes. */
    private function settings(array $dateTimezone = [], array $physical = []): void
    {
        $defaults = LocalizationSetting::fallbackSettings();
        LocalizationSetting::query()->updateOrCreate(['store_id' => self::STORE_ID], [
            'country' => $defaults['country'],
            'physical_dimensions' => array_merge($defaults['physical_dimensions'], $physical),
            'date_timezone' => array_merge($defaults['date_timezone'], $dateTimezone),
        ]);
        app(StoreLocalization::class)->forget();
    }

    public function test_get_returns_every_dropdown_group_in_order_next_to_the_existing_fields(): void
    {
        $data = $this->readSettings()->json('data');

        // Existing fields are unchanged (defaults of a new store).
        $this->assertSame(['countryCode' => 'US', 'defaultCountry' => 'United States'], $data['country']);
        foreach (['lengthUnit' => 'cm', 'weightUnit' => 'lbs', 'decimalToken' => '.', 'decimalPlaces' => 2, 'thousandsToken' => ',', 'factoringDimension' => 'product_depth'] as $key => $value) {
            $this->assertSame($value, $data['physicalDimensions'][$key], $key);
        }
        $this->assertSame('America/New_York', $data['dateTimezone']['timezone']);
        $this->assertTrue($data['dateTimezone']['dstEnabled']);
        $this->assertSame('n/j/y', $data['dateTimezone']['dateFormat']);
        $this->assertSame('n/j/y \\ @ g:i A', $data['dateTimezone']['extendedDateTimeFormat']);

        $physical = $data['physicalDimensions']['dropdownOptions'];
        $this->assertSame([
            ['label' => 'Pounds (LBS)', 'value' => 'lbs'], ['label' => 'Ounces', 'value' => 'oz'],
            ['label' => 'Kilograms (KGS)', 'value' => 'kg'], ['label' => 'Grams', 'value' => 'g'],
            ['label' => 'Tonnes', 'value' => 'tonnes'],
        ], $physical['weightMeasurements']);
        $this->assertSame([['label' => 'Inches', 'value' => 'in'], ['label' => 'Centimeters', 'value' => 'cm']], $physical['lengthMeasurements']);
        $this->assertSame([0, 1, 2, 3, 4], array_column($physical['decimalPlaces'], 'value'));
        $this->assertSame(['0', '1', '2', '3', '4'], array_column($physical['decimalPlaces'], 'label'));
        $this->assertSame([
            ['label' => 'Product depth', 'value' => 'product_depth'], ['label' => 'Product height', 'value' => 'product_height'],
            ['label' => 'Product width', 'value' => 'product_width'],
        ], $physical['factoringDimensions']);

        $date = $data['dateTimezone']['dropdownOptions'];
        $this->assertSame(self::TIMEZONE_LABELS, array_column($date['timezones'], 'label'));
        $this->assertSame(self::DATE_LABELS, array_column($date['dateFormats'], 'label'));
        $this->assertSame(self::EXTENDED_LABELS, array_column($date['extendedDateTimeFormats'], 'label'));
        $this->assertSame('custom', end($date['dateFormats'])['value']);
        $this->assertSame('custom', end($date['extendedDateTimeFormats'])['value']);
        foreach (array_merge($date['timezones'], $date['dateFormats'], $date['extendedDateTimeFormats']) as $option) {
            $this->assertSame(['label', 'value'], array_keys($option));
        }
        $this->assertSame('Eastern Time (US & Canada), Bogota, Lima (GMT -5:00)', $data['dateTimezone']['timezoneLabel']);
    }

    public function test_timezone_values_are_valid_iana_identifiers_not_fixed_offsets(): void
    {
        $identifiers = \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC);
        $values = array_column(LocalizationOptions::dateTimezoneOptions()['timezones'], 'value');
        $this->assertCount(29, $values);
        foreach ($values as $zone) {
            $this->assertContains($zone, $identifiers, $zone);
            $this->assertDoesNotMatchRegularExpression('/^(GMT|UTC|Etc\/)|[+-]\d/', $zone);
        }
        $map = array_combine(array_column(LocalizationOptions::TIMEZONES, 0), $values);
        $this->assertSame('Asia/Karachi', $map['Ekaterinburg, Islamabad, Karachi, Tashkent (GMT +5:00)']);
        $this->assertSame('Europe/London', $map['Western Europe Time, London, Lisbon, Casablanca (GMT)']);
        $this->assertSame('America/New_York', $map['Eastern Time (US & Canada), Bogota, Lima (GMT -5:00)']);
    }

    public function test_every_predefined_format_maps_to_its_php_format_and_readable_example(): void
    {
        foreach (['date' => self::DATE_LABELS, 'extended' => self::EXTENDED_LABELS] as $kind => $labels) {
            $i = 0;
            foreach (LocalizationOptions::catalog($kind) as $id => $format) {
                $this->assertSame($labels[$i++], LocalizationOptions::example($format), $id);
                $selection = LocalizationOptions::selection($kind, $kind === 'date'
                    ? ['date_format' => $format]
                    : ['extended_date_time_format' => $format]);
                $this->assertSame(['predefined', $id, $format], [$selection['type'], $selection['id'], $selection['format']]);
            }
        }
    }

    public function test_the_selected_formats_are_readable_examples_not_php_tokens(): void
    {
        // A store saved before identifiers existed (raw PHP formats).
        $this->settings(['date_format' => 'd/m/y', 'extended_date_time_format' => 'd.m.Y G:i']);
        $dateTimezone = $this->readSettings()->json('data.dateTimezone');

        $this->assertSame(['type' => 'predefined', 'id' => 'dd_mm_yy_slash', 'value' => 'd/m/y', 'displayValue' => '24/07/20', 'label' => '24/07/20'], $dateTimezone['dateFormatSelection']);
        $this->assertSame(['type' => 'predefined', 'id' => 'dd_mm_yyyy_dot_time24', 'value' => 'd.m.Y G:i', 'displayValue' => '24.07.2020 3:49', 'label' => '24.07.2020 3:49'], $dateTimezone['extendedDateTimeFormatSelection']);
        $this->assertSame('dd_mm_yy_slash', $dateTimezone['dateFormatId']);
        $this->assertNull($dateTimezone['customDateFormat']);

        // The default (not a listed option) reads as a custom format.
        $this->settings();
        $dateTimezone = $this->readSettings()->json('data.dateTimezone');
        $this->assertSame(['type' => 'custom', 'id' => 'custom', 'value' => 'n/j/y', 'displayValue' => '7/24/20', 'label' => 'Custom format'], $dateTimezone['dateFormatSelection']);
        $this->assertSame('n/j/y', $dateTimezone['customDateFormat']);
        // The stored default escapes a space before " @", as it always rendered.
        $this->assertSame('7/24/20  @ 3:49 AM', $dateTimezone['extendedDateTimeFormatSelection']['displayValue']);
        $this->assertSame('n/j/y \\ @ g:i A', $dateTimezone['customExtendedDateTimeFormat']);
    }

    public function test_predefined_formats_are_saved_by_identifier_and_stored_as_php_formats(): void
    {
        $this->saveSettings(['dateFormat' => 'dd_mm_yy_slash', 'extendedDateTimeFormat' => 'dd_mm_yyyy_dot_time24'])->assertOk()
            ->assertJsonPath('data.dateTimezone.dateFormat', 'd/m/y')
            ->assertJsonPath('data.dateTimezone.dateFormatSelection.displayValue', '24/07/20')
            ->assertJsonPath('data.dateTimezone.extendedDateTimeFormatSelection.displayValue', '24.07.2020 3:49')
            ->assertJsonPath('data.physicalDimensions.weightUnit', 'kg')
            ->assertJsonPath('data.dateTimezone.timezoneLabel', 'Ekaterinburg, Islamabad, Karachi, Tashkent (GMT +5:00)');

        $stored = $this->stored();
        $this->assertSame(['d/m/y', 'dd_mm_yy_slash', 'd.m.Y G:i', 'dd_mm_yyyy_dot_time24'], [
            $stored['date_format'], $stored['date_format_id'], $stored['extended_date_time_format'], $stored['extended_date_time_format_id'],
        ]);

        // Older clients that send the PHP format still work.
        $this->saveSettings(['dateFormat' => 'Y-m-d', 'extendedDateTimeFormat' => 'Y-m-d G:i'])->assertOk()
            ->assertJsonPath('data.dateTimezone.dateFormatId', 'yyyy_mm_dd')
            ->assertJsonPath('data.dateTimezone.extendedDateTimeFormatId', 'yyyy_mm_dd_time24');
    }

    public function test_custom_formats_persist_independently_and_survive_switching_to_predefined(): void
    {
        $this->saveSettings([
            'dateFormat' => 'custom', 'customDateFormat' => 'D, d M Y',
            'extendedDateTimeFormat' => 'custom', 'customExtendedDateTimeFormat' => 'Y/m/d H:i:s',
        ])->assertOk()
            ->assertJsonPath('data.dateTimezone.dateFormatSelection', ['type' => 'custom', 'id' => 'custom', 'value' => 'D, d M Y', 'displayValue' => 'Fri, 24 Jul 2020', 'label' => 'Custom format'])
            ->assertJsonPath('data.dateTimezone.extendedDateTimeFormatSelection.displayValue', '2020/07/24 03:49:00')
            ->assertJsonPath('data.dateTimezone.customDateFormat', 'D, d M Y')
            ->assertJsonPath('data.dateTimezone.customExtendedDateTimeFormat', 'Y/m/d H:i:s');

        // Predefined selected, no custom input sent: custom values are kept.
        $this->saveSettings(['dateFormat' => 'yyyy_mm_dd', 'extendedDateTimeFormat' => 'dd_mm_yyyy_dot_time24'])->assertOk()
            ->assertJsonPath('data.dateTimezone.dateFormat', 'Y-m-d')
            ->assertJsonPath('data.dateTimezone.dateFormatSelection.type', 'predefined')
            ->assertJsonPath('data.dateTimezone.customDateFormat', 'D, d M Y')
            ->assertJsonPath('data.dateTimezone.customExtendedDateTimeFormat', 'Y/m/d H:i:s');
        $this->readSettings()->assertJsonPath('data.dateTimezone.customDateFormat', 'D, d M Y');

        // Changing one custom value leaves the other alone.
        $this->saveSettings([
            'dateFormat' => 'yyyy_mm_dd', 'extendedDateTimeFormat' => 'custom', 'customExtendedDateTimeFormat' => 'd-m-Y H:i',
        ])->assertOk()
            ->assertJsonPath('data.dateTimezone.customDateFormat', 'D, d M Y')
            ->assertJsonPath('data.dateTimezone.extendedDateTimeFormat', 'd-m-Y H:i');

        // Back to custom without resending it: the saved custom value is used.
        $this->saveSettings(['dateFormat' => 'custom', 'extendedDateTimeFormat' => 'custom'])->assertOk()
            ->assertJsonPath('data.dateTimezone.dateFormat', 'D, d M Y')
            ->assertJsonPath('data.dateTimezone.extendedDateTimeFormat', 'd-m-Y H:i');
        $stored = $this->stored();
        $this->assertSame(['custom', 'D, d M Y', 'custom', 'd-m-Y H:i'], [
            $stored['date_format_id'], $stored['custom_date_format'], $stored['extended_date_time_format_id'], $stored['custom_extended_date_time_format'],
        ]);
    }

    public function test_invalid_or_missing_custom_formats_are_rejected_and_nothing_is_replaced(): void
    {
        $this->saveSettings(['dateFormat' => 'yyyy_mm_dd', 'extendedDateTimeFormat' => 'yyyy_mm_dd_time24'])->assertOk();
        $before = $this->stored();

        $this->saveSettings(['dateFormat' => 'custom', 'extendedDateTimeFormat' => 'yyyy_mm_dd_time24'])
            ->assertStatus(422)->assertJsonValidationErrors(['dateTimezone.customDateFormat']);
        $this->saveSettings(['dateFormat' => 'custom', 'customDateFormat' => '   ', 'extendedDateTimeFormat' => 'yyyy_mm_dd_time24'])
            ->assertStatus(422)->assertJsonValidationErrors(['dateTimezone.customDateFormat']);
        $this->saveSettings(['dateFormat' => 'custom', 'customDateFormat' => 'qq', 'extendedDateTimeFormat' => 'yyyy_mm_dd_time24'])
            ->assertStatus(422)->assertJsonValidationErrors(['dateTimezone.customDateFormat']);
        $this->saveSettings(['dateFormat' => 'yyyy_mm_dd', 'extendedDateTimeFormat' => 'custom', 'customExtendedDateTimeFormat' => '<b>Y</b>'])
            ->assertStatus(422)->assertJsonValidationErrors(['dateTimezone.customExtendedDateTimeFormat']);
        $this->saveSettings(['dateFormat' => 'custom', 'customDateFormat' => str_repeat('Y', 101), 'extendedDateTimeFormat' => 'yyyy_mm_dd_time24'])
            ->assertStatus(422)->assertJsonValidationErrors(['dateTimezone.customDateFormat']);
        // An unknown selection that is not a PHP format either.
        $this->saveSettings(['dateFormat' => 'qq', 'extendedDateTimeFormat' => 'yyyy_mm_dd_time24'])
            ->assertStatus(422)->assertJsonValidationErrors(['dateTimezone.dateFormat']);

        $this->assertSame($before, $this->stored());
    }

    public function test_a_client_can_send_back_the_get_response(): void
    {
        $data = $this->readSettings()->json('data');
        $this->putJson(self::URL, $data, ['storeId' => self::STORE_ID])->assertOk()
            ->assertJsonPath('data.dateTimezone.dateFormat', 'n/j/y')
            ->assertJsonPath('data.physicalDimensions.weightUnit', 'lbs');
    }

    public function test_only_the_sent_fields_are_updated(): void
    {
        $this->saveSettings(['dateFormat' => 'yyyy_mm_dd', 'extendedDateTimeFormat' => 'yyyy_mm_dd_time24'])->assertOk();

        $this->putJson(self::URL, ['physicalDimensions' => ['weightUnit' => 'lbs']], ['storeId' => self::STORE_ID])->assertOk()
            ->assertJsonPath('data.physicalDimensions.weightUnit', 'lbs')
            ->assertJsonPath('data.physicalDimensions.lengthUnit', 'cm')
            ->assertJsonPath('data.country.countryCode', 'PK')
            ->assertJsonPath('data.dateTimezone.timezone', 'Asia/Karachi')
            ->assertJsonPath('data.dateTimezone.dateFormat', 'Y-m-d');

        $this->putJson(self::URL, ['dateTimezone' => ['timezone' => 'Europe/London']], ['storeId' => self::STORE_ID])->assertOk()
            ->assertJsonPath('data.dateTimezone.timezone', 'Europe/London')
            ->assertJsonPath('data.dateTimezone.dateFormatId', 'yyyy_mm_dd')
            ->assertJsonPath('data.dateTimezone.dstEnabled', true)
            ->assertJsonPath('data.physicalDimensions.weightUnit', 'lbs');

        $this->putJson(self::URL, ['country' => ['countryCode' => 'gb']], ['storeId' => self::STORE_ID])->assertOk()
            ->assertJsonPath('data.country.defaultCountry', 'Pakistan')
            ->assertJsonPath('data.country.countryCode', 'GB');

        $this->putJson(self::URL, ['dateTimezone' => ['dateFormatId' => 'dd_mm_yyyy_dot']], ['storeId' => self::STORE_ID])->assertOk()
            ->assertJsonPath('data.dateTimezone.dateFormat', 'd.m.Y')
            ->assertJsonPath('data.dateTimezone.extendedDateTimeFormatId', 'yyyy_mm_dd_time24');

        $this->putJson(self::URL, ['physicalDimensions' => ['decimalToken' => ',']], ['storeId' => self::STORE_ID])
            ->assertStatus(422)->assertJsonValidationErrors(['physicalDimensions.decimalToken']);
        $this->putJson(self::URL, [], ['storeId' => self::STORE_ID])->assertStatus(422);
    }

    public function test_the_format_id_is_applied_when_the_get_response_is_sent_back_with_changes(): void
    {
        $data = $this->readSettings()->json('data'); // default: custom n/j/y
        $data['country']['countryCode'] = 'PK';
        $data['physicalDimensions']['weightUnit'] = 'kg';
        $data['dateTimezone']['timezone'] = 'America/Anchorage';
        $data['dateTimezone']['dateFormatId'] = 'yyyy_mm_dd';          // changed
        $data['dateTimezone']['customDateFormat'] = '2026/12/12';      // not a format: ignored

        $this->putJson(self::URL, $data, ['storeId' => self::STORE_ID])->assertOk()
            ->assertJsonPath('data.country.countryCode', 'PK')
            ->assertJsonPath('data.physicalDimensions.weightUnit', 'kg')
            ->assertJsonPath('data.dateTimezone.timezone', 'America/Anchorage')
            ->assertJsonPath('data.dateTimezone.dateFormatId', 'yyyy_mm_dd')
            ->assertJsonPath('data.dateTimezone.dateFormat', 'Y-m-d');
        $this->assertNotSame('2026/12/12', $this->stored()['custom_date_format'] ?? null);

        // An older client changing the PHP format while echoing the id.
        $data = $this->readSettings()->json('data');
        $data['dateTimezone']['dateFormat'] = 'd/m/Y';
        $this->putJson(self::URL, $data, ['storeId' => self::STORE_ID])->assertOk()
            ->assertJsonPath('data.dateTimezone.dateFormatId', 'dd_mm_yyyy_slash');
    }

    public function test_dates_use_the_store_timezone_with_daylight_saving(): void
    {
        $this->settings(['timezone' => 'America/New_York', 'dst_enabled' => true, 'date_format' => 'Y-m-d', 'extended_date_time_format' => 'Y-m-d H:i T']);
        $localization = app(StoreLocalization::class);

        // Stored in UTC; shown in New York time (EST in winter, EDT in summer).
        $this->assertSame('2026-01-15 07:00 EST', $localization->formatDateTime('2026-01-15 12:00:00', self::STORE_ID));
        $this->assertSame('2026-07-15 08:00 EDT', $localization->formatDateTime('2026-07-15 12:00:00', self::STORE_ID));
        // Around the March transition (02:00 local -> 03:00).
        $this->assertSame('2026-03-08 01:59 EST', $localization->formatDateTime('2026-03-08 06:59:00', self::STORE_ID));
        $this->assertSame('2026-03-08 03:00 EDT', $localization->formatDateTime('2026-03-08 07:00:00', self::STORE_ID));
        // Late UTC evening is the previous/next local day.
        $this->assertSame('2026-01-14', $localization->formatDate('2026-01-15 03:00:00', self::STORE_ID));

        // DST disabled: the standard offset all year.
        $this->settings(['timezone' => 'America/New_York', 'dst_enabled' => false, 'extended_date_time_format' => 'Y-m-d H:i P']);
        $this->assertSame('2026-07-15 07:00 -05:00', app(StoreLocalization::class)->formatDateTime('2026-07-15 12:00:00', self::STORE_ID));

        // A zone without DST and a half-hour zone.
        $this->settings(['timezone' => 'Asia/Karachi', 'extended_date_time_format' => 'd.m.Y G:i']);
        $this->assertSame('15.07.2026 17:00', app(StoreLocalization::class)->formatDateTime('2026-07-15 12:00:00', self::STORE_ID));
        $this->settings(['timezone' => 'Asia/Kolkata', 'extended_date_time_format' => 'H:i']);
        $this->assertSame('17:30', app(StoreLocalization::class)->formatDateTime('2026-07-15 12:00:00', self::STORE_ID));
    }

    public function test_calendar_dates_never_shift_and_custom_formats_apply(): void
    {
        $this->settings(['timezone' => 'Pacific/Auckland', 'date_format' => 'D jS F Y']);
        $localization = app(StoreLocalization::class);
        $this->assertSame('Sun 8th March 2026', $localization->formatCalendarDate('2026-03-08', self::STORE_ID));
        $this->assertSame('Sun 8th March 2026', $localization->formatCalendarDate(\Carbon\Carbon::parse('2026-03-08', 'UTC'), self::STORE_ID));
        $this->assertNull($localization->formatCalendarDate(null, self::STORE_ID));
    }

    public function test_dashboard_records_carry_store_formatted_dates_next_to_the_raw_utc_values(): void
    {
        $this->settings(['timezone' => 'Asia/Karachi', 'date_format' => 'd/m/Y', 'extended_date_time_format' => 'd.m.Y G:i']);

        $order = new Order();
        $order->setRawAttributes(['id' => 1, 'store_id' => self::STORE_ID, 'created_at' => '2026-07-15 21:30:00', 'shipped_at' => null]);
        $array = $order->toArray();
        $this->assertStringStartsWith('2026-07-15T21:30:00', $array['created_at']);
        $this->assertSame('16.07.2026 2:30', $array['createdAtFormatted']);
        $this->assertNull($array['shippedAtFormatted']);

        $shipment = new Shipment();
        $shipment->setRawAttributes(['id' => 1, 'store_id' => self::STORE_ID, 'date_shipped' => '2026-07-15', 'created_at' => '2026-07-15 21:30:00']);
        $this->assertSame('15/07/2026', $shipment->toArray()['dateShippedFormatted']);
        $this->assertSame('16.07.2026 2:30', $shipment->toArray()['createdAtFormatted']);

        $log = new StaffLog();
        $log->setRawAttributes(['id' => 1, 'store_id' => self::STORE_ID, 'created_at' => '2026-07-15 01:00:00']);
        $this->assertSame('15.07.2026 6:00', $log->toArray()['createdAtFormatted']);

        $system = new SystemLog();
        $system->setRawAttributes(['id' => 1, 'store_id' => self::STORE_ID, 'logged_at' => '2026-07-15 01:00:00']);
        $this->assertSame('15.07.2026 6:00', $system->toArray()['loggedAtFormatted']);

        $promotion = new Promotion();
        $promotion->setRawAttributes(['id' => 1, 'store_id' => self::STORE_ID, 'starts_at' => '2026-12-01 00:00:00', 'ends_at' => null]);
        $this->assertSame('01.12.2026 5:00', $promotion->toArray()['startsAtFormatted']);
        $this->assertNull($promotion->toArray()['endsAtFormatted']);

        // A field not selected (partial select) gets no formatted copy.
        $partial = new Order();
        $partial->setRawAttributes(['id' => 2, 'store_id' => self::STORE_ID]);
        $this->assertArrayNotHasKey('createdAtFormatted', $partial->toArray());
    }

    public function test_measurements_use_the_store_units_decimal_places_and_separators(): void
    {
        foreach (['lbs', 'oz', 'kg', 'g', 'tonnes'] as $unit) {
            $this->settings([], ['weight_unit' => $unit, 'length_unit' => 'cm']);
            $this->assertSame("1,234.50 {$unit}", app(StoreLocalization::class)->formatMeasurement(1234.5, 'weight', self::STORE_ID));
            $this->assertSame('12.00 cm', app(StoreLocalization::class)->formatMeasurement('12', 'length', self::STORE_ID));
        }
        $this->settings([], ['weight_unit' => 'lbs', 'length_unit' => 'in']);
        $this->assertSame('12.00 in', app(StoreLocalization::class)->formatMeasurement(12, 'length', self::STORE_ID));
        $this->assertSame(['weightUnit' => 'lbs', 'lengthUnit' => 'in'], app(StoreLocalization::class)->units(self::STORE_ID));

        $expected = [0 => '1.235', 1 => '1.234,6', 2 => '1.234,57', 3 => '1.234,568', 4 => '1.234,5678'];
        foreach ($expected as $places => $text) {
            $this->settings([], ['decimal_places' => $places, 'decimal_token' => ',', 'thousands_token' => '.', 'weight_unit' => 'kg']);
            $this->assertSame("{$text} kg", app(StoreLocalization::class)->formatMeasurement(1234.5678, 'weight', self::STORE_ID));
        }
        $this->assertNull(app(StoreLocalization::class)->formatMeasurement(null, 'weight', self::STORE_ID));
    }

    public function test_saving_physical_dimensions_keeps_the_merchant_values_and_formats_follow(): void
    {
        $this->saveSettings(['dateFormat' => 'yyyy_mm_dd', 'extendedDateTimeFormat' => 'yyyy_mm_dd_time24'], [
            'weightUnit' => 'tonnes', 'lengthUnit' => 'in', 'decimalPlaces' => 3, 'decimalToken' => ',', 'thousandsToken' => '.',
            'factoringDimension' => 'product_width',
        ])->assertOk()
            ->assertJsonPath('data.physicalDimensions.weightUnit', 'tonnes')
            ->assertJsonPath('data.physicalDimensions.factoringDimension', 'product_width');

        $this->assertSame('1.000,500 tonnes', app(StoreLocalization::class)->formatMeasurement(1000.5, 'weight', self::STORE_ID));
        $this->assertSame('product_width', LocalizationSetting::forStore(self::STORE_ID)['physical_dimensions']['factoring_dimension']);
    }

    // ---- United States standard defaults ----

    private function standard(string $kind, string $country): \Illuminate\Testing\TestResponse
    {
        return $this->getJson(self::URL . "/standard-{$kind}?country={$country}", ['storeId' => self::STORE_ID])->assertOk();
    }

    public function test_united_states_standard_physical_dimensions_are_ounces_and_inches(): void
    {
        $json = $this->standard('physical-dimensions', 'US')->json();

        $this->assertSame(['success' => true, 'message' => 'Standard physical dimensions retrieved successfully.'], array_intersect_key($json, ['success' => 0, 'message' => 0]));
        $this->assertSame([
            'weightUnit' => 'oz',
            'lengthUnit' => 'in',
            'thousandsToken' => ',',
            'decimalToken' => '.',
            'decimalPlaces' => 2,
            'factoringDimension' => 'product_depth',
            'weightUnitSelection' => ['label' => 'Ounces', 'value' => 'oz'],
            'lengthUnitSelection' => ['label' => 'Inches', 'value' => 'in'],
            'decimalPlacesSelection' => ['label' => '2', 'value' => 2],
            'factoringDimensionSelection' => ['label' => 'Product depth', 'value' => 'product_depth'],
        ], $json['data']);
        // Same keys, types and nesting as any other country.
        $other = $this->standard('physical-dimensions', 'DE')->json();
        $this->assertSame(array_keys($other), array_keys($json));
        $this->assertSame(array_keys($other['data']), array_keys($json['data']));
    }

    public function test_united_states_standard_date_formats_render_with_ordinal_days(): void
    {
        $json = $this->standard('date-timezone', 'US')->json();
        $data = $json['data'];

        $this->assertSame('America/New_York', $data['timezone']);
        $this->assertTrue($data['dstEnabled']);
        $this->assertSame('M jS Y', $data['dateFormat']);
        $this->assertSame('M jS Y @ g:i A', $data['extendedDateTimeFormat']);
        $this->assertSame('month_day_ordinal_year', $data['dateFormatId']);
        $this->assertSame('month_day_ordinal_year_time', $data['extendedDateTimeFormatId']);
        $this->assertSame(['type' => 'predefined', 'id' => 'month_day_ordinal_year', 'value' => 'M jS Y', 'displayValue' => 'Jul 24th 2020', 'label' => 'Jul 24th 2020'], $data['dateFormatSelection']);
        $this->assertSame(['type' => 'predefined', 'id' => 'month_day_ordinal_year_time', 'value' => 'M jS Y @ g:i A', 'displayValue' => 'Jul 24th 2020 @ 3:49 AM', 'label' => 'Jul 24th 2020 @ 3:49 AM'], $data['extendedDateTimeFormatSelection']);
        $this->assertNull($data['customDateFormat']);
        $this->assertNull($data['customExtendedDateTimeFormat']);
        $this->assertSame(LocalizationOptions::timezoneLabel('America/New_York'), $data['timezoneLabel']);

        // Same keys, types and nesting as any other country.
        $other = $this->standard('date-timezone', 'DE')->json();
        $this->assertSame(array_keys($other), array_keys($json));
        $this->assertSame(array_keys($other['data']), array_keys($data));
        foreach (['timezoneSelection', 'dateFormatSelection', 'extendedDateTimeFormatSelection'] as $key) {
            $this->assertSame(array_keys($other['data'][$key]), array_keys($data[$key]), $key);
        }
    }

    public function test_new_store_formats_render_through_the_store_formatter_with_dst(): void
    {
        // A newly provisioned store's settings.
        $defaults = LocalizationSetting::defaultSettings();
        LocalizationSetting::query()->create(['store_id' => self::STORE_ID] + $defaults);
        app(StoreLocalization::class)->forget();

        // 07:49 UTC in July = 3:49 AM EDT (DST); in January 08:49 UTC = 3:49 AM EST.
        $this->assertSame('Jul 24th 2020', \App\Support\StoreFormat::date(Carbon::parse('2020-07-24 07:49:00', 'UTC'), self::STORE_ID));
        $this->assertSame('Jul 24th 2020 @ 3:49 AM', \App\Support\StoreFormat::dateTime(Carbon::parse('2020-07-24 07:49:00', 'UTC'), self::STORE_ID));
        $this->assertSame('Jan 1st 2021 @ 3:49 AM', \App\Support\StoreFormat::dateTime(Carbon::parse('2021-01-01 08:49:00', 'UTC'), self::STORE_ID));
        $this->assertSame('Aug 2nd 2020', \App\Support\StoreFormat::date(Carbon::parse('2020-08-02 12:00:00', 'UTC'), self::STORE_ID));
    }

    public function test_other_countries_standard_defaults_are_unchanged(): void
    {
        $nnbsp = "\u{202F}";
        $expected = [
            'DE' => [['kg', 'cm', '.', ',', 2, 'product_depth'], ['Europe/Berlin', true, 'd/m/Y', "d/m/Y \\ \\@\\  H:i"]],
            'AU' => [['kg', 'cm', ',', '.', 2, 'product_depth'], ['Australia/Sydney', true, 'j/n/y', "j/n/y \\ \\@\\  g:i{$nnbsp}A"]],
            'CA' => [['kg', 'cm', ',', '.', 2, 'product_depth'], ['America/Toronto', true, 'Y-m-d', "Y-m-d \\ \\@\\  g:i{$nnbsp}A"]],
            'PK' => [['kg', 'cm', ',', '.', 2, 'product_depth'], ['Asia/Karachi', false, 'd/m/Y', "d/m/Y \\ \\@\\  g:i{$nnbsp}A"]],
        ];
        foreach ($expected as $country => [$physicalValues, [$timezone, $dst, $date, $extended]]) {
            $physical = $this->standard('physical-dimensions', $country)->json('data');
            $this->assertSame($physicalValues, [$physical['weightUnit'], $physical['lengthUnit'], $physical['thousandsToken'], $physical['decimalToken'], $physical['decimalPlaces'], $physical['factoringDimension']], $country);
            $this->assertSame(['label' => 'Kilograms (KGS)', 'value' => 'kg'], $physical['weightUnitSelection'], $country);
            $this->assertSame(['label' => 'Centimeters', 'value' => 'cm'], $physical['lengthUnitSelection'], $country);
            $dateTimezone = $this->standard('date-timezone', $country)->json('data');
            $this->assertSame([$timezone, $dst, $date, $extended], [$dateTimezone['timezone'], $dateTimezone['dstEnabled'], $dateTimezone['dateFormat'], $dateTimezone['extendedDateTimeFormat']], $country);
            $this->assertSame(LocalizationOptions::timezoneSelection($timezone), $dateTimezone['timezoneSelection'], $country);
        }
        // Selection metadata of two of them.
        $de = $this->standard('date-timezone', 'DE')->json('data');
        $this->assertSame(['type' => 'predefined', 'id' => 'dd_mm_yyyy_slash', 'value' => 'd/m/Y', 'displayValue' => '24/07/2020', 'label' => '24/07/2020'], $de['dateFormatSelection']);
        $this->assertSame('custom', $de['extendedDateTimeFormatId']);
        $this->assertSame("d/m/Y \\ \\@\\  H:i", $de['customExtendedDateTimeFormat']);
        $au = $this->standard('date-timezone', 'AU')->json('data');
        $this->assertSame(['type' => 'custom', 'id' => 'custom', 'value' => 'j/n/y', 'displayValue' => '24/7/20', 'label' => 'Custom format'], $au['dateFormatSelection']);
        $this->assertSame('Eastern Australia, Guam, Vladivostok (GMT +10:00)', $au['timezoneLabel']);

        // A country without a preset: still 422 (no US or UK fallback).
        foreach (['physical-dimensions', 'date-timezone'] as $kind) {
            $this->getJson(self::URL . "/standard-{$kind}?country=ZZ", ['storeId' => self::STORE_ID])
                ->assertStatus(422)->assertJsonPath('success', false);
        }
    }

    public function test_united_kingdom_standard_defaults(): void
    {
        $physical = $this->standard('physical-dimensions', 'GB')->json();
        $this->assertSame([
            'weightUnit' => 'kg',
            'lengthUnit' => 'cm',
            'thousandsToken' => ',',
            'decimalToken' => '.',
            'decimalPlaces' => 2,
            'factoringDimension' => 'product_depth',
            'weightUnitSelection' => ['label' => 'Kilograms (KGS)', 'value' => 'kg'],
            'lengthUnitSelection' => ['label' => 'Centimeters', 'value' => 'cm'],
            'decimalPlacesSelection' => ['label' => '2', 'value' => 2],
            'factoringDimensionSelection' => ['label' => 'Product depth', 'value' => 'product_depth'],
        ], $physical['data']);

        $json = $this->standard('date-timezone', 'GB')->json();
        $data = $json['data'];
        // The existing "Western Europe Time, London, Lisbon, Casablanca (GMT)" option.
        $this->assertContains(['Western Europe Time, London, Lisbon, Casablanca (GMT)', 'Europe/London'], LocalizationOptions::TIMEZONES);
        $this->assertSame('Europe/London', $data['timezone']);
        $this->assertSame('Western Europe Time, London, Lisbon, Casablanca (GMT)', $data['timezoneLabel']);
        $this->assertSame(['label' => 'Western Europe Time, London, Lisbon, Casablanca (GMT)', 'value' => 'Europe/London', 'listed' => true], $data['timezoneSelection']);
        $this->assertFalse($data['dstEnabled']);
        $this->assertSame('jS M Y', $data['dateFormat']);
        $this->assertSame('jS M Y @ g:i A', $data['extendedDateTimeFormat']);
        $this->assertSame(['type' => 'predefined', 'id' => 'day_ordinal_month_year', 'value' => 'jS M Y', 'displayValue' => '24th Jul 2020', 'label' => '24th Jul 2020'], $data['dateFormatSelection']);
        $this->assertSame(['type' => 'predefined', 'id' => 'day_ordinal_month_year_time', 'value' => 'jS M Y @ g:i A', 'displayValue' => '24th Jul 2020 @ 3:49 AM', 'label' => '24th Jul 2020 @ 3:49 AM'], $data['extendedDateTimeFormatSelection']);
        $this->assertSame(['day_ordinal_month_year', null, 'day_ordinal_month_year_time', null], [$data['dateFormatId'], $data['customDateFormat'], $data['extendedDateTimeFormatId'], $data['customExtendedDateTimeFormat']]);

        // Same keys, types and nesting as another country.
        $other = $this->standard('date-timezone', 'DE')->json();
        $this->assertSame(array_keys($other), array_keys($json));
        $this->assertSame(array_keys($other['data']), array_keys($data));
        foreach (['timezoneSelection', 'dateFormatSelection', 'extendedDateTimeFormatSelection'] as $key) {
            $this->assertSame(array_keys($other['data'][$key]), array_keys($data[$key]), $key);
        }
    }

    public function test_united_kingdom_formats_render_through_the_store_formatter_without_dst(): void
    {
        // A store that applied the UK preset: London time without the DST correction.
        LocalizationSetting::query()->create(['store_id' => self::STORE_ID] + LocalizationSetting::defaultSettings());
        $this->putJson(self::URL, ['dateTimezone' => ['timezone' => 'Europe/London', 'dstEnabled' => false, 'dateFormatId' => 'day_ordinal_month_year', 'extendedDateTimeFormatId' => 'day_ordinal_month_year_time']], ['storeId' => self::STORE_ID])->assertOk();
        app(StoreLocalization::class)->forget();

        $this->assertSame('24th Jul 2020', \App\Support\StoreFormat::date(Carbon::parse('2020-07-24 03:49:00', 'UTC'), self::STORE_ID));
        // July: GMT, no +1 hour summer correction.
        $this->assertSame('24th Jul 2020 @ 3:49 AM', \App\Support\StoreFormat::dateTime(Carbon::parse('2020-07-24 03:49:00', 'UTC'), self::STORE_ID));
    }

    public function test_standard_defaults_are_the_same_for_every_store_and_never_change_saved_settings(): void
    {
        $schema = Schema::connection('tenant');
        $schema->create('products', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->decimal('weight', 10, 2)->nullable();
            $table->longText('dimensions')->nullable();
        });
        $productRow = ['store_id' => self::STORE_ID, 'weight' => 12.5, 'dimensions' => json_encode(['weight' => 12.5, 'depth' => 30, 'width' => 20, 'height' => 10])];
        $productId = DB::connection('tenant')->table('products')->insertGetId($productRow);

        $row = fn () => (array) DB::connection('tenant')->table('localization_settings')->where('store_id', self::STORE_ID)->first();
        $responses = [];
        foreach ([
            'existing store (previous defaults)' => LocalizationSetting::fallbackSettings(),
            'new store' => LocalizationSetting::defaultSettings(),
            'customized store' => ['country' => ['country_code' => 'PK', 'default_country' => 'Pakistan'],
                'physical_dimensions' => ['weight_unit' => 'g', 'length_unit' => 'cm'] + LocalizationSetting::fallbackSettings()['physical_dimensions'],
                'date_timezone' => ['timezone' => 'Asia/Karachi', 'date_format' => 'Y-m-d'] + LocalizationSetting::fallbackSettings()['date_timezone']],
        ] as $label => $settings) {
            LocalizationSetting::query()->updateOrCreate(['store_id' => self::STORE_ID], $settings);
            $before = $row();
            foreach (['US', 'GB'] as $country) {
                foreach (['physical-dimensions', 'date-timezone'] as $kind) {
                    $responses[$country][$kind][$label] = $this->standard($kind, $country)->json('data');
                }
            }
            $this->assertSame($before, $row(), "{$label}: reading presets saves nothing");
        }
        foreach ($responses as $country => $kinds) {
            foreach ($kinds as $kind => $byStore) {
                $this->assertCount(1, array_unique(array_map('serialize', $byStore)), "{$country} {$kind} depends only on the country");
            }
        }
        $this->assertSame('oz', $responses['US']['physical-dimensions']['new store']['weightUnit']);
        $this->assertSame('kg', $responses['GB']['physical-dimensions']['existing store (previous defaults)']['weightUnit']);

        // Applying the UK preset (the dashboard sends it back with PUT) changes
        // only the sent sections; the country and the products stay as they are.
        $this->putJson(self::URL, [
            'physicalDimensions' => $responses['GB']['physical-dimensions']['new store'],
            'dateTimezone' => $responses['GB']['date-timezone']['new store'],
        ], ['storeId' => self::STORE_ID])->assertOk();
        $saved = LocalizationSetting::query()->where('store_id', self::STORE_ID)->first();
        $this->assertSame(['country_code' => 'PK', 'default_country' => 'Pakistan'], $saved->country);
        $this->assertSame(['kg', 'cm', ',', '.', 2, 'product_depth'], [
            $saved->physical_dimensions['weight_unit'], $saved->physical_dimensions['length_unit'], $saved->physical_dimensions['thousands_token'],
            $saved->physical_dimensions['decimal_token'], (int) $saved->physical_dimensions['decimal_places'], $saved->physical_dimensions['factoring_dimension'],
        ]);
        $this->assertSame(['Europe/London', false, 'jS M Y', 'jS M Y @ g:i A'], [
            $saved->date_timezone['timezone'], $saved->date_timezone['dst_enabled'], $saved->date_timezone['date_format'], $saved->date_timezone['extended_date_time_format'],
        ]);
        $product = (array) DB::connection('tenant')->table('products')->find($productId);
        $this->assertEquals(12.5, $product['weight']);
        $this->assertSame($productRow['dimensions'], $product['dimensions'], 'Product values are never converted.');
    }
}
