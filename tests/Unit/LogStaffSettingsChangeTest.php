<?php

namespace Tests\Unit;

use App\Http\Middleware\LogStaffSettingsChange;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Tests\TestCase;

class LogStaffSettingsChangeTest extends TestCase
{
    private function shouldLog(string $httpMethod, string $controllerMethod, JsonResponse $response): bool
    {
        $request = Request::create('/api/dashboard/test', $httpMethod);
        $action = 'App\\Http\\Controllers\\Dummy@' . $controllerMethod;
        $route = new Route([$httpMethod], 'api/dashboard/test', ['uses' => $action, 'controller' => $action]);
        $route->bind($request);
        $request->setRouteResolver(fn () => $route);

        $ref = new \ReflectionMethod(LogStaffSettingsChange::class, 'shouldLog');
        $ref->setAccessible(true);

        return $ref->invoke(new LogStaffSettingsChange(), $request, $response);
    }

    public function test_successful_change_is_logged(): void
    {
        $this->assertTrue($this->shouldLog('POST', 'saveSettings', new JsonResponse(['status' => true])));
        $this->assertTrue($this->shouldLog('PUT', 'update', new JsonResponse(['success' => true])));
        $this->assertTrue($this->shouldLog('DELETE', 'destroy', new JsonResponse(['message' => 'ok'])));
    }

    public function test_read_requests_are_not_logged(): void
    {
        $this->assertFalse($this->shouldLog('GET', 'getSettings', new JsonResponse(['status' => true])));
    }

    public function test_failed_requests_are_not_logged(): void
    {
        $this->assertFalse($this->shouldLog('POST', 'saveSettings', new JsonResponse(['status' => false])));
        $this->assertFalse($this->shouldLog('POST', 'saveSettings', new JsonResponse(['success' => false])));
        $this->assertFalse($this->shouldLog('POST', 'saveSettings', new JsonResponse(['errors' => []], 422)));
    }

    public function test_non_changing_helpers_are_not_logged(): void
    {
        foreach (['preview', 'sendTest', 'testConnection', 'testNotification', 'getQuote', 'exportRedirects', 'bulkUpdateProgress', 'cancelBulkUpdate'] as $method) {
            $this->assertFalse($this->shouldLog('POST', $method, new JsonResponse(['status' => true])), $method);
        }
    }
}
