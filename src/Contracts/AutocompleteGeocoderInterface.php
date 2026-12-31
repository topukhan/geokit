<?php

declare(strict_types=1);

namespace Topukhan\Geokit\Contracts;

use Topukhan\Geokit\Data\AutocompleteQuery;
use Topukhan\Geokit\Data\GeocodeResult;
use Topukhan\Geokit\Exceptions\ProviderException;

interface AutocompleteGeocoderInterface extends GeocodingDriverInterface
{
    /**
     * Suggest matching addresses for a partial query string.
     *
     * @return list<GeocodeResult>
     *
     * @throws ProviderException
     */
    public function autocomplete(AutocompleteQuery $query): array;
}
