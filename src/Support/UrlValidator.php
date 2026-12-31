<?php

declare(strict_types=1);

namespace Topukhan\Geokit\Support;

use Closure;
use Topukhan\Geokit\Exceptions\InvalidConfigurationException;

final class UrlValidator
{
    /** @var list<string> */
    private const TRUSTED_PUBLIC_HOSTS = [
        'nominatim.openstreetmap.org',
    ];

    /** @var list<array{0: string, 1: int}> */
    private const BLOCKED_IPV4_CIDRS = [
        ['0.0.0.0', 8],          // "This" network
        ['10.0.0.0', 8],         // Private-Use (RFC 1918)
        ['100.64.0.0', 10],      // Shared Address Space / CGNAT (RFC 6598)
        ['127.0.0.0', 8],        // Loopback
        ['169.254.0.0', 16],     // Link-Local & cloud metadata
        ['172.16.0.0', 12],      // Private-Use (RFC 1918)
        ['192.0.0.0', 24],       // IETF Protocol Assignments
        ['192.0.2.0', 24],       // TEST-NET-1
        ['192.88.99.0', 24],     // 6to4 Relay Anycast
        ['192.168.0.0', 16],     // Private-Use (RFC 1918)
        ['198.18.0.0', 15],      // Benchmarking
        ['198.51.100.0', 24],    // TEST-NET-2
        ['203.0.113.0', 24],     // TEST-NET-3
        ['224.0.0.0', 4],        // Multicast
        ['240.0.0.0', 4],        // Reserved / Broadcast
    ];

    /** @var list<array{0: string, 1: int}> */
    private const BLOCKED_IPV6_CIDRS = [
        ['::', 128],             // Unspecified
        ['::1', 128],            // Loopback
        ['100::', 64],           // Discard-Only
        ['2001:db8::', 32],      // Documentation
        ['fc00::', 7],           // Unique Local (ULA)
        ['fe80::', 10],          // Link-Local
        ['fec0::', 10],          // Deprecated Site-Local
        ['ff00::', 8],           // Multicast
    ];

    /**
     * Validate a provider base URL to prevent SSRF and malformed endpoints.
     *
     * @param  (Closure(string): list<string>)|null  $hostResolver  Optional DNS resolver for deterministic testing
     *
     * @throws InvalidConfigurationException
     */
    public static function validateBaseUrl(
        string $url,
        bool $allowPrivateHosts = false,
        ?Closure $hostResolver = null,
    ): string {
        $trimmed = rtrim(trim($url), '/');

        if ($trimmed === '') {
            throw new InvalidConfigurationException('Provider base URL cannot be empty.');
        }

        $parts = parse_url($trimmed);

        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            throw new InvalidConfigurationException('Provider base URL must be a valid absolute URL.');
        }

        $scheme = strtolower($parts['scheme']);
        $allowedSchemes = $allowPrivateHosts ? ['https', 'http'] : ['https'];

        if (! in_array($scheme, $allowedSchemes, true)) {
            $expected = implode(' or ', $allowedSchemes);
            throw new InvalidConfigurationException("Provider base URL must use {$expected} scheme.");
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new InvalidConfigurationException('Provider base URL must not contain embedded credentials.');
        }

        if (isset($parts['query']) || isset($parts['fragment'])) {
            throw new InvalidConfigurationException('Provider base URL must not contain query parameters or fragments.');
        }

        $host = rtrim(strtolower(trim($parts['host'], '[]')), '.');

        if ($host === '') {
            throw new InvalidConfigurationException('Provider base URL must contain a valid host.');
        }

        if (! $allowPrivateHosts) {
            self::assertPublicHost($host, $hostResolver);
        }

