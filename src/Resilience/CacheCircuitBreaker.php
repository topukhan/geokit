<?php

declare(strict_types=1);

namespace Topukhan\Geokit\Resilience;

use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Repository as CacheStoreRepository;
use Topukhan\Geokit\Contracts\CircuitBreakerInterface;
use Topukhan\Geokit\Enums\CircuitState;
use Topukhan\Geokit\Support\SecretRedactor;

final class CacheCircuitBreaker implements CircuitBreakerInterface
{
    private const STATE_TTL_SECONDS = 86400;

    private const HALF_OPEN_PROBE_TTL_SECONDS = 30;

    public function __construct(
        private readonly CacheFactory $cacheFactory,
        private readonly bool $enabled = true,
        private readonly ?string $store = null,
        private readonly string $prefix = 'geokit:v3:cb',
        private readonly int $failureThreshold = 3,
        private readonly int $cooldownSeconds = 300,
        private readonly int $rateLimitCooldownSeconds = 600,
    ) {}

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function allowRequest(string $provider): bool
    {
        if (! $this->enabled) {
            return true;
        }

        $record = $this->readRecord($provider);
        $state = $this->resolveEffectiveState($record);

        if ($state === CircuitState::Closed) {
            return true;
        }

        if ($state === CircuitState::Open) {
            return false;
        }

        // HALF_OPEN: allow only a single concurrent probe request via atomic cache add().
        $probeKey = $this->probeKey($provider);

        if (! $this->repository()->add($probeKey, time(), self::HALF_OPEN_PROBE_TTL_SECONDS)) {
            return false;
        }

        $record['state'] = CircuitState::HalfOpen->value;
        $this->writeRecord($provider, $record);

        return true;
    }

    public function recordSuccess(string $provider): void
    {
        if (! $this->enabled) {
            return;
        }

        $record = $this->readRecord($provider);
        if ($this->resolveEffectiveState($record) === CircuitState::HalfOpen) {
            $this->repository()->forget($this->probeKey($provider));
        }

        $this->writeRecord($provider, [
            'state' => CircuitState::Closed->value,
            'failure_count' => 0,
            'opened_at' => null,
            'cooldown_seconds' => $this->cooldownSeconds,
            'last_failure' => null,
            'last_failure_at' => null,
        ]);
    }

    public function recordFailure(
        string $provider,
        string $reason,
        bool $isRateLimit = false,
        ?int $retryAfterSeconds = null,
    ): void {
        if (! $this->enabled) {
            return;
        }

        $record = $this->readRecord($provider);
        $currentState = $this->resolveEffectiveState($record);

        if ($currentState === CircuitState::HalfOpen) {
            $this->repository()->forget($this->probeKey($provider));
        }

        $failureCount = $record['failure_count'] + 1;
        $sanitizedReason = SecretRedactor::redact($reason);
        $now = time();
        $nowIso = gmdate(DATE_ATOM, $now);

        $requestedCooldown = $isRateLimit
            ? max(1, $retryAfterSeconds ?? $this->rateLimitCooldownSeconds)
            : max(1, $this->cooldownSeconds);

        $shouldOpen = $isRateLimit
            || $currentState === CircuitState::Open
            || $currentState === CircuitState::HalfOpen
            || $failureCount >= max(1, $this->failureThreshold);

        $openedAt = $record['opened_at'];
        $cooldown = $requestedCooldown;

        if ($shouldOpen) {
            $newExpiresAt = $now + $requestedCooldown;
            $existingExpiresAt = ($currentState === CircuitState::Open && $openedAt !== null)
                ? ($openedAt + $record['cooldown_seconds'])
                : 0;

            // Never shorten an active longer cooldown (e.g., an in-flight 500 arriving after a 429).
            if ($existingExpiresAt > $newExpiresAt) {
                $cooldown = max(1, $existingExpiresAt - $now);
            }

            $openedAt = $now;
        }

        $this->writeRecord($provider, [
            'state' => $shouldOpen ? CircuitState::Open->value : CircuitState::Closed->value,
            'failure_count' => $failureCount,
            'opened_at' => $openedAt,
            'cooldown_seconds' => $cooldown,
            'last_failure' => $sanitizedReason,
            'last_failure_at' => $nowIso,
        ]);
    }

