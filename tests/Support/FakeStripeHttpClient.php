<?php

namespace Tests\Support;

use Stripe\HttpClient\ClientInterface;

/**
 * In-memory Stripe HTTP client for tests. The real Stripe SDK builds and
 * parses every request; only the network hop is replaced. Unknown routes
 * return a Stripe "resource_missing" error, so no test reaches Stripe.
 */
class FakeStripeHttpClient implements ClientInterface
{
    /** @var array<int, array{method:string, path:string, headers:array, params:array}> */
    public array $requests = [];

    /** @var array<string, array<int, array{0:array,1:int,2:array}>> */
    private array $routes = [];

    /**
     * Register a response. Re-registering a route replaces its previous
     * response, so a test can change what Stripe answers between requests.
     */
    public function on(string $method, string $path, array $body, int $status = 200, array $headers = []): self
    {
        $this->routes[strtoupper($method) . ' ' . $path] = [[$body, $status, $headers]];

        return $this;
    }

    public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
    {
        $path = (string) parse_url($absUrl, PHP_URL_PATH);
        $key = strtoupper($method) . ' ' . $path;
        $this->requests[] = [
            'method' => strtoupper($method),
            'path' => $path,
            'headers' => $headers,
            'params' => is_array($params) ? $params : [],
        ];

        [$body, $status, $headers] = $this->routes[$key][0] ?? [[
            'error' => [
                'type' => 'invalid_request_error',
                'code' => 'resource_missing',
                'message' => "No such resource: {$path}",
            ],
        ], 404, []];

        return [json_encode($body), $status, array_merge(['content-type' => 'application/json', 'request-id' => 'req_fake'], $headers)];
    }

    public function stripeAccountHeaderFor(int $index): ?string
    {
        foreach ($this->requests[$index]['headers'] ?? [] as $header) {
            if (stripos($header, 'Stripe-Account:') === 0) {
                return trim(substr($header, strlen('Stripe-Account:')));
            }
        }

        return null;
    }

    public function authorizationFor(int $index): ?string
    {
        foreach ($this->requests[$index]['headers'] ?? [] as $header) {
            if (stripos($header, 'Authorization:') === 0) {
                return trim(substr($header, strlen('Authorization:')));
            }
        }

        return null;
    }
}
