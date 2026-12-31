<?php

declare(strict_types=1);

namespace Topukhan\Geokit\Contracts;

use Illuminate\Http\Client\Response;
use Topukhan\Geokit\Data\AutocompleteQuery;
use Topukhan\Geokit\Data\GeocodeQuery;
use Topukhan\Geokit\Data\GeocodeResult;
use Topukhan\Geokit\Data\ProviderRequest;
use Topukhan\Geokit\Data\ReverseGeocodeQuery;
use Topukhan\Geokit\Exceptions\ProviderException;

/**
 * Optional interface allowing drivers to participate in native Http::pool() concurrency.
 */
interface PoolableGeocoderInterface extends GeocodingDriverInterface
{
    public function prepareForwardRequest(GeocodeQuery $query): ?ProviderRequest;

    /**
     * @return list<GeocodeResult>
     *
     * @throws ProviderException
     */
    public function parseForwardResponse(Response $response, GeocodeQuery $query): array;

    public function prepareReverseRequest(ReverseGeocodeQuery $query): ?ProviderRequest;

    /**
     * @return list<GeocodeResult>
     *
     * @throws ProviderException
     */
    public function parseReverseResponse(Response $response, ReverseGeocodeQuery $query): array;

    public function prepareAutocompleteRequest(AutocompleteQuery $query): ?ProviderRequest;

    /**
     * @return list<GeocodeResult>
     *
     * @throws ProviderException
     */
    public function parseAutocompleteResponse(Response $response, AutocompleteQuery $query): array;
}
