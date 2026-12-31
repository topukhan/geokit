# Changelog

All notable changes to `topukhan/geokit` are documented in this file.

## v3.0.0 (Unreleased)

### Security & Breaking Changes
- Removed hardcoded Geoapify and LocationIQ API keys from `config/geokit.php`.
- Added strict SSRF validation (`UrlValidator`) for custom `nominatim.base_url` endpoints.
- Dropped Laravel 10 support; added full Laravel 11, 12, and 13 support on PHP 8.2–8.5.
- Replaced monolithic `AddressResolverService` and `Services\Geocoders\*` with decoupled `GeokitManager`, `GeocodingEngine`, `DriverRegistry`, `ResultRanker`, and `Drivers\*`.

### Added
- Fluent query builders: `Geokit::forward()`, `Geokit::reverse()`, and `Geokit::autocomplete()` (preserving `Geokit::search()` shorthand).
- Configurable `country_codes` (`['bd']` default when unset; `null` / `'*'` / `->global()` for unrestricted search; per-query overrides).
- Concurrent `parallel` resolution strategy via Laravel `Http::pool()` with Haversine clustering, component merging, provenance tracking (`sourceProviders`), and deterministic `ConfidenceBreakdown` scoring.
- `CacheRepositoryInterface` and `LaravelCacheRepository` with single-flight `Cache::lock()`, provider `CachePolicy` TTL enforcement, and safe namespace generation-key invalidation.
- Shared cache-backed 3-state `CacheCircuitBreaker` (`CLOSED`, `OPEN`, `HALF_OPEN`) safe for PHP-FPM and Laravel Octane.
- `Geokit::extend()` custom driver registration with segregated interfaces (`ForwardGeocoderInterface`, `ReverseGeocoderInterface`, `AutocompleteGeocoderInterface`, `PoolableGeocoderInterface`).
- Typed exception hierarchy (`InvalidCredentialsException`, `RateLimitExceededException`, `ProviderTimeoutException`, `InvalidResponseException`, `ProviderUnavailableException`, `AllProvidersFailedException`, `InvalidConfigurationException`).
- `Geokit::health()`, Artisan commands (`geokit:health`, `geokit:cache-clear`), Laravel `AboutCommand` integration, and lightweight lifecycle events.
- Deterministic `Http::fake()` Unit & Feature test suite, PHPStan/Larastan Level 8, Laravel Pint, and GitHub Actions CI matrix.

### Fixed
- True fallback short-circuiting and accurate `usedFallback` flag.
- Respected `geokit.max_results` and `geokit.providers.nominatim.user_agent` configuration.
- Fixed null-safety issues in LocationIQ (`address` missing, 404 "Unable to geocode") and Geoapify (`lon` missing).
- Added LocationIQ `us`/`eu` region support and 48-hour cache policy cap.
