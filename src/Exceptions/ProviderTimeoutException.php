<?php

declare(strict_types=1);

namespace Topukhan\Geokit\Exceptions;

use Throwable;

class ProviderTimeoutException extends ProviderException
{
    public function __construct(
        string $providerName,
        string $message = 'Provider request timed out.',
        ?Throwable $previous = null,
    ) {
        parent::__construct(
            providerName: $providerName,
            message: $message,
            statusCode: null,
            shouldTripCircuit: true,
            isRateLimit: false,
            previous: $previous,
        );
    }
}
