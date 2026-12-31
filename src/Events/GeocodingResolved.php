<?php

declare(strict_types=1);

namespace Topukhan\Geokit\Events;

use Topukhan\Geokit\Data\GeocodeResponse;

final readonly class GeocodingResolved
{
    public function __construct(
        public GeocodeResponse $response,
        public float $durationMs,
    ) {}
}
