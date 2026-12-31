<?php

declare(strict_types=1);

namespace Topukhan\Geokit\Console\Commands;

use Illuminate\Console\Command;
use Topukhan\Geokit\GeokitManager;

final class HealthCommand extends Command
{
    protected $signature = 'geokit:health {--json : Output provider health report as JSON}';

    protected $description = 'Display Geokit provider configuration, capabilities, and circuit breaker status.';

    public function handle(GeokitManager $geokit): int
    {
        $report = $geokit->health();

        if ((bool) $this->option('json')) {
            $payload = array_map(static fn ($health): array => $health->toArray(), $report);
            $this->line((string) json_encode($payload, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }

        $rows = [];
        foreach ($report as $health) {
            $ops = array_filter([
                $health->capabilities->supportsForward ? 'forward' : null,
                $health->capabilities->supportsReverse ? 'reverse' : null,
                $health->capabilities->supportsAutocomplete ? 'autocomplete' : null,
            ]);

            $rows[] = [
                $health->provider,
                $health->configured ? 'yes' : 'no',
                $health->available ? 'yes' : 'no',
                $health->circuitState->value,
                implode(', ', $ops),
                $health->capabilities->supportsParallel ? 'yes' : 'no',
                (string) $health->failureCount,
            ];
        }

        $this->table(
            ['Provider', 'Configured', 'Available', 'Circuit', 'Operations', 'Parallel', 'Failures'],
            $rows,
        );

        return self::SUCCESS;
    }
}
