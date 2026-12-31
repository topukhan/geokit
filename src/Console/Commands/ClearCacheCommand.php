<?php

declare(strict_types=1);

namespace Topukhan\Geokit\Console\Commands;

use Illuminate\Console\Command;
use Topukhan\Geokit\GeokitManager;

final class ClearCacheCommand extends Command
{
    protected $signature = 'geokit:cache-clear';

    protected $description = 'Invalidate all Geokit cached geocoding entries without flushing unrelated application cache.';

    public function handle(GeokitManager $geokit): int
    {
        $geokit->clearCache();

        $this->components->info('Geokit cache namespace has been invalidated.');

        return self::SUCCESS;
    }
}