        return $trimmed;
    }

    /**
     * @param  (Closure(string): list<string>)|null  $hostResolver
     */
    private static function assertPublicHost(string $host, ?Closure $hostResolver): void
    {
        if (
            $host === 'localhost'
            || str_ends_with($host, '.localhost')
            || str_ends_with($host, '.local')
            || str_ends_with($host, '.internal')
        ) {
            throw new InvalidConfigurationException('Provider base URL cannot target local or internal hosts.');
        }

        // Canonical IP literal check (IPv4 or IPv6)
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            if (! self::isPublicIp($host)) {
                throw new InvalidConfigurationException('Provider base URL cannot target private, loopback, or reserved IP addresses.');
            }

            return;
        }

        // Reject non-canonical IP representations (hex 0x7f000001, decimal 2130706433, octal 0177.0.0.1, shorthand 127.1).
        if (! self::isValidPublicHostname($host)) {
            throw new InvalidConfigurationException('Provider base URL must contain a valid canonical IP or public domain name.');
        }

        // Avoid blocking cold-request DNS lookups for the built-in trusted public endpoint unless a custom resolver is supplied.
        if ($hostResolver === null && in_array($host, self::TRUSTED_PUBLIC_HOSTS, true)) {
            return;
        }

        $ips = $hostResolver !== null ? $hostResolver($host) : self::resolveHostIps($host);

        if ($ips === []) {
            throw new InvalidConfigurationException('Provider base URL host could not be resolved to a public IP address.');
        }

        foreach ($ips as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP) === false || ! self::isPublicIp($ip)) {
                throw new InvalidConfigurationException('Provider base URL resolves to a private, loopback, or reserved IP address.');
            }
        }
    }

    private static function isValidPublicHostname(string $host): bool
    {
        if (! str_contains($host, '.') || strlen($host) > 253) {
            return false;
        }

        $labels = explode('.', $host);
        $tld = $labels[count($labels) - 1];

        // Public DNS TLDs are strictly alphabetic (or punycode xn--...), rejecting numeric/hex/octal IP shorthands.
        if (preg_match('/^(?:[a-z]{2,63}|xn--[a-z0-9-]{2,59})$/', $tld) !== 1) {
            return false;
        }

        foreach ($labels as $label) {
            if (preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $label) !== 1) {
                return false;
            }
        }

        return true;
    }

    public static function isPublicIp(string $ip): bool
    {
        $packed = @inet_pton($ip);

        if ($packed === false) {
            return false;
        }

        $length = strlen($packed);

        if ($length === 4) {
            return ! self::matchesAnyCidr($packed, self::BLOCKED_IPV4_CIDRS);
        }

        if ($length === 16) {
            // Unwrap IPv4-mapped (::ffff:0:0/96), IPv4-compatible (::/96), and NAT64 (64:ff9b::/96) addresses.
            $embeddedV4 = self::extractEmbeddedIpv4($packed);
            if ($embeddedV4 !== null) {
                return ! self::matchesAnyCidr($embeddedV4, self::BLOCKED_IPV4_CIDRS);
            }

            return ! self::matchesAnyCidr($packed, self::BLOCKED_IPV6_CIDRS);
        }

        return false;
    }

    private static function extractEmbeddedIpv4(string $packedV6): ?string
    {
        $prefix12 = substr($packedV6, 0, 12);

        // ::ffff:0:0/96 (IPv4-mapped IPv6)
        if ($prefix12 === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff") {
            return substr($packedV6, 12, 4);
        }

        // 64:ff9b::/96 (NAT64 well-known prefix, RFC 6052)
        if ($prefix12 === "\x00\x64\xff\x9b\x00\x00\x00\x00\x00\x00\x00\x00") {
            return substr($packedV6, 12, 4);
        }

        // ::/96 deprecated IPv4-compatible IPv6 (excluding :: and ::1 which are caught by BLOCKED_IPV6_CIDRS)
        if ($prefix12 === str_repeat("\x00", 12)) {
            $tail = substr($packedV6, 12, 4);
            if ($tail !== "\x00\x00\x00\x00" && $tail !== "\x00\x00\x00\x01") {
                return $tail;
            }
        }

        return null;
    }

    /**
     * @param  list<array{0: string, 1: int}>  $cidrs
     */
    private static function matchesAnyCidr(string $packedIp, array $cidrs): bool
    {
        foreach ($cidrs as [$network, $prefixLength]) {
            $packedNetwork = @inet_pton($network);
            if ($packedNetwork === false || strlen($packedNetwork) !== strlen($packedIp)) {
                continue;
            }

            if (self::ipInCidr($packedIp, $packedNetwork, $prefixLength)) {
                return true;
            }
        }

        return false;
    }

    private static function ipInCidr(string $packedIp, string $packedNetwork, int $prefixLength): bool
    {
        $fullBytes = intdiv($prefixLength, 8);
        $remainingBits = $prefixLength % 8;

        if ($fullBytes > 0 && substr($packedIp, 0, $fullBytes) !== substr($packedNetwork, 0, $fullBytes)) {
            return false;
        }

        if ($remainingBits === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $remainingBits)) & 0xFF;

        return (ord($packedIp[$fullBytes]) & $mask) === (ord($packedNetwork[$fullBytes]) & $mask);
    }

    /**
     * Resolve both IPv4 (A) and IPv6 (AAAA) DNS records.
     *
     * @return list<string>
     */
    private static function resolveHostIps(string $host): array
    {
        $ips = [];

        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        if (is_array($records)) {
            foreach ($records as $record) {
                if (isset($record['ip']) && is_string($record['ip'])) {
                    $ips[] = $record['ip'];
                }
                if (isset($record['ipv6']) && is_string($record['ipv6'])) {
                    $ips[] = $record['ipv6'];
                }
            }
        }

        if ($ips === []) {
            $fallback = @gethostbynamel($host);
            if (is_array($fallback)) {
                $ips = $fallback;
            }
        }

        return array_values(array_unique($ips));
    }
}
