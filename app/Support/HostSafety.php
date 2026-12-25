<?php

namespace App\Support;

class HostSafety
{
    /**
     * Reject loopback/private/link-local/reserved/CGNAT/IPv4-mapped-IPv6 targets —
     * without this, user/admin-supplied hosts are SSRF primitives against the
     * internal network or cloud metadata endpoints (169.254.169.254 / fd00::).
     */
    public static function isSafePublicHost(string $host): bool
    {
        $host = trim($host, "[] \t\n\r");
        if ($host === '' || self::isLocalHostname($host)) {
            return false;
        }

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return self::isSafePublicIp($host);
        }

        $ips = self::resolveHostIps($host);
        if ($ips === []) {
            return false;
        }

        foreach ($ips as $ip) {
            if (! self::isSafePublicIp($ip)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Validate a full URL before issuing an outbound HTTP request.
     * Enforces http/https scheme, blocks localhost/internal names and private IPs,
     * and resolves DNS (A + AAAA) outside unit tests where Http::fake() intercepts
     * synthetic .test / example.com hosts offline.
     */
    public static function isSafePublicUrl(string $url, bool $requireHttps = false): bool
    {
        $parts = parse_url($url);
        if (! is_array($parts)) {
            return false;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $allowedSchemes = $requireHttps ? ['https'] : ['http', 'https'];
        if (! in_array($scheme, $allowedSchemes, true)) {
            return false;
        }

        $host = trim((string) ($parts['host'] ?? ''), '[]');
        if ($host === '' || self::isLocalHostname($host)) {
            return false;
        }

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return self::isSafePublicIp($host);
        }

        if (function_exists('app') && app()->runningUnitTests()) {
            return true;
        }

        return self::isSafePublicHost($host);
    }

    public static function isSafePublicIp(string $ip): bool
    {
        // Reject IPv4-mapped IPv6 addresses (e.g. ::ffff:127.0.0.1 or ::ffff:7f00:1)
        // by unwrapping and validating the embedded IPv4 address.
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $packed = @inet_pton($ip);
            if ($packed === false) {
                return false;
            }
            if (substr($packed, 0, 12) === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff") {
                $v4 = inet_ntop(substr($packed, 12, 4));

                return $v4 !== false && self::isSafePublicIp($v4);
            }
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        // Reject RFC 6598 Carrier-Grade NAT (100.64.0.0/10), which PHP's flags allow.
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $long = ip2long($ip);
            if ($long !== false && ($long & 0xFFC00000) === 0x64400000) {
                return false;
            }
        }

        return true;
    }

    private static function isLocalHostname(string $host): bool
    {
        $lower = strtolower(rtrim($host, '.'));

        return $lower === 'localhost'
            || str_ends_with($lower, '.localhost')
            || str_ends_with($lower, '.local')
            || str_ends_with($lower, '.internal');
    }

    /** @return list<string> */
    private static function resolveHostIps(string $host): array
    {
        $ips = [];

        if (function_exists('dns_get_record')) {
            $records = @dns_get_record($host, DNS_A | DNS_AAAA);
            if (is_array($records)) {
                foreach ($records as $record) {
                    if (! empty($record['ip']) && is_string($record['ip'])) {
                        $ips[] = $record['ip'];
                    }
                    if (! empty($record['ipv6']) && is_string($record['ipv6'])) {
                        $ips[] = $record['ipv6'];
                    }
                }
            }
        }

        if ($ips === []) {
            $resolved = gethostbyname($host);
            if ($resolved !== $host && filter_var($resolved, FILTER_VALIDATE_IP)) {
                $ips[] = $resolved;
            }
        }

        return $ips;
    }
}
