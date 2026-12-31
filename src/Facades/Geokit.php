<?php

declare(strict_types=1);

namespace Topukhan\Geokit\Facades;

use Closure;
use Illuminate\Support\Facades\Facade;
use Topukhan\Geokit\Contracts\GeocodingDriverInterface;
use Topukhan\Geokit\Data\GeocodeResponse;
use Topukhan\Geokit\Data\ProviderHealth;
use Topukhan\Geokit\GeokitManager;
use Topukhan\Geokit\Support\PendingAutocompleteQuery;
use Topukhan\Geokit\Support\PendingGeocodeQuery;
use Topukhan\Geokit\Support\PendingReverseQuery;

/**
 * @method static PendingGeocodeQuery forward(string $query)
 * @method static PendingReverseQuery reverse(float $latitude, float $longitude)
 * @method static PendingAutocompleteQuery autocomplete(string $query)
 * @method static GeocodeResponse search(string $query, ?int $maxResults = null)
 * @method static GeokitManager extend(string $driver, Closure(\Illuminate\Contracts\Container\Container, array<string, mixed>): GeocodingDriverInterface $creator)
 * @method static GeocodingDriverInterface driver(string $name)
 * @method static void forgetDrivers()
 * @method static array<string, ProviderHealth> health(?list<string> $providers = null)
 * @method static void clearCache()
 * @method static void resetCircuit(string $provider)
 *
 * @see GeokitManager
 */
final class Geokit extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return 'geokit';
    }
}
