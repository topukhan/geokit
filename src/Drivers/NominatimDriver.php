<?php

declare(strict_types=1);

namespace Topukhan\Geokit\Drivers;

use Closure;
use Illuminate\Http\Client\Response;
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
use Topukhan\Geokit\Support\UrlValidator;

final class NominatimDriver extends AbstractGeocoder implements ForwardGeocoderInterface, PoolableGeocoderInterface, ReverseGeocoderInterface
{
    public const DEFAULT_BASE_URL = 'https://nominatim.openstreetmap.org';

    private const ATTRIBUTION = '© OpenStreetMap contributors';

    private readonly string $userAgent;

    private readonly string $baseUrl;

    private readonly bool $isPublicInstance;

    /**
     * @param  (Closure(string): list<string>)|null  $hostResolver
     */
    public function __construct(
        private readonly int $timeout = 10,
        string $userAgent = 'Geokit Laravel Package/3.0',
        string $baseUrl = self::DEFAULT_BASE_URL,
        bool $allowPrivateBaseUrl = false,
        private readonly ?bool $parallelEnabled = null,
        private readonly ?int $maxCacheTtlSeconds = null,
        ?Closure $hostResolver = null,
    ) {
        $this->userAgent = trim($userAgent);
        $this->baseUrl = UrlValidator::validateBaseUrl($baseUrl, $allowPrivateBaseUrl, $hostResolver);

        $parsedHost = parse_url($this->baseUrl, PHP_URL_HOST);
        $normalizedHost = is_string($parsedHost) ? rtrim(strtolower(trim($parsedHost, '[]')), '.') : '';
        $this->isPublicInstance = $normalizedHost === 'nominatim.openstreetmap.org';
    }

    public function getName(): string
    {
        return 'nominatim';
    }

    public function isConfigured(): bool
    {
        return $this->userAgent !== '';
    }

    public function capabilities(): ProviderCapabilities
    {
        // Public OSM Nominatim has a strict 1 req/sec policy and prohibits heavy/autocomplete usage.
        // Self-hosted Nominatim instances can safely run in parallel by default.
        $supportsParallel = $this->parallelEnabled ?? ! $this->isPublicInstance;

        return new ProviderCapabilities(
            supportsForward: true,
            supportsReverse: true,
            supportsAutocomplete: false,
            supportsParallel: $supportsParallel,
            cachePolicy: new CachePolicy(
                cacheable: true,
                maxTtlSeconds: $this->maxCacheTtlSeconds,
                allowDatabaseStorage: true,
                requiresAttribution: true,
                attributionText: self::ATTRIBUTION,
            ),
        );
    }

    public function forward(GeocodeQuery $query): array
    {
        $request = $this->prepareForwardRequest($query);

        if ($request === null) {
            return [];
        }

        return $this->parseForwardResponse($this->send($request), $query);
    }

    public function reverse(ReverseGeocodeQuery $query): array
    {
        $request = $this->prepareReverseRequest($query);

        if ($request === null) {
            return [];
        }

        return $this->parseReverseResponse($this->send($request), $query);
    }

    public function prepareForwardRequest(GeocodeQuery $query): ?ProviderRequest
    {
        if (! $this->isConfigured()) {
            return null;
        }

        $params = [
            'q' => $query->query,
            'format' => 'jsonv2',
            'limit' => min($query->maxResults, 50),
            'addressdetails' => 1,
            'extratags' => 0,
            'namedetails' => 0,
        ];

        if ($query->countryCodes !== null && $query->countryCodes !== []) {
            $params['countrycodes'] = implode(',', $query->countryCodes);
        }

        $headers = [
            'User-Agent' => $this->userAgent,
        ];

        if ($query->language !== null) {
            $headers['Accept-Language'] = $query->language;
        }

        return new ProviderRequest(
            url: $this->baseUrl.'/search',
            query: $params,
            headers: $headers,
            timeout: $this->timeout,
        );
    }

    public function parseForwardResponse(Response $response, GeocodeQuery $query): array
    {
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

    public function prepareReverseRequest(ReverseGeocodeQuery $query): ?ProviderRequest
    {
        if (! $this->isConfigured()) {
            return null;
        }

        $params = [
            'lat' => $query->latitude,
            'lon' => $query->longitude,
            'format' => 'jsonv2',
            'addressdetails' => 1,
        ];

        $headers = [
            'User-Agent' => $this->userAgent,
        ];

        if ($query->language !== null) {
            $headers['Accept-Language'] = $query->language;
        }

        return new ProviderRequest(
            url: $this->baseUrl.'/reverse',
            query: $params,
            headers: $headers,
            timeout: $this->timeout,
        );
    }

    public function parseReverseResponse(Response $response, ReverseGeocodeQuery $query): array
    {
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
        return null;
    }

    public function parseAutocompleteResponse(Response $response, AutocompleteQuery $query): array
    {
        return [];
    }

    /**
     * @param  array<mixed>  $item
     */
    private function transformItem(array $item, string $retrievedAt): ?GeocodeResult
    {
        if (
            ! isset($item['lat'], $item['lon'])
            || ! is_numeric($item['lat'])
            || ! is_numeric($item['lon'])
        ) {
            return null;
        }

        $formatted = isset($item['display_name']) && is_string($item['display_name'])
            ? trim($item['display_name'])
            : '';

        if ($formatted === '') {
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
            'county' => 'district',
            'state_district' => 'district',
            'state' => 'state',
            'postcode' => 'postcode',
            'country' => 'country',
            'country_code' => 'country_code',
        ]);

        return new GeocodeResult(
            provider: $this->getName(),
            formatted: $formatted,
            lat: (float) $item['lat'],
            lng: (float) $item['lon'],
            components: $components,
            placeId: isset($item['place_id']) && is_scalar($item['place_id']) ? (string) $item['place_id'] : null,
            resultType: isset($item['addresstype']) && is_string($item['addresstype'])
                ? $item['addresstype']
                : (isset($item['type']) && is_string($item['type']) ? $item['type'] : null),
            attribution: self::ATTRIBUTION,
            retrievedAt: $retrievedAt,
        );
    }
}
