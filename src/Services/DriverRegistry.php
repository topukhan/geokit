<?php

declare(strict_types=1);

namespace Topukhan\Geokit\Services;

use Closure;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;
use Topukhan\Geokit\Contracts\GeocodingDriverInterface;
use Topukhan\Geokit\Drivers\GeoapifyDriver;
use Topukhan\Geokit\Drivers\LocationIQDriver;
use Topukhan\Geokit\Drivers\NominatimDriver;
use Topukhan\Geokit\Exceptions\InvalidConfigurationException;
use Topukhan\Geokit\Support\ConfigParser;

final class DriverRegistry
{
    /** @var array<string, Closure(Container, array<string, mixed>): mixed> */
    private array $customCreators = [];

    /** @var array<string, GeocodingDriverInterface> */
    private array $resolved = [];

    public function __construct(
        private readonly Container $app,
        private readonly ConfigRepository $config,
    ) {}

    /**
     * Register a custom geocoding driver creator.
     *
     * @param  Closure(Container, array<string, mixed>): GeocodingDriverInterface  $creator
     */
    public function extend(string $driver, Closure $creator): self
    {
        $name = strtolower(trim($driver));

        if ($name === '') {
            throw new InvalidConfigurationException('Custom driver name cannot be empty.');
        }

        $this->customCreators[$name] = $creator;
        unset($this->resolved[$name]);

        return $this;
    }

    public function resolve(string $driver): GeocodingDriverInterface
    {
        $name = strtolower(trim($driver));

        if (isset($this->resolved[$name])) {
            return $this->resolved[$name];
        }

        $providerConfig = $this->providerConfig($name);

        if (isset($this->customCreators[$name])) {
            $instance = ($this->customCreators[$name])($this->app, $providerConfig);

            if (! $instance instanceof GeocodingDriverInterface) {
                throw new InvalidConfigurationException(sprintf('Custom driver [%s] must implement %s.', $name, GeocodingDriverInterface::class));
            }

            return $this->resolved[$name] = $instance;
        }

        return $this->resolved[$name] = $this->createBuiltInDriver($name, $providerConfig);
    }

    public function has(string $driver): bool
    {
        $name = strtolower(trim($driver));

        return isset($this->customCreators[$name])
            || in_array($name, ['geoapify', 'locationiq', 'nominatim'], true);
    }

    /**
     * @return list<string>
     */
    public function defaultProviders(): array
    {
        return ConfigParser::parseProviderList($this->config->get('geokit.default_providers', ['geoapify', 'locationiq', 'nominatim']));
    }

    /**
     * @return list<string>
     */
    public function allRegisteredNames(): array
    {
        $configured = $this->config->get('geokit.providers', []);
        $configuredNames = is_array($configured) ? array_keys($configured) : [];

        $names = array_merge(
            $this->defaultProviders(),
            array_map(static fn (int|string $name): string => strtolower((string) $name), $configuredNames),
            array_keys($this->customCreators),
        );

        $filtered = array_filter($names, fn (string $name): bool => $this->has($name));

        return array_values(array_unique($filtered));
    }

    public function weight(string $driver): float
    {
        $name = strtolower(trim($driver));
        $weight = $this->config->get("geokit.providers.{$name}.weight", 0.5);

        return is_numeric($weight) ? max(0.0, min(1.0, (float) $weight)) : 0.5;
    }

    public function forgetDrivers(): void
    {
        $this->resolved = [];
    }

    /**
     * @return array<string, mixed>
     */
    private function providerConfig(string $name): array
    {
        $config = $this->config->get("geokit.providers.{$name}", []);

        if (! is_array($config)) {
            return [];
        }

        /** @var array<string, mixed> $config */
        return $config;
    }

    /**
     * @param  array<string, mixed>  $providerConfig
     */
    private function createBuiltInDriver(string $name, array $providerConfig): GeocodingDriverInterface
    {
        $defaultTimeout = $this->config->get('geokit.timeout', 10);
        $timeout = is_numeric($providerConfig['timeout'] ?? null)
            ? max(1, (int) $providerConfig['timeout'])
            : (is_numeric($defaultTimeout) ? max(1, (int) $defaultTimeout) : 10);

        return match ($name) {
            'geoapify' => new GeoapifyDriver(
                apiKey: is_string($providerConfig['api_key'] ?? null) ? $providerConfig['api_key'] : null,
                timeout: $timeout,
                parallelEnabled: (bool) ($providerConfig['parallel'] ?? true),
                maxCacheTtlSeconds: is_numeric($providerConfig['max_cache_ttl'] ?? null) ? (int) $providerConfig['max_cache_ttl'] : null,
            ),
            'locationiq' => new LocationIQDriver(
                apiKey: is_string($providerConfig['api_key'] ?? null) ? $providerConfig['api_key'] : null,
                timeout: $timeout,
                region: is_string($providerConfig['region'] ?? null) ? $providerConfig['region'] : 'us',
                parallelEnabled: (bool) ($providerConfig['parallel'] ?? true),
                maxCacheTtlSeconds: array_key_exists('max_cache_ttl', $providerConfig)
                    ? (is_numeric($providerConfig['max_cache_ttl']) ? (int) $providerConfig['max_cache_ttl'] : null)
                    : 172800,
            ),
            'nominatim' => new NominatimDriver(
                timeout: $timeout,
                userAgent: is_string($providerConfig['user_agent'] ?? null) ? $providerConfig['user_agent'] : 'Geokit Laravel Package/3.0',
                baseUrl: is_string($providerConfig['base_url'] ?? null) ? $providerConfig['base_url'] : NominatimDriver::DEFAULT_BASE_URL,
                allowPrivateBaseUrl: (bool) ($providerConfig['allow_private_base_url'] ?? false),
                parallelEnabled: is_bool($providerConfig['parallel'] ?? null) ? $providerConfig['parallel'] : null,
                maxCacheTtlSeconds: is_numeric($providerConfig['max_cache_ttl'] ?? null) ? (int) $providerConfig['max_cache_ttl'] : null,
            ),
            default => throw new InvalidConfigurationException("Unsupported geocoding driver [{$name}]."),
        };
    }
}
