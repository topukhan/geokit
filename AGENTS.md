# AGENTS.md — Engineering Rules for `topukhan/geokit`

This file is the source of truth for architecture, code conventions, security rules, and quality gates in `topukhan/geokit`. Keep it strictly synchronized with the codebase — never leave stale paths, versions, or behaviors here.

## Architecture & Boundaries

- **Decoupled Core:** Providers, caching, circuit breaking, ranking/deduplication, and orchestration are independent components communicating through contracts in `src/Contracts/`.
- **Single Responsibility:** Drivers (`src/Drivers/`) must never own caching, circuit breaking, or cross-provider ranking. They only translate requests/responses and declare `ProviderCapabilities` and `CachePolicy`.
- **Segregated Interfaces:**
  - `GeocodingDriverInterface` — base identity, configuration check, and `ProviderCapabilities`.
  - `ForwardGeocoderInterface`, `ReverseGeocoderInterface`, `AutocompleteGeocoderInterface` — opt-in operation contracts so future operations never break custom user drivers.
  - `PoolableGeocoderInterface` — optional contract enabling native `Http::pool()` concurrent requests.
- **Extensibility:** Register custom providers via `Geokit::extend('name', fn ($app, array $config) => ...)`. Extending `AbstractGeocoder` is optional; implementing the contracts is the compatibility guarantee.
- **Framework-Independent DTOs:** All DTOs in `src/Data/` are `final readonly`, implement `JsonSerializable` where serialized, and never expose raw provider credentials or unnormalized vendor payloads by default.

## PHP & Laravel Conventions

- **Compatibility:** PHP `^8.2` (tested on 8.2–8.5) and Laravel `^11.0|^12.0|^13.0`.
- **Strictness:** Every PHP file under `src/`, `config/`, and `tests/` must begin with `declare(strict_types=1);` and use strict comparisons (`===`, `!==`).
- **Formatting:** Follow Laravel Pint (`pint.json`, preset `laravel`).
- **Static Analysis:** Pass PHPStan / Larastan at **Level 8** (`phpstan.neon.dist`) with zero errors and no unjustified ignores.
- **Testing:** Use PHPUnit 11/12 native `#[Test]` attributes (no `@test` docblocks). All unit and feature tests must be 100% deterministic using `Http::fake()` — never call live external APIs in tests.

## Security & Compliance Rules

- **No Hardcoded Secrets:** Never commit API keys, tokens, or personal credentials in `config/`, `src/`, `tests/`, or `docs/`. Default all provider API keys to `null`.
- **No Credential Leakage:** Never include API keys, `apiKey`, `key`, `token`, or `Authorization` headers in exception messages, chained `$previous` transport exceptions, logs, health snapshots, circuit-breaker metadata, or Laravel event payloads. Always sanitize arbitrary error strings via `SecretRedactor`.
- **SSRF Protection:** Validate any user-configured provider `base_url` (such as self-hosted Nominatim) via `UrlValidator`: enforce `https` (or explicit `http` opt-in), forbid embedded credentials/queries/fragments, reject non-canonical IP notations, unwrap IPv4-mapped/NAT64 IPv6 addresses, resolve both `A` and `AAAA` records fail-closed, block all non-global CIDRs (loopback, RFC 1918, CGNAT, link-local, metadata, multicast, reserved) unless explicitly enabled, and disable HTTP redirects (`withoutRedirecting()`) on provider requests.
- **Provider ToS Compliance:**
  - Respect `ProviderCapabilities` (`supportsParallel`, `supportsAutocomplete`) — public Nominatim must not participate in parallel pools or autocomplete by default.
  - Respect `CachePolicy::maxTtlSeconds` (e.g., LocationIQ free tier 48-hour caching cap) and preserve provider attribution in `GeocodeResult::$attribution`.
- **Safe Cache Invalidation:** Never flush an entire Laravel cache store. Invalidate Geokit entries strictly via the package namespace generation key.
- **Octane & FPM Safety:** Never store mutable circuit-breaker or rate-limit state in static PHP class properties. Use shared Laravel Cache storage.

## Quality Gates (Run Before Every Push)

```bash
composer check        # pint --test + phpstan analyse + phpunit
composer audit        # dependency vulnerability check
```

## Git & Commit Conventions

- Keep commits small, focused, and atomic (one logical change per commit).
- Use concise conventional commit messages (`feat:`, `fix:`, `refactor:`, `test:`, `docs:`, `ci:`, `chore:`).
- Update `AGENTS.md`, `README.md`, and `UPGRADE.md` in the same branch whenever public APIs, configuration keys, or architecture change.
