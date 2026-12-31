<?php

declare(strict_types=1);

namespace Topukhan\Geokit\Contracts;

use Topukhan\Geokit\Enums\CircuitState;

interface CircuitBreakerInterface
{
    public function isEnabled(): bool;

    public function allowRequest(string $provider): bool;

    public function recordSuccess(string $provider): void;

    public function recordFailure(
        string $provider,
        string $reason,
        bool $isRateLimit = false,
        ?int $retryAfterSeconds = null,
    ): void;

    public function state(string $provider): CircuitState;

    /**
     * @return array{state: CircuitState, failure_count: int, last_failure: ?string, last_failure_at: ?string}
     */
    public function snapshot(string $provider): array;

    public function releaseProbe(string $provider): void;

    public function reset(string $provider): void;
}
