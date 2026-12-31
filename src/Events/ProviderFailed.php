<?php

declare(strict_types=1);

namespace Topukhan\Geokit\Events;

use Topukhan\Geokit\Enums\Operation;

final readonly class ProviderFailed
{
    public function __construct(
        public string $provider,
        public Operation $operation,
        public string $reason,
        public ?int $statusCode = null,
    ) {}
}
