<?php

namespace Tests\Feature\Mysql;

use App\Models\CentralUser;
use App\Services\TenantCredentialResolver;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\Support\MysqlIntegrationTestCase;

/**
 * Home page carousel API (dashboard /api/dashboard/carousels/*, storefront
 * /api/web/carousels/*): one carousel per store, slides identified by ID,
 * settings (swapInterval) saved, images on persistent storage, every query
 * limited to the store of X-Store-Hash.
 *
 * @group mysql
 */
class CarouselApiTest extends MysqlIntegrationTestCase
{
    private const STORE_ID = 4;          // stores.legacy_store_id of central store 1
    private const OTHER_STORE_ID = 5;    // another store's slides in the same tenant database
    private const STORE_HASH = 'store-abcdefghijkl';
    private const BASE = '/api/dashboard/carousels';

    private string $ownerToken;
    private string $designerToken;
    private string $clerkToken;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('s3');
        config(['app.debug' => false]);

        $central = DB::connection('central');
        $ownerId = $this->centralUser('Owner', 'owner@example.test');
        $central->table('stores')->insert([
            'id' => 1, 'store_hash' => self::STORE_HASH, 'legacy_store_id' => self::STORE_ID, 'name' => 'Alpha Store',
            'user_id' => $ownerId, 'base_url' => 'https://alpha.example', 'tenant_database' => self::TENANT_DB,
            'provisioning_status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $store = $central->table('stores')->where('id', 1)->first();
        $resolver = Mockery::mock(TenantCredentialResolver::class);
        $resolver->shouldReceive('connectByStoreHash')->andReturn($store);
        $resolver->shouldReceive('disconnect')->zeroOrMoreTimes();
        $this->app->instance(TenantCredentialResolver::class, $resolver);

        $this->ownerToken = $this->tokenFor($ownerId);
        $this->designerToken = $this->tokenFor($this->staffMember('designer@example.test', ['store_design']));
        $this->clerkToken = $this->tokenFor($this->staffMember('clerk@example.test', ['add_order']));
    }

    /** List, create (multiple slides, images, settings), single slide, tenant isolation. */
    public function test_list_create_and_show(): void
    {
        // Empty carousel: same shape, default interval.
        $this->api('GET', '/get-carousel')->assertOk()
            ->assertExactJson(['status' => true, 'message' => 'Carousel items retrieved successfully', 'settings' => ['swapInterval' => 5], 'slides' => []]);

        // Another store's slide in the same tenant database is never visible.
        $foreignId = DB::table('carousels')->insertGetId(['store_id' => self::OTHER_STORE_ID, 'heading' => 'Foreign', 'order' => 1, 'created_at' => now(), 'updated_at' => now()]);

        $created = $this->api('POST', '/add-carousel', [
            'settings' => ['swapInterval' => 8],
            'slides' => [
                ['heading' => 'First', 'text' => 'Body', 'buttonText' => 'Shop', 'link' => '/sale', 'altText' => 'Sale', 'image' => UploadedFile::fake()->image('first.jpg')],
                ['heading' => 'Second', 'image' => UploadedFile::fake()->image('second.png')],
            ],
        ]);
        $created->assertStatus(201)->assertJsonPath('settings.swapInterval', 8)->assertJsonCount(2, 'slides');
        $slides = $created->json('slides');
        $this->assertSame(['First', 'Second'], array_column($slides, 'heading'));
        $this->assertSame([1, 2], array_column($slides, 'order'));
        $this->assertSame(['id', 'heading', 'text', 'buttonText', 'link', 'altText', 'image', 'order'], array_keys($slides[0]));
        $this->assertSame(['Body', 'Shop', '/sale', 'Sale'], [$slides[0]['text'], $slides[0]['buttonText'], $slides[0]['link'], $slides[0]['altText']]);
        foreach ($slides as $slide) {
            Storage::disk('s3')->assertExists($this->key($slide['image']));
        }
        // swapInterval is saved, not echoed: a plain list returns it.
        $this->assertSame(8, (int) DB::table('carousel_settings')->where('store_id', self::STORE_ID)->value('swap_interval'));
        $this->api('GET', '/get-carousel')->assertOk()->assertJsonPath('settings.swapInterval', 8)
            ->assertJsonPath('slides', $slides);
        // The storefront reads the same carousel.
        $this->getJson('/api/web/carousels/get-carousel', ['X-Store-Hash' => self::STORE_HASH])->assertOk()
            ->assertJsonPath('settings.swapInterval', 8)->assertJsonPath('slides', $slides);

        // A new slide without an order goes last.
        $this->api('POST', '/add-carousel', ['slides' => [['heading' => 'Third']]])->assertStatus(201)
            ->assertJsonPath('slides.2.heading', 'Third')->assertJsonPath('slides.2.order', 3);

        // Single slide (dashboard and storefront); missing and foreign slides are 404.
        $this->api('GET', '/get-single/' . $slides[1]['id'])->assertOk()
            ->assertJsonPath('slide', $slides[1])->assertJsonPath('settings.swapInterval', 8);
        $this->getJson('/api/web/carousels/get-single/' . $slides[0]['id'], ['X-Store-Hash' => self::STORE_HASH])->assertOk()
            ->assertJsonPath('slide.heading', 'First');
        $this->api('GET', '/get-single/999999')->assertNotFound()->assertJson(['status' => false, 'message' => 'Carousel item not found.']);
        $this->api('GET', '/get-single/' . $foreignId)->assertNotFound();
        $this->assertNotContains($foreignId, array_column($this->api('GET', '/get-carousel')->json('slides'), 'id'));

        // The old spellings are gone.
        $this->api('GET', '/get-crousel')->assertNotFound();
        $this->api('POST', '/add-crousel', ['slides' => [['heading' => 'x']]])->assertNotFound();
    }

    /** Update by ID: settings, edit, add, reorder, remove, clear fields, replace / keep / remove images. */
    public function test_update_by_slide_id(): void
    {
        $slides = $this->api('POST', '/add-carousel', ['slides' => [
            ['heading' => 'A', 'text' => 'Alpha', 'link' => '/a', 'image' => UploadedFile::fake()->image('a.jpg')],
            ['heading' => 'B', 'image' => UploadedFile::fake()->image('b.jpg')],
            ['heading' => 'C'],
        ]])->assertStatus(201)->json('slides');
        [$a, $b, $c] = $slides;
        $foreignId = DB::table('carousels')->insertGetId(['store_id' => self::OTHER_STORE_ID, 'heading' => 'Foreign', 'order' => 1, 'created_at' => now(), 'updated_at' => now()]);

        $updated = $this->api('POST', '/update-carousel/' . $a['id'], [
            'settings' => ['swapInterval' => 12],
            'slides' => [
                // Edit A: new heading, clear its text (sent empty), move it last, keep its image (none sent).
                ['id' => $a['id'], 'heading' => 'A2', 'text' => '', 'order' => 3],
                // Replace B's image.
                ['id' => $b['id'], 'image' => UploadedFile::fake()->image('b2.jpg')],
                // Add a new slide at position 1.
                ['heading' => 'New', 'order' => 1],
            ],
            'removeSlideIds' => [$c['id']],
        ]);
        $updated->assertOk()->assertJsonPath('settings.swapInterval', 12);
        $after = collect($updated->json('slides'));

        $this->assertSame(['New', 'B', 'A2'], $after->pluck('heading')->all(), 'New first, then B, A moved last; C removed.');
        $this->assertSame([1, 2, 3], $after->pluck('order')->all());
        $newA = $after->firstWhere('id', $a['id']);
        $this->assertNull($newA['text'], 'Cleared.');
        $this->assertSame('/a', $newA['link'], 'Not sent: unchanged.');
        $this->assertSame($a['image'], $newA['image'], 'No new file: image kept.');
        $newB = $after->firstWhere('id', $b['id']);
        $this->assertNotSame($b['image'], $newB['image']);
        Storage::disk('s3')->assertExists($this->key($newB['image']));
        Storage::disk('s3')->assertMissing($this->key($b['image']), 'The replaced image is removed after the commit.');
        $this->assertSame(0, DB::table('carousels')->where('id', $c['id'])->count());
        $this->assertSame(3, DB::table('carousels')->where('store_id', self::STORE_ID)->count(), 'No duplicate slides.');

        // Top-level fields edit slide {id}; removeImage clears its image.
        $this->api('POST', '/update-carousel/' . $a['id'], ['buttonText' => 'Go', 'removeImage' => 1])->assertOk();
        $this->assertSame(['Go', null], array_values((array) DB::table('carousels')->where('id', $a['id'])->first(['button_text', 'image_url'])));
        Storage::disk('s3')->assertMissing($this->key($a['image']));

        // Another store's slide: never updated or removed (404 / 422), nothing changes.
        $this->api('POST', '/update-carousel/' . $foreignId, ['heading' => 'Hacked'])->assertNotFound();
        $this->api('POST', '/update-carousel/' . $a['id'], ['slides' => [['id' => $foreignId, 'heading' => 'Hacked']]])
            ->assertStatus(422)->assertJsonValidationErrors(['slides.0.id']);
        $this->api('POST', '/update-carousel/' . $a['id'], ['removeSlideIds' => [$foreignId]])
            ->assertStatus(422)->assertJsonValidationErrors(['removeSlideIds.0']);
        $this->assertSame('Foreign', DB::table('carousels')->where('id', $foreignId)->value('heading'));
        $this->assertSame(12, (int) DB::table('carousel_settings')->where('store_id', self::STORE_ID)->value('swap_interval'));
    }

    /** Validation: 422 with errors (never 500), invalid and oversized images, nothing saved. */
    public function test_validation_errors_are_422_and_save_nothing(): void
    {
        $cases = [
            'no slides'          => [['slides' => []], 'slides'],
            'order not a number' => [['slides' => [['heading' => 'x', 'order' => 'first']]], 'slides.0.order'],
            'heading too long'   => [['slides' => [['heading' => str_repeat('h', 256)]]], 'slides.0.heading'],
            'not an image'       => [['slides' => [['image' => UploadedFile::fake()->create('doc.pdf', 10, 'application/pdf')]]], 'slides.0.image'],
            'image too large'    => [['slides' => [['image' => UploadedFile::fake()->image('big.jpg')->size(6000)]]], 'slides.0.image'],
            'swapInterval 0'     => [['settings' => ['swapInterval' => 0], 'slides' => [['heading' => 'x']]], 'settings.swapInterval'],
        ];
        foreach ($cases as $label => [$body, $field]) {
            $response = $this->api('POST', '/add-carousel', $body);
            $response->assertStatus(422)->assertJsonValidationErrors([$field])->assertJsonPath('status', false);
            $this->assertIsString($response->json('message'), $label);
        }
        $this->assertSame(0, DB::table('carousels')->count());
        $this->assertSame(0, DB::table('carousel_settings')->count());
        $this->assertSame([], Storage::disk('s3')->allFiles());

        // One invalid slide: the valid one is not saved either.
        $this->api('POST', '/add-carousel', ['slides' => [['heading' => 'ok'], ['order' => -1]]])->assertStatus(422);
        $this->assertSame(0, DB::table('carousels')->count());

        // Update validation.
        $id = $this->api('POST', '/add-carousel', ['slides' => [['heading' => 'A']]])->json('slides.0.id');
        $this->api('POST', '/update-carousel/' . $id, ['slides' => [['id' => $id, 'image' => UploadedFile::fake()->create('a.gif.exe', 5, 'application/x-msdownload')]]])
            ->assertStatus(422)->assertJsonValidationErrors(['slides.0.image']);
        $this->api('POST', '/update-carousel/' . $id, ['removeSlideIds' => 'abc'])->assertStatus(422);
    }

    /** Delete: one slide, a list, missing and foreign IDs; images removed; order stays consecutive. */
    public function test_delete_slides(): void
    {
        $slides = $this->api('POST', '/add-carousel', ['slides' => [
            ['heading' => 'A', 'image' => UploadedFile::fake()->image('a.jpg')],
            ['heading' => 'B'],
            ['heading' => 'C'],
            ['heading' => 'D'],
        ]])->json('slides');
        $foreignId = DB::table('carousels')->insertGetId(['store_id' => self::OTHER_STORE_ID, 'heading' => 'Foreign', 'order' => 1, 'created_at' => now(), 'updated_at' => now()]);

        $this->api('DELETE', '/delete-carousel/' . $slides[0]['id'])->assertOk()
            ->assertExactJson(['status' => true, 'message' => 'Carousel items deleted successfully']);
        Storage::disk('s3')->assertMissing($this->key($slides[0]['image']));

        $this->api('DELETE', '/delete-carousel/' . $slides[1]['id'] . ',' . $foreignId)->assertOk();
        $this->assertSame(1, DB::table('carousels')->where('id', $foreignId)->count(), "Another store's slide is never deleted.");
        $this->api('DELETE', '/delete-carousel/' . $foreignId)->assertNotFound()
            ->assertExactJson(['status' => false, 'message' => 'No matching carousel items found']);
        $this->api('DELETE', '/delete-carousel/999999')->assertNotFound();

        $remaining = $this->api('GET', '/get-carousel')->json('slides');
        $this->assertSame(['C', 'D'], array_column($remaining, 'heading'));
        $this->assertSame([1, 2], array_column($remaining, 'order'));
    }

    /** store_design is required (owner always allowed); no token is 401. */
    public function test_permissions(): void
    {
        $this->api('GET', '/get-carousel', [], $this->designerToken)->assertOk();
        $this->api('GET', '/get-carousel', [], $this->ownerToken)->assertOk();
        $this->api('GET', '/get-carousel', [], $this->clerkToken)->assertForbidden();
        $this->api('POST', '/add-carousel', ['slides' => [['heading' => 'x']]], $this->clerkToken)->assertForbidden();
        $this->api('DELETE', '/delete-carousel/1', [], $this->clerkToken)->assertForbidden();
        $this->withHeaders(['X-Store-Hash' => self::STORE_HASH, 'Accept' => 'application/json'])->getJson(self::BASE . '/get-carousel')->assertUnauthorized();
        $this->assertSame(0, DB::table('carousels')->count());
    }

    // ------------------------------------------------------------------

    private function api(string $method, string $path, array $data = [], ?string $token = null)
    {
        $this->app['auth']->forgetGuards();
        $headers = [
            'X-Store-Hash' => self::STORE_HASH,
            'Accept' => 'application/json',
            'Authorization' => 'Bearer ' . ($token ?? $this->designerToken),
        ];

        return $method === 'GET'
            ? $this->withHeaders($headers)->get(self::BASE . $path)
            : $this->withHeaders($headers)->call($method, self::BASE . $path, $this->withoutFiles($data), [], $this->filesOf($data), $this->transformHeadersToServerVars($headers));
    }

    /** Form fields of a request body (uploaded files removed). */
    private function withoutFiles(array $data): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            if ($value instanceof UploadedFile) {
                continue;
            }
            $out[$key] = is_array($value) ? $this->withoutFiles($value) : $value;
        }

