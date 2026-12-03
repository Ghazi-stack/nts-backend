<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderNote;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * ECOMAPI-12: on api/dashboard/* the User model defaults to the central
 * database. Shopper relations (order, note, ... user_id) must still resolve
 * the tenant shopper, never a central staff account that shares the ID.
 */
class TenantUserRelationsTest extends TestCase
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

        foreach (['central', 'tenant'] as $connection) {
            Schema::connection($connection)->create('users', function (Blueprint $table) {
                $table->id();
                $table->string('name');
                $table->string('email');
            });
        }
        Schema::connection('tenant')->create('order_notes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->text('note')->nullable();
            $table->timestamps();
        });

        // Same primary key, different people.
        DB::connection('central')->table('users')->insert(['id' => 1, 'name' => 'Staff', 'email' => 'staff@platform.test']);
        DB::connection('tenant')->table('users')->insert(['id' => 1, 'name' => 'Shopper', 'email' => 'shopper@store.test']);

        $this->app->instance('request', Request::create('/api/dashboard/orders/notes/1'));
    }

    public function test_dashboard_reads_resolve_the_tenant_shopper(): void
    {
        $note = new OrderNote(['user_id' => 1]);
        $this->assertSame('shopper@store.test', $note->user->email);

        $order = new Order();
        $order->user_id = 1;
        $this->assertSame('tenant', $order->user()->getRelated()->getConnectionName());
        $this->assertSame('shopper@store.test', $order->user->email);
    }

    public function test_eager_loading_also_uses_the_tenant_connection(): void
    {
        DB::connection('tenant')->table('order_notes')->insert(['id' => 5, 'user_id' => 1, 'note' => 'hi']);

        $note = OrderNote::with('user')->findOrFail(5);

        $this->assertSame('Shopper', $note->user->name);
    }
}
