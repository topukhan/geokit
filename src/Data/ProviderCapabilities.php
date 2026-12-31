<?php

declare(strict_types=1);

namespace Topukhan\Geokit\Data;

use JsonSerializable;

final readonly class ProviderCapabilities implements JsonSerializable
{
    public function __construct(
        public bool $supportsForward = true,
        public bool $supportsReverse = false,
        public bool $supportsAutocomplete = false,
        public bool $supportsParallel = true,
        public CachePolicy $cachePolicy = new CachePolicy,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'supports_forward' => $this->supportsForward,
            'supports_reverse' => $this->supportsReverse,
            'supports_autocomplete' => $this->supportsAutocomplete,
            'supports_parallel' => $this->supportsParallel,
            'cache_policy' => $this->cachePolicy->toArray(),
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
