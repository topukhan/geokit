<?php

declare(strict_types=1);

namespace Topukhan\Geokit\Contracts;

use Closure;
use Topukhan\Geokit\Data\GeocodeResponse;

interface CacheRepositoryInterface
{
    public function isEnabled(): bool;

    public function get(string $key): ?GeocodeResponse;

    public function put(string $key, GeocodeResponse $response, int $ttlSeconds): void;

    /**
     * Execute a resolver under a single-flight lock when supported by the cache store.
     *
     * @template T
     *
     * @param  Closure(): T  $resolver
     * @return T
     */
    public function withLock(string $key, Closure $resolver): mixed;

    /**
     * Invalidate only Geokit cache entries via namespace generation bump.
     */
    public function flushNamespace(): void;

    public function generation(): int;
}
