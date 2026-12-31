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
use Topukhan\Geokit\Exceptions\InvalidConfigurationException;
use Topukhan\Geokit\Exceptions\ProviderUnavailableException;

final class LocationIQDriver extends AbstractGeocoder implements AutocompleteGeocoderInterface, ForwardGeocoderInterface, PoolableGeocoderInterface, ReverseGeocoderInterface
{
    private const REGIONS = [
        'us' => 'https://us1.locationiq.com',
        'eu' => 'https://eu1.locationiq.com',
    ];

    private const ATTRIBUTION = 'Search by LocationIQ.com | © OpenStreetMap contributors';

    // LocationIQ free tier allows caching responses for up to 48 hours.
    private const DEFAULT_MAX_CACHE_TTL = 172800;

    private readonly ?string $apiKey;

    private readonly string $baseUrl;

    public function __construct(
        ?string $apiKey,
        private readonly int $timeout = 10,
        string $region = 'us',
        private readonly bool $parallelEnabled = true,
        private readonly ?int $maxCacheTtlSeconds = self::DEFAULT_MAX_CACHE_TTL,
    ) {
        $trimmed = $apiKey !== null ? trim($apiKey) : '';
        $this->apiKey = $trimmed !== '' ? $trimmed : null;

        $normalizedRegion = strtolower(trim($region));

        if (! isset(self::REGIONS[$normalizedRegion])) {
            throw new InvalidConfigurationException("Invalid LocationIQ region [{$region}]. Supported regions: us, eu.");
        }

        $this->baseUrl = self::REGIONS[$normalizedRegion];
    }

    public function getName(): string
    {
        return 'locationiq';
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
            throw new ProviderUnavailableException($this->getName(), 'LocationIQ API key is not configured.');
        }

