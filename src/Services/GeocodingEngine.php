<?php

declare(strict_types=1);

namespace Topukhan\Geokit\Services;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;
use Topukhan\Geokit\Contracts\AutocompleteGeocoderInterface;
use Topukhan\Geokit\Contracts\CacheRepositoryInterface;
use Topukhan\Geokit\Contracts\CircuitBreakerInterface;
use Topukhan\Geokit\Contracts\ForwardGeocoderInterface;
use Topukhan\Geokit\Contracts\GeocodingDriverInterface;
use Topukhan\Geokit\Contracts\PoolableGeocoderInterface;
use Topukhan\Geokit\Contracts\ReverseGeocoderInterface;
use Topukhan\Geokit\Data\AutocompleteQuery;
use Topukhan\Geokit\Data\GeocodeQuery;
use Topukhan\Geokit\Data\GeocodeResponse;
use Topukhan\Geokit\Data\GeocodeResult;
use Topukhan\Geokit\Data\ProviderRequest;
use Topukhan\Geokit\Data\ReverseGeocodeQuery;
use Topukhan\Geokit\Enums\Operation;
use Topukhan\Geokit\Enums\Strategy;
use Topukhan\Geokit\Events\GeocodingFailed;
use Topukhan\Geokit\Events\GeocodingRequested;
use Topukhan\Geokit\Events\GeocodingResolved;
use Topukhan\Geokit\Events\ProviderFailed;
use Topukhan\Geokit\Exceptions\AllProvidersFailedException;
use Topukhan\Geokit\Exceptions\ProviderException;
use Topukhan\Geokit\Exceptions\ProviderTimeoutException;
use Topukhan\Geokit\Exceptions\RateLimitExceededException;
use Topukhan\Geokit\Support\SecretRedactor;

final class GeocodingEngine
{
    public function __construct(
        private readonly DriverRegistry $registry,
        private readonly CacheRepositoryInterface $cache,
        private readonly CircuitBreakerInterface $circuitBreaker,
        private readonly ResultRanker $ranker,
        private readonly ConfigRepository $config,
        private readonly Dispatcher $events,
    ) {}

    public function forward(GeocodeQuery $query): GeocodeResponse
    {
        $strategy = $query->strategy ?? $this->defaultStrategy();

        if ($query->query === '') {
            return new GeocodeResponse(
                query: '',
                results: [],
                usedFallback: false,
                failedProviders: [],
                operation: Operation::Forward,
                strategy: $strategy,
            );
        }

        $providerNames = $query->providers ?? $this->registry->defaultProviders();
        $throwOnFailure = $query->throwOnFailure ?? (bool) $this->config->get('geokit.throw_on_failure', false);
        $cacheKey = $this->buildCacheKey(
            operation: Operation::Forward,
            identifier: $query->normalizedQuery(),
            countryCodes: $query->countryCodes,
            language: $query->language,
            maxResults: $query->maxResults,
            strategy: $strategy,
            providers: $providerNames,
            options: $query->options,
        );

        return $this->execute(
            operation: Operation::Forward,
            displayQuery: $query->query,
            rankingQuery: $query->query,
            maxResults: $query->maxResults,
            strategy: $strategy,
            providerNames: $providerNames,
            useCache: $query->useCache,
            throwOnFailure: $throwOnFailure,
            cacheKey: $cacheKey,
            queryDto: $query,
        );
    }

    public function reverse(ReverseGeocodeQuery $query): GeocodeResponse
    {
        $strategy = $query->strategy ?? $this->defaultStrategy();
        $providerNames = $query->providers ?? $this->registry->defaultProviders();
        $throwOnFailure = $query->throwOnFailure ?? (bool) $this->config->get('geokit.throw_on_failure', false);
        $cacheKey = $this->buildCacheKey(
            operation: Operation::Reverse,
            identifier: $query->cacheBucketKey(),
            countryCodes: null,
            language: $query->language,
            maxResults: $query->maxResults,
            strategy: $strategy,
            providers: $providerNames,
            options: $query->options,
        );

        return $this->execute(
            operation: Operation::Reverse,
            displayQuery: $query->formattedCoordinates(),
            rankingQuery: $query->formattedCoordinates(),
            maxResults: $query->maxResults,
            strategy: $strategy,
            providerNames: $providerNames,
            useCache: $query->useCache,
            throwOnFailure: $throwOnFailure,
            cacheKey: $cacheKey,
            queryDto: $query,
        );
    }

