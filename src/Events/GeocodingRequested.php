<?php

declare(strict_types=1);

namespace Topukhan\Geokit\Events;

use Topukhan\Geokit\Enums\Operation;
use Topukhan\Geokit\Enums\Strategy;

final readonly class GeocodingRequested
{
    /**
     * @param  list<string>  $providers
     */
    public function __construct(
        public Operation $operation,
        public string $query,
        public Strategy $strategy,
        public array $providers,
    ) {}
}
