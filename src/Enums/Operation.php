<?php

declare(strict_types=1);

namespace Topukhan\Geokit\Enums;

enum Operation: string
{
    case Forward = 'forward';
    case Reverse = 'reverse';
    case Autocomplete = 'autocomplete';
}