    public function autocomplete(AutocompleteQuery $query): GeocodeResponse
    {
        $strategy = $query->strategy ?? $this->defaultStrategy();

        if ($query->query === '') {
            return new GeocodeResponse(
                query: '',
                results: [],
                usedFallback: false,
                failedProviders: [],
                operation: Operation::Autocomplete,
                strategy: $strategy,
            );
        }

        $providerNames = $query->providers ?? $this->registry->defaultProviders();
        $throwOnFailure = $query->throwOnFailure ?? (bool) $this->config->get('geokit.throw_on_failure', false);
        $cacheKey = $this->buildCacheKey(
            operation: Operation::Autocomplete,
            identifier: $query->normalizedQuery(),
            countryCodes: $query->countryCodes,
            language: $query->language,
            maxResults: $query->maxResults,
            strategy: $strategy,
            providers: $providerNames,
            options: $query->options,
        );

        return $this->execute(
            operation: Operation::Autocomplete,
            displayQuery: $query->query,
            rankingQuery: $query->query,
            maxResults: $query->maxResults,
            strategy: $strategy,
            providerNames: $providerNames,
            useCache: $query->useCache,
            throwOnFailure: $throwOnFailure,
            cacheKey: $cacheKey,
            queryDto: $query,
        );
    }

    /**
     * @param  list<string>  $providerNames
     */
    private function execute(
        Operation $operation,
        string $displayQuery,
        string $rankingQuery,
        int $maxResults,
        Strategy $strategy,
        array $providerNames,
        bool $useCache,
        bool $throwOnFailure,
        string $cacheKey,
        GeocodeQuery|ReverseGeocodeQuery|AutocompleteQuery $queryDto,
    ): GeocodeResponse {
        $startedAt = microtime(true);

        $this->events->dispatch(new GeocodingRequested(
            operation: $operation,
            query: $displayQuery,
            strategy: $strategy,
            providers: $providerNames,
        ));

        if ($useCache && $this->cache->isEnabled()) {
            $cached = $this->cache->get($cacheKey);
            if ($cached !== null) {
                $this->events->dispatch(new GeocodingResolved($cached, $this->elapsedMs($startedAt)));

                return $cached;
            }
        }

        $resolver = function () use (
            $operation,
            $displayQuery,
            $rankingQuery,
            $maxResults,
            $strategy,
            $providerNames,
            $useCache,
            $throwOnFailure,
            $cacheKey,
            $queryDto,
        ): GeocodeResponse {
            // Double-check cache after acquiring single-flight lock.
            if ($useCache && $this->cache->isEnabled()) {
                $cached = $this->cache->get($cacheKey);
                if ($cached !== null) {
                    return $cached;
                }
            }

            return $this->resolveFromProviders(
                operation: $operation,
                displayQuery: $displayQuery,
                rankingQuery: $rankingQuery,
                maxResults: $maxResults,
                strategy: $strategy,
                providerNames: $providerNames,
                useCache: $useCache,
                throwOnFailure: $throwOnFailure,
                cacheKey: $cacheKey,
                queryDto: $queryDto,
            );
        };

        $response = ($useCache && $this->cache->isEnabled())
            ? $this->cache->withLock($cacheKey, $resolver)
            : $resolver();

        $this->events->dispatch(new GeocodingResolved($response, $this->elapsedMs($startedAt)));

        return $response;
    }

