<?php

namespace Tests\Feature;

use App\Exports\CustomerExport;
use App\Exports\ProductExport;
use App\Http\Controllers\api\Admin\BannerController;
use App\Http\Controllers\api\Admin\PromotionController;
use App\Http\Resources\ProductListResource;
use App\Models\CouponCode;
use App\Models\LocalizationSetting;
use App\Models\Product;
use App\Services\CouponDiscountCalculator;
use App\Services\StoreLocalization;
use App\Services\TransactionalEmailContext;
use App\Support\StoreFormat;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Localization settings applied across the application (BigCommerce
 * behaviour): store-local date ranges, scheduled inputs, coupon expiry,
 * banner windows, exports, emails and measurement units, per store.
 */
class LocalizationApplicationWideTest extends TestCase
{
    private const KARACHI = 71;   // Asia/Karachi, UTC+5, no DST
    private const NEW_YORK = 72;  // America/New_York, DST rules
    private const UNSET = 73;     // no saved settings (defaults)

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

        $this->settings(self::KARACHI, ['timezone' => 'Asia/Karachi', 'date_format' => 'd/m/Y', 'extended_date_time_format' => 'd/m/Y H:i'],
            ['weight_unit' => 'kg', 'length_unit' => 'cm', 'decimal_token' => ',', 'thousands_token' => '.', 'decimal_places' => 3]);
        $this->settings(self::NEW_YORK, ['timezone' => 'America/New_York', 'dst_enabled' => true, 'date_format' => 'M jS Y', 'extended_date_time_format' => 'M jS Y @ g:i A'],
            ['weight_unit' => 'lbs', 'length_unit' => 'in', 'decimal_token' => '.', 'thousands_token' => ',', 'decimal_places' => 2]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function settings(int $storeId, array $dateTimezone, array $physical = []): void
    {
        $defaults = LocalizationSetting::defaultSettings();
        LocalizationSetting::query()->updateOrCreate(['store_id' => $storeId], [
            'country' => $defaults['country'],
            'physical_dimensions' => array_merge($defaults['physical_dimensions'], $physical),
            'date_timezone' => array_merge($defaults['date_timezone'], $dateTimezone),
        ]);
        app(StoreLocalization::class)->forget();
    }

    private function actAsStore(int $storeId): void
    {
        request()->attributes->set('resolved_store', (object) ['legacy_store_id' => $storeId]);
    }

    private function callPrivate(object $object, string $method, array $args)
    {
        $reflection = new \ReflectionMethod($object, $method);
        $reflection->setAccessible(true);

        return $reflection->invokeArgs($object, $args);
    }

    // ---- Stores are isolated ----

    public function test_each_store_formats_the_same_utc_moment_with_its_own_settings(): void
    {
        $moment = '2026-01-15 22:30:00';

        $this->assertSame('16/01/2026 03:30', StoreFormat::dateTime($moment, self::KARACHI));
        $this->assertSame('Jan 15th 2026 @ 5:30 PM', StoreFormat::dateTime($moment, self::NEW_YORK));
        $this->assertSame('16/01/2026', StoreFormat::date($moment, self::KARACHI));
        $this->assertSame('Jan 15th 2026', StoreFormat::date($moment, self::NEW_YORK));

        // Measurements: units, decimals and separators per store.
        $this->assertSame('1.234,500 kg', StoreFormat::measurement(1234.5, 'weight', self::KARACHI));
        $this->assertSame('1,234.50 lbs', StoreFormat::measurement(1234.5, 'weight', self::NEW_YORK));
    }

    public function test_the_current_store_is_used_when_no_store_is_given(): void
    {
        $this->actAsStore(self::KARACHI);
        $this->assertSame('16/01/2026', StoreFormat::date('2026-01-15 22:30:00'));

        $this->actAsStore(self::NEW_YORK);
        $this->assertSame('Jan 15th 2026', StoreFormat::date('2026-01-15 22:30:00'));
    }

    public function test_calendar_dates_are_never_shifted(): void
    {
        $this->assertSame('01/03/2026', StoreFormat::calendarDate('2026-03-01', self::KARACHI));
        $this->assertSame('Mar 1st 2026', StoreFormat::calendarDate('2026-03-01', self::NEW_YORK));
    }

    // ---- Date range filters ----

    public function test_a_store_local_day_becomes_the_matching_utc_range(): void
    {
        $localization = app(StoreLocalization::class);

        [$from, $to] = $localization->dayRangeUtc('2026-06-10', self::KARACHI);
        $this->assertSame('2026-06-09 19:00:00', $from->format('Y-m-d H:i:s'));
        $this->assertSame('2026-06-10 18:59:59', $to->format('Y-m-d H:i:s'));
        $this->assertSame('UTC', $from->getTimezone()->getName());

        // Summer (EDT, UTC-4).
        [$from, $to] = $localization->dayRangeUtc('2026-06-10', self::NEW_YORK);
        $this->assertSame('2026-06-10 04:00:00', $from->format('Y-m-d H:i:s'));
        $this->assertSame('2026-06-11 03:59:59', $to->format('Y-m-d H:i:s'));

        [$from, $to] = $localization->daysRangeUtc('2026-01-01', '2026-01-31', self::NEW_YORK);
        $this->assertSame('2026-01-01 05:00:00', $from->format('Y-m-d H:i:s'));
        $this->assertSame('2026-02-01 04:59:59', $to->format('Y-m-d H:i:s'));

        $this->assertNull($localization->dayRangeUtc('not a date', self::NEW_YORK));
    }

    public function test_dst_transition_days_have_their_real_length(): void
    {
        $localization = app(StoreLocalization::class);

        // 2026-03-08: clocks go forward in New York (23-hour day).
        [$from, $to] = $localization->dayRangeUtc('2026-03-08', self::NEW_YORK);
        $this->assertSame('2026-03-08 05:00:00', $from->format('Y-m-d H:i:s'));
        $this->assertSame('2026-03-09 03:59:59', $to->format('Y-m-d H:i:s'));

        // 2026-11-01: clocks go back (25-hour day).
        [$from, $to] = $localization->dayRangeUtc('2026-11-01', self::NEW_YORK);
        $this->assertSame('2026-11-01 04:00:00', $from->format('Y-m-d H:i:s'));
        $this->assertSame('2026-11-02 04:59:59', $to->format('Y-m-d H:i:s'));
    }

    public function test_dst_disabled_uses_the_standard_offset_all_year(): void
    {
        $this->settings(self::NEW_YORK, ['timezone' => 'America/New_York', 'dst_enabled' => false, 'date_format' => 'Y-m-d', 'extended_date_time_format' => 'Y-m-d H:i']);

        $this->assertSame('2026-07-01 07:00', StoreFormat::dateTime('2026-07-01 12:00:00', self::NEW_YORK));
        $this->assertSame('2026-01-01 07:00', StoreFormat::dateTime('2026-01-01 12:00:00', self::NEW_YORK));
    }

    public function test_today_is_the_store_local_day_at_utc_boundaries(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-10 02:00:00', 'UTC'));
        $localization = app(StoreLocalization::class);

        $this->assertSame('2026-06-10', $localization->today(self::KARACHI));  // 07:00 local
        $this->assertSame('2026-06-09', $localization->today(self::NEW_YORK)); // 22:00 local, previous day
    }

    // ---- Scheduled inputs (promotions and codes) ----

    public function test_store_local_inputs_are_saved_as_utc_without_double_conversion(): void
    {
        $localization = app(StoreLocalization::class);

        $utc = $localization->parseLocalInput('2026-07-04 09:00:00', self::NEW_YORK);
        $this->assertSame('2026-07-04 13:00:00', $utc->format('Y-m-d H:i:s'));
        // Round trip back to the input value.
        $this->assertSame('2026-07-04 09:00:00', $localization->toLocalInput($utc, self::NEW_YORK));

        // A value with its own offset keeps it.
        $this->assertSame('2026-07-04 09:00:00', $localization->parseLocalInput('2026-07-04T09:00:00Z', self::NEW_YORK)->format('Y-m-d H:i:s'));

        $this->assertNull($localization->parseLocalInput('', self::NEW_YORK));
    }

    public function test_promotion_local_schedule_keys_fill_the_utc_keys_only_when_sent(): void
    {
        $this->actAsStore(self::KARACHI);
        $controller = app(PromotionController::class);
        $map = ['startDateLocal' => 'startDate', 'endDateLocal' => 'endDate', 'coupon.validFromLocal' => 'coupon.validFrom'];

        $request = Request::create('/x', 'POST', [
            'startDateLocal' => '2026-06-10 00:00:00',
            'coupon' => ['validFromLocal' => '2026-06-10 09:30'],
            'name' => 'Sale',
        ]);
        $this->callPrivate($controller, 'applyLocalScheduleInputs', [$request, $map]);

        $this->assertSame('2026-06-09 19:00:00', $request->input('startDate'));
        $this->assertSame('2026-06-10 04:30:00', $request->input('coupon.validFrom'));
        $this->assertNull($request->input('endDate'));
        $this->assertSame('Sale', $request->input('name'));

        // Raw UTC keys alone are untouched (existing clients, no shift).
        $request = Request::create('/x', 'POST', ['startDate' => '2026-06-10 00:00:00']);
        $this->callPrivate($controller, 'applyLocalScheduleInputs', [$request, $map]);
        $this->assertSame('2026-06-10 00:00:00', $request->input('startDate'));

        // An unreadable local value is passed through for validation to reject.
        $request = Request::create('/x', 'POST', ['startDateLocal' => 'soon']);
        $this->callPrivate($controller, 'applyLocalScheduleInputs', [$request, $map]);
        $this->assertSame('soon', $request->input('startDate'));
    }

    // ---- Coupon expiry ----

    public function test_coupon_expiry_uses_the_store_local_day(): void
    {
        // 02:00 UTC on Jun 10 is still Jun 9 in New York.
        Carbon::setTestNow(Carbon::parse('2026-06-10 02:00:00', 'UTC'));
        $calculator = app(CouponDiscountCalculator::class);

        $coupon = new CouponCode(['enabled' => 1, 'expiration' => '2026-06-09']);
        $coupon->store_id = self::NEW_YORK;
        $result = $this->expiryOutcome($calculator, $coupon);
        $this->assertFalse($result, 'Not expired: the store-local day is still Jun 9.');

        $coupon->store_id = self::KARACHI; // 07:00 Jun 10 local
        $this->assertTrue($this->expiryOutcome($calculator, $coupon), 'Expired in Karachi.');
    }

    private function expiryOutcome(CouponDiscountCalculator $calculator, CouponCode $coupon): bool
    {
        try {
            $result = $calculator->calculate($coupon, [], ['decimals' => 2]);
        } catch (\Throwable) {
            // Later checks need tables this test does not create; reaching
            // them means the expiry check passed.
            return false;
        }

        return str_contains(strtolower(json_encode($result)), 'expired');
    }

    // ---- Banner windows ----

    public function test_banner_dates_are_store_local_and_a_date_only_end_includes_the_day(): void
    {
        $this->actAsStore(self::NEW_YORK);
        $controller = app(BannerController::class);
        $range = json_encode(['startDate' => '2026-06-10', 'endDate' => '2026-06-12']);
        $at = fn (string $utc) => $this->callPrivate($controller, 'bannerIsWithinDateRange', [$range, Carbon::parse($utc, 'UTC')]);

        $this->assertFalse($at('2026-06-10 03:59:59')); // Jun 9, 23:59 local
        $this->assertTrue($at('2026-06-10 04:00:00'));  // Jun 10, 00:00 local
        $this->assertTrue($at('2026-06-13 03:59:59'));  // Jun 12, 23:59 local
        $this->assertFalse($at('2026-06-13 04:00:00')); // Jun 13 local

        // An end with a time is exact; no range is always visible.
        $timed = json_encode(['startDate' => null, 'endDate' => '2026-06-12 12:00']);
        $this->assertTrue($this->callPrivate($controller, 'bannerIsWithinDateRange', [$timed, Carbon::parse('2026-06-12 15:59:00', 'UTC')]));
        $this->assertFalse($this->callPrivate($controller, 'bannerIsWithinDateRange', [$timed, Carbon::parse('2026-06-12 16:01:00', 'UTC')]));
        $this->assertTrue($this->callPrivate($controller, 'bannerIsWithinDateRange', [0, Carbon::now()]));
    }

    // ---- Exports and emails ----

    public function test_exports_use_the_store_local_day_and_keep_their_column_layout(): void
    {
        $late = '2026-01-15 22:30:00'; // Jan 16 in Karachi, Jan 15 in New York

        $customers = new CustomerExport();
        $this->assertSame('16/01/2026', $this->callPrivate($customers, 'formatDate', [$late, self::KARACHI]));
        $this->assertSame('15/01/2026', $this->callPrivate($customers, 'formatDate', [$late, self::NEW_YORK]));

        $this->assertSame('16/01/2026', $this->callPrivate(new ProductExport(self::KARACHI), 'formatDate', [$late]));
        $this->assertSame('15/01/2026', $this->callPrivate(new ProductExport(self::NEW_YORK), 'formatDate', [$late]));
    }

    public function test_transactional_email_order_date_uses_the_orders_store(): void
    {
        $order = ['store_id' => self::KARACHI, 'created_at' => '2026-01-15 22:30:00', 'items' => []];
        $this->assertSame('16/01/2026 03:30 PKT', TransactionalEmailContext::order($order)['date']);

        $order['store_id'] = self::NEW_YORK;
        $this->assertSame('Jan 15th 2026 @ 5:30 PM EST', TransactionalEmailContext::order($order)['date']);
    }

    public function test_pdf_and_email_templates_use_the_shared_store_formatter(): void
    {
        $expected = [
            'pdf/invoice.blade.php' => 'StoreFormat::date($order->created_at, $order->store_id)',
            'pdf/packing-slip.blade.php' => 'StoreFormat::date($order->created_at, $order->store_id)',
            'emails/order-status-updated.blade.php' => 'StoreFormat::dateTimeWithZone($order->created_at, $order->store_id)',
            'emails/payment_invoice.blade.php' => 'StoreFormat::date($order->created_at, $order->store_id)',
            'emails/shipment-ready.blade.php' => 'StoreFormat::calendarDate($shipment->date_shipped, $shipment->store_id)',
            'emails/tracking-updated.blade.php' => 'StoreFormat::calendarDate($shipment->date_shipped, $shipment->store_id)',
            'emails/newsletter-subscribed.blade.php' => 'StoreFormat::dateTime($newsletter->created_at, $newsletter->store_id)',
        ];
        foreach ($expected as $view => $call) {
            $this->assertStringContainsString($call, file_get_contents(resource_path('views/' . $view)), $view);
        }

        // The compiled expression renders the store's format.
        $html = \Illuminate\Support\Facades\Blade::render(
            '{{ \App\Support\StoreFormat::date($order->created_at, $order->store_id) }}',
            ['order' => (object) ['created_at' => Carbon::parse('2026-01-15 22:30:00', 'UTC'), 'store_id' => self::KARACHI]]
        );
        $this->assertSame('16/01/2026', trim($html));
    }

    // ---- Measurements ----

    public function test_product_list_adds_store_units_and_formatted_values_without_changing_raw_values(): void
    {
        foreach ([[self::KARACHI, 'kg', 'cm', '2,500 kg', '10,000 cm'], [self::NEW_YORK, 'lbs', 'in', '2.50 lbs', '10.00 in']] as [$storeId, $weightUnit, $lengthUnit, $weight, $width]) {
            $product = new Product();
            $product->forceFill(['id' => 5, 'store_id' => $storeId, 'name' => 'Box', 'dimensions' => json_encode(['weight' => 2.5, 'width' => 10, 'height' => 4, 'depth' => 3])]);
            $product->setRelation('seo', null);

            $data = (new ProductListResource($product))->toArray(Request::create('/'));

            $this->assertSame(2.5, $data['dimensions']['weight']);
            $this->assertSame(10, $data['dimensions']['width']);
            $this->assertSame(['weightUnit' => $weightUnit, 'lengthUnit' => $lengthUnit], $data['measurementUnits']);
            $this->assertSame($weight, $data['dimensionsFormatted']['weight']);
            $this->assertSame($width, $data['dimensionsFormatted']['width']);
        }
    }

    public function test_every_weight_and_length_unit_combination_is_labelled_and_formatted(): void
    {
        foreach (['lbs', 'ounces', 'kg', 'grams', 'tonnes'] as $weightUnit) {
            foreach (['in', 'cm'] as $lengthUnit) {
                $this->settings(self::UNSET, [], ['weight_unit' => $weightUnit, 'length_unit' => $lengthUnit, 'decimal_places' => 1, 'decimal_token' => '.', 'thousands_token' => ',']);

                $payload = app(StoreLocalization::class)->measurementPayload(['weight' => 1500, 'depth' => 2], self::UNSET);

                $this->assertSame(['weightUnit' => $weightUnit, 'lengthUnit' => $lengthUnit], $payload['measurementUnits']);
                $this->assertSame("1,500.0 {$weightUnit}", $payload['dimensionsFormatted']['weight']);
                $this->assertSame("2.0 {$lengthUnit}", $payload['dimensionsFormatted']['depth']);
                $this->assertNull($payload['dimensionsFormatted']['width']);
            }
        }
    }

    public function test_unitless_packages_default_to_the_store_weight_unit(): void
    {
        $this->assertSame('KG', \App\Services\Shipping\ShippingPackageBuilder::storeWeightUnit(self::KARACHI));
        $this->assertSame('LB', \App\Services\Shipping\ShippingPackageBuilder::storeWeightUnit(self::NEW_YORK));
        // A store without settings keeps the previous default (LB).
        $this->assertSame('LB', \App\Services\Shipping\ShippingPackageBuilder::storeWeightUnit(self::UNSET));
    }

    // ---- Defaults ----

    public function test_a_store_without_settings_uses_the_defaults_and_raw_values_stay_utc(): void
    {
        // An existing store without settings: the values such stores were always served.
        $defaults = LocalizationSetting::fallbackSettings()['date_timezone'];
        $moment = Carbon::parse('2026-01-15 22:30:00', 'UTC');

        $this->assertSame(
            $moment->copy()->setTimezone($defaults['timezone'])->format($defaults['extended_date_time_format']),
            StoreFormat::dateTime($moment, self::UNSET)
        );
        // Formatting never mutates the given moment.
        $this->assertSame('2026-01-15 22:30:00', $moment->format('Y-m-d H:i:s'));
        $this->assertSame('UTC', $moment->getTimezone()->getName());
    }
}
