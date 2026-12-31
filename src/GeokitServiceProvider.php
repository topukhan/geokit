<?php

declare(strict_types=1);

namespace Topukhan\Geokit;

use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Foundation\Console\AboutCommand;
use Illuminate\Support\ServiceProvider;
use Topukhan\Geokit\Cache\LaravelCacheRepository;
use Topukhan\Geokit\Console\Commands\ClearCacheCommand;
use Topukhan\Geokit\Console\Commands\HealthCommand;
use Topukhan\Geokit\Contracts\CacheRepositoryInterface;
use Topukhan\Geokit\Contracts\CircuitBreakerInterface;
use Topukhan\Geokit\Resilience\CacheCircuitBreaker;
use Topukhan\Geokit\Services\DriverRegistry;
use Topukhan\Geokit\Services\GeocodingEngine;
use Topukhan\Geokit\Services\ResultRanker;

final class GeokitServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigRecursively(__DIR__.'/../config/geokit.php', 'geokit');

        $this->app->singleton(CacheRepositoryInterface::class, static function ($app): CacheRepositoryInterface {
            /** @var ConfigRepository $config */
            $config = $app->make(ConfigRepository::class);
            /** @var CacheFactory $cache */
            $cache = $app->make(CacheFactory::class);

            $store = $config->get('geokit.cache.store');
            $prefix = $config->get('geokit.cache.prefix', 'geokit:v3');
            $lockSeconds = $config->get('geokit.cache.lock_seconds', 10);

            return new LaravelCacheRepository(
                cacheFactory: $cache,
                enabled: (bool) $config->get('geokit.cache.enabled', true),
                store: is_string($store) && $store !== '' ? $store : null,
                prefix: is_string($prefix) && $prefix !== '' ? $prefix : 'geokit:v3',
                lockSeconds: is_numeric($lockSeconds) ? max(0, (int) $lockSeconds) : 10,
            );
        });

        $this->app->singleton(CircuitBreakerInterface::class, static function ($app): CircuitBreakerInterface {
            /** @var ConfigRepository $config */
            $config = $app->make(ConfigRepository::class);
            /** @var CacheFactory $cache */
            $cache = $app->make(CacheFactory::class);

            $store = $config->get('geokit.circuit_breaker.store');
            $prefix = $config->get('geokit.circuit_breaker.prefix', 'geokit:v3:cb');
            $threshold = $config->get('geokit.circuit_breaker.failure_threshold', 3);
            $cooldown = $config->get('geokit.circuit_breaker.cooldown_seconds', 300);
            $rateLimitCooldown = $config->get('geokit.circuit_breaker.rate_limit_cooldown_seconds', 600);

            return new CacheCircuitBreaker(
                cacheFactory: $cache,
                enabled: (bool) $config->get('geokit.circuit_breaker.enabled', true),
                store: is_string($store) && $store !== '' ? $store : null,
                prefix: is_string($prefix) && $prefix !== '' ? $prefix : 'geokit:v3:cb',
                failureThreshold: is_numeric($threshold) ? max(1, (int) $threshold) : 3,
                cooldownSeconds: is_numeric($cooldown) ? max(1, (int) $cooldown) : 300,
                rateLimitCooldownSeconds: is_numeric($rateLimitCooldown) ? max(1, (int) $rateLimitCooldown) : 600,
            );
        });

        $this->app->singleton(DriverRegistry::class, static function ($app): DriverRegistry {
            return new DriverRegistry(
                app: $app,
                config: $app->make(ConfigRepository::class),
            );
        });

        $this->app->singleton(ResultRanker::class, static function ($app): ResultRanker {
            /** @var ConfigRepository $config */
            $config = $app->make(ConfigRepository::class);

            $dedup = $config->get('geokit.ranking.deduplication_distance_meters', 150.0);
            $agreement = $config->get('geokit.ranking.weights.agreement', 0.30);
            $completeness = $config->get('geokit.ranking.weights.completeness', 0.30);
            $relevance = $config->get('geokit.ranking.weights.relevance', 0.25);
            $provider = $config->get('geokit.ranking.weights.provider', 0.15);

            return new ResultRanker(
                deduplicationDistanceMeters: is_numeric($dedup) ? max(0.0, (float) $dedup) : 150.0,
                agreementWeight: is_numeric($agreement) ? max(0.0, (float) $agreement) : 0.30,
                completenessWeight: is_numeric($completeness) ? max(0.0, (float) $completeness) : 0.30,
                relevanceWeight: is_numeric($relevance) ? max(0.0, (float) $relevance) : 0.25,
                providerWeight: is_numeric($provider) ? max(0.0, (float) $provider) : 0.15,
            );
        });

        $this->app->singleton(GeocodingEngine::class, static function ($app): GeocodingEngine {
            return new GeocodingEngine(
                registry: $app->make(DriverRegistry::class),
                cache: $app->make(CacheRepositoryInterface::class),
                circuitBreaker: $app->make(CircuitBreakerInterface::class),
                ranker: $app->make(ResultRanker::class),
                config: $app->make(ConfigRepository::class),
                events: $app->make(Dispatcher::class),
            );
        });

        $this->app->singleton(GeokitManager::class, static function ($app): GeokitManager {
            return new GeokitManager(
                engine: $app->make(GeocodingEngine::class),
                registry: $app->make(DriverRegistry::class),
                cache: $app->make(CacheRepositoryInterface::class),
                circuitBreaker: $app->make(CircuitBreakerInterface::class),
                config: $app->make(ConfigRepository::class),
            );
        });

        $this->app->alias(GeokitManager::class, 'geokit');
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/geokit.php' => $this->app->configPath('geokit.php'),
            ], 'geokit-config');

            $this->commands([
                ClearCacheCommand::class,
                HealthCommand::class,
            ]);

            if (class_exists(AboutCommand::class)) {
                AboutCommand::add('Geokit', fn (): array => [
                    'Strategy' => (string) $this->app->make(ConfigRepository::class)->get('geokit.default_strategy', 'fallback'),
                    'Cache' => (bool) $this->app->make(ConfigRepository::class)->get('geokit.cache.enabled', true) ? 'Enabled' : 'Disabled',
                    'Circuit Breaker' => (bool) $this->app->make(ConfigRepository::class)->get('geokit.circuit_breaker.enabled', true) ? 'Enabled' : 'Disabled',
                ]);
            }
        }
    }

    private function mergeConfigRecursively(string $path, string $key): void
    {
        /** @var ConfigRepository $config */
        $config = $this->app->make(ConfigRepository::class);

        $defaults = require $path;
        $existing = $config->get($key, []);

        if (! is_array($defaults)) {
            return;
        }

        if (! is_array($existing)) {
            $config->set($key, $defaults);

            return;
        }

        $config->set($key, $this->mergeArrays($defaults, $existing));
    }

    /**
     * Recursively merge associative config arrays while replacing list values cleanly.
     *
     * @param  array<mixed>  $defaults
     * @param  array<mixed>  $overrides
     * @return array<mixed>
     */
    private function mergeArrays(array $defaults, array $overrides): array
    {
        $merged = $defaults;

        foreach ($overrides as $k => $value) {
            if (
                is_array($value)
                && isset($merged[$k])
                && is_array($merged[$k])
                && ! array_is_list($value)
                && ! array_is_list($merged[$k])
            ) {
                $merged[$k] = $this->mergeArrays($merged[$k], $value);
            } else {
                $merged[$k] = $value;
            }
        }

        return $merged;
    }
}