    /**
     * @param  list<string>  $providerNames
     */
    private function resolveFromProviders(
        Operation $operation,
        string $displayQuery,
        string $rankingQuery,
        int $maxResults,
        Strategy $strategy,
        array $providerNames,
        bool $useCache,
        bool $throwOnFailure,
        string $cacheKey,
        GeocodeQuery|ReverseGeocodeQuery|AutocompleteQuery $queryDto,
    ): GeocodeResponse {
        if ($strategy === Strategy::Parallel) {
            return $this->runParallel(
                providerNames: $providerNames,
                operation: $operation,
                displayQuery: $displayQuery,
                rankingQuery: $rankingQuery,
                maxResults: $maxResults,
                useCache: $useCache,
                throwOnFailure: $throwOnFailure,
                cacheKey: $cacheKey,
                queryDto: $queryDto,
            );
        }

        return $this->runFallback(
            providerNames: $providerNames,
            operation: $operation,
            displayQuery: $displayQuery,
            rankingQuery: $rankingQuery,
            maxResults: $maxResults,
            useCache: $useCache,
            throwOnFailure: $throwOnFailure,
            cacheKey: $cacheKey,
            queryDto: $queryDto,
        );
    }

    /**
     * Lazily resolves drivers and checks circuit breakers per provider so short-circuiting
     * never leaks HALF_OPEN probe locks or triggers unnecessary cold-start DNS checks.
     *
     * @param  list<string>  $providerNames
     */
    private function runFallback(
        array $providerNames,
        Operation $operation,
        string $displayQuery,
        string $rankingQuery,
        int $maxResults,
        bool $useCache,
        bool $throwOnFailure,
        string $cacheKey,
        GeocodeQuery|ReverseGeocodeQuery|AutocompleteQuery $queryDto,
    ): GeocodeResponse {
        $failedProviders = [];
        $skippedUnconfigured = [];
        $attemptedProviders = [];
        $errors = [];
        $winningResults = [];
        $contributingDrivers = [];
        $hadSuccessfulProvider = false;
        $usedFallback = false;
        $configuredCandidateIndex = 0;

        foreach ($providerNames as $name) {
            if (! $this->registry->has($name)) {
                $failedProviders[] = $name;
                $errors[$name] = "Driver [{$name}] is not registered.";

                continue;
            }

            try {
                $driver = $this->registry->resolve($name);
            } catch (Throwable $exception) {
                $reason = SecretRedactor::redact($exception->getMessage());
                $failedProviders[] = $name;
                $errors[$name] = $reason;

                continue;
            }

            if (! $driver->isConfigured()) {
                $skippedUnconfigured[] = $name;

                continue;
            }

            if (! $this->supportsOperation($driver, $operation)) {
                continue;
            }

            $currentCandidateIndex = $configuredCandidateIndex++;

            if (! $this->circuitBreaker->allowRequest($name)) {
                $failedProviders[] = $name;
                $errors[$name] = "Driver [{$name}] circuit breaker is open.";

                continue;
            }

            $attemptedProviders[] = $name;

            try {
                $results = $this->invokeDriver($driver, $operation, $queryDto);
                $this->circuitBreaker->recordSuccess($name);
                $hadSuccessfulProvider = true;

                if ($results !== []) {
                    $winningResults = $results;
                    $contributingDrivers[] = $driver;
                    $usedFallback = $currentCandidateIndex > 0 || $failedProviders !== [];

                    break;
                }
            } catch (Throwable $exception) {
                $this->handleProviderFailure($name, $operation, $exception, $failedProviders, $errors);
            }
        }

        if (! $hadSuccessfulProvider) {
            if ($errors === [] && $skippedUnconfigured !== []) {
                foreach ($skippedUnconfigured as $skipped) {
                    $errors[$skipped] = "Driver [{$skipped}] is not configured.";
                }
            }

            if ($errors !== []) {
                $this->events->dispatch(new GeocodingFailed($operation, $displayQuery, $errors));

                if ($throwOnFailure) {
                    throw new AllProvidersFailedException($errors);
                }
            }
        }

        $weights = $this->buildWeightMap($contributingDrivers);
        $ranked = $this->ranker->rank(
            results: $winningResults,
            query: $rankingQuery,
            providerWeights: $weights,
            contributingProviderCount: max(1, count($contributingDrivers)),
            isCoordinateQuery: $operation === Operation::Reverse,
        );

        $sliced = array_slice($ranked, 0, $maxResults);

        $response = new GeocodeResponse(
            query: $displayQuery,
            results: $sliced,
            usedFallback: $usedFallback,
            failedProviders: $failedProviders,
            operation: $operation,
            strategy: Strategy::Fallback,
            cached: false,
            metadata: [
                'providers_attempted' => $attemptedProviders,
                'skipped_providers' => $skippedUnconfigured,
            ],
        );

        // Avoid caching degraded fallback responses so recovery is reflected promptly.
        if ($hadSuccessfulProvider && $failedProviders === []) {
            $this->storeInCache($cacheKey, $response, $contributingDrivers, $useCache);
        }

        return $response;
    }

