<?php

declare(strict_types=1);

namespace Topukhan\Geokit\Contracts;

use Topukhan\Geokit\Data\GeocodeQuery;
use Topukhan\Geokit\Data\GeocodeResult;
use Topukhan\Geokit\Exceptions\ProviderException;

interface ForwardGeocoderInterface extends GeocodingDriverInterface
{
    /**
     * Resolve an address or place query into normalized coordinates and components.
     *
     * @return list<GeocodeResult>
     *
     * @throws ProviderException
     */
    public function forward(GeocodeQuery $query): array;
}
