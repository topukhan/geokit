<?php

declare(strict_types=1);

namespace Topukhan\Geokit\Exceptions;

use Throwable;

class RateLimitExceededException extends ProviderException
{
    public function __construct(
        string $providerName,
        string $message = 'Provider rate limit or quota exceeded.',
        ?int $statusCode = 429,
        public readonly ?int $retryAfterSeconds = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct(
            providerName: $providerName,
            message: $message,
            statusCode: $statusCode,
            shouldTripCircuit: true,
            isRateLimit: true,
            previous: $previous,
        );
    }
}