    /**
     * @param  list<string>  $providerNames
     */
    private function runParallel(
        array $providerNames,
        Operation $operation,
        string $displayQuery,
        string $rankingQuery,
        int $maxResults,
        bool $useCache,
        bool $throwOnFailure,
        string $cacheKey,
        GeocodeQuery|ReverseGeocodeQuery|AutocompleteQuery $queryDto,
    ): GeocodeResponse {
        $failedProviders = [];
        $skippedUnconfigured = [];
        $errors = [];

        /** @var list<GeocodingDriverInterface> $parallelCandidates */
        $parallelCandidates = [];
        /** @var list<string> $fallbackCandidateNames */
        $fallbackCandidateNames = [];

        foreach ($providerNames as $name) {
            if (! $this->registry->has($name)) {
                $failedProviders[] = $name;
                $errors[$name] = "Driver [{$name}] is not registered.";

                continue;
            }

            try {
                $driver = $this->registry->resolve($name);
            } catch (Throwable $exception) {
                $failedProviders[] = $name;
                $errors[$name] = SecretRedactor::redact($exception->getMessage());

                continue;
            }

            if (! $driver->isConfigured()) {
                $skippedUnconfigured[] = $name;

                continue;
            }

            if (! $this->supportsOperation($driver, $operation)) {
                continue;
            }

            $fallbackCandidateNames[] = $name;

            if (! $driver->capabilities()->supportsParallel) {
                continue;
            }

            // Check circuit breaker ONLY after verifying operation + parallel support to avoid leaking probe locks.
            if (! $this->circuitBreaker->allowRequest($name)) {
                $failedProviders[] = $name;
                $errors[$name] = "Driver [{$name}] circuit breaker is open.";

                continue;
            }

            $parallelCandidates[] = $driver;
        }

        // If no candidate supports parallel execution (e.g., public Nominatim only), fall back cleanly.
        if ($parallelCandidates === [] && $fallbackCandidateNames !== [] && $failedProviders === []) {
            return $this->runFallback(
                providerNames: $fallbackCandidateNames,
                operation: $operation,
                displayQuery: $displayQuery,
                rankingQuery: $rankingQuery,
                maxResults: $maxResults,
                useCache: $useCache,
                throwOnFailure: $throwOnFailure,
                cacheKey: $cacheKey,
                queryDto: $queryDto,
            );
        }

        $allResults = [];
        $contributingDrivers = [];
        $succeededProviders = [];
        $attemptedProviders = [];
        $hadSuccessfulProvider = false;

        /** @var array<string, array{driver: PoolableGeocoderInterface, request: ProviderRequest}> $poolable */
        $poolable = [];
        /** @var list<GeocodingDriverInterface> $nonPoolable */
        $nonPoolable = [];

        foreach ($parallelCandidates as $driver) {
            if ($driver instanceof PoolableGeocoderInterface) {
                $request = $this->preparePoolRequest($driver, $operation, $queryDto);
                if ($request !== null) {
                    $poolable[$driver->getName()] = [
                        'driver' => $driver,
                        'request' => $request,
                    ];
                } else {
                    $this->circuitBreaker->releaseProbe($driver->getName());
                }

                continue;
            }

            $nonPoolable[] = $driver;
        }

        if ($poolable !== []) {
            $poolResponses = Http::pool(static function (Pool $pool) use ($poolable): array {
                $requests = [];

                foreach ($poolable as $name => $entry) {
                    $req = $entry['request'];
                    $method = strtoupper(trim($req->method));
                    $pending = $pool->as($name)
                        ->timeout($req->timeout)
                        ->withoutRedirecting()
                        ->withHeaders($req->headers);

                    $requests[] = $method === 'GET'
                        ? $pending->get($req->url, $req->query)
                        : $pending->send($method, $req->url, ['query' => $req->query]);
                }

                return $requests;
            });

            foreach ($poolable as $name => $entry) {
                $attemptedProviders[] = $name;
                $poolResponse = $poolResponses[$name] ?? null;

                try {
                    if ($poolResponse instanceof ConnectionException) {
                        // Never attach raw ConnectionException as $previous (may contain URL query API keys).
                        throw new ProviderTimeoutException(
                            providerName: $name,
                            message: sprintf('Provider [%s] request timed out or failed to connect.', $name),
                        );
                    }

                    if ($poolResponse instanceof Throwable) {
                        throw new ProviderException(
                            providerName: $name,
                            message: sprintf('Provider [%s] parallel transport failure.', $name),
                        );
                    }

                    if (! $poolResponse instanceof Response) {
                        throw new ProviderException(
                            providerName: $name,
                            message: sprintf('Provider [%s] did not return a valid HTTP response.', $name),
                        );
                    }

                    $results = $this->parsePoolResponse($entry['driver'], $poolResponse, $operation, $queryDto);
                    $this->circuitBreaker->recordSuccess($name);
                    $hadSuccessfulProvider = true;
                    $succeededProviders[] = $name;

                    if ($results !== []) {
                        $allResults = array_merge($allResults, $results);
                        $contributingDrivers[$name] = $entry['driver'];
                    }
                } catch (Throwable $exception) {
                    $this->handleProviderFailure($name, $operation, $exception, $failedProviders, $errors);
                }
            }
        }

        // Gracefully execute any custom non-poolable drivers.
        foreach ($nonPoolable as $driver) {
            $name = $driver->getName();
            $attemptedProviders[] = $name;

            try {
                $results = $this->invokeDriver($driver, $operation, $queryDto);
                $this->circuitBreaker->recordSuccess($name);
                $hadSuccessfulProvider = true;
                $succeededProviders[] = $name;

                if ($results !== []) {
                    $allResults = array_merge($allResults, $results);
                    $contributingDrivers[$name] = $driver;
                }
            } catch (Throwable $exception) {
                $this->handleProviderFailure($name, $operation, $exception, $failedProviders, $errors);
            }
        }

        if (! $hadSuccessfulProvider) {
            if ($errors === [] && $skippedUnconfigured !== []) {
                foreach ($skippedUnconfigured as $skipped) {
                    $errors[$skipped] = "Driver [{$skipped}] is not configured.";
                }
            }

            if ($errors !== []) {
                $this->events->dispatch(new GeocodingFailed($operation, $displayQuery, $errors));

                if ($throwOnFailure) {
                    throw new AllProvidersFailedException($errors);
                }
            }
        }

        $contributingList = array_values($contributingDrivers);
        $weights = $this->buildWeightMap($contributingList);

        $ranked = $this->ranker->rank(
            results: $allResults,
            query: $rankingQuery,
            providerWeights: $weights,
            contributingProviderCount: max(1, count($contributingList)),
            isCoordinateQuery: $operation === Operation::Reverse,
        );

        $sliced = array_slice($ranked, 0, $maxResults);

        $response = new GeocodeResponse(
            query: $displayQuery,
            results: $sliced,
            usedFallback: $failedProviders !== [] && $hadSuccessfulProvider,
            failedProviders: $failedProviders,
            operation: $operation,
            strategy: Strategy::Parallel,
            cached: false,
            metadata: [
                'providers_attempted' => $attemptedProviders,
                'providers_succeeded' => $succeededProviders,
                'skipped_providers' => $skippedUnconfigured,
            ],
        );

        // Avoid caching degraded partial-parallel responses so full consensus returns once providers recover.
        if ($hadSuccessfulProvider && $failedProviders === []) {
            $this->storeInCache($cacheKey, $response, $contributingList, $useCache);
        }

        return $response;
    }

