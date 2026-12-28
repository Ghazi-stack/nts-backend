<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;

/**
 * Fetches product images from user-supplied locations without SSRF or path
 * traversal (ECOMAPI-13).
 *
 * Remote URLs:
 *   - http/https only, no credentials in the URL, default ports only;
 *   - every address the host resolves to must be public (no loopback,
 *     private, link-local/metadata, CGNAT or reserved ranges);
 *   - the connection is pinned to the validated address (no DNS rebinding);
 *   - TLS certificates are verified;
 *   - redirects are followed manually, each hop validated again (max 3);
 *   - the body must be an image/* response no larger than MAX_BYTES.
 *
 * Local legacy filenames are confined to public/product_images.
 */
class SafeImageFetcher
{
    public const MAX_BYTES = 10 * 1024 * 1024;

    public const MAX_REDIRECTS = 3;

    public const ALLOWED_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'avif'];

    /**
     * Downloads an image. Returns ['body' => string, 'contentType' => string]
     * or null when the URL is not allowed or the response is not a usable image.
     *
     * @return array{body: string, contentType: string}|null
     */
    public function fetch(string $url, int $timeout = 15, int $retries = 0): ?array
    {
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $target = $this->validateUrl($url);
            if ($target === null) {
                return null;
            }

            $response = Http::timeout($timeout)
                ->connectTimeout(min(5, $timeout))
                ->when($retries > 0, fn ($http) => $http->retry($retries, 300, throw: false))
                ->withHeaders(['User-Agent' => 'Mozilla/5.0', 'Accept' => 'image/*'])
                ->withOptions([
                    'verify'          => true,
                    'allow_redirects' => false,
                    'curl'            => [
                        // Connect to the address that was validated above.
                        CURLOPT_RESOLVE => [$target['host'] . ':' . $target['port'] . ':'
                            . (str_contains($target['ip'], ':') ? '[' . $target['ip'] . ']' : $target['ip'])],
                    ],
                ])
                ->get($url);

            if ($response->redirect()) {
                $location = (string) $response->header('Location');
                if ($location === '') {
                    return null;
                }
                $url = $this->absoluteUrl($url, $location);
                continue;
            }

            if (!$response->successful()) {
                return null;
            }

            $contentType = strtolower(trim(explode(';', (string) $response->header('Content-Type'))[0]));
            // An SVG can carry scripts, so it is never stored, whatever it is named.
            if (!str_starts_with($contentType, 'image/') || str_contains($contentType, 'svg')) {
                return null;
            }

            $declared = $response->header('Content-Length');
            if ($declared !== '' && is_numeric($declared) && (int) $declared > self::MAX_BYTES) {
                return null;
            }

            $body = $response->body();
            if ($body === '' || strlen($body) > self::MAX_BYTES) {
                return null;
            }

            if (preg_match('/^\s*(?:<\?xml|<!DOCTYPE|<!--|<svg)/i', substr($body, 0, 1024))) {
                return null;
            }

            return ['body' => $body, 'contentType' => $contentType];
        }

        return null; // too many redirects
    }

    /**
     * Whether $url may be fetched. Returns the pinned target or null.
     *
     * @return array{host: string, port: int, ip: string}|null
     */
    public function validateUrl(string $url): ?array
    {
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['host'])) {
            return null;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true)) {
            return null;
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        $defaultPort = $scheme === 'https' ? 443 : 80;
        $port = isset($parts['port']) ? (int) $parts['port'] : $defaultPort;
        if ($port !== $defaultPort) {
            return null;
        }

        $host = strtolower(trim($parts['host'], '[]'));
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : $this->resolveHost($host);
        if ($ips === []) {
            return null;
        }

        foreach ($ips as $ip) {
            if (!self::isPublicIp($ip)) {
                return null;
            }
        }

        return ['host' => $host, 'port' => $port, 'ip' => $ips[0]];
    }

    /**
     * Absolute path of a legacy local image inside public/product_images,
     * or null when the name escapes that folder, is not an image file or
     * does not exist.
     */
    public function localImagePath(string $relativeName): ?string
    {
        $relativeName = trim($relativeName);
        if ($relativeName === '' || str_contains($relativeName, "\0")) {
            return null;
        }

        $extension = strtolower(pathinfo($relativeName, PATHINFO_EXTENSION));
        if (!in_array($extension, self::ALLOWED_EXTENSIONS, true)) {
            return null;
        }

        $base = realpath(public_path('product_images'));
        if ($base === false) {
            return null;
        }

        $path = realpath($base . DIRECTORY_SEPARATOR . $relativeName);
        if ($path === false || !is_file($path)) {
            return null;
        }

        $base = rtrim($base, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

        return str_starts_with($path, $base) ? $path : null;
    }

    /**
     * Safe file extension for a stored image.
     */
    public static function extensionFor(?string $candidate, string $contentType = ''): string
    {
        $candidate = strtolower((string) $candidate);
        if (in_array($candidate, self::ALLOWED_EXTENSIONS, true)) {
            return $candidate;
        }

        $fromMime = strtolower(explode('+', explode('/', $contentType)[1] ?? '')[0]);
        if (in_array($fromMime, self::ALLOWED_EXTENSIONS, true)) {
            return $fromMime;
        }

        return 'jpg';
    }

    public static function isPublicIp(string $ip): bool
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $long = ip2long($ip);
            foreach ([
                ['0.0.0.0', 8], ['100.64.0.0', 10], ['127.0.0.0', 8], ['169.254.0.0', 16],
                ['192.0.0.0', 24], ['198.18.0.0', 15], ['224.0.0.0', 4], ['240.0.0.0', 4],
            ] as [$net, $bits]) {
                $mask = -1 << (32 - $bits);
                if (($long & $mask) === (ip2long($net) & $mask)) {
                    return false;
                }
            }

            return true;
        }

        $lower = strtolower($ip);
        // IPv4-mapped/compatible, loopback, link-local, unique-local, multicast.
        if (str_starts_with($lower, '::') || str_starts_with($lower, 'fe8') || str_starts_with($lower, 'fe9')
            || str_starts_with($lower, 'fea') || str_starts_with($lower, 'feb')
            || str_starts_with($lower, 'fc') || str_starts_with($lower, 'fd') || str_starts_with($lower, 'ff')) {
            return false;
        }

        return true;
    }

    /**
     * All A/AAAA addresses of $host. Overridable in tests (no real DNS).
     *
     * @return array<int, string>
     */
    protected function resolveHost(string $host): array
    {
        $ips = @gethostbynamel($host) ?: [];

        $records = @dns_get_record($host, DNS_AAAA) ?: [];
        foreach ($records as $record) {
            if (!empty($record['ipv6'])) {
                $ips[] = $record['ipv6'];
            }
        }

        return array_values(array_unique($ips));
    }

    private function absoluteUrl(string $base, string $location): string
    {
        if (preg_match('#^https?://#i', $location)) {
            return $location;
        }

        $parts = parse_url($base);
        $origin = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '');

        if (str_starts_with($location, '//')) {
            return ($parts['scheme'] ?? 'https') . ':' . $location;
        }

        if (str_starts_with($location, '/')) {
            return $origin . $location;
        }

        $dir = rtrim(dirname($parts['path'] ?? '/'), '/');

        return $origin . $dir . '/' . $location;
    }
}
