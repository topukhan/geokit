# Geokit — Multi-Provider Geocoding Engine for Laravel

A clean, resilient, and extensible geocoding engine for Laravel (`11.x`, `12.x`, `13.x`) supporting **forward geocoding**, **reverse geocoding**, and **autocomplete** across multiple providers with smart fallback, optional parallel `Http::pool()` ranking, Laravel Cache integration, and a shared 3-state circuit breaker.

## Features

- **Multiple Providers:** Built-in support for **Geoapify**, **LocationIQ** (US & EU regions), and **Nominatim** (public OSM or self-hosted URL with SSRF protection).
- **Fallback & Parallel Strategies:**
  - `fallback` (default): Stops immediately on the first healthy provider that returns results to protect latency and API quota.
  - `parallel`: Queries enabled, healthy, parallel-capable providers concurrently via Laravel `Http::pool()`, clusters nearby coordinates, merges complementary components, preserves provenance, and ranks deterministically.
- **Forward, Reverse & Autocomplete:** Clean fluent API (`Geokit::forward()`, `Geokit::reverse()`, `Geokit::autocomplete()`) plus backward-friendly `Geokit::search()` shorthand.
- **Laravel Cache & Safe Invalidation:** Redis-friendly caching with single-flight locking (`Cache::lock()`), provider `CachePolicy` TTL enforcement (e.g., LocationIQ's 48h cap), and namespace generation keys so `geokit:cache-clear` never flushes unrelated application cache.
- **Shared 3-State Circuit Breaker:** Cache-backed `CLOSED → OPEN → HALF_OPEN` circuit breaker safe for PHP-FPM, queues, and Laravel Octane.
- **Extensible Driver Manager:** Register custom providers via `Geokit::extend(...)` using segregated operation contracts (`ForwardGeocoderInterface`, `ReverseGeocoderInterface`, `AutocompleteGeocoderInterface`).
- **Observability & Structured DTOs:** `Geokit::health()`, Artisan commands (`geokit:health`, `geokit:cache-clear`), lightweight lifecycle events, and `final readonly` `JsonSerializable` DTOs ready for REST APIs, frontends, and AI agents.

## Requirements

- PHP `8.2+` (tested on `8.2`, `8.3`, `8.4`, `8.5`)
- Laravel `11.0+`, `12.0+`, or `13.0+`

## Installation

```bash
composer require topukhan/geokit
```

Publish the configuration file:

```bash
php artisan vendor:publish --tag=geokit-config
```

## Configuration

Add your provider credentials and preferences to `.env`:

```env
# Resolution strategy: "fallback" (default) or "parallel"
GEOKIT_STRATEGY=fallback

# Default country filter (defaults to "bd" when unset; use "*" for global unrestricted search)
GEOKIT_COUNTRY_CODES=bd
GEOKIT_LANGUAGE=en
GEOKIT_MAX_RESULTS=10
GEOKIT_TIMEOUT=10
GEOKIT_THROW_ON_FAILURE=false

# Provider API keys (no hardcoded keys are shipped)
GEOKIT_GEOAPIFY_KEY=your_geoapify_key
GEOKIT_LOCATIONIQ_KEY=your_locationiq_key
GEOKIT_LOCATIONIQ_REGION=us

# Nominatim (public OSM or self-hosted)
GEOKIT_NOMINATIM_BASE_URL=https://nominatim.openstreetmap.org
GEOKIT_NOMINATIM_ALLOW_PRIVATE_URL=false
GEOKIT_USER_AGENT="YourApp/1.0 (contact@yourdomain.com)"

# Caching & Circuit Breaker (Redis recommended)
GEOKIT_CACHE_ENABLED=true
GEOKIT_CACHE_STORE=redis
GEOKIT_CACHE_TTL=86400
GEOKIT_CIRCUIT_BREAKER_ENABLED=true
```

> **Note on Country Codes:**
> - Omitting `GEOKIT_COUNTRY_CODES` defaults to `['bd']`.
> - Set `GEOKIT_COUNTRY_CODES=*` or `'country_codes' => null` in `config/geokit.php` for unrestricted global search.
> - Per-query `->countryCodes(...)`, `->country(...)`, or `->global()` always overrides global configuration.

## Usage

### Forward Geocoding

```php
use Topukhan\Geokit\Facades\Geokit;

// Quick shorthand (uses configured defaults)
$response = Geokit::search('Tongi, Dhaka');

// Fluent builder with full control
$response = Geokit::forward('Tongi, Dhaka')
    ->countryCodes(['bd'])
    ->language('en')
    ->limit(5)
    ->strategy('parallel') // or 'fallback'
    ->get();

if ($response->hasResults()) {
    $best = $response->first();
    // $best->formatted, $best->lat, $best->lng, $best->components
    // $best->provider, $best->sourceProviders, $best->confidence
    // $best->confidenceBreakdown, $best->attribution
}

// Unrestricted global search
$london = Geokit::forward('London, UK')->global()->first();
```

### Reverse Geocoding

```php
$response = Geokit::reverse(23.8896, 90.3961)
    ->language('en')
    ->get();
```

### Autocomplete

```php
$suggestions = Geokit::autocomplete('Dhanmondi')
    ->country('bd')
    ->limit(5)
    ->get();
```

### Provider Health & Cache Management

```php
// Programmatic health check (never exposes credentials)
$health = Geokit::health();

// Invalidate Geokit cache entries only
Geokit::clearCache();

// Reset a provider's circuit breaker manually
Geokit::resetCircuit('geoapify');
```

Artisan commands:

```bash
php artisan geokit:health
php artisan geokit:health --json
php artisan geokit:cache-clear
```

## Extending with Custom Drivers

Register custom providers in your `AppServiceProvider::boot()`. Drivers only need to implement the operation interfaces they support (`ForwardGeocoderInterface`, `ReverseGeocoderInterface`, `AutocompleteGeocoderInterface`):

```php
use Topukhan\Geokit\Contracts\ForwardGeocoderInterface;
use Topukhan\Geokit\Data\GeocodeQuery;
use Topukhan\Geokit\Data\GeocodeResult;
use Topukhan\Geokit\Data\ProviderCapabilities;
use Topukhan\Geokit\Facades\Geokit;

Geokit::extend('my_provider', function ($app, array $config): ForwardGeocoderInterface {
    return new MyCustomGeocoder($config);
});
```

## Provider Capabilities & ToS Compliance

| Provider | Forward | Reverse | Autocomplete | Parallel Default | Cache Policy Notes |
| :--- | :---: | :---: | :---: | :---: | :--- |
| **Geoapify** | Yes | Yes | Yes | Yes | Attribution preserved |
| **LocationIQ** | Yes | Yes | Yes | Yes | 48-hour max cache TTL cap (`172800s`) enforced by default |
| **Nominatim (Public OSM)** | Yes | Yes | No | No | Respects OSM 1 req/sec & User-Agent policy; parallel auto-enabled for self-hosted `base_url` |

## Quality & Testing

```bash
composer check        # Laravel Pint + PHPStan Level 8 + PHPUnit
composer audit        # Dependency security audit
```

## Upgrading

See [UPGRADE.md](UPGRADE.md) for v2 → v3 migration details.

## License

Open-sourced software licensed under the [MIT license](LICENSE).