<?php

namespace Tests\Feature\Mysql;

use App\Http\Controllers\api\Admin\BlogPostController;
use App\Http\Controllers\api\Admin\WebPageController;
use App\Models\BlogPost;
use App\Models\Product;
use App\Models\Redirect;
use App\Models\User;
use App\Models\WebPage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\MysqlIntegrationTestCase;

/**
 * Backend fixes of the storefront QA sheet (STF-001 ... STF-048).
 *
 * @group mysql
 */
class StorefrontIssuesTest extends MysqlIntegrationTestCase
{
    private const STORE_ID = 4;

    private object $store;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        DB::connection('central')->table('stores')->insert([
            'id' => 1, 'store_hash' => 'store-abcdefghijkl', 'legacy_store_id' => self::STORE_ID, 'name' => 'Alpha Store',
            'base_url' => 'https://www.alpha.example', 'tenant_database' => self::TENANT_DB,
            'provisioning_status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->store = DB::connection('central')->table('stores')->where('id', 1)->first();
        // The routes' own middleware connects with the server credentials of .env.
        $this->withoutMiddleware([\App\Http\Middleware\ConnectTenantDatabase::class]);
        $this->withHeaders(['X-Store-Hash' => 'store-abcdefghijkl', 'Accept' => 'application/json']);
    }

    // ------------------------------------------------------------ web pages

    public function test_a_new_page_is_visible_and_gets_its_url_from_its_name(): void
    {
        $response = $this->createPage(['pageName' => 'QA Test & Page']);
        $this->assertSame(201, $response->status(), $response->getContent());
        $data = $response->getData(true)['data'];
        $this->assertTrue($data['isPageVisible']);
        $this->assertSame('/qa-test-page/', $data['slugWithUrl']);
        $this->assertSame('/qa-test-page/', $data['pageUrl']);

        foreach (['/qa-test-page/', 'qa-test-page', '/QA-Test-Page?utm=1'] as $url) {
            $this->getJson('/api/web/webpages/page-by-url?url=' . urlencode($url))->assertOk()->assertJsonPath('data.pageName', 'QA Test & Page');
        }
    }

    public function test_what_the_form_sends_wins(): void
    {
        $data = $this->createPage(['pageName' => 'Hidden', 'slugWithUrl' => '/my-own/', 'isPageVisible' => false])->getData(true)['data'];
        $this->assertFalse($data['isPageVisible']);
        $this->assertSame('/my-own/', $data['slugWithUrl']);

        $this->getJson('/api/web/webpages/page-by-url?url=/my-own/')->assertNotFound();
        $this->getJson("/api/web/webpages/single-page/{$data['id']}")->assertNotFound();
        $this->request();
        $this->assertSame(200, app(WebPageController::class)->show($data['id'])->status(), 'The dashboard still opens it.');
    }

    public function test_the_url_follows_the_store_setting_and_is_never_taken(): void
    {
        $this->page('About', '/about/');
        $this->product('LAMP', '/lamp');
        $this->assertSame('/about-2/', $this->generated(['pageName' => 'About']));
        $this->assertSame('/lamp-2/', $this->generated(['pageName' => 'Lamp']));
        $id = WebPage::value('id');
        $this->assertSame('/about/', $this->generated(['pageName' => 'About', 'pageId' => $id]), 'A page keeps its own URL.');

        DB::table('url_settings')->insert(['store_id' => self::STORE_ID, 'entity_type' => 'webpage', 'format_type' => 'seo_optimized_long', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame('/pages/about.html', $this->generated(['pageName' => 'About']));
        $this->page('Long', '/pages/about.html');
        $this->assertSame('/pages/about-2.html', $this->generated(['pageName' => 'About']));

        DB::table('url_settings')->update(['format_type' => 'custom', 'custom_format' => '/%parent%/%pagename%']);
        $this->assertSame('/about/team/', $this->generated(['pageName' => 'Team', 'parentPage' => $id]));
        $this->assertSame('/team/', $this->generated(['pageName' => 'Team']));
    }

    public function test_a_repeated_name_is_a_validation_error(): void
    {
        $this->createPage(['pageName' => 'About']);
        $response = $this->createPage(['pageName' => 'About']);
        $this->assertSame(422, $response->status());
        $this->assertArrayHasKey('pageName', $response->getData(true)['errors']);
        $this->assertSame(1, WebPage::count());
    }

    public function test_a_restricted_page_asks_a_guest_to_sign_in(): void
    {
        $this->page('Dealers', '/dealers/', ['restrict_to_customers_only' => 1, 'page_content' => 'Secret prices']);
        $response = $this->getJson('/api/web/webpages/page-by-url?url=/dealers/')->assertForbidden()->assertJsonPath('requiresLogin', true);
        $this->assertStringNotContainsString('Secret', $response->getContent());

        $this->signIn();
        $this->getJson('/api/web/webpages/page-by-url?url=/dealers/')->assertOk()->assertJsonPath('data.pageContent', 'Secret prices');
    }

    public function test_the_sitemap_lists_real_visible_pages_at_once(): void
    {
        $page = $this->page('Warranty', '/warranty/', ['page_url' => '/wysiwyg/test/']);
        $this->page('Hidden', '/hidden/', ['is_page_visible' => 0]);
        $this->page('Dealers', '/dealers/', ['restrict_to_customers_only' => 1]);
        $this->page('Long', '/pages/long.html');

        $xml = $this->get('/api/sitemap/pages')->getContent();
        $this->assertStringContainsString('<loc>https://www.alpha.example/warranty/</loc>', $xml);
        $this->assertStringContainsString('<loc>https://www.alpha.example/pages/long.html</loc>', $xml);
        foreach (['wysiwyg', 'hidden', 'dealers'] as $missing) {
            $this->assertStringNotContainsString($missing, $xml);
        }

        $page->update(['slugWithUrl' => '/guarantee/']);
        $this->assertStringContainsString('/guarantee/', $this->get('/api/sitemap/pages')->getContent());
    }

    // ------------------------------------------------------------ redirects

    public function test_an_earlier_product_url_known_only_as_a_target_still_leads_to_the_product(): void
    {
        $id = $this->product('LAMP', '/lamp-now');
        Redirect::create(['store_id' => self::STORE_ID, 'redirect_type' => 'dynamic', 'entity_type' => 'product', 'entity_id' => $id, 'product_id' => $id, 'old_url' => '/LAMP', 'new_url' => '/lamp-before', 'is_active' => true]);

        $this->getJson('/api/web/check-redirect?path=/lamp-before/')->assertOk()->assertJson(['redirect' => '/lamp-now', 'entity_type' => 'product']);
        $this->assertSame('/lamp-now', Redirect::resolveForPath(self::STORE_ID, '/LAMP')['newUrl']);
        $this->assertNull(Redirect::resolveForPath(self::STORE_ID, '/lamp-now'));
        $this->assertNull(Redirect::resolveForPath(self::STORE_ID, '/never-existed'));
    }

    // -------------------------------------------------------------- JSON-LD

    public function test_product_json_ld_uses_the_store_currency_and_has_a_breadcrumb(): void
    {
        DB::table('currencies')->insert(['store_id' => self::STORE_ID, 'name' => 'Euro', 'code' => 'EUR', 'is_default' => 1, 'decimal_places' => 6, 'created_at' => now(), 'updated_at' => now()]);
        $id = $this->product('LAMP', '/lamp', ['price' => 79.64]);
        $parent = $this->category('Lights', 'lights');
        DB::table('category_product')->insert(['category_id' => $this->category('Lamps', 'lamps', $parent), 'product_id' => $id]);

        $data = $this->getJson("/api/web/products/product-byIds?ids={$id}")->assertOk()->json('data.0');
        $this->assertSame(['EUR', '79.64'], [$data['schema']['offers']['priceCurrency'], $data['schema']['offers']['price']]);

        $product = Product::with(['categories', 'seo', 'images', 'content'])->find($id);
        $this->request('/api/web/products/x');
        $crumbs = (new \App\Http\Resources\ProductResource($product))->resolve()['breadcrumbSchema']['itemListElement'];
        $this->assertSame([
            [1, 'Home', 'https://www.alpha.example/'], [2, 'Lights', 'https://www.alpha.example/lights/'],
            [3, 'Lamps', 'https://www.alpha.example/lamps/'], [4, 'LAMP', 'https://www.alpha.example/lamp'],
        ], array_map(fn ($crumb) => [$crumb['position'], $crumb['item']['name'], $crumb['item']['@id']], $crumbs));
    }

    // ----------------------------------------------------------- wish lists

    public function test_wish_lists_follow_the_display_setting_and_need_a_customer(): void
    {
        $this->getJson('/api/web/wishlists')->assertUnauthorized();
        $this->signIn();
        $this->getJson('/api/web/wishlists')->assertForbidden();
        $this->display(['enableWishlist' => true]);
        $this->getJson('/api/web/wishlists')->assertOk()->assertJsonPath('data', []);
    }

    public function test_the_first_product_makes_my_wish_list_and_is_kept_once(): void
    {
        $this->display(['enableWishlist' => true]);
        $this->signIn();
        $id = $this->product('LAMP', '/lamp');

        $added = $this->postJson('/api/web/wishlists/items', ['productId' => $id])->assertCreated();
        $added->assertJsonPath('data.wishlist.name', 'My Wish List')->assertJsonPath('data.wishlist.isPublic', false)->assertJsonPath('data.wishlist.shareUrl', null);
        $this->postJson('/api/web/wishlists/items', ['productId' => $id])->assertOk()->assertJsonPath('data.wishlist.itemCount', 1);
        $this->postJson('/api/web/wishlists/items', ['productId' => 999])->assertNotFound();

        $list = $this->postJson('/api/web/wishlists', ['name' => 'Kitchen', 'isPublic' => true, 'productId' => $id])->assertCreated()->json('data');
        $this->assertSame([1, true], [$list['itemCount'], $list['isPublic']]);
        $this->postJson('/api/web/wishlists', ['name' => ''])->assertStatus(422)->assertJsonStructure(['errors' => ['name']]);
        $this->assertSame([true, true], array_column($this->getJson("/api/web/wishlists?productId={$id}")->json('data'), 'containsProduct'));

        $items = $this->getJson("/api/web/wishlists/{$list['id']}")->assertOk()->assertJsonPath('data.items.0.product.productUrl', '/lamp')->json('data.items');
        DB::table('products')->where('id', $id)->update(['visible_on_storefront' => 0]);
        $this->getJson("/api/web/wishlists/{$list['id']}")->assertJsonPath('data.items', [])->assertJsonPath('data.itemCount', 0);

        $this->deleteJson("/api/web/wishlists/{$list['id']}/items/{$items[0]['itemId']}")->assertOk();
        $this->deleteJson("/api/web/wishlists/{$list['id']}/items/{$items[0]['itemId']}")->assertNotFound();
        $this->deleteJson('/api/web/wishlists')->assertOk()->assertJsonPath('deleted', 2);
        $this->assertSame(0, DB::table('customer_wishlist_items')->count());
    }

    public function test_only_a_shared_list_opens_by_link_and_only_its_owner_changes_it(): void
    {
        $this->display(['enableWishlist' => true]);
        $this->signIn();
        $id = $this->product('LAMP', '/lamp');
        $list = $this->postJson('/api/web/wishlists', ['name' => 'Gifts', 'isPublic' => true, 'productId' => $id])->json('data');
        $this->assertSame("https://www.alpha.example/wishlist/{$list['shareToken']}", $list['shareUrl']);

        $this->signIn();
        foreach ([['getJson', ''], ['putJson', ''], ['deleteJson', '']] as [$call]) {
            $this->{$call}("/api/web/wishlists/{$list['id']}", ...($call === 'getJson' ? [] : [['name' => 'Mine']]))->assertNotFound();
        }
        $this->postJson('/api/web/wishlists/items', ['productId' => $id, 'wishlistId' => $list['id']])->assertNotFound();

        $this->app['auth']->forgetGuards();
        $shared = $this->getJson("/api/web/wishlists/shared/{$list['shareToken']}")->assertOk()->assertJsonPath('data.name', 'Gifts')->assertJsonPath('data.canEdit', false);
        $this->assertCount(1, $shared->json('data.items'));

        DB::table('customer_wishlists')->update(['is_public' => 0]);
        $this->getJson("/api/web/wishlists/shared/{$list['shareToken']}")->assertNotFound();
    }

    // -------------------------------------------------------------- compare

    public function test_compare_keeps_the_order_and_follows_the_display_setting(): void
    {
        $lamp = $this->product('LAMP', '/lamp', ['custom_fields' => json_encode(['Socket' => 'E27'])]);
        $mug = $this->product('MUG', '/mug');
        $hidden = $this->product('OLD', '/old', ['visible_on_storefront' => 0]);
        DB::table('product_contents')->insert(['product_id' => $lamp, 'store_id' => self::STORE_ID, 'description' => '<p>Warm&nbsp;light</p>', 'created_at' => now(), 'updated_at' => now()]);
        $this->getJson("/api/web/products/compare?ids={$mug},{$lamp}")->assertForbidden();

        $this->display(['enableProductComparisons' => true]);
        $data = $this->getJson("/api/web/products/compare?ids={$mug},{$hidden},{$lamp},{$mug}")->assertOk()->json('data');
        $this->assertSame([$mug, $lamp], array_column($data['products'], 'id'));
        $this->assertSame(['Warm light', ['Socket' => 'E27']], [$data['products'][1]['summary'], $data['products'][1]['customFields']]);
        $this->assertArrayNotHasKey('costPrice', $data['products'][0]);
        $this->getJson('/api/web/products/compare')->assertStatus(422);

        $this->display(['enableProductComparisons' => true, 'showProductRating' => false]);
        $this->getJson("/api/web/products/compare?ids={$mug}")->assertJsonPath('data.products.0.averageRating', null);
    }

    // ------------------------------------------------------ category listing

    public function test_the_category_list_has_the_stock_fields_of_the_product_page(): void
    {
        DB::table('inventory_settings')->insert([
            'store_id' => self::STORE_ID, 'created_at' => now(), 'updated_at' => now(),
            'backorder_messages' => json_encode([['id' => 1, 'message' => 'Ships in 2 weeks', 'isDefault' => true]]),
        ]);
        $tracked = ['track_inventory' => 1, 'backorder_limit' => 0];
        // sku => [product, availableToSell, canBackorder]
        $cases = [
            'IN-STOCK'  => [['current_stock' => 20] + $tracked, 20, false],
            'SOLD-OUT'  => [['current_stock' => 0] + $tracked, 0, false],
            'LIMITED'   => [['current_stock' => 8, 'safety_stock' => 2, 'backorder_limit' => 10] + $tracked, 16, true],
            'UNLIMITED' => [['current_stock' => 0, 'backorder_limit' => null] + $tracked, null, true],
            'OFF'       => [['current_stock' => 5, 'inventory_available' => 0] + $tracked, 0, false],
            'UNTRACKED' => [['current_stock' => 0, 'track_inventory' => 0], null, false],
        ];
        foreach ($cases as $sku => [$columns]) {
            $id = $this->product($sku, '/' . strtolower($sku), $columns);
            if ($sku === 'IN-STOCK') {
                DB::table('product_contents')->insert(['product_id' => $id, 'store_id' => self::STORE_ID, 'availability_text' => 'Ships in 24 hours', 'created_at' => now(), 'updated_at' => now()]);
            }
        }

        $list = array_column($this->getJson('/api/web/categories/category-filter?page=1&pageSize=20')->assertOk()->json('data'), null, 'sku');
        $this->assertCount(count($cases), $list);
        $fields = array_flip(['trackInventory', 'currentStock', 'availableToSell', 'availableOnHand', 'availableForBackorder',
            'unlimitedBackorder', 'canBackorder', 'backorderMessage', 'availabilityText']);
        foreach ($cases as $sku => [, $availableToSell, $canBackorder]) {
            $page = $this->getJson("/api/web/products/get-product-by-url/{$sku}")->assertOk()->json('data');
            $stock = array_intersect_key($list[$sku], $fields);
            $this->assertCount(count($fields), $stock, "{$sku}: every field is sent, null ones too.");
            foreach ($stock as $field => $value) {
                $this->assertSame($page[$field], $value, "{$sku} {$field}");
            }
            $this->assertSame([$availableToSell, $canBackorder], [$stock['availableToSell'], $stock['canBackorder']], $sku);
        }
        $this->assertSame('Ships in 24 hours', $list['IN-STOCK']['availabilityText']);
        $this->assertSame('Ships in 2 weeks', $list['UNLIMITED']['backorderMessage']);
    }

    // ------------------------------------------------------- search and blog

    public function test_search_accepts_the_bigcommerce_parameter(): void
    {
        $this->product('LAMP', '/lamp');
        foreach (['q', 'search_query', 'keyword'] as $name) {
            $this->getJson("/api/web/search?{$name}=lamp")->assertOk()->assertJsonPath('data.products.count', 1);
        }
    }

    public function test_a_blog_address_stays_and_drafts_are_private(): void
    {
        $post = BlogPost::create(['store_id' => self::STORE_ID, 'title' => 'Winter sale', 'slug' => 'winter-sale-1', 'body' => 'a', 'is_draft' => true]);
        $this->getJson('/api/web/blogs/blog-posts/winter-sale-1')->assertNotFound();
        $this->assertSame(200, tap(app(BlogPostController::class), fn () => $this->request())->show($post->id)->status());

        $request = $this->request(data: ['title' => 'Winter sale', 'body' => 'b', 'isDraft' => 'false']);
        $this->assertSame(200, app(BlogPostController::class)->update($request, $post->id)->status());
        $this->assertSame('winter-sale-1', $post->fresh()->slug);
        $this->getJson('/api/web/blogs/blog-posts/winter-sale-1')->assertOk();

        // Like BigCommerce, the address changes only with the Post URL, never with the title.
        app(BlogPostController::class)->update($this->request(data: ['title' => 'Spring sale']), $post->id);
        $this->assertSame('winter-sale-1', $post->fresh()->slug);
        $this->assertSame('Spring sale', $post->fresh()->title);
    }

    // ------------------------------------------------- blog like BigCommerce

    public function test_title_and_body_are_required_and_the_url_comes_from_the_title(): void
    {
        $missing = app(BlogPostController::class)->store($this->request('/api/dashboard/blogs/add-blog', ['author' => 'Ann']));
        $this->assertSame(422, $missing->status());
        $this->assertArrayHasKey('title', $missing->getData(true)['errors']);
        $this->assertArrayHasKey('body', $missing->getData(true)['errors']);

        $first = $this->blogStore(['title' => 'Hello my first blog', 'body' => '<p>Hi <b>there</b></p>', 'isDraft' => 'false']);
        $this->assertSame(201, $first->status(), $first->getContent());
        $data = $first->getData(true)['data'];
        $this->assertSame('/blog/hello-my-first-blog/', $data['url']);
        $this->assertSame('/blog/hello-my-first-blog/', $data['postUrl']);
        $this->assertSame('hello-my-first-blog', $data['slug']);
        $this->assertTrue($data['isPublished']);
        $this->assertNotNull($data['publishedAt'], 'Publishing dates the post today.');
        $this->assertSame('Hi there', $data['summary']);

        $second = $this->blogStore(['title' => 'Hello my first blog', 'body' => 'x', 'isDraft' => 'true'])->getData(true)['data'];
        $this->assertSame('/blog/hello-my-first-blog-2/', $second['url']);
        $this->assertNull($second['publishedAt'], 'A draft has no publication date.');

        $taken = $this->blogStore(['title' => 'Other', 'body' => 'x', 'postUrl' => 'blog/hello-my-first-blog']);
        $this->assertSame(422, $taken->status());
        $this->assertArrayHasKey('postUrl', $taken->getData(true)['errors']);

        // The older snake_case keys still work.
        $legacy = $this->blogStore(['title' => 'Legacy', 'body' => 'x', 'post_url' => '/news/legacy', 'meta_description' => 'm', 'is_draft' => '0'])->getData(true)['data'];
        $this->assertSame('/news/legacy/', $legacy['postUrl']);
        $this->assertSame('m', $legacy['metaDescription']);
        $this->assertFalse($legacy['isDraft']);
    }

    public function test_publish_unpublish_and_the_publication_date(): void
    {
        $id = $this->blogStore(['title' => 'Draft one', 'body' => 'x', 'isDraft' => 'true'])->getData(true)['data']['id'];
        $this->getJson('/api/web/blogs/blog-posts')->assertJsonPath('pagination.total', 0);

        $published = $this->blogUpdate($id, ['isDraft' => 'false'])->getData(true)['data'];
        $this->assertTrue($published['isPublished']);
        $this->assertNotNull($published['publishedAt']);
        $this->getJson('/api/web/blogs/blog-posts')->assertJsonPath('pagination.total', 1);

        $dated = $this->blogUpdate($id, ['publishedAt' => '2026-12-01'])->getData(true)['data'];
        $this->assertStringStartsWith('2026-12-01', (string) $dated['publishedAt']);

        $this->blogUpdate($id, ['isDraft' => 'true']);
        $this->getJson('/api/web/blogs/blog-posts')->assertJsonPath('pagination.total', 0);
        $this->assertSame(422, $this->blogUpdate($id, ['title' => ''])->status(), 'The title cannot be emptied.');
    }

    public function test_the_newest_publication_comes_first(): void
    {
        $old = $this->blogStore(['title' => 'Old', 'body' => 'x', 'isDraft' => 'false', 'publishedAt' => '2026-01-01'])->getData(true)['data']['id'];
        $new = $this->blogStore(['title' => 'New', 'body' => 'x', 'isDraft' => 'false', 'publishedAt' => '2026-06-01'])->getData(true)['data']['id'];
        $older = $this->blogStore(['title' => 'Older', 'body' => 'x', 'isDraft' => 'false', 'publishedAt' => '2025-01-01'])->getData(true)['data']['id'];
        $ids = array_column($this->getJson('/api/web/blogs/blog-posts')->json('data'), 'id');
        $this->assertSame([$new, $old, $older], $ids);
    }

    public function test_a_post_url_change_redirects_the_old_url(): void
    {
        $id = $this->blogStore(['title' => 'Winter', 'body' => 'x', 'isDraft' => 'false'])->getData(true)['data']['id'];

        $moved = $this->blogUpdate($id, ['postUrl' => '/blog/winter-sale/'])->getData(true)['data'];
        $this->assertSame('/blog/winter-sale/', $moved['url']);
        $this->assertSame('winter-sale', $moved['slug']);
        $redirect = Redirect::where('store_id', self::STORE_ID)->where('old_url', '/blog/winter/')->first();
        $this->assertNotNull($redirect);
        $this->assertSame('/blog/winter-sale/', $redirect->new_url);
        $this->assertSame('blog_post', $redirect->entity_type);

        // "Do not create a redirect this time".
        $this->blogUpdate($id, ['postUrl' => '/blog/winter-2/', 'createRedirect' => 'false']);
        $this->assertFalse(Redirect::where('store_id', self::STORE_ID)->where('old_url', '/blog/winter-sale/')->exists());

        // Back to the first URL: its redirect would loop, so it is removed.
        $this->blogUpdate($id, ['postUrl' => '/blog/winter/']);
        $this->assertFalse(Redirect::where('store_id', self::STORE_ID)->where('old_url', '/blog/winter/')->exists());

        $this->getJson('/api/web/blogs/post-by-url?url=' . urlencode('/blog/winter'))->assertOk()->assertJsonPath('data.id', $id);
        $this->getJson('/api/web/blogs/blog-posts/winter')->assertOk()->assertJsonPath('data.id', $id);
        $this->getJson('/api/web/blogs/post-by-url?url=/blog/nothing/')->assertNotFound();
    }

    public function test_tags_and_tag_pages(): void
    {
        $listed = $this->blogStore(['title' => 'A', 'body' => 'x', 'isDraft' => 'false', 'tags' => ['News', ' Sale ', 'News']])->getData(true)['data'];
        $this->assertSame(['News', 'Sale'], $listed['tagList']);
        $text = $this->blogStore(['title' => 'B', 'body' => 'x', 'isDraft' => 'false', 'tags' => 'sale, tips'])->getData(true)['data'];
        $this->assertSame('sale, tips', $text['tags'], 'Tags sent as text are kept as text.');
        $this->assertSame(['sale', 'tips'], $text['tagList']);
        $this->blogStore(['title' => 'C', 'body' => 'x', 'isDraft' => 'false', 'tags' => 'wholesale']);

        $this->assertEqualsCanonicalizing(['A', 'B'], array_column($this->getJson('/api/web/blogs/blog-posts?tag=sale')->json('data'), 'title'));
        $this->assertSame(['B'], array_column($this->getJson('/api/web/blogs/blog-posts?tag=Tips')->json('data'), 'title'));
    }

    public function test_blog_settings_and_visibility(): void
    {
        $this->getJson('/api/web/blogs/settings')->assertOk()
            ->assertJsonPath('data.blogTitle', 'Blog')->assertJsonPath('data.blogUrl', '/blog/')->assertJsonPath('data.isVisible', true);

        $this->request('/api/dashboard/blogs/settings');
        $saved = app(BlogPostController::class)->saveSettings($this->request('/api/dashboard/blogs/settings', [
            'blogTitle' => 'News', 'blogDescription' => 'Our news', 'blogUrl' => 'hello/blog', 'excludeStoreName' => true,
            'disqusEnabled' => true, 'disqusShortname' => 'alpha',
        ]));
        $this->assertSame(200, $saved->status(), $saved->getContent());
        $this->assertSame('/hello/blog/', $saved->getData(true)['data']['blogUrl']);

        $noName = app(BlogPostController::class)->saveSettings($this->request('/api/dashboard/blogs/settings', ['disqusEnabled' => true, 'disqusShortname' => '']));
        $this->assertSame(422, $noName->status());

        $this->blogStore(['title' => 'Hidden soon', 'body' => 'x', 'isDraft' => 'false']);
        // The list page's "Blog visibility" toggle sends only isVisible.
        app(BlogPostController::class)->saveSettings($this->request('/api/dashboard/blogs/settings', ['isVisible' => false]));
        $this->getJson('/api/web/blogs/settings')->assertOk()->assertJsonPath('data.isVisible', false)->assertJsonPath('data.blogTitle', 'News');
        $this->getJson('/api/web/blogs/blog-posts')->assertNotFound();
        $this->getJson('/api/web/blogs/blog-posts/hidden-soon')->assertNotFound();
        $this->getJson('/api/web/blogs/post-by-url?url=/blog/hidden-soon/')->assertNotFound();

        $this->request('/api/dashboard/blogs/get-blog');
        $this->assertSame(1, app(BlogPostController::class)->index(request())->getData(true)['pagination']['total'], 'The dashboard still lists the posts.');
    }

    // -------------------------------------------------------------- helpers

    private function blogStore(array $data)
    {
        return app(BlogPostController::class)->store($this->request('/api/dashboard/blogs/add-blog', $data));
    }

    private function blogUpdate(int $id, array $data)
    {
        return app(BlogPostController::class)->update($this->request("/api/dashboard/blogs/update-blog/{$id}", $data), $id);
    }

    private function createPage(array $data)
    {
        return app(WebPageController::class)->store($this->request(data: $data));
    }

    private function generated(array $data): string
    {
        return app(WebPageController::class)->generateUrl($this->request(data: $data))->getData(true)['data']['slugWithUrl'];
    }

    private function request(string $uri = '/api/dashboard/webpages', array $data = []): Request
    {
        $request = Request::create($uri, 'POST', $data);
        $request->headers->set('Accept', 'application/json');
        $request->attributes->set('resolved_store', $this->store);
        $request->attributes->set('tenant_store', (object) ['id' => self::STORE_ID]);
        $this->app->instance('request', $request);

        return $request;
    }

    private function page(string $name, string $url, array $more = []): WebPage
    {
        return WebPage::create($more + ['store_id' => self::STORE_ID, 'page_name' => $name, 'slugWithUrl' => $url, 'page_type' => '1', 'is_page_visible' => 1]);
    }

    private function product(string $sku, string $url, array $more = []): int
    {
        $id = DB::table('products')->insertGetId($more + ['store_id' => self::STORE_ID, 'name' => $sku, 'sku' => $sku, 'price' => 10, 'visible_on_storefront' => 1, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('product_seo')->insert(['store_id' => self::STORE_ID, 'product_id' => $id, 'product_url' => $url, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function category(string $name, string $slug, ?int $parent = null): int
    {
        return DB::table('categories')->insertGetId(['store_id' => self::STORE_ID, 'name' => $name, 'slug' => $slug, 'description' => $name, 'parent_id' => $parent, 'channel' => 'web', 'is_visible' => 1, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function display(array $display): void
    {
        DB::table('store_settings')->updateOrInsert(['store_id' => self::STORE_ID], ['display' => json_encode($display), 'created_at' => now(), 'updated_at' => now()]);
    }

    private function signIn(): void
    {
        $id = DB::table('users')->insertGetId(['name' => 'Shopper', 'email' => uniqid() . '@example.test', 'password' => 'x', 'created_at' => now(), 'updated_at' => now()]);
        Sanctum::actingAs((new User())->setConnection('tenant')->newQuery()->findOrFail($id));
    }
}
