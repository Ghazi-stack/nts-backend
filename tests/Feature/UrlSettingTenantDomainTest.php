<?php

namespace Tests\Feature;

use App\Http\Controllers\api\Admin\UrlSettingController;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionMethod;
use Tests\TestCase;

class UrlSettingTenantDomainTest extends TestCase
{
    public function test_domain_uses_resolved_central_store_instead_of_tenant_id_as_registry_id(): void
    {
        config(['database.connections.central' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('central');
        Schema::connection('central')->create('stores', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->unsignedBigInteger('legacy_store_id')->nullable();
            $table->string('base_url')->nullable();
        });
        DB::connection('central')->table('stores')->insert([
            ['id' => 10, 'name' => 'Current store', 'legacy_store_id' => 900, 'base_url' => 'current.example.test'],
            ['id' => 900, 'name' => 'Unrelated store', 'legacy_store_id' => null, 'base_url' => 'unrelated.example.test'],
        ]);

        $request = Request::create('/api/dashboard/url-settings');
        $request->attributes->set('resolved_store', (object) [
            'id' => 10,
            'legacy_store_id' => 900,
            'base_url' => null,
        ]);
        $this->app->instance('request', $request);

        $method = new ReflectionMethod(UrlSettingController::class, 'getDomain');
        $method->setAccessible(true);
        $this->assertSame('https://current.example.test', $method->invoke(app(UrlSettingController::class)));
    }
}
