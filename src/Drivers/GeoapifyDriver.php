<?php

declare(strict_types=1);

namespace Topukhan\Geokit\Drivers;

use Illuminate\Http\Client\Response;
use Topukhan\Geokit\Contracts\AutocompleteGeocoderInterface;
use Topukhan\Geokit\Contracts\ForwardGeocoderInterface;
use Topukhan\Geokit\Contracts\PoolableGeocoderInterface;
use Topukhan\Geokit\Contracts\ReverseGeocoderInterface;
use Topukhan\Geokit\Data\AutocompleteQuery;
use Topukhan\Geokit\Data\CachePolicy;
use Topukhan\Geokit\Data\GeocodeQuery;
use Topukhan\Geokit\Data\GeocodeResult;
use Topukhan\Geokit\Data\ProviderCapabilities;
use Topukhan\Geokit\Data\ProviderRequest;
use Topukhan\Geokit\Data\ReverseGeocodeQuery;
use Topukhan\Geokit\Exceptions\ProviderUnavailableException;

final class GeoapifyDriver extends AbstractGeocoder implements AutocompleteGeocoderInterface, ForwardGeocoderInterface, PoolableGeocoderInterface, ReverseGeocoderInterface
{
    private const FORWARD_URL = 'https://api.geoapify.com/v1/geocode/search';

    private const REVERSE_URL = 'https://api.geoapify.com/v1/geocode/reverse';

    private const AUTOCOMPLETE_URL = 'https://api.geoapify.com/v1/geocode/autocomplete';

    private const ATTRIBUTION = 'Powered by Geoapify | © OpenStreetMap contributors';

    private readonly ?string $apiKey;

    public function __construct(
        ?string $apiKey,
        private readonly int $timeout = 10,
        private readonly bool $parallelEnabled = true,
        private readonly ?int $maxCacheTtlSeconds = null,
    ) {
        $trimmed = $apiKey !== null ? trim($apiKey) : '';
        $this->apiKey = $trimmed !== '' ? $trimmed : null;
    }

    public function getName(): string
    {
        return 'geoapify';
    }

    public function isConfigured(): bool
    {
        return $this->apiKey !== null;
    }

    public function capabilities(): ProviderCapabilities
    {
        return new ProviderCapabilities(
            supportsForward: true,
            supportsReverse: true,
            supportsAutocomplete: true,
            supportsParallel: $this->parallelEnabled,
            cachePolicy: new CachePolicy(
                cacheable: true,
                maxTtlSeconds: $this->maxCacheTtlSeconds,
                allowDatabaseStorage: false,
                requiresAttribution: true,
                attributionText: self::ATTRIBUTION,
            ),
        );
    }

    public function forward(GeocodeQuery $query): array
    {
        $request = $this->prepareForwardRequest($query);

        if ($request === null) {
            throw new ProviderUnavailableException($this->getName(), 'Geoapify API key is not configured.');
        }

        return $this->parseForwardResponse($this->send($request), $query);
    }

    public function reverse(ReverseGeocodeQuery $query): array
    {
        $request = $this->prepareReverseRequest($query);

        if ($request === null) {
            throw new ProviderUnavailableException($this->getName(), 'Geoapify API key is not configured.');
        }

        return $this->parseReverseResponse($this->send($request), $query);
    }

    public function autocomplete(AutocompleteQuery $query): array
    {
        $request = $this->prepareAutocompleteRequest($query);

        if ($request === null) {
            throw new ProviderUnavailableException($this->getName(), 'Geoapify API key is not configured.');
        }

        return $this->parseAutocompleteResponse($this->send($request), $query);
    }

    public function prepareForwardRequest(GeocodeQuery $query): ?ProviderRequest
    {
        if (! $this->isConfigured()) {
            return null;
        }

        $params = [
            'text' => $query->query,
            'apiKey' => (string) $this->apiKey,
            'limit' => min($query->maxResults, 20),
            'format' => 'json',
        ];

        if ($query->countryCodes !== null && $query->countryCodes !== []) {
            $params['filter'] = 'countrycode:'.implode(',', $query->countryCodes);
        }

        if ($query->language !== null) {
            $params['lang'] = $query->language;
        }

        return new ProviderRequest(
            url: self::FORWARD_URL,
            query: $params,
            timeout: $this->timeout,
        );
    }