    /**
     * @param  list<string>  $failedProviders
     * @param  array<string, string>  $errors
     */
    private function handleProviderFailure(
        string $providerName,
        Operation $operation,
        Throwable $exception,
        array &$failedProviders,
        array &$errors,
    ): void {
        $reason = SecretRedactor::redact($exception->getMessage());
        $statusCode = $exception instanceof ProviderException ? $exception->statusCode : null;
        $shouldTrip = $exception instanceof ProviderException ? $exception->shouldTripCircuit : true;
        $isRateLimit = $exception instanceof ProviderException ? $exception->isRateLimit : false;
        $retryAfter = $exception instanceof RateLimitExceededException ? $exception->retryAfterSeconds : null;

        if ($shouldTrip) {
            $this->circuitBreaker->recordFailure($providerName, $reason, $isRateLimit, $retryAfter);
        } else {
            // Release any HALF_OPEN probe lock on non-tripping client validation errors (e.g. HTTP 400).
            $this->circuitBreaker->releaseProbe($providerName);
        }

        $failedProviders[] = $providerName;
        $errors[$providerName] = $reason;

        $this->events->dispatch(new ProviderFailed(
            provider: $providerName,
            operation: $operation,
            reason: $reason,
            statusCode: $statusCode,
        ));
    }

