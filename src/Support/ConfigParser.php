<?php

declare(strict_types=1);

namespace Topukhan\Geokit\Support;

final class ConfigParser
{
    /**
     * Parse configured country codes unambiguously.
     *
     * - `null`, `'*'`, `'global'`, `'null'`, `''`, or `[]` => `null` (unrestricted global search)
     * - `'bd'` or `'bd,in'` or `['bd', 'in']` => normalized sorted lowercase list `['bd', 'in']`
     *
     * @return list<string>|null
     */
    public static function parseCountryCodes(mixed $value): ?array
    {
        if ($value === null) {
            return null;
        }

        if (is_string($value)) {
            $trimmed = strtolower(trim($value));

            if ($trimmed === '' || $trimmed === '*' || $trimmed === 'null' || $trimmed === 'global') {
                return null;
            }

            $value = explode(',', $trimmed);
        }

        if (! is_array($value)) {
            return null;
        }

        $normalized = [];

        foreach ($value as $item) {
            if (! is_string($item)) {
                continue;
            }

            $clean = strtolower(trim($item));

            if ($clean === '') {
                continue;
            }

            if ($clean === '*' || $clean === 'global' || $clean === 'null') {
                return null;
            }

            if (preg_match('/^[a-z]{2}$/', $clean) === 1) {
                $normalized[] = $clean;
            }
        }

        if ($normalized === []) {
            return null;
        }

        $normalized = array_values(array_unique($normalized));
        sort($normalized);

        return $normalized;
    }

    /**
     * @return list<string>
     */
    public static function parseProviderList(mixed $value): array
    {
        if (is_string($value)) {
            $value = explode(',', $value);
        }

        if (! is_array($value)) {
            return [];
        }

        $providers = [];

        foreach ($value as $item) {
            if (! is_string($item)) {
                continue;
            }

            $clean = strtolower(trim($item));

            if ($clean !== '') {
                $providers[] = $clean;
            }
        }

        return array_values(array_unique($providers));
    }
}
