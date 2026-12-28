<?php

namespace Tests\Feature\Mysql;

use App\Http\Controllers\api\Admin\BrandController;
use App\Http\Controllers\api\Admin\CategoryController;
use App\Http\Controllers\api\Admin\ProductController;
use App\Http\Controllers\api\Admin\UrlSettingController;
use App\Models\Redirect;
use App\Support\CsvSafe;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use Tests\Support\MysqlIntegrationTestCase;

/**
 * Catalog fixes of the product QA sheet (PRD-004 ... PRD-060) through the real
 * controllers.
 *
 * @group mysql
 */
class CatalogFixesTest extends MysqlIntegrationTestCase
{
    private const STORE_ID = 4;

    private object $store;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('s3');
        Storage::fake('local');

        DB::connection('central')->table('stores')->insert([
            'id' => 1, 'store_hash' => 'store-abcdefghijkl', 'legacy_store_id' => self::STORE_ID, 'name' => 'Alpha Store',
            'base_url' => 'https://www.alpha.example', 'tenant_database' => self::TENANT_DB,
            'provisioning_status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->store = DB::connection('central')->table('stores')->where('id', 1)->first();
    }

    // ------------------------------------------------------------ redirects

    public function test_redirects_that_loop_or_point_to_themselves_are_refused(): void
    {
        $this->assertSame(201, $this->redirect('/a', '/b')->status());
        $this->assertSame(201, $this->redirect('/b', '/c')->status());

        $self = $this->redirect('/x/', '/X?utm=1');
        $this->assertSame(422, $self->status());
        $this->assertSame('A redirect cannot point to its own Old URL.', $self->getData(true)['errors']['newUrl'][0]);
        $this->assertSame(422, $this->redirect('/c', '/a')->status());

        // Editing /b -> /c into /b -> /a closes the loop too.
        $id = Redirect::where('old_url', '/b')->value('id');
        $response = app(UrlSettingController::class)->updateRedirect($this->request(['newUrl' => '/a']), $id);
        $this->assertSame(422, $response->status());
        $this->assertSame(['newUrl' => '/c', 'entityType' => 'manual'], Redirect::resolveForPath(self::STORE_ID, '/a'));
    }

    public function test_a_loop_already_saved_never_sends_the_visitor_round(): void
    {
        foreach ([['/a', '/b'], ['/b', '/a']] as [$old, $new]) {
            Redirect::create(['store_id' => self::STORE_ID, 'redirect_type' => 'manual', 'entity_type' => 'manual', 'old_url' => $old, 'new_url' => $new, 'is_active' => true]);
        }
        $this->assertNull(Redirect::resolveForPath(self::STORE_ID, '/a'));
    }

    public function test_a_blank_redirect_is_a_validation_error(): void
    {
        $this->expectException(ValidationException::class);
        $this->redirect('', '');
    }

    public function test_live_categories_and_pages_are_not_redirected_away(): void
    {
        $category = $this->category('Lamps');
        DB::table('web_pages')->insert(['store_id' => self::STORE_ID, 'page_name' => 'About', 'slugWithUrl' => '/about', 'is_page_visible' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $this->redirect('/lamps/', '/other');
        $this->redirect('/about', '/other');

        $this->assertNull(Redirect::resolveForPath(self::STORE_ID, '/lamps'));
        $this->assertNull(Redirect::resolveForPath(self::STORE_ID, '/about/'));

        DB::table('categories')->where('id', $category)->update(['is_visible' => 0]);
        $this->assertSame('/other', Redirect::resolveForPath(self::STORE_ID, '/lamps')['newUrl'], 'A hidden category is not live.');
    }

    public function test_import_refuses_other_domains_and_loops_row_by_row(): void
    {
        $csv = "Domain,Old Path,Manual URL/Path,Dynamic Target Type,Dynamic Target ID\n"
            . "alpha.example,/one,/two,,\nhttps://evil.example,/three,/four,,\n,/two,/one,,\n,/five,/five,,\n,/six,/seven,,\n";
        $request = $this->request([], ['file' => UploadedFile::fake()->createWithContent('redirects.csv', $csv)]);

        $data = app(UrlSettingController::class)->importRedirects($request)->getData(true);
        $this->assertSame([2, 3], [$data['imported'], $data['skipped']]);
        $this->assertSame([3, 4, 5], array_column($data['errors'], 'row'));
        $this->assertSame(['https://www.alpha.example'], Redirect::distinct()->pluck('domain')->all());
    }

    public function test_exports_are_private_and_the_link_expires(): void
    {
        $this->redirect('/=cmd', '/two');
        $data = app(UrlSettingController::class)->exportRedirects($this->request([]))->getData(true);

        $this->assertSame([], Storage::disk('s3')->allFiles());
        $this->assertStringContainsString('/two', Storage::disk('local')->get($data['s3_path']));
        $this->assertTrue(URL::hasValidSignature(Request::create($data['download_url'])));
        $this->get($data['download_url'])->assertOk();
        $this->get(str_replace('signature=', 'signature=0', $data['download_url']))->assertForbidden();
        $this->travel(16)->minutes();
        $this->get($data['download_url'])->assertForbidden();
    }

    // ------------------------------------------------------------- products

    public function test_a_product_url_is_unique_on_create_edit_and_bulk_edit(): void
    {
        $lamp = $this->product('LAMP', '/lamp');
        $this->product('MUG', '/mug');

        $this->assertSame(422, $this->add(['sku' => 'NEW', 'productUrl' => 'lamp/'])->status());
        $response = $this->edit($lamp, ['productUrl' => '/mug/']);
        $this->assertSame(422, $response->status());
        $this->assertSame(['Another product already uses this URL.'], $response->getData(true)['errors']['productUrl']);
        $this->assertSame(422, $this->bulk($lamp, ['productUrl' => '/mug'])->status());

        // Its own URL is fine, also with other data of the product.
        $this->assertSame(200, $this->edit($lamp, ['productUrl' => '/lamp'])->status());
    }

    public function test_redirect_old_url_follows_the_product(): void
    {
        $lamp = $this->product('LAMP', '/lamp');

        $this->edit($lamp, ['productUrl' => '/lamp-2']);
        $this->assertSame(0, Redirect::count(), 'Not ticked.');
        $this->edit($lamp, ['productUrl' => '/lamp-3', 'isRedirect' => 1]);
        $this->assertSame('/lamp-3', Redirect::resolveForPath(self::STORE_ID, '/lamp-2')['newUrl']);
        $this->edit($lamp, ['productUrl' => '/lamp-4', 'isRedirect' => 1]);
        $this->assertSame('/lamp-4', Redirect::resolveForPath(self::STORE_ID, '/lamp-2')['newUrl']);

        // Back to the first URL: no loop.
        $this->edit($lamp, ['productUrl' => '/lamp-2', 'isRedirect' => 1]);
        $this->assertNull(Redirect::resolveForPath(self::STORE_ID, '/lamp-2'));
        $this->assertSame('/lamp-2', Redirect::resolveForPath(self::STORE_ID, '/lamp-4')['newUrl']);
    }

    public function test_purchasability_and_the_call_for_pricing_label(): void
    {
        $lamp = $this->product('LAMP', '/lamp');
        $data = $this->edit($lamp, ['purchasabilityStatus' => 'notAvailable', 'callForPricing' => 1, 'callForPricingLabel' => 'Ring us', 'callForPricingPhone' => '+12095550100'])->getData(true)['data'];
        $this->assertFalse((bool) $data['allowPurchase']);
        $this->assertSame(['Ring us', '+12095550100'], [$data['callForPricingLabel'], $data['callForPricingPhone']]);

        $list = app(ProductController::class)->index($this->request([], [], 'GET'))->getData(true)['data'][0];
        $this->assertSame(['Ring us', '+12095550100'], [$list['callForPricingLabel'], $list['callForPricingPhone']]);

        $this->assertTrue((bool) $this->edit($lamp, ['purchasabilityStatus' => 'available'])->getData(true)['data']['allowPurchase']);
        // Purchases turned off in Inventory stay off when the product is saved.
        $this->bulk($lamp, ['allowPurchase' => false]);
        $this->assertFalse((bool) $this->edit($lamp, ['purchasabilityStatus' => 'available'])->getData(true)['data']['allowPurchase']);
    }

    public function test_identifiers_are_returned_and_kept(): void
    {
        $lamp = $this->product('LAMP', '/lamp');
        $this->edit($lamp, ['mpn' => 'M-1', 'bpn' => 'BIN-7', 'gtin' => '00012345600012']);
        $this->edit($lamp, ['name' => 'Lamp']);

        $data = app(ProductController::class)->show($lamp)->getData(true)['data'];
        $this->assertSame(['M-1', 'BIN-7', '00012345600012'], [$data['mpn'], $data['bpn'], $data['gtin']]);
        $this->assertSame('M-1', $data['schema']['mpn']);
        $this->edit($lamp, ['bpn' => '']);
        $this->assertEmpty(app(ProductController::class)->show($lamp)->getData(true)['data']['bpn']);
    }

    public function test_bulk_edit_checks_every_value_before_saving(): void
    {
        $lamp = $this->product('LAMP', '/lamp');
        foreach ([['name' => ''], ['price' => -5], ['price' => ''], ['price' => 'abc'], ['salePrice' => -1]] as $fields) {
            $this->assertSame(422, $this->bulk($lamp, $fields)->status(), json_encode($fields));
        }
        $this->assertSame(200, $this->bulk($lamp, ['name' => 'Lamp 2', 'price' => 30, 'salePrice' => 25, 'condition' => 'Used', 'mpn' => 'M-9'])->status());
        $this->assertSame(['Used', 'M-9'], [DB::table('products')->value('condition'), DB::table('product_identifiers')->value('mpn')]);
        $this->bulk($lamp, ['salePrice' => null]);
        $this->assertEquals([30, null], [DB::table('products')->value('price'), DB::table('products')->value('sale_price')]);
    }

    public function test_an_svg_renamed_to_png_is_refused_and_the_first_image_is_the_thumbnail(): void
    {
        $lamp = $this->product('LAMP', '/lamp');
        // Real files: a fake one takes its type from the name.
        $file = function (string $name, string $contents) {
            $path = tempnam(sys_get_temp_dir(), 'img');
            file_put_contents($path, $contents);

            return new UploadedFile($path, $name, 'image/png', null, true);
        };
        $svg = $file('logo.png', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
        $this->assertSame(422, $this->edit($lamp, ['image' => [['file' => $svg]]])->status());

        $png = fn (string $name) => $file($name, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
        $this->assertSame(200, $this->edit($lamp, ['image' => [['file' => $png('one.png')], ['file' => $png('two.png')]]])->status());
        $this->assertSame([1, 0], DB::table('product_images')->orderBy('id')->pluck('is_primary')->map(fn ($v) => (int) $v)->all());
    }

    public function test_the_structured_data_points_to_the_storefront(): void
    {
        $lamp = $this->product('LAMP', '/lamp');
        $this->edit($lamp, ['productUrl' => '/lamp', 'price' => 20, 'salePrice' => 15, 'description' => '<p>Bright&nbsp;&amp; warm</p><p>Lamp</p>']);

        request()->attributes->set('resolved_store', $this->store);
        $schema = app(ProductController::class)->show($lamp)->getData(true)['data']['schema'];
        $this->assertSame('https://www.alpha.example/lamp', $schema['url']);
        $this->assertSame('https://www.alpha.example/lamp', $schema['offers']['url']);
        $this->assertSame('Bright & warm Lamp', $schema['description']);
        $this->assertEquals(15, $schema['offers']['price']);
        $this->assertArrayNotHasKey('aggregateRating', $schema);
        $this->assertArrayNotHasKey('brand', $schema);
    }

    public function test_formulas_are_exported_as_text_and_imported_back(): void
    {
        $this->assertSame(["'=1+1", "'@SUM(A1)", '-5.00', 'Lamp', 7], CsvSafe::row(['=1+1', '@SUM(A1)', '-5.00', 'Lamp', 7]));
        $this->assertSame('=1+1', CsvSafe::import("'=1+1"));
        $this->assertSame("'quoted'", CsvSafe::import("'quoted'"));
    }

    // -------------------------------------------------- categories and brands

    public function test_the_visibility_switch_changes_nothing_else(): void
    {
        $parent = $this->category('Parts');
        $child = $this->category('Boards', $parent);

        app(CategoryController::class)->updateSingleCategory($this->request(['name' => 'Boards', 'isVisible' => false]), $child);
        app(CategoryController::class)->updateBulkCategory($this->request(['categories' => [['id' => $child, 'name' => 'Boards', 'isVisible' => false]]]));
        $row = DB::table('categories')->find($child);
        $this->assertEquals([$parent, 'About Boards', 'web', 0], [$row->parent_id, $row->description, $row->channel, $row->is_visible]);

        // Sent as null: moved to the top level on purpose.
        app(CategoryController::class)->updateSingleCategory($this->request(['name' => 'Boards', 'parentId' => null]), $child);
        $this->assertNull(DB::table('categories')->find($child)->parent_id);
        // Never below itself.
        app(CategoryController::class)->updateSingleCategory($this->request(['parentId' => $parent]), $child);
        $this->assertSame(422, app(CategoryController::class)->updateSingleCategory($this->request(['parentId' => $child]), $parent)->status());
    }

    public function test_brands_are_created_one_per_line(): void
    {
        $brands = app(BrandController::class);
        $this->assertSame(201, $brands->storeBrands($this->request(['name' => 'HP']))->status());
        $response = $brands->storeBrands($this->request(['name' => "Dell\r\n\r\n hp \nLenovo\ndell"]));
        $this->assertSame(201, $response->status());
        $this->assertSame(['hp'], $response->getData(true)['skippedBrands']);
        $this->assertSame(['Dell', 'HP', 'Lenovo'], DB::table('brands')->orderBy('name')->pluck('name')->all());
        $this->assertSame(422, $brands->storeBrands($this->request(['name' => "HP\nDell"]))->status());
    }

    public function test_a_brand_url_is_a_store_path_and_can_be_cleared(): void
    {
        $brands = app(BrandController::class);
        $id = $brands->storeBrands($this->request(['name' => 'HP']))->getData(true)['brand']['id'];
        $save = fn (?string $url) => $brands->updateBrands($this->request(['brandURL' => $url]), $id);

        $this->assertSame('/hp/', $save('/hp/')->getData(true)['brand']['brandURL']);
        $this->assertSame('/hp-parts/', $save('https://alpha.example/hp-parts/')->getData(true)['brand']['brandURL']);
        foreach (['https://evil.example/hp', '//evil.example', 'hp', 'javascript:alert(1)', '/a b'] as $bad) {
            $this->assertSame(422, $save($bad)->status(), $bad);
        }
        $brands->updateBrands($this->request(['name' => 'HP Inc']), $id);
        $this->assertSame('/hp-parts/', DB::table('brands')->value('brand_url'), 'Not sent: kept.');
        $save('');
        $this->assertNull(DB::table('brands')->value('brand_url'));
    }

    // -------------------------------------------------------------- helpers

    private function redirect(string $old, string $new)
    {
        return app(UrlSettingController::class)->storeRedirect($this->request(['oldUrl' => $old, 'newUrl' => $new, 'redirectType' => 'manual']));
    }

    private function add(array $data)
    {
        return app(ProductController::class)->addProduct($this->request($data + ['name' => 'Lamp', 'price' => 20, 'dimensions' => ['weight' => 1]]));
    }

    private function product(string $sku, string $url): int
    {
        $response = $this->add(['sku' => $sku, 'name' => $sku, 'productUrl' => $url]);
        $this->assertSame(201, $response->status(), $response->getContent());

        return $response->getData(true)['data']['id'];
    }

    private function edit(int $id, array $data)
    {
        return app(ProductController::class)->updateSingleProduct($this->request($data), $id);
    }

    private function bulk(int $id, array $fields)
    {
        return app(ProductController::class)->updateProduct($this->request(['products' => [['id' => $id, 'fields' => $fields]]]));
    }

    private function category(string $name, ?int $parent = null): int
    {
        return DB::table('categories')->insertGetId([
            'store_id' => self::STORE_ID, 'name' => $name, 'slug' => strtolower($name), 'description' => "About {$name}",
            'parent_id' => $parent, 'channel' => 'web', 'is_visible' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** As it arrives after the store middleware. */
    private function request(array $data, array $files = [], string $method = 'POST'): Request
    {
        $request = Request::create('/api/dashboard/products', $method, array_map(fn ($value) => $value === '' ? null : $value, $data), [], $files);
        $request->headers->set('Accept', 'application/json');
        $request->attributes->set('resolved_store', $this->store);
        $request->attributes->set('tenant_store', (object) ['id' => self::STORE_ID]);
        $this->app->instance('request', $request);

        return $request;
    }
}
