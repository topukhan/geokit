<?php

declare(strict_types=1);

namespace Topukhan\Geokit\Exceptions;

use Throwable;

class InvalidCredentialsException extends ProviderException
{
    public function __construct(
        string $providerName,
        string $message = 'Invalid or unauthorized provider credentials.',
        ?int $statusCode = 401,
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
