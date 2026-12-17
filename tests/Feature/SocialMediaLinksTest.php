<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Storefront > Social media links (dashboard + storefront endpoints).
 * Middleware (auth, store resolution, permissions) is covered elsewhere;
 * here the store comes from the storeId header fallback of current_store_id().
 */
class SocialMediaLinksTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.tenant' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('tenant');

        $migration = require database_path('migrations/tenant/2026_12_10_000002_create_social_media_links_table.php');
        $migration->up();

        $this->withoutMiddleware();
    }

    protected function tearDown(): void
    {
        DB::purge('tenant');
        parent::tearDown();
    }

    public function test_new_store_lists_all_networks_not_live(): void
    {
        $response = $this->getJson('/api/dashboard/social-media-links', ['storeId' => 100]);

        $response->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonPath('data.maxLiveLinks', 6)
            ->assertJsonCount(9, 'data.links')
            ->assertJsonPath('data.links.0', [
                'network' => 'twitter', 'name' => 'Twitter', 'url' => null, 'position' => null, 'isLive' => false,
            ])
            ->assertJsonPath('data.links.8.network', 'rss');
    }

    public function test_save_orders_live_links_first_and_renumbers_positions(): void
    {
        $response = $this->putJson('/api/dashboard/social-media-links', ['links' => [
            ['network' => 'instagram', 'url' => 'https://instagram.com/shop', 'position' => 5],
            ['network' => 'facebook', 'url' => 'https://facebook.com/shop', 'position' => 2],
            ['network' => 'youtube', 'url' => ' https://youtube.com/@shop ', 'position' => null],
        ]], ['storeId' => 100]);

        $response->assertOk()
            ->assertJsonPath('data.links.0.network', 'facebook')
            ->assertJsonPath('data.links.0.position', 1)
            ->assertJsonPath('data.links.1.network', 'instagram')
            ->assertJsonPath('data.links.1.position', 2)
            ->assertJsonPath('data.links.2.network', 'twitter')
            ->assertJsonPath('data.links.2.isLive', false);

        $youtube = collect($response->json('data.links'))->firstWhere('network', 'youtube');
        $this->assertSame('https://youtube.com/@shop', $youtube['url']);
        $this->assertFalse($youtube['isLive']);

        $this->getJson('/api/web/social-media-links', ['storeId' => 100])
            ->assertOk()
            ->assertExactJson([
                'status'  => true,
                'message' => 'Social media links retrieved successfully',
                'data'    => [
                    ['network' => 'facebook', 'name' => 'Facebook', 'url' => 'https://facebook.com/shop', 'position' => 1],
                    ['network' => 'instagram', 'name' => 'Instagram', 'url' => 'https://instagram.com/shop', 'position' => 2],
                ],
            ]);
    }

    public function test_omitted_networks_keep_their_values_and_cleared_links_are_removed(): void
    {
        $this->putJson('/api/dashboard/social-media-links', ['links' => [
            ['network' => 'facebook', 'url' => 'https://facebook.com/shop', 'position' => 1],
            ['network' => 'pinterest', 'url' => 'https://pinterest.com/shop', 'position' => 2],
        ]], ['storeId' => 100])->assertOk();

        // Move pinterest first; facebook is not sent and stays live.
        $this->putJson('/api/dashboard/social-media-links', ['links' => [
            ['network' => 'pinterest', 'position' => 1],
        ]], ['storeId' => 100])->assertOk();

        // Tie on position 1: catalog order decides (facebook before pinterest).
        $live = $this->getJson('/api/web/social-media-links', ['storeId' => 100])->json('data');
        $this->assertSame(['facebook', 'pinterest'], array_column($live, 'network'));

        $this->putJson('/api/dashboard/social-media-links', ['links' => [
            ['network' => 'facebook', 'url' => null, 'position' => null],
        ]], ['storeId' => 100])->assertOk();

        $this->assertSame(0, DB::connection('tenant')->table('social_media_links')->where('network', 'facebook')->count());
        $live = $this->getJson('/api/web/social-media-links', ['storeId' => 100])->json('data');
        $this->assertSame([['network' => 'pinterest', 'name' => 'Pinterest', 'url' => 'https://pinterest.com/shop', 'position' => 1]], $live);
    }

    public function test_at_most_six_links_can_be_live(): void
    {
        $links = [];
        foreach (['twitter', 'facebook', 'pinterest', 'youtube', 'instagram', 'linkedin', 'tumblr'] as $i => $network) {
            $links[] = ['network' => $network, 'url' => "https://{$network}.com/shop", 'position' => min($i + 1, 6)];
        }

        $this->putJson('/api/dashboard/social-media-links', ['links' => $links], ['storeId' => 100])
            ->assertStatus(422)
            ->assertJsonPath('status', false)
            ->assertJsonValidationErrors(['links']);

        $this->assertSame(0, DB::connection('tenant')->table('social_media_links')->count());
    }

    public function test_validation_rejects_bad_input(): void
    {
        $this->putJson('/api/dashboard/social-media-links', ['links' => [
            ['network' => 'myspace', 'url' => 'https://myspace.com/x'],
            ['network' => 'facebook', 'url' => 'javascript:alert(1)'],
            ['network' => 'twitter', 'url' => 'https://x.com/shop', 'position' => 7],
        ]], ['storeId' => 100])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['links.0.network', 'links.1.url', 'links.2.position']);

        $this->putJson('/api/dashboard/social-media-links', ['links' => [
            ['network' => 'facebook', 'url' => 'https://facebook.com/a'],
            ['network' => 'facebook', 'url' => 'https://facebook.com/b'],
        ]], ['storeId' => 100])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['links.0.network']);

        $this->putJson('/api/dashboard/social-media-links', ['links' => [
            ['network' => 'linkedin', 'position' => 1],
        ]], ['storeId' => 100])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['links.0.url']);

        $this->putJson('/api/dashboard/social-media-links', [], ['storeId' => 100])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['links']);
    }

    public function test_stores_are_isolated(): void
    {
        $this->putJson('/api/dashboard/social-media-links', ['links' => [
            ['network' => 'facebook', 'url' => 'https://facebook.com/a', 'position' => 1],
        ]], ['storeId' => 100])->assertOk();

        $this->getJson('/api/web/social-media-links', ['storeId' => 200])
            ->assertOk()
            ->assertJsonPath('data', []);
        $this->getJson('/api/dashboard/social-media-links', ['storeId' => 200])
            ->assertJsonPath('data.links.1.url', null);
    }

    public function test_migration_is_safe_to_run_twice(): void
    {
        $migration = require database_path('migrations/tenant/2026_12_10_000002_create_social_media_links_table.php');
        $migration->up();

        $this->assertTrue(Schema::connection('tenant')->hasTable('social_media_links'));
    }
}
