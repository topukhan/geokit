<?php

declare(strict_types=1);

namespace Topukhan\Geokit\Data;

use JsonSerializable;

final readonly class ConfidenceBreakdown implements JsonSerializable
{
    public function __construct(
        public float $total,
        public float $agreement,
        public float $completeness,
        public float $relevance,
        public float $providerWeight,
    ) {}

    /**
     * @return array<string, float>
     */
    public function toArray(): array
    {
        return [
            'total' => $this->total,
            'agreement' => $this->agreement,
            'completeness' => $this->completeness,
            'relevance' => $this->relevance,
            'provider_weight' => $this->providerWeight,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            total: (float) ($data['total'] ?? 0.0),
            agreement: (float) ($data['agreement'] ?? 0.0),
            completeness: (float) ($data['completeness'] ?? 0.0),
            relevance: (float) ($data['relevance'] ?? 0.0),
            providerWeight: (float) ($data['provider_weight'] ?? 0.0),
        );
    }

    /**
     * @return array<string, float>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
