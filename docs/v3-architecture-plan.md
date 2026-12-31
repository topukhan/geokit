# Geokit v3.0.0 Architecture & Release Plan

## Release Scope

### v3.0.0 (Core Modernization, Resilience & Parallel Engine)
- **Phase 1 — Core Foundation:**
  - Remove hardcoded API keys; unambiguous `country_codes` config (`['bd']` default, `null` for unrestricted/global, per-query override).
  - Decoupled, segregated interfaces (`GeocodingDriverInterface`, `ForwardGeocoderInterface`, `ReverseGeocoderInterface`, `AutocompleteGeocoderInterface`) + `ProviderCapabilities` & `CachePolicy`.
  - Decoupled `GeokitManager` + `DriverRegistry` with `Geokit::extend(...)` custom driver support and optional `AbstractGeocoder` base class.
  - Typed exception hierarchy, framework-independent `final readonly` `JsonSerializable` DTOs (with provenance, confidence, attribution, metadata).
  - Fluent Query Builder API (`forward()`, `reverse()`, `autocomplete()`, backward-friendly `search()` shorthand) and SSRF-validated custom Nominatim `base_url`.
  - Laravel 11 / 12 / 13 & PHP 8.2–8.5 compatibility with modern package structure.
- **Phase 2 — Caching, Circuit Breaker & Observability:**
  - `CacheRepositoryInterface` with `LaravelCacheRepository` (Redis-friendly, namespace generation-key invalidation, single-flight `Cache::lock()`).
  - Shared cache-backed 3-state Circuit Breaker (`CLOSED` / `OPEN` / `HALF_OPEN`), PHP-FPM & Laravel Octane safe.
  - `Geokit::health()`, lightweight events, `geokit:cache-clear` & `geokit:health` Artisan commands, `AboutCommand` integration.
- **Phase 3 — Parallel Orchestration & Deterministic Ranking:**
  - Default `fallback` strategy + optional `parallel` strategy (`Http::pool()` across enabled, healthy, parallel-capable providers).
  - Deterministic, explainable result scoring & configurable coordinate deduplication preserving multi-provider provenance.
- **QA & CI:**
  - Deterministic `Http::fake()` Unit & Feature tests (`#[Test]` attributes), Laravel Pint, PHPStan / Larastan, GitHub Actions CI matrix, updated `README.md` & `UPGRADE.md`.

### v3.1.0 (Extensions)
- Opt-in `DatabaseCacheRepository` + publishable migrations (Query Cache & Location Repository with strict ToS / cache policy compliance).
- Additional optional drivers: `Photon`, `Google Maps`, and `Mapbox`.
