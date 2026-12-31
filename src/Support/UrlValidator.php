<?php

declare(strict_types=1);

namespace Topukhan\Geokit\Support;

use Closure;
use Topukhan\Geokit\Exceptions\InvalidConfigurationException;

final class UrlValidator
{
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

        $host = strtolower(trim($parts['host'], '[]'));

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

        // Direct IP literal check (IPv4 or IPv6)
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            if (! self::isPublicIp($host)) {
                throw new InvalidConfigurationException('Provider base URL cannot target private, loopback, or reserved IP addresses.');
            }

            return;
        }

        // Optional DNS resolution check when a resolver is injected or DNS is available
        $ips = $hostResolver !== null ? $hostResolver($host) : self::resolveHostIps($host);

        foreach ($ips as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP) !== false && ! self::isPublicIp($ip)) {
                throw new InvalidConfigurationException('Provider base URL resolves to a private, loopback, or reserved IP address.');
            }
        }
    }

    private static function isPublicIp(string $ip): bool
    {
        return filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        ) !== false;
    }

    /**
     * @return list<string>
     */
    private static function resolveHostIps(string $host): array
    {
        $resolved = @gethostbynamel($host);

        if (! is_array($resolved)) {
            return [];
        }

        $ips = [];
        foreach ($resolved as $ip) {
            if (is_string($ip)) {
                $ips[] = $ip;
            }
        }

        return $ips;
    }
}
