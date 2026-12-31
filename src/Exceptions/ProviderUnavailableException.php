<?php

declare(strict_types=1);

namespace Topukhan\Geokit\Exceptions;

use Throwable;

class ProviderUnavailableException extends ProviderException
{
    public function __construct(
        string $providerName,
        string $message = 'Provider is currently unavailable.',
        ?int $statusCode = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct(
            providerName: $providerName,
            message: $message,
            statusCode: $statusCode,
            shouldTripCircuit: false,
            isRateLimit: false,
            previous: $previous,
        );
    }
}
