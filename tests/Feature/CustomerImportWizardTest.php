<?php

namespace Tests\Feature;

use App\Exports\CustomerExport;
use App\Http\Controllers\api\Admin\CustomerImportController;
use App\Imports\CustomerMappedImport;
use App\Services\CustomerImportRowWriter;
use App\Services\StoreImportLock;
use App\Support\CustomerImportFields;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;
use Tests\TestCase;

/**
 * The BigCommerce-style customer import wizard (Customers > Import):
 * upload + import details, field map, and the mapped import itself
 * (match by email or Customer ID, override existing, addresses, logins),
 * against an in-memory tenant database.
 */
class CustomerImportWizardTest extends TestCase
{
    private const STORE_ID = 11;
    private const STORE_HASH = 'store-cccccccccccc';

    private string $dir;
    private array $importsBefore = [];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.connections.tenant' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'excel.transactions.handler' => 'null',
        ]);
        DB::purge('tenant');
        $this->createTenantTables();

        $this->dir = sys_get_temp_dir() . '/customer-import-wizard-' . bin2hex(random_bytes(4));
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
        Cache::forget(StoreImportLock::key(CustomerMappedImport::LOCK_KIND, self::STORE_HASH));
        parent::tearDown();
    }

    // ------------------------------------------------------------ mapping

    public function test_bigcommerce_headings_map_themselves(): void
    {
        $map = CustomerImportFields::autoMap([
            'Email Address', 'First Name', 'Last Name', 'Company', 'Phone', 'Store Credit',
            'Customer Group', 'Customer Password', 'Address Line 1', 'City/Suburb', 'Zip/Postcode', 'Country', 'Customer ID',
        ]);

        $this->assertSame(0, $map['email']);
        $this->assertSame(1, $map['firstName']);
        $this->assertSame(2, $map['lastName']);
        $this->assertSame(5, $map['storeCredit']);
        $this->assertSame(7, $map['password']);
        $this->assertSame(8, $map['addressLine1']);
        $this->assertSame(9, $map['addressCity']);
        $this->assertSame(11, $map['addressCountry']);
        $this->assertNull($map['customerId'], 'Customer ID is matched only with the Bulk Edit template.');
    }

    public function test_our_export_maps_back_with_the_bulk_edit_option(): void
    {
        $headings = (new CustomerExport())->headings();
        $map = CustomerImportFields::autoMap($headings, true);

        $this->assertSame(array_search('Customer ID', $headings, true), $map['customerId']);
        $this->assertSame(array_search('Email', $headings, true), $map['email']);
        $this->assertSame(array_search('Addresses', $headings, true), $map['addresses']);
        $this->assertSame(array_search('Tax Exempt Category', $headings, true), $map['taxExemptCode']);
        $this->assertNull($map['dateJoined'], 'Date Joined is offered but not imported.');
    }

    public function test_the_bulk_edit_addresses_cell_is_parsed_with_commas_in_values(): void
    {
        $addresses = CustomerImportRowWriter::parseAddresses(
            'Address First Name: Jo, Address Last Name: Lee, Address Company: , Address Line 1: 12, Main St, Address Line 2: , '
            . 'City/Suburb: Austin, State Abbreviation: TX, Zip/Postcode: 73301, Country: United States, Address Phone: 555'
            . '|Address Line 1: 9 Side Rd, City/Suburb: Dallas, Country: United States'
        );

        $this->assertCount(2, $addresses);
        $this->assertSame('12, Main St', $addresses[0]['line1']);
        $this->assertSame('TX', $addresses[0]['state']);
        $this->assertArrayNotHasKey('company', $addresses[0]);
        $this->assertSame('Dallas', $addresses[1]['city']);
    }

    // ------------------------------------------------------------- import

    public function test_new_customers_are_created_with_address_and_login(): void
    {
        $key = $this->import([
            ['Email Address', 'First Name', 'Last Name', 'Store Credit', 'Customer Password', 'Receive Review/Abandoned Cart Emails?', 'Address Line 1', 'City/Suburb', 'Country'],
            ['Ann@Example.com', 'Ann', 'Smith', '$1,250.50', 'secret123', 'N', '1 High St', 'Leeds', 'United Kingdom'],
            ['bob@example.com', 'Bob', '', '', '', '', '', '', ''],
        ]);

        $progress = $this->progress($key);
        $this->assertSame('completed', $progress['status']);
        $this->assertSame([2, 2, 0], [$progress['imported'], $progress['created'], $progress['updated']]);

        $ann = $this->customer('ann@example.com');
        $this->assertSame('Ann@Example.com', $ann->email, 'Stored as written.');
        $this->assertSame(['Ann', 'Smith'], [$ann->first_name, $ann->last_name]);
        $this->assertEquals(1250.50, $ann->store_credit);
        $this->assertSame(0, (int) $ann->receive_review_emails);
        $this->assertSame('1 High St', $ann->address);

        $address = DB::connection('tenant')->table('customer_addresses')->where('customer_id', $ann->id)->first();
        $this->assertSame(['1 High St', 'Leeds', 'United Kingdom', 1], [$address->address_line_1, $address->city, $address->country, (int) $address->is_default]);
        $this->assertSame(self::STORE_ID, (int) $address->store_id);

        $login = DB::connection('tenant')->table('users')->where('customer_id', $ann->id)->first();
        $this->assertSame(self::STORE_ID, (int) $login->store_id);
        $this->assertTrue(Hash::check('secret123', $login->password));

        // No password: no login, as POST /customers.
        $bob = $this->customer('bob@example.com');
        $this->assertSame(0, DB::connection('tenant')->table('users')->where('customer_id', $bob->id)->count());
    }

    public function test_without_override_existing_customers_are_skipped_by_email(): void
    {
        $id = $this->existing('ann@example.com', ['first_name' => 'Old']);
        // Another store's customer with the same email does not match.
        DB::connection('tenant')->table('customers')->insert(['store_id' => 99, 'email' => 'cat@example.com', 'first_name' => 'Other']);

        $key = $this->import([
            ['Email Address', 'First Name'],
            ['ANN@example.com', 'New'],
            ['cat@example.com', 'Cat'],
        ]);

        $progress = $this->progress($key);
        $this->assertSame('completed_with_errors', $progress['status']);
        $this->assertSame([1, 1, 1], [$progress['imported'], $progress['created'], $progress['skipped']]);
        $this->assertStringContainsString('Override existing records', $progress['errors'][0]['error']);
        $this->assertSame('Old', DB::connection('tenant')->table('customers')->find($id)->first_name);
        $this->assertSame('Cat', $this->customer('cat@example.com')->first_name);
    }

    public function test_override_updates_only_mapped_non_blank_values_and_adds_new_addresses_once(): void
    {
        $id = $this->existing('ann@example.com', ['first_name' => 'Ann', 'last_name' => 'Keep', 'phone' => '111', 'store_credit' => 5]);
        DB::connection('tenant')->table('customer_addresses')->insert([
            'store_id' => self::STORE_ID, 'customer_id' => $id, 'first_name' => 'Ann', 'last_name' => 'Keep',
            'address_line_1' => '1 High St', 'city' => 'Leeds', 'country' => 'UK', 'is_default' => 1, 'type' => 'shipping',
        ]);

        $key = $this->import([
            ['Email Address', 'Last Name', 'Phone', 'Store Credit', 'Address Line 1', 'City/Suburb', 'Country'],
            ['ann@example.com', '', '222', '7', '1 high st', 'LEEDS', 'uk'],
            ['ann@example.com', '', '', '', '2 Low Rd', 'York', 'UK'],
        ], ['overwriteExisting' => true]);

        $progress = $this->progress($key);
        $this->assertSame([2, 0, 2], [$progress['imported'], $progress['created'], $progress['updated']]);
        $ann = DB::connection('tenant')->table('customers')->find($id);
        $this->assertSame(['Ann', 'Keep', '222'], [$ann->first_name, $ann->last_name, $ann->phone]);
        $this->assertEquals(7, $ann->store_credit);

        $lines = DB::connection('tenant')->table('customer_addresses')->where('customer_id', $id)->orderBy('id')->pluck('address_line_1')->all();
        $this->assertSame(['1 High St', '2 Low Rd'], $lines, 'An equal address is not added twice; none is deleted.');
        $this->assertSame(1, DB::connection('tenant')->table('customer_addresses')->where('customer_id', $id)->where('is_default', 1)->count());
    }

    public function test_bulk_edit_matches_by_customer_id_and_moves_the_login_email(): void
    {
        $id = $this->existing('old@example.com', ['first_name' => 'Ann']);
        DB::connection('tenant')->table('users')->insert([
            'store_id' => self::STORE_ID, 'customer_id' => $id, 'name' => 'Ann', 'email' => 'old@example.com', 'password' => Hash::make('x1234567'),
        ]);
        $this->existing('taken@example.com');

        $headings = ['Customer ID', 'Email', 'First Name'];
        $key = $this->import([
            $headings,
            [(string) $id, 'new@example.com', 'Annie'],
            ['999999', 'nobody@example.com', 'Nobody'],
            [(string) $id, 'taken@example.com', 'Ann'],
        ], ['overwriteExisting' => true, 'bulkEditTemplate' => true, 'fieldMap' => CustomerImportFields::autoMap($headings, true)]);

        $progress = $this->progress($key);
        $this->assertSame([1, 1, 2], [$progress['imported'], $progress['updated'], $progress['failed']]);
        $this->assertSame(['new@example.com', 'Annie'], [
            DB::connection('tenant')->table('customers')->find($id)->email,
            DB::connection('tenant')->table('customers')->find($id)->first_name,
        ]);
        $this->assertSame('new@example.com', DB::connection('tenant')->table('users')->where('customer_id', $id)->value('email'));
        $errors = array_column($progress['errors'], 'error');
        $this->assertContains('No customer with ID 999999 in this store.', $errors);
        $this->assertContains('Another customer of this store already uses taken@example.com.', $errors);
    }

    public function test_invalid_values_fail_only_their_row(): void
    {
        $key = $this->import([
            ['Email Address', 'Store Credit', 'Receive Review/Abandoned Cart Emails?', 'Customer Password'],
            ['not-an-email', '', '', ''],
            ['a@example.com', 'abc', '', ''],
            ['b@example.com', '', 'maybe', ''],
            ['c@example.com', '', '', 'short'],
            ['', '', '', ''],
            ['d@example.com', '-', 'yes', ''],
            ['e@example.com', '3', 'Y', ''],
        ]);

        $progress = $this->progress($key);
        $this->assertSame(1, $progress['imported']);
        $this->assertSame(5, $progress['failed']);
        $this->assertSame('completed_with_errors', $progress['status']);
        $this->assertNotNull($this->customer('e@example.com'));
        $this->assertNull($this->customer('a@example.com'));
    }

    public function test_a_file_without_headings_and_another_separator(): void
    {
        $path = $this->dir . '/plain.csv';
        file_put_contents($path, "x@example.com;Xena\ny@example.com;Yuri\n");

        $key = $this->import($path, [
            'hasHeaders' => false, 'fieldSeparator' => ';',
            'fieldMap' => ['email' => 0, 'firstName' => 1] + array_fill_keys(CustomerImportFields::keys(), null),
        ]);

        $this->assertSame(2, $this->progress($key)['created']);
        $this->assertSame('Yuri', $this->customer('y@example.com')->first_name);
    }

    // -------------------------------------------------------- the endpoints

    public function test_upload_returns_columns_and_a_suggested_map(): void
    {
        Queue::fake();
        $response = $this->endpoint('upload', $this->uploadRequest($this->csv([
            ['Email Address', 'First Name', 'Unknown'],
            ['a@example.com', 'Ann', 'x'],
        ]), ['overwriteExisting' => 'true']));

        $body = $response->getData(true);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(1, $body['totalRows']);
        $this->assertSame(['index' => 0, 'header' => 'Email Address', 'sample' => 'a@example.com'], $body['columns'][0]);
        $this->assertSame(0, $body['fieldMap']['email']);
        $this->assertSame(1, $body['fieldMap']['firstName']);
        $this->assertNotContains(2, $body['fieldMap']);
        $this->assertTrue($body['options']['overwriteExisting']);
        $this->assertFalse($body['options']['bulkEditTemplate']);
    }

    public function test_start_requires_email_queues_once_and_holds_the_store_lock(): void
    {
        Queue::fake();
        $upload = $this->endpoint('upload', $this->uploadRequest($this->csv([['Email Address', 'Customer ID'], ['a@example.com', '1']])))->getData(true);

        $missing = $this->rejected('start', $this->jsonRequest(['importId' => $upload['importId'], 'fieldMap' => ['customerId' => 1]]));
        $this->assertStringContainsString('Match "Email Address"', $missing['fieldMap'][0]);
        $outside = $this->rejected('start', $this->jsonRequest(['importId' => $upload['importId'], 'fieldMap' => ['email' => 5]]));
        $this->assertArrayHasKey('fieldMap.email', $outside);
        $unknown = $this->rejected('start', $this->jsonRequest(['importId' => $upload['importId'], 'fieldMap' => ['email' => 0, 'nope' => 1]]));
        $this->assertArrayHasKey('fieldMap.nope', $unknown);

        $started = $this->endpoint('start', $this->jsonRequest(['importId' => $upload['importId'], 'fieldMap' => $upload['fieldMap']]));
        $body = $started->getData(true);
        $this->assertSame(200, $started->getStatusCode());
        $this->assertSame(['progressKey', 'totalRows', 'status'], array_keys($body));
        $this->assertMatchesRegularExpression('/^customer_import_progress_s11_[0-9a-f-]{36}$/', $body['progressKey']);
        $this->assertSame($body['progressKey'], StoreImportLock::holder(CustomerMappedImport::LOCK_KIND, self::STORE_HASH));
        Queue::assertPushed(\Maatwebsite\Excel\Jobs\QueueImport::class, 1);

        // The upload is used up; a second import waits for the running one.
        $this->assertSame(404, $this->endpoint('start', $this->jsonRequest(['importId' => $upload['importId'], 'fieldMap' => $upload['fieldMap']]))->getStatusCode());
        $second = $this->endpoint('upload', $this->uploadRequest($this->csv([['Email Address'], ['b@example.com']])))->getData(true);
        $this->assertSame(409, $this->endpoint('start', $this->jsonRequest(['importId' => $second['importId'], 'fieldMap' => $second['fieldMap']]))->getStatusCode());

        // Progress and cancel only answer for this store's keys.
        $this->bind(Request::create('/'));
        $progress = $this->app->make(CustomerImportController::class)->progress($body['progressKey'])->getData(true);
        $this->assertSame('queued', $progress['status']);
        $this->assertSame(404, $this->app->make(CustomerImportController::class)->progress('customer_import_progress_s99_' . Str::uuid())->getStatusCode());
        $cancel = $this->endpoint('cancel', $this->jsonRequest(['progressKey' => $body['progressKey']]));
        $this->assertSame(['status' => 'cancelRequested'], $cancel->getData(true));
        $this->assertTrue(Cache::get($body['progressKey'] . '_cancel'));
    }

    public function test_bulk_edit_allows_customer_id_without_email(): void
    {
        Queue::fake();
        $upload = $this->endpoint('upload', $this->uploadRequest($this->csv([['Customer ID', 'First Name'], ['1', 'A']]), ['bulkEditTemplate' => 'true']))->getData(true);
        $this->assertSame(0, $upload['fieldMap']['customerId']);

        $started = $this->endpoint('start', $this->jsonRequest(['importId' => $upload['importId'], 'fieldMap' => $upload['fieldMap']]));
        $this->assertSame(200, $started->getStatusCode());
    }

    // ------------------------------------------------------------ helpers

    /** Runs the mapped import synchronously (sync queue: the real chunk jobs). */
    private function import(array|string $rows, array $options = []): string
    {
        $path = is_string($rows) ? $rows : $this->csv($rows);
        $headings = is_string($rows) ? [] : $rows[0];
        $options += [
            'fieldMap' => CustomerImportFields::autoMap($headings, $options['bulkEditTemplate'] ?? false),
            'hasHeaders' => true,
            'fieldSeparator' => ',',
            'fieldEnclosure' => '"',
            'overwriteExisting' => false,
            'bulkEditTemplate' => false,
        ];

        $key = 'customer_import_progress_s' . self::STORE_ID . '_' . Str::uuid();
        Cache::put($key . '_total', count(file($path)) - ($options['hasHeaders'] ? 1 : 0), 600);

        config(['queue.default' => 'sync']);
        $this->app->forgetInstance('queue');
        \Illuminate\Support\Facades\Facade::clearResolvedInstance('queue');
        // No store hash: the in-memory tenant is already connected.
        Excel::import(new CustomerMappedImport(self::STORE_ID, $key, null, $options), $path, null, \Maatwebsite\Excel\Excel::CSV);

        return $key;
    }

    private function progress(string $key): array
    {
        $progress = Cache::get($key);
        $progress['errors'] = Cache::get($key . '_errors', []);

        return $progress;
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
        return $this->bind(Request::create('/api/dashboard/customers/import/upload', 'POST', $fields, [], [
            'file' => new UploadedFile($path, 'customers.csv', 'text/csv', null, true),
        ]));
    }

    private function jsonRequest(array $body): Request
    {
        return $this->bind(Request::create('/api/dashboard/customers/import/start', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($body)));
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
        return $this->app->make(CustomerImportController::class)->{$method}($request);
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

    private function existing(string $email, array $extra = []): int
    {
        return DB::connection('tenant')->table('customers')->insertGetId($extra + ['store_id' => self::STORE_ID, 'email' => $email]);
    }

    private function customer(string $email): ?object
    {
        return DB::connection('tenant')->table('customers')->where('store_id', self::STORE_ID)
            ->whereRaw('LOWER(email) = ?', [$email])->first();
    }

    private function createTenantTables(): void
    {
        $tenant = Schema::connection('tenant');
        $tenant->create('customers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id');
            foreach (['first_name', 'last_name', 'name', 'company_name', 'email', 'customer_group', 'phone', 'address', 'address_line_2', 'city', 'tax_exempt_code', 'password', 'country', 'state', 'user_type'] as $column) {
                $table->string($column)->nullable();
            }
            $table->string('zip', 20)->nullable();
            $table->decimal('store_credit', 10, 2)->default(0);
            $table->boolean('receive_review_emails')->default(true);
            $table->boolean('force_password_reset')->default(false);
            $table->text('notes')->nullable();
            $table->timestamps();
        });
        $tenant->create('customer_addresses', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->string('first_name');
            $table->string('last_name');
            $table->string('company_name')->nullable();
            $table->string('phone_number')->nullable();
            $table->string('address_line_1');
            $table->string('address_line_2')->nullable();
            $table->string('city');
            $table->string('state')->nullable();
            $table->string('zip')->nullable();
            $table->string('country');
            $table->string('type')->default('Residential');
            $table->boolean('is_default')->default(false);
            $table->timestamps();
        });
        $tenant->create('users', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->unsignedBigInteger('store_id')->nullable();
            $table->string('name');
            $table->string('email');
            $table->tinyInteger('userRole')->default(2);
            $table->string('password');
            $table->timestamps();
            $table->unique(['email', 'store_id']);
        });
    }
}