        return $out;
    }

    /** The uploaded files of a request body, at the same keys. */
    private function filesOf(array $data): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            if ($value instanceof UploadedFile) {
                $out[$key] = $value;
            } elseif (is_array($value) && ($files = $this->filesOf($value)) !== []) {
                $out[$key] = $files;
            }
        }

        return $out;
    }

    /** The storage key of an image URL (store-scoped persistent storage). */
    private function key(string $url): string
    {
        $path = ltrim((string) parse_url($url, PHP_URL_PATH), '/');

        return (string) preg_replace('#^storage/#', '', $path);
    }

    private function centralUser(string $name, string $email, int $role = 1): int
    {
        return DB::connection('central')->table('users')->insertGetId([
            'name' => $name, 'email' => $email, 'password' => bcrypt('secret123'), 'userRole' => $role,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function staffMember(string $email, array $permissions): int
    {
        $central = DB::connection('central');
        $userId = $this->centralUser('Staff', $email, 3);
        $central->table('store_user')->insert(['store_id' => 1, 'user_id' => $userId, 'created_at' => now(), 'updated_at' => now()]);
        foreach ($permissions as $name) {
            $permissionId = $central->table('permissions')->where('name', $name)->value('id')
                ?? $central->table('permissions')->insertGetId([
                    'name' => $name, 'label' => $name, 'group' => 'store', 'slug' => 'store.' . $name,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            $central->table('user_permissions')->insert([
                'user_id' => $userId, 'permission_id' => $permissionId, 'store_id' => 1,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $userId;
    }

    private function tokenFor(int $userId): string
    {
        return CentralUser::on('central')->findOrFail($userId)->createToken('auth_token', ['*'], now()->addDay())->plainTextToken;
    }
}
