<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Default Resolution Strategy
    |--------------------------------------------------------------------------
    |
    | Supported: "fallback" (recommended default — stops on first healthy
    | provider that returns results) or "parallel" (concurrent Http::pool()
    | across enabled, healthy, parallel-capable providers with ranking).
    |
    */
    'default_strategy' => env('GEOKIT_STRATEGY', 'fallback'),

    /*
    |--------------------------------------------------------------------------
    | Default Providers Order
    |--------------------------------------------------------------------------
    |
    | Providers are tried in this order for fallback mode and ranked with
    | configured weights in parallel mode.
    |
    */
    'default_providers' => [
        'geoapify',
        'locationiq',
        'nominatim',
    ],

    /*
    |--------------------------------------------------------------------------
    | Default Country Restrictions
    |--------------------------------------------------------------------------
    |
    | Defaults to ['bd'] when GEOKIT_COUNTRY_CODES is not configured.
    | Set GEOKIT_COUNTRY_CODES="*" or country_codes => null for unrestricted
    | global search, or provide comma-separated ISO-3166-1 alpha-2 codes
    | such as "us,gb". Per-query overrides always take precedence.
    |
    */
    'country_codes' => env('GEOKIT_COUNTRY_CODES', 'bd'),

    /*
    |--------------------------------------------------------------------------
    | Default Language, Result Limits & Timeout
    |--------------------------------------------------------------------------
    */
    'language' => env('GEOKIT_LANGUAGE', 'en'),

    'max_results' => (int) env('GEOKIT_MAX_RESULTS', 10),

    'timeout' => (int) env('GEOKIT_TIMEOUT', 10),

    /*
    |--------------------------------------------------------------------------
    | Failure Handling
    |--------------------------------------------------------------------------
    |
    | When true, throws AllProvidersFailedException if every attempted
    | provider fails. When false, returns a GeocodeResponse with failedProviders
    | populated and an empty results list.
    |
    */
    'throw_on_failure' => (bool) env('GEOKIT_THROW_ON_FAILURE', false),

    /*
    |--------------------------------------------------------------------------
    | Providers Configuration
    |--------------------------------------------------------------------------
    |
    | No hardcoded API keys are shipped in this package. Provide your own keys
    | via environment variables.
    |
    */
    'providers' => [
        'geoapify' => [
            'api_key' => env('GEOKIT_GEOAPIFY_KEY'),
            'timeout' => env('GEOKIT_GEOAPIFY_TIMEOUT') !== null ? (int) env('GEOKIT_GEOAPIFY_TIMEOUT') : null,
            'weight' => 1.0,
            'parallel' => true,
            'max_cache_ttl' => null,
        ],

        'locationiq' => [
            'api_key' => env('GEOKIT_LOCATIONIQ_KEY'),
            'region' => env('GEOKIT_LOCATIONIQ_REGION', 'us'), // 'us' or 'eu'
            'timeout' => env('GEOKIT_LOCATIONIQ_TIMEOUT') !== null ? (int) env('GEOKIT_LOCATIONIQ_TIMEOUT') : null,
            'weight' => 0.9,
            'parallel' => true,
            // LocationIQ free tier allows caching responses for up to 48 hours.
            'max_cache_ttl' => (int) env('GEOKIT_LOCATIONIQ_MAX_CACHE_TTL', 172800),
        ],

        'nominatim' => [
            'base_url' => env('GEOKIT_NOMINATIM_BASE_URL', 'https://nominatim.openstreetmap.org'),
            'allow_private_base_url' => (bool) env('GEOKIT_NOMINATIM_ALLOW_PRIVATE_URL', false),
            'user_agent' => env('GEOKIT_USER_AGENT', 'Geokit Laravel Package/3.0'),
            'timeout' => env('GEOKIT_NOMINATIM_TIMEOUT') !== null ? (int) env('GEOKIT_NOMINATIM_TIMEOUT') : null,
            'weight' => 0.75,
            // Null defaults to false on public OSM Nominatim (1 req/sec ToS) and true on self-hosted URLs.
            'parallel' => null,
            'max_cache_ttl' => null,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Caching Configuration
    |--------------------------------------------------------------------------
    |
    | Uses Laravel Cache (Redis recommended) with namespace generation keys so
    | clearing Geokit cache never flushes unrelated application cache data.
    |
    */
    'cache' => [
        'enabled' => (bool) env('GEOKIT_CACHE_ENABLED', true),
        'store' => env('GEOKIT_CACHE_STORE'), // null uses application's default cache store
        'ttl' => (int) env('GEOKIT_CACHE_TTL', 86400),
        'prefix' => env('GEOKIT_CACHE_PREFIX', 'geokit:v3'),
        'lock_seconds' => (int) env('GEOKIT_CACHE_LOCK_SECONDS', 10),
    ],

    /*
    |--------------------------------------------------------------------------
    | Circuit Breaker Configuration
    |--------------------------------------------------------------------------
    |
    | Shared cache-backed 3-state circuit breaker (CLOSED -> OPEN -> HALF_OPEN),
    | safe for both PHP-FPM and Laravel Octane.
    |
    */
    'circuit_breaker' => [
        'enabled' => (bool) env('GEOKIT_CIRCUIT_BREAKER_ENABLED', true),
        'store' => env('GEOKIT_CIRCUIT_BREAKER_STORE', env('GEOKIT_CACHE_STORE')),
        'prefix' => env('GEOKIT_CIRCUIT_BREAKER_PREFIX', 'geokit:v3:cb'),
        'failure_threshold' => (int) env('GEOKIT_CIRCUIT_FAILURE_THRESHOLD', 3),
        'cooldown_seconds' => (int) env('GEOKIT_CIRCUIT_COOLDOWN_SECONDS', 300),
        'rate_limit_cooldown_seconds' => (int) env('GEOKIT_CIRCUIT_RATE_LIMIT_COOLDOWN', 600),
    ],

    /*
    |--------------------------------------------------------------------------
    | Ranking & Deduplication Configuration
    |--------------------------------------------------------------------------
    */
    'ranking' => [
        'deduplication_distance_meters' => (float) env('GEOKIT_DEDUP_DISTANCE_METERS', 150.0),
        'weights' => [
            'agreement' => 0.30,
            'completeness' => 0.30,
            'relevance' => 0.25,
            'provider' => 0.15,
        ],
    ],
];
