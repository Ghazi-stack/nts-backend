<?php

namespace Tests\Feature;

use Database\Seeders\DefaultMiscellaneousSettingsSeeder;
use Database\Seeders\DefaultUrlSettingsSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DefaultMiscellaneousSettingsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.connections.central' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.connections.tenant' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        ]);
        DB::purge('central');
        DB::purge('tenant');

        Schema::connection('central')->create('users', function (Blueprint $table) {
            $table->id();
            $table->string('email')->nullable();
        });
        Schema::connection('central')->create('stores', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('legacy_store_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
        });
        Schema::connection('tenant')->create('store_settings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->json('miscellaneous')->nullable();
            $table->timestamps();
        });
        Schema::connection('tenant')->create('url_settings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->string('entity_type');
            $table->string('format_type')->nullable();
            $table->text('custom_format')->nullable();
            $table->timestamps();
            $table->unique(['store_id', 'entity_type']);
        });
    }

    protected function tearDown(): void
    {
        DB::purge('tenant');
        DB::purge('central');
        parent::tearDown();
    }

    public function test_new_settings_receive_all_defaults_and_owner_email(): void
    {
        $this->owner(100, 8, 'owner-a@example.test');

        $result = app(DefaultMiscellaneousSettingsSeeder::class)->run(100);

        $this->assertSame(DefaultMiscellaneousSettingsSeeder::CREATED, $result);
        $settings = $this->miscellaneous(100);
        $this->assertSame('7', $settings['reviewEmailDays']);
        $this->assertSame('100', $settings['startingOrderNumber']);
        $this->assertSame('owner-a@example.test', $settings['administratorEmail']);
        $this->assertSame('owner-a@example.test', $settings['invoiceEmailRecipient']);
        $this->assertSame('owner-a@example.test', $settings['convertedCartRecipient']);
        $this->assertCount(19, $settings);
    }

    public function test_miscellaneous_and_url_defaults_initialize_for_the_same_tenant(): void
    {
        $this->owner(100, 8, 'owner-a@example.test');

        app(DefaultMiscellaneousSettingsSeeder::class)->run(100);
        $urlResult = app(DefaultUrlSettingsSeeder::class)->run(100);

        $this->assertSame('100', $this->miscellaneous(100)['startingOrderNumber']);
        $this->assertSame(['product', 'category', 'webpage'], $urlResult['inserted']);
        $this->assertSame(3, DB::connection('tenant')->table('url_settings')->where('store_id', 100)->count());
    }

    public function test_missing_starting_order_number_is_added_without_losing_existing_keys(): void
    {
        $this->owner(100, 8, 'owner-a@example.test');
        $this->existing(100, [
            'customKey' => ['nested' => 'kept'],
            'administratorEmail' => 'manual@example.test',
            'explicitFalse' => false,
            'explicitZero' => 0,
            'explicitEmpty' => '',
        ]);

        $result = app(DefaultMiscellaneousSettingsSeeder::class)->run(100);

        $settings = $this->miscellaneous(100);
        $this->assertSame(DefaultMiscellaneousSettingsSeeder::UPDATED, $result);
        $this->assertSame('100', $settings['startingOrderNumber']);
        $this->assertSame(['nested' => 'kept'], $settings['customKey']);
        $this->assertSame('manual@example.test', $settings['administratorEmail']);
        $this->assertSame('owner-a@example.test', $settings['invoiceEmailRecipient']);
        $this->assertFalse($settings['explicitFalse']);
        $this->assertSame(0, $settings['explicitZero']);
        $this->assertSame('', $settings['explicitEmpty']);
    }

    public function test_custom_starting_order_number_and_existing_email_values_are_preserved(): void
    {
        $this->owner(100, 8, 'owner-a@example.test');
        $this->existing(100, [
            'startingOrderNumber' => '9000',
            'administratorEmail' => 'admin-manual@example.test',
            'invoiceEmailRecipient' => 'invoice-manual@example.test',
            'convertedCartRecipient' => 'converted-manual@example.test',
            'custom' => true,
        ]);

        app(DefaultMiscellaneousSettingsSeeder::class)->run(100);
        $settings = $this->miscellaneous(100);

        $this->assertSame('9000', $settings['startingOrderNumber']);
        $this->assertSame('admin-manual@example.test', $settings['administratorEmail']);
        $this->assertSame('invoice-manual@example.test', $settings['invoiceEmailRecipient']);
        $this->assertSame('converted-manual@example.test', $settings['convertedCartRecipient']);
        $this->assertTrue($settings['custom']);
    }

    public function test_each_tenant_uses_only_its_own_store_owner_email(): void
    {
        $this->owner(100, 8, 'owner-a@example.test');
        $this->owner(200, 9, 'owner-b@example.test');
        $seeder = app(DefaultMiscellaneousSettingsSeeder::class);

        $seeder->run(100);
        $seeder->run(200);

        $this->assertSame('owner-a@example.test', $this->miscellaneous(100)['administratorEmail']);
        $this->assertSame('owner-b@example.test', $this->miscellaneous(200)['administratorEmail']);
    }

    public function test_missing_or_invalid_owner_email_initializes_email_defaults_as_empty_strings(): void
    {
        $this->owner(100, 8, '');

        app(DefaultMiscellaneousSettingsSeeder::class)->run(100);
        $settings = $this->miscellaneous(100);

        $this->assertSame('', $settings['administratorEmail']);
        $this->assertSame('', $settings['invoiceEmailRecipient']);
        $this->assertSame('', $settings['convertedCartRecipient']);
    }

    public function test_repeated_initialization_does_not_change_values_or_create_duplicate_rows(): void
    {
        $this->owner(100, 8, 'owner-a@example.test');
        $seeder = app(DefaultMiscellaneousSettingsSeeder::class);

        $seeder->run(100);
        DB::connection('tenant')->table('store_settings')->where('store_id', 100)->update([
            'miscellaneous' => json_encode(array_merge($this->miscellaneous(100), ['administratorEmail' => 'changed@example.test'])),
        ]);
        $before = $this->miscellaneous(100);

        $this->assertSame(DefaultMiscellaneousSettingsSeeder::EXISTS, $seeder->run(100));
        $this->assertSame($before, $this->miscellaneous(100));
        $this->assertSame(1, DB::connection('tenant')->table('store_settings')->where('store_id', 100)->count());
    }

    public function test_missing_miscellaneous_json_is_initialized_without_replacing_other_settings(): void
    {
        $this->owner(100, 8, 'owner-a@example.test');
        DB::connection('tenant')->table('store_settings')->insert([
            'store_id' => 100,
            'miscellaneous' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        app(DefaultMiscellaneousSettingsSeeder::class)->run(100);

        $this->assertSame('100', $this->miscellaneous(100)['startingOrderNumber']);
        $this->assertSame(1, DB::connection('tenant')->table('store_settings')->where('store_id', 100)->count());
    }

    private function owner(int $legacyStoreId, int $userId, string $email): void
    {
        DB::connection('central')->table('users')->insert(['id' => $userId, 'email' => $email]);
        DB::connection('central')->table('stores')->insert([
            'id' => $legacyStoreId + 5000,
            'legacy_store_id' => $legacyStoreId,
            'user_id' => $userId,
        ]);
    }

    /** @param array<string, mixed> $settings */
    private function existing(int $storeId, array $settings): void
    {
        DB::connection('tenant')->table('store_settings')->insert([
            'store_id' => $storeId,
            'miscellaneous' => json_encode($settings),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** @return array<string, mixed> */
    private function miscellaneous(int $storeId): array
    {
        return json_decode(
            DB::connection('tenant')->table('store_settings')->where('store_id', $storeId)->value('miscellaneous'),
            true
        );
    }
}