        return $this->parseForwardResponse($this->send($request), $query);
    }

    public function reverse(ReverseGeocodeQuery $query): array
    {
        $request = $this->prepareReverseRequest($query);

        if ($request === null) {
            throw new ProviderUnavailableException($this->getName(), 'LocationIQ API key is not configured.');
        }

        return $this->parseReverseResponse($this->send($request), $query);
    }

    public function autocomplete(AutocompleteQuery $query): array
    {
        $request = $this->prepareAutocompleteRequest($query);

        if ($request === null) {
            throw new ProviderUnavailableException($this->getName(), 'LocationIQ API key is not configured.');
        }

        return $this->parseAutocompleteResponse($this->send($request), $query);
    }

    public function prepareForwardRequest(GeocodeQuery $query): ?ProviderRequest
    {
        if (! $this->isConfigured()) {
            return null;
        }

        $params = [
            'q' => $query->query,
            'key' => (string) $this->apiKey,
            'limit' => min($query->maxResults, 20),
            'addressdetails' => 1,
            'format' => 'json',
        ];

        if ($query->countryCodes !== null && $query->countryCodes !== []) {
            $params['countrycodes'] = implode(',', $query->countryCodes);
        }

        if ($query->language !== null) {
            $params['accept-language'] = $query->language;
        }

        return new ProviderRequest(
            url: $this->baseUrl.'/v1/search',
            query: $params,
            timeout: $this->timeout,
        );
    }

    public function parseForwardResponse(Response $response, GeocodeQuery $query): array
    {
        return $this->parseListResponse($response);
    }

    public function prepareReverseRequest(ReverseGeocodeQuery $query): ?ProviderRequest
    {
        if (! $this->isConfigured()) {
            return null;
        }

        $params = [
            'lat' => $query->latitude,
            'lon' => $query->longitude,
            'key' => (string) $this->apiKey,
            'addressdetails' => 1,
            'format' => 'json',
        ];

        if ($query->language !== null) {
            $params['accept-language'] = $query->language;
        }

        return new ProviderRequest(
            url: $this->baseUrl.'/v1/reverse',
            query: $params,
            timeout: $this->timeout,
        );
    }

    public function parseReverseResponse(Response $response, ReverseGeocodeQuery $query): array
    {
        if ($this->isNoMatchResponse($response)) {
            return [];
        }

        $this->assertSuccessfulResponse($response);
        $data = $this->decodeJsonArray($response);

        if ($this->handleJsonErrorPayload($data, $response->status())) {
            return [];
        }

        $result = $this->transformItem($data, $this->nowIsoUtc());

        return $result !== null ? [$result] : [];
    }

    public function prepareAutocompleteRequest(AutocompleteQuery $query): ?ProviderRequest
    {
        if (! $this->isConfigured()) {
            return null;
        }

        $params = [
            'q' => $query->query,
            'key' => (string) $this->apiKey,
            'limit' => min($query->maxResults, 20),
            'format' => 'json',
        ];

        if ($query->countryCodes !== null && $query->countryCodes !== []) {
            $params['countrycodes'] = implode(',', $query->countryCodes);
        }

        if ($query->language !== null) {
            $params['accept-language'] = $query->language;
        }

        return new ProviderRequest(
            url: $this->baseUrl.'/v1/autocomplete',
            query: $params,
            timeout: $this->timeout,
        );
    }

    public function parseAutocompleteResponse(Response $response, AutocompleteQuery $query): array
    {
        return $this->parseListResponse($response);
    }

    /**
     * @return list<GeocodeResult>
     */
    private function parseListResponse(Response $response): array
    {
        if ($this->isNoMatchResponse($response)) {
            return [];
        }

        $this->assertSuccessfulResponse($response);
        $data = $this->decodeJsonArray($response);

        if ($this->handleJsonErrorPayload($data, $response->status())) {
            return [];
        }

        $retrievedAt = $this->nowIsoUtc();
        $results = [];

        foreach ($data as $item) {
            if (! is_array($item)) {
                continue;
            }

            $result = $this->transformItem($item, $retrievedAt);
            if ($result !== null) {
                $results[] = $result;
            }
        }

        return $results;
    }

    /**
     * LocationIQ returns HTTP 404 with {"error": "Unable to geocode"} when no match exists.
     */
    private function isNoMatchResponse(Response $response): bool
    {
        if ($response->status() !== 404) {
            return false;
        }

        $decoded = $response->json();

        return is_array($decoded)
            && isset($decoded['error'])
            && is_string($decoded['error'])
            && stripos($decoded['error'], 'unable to geocode') !== false;
    }

    /**
     * @param  array<mixed>  $item
     */
    private function transformItem(array $item, string $retrievedAt): ?GeocodeResult
    {
        if (
            ! isset($item['lat'], $item['lon'], $item['display_name'])
            || ! is_numeric($item['lat'])
            || ! is_numeric($item['lon'])
            || ! is_string($item['display_name'])
            || trim($item['display_name']) === ''
        ) {
            return null;
        }

        /** @var array<string, mixed> $address */
        $address = isset($item['address']) && is_array($item['address']) ? $item['address'] : [];

        $components = $this->mapComponents($address, [
            'house_number' => 'house_number',
            'road' => 'street',
            'street' => 'street',
            'suburb' => 'suburb',
            'neighbourhood' => 'suburb',
            'quarter' => 'suburb',
            'city' => 'city',
            'town' => 'city',
            'village' => 'city',
            'municipality' => 'city',
            'state_district' => 'district',
            'county' => 'district',
            'state' => 'state',
            'postcode' => 'postcode',
            'country' => 'country',
            'country_code' => 'country_code',
        ]);

        return new GeocodeResult(
            provider: $this->getName(),
            formatted: trim($item['display_name']),
            lat: (float) $item['lat'],
            lng: (float) $item['lon'],
            components: $components,
            placeId: isset($item['place_id']) && is_scalar($item['place_id']) ? (string) $item['place_id'] : null,
            resultType: isset($item['type']) && is_string($item['type']) ? $item['type'] : null,
            attribution: self::ATTRIBUTION,
            retrievedAt: $retrievedAt,
        );
    }
}
