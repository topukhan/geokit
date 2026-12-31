<?php

declare(strict_types=1);

namespace Topukhan\Geokit\Data;

use Countable;
use JsonSerializable;
use Topukhan\Geokit\Enums\Operation;
use Topukhan\Geokit\Enums\Strategy;

final readonly class GeocodeResponse implements Countable, JsonSerializable
{
    /** @var list<GeocodeResult> */
    public array $results;

    /** @var list<string> */
    public array $failedProviders;

    /**
     * @param  array<GeocodeResult>  $results
     * @param  array<string>  $failedProviders
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public string $query,
        array $results,
        public bool $usedFallback = false,
        array $failedProviders = [],
        public Operation $operation = Operation::Forward,
        public Strategy $strategy = Strategy::Fallback,
        public bool $cached = false,
        public array $metadata = [],
    ) {
        $this->results = array_values($results);
        $this->failedProviders = array_values(array_unique($failedProviders));
    }

    public function hasResults(): bool
    {
        return $this->results !== [];
    }

    public function count(): int
    {
        return count($this->results);
    }

    public function first(): ?GeocodeResult
    {
        return $this->results[0] ?? null;
    }

    public function asCached(): self
    {
        return new self(
            query: $this->query,
            results: $this->results,
            usedFallback: $this->usedFallback,
            failedProviders: $this->failedProviders,
            operation: $this->operation,
            strategy: $this->strategy,
            cached: true,
            metadata: $this->metadata,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'query' => $this->query,
            'operation' => $this->operation->value,
            'strategy' => $this->strategy->value,
            'cached' => $this->cached,
            'results' => array_map(static fn (GeocodeResult $result): array => $result->toArray(), $this->results),
            'usedFallback' => $this->usedFallback,
            'failedProviders' => $this->failedProviders,
            'metadata' => $this->metadata,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $results = [];
        if (isset($data['results']) && is_array($data['results'])) {
            foreach ($data['results'] as $item) {
                if (is_array($item)) {
                    $results[] = GeocodeResult::fromArray($item);
                }
            }
        }

        $failedProviders = [];
        if (isset($data['failedProviders']) && is_array($data['failedProviders'])) {
            foreach ($data['failedProviders'] as $provider) {
                if (is_string($provider) && $provider !== '') {
                    $failedProviders[] = $provider;
                }
            }
        }

        $operation = is_string($data['operation'] ?? null)
            ? (Operation::tryFrom($data['operation']) ?? Operation::Forward)
            : Operation::Forward;

        $strategy = is_string($data['strategy'] ?? null)
            ? (Strategy::tryFrom($data['strategy']) ?? Strategy::Fallback)
            : Strategy::Fallback;

        /** @var array<string, mixed> $metadata */
        $metadata = isset($data['metadata']) && is_array($data['metadata']) ? $data['metadata'] : [];

        return new self(
            query: is_string($data['query'] ?? null) ? $data['query'] : '',
            results: $results,
            usedFallback: (bool) ($data['usedFallback'] ?? false),
            failedProviders: $failedProviders,
            operation: $operation,
            strategy: $strategy,
            cached: (bool) ($data['cached'] ?? false),
            metadata: $metadata,
        );
    }

    public function toJson(int $options = 0): string
    {
        return (string) json_encode($this->toArray(), $options | JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
