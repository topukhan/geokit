<?php

declare(strict_types=1);

namespace Topukhan\Geokit\Contracts;

use Topukhan\Geokit\Data\GeocodeResult;
use Topukhan\Geokit\Data\ReverseGeocodeQuery;
use Topukhan\Geokit\Exceptions\ProviderException;

interface ReverseGeocoderInterface extends GeocodingDriverInterface
{
    /**
     * Resolve latitude and longitude coordinates into normalized address results.
     *
     * @return list<GeocodeResult>
     *
     * @throws ProviderException
     */
    public function reverse(ReverseGeocodeQuery $query): array;
}
