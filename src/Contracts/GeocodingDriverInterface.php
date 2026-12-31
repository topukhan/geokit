<?php

declare(strict_types=1);

namespace Topukhan\Geokit\Contracts;

use Topukhan\Geokit\Data\ProviderCapabilities;

interface GeocodingDriverInterface
{
    /**
     * Unique lowercase provider identifier (e.g., "geoapify", "locationiq", "nominatim").
     */
    public function getName(): string;

    /**
     * Whether this provider has all required configuration (API key, valid URL, etc.).
     */
    public function isConfigured(): bool;

    /**
     * Declare supported operations, parallel eligibility, and caching/attribution policy.
     */
    public function capabilities(): ProviderCapabilities;
}
