<?php

namespace Tests\Feature\Mysql;

use App\Models\ShippingMethod;
use App\Models\ShippingZone;
use App\Services\Shipping\ShippingMethodManager;
use App\Services\Shipping\ShippingMethodRuleException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PDO;
use Tests\Support\MysqlIntegrationTestCase;

/**
 * Concurrent deletion of the last two methods of a type (MySQL 8.4, InnoDB
 * row locks): a delete waits for the zone lock held by another request, and
 * once that request has removed one of the two methods, the remaining one is
 * protected.
 *
 * @group mysql
 */
class ShippingMethodDeletionLockTest extends MysqlIntegrationTestCase
{
    public function test_a_concurrent_delete_cannot_remove_the_last_method_of_a_type(): void
    {
        $zone = ShippingZone::create([
            'store_id' => 4, 'name' => 'United States', 'zone_type' => 'country',
            'countries' => ['US'], 'is_active' => true, 'sort_order' => 0,
        ]);
        $manager = app(ShippingMethodManager::class);
        $this->assertSame(5, $manager->ensureDefaults($zone));
        $first = ShippingMethod::where('shipping_zone_id', $zone->id)->where('method_type', 'flat_rate')->firstOrFail();
        $second = $manager->duplicate($first);

        // "Request B" holds the zone lock.
        $config = DB::connection('tenant')->getConfig();
        $other = new PDO(
            "mysql:host={$config['host']};port={$config['port']};dbname={$config['database']}",
            $config['username'], $config['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        $other->beginTransaction();
        $other->prepare('SELECT id FROM shipping_zones WHERE id = ? FOR UPDATE')->execute([$zone->id]);

        // "Request A" must wait for it (here: time out) instead of counting.
        DB::connection('tenant')->statement('SET SESSION innodb_lock_wait_timeout = 1');
        try {
            $manager->delete($first);
            $this->fail('The delete did not wait for the zone lock.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('Lock wait timeout', $e->getMessage());
        }

        // Request B deletes the other flat rate and commits.
        $other->prepare('DELETE FROM shipping_methods WHERE id = ?')->execute([$second->id]);
        $other->commit();

        // Request A now sees the remaining one as the last of its type.
        try {
            $manager->delete($first);
            $this->fail('The last flat rate method was deleted.');
        } catch (ShippingMethodRuleException $e) {
            $this->assertSame(422, $e->status());
        }
        $this->assertNotNull(ShippingMethod::find($first->id));
        $this->assertSame(1, ShippingMethod::where('shipping_zone_id', $zone->id)->where('method_type', 'flat_rate')->count());
    }
}