    /**
     * @return list<GeocodeResult>
     */
    private function invokeDriver(
        GeocodingDriverInterface $driver,
        Operation $operation,
        GeocodeQuery|ReverseGeocodeQuery|AutocompleteQuery $queryDto,
    ): array {
        return match ($operation) {
            Operation::Forward => $driver instanceof ForwardGeocoderInterface && $queryDto instanceof GeocodeQuery
                ? $driver->forward($queryDto)
                : [],
            Operation::Reverse => $driver instanceof ReverseGeocoderInterface && $queryDto instanceof ReverseGeocodeQuery
                ? $driver->reverse($queryDto)
                : [],
            Operation::Autocomplete => $driver instanceof AutocompleteGeocoderInterface && $queryDto instanceof AutocompleteQuery
                ? $driver->autocomplete($queryDto)
                : [],
        };
    }

    private function preparePoolRequest(
        PoolableGeocoderInterface $driver,
        Operation $operation,
        GeocodeQuery|ReverseGeocodeQuery|AutocompleteQuery $queryDto,
    ): ?ProviderRequest {
        return match ($operation) {
            Operation::Forward => $queryDto instanceof GeocodeQuery ? $driver->prepareForwardRequest($queryDto) : null,
            Operation::Reverse => $queryDto instanceof ReverseGeocodeQuery ? $driver->prepareReverseRequest($queryDto) : null,
            Operation::Autocomplete => $queryDto instanceof AutocompleteQuery ? $driver->prepareAutocompleteRequest($queryDto) : null,
        };
    }

