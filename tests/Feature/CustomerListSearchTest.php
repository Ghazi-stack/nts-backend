<?php

namespace Tests\Feature;

use App\Http\Controllers\api\Admin\CustomerController;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Dashboard > Customers list (CustomerController::index): every search,
 * filter and sort, on sqlite in-memory (CONCAT added as MySQL has it).
 *
 * Customers (store 10):
 *  1 Ali Khan     Retail     Pakistan/Punjab  credit 50   joined today        orders #100 (Pending), #105 (Completed)
 *  2 Sara Ahmed   Wholesale  United States/Texas credit 200 joined yesterday  order  #200 (Pending)
 *  3 Bilal Zafar  Retail     Pakistan/Sindh   credit 0    joined 20 days ago  draft  #300 only
 *  6 Zara Old     VIP        United Kingdom   credit 10   joined 60 days ago  no orders
 *  4 guest (never listed), 5 another store (never listed)
 */
class CustomerListSearchTest extends TestCase
{
    private const STORE_ID = 10;

    protected function setUp(): void
    {
        parent::setUp();

        // 2026-12-11 15:00 UTC: "today" / "yesterday" never cross midnight.
        Carbon::setTestNow(Carbon::parse('2026-12-11 15:00:00', 'UTC'));

        config([
            'database.connections.central' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.connections.tenant'  => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        ]);
        DB::purge('central');
        DB::purge('tenant');

        // MySQL's CONCAT (the name search uses it); sqlite 3.39 has none.
        DB::connection('tenant')->getPdo()->sqliteCreateFunction('CONCAT', fn (...$parts) => implode('', $parts));

        $s = Schema::connection('tenant');
        $s->create('customers', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('store_id');
            foreach (['first_name', 'last_name', 'email', 'phone', 'company_name', 'address', 'address_line_2', 'city', 'state', 'zip', 'country', 'customer_group', 'user_type'] as $c) {
                $t->string($c)->nullable();
            }
            $t->decimal('store_credit', 12, 2)->default(0);
            $t->boolean('receive_review_emails')->default(false);
            $t->timestamps();
            $t->softDeletes();
        });
        $s->create('orders', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('store_id');
            $t->unsignedBigInteger('customer_id')->nullable();
            $t->unsignedBigInteger('order_number')->nullable();
            $t->boolean('is_draft')->default(false);
            $t->string('status')->nullable();
            $t->unsignedBigInteger('billing_information_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        foreach (['customer_addresses' => 'customer_id', 'billing_information' => 'customer_id', 'order_items' => 'order_id',
                  'order_notes' => 'order_id', 'payments' => 'order_id', 'shipments' => 'order_id'] as $table => $fk) {
            $s->create($table, function (Blueprint $t) use ($fk) {
                $t->id();
                $t->unsignedBigInteger($fk)->nullable();
                $t->timestamps();
            });
        }

        $now = Carbon::now();
        $customers = [
            [1, self::STORE_ID, 'Ali', 'Khan', 'ali@example.com', '0300111', 'Acme', 'Pakistan', 'Punjab', 'Retail', 50, null, $now->copy()->subMinutes(30)],
            [2, self::STORE_ID, 'Sara', 'Ahmed', 'sara@test.com', '0311222', 'Beta', 'United States', 'Texas', 'Wholesale', 200, 'registered', $now->copy()->subDay()->setTime(10, 0)],
            [3, self::STORE_ID, 'Bilal', 'Zafar', 'bilal@example.com', '0322333', 'Gamma', 'Pakistan', 'Sindh', 'Retail', 0, null, $now->copy()->subDays(20)],
            [4, self::STORE_ID, 'Guest', 'Buyer', 'guest@example.com', '0300999', 'Acme', 'Pakistan', 'Punjab', 'Retail', 0, 'guest', $now->copy()->subMinutes(5)],
            [5, 99, 'Ali', 'Other', 'ali@other.com', '0300111', 'Acme', 'Pakistan', 'Punjab', 'Retail', 50, null, $now->copy()->subMinutes(5)],
            [6, self::STORE_ID, 'Zara', 'Old', 'zara@old.co.uk', '0444555', 'Delta', 'United Kingdom', 'London', 'VIP', 10, null, $now->copy()->subDays(60)],
        ];
        foreach ($customers as [$id, $store, $first, $last, $email, $phone, $company, $country, $state, $group, $credit, $type, $created]) {
            DB::connection('tenant')->table('customers')->insert([
                'id' => $id, 'store_id' => $store, 'first_name' => $first, 'last_name' => $last, 'email' => $email,
                'phone' => $phone, 'company_name' => $company, 'country' => $country, 'state' => $state,
                'customer_group' => $group, 'store_credit' => $credit, 'user_type' => $type,
                'created_at' => $created, 'updated_at' => $created,
            ]);
        }

        foreach ([[1, 100, 0, 'Pending'], [1, 105, 0, 'Completed'], [2, 200, 0, 'Pending'], [3, 300, 1, 'Draft']] as [$customerId, $number, $draft, $status]) {
            DB::connection('tenant')->table('orders')->insert([
                'store_id' => self::STORE_ID, 'customer_id' => $customerId, 'order_number' => $number,
                'is_draft' => $draft, 'status' => $status, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        request()->attributes->set('resolved_store', (object) ['id' => 1, 'legacy_store_id' => self::STORE_ID]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function list(array $query = []): array
    {
        $response = app(CustomerController::class)->index(Request::create('/', 'GET', $query));
        $data = $response->getData(true);
        $this->assertSame(200, $response->getStatusCode(), json_encode($data));

        return $data;
    }

    private function ids(array $query = []): array
    {
        return array_column($this->list($query)['data'], 'id');
    }

    public function test_without_filters_lists_the_stores_customers_but_never_guests_or_other_stores(): void
    {
        $this->assertSame([6, 3, 2, 1], $this->ids());
    }

    public function test_search_by_full_name_first_name_last_name(): void
    {
        $this->assertSame([1], $this->ids(['search' => 'Ali Khan']));
        $this->assertSame([2], $this->ids(['search' => 'ahmed']));
        $this->assertSame([1], $this->ids(['search' => 'ali']));
        // Part of a word, any field: Ali, Bilal (name) and Sara (Wholesale group).
        $this->assertSame([3, 2, 1], $this->ids(['search' => 'al']));
        // Lower case finds capitalised names.
        $this->assertSame([6], $this->ids(['search' => 'zara old']));
    }

    public function test_search_by_email_phone_group_and_company(): void
    {
        $this->assertSame([2], $this->ids(['search' => 'sara@test']));
        $this->assertSame([3], $this->ids(['search' => '0322']));
        $this->assertSame([2], $this->ids(['search' => 'Wholesale']));
        $this->assertSame([3], $this->ids(['search' => 'Gamma']));
    }

    public function test_search_keywords_is_the_same_as_search(): void
    {
        $this->assertSame([2], $this->ids(['searchKeywords' => 'sara']));
        // searchKeywords wins when both are sent.
        $this->assertSame([2], $this->ids(['searchKeywords' => 'sara', 'search' => 'bilal']));
    }

    public function test_search_never_returns_guests_or_another_stores_customers(): void
    {
        $this->assertSame([], $this->ids(['search' => 'guest']));
        $this->assertSame([], $this->ids(['search' => 'ali@other.com']));
        // Acme: Ali (store 10) only; the guest and store 99 also have Acme.
        $this->assertSame([1], $this->ids(['search' => 'Acme']));
    }

    public function test_search_with_no_match_is_empty(): void
    {
        $data = $this->list(['search' => 'nobody-here']);
        $this->assertSame([], $data['data']);
        $this->assertSame(0, $data['pagination']['total']);
    }

    public function test_starts_with_phone_country_and_state_filters(): void
    {
        $this->assertSame([2], $this->ids(['startsWith' => 'S']));
        $this->assertSame([1], $this->ids(['phone' => '0300']));
        $this->assertSame([3, 1], $this->ids(['country' => 'Pakistan']));
        $this->assertSame([3], $this->ids(['stateProvince' => 'Sindh']));
    }

    public function test_customer_id_and_store_credit_ranges(): void
    {
        $this->assertSame([3, 2], $this->ids(['customerIdFrom' => 2, 'customerIdTo' => 3]));
        $this->assertSame([6], $this->ids(['customerIdFrom' => 6]));
        $this->assertSame([1], $this->ids(['creditFrom' => 50, 'creditTo' => 100]));
        $this->assertSame([2], $this->ids(['creditFrom' => 150]));
        $this->assertSame([6, 3], $this->ids(['creditTo' => 10]));
    }

    public function test_customer_group_filter(): void
    {
        $this->assertSame([3, 1], $this->ids(['customerGroup' => 'Retail']));
        $this->assertSame([6], $this->ids(['customerGroup' => 'VIP']));
    }

    public function test_date_joined_filters(): void
    {
        $this->assertSame([1], $this->ids(['dateJoined' => 'last_24_hours']));
        $this->assertSame([1], $this->ids(['dateJoined' => 'today']));
        $this->assertSame([2], $this->ids(['dateJoined' => 'yesterday']));
        $this->assertSame([2, 1], $this->ids(['dateJoined' => 'last_7_days']));
        $this->assertSame([3, 2, 1], $this->ids(['dateJoined' => 'last_30_days']));
    }

    public function test_an_unknown_date_joined_value_is_a_422(): void
    {
        $response = app(CustomerController::class)->index(Request::create('/', 'GET', ['dateJoined' => 'last_year']));
        $this->assertSame(422, $response->getStatusCode());
    }

    public function test_order_number_range_counts_placed_orders_only(): void
    {
        $this->assertSame([1], $this->ids(['ordersFrom' => 100, 'ordersTo' => 150]));
        $this->assertSame([2], $this->ids(['ordersFrom' => 150]));
        $this->assertSame([2, 1], $this->ids(['ordersTo' => 200]));
        // #300 is a draft: never matches.
        $this->assertSame([], $this->ids(['ordersFrom' => 250]));
    }

    public function test_filters_combine(): void
    {
        $this->assertSame([3], $this->ids(['country' => 'Pakistan', 'customerGroup' => 'Retail', 'search' => 'bilal']));
        $this->assertSame([], $this->ids(['country' => 'Pakistan', 'customerGroup' => 'Wholesale']));
    }

    public function test_sorting(): void
    {
        $this->assertSame([1, 3, 2, 6], $this->ids(['sortBy' => 'name', 'sortOrder' => 'asc']));
        $this->assertSame([1, 2, 6, 3], $this->ids(['sortBy' => 'orders', 'sortOrder' => 'desc']));
        $this->assertSame([1, 2, 3, 6], $this->ids(['sortBy' => 'id', 'sortDirection' => 'asc']));
        // ali@, bilal@, sara@, zara@
        $this->assertSame([1, 3, 2, 6], $this->ids(['sortBy' => 'email', 'sortOrder' => 'asc']));
        $this->assertSame([6, 3, 2, 1], $this->ids(['sortBy' => 'join_date', 'sortOrder' => 'asc']));
        $this->assertSame([1, 2, 3, 6], $this->ids(['sortBy' => 'dateJoined', 'sortOrder' => 'desc']));
    }

    public function test_sort_by_join_date_in_camel_case(): void
    {
        // The dashboard sends sortBy=joinDate.
        $this->assertSame([6, 3, 2, 1], $this->ids(['sortBy' => 'joinDate', 'sortOrder' => 'asc']));
    }

    public function test_orders_and_pagination_in_the_response(): void
    {
        $data = $this->list(['pageSize' => 2]);

        $this->assertSame(4, $data['pagination']['total']);
        $this->assertSame(2, $data['pagination']['lastPage']);
        $this->assertCount(2, $data['data']);

        $ali = collect($this->list(['search' => 'Ali Khan'])['data'])->firstWhere('id', 1);
        $this->assertSame(2, $ali['totalOrders']);
        $this->assertCount(1, $ali['currentOrders']);
        $this->assertCount(1, $ali['pastOrders']);

        // Bilal has only a draft: no orders in the list.
        $bilal = collect($this->list(['search' => 'Zafar'])['data'])->firstWhere('id', 3);
        $this->assertSame(0, $bilal['totalOrders']);
    }
}
