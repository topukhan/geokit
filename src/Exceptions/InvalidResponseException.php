<?php

declare(strict_types=1);

namespace Topukhan\Geokit\Exceptions;

use Throwable;

class InvalidResponseException extends ProviderException
{
    public function __construct(
        string $providerName,
        string $message = 'Provider returned an invalid or malformed response.',
        ?int $statusCode = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct(
            providerName: $providerName,
            message: $message,
            statusCode: $statusCode,
            shouldTripCircuit: true,
            isRateLimit: false,
            previous: $previous,
        );
    }
}
