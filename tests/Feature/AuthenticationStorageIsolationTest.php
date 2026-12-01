<?php

namespace Tests\Feature;

use App\Models\CentralUser;
use App\Models\Cart;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\Order;
use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Services\CartContextService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AuthenticationStorageIsolationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        foreach (['central', 'tenant', 'mysql'] as $connection) {
            config(["database.connections.{$connection}" => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'foreign_key_constraints' => true,
            ]]);
            DB::purge($connection);
        }

        $this->createAuthTables('central');
        $this->createAuthTables('tenant');
        Schema::connection('tenant')->create('customers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->string('first_name')->nullable();
            $table->string('last_name')->nullable();
            $table->string('email')->nullable();
            $table->timestamps();
        });
        Schema::connection('tenant')->create('customer_addresses', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('customer_id');
            $table->string('address_line_1')->nullable();
            $table->timestamps();
        });
        Schema::connection('tenant')->create('carts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('product_id')->nullable();
            $table->integer('quantity')->default(1);
            $table->string('quote_token')->nullable();
            $table->boolean('isdraftcart')->default(false);
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::connection('tenant')->create('user_cart_contexts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('session_id')->nullable();
            $table->string('quote_token')->nullable();
            $table->timestamps();
        });
        Schema::connection('tenant')->create('orders', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->string('email')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function test_tenant_user_auth_preserves_customer_cart_order_quote_and_address_links(): void
    {
        request()->attributes->set('tenant_store', (object) ['id' => 701]);
        $customer = Customer::create([
            'store_id' => 701,
            'first_name' => 'Tenant',
            'email' => 'buyer@example.test',
        ]);
        $tenantUser = User::on('tenant')->create([
            'store_id' => 701,
            'customer_id' => $customer->id,
            'name' => 'Tenant Buyer',
            'email' => 'buyer@example.test',
            'password' => 'tenant-password',
            'userRole' => 2,
        ]);

        $customer->refresh();
        $this->assertSame('tenant', $tenantUser->getConnectionName());
        $this->assertSame(2, (int) $tenantUser->userRole);
        $this->assertTrue(Hash::check('tenant-password', $tenantUser->password));
        $this->assertSame($customer->id, $tenantUser->customer->id);
        $this->assertSame($tenantUser->id, $customer->user->id);

        User::on('tenant')->create([
            'store_id' => 702,
            'name' => 'Other Store Buyer',
            'email' => 'buyer@example.test',
            'password' => 'other-tenant-password',
            'userRole' => 2,
        ]);
        $this->assertSame(701, (int) User::on('tenant')
            ->where('email', 'buyer@example.test')->where('store_id', 701)->value('store_id'));

        $cart = Cart::create([
            'store_id' => 701,
            'user_id' => $tenantUser->id,
            'product_id' => 23,
            'quantity' => 2,
            'quote_token' => 'quote-701',
            'isdraftcart' => true,
        ]);
        $order = Order::create([
            'store_id' => 701,
            'user_id' => $tenantUser->id,
            'customer_id' => $customer->id,
            'email' => $customer->email,
        ]);
        $address = CustomerAddress::create([
            'customer_id' => $customer->id,
            'address_line_1' => '1 Tenant Way',
        ]);
        \App\Models\UserCartContext::create([
            'store_id' => 701,
            'user_id' => $tenantUser->id,
            'quote_token' => 'quote-701',
        ]);

        $this->assertSame($tenantUser->id, $cart->user->id);
        $this->assertSame($customer->id, $order->customer->id);
        $this->assertSame($tenantUser->id, $order->user->id);
        $this->assertSame($customer->id, $address->customer->id);
        $this->assertSame('quote-701', app(CartContextService::class)
            ->getCurrentQuoteToken(701, $tenantUser));
    }

    public function test_central_and_tenant_user_tokens_are_isolated_by_request_context(): void
    {
        request()->attributes->set('tenant_store', (object) ['id' => 702]);
        $tenantUser = User::on('tenant')->create([
            'store_id' => 702,
            'name' => 'Tenant User',
            'email' => 'same@example.test',
            'password' => 'tenant-password',
            'userRole' => 2,
        ]);
        $centralUser = CentralUser::create([
            'name' => 'Central Staff',
            'email' => 'same@example.test',
            'password' => 'central-password',
            'userRole' => 3,
        ]);
        $this->assertSame('central', $centralUser->getConnectionName());
        $this->assertTrue(Hash::check('central-password', $centralUser->password));

        $tenantToken = $tenantUser->createToken('customerToken')->plainTextToken;
        $centralToken = $centralUser->createToken('dashboard')->plainTextToken;

        $this->assertSame(1, DB::connection('tenant')->table('personal_access_tokens')->count());
        $this->assertSame(1, DB::connection('central')->table('personal_access_tokens')->count());

        $request = request()->create('/api/web/customer/profile');
        $request->attributes->set('tenant_store', (object) ['id' => 702]);
        $this->app->instance('request', $request);
        $this->assertNotNull(PersonalAccessToken::findToken($tenantToken));
        $this->assertNull(PersonalAccessToken::findToken($centralToken));

        $request = request()->create('/api/user/logout');
        $request->attributes->set('tenant_store', (object) ['id' => 702]);
        $this->app->instance('request', $request);
        $this->assertNotNull(PersonalAccessToken::findToken($tenantToken));
        $this->assertNull(PersonalAccessToken::findToken($centralToken));

        $request = request()->create('/api/dashboard/profile');
        $request->attributes->set('tenant_store', (object) ['id' => 702]);
        $this->app->instance('request', $request);
        $this->assertSame('central', (new User())->getConnectionName());
        $this->assertNotNull(PersonalAccessToken::findToken($centralToken));
        $this->assertNull(PersonalAccessToken::findToken($tenantToken));
    }

    public function test_customers_remain_domain_models_and_do_not_receive_a_separate_auth_store(): void
    {
        $customer = new Customer();

        $this->assertSame('tenant', $customer->getConnectionName());
        $this->assertFalse(method_exists($customer, 'createToken'));
        $this->assertSame(User::class, get_class($customer->user()->getRelated()));
        $this->assertFalse(Schema::connection('tenant')->hasTable('customer_access_tokens'));
        $this->assertFalse(Schema::connection('tenant')->hasTable('customer_password_reset_tokens'));
        $this->assertSame(User::class, config('auth.providers.users.model'));
        $this->assertArrayNotHasKey('customers', config('auth.providers'));
    }

    private function createAuthTables(string $connection): void
    {
        Schema::connection($connection)->create('users', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->unsignedBigInteger('store_id')->nullable();
            $table->string('name');
            $table->string('email');
            $table->string('password');
            $table->unsignedTinyInteger('userRole')->default(2);
            $table->timestamps();
        });
        Schema::connection($connection)->create('personal_access_tokens', function (Blueprint $table) {
            $table->id();
            $table->morphs('tokenable');
            $table->string('name');
            $table->string('token', 64)->unique();
            $table->text('abilities')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });
    }
}
