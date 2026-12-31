<?php

declare(strict_types=1);

namespace Topukhan\Geokit\Enums;

enum Strategy: string
{
    case Fallback = 'fallback';
    case Parallel = 'parallel';
}
