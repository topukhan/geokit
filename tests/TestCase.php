<?php

declare(strict_types=1);

namespace Topukhan\Geokit\Tests;

use Illuminate\Foundation\Application;
use Orchestra\Testbench\TestCase as OrchestraTestCase;
use Topukhan\Geokit\Facades\Geokit;
use Topukhan\Geokit\GeokitServiceProvider;

abstract class TestCase extends OrchestraTestCase
{
    /**
     * @param  Application  $app
     * @return list<class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [
            GeokitServiceProvider::class,
        ];
    }

    /**
     * @param  Application  $app
     * @return array<string, class-string>
     */
    protected function getPackageAliases($app): array
    {
        return [
            'Geokit' => Geokit::class,
        ];
    }

    /**
     * @param  Application  $app
     */
    protected function defineEnvironment($app): void
    {
        $app['config']->set('cache.default', 'array');
        $app['config']->set('geokit.cache.enabled', true);
        $app['config']->set('geokit.cache.store', 'array');
        $app['config']->set('geokit.circuit_breaker.enabled', true);
        $app['config']->set('geokit.circuit_breaker.store', 'array');
        $app['config']->set('geokit.country_codes', ['bd']);
        $app['config']->set('geokit.providers.geoapify.api_key', 'test-geoapify-key');
        $app['config']->set('geokit.providers.locationiq.api_key', 'test-locationiq-key');
    }
}
