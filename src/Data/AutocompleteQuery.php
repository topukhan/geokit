<?php

declare(strict_types=1);

namespace Topukhan\Geokit\Data;

use Topukhan\Geokit\Enums\Strategy;

final readonly class AutocompleteQuery
{
    public string $query;

    public int $maxResults;

    /** @var list<string>|null */
    public ?array $countryCodes;

    public ?string $language;

    /** @var list<string>|null */
    public ?array $providers;

    /**
     * @param  list<string>|null  $countryCodes
     * @param  list<string>|null  $providers
     * @param  array<string, mixed>  $options
     */
    public function __construct(
        string $query,
        int $maxResults = 5,
        ?array $countryCodes = null,
        ?string $language = null,
        public ?Strategy $strategy = null,
        ?array $providers = null,
        public bool $useCache = true,
        public ?bool $throwOnFailure = null,
        public array $options = [],
    ) {
        $this->query = trim($query);
        $this->maxResults = max(1, min($maxResults, 20));
        $normalized = $countryCodes !== null ? self::normalizeCountryCodes($countryCodes) : null;
        $this->countryCodes = ($normalized !== null && $normalized !== []) ? $normalized : null;
        $this->language = $language !== null && trim($language) !== '' ? strtolower(trim($language)) : null;
        $this->providers = $providers !== null ? array_values(array_unique(array_map('strtolower', $providers))) : null;
    }

    public function normalizedQuery(): string
    {
        $collapsed = preg_replace('/\s+/u', ' ', mb_strtolower($this->query));

        return trim($collapsed ?? mb_strtolower($this->query));
    }

    /**
     * @param  list<string>  $codes
     * @return list<string>
     */
    private static function normalizeCountryCodes(array $codes): array
    {
        $normalized = [];

        foreach ($codes as $code) {
            $clean = strtolower(trim($code));
            if ($clean !== '') {
                $normalized[] = $clean;
            }
        }

        $normalized = array_values(array_unique($normalized));
        sort($normalized);

        return $normalized;
    }
}
