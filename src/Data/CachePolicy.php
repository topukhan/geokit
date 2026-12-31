<?php

declare(strict_types=1);

namespace Topukhan\Geokit\Data;

use JsonSerializable;

final readonly class CachePolicy implements JsonSerializable
{
    public function __construct(
        public bool $cacheable = true,
        public ?int $maxTtlSeconds = null,
        public bool $allowDatabaseStorage = false,
        public bool $requiresAttribution = false,
        public ?string $attributionText = null,
    ) {}

    /**
     * @return array<string, bool|int|string|null>
     */
    public function toArray(): array
    {
        return [
            'cacheable' => $this->cacheable,
            'max_ttl_seconds' => $this->maxTtlSeconds,
            'allow_database_storage' => $this->allowDatabaseStorage,
            'requires_attribution' => $this->requiresAttribution,
            'attribution_text' => $this->attributionText,
        ];
    }

    /**
     * @return array<string, bool|int|string|null>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
