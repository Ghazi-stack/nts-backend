<?php

namespace App\Services;

/** Public DNS records and SSL certificate of a store's domain. Reads only. */
class DomainStatus
{
    private const TYPES = ['A' => DNS_A, 'AAAA' => DNS_AAAA, 'CNAME' => DNS_CNAME, 'MX' => DNS_MX, 'TXT' => DNS_TXT, 'NS' => DNS_NS];

    /** The host of a store URL when it is a public domain name, else null. */
    public static function host(?string $baseUrl): ?string
    {
        $host = strtolower((string) parse_url((string) $baseUrl, PHP_URL_HOST));

        return preg_match('/\A(?=.{4,253}\z)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]*[a-z0-9]\z/', $host) ? $host : null;
    }

    /** @return list<array{type: string, name: string, value: string, priority: ?int, ttl: int}> */
    public function records(string $host): array
    {
        $records = [];
        foreach (self::TYPES as $type => $constant) {
            foreach (@dns_get_record($host, $constant) ?: [] as $record) {
                if (($record['type'] ?? null) !== $type) {
                    continue;
                }
                $records[] = [
                    'type'     => $type,
                    'name'     => $record['host'],
                    'value'    => (string) ($record['ip'] ?? $record['ipv6'] ?? $record['target'] ?? $record['txt'] ?? ''),
                    'priority' => isset($record['pri']) ? (int) $record['pri'] : null,
                    'ttl'      => (int) ($record['ttl'] ?? 0),
                ];
            }
        }

        return $records;
    }

    /** @return array{status: string, issuer: ?string, validFrom: ?string, validTo: ?string} */
    public function certificate(string $host): array
    {
        $none = ['status' => 'unavailable', 'issuer' => null, 'validFrom' => null, 'validTo' => null];
        // The merchant types the domain: never connect to a private address.
        $ip = collect(@gethostbynamel($host) ?: [])
            ->first(fn ($ip) => filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE));
        if (!$ip) {
            return $none;
        }

        // Read the certificate even when it is expired or for another name.
        $context = stream_context_create(['ssl' => [
            'capture_peer_cert' => true, 'verify_peer' => false, 'verify_peer_name' => false, 'SNI_enabled' => true, 'peer_name' => $host,
        ]]);
        $socket = @stream_socket_client("ssl://{$ip}:443", $code, $error, 6, STREAM_CLIENT_CONNECT, $context);
        if (!$socket) {
            return $none;
        }
        $certificate = openssl_x509_parse(stream_context_get_params($socket)['options']['ssl']['peer_certificate'] ?? '') ?: [];
        fclose($socket);
        if (!$certificate) {
            return $none;
        }

        $names = array_map(fn ($name) => strtolower(trim(str_replace('DNS:', '', $name))), explode(',', $certificate['extensions']['subjectAltName'] ?? ''));
        $covered = in_array($host, $names, true) || in_array('*.' . explode('.', $host, 2)[1], $names, true);

        return [
            'status'    => match (true) {
                $certificate['validTo_time_t'] < time() => 'expired',
                !$covered                               => 'wrong_domain',
                default                                 => 'active',
            },
            'issuer'    => $certificate['issuer']['O'] ?? $certificate['issuer']['CN'] ?? null,
            'validFrom' => gmdate('Y-m-d\TH:i:s\Z', $certificate['validFrom_time_t']),
            'validTo'   => gmdate('Y-m-d\TH:i:s\Z', $certificate['validTo_time_t']),
        ];
    }
}
