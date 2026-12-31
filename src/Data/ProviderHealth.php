<?php

declare(strict_types=1);

namespace Topukhan\Geokit\Data;

use JsonSerializable;
use Topukhan\Geokit\Enums\CircuitState;

final readonly class ProviderHealth implements JsonSerializable
{
    public function __construct(
        public string $provider,
        public bool $configured,
        public bool $available,
        public CircuitState $circuitState,
        public ProviderCapabilities $capabilities,
        public int $failureCount = 0,
        public ?string $lastFailure = null,
        public ?string $lastFailureAt = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'provider' => $this->provider,
            'configured' => $this->configured,
            'available' => $this->available,
            'circuit_state' => $this->circuitState->value,
            'capabilities' => $this->capabilities->toArray(),
            'failure_count' => $this->failureCount,
            'last_failure' => $this->lastFailure,
            'last_failure_at' => $this->lastFailureAt,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
