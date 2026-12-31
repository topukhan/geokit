<?php

declare(strict_types=1);

namespace Topukhan\Geokit\Exceptions;

use Throwable;

class ProviderException extends GeokitException
{
    public function __construct(
        public readonly string $providerName,
        string $message,
        public readonly ?int $statusCode = null,
        public readonly bool $shouldTripCircuit = true,
        public readonly bool $isRateLimit = false,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $statusCode ?? 0, $previous);
    }
}
