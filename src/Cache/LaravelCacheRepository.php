<?php

declare(strict_types=1);

namespace Topukhan\Geokit\Cache;

use Closure;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository as CacheStoreRepository;
use Topukhan\Geokit\Contracts\CacheRepositoryInterface;
use Topukhan\Geokit\Data\GeocodeResponse;

final class LaravelCacheRepository implements CacheRepositoryInterface
{
    public function __construct(
        private readonly CacheFactory $cacheFactory,
        private readonly bool $enabled = true,
        private readonly ?string $store = null,
        private readonly string $prefix = 'geokit:v3',
        private readonly int $lockSeconds = 10,
    ) {}

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function get(string $key): ?GeocodeResponse
    {
        if (! $this->enabled) {
            return null;
        }

        $payload = $this->repository()->get($this->namespacedKey($key));

        if (! is_array($payload)) {
            return null;
        }

        return GeocodeResponse::fromArray($payload)->asCached();
    }

    public function put(string $key, GeocodeResponse $response, int $ttlSeconds): void
    {
        if (! $this->enabled || $ttlSeconds <= 0) {
            return;
        }

        $this->repository()->put($this->namespacedKey($key), $response->toArray(), $ttlSeconds);
    }

    public function withLock(string $key, Closure $resolver): mixed
    {
        if (! $this->enabled || $this->lockSeconds <= 0) {
            return $resolver();
        }

        $store = $this->repository()->getStore();

        if (! $store instanceof LockProvider) {
            return $resolver();
        }

        $lockKey = $this->prefix.':lock:'.hash('sha256', $key);
        $lock = $store->lock($lockKey, $this->lockSeconds);

        try {
            return $lock->block(min($this->lockSeconds, 5), $resolver);
        } catch (LockTimeoutException) {
            return $resolver();
        }
    }

    public function flushNamespace(): void
    {
        $repo = $this->repository();
        $genKey = $this->generationKey();

        if (! $repo->has($genKey)) {
            $repo->forever($genKey, 2);

            return;
        }

        $incremented = $repo->increment($genKey);
        if ($incremented === false) {
            $repo->forever($genKey, $this->generation() + 1);
        }
    }

    public function generation(): int
    {
        $value = $this->repository()->get($this->generationKey());

        return is_numeric($value) && (int) $value >= 1 ? (int) $value : 1;
    }

    private function namespacedKey(string $key): string
    {
        return sprintf('%s:g%d:%s', $this->prefix, $this->generation(), $key);
    }

    private function generationKey(): string
    {
        return $this->prefix.':generation';
    }

    private function repository(): CacheStoreRepository
    {
        return $this->cacheFactory->store($this->store);
    }
}
