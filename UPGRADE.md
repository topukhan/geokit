# Upgrading to Geokit v3.0.0

Geokit `v3.0.0` is a ground-up modernization of the package for Laravel 11, 12, and 13.

## Breaking Changes from v2.x

1. **No Hardcoded API Keys:**
   - Default fallback API keys for Geoapify and LocationIQ have been removed from `config/geokit.php`.
   - Set `GEOKIT_GEOAPIFY_KEY` and/or `GEOKIT_LOCATIONIQ_KEY` in your `.env`, or rely on `nominatim`.

2. **Minimum Laravel Version:**
   - Laravel 10 support has been dropped. Geokit v3 supports **Laravel 11, 12, and 13** on **PHP 8.2+**.

3. **Config File Structure:**
   - Republish `config/geokit.php` (`php artisan vendor:publish --tag=geokit-config --force`) or migrate your existing config to the new `providers.*`, `country_codes`, `default_strategy`, `cache`, `circuit_breaker`, and `ranking` keys.
   - `country_codes` defaults to `['bd']` when unset (preserving Bangladesh behavior by default), and can now be set to `null` / `'*'` for global search or any country list.

4. **Internal Classes & Contracts:**
   - `Topukhan\Geokit\Services\AddressResolverService` has been replaced by `Topukhan\Geokit\GeokitManager` and `Topukhan\Geokit\Services\GeocodingEngine`.
   - `Topukhan\Geokit\Services\Geocoders\*` have been replaced by `Topukhan\Geokit\Drivers\GeoapifyDriver`, `LocationIQDriver`, and `NominatimDriver`.
   - `GeocodingDriverInterface` is now segregated into `GeocodingDriverInterface`, `ForwardGeocoderInterface`, `ReverseGeocoderInterface`, `AutocompleteGeocoderInterface`, and optional `PoolableGeocoderInterface`.
   - `Geokit::search($query)` remains available as a shorthand on the `Geokit` facade and `GeokitManager`.

5. **Default Resolution Behavior:**
   - `fallback` is now a true short-circuit fallback (stops on first healthy provider returning results) rather than sequentially calling all providers on every query.
   - To query multiple providers concurrently and merge/rank the best results, set `GEOKIT_STRATEGY=parallel` or call `->strategy('parallel')`.