    public function parseForwardResponse(Response $response, GeocodeQuery $query): array
    {
        return $this->parseResults($response);
    }

    public function prepareReverseRequest(ReverseGeocodeQuery $query): ?ProviderRequest
    {
        if (! $this->isConfigured()) {
            return null;
        }

        $params = [
            'lat' => $query->latitude,
            'lon' => $query->longitude,
            'apiKey' => (string) $this->apiKey,
            'limit' => min($query->maxResults, 20),
            'format' => 'json',
        ];

        if ($query->language !== null) {
            $params['lang'] = $query->language;
        }

        return new ProviderRequest(
            url: self::REVERSE_URL,
            query: $params,
            timeout: $this->timeout,
        );
    }

    public function parseReverseResponse(Response $response, ReverseGeocodeQuery $query): array
    {
        return $this->parseResults($response);
    }

    public function prepareAutocompleteRequest(AutocompleteQuery $query): ?ProviderRequest
    {
        if (! $this->isConfigured()) {
            return null;
        }

        $params = [
            'text' => $query->query,
            'apiKey' => (string) $this->apiKey,
            'limit' => min($query->maxResults, 20),
            'format' => 'json',
        ];

        if ($query->countryCodes !== null && $query->countryCodes !== []) {
            $params['filter'] = 'countrycode:'.implode(',', $query->countryCodes);
        }

        if ($query->language !== null) {
            $params['lang'] = $query->language;
        }

        return new ProviderRequest(
            url: self::AUTOCOMPLETE_URL,
            query: $params,
            timeout: $this->timeout,
        );
    }

    public function parseAutocompleteResponse(Response $response, AutocompleteQuery $query): array
    {
        return $this->parseResults($response);
    }

    /**
     * @return list<GeocodeResult>
     */
    private function parseResults(Response $response): array
    {
        $this->assertSuccessfulResponse($response);

        $data = $this->decodeJsonArray($response);

        if (! isset($data['results']) || ! is_array($data['results'])) {
            return [];
        }

        $retrievedAt = $this->nowIsoUtc();
        $results = [];

        foreach ($data['results'] as $item) {
            if (! is_array($item)) {
                continue;
            }

            if (
                ! isset($item['lat'], $item['lon'], $item['formatted'])
                || ! is_numeric($item['lat'])
                || ! is_numeric($item['lon'])
                || ! is_string($item['formatted'])
                || trim($item['formatted']) === ''
            ) {
                continue;
            }

            /** @var array<string, mixed> $item */
            $components = $this->mapComponents($item, [
                'housenumber' => 'house_number',
                'street' => 'street',
                'suburb' => 'suburb',
                'neighbourhood' => 'suburb',
                'district' => 'suburb',
                'city' => 'city',
                'town' => 'city',
                'village' => 'city',
                'county' => 'district',
                'state_district' => 'district',
                'state' => 'state',
                'postcode' => 'postcode',
                'country' => 'country',
                'country_code' => 'country_code',
            ]);

            $confidence = null;
            if (isset($item['rank']) && is_array($item['rank']) && isset($item['rank']['confidence']) && is_numeric($item['rank']['confidence'])) {
                $confidence = round(max(0.0, min(1.0, (float) $item['rank']['confidence'])), 4);
            }

            $results[] = new GeocodeResult(
                provider: $this->getName(),
                formatted: trim($item['formatted']),
                lat: (float) $item['lat'],
                lng: (float) $item['lon'],
                components: $components,
                placeId: isset($item['place_id']) && is_scalar($item['place_id']) ? (string) $item['place_id'] : null,
                resultType: isset($item['result_type']) && is_string($item['result_type']) ? $item['result_type'] : null,
                confidence: $confidence,
                attribution: self::ATTRIBUTION,
                retrievedAt: $retrievedAt,
            );
        }

        return $results;
    }
}
