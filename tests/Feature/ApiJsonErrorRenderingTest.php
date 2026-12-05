<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Audit §9 finding 16: api/* errors are JSON even without
 * `Accept: application/json` (no redirect to a missing `login` route, no
 * HTML or redirect for validation failures).
 */
class ApiJsonErrorRenderingTest extends TestCase
{
    public function test_unauthenticated_api_request_without_accept_header_is_a_401_json(): void
    {
        foreach (['/api/2fa/status' => 'get', '/api/dashboard/admin/logout' => 'post'] as $url => $method) {
            $response = $this->{$method}($url);

            $response->assertStatus(401);
            $this->assertStringContainsString('application/json', (string) $response->headers->get('Content-Type'));
            $response->assertExactJson(['message' => 'Unauthenticated.']);
        }
    }

    public function test_api_validation_failure_without_accept_header_is_a_422_json(): void
    {
        $response = $this->post('/api/2fa/verify', []);

        $response->assertStatus(422);
        $this->assertStringContainsString('application/json', (string) $response->headers->get('Content-Type'));
        $response->assertJsonStructure(['message', 'errors' => ['pending_token', 'code']]);
    }

    public function test_unknown_api_route_without_accept_header_is_a_404_json(): void
    {
        $response = $this->get('/api/this-route-does-not-exist');

        $response->assertStatus(404);
        $this->assertStringContainsString('application/json', (string) $response->headers->get('Content-Type'));
    }
}
