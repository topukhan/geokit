<?php

declare(strict_types=1);

namespace Topukhan\Geokit\Data;

use Topukhan\Geokit\Enums\Strategy;
use Topukhan\Geokit\Exceptions\InvalidConfigurationException;

final readonly class ReverseGeocodeQuery
{
    public int $maxResults;

    public ?string $language;

    /** @var list<string>|null */
    public ?array $providers;

    /**
     * @param  list<string>|null  $providers
     * @param  array<string, mixed>  $options
     */
    public function __construct(
        public float $latitude,
        public float $longitude,
        int $maxResults = 1,
        ?string $language = null,
        public ?Strategy $strategy = null,
        ?array $providers = null,
        public bool $useCache = true,
        public ?bool $throwOnFailure = null,
        public array $options = [],
    ) {
        if (! is_finite($latitude) || $latitude < -90.0 || $latitude > 90.0) {
            throw new InvalidConfigurationException('Latitude must be a finite number between -90 and 90 degrees.');
        }

        if (! is_finite($longitude) || $longitude < -180.0 || $longitude > 180.0) {
            throw new InvalidConfigurationException('Longitude must be a finite number between -180 and 180 degrees.');
        }

        $this->maxResults = max(1, min($maxResults, 20));
        $this->language = $language !== null && trim($language) !== '' ? strtolower(trim($language)) : null;
        $this->providers = $providers !== null ? array_values(array_unique(array_map('strtolower', $providers))) : null;
    }

    public function formattedCoordinates(): string
    {
        $lat = round($this->latitude, 6) + 0.0;
        $lng = round($this->longitude, 6) + 0.0;

        return sprintf('%.6f,%.6f', $lat, $lng);
    }

    public function cacheBucketKey(): string
    {
        // 5 decimal places (~1.1m precision) improves cache hit rate while preserving address accuracy.
        $lat = round($this->latitude, 5) + 0.0;
        $lng = round($this->longitude, 5) + 0.0;

        return sprintf('%.5f,%.5f', $lat, $lng);
    }
}