    public function state(string $provider): CircuitState
    {
        if (! $this->enabled) {
            return CircuitState::Closed;
        }

        return $this->resolveEffectiveState($this->readRecord($provider));
    }

    public function snapshot(string $provider): array
    {
        if (! $this->enabled) {
            return [
                'state' => CircuitState::Closed,
                'failure_count' => 0,
                'last_failure' => null,
                'last_failure_at' => null,
            ];
        }

        $record = $this->readRecord($provider);

        return [
            'state' => $this->resolveEffectiveState($record),
            'failure_count' => $record['failure_count'],
            'last_failure' => $record['last_failure'],
            'last_failure_at' => $record['last_failure_at'],
        ];
    }

    public function releaseProbe(string $provider): void
    {
        if (! $this->enabled) {
            return;
        }

        $this->repository()->forget($this->probeKey($provider));
    }

    public function reset(string $provider): void
    {
        $this->repository()->forget($this->stateKey($provider));
        $this->repository()->forget($this->probeKey($provider));
    }

    /**
     * @param  array{state: string, failure_count: int, opened_at: ?int, cooldown_seconds: int, last_failure: ?string, last_failure_at: ?string}  $record
     */
    private function resolveEffectiveState(array $record): CircuitState
    {
        $stored = CircuitState::tryFrom($record['state']) ?? CircuitState::Closed;

        if ($stored === CircuitState::Open && $record['opened_at'] !== null) {
            if (time() >= ($record['opened_at'] + $record['cooldown_seconds'])) {
                return CircuitState::HalfOpen;
            }
        }

        return $stored;
    }

    /**
     * @return array{state: string, failure_count: int, opened_at: ?int, cooldown_seconds: int, last_failure: ?string, last_failure_at: ?string}
     */
    private function readRecord(string $provider): array
    {
        $raw = $this->repository()->get($this->stateKey($provider));

        if (! is_array($raw)) {
            return [
                'state' => CircuitState::Closed->value,
                'failure_count' => 0,
                'opened_at' => null,
                'cooldown_seconds' => $this->cooldownSeconds,
                'last_failure' => null,
                'last_failure_at' => null,
            ];
        }

        return [
            'state' => is_string($raw['state'] ?? null) ? $raw['state'] : CircuitState::Closed->value,
            'failure_count' => is_numeric($raw['failure_count'] ?? null) ? (int) $raw['failure_count'] : 0,
            'opened_at' => is_numeric($raw['opened_at'] ?? null) ? (int) $raw['opened_at'] : null,
            'cooldown_seconds' => is_numeric($raw['cooldown_seconds'] ?? null) ? max(1, (int) $raw['cooldown_seconds']) : $this->cooldownSeconds,
            'last_failure' => is_string($raw['last_failure'] ?? null) ? $raw['last_failure'] : null,
            'last_failure_at' => is_string($raw['last_failure_at'] ?? null) ? $raw['last_failure_at'] : null,
        ];
    }

    /**
     * @param  array{state: string, failure_count: int, opened_at: ?int, cooldown_seconds: int, last_failure: ?string, last_failure_at: ?string}  $record
     */
    private function writeRecord(string $provider, array $record): void
    {
        $ttl = max(self::STATE_TTL_SECONDS, $record['cooldown_seconds'] * 2);
        $this->repository()->put($this->stateKey($provider), $record, $ttl);
    }

    private function stateKey(string $provider): string
    {
        return sprintf('%s:state:%s', $this->prefix, strtolower($provider));
    }

    private function probeKey(string $provider): string
    {
        return sprintf('%s:probe:%s', $this->prefix, strtolower($provider));
    }

    private function repository(): CacheStoreRepository
    {
        return $this->cacheFactory->store($this->store);
    }
}