    /**
     * @return list<GeocodeResult>
     */
    private function parsePoolResponse(
        PoolableGeocoderInterface $driver,
        Response $response,
        Operation $operation,
        GeocodeQuery|ReverseGeocodeQuery|AutocompleteQuery $queryDto,
    ): array {
        return match ($operation) {
            Operation::Forward => $queryDto instanceof GeocodeQuery ? $driver->parseForwardResponse($response, $queryDto) : [],
            Operation::Reverse => $queryDto instanceof ReverseGeocodeQuery ? $driver->parseReverseResponse($response, $queryDto) : [],
            Operation::Autocomplete => $queryDto instanceof AutocompleteQuery ? $driver->parseAutocompleteResponse($response, $queryDto) : [],
        };
    }

    private function supportsOperation(GeocodingDriverInterface $driver, Operation $operation): bool
    {
        $capabilities = $driver->capabilities();

        return match ($operation) {
            Operation::Forward => $capabilities->supportsForward && $driver instanceof ForwardGeocoderInterface,
            Operation::Reverse => $capabilities->supportsReverse && $driver instanceof ReverseGeocoderInterface,
            Operation::Autocomplete => $capabilities->supportsAutocomplete && $driver instanceof AutocompleteGeocoderInterface,
        };
    }

    /**
     * @param  list<GeocodingDriverInterface>  $contributingDrivers
     */
    private function storeInCache(
        string $cacheKey,
        GeocodeResponse $response,
        array $contributingDrivers,
        bool $useCache,
    ): void {
        if (! $useCache || ! $this->cache->isEnabled() || ! $response->hasResults()) {
            return;
        }

        $configuredTtl = $this->config->get('geokit.cache.ttl', 86400);
        $effectiveTtl = is_numeric($configuredTtl) ? (int) $configuredTtl : 86400;

        foreach ($contributingDrivers as $driver) {
            $policy = $driver->capabilities()->cachePolicy;

            if (! $policy->cacheable) {
                return;
            }

            if ($policy->maxTtlSeconds !== null) {
                $effectiveTtl = min($effectiveTtl, $policy->maxTtlSeconds);
            }
        }

        if ($effectiveTtl > 0) {
            $this->cache->put($cacheKey, $response, $effectiveTtl);
        }
    }

    /**
     * @param  list<GeocodingDriverInterface>  $drivers
     * @return array<string, float>
     */
    private function buildWeightMap(array $drivers): array
    {
        $weights = [];

        foreach ($drivers as $driver) {
            $weights[$driver->getName()] = $this->registry->weight($driver->getName());
        }

        return $weights;
    }

    /**
     * @param  list<string>|null  $countryCodes
     * @param  list<string>  $providers
     * @param  array<string, mixed>  $options
     */
    private function buildCacheKey(
        Operation $operation,
        string $identifier,
        ?array $countryCodes,
        ?string $language,
        int $maxResults,
        Strategy $strategy,
        array $providers,
        array $options = [],
    ): string {
        $normalizedCountries = ($countryCodes === null || $countryCodes === [])
            ? '*'
            : implode(',', $countryCodes);

        $payload = [
            'op' => $operation->value,
            'id' => $identifier,
            'cc' => $normalizedCountries,
            'lang' => $language ?? '',
            'limit' => $maxResults,
            'strategy' => $strategy->value,
            'providers' => implode(',', $providers),
            'options' => $this->sortRecursive($options),
        ];

        return $operation->value.':'.hash('sha256', (string) json_encode($payload, JSON_THROW_ON_ERROR));
    }

    /**
     * @param  array<mixed>  $array
     * @return array<mixed>
     */
    private function sortRecursive(array $array): array
    {
        ksort($array);

        foreach ($array as $key => $value) {
            if (is_array($value)) {
                $array[$key] = $this->sortRecursive($value);
            }
        }

        return $array;
    }

    private function defaultStrategy(): Strategy
    {
        $configured = $this->config->get('geokit.default_strategy', Strategy::Fallback->value);

        return is_string($configured)
            ? (Strategy::tryFrom(strtolower($configured)) ?? Strategy::Fallback)
            : Strategy::Fallback;
    }

    private function elapsedMs(float $startedAt): float
    {
        return round((microtime(true) - $startedAt) * 1000.0, 2);
    }
}
