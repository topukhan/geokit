<?php

declare(strict_types=1);

namespace Topukhan\Geokit\Events;

use Topukhan\Geokit\Enums\Operation;

final readonly class GeocodingFailed
{
    /**
     * @param  array<string, string>  $errors
     */
    public function __construct(
        public Operation $operation,
        public string $query,
        public array $errors,
    ) {}
}
