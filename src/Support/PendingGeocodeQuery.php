<?php

declare(strict_types=1);

namespace Topukhan\Geokit\Support;

use Topukhan\Geokit\Data\GeocodeQuery;
use Topukhan\Geokit\Data\GeocodeResponse;
use Topukhan\Geokit\Data\GeocodeResult;
use Topukhan\Geokit\Enums\Strategy;
use Topukhan\Geokit\Exceptions\InvalidConfigurationException;
use Topukhan\Geokit\Services\GeocodingEngine;

final class PendingGeocodeQuery
{
    /** @var list<string>|null */
    private ?array $providers = null;

    private ?Strategy $strategy = null;

    private bool $useCache = true;

    private ?bool $throwOnFailure = null;

    /** @var array<string, mixed> */
    private array $options = [];

    /**
     * @param  list<string>|null  $countryCodes
     */
    public function __construct(
        private readonly GeocodingEngine $engine,
        private readonly string $query,
        private int $maxResults = 10,
        private ?array $countryCodes = ['bd'],
        private ?string $language = null,
    ) {}

    /**
     * Set country code restrictions, or pass null for unrestricted global search.
     *
     * @param  list<string>|null  $countryCodes
     */
    public function countryCodes(?array $countryCodes): self
    {
        $this->countryCodes = $countryCodes !== null
            ? ConfigParser::parseCountryCodes($countryCodes)
            : null;

        return $this;
    }

    /**
     * Shorthand for setting one or more country codes (e.g., 'bd' or ['bd', 'in']).
     *
     * @param  string|list<string>  $countryCodes
     */
    public function country(string|array $countryCodes): self
    {
        $this->countryCodes = ConfigParser::parseCountryCodes($countryCodes);

        return $this;
    }

    /**
     * Remove any country restriction for this query.
     */
    public function global(): self
    {
        $this->countryCodes = null;

        return $this;
    }

    public function language(?string $language): self
    {
        $this->language = $language;

        return $this;
    }

    public function limit(int $maxResults): self
    {
        $this->maxResults = $maxResults;

        return $this;
    }

    public function strategy(Strategy|string $strategy): self
    {
        if (is_string($strategy)) {
            $parsed = Strategy::tryFrom(strtolower(trim($strategy)));
            if ($parsed === null) {
                throw new InvalidConfigurationException("Invalid geocoding strategy [{$strategy}]. Supported: fallback, parallel.");
            }
            $this->strategy = $parsed;
        } else {
            $this->strategy = $strategy;
        }

        return $this;
    }

    /**
     * Restrict execution to specific provider(s).
     *
     * @param  string|list<string>  $providers
     */
    public function using(string|array $providers): self
    {
        $list = is_string($providers) ? [$providers] : $providers;
        $parsed = ConfigParser::parseProviderList($list);

        if ($parsed === []) {
            throw new InvalidConfigurationException('At least one valid provider name must be specified in using().');
        }

        $this->providers = $parsed;

        return $this;
    }

    public function withoutCache(): self
    {
        $this->useCache = false;

        return $this;
    }

    public function throwOnFailure(bool $throw = true): self
    {
        $this->throwOnFailure = $throw;

        return $this;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function withOptions(array $options): self
    {
        $this->options = array_merge($this->options, $options);

        return $this;
    }

    public function get(): GeocodeResponse
    {
        return $this->engine->forward(new GeocodeQuery(
            query: $this->query,
            maxResults: $this->maxResults,
            countryCodes: $this->countryCodes,
            language: $this->language,
            strategy: $this->strategy,
            providers: $this->providers,
            useCache: $this->useCache,
            throwOnFailure: $this->throwOnFailure,
            options: $this->options,
        ));
    }

    public function first(): ?GeocodeResult
    {
        return $this->get()->first();
    }
}
