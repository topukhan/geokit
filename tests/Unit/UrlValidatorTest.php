<?php

declare(strict_types=1);

namespace Topukhan\Geokit\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Topukhan\Geokit\Exceptions\InvalidConfigurationException;
use Topukhan\Geokit\Support\UrlValidator;

final class UrlValidatorTest extends TestCase
{
    #[Test]
    public function it_accepts_valid_public_https_urls(): void
    {
        $resolver = static fn (string $host): array => ['130.117.76.9'];

        $validated = UrlValidator::validateBaseUrl(
            'https://nominatim.openstreetmap.org/',
            false,
            $resolver,
        );

        $this->assertSame('https://nominatim.openstreetmap.org', $validated);
    }

    #[Test]
    #[DataProvider('unsafeUrlsProvider')]
    public function it_rejects_ssrf_and_unsafe_urls(string $url): void
    {
        $this->expectException(InvalidConfigurationException::class);

        UrlValidator::validateBaseUrl($url, false, static fn (string $host): array => ['93.184.216.34']);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function unsafeUrlsProvider(): array
    {
        return [
            'empty' => [''],
            'http scheme disallowed by default' => ['http://nominatim.openstreetmap.org'],
            'file scheme' => ['file:///etc/passwd'],
            'embedded credentials' => ['https://user:pass@nominatim.openstreetmap.org'],
            'localhost' => ['https://localhost/nominatim'],
            'dot local' => ['https://nominatim.local'],
            'dot internal' => ['https://geocoder.internal'],
            'loopback ipv4' => ['https://127.0.0.1'],
            'cloud metadata ipv4' => ['https://169.254.169.254/latest/meta-data'],
            'private 10/8' => ['https://10.0.0.5'],
            'private 172.16/12' => ['https://172.16.0.10'],
            'private 192.168/16' => ['https://192.168.1.10'],
            'loopback ipv6' => ['https://[::1]/search'],
        ];
    }

    #[Test]
    public function it_rejects_public_hostname_resolving_to_private_ip(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        UrlValidator::validateBaseUrl(
            'https://rebind.example.com',
            false,
            static fn (string $host): array => ['169.254.169.254'],
        );
    }

    #[Test]
    public function it_allows_self_hosted_private_urls_when_explicitly_enabled(): void
    {
        $validated = UrlValidator::validateBaseUrl('http://127.0.0.1:8080/', true);

        $this->assertSame('http://127.0.0.1:8080', $validated);
    }
}
