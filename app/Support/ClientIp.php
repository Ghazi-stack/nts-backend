<?php

namespace App\Support;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * The IP address (and country) that really placed an order: taken from the
 * connection, never from the request body when the connection shows it.
 *
 * Behind a reverse proxy the connection is the proxy: a private/loopback
 * peer's X-Forwarded-For (its last entry, the one that proxy wrote) and
 * Cloudflare's CF-Connecting-IP are used, and only from those peers, so a
 * direct client cannot forge them.
 */
final class ClientIp
{
    /** https://www.cloudflare.com/ips/ */
    private const CLOUDFLARE = [
        '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18',
        '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17',
        '162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
        '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32',
        '2a06:98c0::/29', '2c0f:f248::/32',
    ];

    /**
     * @param  string|null  $claimedIp       ipAddress of the request body
     * @param  string|null  $claimedCountry  orderPlaceCountry of the request body
     * @return array{ip: ?string, country: ?string}
     */
    public static function forOrder(Request $request, ?string $claimedIp, ?string $claimedCountry): array
    {
        $peer = $request->ip();
        $ip = $peer;

        if (!self::isPublic($ip)) {
            $forwarded = array_map('trim', explode(',', (string) $request->headers->get('X-Forwarded-For')));
            $last = end($forwarded);
            $ip = self::isPublic($last) ? $last : null;
        }

        $country = null;
        if ($ip !== null && IpUtils::checkIp($ip, self::CLOUDFLARE)) {
            $visitor = $request->headers->get('CF-Connecting-IP');
            $ip = self::isPublic($visitor) ? $visitor : $ip;
            $cfCountry = strtoupper((string) $request->headers->get('CF-IPCountry'));
            $country = preg_match('/^[A-Z]{2}$/', $cfCountry) && $cfCountry !== 'XX' ? $cfCountry : null;
        }

        // Local development or an unknown proxy: nothing better than the body.
        if ($ip === null) {
            return ['ip' => $claimedIp ?: $peer, 'country' => $claimedCountry];
        }
        if ($country !== null) {
            return ['ip' => $ip, 'country' => $country];
        }

        // The body's country belongs to the body's IP: kept when that is this
        // connection's (or cannot be compared: IPv4 against IPv6).
        $comparable = filter_var($claimedIp, FILTER_VALIDATE_IP)
            && str_contains((string) $claimedIp, ':') === str_contains($ip, ':');

        return [
            'ip'      => $ip,
            'country' => $comparable && @inet_pton((string) $claimedIp) !== @inet_pton($ip) ? null : $claimedCountry,
        ];
    }

    private static function isPublic(mixed $ip): bool
    {
        return is_string($ip)
            && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }
}
