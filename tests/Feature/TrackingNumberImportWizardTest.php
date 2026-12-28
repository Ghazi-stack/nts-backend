<?php

namespace Tests\Feature;

use App\Http\Controllers\api\Admin\OrderTrackingImportWizardController;
use App\Imports\OrderTrackingMappedImport;
use App\Services\OrderStatusNotificationService;
use App\Services\StoreImportLock;
use App\Services\TrackingNumberImportRowWriter as Writer;
use App\Support\TrackingCarriers;
use App\Support\TrackingImportFields;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;
use Tests\TestCase;

/**
 * The BigCommerce-style tracking-number import wizard (Orders > Tracking
 * numbers), with the behaviour seen on a BigCommerce store: a shipment of
 * everything left for each order whatever the status chosen, duplicates,
 * override, carrier codes and BigCommerce's messages.
 */
class TrackingNumberImportWizardTest extends TestCase
{
    private const STORE_ID = 12;
    private const STORE_HASH = 'store-tttttttttttt';

    private string $dir;
    private array $importsBefore = [];
    private $notifier;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.connections.central' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.connections.tenant' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'excel.transactions.handler' => 'null',
        ]);
        DB::purge('central');
        DB::purge('tenant');
        $this->createSchema();
        Mail::fake();
        $this->notifier = \Mockery::spy(OrderStatusNotificationService::class);
        $this->app->instance(OrderStatusNotificationService::class, $this->notifier);
        $this->bind(Request::create('/'));

        $this->dir = sys_get_temp_dir() . '/tracking-import-wizard-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        $this->importsBefore = glob(storage_path('app/imports/*')) ?: [];
    }

    protected function tearDown(): void
    {
        foreach (array_diff(glob(storage_path('app/imports/*')) ?: [], $this->importsBefore) as $file) {
            @unlink($file);
        }
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir);
        Cache::forget(StoreImportLock::key(OrderTrackingMappedImport::LOCK_KIND, self::STORE_HASH));
        DB::purge('tenant');
        DB::purge('central');
        parent::tearDown();
    }

    // ------------------------------------------------------- fields, carriers

    public function test_headings_link_themselves_as_in_bigcommerce(): void
    {
        $this->assertSame(
            ['orderNumber' => 0, 'trackingNumber' => 1, 'trackingCarrier' => 2],
            TrackingImportFields::autoMap(['order_number', 'tracking_number', 'tracking_carrier'])
        );
        // "Order ID" and "Shipping Provider" stay on "Ignore", as BigCommerce.
        $this->assertSame(
            ['orderNumber' => null, 'trackingNumber' => 1, 'trackingCarrier' => null],
            TrackingImportFields::autoMap(['Order ID', 'Tracking Number', 'Shipping Provider'])
        );
        $this->assertSame(['value' => null, 'label' => '-- Do not update --'], TrackingImportFields::statusOptions()[0]);
        $this->assertCount(15, TrackingImportFields::statusOptions());
    }

    public function test_bigcommerce_carrier_codes(): void
    {
        $this->assertGreaterThan(850, count(TrackingCarriers::all()));
        $this->assertSame('ups', TrackingCarriers::normalize(' UPS '));
        foreach (['usps', 'fedex', 'dhl', 'australia-post', 'canada-post', 'new-zealand-post'] as $code) {
            $this->assertSame($code, TrackingCarriers::normalize($code));
        }
        $this->assertSame('', TrackingCarriers::normalize(''));
        $this->assertNull(TrackingCarriers::normalize('notacarrier'));
        $this->assertSame('UPS', TrackingCarriers::name('ups'));
    }

    // ------------------------------------------------------------- import

    public function test_the_bigcommerce_cycle(): void
    {
        $this->order(1, '228', 'Awaiting Payment', [1 => 1]);
        $this->order(2, '223', 'Partially Shipped', [1 => 2, 2 => 12]);
        $this->shipment(2, [1 => 2], 'OLD223');
        $this->order(3, '222', 'Shipped', [1 => 1]);
        $this->shipment(3, [1 => 1], 'OLD222');
        $this->order(4, '227', 'Awaiting Payment', [1 => 1]);
        $this->order(5, '225', 'Awaiting Payment', [2 => 3]);

        $key = $this->import([
            ['Order ID', 'Tracking Number', 'Shipping Provider', 'Comments'],
            ['228', 'TEST228', 'ups', 'first test'],
            ['223', 'TEST223', 'usps', 'partial order'],
            ['222', 'TEST222', 'fedex', 'already shipped'],
            ['99999', 'TESTNOORDER', 'ups', 'missing order'],
            ['227', '', 'ups', 'empty tracking'],
            ['227', 'TEST227', 'notacarrier', 'bad carrier'],
            ['#225', 'TEST225', 'UPS', 'hash'],
        ], ['statusToSet' => 'Shipped']);

        $progress = Cache::get($key);
        $this->assertSame('completed_with_errors', $progress['status']);
        $this->assertSame(
            ['imported' => 3, 'updated' => 3, 'duplicates' => 1, 'failures' => 3, 'warnings' => 0],
            array_intersect_key($progress, array_flip(['imported', 'updated', 'duplicates', 'failures', 'warnings']))
        );

        // 228: a shipment of everything, Shipped, tracking on the order.
        $shipment = $this->db()->table('shipments')->where('order_id', 1)->first();
        $this->assertSame(['TEST228', 'ups', 'UPS'], [$shipment->tracking_number, $shipment->tracking_carrie, $shipment->shipped_by]);
        $this->assertSame([1 => 1], $this->shipped($shipment->id));
        $order = $this->db()->table('orders')->find(1);
        $this->assertSame(['Shipped', 'TEST228', 'ups', 'UPS'], [$order->status, $order->tracking_number, $order->tracking_carrier_code, $order->tracking_carrier_name]);
        $this->assertNotNull($order->shipped_at);

        // 223: a second shipment of what was left (12 x product 2).
        $new = $this->db()->table('shipments')->where('order_id', 2)->orderByDesc('id')->first();
        $this->assertSame('TEST223', $new->tracking_number);
        $this->assertSame([2 => 12], $this->shipped($new->id));
        $this->assertSame('Shipped', $this->db()->table('orders')->find(2)->status);

        // 222: nothing changed (duplicate); 227: not shipped; #225 found.
        $this->assertSame('OLD222', $this->db()->table('shipments')->where('order_id', 3)->value('tracking_number'));
        $this->assertSame(0, $this->db()->table('shipments')->where('order_id', 4)->count());
        $this->assertSame('Awaiting Payment', $this->db()->table('orders')->find(4)->status);
        $this->assertSame('TEST225', $this->db()->table('shipments')->where('order_id', 5)->value('tracking_number'));

        // Timeline and the status email of a store without notification settings.
        $titles = $this->db()->table('order_timelines')->where('order_id', 1)->orderBy('id')->pluck('title')->all();
        $this->assertSame(['Shipment created', 'Order status changed'], $titles);
        $this->notifier->shouldHaveReceived('sendLegacyStatusEmail')->times(3);
        Mail::assertNothingSent();

        // "More Information" popups, BigCommerce's lines and texts.
        $duplicates = $this->report($key, 'duplicates');
        $this->assertSame('Duplicate Records', $duplicates['title']);
        $this->assertSame([['line' => 3, 'text' => '222 TEST222']], array_map(fn ($r) => ['line' => $r['line'], 'text' => $r['text']], $duplicates['records']));

        $failures = $this->report($key, 'failures');
        $this->assertSame('The following lines were not imported because they contain invalid or missing data.', $failures['description']);
        $this->assertSame([
            [4, '99999,TESTNOORDER,ups,missing order', Writer::INVALID_ORDER],
            [5, '227,,ups,empty tracking', Writer::MISSING_TRACKING],
            [6, '227,TEST227,notacarrier,bad carrier', Writer::INVALID_CARRIER],
        ], array_map(fn ($r) => [$r['line'], $r['text'], $r['reason']], $failures['records']));
        $this->assertSame([], $this->report($key, 'warnings')['records']);
    }

    public function test_do_not_update_still_ships_and_sends_nothing(): void
    {
        $this->order(1, '227', 'Awaiting Payment', [1 => 1, 2 => 2]);

        $progress = Cache::get($this->import([['order_number', 'tracking_number', 'tracking_carrier'], ['227', 'T227', '']], ['statusToSet' => null]));

        $this->assertSame([1, 1, 'completed'], [$progress['imported'], $progress['updated'], $progress['status']]);
        $shipment = $this->db()->table('shipments')->where('order_id', 1)->first();
        $this->assertSame([1 => 1, 2 => 2], $this->shipped($shipment->id));
        $this->assertNull($shipment->tracking_carrie);
        $this->assertSame('Awaiting Payment', $this->db()->table('orders')->find(1)->status);
        $this->notifier->shouldNotHaveReceived('sendLegacyStatusEmail');
    }

    public function test_any_chosen_status_is_set(): void
    {
        $this->order(1, '225', 'Awaiting Payment', [1 => 1]);

        $this->import([['order_number', 'tracking_number'], ['225', 'T225']], ['statusToSet' => 'Pending']);

        $this->assertSame('Pending', $this->db()->table('orders')->find(1)->status);
        $this->assertSame(1, $this->db()->table('shipments')->where('order_id', 1)->count());
    }

    public function test_override_replaces_tracking_on_every_shipment_but_not_the_carrier(): void
    {
        $this->order(1, '228', 'Shipped', [1 => 1, 2 => 1]);
        $this->shipment(1, [1 => 1], 'OLD1', 'ups');
        $this->shipment(1, [2 => 1], 'OLD2', 'ups');

        $key = $this->import([['order_number', 'tracking_number', 'tracking_carrier'], ['228', 'NEW', 'usps']], ['overrideExisting' => true]);
        $this->assertSame([Writer::CARRIER_CHANGED], array_column(Cache::get($key . '_errors'), 'error'));
        $this->assertSame(['OLD1', 'OLD2'], $this->db()->table('shipments')->orderBy('id')->pluck('tracking_number')->all());

        $key = $this->import([['order_number', 'tracking_number', 'tracking_carrier'], ['228', 'NEW', 'ups']], ['overrideExisting' => true, 'statusToSet' => 'Completed']);
        $progress = Cache::get($key);
        $this->assertSame([1, 0], [$progress['imported'], $progress['updated']], 'an override creates no shipment');
        $this->assertSame(['NEW', 'NEW'], $this->db()->table('shipments')->orderBy('id')->pluck('tracking_number')->all());
        $this->assertSame(2, $this->db()->table('shipments')->count());
        $this->assertSame(['Completed', 'NEW'], [$this->db()->table('orders')->find(1)->status, $this->db()->table('orders')->find(1)->tracking_number]);
        $this->assertSame(2, $this->db()->table('order_timelines')->where('event_type', 'tracking_updated')->count());

        // Without override: a duplicate, nothing changes.
        $key = $this->import([['order_number', 'tracking_number'], ['228', 'OTHER']]);
        $this->assertSame([0, 1], [Cache::get($key)['imported'], Cache::get($key)['duplicates']]);
        $this->assertSame(['NEW', 'NEW'], $this->db()->table('shipments')->orderBy('id')->pluck('tracking_number')->all());
    }

    public function test_orders_that_cannot_be_shipped_fail(): void
    {
        $this->order(1, '300', 'Awaiting Fulfillment', [3 => 1]); // digital only
        $this->order(2, '301', 'Cancelled', [1 => 1]);
        $this->order(3, '302', 'Awaiting Fulfillment', [1 => 1], true); // draft
        $this->order(4, '303', 'Awaiting Fulfillment', [1 => 1, 3 => 1]); // physical + digital: ships

        $key = $this->import([['order_number', 'tracking_number'], ['300', 'A'], ['301', 'B'], ['302', 'C'], ['303', 'D']]);

        $this->assertSame(
            [Writer::INVALID_ORDER, 'Orders with the status "Cancelled" cannot be shipped.', Writer::INVALID_ORDER],
            array_column(Cache::get($key . '_errors'), 'error')
        );
        $this->assertSame([4], $this->db()->table('shipments')->pluck('order_id')->map(fn ($id) => (int) $id)->all());
    }

    public function test_a_file_without_headings_and_another_separator(): void
    {
        $this->order(1, '228', 'Awaiting Payment', [1 => 1]);
        $path = $this->dir . '/semi.csv';
        file_put_contents($path, "228;T-SEMI;usps\n");

        $key = $this->import($path, [
            'hasHeaders' => false, 'fieldSeparator' => ';',
            'fieldMap' => ['orderNumber' => 0, 'trackingNumber' => 1, 'trackingCarrier' => 2],
        ]);

        $this->assertSame(1, Cache::get($key)['imported']);
        $this->assertSame('usps', $this->db()->table('shipments')->value('tracking_carrie'));
    }

    // ------------------------------------------------------ negative rows

    public function test_orders_outside_the_store_deleted_or_empty_are_invalid(): void
    {
        $this->order(1, '400', 'Awaiting Fulfillment', [1 => 1]);
        $this->db()->table('orders')->where('id', 1)->update(['store_id' => 99]); // another store
        $this->order(2, '401', 'Awaiting Fulfillment', [1 => 1]);
        $this->db()->table('orders')->where('id', 2)->update(['deleted_at' => now()]); // deleted
        $this->order(3, '402', 'Awaiting Fulfillment', []); // no products

        $key = $this->import([['order_number', 'tracking_number'], ['400', 'A'], ['401', 'B'], ['402', 'C'], ['abc', 'D'], ['#', 'E'], ['', 'F']]);

        $progress = Cache::get($key);
        $this->assertSame([0, 6], [$progress['imported'], $progress['failures']]);
        $this->assertSame(array_fill(0, 6, Writer::INVALID_ORDER), array_column(Cache::get($key . '_errors'), 'error'));
        $this->assertSame(0, $this->db()->table('shipments')->count());
        $this->assertSame('Awaiting Fulfillment', $this->db()->table('orders')->find(1)->status, 'another store\'s order is untouched');
    }

    public function test_bad_tracking_numbers_and_carriers_fail_only_their_line(): void
    {
        $this->order(1, '500', 'Awaiting Fulfillment', [1 => 1]);
        $this->order(2, '501', 'Awaiting Fulfillment', [1 => 1]);
        $this->order(3, '502', 'Awaiting Fulfillment', [1 => 1]);

        $key = $this->import([
            ['order_number', 'tracking_number', 'tracking_carrier'],
            ['500', '   ', 'ups'],                   // blank after trim
            ['500', str_repeat('X', 256), 'ups'],    // too long
            ['501', 'T501', 'u p s'],                 // not a code
            ['501', 'T501', 'ups-fake'],
            ['502', ' T502 ', 'FedEx'],               // trimmed, any case
        ]);

        $errors = array_column(Cache::get($key . '_errors'), 'error');
        $this->assertSame([
            Writer::MISSING_TRACKING,
            'The tracking number can be at most 255 characters.',
            Writer::INVALID_CARRIER,
            Writer::INVALID_CARRIER,
        ], $errors);
        $shipment = $this->db()->table('shipments')->first();
        $this->assertSame(['3', 'T502', 'fedex'], [(string) $shipment->order_id, $shipment->tracking_number, $shipment->tracking_carrie]);
        $this->assertSame(1, Cache::get($key)['imported']);
    }

    public function test_the_same_order_twice_in_one_file(): void
    {
        $this->order(1, '600', 'Awaiting Fulfillment', [1 => 2]);
        $this->order(2, '601', 'Awaiting Fulfillment', [1 => 1]);

        // Without override: the second line is a duplicate.
        $key = $this->import([['order_number', 'tracking_number'], ['600', 'FIRST'], ['600', 'SECOND']]);
        $this->assertSame([1, 1], [Cache::get($key)['imported'], Cache::get($key)['duplicates']]);
        $this->assertSame(['FIRST'], $this->db()->table('shipments')->where('order_id', 1)->pluck('tracking_number')->all());

        // With override: the second line replaces the first number, still one shipment.
        $key = $this->import([['order_number', 'tracking_number'], ['601', 'FIRST'], ['601', 'SECOND']], ['overrideExisting' => true]);
        $this->assertSame([2, 1], [Cache::get($key)['imported'], Cache::get($key)['updated']]);
        $this->assertSame(['SECOND'], $this->db()->table('shipments')->where('order_id', 2)->pluck('tracking_number')->all());
    }

    public function test_override_on_a_partly_shipped_order_ships_the_rest(): void
    {
        $this->order(1, '700', 'Partially Shipped', [1 => 1, 2 => 1]);
        $this->shipment(1, [1 => 1], 'OLD', 'ups');

        $key = $this->import([['order_number', 'tracking_number', 'tracking_carrier'], ['700', 'NEW', 'usps']], ['overrideExisting' => true]);

        $this->assertSame([1, 1], [Cache::get($key)['imported'], Cache::get($key)['updated']]);
        $this->assertSame(['OLD', 'NEW'], $this->db()->table('shipments')->orderBy('id')->pluck('tracking_number')->all(), 'the earlier shipment keeps its number');
        $this->assertSame([2 => 1], $this->shipped((int) $this->db()->table('shipments')->max('id')));
    }

    public function test_override_sets_a_carrier_on_shipments_without_one(): void
    {
        $this->order(1, '710', 'Shipped', [1 => 1]);
        $this->shipment(1, [1 => 1], 'OLD');

        $this->import([['order_number', 'tracking_number', 'tracking_carrier'], ['710', 'NEW', 'dhl']], ['overrideExisting' => true, 'statusToSet' => null]);

        $shipment = $this->db()->table('shipments')->first();
        $this->assertSame(['NEW', 'dhl'], [$shipment->tracking_number, $shipment->tracking_carrie]);
        $this->assertSame('Shipped', $this->db()->table('orders')->find(1)->status);
    }

    public function test_a_status_the_order_already_has_sends_nothing(): void
    {
        $this->order(1, '800', 'Shipped', [1 => 1]);

        $this->import([['order_number', 'tracking_number'], ['800', 'T800']], ['statusToSet' => 'Shipped']);

        $this->assertSame(1, $this->db()->table('shipments')->count());
        $this->assertSame(0, $this->db()->table('order_timelines')->where('event_type', 'status_changed')->count());
        $this->notifier->shouldNotHaveReceived('sendLegacyStatusEmail');
    }

    public function test_blank_lines_are_skipped_and_spreadsheet_numbers_match(): void
    {
        $this->order(1, '228', 'Awaiting Fulfillment', [1 => 1]);
        $path = $this->dir . '/blank.csv';
        file_put_contents($path, "order_number,tracking_number\n,\n\n228,T228\n");

        $key = $this->import($path, ['fieldMap' => ['orderNumber' => 0, 'trackingNumber' => 1, 'trackingCarrier' => null]]);
        $this->assertSame([1, 0, 0], [Cache::get($key)['imported'], Cache::get($key)['failures'], Cache::get($key)['duplicates']], 'blank lines are not lines');
        $this->assertSame(1, $this->db()->table('shipments')->count());

        // A spreadsheet's number cell (228.0) is order 228.
        $writer = new Writer(self::STORE_ID, ['fieldMap' => ['orderNumber' => 0, 'trackingNumber' => 1, 'trackingCarrier' => null], 'statusToSet' => null, 'overrideExisting' => true]);
        $result = $writer->write([228.0, 'T228-B']);
        $this->assertSame(['imported', Writer::ACTION_TRACKING_OVERRIDDEN], [$result['outcome'], $result['action']]);
        $this->assertSame('228,T228-B', $result['details']['line']);
    }

    public function test_a_retried_line_does_not_ship_twice(): void
    {
        $this->order(1, '900', 'Awaiting Fulfillment', [1 => 1]);
        $writer = new Writer(self::STORE_ID, ['fieldMap' => ['orderNumber' => 0, 'trackingNumber' => 1, 'trackingCarrier' => null], 'statusToSet' => 'Shipped', 'overrideExisting' => false]);

        $this->assertSame('imported', $writer->write(['900', 'T900'])['outcome']);
        $again = $writer->write(['900', 'T900'], true);

        $this->assertSame(['imported', null], [$again['outcome'], $again['action']]);
        $this->assertSame(1, $this->db()->table('shipments')->count());
    }

    // ---------------------------------------------------------- endpoints

    public function test_upload_rejects_bad_files_and_options(): void
    {
        Queue::fake();
        $ok = $this->csv([['order_number', 'tracking_number'], ['1', 'T']]);

        $this->assertArrayHasKey('file', $this->rejected('upload', $this->bind(Request::create('/', 'POST'))));
        $pdf = $this->dir . '/x.pdf';
        file_put_contents($pdf, "%PDF-1.4\n");
        $this->assertArrayHasKey('file', $this->rejected('upload', $this->bind(Request::create('/', 'POST', [], [], ['file' => new UploadedFile($pdf, 'x.pdf', 'application/pdf', null, true)]))));
        $this->assertArrayHasKey('fieldSeparator', $this->rejected('upload', $this->uploadRequest($ok, ['fieldSeparator' => ';;'])));
        $this->assertArrayHasKey('fieldEnclosure', $this->rejected('upload', $this->uploadRequest($ok, ['fieldEnclosure' => "''"])));
        $this->assertArrayHasKey('overrideExisting', $this->rejected('upload', $this->uploadRequest($ok, ['overrideExisting' => 'maybe'])));

        $headingsOnly = $this->rejected('upload', $this->uploadRequest($this->csv([['order_number', 'tracking_number']])));
        $this->assertSame(['The file has no tracking number rows.'], $headingsOnly['file']);

        config(['imports.tracking.maxRows' => 2]);
        $tooMany = $this->rejected('upload', $this->uploadRequest($this->csv([['order_number', 'tracking_number'], ['1', 'A'], ['2', 'B'], ['3', 'C']])));
        $this->assertStringContainsString('Tracking number imports can take at most 2 rows', $tooMany['file'][0]);
        config(['imports.tracking.maxColumns' => 2]);
        $tooWide = $this->rejected('upload', $this->uploadRequest($this->csv([['a', 'b', 'c'], ['1', '2', '3']])));
        $this->assertStringContainsString('at most 2 columns', $tooWide['file'][0]);
    }

    public function test_start_and_report_reject_bad_requests(): void
    {
        Queue::fake();
        $upload = $this->endpoint('upload', $this->uploadRequest($this->csv([['order_number', 'tracking_number'], ['1', 'T']])))->getData(true);

        $this->assertArrayHasKey('importId', $this->rejected('start', $this->jsonRequest(['importId' => 'not-a-uuid', 'fieldMap' => $upload['fieldMap']])));
        $this->assertArrayHasKey('fieldMap', $this->rejected('start', $this->jsonRequest(['importId' => $upload['importId']])));
        $this->assertArrayHasKey('fieldMap.nope', $this->rejected('start', $this->jsonRequest(['importId' => $upload['importId'], 'fieldMap' => ['orderNumber' => 0, 'trackingNumber' => 1, 'nope' => 0]])));
        $this->assertArrayHasKey('fieldMap.orderNumber', $this->rejected('start', $this->jsonRequest(['importId' => $upload['importId'], 'fieldMap' => ['orderNumber' => 'abc', 'trackingNumber' => 1]])));
        $this->assertArrayHasKey('fieldMap.trackingNumber', $this->rejected('start', $this->jsonRequest(['importId' => $upload['importId'], 'fieldMap' => ['orderNumber' => 0, 'trackingNumber' => 1.5]])));
        $this->assertSame(404, $this->endpoint('start', $this->jsonRequest(['importId' => (string) Str::uuid(), 'fieldMap' => $upload['fieldMap']]))->getStatusCode());
        $this->assertNull(StoreImportLock::holder(OrderTrackingMappedImport::LOCK_KIND, self::STORE_HASH), 'rejected starts take no lock');

        // Another store's upload is not found.
        $this->bind(Request::create('/'))->attributes->set('resolved_store', (object) ['id' => 77, 'legacy_store_id' => 77, 'store_hash' => self::STORE_HASH]);
        $other = Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode(['importId' => $upload['importId'], 'fieldMap' => $upload['fieldMap']]));
        $other->attributes->set('store_hash', self::STORE_HASH);
        $other->attributes->set('resolved_store', (object) ['id' => 77, 'legacy_store_id' => 77, 'store_hash' => self::STORE_HASH]);
        $this->app->instance('request', $other);
        $this->assertSame(404, $this->app->make(OrderTrackingImportWizardController::class)->start($other)->getStatusCode());
        $this->bind(Request::create('/'));

        $started = $this->endpoint('start', $this->jsonRequest(['importId' => $upload['importId'], 'fieldMap' => $upload['fieldMap']]))->getData(true);
        $controller = $this->app->make(OrderTrackingImportWizardController::class);
        try {
            $controller->report(Request::create('/', 'GET', ['type' => 'everything']), $started['progressKey']);
            $this->fail('An unknown report type was accepted.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('type', $e->errors());
        }
        $this->assertSame(404, $controller->progress('customer_import_progress_s12_' . Str::uuid())->getStatusCode());
        $this->assertSame(404, $controller->progress('tracking_import_progress_s12_../../etc')->getStatusCode());
    }

    public function test_upload_suggests_the_links_and_keeps_bigcommerce_defaults(): void
    {
        Queue::fake();
        $body = $this->endpoint('upload', $this->uploadRequest($this->csv([['Order ID', 'Tracking Number', 'Shipping Provider'], ['1', 'T', 'ups']])))->getData(true);

        $this->assertSame(1, $body['totalRows']);
        $this->assertSame(['orderNumber' => null, 'trackingNumber' => 1, 'trackingCarrier' => null], $body['fieldMap']);
        $this->assertSame(['statusToSet' => 'Shipped', 'overrideExisting' => false], $body['options']);

        $doNotUpdate = $this->endpoint('upload', $this->uploadRequest($this->csv([['a'], ['1']]), ['statusToSet' => '', 'overrideExisting' => 'true']))->getData(true);
        $this->assertSame(['statusToSet' => null, 'overrideExisting' => true], $doNotUpdate['options']);

        $this->assertArrayHasKey('statusToSet', $this->rejected('upload', $this->uploadRequest($this->csv([['a'], ['1']]), ['statusToSet' => 'Lost'])));
    }

    public function test_start_needs_the_bigcommerce_links_queues_once_and_reports(): void
    {
        Queue::fake();
        $upload = $this->endpoint('upload', $this->uploadRequest($this->csv([['Order ID', 'Tracking Number'], ['1', 'T']])))->getData(true);

        $none = $this->rejected('start', $this->jsonRequest(['importId' => $upload['importId'], 'fieldMap' => $upload['fieldMap']]));
        $this->assertSame(["The 'Order Number' field is not linked. You must link this field to continue."], $none['fieldMap.orderNumber']);
        $noTracking = $this->rejected('start', $this->jsonRequest(['importId' => $upload['importId'], 'fieldMap' => ['orderNumber' => 0, 'trackingNumber' => -1]]));
        $this->assertSame(["The 'Tracking Number' field is not linked. You must link this field to continue."], $noTracking['fieldMap.trackingNumber']);
        $this->assertArrayHasKey('fieldMap.trackingNumber', $this->rejected('start', $this->jsonRequest(['importId' => $upload['importId'], 'fieldMap' => ['orderNumber' => 0, 'trackingNumber' => 7]])));

        // One column for two fields is allowed, as BigCommerce.
        $started = $this->endpoint('start', $this->jsonRequest(['importId' => $upload['importId'], 'fieldMap' => ['orderNumber' => 0, 'trackingNumber' => 0]]));
        $body = $started->getData(true);
        $this->assertSame(200, $started->getStatusCode());
        $this->assertMatchesRegularExpression('/^tracking_import_progress_s12_[0-9a-f-]{36}$/', $body['progressKey']);
        $this->assertSame($body['progressKey'], StoreImportLock::holder(OrderTrackingMappedImport::LOCK_KIND, self::STORE_HASH));
        Queue::assertPushed(\Maatwebsite\Excel\Jobs\QueueImport::class, 1);

        $this->assertSame(404, $this->endpoint('start', $this->jsonRequest(['importId' => $upload['importId'], 'fieldMap' => ['orderNumber' => 0, 'trackingNumber' => 1]]))->getStatusCode());
        $second = $this->endpoint('upload', $this->uploadRequest($this->csv([['order_number', 'tracking_number'], ['1', 'T']])))->getData(true);
        $this->assertSame(409, $this->endpoint('start', $this->jsonRequest(['importId' => $second['importId'], 'fieldMap' => $second['fieldMap']]))->getStatusCode());

        $controller = $this->app->make(OrderTrackingImportWizardController::class);
        $progress = $controller->progress($body['progressKey'])->getData(true);
        $this->assertSame(['queued', false], [$progress['status'], $progress['finished']]);
        $this->assertSame(404, $controller->progress('tracking_import_progress_s99_' . Str::uuid())->getStatusCode());
        $this->assertSame(404, $controller->report(Request::create('/', 'GET', ['type' => 'failures']), 'tracking_import_progress_s99_' . Str::uuid())->getStatusCode());
    }

    public function test_fields_and_template(): void
    {
        $controller = $this->app->make(OrderTrackingImportWizardController::class);
        $fields = $controller->fields()->getData(true);
        $this->assertSame(['orderNumber', 'trackingNumber', 'trackingCarrier'], array_column($fields['fields'], 'key'));
        $this->assertSame('Shipped', $fields['options']['statusToSet']);
        $this->assertContains('canada-post', array_column($fields['carriers'], 'code'));

        $template = $controller->template();
        $this->assertStringStartsWith("order_number,tracking_number,tracking_carrier\n", $template->getContent());
    }

    // ------------------------------------------------------------ helpers

    /** Runs the import synchronously (sync queue: the real chunk jobs). */
    private function import(array|string $rows, array $options = []): string
    {
        $path = is_string($rows) ? $rows : $this->csv($rows);
        $headings = is_string($rows) ? [] : $rows[0];
        $options += [
            'fieldMap' => TrackingImportFields::autoMap($headings),
            'hasHeaders' => true,
            'fieldSeparator' => ',',
            'fieldEnclosure' => '"',
            'statusToSet' => 'Shipped',
            'overrideExisting' => false,
        ];
        if (!is_string($rows) && ($options['fieldMap']['orderNumber'] ?? null) === null) {
            $options['fieldMap'] = ['orderNumber' => 0, 'trackingNumber' => 1, 'trackingCarrier' => count($headings) > 2 ? 2 : null];
        }

        $key = 'tracking_import_progress_s' . self::STORE_ID . '_' . Str::uuid();
        Cache::put($key . '_total', count(file($path)) - ($options['hasHeaders'] ? 1 : 0), 600);
        Cache::put($key . '_meta', ['hasHeaders' => $options['hasHeaders']], 600);

        config(['queue.default' => 'sync']);
        $this->app->forgetInstance('queue');
        \Illuminate\Support\Facades\Facade::clearResolvedInstance('queue');
        // No store hash: the in-memory tenant is already connected.
        Excel::import(new OrderTrackingMappedImport(self::STORE_ID, $key, null, $options), $path, null, \Maatwebsite\Excel\Excel::CSV);

        return $key;
    }

    private function report(string $key, string $type): array
    {
        return $this->app->make(OrderTrackingImportWizardController::class)
            ->report(Request::create('/', 'GET', ['type' => $type]), $key)->getData(true);
    }

    private function order(int $id, string $number, string $status, array $items, bool $draft = false): void
    {
        $db = $this->db();
        $db->table('billing_information')->insert(['id' => $id, 'store_id' => self::STORE_ID, 'first_name' => 'Buyer', 'last_name' => (string) $id, 'email' => "b{$id}@example.test", 'shipping_method' => 'Free Shipping']);
        $db->table('orders')->insert([
            'id' => $id, 'store_id' => self::STORE_ID, 'status' => $status, 'is_draft' => $draft, 'order_number' => $number,
            'billing_information_id' => $id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ($items as $productId => $quantity) {
            if (!$db->table('products')->where('id', $productId)->exists()) {
                $db->table('products')->insert(['id' => $productId, 'store_id' => self::STORE_ID, 'name' => 'Product ' . $productId, 'product_type' => $productId === 3 ? 'digital' : 'physical']);
            }
            $db->table('order_items')->insert(['store_id' => self::STORE_ID, 'order_id' => $id, 'product_id' => $productId, 'quantity' => $quantity, 'price' => 10]);
        }
    }

    private function shipment(int $orderId, array $items, string $tracking, ?string $carrier = null): void
    {
        $id = $this->db()->table('shipments')->insertGetId([
            'store_id' => self::STORE_ID, 'order_id' => $orderId, 'date_shipped' => '2026-12-01',
            'tracking_number' => $tracking, 'tracking_carrie' => $carrier,
        ]);
        foreach ($items as $productId => $quantity) {
            $this->db()->table('shipment_items')->insert(['shipment_id' => $id, 'store_id' => self::STORE_ID, 'order_id' => $orderId, 'product_id' => $productId, 'quantity' => $quantity]);
        }
    }

    /** @return array<int, int> product id => quantity */
    private function shipped(int $shipmentId): array
    {
        return $this->db()->table('shipment_items')->where('shipment_id', $shipmentId)->orderBy('product_id')
            ->pluck('quantity', 'product_id')->mapWithKeys(fn ($q, $p) => [(int) $p => (int) $q])->all();
    }

    private function db()
    {
        return DB::connection('tenant');
    }

    private function csv(array $rows): string
    {
        $path = $this->dir . '/' . bin2hex(random_bytes(4)) . '.csv';
        $handle = fopen($path, 'w');
        foreach ($rows as $row) {
            fputcsv($handle, $row);
        }
        fclose($handle);

        return $path;
    }

    private function uploadRequest(string $path, array $fields = []): Request
    {
        return $this->bind(Request::create('/api/dashboard/orders-tracking/tracking/import/upload', 'POST', $fields, [], [
            'file' => new UploadedFile($path, 'tracking.csv', 'text/csv', null, true),
        ]));
    }

    private function jsonRequest(array $body): Request
    {
        return $this->bind(Request::create('/api/dashboard/orders-tracking/tracking/import/start', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($body)));
    }

    private function bind(Request $request): Request
    {
        $request->attributes->set('store_hash', self::STORE_HASH);
        $request->attributes->set('resolved_store', (object) ['id' => self::STORE_ID, 'legacy_store_id' => self::STORE_ID, 'store_hash' => self::STORE_HASH]);
        $this->app->instance('request', $request);

        return $request;
    }

    private function endpoint(string $method, Request $request)
    {
        return $this->app->make(OrderTrackingImportWizardController::class)->{$method}($request);
    }

    private function rejected(string $method, Request $request): array
    {
        try {
            $this->endpoint($method, $request);
        } catch (ValidationException $e) {
            return $e->errors();
        }
        $this->fail('The request was not rejected.');
    }

    private function createSchema(): void
    {
        $schema = Schema::connection('tenant');
        $table = function (string $name, array $columns, bool $softDeletes = false) use ($schema) {
            $schema->create($name, function (Blueprint $t) use ($columns, $softDeletes) {
                $t->id();
                foreach ($columns as $column) {
                    $t->string($column)->nullable();
                }
                $t->timestamps();
                if ($softDeletes) {
                    $t->softDeletes();
                }
            });
        };
        $table('orders', ['store_id', 'customer_id', 'user_id', 'status', 'order_number', 'billing_information_id', 'tracking_number',
            'tracking_carrier_code', 'tracking_carrier_name', 'currency_code', 'channel', 'shipped_at', 'total_amount'], true);
        $schema->table('orders', fn (Blueprint $t) => $t->boolean('is_draft')->default(false));
        $table('order_items', ['store_id', 'order_id', 'product_id', 'quantity', 'price']);
        $table('products', ['store_id', 'name', 'sku', 'product_type'], true);
        $table('customers', ['store_id', 'first_name', 'last_name', 'email'], true);
        $table('billing_information', ['store_id', 'first_name', 'last_name', 'company_name', 'email', 'phone', 'shipping_method', 'shipping_data']);
        $table('order_timelines', ['order_id', 'store_id', 'event_type', 'title', 'details', 'icon']);
        $table('shipments', ['order_id', 'store_id', 'shipped_to', 'date_shipped', 'shipping_method', 'tracking_carrie', 'shipped_by', 'packing_slip_note', 'tracking_number']);
        (require base_path('database/migrations/tenant/2026_12_19_000001_create_shipment_items_table.php'))->up();
    }
}
