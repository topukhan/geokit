<?php

declare(strict_types=1);

namespace Topukhan\Geokit\Exceptions;

class AllProvidersFailedException extends GeokitException
{
    /**
     * @param  array<string, string>  $errors
     */
    public function __construct(
        public readonly array $errors,
        string $message = 'All configured geocoding providers failed.',
    ) {
        parent::__construct($message);
    }
}
