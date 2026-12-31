# Geokit — Multi-Provider Geocoding Engine for Laravel

A clean, resilient, and extensible geocoding engine for Laravel (`11.x`, `12.x`, `13.x`) supporting **forward geocoding**, **reverse geocoding**, and **autocomplete** across multiple providers with short-circuit fallback, optional concurrent `Http::pool()` ranking, Laravel Cache integration, and a shared 3-state circuit breaker.

---

## Features

- **Multiple Providers:** Built-in **Geoapify**, **LocationIQ** (US & EU regions), and **Nominatim** (public OSM or self-hosted URL with SSRF protection).
- **Fallback & Parallel Strategies:**
  - `fallback` *(default)*: Stops immediately on the first healthy provider that returns results to minimize latency and conserve API quota.
  - `parallel`: Queries enabled, healthy, parallel-capable providers concurrently via Laravel `Http::pool()`, clusters cross-provider coordinates, merges complementary address components, preserves provenance (`sourceProviders`), and ranks deterministically with an explainable `ConfidenceBreakdown`.
- **Forward, Reverse & Autocomplete:** Clean fluent API (`Geokit::forward()`, `Geokit::reverse()`, `Geokit::autocomplete()`) plus backward-friendly `Geokit::search()` shorthand.
- **Laravel Cache & Safe Invalidation:** Redis-friendly caching with single-flight locking (`Cache::lock()`), provider `CachePolicy` TTL enforcement (e.g., LocationIQ's 48h cap), and namespace generation keys so `geokit:cache-clear` never flushes unrelated application cache.
- **Shared 3-State Circuit Breaker:** Cache-backed `CLOSED → OPEN → HALF_OPEN` circuit breaker safe for PHP-FPM, queues, and Laravel Octane.
- **Extensible Driver Manager:** Register custom providers via `Geokit::extend(...)` using segregated operation contracts (`ForwardGeocoderInterface`, `ReverseGeocoderInterface`, `AutocompleteGeocoderInterface`, and optional `PoolableGeocoderInterface`).
- **Observability & Structured DTOs:** `Geokit::health()`, Artisan commands (`geokit:health`, `geokit:cache-clear`), Laravel `AboutCommand` integration, lightweight sanitized lifecycle events, and `final readonly` `JsonSerializable` DTOs ready for REST APIs, frontends, and AI agents.

---

## Requirements

- PHP `8.2+` (CI-tested on `8.2`, `8.3`, `8.4`, `8.5`)
- Laravel `11.0+`, `12.0+`, or `13.0+` (CI-tested on actively supported `12.x` and `13.x`)
- `ext-mbstring` and `guzzlehttp/guzzle` (`^7.8|^8.0`)

---

## Installation

```bash
composer require topukhan/geokit
```

Publish the configuration file (optional, recommended if you want to customize provider weights, ranking, or cache settings):

```bash
php artisan vendor:publish --tag=geokit-config
```

> Nested package configuration is merged recursively, so partial overrides in `config/geokit.php` never wipe sibling default keys.

---

## Configuration Reference (Required vs Optional)

No hardcoded API keys are shipped in v3. At least **one** configured provider is needed for geocoding:
- **Zero-key quick start:** `nominatim` works out of the box for **Forward** and **Reverse** geocoding (set a descriptive `GEOKIT_USER_AGENT` for production per OSM policy).
- **Autocomplete & Parallel Ranking:** Configure `GEOKIT_GEOAPIFY_KEY` and/or `GEOKIT_LOCATIONIQ_KEY` (public OSM Nominatim disables autocomplete and parallel pooling by default to respect OSM's 1 req/sec Usage Policy).

### Complete `.env` Reference

| Environment Variable | Required? | Default | What Happens If Omitted or Misconfigured? |
| :--- | :---: | :--- | :--- |
| `GEOKIT_GEOAPIFY_KEY` | Optional* | `null` | Geoapify is cleanly skipped (not marked as a runtime failure); next configured provider runs. |
| `GEOKIT_LOCATIONIQ_KEY` | Optional* | `null` | LocationIQ is cleanly skipped. *Note: Autocomplete requires Geoapify or LocationIQ (or a custom autocomplete driver).* |
| `GEOKIT_LOCATIONIQ_REGION` | Optional | `us` | Uses `us1.locationiq.com`. Set `eu` for `eu1.locationiq.com`. Any other value throws `InvalidConfigurationException`. |
| `GEOKIT_LOCATIONIQ_MAX_CACHE_TTL` | Optional | `172800` (48h) | Caps cached LocationIQ responses at 48 hours per free-tier ToS. Paid plans can set `max_cache_ttl => null` in `config/geokit.php`. |
| `GEOKIT_USER_AGENT` | Recommended | `Geokit Laravel Package/3.0` | Sent to Nominatim. Public OSM may throttle generic User-Agents; use `"YourApp/1.0 (contact@domain.com)"` in production. Setting it empty disables Nominatim. |
| `GEOKIT_NOMINATIM_BASE_URL` | Optional | `https://nominatim.openstreetmap.org` | Public OSM endpoint. Custom URLs must be `https://` public hosts (SSRF-validated). Self-hosted URLs auto-enable `parallel` support. |
| `GEOKIT_NOMINATIM_ALLOW_PRIVATE_URL` | Self-hosted only | `false` | When `false`, SSRF guard blocks `http://`, loopback, RFC 1918, CGNAT, metadata, IPv4-mapped IPv6, and unresolvable hosts. Set `true` only for trusted internal/Docker Nominatim instances. |
| `GEOKIT_STRATEGY` | Optional | `fallback` | Uses short-circuit fallback. Set `parallel` for concurrent `Http::pool()` + ranking. Invalid strings fall back to `fallback` (fluent `->strategy()` throws `InvalidConfigurationException`). |
| `GEOKIT_COUNTRY_CODES` | Optional | `bd` | Restricts results to Bangladesh (`['bd']`) when unset. Pass comma-separated ISO-3166-1 alpha-2 codes (`us,gb`), or `*` / `null` for unrestricted global search. |
| `GEOKIT_LANGUAGE` | Optional | `en` | Preferred response language (`en`, `bn`, `fr`, etc.). Set empty/null to omit language header/parameter. |
| `GEOKIT_MAX_RESULTS` | Optional | `10` | Default result limit for `forward()` / `search()` (clamped `1..50`). `reverse()` defaults to `1`, `autocomplete()` defaults to `min(5, max_results)`. |
| `GEOKIT_TIMEOUT` | Optional | `10` | Global HTTP timeout in seconds when per-provider timeout (`GEOKIT_<PROVIDER>_TIMEOUT`) is not set. |
| `GEOKIT_THROW_ON_FAILURE` | Optional | `false` | When `false`, returns an empty `GeocodeResponse` with `failedProviders` populated. When `true`, throws `AllProvidersFailedException`. |
| `GEOKIT_CACHE_ENABLED` | Optional | `true` | Enables Laravel Cache. Disabling hits external APIs on every call (not recommended with public Nominatim). |
| `GEOKIT_CACHE_STORE` | Optional | `null` | Uses your app's default cache store (`redis` recommended in production). |
| `GEOKIT_CACHE_TTL` | Optional | `86400` (24h) | Cache lifetime in seconds (capped by each contributing provider's `CachePolicy::maxTtlSeconds`). Degraded responses are not cached. |
| `GEOKIT_CACHE_PREFIX` | Optional | `geokit:v3` | Namespace prefix for Geokit cache & generation keys. |
| `GEOKIT_CACHE_LOCK_SECONDS` | Optional | `10` | Single-flight `Cache::lock()` duration preventing cache stampedes on concurrent identical queries. |
| `GEOKIT_CIRCUIT_BREAKER_ENABLED` | Optional | `true` | Enables shared cache-backed 3-state circuit breaker (`CLOSED` / `OPEN` / `HALF_OPEN`). |
| `GEOKIT_CIRCUIT_FAILURE_THRESHOLD` | Optional | `3` | Consecutive provider errors before tripping `OPEN` (`429` rate limits open immediately; `400`/`422` client errors never trip the circuit). |
| `GEOKIT_CIRCUIT_COOLDOWN_SECONDS` | Optional | `300` | Cooldown before transitioning `OPEN → HALF_OPEN` for a single probe request. |
| `GEOKIT_CIRCUIT_RATE_LIMIT_COOLDOWN` | Optional | `600` | Default cooldown on `429`/quota errors (uses provider `Retry-After` header when present, capped at 3600s). |
| `GEOKIT_DEDUP_DISTANCE_METERS` | Optional | `150.0` | Cross-provider Haversine clustering threshold in meters for `parallel` mode (`0` disables clustering). |

### Example `.env`

```env
GEOKIT_STRATEGY=fallback
GEOKIT_COUNTRY_CODES=bd
GEOKIT_LANGUAGE=en
GEOKIT_MAX_RESULTS=10
GEOKIT_TIMEOUT=10
GEOKIT_THROW_ON_FAILURE=false

GEOKIT_GEOAPIFY_KEY=your_geoapify_key
GEOKIT_LOCATIONIQ_KEY=your_locationiq_key
GEOKIT_LOCATIONIQ_REGION=us

GEOKIT_NOMINATIM_BASE_URL=https://nominatim.openstreetmap.org
GEOKIT_NOMINATIM_ALLOW_PRIVATE_URL=false
GEOKIT_USER_AGENT="YourApp/1.0 (contact@yourdomain.com)"

GEOKIT_CACHE_ENABLED=true
GEOKIT_CACHE_STORE=redis
GEOKIT_CACHE_TTL=86400
GEOKIT_CIRCUIT_BREAKER_ENABLED=true
```

---

## Usage

### Forward Geocoding

```php
use Topukhan\Geokit\Facades\Geokit;

// Quick shorthand (uses config defaults)
$response = Geokit::search('Tongi, Dhaka');

// Fluent builder with per-query overrides
$response = Geokit::forward('Tongi, Dhaka')
    ->countryCodes(['bd'])          // or ->country('bd,in')
    ->language('en')
    ->limit(5)
    ->strategy('parallel')          // 'fallback' | 'parallel'
    ->using(['geoapify', 'locationiq'])
    ->withoutCache()
    ->throwOnFailure()
    ->get();

if ($response->hasResults()) {
    $best = $response->first();
    // $best->formatted, $best->lat, $best->lng, $best->components
    // $best->provider, $best->sourceProviders, $best->confidence
    // $best->confidenceBreakdown, $best->attribution, $best->placeId
}

// Unrestricted global search (overrides default 'bd')
$london = Geokit::forward('London, UK')->global()->first();
```

### Reverse Geocoding

```php
$response = Geokit::reverse(23.8896, 90.3961)
    ->language('en')
    ->limit(1)
    ->get();

$address = $response->first()?->formatted;
```

### Autocomplete

```php
// Requires Geoapify, LocationIQ, or a custom AutocompleteGeocoderInterface driver
$suggestions = Geokit::autocomplete('Dhanmondi')
    ->country('bd')
    ->limit(5)
    ->get();
```

### Service Injection

```php
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Topukhan\Geokit\GeokitManager;

class LocationController
{
    public function search(Request $request, GeokitManager $geokit): JsonResponse
    {
        $response = $geokit->forward((string) $request->string('q'))
            ->limit(5)
            ->get();

        return response()->json($response); // Implements JsonSerializable
    }
}
```

---

## Response DTO Structure

`GeocodeResponse` (implements `Countable`, `JsonSerializable`):

```json
{
    "query": "Tongi, Dhaka",
    "operation": "forward",
    "strategy": "parallel",
    "cached": false,
    "usedFallback": false,
    "failedProviders": [],
    "results": [
        {
            "provider": "geoapify",
            "formatted": "Tongi, Gazipur, Dhaka Division, Bangladesh",
            "lat": 23.8896,
            "lng": 90.3961,
            "components": {
                "city": "Tongi",
                "district": "Gazipur",
                "state": "Dhaka Division",
                "postcode": "1710",
                "country": "Bangladesh",
                "country_code": "BD"
            },
            "place_id": "51...",
            "result_type": "city",
            "confidence": 0.9125,
            "confidence_breakdown": {
                "total": 0.9125,
                "agreement": 0.3,
                "completeness": 0.24,
                "relevance": 0.25,
                "provider_weight": 0.1225
            },
            "source_providers": ["geoapify", "locationiq"],
            "attribution": "Powered by Geoapify | © OpenStreetMap contributors",
            "retrieved_at": "2026-12-31T12:00:00+00:00",
            "metadata": []
        }
    ],
    "metadata": {
        "providers_attempted": ["geoapify", "locationiq"],
        "providers_succeeded": ["geoapify", "locationiq"],
        "skipped_providers": []
    }
}
```

---

## Health, Cache & Artisan Commands

```php
// Programmatic health check (never exposes API keys)
$health = Geokit::health();

// Invalidate Geokit entries only via namespace generation bump
Geokit::clearCache();

// Reset a provider's circuit breaker back to CLOSED
Geokit::resetCircuit('geoapify');
```

```bash
php artisan geokit:health
php artisan geokit:health --json
php artisan geokit:cache-clear
php artisan about
```

---

## Error Handling & Events

### Typed Exceptions (`Topukhan\Geokit\Exceptions\*`)
- `AllProvidersFailedException` — thrown when `throw_on_failure` is `true` and every attempted provider fails (exposes sanitized `$e->errors`).
- `InvalidConfigurationException` — invalid coordinates (`lat`/`lng`/NaN), invalid LocationIQ region, empty `using()`, invalid `strategy()`, or SSRF-blocked `nominatim.base_url`.
- `InvalidCredentialsException` — HTTP `401`/`403` authentication failure.
- `RateLimitExceededException` — HTTP `429`/`508` quota/rate limit (exposes clamped `$e->retryAfterSeconds`).
- `ProviderTimeoutException` — connection timeout (never chains raw URL credentials).
- `InvalidResponseException` — non-JSON or malformed provider response.
- `ProviderUnavailableException` — unconfigured or unavailable provider invoked directly.

### Lifecycle Events (`Topukhan\Geokit\Events\*`)
- `GeocodingRequested` — dispatched before cache/provider lookup.
- `GeocodingResolved` — dispatched on cache hit or provider resolution (includes `$durationMs`).
- `ProviderFailed` — dispatched when an individual provider fails (reason is automatically redacted via `SecretRedactor`).
- `GeocodingFailed` — dispatched when no provider succeeds.

---

## Extending with Custom Drivers

Register custom providers in `AppServiceProvider::boot()`. Drivers only need to implement the operation interfaces they support (`ForwardGeocoderInterface`, `ReverseGeocoderInterface`, `AutocompleteGeocoderInterface`, and optionally `PoolableGeocoderInterface` for `Http::pool()` concurrency):

```php
use Topukhan\Geokit\Contracts\ForwardGeocoderInterface;
use Topukhan\Geokit\Data\GeocodeQuery;
use Topukhan\Geokit\Data\GeocodeResult;
use Topukhan\Geokit\Data\ProviderCapabilities;
use Topukhan\Geokit\Facades\Geokit;

Geokit::extend('my_provider', function ($app, array $config): ForwardGeocoderInterface {
    return new class implements ForwardGeocoderInterface {
        public function getName(): string { return 'my_provider'; }
        public function isConfigured(): bool { return true; }
        public function capabilities(): ProviderCapabilities { return new ProviderCapabilities; }

        public function forward(GeocodeQuery $query): array
        {
            return [
                new GeocodeResult(
                    provider: 'my_provider',
                    formatted: $query->query,
                    lat: 23.8103,
                    lng: 90.4125,
                ),
            ];
        }
    };
});
```

---

## Provider Capabilities & ToS Compliance

| Provider | Forward | Reverse | Autocomplete | Parallel Default | Cache Policy Notes |
| :--- | :---: | :---: | :---: | :---: | :--- |
| **Geoapify** | Yes | Yes | Yes | Yes | Attribution preserved |
| **LocationIQ** | Yes | Yes | Yes | Yes | 48-hour max cache TTL cap (`172800s`) enforced by default |
| **Nominatim (Public OSM)** | Yes | Yes | No | No | Respects OSM 1 req/sec & User-Agent policy; parallel auto-enabled for self-hosted `base_url` |

---

## Quality & Testing

```bash
composer check        # Laravel Pint + PHPStan Level 8 + PHPUnit
composer audit        # Dependency security audit
```

## Upgrading

See [UPGRADE.md](UPGRADE.md) for v2 → v3 migration details and [CHANGELOG.md](CHANGELOG.md) for release notes.

## License

Open-sourced software licensed under the [MIT license](LICENSE).