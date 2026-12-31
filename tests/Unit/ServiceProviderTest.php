<?php

declare(strict_types=1);

namespace Topukhan\Geokit\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use Topukhan\Geokit\Contracts\CacheRepositoryInterface;
use Topukhan\Geokit\Contracts\CircuitBreakerInterface;
use Topukhan\Geokit\GeokitManager;
use Topukhan\Geokit\Services\DriverRegistry;
use Topukhan\Geokit\Services\GeocodingEngine;
use Topukhan\Geokit\Services\ResultRanker;
use Topukhan\Geokit\Tests\TestCase;

final class ServiceProviderTest extends TestCase
{
    #[Test]
    public function it_registers_core_singletons_and_facade_alias(): void
    {
        $this->assertInstanceOf(GeokitManager::class, $this->app->make('geokit'));
        $this->assertInstanceOf(GeokitManager::class, $this->app->make(GeokitManager::class));
        $this->assertInstanceOf(GeocodingEngine::class, $this->app->make(GeocodingEngine::class));
        $this->assertInstanceOf(DriverRegistry::class, $this->app->make(DriverRegistry::class));
        $this->assertInstanceOf(ResultRanker::class, $this->app->make(ResultRanker::class));
        $this->assertInstanceOf(CacheRepositoryInterface::class, $this->app->make(CacheRepositoryInterface::class));
        $this->assertInstanceOf(CircuitBreakerInterface::class, $this->app->make(CircuitBreakerInterface::class));
    }

    #[Test]
    public function it_ships_no_hardcoded_api_keys_in_package_config(): void
    {
        /** @var array<string, mixed> $rawConfig */
        $rawConfig = require dirname(__DIR__, 2).'/config/geokit.php';

        $this->assertIsArray($rawConfig['providers']);
        $this->assertNull($rawConfig['providers']['geoapify']['api_key']);
        $this->assertNull($rawConfig['providers']['locationiq']['api_key']);
        $this->assertNull($rawConfig['providers']['geoapify']['timeout']);
        $this->assertSame('bd', $rawConfig['country_codes']);
        $this->assertSame('fallback', $rawConfig['default_strategy']);
    }

    #[Test]
    public function it_merges_nested_configuration_recursively_without_wiping_sibling_defaults(): void
    {
        // Even though defineEnvironment only sets selected keys under geokit.providers.geoapify and geokit.cache,
        // sibling defaults like cache.ttl, cache.prefix, and providers.geoapify.weight must remain intact.
        $this->assertSame(86400, $this->app['config']->get('geokit.cache.ttl'));
        $this->assertSame('geokit:v3', $this->app['config']->get('geokit.cache.prefix'));
        $this->assertSame(1.0, $this->app['config']->get('geokit.providers.geoapify.weight'));
        $this->assertSame(150.0, $this->app['config']->get('geokit.ranking.deduplication_distance_meters'));
    }
}
