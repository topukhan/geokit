<?php

declare(strict_types=1);

namespace Topukhan\Geokit\Data;

final readonly class ProviderRequest
{
    /**
     * @param  array<string, scalar>  $query
     * @param  array<string, string>  $headers
     */
    public function __construct(
        public string $url,
        public array $query = [],
        public array $headers = [],
        public int $timeout = 10,
        public string $method = 'GET',
    ) {}
}
