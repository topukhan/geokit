<?php

declare(strict_types=1);

namespace Topukhan\Geokit\Data;

use JsonSerializable;

final readonly class GeocodeResult implements JsonSerializable
{
    /** @var list<string> */
    public array $sourceProviders;

    /**
     * @param  array<string, string>  $components
     * @param  list<string>  $sourceProviders
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public string $provider,
        public string $formatted,
        public float $lat,
        public float $lng,
        public array $components = [],
        public ?string $placeId = null,
        public ?string $resultType = null,
        public ?float $confidence = null,
        public ?ConfidenceBreakdown $confidenceBreakdown = null,
        array $sourceProviders = [],
        public ?string $attribution = null,
        public ?string $retrievedAt = null,
        public array $metadata = [],
    ) {
        $this->sourceProviders = $sourceProviders !== []
            ? array_values(array_unique($sourceProviders))
            : [$provider];
    }

    /**
     * Return a copy enriched with ranking metadata and merged provenance/components.
     *
     * @param  list<string>  $sourceProviders
     * @param  array<string, string>  $components
     */
    public function withRanking(
        float $confidence,
        ConfidenceBreakdown $breakdown,
        array $sourceProviders,
        array $components,
    ): self {
        return new self(
            provider: $this->provider,
            formatted: $this->formatted,
            lat: $this->lat,
            lng: $this->lng,
            components: $components,
            placeId: $this->placeId,
            resultType: $this->resultType,
            confidence: $confidence,
            confidenceBreakdown: $breakdown,
            sourceProviders: $sourceProviders,
            attribution: $this->attribution,
            retrievedAt: $this->retrievedAt,
            metadata: $this->metadata,
        );
    }

    /**
     * Convert the result to a structured array.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'provider' => $this->provider,
            'formatted' => $this->formatted,
            'lat' => $this->lat,
            'lng' => $this->lng,
            'components' => $this->components,
            'place_id' => $this->placeId,
            'result_type' => $this->resultType,
            'confidence' => $this->confidence,
            'confidence_breakdown' => $this->confidenceBreakdown?->toArray(),
            'source_providers' => $this->sourceProviders,
            'attribution' => $this->attribution,
            'retrieved_at' => $this->retrievedAt,
            'metadata' => $this->metadata,
        ];
    }

    /**
     * Create a GeocodeResult from a serialized array.
     *
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $components = [];
        if (isset($data['components']) && is_array($data['components'])) {
            foreach ($data['components'] as $key => $value) {
                if (is_string($key) && is_scalar($value)) {
                    $components[$key] = (string) $value;
                }
            }
        }

        $sourceProviders = [];
        if (isset($data['source_providers']) && is_array($data['source_providers'])) {
            foreach ($data['source_providers'] as $source) {
                if (is_string($source) && $source !== '') {
                    $sourceProviders[] = $source;
                }
            }
        }

        $breakdown = isset($data['confidence_breakdown']) && is_array($data['confidence_breakdown'])
            ? ConfidenceBreakdown::fromArray($data['confidence_breakdown'])
            : null;

        /** @var array<string, mixed> $metadata */
        $metadata = isset($data['metadata']) && is_array($data['metadata']) ? $data['metadata'] : [];

        return new self(
            provider: is_string($data['provider'] ?? null) ? $data['provider'] : '',
            formatted: is_string($data['formatted'] ?? null) ? $data['formatted'] : '',
            lat: is_numeric($data['lat'] ?? null) ? (float) $data['lat'] : 0.0,
            lng: is_numeric($data['lng'] ?? null) ? (float) $data['lng'] : 0.0,
            components: $components,
            placeId: isset($data['place_id']) && is_string($data['place_id']) ? $data['place_id'] : null,
            resultType: isset($data['result_type']) && is_string($data['result_type']) ? $data['result_type'] : null,
            confidence: isset($data['confidence']) && is_numeric($data['confidence']) ? (float) $data['confidence'] : null,
            confidenceBreakdown: $breakdown,
            sourceProviders: $sourceProviders,
            attribution: isset($data['attribution']) && is_string($data['attribution']) ? $data['attribution'] : null,
            retrievedAt: isset($data['retrieved_at']) && is_string($data['retrieved_at']) ? $data['retrieved_at'] : null,
            metadata: $metadata,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
