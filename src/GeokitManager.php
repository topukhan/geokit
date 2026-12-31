<?php

declare(strict_types=1);

namespace Topukhan\Geokit;

use Closure;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;
use Topukhan\Geokit\Contracts\CacheRepositoryInterface;
use Topukhan\Geokit\Contracts\CircuitBreakerInterface;
use Topukhan\Geokit\Contracts\GeocodingDriverInterface;
use Topukhan\Geokit\Data\GeocodeResponse;
use Topukhan\Geokit\Data\ProviderCapabilities;
use Topukhan\Geokit\Data\ProviderHealth;
use Topukhan\Geokit\Enums\CircuitState;
use Topukhan\Geokit\Services\DriverRegistry;
use Topukhan\Geokit\Services\GeocodingEngine;
use Topukhan\Geokit\Support\ConfigParser;
use Topukhan\Geokit\Support\PendingAutocompleteQuery;
use Topukhan\Geokit\Support\PendingGeocodeQuery;
use Topukhan\Geokit\Support\PendingReverseQuery;
use Topukhan\Geokit\Support\SecretRedactor;

final class GeokitManager
{
    public function __construct(
        private readonly GeocodingEngine $engine,
        private readonly DriverRegistry $registry,
        private readonly CacheRepositoryInterface $cache,
        private readonly CircuitBreakerInterface $circuitBreaker,
        private readonly ConfigRepository $config,
    ) {}

    public function forward(string $query): PendingGeocodeQuery
    {
        return new PendingGeocodeQuery(
            engine: $this->engine,
            query: $query,
            maxResults: $this->defaultMaxResults(),
            countryCodes: $this->defaultCountryCodes(),
            language: $this->defaultLanguage(),
        );
    }

    public function reverse(float $latitude, float $longitude): PendingReverseQuery
    {
        return new PendingReverseQuery(
            engine: $this->engine,
            latitude: $latitude,
            longitude: $longitude,
            maxResults: 1,
            language: $this->defaultLanguage(),
        );
    }

    public function autocomplete(string $query): PendingAutocompleteQuery
    {
        return new PendingAutocompleteQuery(
            engine: $this->engine,
            query: $query,
            maxResults: min(5, $this->defaultMaxResults()),
            countryCodes: $this->defaultCountryCodes(),
            language: $this->defaultLanguage(),
        );
    }

    /**
     * Backward-compatible shorthand for forward geocoding.
     */
    public function search(string $query, ?int $maxResults = null): GeocodeResponse
    {
        $builder = $this->forward($query);

        if ($maxResults !== null) {
            $builder->limit($maxResults);
        }

        return $builder->get();
    }

    /**
     * Register a custom geocoding provider driver.
     *
     * @param  Closure(Container, array<string, mixed>): GeocodingDriverInterface  $creator
     */
    public function extend(string $driver, Closure $creator): self
    {
        $this->registry->extend($driver, $creator);

        return $this;
    }

    public function driver(string $name): GeocodingDriverInterface
    {
        return $this->registry->resolve($name);
    }

    public function forgetDrivers(): void
    {
        $this->registry->forgetDrivers();
    }

    /**
     * Inspect provider health, capabilities, and circuit breaker state without exposing credentials.
     *
     * @param  list<string>|null  $providers
     * @return array<string, ProviderHealth>
     */
    public function health(?array $providers = null): array
    {
        $names = $providers !== null
            ? ConfigParser::parseProviderList($providers)
            : $this->registry->allRegisteredNames();

        $report = [];

        foreach ($names as $name) {
            if (! $this->registry->has($name)) {
                continue;
            }

            $snapshot = $this->circuitBreaker->snapshot($name);

            try {
                $driver = $this->registry->resolve($name);
            } catch (\Throwable $exception) {
                $report[$name] = new ProviderHealth(
                    provider: $name,
                    configured: false,
                    available: false,
                    circuitState: $snapshot['state'],
                    capabilities: new ProviderCapabilities(
                        supportsForward: false,
                        supportsReverse: false,
                        supportsAutocomplete: false,
                        supportsParallel: false,
                    ),
                    failureCount: $snapshot['failure_count'],
                    lastFailure: SecretRedactor::redact($exception->getMessage()),
                    lastFailureAt: $snapshot['last_failure_at'],
                );

                continue;
            }

            $configured = $driver->isConfigured();
            $circuitState = $snapshot['state'];

            $report[$name] = new ProviderHealth(
                provider: $name,
                configured: $configured,
                available: $configured && $circuitState !== CircuitState::Open,
                circuitState: $circuitState,
                capabilities: $driver->capabilities(),
                failureCount: $snapshot['failure_count'],
                lastFailure: $snapshot['last_failure'],
                lastFailureAt: $snapshot['last_failure_at'],
            );
        }

        return $report;
    }

    public function clearCache(): void
    {
        $this->cache->flushNamespace();
    }

    public function resetCircuit(string $provider): void
    {
        $this->circuitBreaker->reset($provider);
    }

    private function defaultMaxResults(): int
    {
        $max = $this->config->get('geokit.max_results', 10);

        return is_numeric($max) ? max(1, min((int) $max, 50)) : 10;
    }

    /**
     * @return list<string>|null
     */
    private function defaultCountryCodes(): ?array
    {
        return ConfigParser::parseCountryCodes($this->config->get('geokit.country_codes', ['bd']));
    }

    private function defaultLanguage(): ?string
    {
        $lang = $this->config->get('geokit.language');

        return is_string($lang) && trim($lang) !== '' ? trim($lang) : null;
    }
}
